<?php

declare(strict_types=1);

/**
 * Balance-level invariant: an approved Mon–Fri absence on a 40 h contract
 * must produce exactly the net effect the type matrix promises — through the
 * real OvertimeService + real PaidAbsencePlannedHoursCreditService, no
 * service-level mocks between them. This is the executable "never again" for
 * the vacation-Minusstunden class: any future type, flag, or formula change
 * that lets an excused day create (or erase) balance fails here.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\Service;

use OCA\ArbeitszeitCheck\Constants;
use OCA\ArbeitszeitCheck\Db\Absence;
use OCA\ArbeitszeitCheck\Db\AbsenceMapper;
use OCA\ArbeitszeitCheck\Db\TimeEntryMapper;
use OCA\ArbeitszeitCheck\Db\UserWorkingTimeModelMapper;
use OCA\ArbeitszeitCheck\Db\WorkingTimeModelMapper;
use OCA\ArbeitszeitCheck\Service\DutyRotationSollProvider;
use OCA\ArbeitszeitCheck\Service\HolidayService;
use OCA\ArbeitszeitCheck\Service\OvertimeService;
use OCA\ArbeitszeitCheck\Service\PaidAbsencePlannedHoursCreditService;
use OCA\ArbeitszeitCheck\Service\UserOvertimeSettingsService;
use OCA\ArbeitszeitCheck\Support\AbsenceTypeCatalog;
use OCP\IConfig;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

class AbsenceSollInvariantTest extends TestCase
{
	private const WEEK_START = '2026-09-07'; // Monday
	private const WEEK_END = '2026-09-11';   // Friday

	private function overtimeService(string $type, string $sickFlag, string $leaveFlag): OvertimeService
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			static fn (string $app, string $key, string $default): string => match ($key) {
				'paid_absence_planned_hours_credit' => $sickFlag,
				'leave_soll_effects' => $leaveFlag,
				default => $default,
			}
		);

		$absence = new Absence();
		$absence->setUserId('alice');
		$absence->setType($type);
		$absence->setStatus(Absence::STATUS_APPROVED);
		$absence->setStartDate(new \DateTime(self::WEEK_START));
		$absence->setEndDate(new \DateTime(self::WEEK_END));
		$absence->setDays(5.0);

		$absenceMapper = $this->createMock(AbsenceMapper::class);
		$absenceMapper->method('findByUserAndDateRange')->willReturn([$absence]);

		$userModelMapper = $this->createMock(UserWorkingTimeModelMapper::class);
		$userModelMapper->method('findByUserAndDate')->willReturn(null);
		$userModelMapper->method('findCurrentByUser')->willReturn(null);
		$modelMapper = $this->createMock(WorkingTimeModelMapper::class);

		$holiday = $this->createMock(HolidayService::class);
		$holiday->method('getHolidayWeightForUser')->willReturn(0.0);
		$holiday->method('computeWorkingDaysForUser')->willReturn(5.0);

		$rotation = $this->createMock(DutyRotationSollProvider::class);
		$rotation->method('isEnabledForOrg')->willReturn(false);

		$creditService = new PaidAbsencePlannedHoursCreditService(
			$config,
			$absenceMapper,
			$userModelMapper,
			$modelMapper,
			$holiday,
			$rotation,
		);

		$timeEntryMapper = $this->createMock(TimeEntryMapper::class);
		$timeEntryMapper->method('findByUserAndDateRange')->willReturn([]);

		$settings = $this->createMock(UserOvertimeSettingsService::class);
		$settings->method('getTrackingFrom')->willReturn(null);
		$settings->method('getOpeningBalanceHours')->willReturn(0.0);
		$settings->method('resolveEffectiveYearStart')->willReturnCallback(
			static fn (string $u, int $y): \DateTime => new \DateTime("$y-01-01")
		);

		return new OvertimeService(
			$timeEntryMapper,
			$modelMapper,
			$userModelMapper,
			$this->createMock(IL10N::class),
			$holiday,
			$settings,
			null,
			$creditService,
		);
	}

	/**
	 * @return array<string, array{0: string, 1: float, 2: float, 3: float}>
	 *         type => [expected overtime_hours, expected credit, expected reduction]
	 *         on a 40 h Mon–Fri absence week with both gates on.
	 */
	public static function matrixInvariantProvider(): array
	{
		return [
			'vacation nets zero' => [Absence::TYPE_VACATION, 0.0, 40.0, 0.0],
			'personal leave nets zero' => [Absence::TYPE_PERSONAL_LEAVE, 0.0, 40.0, 0.0],
			'special leave nets zero' => [Absence::TYPE_SPECIAL_LEAVE, 0.0, 40.0, 0.0],
			'sick leave nets zero' => [Absence::TYPE_SICK_LEAVE, 0.0, 40.0, 0.0],
			'child sick nets zero' => [Absence::TYPE_CHILD_SICK, 0.0, 40.0, 0.0],
			'unpaid leave removes Soll' => [Absence::TYPE_UNPAID_LEAVE, 0.0, 0.0, 40.0],
			'parental leave removes Soll' => [Absence::TYPE_PARENTAL_LEAVE, 0.0, 0.0, 40.0],
			// Freizeitausgleich: the −40 h Soll gap IS the intended debit.
			'comp day debits the balance' => [Absence::TYPE_OVERTIME_COMP, -40.0, 0.0, 0.0],
			// Worked-away types: expected to be filled by stamping.
			'home office stays full Soll' => [Absence::TYPE_HOME_OFFICE, -40.0, 0.0, 0.0],
			'business trip stays full Soll' => [Absence::TYPE_BUSINESS_TRIP, -40.0, 0.0, 0.0],
		];
	}

	/**
	 * @dataProvider matrixInvariantProvider
	 */
	public function testAbsenceDeliversItsMatrixEffectThroughTheBalance(
		string $type,
		float $expectedOvertime,
		float $expectedCredit,
		float $expectedReduction,
	): void {
		$service = $this->overtimeService($type, '1', '1');
		$result = $service->calculateOvertime(
			'alice',
			new \DateTime(self::WEEK_START),
			new \DateTime(self::WEEK_END),
		);

		$this->assertEqualsWithDelta(
			$expectedOvertime,
			$result['overtime_hours'],
			0.01,
			"$type produced wrong balance delta",
		);
		$this->assertEqualsWithDelta($expectedCredit, $result['absence_credit_hours'], 0.01, "$type credit");
		$this->assertEqualsWithDelta($expectedReduction, $result['soll_reduction_hours'], 0.01, "$type reduction");
	}

	/**
	 * Statutory sick leave credits under EITHER gate: the default-on leave
	 * gate covers it (a stock install can never produce sick Minusstunden),
	 * and the legacy opt-in still works when leave effects are off. Only with
	 * BOTH gates off does a sick day hit the balance.
	 */
	public function testSickLeaveCreditsUnderEitherGate(): void
	{
		$leaveGateOnly = $this->overtimeService(Absence::TYPE_SICK_LEAVE, '0', '1')
			->calculateOvertime('alice', new \DateTime(self::WEEK_START), new \DateTime(self::WEEK_END));
		$this->assertEqualsWithDelta(0.0, $leaveGateOnly['overtime_hours'], 0.01);
		$this->assertEqualsWithDelta(40.0, $leaveGateOnly['absence_credit_hours'], 0.01);

		$sickOptInOnly = $this->overtimeService(Absence::TYPE_SICK_LEAVE, '1', '0')
			->calculateOvertime('alice', new \DateTime(self::WEEK_START), new \DateTime(self::WEEK_END));
		$this->assertEqualsWithDelta(0.0, $sickOptInOnly['overtime_hours'], 0.01);
		$this->assertEqualsWithDelta(40.0, $sickOptInOnly['absence_credit_hours'], 0.01);

		$bothOff = $this->overtimeService(Absence::TYPE_SICK_LEAVE, '0', '0')
			->calculateOvertime('alice', new \DateTime(self::WEEK_START), new \DateTime(self::WEEK_END));
		$this->assertEqualsWithDelta(-40.0, $bothOff['overtime_hours'], 0.01);
	}

	/**
	 * AC-1/NN-01: every `credit_ist` type in the catalog is reachable under
	 * default config — the gate it declares is backed by ≥1 default-on flag.
	 * A type added without a gate path fails here at declaration time.
	 */
	public function testEveryCreditIstTypeIsReachableUnderDefaultConfig(): void
	{
		foreach (AbsenceTypeCatalog::ORDER as $type) {
			$effect = AbsenceTypeCatalog::sollEffect($type);
			$gate = AbsenceTypeCatalog::gateRequirement($type);
			if ($effect === AbsenceTypeCatalog::SOLL_EFFECT_CREDIT_IST) {
				$this->assertContains(
					$gate,
					[AbsenceTypeCatalog::GATE_LEAVE_EFFECTS, AbsenceTypeCatalog::GATE_SICK_OPTIN],
					"$type is creditable but has no gate backed by a default-on flag"
				);
			} else {
				$this->assertSame(
					AbsenceTypeCatalog::GATE_NONE,
					$gate,
					"$type has effect '$effect' and must require no credit gate"
				);
			}
		}
	}

	/**
	 * Every gate name the catalog can emit maps to a real flag combination —
	 * no orphan gate names a caller cannot dispatch on.
	 */
	public function testEveryGateRequirementIsCoveredByAFlagConstant(): void
	{
		$this->assertSame('1', Constants::CONFIG_LEAVE_SOLL_EFFECTS_DEFAULT);
		$this->assertSame('1', Constants::CONFIG_PAID_ABSENCE_PLANNED_HOURS_CREDIT_DEFAULT);
		foreach (AbsenceTypeCatalog::ORDER as $type) {
			$this->assertContains(
				AbsenceTypeCatalog::gateRequirement($type),
				[
					AbsenceTypeCatalog::GATE_LEAVE_EFFECTS,
					AbsenceTypeCatalog::GATE_SICK_OPTIN,
					AbsenceTypeCatalog::GATE_NONE,
				],
				"$type declares an unknown gate requirement"
			);
		}
	}

	/**
	 * The 3b-3d incident: a stock install must credit certified sick days —
	 * the "balance heals itself after the update" promise covers sick too.
	 */
	public function testApprovedSickLeaveCreditsUnderDefaultConfig(): void
	{
		$service = $this->overtimeService(
			Absence::TYPE_SICK_LEAVE,
			Constants::CONFIG_PAID_ABSENCE_PLANNED_HOURS_CREDIT_DEFAULT,
			Constants::CONFIG_LEAVE_SOLL_EFFECTS_DEFAULT,
		);
		$result = $service->calculateOvertime(
			'alice',
			new \DateTime(self::WEEK_START),
			new \DateTime(self::WEEK_END),
		);

		$this->assertEqualsWithDelta(0.0, $result['overtime_hours'], 0.01);
		$this->assertEqualsWithDelta(40.0, $result['absence_credit_hours'], 0.01);
	}
}
