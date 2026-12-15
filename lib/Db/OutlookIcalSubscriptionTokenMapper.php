<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Mapper for {@see OutlookIcalSubscriptionToken}.
 */
class OutlookIcalSubscriptionTokenMapper extends QBMapper
{
	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, 'azc_outlook_ical_tokens', OutlookIcalSubscriptionToken::class);
	}

	/**
	 * Find the token row for a tenant/team/language scope (at most one row after migration 1042).
	 */
	public function findForScopeLanguage(string $tenantId, int $teamId, string $feedLanguageCode): ?OutlookIcalSubscriptionToken
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('tenant_id', $qb->createNamedParameter($tenantId)))
			->andWhere($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('feed_language_code', $qb->createNamedParameter($feedLanguageCode)));

		$entities = $this->findEntities($qb);
		return $entities[0] ?? null;
	}

	/**
	 * Find the token row for a tenant/team scope (legacy — returns first match only).
	 *
	 * @deprecated Prefer {@see findForScopeLanguage}.
	 */
	public function findForTeamScope(string $tenantId, int $teamId): ?OutlookIcalSubscriptionToken
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('tenant_id', $qb->createNamedParameter($tenantId)))
			->andWhere($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId, IQueryBuilder::PARAM_INT)));

		$entities = $this->findEntities($qb);
		return $entities[0] ?? null;
	}

	/**
	 * @deprecated Prefer {@see findForTeamScope}; manager is no longer part of the scope key.
	 */
	public function findForScope(string $tenantId, string $managerUserId, int $teamId): ?OutlookIcalSubscriptionToken
	{
		return $this->findForTeamScope($tenantId, $teamId);
	}

	/**
	 * Find active token by tenant + manager + team and token hash.
	 */
	public function findActiveByTokenHash(string $tenantId, string $managerUserId, int $teamId, string $tokenHash): ?OutlookIcalSubscriptionToken
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('tenant_id', $qb->createNamedParameter($tenantId)))
			->andWhere($qb->expr()->eq('manager_user_id', $qb->createNamedParameter($managerUserId)))
			->andWhere($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('token_hash', $qb->createNamedParameter($tokenHash)))
			->andWhere($qb->expr()->eq('is_active', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));

		$entities = $this->findEntities($qb);
		return $entities[0] ?? null;
	}

	/**
	 * Find active token by tenant + team + token hash.
	 * Used by the tokenized Outlook feed endpoint (managerUserId is not provided there).
	 */
	public function findActiveByTeamAndTokenHash(string $tenantId, int $teamId, string $tokenHash): ?OutlookIcalSubscriptionToken
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('tenant_id', $qb->createNamedParameter($tenantId)))
			->andWhere($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('token_hash', $qb->createNamedParameter($tokenHash)))
			->andWhere($qb->expr()->eq('is_active', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));

		$entities = $this->findEntities($qb);
		return $entities[0] ?? null;
	}

	/**
	 * Find the active token for a tenant + manager + team.
	 */
	public function findActiveFor(string $tenantId, string $managerUserId, int $teamId): ?OutlookIcalSubscriptionToken
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('tenant_id', $qb->createNamedParameter($tenantId)))
			->andWhere($qb->expr()->eq('manager_user_id', $qb->createNamedParameter($managerUserId)))
			->andWhere($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('is_active', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));

		$entities = $this->findEntities($qb);
		return $entities[0] ?? null;
	}

	/**
	 * @return OutlookIcalSubscriptionToken[]
	 */
	public function findAllActiveForTenant(string $tenantId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('tenant_id', $qb->createNamedParameter($tenantId)))
			->andWhere($qb->expr()->eq('is_active', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->orderBy('team_id', 'ASC');

		return $this->findEntities($qb);
	}

	/**
	 * Atomic compare-and-swap rotation: replace the token only while the row
	 * still carries the expected (previously read) token hash. Two concurrent
	 * rotations read the same hash; the first UPDATE wins and the second
	 * affects 0 rows instead of silently overwriting the winner's token
	 * (lost update). Returns the number of affected rows (1 = rotated).
	 */
	public function replaceTokenForId(
		int $id,
		string $tenantId,
		string $expectedTokenHash,
		string $managerUserId,
		string $feedLanguageCode,
		string $newTokenHash,
		?string $tokenEncrypted,
		\DateTimeInterface $createdAt,
	): int {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('manager_user_id', $qb->createNamedParameter($managerUserId))
			->set('feed_language_code', $qb->createNamedParameter($feedLanguageCode))
			->set('token_hash', $qb->createNamedParameter($newTokenHash))
			->set('token_encrypted', $qb->createNamedParameter($tokenEncrypted, $tokenEncrypted === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
			->set('is_active', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT))
			->set('revoked_at', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->set('created_at', $qb->createNamedParameter($createdAt->format('Y-m-d H:i:s'), IQueryBuilder::PARAM_STR))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('tenant_id', $qb->createNamedParameter($tenantId)))
			->andWhere($qb->expr()->eq('token_hash', $qb->createNamedParameter($expectedTokenHash)));

		return $qb->executeStatement();
	}

	/**
	 * Revoke all active tokens for tenant + manager + team.
	 *
	 * @return int number of revoked rows
	 */
	public function revokeActiveFor(string $tenantId, string $managerUserId, int $teamId, \DateTimeInterface $now): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('is_active', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->set('revoked_at', $qb->createNamedParameter($now->format('Y-m-d H:i:s'), IQueryBuilder::PARAM_STR))
			->where($qb->expr()->eq('tenant_id', $qb->createNamedParameter($tenantId)))
			->andWhere($qb->expr()->eq('manager_user_id', $qb->createNamedParameter($managerUserId)))
			->andWhere($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('is_active', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));

		return $qb->executeStatement();
	}
}

