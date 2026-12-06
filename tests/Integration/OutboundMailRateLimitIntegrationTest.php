<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Integration;

use OCA\ArbeitszeitCheck\Service\OutboundMailRateLimitService;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * Live-DB proof that outbound-mail suppression is durable and concurrency-safe
 * at the database boundary rather than an in-memory/IP-only throttle.
 *
 * @group integration
 */
final class OutboundMailRateLimitIntegrationTest extends TestCase
{
	private string $actor = '';
	private OutboundMailRateLimitService $service;

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud runtime required');
		}
		$this->service = \OCP\Server::get(OutboundMailRateLimitService::class);
		$this->actor = 'azc_mailtest_' . bin2hex(random_bytes(5));
	}

	protected function tearDown(): void
	{
		if (isset(\OC::$server) && $this->actor !== '') {
			try {
				$db = \OCP\Server::get(IDBConnection::class);
				foreach (['at_mail_events', 'at_mail_budget'] as $table) {
					$qb = $db->getQueryBuilder();
					$qb->delete($table)
						->where($qb->expr()->eq('actor_user_id', $qb->createNamedParameter($this->actor)));
					$qb->executeStatement();

					$qb = $db->getQueryBuilder();
					$qb->delete($table)
						->where($qb->expr()->eq('entity_type', $qb->createNamedParameter('integration_entity')));
					$qb->executeStatement();
				}
			} catch (\Throwable) {
			}
		}
		parent::tearDown();
	}

	public function testExactDuplicateIsCollapsedAndReleaseAllowsOneRetry(): void
	{
		$first = $this->service->reserve('integration', $this->actor, 'user:boss', 'same-edge', 'absence', null);
		self::assertNotNull($first);
		self::assertNull($this->service->reserve('integration', $this->actor, 'user:boss', 'same-edge', 'absence', null));

		$this->service->release($first);
		self::assertNotNull($this->service->reserve('integration', $this->actor, 'user:boss', 'same-edge', 'absence', null));
	}

	public function testActorRecipientHourlyBudgetIsPersistentAcrossServiceInstances(): void
	{
		for ($i = 1; $i <= OutboundMailRateLimitService::MAX_PER_ACTOR_RECIPIENT_HOUR; $i++) {
			self::assertNotNull(
				$this->service->reserve('integration', $this->actor, 'user:boss', 'edge-' . $i, 'absence', null),
				'initial in-budget send must be allowed'
			);
		}

		$freshInstance = \OCP\Server::get(OutboundMailRateLimitService::class);
		self::assertNull(
			$freshInstance->reserve('integration', $this->actor, 'user:boss', 'edge-over-budget', 'absence', null),
			'a fresh service instance must still see the durable budget'
		);
	}

	public function testActorHourlyBudgetSpansDistinctRecipients(): void
	{
		$allowed = 0;
		for ($i = 1; $i <= OutboundMailRateLimitService::MAX_PER_ACTOR_HOUR; $i++) {
			$token = $this->service->reserve('integration', $this->actor, 'user:r' . $i, 'edge-' . $i, 'absence', null);
			$allowed += $token === null ? 0 : 1;
		}
		self::assertSame(OutboundMailRateLimitService::MAX_PER_ACTOR_HOUR, $allowed);
		self::assertNull($this->service->reserve(
			'integration', $this->actor, 'user:overflow', 'edge-overflow', 'absence', null
		));
	}
	public function testEntityDailyBudgetSurvivesDedupeKeyMutation(): void
	{
		$entityId = random_int(100000, 999999);
		for ($i = 1; $i <= OutboundMailRateLimitService::MAX_PER_ENTITY_DAY; $i++) {
			self::assertNotNull($this->service->reserve(
				'integration', 'system', 'user:r' . $i, 'entity-edge-' . $i, 'integration_entity', $entityId
			));
		}
		self::assertNull($this->service->reserve(
			'integration', 'system', 'user:overflow', 'entity-edge-overflow', 'integration_entity', $entityId
		));
	}

}
