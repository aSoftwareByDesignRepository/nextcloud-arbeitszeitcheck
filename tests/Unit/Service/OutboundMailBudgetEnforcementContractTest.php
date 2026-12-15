<?php

declare(strict_types=1);

/**
 * Contract: EVERY outbound mail send path is gated by the persistent mail
 * budget (OutboundMailRateLimitService::reserve). When the budget is
 * exhausted (reserve() === null) no path may call IMailer::send — this is
 * the regression net for a future send path added beside the gate.
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\Service;

use OCA\ArbeitszeitCheck\Constants;
use OCA\ArbeitszeitCheck\Db\Absence;
use OCA\ArbeitszeitCheck\Db\AbsenceMapper;
use OCA\ArbeitszeitCheck\Db\TeamManagerMapper;
use OCA\ArbeitszeitCheck\Db\TimeEntryMapper;
use OCA\ArbeitszeitCheck\Service\AbsenceIcalMailService;
use OCA\ArbeitszeitCheck\Service\AbsenceNotificationMailService;
use OCA\ArbeitszeitCheck\Service\ManagerPendingApprovalMailService;
use OCA\ArbeitszeitCheck\Service\OutboundMailRateLimitService;
use OCA\ArbeitszeitCheck\Service\OvertimeNotificationMailService;
use OCA\ArbeitszeitCheck\Service\OvertimePayoutMailService;
use OCA\ArbeitszeitCheck\Service\TeamResolverService;
use OCP\IConfig;
use OCP\IL10N;
use OCP\Mail\IMessage;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class OutboundMailBudgetEnforcementContractTest extends TestCase
{
	private function exhaustedBudget(): OutboundMailRateLimitService&MockObject
	{
		$budget = $this->createMock(OutboundMailRateLimitService::class);
		$budget->method('reserve')->willReturn(null);
		return $budget;
	}

	/** @return IMailer&MockObject */
	private function silentMailer(): IMailer
	{
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('validateMailAddress')->willReturnCallback(
			static fn (string $a): bool => str_contains($a, '@')
		);
		$mailer->method('createMessage')->willReturn($this->createMock(IMessage::class));
		$mailer->expects($this->never())->method('send');
		return $mailer;
	}

	private function l10n(): IL10N
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static function (string $s, array $p = []): string {
			if ($p === []) {
				return $s;
			}
			return vsprintf((string)preg_replace('/%\d+\$s/', '%s', $s), $p);
		});
		$l10n->method('n')->willReturnCallback(
			static fn (string $singular, string $plural, int $count, array $p = []): string =>
				str_replace('%n', (string)$count, $count === 1 ? $singular : $plural)
		);
		return $l10n;
	}

	private function configAllOn(string $managerPendingMode = Constants::MANAGER_PENDING_EMAIL_MODE_IMMEDIATE): IConfig&MockObject
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			static function (string $app, string $key, string $default = '') use ($managerPendingMode): string {
				if ($key === Constants::CONFIG_HR_NOTIFICATIONS_ENABLED) {
					return '1';
				}
				if ($key === Constants::CONFIG_HR_NOTIFICATION_RECIPIENTS) {
					return 'hr@example.com';
				}
				if ($key === Constants::CONFIG_HR_NOTIFICATION_MATRIX_V1) {
					return '{"vacation":{"request_created":true}}';
				}
				if ($key === Constants::CONFIG_MANAGER_PENDING_EMAIL_MODE) {
					return $managerPendingMode;
				}
				return '1';
			}
		);
		$config->method('getSystemValue')->willReturnCallback(
			static fn (string $key, $default = '') => $default
		);
		return $config;
	}

	private function user(string $uid, string $email, string $displayName): IUser&MockObject
	{
		$u = $this->createMock(IUser::class);
		$u->method('getUID')->willReturn($uid);
		$u->method('isEnabled')->willReturn(true);
		$u->method('getEMailAddress')->willReturn($email);
		$u->method('getDisplayName')->willReturn($displayName);
		return $u;
	}

	private function userManager(): IUserManager&MockObject
	{
		$users = [
			'alice' => $this->user('alice', 'alice@example.com', 'Alice'),
			'bob' => $this->user('bob', 'bob@example.com', 'Bob'),
			'boss' => $this->user('boss', 'boss@example.com', 'Boss'),
		];
		$um = $this->createMock(IUserManager::class);
		$um->method('get')->willReturnCallback(static fn (string $uid) => $users[$uid] ?? null);
		return $um;
	}

	private function absence(string $status = Absence::STATUS_APPROVED): Absence
	{
		$a = new Absence();
		$a->setId(42);
		$a->setUserId('alice');
		$a->setType(Absence::TYPE_VACATION);
		$a->setStatus($status);
		$a->setStartDate(new \DateTime('2026-04-10'));
		$a->setEndDate(new \DateTime('2026-04-12'));
		$a->setDays(3.0);
		$a->setSubstituteUserId('bob');
		$a->setReason('reason');
		return $a;
	}

	public function testEverySendPathSuppressesOnExhaustedBudget(): void
	{
		$budget = $this->exhaustedBudget();
		$um = $this->userManager();
		$url = $this->createMock(IURLGenerator::class);
		$url->method('linkToRouteAbsolute')->willReturn('https://example.local/link');
		$teamResolver = $this->createMock(TeamResolverService::class);
		$teamResolver->method('getManagerIdsForEmployee')->willReturn(['boss']);
		$logger = $this->createMock(LoggerInterface::class);

		// 1) Overtime payout confirmation
		$payoutMail = new OvertimePayoutMailService($this->silentMailer(), $this->configAllOn(), $this->l10n(), $budget, $logger);
		$this->assertFalse($payoutMail->sendEmployeePayoutConfirmation(
			$this->user('alice', 'alice@example.com', 'Alice'),
			['calendar_year' => 2026, 'calendar_month' => 9, 'hours_paid' => 1.0, 'id' => 7],
		));

		// 2) Overtime traffic-light notification
		$trafficMail = new OvertimeNotificationMailService($this->silentMailer(), $this->configAllOn(), $this->l10n(), $um, $budget, $logger);
		$trafficMail->sendTrafficLightNotification(['hr@example.com'], [
			'state' => 'red', 'direction' => 'over', 'level' => 'x', 'balance' => 42.0, 'user_id' => 'alice',
		]);

		// 3) Absence iCal (owner / substitute / managers) + substitute-approval iCal
		$icalMail = new AbsenceIcalMailService($this->silentMailer(), $this->configAllOn(), $this->l10n(), $um, $teamResolver, $budget, $logger);
		$icalMail->sendIcalForApprovedAbsence($this->absence());
		$icalMail->sendIcalToSubstituteOnSubstitutionApproval($this->absence(Absence::STATUS_PENDING));

		// 4) Absence workflow notifications (all public entries share sendMail())
		$absenceMail = new AbsenceNotificationMailService($this->silentMailer(), $this->configAllOn(), $this->l10n(), $um, $url, $teamResolver, $budget, $logger);
		$absenceMail->sendHrOfficeNotification($this->absence(), 'request_created', 'boss');
		$absenceMail->sendSubstitutionRequestToSubstitute($this->absence());
		$absenceMail->sendSubstituteApprovedToEmployee($this->absence());
		$absenceMail->sendSubstituteApprovedToManagers($this->absence());
		$this->assertFalse($absenceMail->sendHrTestEmail('hr@example.com', 'alice'));

		// 5) Manager pending-approval immediate mail
		$managerMail = new ManagerPendingApprovalMailService(
			$this->silentMailer(), $this->configAllOn(), $this->l10n(), $um, $url, $teamResolver,
			$this->createMock(TeamManagerMapper::class),
			$this->createMock(AbsenceMapper::class),
			$this->createMock(TimeEntryMapper::class),
			$budget, $logger,
		);
		$managerMail->notifyManagersOfPending(Constants::MANAGER_PENDING_KIND_ABSENCE, 'alice', [
			'type' => 'vacation', 'start' => '2026-04-10', 'end' => '2026-04-12',
			'entity_type' => 'absence', 'entity_id' => 42,
		]);

		// 6) Manager daily digest
		$digestTeamResolver = $this->createMock(TeamResolverService::class);
		$digestTeamResolver->method('useAppTeams')->willReturn(true);
		$digestTeamResolver->method('getTeamMemberIds')->with('boss')->willReturn(['alice']);
		$teamManagerMapper = $this->createMock(TeamManagerMapper::class);
		$teamManagerMapper->method('findDistinctManagerUserIds')->willReturn(['boss']);
		$absenceMapper = $this->createMock(AbsenceMapper::class);
		$absenceMapper->method('countPendingForUsers')->willReturn(1);
		$digestMail = new ManagerPendingApprovalMailService(
			$this->silentMailer(),
			$this->configAllOn(Constants::MANAGER_PENDING_EMAIL_MODE_DIGEST),
			$this->l10n(), $um, $url, $digestTeamResolver,
			$teamManagerMapper, $absenceMapper,
			$this->createMock(TimeEntryMapper::class),
			$budget, $logger,
		);
		$this->assertSame(0, $digestMail->sendDailyDigests());
	}
}
