<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Integration;

use OCA\ArbeitszeitCheck\Exception\UpgradeBackupException;
use OCA\ArbeitszeitCheck\Service\UpgradeBackupService;
use OCA\ArbeitszeitCheck\Tests\Support\UpgradeBackupStateGuard;
use OCP\IDBConnection;
use Test\TestCase;

final class UpgradeBackupIntegrationTest extends TestCase
{
	private UpgradeBackupService $backupService;
	private IDBConnection $db;
	private UpgradeBackupStateGuard $backupStateGuard;

	protected function setUp(): void
	{
		parent::setUp();
		// createSnapshot() writes a real snapshot under appdata and updates the
		// upgrade_backup_last_snapshot_id registry — record the baseline first so
		// the guard can sweep them in tearDown.
		$this->backupStateGuard = new UpgradeBackupStateGuard();
		$this->backupStateGuard->setUp();
		$this->backupService = \OCP\Server::get(UpgradeBackupService::class);
		$this->db = \OCP\Server::get(IDBConnection::class);
	}

	protected function tearDown(): void
	{
		$this->backupStateGuard->tearDown();
		parent::tearDown();
	}

	public function testCreateListAndRestoreRoundTrip(): void
	{
		if (!$this->db->tableExists('at_entries')) {
			self::markTestSkipped('WorkTimeCheck tables not present in this instance.');
		}

		$before = $this->countRows('at_entries');

		$result = $this->backupService->createSnapshot('integration-test');
		$snapshotId = $result['id'];
		self::assertNotSame('', $snapshotId);
		self::assertTrue($result['manifest']['complete'] ?? false);
		self::assertNotEmpty($result['manifest']['tables'] ?? [], 'Snapshot must include table metadata when tables exist.');

		$snapshots = $this->backupService->listSnapshots();
		$ids = array_map(static fn (array $snapshot): string => (string)($snapshot['id'] ?? ''), $snapshots);
		self::assertContains($snapshotId, $ids, 'listSnapshots must find the snapshot just created');

		$this->db->getQueryBuilder()
			->delete('at_entries')
			->executeStatement();
		self::assertSame(0, $this->countRows('at_entries'));

		$this->backupService->restoreSnapshot($snapshotId, false);
		self::assertSame($before, $this->countRows('at_entries'));
	}

	public function testRestoreSkipsGeneratedColumns(): void
	{
		if (!$this->db->tableExists('at_entries')) {
			self::markTestSkipped('ArbeitszeitCheck tables not present in this instance.');
		}
		$provider = $this->db->getDatabaseProvider();
		if ($provider !== IDBConnection::PLATFORM_MYSQL && $provider !== 'mysql') {
			self::markTestSkipped('live_user_id generated-column coverage is MariaDB/MySQL-specific.');
		}

		// A live ('active') entry makes the STORED GENERATED live_user_id
		// non-NULL in the snapshot; restore must skip it or MariaDB throws 1906.
		// Pre-clean: a leftover active row for the fixture uid (restored from an
		// older snapshot, or a crashed prior run) would trip the live-uid unique
		// index on the insert below.
		$this->db->getQueryBuilder()
			->delete('at_entries')
			->where('user_id = :uid')
			->setParameter('uid', 'upgrade-backup-test-user')
			->executeStatement();

		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('at_entries')
				->setValue('user_id', $qb->createNamedParameter('upgrade-backup-test-user'))
				->setValue('start_time', $qb->createNamedParameter('2026-10-13 08:00:00'))
				->setValue('status', $qb->createNamedParameter('active'))
				->setValue('created_at', $qb->createNamedParameter('2026-10-13 08:00:00'))
				->setValue('updated_at', $qb->createNamedParameter('2026-10-13 08:00:00'))
				->executeStatement();

			self::assertSame(1, $this->countNonNullGeneratedLiveUserRows(), 'Fixture must make the generated column non-NULL before snapshot.');
			$before = $this->countRows('at_entries');
			$result = $this->backupService->createSnapshot('integration-test-generated-column');
			$snapshotId = $result['id'];

			$this->db->getQueryBuilder()
				->delete('at_entries')
				->executeStatement();
			self::assertSame(0, $this->countRows('at_entries'));

			$this->backupService->restoreSnapshot($snapshotId, false);
			self::assertSame($before, $this->countRows('at_entries'));
			self::assertSame(1, $this->countNonNullGeneratedLiveUserRows(), 'Restored active row must recompute live_user_id as non-NULL.');
		} finally {
			$this->db->getQueryBuilder()
				->delete('at_entries')
				->where('user_id = :uid')
				->setParameter('uid', 'upgrade-backup-test-user')
				->executeStatement();
		}
	}

	public function testRestoreRejectsInvalidSnapshotId(): void
	{
		$this->expectException(UpgradeBackupException::class);
		$this->backupService->restoreSnapshot('../evil', false);
	}

	private function countNonNullGeneratedLiveUserRows(): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'cnt'))
			->from('at_entries')
			->where('live_user_id IS NOT NULL')
			->andWhere('user_id = :uid')
			->setParameter('uid', 'upgrade-backup-test-user');
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();

		return $count;
	}

	private function countRows(string $table): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'cnt'))
			->from($table);
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();

		return $count;
	}
}
