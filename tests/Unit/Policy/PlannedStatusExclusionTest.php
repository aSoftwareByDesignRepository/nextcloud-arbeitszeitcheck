<?php

declare(strict_types=1);

/**
 * FM-07 contract gate: status=planned (Urlaubswunsch) must NEVER leak into
 * the request pipeline. The exclusion contract lives in three places and
 * this test pins all of them:
 *
 *  1. Absence::REQUEST_STATUSES — the allow-list every legacy consumer is
 *     pinned to; must contain all six request statuses and never `planned`.
 *  2. The decision policy — `planned` denies every lifecycle action with
 *     `not_requestable` and allows only the two wish actions; every other
 *     status denies wish actions with `not_a_wish`.
 *  3. blockingStatuses()/findOverlapping — wishes never block anything.
 *
 * A second layer greps the request-pipeline consumers to prove they pass
 * REQUEST_STATUSES (or a dedicated planned finder) — not a raw status param
 * that could be widened by accident.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\Policy;

use OCA\ArbeitszeitCheck\Db\Absence;
use OCA\ArbeitszeitCheck\Policy\AbsenceDecisionPolicy;
use PHPUnit\Framework\TestCase;

class PlannedStatusExclusionTest extends TestCase
{
	private function appFile(string $rel): string
	{
		$src = file_get_contents(dirname(__DIR__, 3) . '/' . $rel);
		$this->assertNotFalse($src, "cannot read $rel");
		return $src;
	}

	public function testRequestStatusesExcludesPlanned(): void
	{
		$this->assertNotContains(
			Absence::STATUS_PLANNED,
			Absence::REQUEST_STATUSES,
			'REQUEST_STATUSES must never contain planned — the whole FM-07 contract'
		);
		$this->assertCount(6, Absence::REQUEST_STATUSES);
		$this->assertContains(Absence::STATUS_PENDING, Absence::REQUEST_STATUSES);
		$this->assertContains(Absence::STATUS_APPROVED, Absence::REQUEST_STATUSES);
		$this->assertContains(Absence::STATUS_REJECTED, Absence::REQUEST_STATUSES);
		$this->assertContains(Absence::STATUS_CANCELLED, Absence::REQUEST_STATUSES);
		$this->assertContains(Absence::STATUS_SUBSTITUTE_PENDING, Absence::REQUEST_STATUSES);
		$this->assertContains(Absence::STATUS_SUBSTITUTE_DECLINED, Absence::REQUEST_STATUSES);
	}

	public function testStatusesIsRequestStatusesPlusPlanned(): void
	{
		$this->assertSame(
			array_values(array_merge(Absence::REQUEST_STATUSES, [Absence::STATUS_PLANNED])),
			array_values(array_unique(array_merge(Absence::REQUEST_STATUSES, Absence::STATUSES))),
			'STATUSES must be exactly REQUEST_STATUSES ∪ {planned}'
		);
		$this->assertContains(Absence::STATUS_PLANNED, Absence::STATUSES);
	}

	public function testPlannedDeniesEveryLifecycleAction(): void
	{
		foreach (AbsenceDecisionPolicy::ACTIONS as $action) {
			$this->assertFalse(
				AbsenceDecisionPolicy::allows(Absence::STATUS_PLANNED, $action),
				"planned must deny lifecycle action $action"
			);
			$this->assertSame(
				AbsenceDecisionPolicy::DENY_NOT_REQUESTABLE,
				AbsenceDecisionPolicy::denyCode(Absence::STATUS_PLANNED, $action),
				"planned/$action must deny with not_requestable, not not_approved"
			);
		}
	}

	public function testPlannedAllowsOnlyWishActions(): void
	{
		foreach (AbsenceDecisionPolicy::WISH_ACTIONS as $action) {
			$this->assertTrue(
				AbsenceDecisionPolicy::allows(Absence::STATUS_PLANNED, $action),
				"planned must allow wish action $action"
			);
		}
		foreach (Absence::REQUEST_STATUSES as $status) {
			foreach (AbsenceDecisionPolicy::WISH_ACTIONS as $action) {
				$this->assertFalse(
					AbsenceDecisionPolicy::allows($status, $action),
					"$status must deny wish action $action"
				);
				$this->assertSame(
					AbsenceDecisionPolicy::DENY_NOT_A_WISH,
					AbsenceDecisionPolicy::denyCode($status, $action)
				);
			}
		}
	}

	public function testPlannedNeverBlocksCalendarOrOverlap(): void
	{
		$this->assertFalse(
			AbsenceDecisionPolicy::blocksCalendar(Absence::STATUS_PLANNED),
			'a wish must never block the calendar'
		);
		$this->assertNotContains(
			Absence::STATUS_PLANNED,
			AbsenceDecisionPolicy::blockingStatuses(),
			'findOverlapping derives from blockingStatuses — wishes must be absent'
		);
	}

	/**
	 * Consumer pin check: every request-pipeline call site that passes a
	 * status list must pass REQUEST_STATUSES (or a constant derived from
	 * it). Deliberate exemptions are allow-listed with a reason — add one
	 * only with a justification, never silently.
	 */
	public function testConsumersPinRequestStatuses(): void
	{
		// file => list of required REQUEST_STATUSES needle counts. The gate
		// counts occurrences — removing a pin fails CI.
		$requiredPins = [
			'lib/Controller/PageController.php' => 3,
			'lib/Controller/ExportController.php' => 3,
			'lib/Controller/ReportController.php' => 1,
			'lib/Controller/ManagerController.php' => 3,
			'lib/Service/CalculationProofExportService.php' => 1,
			'lib/Service/MonthClosureService.php' => 2,
			'lib/Service/PlannedEndResolver.php' => 1,
			'lib/Service/ReportingService.php' => 2,
			'lib/Service/PaidAbsencePlannedHoursCreditService.php' => 2,
			'lib/Service/AbsenceService.php' => 1,
			'lib/BackgroundJob/MissingTimeEntryJob.php' => 1,
		];
		foreach ($requiredPins as $file => $minCount) {
			$src = $this->appFile($file);
			$count = substr_count($src, 'REQUEST_STATUSES');
			$this->assertGreaterThanOrEqual(
				$minCount,
				$count,
				"$file must pin Absence::REQUEST_STATUSES at ≥$minCount call sites (found $count)"
			);
		}
	}

	/**
	 * Deliberate non-pin: the GDPR data export (Art. 20) must include
	 * wishes — they are the user's own data. Pin that it does NOT use
	 * REQUEST_STATUSES, so a "helpful" pin there fails this test.
	 */
	public function testGdprExportStaysUnpinned(): void
	{
		$src = $this->appFile('lib/Controller/GdprController.php');
		$this->assertSame(
			0,
			substr_count($src, 'REQUEST_STATUSES'),
			'GDPR export must not pin REQUEST_STATUSES — Art. 20 needs wishes too'
		);
	}
}
