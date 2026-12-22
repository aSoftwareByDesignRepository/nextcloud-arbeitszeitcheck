<?php

declare(strict_types=1);

/**
 * Team absence planning (absence-planning-pack FM-04) — dual-scope read
 * model behind GET /api/team-planning/absences.
 *
 * Scopes:
 *  - manager: caller manages ≥1 team or is app admin → full pipeline rows
 *    for managed members incl. descendants, detail-linkable (id included).
 *  - peer:    regular employee with peer visibility on → masked rows for
 *    members of the caller's peer group(s); no id/userId/reason/days, so
 *    nothing is linkable or enumerable.
 *
 * Health masking: Support/AbsencePrivacyLabel — the same rule the iCal
 * team feed uses; 'busy' mode degrades every type to a generic label.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Service;

use OCA\ArbeitszeitCheck\Constants;
use OCA\ArbeitszeitCheck\Db\Absence;
use OCA\ArbeitszeitCheck\Db\AbsenceMapper;
use OCA\ArbeitszeitCheck\Db\TeamMemberMapper;
use OCA\ArbeitszeitCheck\Db\TeamMapper;
use OCA\ArbeitszeitCheck\Exception\BusinessRuleException;
use OCA\ArbeitszeitCheck\Support\AbsencePrivacyLabel;
use OCA\ArbeitszeitCheck\Support\AbsenceTypeCatalog;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUserManager;

class TeamPlanningService
{
	/** Stable page size for ?page= pagination (spec §FM-04 failure modes). */
	public const PAGE_SIZE = 200;

	public const SCOPE_MANAGER = 'manager';
	public const SCOPE_PEER = 'peer';
	public const SCOPE_NONE = 'none';

	/** Range bounds per spec: span ≤92d, from ≥ today−400d, to ≤ today+730d. */
	public const MAX_SPAN_DAYS = 92;
	public const MAX_PAST_DAYS = 400;
	public const MAX_FUTURE_DAYS = 730;

	/** Peer-scope statuses: no substitute_declined (internal workflow noise). */
	private const PEER_STATUSES = [
		Absence::STATUS_APPROVED,
		Absence::STATUS_PENDING,
		Absence::STATUS_SUBSTITUTE_PENDING,
	];
	/** Manager scope additionally sees substitute_declined + planned. */
	private const MANAGER_STATUSES = [
		Absence::STATUS_APPROVED,
		Absence::STATUS_PENDING,
		Absence::STATUS_SUBSTITUTE_PENDING,
		Absence::STATUS_SUBSTITUTE_DECLINED,
	];

	public function __construct(
		private AbsenceMapper $absenceMapper,
		private PermissionService $permissionService,
		private TeamResolverService $teamResolver,
		private OversightScopeService $oversightScope,
		private TeamMemberMapper $teamMemberMapper,
		private TeamMapper $teamMapper,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private IConfig $config,
		private IL10N $l10n,
	) {
	}

	public function planningEnabled(): bool
	{
		return $this->config->getAppValue('arbeitszeitcheck', Constants::CONFIG_TEAM_ABSENCE_PLANNING_ENABLED, '0') === '1';
	}

	private function peerVisibility(): string
	{
		$v = $this->config->getAppValue('arbeitszeitcheck', Constants::CONFIG_TEAM_ABSENCE_PEER_VISIBILITY, 'off');
		return in_array($v, ['off', 'busy', 'typed'], true) ? $v : 'off';
	}

	private function plannedEnabled(): bool
	{
		return $this->config->getAppValue('arbeitszeitcheck', Constants::CONFIG_PLANNED_ABSENCES_ENABLED, '0') === '1';
	}

	/**
	 * Validate + normalize the requested range.
	 *
	 * @return array{0: \DateTime, 1: \DateTime}
	 */
	public function normalizeRange(?string $fromRaw, ?string $toRaw): array
	{
		[$from, $to] = $this->normalizeSpan($fromRaw, $toRaw);
		$today = new \DateTime('today');
		if ($from < (clone $today)->modify('-' . self::MAX_PAST_DAYS . ' days')
			|| $to > (clone $today)->modify('+' . self::MAX_FUTURE_DAYS . ' days')
		) {
			throw new BusinessRuleException($this->l10n->t('Invalid date range.'), 'invalid_range');
		}
		return [$from, $to];
	}

	/**
	 * Strict date format + real-calendar dates + span cap, WITHOUT the
	 * past/future epoch window — used by the legacy absence-calendar
	 * delegate, which may legitimately serve historical months. checkdate
	 * rejects e.g. '2026-02-31' instead of silently normalizing it into a
	 * different month (Momos 2026-12-17).
	 *
	 * @return array{0: \DateTime, 1: \DateTime}
	 */
	public function normalizeSpan(?string $fromRaw, ?string $toRaw): array
	{
		$fromRaw = trim((string)$fromRaw);
		$toRaw = trim((string)$toRaw);
		if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $fromRaw, $fm)
			|| !checkdate((int)$fm[2], (int)$fm[3], (int)$fm[1])
			|| !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $toRaw, $tm)
			|| !checkdate((int)$tm[2], (int)$tm[3], (int)$tm[1])
		) {
			throw new BusinessRuleException($this->l10n->t('Invalid date range.'), 'invalid_range');
		}
		$from = new \DateTime($fromRaw);
		$to = new \DateTime($toRaw);
		$from->setTime(0, 0, 0);
		$to->setTime(0, 0, 0);
		if ($from > $to || (int)$from->diff($to)->days > self::MAX_SPAN_DAYS) {
			throw new BusinessRuleException($this->l10n->t('Invalid date range.'), 'invalid_range');
		}
		$to->setTime(23, 59, 59);
		return [$from, $to];
	}

	/**
	 * Span bound shared by every caller of managerRowsFor — kept on the
	 * parsed-\DateTime boundary so a controller-side slip can never reopen
	 * the unbounded-range hole.
	 */
	private function assertSpanBound(\DateTime $from, \DateTime $to): void
	{
		if ($from > $to || (int)$from->diff($to)->days > self::MAX_SPAN_DAYS) {
			throw new BusinessRuleException($this->l10n->t('Invalid date range.'), 'invalid_range');
		}
	}

	/**
	 * Whether the caller gets the manager (unmasked) payload.
	 */
	public function hasManagerScope(string $actorUserId): bool
	{
		return $this->permissionService->isAdmin($actorUserId)
			|| $this->oversightScope->managedUserIds($actorUserId) !== [];
	}

	/**
	 * The nav-gate predicate: does this caller get ANY planning surface?
	 * Manager scope, or peer visibility on + ≥1 resolvable peer group.
	 */
	public function callerHasPlanningAccess(string $actorUserId): bool
	{
		if ($this->hasManagerScope($actorUserId)) {
			return true;
		}
		if ($this->peerVisibility() === 'off') {
			return false;
		}
		return $this->resolvePeerMemberIds($actorUserId) !== [];
	}

	/**
	 * Member uids of the caller's peer group(s).
	 * App teams on  → teams the caller is a MEMBER of (manager-only teams
	 *                 don't count — spec: membership, not management).
	 * App teams off → admin-configured NC groups ∩ caller's own groups.
	 * The caller is included — seeing your own vacations next to your
	 * colleagues' is the point of peer coordination.
	 *
	 * @return list<string>
	 */
	private function resolvePeerMemberIds(string $actorUserId): array
	{
		if ($this->teamResolver->useAppTeams()) {
			$teamIds = [];
			try {
				foreach ($this->teamMemberMapper->findByUserId($actorUserId) as $membership) {
					$teamIds[(int)$membership->getTeamId()] = true;
				}
			} catch (\Throwable) {
				$teamIds = [];
			}
			if ($teamIds === []) {
				return [];
			}
			try {
				return $this->teamMemberMapper->getMemberUserIdsByTeamIds(array_keys($teamIds));
			} catch (\Throwable) {
				return [];
			}
		}

		$allowed = json_decode($this->config->getAppValue('arbeitszeitcheck', Constants::CONFIG_TEAM_ABSENCE_PEER_GROUPS, '[]'), true);
		if (!is_array($allowed) || $allowed === []) {
			return [];
		}
		$caller = $this->userManager->get($actorUserId);
		if ($caller === null) {
			return [];
		}
		$callerGroupIds = array_map(static fn ($g): string => $g->getGID(), $this->groupManager->getUserGroups($caller));
		$peerGroupIds = array_values(array_intersect(array_map('strval', $allowed), $callerGroupIds));
		if ($peerGroupIds === []) {
			return [];
		}
		$memberIds = [$actorUserId => true];
		foreach ($peerGroupIds as $gid) {
			$group = $this->groupManager->get($gid);
			if ($group === null) {
				continue;
			}
			foreach ($group->getUsers() as $user) {
				$memberIds[$user->getUID()] = true;
			}
		}
		return array_keys($memberIds);
	}

	/**
	 * Status→CSS class for the grid chip: pending-family collapses to
	 * 'pending' (one "beantragt" shape), everything else maps through.
	 */
	private function statusClass(Absence $absence): string
	{
		return in_array($absence->getStatus(), [
			Absence::STATUS_PENDING,
			Absence::STATUS_SUBSTITUTE_PENDING,
			Absence::STATUS_SUBSTITUTE_DECLINED,
		], true) ? 'pending' : (string)$absence->getStatus();
	}

	/**
	 * Manager payload — whitelisted fields only: no reason, approverComment,
	 * cancelReason, summary (the grid links to the detail view instead).
	 */
	private function managerRow(Absence $a, string $displayName): array
	{
		return [
			'id' => $a->getId(),
			'userId' => $a->getUserId(),
			'displayName' => $displayName,
			'type' => $a->getType(),
			'typeLabel' => AbsenceTypeCatalog::resolvedLabel((string)$a->getType()),
			'startDate' => $a->getStartDate()?->format('Y-m-d'),
			'endDate' => $a->getEndDate()?->format('Y-m-d'),
			'days' => $a->getDays() !== null ? (float)$a->getDays() : null,
			'status' => $a->getStatus(),
			'statusClass' => $this->statusClass($a),
		];
	}

	/**
	 * Peer payload — deliberately unlinkable: no id, no userId, no reason,
	 * no days. typeLabel per visibility mode ('busy' generic / 'typed' via
	 * AbsencePrivacyLabel health masking).
	 */
	private function peerRow(Absence $a, string $displayName, string $visibility): array
	{
		return [
			'displayName' => $displayName,
			'startDate' => $a->getStartDate()?->format('Y-m-d'),
			'endDate' => $a->getEndDate()?->format('Y-m-d'),
			'statusClass' => $this->statusClass($a),
			'typeLabel' => $visibility === 'typed'
				? AbsencePrivacyLabel::label($this->l10n, $a)
				: $this->l10n->t('Absence'),
		];
	}

	/**
	 * Resolve scope, fetch rows, paginate (stable order userId,startDate,id).
	 *
	 * @return array{scope: string, peerVisibility: string, absences: list<array>, page: int, hasMore: bool}
	 */
	public function query(string $actorUserId, \DateTime $from, \DateTime $to, int $page = 1): array
	{
		$managerScope = $this->hasManagerScope($actorUserId);
		$visibility = $this->peerVisibility();
		$userIds = [];
		$scope = self::SCOPE_NONE;

		if ($managerScope) {
			$userIds = $this->oversightScope->managedUserIds($actorUserId);
			$scope = self::SCOPE_MANAGER;
		} else {
			if ($visibility === 'off') {
				throw new BusinessRuleException(
					$this->l10n->t('Team absence visibility for colleagues is not enabled.'),
					'peer_visibility_disabled'
				);
			}
			$userIds = $this->resolvePeerMemberIds($actorUserId);
			$scope = $userIds !== [] ? self::SCOPE_PEER : self::SCOPE_NONE;
			if ($userIds === []) {
				// Observability contract (§7): empty peer resolution is a
				// first-class event, never an error and never an oracle.
				\OCP\Log\logger('arbeitszeitcheck')->info('peer_scope_empty', [
					'app' => 'arbeitszeitcheck',
					'event' => 'peer_scope_empty',
				]);
			}
		}

		if ($userIds === []) {
			return [
				'scope' => $scope === self::SCOPE_MANAGER ? self::SCOPE_MANAGER : self::SCOPE_NONE,
				'peerVisibility' => $visibility,
				'absences' => [],
				'page' => 1,
				'hasMore' => false,
			];
		}

		$statuses = $scope === self::SCOPE_MANAGER ? self::MANAGER_STATUSES : self::PEER_STATUSES;
		if ($this->plannedEnabled()) {
			$statuses[] = Absence::STATUS_PLANNED;
		}
		$rows = $this->absenceMapper->findByUsersAndDateRange($userIds, $from, $to, $statuses);

		// Stable order userId,startDate,id for deterministic pages.
		usort($rows, static function (Absence $a, Absence $b): int {
			$cmp = strcmp((string)$a->getUserId(), (string)$b->getUserId());
			if ($cmp !== 0) {
				return $cmp;
			}
			$cmp = strcmp(
				$a->getStartDate() ? $a->getStartDate()->format('Y-m-d') : '',
				$b->getStartDate() ? $b->getStartDate()->format('Y-m-d') : ''
			);
			if ($cmp !== 0) {
				return $cmp;
			}
			return ($a->getId() ?? 0) <=> ($b->getId() ?? 0);
		});

		$page = max(1, $page);
		$slice = array_slice($rows, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);

		// Display names resolved once per uid (no N+1).
		$nameCache = [];
		$displayName = function (string $uid) use (&$nameCache): string {
			if (!array_key_exists($uid, $nameCache)) {
				$nameCache[$uid] = $this->userManager->getDisplayName($uid) ?: $uid;
			}
			return $nameCache[$uid];
		};

		$out = [];
		foreach ($slice as $absence) {
			$out[] = $scope === self::SCOPE_MANAGER
				? $this->managerRow($absence, $displayName($absence->getUserId()))
				: $this->peerRow($absence, $displayName($absence->getUserId()), $visibility);
		}

		return [
			'scope' => $scope,
			'peerVisibility' => $visibility,
			'absences' => $out,
			'page' => $page,
			'hasMore' => count($rows) > $page * self::PAGE_SIZE,
		];
	}

	/**
	 * Legacy delegate for the pre-FM-04 `manager#absence-calendar` route —
	 * the same whitelisted manager rows, so the old URL can be kept one
	 * release as a thin alias with the `summary`/`reason` leak removed
	 * (spec T-02: documented behavior change).
	 *
	 * @return list<array>
	 */
	public function managerRowsFor(string $managerUserId, \DateTime $from, \DateTime $to): array
	{
		$this->assertSpanBound($from, $to);
		$userIds = $this->oversightScope->managedUserIds($managerUserId);
		if ($userIds === []) {
			return [];
		}
		$statuses = self::MANAGER_STATUSES;
		if ($this->plannedEnabled()) {
			$statuses[] = Absence::STATUS_PLANNED;
		}
		$rows = $this->absenceMapper->findByUsersAndDateRange($userIds, $from, $to, $statuses);
		usort($rows, static function (Absence $a, Absence $b): int {
			$cmp = strcmp((string)$a->getUserId(), (string)$b->getUserId());
			if ($cmp !== 0) {
				return $cmp;
			}
			$cmp = strcmp(
				$a->getStartDate() ? $a->getStartDate()->format('Y-m-d') : '',
				$b->getStartDate() ? $b->getStartDate()->format('Y-m-d') : ''
			);
			if ($cmp !== 0) {
				return $cmp;
			}
			return ($a->getId() ?? 0) <=> ($b->getId() ?? 0);
		});
		$nameCache = [];
		$out = [];
		foreach ($rows as $absence) {
			$uid = (string)$absence->getUserId();
			if (!array_key_exists($uid, $nameCache)) {
				$nameCache[$uid] = $this->userManager->getDisplayName($uid) ?: $uid;
			}
			$out[] = $this->managerRow($absence, $nameCache[$uid]);
		}
		return $out;
	}
}
