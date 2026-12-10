<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Public;

use OCA\ArbeitszeitCheck\Db\AbsenceMapper;
use OCA\ArbeitszeitCheck\Db\TimeEntryMapper;
use OCA\ArbeitszeitCheck\Service\ExternalStampService;
use OCA\ArbeitszeitCheck\Service\TeamResolverService;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Suite conveyor — `check.attention` read facade.
 *
 * Answers "what needs this actor's decision" for sibling aggregation
 * (CustomerCheck Today) and the app's own surfaces. Read-only: returns
 * kinds, counts and deep links — never row content — and only items the
 * actor can actually act on (own stamp suggestions, own pending
 * corrections, team approvals for managers).
 *
 * Consumers probe `class_exists` + `FACADE_VERSION >= 1`, resolve via
 * `OCP\Server::get`, and must fail closed on absence. Every internal
 * failure degrades to "item omitted" + a log line — attention must never
 * break a host page.
 */
class AzcAttentionReadFacade
{
	public const FACADE_VERSION = 1;
	public const APP_ID = 'arbeitszeitcheck';

	public function __construct(
		private readonly ExternalStampService $externalStamps,
		private readonly TimeEntryMapper $timeEntryMapper,
		private readonly AbsenceMapper $absenceMapper,
		private readonly TeamResolverService $teamResolver,
		private readonly IUserManager $userManager,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @return list<array{kind:string,count:int,labelKey:string,severity:string,deepLink:string,viewCount:int}>
	 */
	public function itemsForActor(string $actorUid): array
	{
		if ($actorUid === '' || $this->userManager->get($actorUid) === null) {
			return [];
		}
		$items = [];

		$stamps = $this->countSafely('ext-stamps', fn (): int => $this->externalStamps->countPending($actorUid));
		if ($stamps > 0) {
			$items[] = $this->item(
				'draft_confirm',
				$stamps,
				'attention.stamp_suggestions',
				'arbeitszeitcheck.page.dashboard#azc-ext-stamps',
			);
		}

		$corrections = $this->countSafely(
			'own-corrections',
			fn (): int => $this->timeEntryMapper->countPendingApprovalForUsers([$actorUid]),
		);
		if ($corrections > 0) {
			$items[] = $this->item(
				'review_required',
				$corrections,
				'attention.own_corrections',
				'arbeitszeitcheck.page.timeEntries',
			);
		}

		$members = [];
		try {
			$members = $this->teamResolver->getTeamMemberIds($actorUid);
		} catch (\Throwable $e) {
			$this->logger->warning('check.attention: counter failed', [
				'queue' => 'team-scope',
				'error' => $e->getMessage(),
			]);
		}
		if ($members !== []) {
			$pending = $this->countSafely(
				'team-approvals',
				fn (): int => $this->absenceMapper->countPendingForUsers($members)
					+ $this->timeEntryMapper->countPendingApprovalForUsers($members),
			);
			if ($pending > 0) {
				$items[] = $this->item(
					'review_required',
					$pending,
					'attention.team_approvals',
					'arbeitszeitcheck.manager.dashboard',
				);
			}
		}

		return $items;
	}

	/**
	 * @return array{kind:string,count:int,labelKey:string,severity:string,deepLink:string,viewCount:int}
	 */
	private function item(string $kind, int $count, string $labelKey, string $deepLink): array
	{
		return [
			'kind' => $kind,
			'count' => $count,
			'labelKey' => $labelKey,
			'severity' => $kind === 'push_failed' || $kind === 'link_broken' ? 'warn' : 'info',
			'deepLink' => $deepLink,
			'viewCount' => 0,
		];
	}

	/**
	 * One counter failure must never remove the other items — log and
	 * report zero for that queue (fail closed, never lie about "done").
	 */
	private function countSafely(string $queue, callable $fn): int
	{
		try {
			return max(0, (int)$fn());
		} catch (\Throwable $e) {
			$this->logger->warning('check.attention: counter failed', [
				'queue' => $queue,
				'error' => $e->getMessage(),
			]);
			return 0;
		}
	}
}
