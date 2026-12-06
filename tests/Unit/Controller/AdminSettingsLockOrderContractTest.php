<?php

declare(strict_types=1);

/**
 * Static lock-order contract for the settings write boundaries.
 * Runtime ordering is proven in AdminControllerTest; this contract prevents
 * a reverse edge from being reintroduced in a neighboring settings path.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\Controller;

use PHPUnit\Framework\TestCase;

class AdminSettingsLockOrderContractTest extends TestCase
{
	private function controllerSource(): string
	{
		$src = file_get_contents(dirname(__DIR__, 2) . '/../lib/Controller/AdminController.php');
		$this->assertNotFalse($src);
		return $src;
	}

	private function methodBlock(string $src, string $method, string $nextMethod): string
	{
		$start = strpos($src, 'function ' . $method);
		$this->assertNotFalse($start, $method . ' missing');
		$end = strpos($src, 'function ' . $nextMethod, $start);
		$this->assertNotFalse($end, $nextMethod . ' missing after ' . $method);
		return substr($src, $start, $end - $start);
	}

	private function pos(string $body, string $regex, string $label): int
	{
		$this->assertSame(1, preg_match($regex, $body, $m, PREG_OFFSET_CAPTURE), $label . ' missing');
		return $m[0][1];
	}

	public function testAdminSettingsUsesDocumentedAcyclicOuterToInnerOrder(): void
	{
		$body = $this->methodBlock($this->controllerSource(), 'updateAdminSettings', 'adminSettingsWritableKeyMap');
		$adminAcquire = $this->pos($body, '/DbLockGuard::acquire\s*\(\s*\$locking\s*,\s*\$adminSettingsLock/', 'admin acquire');
		$notificationAcquire = $this->pos($body, '/DbLockGuard::acquire\s*\(\s*\$locking\s*,\s*\$notificationLock/', 'notification overlap acquire');
		$migrationAcquire = $this->pos($body, '/\$migration->acquireIdleShared\s*\(/', 'migration shared acquire');
		$this->assertLessThan($notificationAcquire, $adminAcquire);
		$this->assertLessThan($migrationAcquire, $notificationAcquire);

		$migrationRelease = $this->pos($body, '/\$migration->releaseIdleShared\s*\(/', 'migration shared release');
		$notificationRelease = $this->pos($body, '/\$locking->releaseLock\s*\(\s*\$notificationLock/', 'notification overlap release');
		$adminRelease = $this->pos($body, '/\$locking->releaseLock\s*\(\s*\$adminSettingsLock/', 'admin release');
		$this->assertLessThan($notificationRelease, $migrationRelease);
		$this->assertLessThan($adminRelease, $notificationRelease);
	}

	public function testNotificationSettingsNeverAcquiresAdminBoundaryAndSpecializedOrderIsFixed(): void
	{
		$body = $this->methodBlock($this->controllerSource(), 'updateNotificationSettings', 'migrateVacationUnit');
		$this->assertStringNotContainsString('DbLockKeys::adminSettings', $body, 'notification path must not create the reverse adminSettings edge');
		$this->assertStringNotContainsString('$adminSettingsLock', $body);

		$notificationAcquire = $this->pos($body, '/DbLockGuard::acquire\s*\(\s*\$locking\s*,\s*\$notificationLock/', 'notification acquire');
		$migrationAcquire = $this->pos($body, '/\$migration->acquireIdleShared\s*\(/', 'migration shared acquire');
		$premiumAcquire = $this->pos($body, '/DbLockGuard::acquire\s*\(\s*\$locking\s*,\s*\$policyLock/', 'premium acquire');
		$yearAcquire = $this->pos($body, '/DbLockGuard::acquire\s*\(\s*\$locking\s*,\s*\$yearLock/', 'year acquire');
		$this->assertLessThan($migrationAcquire, $notificationAcquire);
		$this->assertLessThan($premiumAcquire, $migrationAcquire);
		$this->assertLessThan($yearAcquire, $premiumAcquire);

		$yearRelease = $this->pos($body, '/\$locking->releaseLock\s*\(\s*\$yearLock/', 'year release');
		$premiumRelease = $this->pos($body, '/\$locking->releaseLock\s*\(\s*\$policyLock/', 'premium release');
		$migrationRelease = $this->pos($body, '/\$migration->releaseIdleShared\s*\(/', 'migration shared release');
		$notificationRelease = $this->pos($body, '/\$locking->releaseLock\s*\(\s*\$notificationLock/', 'notification release');
		$this->assertLessThan($premiumRelease, $yearRelease);
		$this->assertLessThan($migrationRelease, $premiumRelease);
		$this->assertLessThan($notificationRelease, $migrationRelease);
	}

	public function testNestedServicePathsDoNotAcquireInverseSettingsLocks(): void
	{
		foreach ([
			'lib/Service/VacationUnitMigrationService.php',
			'lib/Service/PermissionService.php',
			'lib/Service/TimeCaptureMethodService.php',
			'lib/Service/WorkforcePolicyService.php',
			'lib/Support/BreakPolicyStore.php',
		] as $path) {
			$src = file_get_contents(dirname(__DIR__, 2) . '/../' . $path);
			$this->assertNotFalse($src, $path);
			foreach (['adminSettings()', 'notificationSettings()', 'premiumPolicy()', 'vacationYearMode()'] as $needle) {
				$this->assertStringNotContainsString($needle, $src, $path . ' must not acquire inverse/specialized settings lock ' . $needle);
			}
		}
	}
}
