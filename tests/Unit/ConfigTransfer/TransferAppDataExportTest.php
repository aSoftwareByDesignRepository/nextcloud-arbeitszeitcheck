<?php

declare(strict_types=1);

/**
 * Appdata export robustness contract for the synced transfer engine.
 *
 * Filecache is only an index over backing storage. A cached node whose
 * backing object is gone must not fatal the whole export; a node that still
 * exists but cannot be read must remain a loud transfer failure.
 *
 * Synced from apps/_shared/config-transfer — do not edit app-side.
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\ConfigTransfer;

use OCA\ArbeitszeitCheck\ConfigTransfer\AbstractTransferManifest;
use OCA\ArbeitszeitCheck\ConfigTransfer\ConfigTransferHooks;
use OCA\ArbeitszeitCheck\ConfigTransfer\TransferException;
use OCA\ArbeitszeitCheck\ConfigTransfer\TransferPendingStore;
use OCA\ArbeitszeitCheck\ConfigTransfer\TransferReceiptStore;
use OCA\ArbeitszeitCheck\ConfigTransfer\TransferService;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\GenericFileException;
use OCP\Files\IRootFolder;
use OCP\Files\Storage\IStorage;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class TransferAppDataExportTest extends TestCase
{
	private function service(LoggerInterface $logger): TransferService
	{
		$config = $this->createMock(IConfig::class);
		$rootFolder = $this->createMock(IRootFolder::class);
		$manifest = new class extends AbstractTransferManifest {
			public function schemaVersion(): int
			{
				return 1;
			}

			public function keys(): array
			{
				return [];
			}

			public function tables(): array
			{
				return [];
			}
		};

		return new TransferService(
			$this->createMock(IDBConnection::class),
			$config,
			$this->createMock(IUserManager::class),
			$this->createMock(IGroupManager::class),
			$rootFolder,
			$this->createMock(IAppManager::class),
			$this->createMock(ILockingProvider::class),
			$this->createMock(IURLGenerator::class),
			$logger,
			$manifest,
			$this->createMock(ConfigTransferHooks::class),
			new TransferPendingStore($rootFolder, $config, 'arbeitszeitcheck', $logger),
			new TransferReceiptStore($config, 'arbeitszeitcheck'),
			'arbeitszeitcheck',
			$this->createMock(IAppConfig::class),
		);
	}

	/**
	 * @param list<object> $nodes
	 */
	private function folderWithNodes(array $nodes): Folder
	{
		$folder = $this->createMock(Folder::class);
		$folder->method('getDirectoryListing')->willReturn($nodes);
		return $folder;
	}

	private function fileNode(string $name, bool $backingExists, ?string $content, ?\Throwable $readFailure = null): File
	{
		$storage = $this->createMock(IStorage::class);
		$storage->method('is_file')->with('appdata-test/' . $name)->willReturn($backingExists);
		$file = $this->createMock(File::class);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getInternalPath')->willReturn('appdata-test/' . $name);
		$file->method('getPath')->willReturn('/appdata-test/' . $name);
		$file->method('getName')->willReturn($name);
		if ($content !== null) {
			$file->method('getContent')->willReturn($content);
		} elseif ($readFailure !== null) {
			$file->method('getContent')->willThrowException($readFailure);
		} else {
			$file->expects($this->never())->method('getContent');
		}
		return $file;
	}

	/**
	 * @param list<object> $nodes
	 * @return array{files:list<array{path:string,size:int,b64:string}>,total:int}
	 */
	private function collect(TransferService $service, array $nodes, int $budget = 1024): array
	{
		$files = [];
		$total = 0;
		$method = new \ReflectionMethod(TransferService::class, 'collectFiles');
		$args = [$this->folderWithNodes($nodes), 'inbound', &$files, &$total, $budget];
		$method->invokeArgs($service, $args);
		return ['files' => $files, 'total' => $total];
	}

	public function testMissingBackingFileIsSkippedWithWarningAndExistingFileExported(): void
	{
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('warning')
			->with(
				$this->stringContains('skipping stale appdata filecache entry'),
				$this->callback(static fn (array $context): bool => ($context['reason'] ?? '') === 'filecache_backing_missing'
					&& ($context['kind'] ?? '') === 'file'
					&& str_contains((string)($context['path'] ?? ''), 'phantom.xml')),
			);
		$result = $this->collect($this->service($logger), [
			$this->fileNode('phantom.xml', false, null),
			$this->fileNode('real.xml', true, 'abc'),
		]);

		$this->assertSame(3, $result['total']);
		$this->assertCount(1, $result['files']);
		$this->assertSame('inbound/real.xml', $result['files'][0]['path']);
		$this->assertSame(3, $result['files'][0]['size']);
		$this->assertSame(base64_encode('abc'), $result['files'][0]['b64']);
	}

	public function testExistingUnreadableFileFailsLoudly(): void
	{
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('warning');
		try {
			$this->collect($this->service($logger), [
				$this->fileNode('unreadable.xml', true, null, new GenericFileException()),
			]);
			$this->fail('existing unreadable appdata blob must not be skipped');
		} catch (TransferException $e) {
			$this->assertSame('TRANSFER_EXPORT_FAILED', $e->getMessage());
			$this->assertSame('export_appdata_read', $e->getContext()['step'] ?? null);
			$this->assertInstanceOf(GenericFileException::class, $e->getPrevious());
		}
	}

	public function testBudgetStillFailsAfterRealBytesAreCounted(): void
	{
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');
		$this->expectException(TransferException::class);
		$this->expectExceptionMessage('TRANSFER_FILE_TOO_LARGE');
		$this->collect($this->service($logger), [
			$this->fileNode('phantom.xml', false, null),
			$this->fileNode('real.xml', true, 'abcdef'),
		], 3);
	}
}
