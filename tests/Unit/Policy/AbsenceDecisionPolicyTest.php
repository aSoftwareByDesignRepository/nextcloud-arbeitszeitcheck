<?php

declare(strict_types=1);

/**
 * Totality + truth tests for the absence decision policy (spec
 * absence-lifecycle-truth-2026-12-10, FM-02/FM-03). The table is iterated
 * from {@see Absence::STATUSES} × {@see AbsenceDecisionPolicy::ACTIONS} —
 * a status or action added without a policy row fails here at CI, not in
 * production.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\Policy;

use OCA\ArbeitszeitCheck\Db\Absence;
use OCA\ArbeitszeitCheck\Policy\AbsenceDecisionPolicy;
use PHPUnit\Framework\TestCase;

class AbsenceDecisionPolicyTest extends TestCase
{
	/** AC-6: 6 statuses × 11 actions — every cell answers completely. */
	public function testTableIsTotal(): void
	{
		$this->assertCount(11, AbsenceDecisionPolicy::ACTIONS);
		foreach (Absence::STATUSES as $status) {
			foreach (AbsenceDecisionPolicy::ACTIONS as $action) {
				$allows = AbsenceDecisionPolicy::allows($status, $action);
				$deny = AbsenceDecisionPolicy::denyCode($status, $action);
				if ($allows) {
					$this->assertSame('', $deny, "$status/$action: allow cell must not carry a deny code");
					$this->assertNotNull(
						AbsenceDecisionPolicy::targetStatus($status, $action),
						"$status/$action: allow cell must return targetStatus"
					);
					$this->assertNotSame(
						'',
						AbsenceDecisionPolicy::auditAction($status, $action),
						"$status/$action: allow cell must return auditAction"
					);
				} else {
					$this->assertNotSame('', $deny, "$status/$action: deny cell must carry a deny code");
					$this->assertNull(AbsenceDecisionPolicy::targetStatus($status, $action));
				}
			}
		}
	}

	/**
	 * D-1 (Alex-approved): owner self-cancel of a booked absence is the
	 * 11th action — `approved` future rows are cancellable (startDate leg
	 * stays at the call site), `substitute_declined` is not (a live
	 * manager-decision workflow exists — withdraw via delete instead).
	 */
	public function testOwnerCancelBooked(): void
	{
		foreach ([
			Absence::STATUS_PENDING,
			Absence::STATUS_SUBSTITUTE_PENDING,
			Absence::STATUS_APPROVED,
		] as $status) {
			$this->assertTrue(
				AbsenceDecisionPolicy::allows($status, AbsenceDecisionPolicy::ACTION_OWNER_CANCEL_BOOKED),
				"$status must be cancellable"
			);
			$this->assertSame(
				Absence::STATUS_CANCELLED,
				AbsenceDecisionPolicy::targetStatus($status, AbsenceDecisionPolicy::ACTION_OWNER_CANCEL_BOOKED)
			);
			$this->assertSame(
				'absence_cancelled',
				AbsenceDecisionPolicy::auditAction($status, AbsenceDecisionPolicy::ACTION_OWNER_CANCEL_BOOKED)
			);
		}
		$this->assertSame(
			AbsenceDecisionPolicy::DENY_NOT_CANCELLABLE,
			AbsenceDecisionPolicy::denyCode(Absence::STATUS_SUBSTITUTE_DECLINED, AbsenceDecisionPolicy::ACTION_OWNER_CANCEL_BOOKED)
		);
		foreach ([Absence::STATUS_REJECTED, Absence::STATUS_CANCELLED] as $decided) {
			$this->assertSame(
				AbsenceDecisionPolicy::DENY_ALREADY_DECIDED,
				AbsenceDecisionPolicy::denyCode($decided, AbsenceDecisionPolicy::ACTION_OWNER_CANCEL_BOOKED)
			);
		}
	}

	/** AC-6c: the third deadlock — declined rows stay manager-decidable. */
	public function testSubstituteDeclinedIsManagerDecidable(): void
	{
		$this->assertTrue(AbsenceDecisionPolicy::allows(Absence::STATUS_SUBSTITUTE_DECLINED, AbsenceDecisionPolicy::ACTION_MANAGER_APPROVE));
		$this->assertTrue(AbsenceDecisionPolicy::allows(Absence::STATUS_SUBSTITUTE_DECLINED, AbsenceDecisionPolicy::ACTION_MANAGER_REJECT));
		$this->assertSame(Absence::STATUS_APPROVED, AbsenceDecisionPolicy::targetStatus(Absence::STATUS_SUBSTITUTE_DECLINED, AbsenceDecisionPolicy::ACTION_MANAGER_APPROVE));
	}

	/** AC-8: 1.13.5 semantics pinned — manager decides substitute_pending + skip audit. */
	public function testManagerDecisionOnSubstitutePendingSkipsStage(): void
	{
		$this->assertTrue(AbsenceDecisionPolicy::allows(Absence::STATUS_SUBSTITUTE_PENDING, AbsenceDecisionPolicy::ACTION_MANAGER_APPROVE));
		$this->assertTrue(AbsenceDecisionPolicy::skipsSubstituteStage(Absence::STATUS_SUBSTITUTE_PENDING, AbsenceDecisionPolicy::ACTION_MANAGER_APPROVE));
		$this->assertTrue(AbsenceDecisionPolicy::skipsSubstituteStage(Absence::STATUS_SUBSTITUTE_PENDING, AbsenceDecisionPolicy::ACTION_MANAGER_REJECT));
		$this->assertFalse(AbsenceDecisionPolicy::skipsSubstituteStage(Absence::STATUS_PENDING, AbsenceDecisionPolicy::ACTION_MANAGER_APPROVE));
		$this->assertTrue(AbsenceDecisionPolicy::allows(Absence::STATUS_SUBSTITUTE_PENDING, AbsenceDecisionPolicy::ACTION_SUBSTITUTE_APPROVE));
		$this->assertSame(Absence::STATUS_PENDING, AbsenceDecisionPolicy::targetStatus(Absence::STATUS_SUBSTITUTE_PENDING, AbsenceDecisionPolicy::ACTION_SUBSTITUTE_APPROVE));
		$this->assertSame(Absence::STATUS_SUBSTITUTE_DECLINED, AbsenceDecisionPolicy::targetStatus(Absence::STATUS_SUBSTITUTE_PENDING, AbsenceDecisionPolicy::ACTION_SUBSTITUTE_DECLINE));
	}

	/**
	 * AC-7 + NN-02: `already_decided` is only emitted for decided rows —
	 * pending-stage violations tell the truth (`not_awaiting_substitute`),
	 * and request actions deny `not_approved` on every non-approved status.
	 */
	public function testDecidedStatusesOnlyProduceAlreadyDecided(): void
	{
		foreach ([Absence::STATUS_PENDING, Absence::STATUS_SUBSTITUTE_PENDING, Absence::STATUS_SUBSTITUTE_DECLINED] as $open) {
			foreach (AbsenceDecisionPolicy::ACTIONS as $action) {
				$this->assertNotSame(
					AbsenceDecisionPolicy::DENY_ALREADY_DECIDED,
					AbsenceDecisionPolicy::denyCode($open, $action),
					"$open/$action must not claim 'already decided'"
				);
			}
		}
		foreach ([Absence::STATUS_APPROVED, Absence::STATUS_REJECTED, Absence::STATUS_CANCELLED] as $decided) {
			foreach ([
				AbsenceDecisionPolicy::ACTION_MANAGER_APPROVE,
				AbsenceDecisionPolicy::ACTION_MANAGER_REJECT,
				AbsenceDecisionPolicy::ACTION_OWNER_CANCEL,
				AbsenceDecisionPolicy::ACTION_OWNER_EDIT,
				AbsenceDecisionPolicy::ACTION_SUBSTITUTE_APPROVE,
				AbsenceDecisionPolicy::ACTION_SUBSTITUTE_DECLINE,
			] as $lifecycle) {
				$this->assertSame(
					AbsenceDecisionPolicy::DENY_ALREADY_DECIDED,
					AbsenceDecisionPolicy::denyCode($decided, $lifecycle),
					"$decided/$lifecycle must deny already_decided"
				);
			}
		}
		foreach (Absence::REQUEST_STATUSES as $status) {
			if ($status === Absence::STATUS_APPROVED) {
				continue;
			}
			foreach ([
				AbsenceDecisionPolicy::ACTION_APPROVE_CANCEL_REQUEST,
				AbsenceDecisionPolicy::ACTION_DECLINE_CANCEL_REQUEST,
				AbsenceDecisionPolicy::ACTION_APPROVE_CORRECTION_REQUEST,
				AbsenceDecisionPolicy::ACTION_DECLINE_CORRECTION_REQUEST,
			] as $request) {
				$this->assertSame(
					AbsenceDecisionPolicy::DENY_NOT_APPROVED,
					AbsenceDecisionPolicy::denyCode($status, $request),
					"$status/$request must deny not_approved"
				);
			}
		}
	}

	/**
	 * FM-06/AC-3: a wish is visible-but-not-actionable — every lifecycle
	 * action denies `not_requestable` (a manager can never decide a wish),
	 * and because every cell denies, {@see blocksCalendar()} keeps wishes
	 * out of overlap checks and calendar occupancy.
	 */
	public function testPlannedStatusIsRequestInert(): void
	{
		foreach (AbsenceDecisionPolicy::ACTIONS as $action) {
			$this->assertFalse(
				AbsenceDecisionPolicy::allows(Absence::STATUS_PLANNED, $action),
				"planned/$action must never allow a lifecycle transition"
			);
			$this->assertSame(
				AbsenceDecisionPolicy::DENY_NOT_REQUESTABLE,
				AbsenceDecisionPolicy::denyCode(Absence::STATUS_PLANNED, $action),
				"planned/$action must deny not_requestable"
			);
		}
		$this->assertFalse(
			in_array(Absence::STATUS_PLANNED, AbsenceDecisionPolicy::blockingStatuses(), true),
			'planned must never be a blocking status'
		);
	}

	/** FM-06: wish actions are allow-only on `planned`, denied elsewhere. */
	public function testWishActionsArePlannedOnly(): void
	{
		$this->assertTrue(AbsenceDecisionPolicy::allows(Absence::STATUS_PLANNED, AbsenceDecisionPolicy::ACTION_PLANNED_SUBMIT));
		$this->assertSame(Absence::STATUS_PENDING, AbsenceDecisionPolicy::targetStatus(Absence::STATUS_PLANNED, AbsenceDecisionPolicy::ACTION_PLANNED_SUBMIT));
		$this->assertSame('planned_submitted', AbsenceDecisionPolicy::auditAction(Absence::STATUS_PLANNED, AbsenceDecisionPolicy::ACTION_PLANNED_SUBMIT));
		$this->assertTrue(AbsenceDecisionPolicy::allows(Absence::STATUS_PLANNED, AbsenceDecisionPolicy::ACTION_PLANNED_DELETE));
		$this->assertSame('planned_deleted', AbsenceDecisionPolicy::auditAction(Absence::STATUS_PLANNED, AbsenceDecisionPolicy::ACTION_PLANNED_DELETE));
		foreach (Absence::REQUEST_STATUSES as $status) {
			$this->assertSame(
				AbsenceDecisionPolicy::DENY_NOT_A_WISH,
				AbsenceDecisionPolicy::denyCode($status, AbsenceDecisionPolicy::ACTION_PLANNED_SUBMIT),
				"$status must deny planned_submit with not_a_wish"
			);
			$this->assertSame(
				AbsenceDecisionPolicy::DENY_NOT_A_WISH,
				AbsenceDecisionPolicy::denyCode($status, AbsenceDecisionPolicy::ACTION_PLANNED_DELETE),
				"$status must deny planned_delete with not_a_wish"
			);
		}
	}

	/** Fail-closed: any status outside the enum denies with unknown_status. */
	public function testUnknownStatusFailsClosed(): void
	{
		foreach (AbsenceDecisionPolicy::ACTIONS as $action) {
			$this->assertFalse(AbsenceDecisionPolicy::allows('corrupt_state', $action));
			$this->assertSame(
				AbsenceDecisionPolicy::DENY_UNKNOWN_STATUS,
				AbsenceDecisionPolicy::denyCode('corrupt_state', $action)
			);
		}
		$this->assertTrue(AbsenceDecisionPolicy::blocksCalendar('corrupt_state'));
	}

	/** AC-15/16: decidable sets feed manager + substitute queries. */
	public function testDecidableStatuses(): void
	{
		$this->assertSame(
			[Absence::STATUS_PENDING, Absence::STATUS_SUBSTITUTE_PENDING, Absence::STATUS_SUBSTITUTE_DECLINED],
			AbsenceDecisionPolicy::decidableStatuses(AbsenceDecisionPolicy::ACTION_MANAGER_APPROVE)
		);
		$this->assertSame(
			[Absence::STATUS_SUBSTITUTE_PENDING],
			AbsenceDecisionPolicy::decidableStatuses(AbsenceDecisionPolicy::ACTION_SUBSTITUTE_APPROVE)
		);
		$this->assertSame(
			[Absence::STATUS_APPROVED],
			AbsenceDecisionPolicy::decidableStatuses(AbsenceDecisionPolicy::ACTION_APPROVE_CANCEL_REQUEST)
		);
		$this->expectException(\LogicException::class);
		AbsenceDecisionPolicy::decidableStatuses('not_an_action');
	}

	/** OB-01/AC-16c: occupancy is policy-derived; substitute_declined blocks. */
	public function testBlockingStatuses(): void
	{
		$this->assertSame(
			[
				Absence::STATUS_PENDING,
				Absence::STATUS_SUBSTITUTE_PENDING,
				Absence::STATUS_SUBSTITUTE_DECLINED,
				Absence::STATUS_APPROVED,
			],
			AbsenceDecisionPolicy::blockingStatuses()
		);
		$this->assertTrue(AbsenceDecisionPolicy::blocksCalendar(Absence::STATUS_SUBSTITUTE_DECLINED));
		$this->assertFalse(AbsenceDecisionPolicy::blocksCalendar(Absence::STATUS_REJECTED));
		$this->assertFalse(AbsenceDecisionPolicy::blocksCalendar(Absence::STATUS_CANCELLED));
	}
}
