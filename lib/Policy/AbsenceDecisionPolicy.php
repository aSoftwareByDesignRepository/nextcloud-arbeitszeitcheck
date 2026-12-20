<?php

declare(strict_types=1);

/**
 * Declarative status → outcome table for every absence decision action.
 *
 * One table answers "which statuses are decidable for action X, what does a
 * legal transition produce, and which deny code does a violation emit" —
 * replacing the literal status sets that drifted apart across controllers,
 * the service, and the mapper (three shipped incidents). Explicit non-goals:
 * actor/role resolution, scope checks, uniform-404, and request-level
 * sub-state (assertOpenCancelRequest, CAS, isCompletedAbsence) — those stay
 * at the call sites, checked AFTER the policy's status leg.
 *
 * Fail-closed: any status outside {@see Absence::STATUSES} denies with
 * `unknown_status` and is treated as calendar-blocking — an unreadable row
 * must never silently allow a decision or free its calendar span.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Policy;

use OCA\ArbeitszeitCheck\Db\Absence;

final class AbsenceDecisionPolicy
{
	// ── Actions ──────────────────────────────────────────────────────────
	public const ACTION_MANAGER_APPROVE = 'manager_approve';
	public const ACTION_MANAGER_REJECT = 'manager_reject';
	public const ACTION_OWNER_CANCEL = 'owner_cancel';
	public const ACTION_OWNER_CANCEL_BOOKED = 'owner_cancel_booked';
	public const ACTION_OWNER_EDIT = 'owner_edit';
	public const ACTION_SUBSTITUTE_APPROVE = 'substitute_approve';
	public const ACTION_SUBSTITUTE_DECLINE = 'substitute_decline';
	public const ACTION_APPROVE_CANCEL_REQUEST = 'approve_cancel_request';
	public const ACTION_DECLINE_CANCEL_REQUEST = 'decline_cancel_request';
	public const ACTION_APPROVE_CORRECTION_REQUEST = 'approve_correction_request';
	public const ACTION_DECLINE_CORRECTION_REQUEST = 'decline_correction_request';
	/** Owner converts a wish into a real request (planned → pending/substitute_pending). */
	public const ACTION_PLANNED_SUBMIT = 'planned_submit';
	/** Owner hard-deletes a wish — wishes are ephemera, no pipeline state. */
	public const ACTION_PLANNED_DELETE = 'planned_delete';

	/**
	 * The 11 request-lifecycle decision actions. {@see blocksCalendar()}
	 * deliberately iterates ONLY this list: a `planned` row denies all of
	 * them, which is what keeps wishes non-blocking — adding the wish
	 * actions here would silently make wishes occupy the calendar.
	 *
	 * @var list<string>
	 */
	public const ACTIONS = [
		self::ACTION_MANAGER_APPROVE,
		self::ACTION_MANAGER_REJECT,
		self::ACTION_OWNER_CANCEL,
		self::ACTION_OWNER_CANCEL_BOOKED,
		self::ACTION_OWNER_EDIT,
		self::ACTION_SUBSTITUTE_APPROVE,
		self::ACTION_SUBSTITUTE_DECLINE,
		self::ACTION_APPROVE_CANCEL_REQUEST,
		self::ACTION_DECLINE_CANCEL_REQUEST,
		self::ACTION_APPROVE_CORRECTION_REQUEST,
		self::ACTION_DECLINE_CORRECTION_REQUEST,
	];

	/**
	 * Wish-tier owner actions — table cells exist for every status × wish
	 * action (totality), but they are NOT decision actions: no queue feeds
	 * from them and they must not influence calendar occupancy.
	 *
	 * @var list<string>
	 */
	public const WISH_ACTIONS = [
		self::ACTION_PLANNED_SUBMIT,
		self::ACTION_PLANNED_DELETE,
	];

	/** @var list<string> */
	public const ALL_ACTIONS = [
		...self::ACTIONS,
		...self::WISH_ACTIONS,
	];

	// ── Deny codes (the user-facing contract — additive only, never renamed) ──
	public const DENY_ALREADY_DECIDED = 'already_decided';
	public const DENY_NOT_CANCELLABLE = 'not_cancellable';
	public const DENY_NOT_AWAITING_SUBSTITUTE = 'not_awaiting_substitute';
	public const DENY_NOT_APPROVED = 'not_approved';
	public const DENY_UNKNOWN_STATUS = 'unknown_status';
	/** A wish can never be decided through request-pipeline actions. */
	public const DENY_NOT_REQUESTABLE = 'not_requestable';
	/** Wish actions are legal only on `planned` rows. */
	public const DENY_NOT_A_WISH = 'not_a_wish';

	// ── Audit extras ─────────────────────────────────────────────────────
	/**
	 * Emitted in addition to the primary audit entry when a manager decides a
	 * `substitute_pending` row directly — the substitute stage was skipped,
	 * not completed (1.13.5 semantics, pinned).
	 */
	public const AUDIT_SUBSTITUTE_STAGE_SKIPPED = 'absence_substitute_stage_skipped';

	/**
	 * The 66-cell decision table (6 statuses × 11 actions).
	 *
	 * Cell shape:
	 *   allow: ['allow' => true, 'target' => <status>, 'audit' => <action>, 'substitute_stage_bypass' => bool]
	 *   deny:  ['allow' => false, 'deny' => <deny code>]
	 *
	 * `target` for owner_edit is the unchanged status (edit is not a
	 * transition); for request actions it stays `approved` — the request
	 * decision happens on an approved row and the downstream write owns the
	 * real transition (cancel/correction).
	 *
	 * `owner_cancel_booked` (the soft-cancel endpoint, keep-the-record
	 * cancel) additionally requires `startDate > today` at the call site —
	 * a date guard, not a status leg, so it stays out of this table.
	 *
	 * @var array<string, array<string, array<string, bool|string>>>
	 */
	private const TABLE = [
		Absence::STATUS_PENDING => [
			self::ACTION_MANAGER_APPROVE => ['allow' => true, 'target' => Absence::STATUS_APPROVED, 'audit' => 'absence_approved'],
			self::ACTION_MANAGER_REJECT => ['allow' => true, 'target' => Absence::STATUS_REJECTED, 'audit' => 'absence_rejected'],
			self::ACTION_OWNER_CANCEL => ['allow' => true, 'target' => Absence::STATUS_CANCELLED, 'audit' => 'absence_deleted'],
			self::ACTION_OWNER_CANCEL_BOOKED => ['allow' => true, 'target' => Absence::STATUS_CANCELLED, 'audit' => 'absence_cancelled'],
			self::ACTION_OWNER_EDIT => ['allow' => true, 'target' => Absence::STATUS_PENDING, 'audit' => 'absence_updated'],
			self::ACTION_SUBSTITUTE_APPROVE => ['allow' => false, 'deny' => self::DENY_NOT_AWAITING_SUBSTITUTE],
			self::ACTION_SUBSTITUTE_DECLINE => ['allow' => false, 'deny' => self::DENY_NOT_AWAITING_SUBSTITUTE],
			self::ACTION_APPROVE_CANCEL_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_DECLINE_CANCEL_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_APPROVE_CORRECTION_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_DECLINE_CORRECTION_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_PLANNED_SUBMIT => ['allow' => false, 'deny' => self::DENY_NOT_A_WISH],
			self::ACTION_PLANNED_DELETE => ['allow' => false, 'deny' => self::DENY_NOT_A_WISH],
		],
		Absence::STATUS_SUBSTITUTE_PENDING => [
			self::ACTION_MANAGER_APPROVE => ['allow' => true, 'target' => Absence::STATUS_APPROVED, 'audit' => 'absence_approved', 'substitute_stage_bypass' => true],
			self::ACTION_MANAGER_REJECT => ['allow' => true, 'target' => Absence::STATUS_REJECTED, 'audit' => 'absence_rejected', 'substitute_stage_bypass' => true],
			self::ACTION_OWNER_CANCEL => ['allow' => true, 'target' => Absence::STATUS_CANCELLED, 'audit' => 'absence_deleted'],
			self::ACTION_OWNER_CANCEL_BOOKED => ['allow' => true, 'target' => Absence::STATUS_CANCELLED, 'audit' => 'absence_cancelled'],
			self::ACTION_OWNER_EDIT => ['allow' => true, 'target' => Absence::STATUS_SUBSTITUTE_PENDING, 'audit' => 'absence_updated'],
			self::ACTION_SUBSTITUTE_APPROVE => ['allow' => true, 'target' => Absence::STATUS_PENDING, 'audit' => 'absence_substitute_approved'],
			self::ACTION_SUBSTITUTE_DECLINE => ['allow' => true, 'target' => Absence::STATUS_SUBSTITUTE_DECLINED, 'audit' => 'absence_substitute_declined'],
			self::ACTION_APPROVE_CANCEL_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_DECLINE_CANCEL_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_APPROVE_CORRECTION_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_DECLINE_CORRECTION_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_PLANNED_SUBMIT => ['allow' => false, 'deny' => self::DENY_NOT_A_WISH],
			self::ACTION_PLANNED_DELETE => ['allow' => false, 'deny' => self::DENY_NOT_A_WISH],
		],
		Absence::STATUS_SUBSTITUTE_DECLINED => [
			self::ACTION_MANAGER_APPROVE => ['allow' => true, 'target' => Absence::STATUS_APPROVED, 'audit' => 'absence_approved'],
			self::ACTION_MANAGER_REJECT => ['allow' => true, 'target' => Absence::STATUS_REJECTED, 'audit' => 'absence_rejected'],
			self::ACTION_OWNER_CANCEL => ['allow' => true, 'target' => Absence::STATUS_CANCELLED, 'audit' => 'absence_deleted'],
			self::ACTION_OWNER_CANCEL_BOOKED => ['allow' => false, 'deny' => self::DENY_NOT_CANCELLABLE],
			self::ACTION_OWNER_EDIT => ['allow' => true, 'target' => Absence::STATUS_SUBSTITUTE_DECLINED, 'audit' => 'absence_updated'],
			self::ACTION_SUBSTITUTE_APPROVE => ['allow' => false, 'deny' => self::DENY_NOT_AWAITING_SUBSTITUTE],
			self::ACTION_SUBSTITUTE_DECLINE => ['allow' => false, 'deny' => self::DENY_NOT_AWAITING_SUBSTITUTE],
			self::ACTION_APPROVE_CANCEL_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_DECLINE_CANCEL_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_APPROVE_CORRECTION_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_DECLINE_CORRECTION_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_PLANNED_SUBMIT => ['allow' => false, 'deny' => self::DENY_NOT_A_WISH],
			self::ACTION_PLANNED_DELETE => ['allow' => false, 'deny' => self::DENY_NOT_A_WISH],
		],
		Absence::STATUS_APPROVED => [
			self::ACTION_MANAGER_APPROVE => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_MANAGER_REJECT => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_OWNER_CANCEL => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_OWNER_CANCEL_BOOKED => ['allow' => true, 'target' => Absence::STATUS_CANCELLED, 'audit' => 'absence_cancelled'],
			self::ACTION_OWNER_EDIT => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_SUBSTITUTE_APPROVE => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_SUBSTITUTE_DECLINE => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_APPROVE_CANCEL_REQUEST => ['allow' => true, 'target' => Absence::STATUS_APPROVED, 'audit' => 'absence_manager_cancelled'],
			self::ACTION_DECLINE_CANCEL_REQUEST => ['allow' => true, 'target' => Absence::STATUS_APPROVED, 'audit' => 'absence_cancel_request_declined'],
			self::ACTION_APPROVE_CORRECTION_REQUEST => ['allow' => true, 'target' => Absence::STATUS_APPROVED, 'audit' => 'absence_correction_approved'],
			self::ACTION_DECLINE_CORRECTION_REQUEST => ['allow' => true, 'target' => Absence::STATUS_APPROVED, 'audit' => 'absence_correction_declined'],
			self::ACTION_PLANNED_SUBMIT => ['allow' => false, 'deny' => self::DENY_NOT_A_WISH],
			self::ACTION_PLANNED_DELETE => ['allow' => false, 'deny' => self::DENY_NOT_A_WISH],
		],
		Absence::STATUS_REJECTED => [
			self::ACTION_MANAGER_APPROVE => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_MANAGER_REJECT => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_OWNER_CANCEL => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_OWNER_CANCEL_BOOKED => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_OWNER_EDIT => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_SUBSTITUTE_APPROVE => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_SUBSTITUTE_DECLINE => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_APPROVE_CANCEL_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_DECLINE_CANCEL_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_APPROVE_CORRECTION_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_DECLINE_CORRECTION_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_PLANNED_SUBMIT => ['allow' => false, 'deny' => self::DENY_NOT_A_WISH],
			self::ACTION_PLANNED_DELETE => ['allow' => false, 'deny' => self::DENY_NOT_A_WISH],
		],
		Absence::STATUS_CANCELLED => [
			self::ACTION_MANAGER_APPROVE => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_MANAGER_REJECT => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_OWNER_CANCEL => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_OWNER_CANCEL_BOOKED => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_OWNER_EDIT => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_SUBSTITUTE_APPROVE => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_SUBSTITUTE_DECLINE => ['allow' => false, 'deny' => self::DENY_ALREADY_DECIDED],
			self::ACTION_APPROVE_CANCEL_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_DECLINE_CANCEL_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_APPROVE_CORRECTION_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_DECLINE_CORRECTION_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_APPROVED],
			self::ACTION_PLANNED_SUBMIT => ['allow' => false, 'deny' => self::DENY_NOT_A_WISH],
			self::ACTION_PLANNED_DELETE => ['allow' => false, 'deny' => self::DENY_NOT_A_WISH],
		],
		/* A wish is visible-but-not-actionable: every request-pipeline action
		 * denies `not_requestable` (managers can never decide a wish), while
		 * the owner-only wish actions are the only allowed transitions. All
		 * lifecycle denies means {@see blocksCalendar()} stays false for
		 * `planned` — wishes never occupy the calendar or trip overlap checks.
		 * `planned_submit` target is the no-substitute default; the call site
		 * upgrades to `substitute_pending` when a Vertretung is named. */
		Absence::STATUS_PLANNED => [
			self::ACTION_MANAGER_APPROVE => ['allow' => false, 'deny' => self::DENY_NOT_REQUESTABLE],
			self::ACTION_MANAGER_REJECT => ['allow' => false, 'deny' => self::DENY_NOT_REQUESTABLE],
			self::ACTION_OWNER_CANCEL => ['allow' => false, 'deny' => self::DENY_NOT_REQUESTABLE],
			self::ACTION_OWNER_CANCEL_BOOKED => ['allow' => false, 'deny' => self::DENY_NOT_REQUESTABLE],
			self::ACTION_OWNER_EDIT => ['allow' => false, 'deny' => self::DENY_NOT_REQUESTABLE],
			self::ACTION_SUBSTITUTE_APPROVE => ['allow' => false, 'deny' => self::DENY_NOT_REQUESTABLE],
			self::ACTION_SUBSTITUTE_DECLINE => ['allow' => false, 'deny' => self::DENY_NOT_REQUESTABLE],
			self::ACTION_APPROVE_CANCEL_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_REQUESTABLE],
			self::ACTION_DECLINE_CANCEL_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_REQUESTABLE],
			self::ACTION_APPROVE_CORRECTION_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_REQUESTABLE],
			self::ACTION_DECLINE_CORRECTION_REQUEST => ['allow' => false, 'deny' => self::DENY_NOT_REQUESTABLE],
			self::ACTION_PLANNED_SUBMIT => ['allow' => true, 'target' => Absence::STATUS_PENDING, 'audit' => 'planned_submitted'],
			self::ACTION_PLANNED_DELETE => ['allow' => true, 'audit' => 'planned_deleted'],
		],
	];

	/**
	 * The raw cell; unknown status AND unknown action both fail closed.
	 *
	 * @return array{allow: bool, target?: string, audit?: string, deny?: string, substitute_stage_bypass?: bool}
	 */
	private static function cell(string $status, string $action): array
	{
		return self::TABLE[$status][$action]
			?? ['allow' => false, 'deny' => self::DENY_UNKNOWN_STATUS];
	}

	public static function allows(string $status, string $action): bool
	{
		return self::cell($status, $action)['allow'];
	}

	/**
	 * The deny code a violation emits — '' on allow cells.
	 */
	public static function denyCode(string $status, string $action): string
	{
		$cell = self::cell($status, $action);
		return $cell['allow'] ? '' : (string)$cell['deny'];
	}

	/**
	 * Status after a legal transition — null on deny cells. For owner_edit
	 * this is the unchanged status (edit is not a transition); for request
	 * actions it is `approved` (the downstream write owns the real change).
	 */
	public static function targetStatus(string $status, string $action): ?string
	{
		$cell = self::cell($status, $action);
		return $cell['allow'] ? (string)$cell['target'] : null;
	}

	/**
	 * Primary audit action for a legal transition — '' on deny cells.
	 */
	public static function auditAction(string $status, string $action): string
	{
		$cell = self::cell($status, $action);
		return $cell['allow'] ? (string)$cell['audit'] : '';
	}

	/**
	 * True when a manager decision on `substitute_pending` bypasses the
	 * substitute stage — call sites log {@see AUDIT_SUBSTITUTE_STAGE_SKIPPED}
	 * in addition to the primary audit entry.
	 */
	public static function skipsSubstituteStage(string $status, string $action): bool
	{
		return (bool)(self::cell($status, $action)['substitute_stage_bypass'] ?? false);
	}

	/**
	 * The allow-column for an action — the statuses a decision can be taken
	 * on. Mapper feeds/counts derive their `in()` sets from this so badge,
	 * list, and policy can never drift apart.
	 *
	 * @return list<string>
	 */
	public static function decidableStatuses(string $action): array
	{
		if (!in_array($action, self::ALL_ACTIONS, true)) {
			throw new \LogicException("Unknown absence decision action '$action'");
		}
		$out = [];
		foreach (Absence::STATUSES as $status) {
			if (self::allows($status, $action)) {
				$out[] = $status;
			}
		}
		return $out;
	}

	/**
	 * Whether a status occupies the calendar — derived from the table: a
	 * status blocks when it is decided-open (any allow cell) — pending,
	 * substitute_pending, substitute_declined, approved — while rejected and
	 * cancelled clear their span. An unknown status fails closed: it is NOT
	 * trusted to clear the calendar.
	 */
	public static function blocksCalendar(string $status): bool
	{
		if (!in_array($status, Absence::STATUSES, true)) {
			return true;
		}
		foreach (self::ACTIONS as $action) {
			if (self::allows($status, $action)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return list<string>
	 */
	public static function blockingStatuses(): array
	{
		return array_values(array_filter(
			Absence::STATUSES,
			static fn (string $status): bool => self::blocksCalendar($status)
		));
	}
}
