<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Unit\Service;

use OCA\ArbeitszeitCheck\Db\Absence;
use OCA\ArbeitszeitCheck\Service\AbsenceNotificationMailService;
use OCA\ArbeitszeitCheck\Service\OutboundMailRateLimitService;
use OCA\ArbeitszeitCheck\Service\TeamResolverService;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use PHPUnit\Framework\TestCase;

/**
 * Momos release gate: repeated employee-triggered workflow effects collapse
 * before SMTP fanout; only the first unique notification edge may send.
 */
final class AbsenceMailAbuseRateLimitTest extends TestCase
{
	public function testRepeatedRequestsAreCollapsedBeforeSendingMail(): void
	{
		$rateLimit = $this->createMock(OutboundMailRateLimitService::class);
		$rateLimit->expects($this->exactly(2))
			->method('reserve')
			->with(
				'absence_workflow',
				'employee1',
				'user:sub1',
				$this->stringContains('substitution_request'),
				'absence',
				null,
			)
			->willReturnOnConsecutiveCalls('reservation-1', null);

		$mailer = $this->createMock(IMailer::class);
		$mailer->method('validateMailAddress')->willReturn(true);
		$mailer->method('createMessage')->willReturn($this->createMock(IMessage::class));
		$mailer->expects($this->once())->method('send');

		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			static fn (string $app, string $key, string $default = '') => $key === 'send_email_substitution_request' ? '1' : $default
		);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []) => $params === [] ? $text : vsprintf($text, $params));

		$sub = $this->createMock(IUser::class);
		$sub->method('isEnabled')->willReturn(true);
		$sub->method('getEMailAddress')->willReturn('sub@example.com');
		$sub->method('getDisplayName')->willReturn('Substitute');
		$employee = $this->createMock(IUser::class);
		$employee->method('getDisplayName')->willReturn('Employee');
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturnMap([
			['sub1', $sub],
			['employee1', $employee],
		]);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturn('https://example.test/absence');

		$service = new AbsenceNotificationMailService(
			$mailer,
			$config,
			$l10n,
			$userManager,
			$urlGenerator,
			$this->createMock(TeamResolverService::class),
			$rateLimit,
		);

		$absence = new Absence();
		$absence->setUserId('employee1');
		$absence->setSubstituteUserId('sub1');
		$absence->setType('vacation');
		$absence->setStartDate(new \DateTime('2026-05-01'));
		$absence->setEndDate(new \DateTime('2026-05-03'));
		$absence->setDays(3.0);

		$service->sendSubstitutionRequestToSubstitute($absence);
		$service->sendSubstitutionRequestToSubstitute($absence);
	}
}
