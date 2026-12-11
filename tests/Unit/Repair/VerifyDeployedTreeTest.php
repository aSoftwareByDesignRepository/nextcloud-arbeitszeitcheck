<?php

declare(strict_types=1);

// Rendered from scripts/templates/VerifyDeployedTreeTest.php.tpl by
// scripts/rollout-deployed-tree-guard.py — edit the template, re-roll.

namespace OCA\ArbeitszeitCheck\Tests\Unit\Repair;

use OCA\ArbeitszeitCheck\Repair\VerifyDeployedTree;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

final class VerifyDeployedTreeTest extends TestCase
{
	private string $appRoot;

	protected function setUp(): void
	{
		$this->appRoot = sys_get_temp_dir() . '/vdt-' . bin2hex(random_bytes(6));
		mkdir($this->appRoot . '/lib/Sub', 0777, true);
		mkdir($this->appRoot . '/appinfo', 0777, true);
	}

	protected function tearDown(): void
	{
		exec('rm -rf ' . escapeshellarg($this->appRoot));
	}

	private function writeFile(string $rel, string $content): void
	{
		$dir = dirname($this->appRoot . '/' . $rel);
		if (!is_dir($dir)) {
			mkdir($dir, 0777, true);
		}
		file_put_contents($this->appRoot . '/' . $rel, $content);
	}

	private function writeManifest(array $files): void
	{
		$lines = '';
		foreach ($files as $rel => $content) {
			$lines .= hash('sha256', $content) . '  ' . $rel . "\n";
		}
		file_put_contents($this->appRoot . '/appinfo/tree-manifest.sha256', $lines);
	}

	private function writeSignature(array $hashes): void
	{
		file_put_contents(
			$this->appRoot . '/appinfo/signature.json',
			json_encode(['hashes' => $hashes, 'signature' => 'x', 'certificate' => 'y']),
		);
	}

	public function testSkipsWhenNoManifest(): void
	{
		$output = $this->createMock(IOutput::class);
		$output->expects(self::once())->method('info')
			->with(self::stringContains('skipping'));
		(new VerifyDeployedTree($this->appRoot))->run($output);
	}

	public function testPassesOnConsistentTree(): void
	{
		$files = [
			'lib/A.php' => '<?php class A {}',
			'lib/Sub/B.php' => '<?php class B {}',
			'appinfo/info.xml' => '<info/>',
		];
		foreach ($files as $rel => $c) {
			$this->writeFile($rel, $c);
		}
		$this->writeManifest($files);

		$output = $this->createMock(IOutput::class);
		$output->expects(self::once())->method('info')
			->with(self::stringContains('verified'));
		$output->expects(self::never())->method('warning');
		(new VerifyDeployedTree($this->appRoot))->run($output);
	}

	public function testFailsOnMissingDifferingAndStrayFiles(): void
	{
		$this->writeFile('lib/Kept.php', 'good');
		$this->writeFile('lib/Drifted.php', 'new-bytes');
		$this->writeFile('lib/StaleLeftover.php', 'old-file-not-in-release');
		$this->writeFile('appinfo/info.xml', '<info/>');
		// Stray file outside lib/+appinfo scope is ignored.
		$this->writeFile('js/random.js', 'ignored');
		$this->writeManifest([
			'lib/Kept.php' => 'good',
			'lib/Drifted.php' => 'old-bytes',
			'lib/NeverUploaded.php' => 'content',
			'appinfo/info.xml' => '<info/>',
		]);

		$warnings = [];
		$output = $this->createMock(IOutput::class);
		$output->method('warning')->willReturnCallback(
			function (string $m) use (&$warnings): void {
				$warnings[] = $m;
			},
		);

		try {
			(new VerifyDeployedTree($this->appRoot))->run($output);
			self::fail('expected RuntimeException');
		} catch (\RuntimeException $e) {
			self::assertStringContainsString('1 missing', $e->getMessage());
			self::assertStringContainsString('1 differing', $e->getMessage());
			self::assertStringContainsString('1 stray', $e->getMessage());
			self::assertStringContainsString('re-upload', $e->getMessage());
		}

		$joined = implode("\n", $warnings);
		self::assertStringContainsString('MISSING: lib/NeverUploaded.php', $joined);
		self::assertStringContainsString('DIFFERS: lib/Drifted.php', $joined);
		self::assertStringContainsString('EXTRA: lib/StaleLeftover.php', $joined);
		self::assertStringNotContainsString('random.js', $joined);
	}

	public function testFailsOnUnsignedOverlayWithFreshManifest(): void
	{
		// The 2026-12-11 customer incident shape: an unsigned tree (with a
		// consistent NEW manifest) laid over a signed install — the old
		// signature.json stays behind and no longer covers/matches the files.
		$files = [
			'lib/New.php' => '<?php class New_ {}',
			'appinfo/info.xml' => '<info/>',
		];
		foreach ($files as $rel => $c) {
			$this->writeFile($rel, $c);
		}
		$this->writeManifest($files);
		$this->writeSignature([
			// Old signed release: different bytes, and it never covered New.php
			// or the manifest file.
			'appinfo/info.xml' => hash('sha512', '<old-info/>'),
			'lib/Old.php' => hash('sha512', '<?php class Old_ {}'),
		]);

		try {
			(new VerifyDeployedTree($this->appRoot))->run($this->createMock(IOutput::class));
			self::fail('expected RuntimeException');
		} catch (\RuntimeException $e) {
			self::assertStringContainsString('signature.json', $e->getMessage());
			self::assertStringContainsString('unsigned tree', $e->getMessage());
		}
	}

	public function testSignatureMatchingTreeStillVerifies(): void
	{
		$files = [
			'lib/A.php' => '<?php class A {}',
			'appinfo/info.xml' => '<info/>',
		];
		foreach ($files as $rel => $c) {
			$this->writeFile($rel, $c);
		}
		$this->writeManifest($files);
		$hashes = [];
		foreach ($files as $rel => $c) {
			$hashes[$rel] = hash('sha512', $c);
		}
		$hashes['appinfo/tree-manifest.sha256'] =
			hash_file('sha512', $this->appRoot . '/appinfo/tree-manifest.sha256');
		$this->writeSignature($hashes);

		$output = $this->createMock(IOutput::class);
		$output->expects(self::once())->method('info')
			->with(self::stringContains('verified'));
		(new VerifyDeployedTree($this->appRoot))->run($output);
	}

	public function testCorruptSignatureAborts(): void
	{
		$files = ['appinfo/info.xml' => '<info/>'];
		$this->writeFile('appinfo/info.xml', '<info/>');
		$this->writeManifest($files);
		file_put_contents($this->appRoot . '/appinfo/signature.json', '{not json');

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('signature.json');
		(new VerifyDeployedTree($this->appRoot))->run($this->createMock(IOutput::class));
	}
}
