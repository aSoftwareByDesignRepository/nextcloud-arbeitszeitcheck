<?php

declare(strict_types=1);

/**
 * Contract: display names placed into mail headers (To name, From name,
 * subject) must have CR/LF stripped locally — a crafted display name must
 * never smuggle extra headers (e.g. a forged Bcc) into the message.
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\Service;

use OCA\ArbeitszeitCheck\Db\Absence;
use OCA\ArbeitszeitCheck\Service\AbsenceIcalMailService;
use OCA\ArbeitszeitCheck\Service\OutboundMailRateLimitService;
use OCA\ArbeitszeitCheck\Service\OvertimePayoutMailService;
use OCA\ArbeitszeitCheck\Service\TeamResolverService;
use OCP\IConfig;
use OCP\IL10N;
use OCP\Mail\IMessage;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Mail\IAttachment;
use OCP\Mail\IMailer;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class OutboundMailHeaderContractTest extends TestCase
{
	/** @var list<array<string,string>> captured setTo() arguments */
	private array $toCaptures = [];
	/** @var list<array<string,string>> captured setFrom() arguments */
	private array $fromCaptures = [];

	private function capturingMailer(): IMailer
	{
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('validateMailAddress')->willReturnCallback(
			static fn (string $a): bool => str_contains($a, '@')
		);
		$mailer->method('createAttachment')->willReturn($this->createMock(IAttachment::class));
		$mailer->method('createMessage')->willReturnCallback(function () {
			$m = $this->createMock(IMessage::class);
			$m->method('setTo')->willReturnCallback(function (array $to) use ($m) {
				$this->toCaptures[] = $to;
				return $m;
			});
			$m->method('setFrom')->willReturnCallback(function (array $from) use ($m) {
				$this->fromCaptures[] = $from;
				return $m;
			});
			return $m;
		});
		return $mailer;
	}

	private function config(): IConfig
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturn('1');
		$config->method('getSystemValue')->willReturnCallback(
			static fn (string $key, $default = '') => match ($key) {
				'mail_from_address' => 'noreply',
				'mail_domain' => 'example.com',
				// Even the configured From name must not inject headers.
				'mail_from_name' => "AZC\r\nX-Injected: 1",
				default => $default,
			}
		);
		return $config;
	}

	private function l10n(): IL10N
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $s, array $p = []) => $p === [] ? $s : vsprintf((string)preg_replace('/%\d+\$s/', '%s', $s), $p)
		);
		return $l10n;
	}

	private function allowBudget(): OutboundMailRateLimitService
	{
		$budget = $this->createMock(OutboundMailRateLimitService::class);
		$budget->method('reserve')->willReturn('reservation');
		return $budget;
	}

	public function testDisplayNameCrLfIsStrippedBeforeHeaders(): void
	{
		$evilName = "Evil\r\nBcc: victim@example.com\nCc: x";

		// Path 1: overtime payout confirmation (To display name + From name)
		$payoutMail = new OvertimePayoutMailService(
			$this->capturingMailer(), $this->config(), $this->l10n(), $this->allowBudget(),
			$this->createMock(LoggerInterface::class),
		);
		$user = $this->createMock(IUser::class);
		$user->method('getEMailAddress')->willReturn('alice@example.com');
		$user->method('getUID')->willReturn('alice');
		$user->method('getDisplayName')->willReturn($evilName);
		$this->assertTrue($payoutMail->sendEmployeePayoutConfirmation($user, [
			'calendar_year' => 2026, 'calendar_month' => 9, 'hours_paid' => 1.0, 'id' => 7,
		]));

		// Path 2: absence iCal to the owner (To display name)
		$owner = $this->createMock(IUser::class);
		$owner->method('isEnabled')->willReturn(true);
		$owner->method('getEMailAddress')->willReturn('alice@example.com');
		$owner->method('getDisplayName')->willReturn($evilName);
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturn($owner);
		$icalMail = new AbsenceIcalMailService(
			$this->capturingMailer(), $this->config(), $this->l10n(), $userManager,
			$this->createMock(TeamResolverService::class), $this->allowBudget(),
			$this->createMock(LoggerInterface::class),
		);
		$absence = new Absence();
		$absence->setUserId('alice');
		$absence->setType(Absence::TYPE_VACATION);
		$absence->setStatus(Absence::STATUS_APPROVED);
		$absence->setStartDate(new \DateTime('2026-04-10'));
		$absence->setEndDate(new \DateTime('2026-04-12'));
		$icalMail->sendIcalForApprovedAbsence($absence);

		$this->assertNotEmpty($this->toCaptures);
		foreach (array_merge($this->toCaptures, $this->fromCaptures) as $headers) {
			foreach ($headers as $name) {
				$this->assertStringNotContainsString("\r", (string)$name);
				$this->assertStringNotContainsString("\n", (string)$name);
			}
		}
	}
}
