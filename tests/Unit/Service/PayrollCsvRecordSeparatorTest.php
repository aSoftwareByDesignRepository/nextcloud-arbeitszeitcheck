<?php

declare(strict_types=1);

/**
 * Regression: a bare CR in a display name is a record separator for many
 * CSV readers — the payroll export must quote (never emit raw) such cells,
 * otherwise one name can inject a forged payroll row.
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\Service;

use OCA\ArbeitszeitCheck\Db\AuditLogMapper;
use OCA\ArbeitszeitCheck\Db\OvertimePayoutMapper;
use OCA\ArbeitszeitCheck\Service\NotificationService;
use OCA\ArbeitszeitCheck\Service\OvertimeBankService;
use OCA\ArbeitszeitCheck\Service\OvertimePayoutMailService;
use OCA\ArbeitszeitCheck\Service\OvertimePayoutService;
use OCA\ArbeitszeitCheck\Service\PermissionService;
use OCA\ArbeitszeitCheck\Service\UserOvertimeSettingsService;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

final class PayrollCsvRecordSeparatorTest extends TestCase
{
	public function testDisplayNameCarriageReturnIsQuotedOrNeutralized(): void
	{
		$bank = $this->createMock(OvertimeBankService::class);
		$bank->method('isEnabled')->willReturn(true);
		$bank->method('getMonthEndSnapshot')->willReturn([
			'raw_balance' => 120.0,
			'effective_balance' => 120.0,
			'payout_eligible_hours' => 20.0,
			'bank_max_hours' => 100.0,
		]);

		$payoutMapper = $this->createMock(OvertimePayoutMapper::class);
		$payoutMapper->method('findByYearAndMonth')->willReturn([]);

		$evil = $this->enabledUser('evil', "Victim\rforged;row;injected");
		$users = ['evil' => $evil];
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('callForAllUsers')->willReturnCallback(
			static function (callable $cb) use ($users): void {
				foreach ($users as $u) {
					$cb($u);
				}
			}
		);
		$userManager->method('get')->willReturnCallback(static fn (string $u) => $users[$u] ?? null);

		$perm = $this->createMock(PermissionService::class);
		$perm->method('isUserAllowedByAccessGroups')->willReturn(true);

		$service = new OvertimePayoutService(
			$bank, $payoutMapper, $this->createMock(AuditLogMapper::class),
			$userManager, $this->createMock(UserOvertimeSettingsService::class),
			$perm, $this->createMock(NotificationService::class),
			$this->createMock(OvertimePayoutMailService::class),
			$this->createMock(IConfig::class),
			$this->createMock(\OCP\Lock\ILockingProvider::class),
		);

		$csv = $service->buildPayrollCsv(2020, 6);

		// The CR-bearing name must sit inside a quoted field: a bare CR
		// record separator would split it into a second forged row.
		$this->assertMatchesRegularExpression('/"[^"]*\r[^"]*"/', $csv);
		// Exactly header + one data record (+ trailing newline): no injection.
		$records = explode("\n", trim($csv));
		$this->assertCount(2, $records, 'CR in display name must not create an extra CSV record');
	}

	private function enabledUser(string $uid, string $displayName): IUser
	{
		$u = $this->createMock(IUser::class);
		$u->method('isEnabled')->willReturn(true);
		$u->method('getUID')->willReturn($uid);
		$u->method('getDisplayName')->willReturn($displayName);
		return $u;
	}
}
