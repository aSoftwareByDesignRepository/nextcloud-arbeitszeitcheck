<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Unit\BackgroundJob;

use OCA\ArbeitszeitCheck\BackgroundJob\MissingTimeEntryJob;
use OCA\ArbeitszeitCheck\Db\Absence;
use OCA\ArbeitszeitCheck\Db\AbsenceMapper;
use OCA\ArbeitszeitCheck\Db\TimeEntryMapper;
use OCA\ArbeitszeitCheck\Db\UserWorkingTimeModel;
use OCA\ArbeitszeitCheck\Db\UserWorkingTimeModelMapper;
use OCA\ArbeitszeitCheck\Db\WorkingTimeModel;
use OCA\ArbeitszeitCheck\Db\WorkingTimeModelMapper;
use OCA\ArbeitszeitCheck\Service\HolidayService;
use OCA\ArbeitszeitCheck\Service\NotificationService;
use OCA\ArbeitszeitCheck\Service\PermissionService;
use OCA\ArbeitszeitCheck\Service\TimeZoneService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDateTimeZone;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class MissingTimeEntryJobTest extends TestCase
{
	private const USER_ID = 'user1';

	/** @var TimeEntryMapper&MockObject */
	private $timeEntryMapper;
	/** @var AbsenceMapper&MockObject */
	private $absenceMapper;
	/** @var HolidayService&MockObject */
	private $holidayService;
	/** @var NotificationService&MockObject */
	private $notificationService;
	/** @var IUserManager&MockObject */
	private $userManager;
	/** @var IConfig&MockObject */
	private $config;
	/** @var LoggerInterface&MockObject */
	private $logger;
	/** @var UserWorkingTimeModelMapper&MockObject */
	private $userWorkingTimeModelMapper;
	/** @var WorkingTimeModelMapper&MockObject */
	private $workingTimeModelMapper;
	/** @var ITimeFactory&MockObject */
	private $timeFactory;
	/** @var MissingTimeEntryJob */
	private $job;

	/** App timezone the injected real TimeZoneService resolves (per test). */
	private string $appTimezone = 'UTC';
	/** Instant returned by the injected clock (ISO-8601 with explicit offset). */
	private string $frozenIso = '2026-01-15T08:00:00+00:00';

	protected function setUp(): void
	{
		parent::setUp();
		$this->timeEntryMapper = $this->createMock(TimeEntryMapper::class);
		$this->absenceMapper = $this->createMock(AbsenceMapper::class);
		$this->holidayService = $this->createMock(HolidayService::class);
		$this->notificationService = $this->createMock(NotificationService::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->config = $this->createMock(IConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->userWorkingTimeModelMapper = $this->createMock(UserWorkingTimeModelMapper::class);
		$this->workingTimeModelMapper = $this->createMock(WorkingTimeModelMapper::class);
		$permissionService = $this->createMock(PermissionService::class);
		$permissionService->method('isUserAllowedByAccessGroups')->willReturn(true);

		// The 9:00 gate follows the APP timezone via the real (final,
		// unmockable) TimeZoneService — tests drive its hour through the
		// config mock instead of PHP's default timezone (FM-02 AC-3).
		$this->config->method('getAppValue')->willReturnCallback(
			fn ($app, $key, $default) => $key === 'app_timezone' ? $this->appTimezone : $default
		);
		$dateTimeZone = $this->createMock(IDateTimeZone::class);
		$dateTimeZone->method('getTimeZone')->willReturn(new \DateTimeZone('UTC'));
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);
		$timeZoneService = new TimeZoneService($this->config, $dateTimeZone, $userSession, new NullLogger());

		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->timeFactory->method('getDateTime')->willReturnCallback(
			function (string $time = 'now', ?\DateTimeZone $timezone = null): \DateTime {
				$dt = new \DateTime($this->frozenIso);
				if ($timezone !== null) {
					$dt->setTimezone($timezone);
				}
				return $dt;
			}
		);

		$this->job = new MissingTimeEntryJob(
			$this->timeFactory,
			$this->timeEntryMapper,
			$this->absenceMapper,
			$this->holidayService,
			$this->notificationService,
			$this->userManager,
			$this->config,
			$this->logger,
			$permissionService,
			$this->createMock(ILockingProvider::class),
			$this->userWorkingTimeModelMapper,
			$this->workingTimeModelMapper,
			$timeZoneService
		);
		// Bind the assignment resolver to this test's mocked mappers — the
		// lazy Server::get fallback inside the job would otherwise bind the
		// live dev database.
		$prop = new \ReflectionProperty(MissingTimeEntryJob::class, 'lazyAssignmentResolver');
		$prop->setValue($this->job, new \OCA\ArbeitszeitCheck\Service\WorkingTimeModelAssignmentResolver(
			$this->userWorkingTimeModelMapper,
			$this->workingTimeModelMapper,
		));
	}

	public function testRunReturnsEarlyOutsideTargetHour(): void
	{
		// Europe/Berlin is at 10:00 on the frozen instant while the UTC host
		// clock is at 9:00 — the gate must follow the app timezone and stay
		// silent even when the host default zone is inside the target hour.
		$this->appTimezone = 'Europe/Berlin';
		$this->frozenIso = '2026-01-15T09:00:00+00:00';
		$previousTz = date_default_timezone_get();
		date_default_timezone_set('UTC');
		try {
			$this->userManager->expects($this->never())->method('callForAllUsers');

			$this->invokeRun();
		} finally {
			date_default_timezone_set($previousTz);
		}
	}

	public function testRunIteratesUsersDuringTargetHour(): void
	{
		// Mirror image: Europe/Berlin is at 9:00 while the UTC host clock is
		// outside the target hour — the job must scan on the app clock.
		$this->appTimezone = 'Europe/Berlin';
		$this->frozenIso = '2026-01-15T08:00:00+00:00';
		$previousTz = date_default_timezone_get();
		date_default_timezone_set('UTC');
		try {
			$user = $this->createMock(\OCP\IUser::class);
			$user->method('getUID')->willReturn('u1');
			$user->method('isEnabled')->willReturn(true);

			$this->userManager->expects($this->once())->method('callForAllUsers')
				->willReturnCallback(static function (callable $cb) use ($user): void {
					$cb($user);
				});
			$this->notificationService->method('shouldSendMissingClockInReminder')->willReturn(false);

			$this->invokeRun();
			$this->addToAssertionCount(1);
		} finally {
			date_default_timezone_set($previousTz);
		}
	}

	public function testRunSendsAlertForMissingYesterdayEntry(): void
	{
		// At the frozen instant Berlin is already on 2026-04-15 09:00 while
		// the host default zone is still on 2026-04-14 evening. The correct
		// missing-entry day is Berlin's 2026-04-14, not the host zone's
		// 2026-04-13.
		$this->appTimezone = 'Europe/Berlin';
		$this->frozenIso = '2026-04-15T07:00:00+00:00';
		$this->runSingleUserMissingEntryScenario('2026-04-14', 'Pacific/Honolulu');
	}

	/**
	 * Hard boundary matrix: one permanently negative-offset zone and one
	 * >= UTC+11 zone. In both rows the host default zone is on a different
	 * calendar day, so a bare new DateTime() window selects the wrong date.
	 *
	 * @dataProvider storageTimezoneWindowProvider
	 */
	public function testRunDerivesYesterdayWindowInStorageTimezone(
		string $appTimezone,
		string $frozenIso,
		string $hostDefaultTimezone,
		string $expectedDate
	): void {
		$this->appTimezone = $appTimezone;
		$this->frozenIso = $frozenIso;
		$this->runSingleUserMissingEntryScenario($expectedDate, $hostDefaultTimezone);
	}

	public static function storageTimezoneWindowProvider(): array
	{
		return [
			'negative offset America/Los_Angeles' => [
				'America/Los_Angeles',
				'2026-04-15T16:00:00+00:00', // 2026-04-15 09:00 PDT
				'Pacific/Kiritimati', // host is already on 2026-04-16
				'2026-04-14',
			],
			'UTC+14 Pacific/Kiritimati' => [
				'Pacific/Kiritimati',
				'2026-04-14T19:00:00+00:00', // 2026-04-15 09:00 +14
				'Pacific/Honolulu', // host is still on 2026-04-14
				'2026-04-14',
			],
		];
	}

	private function runSingleUserMissingEntryScenario(string $expectedDate, string $hostDefaultTimezone): void
	{
		$previousTz = date_default_timezone_get();
		date_default_timezone_set($hostDefaultTimezone);
		try {
			$user = $this->createMock(\OCP\IUser::class);
			$user->method('getUID')->willReturn('u1');
			$user->method('isEnabled')->willReturn(true);

			$tz = new \DateTimeZone($this->appTimezone);
			$expectedStart = new \DateTimeImmutable($expectedDate . ' 00:00:00', $tz);
			$expectedEnd = $expectedStart->modify('+1 day');
			$windowMatches = function (\DateTimeInterface $actual, \DateTimeImmutable $expected) use ($tz): bool {
				return $actual->format('Y-m-d H:i:s') === $expected->format('Y-m-d H:i:s')
					&& $actual->getTimezone()->getName() === $tz->getName();
			};

			$this->userManager->method('callForAllUsers')
				->willReturnCallback(static function (callable $cb) use ($user): void {
					$cb($user);
				});
			$this->notificationService->method('shouldSendMissingClockInReminder')->willReturn(true);
			$this->holidayService->method('isHolidayForUser')->willReturn(false);
			$this->absenceMapper->method('findByUserAndDateRange')->willReturn([]);
			$this->timeEntryMapper->expects($this->once())
				->method('findByUserAndDateRange')
				->with(
					'u1',
					self::callback(static fn (\DateTime $start) => $windowMatches($start, $expectedStart)),
					self::callback(static fn (\DateTime $end) => $windowMatches($end, $expectedEnd)),
				)
				->willReturn([]);
			$this->config->method('getUserValue')->willReturn('');
			$this->config->expects($this->once())->method('setUserValue')
				->with('u1', 'arbeitszeitcheck', 'last_missing_clock_in_reminder_date', $expectedDate);
			$this->notificationService->expects($this->once())->method('notifyMissingTimeEntry')
				->with('u1', $expectedDate);
			$this->logger->expects($this->atLeastOnce())->method('info');

			$this->invokeRun();
		} finally {
			date_default_timezone_set($previousTz);
		}
	}

	public function testIsNonWorkingDayReturnsFalseForRegularWorkday(): void
	{
		$date = new \DateTime('2026-04-15 00:00:00'); // Wednesday
		$this->holidayService->expects($this->once())
			->method('isHolidayForUser')
			->willReturn(false);
		$this->absenceMapper->expects($this->once())
			->method('findByUserAndDateRange')
			->willReturn([]);

		$this->assertFalse($this->invokeIsNonWorkingDay(self::USER_ID, $date));
	}

	public function testIsNonWorkingDayReturnsTrueWhenHoliday(): void
	{
		$date = new \DateTime('2026-04-15 00:00:00'); // Wednesday
		$this->holidayService->expects($this->once())
			->method('isHolidayForUser')
			->willReturn(true);
		$this->absenceMapper->expects($this->never())->method('findByUserAndDateRange');

		$this->assertTrue($this->invokeIsNonWorkingDay(self::USER_ID, $date));
	}

	/**
	 * On-demand contract (Arbeit auf Abruf): every day is potentially free —
	 * the job must skip reminder, holiday and absence lookups entirely.
	 */
	public function testIsNonWorkingDayReturnsTrueForOnDemandContract(): void
	{
		$date = new \DateTime('2026-04-15 00:00:00'); // Wednesday
		$assignment = new UserWorkingTimeModel();
		$assignment->setWorkingTimeModelId(5);
		// Effective from far past so the row covers the resolved date
		// (resolver semantics, not findCurrentByUser).
		$assignment->setStartDate(new \DateTime('2000-01-01'));
		$model = new WorkingTimeModel();
		$model->setType(WorkingTimeModel::TYPE_ON_DEMAND);

		$this->userWorkingTimeModelMapper->expects($this->once())
			->method('findByUser')
			->with(self::USER_ID)
			->willReturn([$assignment]);
		$this->workingTimeModelMapper->expects($this->once())
			->method('find')
			->with(5)
			->willReturn($model);
		$this->holidayService->expects($this->never())->method('isHolidayForUser');
		$this->absenceMapper->expects($this->never())->method('findByUserAndDateRange');

		$this->assertTrue($this->invokeIsNonWorkingDay(self::USER_ID, $date));
	}

	/**
	 * A user without any model assignment must keep today's behaviour —
	 * otherwise genuine forgetfulness in regular staff is silenced (NN-06).
	 */
	public function testIsNonWorkingDayReturnsFalseWithoutModelAssignment(): void
	{
		$date = new \DateTime('2026-04-15 00:00:00'); // Wednesday
		$this->userWorkingTimeModelMapper->expects($this->once())
			->method('findByUser')
			->with(self::USER_ID)
			->willReturn([]);
		$this->holidayService->expects($this->once())
			->method('isHolidayForUser')
			->willReturn(false);
		$this->absenceMapper->expects($this->once())
			->method('findByUserAndDateRange')
			->willReturn([]);

		$this->assertFalse($this->invokeIsNonWorkingDay(self::USER_ID, $date));
	}

	/**
	 * Many employees share one model — the per-run memo keeps the flag
	 * lookup at a single WorkingTimeModelMapper::find() instead of an
	 * N+1 per user.
	 */
	public function testOnDemandModelLookupIsMemoizedAcrossUsers(): void
	{
		$date = new \DateTime('2026-04-15 00:00:00');
		$assignment = new UserWorkingTimeModel();
		$assignment->setWorkingTimeModelId(5);
		$assignment->setStartDate(new \DateTime('2000-01-01'));
		$model = new WorkingTimeModel();
		$model->setType(WorkingTimeModel::TYPE_ON_DEMAND);

		$this->userWorkingTimeModelMapper->method('findByUser')->willReturn([$assignment]);
		$this->workingTimeModelMapper->expects($this->once())
			->method('find')
			->with(5)
			->willReturn($model);

		$this->assertTrue($this->invokeIsNonWorkingDay('u-a', $date));
		$this->assertTrue($this->invokeIsNonWorkingDay('u-b', $date));
	}

	/**
	 * Orphaned assignment (model row gone) must fail open to reminders —
	 * a resolution failure is not an on-demand contract.
	 */
	public function testIsNonWorkingDayFailsOpenWhenModelLookupThrows(): void
	{
		$date = new \DateTime('2026-04-15 00:00:00'); // Wednesday
		$assignment = new UserWorkingTimeModel();
		$assignment->setWorkingTimeModelId(99);
		$assignment->setStartDate(new \DateTime('2000-01-01'));

		$this->userWorkingTimeModelMapper->method('findByUser')->willReturn([$assignment]);
		$this->workingTimeModelMapper->method('find')
			->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('gone'));
		$this->holidayService->method('isHolidayForUser')->willReturn(false);
		$this->absenceMapper->method('findByUserAndDateRange')->willReturn([]);

		$this->assertFalse($this->invokeIsNonWorkingDay(self::USER_ID, $date));
	}

	public function testIsNonWorkingDayReturnsTrueWhenApprovedAbsenceExists(): void
	{
		$date = new \DateTime('2026-04-15 00:00:00'); // Wednesday
		$absence = new Absence();
		$absence->setStatus(Absence::STATUS_APPROVED);

		$this->holidayService->method('isHolidayForUser')->willReturn(false);
		$this->absenceMapper->expects($this->once())
			->method('findByUserAndDateRange')
			->willReturn([$absence]);

		$this->assertTrue($this->invokeIsNonWorkingDay(self::USER_ID, $date));
	}

	public function testProcessUserForDateSkipsWhenDeduped(): void
	{
		$yesterday = new \DateTime('2026-04-15 00:00:00');
		$today = new \DateTime('2026-04-16 00:00:00');
		$dateKey = $yesterday->format('Y-m-d');

		$this->notificationService->expects($this->once())
			->method('shouldSendMissingClockInReminder')
			->with(self::USER_ID)
			->willReturn(true);
		$this->holidayService->expects($this->once())
			->method('isHolidayForUser')
			->willReturn(false);
		$this->absenceMapper->expects($this->once())
			->method('findByUserAndDateRange')
			->willReturn([]);
		$this->timeEntryMapper->expects($this->once())
			->method('findByUserAndDateRange')
			->willReturn([]);

		$this->config->expects($this->once())
			->method('getUserValue')
			->with(self::USER_ID, 'arbeitszeitcheck', 'last_missing_clock_in_reminder_date', '')
			->willReturn($dateKey);
		$this->config->expects($this->never())->method('setUserValue');
		$this->notificationService->expects($this->never())->method('notifyMissingTimeEntry');

		$this->assertFalse($this->invokeProcessUserForDate(self::USER_ID, $yesterday, $today));
	}

	public function testProcessUserForDateSendsWhenNotDeduped(): void
	{
		$yesterday = new \DateTime('2026-04-15 00:00:00');
		$today = new \DateTime('2026-04-16 00:00:00');
		$dateKey = $yesterday->format('Y-m-d');

		$this->notificationService->expects($this->once())
			->method('shouldSendMissingClockInReminder')
			->with(self::USER_ID)
			->willReturn(true);
		$this->holidayService->expects($this->once())
			->method('isHolidayForUser')
			->willReturn(false);
		$this->absenceMapper->expects($this->once())
			->method('findByUserAndDateRange')
			->willReturn([]);
		$this->timeEntryMapper->expects($this->once())
			->method('findByUserAndDateRange')
			->willReturn([]);

		$this->config->expects($this->once())
			->method('getUserValue')
			->willReturn('');
		$this->notificationService->expects($this->once())
			->method('notifyMissingTimeEntry')
			->with(self::USER_ID, $dateKey);
		$this->config->expects($this->once())
			->method('setUserValue')
			->with(self::USER_ID, 'arbeitszeitcheck', 'last_missing_clock_in_reminder_date', $dateKey);

		$this->assertTrue($this->invokeProcessUserForDate(self::USER_ID, $yesterday, $today));
	}

	private function invokeRun(): void
	{
		$reflection = new \ReflectionClass($this->job);
		$runMethod = $reflection->getMethod('run');
		$runMethod->invoke($this->job, null);
	}

	private function invokeIsNonWorkingDay(string $userId, \DateTimeInterface $date): bool
	{
		$reflection = new \ReflectionClass($this->job);
		$method = $reflection->getMethod('isNonWorkingDay');
		return $method->invoke($this->job, $userId, $date);
	}

	private function invokeProcessUserForDate(string $userId, \DateTimeInterface $yesterday, \DateTimeInterface $today): bool
	{
		$reflection = new \ReflectionClass($this->job);
		$method = $reflection->getMethod('processUserForDate');
		return $method->invoke($this->job, $userId, $yesterday, $today);
	}

}

