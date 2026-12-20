<?php

declare(strict_types=1);

/**
 * Source gates for the absence lifecycle truth spec (AC-5, AC-6b, AC-9,
 * AC-16): the decision policy is the ONLY place status→outcome literals may
 * live, the catalog is the ONLY place per-type credit-gate literals may
 * live. Any new literal decision check outside the policy fails CI — that
 * is the whole point of the refactor.
 *
 * The allow-list is method-scoped and documents WHY each remaining literal
 * is legitimate (feature guard, domain filter, or CAS race). A new hit
 * must either rewire to the policy or extend the
 * allow-list with a reason — never silently.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\Policy;

use PHPUnit\Framework\TestCase;

class AbsenceLifecycleSourceGateTest extends TestCase
{
	private function appFile(string $rel): string
	{
		$src = file_get_contents(dirname(__DIR__, 3) . '/' . $rel);
		$this->assertNotFalse($src, "cannot read $rel");
		return $src;
	}

	/**
	 * @return array<string, string> method name => body
	 */
	private function methodBodies(string $src): array
	{
		$bodies = [];
		if (!preg_match_all(
			'/\n\t(?:public|private|protected)\s+function\s+(\w+)\s*\(/',
			$src,
			$matches,
			PREG_OFFSET_CAPTURE
		)) {
			return [];
		}
		$names = $matches[1];
		for ($i = 0; $i < count($names); $i++) {
			$name = $names[$i][0];
			$start = $names[$i][1];
			$end = $i + 1 < count($names) ? $names[$i + 1][1] : strlen($src);
			$bodies[$name] = substr($src, $start, $end - $start);
		}
		return $bodies;
	}

	/**
	 * Method-scoped allow-list: file => [method => reason]. Every entry is a
	 * deliberate exemption — the pattern being killed is a NEW literal
	 * appearing outside this list.
	 */
	private const ALLOW_LIST = [
		'lib/Service/AbsenceService.php' => [
			// Post-create pending checks (auto-approve + manager-assignment
			// feature logic, not a decision guard).
			'createAbsence' => 'post-create feature logic',
			// wasDeclined edit-context flag (edit form restore), not a gate.
			'updateAbsence' => 'wasDeclined context flag',
			// Approved-only feature ops — separate actions, not in the
			// decision table's 10-action enum.
			'shortenAbsence' => 'approved-only feature op (early return)',
			'managerShortenAbsence' => 'approved-only feature op (early return)',
			'managerCancelApprovedAbsence' => 'approved-only feature op (manager cancel, reason+CAS)',
			'managerCorrectCompletedAbsence' => 'approved+completed feature op (correction)',
			'convertVacationToSick' => 'approved-only conversion op',
			// "pending" list-filter semantics — domain filter, not a decision.
			'getAbsencesByUser' => 'list-filter domain semantics',
			// Auto-approval pipeline — feature op on pending rows.
			'autoApprovePendingIfNoAssignableManager' => 'auto-approve feature op',
			// Wish submit reuses the same post-create auto-approve rule as
			// createAbsence (pending + no assignable manager → auto-approve).
			'submitWish' => 'post-create feature logic (same as createAbsence)',
			// CAS race re-check under the write transaction (spec allow-list).
			'writeManagerCancellation' => 'CAS race re-check',
			// Request-open guards — request-meta checks (spec allow-list);
			// flags can only exist on approved rows.
			'requestAbsenceCancellation' => 'request-open guards (request-meta)',
			'requestAbsenceCorrection' => 'request-open guards (request-meta)',
			// UI action flags — presentation, not enforcement.
			'ownerAbsenceActionFlags' => 'UI action flags',
			'managerAbsenceActionFlags' => 'UI action flags',
		],
		'lib/Controller/AbsenceController.php' => [
			// Substitute coverage display filter + sort — domain filter, not a
			// decision guard (which rows the substitute sees on their list).
			'index' => 'coverage display domain filter',
			// Reject forged status=planned on the legacy create route —
			// input validation (spec: 400 invalid_status), not a row gate.
			'storeInternal' => 'request-validation literal (forged status reject)',
		],
	];

	private const DECISION_FILES = [
		'lib/Service/AbsenceService.php',
		'lib/Service/ManagerBulkDecisionService.php',
		'lib/Controller/AbsenceController.php',
		'lib/Controller/ManagerController.php',
		'lib/Controller/SubstituteController.php',
	];

	/**
	 * Decision-set literal detection — the spec's pinned grep
	 * (`in_array\(.*STATUS_|=== (Absence::)?STATUS_|!== (Absence::)?STATUS_`)
	 * widened to be multi-line safe and to also catch literals on the left
	 * side of a comparison. Pure writes (`setStatus(STATUS_*)`) and query
	 * arguments are NOT decision checks and do not trip the gate.
	 */
	private function decisionLiteralHits(string $body): array
	{
		// Collapse newlines/indent so multi-line in_array(...) is visible to
		// the single-line-style patterns.
		$norm = preg_replace('/\s+/', ' ', $body);
		$hits = [];
		foreach ([
			'/in_array\([^;]{0,300}?Absence::STATUS_(?!ES\b)/',
			'/(?:===|!==|==|!=)\s*\\\\?[A-Za-z_\\\\:]*Absence::STATUS_(?!ES\b)/',
			'/Absence::STATUS_(?!ES\b)[A-Z_]+\s*(?:===|!==|==|!=)/',
		] as $re) {
			if (preg_match_all($re, (string)$norm, $m)) {
				foreach ($m[0] as $hit) {
					$hits[] = trim($hit);
				}
			}
		}
		return array_values(array_unique($hits));
	}

	/** AC-9: zero status-literal decision checks outside the policy. */
	public function testNoStatusLiteralsOutsidePolicy(): void
	{
		foreach (self::DECISION_FILES as $file) {
			$src = $this->appFile($file);
			$bodies = $this->methodBodies($src);
			$allow = self::ALLOW_LIST[$file] ?? [];
			foreach ($bodies as $method => $body) {
				$hits = $this->decisionLiteralHits($body);
				if ($hits === []) {
					continue;
				}
				$this->assertArrayHasKey(
					$method,
					$allow,
					"$file::$method contains Absence status-literal decision checks ("
					. implode(' | ', $hits)
					. ") outside the decision policy — rewire it to AbsenceDecisionPolicy or document the exemption"
				);
			}
		}
	}

	/** AC-5: the credit gate path dispatches on the catalog — no per-type lists. */
	public function testCreditGateHasNoTypeLiterals(): void
	{
		$src = $this->appFile('lib/Service/PaidAbsencePlannedHoursCreditService.php');
		$this->assertStringNotContainsString('LEAVE_CREDIT_TYPES', $src);
		$this->assertStringNotContainsString('SICK_CREDIT_TYPES', $src);
		$this->assertStringContainsString('AbsenceTypeCatalog::gateRequirement', $src);
	}

	/** AC-6b: validate() consumes the canonical enum; no second inline array. */
	public function testEntityEnumIsCanonical(): void
	{
		$src = $this->appFile('lib/Db/Absence.php');
		$this->assertStringContainsString('public const STATUSES', $src);
		$bodies = $this->methodBodies($src);
		$this->assertArrayHasKey('validate', $bodies);
		$this->assertStringContainsString('self::STATUSES', $bodies['validate']);
		$this->assertStringNotContainsString('validStatuses', $bodies['validate']);
		// Enum-complete filter whitelists consume the same const — pinned to
		// REQUEST_STATUSES since FM-07: request surfaces must never see
		// `planned` wishes, so the looser STATUSES is banned here.
		foreach (['lib/Controller/ExportController.php', 'lib/Controller/ReportController.php', 'lib/Controller/ManagerController.php', 'lib/Controller/PageController.php'] as $ctl) {
			$this->assertStringContainsString('Absence::REQUEST_STATUSES', $this->appFile($ctl), "$ctl must pin Absence::REQUEST_STATUSES for its status filter");
			$this->assertStringNotContainsString('Absence::STATUSES', $this->appFile($ctl), "$ctl must not consume the loose Absence::STATUSES (includes 'planned')");
		}
	}

	/** AC-16/16c: mapper decision-set + blocking queries are policy-derived. */
	public function testMapperDecisionSetsArePolicyDerived(): void
	{
		$src = $this->appFile('lib/Db/AbsenceMapper.php');
		$bodies = $this->methodBodies($src);
		$policyReaders = [
			'findPendingForUsers' => 'decidableStatuses',
			'countPendingApprovalByUser' => 'decidableStatuses',
			'countPendingForUsers' => 'decidableStatuses',
			'findSubstitutePendingForUser' => 'decidableStatuses',
			'findOverlapping' => 'blockingStatuses',
		];
		foreach ($policyReaders as $method => $api) {
			$this->assertArrayHasKey($method, $bodies, "AbsenceMapper::$method missing");
			$this->assertStringContainsString(
				"AbsenceDecisionPolicy::$api",
				$bodies[$method],
				"AbsenceMapper::$method must derive its status set from AbsenceDecisionPolicy::$api()"
			);
			$this->assertSame(
				0,
				preg_match('/Absence::STATUS_(?!ES\b)[A-Z_]+/', $bodies[$method]),
				"AbsenceMapper::$method still carries a status literal"
			);
		}
	}

	/** AC-11/12: the admin partial renders a gate_disabled callout off BOTH flags. */
	public function testAdminGateDisabledCalloutIsWired(): void
	{
		$src = $this->appFile('templates/partials/admin-policy-overtime-bank.php');
		$this->assertStringContainsString('absence-credit-gate-warning', $src);
		$this->assertStringContainsString("settings['leaveSollEffectsEnabled']", $src);
		$this->assertStringContainsString("settings['paidAbsencePlannedHoursCreditEnabled']", $src);
		$this->assertStringContainsString('azc-callout--warning', $src);
	}

	/** AC-14: the form surfaces the past-dates substitute warning and toggles it. */
	public function testSubstitutePastDatesWarningIsWired(): void
	{
		$src = $this->appFile('templates/absences.php');
		$this->assertStringContainsString('absence-substitute-past-warning', $src);
		$this->assertStringContainsString('form-help--warning', $src);
		$this->assertStringContainsString('substitutePastWarningEl', $src);
	}

	/** AC-19: every substitute-facing summary strips `reason` at the boundary. */
	public function testSubstitutePayloadsStripReason(): void
	{
		$src = $this->appFile('lib/Controller/SubstituteController.php');
		$this->assertStringContainsString("unset(\$summary['reason'])", $src);
		// Exactly one raw getSummary() may remain — inside substituteFacingSummary().
		$this->assertSame(
			1,
			preg_match_all('/\$absence->getSummary\(\)/', $src),
			'substitute-facing payloads must go through substituteFacingSummary()'
		);
	}
}
