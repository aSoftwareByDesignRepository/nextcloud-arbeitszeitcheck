<?php

declare(strict_types=1);

/**
 * Unit tests for OvertimeService
 *
 * @copyright Copyright (c) 2024, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\Service;

use OCA\ArbeitszeitCheck\Db\TimeEntry;
use OCA\ArbeitszeitCheck\Db\TimeEntryMapper;
use OCA\ArbeitszeitCheck\Db\WorkingTimeModelMapper;
use OCA\ArbeitszeitCheck\Db\UserWorkingTimeModelMapper;
use OCA\ArbeitszeitCheck\Db\WorkingTimeModel;
use OCA\ArbeitszeitCheck\Db\UserWorkingTimeModel;
use OCA\ArbeitszeitCheck\Service\DutyRotationSollProvider;
use OCA\ArbeitszeitCheck\Service\HolidayService;
use OCA\ArbeitszeitCheck\Service\OvertimeService;
use OCA\ArbeitszeitCheck\Service\UserOvertimeSettingsService;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * Class OvertimeServiceTest
 */
class OvertimeServiceTest extends TestCase
{
	/** @var OvertimeService */
	private $service;

	/** @var TimeEntryMapper|\PHPUnit\Framework\MockObject\MockObject */
	private $timeEntryMapper;

	/** @var WorkingTimeModelMapper|\PHPUnit\Framework\MockObject\MockObject */
	private $workingTimeModelMapper;

	/** @var UserWorkingTimeModelMapper|\PHPUnit\Framework\MockObject\MockObject */
	private $userWorkingTimeModelMapper;

	/** @var IL10N|\PHPUnit\Framework\MockObject\MockObject */
	private $l10n;

	/** @var HolidayService|\PHPUnit\Framework\MockObject\MockObject */
	private $holidayCalendarService;

	/** @var UserOvertimeSettingsService|\PHPUnit\Framework\MockObject\MockObject */
	private $overtimeSettingsService;

	/**
	 * Resolver bound to the test's mocked mappers — the lazy Server::get
	 * fallback inside OvertimeService would otherwise bind the live dev
	 * database and bypass every mapper stub in this file.
	 */
	private \OCA\ArbeitszeitCheck\Service\WorkingTimeModelAssignmentResolver $assignmentResolver;

	protected function setUp(): void
	{
		parent::setUp();

		$this->timeEntryMapper = $this->createMock(TimeEntryMapper::class);
		$this->workingTimeModelMapper = $this->createMock(WorkingTimeModelMapper::class);
		$this->userWorkingTimeModelMapper = $this->createMock(UserWorkingTimeModelMapper::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->holidayCalendarService = $this->createMock(HolidayService::class);
		$this->holidayCalendarService->method('computeWorkingDaysForUser')->willReturn(5.0);
		$this->overtimeSettingsService = $this->createMock(UserOvertimeSettingsService::class);
		$this->overtimeSettingsService->method('getTrackingFrom')->willReturn(null);
		$this->overtimeSettingsService->method('getOpeningBalanceHours')->willReturn(0.0);
		$this->overtimeSettingsService->method('resolveEffectiveYearStart')->willReturnCallback(
			static function (string $userId, int $year): \DateTime {
				return new \DateTime(sprintf('%04d-01-01 00:00:00', $year));
			}
		);

		$this->assignmentResolver = new \OCA\ArbeitszeitCheck\Service\WorkingTimeModelAssignmentResolver(
			$this->userWorkingTimeModelMapper,
			$this->workingTimeModelMapper,
		);

		$this->service = new OvertimeService(
			$this->timeEntryMapper,
			$this->workingTimeModelMapper,
			$this->userWorkingTimeModelMapper,
			$this->l10n,
			$this->holidayCalendarService,
			$this->overtimeSettingsService,
			null,
			null,
			$this->assignmentResolver,
		);
	}

	/**
	 * Test calculateOvertime with no working time model (uses defaults)
	 */
	public function testCalculateOvertimeWithDefaults(): void
	{
		$userId = 'testuser';
		$startDate = new \DateTime('2024-01-01');
		$endDate = new \DateTime('2024-01-07'); // One week

		// Mock no working time model assigned
		$this->userWorkingTimeModelMapper->expects($this->atLeastOnce())
			->method('findByUser')
			->with($userId)
			->willReturn([]);

		// Mock time entries - 5 working days, 8 hours each = 40 hours
		$entries = [];
		for ($i = 1; $i <= 5; $i++) {
			$entry = new TimeEntry();
			$entry->setId($i);
			$entry->setUserId($userId);
			$entry->setStatus(TimeEntry::STATUS_COMPLETED);
			$entry->setStartTime(new \DateTime("2024-01-0$i 08:00:00"));
			$entry->setEndTime(new \DateTime("2024-01-0$i 17:00:00"));
			$entry->setBreaks(json_encode([[
				'start' => "2024-01-0{$i}T12:00:00+00:00",
				'end' => "2024-01-0{$i}T13:00:00+00:00",
			]]));
			$entry->setIsManualEntry(false);
			$entry->setCreatedAt(new \DateTime());
			$entry->setUpdatedAt(new \DateTime());
			$entries[] = $entry;
		}

		$this->timeEntryMapper->expects($this->atLeastOnce())
			->method('findByUserAndDateRange')
			->willReturn($entries);

		$result = $this->service->calculateOvertime($userId, $startDate, $endDate);

		$this->assertIsArray($result);
		$this->assertArrayHasKey('total_hours_worked', $result);
		$this->assertArrayHasKey('required_hours', $result);
		$this->assertArrayHasKey('overtime_hours', $result);
		$this->assertEquals(40.0, $result['total_hours_worked']);
		// Required hours should be approximately 40 hours for 5 working days in a week
		$this->assertGreaterThan(0, $result['required_hours']);
		$this->assertEquals(8.0, $result['daily_hours']);
		$this->assertEquals(40.0, $result['weekly_hours']);
	}

	/**
	 * Test calculateOvertime with overtime (worked more than required)
	 */
	public function testCalculateOvertimeWithOvertime(): void
	{
		$userId = 'testuser';
		$startDate = new \DateTime('2024-01-01');
		$endDate = new \DateTime('2024-01-07'); // One week

		// Mock no working time model (defaults to 40 hours/week)
		$this->userWorkingTimeModelMapper->expects($this->atLeastOnce())
			->method('findByUser')
			->with($userId)
			->willReturn([]);

		// Mock time entries - 5 working days, 9 hours each = 45 hours (5 hours overtime)
		$entries = [];
		for ($i = 1; $i <= 5; $i++) {
			$entry = new TimeEntry();
			$entry->setId($i);
			$entry->setUserId($userId);
			$entry->setStatus(TimeEntry::STATUS_COMPLETED);
			$entry->setStartTime(new \DateTime("2024-01-0$i 08:00:00")); // total 10h
			$entry->setEndTime(new \DateTime("2024-01-0$i 18:00:00"));
			$entry->setBreaks(json_encode([[
				'start' => "2024-01-0{$i}T12:00:00+00:00",
				'end' => "2024-01-0{$i}T13:00:00+00:00",
			]]));
			$entry->setIsManualEntry(false);
			$entry->setCreatedAt(new \DateTime());
			$entry->setUpdatedAt(new \DateTime());
			$entries[] = $entry;
		}

		$this->timeEntryMapper->expects($this->atLeastOnce())
			->method('findByUserAndDateRange')
			->willReturn($entries);

		$result = $this->service->calculateOvertime($userId, $startDate, $endDate);

		$this->assertEquals(45.0, $result['total_hours_worked']);
		// Overtime should be positive (worked more than required)
		$this->assertGreaterThan(0, $result['overtime_hours']);
	}

	/**
	 * Test calculateOvertime with undertime (worked less than required)
	 */
	public function testCalculateOvertimeWithUndertime(): void
	{
		$userId = 'testuser';
		$startDate = new \DateTime('2024-01-01');
		$endDate = new \DateTime('2024-01-07'); // One week

		// Mock no working time model (defaults to 40 hours/week)
		$this->userWorkingTimeModelMapper->expects($this->atLeastOnce())
			->method('findByUser')
			->with($userId)
			->willReturn([]);

		// Mock time entries - 5 working days, 7 hours each = 35 hours (5 hours undertime)
		$entries = [];
		for ($i = 1; $i <= 5; $i++) {
			$entry = new TimeEntry();
			$entry->setId($i);
			$entry->setUserId($userId);
			$entry->setStatus(TimeEntry::STATUS_COMPLETED);
			$entry->setStartTime(new \DateTime("2024-01-0$i 08:00:00")); // total 8h
			$entry->setEndTime(new \DateTime("2024-01-0$i 16:00:00"));
			$entry->setBreaks(json_encode([[
				'start' => "2024-01-0{$i}T12:00:00+00:00",
				'end' => "2024-01-0{$i}T13:00:00+00:00",
			]]));
			$entry->setIsManualEntry(false);
			$entry->setCreatedAt(new \DateTime());
			$entry->setUpdatedAt(new \DateTime());
			$entries[] = $entry;
		}

		$this->timeEntryMapper->expects($this->atLeastOnce())
			->method('findByUserAndDateRange')
			->willReturn($entries);

		$result = $this->service->calculateOvertime($userId, $startDate, $endDate);

		$this->assertEquals(35.0, $result['total_hours_worked']);
		// Overtime should be negative (worked less than required)
		$this->assertLessThan(0, $result['overtime_hours']);
	}

	/**
	 * Test calculateOvertime with custom working time model
	 */
	public function testCalculateOvertimeWithCustomModel(): void
	{
		$userId = 'testuser';
		$startDate = new \DateTime('2024-01-01');
		$endDate = new \DateTime('2024-01-07'); // One week

		// Mock custom working time model (part-time: 6 hours/day, 30 hours/week)
		$userModel = new UserWorkingTimeModel();
		$userModel->setId(1);
		$userModel->setUserId($userId);
		$userModel->setWorkingTimeModelId(1);
		$userModel->setStartDate(new \DateTime('2000-01-01'));
		$userModel->setCreatedAt(new \DateTime());
		$userModel->setUpdatedAt(new \DateTime());

		$model = new WorkingTimeModel();
		$model->setId(1);
		$model->setName('Part-time');
		$model->setDailyHours(6.0);
		$model->setWeeklyHours(30.0);
		$model->setCreatedAt(new \DateTime());
		$model->setUpdatedAt(new \DateTime());

		$this->userWorkingTimeModelMapper->expects($this->atLeastOnce())
			->method('findByUser')
			->with($userId)
			->willReturn([$userModel]);

		$this->workingTimeModelMapper->expects($this->atLeastOnce())
			->method('find')
			->with(1)
			->willReturn($model);

		// Mock time entries - 5 working days, 6 hours each = 30 hours
		$entries = [];
		for ($i = 1; $i <= 5; $i++) {
			$entry = new TimeEntry();
			$entry->setId($i);
			$entry->setUserId($userId);
			$entry->setStatus(TimeEntry::STATUS_COMPLETED);
			$entry->setStartTime(new \DateTime("2024-01-0$i 08:00:00")); // total 7h
			$entry->setEndTime(new \DateTime("2024-01-0$i 15:00:00"));
			$entry->setBreaks(json_encode([[
				'start' => "2024-01-0{$i}T12:00:00+00:00",
				'end' => "2024-01-0{$i}T13:00:00+00:00",
			]]));
			$entry->setIsManualEntry(false);
			$entry->setCreatedAt(new \DateTime());
			$entry->setUpdatedAt(new \DateTime());
			$entries[] = $entry;
		}

		$this->timeEntryMapper->expects($this->atLeastOnce())
			->method('findByUserAndDateRange')
			->willReturn($entries);

		$result = $this->service->calculateOvertime($userId, $startDate, $endDate);

		$this->assertEquals(30.0, $result['total_hours_worked']);
		$this->assertEquals(6.0, $result['daily_hours']);
		$this->assertEquals(30.0, $result['weekly_hours']);
		$this->assertEquals(6.0, $result['implied_daily_hours']);
		$this->assertSame('weekly_contract', $result['required_hours_basis']);
		// Should be approximately balanced (worked exactly what's required)
		$this->assertLessThan(1.0, abs($result['overtime_hours']));
	}

	/**
	 * On-demand contracts (Arbeit auf Abruf): Soll is exactly 0 and the
	 * basis must be distinguishable — worked time counts, nothing else.
	 */
	public function testCalculateOvertimeOnDemandModelReportsZeroSoll(): void
	{
		$userId = 'testuser';
		$startDate = new \DateTime('2024-01-01');
		$endDate = new \DateTime('2024-01-07');

		$userModel = new UserWorkingTimeModel();
		$userModel->setUserId($userId);
		$userModel->setWorkingTimeModelId(7);
		$userModel->setStartDate(new \DateTime('2000-01-01'));

		$model = new WorkingTimeModel();
		$model->setName('Abruf');
		$model->setType(WorkingTimeModel::TYPE_ON_DEMAND);
		$model->setDailyHours(0.0);
		$model->setWeeklyHours(0.0);
		$model->setWorkDaysPerWeek(0);

		$this->userWorkingTimeModelMapper->expects($this->atLeastOnce())
			->method('findByUser')
			->with($userId)
			->willReturn([$userModel]);
		$this->workingTimeModelMapper->expects($this->atLeastOnce())
			->method('find')
			->with(7)
			->willReturn($model);

		$entry = new TimeEntry();
		$entry->setUserId($userId);
		$entry->setStatus(TimeEntry::STATUS_COMPLETED);
		$entry->setStartTime(new \DateTime('2024-01-02 09:00:00'));
		$entry->setEndTime(new \DateTime('2024-01-02 13:30:00'));
		$entry->setBreaks(json_encode([]));
		$entry->setIsManualEntry(false);

		$this->timeEntryMapper->expects($this->atLeastOnce())
			->method('findByUserAndDateRange')
			->willReturn([$entry]);

		$result = $this->service->calculateOvertime($userId, $startDate, $endDate);

		$this->assertSame(0.0, $result['required_hours']);
		$this->assertSame('on_demand', $result['required_hours_basis']);
		$this->assertEquals(4.5, $result['total_hours_worked']);
		$this->assertEquals(4.5, $result['overtime_hours']);
	}

	/**
	 * EC-12: a legacy non-on-demand model row with stored zero hours must
	 * resolve as 'degraded', never silently as 'on_demand' — the basis is
	 * the contract consumers use to tell corrupt data from intent.
	 */
	public function testCalculateOvertimeZeroContractModelIsDegraded(): void
	{
		$userId = 'testuser';
		$startDate = new \DateTime('2024-01-01');
		$endDate = new \DateTime('2024-01-07');

		$userModel = new UserWorkingTimeModel();
		$userModel->setUserId($userId);
		$userModel->setWorkingTimeModelId(9);
		$userModel->setStartDate(new \DateTime('2000-01-01'));

		$model = new WorkingTimeModel();
		$model->setName('Corrupt legacy row');
		$model->setType(WorkingTimeModel::TYPE_FULL_TIME);
		$model->setDailyHours(0.0);
		$model->setWeeklyHours(0.0);
		$model->setWorkDaysPerWeek(0);

		$this->userWorkingTimeModelMapper->expects($this->atLeastOnce())
			->method('findByUser')
			->with($userId)
			->willReturn([$userModel]);
		$this->workingTimeModelMapper->expects($this->atLeastOnce())
			->method('find')
			->with(9)
			->willReturn($model);

		$this->timeEntryMapper->expects($this->atLeastOnce())
			->method('findByUserAndDateRange')
			->willReturn([]);

		$result = $this->service->calculateOvertime($userId, $startDate, $endDate);

		$this->assertSame('degraded', $result['required_hours_basis']);
		$this->assertSame(0.0, $result['required_hours']);
	}

	/**
	 * E-02 residual: org configures models but this user has none — the
	 * 40h fallback numbers stay identical (legacy safe) yet the basis must
	 * flag the estimate instead of pretending a weekly contract exists.
	 */
	public function testCalculateOvertimeUnassignedUserInModelOrgIsDegraded(): void
	{
		$userId = 'testuser';
		$startDate = new \DateTime('2024-01-01');
		$endDate = new \DateTime('2024-01-07');

		$this->userWorkingTimeModelMapper->expects($this->atLeastOnce())
			->method('findByUser')
			->with($userId)
			->willReturn([]);
		$this->workingTimeModelMapper->expects($this->once())
			->method('findAll')
			->with(1)
			->willReturn([new WorkingTimeModel()]);

		$this->timeEntryMapper->expects($this->atLeastOnce())
			->method('findByUserAndDateRange')
			->willReturn([]);

		$result = $this->service->calculateOvertime($userId, $startDate, $endDate);

		$this->assertSame('degraded', $result['required_hours_basis']);
		$this->assertSame(40.0, $result['weekly_hours']);
	}

	/**
	 * Same user in an org that never created a model keeps the legacy
	 * 'weekly_contract' basis — flagging them would be noise for a
	 * feature the org never enabled.
	 */
	public function testCalculateOvertimeUnassignedUserWithoutModelsKeepsWeeklyBasis(): void
	{
		$userId = 'testuser';
		$startDate = new \DateTime('2024-01-01');
		$endDate = new \DateTime('2024-01-07');

		$this->userWorkingTimeModelMapper->expects($this->atLeastOnce())
			->method('findByUser')
			->with($userId)
			->willReturn([]);
		$this->workingTimeModelMapper->expects($this->once())
			->method('findAll')
			->with(1)
			->willReturn([]);

		$this->timeEntryMapper->expects($this->atLeastOnce())
			->method('findByUserAndDateRange')
			->willReturn([]);

		$result = $this->service->calculateOvertime($userId, $startDate, $endDate);

		$this->assertSame('weekly_contract', $result['required_hours_basis']);
	}

	/**
	 * Test calculateOvertime excludes non-completed entries
	 */
	public function testCalculateOvertimeExcludesNonCompleted(): void
	{
		$userId = 'testuser';
		$startDate = new \DateTime('2024-01-01');
		$endDate = new \DateTime('2024-01-07');

		// Mock no working time model
		$this->userWorkingTimeModelMapper->expects($this->atLeastOnce())
			->method('findByUser')
			->with($userId)
			->willReturn([]);

		// Mock entries: one completed, one active, one pending
		$completedEntry = new TimeEntry();
		$completedEntry->setId(1);
		$completedEntry->setUserId($userId);
		$completedEntry->setStatus(TimeEntry::STATUS_COMPLETED);
		$completedEntry->setStartTime(new \DateTime('2024-01-01 08:00:00'));
		$completedEntry->setEndTime(new \DateTime('2024-01-01 17:00:00'));
		$completedEntry->setBreaks(json_encode([[
			'start' => '2024-01-01T12:00:00+00:00',
			'end' => '2024-01-01T13:00:00+00:00',
		]]));
		$completedEntry->setIsManualEntry(false);
		$completedEntry->setCreatedAt(new \DateTime());
		$completedEntry->setUpdatedAt(new \DateTime());

		$activeEntry = new TimeEntry();
		$activeEntry->setId(2);
		$activeEntry->setUserId($userId);
		$activeEntry->setStatus(TimeEntry::STATUS_ACTIVE);
		$activeEntry->setStartTime(new \DateTime('2024-01-02 08:00:00'));
		$activeEntry->setEndTime(null);
		$activeEntry->setBreaks(json_encode([]));
		$activeEntry->setIsManualEntry(false);
		$activeEntry->setCreatedAt(new \DateTime());
		$activeEntry->setUpdatedAt(new \DateTime());

		$pendingEntry = new TimeEntry();
		$pendingEntry->setId(3);
		$pendingEntry->setUserId($userId);
		$pendingEntry->setStatus(TimeEntry::STATUS_PENDING_APPROVAL);
		$pendingEntry->setStartTime(new \DateTime('2024-01-03 08:00:00'));
		$pendingEntry->setEndTime(new \DateTime('2024-01-03 17:00:00'));
		$pendingEntry->setBreaks(json_encode([[
			'start' => '2024-01-03T12:00:00+00:00',
			'end' => '2024-01-03T13:00:00+00:00',
		]]));
		$pendingEntry->setIsManualEntry(false);
		$pendingEntry->setCreatedAt(new \DateTime());
		$pendingEntry->setUpdatedAt(new \DateTime());

		$this->timeEntryMapper->expects($this->atLeastOnce())
			->method('findByUserAndDateRange')
			->willReturn([$completedEntry, $activeEntry, $pendingEntry]);

		$result = $this->service->calculateOvertime($userId, $startDate, $endDate);

		// Only completed entry should be counted
		$this->assertEquals(8.0, $result['total_hours_worked']);
	}

	/**
	 * Test getOvertimeBalance returns current balance
	 */
	public function testGetOvertimeBalance(): void
	{
		$userId = 'testuser';

		// Mock no working time model
		$this->userWorkingTimeModelMapper->expects($this->atLeastOnce())
			->method('findByUser')
			->with($userId)
			->willReturn([]);

		// Mock time entries for current year
		$entries = [];
		for ($i = 1; $i <= 10; $i++) {
			$entry = new TimeEntry();
			$entry->setId($i);
			$entry->setUserId($userId);
			$entry->setStatus(TimeEntry::STATUS_COMPLETED);
			$entry->setStartTime(new \DateTime("2024-01-$i 08:00:00"));
			$entry->setEndTime(new \DateTime("2024-01-$i 17:00:00"));
			$entry->setBreaks(json_encode([[
				'start' => sprintf('2024-01-%02dT12:00:00+00:00', $i),
				'end' => sprintf('2024-01-%02dT13:00:00+00:00', $i),
			]]));
			$entry->setIsManualEntry(false);
			$entry->setCreatedAt(new \DateTime());
			$entry->setUpdatedAt(new \DateTime());
			$entries[] = $entry;
		}

		$this->timeEntryMapper->expects($this->atLeastOnce())
			->method('findByUserAndDateRange')
			->willReturn($entries);

		$balance = $this->service->getOvertimeBalance($userId);

		$this->assertIsFloat($balance);
		// Balance should be calculated based on worked vs required hours
	}

	/**
	 * Test getDailyOvertime returns daily data
	 */
	public function testGetDailyOvertime(): void
	{
		$userId = 'testuser';
		$date = new \DateTime('2024-01-15');

		// Mock no working time model
		$this->userWorkingTimeModelMapper->expects($this->atLeastOnce())
			->method('findByUser')
			->with($userId)
			->willReturn([]);

		// Mock time entry for the day
		$entry = new TimeEntry();
		$entry->setId(1);
		$entry->setUserId($userId);
		$entry->setStatus(TimeEntry::STATUS_COMPLETED);
		$entry->setStartTime(new \DateTime('2024-01-15 08:00:00'));
		$entry->setEndTime(new \DateTime('2024-01-15 17:00:00'));
		$entry->setBreaks(json_encode([[
			'start' => '2024-01-15T12:00:00+00:00',
			'end' => '2024-01-15T13:00:00+00:00',
		]]));
		$entry->setIsManualEntry(false);
		$entry->setCreatedAt(new \DateTime());
		$entry->setUpdatedAt(new \DateTime());

		$this->timeEntryMapper->expects($this->atLeastOnce())
			->method('findByUserAndDateRange')
			->willReturn([$entry]);

		$result = $this->service->getDailyOvertime($userId, $date);

		$this->assertIsArray($result);
		$this->assertArrayHasKey('total_hours_worked', $result);
		$this->assertArrayHasKey('overtime_hours', $result);
		$this->assertEquals(8.0, $result['total_hours_worked']);
	}

	/**
	 * Test getWeeklyOvertime returns weekly data
	 */
	public function testGetWeeklyOvertime(): void
	{
		$userId = 'testuser';
		$weekStart = new \DateTime('2024-01-15'); // Monday

		// Mock no working time model
		$this->userWorkingTimeModelMapper->expects($this->atLeastOnce())
			->method('findByUser')
			->with($userId)
			->willReturn([]);

		// Mock time entries for the week (5 working days)
		$entries = [];
		for ($i = 15; $i <= 19; $i++) {
			$entry = new TimeEntry();
			$entry->setId($i);
			$entry->setUserId($userId);
			$entry->setStatus(TimeEntry::STATUS_COMPLETED);
			$entry->setStartTime(new \DateTime("2024-01-$i 08:00:00"));
			$entry->setEndTime(new \DateTime("2024-01-$i 17:00:00"));
			$entry->setBreaks(json_encode([[
				'start' => "2024-01-{$i}T12:00:00+00:00",
				'end' => "2024-01-{$i}T13:00:00+00:00",
			]]));
			$entry->setIsManualEntry(false);
			$entry->setCreatedAt(new \DateTime());
			$entry->setUpdatedAt(new \DateTime());
			$entries[] = $entry;
		}

		$this->timeEntryMapper->expects($this->atLeastOnce())
			->method('findByUserAndDateRange')
			->willReturn($entries);

		$result = $this->service->getWeeklyOvertime($userId, $weekStart);

		$this->assertIsArray($result);
		$this->assertArrayHasKey('total_hours_worked', $result);
		$this->assertArrayHasKey('overtime_hours', $result);
		$this->assertEquals(40.0, $result['total_hours_worked']);
		$this->assertEquals(40.0, $result['weekly_hours']);
	}

	/**
	 * Default week window starts on Monday (ISO-style calendar week).
	 */
	public function testGetWeeklyOvertimeDefaultWeekStartsOnMonday(): void
	{
		$userId = 'testuser';

		$this->userWorkingTimeModelMapper->method('findByUser')->willReturn([]);
		$this->timeEntryMapper->method('findByUserAndDateRange')->willReturn([]);

		$result = $this->service->getWeeklyOvertime($userId);

		$expectedMonday = new \DateTime('monday this week');
		$this->assertSame($expectedMonday->format('Y-m-d'), $result['period_start']);
	}

	/**
	 * The opening balance starts at 00:00 on the tracking anchor day; the
	 * anchor day itself then accrues normal net overtime against its Soll.
	 */
	public function testTrackingFromAnchorDayUsesNormalDailyTarget(): void
	{
		$userId = 'testuser';

		$overtimeSettings = $this->createMock(UserOvertimeSettingsService::class);
		$overtimeSettings->method('getTrackingFrom')->willReturn(new \DateTimeImmutable('2024-01-02'));
		$overtimeSettings->method('getOpeningBalanceHours')->willReturn(0.0);
		$overtimeSettings->method('resolveEffectiveYearStart')->willReturn(new \DateTime('2024-01-02 00:00:00'));

		$holiday = $this->createMock(HolidayService::class);
		$holiday->method('computeWorkingDaysForUser')->willReturnCallback(static function (string $_uid, \DateTime $s, \DateTime $e): float {
			$sd = $s->format('Y-m-d');
			$ed = $e->format('Y-m-d');
			if ($sd === '2024-01-02' && $ed === '2024-01-02') {
				return 1.0;
			}
			if ($sd === '2024-01-02' && $ed === '2024-01-03') {
				return 2.0;
			}
			return 0.0;
		});

		$service = new OvertimeService(
			$this->timeEntryMapper,
			$this->workingTimeModelMapper,
			$this->userWorkingTimeModelMapper,
			$this->l10n,
			$holiday,
			$overtimeSettings,
			null,
			null,
			$this->assignmentResolver,
		);

		$this->userWorkingTimeModelMapper->method('findByUser')->willReturn([]);

		$this->timeEntryMapper->expects($this->atLeastOnce())
			->method('findByUserAndDateRange')
			->willReturn([]);

		$onlyAnchor = $service->calculateOvertime($userId, new \DateTime('2024-01-02'), new \DateTime('2024-01-02'));
		$this->assertSame(8.0, $onlyAnchor['required_hours']);
		$this->assertSame(-8.0, $onlyAnchor['overtime_hours']);

		$anchorPlusNext = $service->calculateOvertime($userId, new \DateTime('2024-01-02'), new \DateTime('2024-01-03'));
		$this->assertSame(16.0, $anchorPlusNext['required_hours']);
	}

	/**
	 * Customer regression: 9.02 h worked on a 8 h-Soll tracking anchor day
	 * yields +1.02 h net overtime, never +9.02 h gross worked time.
	 */
	public function testTrackingFromAnchorDayCountsNetCustomerCase(): void
	{
		$userId = 'philip';

		$overtimeSettings = $this->createMock(UserOvertimeSettingsService::class);
		$overtimeSettings->method('getTrackingFrom')->willReturn(new \DateTimeImmutable('2026-10-01'));
		$overtimeSettings->method('getOpeningBalanceHours')->willReturn(0.0);
		$overtimeSettings->method('resolveEffectiveYearStart')->willReturn(new \DateTime('2026-10-01 00:00:00'));

		$holiday = $this->createMock(HolidayService::class);
		$holiday->method('computeWorkingDaysForUser')->willReturn(1.0);
		$service = new OvertimeService(
			$this->timeEntryMapper,
			$this->workingTimeModelMapper,
			$this->userWorkingTimeModelMapper,
			$this->l10n,
			$holiday,
			$overtimeSettings,
			null,
			null,
			$this->assignmentResolver,
		);

		$this->userWorkingTimeModelMapper->method('findByUser')->willReturn([]);
		$entry = new TimeEntry();
		$entry->setUserId($userId);
		$entry->setStatus(TimeEntry::STATUS_COMPLETED);
		$entry->setStartTime(new \DateTime('2026-10-01 08:00:00'));
		$entry->setEndTime(new \DateTime('2026-10-01 17:01:12'));
		$entry->setBreaks(json_encode([]));
		$this->timeEntryMapper->method('findByUserAndDateRange')->willReturn([$entry]);

		$result = $service->calculateOvertime($userId, new \DateTime('2026-10-01'), new \DateTime('2026-10-01'));

		$this->assertSame(9.02, $result['total_hours_worked']);
		$this->assertSame(8.0, $result['required_hours']);
		$this->assertSame(1.02, $result['overtime_hours']);
	}

	/**
	 * Carry-in is end-exclusive at the day boundary: the first visible report
	 * day must not also be included in the carry-in calculation.
	 */
	public function testCumulativeWorkDeltaEndIsExclusive(): void
	{
		$userId = 'boundaryuser';
		$holiday = $this->createMock(HolidayService::class);
		$holiday->method('computeWorkingDaysForUser')->willReturnCallback(static function (string $_uid, \DateTime $start, \DateTime $end): float {
			$days = 0.0;
			for ($d = (clone $start)->setTime(0, 0, 0); $d <= $end; $d->modify('+1 day')) {
				if ((int)$d->format('N') <= 5) {
					$days += 1.0;
				}
			}
			return $days;
		});
		$service = new OvertimeService(
			$this->timeEntryMapper,
			$this->workingTimeModelMapper,
			$this->userWorkingTimeModelMapper,
			$this->l10n,
			$holiday,
			$this->overtimeSettingsService,
			null,
			null,
			$this->assignmentResolver,
		);
		$this->userWorkingTimeModelMapper->method('findByUser')->willReturn([]);

		$mk = static function (string $day, string $endTime) use ($userId): TimeEntry {
			$entry = new TimeEntry();
			$entry->setUserId($userId);
			$entry->setStatus(TimeEntry::STATUS_COMPLETED);
			$entry->setStartTime(new \DateTime($day . ' 08:00:00'));
			$entry->setEndTime(new \DateTime($day . ' ' . $endTime));
			$entry->setBreaks(json_encode([]));
			return $entry;
		};
		$entries = [
			$mk('2024-01-01', '17:00:00'), // +1 h against 8 h Soll
			$mk('2024-01-02', '14:00:00'), // −2 h against 8 h Soll
		];
		$this->timeEntryMapper->method('findByUserAndDateRange')->willReturnCallback(
			static function (string $_uid, \DateTime $from, \DateTime $to) use ($entries): array {
				return array_values(array_filter($entries, static function (TimeEntry $entry) use ($from, $to): bool {
					$start = $entry->getStartTime();
					return $start !== null && $start >= $from && $start <= $to;
				}));
			}
		);

		$delta = $service->getCumulativeWorkDelta($userId, new \DateTime('2024-01-01'), new \DateTime('2024-01-02'));

		$this->assertSame(1.0, $delta);
	}

	/**
	 * When tracking-from is in the future, the visible window must not invent undertime.
	 */
	public function testFutureTrackingFromYieldsZeroRequiredInCurrentWindow(): void
	{
		$userId = 'futureuser';
		$today = new \DateTime('today');
		$future = (clone $today)->modify('+30 days');

		$overtimeSettings = $this->createMock(UserOvertimeSettingsService::class);
		$overtimeSettings->method('getTrackingFrom')->willReturn(\DateTimeImmutable::createFromMutable($future));
		$overtimeSettings->method('getOpeningBalanceHours')->willReturn(0.0);
		$overtimeSettings->method('resolveEffectiveYearStart')->willReturnCallback(
			static function (string $_uid, int $year) use ($future): \DateTime {
				$yearStart = new \DateTime(sprintf('%04d-01-01 00:00:00', $year));
				return $future > $yearStart ? $future : $yearStart;
			}
		);

		$holiday = $this->createMock(HolidayService::class);
		$holiday->method('computeWorkingDaysForUser')->willReturn(0.0);

		$service = new OvertimeService(
			$this->timeEntryMapper,
			$this->workingTimeModelMapper,
			$this->userWorkingTimeModelMapper,
			$this->l10n,
			$holiday,
			$overtimeSettings,
			null,
			null,
			$this->assignmentResolver,
		);

		$this->userWorkingTimeModelMapper->method('findByUser')->willReturn([]);
		$this->timeEntryMapper->expects($this->never())->method('findByUserAndDateRange');

		$windowStart = (clone $today)->modify('-7 days');
		$result = $service->calculateOvertime($userId, $windowStart, $today);

		$this->assertSame(0.0, $result['required_hours']);
		$this->assertSame(0.0, $result['overtime_hours']);
		$this->assertSame(0.0, $result['total_hours_worked']);
	}

	/**
	 * BANSS weekday matrix drives required hours (Mon–Fri week without holidays).
	 */
	public function testWeekdayScheduleRequiredHoursForBanssWeek(): void
	{
		$userId = 'banssuser';
		$startDate = new \DateTime('2026-08-03'); // Monday
		$endDate = new \DateTime('2026-08-07'); // Friday

		$userModel = new UserWorkingTimeModel();
		$userModel->setId(1);
		$userModel->setUserId($userId);
		$userModel->setWorkingTimeModelId(9);
		$userModel->setStartDate(new \DateTime('2000-01-01'));

		$model = new WorkingTimeModel();
		$model->setId(9);
		$model->setName('BANSS');
		$model->setType(WorkingTimeModel::TYPE_FULL_TIME);
		$model->setWeeklyHours(40.0);
		$model->setDailyHours(8.0);
		$model->setWorkDaysPerWeek(5.0);
		$model->setBreakRulesArray([
			'weekday_schedule' => \OCA\ArbeitszeitCheck\Support\WeekdaySchedule::banssPreset(),
		]);

		$this->userWorkingTimeModelMapper->expects($this->atLeastOnce())
			->method('findByUser')
			->with($userId)
			->willReturn([$userModel]);
		$this->workingTimeModelMapper->expects($this->atLeastOnce())
			->method('find')
			->with(9)
			->willReturn($model);

		$this->holidayCalendarService->method('getHolidayWeightForUser')->willReturn(0.0);
		$this->holidayCalendarService->method('computeWorkingDaysForUser')->willReturn(5.0);
		$this->timeEntryMapper->method('findByUserAndDateRange')->willReturn([]);

		$result = $this->service->calculateOvertime($userId, $startDate, $endDate, false);

		$this->assertSame('weekday_schedule', $result['required_hours_basis']);
		$this->assertEqualsWithDelta(38.5, $result['required_hours'], 0.01);
		$this->assertEqualsWithDelta(38.5, $result['weekly_hours'], 0.01);
		$this->assertEqualsWithDelta(-38.5, $result['overtime_hours'], 0.01);
	}

	/**
	 * Corrupt weekday_schedule must not change legacy required-hours math.
	 */
	public function testCorruptWeekdayScheduleFallsBackToLegacyWeeklyContract(): void
	{
		$userId = 'legacyuser';
		$startDate = new \DateTime('2026-08-03');
		$endDate = new \DateTime('2026-08-07');

		$userModel = new UserWorkingTimeModel();
		$userModel->setId(1);
		$userModel->setUserId($userId);
		$userModel->setWorkingTimeModelId(3);
		$userModel->setStartDate(new \DateTime('2000-01-01'));

		$model = new WorkingTimeModel();
		$model->setId(3);
		$model->setName('Legacy');
		$model->setType(WorkingTimeModel::TYPE_FULL_TIME);
		$model->setWeeklyHours(40.0);
		$model->setDailyHours(8.0);
		$model->setWorkDaysPerWeek(5.0);
		$model->setBreakRulesArray([
			'weekday_schedule' => ['days' => ['mon' => ['work' => true]]],
		]);

		$this->userWorkingTimeModelMapper->method('findByUser')->willReturn([$userModel]);
		$this->workingTimeModelMapper->method('find')->with(3)->willReturn($model);
		$this->holidayCalendarService->method('computeWorkingDaysForUser')->willReturn(5.0);
		$this->timeEntryMapper->method('findByUserAndDateRange')->willReturn([]);

		$result = $this->service->calculateOvertime($userId, $startDate, $endDate, false);

		$this->assertSame('weekly_contract', $result['required_hours_basis']);
		$this->assertEqualsWithDelta(40.0, $result['required_hours'], 0.01);
	}

	/**
	 * Opt-in credit service absent/null → absence_credit_hours is 0 (legacy-identical Saldo).
	 */
	public function testAbsenceCreditHoursZeroWhenCreditServiceMissing(): void
	{
		$userId = 'testuser';
		$startDate = new \DateTime('2024-01-01');
		$endDate = new \DateTime('2024-01-01');
		$this->userWorkingTimeModelMapper->method('findByUser')->willReturn([]);
		$this->holidayCalendarService->method('computeWorkingDaysForUser')->willReturn(1.0);
		$this->timeEntryMapper->method('findByUserAndDateRange')->willReturn([]);

		$result = $this->service->calculateOvertime($userId, $startDate, $endDate, false);

		$this->assertArrayHasKey('absence_credit_hours', $result);
		$this->assertSame(0.0, $result['absence_credit_hours']);
	}

	/**
	 * When credit service returns planned hours, overtime Ist includes them without inflating total_hours_worked.
	 */
	public function testPaidAbsenceCreditAddsToOvertimeWithoutInflatingWorkedHours(): void
	{
		$userId = 'testuser';
		$startDate = new \DateTime('2026-09-12');
		$endDate = new \DateTime('2026-09-12');

		$this->userWorkingTimeModelMapper->method('findByUser')->willReturn([]);
		$this->holidayCalendarService->method('computeWorkingDaysForUser')->willReturn(0.0);
		$this->timeEntryMapper->method('findByUserAndDateRange')->willReturn([]);

		$credit = $this->createMock(\OCA\ArbeitszeitCheck\Service\PaidAbsencePlannedHoursCreditService::class);
		$credit->expects($this->once())
			->method('creditHoursForRange')
			->with($userId, $this->anything(), $this->anything(), [])
			->willReturn(['hours' => 10.0, 'days_credited' => 1]);

		$service = new OvertimeService(
			$this->timeEntryMapper,
			$this->workingTimeModelMapper,
			$this->userWorkingTimeModelMapper,
			$this->l10n,
			$this->holidayCalendarService,
			$this->overtimeSettingsService,
			null,
			$credit,
			$this->assignmentResolver,
		);

		$result = $service->calculateOvertime($userId, $startDate, $endDate, false);

		$this->assertSame(0.0, $result['total_hours_worked']);
		$this->assertEqualsWithDelta(10.0, $result['absence_credit_hours'], 0.001);
		// Credit must feed Ist for Saldo even when clocked hours stay 0.
		$this->assertEqualsWithDelta(
			$result['absence_credit_hours'] - $result['required_hours'],
			$result['overtime_hours'],
			0.001
		);
	}

	public function testCalculateMonthlyAndYearlyOvertimeDelegate(): void
	{
		$this->userWorkingTimeModelMapper->method('findByUser')->willReturn([]);
		$this->timeEntryMapper->method('findByUserAndDateRange')->willReturn([]);
		$this->holidayCalendarService->method('computeWorkingDaysForUser')->willReturn(0.0);

		$monthly = $this->service->calculateMonthlyOvertime('alice');
		$this->assertArrayHasKey('overtime_hours', $monthly);
		$yearly = $this->service->calculateYearlyOvertime('alice');
		$this->assertArrayHasKey('overtime_hours', $yearly);
	}

	public function testGetCumulativeOvertimeBalanceUsesTrackingFrom(): void
	{
		$this->overtimeSettingsService->method('resolveEffectiveYearStart')
			->willReturn(new \DateTime('2026-03-01'));
		$this->userWorkingTimeModelMapper->method('findByUser')->willReturn([]);
		$this->timeEntryMapper->method('findByUserAndDateRange')->willReturn([]);
		$this->holidayCalendarService->method('computeWorkingDaysForUser')->willReturn(0.0);

		$balance = $this->service->getCumulativeOvertimeBalance('alice', new \DateTime('2026-06-15'));
		$this->assertIsFloat($balance);
	}

	public function testGetCumulativeOvertimeBalanceZeroWhenRangeEmpty(): void
	{
		// setUp resolves effective start to Jan-1 -> beforeDate Jan-1 gives an empty range
		$this->timeEntryMapper->expects($this->never())->method('findByUserAndDateRange');
		$balance = $this->service->getCumulativeOvertimeBalance('alice', new \DateTime('2026-01-01'));
		$this->assertSame(0.0, $balance);
	}

	public function testRotationRequiredHoursOverridesContract(): void
	{
		// duty-rotation provider supplies the Soll — contract path bypassed
		$rotation = $this->createMock(\OCA\ArbeitszeitCheck\Service\DutyRotationSollProvider::class);
		$rotation->method('isEnabledForOrg')->willReturn(true);
		$rotation->method('requiredHoursForDateRange')->willReturn(12.5);

		$overtimeSettings = $this->createMock(UserOvertimeSettingsService::class);
		$overtimeSettings->method('getTrackingFrom')->willReturn(null);
		$overtimeSettings->method('getOpeningBalanceHours')->willReturn(0.0);
		$overtimeSettings->method('resolveEffectiveYearStart')->willReturnCallback(
			static fn (string $u, int $y): \DateTime => new \DateTime("$y-01-01")
		);
		$holiday = $this->createMock(HolidayService::class);
		$holiday->method('getHolidayWeightForUser')->willReturn(0.0);
		$holiday->method('computeWorkingDaysForUser')->willReturn(0.0);

		$service = new OvertimeService(
			$this->timeEntryMapper,
			$this->workingTimeModelMapper,
			$this->userWorkingTimeModelMapper,
			$this->l10n,
			$holiday,
			$overtimeSettings,
			$rotation,
			null,
			$this->assignmentResolver,
		);
		$this->timeEntryMapper->method('findByUserAndDateRange')->willReturn([]);
		$result = $service->calculateOvertime('alice', new \DateTime('2026-06-01'), new \DateTime('2026-06-02'));
		$this->assertSame(-12.5, $result['overtime_hours']);
	}

	/**
	 * Unpaid leave removes the day's Soll — 5 working days à 8 h = 40 h base,
	 * one suspended day ⇒ 32 h required, and overtime is exactly the gap.
	 */
	public function testSuspensionReductionSubtractsFromRequiredHours(): void
	{
		$userId = 'testuser';

		$creditService = $this->createMock(\OCA\ArbeitszeitCheck\Service\PaidAbsencePlannedHoursCreditService::class);
		$creditService->method('creditHoursForRange')
			->willReturn(['hours' => 0.0, 'days_credited' => 0]);
		$creditService->method('sollReductionHoursForRange')
			->willReturn(['hours' => 8.0, 'days_reduced' => 1]);

		$service = new OvertimeService(
			$this->timeEntryMapper,
			$this->workingTimeModelMapper,
			$this->userWorkingTimeModelMapper,
			$this->l10n,
			$this->holidayCalendarService,
			$this->overtimeSettingsService,
			null,
			$creditService,
			$this->assignmentResolver,
		);

		$this->userWorkingTimeModelMapper->method('findByUser')->willReturn([]);
		$this->timeEntryMapper->method('findByUserAndDateRange')->willReturn([]);

		$result = $service->calculateOvertime(
			$userId,
			new \DateTime('2024-01-01'),
			new \DateTime('2024-01-07'),
		);

		// computeWorkingDaysForUser is mocked to 5 → base 40 h; 8 h suspended ⇒ 32 h.
		$this->assertSame(32.0, $result['required_hours']);
		$this->assertSame(8.0, $result['soll_reduction_hours']);
		$this->assertFalse($result['soll_reduction_error']);
		$this->assertSame(-32.0, $result['overtime_hours']);
	}

	/**
	 * Reduction outage must not inflate the balance — a failing reduction
	 * lookup falls back to the full (pre-matrix) Soll.
	 */
	public function testSuspensionReductionFailureFallsBackToFullSoll(): void
	{
		$userId = 'testuser';

		$creditService = $this->createMock(\OCA\ArbeitszeitCheck\Service\PaidAbsencePlannedHoursCreditService::class);
		$creditService->method('creditHoursForRange')
			->willReturn(['hours' => 0.0, 'days_credited' => 0]);
		$creditService->method('sollReductionHoursForRange')
			->willThrowException(new \RuntimeException('db gone'));

		$service = new OvertimeService(
			$this->timeEntryMapper,
			$this->workingTimeModelMapper,
			$this->userWorkingTimeModelMapper,
			$this->l10n,
			$this->holidayCalendarService,
			$this->overtimeSettingsService,
			null,
			$creditService,
			$this->assignmentResolver,
		);

		$this->userWorkingTimeModelMapper->method('findByUser')->willReturn([]);
		$this->timeEntryMapper->method('findByUserAndDateRange')->willReturn([]);

		$result = $service->calculateOvertime(
			$userId,
			new \DateTime('2024-01-01'),
			new \DateTime('2024-01-07'),
		);

		$this->assertSame(40.0, $result['required_hours']);
		$this->assertSame(0.0, $result['soll_reduction_hours']);
		$this->assertTrue($result['soll_reduction_error']);
	}

	/**
	 * Vacation credit lifts Ist: the leave credit lands in overtime_hours
	 * alongside clocked time (Peter's −60 h case becomes ~0).
	 */
	public function testLeaveCreditCountsTowardOvertimeIst(): void
	{
		$userId = 'testuser';

		$creditService = $this->createMock(\OCA\ArbeitszeitCheck\Service\PaidAbsencePlannedHoursCreditService::class);
		$creditService->method('creditHoursForRange')
			->willReturn(['hours' => 40.0, 'days_credited' => 5]);
		$creditService->method('sollReductionHoursForRange')
			->willReturn(['hours' => 0.0, 'days_reduced' => 0]);

		$service = new OvertimeService(
			$this->timeEntryMapper,
			$this->workingTimeModelMapper,
			$this->userWorkingTimeModelMapper,
			$this->l10n,
			$this->holidayCalendarService,
			$this->overtimeSettingsService,
			null,
			$creditService,
			$this->assignmentResolver,
		);

		$this->userWorkingTimeModelMapper->method('findByUser')->willReturn([]);
		$this->timeEntryMapper->method('findByUserAndDateRange')->willReturn([]);

		$result = $service->calculateOvertime(
			$userId,
			new \DateTime('2024-01-01'),
			new \DateTime('2024-01-07'),
		);

		$this->assertSame(40.0, $result['absence_credit_hours']);
		$this->assertSame(0.0, $result['overtime_hours']);
	}

	private function buildAssignedModel(
		string $userId,
		int $modelId,
		float $dailyHours,
		float $weeklyHours,
		?array $schedulePreset = null,
	): void {
		$userModel = new UserWorkingTimeModel();
		$userModel->setUserId($userId);
		$userModel->setWorkingTimeModelId($modelId);
		$userModel->setStartDate(new \DateTime('2000-01-01'));
		$this->userWorkingTimeModelMapper->method('findByUser')
			->with($userId)->willReturn([$userModel]);

		$model = new WorkingTimeModel();
		$model->setName('Contract');
		$model->setType(WorkingTimeModel::TYPE_FULL_TIME);
		$model->setDailyHours($dailyHours);
		$model->setWeeklyHours($weeklyHours);
		if ($schedulePreset !== null) {
			$model->setBreakRulesArray(
				\OCA\ArbeitszeitCheck\Support\WeekdaySchedule::mergeIntoBreakRules(null, $schedulePreset)
			);
		}
		$this->workingTimeModelMapper->method('find')->with($modelId)->willReturn($model);
	}

	private function serviceWithRotation(DutyRotationSollProvider $rotation): OvertimeService
	{
		return new OvertimeService(
			$this->timeEntryMapper,
			$this->workingTimeModelMapper,
			$this->userWorkingTimeModelMapper,
			$this->l10n,
			$this->holidayCalendarService,
			$this->overtimeSettingsService,
			$rotation,
			null,
			$this->assignmentResolver,
		);
	}

	/**
	 * Customer undertime case: 6 h worked on an 8 h-Soll anchor day is
	 * visible as −2 h; the anchor-day target is not waived.
	 */
	public function testTrackingFromAnchorDayCountsUndertimeCustomerCase(): void
	{
		$userId = 'philip';
		$overtimeSettings = $this->createMock(UserOvertimeSettingsService::class);
		$overtimeSettings->method('getTrackingFrom')->willReturn(new \DateTimeImmutable('2026-10-01'));
		$overtimeSettings->method('getOpeningBalanceHours')->willReturn(0.0);
		$overtimeSettings->method('resolveEffectiveYearStart')->willReturn(new \DateTime('2026-10-01 00:00:00'));
		$holiday = $this->createMock(HolidayService::class);
		$holiday->method('computeWorkingDaysForUser')->willReturn(1.0);
		$service = new OvertimeService(
			$this->timeEntryMapper,
			$this->workingTimeModelMapper,
			$this->userWorkingTimeModelMapper,
			$this->l10n,
			$holiday,
			$overtimeSettings,
			null,
			null,
			$this->assignmentResolver,
		);
		$this->userWorkingTimeModelMapper->method('findByUser')->willReturn([]);
		$entry = new TimeEntry();
		$entry->setUserId($userId);
		$entry->setStatus(TimeEntry::STATUS_COMPLETED);
		$entry->setStartTime(new \DateTime('2026-10-01 08:00:00'));
		$entry->setEndTime(new \DateTime('2026-10-01 14:00:00'));
		$entry->setBreaks(json_encode([]));
		$this->timeEntryMapper->method('findByUserAndDateRange')->willReturn([$entry]);

		$result = $service->calculateOvertime($userId, new \DateTime('2026-10-01'), new \DateTime('2026-10-01'));

		$this->assertSame(6.0, $result['total_hours_worked']);
		$this->assertSame(8.0, $result['required_hours']);
		$this->assertSame(-2.0, $result['overtime_hours']);
	}

	/**
	 * Before the first accrual instant the opening balance does not exist yet;
	 * it must not leak into cumulative balance fields for earlier reports.
	 */
	public function testRangeBeforeTrackingFromExcludesOpeningBalance(): void
	{
		$userId = 'futureuser';
		$anchor = new \DateTimeImmutable('2026-10-01');
		$overtimeSettings = $this->createMock(UserOvertimeSettingsService::class);
		$overtimeSettings->method('getTrackingFrom')->willReturn($anchor);
		$overtimeSettings->method('getOpeningBalanceHours')->willReturn(-3.0);
		$overtimeSettings->method('resolveEffectiveYearStart')->willReturn(new \DateTime('2026-10-01 00:00:00'));
		$holiday = $this->createMock(HolidayService::class);
		$holiday->method('computeWorkingDaysForUser')->willReturn(0.0);
		$service = new OvertimeService(
			$this->timeEntryMapper,
			$this->workingTimeModelMapper,
			$this->userWorkingTimeModelMapper,
			$this->l10n,
			$holiday,
			$overtimeSettings,
			null,
			null,
			$this->assignmentResolver,
		);
		$this->userWorkingTimeModelMapper->method('findByUser')->willReturn([]);
		$this->timeEntryMapper->expects($this->never())->method('findByUserAndDateRange');

		$result = $service->calculateOvertime($userId, new \DateTime('2026-09-01'), new \DateTime('2026-09-30'));

		$this->assertSame(0.0, $result['cumulative_balance_before']);
		$this->assertSame(0.0, $result['cumulative_balance_after']);
		$this->assertSame(-3.0, $result['opening_balance_hours']);
	}

	/**
	 * Opening balance is a boundary balance, not per-period overtime: once the
	 * anchor is reached it appears exactly once in cumulative balance, while
	 * later reports receive it once plus the end-exclusive carry-in delta.
	 */
	public function testOpeningBalanceAppearsExactlyOnceAcrossReportStarts(): void
	{
		$userId = 'openinguser';
		$overtimeSettings = $this->createMock(UserOvertimeSettingsService::class);
		$overtimeSettings->method('getTrackingFrom')->willReturn(new \DateTimeImmutable('2026-10-01'));
		$overtimeSettings->method('getOpeningBalanceHours')->willReturn(-3.0);
		$overtimeSettings->method('resolveEffectiveYearStart')->willReturn(new \DateTime('2026-10-01 00:00:00'));
		$holiday = $this->createMock(HolidayService::class);
		$holiday->method('computeWorkingDaysForUser')->willReturnCallback(
			static function (string $_uid, \DateTime $start, \DateTime $end): float {
				return $start->format('Y-m-d') === '2026-10-01' ? 1.0 : 0.0;
			}
		);
		$service = new OvertimeService(
			$this->timeEntryMapper,
			$this->workingTimeModelMapper,
			$this->userWorkingTimeModelMapper,
			$this->l10n,
			$holiday,
			$overtimeSettings,
			null,
			null,
			$this->assignmentResolver,
		);
		$this->userWorkingTimeModelMapper->method('findByUser')->willReturn([]);

		$entry = new TimeEntry();
		$entry->setUserId($userId);
		$entry->setStatus(TimeEntry::STATUS_COMPLETED);
		$entry->setStartTime(new \DateTime('2026-10-01 08:00:00'));
		$entry->setEndTime(new \DateTime('2026-10-01 17:00:00'));
		$entry->setBreaks(json_encode([]));
		$this->timeEntryMapper->method('findByUserAndDateRange')->willReturnCallback(
			static function (string $_uid, \DateTime $from, \DateTime $to) use ($entry): array {
				$start = $entry->getStartTime();
				return $start !== null && $start >= $from && $start <= $to ? [$entry] : [];
			}
		);

		// Anchor-including report: opening once before the visible period.
		$anchorReport = $service->calculateOvertime($userId, new \DateTime('2026-10-01'), new \DateTime('2026-10-31'));
		$this->assertSame(-3.0, $anchorReport['cumulative_balance_before']);
		$this->assertSame(-2.0, $anchorReport['cumulative_balance_after']);

		// Later report: opening once plus the +1 h end-exclusive carry-in from
		// the anchor day. Double-including opening would produce -5.0 here.
		$laterReport = $service->calculateOvertime($userId, new \DateTime('2026-11-01'), new \DateTime('2026-11-30'));
		$this->assertSame(-2.0, $laterReport['cumulative_balance_before']);
	}

	/**
	 * Anchor day under rotation uses the roster target source exactly like
	 * any other day — no anchor-specific substitute target exists.
	 */
	public function testTrackingAnchorDayUsesRotationTargetSource(): void
	{
		$rotation = $this->createMock(DutyRotationSollProvider::class);
		$rotation->method('isEnabledForOrg')->willReturn(true);
		$rotation->method('requiredHoursForDateRange')->willReturn(7.5);
		$overtimeSettings = $this->createMock(UserOvertimeSettingsService::class);
		$overtimeSettings->method('getTrackingFrom')->willReturn(new \DateTimeImmutable('2026-10-01'));
		$overtimeSettings->method('getOpeningBalanceHours')->willReturn(0.0);
		$overtimeSettings->method('resolveEffectiveYearStart')->willReturn(new \DateTime('2026-10-01 00:00:00'));
		$service = new OvertimeService(
			$this->timeEntryMapper,
			$this->workingTimeModelMapper,
			$this->userWorkingTimeModelMapper,
			$this->l10n,
			$this->holidayCalendarService,
			$overtimeSettings,
			$rotation,
			null,
			$this->assignmentResolver,
		);
		$this->timeEntryMapper->method('findByUserAndDateRange')->willReturn([]);

		$result = $service->calculateOvertime('alice', new \DateTime('2026-10-01'), new \DateTime('2026-10-01'));

		$this->assertSame(7.5, $result['required_hours']);
		$this->assertSame(-7.5, $result['overtime_hours']);
	}

	/**
	 * Weekday-schedule + half-holiday weight on the anchor day uses the same
	 * target arithmetic as any other day (Thu BANSS 8.5 h × remaining 0.5).
	 */
	public function testTrackingAnchorDayUsesWeekdayScheduleAndHolidayWeight(): void
	{
		$userId = 'scheduleuser';
		$this->buildAssignedModel($userId, 9, 8.0, 40.0, \OCA\ArbeitszeitCheck\Support\WeekdaySchedule::banssPreset());
		$overtimeSettings = $this->createMock(UserOvertimeSettingsService::class);
		$overtimeSettings->method('getTrackingFrom')->willReturn(new \DateTimeImmutable('2026-10-01')); // Thursday
		$overtimeSettings->method('getOpeningBalanceHours')->willReturn(0.0);
		$overtimeSettings->method('resolveEffectiveYearStart')->willReturn(new \DateTime('2026-10-01 00:00:00'));
		$holiday = $this->createMock(HolidayService::class);
		$holiday->method('getHolidayWeightForUser')->willReturn(0.5);
		$service = new OvertimeService(
			$this->timeEntryMapper,
			$this->workingTimeModelMapper,
			$this->userWorkingTimeModelMapper,
			$this->l10n,
			$holiday,
			$overtimeSettings,
			null,
			null,
			$this->assignmentResolver,
		);
		$this->timeEntryMapper->method('findByUserAndDateRange')->willReturn([]);

		$result = $service->calculateOvertime($userId, new \DateTime('2026-10-01'), new \DateTime('2026-10-01'));

		$this->assertSame(4.25, $result['required_hours']);
		$this->assertSame(-4.25, $result['overtime_hours']);
	}

	/**
	 * daily_hours is a write-mostly column: required-hours math never uses
	 * it (weekly/5 is the Soll basis) and the vacation debit clamps it to
	 * ≤ 24 h. A stale 78 must not reach the comp-day estimate divisor —
	 * that is what printed "≈ 1 day" under a +133 h balance.
	 */
	public function testAverageDailyPlannedHoursFallsBackToWeeklyWhenDailyCorrupt(): void
	{
		$this->buildAssignedModel('u1', 3, 78.0, 39.0);

		$planned = $this->service->getAverageDailyPlannedHours('u1');

		$this->assertEqualsWithDelta(7.8, $planned['daily_hours'], 0.001);
	}

	public function testAverageDailyPlannedHoursKeepsValidDaily(): void
	{
		$this->buildAssignedModel('u1', 3, 6.5, 32.5);

		$planned = $this->service->getAverageDailyPlannedHours('u1');

		$this->assertEqualsWithDelta(6.5, $planned['daily_hours'], 0.001);
	}

	public function testAverageDailyPlannedHoursFallsBackToWeeklyWhenDailyNonPositive(): void
	{
		// Legacy row with a stored 0 contract (pre-MH-02 writes): weekly
		// still carries the real Soll — derive from it instead of 0.
		$this->buildAssignedModel('u1', 3, 0.0, 39.0);

		$planned = $this->service->getAverageDailyPlannedHours('u1');

		$this->assertEqualsWithDelta(7.8, $planned['daily_hours'], 0.001);
	}

	public function testAverageDailyPlannedHoursUsesRotationDayNets(): void
	{
		$rotation = $this->createMock(DutyRotationSollProvider::class);
		$rotation->method('isEnabledForOrg')->willReturn(true);
		$rotation->method('dayNetHoursForUser')->willReturnCallback(
			static fn (string $u, \DateTimeInterface $d): ?float =>
				((int)$d->format('N') <= 5) ? 8.5 : 0.0
		);
		$rotation->method('getWeekTargetBasis')->willReturn('rotation_pattern');

		// The roster is the authority for rotation users — the contract
		// resolver must not even run for them.
		$this->userWorkingTimeModelMapper->expects($this->never())->method('findByUser');

		$planned = $this->serviceWithRotation($rotation)->getAverageDailyPlannedHours('u1');

		$this->assertEqualsWithDelta(8.5, $planned['daily_hours'], 0.001);
		$this->assertSame('rotation_pattern', $planned['basis']);
	}

	public function testAverageDailyPlannedHoursRotationAveragesOnlyScheduledDays(): void
	{
		// A 3-shift week (3 × 12.5 h) must divide by 12.5, not by a
		// calendar-week average (39/7) and not by the contract placeholder.
		$rotation = $this->createMock(DutyRotationSollProvider::class);
		$rotation->method('isEnabledForOrg')->willReturn(true);
		$rotation->method('dayNetHoursForUser')->willReturnCallback(
			static fn (string $u, \DateTimeInterface $d): ?float =>
				((int)$d->format('N') <= 3) ? 12.5 : 0.0
		);
		$rotation->method('getWeekTargetBasis')->willReturn('published_roster');

		$planned = $this->serviceWithRotation($rotation)->getAverageDailyPlannedHours('u1');

		$this->assertEqualsWithDelta(12.5, $planned['daily_hours'], 0.001);
		$this->assertSame('published_roster', $planned['basis']);
	}

	public function testAverageDailyPlannedHoursFallsBackToContractOnRotationMiss(): void
	{
		// Roster miss (sealed month / facade down / user not on rotation):
		// the contract path stays the fallback, same as required-hours math.
		$rotation = $this->createMock(DutyRotationSollProvider::class);
		$rotation->method('isEnabledForOrg')->willReturn(true);
		$rotation->method('dayNetHoursForUser')->willReturn(null);

		$this->buildAssignedModel('u1', 3, 7.8, 39.0);

		$planned = $this->serviceWithRotation($rotation)->getAverageDailyPlannedHours('u1');

		$this->assertEqualsWithDelta(7.8, $planned['daily_hours'], 0.001);
	}

	public function testAverageDailyPlannedHoursFallsBackToContractWhenWeekAllFree(): void
	{
		// Roster resolves but schedules nothing this week — 0 h tells the
		// estimate nothing about day value, so the contract answers.
		$rotation = $this->createMock(DutyRotationSollProvider::class);
		$rotation->method('isEnabledForOrg')->willReturn(true);
		$rotation->method('dayNetHoursForUser')->willReturn(0.0);

		$this->buildAssignedModel('u1', 3, 7.8, 39.0);

		$planned = $this->serviceWithRotation($rotation)->getAverageDailyPlannedHours('u1');

		$this->assertEqualsWithDelta(7.8, $planned['daily_hours'], 0.001);
	}
}
