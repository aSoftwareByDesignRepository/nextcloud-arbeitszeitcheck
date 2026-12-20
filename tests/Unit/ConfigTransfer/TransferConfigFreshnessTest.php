<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Unit\ConfigTransfer;

use OCA\ArbeitszeitCheck\ConfigTransfer\AbstractTransferManifest;
use OCA\ArbeitszeitCheck\ConfigTransfer\ConfigTransferHooks;
use OCA\ArbeitszeitCheck\ConfigTransfer\TransferCrypto;
use OCA\ArbeitszeitCheck\ConfigTransfer\TransferFormat;
use OCA\ArbeitszeitCheck\ConfigTransfer\TransferPendingStore;
use OCA\ArbeitszeitCheck\ConfigTransfer\TransferReceiptStore;
use OCA\ArbeitszeitCheck\ConfigTransfer\TransferService;
use OCP\App\IAppManager;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class TransferConfigFreshnessTest extends TestCase
{
	private function manifest(bool $withGidKey = false): AbstractTransferManifest
	{
		return new class($withGidKey) extends AbstractTransferManifest {
			public function __construct(private readonly bool $withGidKey)
			{
			}

			public function schemaVersion(): int
			{
				return 1;
			}

			public function keys(): array
			{
				if (!$this->withGidKey) {
					return [];
				}
				return self::normaliseKeys([
					'access_allowed_group_ids' => [
						'class' => 'plain',
						'security' => true,
						'refs' => ['kind' => 'gid_list_json'],
					],
				]);
			}

			public function tables(): array
			{
				return [];
			}
		};
	}

	private function service(
		IDBConnection $db,
		IConfig $config,
		IGroupManager $groupManager,
		AbstractTransferManifest $manifest,
	): TransferService {
		$rootFolder = $this->createMock(IRootFolder::class);
		$hooks = $this->createMock(ConfigTransferHooks::class);
		$hooks->method('validateValue')->willReturn(null);
		$hooks->method('normalizeValue')->willReturnCallback(static fn (string $key, string $value): string => $value);
		$hooks->method('validateMirrored')->willReturn(null);
		$hooks->method('securityRelevantKeys')->willReturn(['access_allowed_group_ids']);

		return new TransferService(
			$db,
			$config,
			$this->createMock(IUserManager::class),
			$groupManager,
			$rootFolder,
			$this->createMock(IAppManager::class),
			$this->createMock(ILockingProvider::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(LoggerInterface::class),
			$manifest,
			$hooks,
			new TransferPendingStore($rootFolder, $config, 'arbeitszeitcheck', $this->createMock(LoggerInterface::class)),
			new TransferReceiptStore($config, 'arbeitszeitcheck'),
			'arbeitszeitcheck',
			$this->createMock(IAppConfig::class),
		);
	}

	private function dbWithAppConfigRows(array $rows, array &$queries): IDBConnection
	{
		$db = $this->createMock(IDBConnection::class);
		$qb = $this->createMock(IQueryBuilder::class);
		$expr = $this->createMock(IExpressionBuilder::class);
		$result = $this->createMock(IResult::class);
		$params = [];

		$db->method('getQueryBuilder')->willReturn($qb);
		$db->method('tableExists')->willReturn(false);
		$qb->method('expr')->willReturn($expr);
		$expr->method('eq')->willReturn('x = y');
		$qb->method('select')->willReturnSelf();
		$qb->method('from')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('andWhere')->willReturnSelf();
		$qb->method('createNamedParameter')->willReturnCallback(
			static function (mixed $value) use (&$params): string {
				$params[] = (string)$value;
				return ':p' . count($params);
			}
		);
		$qb->method('executeQuery')->willReturn($result);
		$result->method('fetchAssociative')->willReturnCallback(
			static function () use (&$params, $rows, &$queries): array|false {
				$key = $params[1] ?? '';
				$params = [];
				$queries[] = $key;
				return array_key_exists($key, $rows) ? ['configvalue' => $rows[$key]] : false;
			}
		);
		$result->method('closeCursor')->willReturn(true);
		return $db;
	}

	private function baseConfig(): IConfig
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(
			static fn (string $key, mixed $default = null): mixed => $key === 'instanceid' ? 'target-instance' : $default
		);
		$config->method('getSystemValueBool')->willReturn(false);
		$config->method('getAppKeys')->willReturnCallback(static function (): array {
			throw new \LogicException('cached appconfig key listing used');
		});
		$config->method('getAppValue')->willReturnCallback(
			static function (string $app, string $key, string $default = ''): string {
				if ($key === 'access_allowed_group_ids') {
					throw new \LogicException('cached access-control appconfig read used');
				}
				return $default;
			}
		);
		return $config;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function openedPayload(string $bytes, string $passphrase): array
	{
		$parsed = TransferFormat::parseEnvelope($bytes, 'arbeitszeitcheck', 1);
		$plain = TransferCrypto::open($parsed['header'], $passphrase, $parsed['aad']);
		return TransferFormat::parsePayload(TransferFormat::decompressCapped($plain));
	}

	public function testExportReadsPlainAppConfigKeysFromCommittedStorage(): void
	{
		$queries = [];
		$passphrase = 'atlas-test-passphrase-2026';
		$service = $this->service(
			$this->dbWithAppConfigRows(['access_allowed_group_ids' => '["existing-group"]'], $queries),
			$this->baseConfig(),
			$this->createMock(IGroupManager::class),
			$this->manifest(true),
		);

		$payload = $this->openedPayload($service->exportContainer($passphrase), $passphrase);

		$this->assertSame('["existing-group"]', $payload['config']['access_allowed_group_ids'] ?? null);
		$this->assertContains('access_allowed_group_ids', $queries);
	}

	public function testPlanReadsTargetStateFromCommittedStorage(): void
	{
		$queries = [];
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('groupExists')->willReturn(true);
		$service = $this->service(
			$this->dbWithAppConfigRows(['access_allowed_group_ids' => '["other-group"]'], $queries),
			$this->baseConfig(),
			$groupManager,
			$this->manifest(true),
		);

		$method = new \ReflectionMethod(TransferService::class, 'buildPlan');
		$plan = $method->invoke($service, [
			'config' => [
				'access_allowed_group_ids' => '["existing-group"]',
			],
			'tables' => [],
			'source_instance' => 'source-instance',
		], [], TransferService::MODE_MERGE, 'actor');

		$this->assertContains('access_allowed_group_ids', $queries);
		$this->assertSame([
			'key' => 'access_allowed_group_ids',
			'from' => '["other-group"]',
			'to' => '["existing-group"]',
		], $plan['report']['config']['changed'][0] ?? null);
	}

	public function testPartiallyUnresolvedGidListSkipsWholeKeyAndPlansNoWrite(): void
	{
		$queries = [];
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('groupExists')->willReturnCallback(
			static fn (string $gid): bool => $gid === 'existing-group'
		);
		$service = $this->service(
			$this->dbWithAppConfigRows([], $queries),
			$this->baseConfig(),
			$groupManager,
			$this->manifest(true),
		);

		$method = new \ReflectionMethod(TransferService::class, 'buildPlan');
		$plan = $method->invoke($service, [
			'config' => [
				'access_allowed_group_ids' => '["existing-group","ghost-group"]',
			],
			'tables' => [],
			'source_instance' => 'source-instance',
		], [], TransferService::MODE_MERGE, 'actor');

		$report = $plan['report'];
		$this->assertSame(1, $report['counts']['refsUnresolved']);
		$this->assertCount(1, $report['unresolved']);
		$this->assertSame([
			'scope' => 'config',
			'key' => 'access_allowed_group_ids',
			'type' => 'gid',
			'value' => 'ghost-group',
			'path' => '$[1]',
			'action' => 'skip_key',
		], $report['unresolved'][0]);
		$this->assertContains(
			['key' => 'access_allowed_group_ids', 'reason' => 'unresolved_refs'],
			$report['config']['skipped'],
		);
		$this->assertArrayNotHasKey('access_allowed_group_ids', $plan['configWrites']);
		$this->assertSame(0, $report['counts']['configApplied']);
	}
}
