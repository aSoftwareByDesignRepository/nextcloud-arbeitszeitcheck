<?php

declare(strict_types=1);

/**
 * Planned-end automatic clock-out background job for arbeitszeitcheck
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\BackgroundJob;

use OCA\ArbeitszeitCheck\BusinessRuleCode;
use OCA\ArbeitszeitCheck\Constants;
use OCA\ArbeitszeitCheck\Db\TimeEntry;
use OCA\ArbeitszeitCheck\Db\TimeEntryMapper;
use OCA\ArbeitszeitCheck\Exception\BusinessRuleException;
use OCA\ArbeitszeitCheck\Exception\MonthFinalizedException;
use OCA\ArbeitszeitCheck\Service\DbLockGuard;
use OCA\ArbeitszeitCheck\Service\NotificationService;
use OCA\ArbeitszeitCheck\Service\PermissionService;
use OCA\ArbeitszeitCheck\Service\PlannedEndResolver;
use OCA\ArbeitszeitCheck\Service\TimeTrackingService;
use OCA\ArbeitszeitCheck\Service\TimeZoneService;
use OCA\ArbeitszeitCheck\Service\UpgradeBackupService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Closes forgotten open sessions at the employee's planned end of day.
 *
 * Contract (SPEC auto-clock-out-planned-end):
 * - default OFF for existing installations; when off this job writes nothing
 * - runs hourly; acts on every tick at or after the configured cutover
 *   hour in the APP timezone — a missed window catches up rather than
 *   skipping the day, and re-runs are safe (idempotent writes, no
 *   duplicate notifications) and useful (retries cleared vetoes)
 * - never writes "now" as end_time — only the resolved planned end
 * - every automatic closure sets ended_reason=auto_planned_end and
 *   capture_source=auto_clock_out, and always notifies the user
 * - fail-closed on every unresolvable case; a skip is never a failure
 */
class AutoClockOutJob extends TimedJob
{
	public const SKIP_PENDING_CORRECTION = 'pending_correction';
	public const SKIP_PREVIOUS_DAY_START = 'previous_day_start';
	public const SKIP_OVERLAP_CONFLICT = 'overlap_conflict';
	public const SKIP_MONTH_CLOSED = 'month_closed';
	public const SKIP_ALREADY_HANDLED = 'already_handled';

	/** Cap for per-user lists inside the persisted last-run report. */
	private const REPORT_MAX_ENTRIES = 200;

	public function __construct(
		ITimeFactory $timeFactory,
		private TimeEntryMapper $timeEntryMapper,
		private TimeTrackingService $timeTrackingService,
		private PlannedEndResolver $plannedEndResolver,
		private NotificationService $notificationService,
		private IUserManager $userManager,
		private IConfig $config,
		private LoggerInterface $logger,
		private PermissionService $permissionService,
		private TimeZoneService $timeZoneService,
		private ILockingProvider $locking,
		private IFactory $l10nFactory
	) {
		parent::__construct($timeFactory);
		$this->setInterval(60 * 60);
	}

	/**
	 * @inheritDoc
	 */
	protected function run($argument): void
	{
		// Shared lock on the upgrade-backup key: a restore holds it
		// exclusively — app-table writes must not interleave with a
		// mid-restore truncate+reinsert. A skip is not a failure.
		try {
			DbLockGuard::acquire(
				$this->locking,
				UpgradeBackupService::LOCK_KEY,
				ILockingProvider::LOCK_SHARED,
				'auto clock-out planned-end run',
			);
		} catch (LockedException) {
			$this->logger->warning(
				'ArbeitszeitCheck: skipping auto clock-out — upgrade backup/restore in progress.',
				['app' => 'arbeitszeitcheck'],
			);
			return;
		}
		try {
			$this->doRun();
		} finally {
			$this->locking->releaseLock(UpgradeBackupService::LOCK_KEY, ILockingProvider::LOCK_SHARED);
		}
	}

	private function doRun(): void
	{
		if ($this->config->getAppValue('arbeitszeitcheck', Constants::CONFIG_AUTO_CLOCK_OUT_ENABLED, '0') !== '1') {
			// Feature flag off (default for existing installs): zero writes.
			return;
		}

		$hour = $this->configuredHour();
		$nowApp = $this->timeZoneService->nowInStorage();

		$scope = $this->config->getAppValue('arbeitszeitcheck', Constants::CONFIG_AUTO_CLOCK_OUT_SCOPE, Constants::AUTO_CLOCK_OUT_SCOPE_TODAY);
		if (!in_array($scope, [Constants::AUTO_CLOCK_OUT_SCOPE_TODAY, Constants::AUTO_CLOCK_OUT_SCOPE_ALL_OPEN], true)) {
			$scope = Constants::AUTO_CLOCK_OUT_SCOPE_TODAY;
		}

		// Cutover = the configured hour of TODAY in the app timezone. Wall-clock
		// construction (not "+N hours") so DST days resolve to the real hour.
		$cutover = \DateTime::createFromFormat(
			'!Y-m-d H:i:s',
			$nowApp->format('Y-m-d') . ' ' . sprintf('%02d', $hour) . ':00:00',
			$this->timeZoneService->storageTimeZone()
		);
		if ($cutover === false) {
			$this->logger->error('ArbeitszeitCheck: auto clock-out could not build cutover instant', ['app' => 'arbeitszeitcheck']);
			return;
		}
		if ($nowApp < $cutover) {
			// Before today's cutover — no planned end has passed yet.
			return;
		}
		$todayKey = $nowApp->format('Y-m-d');
		// No once-per-day stamp: hourly re-runs after the cutover are safe
		// by design — closed users exit on findOpenEntryByUser=null or
		// NOT_CLOCKED_IN inside the lock, so notification can never
		// duplicate — and they are NECESSARY: a per-user error or a veto
		// that clears later today (pending correction approved, overlap
		// resolved) must be retried by the next tick.

		$closed = 0;
		$errors = 0;
		$skipped = [];
		$modelCache = [];
		$closedUsers = [];
		$skippedUsers = [];
		$errorUsers = [];

		$this->userManager->callForAllUsers(function (IUser $user) use (&$closed, &$errors, &$skipped, &$skippedUsers, &$closedUsers, &$errorUsers, &$modelCache, $scope, $nowApp, $todayKey) {
			$userId = $user->getUID();
			try {
				if (!$user->isEnabled()) {
					return;
				}
				if (!$this->permissionService->isUserAllowedByAccessGroups($userId)) {
					return;
				}

				$entry = $this->timeEntryMapper->findOpenEntryByUser($userId);
				if ($entry === null) {
					return;
				}

				if ($entry->getStatus() === TimeEntry::STATUS_PENDING_APPROVAL
					|| $this->timeEntryMapper->findPendingOpenSessionByUser($userId) !== null) {
					$this->skipFor($skipped, $skippedUsers, $userId, $entry, self::SKIP_PENDING_CORRECTION);
					return;
				}
				if (!in_array($entry->getStatus(), [TimeEntry::STATUS_ACTIVE, TimeEntry::STATUS_BREAK, TimeEntry::STATUS_PAUSED], true)) {
					$this->skipFor($skipped, $skippedUsers, $userId, $entry, 'invalid_state');
					return;
				}

				$start = $entry->getStartTime();
				if ($start === null) {
					$this->skipFor($skipped, $skippedUsers, $userId, $entry, PlannedEndResolver::SKIP_MISSING_START);
					return;
				}
				if ($scope === Constants::AUTO_CLOCK_OUT_SCOPE_TODAY
					&& $this->timeZoneService->dayKeyInStorage($start) !== $todayKey) {
					$this->skipFor($skipped, $skippedUsers, $userId, $entry, self::SKIP_PREVIOUS_DAY_START);
					return;
				}

				// Bound = run instant, NOT the fixed cutover hour: "planned
				// end still ahead" must be a transient skip the next tick
				// resolves (the cutover hour only gates the sweep start).
				// With the fixed instant as bound, any end after the
				// cutover hour would skip forever — and die the next day
				// as previous_day_start under scope `today`.
				$resolution = $this->plannedEndResolver->resolve($userId, $entry, $nowApp, $modelCache);
				if ($resolution['end'] === null) {
					$this->skipFor($skipped, $skippedUsers, $userId, $entry, $resolution['skip'] ?? 'unresolved');
					return;
				}
				$plannedEnd = $resolution['end'];

				if ($this->timeEntryMapper->findOverlapping($userId, $start, $plannedEnd, (int)$entry->getId()) !== []) {
					$this->skipFor($skipped, $skippedUsers, $userId, $entry, self::SKIP_OVERLAP_CONFLICT);
					return;
				}

				try {
					$updated = $this->timeTrackingService->autoClockOutAtPlannedEnd($userId, (int)$entry->getId(), $plannedEnd);
				} catch (MonthFinalizedException) {
					$this->skipFor($skipped, $skippedUsers, $userId, $entry, self::SKIP_MONTH_CLOSED);
					return;
				} catch (BusinessRuleException $e) {
					if ($e->getReasonCode() === BusinessRuleCode::NOT_CLOCKED_IN) {
						// Manual clock-out raced the job — entry already closed.
						$this->skipFor($skipped, $skippedUsers, $userId, $entry, self::SKIP_ALREADY_HANDLED);
					} elseif ($e->getReasonCode() === BusinessRuleCode::OVERLAP_CONFLICT) {
						// Manual entry landed between the pre-flight scan
						// and the locked write — the service vetoed inside
						// the lock. Same skip bucket, proven twice.
						$this->skipFor($skipped, $skippedUsers, $userId, $entry, self::SKIP_OVERLAP_CONFLICT);
					} else {
						$this->skipFor($skipped, $skippedUsers, $userId, $entry, 'business_rule');
						$this->logger->warning('ArbeitszeitCheck: auto clock-out rejected for user ' . $userId . ': ' . $e->getMessage(), ['app' => 'arbeitszeitcheck']);
					}
					return;
				}

				$this->afterClosed($userId, $updated);
				$closed++;
				if (count($closedUsers) < self::REPORT_MAX_ENTRIES) {
					$closedUsers[] = [
						'user_id' => $userId,
						'entry_id' => $updated->getId(),
						'end' => $updated->getEndTime()?->format('c'),
					];
				}
				$this->logger->info('ArbeitszeitCheck: auto clock-out applied', [
					'app' => 'arbeitszeitcheck',
					'user_id' => $userId,
					'entry_id' => $updated->getId(),
					'planned_end' => $plannedEnd->format('c'),
				]);
			} catch (\Throwable $e) {
				// One broken user must never abort the whole run.
				$errors++;
				if (count($errorUsers) < self::REPORT_MAX_ENTRIES) {
					$errorUsers[] = $userId;
				}
				$this->logger->error('ArbeitszeitCheck: auto clock-out failed for user ' . $userId . ': ' . $e->getMessage(), [
					'app' => 'arbeitszeitcheck',
					'exception' => $e,
				]);
			}
		});

		$this->persistLastRunReport($nowApp, $hour, $scope, $closed, $closedUsers, $errors, $errorUsers, $skipped, $skippedUsers);

		$this->logger->info('ArbeitszeitCheck: auto clock-out run finished', [
			'app' => 'arbeitszeitcheck',
			'closed' => $closed,
			'errors' => $errors,
			'skipped' => $skipped,
		]);
	}

	/**
	 * Configured cutover hour. Corrupt/non-numeric stored values fall back to
	 * the documented default rather than silently disabling the feature.
	 */
	private function configuredHour(): int
	{
		$raw = $this->config->getAppValue('arbeitszeitcheck', Constants::CONFIG_AUTO_CLOCK_OUT_HOUR, (string)Constants::AUTO_CLOCK_OUT_DEFAULT_HOUR);
		$hour = is_numeric($raw) ? (int)$raw : Constants::AUTO_CLOCK_OUT_DEFAULT_HOUR;
		return max(0, min(23, $hour));
	}

	/**
	 * Record one per-user skip: aggregate counter (log summary), capped
	 * user list (last-run report) and an info-level line per user — the
	 * aggregate alone leaves an admin guessing WHICH user was skipped for
	 * WHICH reason (support evidence, NN-06 data class only).
	 *
	 * @param array<string,int> $skipped
	 * @param array<string,list<string>> $skippedUsers
	 */
	private function skipFor(array &$skipped, array &$skippedUsers, string $userId, TimeEntry $entry, string $reason): void
	{
		$skipped[$reason] = ($skipped[$reason] ?? 0) + 1;
		if (count($skippedUsers[$reason] ?? []) < self::REPORT_MAX_ENTRIES) {
			$skippedUsers[$reason][] = $userId;
		}
		$this->logger->info('ArbeitszeitCheck: auto clock-out skipped', [
			'app' => 'arbeitszeitcheck',
			'user_id' => $userId,
			'entry_id' => $entry->getId(),
			'reason' => $reason,
		]);
	}

	/**
	 * Machine-readable last-run report for admin diagnostics: which users
	 * were auto-closed, which were skipped and why, which errored. Read
	 * via the admin settings surface (autoClockOutLastRun) or
	 * `occ config:app:get arbeitszeitcheck auto_clockout_last_run`.
	 * A write failure must never fail the run.
	 *
	 * @param array<string,list<array{user_id:string,entry_id:mixed,end:?string}>> $closedUsers
	 * @param list<string> $errorUsers
	 * @param array<string,int> $skipped
	 * @param array<string,list<string>> $skippedUsers
	 */
	private function persistLastRunReport(
		\DateTime $ranAt,
		int $hour,
		string $scope,
		int $closed,
		array $closedUsers,
		int $errors,
		array $errorUsers,
		array $skipped,
		array $skippedUsers
	): void {
		try {
			$this->config->setAppValue('arbeitszeitcheck', Constants::CONFIG_AUTO_CLOCK_OUT_LAST_RUN, (string)json_encode([
				'ran_at' => $ranAt->format('c'),
				'cutover_hour' => $hour,
				'scope' => $scope,
				'closed_count' => $closed,
				'closed_users' => $closedUsers,
				'error_count' => $errors,
				'error_users' => $errorUsers,
				'skipped' => $skipped,
				'skipped_users' => $skippedUsers,
			], JSON_UNESCAPED_SLASHES));
		} catch (\Throwable $e) {
			$this->logger->warning('ArbeitszeitCheck: could not persist auto clock-out report: ' . $e->getMessage(), ['app' => 'arbeitszeitcheck']);
		}
	}

	/**
	 * User-facing evidence of the system intervention: notification (always,
	 * independent of notification preferences) + the status banner payload
	 * the app already renders as auto_clockout_notice.
	 */
	private function afterClosed(string $userId, TimeEntry $entry): void
	{
		$end = $entry->getEndTime();
		$date = $end !== null ? $this->timeZoneService->dayKeyInStorage($end) : null;
		$endDisplay = $end !== null ? $this->timeZoneService->formatForDisplay($end, 'H:i', $userId) : null;
		$dateDisplay = $end !== null ? $this->timeZoneService->formatForDisplay($end, 'd.m.Y', $userId) : null;

		try {
			$this->notificationService->notifyAutoClockOut($userId, [
				'id' => $entry->getId(),
				'date' => $date,
				'end_time' => $endDisplay,
			]);
		} catch (\Throwable $e) {
			$this->logger->warning('ArbeitszeitCheck: auto clock-out notification failed for user ' . $userId . ': ' . $e->getMessage(), ['app' => 'arbeitszeitcheck']);
		}

		// Banner evidence merges into the shared notice slot via the
		// service — direct setUserValue would clobber a same-day notice
		// from another automatic workflow.
		$this->timeTrackingService->recordAutoClockoutNotice($userId, [
			'message' => $this->noticeMessage($userId, $dateDisplay, $endDisplay),
			'reason' => TimeEntry::ENDED_REASON_AUTO_PLANNED_END,
			'count' => 1,
			'at' => $this->timeZoneService->nowInStorage()->format('c'),
		]);
	}

	/**
	 * Banner text in the AFFECTED user's language — the stored string is
	 * rendered verbatim, so it must be localized at write time (same
	 * msgid the notification subject uses).
	 */
	private function noticeMessage(string $userId, ?string $dateDisplay, ?string $endDisplay): string
	{
		try {
			$user = $this->userManager->get($userId);
			$lang = $user !== null
				? (string)$this->l10nFactory->getUserLanguage($user)
				: '';
			if ($lang === '') {
				$lang = (string)$this->l10nFactory->findLanguage('arbeitszeitcheck');
			}
			return $this->l10nFactory->get('arbeitszeitcheck', $lang)->t(
				'Your time tracking on %1$s was ended automatically at %2$s (scheduled end). Please review the entry.',
				[$dateDisplay ?? '?', $endDisplay ?? '?']
			);
		} catch (\Throwable) {
			return 'Your time tracking on ' . ($dateDisplay ?? '?') . ' was ended automatically at ' . ($endDisplay ?? '?') . ' (scheduled end). Please review the entry.';
		}
	}
}
