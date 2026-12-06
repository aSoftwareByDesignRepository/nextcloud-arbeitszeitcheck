<?php

declare(strict_types=1);

/**
 * Persistent outbound-mail abuse boundary.
 *
 * User-triggered workflows may create approval state, but they must not be
 * able to convert that state into unbounded SMTP fanout. This service is
 * deliberately independent of client IP and process memory:
 *
 *  - one exact notification edge is reserved in at_mail_events before send;
 *  - actor and actor+recipient budgets are SQL-incremented in at_mail_budget;
 *  - database/budget failure is fail-closed for email only, never for the
 *    underlying approval workflow or in-app notification.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DBException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

class OutboundMailRateLimitService
{
	public const MAX_PER_ACTOR_RECIPIENT_HOUR = 3;
	public const MAX_PER_ACTOR_HOUR = 20;
	public const MAX_PER_ACTOR_DAY = 50;
	public const MAX_PER_ENTITY_DAY = 20;

	private const EVENT_RETENTION_SECONDS = 7 * 24 * 3600;
	private const BUDGET_RETENTION_SECONDS = 3 * 24 * 3600;
	private const AGGREGATE_RECIPIENT = '-';

	public function __construct(
		private readonly IDBConnection $db,
		private readonly ITimeFactory $timeFactory,
		private readonly ?LoggerInterface $logger = null,
	) {
	}

	/**
	 * Reserve permission to send one email. Returns the release token, or null
	 * when the edge is a duplicate, over budget, or the durable guard is
	 * unavailable. The caller must invoke release() when SMTP send fails.
	 */
	public function reserve(
		string $kind,
		string $actorUserId,
		string $recipientKey,
		string $dedupeKey,
		string $entityType = '',
		?int $entityId = null,
	): ?string {
		$kind = trim($kind);
		$actorUserId = trim($actorUserId);
		$recipientKey = strtolower(trim($recipientKey));
		$dedupeKey = trim($dedupeKey);
		if ($kind === '' || $actorUserId === '' || $recipientKey === '' || $dedupeKey === '') {
			return null;
		}

		$recipientHash = hash('sha256', $recipientKey);
		$eventHash = hash('sha256', implode("\x1f", [$kind, $actorUserId, $recipientHash, $dedupeKey]));
		if (!$this->insertEvent($eventHash, $kind, $actorUserId, $recipientHash, $entityType, $entityId)) {
			return null;
		}

		$now = $this->timeFactory->getTime();
		$hourKey = gmdate('YmdH', $now);
		$dayKey = gmdate('Ymd', $now);
		$entityType = trim($entityType);
		$entityDay = null;
		try {
			if ($entityType !== '' && $entityId !== null) {
				$entityDay = $this->incrementCounter('entity_day', $dayKey, '-', self::AGGREGATE_RECIPIENT, $entityType, $entityId);
				if ($entityDay > self::MAX_PER_ENTITY_DAY) {
					$this->release($eventHash);
					$this->logger?->warning('arbeitszeitcheck: outbound mail entity budget exceeded; suppressing mail', [
						'app' => 'arbeitszeitcheck',
						'kind' => $kind,
						'entityType' => $entityType,
						'entityId' => $entityId,
						'entityDay' => $entityDay,
					]);
					return null;
				}
			}

			// System jobs (currently the daily digest) are already bounded by job
			// cadence; exact-edge and entity dedupe still apply, but they must not
			// exhaust an employee-shaped actor budget.
			if ($actorUserId === 'system') {
				return $eventHash;
			}

			$pairHour = $this->incrementCounter('pair_hour', $hourKey, $actorUserId, $recipientHash);
			$actorHour = $this->incrementCounter('actor_hour', $hourKey, $actorUserId, self::AGGREGATE_RECIPIENT);
			$actorDay = $this->incrementCounter('actor_day', $dayKey, $actorUserId, self::AGGREGATE_RECIPIENT);
		} catch (\Throwable $e) {
			$this->release($eventHash);
			$this->logger?->warning('arbeitszeitcheck: outbound mail budget unavailable; suppressing mail', [
				'app' => 'arbeitszeitcheck',
				'exception' => $e,
			]);
			return null;
		}

		if ($pairHour > self::MAX_PER_ACTOR_RECIPIENT_HOUR
			|| $actorHour > self::MAX_PER_ACTOR_HOUR
			|| $actorDay > self::MAX_PER_ACTOR_DAY) {
			$this->release($eventHash);
			$this->logger?->warning('arbeitszeitcheck: outbound mail budget exceeded; suppressing mail', [
				'app' => 'arbeitszeitcheck',
				'kind' => $kind,
				'actor' => $actorUserId,
				'pairHour' => $pairHour,
				'actorHour' => $actorHour,
				'actorDay' => $actorDay,
			]);
			return null;
		}

		return $eventHash;
	}

	/** Release a reservation after a definite SMTP failure so a later retry can send. */
	public function release(string $eventHash): void
	{
		// A failed release only leaves a dedupe reservation behind; surfacing
		// that secondary failure after SMTP already failed would corrupt the
		// caller's business operation without making mail delivery safer.
		// best-effort cleanup: never break workflow.
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('at_mail_events')
				->where($qb->expr()->eq('event_hash', $qb->createNamedParameter($eventHash)));
			$qb->executeStatement();
		} catch (\Throwable $e) {
			$this->logger?->warning('arbeitszeitcheck: outbound mail reservation release failed', [
				'app' => 'arbeitszeitcheck',
				'exception' => $e,
			]);
		}
	}

	/** Reap old idempotency/counter rows. Retention exceeds every budget window. */
	public function purgeExpiredRows(): int
	{
		$now = $this->timeFactory->getTime();
		$eventCutoff = gmdate('Y-m-d H:i:s', $now - self::EVENT_RETENTION_SECONDS);
		$budgetCutoff = gmdate('Y-m-d H:i:s', $now - self::BUDGET_RETENTION_SECONDS);
		$deleted = 0;
		// Retention deletion is janitorial work. A database failure is logged
		// and left for the next scheduled pass rather than failing the host job.
		// best-effort cleanup: next run retries.
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('at_mail_events')
				->where($qb->expr()->lt('created_at', $qb->createNamedParameter($eventCutoff)));
			$deleted += $qb->executeStatement();

			$qb = $this->db->getQueryBuilder();
			$qb->delete('at_mail_budget')
				->where($qb->expr()->lt('updated_at', $qb->createNamedParameter($budgetCutoff)));
			$deleted += $qb->executeStatement();
		} catch (\Throwable $e) {
			$this->logger?->warning('arbeitszeitcheck: outbound mail guard cleanup failed', [
				'app' => 'arbeitszeitcheck',
				'exception' => $e,
			]);
		}
		return $deleted;
	}

	private function insertEvent(
		string $eventHash,
		string $kind,
		string $actorUserId,
		string $recipientHash,
		string $entityType,
		?int $entityId,
	): bool {
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('at_mail_events')
				->values([
					'event_hash' => $qb->createNamedParameter($eventHash),
					'kind' => $qb->createNamedParameter(mb_substr($kind, 0, 64)),
					'actor_user_id' => $qb->createNamedParameter(mb_substr($actorUserId, 0, 64)),
					'recipient_hash' => $qb->createNamedParameter($recipientHash),
					'entity_type' => $qb->createNamedParameter(mb_substr($entityType !== '' ? $entityType : '-', 0, 32)),
					'entity_id' => $qb->createNamedParameter($entityId, $entityId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
					'created_at' => $qb->createNamedParameter(gmdate('Y-m-d H:i:s', $this->timeFactory->getTime())),
				]);
			$qb->executeStatement();
			return true;
		} catch (DBException $e) {
			if ($e->getReason() === DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				return false;
			}
			$this->logger?->warning('arbeitszeitcheck: outbound mail event reservation failed', [
				'app' => 'arbeitszeitcheck',
				'exception' => $e,
			]);
			return false;
		} catch (\Throwable $e) {
			$this->logger?->warning('arbeitszeitcheck: outbound mail event reservation failed', [
				'app' => 'arbeitszeitcheck',
				'exception' => $e,
			]);
			return false;
		}
	}

	private function incrementCounter(
		string $windowKind,
		string $windowKey,
		string $actorUserId,
		string $recipientHash,
		string $counterEntityType = '-',
		?int $counterEntityId = null,
	): int {
		$scopeHash = hash('sha256', implode("\x1f", [$windowKind, $windowKey, $actorUserId, $recipientHash, $counterEntityType, (string)($counterEntityId ?? 0)]));
		$now = gmdate('Y-m-d H:i:s', $this->timeFactory->getTime());

		for ($attempt = 0; $attempt < 2; $attempt++) {
			$qb = $this->db->getQueryBuilder();
			$qb->update('at_mail_budget')
				->set('send_count', $qb->createFunction('send_count + 1'))
				->set('updated_at', $qb->createNamedParameter($now))
				->where($qb->expr()->eq('scope_hash', $qb->createNamedParameter($scopeHash)));
			$updated = $qb->executeStatement();
			if ($updated > 0) {
				return $this->readCounter($scopeHash);
			}

			try {
				$qb = $this->db->getQueryBuilder();
				$qb->insert('at_mail_budget')
					->values([
						'scope_hash' => $qb->createNamedParameter($scopeHash),
						'actor_user_id' => $qb->createNamedParameter(mb_substr($actorUserId, 0, 64)),
						'recipient_hash' => $qb->createNamedParameter($recipientHash),
						'window_kind' => $qb->createNamedParameter($windowKind),
						'window_key' => $qb->createNamedParameter($windowKey),
						'send_count' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
						'entity_type' => $qb->createNamedParameter(mb_substr($counterEntityType !== '' ? $counterEntityType : '-', 0, 32)),
						'entity_id' => $qb->createNamedParameter($counterEntityId, $counterEntityId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
						'updated_at' => $qb->createNamedParameter($now),
					]);
				$qb->executeStatement();
				return 1;
			} catch (DBException $e) {
				if ($e->getReason() !== DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
				// Concurrent creator won; retry the atomic increment.
			}
		}

		throw new \RuntimeException('mail budget counter could not be incremented');
	}

	private function readCounter(string $scopeHash): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('send_count')
			->from('at_mail_budget')
			->where($qb->expr()->eq('scope_hash', $qb->createNamedParameter($scopeHash)));
		$value = $qb->executeQuery()->fetchOne();
		return is_numeric($value) ? (int)$value : 0;
	}
}
