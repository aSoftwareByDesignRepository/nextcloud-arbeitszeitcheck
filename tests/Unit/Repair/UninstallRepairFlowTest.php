<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Unit\Repair;

use OCA\ArbeitszeitCheck\Repair\UninstallRepairFlow;
use PHPUnit\Framework\TestCase;

final class UninstallRepairFlowTest extends TestCase
{
	public function testDetectsInstallerRemoveApp(): void
	{
		self::assertTrue(UninstallRepairFlow::isRemovalContext([
			['class' => 'OC\\Installer', 'function' => 'removeApp'],
		]));
	}

	public function testDetectsSettingsUninstallApp(): void
	{
		self::assertTrue(UninstallRepairFlow::isRemovalContext([
			['class' => 'OCA\\Settings\\Controller\\AppSettingsController', 'function' => 'uninstallApp'],
		]));
	}

	public function testDetectsNextcloud35OccAppRemoveDisableFrame(): void
	{
		self::assertTrue(UninstallRepairFlow::isRemovalContext([
			['class' => 'OC\\App\\AppManager', 'function' => 'disableApp'],
			['class' => 'OC\\Core\\Command\\App\\Remove', 'function' => 'execute'],
		]));
	}

	public function testIgnoresDisableApp(): void
	{
		self::assertFalse(UninstallRepairFlow::isRemovalContext([
			['class' => 'OC\\App\\AppManager', 'function' => 'disableApp'],
		]));
	}

	public function testIgnoresUpdaterAutoDisable(): void
	{
		// Updater::checkAppsRequirements() calls disableApp($app, true) — same frame as manual disable.
		self::assertFalse(UninstallRepairFlow::isRemovalContext([
			['class' => 'OC\\Updater', 'function' => 'checkAppsRequirements'],
			['class' => 'OC\\App\\AppManager', 'function' => 'disableApp'],
		]));
	}
}
