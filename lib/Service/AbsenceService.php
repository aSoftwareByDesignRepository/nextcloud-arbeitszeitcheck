<?php

declare(strict_types=1);

/**
 * Absence service for the arbeitszeitcheck app
 *
 * @copyright Copyright (c) 2024, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Service;

use OCA\ArbeitszeitCheck\Db\Absence;
use OCA\ArbeitszeitCheck\Db\AbsenceMapper;
use OCA\ArbeitszeitCheck\Db\AuditLogMapper;
use OCA\ArbeitszeitCheck\Db\UserSettingsMapper;
use OCA\ArbeitszeitCheck\Db\UserWorkingTimeModelMapper;
use OCA\ArbeitszeitCheck\Db\VacationYearBalanceMapper;
use OCA\ArbeitszeitCheck\Service\DbLockGuard;
use OCA\ArbeitszeitCheck\Service\TeamResolverService;
use OCA\ArbeitszeitCheck\Support\AbsenceTypeCatalog;
use OCA\ArbeitszeitCheck\Support\AbsenceDayShape;
use OCA\ArbeitszeitCheck\Support\HalfDayTypePolicy;
use OCA\ArbeitszeitCheck\Support\ShapeInputException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\Lock\ILockingProvider;
use OCA\ArbeitszeitCheck\Constants;
use OCA\ArbeitszeitCheck\Exception\AbsenceMutationBusyException;
use OCA\ArbeitszeitCheck\Exception\BusinessRuleException;
use OCA\ArbeitszeitCheck\Support\AbsenceSupplementPolicy;
use OCA\ArbeitszeitCheck\Support\TransportModeCatalog;
use OCA\ArbeitszeitCheck\Exception\CatalogBusyException;
use OCA\ArbeitszeitCheck\Exception\ConcurrentDecisionException;
use OCA\ArbeitszeitCheck\Policy\AbsenceDecisionPolicy;
use OCA\ArbeitszeitCheck\Util\AbsenceNotificationPayload;
use OCP\IUserManager;

/**
 * Absence service for absence management business logic
	 * unique-conflict:ok — mutation methods acquire the per-user mutation lock (acquireUserMutationLock) plus month-closure locks and absence-window row locks before beginTransaction; helpers (doAutoApproveDbWork) are only invoked inside those locked spans.
 */
class AbsenceService
{
	private AbsenceMapper $absenceMapper;
	private AuditLogMapper $auditLogMapper;
	private UserSettingsMapper $userSettingsMapper;
	private TeamResolverService $teamResolver;
	private UserWorkingTimeModelMapper $userWorkingTimeModelMapper;
	private ?\OCA\ArbeitszeitCheck\Support\ScheduledWorkdayCounter $scheduledWorkdayCounter = null;
	private ?\OCA\ArbeitszeitCheck\Service\WorkforcePolicyService $workforcePolicyService = null;
	private ?\OCA\ArbeitszeitCheck\Service\PermissionService $correctionPermissionService = null;
	private ?\OCA\ArbeitszeitCheck\Service\PaidAbsencePlannedHoursCreditService $paidAbsencePlannedHoursService = null;
	private IConfig $config;
	private IDBConnection $db;
	private ILockingProvider $lockingProvider;
	private IUserManager $userManager;
	private IL10N $l10n;
	private ?NotificationService $notificationService;
	private ?AbsenceIcalMailService $absenceIcalMailService;
	private ?AbsenceNotificationMailService $absenceNotificationMailService;
	private HolidayService $holidayCalendarService;
	private VacationYearBalanceMapper $vacationYearBalanceMapper;
	private VacationAllocationService $vacationAllocationService;
	private ?MonthClosureService $monthClosureService;
	private TimeZoneService $timeZoneService;
	private VacationYearWindowResolver $vacationYearWindowResolver;
	private ?VacationUnitService $vacationUnitService;
	private ?VacationHoursDebitService $vacationHoursDebitService;
	private ?ManagerPendingApprovalMailService $managerPendingApprovalMailService;
	private ?\OCA\ArbeitszeitCheck\Db\TimeEntryMapper $timeEntryMapper;
	private ?SpecialEntitlementService $specialEntitlementService;
	private ?PostCommitEffectQueue $postCommitEffectQueue;
	private ?\OCP\ICacheFactory $cacheFactory;
	/** Shared migrate-idle lock held for the duration of a vacation mutation (anti-TOCTOU). */
	private ?string $heldVacationUnitMigrateSharedLock = null;
	/** Shared year-mode lock — blocks exclusive mode flip mid-mutation (lock order: year → migrate). */
	private ?string $heldVacationYearModeSharedLock = null;

	public function __construct(
		AbsenceMapper $absenceMapper,
		AuditLogMapper $auditLogMapper,
		UserSettingsMapper $userSettingsMapper,
		TeamResolverService $teamResolver,
		UserWorkingTimeModelMapper $userWorkingTimeModelMapper,
		IConfig $config,
		IDBConnection $db,
		ILockingProvider $lockingProvider,
		IUserManager $userManager,
		IL10N $l10n,
		?NotificationService $notificationService,
		?AbsenceIcalMailService $absenceIcalMailService,
		HolidayService $holidayCalendarService,
		VacationYearBalanceMapper $vacationYearBalanceMapper,
		VacationAllocationService $vacationAllocationService,
		?AbsenceNotificationMailService $absenceNotificationMailService = null,
		?MonthClosureService $monthClosureService = null,
		?TimeZoneService $timeZoneService = null,
		?VacationYearWindowResolver $vacationYearWindowResolver = null,
		?VacationUnitService $vacationUnitService = null,
		?VacationHoursDebitService $vacationHoursDebitService = null,
		?ManagerPendingApprovalMailService $managerPendingApprovalMailService = null,
		?\OCA\ArbeitszeitCheck\Db\TimeEntryMapper $timeEntryMapper = null,
		?SpecialEntitlementService $specialEntitlementService = null,
		?PostCommitEffectQueue $postCommitEffectQueue = null,
		?\OCP\ICacheFactory $cacheFactory = null,
		?\OCA\ArbeitszeitCheck\Support\ScheduledWorkdayCounter $scheduledWorkdayCounter = null,
		?\OCA\ArbeitszeitCheck\Service\WorkforcePolicyService $workforcePolicyService = null,
	) {
		$this->absenceMapper = $absenceMapper;
		$this->auditLogMapper = $auditLogMapper;
		$this->userSettingsMapper = $userSettingsMapper;
		$this->teamResolver = $teamResolver;
		$this->userWorkingTimeModelMapper = $userWorkingTimeModelMapper;
		$this->config = $config;
		$this->db = $db;
		$this->lockingProvider = $lockingProvider;
		$this->userManager = $userManager;
		$this->l10n = $l10n;
		$this->notificationService = $notificationService;
		$this->absenceIcalMailService = $absenceIcalMailService;
		$this->holidayCalendarService = $holidayCalendarService;
		$this->vacationYearBalanceMapper = $vacationYearBalanceMapper;
		$this->absenceNotificationMailService = $absenceNotificationMailService;
		$this->vacationAllocationService = $vacationAllocationService;
		$this->monthClosureService = $monthClosureService;
		// Optional for BC with older unit-test constructors; production always injects via Application.php.
		$this->timeZoneService = $timeZoneService ?? \OCP\Server::get(TimeZoneService::class);
		$this->vacationYearWindowResolver = $vacationYearWindowResolver
			?? new VacationYearWindowResolver($config, new UserEmploymentSettingsService($userSettingsMapper, $auditLogMapper));
		$this->vacationUnitService = $vacationUnitService;
		$this->vacationHoursDebitService = $vacationHoursDebitService;
		$this->managerPendingApprovalMailService = $managerPendingApprovalMailService;
		$this->specialEntitlementService = $specialEntitlementService;
		// Same pattern as timeZoneService: never silently skip the worked-day guard.
		$this->timeEntryMapper = $timeEntryMapper ?? \OCP\Server::get(\OCA\ArbeitszeitCheck\Db\TimeEntryMapper::class);
		$this->postCommitEffectQueue = $postCommitEffectQueue;
		$this->cacheFactory = $cacheFactory;
		$this->scheduledWorkdayCounter = $scheduledWorkdayCounter ?? $this->scheduledWorkdayCounter;
		// Policy gate for hour-mode + completed-absence corrections; optional
		// for legacy test constructors, resolved lazily in production.
		$this->workforcePolicyService = $workforcePolicyService;
	}

	/**
	 * Route a non-rollbackable side effect (SMTP mail) through the post-commit
	 * queue. When a caller (e.g. ManagerBulkDecisionService) has an outer
	 * transaction open, this method's own commit is not final — the effect is
	 * deferred until that outer commit succeeds. Without an outer transaction
	 * the effect runs inline, preserving prior behavior.
	 *
	 * @param callable():void $effect
	 */
	private function runPostCommitEffect(callable $effect): void
	{
		$this->postCommitEffectQueue ??= \OCP\Server::get(PostCommitEffectQueue::class);
		$this->postCommitEffectQueue->runAfterCurrentCommit($effect);
	}

	/** Calendar "today" at 00:00 in organisation storage TZ. */
	private function todayDateInStorage(): \DateTimeImmutable
	{
		[$start] = $this->timeZoneService->todayWindowInStorage();
		return \DateTimeImmutable::createFromMutable($start);
	}

	/** Mutable "now" in organisation storage TZ for absence timestamps. */
	private function nowInStorage(): \DateTime
	{
		return $this->timeZoneService->nowInStorage();
	}

	/**
	 * SEC-02 / Argus NG-02 defense-in-depth: never let client-authored debit fields
	 * reach resolveVacationDaysDebit or setDays. Controllers already allowlist
	 * day_fraction only; this strips residual keys if a future caller passes them.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private function scrubClientAuthoredDebitFields(array $data): array
	{
		unset(
			$data['days'],
			$data['working_days'],
			$data['workingDays'],
			$data['Days'],
			$data['WorkingDays'],
			// FA-2c/FA-3/ADR flags: server-computed only — a client must never
			// be able to forge a cancel-request, an action flag or a payroll
			// attribution on create/update (TH-04 mass-assignment guard).
			$data['cancel_requested_at'],
			$data['cancel_requested_by'],
			$data['cancel_reason'],
			$data['cancelRequestedAt'],
			$data['cancelRequestedBy'],
			$data['cancelReason'],
			$data['cancelRequested'],
			$data['cancelRequestReason'],
			$data['canConvertToSick'],
			$data['canManagerCancel'],
			$data['canRequestCancel'],
			$data['canRequestCorrection'],
			$data['canDecideCancelRequest'],
			$data['canDecideCorrectionRequest'],
			$data['canManagerCorrect'],
			$data['carryover_amount'],
			$data['annual_amount'],
			$data['uv_dates']
		);
		return $data;
	}

	/**
	 * Create a new absence request
	 *
	 * @param array $data Absence data
	 * @param string $userId User ID creating the request
	 * @return Absence
	 * @throws \Exception
	 */
	public function createAbsence(array $data, string $userId): Absence
	{
		$data = $this->scrubClientAuthoredDebitFields($data);
		$specialContext = $this->specialEntitlementService?->beginReservation($userId, $data);
		if (isset($specialContext['replayAbsence']) && $specialContext['replayAbsence'] instanceof Absence) {
			return $specialContext['replayAbsence'];
		}
		$lockKey = $this->acquireUserMutationLock($userId);
		$catalogLockHeld = false;
		$monthClosureKeys = [];
		try {
			$catalogLockHeld = $this->acquireSharedCustomTypeCatalogLock($data);
			if (($data['type'] ?? '') === Absence::TYPE_VACATION) {
				$this->assertVacationUnitMigrationIdle();
			}
			$this->validateAbsenceData($data, $userId, null, null, []);

			$absence = new Absence();
			$absence->setUserId($userId);
			$absence->setType($data['type']);
			$absence->setStartDate($this->parseDate($data['start_date']));
			$absence->setEndDate($this->parseDate($data['end_date']));
			$absence->setReason($data['reason'] ?? null);
			$substituteUserId = isset($data['substitute_user_id']) ? trim((string)$data['substitute_user_id']) : null;

			/* Historical entries (end date strictly before today) skip the
			 * substitute workflow: Vertretung is a forward-looking concept and
			 * cannot meaningfully gate an absence whose period has already
			 * elapsed. We discard any submitted substitute_user_id rather than
			 * persisting a stale reference, and route directly into PENDING
			 * (auto-approval may then take over below if no approver exists). */
			$todayForSubstitute = $this->nowInStorage();
			$todayForSubstitute->setTime(0, 0, 0);
			$absenceFullyInPast = $absence->getEndDate() < $todayForSubstitute;
			$substituteDroppedForPastDates = $substituteUserId !== null && $absenceFullyInPast;
			$droppedSubstituteUserId = $substituteDroppedForPastDates ? $substituteUserId : null;
			if ($absenceFullyInPast) {
				$substituteUserId = null;
			}

			$absence->setSubstituteUserId($substituteUserId ?: null);
			// If substitute is selected: wait for substitute approval first (Vertretungs-Freigabe)
			$absence->setStatus($substituteUserId ? Absence::STATUS_SUBSTITUTE_PENDING : Absence::STATUS_PENDING);
			$absence->setCreatedAt(new \DateTime());
			$absence->setUpdatedAt(new \DateTime());

			// Calculate working days (Mon–Fri minus Feiertage inkl. Firmenfeiertage)
			if ($this->isHourModeRequest($data)) {
				// Hour mode: integer minutes are the persisted truth; `days`
				// stores the covered share × schedule weight so coverage and
				// downstream readers work without special-casing (NN-04).
				$hourMinutes = (int)(is_string($data['duration_minutes'] ?? null) ? trim((string)$data['duration_minutes']) : ($data['duration_minutes'] ?? 0));
				$absence->setDurationMode(Constants::ABSENCE_DURATION_MODE_HOURS);
				$absence->setDurationMinutes($hourMinutes);
				$absence->setDays($this->hourModeDaysDebit($userId, $absence->getStartDate(), $hourMinutes));
				$workingDays = (float)$absence->getDays();
			} elseif ($data['type'] === Absence::TYPE_VACATION) {
				$workingDays = $this->resolveVacationDaysDebit(
					$userId,
					$absence->getStartDate(),
					$absence->getEndDate(),
					$data
				);
				$absence->setDays($workingDays);
				$this->applyVacationDurationHours($absence, $data, $workingDays);
			} else {
				$workingDays = $this->resolveNonVacationDaysDebit(
					$userId,
					$data['type'],
					$absence->getStartDate(),
					$absence->getEndDate(),
					$data
				);
				$absence->setDays($workingDays);
			}
			// Persist explicit fraction/slot columns (slots-boundaries spec):
			// the stored shape, not days/weight derivation, is the truth.
			// Hour-mode rows deliberately keep NULL shape columns — their
			// coverage derives from days/weight like legacy fractional rows.
			if (!$this->isEntitlementDaysBoundType($data['type']) && !$this->isHourModeRequest($data)) {
				$this->applyDayShapeColumns(
					$absence,
					$this->canonicalDayShape($data, $absence->getStartDate(), $absence->getEndDate())
				);
			}
			$specialAmount = null;
			if ($specialContext !== null) {
				$specialAmount = $this->specialEntitlementService->requestAmount($specialContext, $absence);
				if ($specialContext['type']->getUnit() === 'hours') {
					$absence->setDurationHours($specialAmount);
				}
			}

			$this->applyRequestSupplements($absence, $data);

			// All DB writes are atomic: if the audit log insertion fails, the absence
			// insertion is rolled back and the user sees an error rather than having an
			// absence in the DB with no audit trail.
			$savedAbsence = null;
			$autoApproved = false;

			// Month-finalize runs on a disjoint lock domain — hold the
			// month-closure keys exclusive across check→commit or a seal
			// could land between the controller's pre-check and this insert
			// (state_transition_toctou). Acquired pre-tx: oc_file_locks
			// writes inside a transaction are invisible to peers.
			$monthClosureKeys = $this->monthClosureLockKeys($userId, $absence->getStartDate(), $absence->getEndDate());
			$this->acquireMonthClosureLocks($monthClosureKeys);

			$this->db->beginTransaction();
			try {
				$this->absenceMapper->lockUserAbsenceWindow($userId, $absence->getStartDate(), $absence->getEndDate());
				// Re-assert under the month-closure locks — the controller's
				// pre-check is outside this lock domain.
				$this->assertAbsenceMutable($absence);
				$overlappingInTx = $this->absenceMapper->findOverlapping($userId, $absence->getStartDate(), $absence->getEndDate(), null);
				$this->assertNoCoverageConflict(
					$userId, $absence->getStartDate(), $absence->getEndDate(),
					$this->entityDayShapeForCoverage($userId, $absence), $overlappingInTx, (string)$absence->getType()
				);

				$savedAbsence = $this->absenceMapper->insert($absence);
				if ($specialContext !== null && $specialAmount !== null) {
					$this->specialEntitlementService->completeReservation($specialContext, $savedAbsence, $specialAmount, $userId);
				}

			$this->auditLogMapper->logAction(
				$userId,
				'absence_created',
				'absence',
				$savedAbsence->getId(),
				null,
				$savedAbsence->getSummary()
			);
			if ($substituteDroppedForPastDates) {
				/* The requester named a Vertretung that was discarded because
				 * the range already elapsed — the drop must be traceable,
				 * otherwise the designated person "was never recognized". */
				$this->auditLogMapper->logAction(
					$userId,
					'absence_substitute_dropped_past_dates',
					'absence',
					$savedAbsence->getId(),
					null,
					[
						'submitted_substitute_user_id' => $droppedSubstituteUserId,
						/* true when the org's mandate list required a
						 * Vertretung for this type — the mandate is waived
						 * for the retroactive range, and support can tell
						 * "dropped despite mandate" from "never required". */
						'mandate_waived' => $this->typeRequiresSubstitute((string)$savedAbsence->getType()),
					],
					$userId
				);
			}

			// Auto-approve when no assignable manager exists (avoids deadlock: pending with nobody who can approve)
			if ($savedAbsence->getStatus() === Absence::STATUS_PENDING && !$this->teamResolver->hasAssignableManagerForEmployee($userId)) {
				$savedAbsence = $this->doAutoApproveDbWork($savedAbsence);
				$autoApproved = true;
			}
			if ($autoApproved && $specialContext !== null) {
				$this->specialEntitlementService->consumeForAbsence($savedAbsence, $userId);
			}

				$this->invalidateVacationStatsAfterCommit($savedAbsence->getUserId());

				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}

		// Side effects (notifications / emails) always happen after the DB commit so
		// that a) no DB lock is held while sending mail, and b) notifications are only
		// dispatched when the data is actually persisted.
		if ($autoApproved) {
			if ($this->notificationService) {
				$this->notificationService->notifyAbsenceApproved(
					$savedAbsence->getUserId(),
					$this->buildAbsenceNotificationData($savedAbsence)
				);
			}
			if ($this->absenceIcalMailService) {
				$this->runPostCommitEffect(fn () => $this->absenceIcalMailService?->sendIcalForApprovedAbsence($savedAbsence));
			}
			if ($this->absenceNotificationMailService) {
				$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification($savedAbsence, 'request_created', $userId));
				$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification($savedAbsence, 'manager_approved', $userId));
			}
		} elseif ($substituteUserId) {
			if ($this->notificationService) {
				$startDate = $savedAbsence->getStartDate();
				$endDate = $savedAbsence->getEndDate();
				$this->notificationService->notifySubstitutionRequest(
					$substituteUserId,
					$userId,
					[
						'id' => $savedAbsence->getId(),
						'type' => $savedAbsence->getType(),
						'start_date' => $startDate ? $startDate->format('Y-m-d') : null,
						'end_date' => $endDate ? $endDate->format('Y-m-d') : null,
						'days' => $savedAbsence->getDays()
					]
				);
			}
			if ($this->absenceNotificationMailService) {
				$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendSubstitutionRequestToSubstitute($savedAbsence));
				$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification($savedAbsence, 'request_created', $userId));
			}
		} else {
			if ($this->absenceNotificationMailService) {
				$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification($savedAbsence, 'request_created', $userId));
			}
			// Direct manager approval (no substitute): email team managers when enabled.
			if ($savedAbsence->getStatus() === Absence::STATUS_PENDING) {
				$this->runPostCommitEffect(fn () => $this->managerPendingApprovalMailService?->notifyPendingAbsence($savedAbsence));
			}
		}

			return $savedAbsence;
		} finally {
			$this->releaseMonthClosureLocks($monthClosureKeys);
			$this->releaseSharedCustomTypeCatalogLock($catalogLockHeld);
			$this->releaseUserMutationLock($lockKey);
			$this->specialEntitlementService?->releaseReservationContext($specialContext);
		}
	}

	/* ------------------------------------------------------------------
	 * Planurlaub / Urlaubswünsche (absence-planning-pack FM-06)
	 *
	 * A wish is an owner-only, unapproved `planned` row: visible on the
	 * owner's card + team planning view, inert everywhere else
	 * (REQUEST_STATUSES-pinning, FM-07). Constraints live HERE — the
	 * controller only adapts HTTP — so no caller can bypass them.
	 * ------------------------------------------------------------------ */

	/** Maximum open wishes per user (prevents unbounded planned-row growth). */
	public const PLANNED_WISH_LIMIT = 25;
	/** Maximum calendar-day span of a single wish. */
	public const PLANNED_WISH_MAX_SPAN_DAYS = 62;
	/** Maximum length of the optional owner note. */
	public const PLANNED_WISH_NOTE_MAX = 500;

	/**
	 * Whether the Planurlaub feature flag is on — read fresh per call so a
	 * mid-session admin flip takes effect immediately (never cached).
	 */
	public function plannedAbsencesEnabled(): bool
	{
		return $this->config->getAppValue('arbeitszeitcheck', Constants::CONFIG_PLANNED_ABSENCES_ENABLED, '0') === '1';
	}

	/**
	 * Owner's wishes for the Urlaubswünsche card, oldest start first.
	 * Returned regardless of the flag — disable-drift keeps existing wishes
	 * visible and deletable (they must never be orphaned).
	 *
	 * @return Absence[]
	 */
	public function listWishes(string $userId): array
	{
		return $this->absenceMapper->findPlannedForUser($userId);
	}

	/** Open-wish count — admin settings residue counter + cap check. */
	public function countOpenWishes(string $userId): int
	{
		return $this->absenceMapper->countPlannedForUser($userId);
	}

	/**
	 * True when $wish is owned by $userId and still in `planned` status.
	 * Shared by submit/delete so foreign or already-converted rows get the
	 * same uniform-404 treatment as nonexistent ids.
	 */
	private function loadOwnedWish(int $wishId, string $userId): Absence
	{
		try {
			$wish = $this->absenceMapper->find($wishId);
		} catch (DoesNotExistException $e) {
			throw new DoesNotExistException($this->l10n->t('Absence not found'));
		}
		// Ownership + "is still a wish" via the decision policy — only
		// status=planned allows a wish action, so a converted row fails
		// here without a status literal (source-gate clean).
		$isWish = AbsenceDecisionPolicy::allows(
			(string)$wish->getStatus(),
			AbsenceDecisionPolicy::ACTION_PLANNED_DELETE
		);
		if ($wish->getUserId() !== $userId || !$isWish) {
			// Foreign or already-converted ids collapse to the same 404 —
			// no existence oracle on the wish surface (uniform-404 pattern).
			throw new DoesNotExistException($this->l10n->t('Absence not found'));
		}
		return $wish;
	}

	/**
	 * Create a vacation wish (status=planned).
	 *
	 * Constraints (FM-06): type=vacation only, start_date ≥ today, whole-day
	 * only, span ≤ 62 days, note ≤ 500 chars, ≤ 25 open wishes. Idempotent by
	 * natural key: a second create for the same span returns the existing
	 * wish (retry-safe, no token machinery).
	 *
	 * @param array{start_date?: mixed, end_date?: mixed, note?: mixed} $data
	 * @return array{wish: Absence, replayed: bool}
	 */
	public function createWish(array $data, string $userId): array
	{
		// Disable-drift: creation is refused when the flag is off; list/delete
		// stay available so existing wishes are never orphaned.
		$this->assertPlannedAbsencesEnabled();

		$startRaw = is_array($data['start_date'] ?? null) ? (string)reset($data['start_date']) : (string)($data['start_date'] ?? '');
		$endRaw = is_array($data['end_date'] ?? null) ? (string)reset($data['end_date']) : (string)($data['end_date'] ?? '');
		if (trim($startRaw) === '' || trim($endRaw) === '') {
			throw new BusinessRuleException(
				$this->l10n->t('Start date and end date are required.'),
				'invalid_range'
			);
		}
		$startDate = $this->parseDate($startRaw);
		$endDate = $this->parseDate($endRaw);
		$startDate->setTime(0, 0, 0);
		$endDate->setTime(0, 0, 0);
		if ($startDate > $endDate) {
			throw new BusinessRuleException(
				$this->l10n->t('Start date cannot be after end date.'),
				'invalid_range'
			);
		}
		$today = $this->nowInStorage();
		$today->setTime(0, 0, 0);
		if ($startDate < $today) {
			throw new BusinessRuleException(
				$this->l10n->t('A vacation wish cannot start in the past.'),
				'invalid_range'
			);
		}
		$spanDays = (int)$startDate->diff($endDate)->days + 1;
		if ($spanDays > self::PLANNED_WISH_MAX_SPAN_DAYS) {
			throw new BusinessRuleException(
				$this->l10n->t('A vacation wish may span at most %d days.', [self::PLANNED_WISH_MAX_SPAN_DAYS]),
				'invalid_range'
			);
		}
		$note = is_array($data['note'] ?? null) ? (string)reset($data['note']) : trim((string)($data['note'] ?? ''));
		if (mb_strlen($note) > self::PLANNED_WISH_NOTE_MAX) {
			throw new BusinessRuleException(
				$this->l10n->t('The note is too long (maximum %d characters).', [self::PLANNED_WISH_NOTE_MAX]),
				'note_too_long'
			);
		}

		$lockKey = $this->acquireUserMutationLock($userId);
		try {
			// Natural-key dedupe inside the user lock: a retry for the same
			// span replays the existing wish instead of duplicating it.
			$existing = $this->absenceMapper->findOpenPlannedWish($userId, $startDate, $endDate);
			if ($existing !== null) {
				return ['wish' => $existing, 'replayed' => true];
			}
			if ($this->absenceMapper->countPlannedForUser($userId) >= self::PLANNED_WISH_LIMIT) {
				\OCP\Log\logger('arbeitszeitcheck')->info('planned_limit_hit', [
					'app' => 'arbeitszeitcheck',
					'event' => 'planned_limit_hit',
					'limit' => self::PLANNED_WISH_LIMIT,
				]);
				throw new BusinessRuleException(
					$this->l10n->t('You already have %d open vacation wishes. Please delete or submit one first.', [self::PLANNED_WISH_LIMIT]),
					'planned_wish_limit_reached'
				);
			}

			$wish = new Absence();
			$wish->setUserId($userId);
			$wish->setType(Absence::TYPE_VACATION);
			$wish->setStartDate($startDate);
			$wish->setEndDate($endDate);
			$wish->setReason($note !== '' ? $note : null);
			$wish->setStatus(Absence::STATUS_PLANNED);
			$wish->setCreatedAt(new \DateTime());
			$wish->setUpdatedAt(new \DateTime());
			// Working-day count for display only — a wish never debits; the
			// number helps owner + planning view read the span truthfully.
			$wish->setDays($this->computeWorkingDaysForUser($userId, clone $startDate, clone $endDate));

			$this->db->beginTransaction();
			try {
				$saved = $this->absenceMapper->insert($wish);
				$this->auditLogMapper->logAction(
					$userId,
					'planned_created',
					'absence',
					$saved->getId(),
					null,
					[
						'start_date' => $startDate->format('Y-m-d'),
						'end_date' => $endDate->format('Y-m-d'),
					]
				);
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
			// Zero notifications by contract: a wish is unverbindlich — no
			// mail, no manager ping, no substitute workflow (NN-08).
			return ['wish' => $saved, 'replayed' => false];
		} finally {
			$this->releaseUserMutationLock($lockKey);
		}
	}

	/**
	 * Convert a wish into a real absence request in place — same row, same
	 * id, createdAt preserved (AC-2). The full request pipeline runs at this
	 * point: day-shape, overlap, vacation-balance, substitute and past-date
	 * rules are validated exactly as for a fresh request.
	 *
	 * CAS: `$data['expectedUpdatedAt']` must equal the wish's current
	 * updatedAt (ISO-8601 'c' format, same contract as cancel/shorten).
	 *
	 * @param array{substitute_user_id?: mixed, expectedUpdatedAt?: mixed} $data
	 */
	public function submitWish(int $wishId, array $data, string $userId): Absence
	{
		$this->assertPlannedAbsencesEnabled();
		$wish = $this->loadOwnedWish($wishId, $userId);
		// A planned row that is not a vacation wish is by definition not a
		// wish — uniform-404 like foreign/converted ids. The conversion
		// validates under vacation rules; persisting a foreign type would
		// ship a request that never passed its own create validation.
		if ($wish->getType() !== Absence::TYPE_VACATION) {
			throw new DoesNotExistException($this->l10n->t('Absence not found'));
		}

		$expected = trim((string)(is_array($data['expectedUpdatedAt'] ?? null) ? reset($data['expectedUpdatedAt']) : ($data['expectedUpdatedAt'] ?? '')));
		// Wall-clock +00:00 — identical to Absence::getSummary()/WishController
		// serialization so the token round-trips byte-identically.
		$actualUpdatedAt = $wish->getUpdatedAt() ? $wish->getUpdatedAt()->format('Y-m-d\TH:i:s') . '+00:00' : '';
		if ($expected === '' || $expected !== $actualUpdatedAt) {
			throw new BusinessRuleException(
				$this->l10n->t('This wish was changed in the meantime. Please reload and try again.'),
				'conflict'
			);
		}

		// Build the request payload the normal pipeline expects; wishes are
		// whole-day vacation rows so no shape/mode fields apply.
		$requestData = [
			'type' => Absence::TYPE_VACATION,
			'start_date' => $wish->getStartDate()->format('Y-m-d'),
			'end_date' => $wish->getEndDate()->format('Y-m-d'),
			'substitute_user_id' => isset($data['substitute_user_id'])
				? (is_array($data['substitute_user_id']) ? (string)reset($data['substitute_user_id']) : trim((string)$data['substitute_user_id']))
				: null,
		];
		// Full request validation — overlap excludes this wish's own row
		// (planned is non-blocking anyway, but the exclusion is explicit so
		// the check can't regress if blocking semantics ever change).
		$this->validateAbsenceData($requestData, $userId, $wishId, $wish->getCreatedAt(), []);

		$substituteUserId = $requestData['substitute_user_id'] !== '' ? $requestData['substitute_user_id'] : null;

		$lockKey = $this->acquireUserMutationLock($userId);
		$monthClosureKeys = [];
		try {
			$monthClosureKeys = $this->monthClosureLockKeys($userId, $wish->getStartDate(), $wish->getEndDate());
			$this->acquireMonthClosureLocks($monthClosureKeys);

			$this->db->beginTransaction();
			try {
				// Re-read under the mutation lock: a concurrent delete or a
				// double submit must not convert a stale snapshot. CAS is
				// re-asserted fail-closed against the locked row.
				$locked = $this->loadOwnedWish($wishId, $userId);
				$lockedUpdatedAt = $locked->getUpdatedAt() ? $locked->getUpdatedAt()->format('Y-m-d\TH:i:s') . '+00:00' : '';
				if ($lockedUpdatedAt !== $expected) {
					throw new BusinessRuleException(
						$this->l10n->t('This wish was changed in the meantime. Please reload and try again.'),
						'conflict'
					);
				}

				$overlappingInTx = $this->absenceMapper->findOverlapping($userId, $locked->getStartDate(), $locked->getEndDate(), $wishId);
				$this->assertNoCoverageConflict(
					$userId,
					$locked->getStartDate(),
					$locked->getEndDate(),
					$this->canonicalDayShape($requestData, $locked->getStartDate(), $locked->getEndDate()),
					$overlappingInTx,
					Absence::TYPE_VACATION
				);
				$this->assertAbsenceMutable($locked);

				$locked->setSubstituteUserId($substituteUserId);
				$locked->setStatus($substituteUserId !== null ? Absence::STATUS_SUBSTITUTE_PENDING : Absence::STATUS_PENDING);
				$locked->setUpdatedAt(new \DateTime());
				// Recompute the request debit exactly as createAbsence does —
				// the wish's display-days number is display-only, the request
				// needs the canonical vacation debit (half-day rules, hours).
				$workingDays = $this->resolveVacationDaysDebit(
					$userId,
					$locked->getStartDate(),
					$locked->getEndDate(),
					$requestData
				);
				$locked->setDays($workingDays);
				$this->applyVacationDurationHours($locked, $requestData, $workingDays);

				$savedAbsence = $this->absenceMapper->update($locked);
				$this->auditLogMapper->logAction(
					$userId,
					AbsenceDecisionPolicy::auditAction(Absence::STATUS_PLANNED, AbsenceDecisionPolicy::ACTION_PLANNED_SUBMIT),
					'absence',
					$savedAbsence->getId(),
					null,
					$savedAbsence->getSummary()
				);

				// Same auto-approval rule as createAbsence: pending with no
				// assignable manager would deadlock otherwise.
				$autoApproved = false;
				if ($savedAbsence->getStatus() === Absence::STATUS_PENDING && !$this->teamResolver->hasAssignableManagerForEmployee($userId)) {
					$savedAbsence = $this->doAutoApproveDbWork($savedAbsence);
					$autoApproved = true;
				}

				$this->invalidateVacationStatsAfterCommit($userId);
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}

			// Post-commit notifications mirror the createAbsence tail: a
			// submitted wish IS a request now, so the normal pipeline's
			// mail/notification surface applies unchanged.
			if ($autoApproved) {
				if ($this->notificationService) {
					$this->notificationService->notifyAbsenceApproved(
						$savedAbsence->getUserId(),
						$this->buildAbsenceNotificationData($savedAbsence)
					);
				}
				if ($this->absenceIcalMailService) {
					$this->runPostCommitEffect(fn () => $this->absenceIcalMailService?->sendIcalForApprovedAbsence($savedAbsence));
				}
				if ($this->absenceNotificationMailService) {
					$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification($savedAbsence, 'request_created', $userId));
					$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification($savedAbsence, 'manager_approved', $userId));
				}
			} elseif ($substituteUserId !== null) {
				if ($this->notificationService) {
					$this->notificationService->notifySubstitutionRequest(
						$substituteUserId,
						$userId,
						[
							'id' => $savedAbsence->getId(),
							'type' => $savedAbsence->getType(),
							'start_date' => $savedAbsence->getStartDate()?->format('Y-m-d'),
							'end_date' => $savedAbsence->getEndDate()?->format('Y-m-d'),
							'days' => $savedAbsence->getDays(),
						]
					);
				}
				if ($this->absenceNotificationMailService) {
					$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendSubstitutionRequestToSubstitute($savedAbsence));
					$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification($savedAbsence, 'request_created', $userId));
				}
			} else {
				if ($this->absenceNotificationMailService) {
					$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification($savedAbsence, 'request_created', $userId));
				}
				if ($savedAbsence->getStatus() === Absence::STATUS_PENDING) {
					$this->runPostCommitEffect(fn () => $this->managerPendingApprovalMailService?->notifyPendingAbsence($savedAbsence));
				}
			}

			return $savedAbsence;
		} finally {
			$this->releaseMonthClosureLocks($monthClosureKeys);
			$this->releaseUserMutationLock($lockKey);
		}
	}

	/**
	 * Hard-delete a wish. Owner-only via {@see loadOwnedWish()}; allowed even
	 * when the flag is off so disable-drift never orphans wishes (FM-06).
	 * Wishes are ephemera — no tombstone, audited as `planned_deleted`.
	 */
	public function deleteWish(int $wishId, string $userId): void
	{
		$wish = $this->loadOwnedWish($wishId, $userId);

		$lockKey = $this->acquireUserMutationLock($userId);
		try {
			$this->db->beginTransaction();
			try {
				// Re-check under the lock: a concurrent submit may have
				// converted the row — deleting it then would eat a request.
				$locked = $this->loadOwnedWish($wishId, $userId);
				$this->absenceMapper->delete($locked);
				$this->auditLogMapper->logAction(
					$userId,
					AbsenceDecisionPolicy::auditAction(Absence::STATUS_PLANNED, AbsenceDecisionPolicy::ACTION_PLANNED_DELETE),
					'absence',
					$wishId,
					null,
					[
						'start_date' => $wish->getStartDate()?->format('Y-m-d'),
						'end_date' => $wish->getEndDate()?->format('Y-m-d'),
					]
				);
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
		} finally {
			$this->releaseUserMutationLock($lockKey);
		}
	}

	/**
	 * Fail-closed flag gate for wish create/submit — fresh config read every
	 * call so a racing admin disable takes effect immediately.
	 */
	private function assertPlannedAbsencesEnabled(): void
	{
		if (!$this->plannedAbsencesEnabled()) {
			throw new BusinessRuleException(
				$this->l10n->t('Vacation wishes are not enabled.'),
				'planned_absences_disabled'
			);
		}
	}

	/**
	 * Create an absence on behalf of an employee and persist it as **already approved**.
	 * Used for migration / historical corrections by managers or administrators.
	 *
	 * Security: the caller MUST verify the actor may manage the target user (same rules as approvals).
	 * Substitute workflow is skipped; Vertretung does not apply to manager-recorded history.
	 *
	 * @param string $managerUserId Acting manager or administrator
	 * @param string $targetUserId Absence owner
	 * @param array $data Same shape as {@see createAbsence()} (type, start_date, end_date, optional reason)
	 */
	public function createApprovedAbsenceForEmployeeByManager(string $managerUserId, string $targetUserId, array $data): Absence
	{
		$data = $this->scrubClientAuthoredDebitFields($data);
		if ($managerUserId === $targetUserId) {
			throw new \Exception($this->l10n->t('You cannot record an absence for yourself with this action.'));
		}

		$specialContext = $this->specialEntitlementService?->beginReservation($targetUserId, $data);
		if (isset($specialContext['replayAbsence']) && $specialContext['replayAbsence'] instanceof Absence) {
			return $specialContext['replayAbsence'];
		}
		$lockKey = $this->acquireUserMutationLock($targetUserId);
		$catalogLockHeld = false;
		$monthClosureKeys = [];
		try {
			$catalogLockHeld = $this->acquireSharedCustomTypeCatalogLock($data);
			if (($data['type'] ?? '') === Absence::TYPE_VACATION) {
				$this->assertVacationUnitMigrationIdle();
			}
			$this->validateAbsenceData($data, $targetUserId, null, null, ['skip_substitute_rules' => true]);

			$absence = new Absence();
			$absence->setUserId($targetUserId);
			$absence->setType($data['type']);
			$absence->setStartDate($this->parseDate($data['start_date']));
			$absence->setEndDate($this->parseDate($data['end_date']));
			$reason = isset($data['reason']) ? trim((string)$data['reason']) : '';
			$absence->setReason($reason !== '' ? $reason : null);
			$absence->setSubstituteUserId(null);
			$absence->setStatus(Absence::STATUS_APPROVED);
			$absence->setApproverComment($this->l10n->t('Recorded and approved by a manager (historical or administrative entry).'));
			$absence->setApprovedBy(null);
			$absence->setApprovedByUserId($managerUserId);
			$now = new \DateTime();
			$absence->setApprovedAt($now);
			$absence->setCreatedAt($now);
			$absence->setUpdatedAt($now);

			$workingDays = $absence->getType() === Absence::TYPE_VACATION
				? $this->resolveVacationDaysDebit(
					$targetUserId,
					$absence->getStartDate(),
					$absence->getEndDate(),
					$data
				)
				: $this->resolveNonVacationDaysDebit(
					$targetUserId,
					$absence->getType(),
					$absence->getStartDate(),
					$absence->getEndDate(),
					$data
				);
			$absence->setDays($workingDays);
			if ($absence->getType() === Absence::TYPE_VACATION) {
				$this->applyVacationDurationHours($absence, $data, $workingDays);
			}
			if (!$this->isEntitlementDaysBoundType((string)$absence->getType())) {
				$this->applyDayShapeColumns(
					$absence,
					$this->canonicalDayShape($data, $absence->getStartDate(), $absence->getEndDate())
				);
			}
			$specialAmount = null;
			if ($specialContext !== null) {
				$specialAmount = $this->specialEntitlementService->requestAmount($specialContext, $absence);
				if ($specialContext['type']->getUnit() === 'hours') {
					$absence->setDurationHours($specialAmount);
				}
			}

			$savedAbsence = null;

			// Same month-closure contract as createAbsence — a manager-recorded
			// historical entry must not land in a month being sealed either.
			$monthClosureKeys = $this->monthClosureLockKeys($targetUserId, $absence->getStartDate(), $absence->getEndDate());
			$this->acquireMonthClosureLocks($monthClosureKeys);

			$this->db->beginTransaction();
			try {
				$this->absenceMapper->lockUserAbsenceWindow($targetUserId, $absence->getStartDate(), $absence->getEndDate());
				// Re-assert under the month-closure locks (see createAbsence).
				$this->assertAbsenceMutable($absence);
				$overlappingInTx = $this->absenceMapper->findOverlapping($targetUserId, $absence->getStartDate(), $absence->getEndDate(), null);
				$this->assertNoCoverageConflict(
					$targetUserId, $absence->getStartDate(), $absence->getEndDate(),
					$this->entityDayShapeForCoverage($targetUserId, $absence), $overlappingInTx, (string)$absence->getType()
				);
				if ($absence->getType() === Absence::TYPE_VACATION) {
					$sd = $absence->getStartDate();
					$ed = $absence->getEndDate();
					if ($sd && $ed) {
						$this->lockVacationApprovalScope($targetUserId, $sd, $ed);
						$this->assertVacationAllocationForRequest(
							$targetUserId,
							$sd,
							$ed,
							null,
							$absence->getCreatedAt(),
							$absence->getDurationHours() !== null ? (float)$absence->getDurationHours() : null,
							$absence->getDays() !== null ? (float)$absence->getDays() : null
						);
					}
				}

				$savedAbsence = $this->absenceMapper->insert($absence);
				if ($specialContext !== null && $specialAmount !== null) {
					$this->specialEntitlementService->completeReservation($specialContext, $savedAbsence, $specialAmount, $managerUserId);
					$this->specialEntitlementService->consumeForAbsence($savedAbsence, $managerUserId);
				}

				$this->auditLogMapper->logAction(
					$targetUserId,
					'absence_manager_recorded',
					'absence',
					$savedAbsence->getId(),
					null,
					$savedAbsence->getSummary(),
					$managerUserId
				);

				$this->invalidateVacationStatsAfterCommit($savedAbsence->getUserId());

				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}

			if ($this->notificationService) {
				$this->notificationService->notifyAbsenceApproved(
					$savedAbsence->getUserId(),
					$this->buildAbsenceNotificationData($savedAbsence)
				);
			}
			if ($this->absenceIcalMailService) {
				$this->runPostCommitEffect(fn () => $this->absenceIcalMailService?->sendIcalForApprovedAbsence($savedAbsence));
			}
			if ($this->absenceNotificationMailService) {
				$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification($savedAbsence, 'manager_approved', $managerUserId));
			}

			return $savedAbsence;
		} finally {
			$this->releaseMonthClosureLocks($monthClosureKeys);
			$this->releaseSharedCustomTypeCatalogLock($catalogLockHeld);
			$this->releaseUserMutationLock($lockKey);
			$this->specialEntitlementService?->releaseReservationContext($specialContext);
		}
	}

	/**
	 * Get an absence by ID
	 *
	 * @param int $id Absence ID
	 * @param string $userId User ID (for access control)
	 * @return Absence|null
	 */
	public function getAbsence(int $id, string $userId): ?Absence
	{
		try {
			$absence = $this->absenceMapper->find($id);

			// Check if user has access to this absence
			// Note: Manager/admin access is handled at the controller level
			// Managers use ManagerController methods which check permissions separately
			if ($absence->getUserId() !== $userId) {
				return null;
			}

			return $absence;
		} catch (DoesNotExistException $e) {
			return null;
		}
	}

	/**
	 * Update an absence
	 *
	 * @param int $id Absence ID
	 * @param array $data Update data
	 * @param string $userId User ID performing the update
	 * @return Absence
	 * @throws \Exception
	 */
	public function updateAbsence(int $id, array $data, string $userId): Absence
	{
		$data = $this->scrubClientAuthoredDebitFields($data);
		$lockKey = $this->acquireUserMutationLock($userId);
		$catalogLockHeld = false;
		$monthClosureKeys = [];
		try {
			$catalogLockHeld = $this->acquireSharedCustomTypeCatalogLock($data);
			$absence = $this->getAbsence($id, $userId);
			if (!$absence) {
				throw new \Exception($this->l10n->t('Absence not found'));
			}
			if ($absence->getType() === Absence::TYPE_VACATION
				|| (($data['type'] ?? null) === Absence::TYPE_VACATION)) {
				$this->assertVacationUnitMigrationIdle();
			}
		// Check if absence can be updated — the decision policy owns the
		// decidable status set for owner edits.
		if (!AbsenceDecisionPolicy::allows($absence->getStatus(), AbsenceDecisionPolicy::ACTION_OWNER_EDIT)) {
			throw new \Exception($this->l10n->t('Only pending absences can be updated'));
		}
		$this->assertAbsenceMutable($absence);

		// Keep the stored range: the window set below may differ, and moving
		// coverage OUT of a sealed month falsifies the snapshot as much as
		// writing into one — the in-tx guard must cover both.
		$originalStart = $absence->getStartDate() !== null ? clone $absence->getStartDate() : null;
		$originalEnd = $absence->getEndDate() !== null ? clone $absence->getEndDate() : null;

		$oldData = $absence->getSummary();

		$oldStatus = $absence->getStatus();
		$oldSubstituteId = $absence->getSubstituteUserId();
		$substituteFieldTouched = array_key_exists('substitute_user_id', $data);

		// Update allowed fields (use parseDate for consistent validation)
		if (isset($data['start_date'])) {
			$absence->setStartDate($this->parseDate($data['start_date']));
		}
		if (isset($data['end_date'])) {
			$absence->setEndDate($this->parseDate($data['end_date']));
		}
		if (isset($data['reason'])) {
			$absence->setReason($data['reason']);
		}
		$substituteDroppedForPastDates = false;
		if ($substituteFieldTouched) {
			$submittedSubstituteId = $data['substitute_user_id'] ? (string)$data['substitute_user_id'] : null;
			/* Same forward-looking rule as createAbsence: a Vertretung on an
			 * elapsed range is meaningless and would strand the request in
			 * substitute_pending. Drop it instead of persisting. */
			$todayForSubstitute = $this->nowInStorage();
			$todayForSubstitute->setTime(0, 0, 0);
			if ($submittedSubstituteId !== null && $absence->getEndDate() !== null && $absence->getEndDate() < $todayForSubstitute) {
				$submittedSubstituteId = null;
				$substituteDroppedForPastDates = true;
			}
			$absence->setSubstituteUserId($submittedSubstituteId);
		}

		$this->applyRequestSupplements($absence, $data);

		$startDate = $absence->getStartDate();
		$endDate = $absence->getEndDate();
		if (!$startDate || !$endDate) {
			throw new \Exception($this->l10n->t('Start date and end date are required'));
		}
		$validateData = [
			'type' => $absence->getType(),
			'start_date' => $startDate->format('Y-m-d'),
			'end_date' => $endDate->format('Y-m-d'),
			'reason' => $absence->getReason(),
		];
		if (array_key_exists('substitute_user_id', $data)) {
			$validateData['substitute_user_id'] = $data['substitute_user_id'];
		}
		if (array_key_exists('duration_hours', $data)) {
			$validateData['duration_hours'] = $data['duration_hours'];
		} elseif ($absence->getDurationHours() !== null) {
			$validateData['duration_hours'] = $absence->getDurationHours();
		}

		// Hour-mode lifecycle (NN-04): explicit duration_mode controls the
		// switch. An hour-mode row patched without mode fields keeps its
		// mode — reason-only edits must never morph it into a day row.
		$hourModeInput = array_key_exists('duration_mode', $data) || array_key_exists('duration_minutes', $data);
		if ($hourModeInput) {
			$submittedMode = isset($data['duration_mode']) ? trim((string)$data['duration_mode']) : '';
			if ($submittedMode === Constants::ABSENCE_DURATION_MODE_HOURS) {
				$validateData['duration_mode'] = Constants::ABSENCE_DURATION_MODE_HOURS;
				$validateData['duration_minutes'] = $data['duration_minutes'] ?? $absence->getDurationMinutes();
			}
			// '' → explicit switch back to day mode; duration_minutes without
			// hour mode is rejected downstream as HOURLY_SHAPE_CONFLICT.
		} elseif ($absence->getDurationMode() === Constants::ABSENCE_DURATION_MODE_HOURS) {
			$validateData['duration_mode'] = Constants::ABSENCE_DURATION_MODE_HOURS;
			$validateData['duration_minutes'] = $absence->getDurationMinutes();
		}
		// $fractionTrusted marks a server-REderived day_fraction (stored debit
		// preservation): it bypasses the org opt-in gate — the flag gates new
		// entry UI, not historical truth — but keeps normalize/range/integrity
		// checks. An explicit client day_fraction is never trusted.
		$fractionTrusted = false;
		// Explicit fraction/slot fields flow into the validation payload;
		// absent → stored columns (sealed truth) or legacy days/weight
		// derivation decide what the row really is.
		$shapeInput = AbsenceDayShape::hasShapeInput($data);
		foreach (['day_fraction', 'day_slot', 'start_day_fraction', 'start_day_slot', 'end_day_fraction', 'end_day_slot'] as $shapeKey) {
			if (array_key_exists($shapeKey, $data)) {
				$validateData[$shapeKey] = $data[$shapeKey];
			}
		}
		$datesChanged = $originalStart !== null && $originalEnd !== null
			&& ($originalStart->format('Y-m-d') !== $startDate->format('Y-m-d')
				|| $originalEnd->format('Y-m-d') !== $endDate->format('Y-m-d'));
		$storedShape = $this->entityDayShape($absence);
		if ($shapeInput) {
			// explicit input — validated via $validateData below
		} elseif (!$datesChanged && $storedShape['fractional']) {
			// Stored explicit columns are the trusted shape (EC-18 sealed):
			// feed them back into validation so gate+overlap see real truth.
			if ($storedShape['start_fraction'] < 1.0 - AbsenceDayShape::EPS) {
				$validateData['start_day_fraction'] = (string)$storedShape['start_fraction'];
				if ($storedShape['start_slot'] !== null) {
					$validateData['start_day_slot'] = $storedShape['start_slot'];
				}
				if ($storedShape['single']) {
					$validateData['day_fraction'] = (string)$storedShape['start_fraction'];
				}
			}
			if (!$storedShape['single'] && $storedShape['end_fraction'] < 1.0 - AbsenceDayShape::EPS) {
				$validateData['end_day_fraction'] = (string)$storedShape['end_fraction'];
				if ($storedShape['end_slot'] !== null) {
					$validateData['end_day_slot'] = $storedShape['end_slot'];
				}
			}
			$fractionTrusted = true;
		} elseif (
			$absence->getType() === Absence::TYPE_VACATION
			&& $this->vacationUnitService?->isHoursMode() !== true
			&& $absence->getDays() !== null
			&& !$storedShape['fractional']
		) {
			// Preserve trusted half-day when clients omit day_fraction (reason/substitute-only
			// patches, older mobile APIs). Without this, an absent day_fraction → full day and
			// silently inflates a 0.5 debit to a full working day (Zeus MF-01).
			$storedDays = (float)$absence->getDays();
			$calendarForNewDates = $this->computeWorkingDaysForUser(
				$userId,
				$absence->getStartDate(),
				$absence->getEndDate()
			);
			$probe = new Absence();
			$probe->setStartDate(clone $absence->getStartDate());
			$probe->setEndDate(clone $absence->getEndDate());
			$probe->setDays($storedDays);
			if (
				VacationAllocationService::isTrustedStoredVacationDays($probe, $storedDays, $calendarForNewDates)
				&& abs($storedDays - 0.5) <= 0.011
			) {
				$validateData['day_fraction'] = '0.5';
				$fractionTrusted = true;
			}
		} elseif (
			$absence->getType() !== Absence::TYPE_VACATION
			&& $absence->getDays() !== null
			&& $originalStart !== null
			&& $originalEnd !== null
			&& $originalStart->format('Y-m-d') === $originalEnd->format('Y-m-d')
			&& $startDate->format('Y-m-d') === $endDate->format('Y-m-d')
		) {
			// Non-vacation trusted preservation (AZC-HALF-DAY-NON-VACATION):
			// derive the stored fraction relative to the ORIGINAL single-day
			// weight — never a literal days≈0.5 test, which would both miss
			// 0.25-stored halves (weight-0.5 days) and misread a full-day
			// 0.5-weight debit as a half. A fraction only exists on
			// single-day rows; widening to a multi-day range intentionally
			// recomputes to full schedule weight.
			$storedDays = (float)$absence->getDays();
			$oldWeight = $this->computeWorkingDaysForUser($userId, $originalStart, $originalStart);
			if ($oldWeight > 0.011) {
				$storedFraction = $storedDays / $oldWeight;
				if (abs($storedFraction - 0.5) <= 0.011) {
					$validateData['day_fraction'] = '0.5';
					$fractionTrusted = true;
				}
			}
		}
		$this->validateAbsenceData($validateData, $userId, $id, $absence->getCreatedAt(), [
			'existing_type' => $absence->getType(),
			'trusted_day_fraction' => $fractionTrusted,
		]);

		// Recalculate working days (Mon–Fri minus Feiertage inkl. Firmenfeiertage)
		if ($this->isHourModeRequest($validateData)) {
			$hm = $validateData['duration_minutes'];
			$hourMinutes = is_int($hm) ? $hm : (int)trim((string)$hm);
			$absence->setDurationMode(Constants::ABSENCE_DURATION_MODE_HOURS);
			$absence->setDurationMinutes($hourMinutes);
			$absence->setDurationHours(null);
			$absence->setDays($this->hourModeDaysDebit($userId, $absence->getStartDate(), $hourMinutes));
			$this->applyDayShapeColumns($absence, AbsenceDayShape::full());
		} else {
			$absence->setDurationMode(null);
			$absence->setDurationMinutes(null);
		}
		if ($this->isHourModeRequest($validateData)) {
			// handled above — days carries covered share × schedule weight
		} elseif ($absence->getType() === Absence::TYPE_VACATION) {
			$workingDays = $this->resolveVacationDaysDebit($userId, $absence->getStartDate(), $absence->getEndDate(), $validateData, $fractionTrusted);
			$absence->setDays($workingDays);
			$this->applyVacationDurationHours($absence, $validateData, $workingDays);
		} else {
			$workingDays = $this->resolveNonVacationDaysDebit(
				$userId,
				$absence->getType(),
				$absence->getStartDate(),
				$absence->getEndDate(),
				$validateData,
				$fractionTrusted
			);
			$absence->setDays($workingDays);
		}
		// Shape column lifecycle (slots-boundaries spec): explicit input or a
		// trusted fractional shape re-seals the columns; a date move without
		// input clears them (shape belonged to the old calendar); otherwise
		// stored columns stay untouched.
		if (!$this->isEntitlementDaysBoundType((string)$absence->getType()) && !$this->isHourModeRequest($validateData)) {
			$finalShape = $this->canonicalDayShape($validateData, $absence->getStartDate(), $absence->getEndDate());
			if ($shapeInput || $finalShape['fractional']) {
				$this->applyDayShapeColumns($absence, $finalShape);
			} elseif ($datesChanged) {
				$this->applyDayShapeColumns($absence, AbsenceDayShape::full());
			}
		}
		$absence->setUpdatedAt(new \DateTime());

		// Normalize substitute workflow whenever substitute assignment changes.
		$wasDeclined = $oldStatus === Absence::STATUS_SUBSTITUTE_DECLINED;
		$newSubstituteId = $absence->getSubstituteUserId();
		$substituteChanged = $substituteFieldTouched && $newSubstituteId !== $oldSubstituteId;
		if ($substituteChanged) {
			$absence->setApproverComment(null);
			$absence->setStatus($newSubstituteId ? Absence::STATUS_SUBSTITUTE_PENDING : Absence::STATUS_PENDING);
		}

		$updatedAbsence = null;

		// Month-finalize runs on a disjoint lock domain — hold the
		// month-closure keys exclusive across check→commit (both the stored
		// and the new window; see createAbsence).
		$monthClosureKeys = array_values(array_unique(array_merge(
			$this->monthClosureLockKeys($userId, $originalStart, $originalEnd),
			$this->monthClosureLockKeys($userId, $absence->getStartDate(), $absence->getEndDate())
		)));
		sort($monthClosureKeys);
		$this->acquireMonthClosureLocks($monthClosureKeys);

		$this->db->beginTransaction();
		try {
			$this->absenceMapper->lockUserAbsenceWindow($userId, $absence->getStartDate(), $absence->getEndDate());
			// Re-assert under the month-closure locks (see createAbsence):
			// the new window via the entity, the stored window explicitly
			// when the range moved.
			$this->assertAbsenceMutable($absence);
			if ($this->monthClosureService !== null
				&& $originalStart !== null
				&& $originalEnd !== null
				&& ($originalStart->format('Y-m-d') !== $absence->getStartDate()->format('Y-m-d')
					|| $originalEnd->format('Y-m-d') !== $absence->getEndDate()->format('Y-m-d'))) {
				$this->monthClosureService->assertDateRangeMutable($userId, $originalStart, $originalEnd);
			}
			$overlappingInTx = $this->absenceMapper->findOverlapping($userId, $absence->getStartDate(), $absence->getEndDate(), $id);
			$this->assertNoCoverageConflict(
				$userId, $absence->getStartDate(), $absence->getEndDate(),
				$this->entityDayShapeForCoverage($userId, $absence), $overlappingInTx, (string)$absence->getType()
			);

			$this->specialEntitlementService?->syncForUpdatedAbsence($absence, $validateData, $oldData, $userId);
			$updatedAbsence = $this->absenceMapper->update($absence);

			$this->auditLogMapper->logAction(
				$userId,
				'absence_updated',
				'absence',
				$updatedAbsence->getId(),
				$oldData,
				$updatedAbsence->getSummary()
			);
			if ($substituteDroppedForPastDates) {
				$dropSummary = $updatedAbsence->getSummary();
				// Same mandate flag as the create path — a waived mandate must
				// be distinguishable from a substitute that was never required.
				$dropSummary['mandate_waived'] = $this->typeRequiresSubstitute((string)$updatedAbsence->getType());
				$this->auditLogMapper->logAction(
					$userId,
					'absence_substitute_dropped_past_dates',
					'absence',
					$updatedAbsence->getId(),
					$oldData,
					$dropSummary,
					$userId
				);
			}

			$this->invalidateVacationStatsAfterCommit($updatedAbsence->getUserId());

			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}

		// Side effects after commit
		if ($substituteChanged && $newSubstituteId && $this->notificationService) {
			$startDate = $updatedAbsence->getStartDate();
			$endDate = $updatedAbsence->getEndDate();
			$this->notificationService->notifySubstitutionRequest(
				$newSubstituteId,
				$updatedAbsence->getUserId(),
				[
					'id' => $updatedAbsence->getId(),
					'type' => $updatedAbsence->getType(),
					'start_date' => $startDate ? $startDate->format('Y-m-d') : null,
					'end_date' => $endDate ? $endDate->format('Y-m-d') : null,
					'days' => $updatedAbsence->getDays(),
				]
			);
		}
		if ($substituteChanged && $newSubstituteId && $this->absenceNotificationMailService) {
			$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendSubstitutionRequestToSubstitute($updatedAbsence));
			$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification($updatedAbsence, 'request_created', $userId));
		}

			return $updatedAbsence;
		} finally {
			$this->releaseMonthClosureLocks($monthClosureKeys);
			$this->releaseSharedCustomTypeCatalogLock($catalogLockHeld);
			$this->releaseUserMutationLock($lockKey);
		}
	}

	/**
	 * Delete an absence
	 *
	 * @param int $id Absence ID
	 * @param string $userId User ID performing the deletion
	 * @throws \Exception
	 */
	public function deleteAbsence(int $id, string $userId): void
	{
		$absence = $this->getAbsence($id, $userId);
		if (!$absence) {
			throw new \Exception($this->l10n->t('Absence not found'));
		}

		$lockKey = $this->acquireUserMutationLock($absence->getUserId());
		$monthClosureKeys = [];
		try {
			// Re-read under lock so concurrent approve cannot race a delete.
			$absence = $this->absenceMapper->find($id);
			if ($absence->getUserId() !== $userId) {
				throw new \Exception($this->l10n->t('Absence not found'));
			}
			// Check if absence can be deleted — the decision policy owns the
			// decidable status set for owner cancel/delete.
			if (!AbsenceDecisionPolicy::allows($absence->getStatus(), AbsenceDecisionPolicy::ACTION_OWNER_CANCEL)) {
				throw new \Exception($this->l10n->t('Only pending absences can be deleted'));
			}
			$this->assertAbsenceMutable($absence);

			// Month-finalize runs on a disjoint lock domain — hold the
			// month-closure keys exclusive across check→commit (see createAbsence).
			$monthClosureKeys = $this->monthClosureLockKeys($absence->getUserId(), $absence->getStartDate(), $absence->getEndDate());
			$this->acquireMonthClosureLocks($monthClosureKeys);

			$this->db->beginTransaction();
			try {
				// Re-assert under the month-closure locks.
				$this->assertAbsenceMutable($absence);
				$this->specialEntitlementService?->releaseForAbsence($absence, $userId);
				$this->absenceMapper->delete($absence);

				$this->auditLogMapper->logAction(
					$userId,
					'absence_deleted',
					'absence',
					$id,
					$absence->getSummary(),
					null
				);

				$this->invalidateVacationStatsAfterCommit($absence->getUserId());

				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
		} finally {
			$this->releaseMonthClosureLocks($monthClosureKeys);
			$this->releaseUserMutationLock($lockKey);
		}
	}

	/**
	 * Cancel an existing absence.
	 *
	 * Security / business rules:
	 * - Only the owner can cancel their own absences (enforced via getAbsence()).
	 * - Cancellation is only allowed if the absence has not started yet
	 *   (start date strictly greater than today, in server timezone).
	 * - Only absences in one of the "active" states can be cancelled:
	 *   pending, substitute_pending, or approved — the policy's
	 *   `owner_cancel_booked` decidable set (deny codes: `already_decided`,
	 *   `not_cancellable`, `unknown_status`).
	 *
	 * We keep the record (status = cancelled) for auditability instead of
	 * deleting it, so reports and logs remain consistent.
	 *
	 * @param int $id Absence ID
	 * @param string $userId User ID performing the cancellation
	 * @return Absence
	 * @throws \Exception
	 */
	public function cancelAbsence(int $id, string $userId): Absence
	{
		$absence = $this->getAbsence($id, $userId);
		if (!$absence) {
			throw new DoesNotExistException($this->l10n->t('Absence not found'));
		}

		$lockKey = $this->acquireUserMutationLock($absence->getUserId());
		$monthClosureKeys = [];
		$updatedAbsence = null;
		try {
			$absence = $this->absenceMapper->find($id);
			if ($absence->getUserId() !== $userId) {
				throw new DoesNotExistException($this->l10n->t('Absence not found'));
			}
			if ($absence->getType() === Absence::TYPE_VACATION) {
				$this->assertVacationUnitMigrationIdle();
			}
			$status = $absence->getStatus();
			if (!AbsenceDecisionPolicy::allows($status, AbsenceDecisionPolicy::ACTION_OWNER_CANCEL_BOOKED)) {
				throw new \Exception(AbsenceDecisionPolicy::denyCode($status, AbsenceDecisionPolicy::ACTION_OWNER_CANCEL_BOOKED));
			}

			$startDate = $absence->getStartDate();
			if (!$startDate) {
				throw new \Exception($this->l10n->t('Start date is missing for this absence.'));
			}

			$today = $this->todayDateInStorage();
			// Only allow cancellation before the first day of the absence
			if ($startDate <= $today) {
				throw new \Exception($this->l10n->t('You can only cancel absences that have not started yet.'));
			}
			$this->assertAbsenceMutable($absence);

			// Month-finalize runs on a disjoint lock domain — hold the
			// month-closure keys exclusive across check→commit (see createAbsence).
			$monthClosureKeys = $this->monthClosureLockKeys($absence->getUserId(), $absence->getStartDate(), $absence->getEndDate());
			$this->acquireMonthClosureLocks($monthClosureKeys);

			$oldData = $absence->getSummary();

			$absence->setStatus(Absence::STATUS_CANCELLED);
			$absence->setUpdatedAt($this->nowInStorage());

			$this->db->beginTransaction();
			try {
				// Re-assert under the month-closure locks.
				$this->assertAbsenceMutable($absence);
				$updatedAbsence = $this->absenceMapper->update($absence);
				$this->specialEntitlementService?->releaseForAbsence($updatedAbsence, $userId);

				$this->auditLogMapper->logAction(
					$userId,
					'absence_cancelled',
					'absence',
					$updatedAbsence->getId(),
					$oldData,
					$updatedAbsence->getSummary()
				);

				$this->invalidateVacationStatsAfterCommit($updatedAbsence->getUserId());

				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
		} finally {
			$this->releaseMonthClosureLocks($monthClosureKeys);
			$this->releaseUserMutationLock($lockKey);
		}

		if ($this->absenceNotificationMailService) {
			$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification($updatedAbsence, 'employee_cancelled', $userId));
		}

		return $updatedAbsence;
	}

	/**
	 * Shorten an approved absence (early return).
	 *
	 * Security / business rules:
	 * - Only the owner can shorten their own absences (enforced via getAbsence()).
	 * - Only approved absences can be shortened.
	 * - The absence must have started (start_date <= today) but not yet ended
	 *   (end_date > today), i.e. the employee is currently in the absence period.
	 * - The new end date must be strictly earlier than the original end date.
	 * - The new end date must be >= start date.
	 *
	 * Recalculates working days for the new range and logs the change for audit.
	 *
	 * @param int $id Absence ID
	 * @param string $userId User ID performing the change
	 * @param string $newEndDate New end date (Y-m-d or d.m.Y)
	 * @return Absence
	 * @throws \Exception
	 */
	public function shortenAbsence(int $id, string $userId, string $newEndDate): Absence
	{
		$absence = $this->getAbsence($id, $userId);
		if (!$absence) {
			throw new DoesNotExistException($this->l10n->t('Absence not found'));
		}

		$lockKey = $this->acquireUserMutationLock($absence->getUserId());
		$monthClosureKeys = [];
		$updatedAbsence = null;
		try {
			$absence = $this->absenceMapper->find($id);
			if ($absence->getUserId() !== $userId) {
				throw new DoesNotExistException($this->l10n->t('Absence not found'));
			}
			if ($absence->getType() === Absence::TYPE_VACATION) {
				$this->assertVacationUnitMigrationIdle();
			}
			if ($absence->getStatus() !== Absence::STATUS_APPROVED) {
				throw new \Exception($this->l10n->t('Only approved absences can be shortened.'));
			}

			$startDate = $absence->getStartDate();
			$originalEndDate = $absence->getEndDate();
			if (!$startDate || !$originalEndDate) {
				throw new \Exception($this->l10n->t('Start date or end date is missing for this absence.'));
			}
			$this->assertAbsenceMutable($absence);

			// Calendar-date comparison (Y-m-d), matching the flag semantics in
			// ownerAbsenceActionFlags/managerAbsenceActionFlags — instant
			// comparison against the storage-TZ midnight would skew by up to a
			// day on hosts whose PHP default TZ differs from the org TZ.
			$todayYmd = $this->todayDateInStorage()->format('Y-m-d');
			if ($startDate->format('Y-m-d') > $todayYmd) {
				throw new \Exception($this->l10n->t('You can only shorten absences that have already started.'));
			}
			if ($originalEndDate->format('Y-m-d') <= $todayYmd) {
				throw new \Exception($this->l10n->t('This absence has already ended. It cannot be shortened.'));
			}

			$newEnd = $this->parseDate($newEndDate);
			$newEnd->setTime(0, 0, 0);

			if ($this->monthClosureService !== null) {
				$newEndWithDayEnd = clone $newEnd;
				$newEndWithDayEnd->setTime(23, 59, 59);
				$this->monthClosureService->assertDateRangeMutable($userId, $startDate, $newEndWithDayEnd);
			}

			if ($newEnd < $startDate) {
				throw new \Exception($this->l10n->t('The new end date cannot be before the start date.'));
			}
			if ($newEnd >= $originalEndDate) {
				throw new \Exception($this->l10n->t('The new end date must be earlier than the original end date.'));
			}

			$oldData = $absence->getSummary();

			// Shape lifecycle on shorten (EC-13 + slots-boundaries): see
			// applyShortenedRangeShape — boundary halves belong to concrete
			// calendar days and can never drift from the debit.
			$workingDays = $this->applyShortenedRangeShape($absence, $userId, $newEnd);
			if ($absence->getType() === Absence::TYPE_VACATION && $workingDays < 0.01) {
				throw new \Exception($this->l10n->t(
					'Vacation must include at least one working day. The selected period contains only weekends or public holidays.'
				));
			}
			$absence->setDays($workingDays);
			if ($absence->getType() === Absence::TYPE_VACATION && $this->vacationUnitService?->isHoursMode()) {
				$this->recomputeVacationHoursAfterShorten(
					$absence,
					$originalEndDate,
					$oldData,
					$workingDays
				);
			}
			$absence->setUpdatedAt($this->nowInStorage());

			// Month-finalize runs on a disjoint lock domain — the stored
			// range covers the shortened window (newEnd ⊆ [start, origEnd]).
			$monthClosureKeys = $this->monthClosureLockKeys($absence->getUserId(), $startDate, $originalEndDate);
			$this->acquireMonthClosureLocks($monthClosureKeys);

			$this->db->beginTransaction();
			try {
				// Re-assert under the month-closure locks: the new window
				// via the entity, the stored window explicitly.
				$this->assertAbsenceMutable($absence);
				if ($this->monthClosureService !== null) {
					$this->monthClosureService->assertDateRangeMutable($userId, $startDate, $originalEndDate);
				}
				$updatedAbsence = $this->absenceMapper->update($absence);
				$this->specialEntitlementService?->adjustConsumedAbsence(
					$updatedAbsence,
					['end_date' => $newEnd->format('Y-m-d')],
					$oldData,
					$userId
				);

				$this->auditLogMapper->logAction(
					$userId,
					'absence_shortened',
					'absence',
					$updatedAbsence->getId(),
					$oldData,
					$updatedAbsence->getSummary()
				);

				$this->invalidateVacationStatsAfterCommit($updatedAbsence->getUserId());

				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
		} finally {
			$this->releaseMonthClosureLocks($monthClosureKeys);
			$this->releaseUserMutationLock($lockKey);
		}

		if ($this->absenceNotificationMailService) {
			$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification($updatedAbsence, 'employee_shortened', $userId));
		}

		return $updatedAbsence;
	}

	/**
	 * Approve an absence request
	 *
	 * @param int $id Absence ID
	 * @param string $approverId User ID of the approver
	 * @param string|null $comment Approval comment
	 * @return Absence
	 * @throws \Exception
	 */
	public function approveAbsence(int $id, string $approverId, ?string $comment = null): Absence
	{
		$lockAbsence = $this->absenceMapper->find($id);
		try {
			$lockKey = $this->acquireUserMutationLock($lockAbsence->getUserId());
		} catch (AbsenceMutationBusyException $e) {
			throw new ConcurrentDecisionException(
				$this->l10n->t('This absence was already decided by another manager.')
			);
		}
		$monthClosureKeys = [];
		$updatedAbsence = null;
		try {
			if ($lockAbsence->getType() === Absence::TYPE_VACATION) {
				$this->assertVacationUnitMigrationIdle();
			}
			// Re-read under the mutation lock — the pre-lock find may be
			// stale — then hold the month-closure keys exclusive across
			// check→commit (see createAbsence).
			$lockFresh = $this->absenceMapper->find($id);
			$monthClosureKeys = $this->monthClosureLockKeys($lockFresh->getUserId(), $lockFresh->getStartDate(), $lockFresh->getEndDate());
			$this->acquireMonthClosureLocks($monthClosureKeys);

			$this->db->beginTransaction();
			$absence = $this->absenceMapper->find($id);
			if (!$absence) {
				throw new \Exception($this->l10n->t('Absence not found'));
			}
			$decisionStatus = $absence->getStatus();
			if (!AbsenceDecisionPolicy::allows($decisionStatus, AbsenceDecisionPolicy::ACTION_MANAGER_APPROVE)) {
				if (AbsenceDecisionPolicy::denyCode($decisionStatus, AbsenceDecisionPolicy::ACTION_MANAGER_APPROVE) === AbsenceDecisionPolicy::DENY_UNKNOWN_STATUS) {
					throw new BusinessRuleException(
						$this->l10n->t('This absence is in an unexpected state.'),
						AbsenceDecisionPolicy::DENY_UNKNOWN_STATUS
					);
				}
				throw new ConcurrentDecisionException(
					$this->l10n->t('This absence was already decided by another manager.')
				);
			}
			/* An in-scope manager may decide a substitute-pending request
			 * directly — the substitute stage is a coverage acknowledgement,
			 * not a compliance signature, and without this exit a non-responding
			 * substitute deadlocks the request. The bypass is audit-logged. */
			$substituteStageSkipped = AbsenceDecisionPolicy::skipsSubstituteStage($decisionStatus, AbsenceDecisionPolicy::ACTION_MANAGER_APPROVE);
			// Re-assert under the month-closure locks.
			$this->assertAbsenceMutable($absence);

			// §9.3/AC-13: approval validates the same hour-mode rules as
			// creation/edit — the policy may have been disabled or the plan
			// may have shrunk below M since the request was filed.
			if ($this->isHourModeAbsence($absence)) {
				$hourType = (string)$absence->getType();
				$policy = $this->workforcePolicyService ?? \OCP\Server::get(WorkforcePolicyService::class);
				if (!$policy->isHourlyAbsenceTypeEnabled($hourType)) {
					throw new BusinessRuleException(
						$this->l10n->t('Your organization has not enabled hour requests for this absence type.'),
						WorkforcePolicyService::ERROR_DISABLED
					);
				}
				$sd = $absence->getStartDate();
				$hourPlannedMin = $sd !== null ? $this->plannedMinutesForDay($absence->getUserId(), $sd) : 0;
				if ($hourPlannedMin <= 0 || (int)$absence->getDurationMinutes() > $hourPlannedMin) {
					throw new BusinessRuleException(
						$this->l10n->t('Enter a whole number of minutes between 1 and the planned net working time.'),
						'HOURLY_DURATION_INVALID'
					);
				}
			}

			if ($absence->getType() === Absence::TYPE_VACATION) {
				$sd = $absence->getStartDate();
				$ed = $absence->getEndDate();
				if ($sd && $ed) {
					$this->lockVacationApprovalScope($absence->getUserId(), $sd, $ed);
				}
			}

			$oldData = $absence->getSummary();
			$absence->setStatus(Absence::STATUS_APPROVED);
			$absence->setApproverComment($comment);
			$absence->setApprovedBy(null);
			$absence->setApprovedByUserId($approverId);
			$absence->setApprovedAt(new \DateTime());
			$absence->setUpdatedAt(new \DateTime());

			if ($absence->getType() === Absence::TYPE_VACATION) {
				$sd = $absence->getStartDate();
				$ed = $absence->getEndDate();
				if ($sd && $ed) {
					$this->assertVacationAllocationForRequest(
						$absence->getUserId(),
						$sd,
						$ed,
						null,
						$absence->getCreatedAt(),
						$absence->getDurationHours() !== null ? (float)$absence->getDurationHours() : null,
						$absence->getDays() !== null ? (float)$absence->getDays() : null
					);
				}
			}

			$updatedAbsence = $this->absenceMapper->update($absence);
			$this->specialEntitlementService?->consumeForAbsence($updatedAbsence, $approverId);

			$this->auditLogMapper->logAction(
				$updatedAbsence->getUserId(),
				'absence_approved',
				'absence',
				$updatedAbsence->getId(),
				$oldData,
				$updatedAbsence->getSummary(),
				$approverId
			);
			if ($substituteStageSkipped) {
				$this->auditLogMapper->logAction(
					$updatedAbsence->getUserId(),
					'absence_substitute_stage_skipped',
					'absence',
					$updatedAbsence->getId(),
					$oldData,
					$updatedAbsence->getSummary(),
					$approverId
				);
			}

			$this->invalidateVacationStatsAfterCommit($updatedAbsence->getUserId());

			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		} finally {
			$this->releaseMonthClosureLocks($monthClosureKeys);
			$this->releaseUserMutationLock($lockKey);
		}

		// Side effects after commit
		if ($this->notificationService) {
			$this->notificationService->notifyAbsenceApproved(
				$updatedAbsence->getUserId(),
				$this->buildAbsenceNotificationData($updatedAbsence)
			);
		}

		if ($this->absenceIcalMailService) {
			$this->runPostCommitEffect(fn () => $this->absenceIcalMailService?->sendIcalForApprovedAbsence($updatedAbsence));
		}
		if ($this->absenceNotificationMailService) {
			$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification($updatedAbsence, 'manager_approved', $approverId));
		}

		return $updatedAbsence;
	}

	/**
	 * Reject an absence request
	 *
	 * @param int $id Absence ID
	 * @param string $approverId User ID of the approver
	 * @param string|null $comment Rejection comment
	 * @return Absence
	 * @throws \Exception
	 */
	public function rejectAbsence(int $id, string $approverId, ?string $comment = null): Absence
	{
		$lockAbsence = $this->absenceMapper->find($id);
		try {
			$lockKey = $this->acquireUserMutationLock($lockAbsence->getUserId());
		} catch (AbsenceMutationBusyException $e) {
			throw new ConcurrentDecisionException(
				$this->l10n->t('This absence was already decided by another manager.')
			);
		}
		$monthClosureKeys = [];
		$updatedAbsence = null;
		try {
			if ($lockAbsence->getType() === Absence::TYPE_VACATION) {
				$this->assertVacationUnitMigrationIdle();
			}
			// Re-read under the mutation lock — the pre-lock find may be
			// stale — then hold the month-closure keys exclusive across
			// check→commit (see createAbsence).
			$lockFresh = $this->absenceMapper->find($id);
			$monthClosureKeys = $this->monthClosureLockKeys($lockFresh->getUserId(), $lockFresh->getStartDate(), $lockFresh->getEndDate());
			$this->acquireMonthClosureLocks($monthClosureKeys);

			$this->db->beginTransaction();
			$absence = $this->absenceMapper->find($id);
			if (!$absence) {
				throw new \Exception($this->l10n->t('Absence not found'));
			}
			$decisionStatus = $absence->getStatus();
			if (!AbsenceDecisionPolicy::allows($decisionStatus, AbsenceDecisionPolicy::ACTION_MANAGER_REJECT)) {
				if (AbsenceDecisionPolicy::denyCode($decisionStatus, AbsenceDecisionPolicy::ACTION_MANAGER_REJECT) === AbsenceDecisionPolicy::DENY_UNKNOWN_STATUS) {
					throw new BusinessRuleException(
						$this->l10n->t('This absence is in an unexpected state.'),
						AbsenceDecisionPolicy::DENY_UNKNOWN_STATUS
					);
				}
				throw new ConcurrentDecisionException(
					$this->l10n->t('This absence was already decided by another manager.')
				);
			}
			// Same manager bypass as approveAbsence — audit-logged below.
			$substituteStageSkipped = AbsenceDecisionPolicy::skipsSubstituteStage($decisionStatus, AbsenceDecisionPolicy::ACTION_MANAGER_REJECT);
			// Re-assert under the month-closure locks.
			$this->assertAbsenceMutable($absence);

			$oldData = $absence->getSummary();
			$absence->setStatus(Absence::STATUS_REJECTED);
			$absence->setApproverComment($comment);
			$absence->setApprovedBy(null);
			$absence->setApprovedByUserId($approverId);
			$absence->setApprovedAt(new \DateTime());
			$absence->setUpdatedAt(new \DateTime());

			$updatedAbsence = $this->absenceMapper->update($absence);
			$this->specialEntitlementService?->releaseForAbsence($updatedAbsence, $approverId);

			$this->auditLogMapper->logAction(
				$updatedAbsence->getUserId(),
				'absence_rejected',
				'absence',
				$updatedAbsence->getId(),
				$oldData,
				$updatedAbsence->getSummary(),
				$approverId
			);
			if ($substituteStageSkipped) {
				$this->auditLogMapper->logAction(
					$updatedAbsence->getUserId(),
					'absence_substitute_stage_skipped',
					'absence',
					$updatedAbsence->getId(),
					$oldData,
					$updatedAbsence->getSummary(),
					$approverId
				);
			}

			$this->invalidateVacationStatsAfterCommit($updatedAbsence->getUserId());

			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		} finally {
			$this->releaseMonthClosureLocks($monthClosureKeys);
			$this->releaseUserMutationLock($lockKey);
		}

		// Side effect after commit
		if ($this->notificationService) {
			$startDate = $updatedAbsence->getStartDate();
			$endDate = $updatedAbsence->getEndDate();
			$this->notificationService->notifyAbsenceRejected($updatedAbsence->getUserId(), [
				'id' => $updatedAbsence->getId(),
				'type' => $updatedAbsence->getType(),
				'start_date' => $startDate ? $startDate->format('Y-m-d') : null,
				'end_date' => $endDate ? $endDate->format('Y-m-d') : null,
				'days' => $updatedAbsence->getDays()
			], $comment);
		}
		if ($this->absenceNotificationMailService) {
			$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification($updatedAbsence, 'manager_rejected', $approverId));
		}
		return $updatedAbsence;
	}

	/**
	 * Serialize vacation approval calculations for one employee by locking overlapping vacation rows.
	 *
	 * Scope follows vacation-year windows (calendar years or hire-anniversary windows)
	 * that overlap the request — never blind calendar Jan–Dec when anniversary mode is on,
	 * so two approvals in the same hire year cannot slip past non-overlapping year locks.
	 *
	 * For MySQL/PostgreSQL/Oracle we issue a `SELECT ... FOR UPDATE` over approved+pending vacation
	 * rows in that scope. SQLite does not support row-level `FOR UPDATE`; transaction semantics remain best-effort there.
	 */
	private function lockVacationApprovalScope(string $userId, \DateTimeInterface $startDate, \DateTimeInterface $endDate): void
	{
		$platform = $this->db->getDatabaseProvider();
		if (!in_array($platform, [IDBConnection::PLATFORM_MYSQL, IDBConnection::PLATFORM_POSTGRES, IDBConnection::PLATFORM_ORACLE], true)) {
			return;
		}

		$windows = $this->vacationYearWindowResolver->windowsOverlappingRange($userId, $startDate, $endDate);
		if ($windows === []) {
			$startYear = (int)$startDate->format('Y');
			$endYear = (int)$endDate->format('Y');
			$scopeStart = new \DateTime(sprintf('%04d-01-01', min($startYear, $endYear)));
			$scopeEnd = new \DateTime(sprintf('%04d-12-31', max($startYear, $endYear)));
		} else {
			$scopeStart = null;
			$scopeEnd = null;
			foreach ($windows as $window) {
				$wStart = \DateTime::createFromImmutable($window->startInclusive);
				$wEnd = \DateTime::createFromImmutable($window->lastInclusiveDay());
				if ($scopeStart === null || $wStart < $scopeStart) {
					$scopeStart = $wStart;
				}
				if ($scopeEnd === null || $wEnd > $scopeEnd) {
					$scopeEnd = $wEnd;
				}
			}
			/** @var \DateTime $scopeStart */
			/** @var \DateTime $scopeEnd */
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from('at_absences')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter(Absence::TYPE_VACATION, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter([Absence::STATUS_APPROVED, Absence::STATUS_PENDING], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->lte('start_date', $qb->createNamedParameter($scopeEnd->format('Y-m-d'), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->gte('end_date', $qb->createNamedParameter($scopeStart->format('Y-m-d'), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR)))
			->orderBy('id', 'ASC');

		$sql = $qb->getSQL() . ' FOR UPDATE';
		$result = $this->db->executeQuery($sql, $qb->getParameters(), $qb->getParameterTypes());
		$result->fetchAll();
		$result->closeCursor();
	}

	/**
	 * Approve absence by substitute (Vertretungs-Freigabe)
	 * Transitions status from substitute_pending to pending (ready for manager approval)
	 *
	 * @param int $id Absence ID
	 * @param string $substituteUserId User ID of the substitute (must match absence.substitute_user_id)
	 * @return Absence
	 * @throws \Exception
	 */
	public function approveBySubstitute(int $id, string $substituteUserId): Absence
	{
		$absence = $this->absenceMapper->find($id);
		if (!$absence) {
			throw new \Exception($this->l10n->t('Absence not found'));
		}
		$lockKey = $this->acquireUserMutationLock($absence->getUserId());
		$monthClosureKeys = [];
		try {
			$absence = $this->absenceMapper->find($id);
			if (!$absence) {
				throw new \Exception($this->l10n->t('Absence not found'));
			}
			if ($absence->getType() === Absence::TYPE_VACATION) {
				$this->assertVacationUnitMigrationIdle();
			}
		// Designated-substitute check BEFORE the status check: a non-designated
		// caller must not learn whether the absence exists at all — collapse to
		// the same not-found shape as a missing id (existence oracle).
		$actualSubstitute = $absence->getSubstituteUserId();
		if ($actualSubstitute === null || $actualSubstitute !== $substituteUserId) {
			throw new DoesNotExistException($this->l10n->t('Absence not found'));
		}
		if (!AbsenceDecisionPolicy::allows($absence->getStatus(), AbsenceDecisionPolicy::ACTION_SUBSTITUTE_APPROVE)) {
			throw new \Exception(AbsenceDecisionPolicy::denyCode($absence->getStatus(), AbsenceDecisionPolicy::ACTION_SUBSTITUTE_APPROVE));
		}
		$this->assertAbsenceMutable($absence);

		// Month-finalize runs on a disjoint lock domain — hold the
		// month-closure keys exclusive across check→commit (see createAbsence).
		$monthClosureKeys = $this->monthClosureLockKeys($absence->getUserId(), $absence->getStartDate(), $absence->getEndDate());
		$this->acquireMonthClosureLocks($monthClosureKeys);

		$oldData = $absence->getSummary();
		$absence->setStatus(Absence::STATUS_PENDING);
		$absence->setUpdatedAt(new \DateTime());

		$updatedAbsence = null;
		$wasAutoApproved = false;

		$this->db->beginTransaction();
		try {
			// Re-assert under the month-closure locks.
			$this->assertAbsenceMutable($absence);
			$updatedAbsence = $this->absenceMapper->update($absence);

			$this->auditLogMapper->logAction(
				$updatedAbsence->getUserId(),
				'absence_substitute_approved',
				'absence',
				$updatedAbsence->getId(),
				$oldData,
				$updatedAbsence->getSummary(),
				$substituteUserId
			);

			// When no assignable manager: auto-approve immediately (DB work only; notifications after commit)
			if (!$this->teamResolver->hasAssignableManagerForEmployee($absence->getUserId())) {
				$updatedAbsence = $this->doAutoApproveDbWork($updatedAbsence);
				$this->specialEntitlementService?->consumeForAbsence($updatedAbsence, 'system');
				$wasAutoApproved = true;
			}

			$this->invalidateVacationStatsAfterCommit($updatedAbsence->getUserId());

			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}

		// Side effects after commit
		if ($wasAutoApproved) {
			if ($this->notificationService) {
				$this->notificationService->notifyAbsenceApproved(
					$updatedAbsence->getUserId(),
					$this->buildAbsenceNotificationData($updatedAbsence)
				);
			}
			if ($this->absenceIcalMailService) {
				$this->runPostCommitEffect(fn () => $this->absenceIcalMailService?->sendIcalForApprovedAbsence($updatedAbsence));
			}
			if ($this->absenceNotificationMailService) {
				$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification($updatedAbsence, 'substitute_approved', $substituteUserId));
				$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification($updatedAbsence, 'manager_approved', $substituteUserId));
			}
		} else {
			// Employee has manager: notify about substitute approval and that manager approval is pending
			if ($this->notificationService) {
				$startDate = $updatedAbsence->getStartDate();
				$endDate = $updatedAbsence->getEndDate();
				$this->notificationService->notifySubstituteApproved(
					$updatedAbsence->getUserId(),
					$substituteUserId,
					[
						'id' => $updatedAbsence->getId(),
						'type' => $updatedAbsence->getType(),
						'start_date' => $startDate ? $startDate->format('Y-m-d') : null,
						'end_date' => $endDate ? $endDate->format('Y-m-d') : null,
						'days' => $updatedAbsence->getDays()
					]
				);
			}

			if ($this->absenceNotificationMailService) {
				$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendSubstituteApprovedToEmployee($updatedAbsence));
				$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendSubstituteApprovedToManagers($updatedAbsence));
				$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification($updatedAbsence, 'substitute_approved', $substituteUserId));
			}

			if ($this->absenceIcalMailService) {
				$this->runPostCommitEffect(fn () => $this->absenceIcalMailService?->sendIcalToSubstituteOnSubstitutionApproval($updatedAbsence));
			}
		}
			return $updatedAbsence;
		} finally {
			$this->releaseMonthClosureLocks($monthClosureKeys);
			$this->releaseUserMutationLock($lockKey);
		}
	}

	/**
	 * Decline absence by substitute
	 * Transitions status to substitute_declined
	 *
	 * @param int $id Absence ID
	 * @param string $substituteUserId User ID of the substitute
	 * @param string|null $comment Optional comment for the employee
	 * @return Absence
	 * @throws \Exception
	 */
	public function declineBySubstitute(int $id, string $substituteUserId, ?string $comment = null): Absence
	{
		$absence = $this->absenceMapper->find($id);
		if (!$absence) {
			throw new \Exception($this->l10n->t('Absence not found'));
		}
		$lockKey = $this->acquireUserMutationLock($absence->getUserId());
		$monthClosureKeys = [];
		try {
			$absence = $this->absenceMapper->find($id);
			if (!$absence) {
				throw new \Exception($this->l10n->t('Absence not found'));
			}
			if ($absence->getType() === Absence::TYPE_VACATION) {
				$this->assertVacationUnitMigrationIdle();
			}
		// Designated-substitute check BEFORE the status check: a non-designated
		// caller must not learn whether the absence exists at all — collapse to
		// the same not-found shape as a missing id (existence oracle).
		$actualSubstitute = $absence->getSubstituteUserId();
		if ($actualSubstitute === null || $actualSubstitute !== $substituteUserId) {
			throw new DoesNotExistException($this->l10n->t('Absence not found'));
		}
		if (!AbsenceDecisionPolicy::allows($absence->getStatus(), AbsenceDecisionPolicy::ACTION_SUBSTITUTE_DECLINE)) {
			throw new \Exception(AbsenceDecisionPolicy::denyCode($absence->getStatus(), AbsenceDecisionPolicy::ACTION_SUBSTITUTE_DECLINE));
		}
		$this->assertAbsenceMutable($absence);

		// Month-finalize runs on a disjoint lock domain — hold the
		// month-closure keys exclusive across check→commit (see createAbsence).
		$monthClosureKeys = $this->monthClosureLockKeys($absence->getUserId(), $absence->getStartDate(), $absence->getEndDate());
		$this->acquireMonthClosureLocks($monthClosureKeys);

		$oldData = $absence->getSummary();
		$absence->setStatus(Absence::STATUS_SUBSTITUTE_DECLINED);
		$absence->setApproverComment($comment);
		$absence->setUpdatedAt(new \DateTime());

		$updatedAbsence = null;

		$this->db->beginTransaction();
		try {
			// Re-assert under the month-closure locks.
			$this->assertAbsenceMutable($absence);
			$updatedAbsence = $this->absenceMapper->update($absence);

			$this->auditLogMapper->logAction(
				$updatedAbsence->getUserId(),
				'absence_substitute_declined',
				'absence',
				$updatedAbsence->getId(),
				$oldData,
				$updatedAbsence->getSummary(),
				$substituteUserId
			);

			$this->invalidateVacationStatsAfterCommit($updatedAbsence->getUserId());

			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}

		// Side effect after commit
		if ($this->notificationService) {
			$startDate = $updatedAbsence->getStartDate();
			$endDate = $updatedAbsence->getEndDate();
			$this->notificationService->notifySubstituteDeclined(
				$updatedAbsence->getUserId(),
				$substituteUserId,
				[
					'id' => $updatedAbsence->getId(),
					'type' => $updatedAbsence->getType(),
					'start_date' => $startDate ? $startDate->format('Y-m-d') : null,
					'end_date' => $endDate ? $endDate->format('Y-m-d') : null,
					'days' => $updatedAbsence->getDays()
				],
				$comment
			);
		}
		if ($this->absenceNotificationMailService) {
			$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification($updatedAbsence, 'substitute_declined', $substituteUserId));
		}
			return $updatedAbsence;
		} finally {
			$this->releaseMonthClosureLocks($monthClosureKeys);
			$this->releaseUserMutationLock($lockKey);
		}
	}

	private function acquireUserMutationLock(string $userId): string
	{
		$key = DbLockKeys::absenceUser($userId);
		try {
			DbLockGuard::acquire($this->lockingProvider, $key, ILockingProvider::LOCK_EXCLUSIVE, 'Absence workflow lock for user ' . $userId);
		} catch (\OCP\Lock\LockedException $e) {
			throw new AbsenceMutationBusyException(
				$this->l10n->t('Another absence change is in progress on this account. Please wait a moment and try again.')
			);
		}
		return $key;
	}

	/**
	 * Month-closure lock keys (month_closure tier — always LAST in
	 * {@see DbLockKeys::ORDER}) for every calendar month a [start..end]
	 * window touches. Absence writers hold them LOCK_EXCLUSIVE for the
	 * whole check→commit window so finalizeMonth/reopenMonth — which take
	 * the same keys exclusive — can never interleave between the mutable
	 * assert and the write commit. Same contract as
	 * {@see BusinessTripService::closureLockKeys()}; exclusive rather than
	 * shared because a mutation and a seal are never compatible anyway.
	 *
	 * @return list<string>
	 */
	private function monthClosureLockKeys(string $userId, ?\DateTimeInterface $start, ?\DateTimeInterface $end): array
	{
		if ($this->monthClosureService === null || $start === null || $end === null) {
			return [];
		}
		$startDay = new \DateTime($start->format('Y-m-d'));
		$endDay = new \DateTime($end->format('Y-m-d'));
		$endDay->setTime(23, 59, 59);
		$keys = [];
		foreach ($this->monthClosureService->monthsOverlappingRange($startDay, $endDay) as [$y, $m]) {
			$keys[] = DbLockKeys::monthClosure($userId, $y, $m);
		}
		// Deterministic acquisition order across callers (sorted, deduped).
		$keys = array_values(array_unique($keys));
		sort($keys);
		return $keys;
	}

	/**
	 * Acquire exclusive month-closure locks in sorted order; a partial
	 * acquisition failure releases what was taken instead of leaking locks
	 * until TTL (BusinessTripService::acquireAllExclusive shape).
	 *
	 * MUST be called before beginTransaction(): the DB locking provider
	 * writes oc_file_locks on the same connection, so a lock acquired
	 * inside an open transaction is invisible to a concurrent finalize
	 * until commit — exactly the window this serializes. A LockedException
	 * means a finalize/reopen for one of these months is in flight; it
	 * surfaces as a retryable busy error (wire code LOCKED), never a
	 * masked generic error.
	 *
	 * @param list<string> $keys
	 */
	private function acquireMonthClosureLocks(array $keys): void
	{
		$held = [];
		try {
			foreach ($keys as $key) {
				DbLockGuard::acquire($this->lockingProvider, 
					$key,
					ILockingProvider::LOCK_EXCLUSIVE,
					'Absence write against month-closure window'
				);
				$held[] = $key;
			}
		} catch (\Throwable $e) {
			foreach (array_reverse($held) as $key) {
				try {
					$this->lockingProvider->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
				} catch (\Throwable) {
					// Best effort — the lock TTL is the final safety net.
				}
			}
			if ($e instanceof \OCP\Lock\LockedException) {
				throw new AbsenceMutationBusyException(
					$this->l10n->t('This calendar month is currently being finalized. Please wait a moment and try again.')
				);
			}
			throw $e;
		}
	}

	/**
	 * Release exclusive month-closure locks in reverse acquisition order.
	 * Best effort — release failures must never mask a primary exception.
	 *
	 * @param list<string> $keys
	 */
	private function releaseMonthClosureLocks(array $keys): void
	{
		foreach (array_reverse($keys) as $key) {
			try {
				$this->lockingProvider->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
			} catch (\Throwable $e) {
				\OCP\Log\logger('arbeitszeitcheck')->warning(
					'Failed to release month closure lock: ' . $e->getMessage(),
					['exception' => $e]
				);
			}
		}
	}

	/**
	 * Shared catalog lock while validating+writing an absence whose incoming
	 * type is a custom one — closes the TOCTOU where an admin hard-deletes
	 * (or deactivates) the type between the isCreatable() check and the
	 * insert/update commit. CustomAbsenceTypeService writes hold the
	 * exclusive twin of this lock.
	 */
	private function acquireSharedCustomTypeCatalogLock(array $data): bool
	{
		if (!str_starts_with((string)($data['type'] ?? ''), 'custom_')) {
			return false;
		}
		try {
			DbLockGuard::acquire($this->lockingProvider, 
				DbLockKeys::absenceTypeCatalog(),
				ILockingProvider::LOCK_SHARED,
				'Absence write referencing a custom absence type',
			);
		} catch (\OCP\Lock\LockedException $e) {
			throw new CatalogBusyException(
				$this->l10n->t('An administrator is currently updating the absence type catalog. Please wait a moment and try again.')
			);
		}
		return true;
	}

	private function releaseSharedCustomTypeCatalogLock(bool $held): void
	{
		if ($held) {
			$this->lockingProvider->releaseLock(DbLockKeys::absenceTypeCatalog(), ILockingProvider::LOCK_SHARED);
		}
	}

	/**
	 * Block vacation mutations while days↔hours migration holds its exclusive lock
	 * or has a pending crash-window flag, and while vacation year mode is flipping.
	 * Lock order (must match AdminController year flip): year shared → migrate shared.
	 * Holds both until {@see releaseUserMutationLock()} (anti-TOCTOU).
	 */
	private function assertVacationUnitMigrationIdle(): void
	{
		$this->acquireVacationYearModeSharedLock();
		if ($this->heldVacationUnitMigrateSharedLock !== null) {
			return;
		}
		$pending = trim((string)$this->config->getAppValue(
			'arbeitszeitcheck',
			Constants::CONFIG_VACATION_UNIT_MIGRATE_PENDING,
			''
		));
		if ($pending !== '') {
			$this->releaseVacationYearModeSharedLock();
			throw new BusinessRuleException(
				$this->l10n->t('Vacation unit migration is in progress. Please try again in a moment.'),
				Constants::VAC_UNIT_MIGRATE_IN_PROGRESS
			);
		}
		$key = DbLockKeys::vacationUnitMigration();
		try {
			DbLockGuard::acquire($this->lockingProvider, $key, ILockingProvider::LOCK_SHARED, 'Vacation unit migrate idle shared');
		} catch (\OCP\Lock\LockedException $e) {
			$this->releaseVacationYearModeSharedLock();
			throw new BusinessRuleException(
				$this->l10n->t('Vacation unit migration is in progress. Please try again in a moment.'),
				Constants::VAC_UNIT_MIGRATE_IN_PROGRESS
			);
		}
		// Re-check pending after acquire (flag may flip while waiting for the lock).
		$pendingAfter = trim((string)$this->config->getAppValue(
			'arbeitszeitcheck',
			Constants::CONFIG_VACATION_UNIT_MIGRATE_PENDING,
			''
		));
		if ($pendingAfter !== '') {
			try {
				$this->lockingProvider->releaseLock($key, ILockingProvider::LOCK_SHARED);
			} catch (\Throwable) {
				// best-effort
			}
			$this->releaseVacationYearModeSharedLock();
			throw new BusinessRuleException(
				$this->l10n->t('Vacation unit migration is in progress. Please try again in a moment.'),
				Constants::VAC_UNIT_MIGRATE_IN_PROGRESS
			);
		}
		$this->heldVacationUnitMigrateSharedLock = $key;
	}

	private function acquireVacationYearModeSharedLock(): void
	{
		if ($this->heldVacationYearModeSharedLock !== null) {
			return;
		}
		$key = DbLockKeys::vacationYearMode();
		try {
			DbLockGuard::acquire($this->lockingProvider, $key, ILockingProvider::LOCK_SHARED, 'Vacation year mode idle shared');
		} catch (\OCP\Lock\LockedException $e) {
			throw new BusinessRuleException(
				$this->l10n->t('Vacation year mode is being updated. Please try again.'),
				'VAC_YEAR_MODE_BUSY'
			);
		}
		$this->heldVacationYearModeSharedLock = $key;
	}

	private function releaseVacationYearModeSharedLock(): void
	{
		$key = $this->heldVacationYearModeSharedLock;
		if ($key === null) {
			return;
		}
		$this->heldVacationYearModeSharedLock = null;
		try {
			$this->lockingProvider->releaseLock($key, ILockingProvider::LOCK_SHARED);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->warning(
				'Failed to release vacation year mode shared lock: ' . $e->getMessage(),
				['exception' => $e]
			);
		}
	}

	private function releaseVacationUnitMigrationSharedLock(): void
	{
		$key = $this->heldVacationUnitMigrateSharedLock;
		if ($key === null) {
			return;
		}
		$this->heldVacationUnitMigrateSharedLock = null;
		try {
			$this->lockingProvider->releaseLock($key, ILockingProvider::LOCK_SHARED);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->warning(
				'Failed to release vacation unit migrate shared lock: ' . $e->getMessage(),
				['exception' => $e]
			);
		}
	}

	private function releaseUserMutationLock(string $key): void
	{
		try {
			$this->lockingProvider->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->warning('Failed to release absence workflow lock: ' . $e->getMessage(), ['exception' => $e]);
		}
		// Reverse of acquire order: migrate shared, then year shared.
		$this->releaseVacationUnitMigrationSharedLock();
		$this->releaseVacationYearModeSharedLock();
	}

	/**
	 * Get absences for a user with optional filters
	 *
	 * @param string $userId User ID (empty string to get all users - for manager views)
	 * @param array $filters Optional filters (status, type, date_range)
	 * @param int|null $limit
	 * @param int|null $offset
	 * @return Absence[]
	 */
	public function getAbsencesByUser(string $userId, array $filters = [], ?int $limit = null, ?int $offset = null): array
	{
		// Default: require non-empty userId (no cross-user listing)
		if (empty($userId)) {
			return [];
		}

		$absences = [];

		// Date-range consumers such as the calendar must not rely on the latest
		// 500 rows only; otherwise older migration records disappear from past months.
		// Pinned to REQUEST_STATUSES: `planned` wishes are owner-only data served
		// exclusively through the wish endpoints — never through request lists.
		if (isset($filters['date_range']) && isset($filters['date_range']['start']) && isset($filters['date_range']['end'])) {
			$absences = $this->absenceMapper->findByUserAndDateRange(
				$userId,
				$filters['date_range']['start'],
				$filters['date_range']['end'],
				Absence::REQUEST_STATUSES
			);
		} else {
			$absences = $this->absenceMapper->findByUser($userId, $limit, $offset, Absence::REQUEST_STATUSES);
		}

		if (isset($filters['status'])) {
			$status = $filters['status'];
			$absences = array_values(array_filter($absences, function ($absence) use ($status) {
				// "pending" = awaiting any approval (substitute or manager)
				if ($status === 'pending') {
					return in_array($absence->getStatus(), [Absence::STATUS_PENDING, Absence::STATUS_SUBSTITUTE_PENDING], true);
				}
				return $absence->getStatus() === $status;
			}));
		}

		if (isset($filters['type']) && $filters['type'] !== '') {
			$type = (string)$filters['type'];
			$absences = array_values(array_filter($absences, static function ($absence) use ($type) {
				return $absence->getType() === $type;
			}));
		}

		return $absences;
	}

	/**
	 * TTL (seconds) for cached vacation stats. Bounds residual staleness for
	 * mutation paths that do not flow through AbsenceService (admin-side
	 * policy/carryover/model writes), while absence mutations invalidate
	 * precisely via `invalidateVacationStatsAfterCommit()`.
	 */
	private const VACATION_STATS_CACHE_TTL = 300;

	/**
	 * Version-key prefix in the `azc_vacation_stats` cache. Shared with write
	 * funnels outside this service (e.g. VacationYearBalanceMapper::upsert)
	 * so any vacation-input mutation can orphan a user's cached stats.
	 */
	public const VACATION_STATS_VERSION_PREFIX = 'vsver_';

	/**
	 * TTL for the per-user version token. Must comfortably exceed the stats
	 * entry TTL so a token can never expire before entries stamped with it.
	 * Shared with write funnels outside this service (VacationYearBalanceMapper).
	 */
	public const VACATION_STATS_VERSION_TTL = self::VACATION_STATS_CACHE_TTL * 4;

	private ?\OCP\ICache $vacationStatsCache = null;

	private function vacationStatsCache(): ?\OCP\ICache
	{
		// Opt-in via injected factory only — production always injects it
		// (Application.php), while legacy test constructions must not share a
		// real distributed-cache backend and leak stats between test cases.
		if ($this->vacationStatsCache === null) {
			if ($this->cacheFactory === null) {
				return null;
			}
			try {
				$this->vacationStatsCache = $this->cacheFactory->createDistributed('azc_vacation_stats');
			} catch (\Throwable) {
				return null;
			}
		}
		return $this->vacationStatsCache;
	}

	private function vacationStatsCacheKey(string $userId, int $year): ?string
	{
		$cache = $this->vacationStatsCache();
		if ($cache === null) {
			return null;
		}
		try {
			$version = $cache->get(self::VACATION_STATS_VERSION_PREFIX . $userId);
			$version = is_string($version) && $version !== '' ? $version : '0';
			$unit = $this->vacationUnitService?->isHoursMode() === true ? 'h' : 'd';
			return 'vs_' . $userId . '_' . $version . '_' . $unit . '_' . $year . '_' . gmdate('Ymd');
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * Drops the version key so every cached stats entry for the user becomes
	 * unreachable, once the surrounding mutation actually commits. Deferred
	 * through the post-commit queue so a rolled-back transaction never
	 * invalidates a still-valid entry.
	 */
	private function invalidateVacationStatsAfterCommit(string $userId): void
	{
		$this->runPostCommitEffect(function () use ($userId): void {
			$this->invalidateVacationStatsCache($userId);
		});
	}

	/**
	 * Drops the version key so every cached stats entry for the user becomes
	 * unreachable. Public so services that mutate vacation inputs outside the
	 * absence lifecycle (carryover, policy or working-time-model edits) can
	 * keep the overview consistent instead of relying on the TTL.
	 */
	public function invalidateVacationStatsCache(string $userId): void
	{
		try {
			// Bump the keyspace with a fresh token — every previously cached
			// entry for the user becomes unreachable and expires via TTL.
			// A plain remove() would reset the version to the default "0"
			// keyspace and resurrect the very entries it orphaned. The token
			// TTL comfortably exceeds the stats TTL so a version can never
			// expire before the entries stamped with it.
			$this->vacationStatsCache()?->set(
				self::VACATION_STATS_VERSION_PREFIX . $userId,
				bin2hex(random_bytes(8)),
				self::VACATION_STATS_VERSION_TTL
			);
		} catch (\Throwable) {
			// A cache-backend hiccup must never break a committed mutation.
		}
	}

	/**
	 * Get vacation statistics for a user
	 *
	 * @param string $userId User ID
	 * @param int $year Year to get statistics for
	 * @return array
	 */
	public function getVacationStats(string $userId, int $year): array
	{
		// Read-through cache: the manager people-overview fans this call out
		// once per in-scope employee, and each uncached call costs several
		// mapper queries plus a full layered entitlement resolution. Entries
		// live behind a per-user version key (`vsver_<uid>`) which mutating
		// writes remove post-commit — a removal orphans every cached entry
		// (orphans expire via TTL), so mutations can never serve stale data.
		$cache = $this->vacationStatsCache();
		$cacheKey = $this->vacationStatsCacheKey($userId, $year);
		if ($cache !== null && $cacheKey !== null) {
			try {
				$hit = $cache->get($cacheKey);
				if (is_string($hit) && $hit !== '') {
					$decoded = json_decode($hit, true);
					if (is_array($decoded)) {
						return $decoded;
					}
				}
			} catch (\Throwable) {
				$cache = null;
			}
		}

		$sickDays = 0.0;
		try {
			$sickDays = $this->absenceMapper->getSickLeaveDays($userId, $year);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error getting sick leave days: ' . $e->getMessage(), ['exception' => $e]);
			$sickDays = 0.0;
		}

		try {
			$today = \DateTime::createFromImmutable($this->todayDateInStorage());
			// Anniversary mode: always resolve the window containing "today" so a calendar
			// year argument from the UI cannot pick the wrong balance year (AC-101 / §9.4).
			$allocYear = $year;
			if ($this->vacationYearWindowResolver->isAnniversaryMode()) {
				$window = $this->vacationYearWindowResolver->resolveForUser($userId, $today);
				$allocYear = $window->balanceYearKey;
			}
			// Read-only: do not persist entitlement snapshots (avoids DB writes/locks on every dashboard/widget poll).
			$alloc = $this->vacationAllocationService->computeYearAllocation($userId, $allocYear, null, null, null, $today, null, false);
			$totalEntitlement = (float)$alloc['entitlement'];
			$carryoverOpening = (float)$alloc['carryover_opening'];
			$totalAvailable = $totalEntitlement + $carryoverOpening;
			$usedDays = (float)$alloc['used_total_working_days'];
			$remaining = (float)$alloc['total_remaining_for_new_requests'];
			$carryoverRem = (float)($alloc['carryover_remaining_after_approved'] ?? 0);
			$annualRem = (float)($alloc['annual_remaining_after_approved'] ?? 0);
			$carryoverBlocked = $carryoverRem > 0.0001
				&& !$this->vacationAllocationService->isCarryoverUsableForNewRequests($allocYear, $today, $userId);
			$cap = $this->vacationAllocationService->getMaxCarryoverOpeningCap();

			$result = [
				'year' => (int)($alloc['year'] ?? $allocYear),
				'entitlement' => round($totalEntitlement, 2),
				'entitlement_source' => (string)($alloc['entitlement_source'] ?? 'manual'),
				'entitlement_rule_set_id' => $alloc['entitlement_rule_set_id'] ?? null,
				'entitlement_trace' => $alloc['entitlement_trace'] ?? null,
				'carryover_days' => round($carryoverOpening, 2),
				'carryover_usable' => round((float)$alloc['carryover_usable_for_new_requests'], 2),
				'carryover_expires_on' => $alloc['carryover_expires_on'],
				'carryover_unused_locked_after_deadline' => $carryoverBlocked,
				'carryover_remaining_after_approved' => round($carryoverRem, 2),
				'annual_remaining_after_approved' => round($annualRem, 2),
				'carryover_max_cap' => $cap !== null ? round($cap, 2) : null,
				'total_available' => round($totalAvailable, 2),
				'used' => round($usedDays, 2),
				'remaining' => round($remaining, 2),
				'sick_days' => $sickDays,
				'vacation_unit' => (string)($alloc['vacation_unit'] ?? ($this->vacationUnitService?->getUnit() ?? Constants::VACATION_UNIT_DAYS)),
				'vacation_hours_per_day' => $this->vacationUnitService?->getHoursPerDay() ?? Constants::DEFAULT_VACATION_HOURS_PER_DAY,
				'vacation_year_mode' => (string)($alloc['vacation_year_mode'] ?? Constants::VACATION_YEAR_MODE_CALENDAR),
				'vacation_year_label' => (string)($alloc['vacation_year_label'] ?? (string)$allocYear),
				'vacation_year_start' => $alloc['vacation_year_start'] ?? null,
				'vacation_year_end_inclusive' => $alloc['vacation_year_end_inclusive'] ?? null,
				'vacation_year_error' => $alloc['vacation_year_error'] ?? null,
			];

			if ($cache !== null && $cacheKey !== null) {
				try {
					$cache->set($cacheKey, json_encode($result), self::VACATION_STATS_CACHE_TTL);
				} catch (\Throwable) {
					// Cache-write failure only costs the next read its speed.
				}
			}

			return $result;
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->warning('Error getting vacation stats (using fallback): ' . $e->getMessage(), ['exception' => $e]);
			return [
				'year' => $year,
				'entitlement' => Constants::DEFAULT_VACATION_DAYS_PER_YEAR,
				'entitlement_source' => 'manual',
				'entitlement_rule_set_id' => null,
				'entitlement_trace' => null,
				'carryover_days' => 0.0,
				'carryover_usable' => 0.0,
				'carryover_expires_on' => null,
				'carryover_unused_locked_after_deadline' => false,
				'carryover_remaining_after_approved' => 0.0,
				'annual_remaining_after_approved' => 0.0,
				'carryover_max_cap' => null,
				'total_available' => (float)Constants::DEFAULT_VACATION_DAYS_PER_YEAR,
				'used' => 0.0,
				'remaining' => (float)Constants::DEFAULT_VACATION_DAYS_PER_YEAR,
				'sick_days' => $sickDays,
				'vacation_unit' => $this->vacationUnitService?->getUnit() ?? Constants::VACATION_UNIT_DAYS,
				'vacation_hours_per_day' => $this->vacationUnitService?->getHoursPerDay() ?? Constants::DEFAULT_VACATION_HOURS_PER_DAY,
				'vacation_year_mode' => Constants::VACATION_YEAR_MODE_CALENDAR,
				'vacation_year_label' => (string)$year,
				'vacation_year_start' => null,
				'vacation_year_end_inclusive' => null,
				'vacation_year_error' => null,
			];
		}
	}

	/**
	 * Enforce FIFO carryover + annual pools for vacation (create/update/approve).
	 *
	 * @throws \Exception
	 */
	private function assertVacationAllocationForRequest(
		string $userId,
		\DateTime $startDate,
		\DateTime $endDate,
		?int $excludeAbsenceId = null,
		?\DateTimeInterface $prospectiveRequestCreatedAt = null,
		?float $prospectiveDurationHours = null,
		?float $prospectiveDays = null,
	): void {
		$today = \DateTime::createFromImmutable($this->todayDateInStorage());
		$hoursMode = $this->vacationUnitService?->isHoursMode() === true;
		$unitLabel = $hoursMode
			? $this->l10n->t('hours')
			: $this->l10n->t('days');

		if ($this->vacationYearWindowResolver->isAnniversaryMode()) {
			$windows = $this->vacationYearWindowResolver->windowsOverlappingRange($userId, $startDate, $endDate);
			foreach ($windows as $window) {
				if ($window->missingEmploymentStart) {
					throw new \Exception($this->l10n->t('Vacation year is set to hire anniversary, but this account has no employment start date. Ask your admin to set it under Employees.'));
				}
				$alloc = $this->vacationAllocationService->computeAllocationForWindow(
					$userId,
					$window,
					$excludeAbsenceId,
					$startDate,
					$endDate,
					$today,
					$prospectiveRequestCreatedAt,
					false,
					$prospectiveDurationHours,
					$prospectiveDays
				);
				if ($alloc['allocation_valid']) {
					continue;
				}
				$before = $this->vacationAllocationService->computeAllocationForWindow(
					$userId,
					$window,
					$excludeAbsenceId,
					null,
					null,
					$today,
					null,
					false,
					null,
					null
				);
				$remaining = (float)$before['total_remaining_for_new_requests'];
				throw new \Exception($this->l10n->t(
					'Not enough vacation %1$s left for %2$s (remaining: %3$s).',
					[$unitLabel, $window->label, (string)round($remaining, 1)]
				));
			}
			return;
		}

		$requestedWorkingDaysPerYear = $this->computeWorkingDaysPerYear($startDate, $endDate, $userId);
		if ($requestedWorkingDaysPerYear === []) {
			$requestedWorkingDaysPerYear = $this->holidayCalendarService->computeWorkingDaysPerYearForUser(
				$userId,
				clone $startDate,
				clone $endDate
			);
		}
		foreach ($requestedWorkingDaysPerYear as $y => $requestedDays) {
			if ($requestedDays <= 0 && !($hoursMode && $prospectiveDurationHours !== null && $prospectiveDurationHours > 0)) {
				continue;
			}
			$year = (int)$y;
			$alloc = $this->vacationAllocationService->computeYearAllocation(
				$userId,
				$year,
				$excludeAbsenceId,
				$startDate,
				$endDate,
				$today,
				$prospectiveRequestCreatedAt,
				false,
				$prospectiveDurationHours,
				$prospectiveDays
			);
			if ($alloc['allocation_valid']) {
				continue;
			}
			$before = $this->vacationAllocationService->computeYearAllocation(
				$userId,
				$year,
				$excludeAbsenceId,
				null,
				null,
				$today,
				null,
				false,
				null,
				null
			);
			$requestedDisplay = $hoursMode && $prospectiveDurationHours !== null
				? (float)$prospectiveDurationHours
				: ($prospectiveDays !== null ? (float)$prospectiveDays : (float)$requestedDays);
			$msg = $this->l10n->t(
				'Not enough vacation remaining. You have %1$s %2$s left for %3$s but requested %4$s %2$s.',
				[
					(string)round($before['total_remaining_for_new_requests'], 1),
					$unitLabel,
					(string)$year,
					(string)round($requestedDisplay, 1),
				]
			);
			throw new \Exception($msg);
		}
	}

	/**
	 * After shortening an approved hours-mode vacation, re-debit from schedule Sollzeit
	 * for the new range. Preserves partial-day ratio vs the original full-range estimate
	 * (never blind working-day ratio — BANSS Mon–Fri 38.5 → Mon–Thu is 34.0, not 30.8).
	 *
	 * @param array<string, mixed> $oldData Prior absence summary (days, etc.)
	 */
	private function recomputeVacationHoursAfterShorten(
		Absence $absence,
		\DateTimeInterface $originalEndDate,
		array $oldData,
		float $workingDays,
	): void {
		if ($this->vacationUnitService === null || !$this->vacationUnitService->isHoursMode()) {
			return;
		}
		$userId = (string)$absence->getUserId();
		$oldHoursStored = $absence->getDurationHours();
		$oldDays = (float)($oldData['days'] ?? 0);
		$startForDebit = $absence->getStartDate();
		$newEnd = $absence->getEndDate();
		if ($startForDebit === null || $newEnd === null) {
			throw new \Exception($this->l10n->t('Start date or end date is missing for this absence.'));
		}
		$newDebit = $this->resolveRangeDebitHours($userId, $startForDebit, $newEnd, $workingDays);
		$oldDebit = $this->resolveRangeDebitHours($userId, $startForDebit, $originalEndDate, max(0.0, $oldDays));
		$oldEstHours = (float)($oldDebit['hours'] ?? 0.0);
		$newEstHours = (float)($newDebit['hours'] ?? 0.0);
		if ($oldHoursStored !== null && is_finite((float)$oldHoursStored) && (float)$oldHoursStored > 0 && $oldEstHours > 0.0001) {
			$ratio = min(1.0, (float)$oldHoursStored / $oldEstHours);
			$absence->setDurationHours(
				$this->vacationUnitService->roundAmount($newEstHours * $ratio)
			);
			return;
		}
		// Missing stored hours or zero old estimate: authoritative schedule refill.
		$this->applyVacationDurationHours(
			$absence,
			['server_may_fill_hours' => true],
			$workingDays
		);
	}

	/**
	 * Resolve and attach duration_hours for vacation when org unit is hours.
	 *
	 * @param array<string, mixed> $data
	 */
	private function applyVacationDurationHours(Absence $absence, array $data, float $workingDays): void
	{
		if ($this->vacationUnitService === null || !$this->vacationUnitService->isHoursMode()) {
			$absence->setDurationHours(null);
			return;
		}
		$start = $absence->getStartDate();
		$end = $absence->getEndDate();
		if ($start === null || $end === null) {
			throw new BusinessRuleException($this->l10n->t('Type, start date, and end date are required'));
		}
		$hours = $this->resolveVacationDurationHours(
			$data,
			$workingDays,
			(string)$absence->getUserId(),
			$start,
			$end
		);
		$absence->setDurationHours($hours);
	}

	/**
	 * Hours debit for a range: prefer work-model Sollzeit, never blind org 8 h × days
	 * when a weekday schedule or model daily hours exist.
	 *
	 * @return array{hours: float, one_day: float, average_daily: float, basis: string}
	 */
	private function resolveRangeDebitHours(
		string $userId,
		\DateTimeInterface $start,
		\DateTimeInterface $end,
		float $workingDays,
	): array {
		if ($this->vacationHoursDebitService !== null) {
			$est = $this->vacationHoursDebitService->estimateForUserRange($userId, $start, $end);
			return [
				'hours' => (float)$est['hours'],
				'one_day' => (float)$est['one_day_hours'],
				'average_daily' => (float)$est['average_daily'],
				'basis' => (string)$est['basis'],
			];
		}
		// Unit-test / legacy DI without debit service: org conversion factor only.
		$one = $this->vacationUnitService?->getHoursPerDay() ?? Constants::DEFAULT_VACATION_HOURS_PER_DAY;
		$max = $this->vacationUnitService !== null
			? $this->vacationUnitService->daysToHours($workingDays)
			: round($workingDays * $one, 2);
		return [
			'hours' => $max,
			'one_day' => $one,
			'average_daily' => $one,
			'basis' => 'org_hours_per_day',
		];
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function resolveVacationDurationHours(
		array $data,
		float $workingDays,
		string $userId = '',
		?\DateTimeInterface $start = null,
		?\DateTimeInterface $end = null,
	): float {
		if ($this->vacationUnitService === null) {
			return 0.0;
		}
		$debit = null;
		if ($userId !== '' && $start !== null && $end !== null) {
			$debit = $this->resolveRangeDebitHours($userId, $start, $end, $workingDays);
		}
		$oneDay = (float)($debit['one_day'] ?? $this->vacationUnitService->getHoursPerDay());
		$maxForRange = (float)($debit['hours'] ?? $this->vacationUnitService->daysToHours($workingDays));

		if (isset($data['duration_hours']) && $data['duration_hours'] !== '' && $data['duration_hours'] !== null) {
			$hours = (float)str_replace(',', '.', (string)$data['duration_hours']);
			if (!is_finite($hours) || $hours <= 0) {
				throw new BusinessRuleException($this->l10n->t('Vacation hours must be greater than zero.'));
			}
			if ($hours > 24.0 * 31.0) {
				throw new BusinessRuleException($this->l10n->t('Vacation hours exceed the maximum for one request.'));
			}
			$hours = $this->vacationUnitService->roundAmount($hours);

			// Hard ceiling: never debit more than schedule-/holiday-aware max for the
			// selected range. Client Mon–Fri nets (or flat N×hours) often ignore
			// public holidays; heuristic “looks like flat days” missed BANSS-style
			// weekday matrices (e.g. 30 h posted vs 21.5 h max after a mid-week holiday).
			if ($hours > $maxForRange + 0.011) {
				return $maxForRange;
			}

			// Expand one-day posts only for legacy/date-only clients that did not
			// mark the total as authoritative. Unit-aware clients send
			// require_duration_hours=1 and must not have their preview rewritten.
			$authoritative = !empty($data['require_duration_hours']);
			if (!$authoritative && $workingDays >= 1.99 && abs($hours - $oneDay) < 0.011) {
				return $maxForRange;
			}
			return $hours;
		}
		if ($workingDays < 0.01) {
			throw new BusinessRuleException(
				$this->l10n->t('Vacation must include at least one working day. The selected period contains only weekends or public holidays.')
			);
		}
		// Explicit opt-in for server fill (web backup when field empty) — schedule-aware.
		if (!empty($data['server_may_fill_hours'])) {
			return $maxForRange;
		}
		if (!empty($data['require_duration_hours'])) {
			throw new BusinessRuleException(
				$this->l10n->t('This organisation books vacation in hours. Please enter the number of hours.'),
				Constants::ABSENCE_HOURS_CLIENT_REQUIRED
			);
		}
		throw new BusinessRuleException(
			$this->l10n->t('This organisation books vacation in hours. Please update the Employee app and enter the number of hours.'),
			Constants::ABSENCE_HOURS_CLIENT_REQUIRED
		);
	}

	/**
	 * Validate absence data
	 *
	 * @param array $data Absence data
	 * @param string $userId User ID (absence owner)
	 * @param int|null $excludeAbsenceId When updating, ID of the absence to exclude from overlap check
	 * @param array<string, mixed> $options Recognized keys: `skip_substitute_rules` (bool) — skips substitute requirement and colleague checks (manager-recorded absences); `existing_type` (string) — the absence's unchanged type on update, so a deactivated custom type stays editable.
	 * @throws \Exception
	 */
	/**
	 * Slice A supplements (absence-planning-pack FM-03): transport_mode +
	 * estimated_cost land on the entity only when the org policy flags the
	 * absence's type for that field. Flag-off submissions are dropped
	 * silently (supplement_ignored log — no PII, never a 400); flag-on
	 * values are strictly validated. The currency is always server-derived
	 * (NN-09) — a client-supplied currency is ignored.
	 */
	private function applyRequestSupplements(Absence $absence, array $data): void
	{
		$hasTransport = array_key_exists('transport_mode', $data);
		$hasCost = array_key_exists('estimated_cost', $data);
		if (!$hasTransport && !$hasCost) {
			return;
		}
		$type = (string)$absence->getType();
		$wantsTransport = AbsenceSupplementPolicy::wants($this->config, $type, AbsenceSupplementPolicy::FIELD_TRANSPORT);
		$wantsCost = AbsenceSupplementPolicy::wants($this->config, $type, AbsenceSupplementPolicy::FIELD_ESTIMATED_COST);

		if ($hasTransport) {
			$mode = $data['transport_mode'] === null ? '' : trim((string)$data['transport_mode']);
			if (!$wantsTransport) {
				$this->logSupplementIgnored($type, 'transport_mode');
			} elseif ($mode !== '') {
				if (!TransportModeCatalog::isValid($mode)) {
					throw new BusinessRuleException(
						$this->l10n->t('Unknown mode of transport.'),
						'invalid_transport_mode'
					);
				}
				$absence->setTransportMode($mode);
			}
		}

		if ($hasCost) {
			if (!$wantsCost) {
				$this->logSupplementIgnored($type, 'estimated_cost');
			} else {
				try {
					$amount = AbsenceSupplementPolicy::parseCost($data['estimated_cost']);
				} catch (\InvalidArgumentException $e) {
					throw new BusinessRuleException(
						$this->l10n->t('Estimated cost must be a number up to two decimals, between 0 and 9,999,999.99.'),
						'invalid_estimated_cost'
					);
				}
				if ($amount !== null) {
					$absence->setEstimatedCostAmount($amount);
					$absence->setEstimatedCostCurrency(AbsenceSupplementPolicy::costCurrency($this->config));
				}
			}
		}
	}

	private function logSupplementIgnored(string $type, string $field): void
	{
		\OCP\Log\logger('arbeitszeitcheck')->info('supplement_ignored', [
			'app' => 'arbeitszeitcheck',
			'field' => $field,
			'type' => $type,
		]);
	}

	private function validateAbsenceData(array $data, string $userId, ?int $excludeAbsenceId = null, ?\DateTimeInterface $vacationRequestCreatedAt = null, array $options = []): void
	{
		// Validate required fields
		if (empty($data['type']) || empty($data['start_date']) || empty($data['end_date'])) {
			throw new \Exception($this->l10n->t('Type, start date, and end date are required'));
		}

		// Validate dates (parseDate handles both ISO and German format)
		$startDate = $this->parseDate($data['start_date']);
		$endDate = $this->parseDate($data['end_date']);

		if ($startDate > $endDate) {
			throw new \Exception($this->l10n->t('Start date cannot be after end date'));
		}

		// Extract type early (needed for past-date and overlap logic)
		$type = isset($data['type']) && !is_array($data['type']) ? (string)$data['type'] : (is_array($data['type'] ?? null) && !empty($data['type']) ? (string)reset($data['type']) : '');

		// Hour-mode requests bypass the day-shape machinery entirely: the
		// persisted truth is duration_mode + integer minutes, and any
		// boundary/fraction field in the same payload is a shape conflict.
		$hourModeCoverage = null;
		if ($this->isHourModeRequest($data)) {
			$hourModeMinutes = $this->assertHourlyModeRules($data, $userId, $startDate, $endDate, $type);
			$plannedMin = $this->plannedMinutesForDay($userId, $startDate);
			$hourModeCoverage = $plannedMin > 0 ? min(1.0, $hourModeMinutes / $plannedMin) : 1.0;
			$dayShape = [
				'single' => true,
				'start_fraction' => $hourModeCoverage,
				'start_slot' => 'hours',
				'end_fraction' => 1.0,
				'end_slot' => null,
				'fractional' => $hourModeCoverage < 1.0 - AbsenceDayShape::EPS,
			];
		} elseif (isset($data['duration_minutes']) || isset($data['duration_mode'])) {
			// Mode fields without duration_mode='hours' — a malformed or
			// legacy-contract request must not silently morph into day-mode.
			throw new BusinessRuleException(
				$this->l10n->t('Hour request fields require hour mode.'),
				'HOURLY_SHAPE_CONFLICT'
			);
		}
		// Canonical day shape for the slot-aware overlap predicate.
		// Entitlement-bound types keep their own fraction contract (EC-14):
		// they reject the boundary/slot fields and stay full-coverage rows.
		$isEntitlementBound = $type !== '' && $this->isEntitlementDaysBoundType($type);
		if (!$this->isHourModeRequest($data) && $isEntitlementBound) {
			$this->assertNoBoundaryShapeInput($data);
			$dayShape = [
				'single' => $startDate->format('Y-m-d') === $endDate->format('Y-m-d'),
				'start_fraction' => 1.0,
				'start_slot' => null,
				'end_fraction' => 1.0,
				'end_slot' => null,
				'fractional' => false,
			];
		} elseif (!$this->isHourModeRequest($data)) {
			$dayShape = $this->canonicalDayShape(
				$data,
				$startDate,
				$endDate,
				$type === Absence::TYPE_VACATION ? Constants::VAC_HALF_DAY_INVALID : Constants::HALF_DAY_INVALID
			);
		}

		// Slot-aware overlap check (exclude current absence when updating):
		// complementary am/pm halves on the same day are legal, everything
		// else stays a conflict exactly as before.
		$overlapping = $this->absenceMapper->findOverlapping($userId, $startDate, $endDate, $excludeAbsenceId);
		if (!empty($overlapping)) {
			$this->assertNoCoverageConflict($userId, $startDate, $endDate, $dayShape, $overlapping, $type);
		}

		// Validate type (single enumeration point: AbsenceTypeCatalog)
		if (empty($type)) {
			throw new \Exception($this->l10n->t('Absence type is required'));
		}
		if (!AbsenceTypeCatalog::isValid($type)) {
			throw new \Exception($this->l10n->t('Invalid absence type'));
		}
		// New requests need an active (creatable) type; an unchanged type on
		// update stays valid even when an admin deactivated the custom type —
		// history must remain editable, e.g. for manager corrections.
		$existingType = $options['existing_type'] ?? null;
		if (!AbsenceTypeCatalog::isCreatable($type) && $type !== $existingType) {
			$lifecycle = AbsenceTypeCatalog::lifecycle($type);
			if ($lifecycle['deprecated'] && $lifecycle['replacement'] !== null) {
				throw new \OCA\ArbeitszeitCheck\Exception\AbsenceTypeDeprecatedException(
					$this->l10n->t('This absence type is no longer available for new requests.'),
					$lifecycle['replacement'],
				);
			}
			throw new \Exception($this->l10n->t('This absence type is no longer available'));
		}
		$this->validateAbsenceTypeRules($type, $startDate, $endDate, $data, $userId);

		// Vacation entitlement: FIFO carryover + annual (see VacationAllocationService)
		if ($type === Absence::TYPE_VACATION) {
			$requestedWorkingDaysPerYear = $this->computeWorkingDaysPerYear($startDate, $endDate, $userId);
			if ($requestedWorkingDaysPerYear === []) {
				$requestedWorkingDaysPerYear = $this->holidayCalendarService->computeWorkingDaysPerYearForUser(
					$userId,
					clone $startDate,
					clone $endDate
				);
			}
			$totalRequested = array_sum($requestedWorkingDaysPerYear);
			$hoursMode = $this->vacationUnitService?->isHoursMode() === true;
			$durationHours = null;
			$prospectiveDays = null;
			if ($hoursMode) {
				// Must use the same schedule-/holiday-aware debit as applyVacationDurationHours
				// so entitlement checks match the amount that will be stored.
				$durationHours = $this->resolveVacationDurationHours(
					$data,
					(float)$totalRequested,
					$userId,
					$startDate,
					$endDate
				);
			} else {
				// Days mode: resolve half/full debit before allocation gate (ADR-05).
				$prospectiveDays = $this->resolveVacationDaysDebit(
					$userId,
					$startDate,
					$endDate,
					$data,
					($options['trusted_day_fraction'] ?? false) === true
				);
			}
			// Hours mode: schedule-/holiday-aware debit is authoritative (Sat work models
			// can have net hours while Mon–Fri “working days” is 0).
			if ($hoursMode && ($durationHours === null || $durationHours < 0.01)) {
				throw new \Exception($this->l10n->t('Vacation must include at least one working day. The selected period contains only weekends or public holidays.'));
			}
			if (!$hoursMode && ($totalRequested < 0.01 || $prospectiveDays === null || $prospectiveDays < 0.01)) {
				throw new \Exception($this->l10n->t('Vacation must include at least one working day. The selected period contains only weekends or public holidays.'));
			}
			$this->assertVacationAllocationForRequest(
				$userId,
				$startDate,
				$endDate,
				$excludeAbsenceId,
				$vacationRequestCreatedAt,
				$durationHours,
				$prospectiveDays
			);
		}

		$skipSubstituteRules = !empty($options['skip_substitute_rules']);

		/* Historical entries (end date strictly before today, in server TZ) are
		 * exempt from substitute rules: Vertretung is a forward-looking workflow
		 * (someone needs to *cover* future tasks) and has no meaning for an
		 * absence that already happened. The frontend mirrors this and disables
		 * the Vertretung field for past dates, but we enforce it here too so
		 * API consumers cannot trip over the same rule. */
		$todayForSubstitute = \DateTime::createFromImmutable($this->todayDateInStorage());
		$absenceFullyInPast = $endDate < $todayForSubstitute;

		if (!$skipSubstituteRules && !$absenceFullyInPast) {
			if ($this->typeRequiresSubstitute($type)) {
				$substituteId = isset($data['substitute_user_id']) ? trim((string)$data['substitute_user_id']) : '';
				if ($substituteId === '') {
					throw new \Exception($this->l10n->t('A substitute is required for this absence type. Please select who will cover for you.'));
				}
			}

			// Validate substitute: must be a colleague (same team/group), existing and enabled (not self)
			$substituteId = isset($data['substitute_user_id']) ? trim((string)$data['substitute_user_id']) : '';
			if ($substituteId !== '') {
				if ($substituteId === $userId) {
					throw new \Exception($this->l10n->t('Substitute cannot be yourself'));
				}
				$substituteUser = $this->userManager->get($substituteId);
				if ($substituteUser === null || !$substituteUser->isEnabled()) {
					throw new \Exception($this->l10n->t('Substitute must be an existing user'));
				}
				$colleagueIds = $this->teamResolver->getColleagueIds($userId);
				if (!in_array($substituteId, $colleagueIds, true)) {
					throw new \Exception($this->l10n->t('Substitute must be a colleague in your team. Please select someone who shares a team or group with you.'));
				}
			}
		}
	}

	/**
	 * Whether the org's `require_substitute_types` list mandates a Vertretung
	 * for this type — read once per call (admin-editable list).
	 */
	private function typeRequiresSubstitute(string $type): bool
	{
		$json = $this->config->getAppValue('arbeitszeitcheck', 'require_substitute_types', '[]');
		$types = json_decode($json, true);
		return is_array($types) && in_array($type, $types, true);
	}

	/**
	 * Hour-mode (SPEC optional-workforce §9.2): a single-day request in
	 * integer minutes for policy-enabled built-in types (unpaid_leave,
	 * overtime_comp). Persisted via duration_mode/duration_minutes — the
	 * stored mode is the truth, never re-derived (NN-04).
	 */
	private function isHourModeRequest(array $data): bool
	{
		return isset($data['duration_mode']) && $data['duration_mode'] === Constants::ABSENCE_DURATION_MODE_HOURS;
	}

	/** Hour-mode rows carry no clock interval — coverage is a share of the day. */
	public function isHourModeAbsence(Absence $absence): bool
	{
		return $absence->getDurationMode() === Constants::ABSENCE_DURATION_MODE_HOURS;
	}

	/**
	 * Planned net minutes of one calendar day (P in the min(M,P) contract).
	 * Same authority as the Soll-credit path: schedule → rotation → legacy.
	 */
	private function plannedMinutesForDay(string $userId, \DateTimeInterface $day): int
	{
		$svc = $this->paidAbsencePlannedHoursService
			??= \OCP\Server::get(\OCA\ArbeitszeitCheck\Service\PaidAbsencePlannedHoursCreditService::class);
		$hours = $svc->plannedNetHoursForDay($userId, $day);
		return max(0, (int)round($hours * 60.0));
	}

	/**
	 * Coverage share of an hour-mode absence on its single day: min(M,P)/P
	 * — the fraction of planned time it claims. P<=0 rows are rejected at
	 * write time; persisted legacy-corrupt rows degrade to full coverage
	 * (fail closed on overlap checks).
	 */
	public function hourModeCoverageShare(string $userId, Absence $absence): float
	{
		$m = $absence->getDurationMinutes();
		$day = $absence->getStartDate();
		if ($m === null || $m <= 0 || $day === null) {
			return 1.0;
		}
		$p = $this->plannedMinutesForDay($userId, $day);
		if ($p <= 0) {
			return 1.0;
		}
		return min(1.0, $m / $p);
	}

	/**
	 * Request-level hour-mode validation (§9.2, error catalog §16):
	 * returns normalized minutes, throws coded BusinessRuleException.
	 *
	 * @return int normalized duration_minutes
	 */
	private function assertHourlyModeRules(array $data, string $userId, \DateTime $startDate, \DateTime $endDate, string $type): int
	{
		if (!in_array($type, \OCA\ArbeitszeitCheck\Support\WorkforcePolicy::HOURLY_TYPES, true)) {
			throw new BusinessRuleException(
				$this->l10n->t('Hour requests are only available for the enabled built-in types.'),
				'HOURLY_SHAPE_CONFLICT'
			);
		}
		$policy = $this->workforcePolicyService ?? \OCP\Server::get(WorkforcePolicyService::class);
		if (!$policy->isHourlyAbsenceTypeEnabled($type)) {
			throw new BusinessRuleException(
				$this->l10n->t('Your organization has not enabled hour requests for this absence type.'),
				WorkforcePolicyService::ERROR_DISABLED
			);
		}
		if ($startDate->format('Y-m-d') !== $endDate->format('Y-m-d')) {
			throw new BusinessRuleException(
				$this->l10n->t('An hour request must start and end on the same day.'),
				'HOURLY_SINGLE_DATE_REQUIRED'
			);
		}
		// Day-shape fields are meaningless next to a minutes count — a client
		// sending both is ambiguous and must be rejected, never guessed at.
		foreach (['day_fraction', 'start_day_fraction', 'end_day_fraction', 'start_day_slot', 'end_day_slot', 'duration_hours', 'require_duration_hours'] as $conflicting) {
			if (array_key_exists($conflicting, $data) && $data[$conflicting] !== null && $data[$conflicting] !== '') {
				throw new BusinessRuleException(
					$this->l10n->t('An hour request cannot be combined with day fractions or hour-debit fields.'),
					'HOURLY_SHAPE_CONFLICT'
				);
			}
		}
		$raw = $data['duration_minutes'] ?? null;
		$minutes = null;
		if (is_int($raw)) {
			$minutes = $raw;
		} elseif (is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1) {
			$minutes = (int)trim($raw);
		}
		if ($minutes === null || $minutes < 1 || $minutes > 24 * 60) {
			throw new BusinessRuleException(
				$this->l10n->t('Enter a whole number of minutes between 1 and %d.', [24 * 60]),
				'HOURLY_DURATION_INVALID'
			);
		}
		// An hour request on a day with no planned time covers nothing — for
		// unpaid leave there is no Soll to reduce, for comp there is no day
		// to take off. Refuse instead of storing a zero-effect row.
		$plannedMin = $this->plannedMinutesForDay($userId, $startDate);
		if ($plannedMin <= 0) {
			throw new BusinessRuleException(
				$this->l10n->t('The selected day has no planned working time.'),
				'NO_PLANNED_TIME'
			);
		}
		// §9.2/AC-13: M must be ≤P — reject, never silently clamp the day
		// share to 1.0 while storing an oversized authoritative minute count.
		if ($minutes > $plannedMin) {
			throw new BusinessRuleException(
				$this->l10n->t('Enter a whole number of minutes between 1 and the planned net working time.'),
				'HOURLY_DURATION_INVALID'
			);
		}
		return $minutes;
	}

	/**
	 * Debit stored in `days` for an hour-mode row: covered share of the
	 * single day × its schedule weight — identical semantics to fractional
	 * day rows so every downstream reader (coverage, repairs, reports)
	 * interprets the value without special-casing hour mode.
	 */
	private function hourModeDaysDebit(string $userId, \DateTime $day, int $minutes): float
	{
		$p = $this->plannedMinutesForDay($userId, $day);
		$weight = $this->computeWorkingDaysForUser($userId, $day, $day);
		if ($p <= 0 || $weight <= 0.0) {
			return 0.0;
		}
		return round(min(1.0, $minutes / $p) * $weight, 4);
	}

	/**
	 * Validate absence type specific rules
	 *
	 * @param string $type Absence type
	 * @param \DateTime $startDate
	 * @param \DateTime $endDate
	 * @throws \Exception
	 */
	/**
	 * Validate absence type rules (max calendar days per type).
	 * Limits live in AbsenceTypeCatalog::MAX_DAYS and are enforced for
	 * consistency and abuse prevention; per-type messages stay stable for BC.
	 */
	private function validateAbsenceTypeRules(string $type, \DateTime $startDate, \DateTime $endDate, array $data = [], string $userId = ''): void
	{
		$days = $startDate->diff($endDate)->days + 1;
		$maxDays = AbsenceTypeCatalog::maxCalendarDays($type);
		$exceeds = $days > $maxDays;
		if ($exceeds && $this->customMaxDaysSatisfiedByDebit($type, $startDate, $endDate, $data, $userId, $maxDays)) {
			$exceeds = false;
		}

		if ($exceeds) {
			switch ($type) {
				case Absence::TYPE_VACATION:
					throw new \Exception($this->l10n->t('Vacation cannot exceed 30 days'));
				case Absence::TYPE_SICK_LEAVE:
					throw new \Exception($this->l10n->t('Sick leave duration seems unreasonable'));
				case Absence::TYPE_PERSONAL_LEAVE:
					throw new \Exception($this->l10n->t('Personal leave cannot exceed 5 days'));
				case Absence::TYPE_PARENTAL_LEAVE:
					throw new \Exception($this->l10n->t('Parental leave cannot exceed 3 years per request'));
				case Absence::TYPE_SPECIAL_LEAVE:
					throw new \Exception($this->l10n->t('Special leave cannot exceed 30 days'));
				case Absence::TYPE_UNPAID_LEAVE:
					throw new \Exception($this->l10n->t('Unpaid leave cannot exceed 365 days'));
				default:
					$msg = $this->l10n->t('Duration cannot exceed %d days', [$maxDays]);
					// Identity translators (tests) leave %d in place — substitute then.
					if (str_contains($msg, '%d')) {
						$msg = sprintf($msg, $maxDays);
					}
					throw new \Exception($msg);
			}
		}

		if ($type === Absence::TYPE_OVERTIME_COMP && !$this->isHourModeRequest($data)) {
			// Freizeitausgleich debits whole planned days from the overtime balance.
			// A partial-day balance burn needs no absence record (leaving early
			// already yields the negative difference) and fractional accounting of
			// "half a Soll day" would be ambiguous — full-day only, and only where
			// the range actually contains planned work hours.
			$isHalfDay = isset($data['day_fraction']) && abs((float)$data['day_fraction'] - 0.5) < 1e-9;
			if ($isHalfDay) {
				throw new BusinessRuleException(
					$this->l10n->t('Compensatory time off can only be requested for whole days.'),
					'OVERTIME_COMP_FULL_DAY_ONLY'
				);
			}
			if ($userId !== '') {
				$debit = $this->resolveRangeDebitHours($userId, $startDate, $endDate, (float)$days);
				if ((float)$debit['hours'] <= 0.0) {
					throw new BusinessRuleException(
						$this->l10n->t('The selected period has no planned working hours to take as compensatory time off.'),
						'OVERTIME_COMP_NO_PLANNED_HOURS'
					);
				}
				// A comp day means "away for the whole planned day". With entries already
				// clocked the absence would burn full Soll on top of worked hours and
				// over-debit the balance — refuse instead of silently double-counting.
				if ($this->timeEntryMapper !== null) {
					// Mapper range is half-open on start_time — include the whole end day.
					$endExclusive = (clone $endDate)->modify('+1 day');
					$entries = $this->timeEntryMapper->findByUserAndDateRange($userId, $startDate, $endExclusive);
					if (!empty($entries)) {
						throw new BusinessRuleException(
							$this->l10n->t('Compensatory time off cannot be requested for days that already contain time entries.'),
							'OVERTIME_COMP_ENTRIES_EXIST'
						);
					}
				}
			}
		}
	}

	/**
	 * EC-16: a custom type's `max_days` counts the fractional `days` debit
	 * (schedule weight × boundary fractions), not the raw calendar range.
	 * A 4-calendar-day request whose first and last day are halves debits
	 * 3.0 and fits a maxDays=3 type. Built-in caps stay calendar sanity
	 * limits ("duration seems unreasonable") — only `custom_*` codes use
	 * this path.
	 *
	 * Any shape-parse failure or missing user context falls back to the
	 * calendar count — the downstream shape validation produces the real
	 * error; this check must never swallow it or fail open.
	 */
	private function customMaxDaysSatisfiedByDebit(
		string $type,
		\DateTime $startDate,
		\DateTime $endDate,
		array $data,
		string $userId,
		int $maxDays
	): bool {
		if (!str_starts_with($type, 'custom_') || $userId === '') {
			return false;
		}
		try {
			if ($this->isEntitlementDaysBoundType($type)) {
				// Entitlement-bound rows debit full schedule weight
				// (duration ≠ budget; EC-14) — no generic fractions.
				$debitDays = $this->computeWorkingDaysForUser($userId, $startDate, $endDate);
			} else {
				$shape = $this->canonicalDayShape($data, $startDate, $endDate);
				$debit = AbsenceDayShape::debitForShape(
					$shape,
					$userId,
					$startDate,
					$endDate,
					fn (\DateTimeInterface $a, \DateTimeInterface $b): float => $this->computeWorkingDaysForUser($userId, $a, $b)
				);
				$debitDays = (float)$debit['days'];
			}
		} catch (\Throwable) {
			return false;
		}
		return is_finite($debitDays) && $debitDays <= $maxDays + AbsenceDayShape::EPS;
	}

	/**
	 * Perform only the DB writes needed to auto-approve an absence (no notifications/emails).
	 *
	 * Call this inside an open transaction so the status update and the audit log are
	 * committed atomically. Send notifications after the caller commits.
	 */
	private function doAutoApproveDbWork(Absence $absence): Absence
	{
		$this->assertAbsenceMutable($absence);

		if ($absence->getType() === Absence::TYPE_VACATION) {
			$this->assertVacationUnitMigrationIdle();
			$sd = $absence->getStartDate();
			$ed = $absence->getEndDate();
			if ($sd && $ed) {
				$this->lockVacationApprovalScope($absence->getUserId(), $sd, $ed);
				$this->assertVacationAllocationForRequest(
					$absence->getUserId(),
					$sd,
					$ed,
					null,
					$absence->getCreatedAt(),
					$absence->getDurationHours() !== null ? (float)$absence->getDurationHours() : null,
					$absence->getDays() !== null ? (float)$absence->getDays() : null
				);
			}
		}

		$oldData = $absence->getSummary();
		$absence->setStatus(Absence::STATUS_APPROVED);
		$absence->setApproverComment($this->l10n->t('Auto-approved: no approver is assigned to your team in the app.'));
		$absence->setApprovedBy(null);
		$absence->setApprovedByUserId('system');
		$absence->setApprovedAt(new \DateTime());
		$absence->setUpdatedAt(new \DateTime());

		$updatedAbsence = $this->absenceMapper->update($absence);

		// B1-MH-05: record why the item auto-approved and which approvers the
		// predicate counted — keeps the "delegated admin removes peers" path
		// auditable. method_exists guard: this code runs in upgrade repair paths
		// where a stale TeamResolverService may already be loaded.
		$newValues = $updatedAbsence->getSummary();
		$newValues['auto_approve'] = [
			'reason' => 'no_assignable_approver',
			'predicate' => method_exists($this->teamResolver, 'approverPredicateSnapshot')
				? $this->teamResolver->approverPredicateSnapshot($absence->getUserId())
				: null,
		];

		$this->auditLogMapper->logAction(
			$absence->getUserId(),
			'absence_auto_approved',
			'absence',
			$updatedAbsence->getId(),
			$oldData,
			$newValues,
			'system'
		);

		return $updatedAbsence;
	}

	/**
	 * Auto-approve an absence when no assignable manager exists for the employee.
	 * Ensures absences are not stuck in PENDING when nobody can approve under current team rules.
	 *
	 * This method wraps `doAutoApproveDbWork` in its own transaction and then sends
	 * notifications. Prefer calling `doAutoApproveDbWork` directly inside a caller-owned
	 * transaction (e.g. createAbsence, approveBySubstitute) to keep everything atomic.
	 */
	private function autoApproveForNoManager(Absence $absence): Absence
	{
		$updatedAbsence = null;
		$lockKey = $this->acquireUserMutationLock($absence->getUserId());
		$monthClosureKeys = [];
		try {
			// Re-read under the mutation lock — the entity handed in is a
			// pre-lock read and may be stale — then hold the month-closure
			// keys exclusive across check→commit (see createAbsence).
			$absence = $this->absenceMapper->find($absence->getId());
			$monthClosureKeys = $this->monthClosureLockKeys($absence->getUserId(), $absence->getStartDate(), $absence->getEndDate());
			$this->acquireMonthClosureLocks($monthClosureKeys);

			$this->db->beginTransaction();
			try {
				$updatedAbsence = $this->doAutoApproveDbWork($absence);
				$this->specialEntitlementService?->consumeForAbsence($updatedAbsence, 'system');
				$this->invalidateVacationStatsAfterCommit($absence->getUserId());

				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
		} finally {
			$this->releaseMonthClosureLocks($monthClosureKeys);
			$this->releaseUserMutationLock($lockKey);
		}

		if ($this->notificationService) {
			$this->notificationService->notifyAbsenceApproved(
				$updatedAbsence->getUserId(),
				$this->buildAbsenceNotificationData($updatedAbsence)
			);
		}

		if ($this->absenceIcalMailService) {
			$this->runPostCommitEffect(fn () => $this->absenceIcalMailService?->sendIcalForApprovedAbsence($updatedAbsence));
		}

		return $updatedAbsence;
	}

	/**
	 * Repair / migration: if an absence is still pending but no user can approve it under current
	 * team rules, auto-approve it (same outcome as at creation time). Idempotent.
	 *
	 * @return bool True if the absence was updated
	 */
	public function autoApprovePendingIfNoAssignableManager(int $absenceId): bool
	{
		try {
			$absence = $this->absenceMapper->find($absenceId);
		} catch (DoesNotExistException $e) {
			return false;
		}
		if ($absence->getStatus() !== Absence::STATUS_PENDING) {
			return false;
		}
		if ($this->teamResolver->hasAssignableManagerForEmployee($absence->getUserId())) {
			return false;
		}
		$this->autoApproveForNoManager($absence);
		return true;
	}

	/**
	 * Parse date string - supports both ISO (yyyy-mm-dd) and German format (dd.mm.yyyy)
	 *
	 * @param string $dateString Date string in either format
	 * @return \DateTime
	 * @throws \Exception if date cannot be parsed
	 */
	private function parseDate(string $dateString): \DateTime
	{
		$dateString = trim($dateString);
		if ($dateString === '') {
			throw new \Exception($this->l10n->t('Date is required and cannot be empty'));
		}

		// Try German format first (dd.mm.yyyy)
		if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', $dateString, $matches)) {
			$day = (int)$matches[1];
			$month = (int)$matches[2];
			$year = (int)$matches[3];
			
			// Validate date
			if (!checkdate($month, $day, $year)) {
				throw new \Exception($this->l10n->t('Invalid date: %s', [$dateString]));
			}
			
			return new \DateTime(sprintf('%04d-%02d-%02d', $year, $month, $day));
		}
		
		// Strict ISO format only (yyyy-mm-dd). Reject ambiguous or relative strings.
		$iso = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateString);
		$isoErrors = \DateTimeImmutable::getLastErrors();
		$isoIsValid = $iso !== false
			&& ($isoErrors === false || (($isoErrors['warning_count'] ?? 0) === 0 && ($isoErrors['error_count'] ?? 0) === 0))
			&& $iso->format('Y-m-d') === $dateString;
		if ($isoIsValid) {
			return new \DateTime($iso->format('Y-m-d'));
		}

		throw new \Exception($this->l10n->t('Invalid date format. Expected yyyy-mm-dd or dd.mm.yyyy: %s', [$dateString]));
	}

	private function assertAbsenceMutable(Absence $absence): void
	{
		if ($this->monthClosureService === null) {
			return;
		}

		$startDate = $absence->getStartDate();
		$endDate = $absence->getEndDate();
		if ($startDate === null || $endDate === null) {
			throw new \Exception($this->l10n->t('Start date or end date is missing for this absence.'));
		}

		$endDateInclusive = clone $endDate;
		$endDateInclusive->setTime(23, 59, 59);
		$this->monthClosureService->assertDateRangeMutable($absence->getUserId(), $startDate, $endDateInclusive);
	}

	/**
	 * Canonicalize request fraction/slot fields into a day shape
	 * (AZC-HALF-DAY-SLOTS-BOUNDARIES). Pure mapping — the enabled-gate and
	 * range rules live in the debit resolvers to preserve error precedence.
	 *
	 * @param array<string, mixed> $data
	 * @throws BusinessRuleException
	 */
	private function canonicalDayShape(array $data, \DateTimeInterface $start, \DateTimeInterface $end, string $invalidCode = Constants::HALF_DAY_INVALID): array
	{
		try {
			return AbsenceDayShape::canonicalize($data, $start, $end);
		} catch (ShapeInputException $e) {
			switch ($e->getMessage()) {
				case AbsenceDayShape::ERR_SLOT:
					throw new BusinessRuleException(
						$this->l10n->t('Invalid day slot. Use morning or afternoon.'),
						Constants::HALF_DAY_SLOT_INVALID
					);
				case AbsenceDayShape::ERR_SLOT_GHOST:
					throw new BusinessRuleException(
						$this->l10n->t('A morning/afternoon slot only makes sense together with a half day.'),
						Constants::HALF_DAY_SLOT_INVALID
					);
				case AbsenceDayShape::ERR_END_ON_SINGLE:
				case AbsenceDayShape::ERR_CONFLICT:
				default:
					throw new BusinessRuleException(
						$this->l10n->t('Invalid day fraction. Use full day or half day.'),
						$invalidCode
					);
			}
		}
	}

	/**
	 * Entitlement-bound types own their fraction contract (EC-14): the new
	 * boundary/slot fields are not part of it — fail loud, never silently
	 * drop them into a shape the entitlement path cannot see.
	 *
	 * @param array<string, mixed> $data
	 * @throws BusinessRuleException
	 */
	private function assertNoBoundaryShapeInput(array $data): void
	{
		foreach (['day_slot', 'start_day_fraction', 'start_day_slot', 'end_day_fraction', 'end_day_slot'] as $key) {
			$v = $data[$key] ?? null;
			if ($v === null || $v === '' || (is_array($v) && $v === [])) {
				continue;
			}
			throw new BusinessRuleException(
				$this->l10n->t('Half-day boundary options are not available for this absence type.'),
				Constants::HALF_DAY_INVALID
			);
		}
	}

	/**
	 * Day-shape derived from a stored entity's explicit columns (tx rechecks,
	 * update-overlap). Fraction<1 only when a column is set — NULL means full.
	 */
	private function entityDayShape(Absence $a): array
	{
		$start = $a->getStartDate();
		$end = $a->getEndDate();
		$single = $start !== null && $end !== null
			&& $start->format('Y-m-d') === $end->format('Y-m-d');
		$sF = $a->getStartDayFraction();
		$eF = $a->getEndDayFraction();
		$sFv = ($sF !== null && is_finite((float)$sF)) ? (float)$sF : 1.0;
		$eFv = (!$single && $eF !== null && is_finite((float)$eF)) ? (float)$eF : 1.0;
		return [
			'single' => $single,
			'start_fraction' => $sFv,
			'start_slot' => $sFv < 1.0 - AbsenceDayShape::EPS ? $a->getStartDaySlot() : null,
			'end_fraction' => $eFv,
			'end_slot' => $eFv < 1.0 - AbsenceDayShape::EPS ? $a->getEndDaySlot() : null,
			'fractional' => $sFv < 1.0 - AbsenceDayShape::EPS || $eFv < 1.0 - AbsenceDayShape::EPS,
		];
	}

	/**
	 * Coverage shape for the in-transaction overlap check. Hour-mode rows
	 * claim a share-of-day (min(M,P)/P) under the 'hours' pseudo-slot —
	 * entityDayShape alone would flatten them to a full-day cover and
	 * wrongly reject legal coexistence.
	 */
	private function entityDayShapeForCoverage(string $userId, Absence $a): array
	{
		if (!$this->isHourModeAbsence($a)) {
			return $this->entityDayShape($a);
		}
		$coverage = $this->hourModeCoverageShare($userId, $a);
		return [
			'single' => true,
			'start_fraction' => $coverage,
			'start_slot' => 'hours',
			'end_fraction' => 1.0,
			'end_slot' => null,
			'fractional' => $coverage < 1.0 - AbsenceDayShape::EPS,
		];
	}

	/**
	 * Persist the four fraction/slot columns from a canonical shape.
	 * Full boundaries normalize to NULL ("nothing special stored").
	 */
	private function applyDayShapeColumns(Absence $absence, array $shape): void
	{
		[$sF, $sS, $eF, $eS] = AbsenceDayShape::columnsForShape($shape);
		$absence->setStartDayFraction($sF);
		$absence->setStartDaySlot($sS);
		$absence->setEndDayFraction($eF);
		$absence->setEndDaySlot($eS);
	}

	/**
	 * Shorten shape lifecycle (EC-13 + slots-boundaries): moves the end date
	 * to $newEnd, re-derives the four shape columns via
	 * columnsInheritedForRange, and returns the recomputed debit for the
	 * kept range.
	 *
	 * Boundary fractions belong to concrete calendar days: the start day
	 * already happened — a stored start fraction stays truthful and keeps
	 * reducing the debit. The new end was an interior day, which is always
	 * full, so a stored end fraction/slot is stale and is cleared
	 * (a fraction never "travels" to a different day). Debit and columns
	 * are recomputed together — they can never drift.
	 *
	 * The source snapshot happens BEFORE the end date is mutated, the same
	 * contract as convertVacationToSick.
	 */
	private function applyShortenedRangeShape(Absence $absence, string $userId, \DateTime $newEnd): float
	{
		$shapeSource = clone $absence;
		$absence->setEndDate($newEnd);
		[$sF, $sS, $eF, $eS] = AbsenceDayShape::columnsInheritedForRange(
			$shapeSource,
			$shapeSource->getStartDate(),
			$newEnd
		);
		$absence->setStartDayFraction($sF);
		$absence->setStartDaySlot($sS);
		$absence->setEndDayFraction($eF);
		$absence->setEndDaySlot($eS);
		$debit = AbsenceDayShape::debitForShape(
			$this->entityDayShape($absence),
			$userId,
			$absence->getStartDate(),
			$newEnd,
			fn (\DateTimeInterface $a, \DateTimeInterface $b): float => $this->computeWorkingDaysForUser($userId, $a, $b)
		);
		return (float)$debit['days'];
	}

	/**
	 * Slot-aware overlap authority (AZC-HALF-DAY-SLOTS-BOUNDARIES, NN-02).
	 *
	 * A calendar day may be shared only by covers that are all fractional,
	 * sum to ≤1.0 and carry distinct explicit slots (am/pm). Everything
	 * else is a conflict. The candidate coverage comes from the canonical
	 * request shape (validate) or the persisted entity columns (tx recheck).
	 *
	 * @param array{single: bool, start_fraction: float, start_slot: ?string, end_fraction: float, end_slot: ?string} $shape
	 * @param Absence[] $overlapping
	 * @throws \Exception overlap conflict (same wire contract as before)
	 */
	private function assertNoCoverageConflict(
		string $userId,
		\DateTime $startDate,
		\DateTime $endDate,
		array $shape,
		array $overlapping,
		string $type,
	): void {
		$sY = $startDate->format('Y-m-d');
		$eY = $endDate->format('Y-m-d');
		$fracDays = [];
		if ($shape['start_fraction'] < 1.0 - AbsenceDayShape::EPS) {
			$fracDays[$sY] = true;
		}
		if (!$shape['single'] && $shape['end_fraction'] < 1.0 - AbsenceDayShape::EPS) {
			$fracDays[$eY] = true;
		}
		$weightFor = function (string $ymd) use ($userId): float {
			$d = \DateTime::createFromFormat('!Y-m-d', $ymd) ?: new \DateTime($ymd);
			return $this->computeWorkingDaysForUser($userId, $d, $d);
		};
		$candidateCover = function (string $ymd) use ($shape, $sY, $eY): array {
			if ($shape['single'] || $ymd === $sY) {
				return [$shape['start_fraction'], $shape['start_slot']];
			}
			if ($ymd === $eY) {
				return [$shape['end_fraction'], $shape['end_slot']];
			}
			return [1.0, null];
		};

		$conflict = null; // ['row' => Absence, 'ymd' => string, 'slots' => list<?string>]
		foreach ($overlapping as $row) {
			$rs = $row->getStartDate();
			$re = $row->getEndDate();
			if ($rs === null || $re === null) {
				continue;
			}
			$aY = max($rs->format('Y-m-d'), $sY);
			$bY = min($re->format('Y-m-d'), $eY);
			if ($aY > $bY) {
				continue;
			}
			// Every shared day must be a fractional boundary of the candidate;
			// any other shared day is claimed fully by the candidate → conflict.
			if ($aY === $bY) {
				if (!isset($fracDays[$aY])) {
					$conflict = ['row' => $row, 'ymd' => $aY, 'slots' => []];
					break;
				}
				$sharedDays = [$aY];
			} else {
				if (!($aY === $sY && $bY === $eY && isset($fracDays[$sY]) && isset($fracDays[$eY])
					&& $startDate->diff($endDate)->days === 1)) {
					$conflict = ['row' => $row, 'ymd' => $aY, 'slots' => []];
					break;
				}
				$sharedDays = [$aY, $bY];
			}
			// Aggregate coverage per shared day across ALL overlapping rows.
			foreach ($sharedDays as $ymd) {
				$covers = [$candidateCover($ymd)];
				$slots = [];
				$dObj = \DateTime::createFromFormat('!Y-m-d', $ymd) ?: new \DateTime($ymd);
				foreach ($overlapping as $other) {
					$c = AbsenceDayShape::coverageOn($other, $dObj, $weightFor);
					if ($c <= AbsenceDayShape::EPS) {
						continue;
					}
					// Hour-mode rows have no am/pm slot — they claim a
					// share of the day marked by the 'hours' pseudo-slot.
					$sl = $this->isHourModeAbsence($other)
						? 'hours'
						: AbsenceDayShape::slotOn($other, $dObj);
					$covers[] = [$c, $sl];
					$slots[] = $sl;
				}
				if (!AbsenceDayShape::coversCompatibleHourAware($covers)) {
					$conflict = ['row' => $row, 'ymd' => $ymd, 'slots' => $slots];
					break 2;
				}
			}
		}

		if ($conflict === null) {
			return;
		}
		$row = $conflict['row'];
		$overlapType = $row->getType();
		$overlapStart = $row->getStartDate() ? $row->getStartDate()->format('d.m.Y') : '?';
		$overlapEnd = $row->getEndDate() ? $row->getEndDate()->format('d.m.Y') : '?';
		$overlapTypeLabel = AbsenceTypeCatalog::label($this->l10n, (string)$overlapType);
		$baseMsg = $this->l10n->t('This period overlaps with an existing %1$s (%2$s – %3$s).', [$overlapTypeLabel, $overlapStart, $overlapEnd]);
		$slot = null;
		foreach ($conflict['slots'] as $sl) {
			if ($sl === AbsenceDayShape::SLOT_AM || $sl === AbsenceDayShape::SLOT_PM) {
				$slot = $sl;
				break;
			}
		}
		if ($slot !== null) {
			$slotLabel = $slot === AbsenceDayShape::SLOT_AM
				? $this->l10n->t('morning')
				: $this->l10n->t('afternoon');
			$baseMsg .= ' ' . $this->l10n->t('It already covers the %1$s of %2$s.', [$slotLabel, (new \DateTime($conflict['ymd']))->format('d.m.Y')]);
		}
		if (in_array($type, [Absence::TYPE_SICK_LEAVE, Absence::TYPE_CHILD_SICK], true) && $overlapType === Absence::TYPE_VACATION) {
			$hint = $this->l10n->t('If you were sick during vacation, please shorten or cancel the vacation first, then submit a separate sick leave request.');
			throw new \Exception($baseMsg . ' ' . $hint);
		}
		throw new \Exception($baseMsg);
	}

	/**
	 * Conversion day carry (AZC-HALF-DAY-NON-VACATION / US-005): when the
	 * source row stores a fraction debit on a single day — e.g. a 0.5
	 * vacation — the converted sick row keeps `weight × storedFraction`
	 * regardless of whether sick leave is currently half-day enabled. The
	 * opt-in flag gates new entry UI, never historical truth. Multi-day or
	 * full-weight sources carry nothing.
	 */
	private function daysWithCarriedFraction(
		Absence $source,
		string $userId,
		\DateTime $targetStart,
		\DateTime $targetEnd,
	): float {
		$targetWeight = $this->computeWorkingDaysForUser($userId, $targetStart, $targetEnd);
		$srcDays = $source->getDays();
		$srcStart = $source->getStartDate();
		$srcEnd = $source->getEndDate();
		if ($srcDays === null
			|| $srcStart === null
			|| $srcEnd === null
			|| $srcStart->format('Y-m-d') !== $srcEnd->format('Y-m-d')) {
			return $targetWeight;
		}
		$srcWeight = $this->computeWorkingDaysForUser($userId, $srcStart, $srcStart);
		if (!is_finite($srcWeight) || $srcWeight <= 0.011) {
			return $targetWeight;
		}
		// Explicit stored fraction is the truth; only NULL-column legacy rows
		// fall back to the days/weight derivation (EC-18).
		$fraction = AbsenceDayShape::fractionForBoundary($source, $srcStart);
		if ($fraction === null) {
			$fraction = min(1.0, (float)$srcDays / $srcWeight);
		}
		if ($fraction >= 1.0 - 0.011) {
			return $targetWeight;
		}
		return round($targetWeight * $fraction, 4);
	}

	/**
	 * Org allowlist for opt-in half-day types (AZC-HALF-DAY-NON-VACATION).
	 * Fail-closed parse — see {@see HalfDayTypePolicy::enabledTypesFromRaw()}.
	 *
	 * @return list<string>
	 */
	private function halfDayEnabledTypes(): array
	{
		return HalfDayTypePolicy::enabledTypesFromConfig($this->config);
	}

	/**
	 * EC-14: a days-unit entitlement binding owns its fraction contract via
	 * the entitlement ledger ({0.25,0.5,0.75,1}); the generic opt-in gate
	 * must never run for such a type, and `days` stays full schedule weight.
	 */
	private function isEntitlementDaysBoundType(string $type): bool
	{
		return $this->specialEntitlementService?->hasActiveDaysUnitBindingForAbsenceType($type) === true;
	}

	/**
	 * Days debit for every non-vacation type (AZC-HALF-DAY-NON-VACATION).
	 *
	 * Pipeline: scrub happened upstream → entitlement-bound types return
	 * full weight → normalize day_fraction (1.0|0.5 only) → enabled gate →
	 * single-day guard → days = schedule/workday weight × fraction.
	 *
	 * @param array<string, mixed> $data
	 * @throws BusinessRuleException|\Exception
	 */
	private function resolveNonVacationDaysDebit(
		string $userId,
		string $type,
		\DateTime $start,
		\DateTime $end,
		array $data,
		bool $fractionTrusted = false,
	): float {
		if ($this->isEntitlementDaysBoundType($type)) {
			$this->assertNoBoundaryShapeInput($data);
			return $this->computeWorkingDaysForUser($userId, $start, $end);
		}
		$shape = $this->canonicalDayShape($data, $start, $end, Constants::HALF_DAY_INVALID);
		if ($shape['fractional']) {
			if (!$fractionTrusted
				&& !HalfDayTypePolicy::isEnabledForType($type, $this->halfDayEnabledTypes())) {
				throw new BusinessRuleException(
					$this->l10n->t('Half-day entries are not enabled for this absence type.'),
					Constants::HALF_DAY_TYPE_NOT_ENABLED
				);
			}
			if ($shape['legacy_range_fraction']) {
				throw new BusinessRuleException(
					$this->l10n->t('A half day is only allowed when start and end are the same day. To take half of the first or last day of a longer period, use the boundary half-day options.'),
					Constants::HALF_DAY_RANGE_FORBIDDEN
				);
			}
		}
		$debit = AbsenceDayShape::debitForShape(
			$shape,
			$userId,
			$start,
			$end,
			fn (\DateTimeInterface $a, \DateTimeInterface $b): float => $this->computeWorkingDaysForUser($userId, $a, $b)
		);
		return (float)$debit['days'];
	}

	/**
	 * Single write-path authority for vacation days debit (ADR-06).
	 * Hours mode ignores day_fraction and returns calendar working-day weight.
	 * Never trusts client `days` / `working_days` (SEC-02).
	 *
	 * @param array<string, mixed> $data
	 * @throws BusinessRuleException|\Exception
	 */
	private function resolveVacationDaysDebit(
		string $userId,
		\DateTime $start,
		\DateTime $end,
		array $data,
		bool $fractionTrusted = false,
	): float {
		$w = $this->computeWorkingDaysForUser($userId, $start, $end);

		// Hours path remains authoritative for duration_hours; days column stays calendar weight.
		if ($this->vacationUnitService?->isHoursMode() === true) {
			return $w;
		}

		$shape = $this->canonicalDayShape($data, $start, $end, Constants::VAC_HALF_DAY_INVALID);

		if ($shape['fractional']
			&& !$fractionTrusted
			&& !$this->isEntitlementDaysBoundType(Absence::TYPE_VACATION)
			&& !HalfDayTypePolicy::isEnabledForType(Absence::TYPE_VACATION, $this->halfDayEnabledTypes())) {
			throw new BusinessRuleException(
				$this->l10n->t('Half-day entries are not enabled for this absence type.'),
				Constants::HALF_DAY_TYPE_NOT_ENABLED
			);
		}

		if ($shape['fractional']) {
			if ($shape['legacy_range_fraction']) {
				throw new BusinessRuleException(
					$this->l10n->t('Half-day vacation is only allowed when start and end are the same day. To take half of the first or last day of a longer period, use the boundary half-day options.'),
					Constants::VAC_HALF_DAY_RANGE_FORBIDDEN
				);
			}
			$debit = AbsenceDayShape::debitForShape(
				$shape,
				$userId,
				$start,
				$end,
				fn (\DateTimeInterface $a, \DateTimeInterface $b): float => $this->computeWorkingDaysForUser($userId, $a, $b)
			);
			// Vacation keeps its absolute-0.5 semantic: a halved day must be a
			// full working day, so weight × 0.5 = 0.5 exactly. Generalized per
			// halved boundary day (AZC-HALF-DAY-SLOTS-BOUNDARIES AC-S6/S7).
			if ($shape['start_fraction'] < 1.0 - AbsenceDayShape::EPS
				&& $debit['start_weight'] < 0.999) {
				throw new BusinessRuleException(
					$this->l10n->t('This day is not a full working day; half-day vacation cannot be booked.'),
					Constants::VAC_HALF_DAY_NON_WORKING
				);
			}
			if (!$shape['single'] && $shape['end_fraction'] < 1.0 - AbsenceDayShape::EPS
				&& $debit['end_weight'] < 0.999) {
				throw new BusinessRuleException(
					$this->l10n->t('This day is not a full working day; half-day vacation cannot be booked.'),
					Constants::VAC_HALF_DAY_NON_WORKING
				);
			}
			$debitDays = (float)$debit['days'];
		} else {
			if ($w < 0.01) {
				throw new \Exception($this->l10n->t('Vacation must include at least one working day. The selected period contains only weekends or public holidays.'));
			}
			$debitDays = $w;
		}

		// Defensive write-path integrity (should always hold when only this helper sets days).
		$probe = new Absence();
		$probe->setStartDate(clone $start);
		$probe->setEndDate(clone $end);
		$probe->setDays($debitDays);
		if ($shape['fractional']) {
			[$psF, $psS, $peF, $peS] = AbsenceDayShape::columnsForShape($shape);
			$probe->setStartDayFraction($psF);
			$probe->setStartDaySlot($psS);
			$probe->setEndDayFraction($peF);
			$probe->setEndDaySlot($peS);
		}
		if (!VacationAllocationService::isTrustedStoredVacationDays($probe, $debitDays, $w)) {
			throw new BusinessRuleException(
				$this->l10n->t('Vacation day amount is inconsistent with the selected dates.'),
				Constants::VAC_HALF_DAY_INTEGRITY
			);
		}

		return $debitDays;
	}

	/**
	 * Stored day fraction for the edit form ('0.5' or '1').
	 *
	 * Weight-aware mirror of the update path's trusted-preserve derivation:
	 * a stored half on a half-weight working day persists days = weight × 0.5
	 * (e.g. 0.25), so a literal days≈0.5 check would mislabel it "Full day"
	 * and inflate the debit on the next save. Returns '1' for multi-day rows,
	 * null days, and non-working days (weight 0).
	 */
	public function storedDayFraction(Absence $absence): string
	{
		$days = $absence->getDays();
		$start = $absence->getStartDate();
		$end = $absence->getEndDate();
		if ($days === null || !$start || !$end
			|| $start->format('Y-m-d') !== $end->format('Y-m-d')) {
			return '1';
		}
		$weight = $this->computeWorkingDaysForUser($absence->getUserId(), $start, $start);
		if ($weight <= 0.011) {
			return '1';
		}
		return abs(((float)$days / $weight) - 0.5) <= 0.011 ? '0.5' : '1';
	}

	/**
	 * Compute working days per year for a date range (excludes weekends and German public holidays)
	 *
	 * @param \DateTime $start
	 * @param \DateTime $end
	 * @return array<int, float> year => working days
	 */
	private function computeWorkingDaysPerYear(\DateTime $start, \DateTime $end, string $userId): array
	{
		if ($this->scheduledWorkdayCounter !== null) {
			return $this->scheduledWorkdayCounter->daysPerYearForUser($userId, $start, $end);
		}
		return $this->holidayCalendarService->computeWorkingDaysPerYearForUser($userId, $start, $end);
	}

	/**
	 * Compute working days for a user absence, taking into account
	 * company-wide holidays (full and half days).
	 */
	private function computeWorkingDaysForUser(string $userId, \DateTime $start, \DateTime $end): float
	{
		// ADR-01 (absence-day-accuracy-pack-2026-11): weekday_schedule wins;
		// Mon–Fri stays the documented fallback inside the counter.
		if ($this->scheduledWorkdayCounter !== null) {
			return $this->scheduledWorkdayCounter->daysForUser($userId, $start, $end);
		}
		return $this->holidayCalendarService->computeWorkingDaysForUser($userId, $start, $end);
	}

	/**
	 * Build notification payload with a reliable working-day count for display.
	 *
	 * @return array{id: int|null, absence_id: int|null, type: string, start_date: string|null, end_date: string|null, days: float}
	 */
	private function buildAbsenceNotificationData(Absence $absence): array
	{
		return AbsenceNotificationPayload::fromAbsence(
			$absence,
			$this->getWorkingDaysForDisplay($absence)
		);
	}

	/**
	 * Get working days for display (state-aware).
	 * Uses stored days when set; otherwise computes via HolidayService
	 * for consistency with vacation stats and company/state holidays.
	 */
	/**
	 * Convert an approved vacation absence (partially or fully) into sick leave.
	 *
	 * Atomic composition of shorten/split + sick creation so a failed step never
	 * leaves the employee without coverage or with a lost vacation debit:
	 * - sick range == vacation range  → vacation cancelled + sick for whole range
	 * - sick touches the end           → vacation shortened (end = sickStart−1)
	 * - sick touches the start         → vacation start moved (start = sickEnd+1)
	 * - sick strictly inside           → mid-split: vacation head kept + tail
	 *   re-created as a second approved vacation row + sick in the middle
	 *
	 * Role matrix (spec vacation-to-sick-conversion-2026-10):
	 * - owner flow  : caller must own the absence; vacation must be running
	 *   (start ≤ today); the sick row is created *pending* (normal approval —
	 *   no self-approval bypass). Not-yet-started vacations keep the existing
	 *   cancel + new-request path.
	 * - manager flow: caller's scope was already verified by the controller;
	 *   retroactive conversions allowed; sick row is created *approved*.
	 *
	 * Optimistic locking: `$expectedUpdatedAt` must equal the absence's current
	 * updatedAt (ISO-8601); a drift answers 409 revision_stale — second submit
	 * of the same conversion therefore cannot double-post.
	 *
	 * @param array<string,mixed> $data sickStart, sickEnd, expectedUpdatedAt,
	 *        reason?, dryRun?
	 * @return array{vacation: array<string,mixed>, sick: array<string,mixed>, tail: ?array<string,mixed>}
	 * @throws \Exception
	 */
	public function convertVacationToSick(int $absenceId, array $data, string $actorUserId, bool $managerFlow): array
	{
		$absence = $this->absenceMapper->find($absenceId);
		$ownerUserId = $absence->getUserId();
		if (!$managerFlow && $ownerUserId !== $actorUserId) {
			throw new DoesNotExistException($this->l10n->t('Absence not found'));
		}
		// FA-2a: fail-closed whitelist — sick-family types are the conversion
		// *target*; parental leave is a status absence. Anything else rejects
		// with a machine code instead of writing unverified side effects.
		$sourceType = (string)$absence->getType();
		if (!AbsenceTypeCatalog::isConvertibleToSick($sourceType)) {
			throw new \Exception('type_not_convertible');
		}
		$isVacation = $sourceType === Absence::TYPE_VACATION;
		if ($absence->getStatus() !== Absence::STATUS_APPROVED) {
			throw new \Exception($this->l10n->t('Only approved absences can be converted to sick leave.'));
		}

		$vacStart = $absence->getStartDate();
		$vacEnd = $absence->getEndDate();
		if (!$vacStart || !$vacEnd) {
			throw new \Exception($this->l10n->t('Start date or end date is missing for this absence.'));
		}

		$today = $this->todayDateInStorage();
		if (!$managerFlow) {
			if ($vacStart > $today) {
				throw new \Exception($isVacation
					? $this->l10n->t('For a vacation that has not started yet, please cancel it and submit a sick leave request instead.')
					: $this->l10n->t('For an absence that has not started yet, please cancel it and submit a sick leave request instead.'));
			}
			if ($vacEnd < $today) {
				throw new \Exception($isVacation
					? $this->l10n->t('This vacation has already ended. Please ask your manager or an administrator to record the sick days.')
					: $this->l10n->t('This absence has already ended. Please ask your manager or an administrator to record the sick days.'));
			}
		}

		$expected = trim((string)($data['expectedUpdatedAt'] ?? ''));
		$actualUpdatedAt = $absence->getUpdatedAt() ? $absence->getUpdatedAt()->format('c') : '';
		if ($expected === '' || $expected !== $actualUpdatedAt) {
			throw new \Exception('revision_stale');
		}

		$sickStart = $this->parseDate((string)($data['sickStart'] ?? ''));
		$sickEnd = $this->parseDate((string)($data['sickEnd'] ?? ''));
		$sickStart->setTime(0, 0, 0);
		$sickEnd->setTime(0, 0, 0);
		if ($sickStart > $sickEnd) {
			throw new \Exception($this->l10n->t('Start date cannot be after end date'));
		}
		// Day-granularity comparison: the stored vacation datetimes carry a
		// time component, the incoming sick range is date-only (00:00).
		$vs = $vacStart->format('Y-m-d');
		$ve = $vacEnd->format('Y-m-d');
		$ss = $sickStart->format('Y-m-d');
		$se = $sickEnd->format('Y-m-d');
		if ($ss < $vs || $se > $ve) {
			throw new \Exception('range_outside');
		}

		// Half-day fractions make a clean day boundary impossible to cut —
		// silently rounding a 0.5 debit up or down would corrupt the quota.
		// Vacation-only: other types re-debit by plain working-day count.
		if ($isVacation) {
			$daysStored = $absence->getDays() !== null ? (float)$absence->getDays() : null;
			$calendarDays = $this->computeWorkingDaysForUser($ownerUserId, $vacStart, $vacEnd);
			if ($daysStored !== null && abs($daysStored - $calendarDays) > 0.011 && ($sickStart != $vacStart || $sickEnd != $vacEnd)) {
				throw new \Exception('fraction_boundary');
			}
			$this->assertVacationUnitMigrationIdle();
		}
		$this->assertAbsenceMutable($absence);
		$endOfSick = clone $sickEnd;
		$endOfSick->setTime(23, 59, 59);
		if ($this->monthClosureService !== null) {
			$this->monthClosureService->assertDateRangeMutable($ownerUserId, $sickStart, $endOfSick);
		}

		$reason = isset($data['reason']) ? trim((string)$data['reason']) : '';
		if (mb_strlen($reason) > 500) {
			throw new \Exception($this->l10n->t('Reason is too long.'));
		}

		$plan = $this->planSickConversion($absence, $sickStart, $sickEnd, $ownerUserId, $managerFlow, $reason);
		// Entitlement-backed source: a mid-split would spawn a tail row without
		// a reservation of its own — a silent under-consumption. Edge cuts and
		// full cancellation are fine; interior splits reject (BQ-2).
		$entitlementConsumed = $this->specialEntitlementService?->hasLiveReservationForAbsence($absence) === true;
		if ($plan['mode'] === 'split' && $entitlementConsumed) {
			throw new \Exception('entitlement_mid_split');
		}
		if (!empty($data['dryRun']) && $data['dryRun'] !== '0' && $data['dryRun'] !== 'false') {
			return $plan['dry'];
		}

		$lockKey = $this->acquireUserMutationLock($ownerUserId);
		$monthClosureKeys = [];
		$result = null;
		try {
			// Re-read under the mutation lock — the CAS check above is
			// pre-lock — then hold the month-closure keys exclusive across
			// check→commit over BOTH the vacation and the sick window.
			$lockFresh = $this->absenceMapper->find($absenceId);
			$monthClosureKeys = array_values(array_unique(array_merge(
				$this->monthClosureLockKeys($ownerUserId, $lockFresh->getStartDate(), $lockFresh->getEndDate()),
				$this->monthClosureLockKeys($ownerUserId, $sickStart, $endOfSick)
			)));
			sort($monthClosureKeys);
			$this->acquireMonthClosureLocks($monthClosureKeys);

			$this->db->beginTransaction();
			try {
				$this->absenceMapper->lockUserAbsenceWindow($ownerUserId, $vacStart, $vacEnd);
				// Re-read under lock — the CAS check above is pre-lock, so a
				// concurrent shorten/cancel could have landed in between.
				$absence = $this->absenceMapper->find($absenceId);
				if ($absence->getStatus() !== Absence::STATUS_APPROVED
					|| !$absence->getUpdatedAt()
					|| $absence->getUpdatedAt()->format('c') !== $actualUpdatedAt) {
					throw new \Exception('revision_stale');
				}
				if ($plan['mode'] === 'split'
					&& $this->specialEntitlementService?->hasLiveReservationForAbsence($absence) === true) {
					throw new \Exception('entitlement_mid_split');
				}
				// Re-assert inside the transaction — month-finalize runs on a
				// different lock, so the pre-lock check alone is a TOCTOU.
				$this->assertAbsenceMutable($absence);
				if ($this->monthClosureService !== null) {
					$this->monthClosureService->assertDateRangeMutable($ownerUserId, $sickStart, $endOfSick);
				}
				$overlapping = $this->absenceMapper->findOverlapping($ownerUserId, $sickStart, $sickEnd, $absenceId);
				if (!empty($overlapping)) {
					throw new \Exception('overlap');
				}

				$oldData = $absence->getSummary();
				$sick = new Absence();
				$sick->setUserId($ownerUserId);
				$sick->setType(Absence::TYPE_SICK_LEAVE);
				$sick->setStartDate($sickStart);
				$sick->setEndDate($sickEnd);
				$sick->setReason($reason !== '' ? $reason : null);
				$sick->setDays($this->daysWithCarriedFraction($absence, $ownerUserId, $sickStart, $sickEnd));
				// Shape columns: snapshot the source BEFORE its dates are
				// mutated below — the sick row and any tail inherit boundary
				// fractions/slots only where they still cover the original
				// boundary day (columnsInheritedForRange, spec edge-case
				// "conversion preserves boundary halves still in range").
				$shapeSource = clone $absence;
				[$skF, $skS, $skEF, $skES] = AbsenceDayShape::columnsInheritedForRange($shapeSource, $sickStart, $sickEnd);
				$sick->setStartDayFraction($skF);
				$sick->setStartDaySlot($skS);
				$sick->setEndDayFraction($skEF);
				$sick->setEndDaySlot($skES);
				$now = $this->nowInStorage();
				if ($managerFlow) {
					$sick->setStatus(Absence::STATUS_APPROVED);
					$sick->setApprovedByUserId($actorUserId);
					$sick->setApprovedAt($now);
					$sick->setApproverComment($isVacation
						? $this->l10n->t('Converted from vacation by a manager or administrator.')
						: $this->l10n->t('Converted from an approved absence by a manager or administrator.'));
				} else {
					$sick->setStatus(Absence::STATUS_PENDING);
				}
				$sick->setCreatedAt($now);
				$sick->setUpdatedAt($now);

				$tail = null;
				if ($plan['mode'] === 'full') {
					$absence->setStatus(Absence::STATUS_CANCELLED);
					// A fully-converted row is cancelled — an open cancel
					// request is moot and must not linger on the dead row
					// (badge + dead decide buttons otherwise; QA finding).
					$absence->setCancelRequestedAt(null);
					$absence->setCancelRequestedBy(null);
					$absence->setCancelReason(null);
				} else {
					if ($plan['mode'] === 'tail' || $plan['mode'] === 'split') {
						$absence->setEndDate($plan['vacEnd']);
					}
					if ($plan['mode'] === 'head') {
						$absence->setStartDate($plan['vacStart']);
					}
					// Kept range: boundary halves survive only when that
					// boundary day is still inside the kept window — columns
					// and debit are recomputed together from the inherited
					// shape so stored days and stored shape can never drift.
					[$abF, $abS, $abEF, $abES] = AbsenceDayShape::columnsInheritedForRange(
						$shapeSource, $absence->getStartDate(), $absence->getEndDate()
					);
					$inheritedData = [
						'type' => (string)$absence->getType(),
						'start_date' => $absence->getStartDate()->format('Y-m-d'),
						'end_date' => $absence->getEndDate()->format('Y-m-d'),
						'start_day_fraction' => $abF,
						'start_day_slot' => $abS,
						'end_day_fraction' => $abEF,
						'end_day_slot' => $abES,
					];
					if ($isVacation) {
						$absence->setDays($this->resolveVacationDaysDebit(
							$ownerUserId, $absence->getStartDate(), $absence->getEndDate(), $inheritedData, true
						));
						if ($this->vacationUnitService?->isHoursMode()) {
							$this->recomputeVacationHoursAfterShorten($absence, $vacEnd, $oldData, (float)$absence->getDays());
						}
					} else {
						// Trusted inherited shape — no gate re-run (the row
						// was already validated at create). Pure shape math
						// keeps entitlement-bound types at full weight since
						// they can never carry boundary columns.
						try {
							$shape = AbsenceDayShape::canonicalize($inheritedData, $absence->getStartDate(), $absence->getEndDate());
							$debit = AbsenceDayShape::debitForShape(
								$shape, $ownerUserId, $absence->getStartDate(), $absence->getEndDate(),
								fn (\DateTimeInterface $a, \DateTimeInterface $b): float => $this->computeWorkingDaysForUser($ownerUserId, $a, $b)
							);
							$absence->setDays($debit['days']);
						} catch (ShapeInputException) {
							$absence->setDays($this->computeWorkingDaysForUser($ownerUserId, $absence->getStartDate(), $absence->getEndDate()));
						}
					}
					$absence->setStartDayFraction($abF);
					$absence->setStartDaySlot($abS);
					$absence->setEndDayFraction($abEF);
					$absence->setEndDaySlot($abES);
					if ($plan['mode'] === 'split') {
						$tail = new Absence();
						$tail->setUserId($ownerUserId);
						// The tail keeps the source type (NN-07) — a non-vacation
						// tail must never debit the vacation quota.
						$tail->setType($sourceType);
						$tail->setStartDate($plan['tailStart']);
						$tail->setEndDate($vacEnd);
						$tail->setReason($absence->getReason());
						$tail->setSubstituteUserId($absence->getSubstituteUserId());
						$tail->setStatus(Absence::STATUS_APPROVED);
						$tail->setApprovedByUserId($absence->getApprovedByUserId());
						$tail->setApprovedAt($absence->getApprovedAt());
						$tail->setApproverComment($absence->getApproverComment());
						// The tail covers the later part of the ORIGINAL
						// range — it inherits the original end-boundary half
						// (and never a start half: its first day is interior).
						[$tF, $tS, $tEF, $tES] = AbsenceDayShape::columnsInheritedForRange(
							$shapeSource, $tail->getStartDate(), $tail->getEndDate()
						);
						$tailData = [
							'type' => (string)$tail->getType(),
							'start_date' => $tail->getStartDate()->format('Y-m-d'),
							'end_date' => $tail->getEndDate()->format('Y-m-d'),
							'start_day_fraction' => $tF,
							'start_day_slot' => $tS,
							'end_day_fraction' => $tEF,
							'end_day_slot' => $tES,
						];
						if ($isVacation) {
							$tail->setDays($this->resolveVacationDaysDebit(
								$ownerUserId, $tail->getStartDate(), $tail->getEndDate(), $tailData, true
							));
							if ($this->vacationUnitService?->isHoursMode()) {
								$tail->setDurationHours(null);
								$this->applyVacationDurationHours($tail, [
									'start_date' => $tail->getStartDate()->format('Y-m-d'),
									'end_date' => $tail->getEndDate()->format('Y-m-d'),
								], (float)$tail->getDays());
							}
						} else {
							try {
								$tShape = AbsenceDayShape::canonicalize($tailData, $tail->getStartDate(), $tail->getEndDate());
								$tDebit = AbsenceDayShape::debitForShape(
									$tShape, $ownerUserId, $tail->getStartDate(), $tail->getEndDate(),
									fn (\DateTimeInterface $a, \DateTimeInterface $b): float => $this->computeWorkingDaysForUser($ownerUserId, $a, $b)
								);
								$tail->setDays($tDebit['days']);
							} catch (ShapeInputException) {
								$tail->setDays($this->computeWorkingDaysForUser($ownerUserId, $tail->getStartDate(), $tail->getEndDate()));
							}
						}
						$tail->setStartDayFraction($tF);
						$tail->setStartDaySlot($tS);
						$tail->setEndDayFraction($tEF);
						$tail->setEndDaySlot($tES);
						$tail->setCreatedAt($now);
						$tail->setUpdatedAt($now);
					}
				}
				$absence->setUpdatedAt($now);

				$updatedVacation = $this->absenceMapper->update($absence);
				$savedSick = $this->absenceMapper->insert($sick);
				$savedTail = $tail !== null ? $this->absenceMapper->insert($tail) : null;

				if ($plan['mode'] === 'full') {
					// Full conversion cancels the row — release the entitlement
					// reservation (compensating ledger) instead of repricing a
					// zero-length window on a cancelled record (NN-08).
					$this->specialEntitlementService?->releaseForAbsence($updatedVacation, $actorUserId);
				} else {
					$this->specialEntitlementService?->adjustConsumedAbsence(
						$updatedVacation,
						['start_date' => $updatedVacation->getStartDate()->format('Y-m-d'), 'end_date' => $updatedVacation->getEndDate()->format('Y-m-d')],
						$oldData,
						$actorUserId
					);
				}

				$newSummary = $updatedVacation->getSummary();
				$newSummary['converted_to_sick_absence_id'] = $savedSick->getId();
				if ($savedTail !== null) {
					$newSummary['split_tail_absence_id'] = $savedTail->getId();
				}
				$this->auditLogMapper->logAction(
					$ownerUserId,
					'absence_converted_to_sick',
					'absence',
					$updatedVacation->getId(),
					$oldData,
					$newSummary,
					$actorUserId
				);
				$sickSummary = $savedSick->getSummary();
				$sickSummary['converted_from_absence_id'] = $updatedVacation->getId();
				$this->auditLogMapper->logAction(
					$ownerUserId,
					$managerFlow ? 'absence_manager_recorded' : 'absence_created',
					'absence',
					$savedSick->getId(),
					null,
					$sickSummary,
					$actorUserId
				);
				if ($savedTail !== null) {
					$this->auditLogMapper->logAction(
						$ownerUserId,
						'absence_split_created',
						'absence',
						$savedTail->getId(),
						null,
						$savedTail->getSummary(),
						$actorUserId
					);
				}

				$this->invalidateVacationStatsAfterCommit($ownerUserId);
				$this->db->commit();

				$result = [
					'vacation' => $updatedVacation->getSummary(),
					'sick' => $savedSick->getSummary(),
					'tail' => $savedTail !== null ? $savedTail->getSummary() : null,
				];
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
		} finally {
			$this->releaseMonthClosureLocks($monthClosureKeys);
			$this->releaseUserMutationLock($lockKey);
		}

		if ($managerFlow && $this->notificationService) {
			$this->runPostCommitEffect(fn () => $this->notificationService?->notifyAbsenceApproved(
				$ownerUserId,
				$this->buildAbsenceNotificationData($savedSick)
			));
		}
		if ($this->absenceNotificationMailService) {
			$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification(
				$savedSick,
				$managerFlow ? 'manager_approved' : 'request_created',
				$actorUserId
			));
		}

		return $result;
	}

	/**
	 * Pure plan for {@see convertVacationToSick()} — also used by the dry-run
	 * preview so the dialog shows exactly what the conversion will write.
	 *
	 * @return array{mode: string, vacStart: \DateTime, vacEnd: \DateTime,
	 *               tailStart: ?\DateTime, dry: array<string,mixed>}
	 */
	private function planSickConversion(Absence $absence, \DateTime $sickStart, \DateTime $sickEnd, string $ownerUserId, bool $managerFlow, string $reason): array
	{
		$vacStart = $absence->getStartDate();
		$vacEnd = $absence->getEndDate();
		$ss = $sickStart->format('Y-m-d');
		$se = $sickEnd->format('Y-m-d');
		$mode = 'full';
		$newVacStart = clone $vacStart;
		$newVacEnd = clone $vacEnd;
		$tailStart = null;
		if ($ss === $vacStart->format('Y-m-d') && $se === $vacEnd->format('Y-m-d')) {
			$mode = 'full';
		} elseif ($se === $vacEnd->format('Y-m-d')) {
			$mode = 'tail';
			$newVacEnd = (clone $sickStart)->modify('-1 day');
		} elseif ($ss === $vacStart->format('Y-m-d')) {
			$mode = 'head';
			$newVacStart = (clone $sickEnd)->modify('+1 day');
		} else {
			$mode = 'split';
			$newVacEnd = (clone $sickStart)->modify('-1 day');
			$tailStart = (clone $sickEnd)->modify('+1 day');
		}

		return [
			'mode' => $mode,
			'vacStart' => $newVacStart,
			'vacEnd' => $newVacEnd,
			'tailStart' => $tailStart,
			'dry' => [
				'vacation' => [
					'id' => $absence->getId(),
					'action' => $mode === 'full' ? 'cancel' : ($mode === 'split' ? 'shorten_and_split' : ($mode === 'tail' ? 'shorten' : 'move_start')),
					'newStart' => $mode === 'full' ? null : $newVacStart->format('Y-m-d'),
					'newEnd' => $mode === 'full' ? null : $newVacEnd->format('Y-m-d'),
				],
				'sick' => [
					'start' => $sickStart->format('Y-m-d'),
					'end' => $sickEnd->format('Y-m-d'),
					'status' => $managerFlow ? 'approved' : 'pending',
					'days' => $this->daysWithCarriedFraction($absence, $ownerUserId, $sickStart, $sickEnd),
				],
				'tail' => $tailStart !== null ? [
					'start' => $tailStart->format('Y-m-d'),
					'end' => $vacEnd->format('Y-m-d'),
					'status' => 'approved',
				] : null,
				// Read-only probe for the dry-run preview — NOT authoritative
				// (the in-lock overlap check is the real gate, TOCTOU).
				'conflicts' => array_map(
					static fn (Absence $o) => [
						'id' => $o->getId(),
						'type' => $o->getType(),
						'start' => $o->getStartDate()?->format('Y-m-d'),
						'end' => $o->getEndDate()?->format('Y-m-d'),
					],
					$this->absenceMapper->findOverlapping($ownerUserId, $sickStart, $sickEnd, $absence->getId())
				),
			],
		];
	}

	/**
	 * FA-2b/FA-2c shared write pipeline (ADR-02): the ONLY path that turns an
	 * approved absence into a manager-driven cancellation. Both the direct
	 * manager cancel (US-404) and the approve side of an owner cancel-request
	 * (US-407) funnel through it, so the two surfaces cannot drift apart.
	 *
	 * Guards that ran pre-lock in the caller (approved + end ≥ today + CAS)
	 * are re-asserted inside the user mutation lock — the token comparison is
	 * the concurrency gate, the status/end re-read is defence in depth.
	 *
	 * @param array{requestedBy:?string,requestedAt:?string,reason:?string}|null $requestMeta
	 *        Set when the cancel executes an owner cancel-request — the flags
	 *        are cleared inside the same write and the audit names the requester.
	 */
	private function writeManagerCancellation(
		Absence $absence,
		string $actorUserId,
		string $reason,
		string $expectedRevision,
		?array $requestMeta,
		bool $allowCompleted = false,
		string $auditAction = 'absence_manager_cancelled',
		?string $operationKey = null,
		?string $requestDigest = null,
	): Absence {
		$ownerUserId = $absence->getUserId();
		$today = $this->todayDateInStorage()->format('Y-m-d');
		$lockKey = $this->acquireUserMutationLock($ownerUserId);
		$monthClosureKeys = [];
		try {
			// Re-read under the mutation lock — the entity handed in is a
			// pre-lock read — then hold the month-closure keys exclusive
			// across check→commit (see createAbsence).
			$lockFresh = $this->absenceMapper->find($absence->getId());
			$monthClosureKeys = $this->monthClosureLockKeys($ownerUserId, $lockFresh->getStartDate(), $lockFresh->getEndDate());
			$this->acquireMonthClosureLocks($monthClosureKeys);

			$this->db->beginTransaction();
			try {
				$this->absenceMapper->lockUserAbsenceWindow($ownerUserId, $absence->getStartDate(), $absence->getEndDate());
				$absence = $this->absenceMapper->find($absence->getId());
				if ($absence->getStatus() !== Absence::STATUS_APPROVED
					|| !$absence->getUpdatedAt()
					|| $absence->getUpdatedAt()->format('c') !== $expectedRevision) {
					throw new \Exception('revision_stale');
				}
				$end = $absence->getEndDate();
				if ($end === null || (!$allowCompleted && $end->format('Y-m-d') < $today)) {
					// The window closed while a request was open (FM-06) —
					// refuse the decision; flags stay for audit until the
					// owner withdraws. Completed-window corrections pass
					// $allowCompleted — the ended state IS their domain.
					throw new \Exception('already_ended');
				}
				if ($requestMeta !== null && $absence->getCancelRequestedAt() === null) {
					throw new \Exception('no_cancel_request');
				}
				// Month-finalize runs on a different lock — the mutable guard
				// must be re-asserted inside the transaction or a write could
				// slip into a month sealed after the caller's pre-check.
				$this->assertAbsenceMutable($absence);
				$oldData = $absence->getSummary();
				$absence->setStatus(Absence::STATUS_CANCELLED);
				$absence->setCancelRequestedAt(null);
				$absence->setCancelRequestedBy(null);
				$absence->setCancelReason(null);
				$absence->setUpdatedAt($this->nowInStorage());
				$updated = $this->absenceMapper->update($absence);

				// Entitlement-backed types: release the consumed reservation
				// inside the same transaction (compensating ledger, FM-03).
				$this->specialEntitlementService?->releaseForAbsence($updated, $actorUserId);

				$newSummary = $updated->getSummary();
				$newSummary['cancel_reason'] = $reason;
				if ($requestMeta !== null) {
					$newSummary['cancel_requested_by'] = $requestMeta['requestedBy'] ?? null;
					$newSummary['cancel_requested_at'] = $requestMeta['requestedAt'] ?? null;
				}
				$this->auditLogMapper->logAction(
					$ownerUserId,
					$auditAction,
					'absence',
					$updated->getId(),
					$oldData,
					$newSummary,
					$actorUserId,
					$operationKey,
					$requestDigest
				);
				$this->invalidateVacationStatsAfterCommit($ownerUserId);
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
		} finally {
			$this->releaseMonthClosureLocks($monthClosureKeys);
			$this->releaseUserMutationLock($lockKey);
		}

		if ($this->notificationService) {
			$this->runPostCommitEffect(fn () => $this->notificationService?->notifyAbsenceCancelledByManager(
				$ownerUserId,
				$this->buildAbsenceNotificationData($updated),
				$reason !== '' ? $reason : null
			));
		}
		if ($this->absenceNotificationMailService) {
			$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification(
				$updated,
				'manager_cancelled',
				$actorUserId
			));
		}

		return $updated;
	}

	/**
	 * FA-2b (US-404): manager/HR cancels an approved absence that has not
	 * ended yet, with a mandatory reason and CAS token.
	 *
	 * @return Absence|array{dry: array} Absence on write; dry plan on dryRun
	 */
	public function managerCancelApprovedAbsence(int $absenceId, array $data, string $actorUserId): Absence|array
	{
		$absence = $this->absenceMapper->find($absenceId);
		if ($absence->getStatus() !== Absence::STATUS_APPROVED) {
			throw new \Exception('not_approved');
		}
		$start = $absence->getStartDate();
		$end = $absence->getEndDate();
		$today = $this->todayDateInStorage()->format('Y-m-d');
		if ($start === null || $end === null || $end->format('Y-m-d') < $today) {
			throw new \Exception('already_ended');
		}
		$reason = trim((string)($data['reason'] ?? ''));
		if ($reason === '' || mb_strlen($reason) > 500) {
			throw new \Exception('reason_required');
		}
		$expected = trim((string)($data['expectedUpdatedAt'] ?? ''));
		$actualUpdatedAt = $absence->getUpdatedAt() ? $absence->getUpdatedAt()->format('c') : '';
		if ($expected === '' || $expected !== $actualUpdatedAt) {
			throw new \Exception('revision_stale');
		}
		$this->assertAbsenceMutable($absence);
		if ($absence->getType() === Absence::TYPE_VACATION) {
			$this->assertVacationUnitMigrationIdle();
		}
		if (!empty($data['dryRun']) && $data['dryRun'] !== '0' && $data['dryRun'] !== 'false') {
			return [
				'dry' => [
					'absence' => [
						'id' => $absence->getId(),
						'action' => 'cancel',
						'status' => Absence::STATUS_CANCELLED,
					],
					'reason' => $reason,
					'running' => $start->format('Y-m-d') <= $today,
				],
			];
		}
		return $this->writeManagerCancellation($absence, $actorUserId, $reason, $actualUpdatedAt, null);
	}

	/**
	 * FA-2c (US-406): owner files a cancellation request for a RUNNING
	 * approved absence. Status/quota stay untouched (NN-12) — only flags
	 * rotate, protected by CAS like every other mutation.
	 */
	public function requestAbsenceCancellation(int $absenceId, array $data, string $actorUserId): Absence
	{
		$absence = $this->getAbsence($absenceId, $actorUserId);
		if ($absence === null) {
			throw new DoesNotExistException($this->l10n->t('Absence not found'));
		}
		$ownerUserId = $absence->getUserId();
		if ($absence->getStatus() !== Absence::STATUS_APPROVED) {
			throw new \Exception('not_approved');
		}
		$start = $absence->getStartDate();
		$end = $absence->getEndDate();
		$today = $this->todayDateInStorage()->format('Y-m-d');
		if ($start === null || $end === null) {
			throw new \Exception('not_approved');
		}
		if ($start->format('Y-m-d') > $today) {
			// Not started yet — the direct cancel stays the single path (no
			// double track, U-4).
			throw new \Exception('use_direct_cancel');
		}
		if ($end->format('Y-m-d') < $today) {
			throw new \Exception('already_ended');
		}
		if ($absence->getCancelRequestedAt() !== null) {
			throw new \Exception('cancel_request_pending');
		}
		$reason = trim((string)($data['reason'] ?? ''));
		if ($reason === '' || mb_strlen($reason) > 500) {
			throw new \Exception('reason_required');
		}
		$expected = trim((string)($data['expectedUpdatedAt'] ?? ''));
		$actualUpdatedAt = $absence->getUpdatedAt() ? $absence->getUpdatedAt()->format('c') : '';
		if ($expected === '' || $expected !== $actualUpdatedAt) {
			throw new \Exception('revision_stale');
		}
		$this->assertAbsenceMutable($absence);

		$lockKey = $this->acquireUserMutationLock($ownerUserId);
		$monthClosureKeys = [];
		try {
			// Re-read under the mutation lock — the pre-checks above are
			// pre-lock — then hold the month-closure keys exclusive across
			// check→commit (see createAbsence).
			$lockFresh = $this->absenceMapper->find($absenceId);
			$monthClosureKeys = $this->monthClosureLockKeys($ownerUserId, $lockFresh->getStartDate(), $lockFresh->getEndDate());
			$this->acquireMonthClosureLocks($monthClosureKeys);

			$this->db->beginTransaction();
			try {
				$this->absenceMapper->lockUserAbsenceWindow($ownerUserId, $start, $end);
				$absence = $this->absenceMapper->find($absenceId);
				if ($absence->getStatus() !== Absence::STATUS_APPROVED
					|| !$absence->getUpdatedAt()
					|| $absence->getUpdatedAt()->format('c') !== $actualUpdatedAt) {
					throw new \Exception('revision_stale');
				}
				if ($absence->getCancelRequestedAt() !== null) {
					throw new \Exception('cancel_request_pending');
				}
				// Re-assert inside the transaction — see writeManagerCancellation.
				$this->assertAbsenceMutable($absence);
				$oldData = $absence->getSummary();
				$now = $this->nowInStorage();
				$absence->setCancelRequestedAt($now);
				$absence->setCancelRequestedBy($actorUserId);
				$absence->setCancelReason($reason);
				$absence->setUpdatedAt($now);
				$updated = $this->absenceMapper->update($absence);
				$this->auditLogMapper->logAction(
					$ownerUserId,
					'absence_cancel_requested',
					'absence',
					$updated->getId(),
					$oldData,
					$updated->getSummary(),
					$actorUserId
				);
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
		} finally {
			$this->releaseMonthClosureLocks($monthClosureKeys);
			$this->releaseUserMutationLock($lockKey);
		}

		// Each manager of the owner gets a decision task — state-change-bound
		// notification only (FM-07), no reminders.
		if ($this->notificationService) {
			$managers = array_unique($this->teamResolver->getManagerIdsForEmployee($ownerUserId));
			$payload = $this->buildAbsenceNotificationData($updated);
			foreach ($managers as $managerUid) {
				$this->runPostCommitEffect(fn () => $this->notificationService?->notifyAbsenceCancelRequested(
					$managerUid,
					$ownerUserId,
					$payload,
					$reason
				));
			}
		}

		return $updated;
	}

	/**
	 * FA-2c: owner withdraws their own open cancel-request — flags only, the
	 * absence stays approved. CAS-protected like every transition.
	 */
	public function withdrawAbsenceCancelRequest(int $absenceId, array $data, string $actorUserId): Absence
	{
		$absence = $this->getAbsence($absenceId, $actorUserId);
		if ($absence === null) {
			throw new DoesNotExistException($this->l10n->t('Absence not found'));
		}
		$ownerUserId = $absence->getUserId();
		if ($absence->getCancelRequestedAt() === null) {
			throw new \Exception('no_cancel_request');
		}
		$expected = trim((string)($data['expectedUpdatedAt'] ?? ''));
		$actualUpdatedAt = $absence->getUpdatedAt() ? $absence->getUpdatedAt()->format('c') : '';
		if ($expected === '' || $expected !== $actualUpdatedAt) {
			throw new \Exception('revision_stale');
		}

		$lockKey = $this->acquireUserMutationLock($ownerUserId);
		try {
			$this->db->beginTransaction();
			try {
				$this->absenceMapper->lockUserAbsenceWindow($ownerUserId, $absence->getStartDate(), $absence->getEndDate());
				$absence = $this->absenceMapper->find($absenceId);
				if (!$absence->getUpdatedAt()
					|| $absence->getUpdatedAt()->format('c') !== $actualUpdatedAt) {
					throw new \Exception('revision_stale');
				}
				if ($absence->getCancelRequestedAt() === null) {
					throw new \Exception('no_cancel_request');
				}
				$oldData = $absence->getSummary();
				$absence->setCancelRequestedAt(null);
				$absence->setCancelRequestedBy(null);
				$absence->setCancelReason(null);
				$absence->setUpdatedAt($this->nowInStorage());
				$updated = $this->absenceMapper->update($absence);
				$this->auditLogMapper->logAction(
					$ownerUserId,
					'absence_cancel_request_withdrawn',
					'absence',
					$updated->getId(),
					$oldData,
					$updated->getSummary(),
					$actorUserId
				);
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
		} finally {
			$this->releaseUserMutationLock($lockKey);
		}

		return $updated;
	}

	/**
	 * FA-2c (US-407): manager approves an open cancel-request — runs through
	 * the identical pipeline as the direct manager cancel (ADR-02, NG-05).
	 */
	public function approveAbsenceCancelRequest(int $absenceId, array $data, string $actorUserId): Absence
	{
		$absence = $this->absenceMapper->find($absenceId);
		$requestMeta = $this->assertOpenCancelRequest($absence);
		if (!AbsenceDecisionPolicy::allows($absence->getStatus(), AbsenceDecisionPolicy::ACTION_APPROVE_CANCEL_REQUEST)) {
			throw new \Exception(AbsenceDecisionPolicy::denyCode($absence->getStatus(), AbsenceDecisionPolicy::ACTION_APPROVE_CANCEL_REQUEST));
		}
		$end = $absence->getEndDate();
		$today = $this->todayDateInStorage()->format('Y-m-d');
		if ($end === null || $end->format('Y-m-d') < $today) {
			throw new \Exception('already_ended');
		}
		$expected = trim((string)($data['expectedUpdatedAt'] ?? ''));
		$actualUpdatedAt = $absence->getUpdatedAt() ? $absence->getUpdatedAt()->format('c') : '';
		if ($expected === '' || $expected !== $actualUpdatedAt) {
			throw new \Exception('revision_stale');
		}
		$this->assertAbsenceMutable($absence);
		if ($absence->getType() === Absence::TYPE_VACATION) {
			$this->assertVacationUnitMigrationIdle();
		}
		$reason = (string)($absence->getCancelReason() ?? '');
		return $this->writeManagerCancellation($absence, $actorUserId, $reason, $actualUpdatedAt, $requestMeta);
	}

	/**
	 * FA-2c (US-407): manager declines an open cancel-request — flags are
	 * cleared, the absence stays approved, the owner is notified.
	 */
	public function declineAbsenceCancelRequest(int $absenceId, array $data, string $actorUserId): Absence
	{
		$absence = $this->absenceMapper->find($absenceId);
		$this->assertOpenCancelRequest($absence);
		if (!AbsenceDecisionPolicy::allows($absence->getStatus(), AbsenceDecisionPolicy::ACTION_DECLINE_CANCEL_REQUEST)) {
			throw new \Exception(AbsenceDecisionPolicy::denyCode($absence->getStatus(), AbsenceDecisionPolicy::ACTION_DECLINE_CANCEL_REQUEST));
		}
		$ownerUserId = $absence->getUserId();
		$comment = trim((string)($data['comment'] ?? ''));
		if (mb_strlen($comment) > 500) {
			throw new \Exception('reason_too_long');
		}
		$expected = trim((string)($data['expectedUpdatedAt'] ?? ''));
		$actualUpdatedAt = $absence->getUpdatedAt() ? $absence->getUpdatedAt()->format('c') : '';
		if ($expected === '' || $expected !== $actualUpdatedAt) {
			throw new \Exception('revision_stale');
		}

		$lockKey = $this->acquireUserMutationLock($ownerUserId);
		try {
			$this->db->beginTransaction();
			try {
				$this->absenceMapper->lockUserAbsenceWindow($ownerUserId, $absence->getStartDate(), $absence->getEndDate());
				$absence = $this->absenceMapper->find($absenceId);
				if (!$absence->getUpdatedAt()
					|| $absence->getUpdatedAt()->format('c') !== $actualUpdatedAt) {
					throw new \Exception('revision_stale');
				}
				if ($absence->getCancelRequestedAt() === null) {
					throw new \Exception('no_cancel_request');
				}
				$oldData = $absence->getSummary();
				$absence->setCancelRequestedAt(null);
				$absence->setCancelRequestedBy(null);
				$absence->setCancelReason(null);
				$absence->setUpdatedAt($this->nowInStorage());
				$updated = $this->absenceMapper->update($absence);
				$newSummary = $updated->getSummary();
				if ($comment !== '') {
					$newSummary['decline_comment'] = $comment;
				}
				$this->auditLogMapper->logAction(
					$ownerUserId,
					'absence_cancel_request_declined',
					'absence',
					$updated->getId(),
					$oldData,
					$newSummary,
					$actorUserId
				);
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
		} finally {
			$this->releaseUserMutationLock($lockKey);
		}

		if ($this->notificationService) {
			$this->runPostCommitEffect(fn () => $this->notificationService?->notifyAbsenceCancelDeclined(
				$ownerUserId,
				$this->buildAbsenceNotificationData($updated),
				$comment !== '' ? $comment : null
			));
		}

		return $updated;
	}

	/**
	 * @return array{requestedBy:?string,requestedAt:?string,reason:?string}
	 */
	private function assertOpenCancelRequest(Absence $absence): array
	{
		$requestedAt = $absence->getCancelRequestedAt();
		if ($requestedAt === null) {
			throw new \Exception('no_cancel_request');
		}
		return [
			'requestedBy' => $absence->getCancelRequestedBy(),
			'requestedAt' => $requestedAt->format('c'),
			'reason' => $absence->getCancelReason(),
		];
	}

	// ------------------------------------------------------------------
	// Completed-absence corrections (optional workforce spec §9.1/§9.4)
	// ------------------------------------------------------------------
	// Same request columns/lifecycle as the running-absence cancel flow —
	// the spec explicitly forbids a second approval queue. The delta is the
	// domain window (completed = end < today in storage TZ), the policy
	// gates, the self-approval ban (AC-37: never, not even for admins) and
	// UUID operation receipts on every new command (§15.9).

	private function workforcePolicy(): WorkforcePolicyService
	{
		if ($this->workforcePolicyService === null) {
			$this->workforcePolicyService = \OCP\Server::get(WorkforcePolicyService::class);
		}
		return $this->workforcePolicyService;
	}

	/** Completed = end date strictly before today (storage-date authority). */
	private function isCompletedAbsence(Absence $absence): bool
	{
		$end = $absence->getEndDate();
		if ($end === null) {
			return false;
		}
		return $end->format('Y-m-d') < $this->todayDateInStorage()->format('Y-m-d');
	}

	/**
	 * UUID operation identity is mandatory for every new correction/hour
	 * command (§15.9) — 8-4-4-4-12 hex, ≤64 chars.
	 */
	/**
	 * Non-throwing variant of {@see requireOperationKey}: returns the key only
	 * when it is well-formed, else null — so an early replay lookup can run
	 * for honest retries while malformed input keeps the original guard
	 * order and still errors via requireOperationKey at its old position.
	 */
	private function operationKeyOrNull(array $data): ?string
	{
		try {
			return $this->requireOperationKey($data);
		} catch (\Exception) {
			return null;
		}
	}

	private function requireOperationKey(array $data): string
	{
		$key = trim((string)($data['operation_key'] ?? $data['operationKey'] ?? ''));
		if ($key === '' || strlen($key) > 64
			|| preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $key) !== 1) {
			throw new \Exception('operation_required');
		}
		return $key;
	}

	/**
	 * SHA-256 digest over the normalized semantic request body — actor,
	 * action, target and the fields that shape the outcome. Client noise
	 * (timestamps, transport metadata) never enters the digest.
	 */
	private function correctionRequestDigest(string $action, int $targetId, array $data, string $actorUserId): string
	{
		$payload = [
			'action' => $action,
			'target' => $targetId,
			'actor' => $actorUserId,
			'reason' => trim((string)($data['reason'] ?? '')),
			'comment' => trim((string)($data['comment'] ?? '')),
			'expected' => trim((string)($data['expectedUpdatedAt'] ?? '')),
		];
		return hash('sha256', (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
	}

	/**
	 * Replay lookup (§15.9): an existing receipt for this key must match
	 * actor AND digest — the same operation returns its stored result;
	 * a different body under a recycled key is a non-disclosing conflict.
	 *
	 * @return array{absence: array, replayed: true}|null stored result
	 */
	private function replayOperationReceipt(string $operationKey, string $digest, string $actorUserId): ?array
	{
		try {
			$receipt = $this->auditLogMapper->findByOperationKey($operationKey);
		} catch (DoesNotExistException) {
			return null;
		}
		if ((string)$receipt->getPerformedBy() !== $actorUserId
			|| (string)$receipt->getRequestDigest() !== $digest) {
			throw new \Exception('operation_conflict');
		}
		$summary = json_decode((string)$receipt->getNewValues(), true);
		return [
			'absence' => is_array($summary) ? $summary : [],
			'replayed' => true,
		];
	}

	/**
	 * After a rolled-back unique-key collision on operation_key the winning
	 * receipt exists — re-read it (§15.9: loser rolls back before reading).
	 */
	private function receiptAfterCollision(string $operationKey, string $digest, string $actorUserId): array
	{
		$stored = $this->replayOperationReceipt($operationKey, $digest, $actorUserId);
		if ($stored === null) {
			// Uniqueness loser but no receipt readable — retry-required beats
			// silently dropping the operation on the floor.
			throw new \Exception('retry_required');
		}
		return $stored;
	}

	private function isUniqueViolation(\Throwable $e): bool
	{
		if ($e instanceof \OCP\DB\Exception) {
			return $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION;
		}
		return false;
	}

	/**
	 * Actor gate for correction decisions and direct corrections: admins
	 * pass by role, other actors only when the scoped-manager delegation
	 * is enabled AND the owner is inside their existing approval scope.
	 * Uniform 404 shape — an unauthorized target is "not found" (§16).
	 */
	private function assertCorrectionActorAuthorized(string $actorUserId, string $ownerUserId): void
	{
		if ($actorUserId === $ownerUserId) {
			throw new \Exception('self_approval_forbidden');
		}
		$permission = $this->correctionPermissionService
			??= \OCP\Server::get(\OCA\ArbeitszeitCheck\Service\PermissionService::class);
		if ($permission->isAdmin($actorUserId)) {
			return;
		}
		if ($this->workforcePolicy()->isScopedManagerCorrectionEnabled()
			&& $permission->canDecideEntryApproval($actorUserId, $ownerUserId)) {
			return;
		}
		throw new DoesNotExistException($this->l10n->t('Absence not found'));
	}

	/**
	 * Owner files a correction request on a COMPLETED approved absence —
	 * the request columns/lifecycle are identical to the running-absence
	 * flow; the window check is inverted (must be ended, §9.4).
	 *
	 * @return Absence|array{absence:array,replayed:true}
	 */
	public function requestAbsenceCorrection(int $absenceId, array $data, string $actorUserId): Absence|array
	{
		$absence = $this->getAbsence($absenceId, $actorUserId);
		if ($absence === null) {
			throw new DoesNotExistException($this->l10n->t('Absence not found'));
		}
		if (!$this->workforcePolicy()->isEmployeeCorrectionRequestEnabled()) {
			throw new \Exception('feature_disabled');
		}
		$ownerUserId = $absence->getUserId();
		// §15.9: an idempotent retry must return the stored receipt before the
		// state guards run — the successful operation moved the state (pending
		// flag, updatedAt, later even status), so guarding first would wedge
		// every honest retry behind cancel_request_pending / revision_stale.
		// Only a well-formed key can own a receipt; malformed input keeps the
		// original guard order and still fails at requireOperationKey below.
		$operationKey = $this->operationKeyOrNull($data);
		$digest = '';
		if ($operationKey !== null) {
			$digest = $this->correctionRequestDigest('correction_request', $absenceId, $data, $actorUserId);
			if (($stored = $this->replayOperationReceipt($operationKey, $digest, $actorUserId)) !== null) {
				return $stored;
			}
		}
		if ($absence->getStatus() !== Absence::STATUS_APPROVED || !$this->isCompletedAbsence($absence)) {
			throw new \Exception('not_completed');
		}
		if ($absence->getCancelRequestedAt() !== null) {
			throw new \Exception('cancel_request_pending');
		}
		$reason = trim((string)($data['reason'] ?? ''));
		if ($reason === '' || mb_strlen($reason) > 500) {
			throw new \Exception('reason_required');
		}
		$expected = trim((string)($data['expectedUpdatedAt'] ?? ''));
		$actualUpdatedAt = $absence->getUpdatedAt() ? $absence->getUpdatedAt()->format('c') : '';
		if ($expected === '' || $expected !== $actualUpdatedAt) {
			throw new \Exception('revision_stale');
		}
		$this->assertAbsenceMutable($absence);
		if ($operationKey === null) {
			$operationKey = $this->requireOperationKey($data);
			$digest = $this->correctionRequestDigest('correction_request', $absenceId, $data, $actorUserId);
		}
		$start = $absence->getStartDate();
		$end = $absence->getEndDate();

		$lockKey = $this->acquireUserMutationLock($ownerUserId);
		$monthClosureKeys = [];
		try {
			$lockFresh = $this->absenceMapper->find($absenceId);
			$monthClosureKeys = $this->monthClosureLockKeys($ownerUserId, $lockFresh->getStartDate(), $lockFresh->getEndDate());
			$this->acquireMonthClosureLocks($monthClosureKeys);

			$this->db->beginTransaction();
			try {
				$this->absenceMapper->lockUserAbsenceWindow($ownerUserId, $start, $end);
				$absence = $this->absenceMapper->find($absenceId);
				if ($absence->getStatus() !== Absence::STATUS_APPROVED
					|| !$absence->getUpdatedAt()
					|| $absence->getUpdatedAt()->format('c') !== $actualUpdatedAt) {
					throw new \Exception('revision_stale');
				}
				if ($absence->getCancelRequestedAt() !== null) {
					throw new \Exception('cancel_request_pending');
				}
				if (!$this->isCompletedAbsence($absence)) {
					throw new \Exception('not_completed');
				}
				$this->assertAbsenceMutable($absence);
				$oldData = $absence->getSummary();
				$now = $this->nowInStorage();
				$absence->setCancelRequestedAt($now);
				$absence->setCancelRequestedBy($actorUserId);
				$absence->setCancelReason($reason);
				$absence->setUpdatedAt($now);
				$updated = $this->absenceMapper->update($absence);
				$this->auditLogMapper->logAction(
					$ownerUserId,
					'absence_correction_requested',
					'absence',
					$updated->getId(),
					$oldData,
					$updated->getSummary(),
					$actorUserId,
					$operationKey,
					$digest
				);
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				if ($this->isUniqueViolation($e)) {
					return $this->receiptAfterCollision($operationKey, $digest, $actorUserId);
				}
				throw $e;
			}
		} finally {
			$this->releaseMonthClosureLocks($monthClosureKeys);
			$this->releaseUserMutationLock($lockKey);
		}

		if ($this->notificationService) {
			$managers = array_unique($this->teamResolver->getManagerIdsForEmployee($ownerUserId));
			$payload = $this->buildAbsenceNotificationData($updated);
			foreach ($managers as $managerUid) {
				$this->runPostCommitEffect(fn () => $this->notificationService?->notifyAbsenceCancelRequested(
					$managerUid,
					$ownerUserId,
					$payload,
					$reason
				));
			}
		}

		return $updated;
	}

	/**
	 * Owner withdraws their open correction request on a completed absence.
	 * Withdraw is a safe undo and stays available even after the org
	 * disables the request toggle — it only restores the prior state.
	 *
	 * @return Absence|array{absence:array,replayed:true}
	 */
	public function withdrawAbsenceCorrectionRequest(int $absenceId, array $data, string $actorUserId): Absence|array
	{
		$absence = $this->getAbsence($absenceId, $actorUserId);
		if ($absence === null) {
			throw new DoesNotExistException($this->l10n->t('Absence not found'));
		}
		$ownerUserId = $absence->getUserId();
		// §15.9: replay before the state guards — after a successful withdraw
		// the cancel flags are cleared, so a retry must answer with the
		// stored receipt, not no_cancel_request / revision_stale.
		$operationKey = $this->operationKeyOrNull($data);
		$digest = '';
		if ($operationKey !== null) {
			$digest = $this->correctionRequestDigest('correction_withdraw', $absenceId, $data, $actorUserId);
			if (($stored = $this->replayOperationReceipt($operationKey, $digest, $actorUserId)) !== null) {
				return $stored;
			}
		}
		if ($absence->getCancelRequestedAt() === null || !$this->isCompletedAbsence($absence)) {
			throw new \Exception('no_cancel_request');
		}
		$expected = trim((string)($data['expectedUpdatedAt'] ?? ''));
		$actualUpdatedAt = $absence->getUpdatedAt() ? $absence->getUpdatedAt()->format('c') : '';
		if ($expected === '' || $expected !== $actualUpdatedAt) {
			throw new \Exception('revision_stale');
		}
		if ($operationKey === null) {
			$operationKey = $this->requireOperationKey($data);
			$digest = $this->correctionRequestDigest('correction_withdraw', $absenceId, $data, $actorUserId);
		}

		$lockKey = $this->acquireUserMutationLock($ownerUserId);
		try {
			$this->db->beginTransaction();
			try {
				$this->absenceMapper->lockUserAbsenceWindow($ownerUserId, $absence->getStartDate(), $absence->getEndDate());
				$absence = $this->absenceMapper->find($absenceId);
				if (!$absence->getUpdatedAt()
					|| $absence->getUpdatedAt()->format('c') !== $actualUpdatedAt) {
					throw new \Exception('revision_stale');
				}
				if ($absence->getCancelRequestedAt() === null) {
					throw new \Exception('no_cancel_request');
				}
				$oldData = $absence->getSummary();
				$absence->setCancelRequestedAt(null);
				$absence->setCancelRequestedBy(null);
				$absence->setCancelReason(null);
				$absence->setUpdatedAt($this->nowInStorage());
				$updated = $this->absenceMapper->update($absence);
				$this->auditLogMapper->logAction(
					$ownerUserId,
					'absence_correction_withdrawn',
					'absence',
					$updated->getId(),
					$oldData,
					$updated->getSummary(),
					$actorUserId,
					$operationKey,
					$digest
				);
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				if ($this->isUniqueViolation($e)) {
					return $this->receiptAfterCollision($operationKey, $digest, $actorUserId);
				}
				throw $e;
			}
		} finally {
			$this->releaseUserMutationLock($lockKey);
		}

		return $updated;
	}

	/**
	 * Manager/HR approves an open correction request on a completed
	 * absence — same write pipeline as the running cancel decision, with
	 * the completed window allowed and the self-approval ban enforced.
	 *
	 * @return Absence|array{absence:array,replayed:true}
	 */
	public function approveAbsenceCorrectionRequest(int $absenceId, array $data, string $actorUserId): Absence|array
	{
		$absence = $this->absenceMapper->find($absenceId);
		if (!$this->workforcePolicy()->isPastCorrectionEnabled()) {
			throw new \Exception('feature_disabled');
		}
		$ownerUserId = $absence->getUserId();
		$this->assertCorrectionActorAuthorized($actorUserId, $ownerUserId);
		// §15.9: replay before the open-request/state guards — a decided
		// request has no open flags anymore, so an honest retry must return
		// the stored receipt instead of no_cancel_request / revision_stale.
		$operationKey = $this->operationKeyOrNull($data);
		$digest = '';
		if ($operationKey !== null) {
			$digest = $this->correctionRequestDigest('correction_approve', $absenceId, $data, $actorUserId);
			if (($stored = $this->replayOperationReceipt($operationKey, $digest, $actorUserId)) !== null) {
				return $stored;
			}
		}
		$requestMeta = $this->assertOpenCancelRequest($absence);
		if (!AbsenceDecisionPolicy::allows($absence->getStatus(), AbsenceDecisionPolicy::ACTION_APPROVE_CORRECTION_REQUEST) || !$this->isCompletedAbsence($absence)) {
			throw new \Exception('not_completed');
		}
		$expected = trim((string)($data['expectedUpdatedAt'] ?? ''));
		$actualUpdatedAt = $absence->getUpdatedAt() ? $absence->getUpdatedAt()->format('c') : '';
		if ($expected === '' || $expected !== $actualUpdatedAt) {
			throw new \Exception('revision_stale');
		}
		$this->assertAbsenceMutable($absence);
		if ($absence->getType() === Absence::TYPE_VACATION) {
			$this->assertVacationUnitMigrationIdle();
		}
		if ($operationKey === null) {
			$operationKey = $this->requireOperationKey($data);
			$digest = $this->correctionRequestDigest('correction_approve', $absenceId, $data, $actorUserId);
		}
		$reason = (string)($absence->getCancelReason() ?? '');
		try {
			return $this->writeManagerCancellation(
				$absence,
				$actorUserId,
				$reason,
				$actualUpdatedAt,
				$requestMeta,
				true,
				'absence_correction_approved',
				$operationKey,
				$digest
			);
		} catch (\Throwable $e) {
			if ($this->isUniqueViolation($e)) {
				return $this->receiptAfterCollision($operationKey, $digest, $actorUserId);
			}
			throw $e;
		}
	}

	/**
	 * Manager/HR declines an open correction request on a completed
	 * absence — flags clear, record stays approved, owner is notified.
	 *
	 * @return Absence|array{absence:array,replayed:true}
	 */
	public function declineAbsenceCorrectionRequest(int $absenceId, array $data, string $actorUserId): Absence|array
	{
		$absence = $this->absenceMapper->find($absenceId);
		if (!$this->workforcePolicy()->isPastCorrectionEnabled()) {
			throw new \Exception('feature_disabled');
		}
		$ownerUserId = $absence->getUserId();
		$this->assertCorrectionActorAuthorized($actorUserId, $ownerUserId);
		// §15.9: replay before the open-request/state guards — a decided
		// request has no open flags anymore, so an honest retry must return
		// the stored receipt instead of no_cancel_request / revision_stale.
		$operationKey = $this->operationKeyOrNull($data);
		$digest = '';
		if ($operationKey !== null) {
			$digest = $this->correctionRequestDigest('correction_decline', $absenceId, $data, $actorUserId);
			if (($stored = $this->replayOperationReceipt($operationKey, $digest, $actorUserId)) !== null) {
				return $stored;
			}
		}
		$this->assertOpenCancelRequest($absence);
		if (!AbsenceDecisionPolicy::allows($absence->getStatus(), AbsenceDecisionPolicy::ACTION_DECLINE_CORRECTION_REQUEST) || !$this->isCompletedAbsence($absence)) {
			throw new \Exception('not_completed');
		}
		$comment = trim((string)($data['comment'] ?? ''));
		if (mb_strlen($comment) > 500) {
			throw new \Exception('reason_too_long');
		}
		$expected = trim((string)($data['expectedUpdatedAt'] ?? ''));
		$actualUpdatedAt = $absence->getUpdatedAt() ? $absence->getUpdatedAt()->format('c') : '';
		if ($expected === '' || $expected !== $actualUpdatedAt) {
			throw new \Exception('revision_stale');
		}
		if ($operationKey === null) {
			$operationKey = $this->requireOperationKey($data);
			$digest = $this->correctionRequestDigest('correction_decline', $absenceId, $data, $actorUserId);
		}

		$lockKey = $this->acquireUserMutationLock($ownerUserId);
		try {
			$this->db->beginTransaction();
			try {
				$this->absenceMapper->lockUserAbsenceWindow($ownerUserId, $absence->getStartDate(), $absence->getEndDate());
				$absence = $this->absenceMapper->find($absenceId);
				if (!$absence->getUpdatedAt()
					|| $absence->getUpdatedAt()->format('c') !== $actualUpdatedAt) {
					throw new \Exception('revision_stale');
				}
				if ($absence->getCancelRequestedAt() === null) {
					throw new \Exception('no_cancel_request');
				}
				$oldData = $absence->getSummary();
				$absence->setCancelRequestedAt(null);
				$absence->setCancelRequestedBy(null);
				$absence->setCancelReason(null);
				$absence->setUpdatedAt($this->nowInStorage());
				$updated = $this->absenceMapper->update($absence);
				$newSummary = $updated->getSummary();
				if ($comment !== '') {
					$newSummary['decline_comment'] = $comment;
				}
				$this->auditLogMapper->logAction(
					$ownerUserId,
					'absence_correction_declined',
					'absence',
					$updated->getId(),
					$oldData,
					$newSummary,
					$actorUserId,
					$operationKey,
					$digest
				);
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				if ($this->isUniqueViolation($e)) {
					return $this->receiptAfterCollision($operationKey, $digest, $actorUserId);
				}
				throw $e;
			}
		} finally {
			$this->releaseUserMutationLock($lockKey);
		}

		if ($this->notificationService) {
			$this->runPostCommitEffect(fn () => $this->notificationService?->notifyAbsenceCancelDeclined(
				$ownerUserId,
				$this->buildAbsenceNotificationData($updated),
				$comment !== '' ? $comment : null
			));
		}

		return $updated;
	}

	/**
	 * HR/scoped-manager direct correction ("Cancel recorded absence") on a
	 * COMPLETED approved absence — no request round-trip. Self-correction
	 * is always forbidden, even for admins (AC-37).
	 *
	 * @return Absence|array{absence:array,replayed:true}
	 */
	public function managerCorrectCompletedAbsence(int $absenceId, array $data, string $actorUserId): Absence|array
	{
		$absence = $this->absenceMapper->find($absenceId);
		if (!$this->workforcePolicy()->isPastCorrectionEnabled()) {
			throw new \Exception('feature_disabled');
		}
		$ownerUserId = $absence->getUserId();
		$this->assertCorrectionActorAuthorized($actorUserId, $ownerUserId);
		// §15.9: replay before the state guards — a completed direct
		// correction already changed status/updatedAt, so a retry must
		// return the stored receipt instead of not_completed / revision_stale.
		$operationKey = $this->operationKeyOrNull($data);
		$digest = '';
		if ($operationKey !== null) {
			$digest = $this->correctionRequestDigest('correction_direct', $absenceId, $data, $actorUserId);
			if (($stored = $this->replayOperationReceipt($operationKey, $digest, $actorUserId)) !== null) {
				return $stored;
			}
		}
		if ($absence->getStatus() !== Absence::STATUS_APPROVED || !$this->isCompletedAbsence($absence)) {
			throw new \Exception('not_completed');
		}
		$reason = trim((string)($data['reason'] ?? ''));
		if ($reason === '' || mb_strlen($reason) > 500) {
			throw new \Exception('reason_required');
		}
		$expected = trim((string)($data['expectedUpdatedAt'] ?? ''));
		$actualUpdatedAt = $absence->getUpdatedAt() ? $absence->getUpdatedAt()->format('c') : '';
		if ($expected === '' || $expected !== $actualUpdatedAt) {
			throw new \Exception('revision_stale');
		}
		$this->assertAbsenceMutable($absence);
		if ($absence->getType() === Absence::TYPE_VACATION) {
			$this->assertVacationUnitMigrationIdle();
		}
		if ($operationKey === null) {
			$operationKey = $this->requireOperationKey($data);
			$digest = $this->correctionRequestDigest('correction_direct', $absenceId, $data, $actorUserId);
		}
		try {
			return $this->writeManagerCancellation(
				$absence,
				$actorUserId,
				$reason,
				$actualUpdatedAt,
				null,
				true,
				'absence_correction_direct',
				$operationKey,
				$digest
			);
		} catch (\Throwable $e) {
			if ($this->isUniqueViolation($e)) {
				return $this->receiptAfterCollision($operationKey, $digest, $actorUserId);
			}
			throw $e;
		}
	}

	/**
	 * FA-MSHORTEN (US-407): manager/HR shortens a running approved absence
	 * (early return). Same business rules as the owner shorten, but the
	 * actor is the manager — scope was verified by the controller; a
	 * mandatory reason + CAS token is required for auditability.
	 *
	 * @param array<string,mixed> $data end_date, expectedUpdatedAt, reason
	 */
	public function managerShortenAbsence(int $id, array $data, string $actorUserId): Absence
	{
		$absence = $this->absenceMapper->find($id);
		if ($absence->getStatus() !== Absence::STATUS_APPROVED) {
			throw new \Exception('not_approved');
		}
		$startDate = $absence->getStartDate();
		$originalEndDate = $absence->getEndDate();
		if (!$startDate || !$originalEndDate) {
			throw new \Exception('not_approved');
		}
		// Calendar-date comparison — see shortenAbsence() for why instants skew.
		$todayYmd = $this->todayDateInStorage()->format('Y-m-d');
		if ($startDate->format('Y-m-d') > $todayYmd) {
			throw new \Exception('not_started');
		}
		if ($originalEndDate->format('Y-m-d') <= $todayYmd) {
			throw new \Exception('already_ended');
		}
		$reason = trim((string)($data['reason'] ?? ''));
		if ($reason === '' || mb_strlen($reason) > 500) {
			throw new \Exception('reason_required');
		}
		$expected = trim((string)($data['expectedUpdatedAt'] ?? ''));
		$actualUpdatedAt = $absence->getUpdatedAt() ? $absence->getUpdatedAt()->format('c') : '';
		if ($expected === '' || $expected !== $actualUpdatedAt) {
			throw new \Exception('revision_stale');
		}
		$newEnd = $this->parseDate((string)($data['end_date'] ?? ''));
		$newEnd->setTime(0, 0, 0);
		if ($newEnd < (clone $startDate)->setTime(0, 0, 0)) {
			throw new \Exception('end_before_start');
		}
		if ($newEnd >= (clone $originalEndDate)->setTime(0, 0, 0)) {
			throw new \Exception('end_not_earlier');
		}
		$ownerUserId = $absence->getUserId();

		$lockKey = $this->acquireUserMutationLock($ownerUserId);
		$monthClosureKeys = [];
		try {
			$monthClosureKeys = $this->monthClosureLockKeys($ownerUserId, $startDate, $originalEndDate);
			$this->acquireMonthClosureLocks($monthClosureKeys);
			$this->db->beginTransaction();
			try {
				$this->absenceMapper->lockUserAbsenceWindow($ownerUserId, $startDate, $originalEndDate);
				$absence = $this->absenceMapper->find($id);
				if ($absence->getStatus() !== Absence::STATUS_APPROVED
					|| !$absence->getUpdatedAt()
					|| $absence->getUpdatedAt()->format('c') !== $actualUpdatedAt) {
					throw new \Exception('revision_stale');
				}
				// FM-05: an open owner cancellation request wins — the manager
				// must decide it, not shorten around it.
				if ($absence->getCancelRequestedAt() !== null) {
					throw new \Exception('cancel_request_pending');
				}
				$this->assertAbsenceMutable($absence);
				if ($absence->getType() === Absence::TYPE_VACATION) {
					$this->assertVacationUnitMigrationIdle();
				}
				$oldData = $absence->getSummary();
				$absence->setDays($this->applyShortenedRangeShape($absence, $ownerUserId, $newEnd));
				if ($absence->getType() === Absence::TYPE_VACATION) {
					// DC-04: hours-mode duration_hours follows the shortened
					// range, same rule as the owner shorten path.
					$this->recomputeVacationHoursAfterShorten(
						$absence, $originalEndDate, $oldData, (float)$absence->getDays()
					);
				}
				$absence->setUpdatedAt($this->nowInStorage());
				$updated = $this->absenceMapper->update($absence);
				$this->specialEntitlementService?->adjustConsumedAbsence(
					$updated,
					['end_date' => $newEnd->format('Y-m-d')],
					$oldData,
					$actorUserId
				);
				$newSummary = $updated->getSummary();
				$newSummary['shorten_reason'] = $reason;
				$this->auditLogMapper->logAction(
					$ownerUserId,
					'absence_manager_shortened',
					'absence',
					$updated->getId(),
					$oldData,
					$newSummary,
					$actorUserId
				);
				$this->invalidateVacationStatsAfterCommit($ownerUserId);
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
		} finally {
			$this->releaseMonthClosureLocks($monthClosureKeys);
			$this->releaseUserMutationLock($lockKey);
		}

		if ($this->notificationService) {
			$this->runPostCommitEffect(fn () => $this->notificationService?->notifyAbsenceShortenedByManager(
				$ownerUserId,
				$this->buildAbsenceNotificationData($updated),
				$reason
			));
		}
		if ($this->absenceNotificationMailService) {
			$this->runPostCommitEffect(fn () => $this->absenceNotificationMailService?->sendHrOfficeNotification(
				$updated, 'manager_shortened', $actorUserId
			));
		}

		return $updated;
	}

	/**
	 * Action flags for the OWNER's own absence payloads (ADR-04 — the server
	 * is the single source of eligibility truth; clients render buttons
	 * straight from these flags instead of re-deriving type logic).
	 *
	 * @return array{canConvertToSick: bool, canRequestCancel: bool, canShorten: bool, canRequestCorrection: bool}
	 */
	public function ownerAbsenceActionFlags(Absence $absence): array
	{
		$today = $this->todayDateInStorage()->format('Y-m-d');
		$start = $absence->getStartDate()?->format('Y-m-d');
		$end = $absence->getEndDate()?->format('Y-m-d');
		$approved = $absence->getStatus() === Absence::STATUS_APPROVED;
		$running = $approved && $start !== null && $end !== null && $start <= $today && $end >= $today;
		$completed = $approved && $end !== null && $end < $today;
		return [
			'canConvertToSick' => $running && AbsenceTypeCatalog::isConvertibleToSick((string)$absence->getType()),
			'canRequestCancel' => $running && $absence->getCancelRequestedAt() === null,
			// NH-05: mirrors shortenAbsence() eligibility (approved && started && end > today).
			'canShorten' => $running && $end > $today,
			// §9.4: completed-absence correction request — mirrors
			// requestAbsenceCorrection() (policy gate + no open request).
			'canRequestCorrection' => $completed && $absence->getCancelRequestedAt() === null
				&& $this->workforcePolicy()->isEmployeeCorrectionRequestEnabled(),
		];
	}

	/**
	 * Action flags for MANAGER-scope absence payloads (ADR-04). Manager
	 * conversions are allowed retroactively, so no running-gate here.
	 *
	 * @return array{canConvertToSick: bool, canManagerCancel: bool, canManagerShorten: bool, canDecideCancelRequest: bool, canDecideCorrectionRequest: bool, canManagerCorrect: bool}
	 */
	public function managerAbsenceActionFlags(Absence $absence): array
	{
		$today = $this->todayDateInStorage()->format('Y-m-d');
		$start = $absence->getStartDate()?->format('Y-m-d');
		$end = $absence->getEndDate()?->format('Y-m-d');
		$approved = $absence->getStatus() === Absence::STATUS_APPROVED;
		$completed = $approved && $end !== null && $end < $today;
		$openRequest = $absence->getCancelRequestedAt() !== null;
		return [
			'canConvertToSick' => $approved && AbsenceTypeCatalog::isConvertibleToSick((string)$absence->getType()),
			'canManagerCancel' => $approved && $end !== null && $end >= $today,
			'canManagerShorten' => $approved && $start !== null && $end !== null
				&& $start <= $today && $end > $today,
			// An open request on a COMPLETED absence is a correction request —
			// the cancel decide path rejects it with already_ended, so the flag
			// must not advertise a dead action (split by completion state).
			'canDecideCancelRequest' => $approved && !$completed && $openRequest,
			'canDecideCorrectionRequest' => $completed && $openRequest
				&& $this->workforcePolicy()->isPastCorrectionEnabled(),
			// §9.4 direct correction ("Cancel recorded absence"). Actor
			// eligibility (self-ban / scoped manager) is enforced on write.
			'canManagerCorrect' => $completed
				&& $this->workforcePolicy()->isPastCorrectionEnabled(),
		];
	}

	/**
	 * FA-PREVIEW: server-side day estimate for the absence form.
	 * Never trusts client math — single authority via DC-01.
	 * @return array{days: float, basis: string, single_day: bool}
	 */
	public function estimateAbsenceDays(string $userId, \DateTime $start, \DateTime $end): array
	{
		$days = $this->computeWorkingDaysForUser($userId, $start, $end);
		return [
			'days' => round($days, 2),
			'basis' => $this->scheduledWorkdayCounter !== null
				? $this->scheduledWorkdayCounter->basisForUser($userId)
				: 'weekdays_mon_fri',
			'single_day' => $start->format('Y-m-d') === $end->format('Y-m-d'),
		];
	}

	public function getWorkingDaysForDisplay(Absence $absence): float
	{
		if ($absence->getDays() !== null) {
			return (float)$absence->getDays();
		}
		$start = $absence->getStartDate();
		$end = $absence->getEndDate();
		if (!$start || !$end) {
			return 0.0;
		}
		return $this->computeWorkingDaysForUser(
			$absence->getUserId(),
			$start,
			$end
		);
	}

}