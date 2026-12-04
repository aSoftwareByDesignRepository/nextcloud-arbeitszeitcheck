<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Unit\Service;

use OCA\ArbeitszeitCheck\Constants;
use OCA\ArbeitszeitCheck\Db\AbsenceMapper;
use OCA\ArbeitszeitCheck\Db\OutlookIcalSubscriptionTokenMapper;
use OCA\ArbeitszeitCheck\Db\TeamManagerMapper;
use OCA\ArbeitszeitCheck\Db\TeamMapper;
use OCA\ArbeitszeitCheck\Db\TeamMemberMapper;
use OCA\ArbeitszeitCheck\Exception\OutlookIcalSubscriptionAuthException;
use OCA\ArbeitszeitCheck\Service\OutlookIcalSubscriptionFeedService;
use OCA\ArbeitszeitCheck\Service\OutlookIcalSubscriptionService;
use OCA\ArbeitszeitCheck\Service\PermissionService;
use OCA\ArbeitszeitCheck\Service\TeamResolverService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;

/** Momos release gate for the teamId=0 org-wide sentinel BOLA. */
final class OutlookIcalOrgWideScopeAuthorizationTest extends TestCase
{
	public function testNonAdminTeamManagerCannotAccessOrgWideFeed(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('isEnabled')->willReturn(true);
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->with('manager')->willReturn($user);

		$permissionService = $this->createMock(PermissionService::class);
		$permissionService->method('isAdmin')->with('manager')->willReturn(false);

		$teamResolver = $this->createMock(TeamResolverService::class);
		$teamResolver->method('useAppTeams')->willReturn(true);
		$teamResolver->method('getTeamMemberIds')->with('manager')->willReturn(['owned-member']);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('findLanguage')->willReturn('en');
		$l10nFactory->method('get')->willReturn($l10n);
		$crypto = $this->createMock(ICrypto::class);

		$service = new OutlookIcalSubscriptionService(
			$this->createMock(OutlookIcalSubscriptionTokenMapper::class),
			new OutlookIcalSubscriptionFeedService($l10nFactory),
			$this->createMock(AbsenceMapper::class),
			$this->createMock(TeamMapper::class),
			$this->createMock(TeamMemberMapper::class),
			$this->createMock(TeamManagerMapper::class),
			$teamResolver,
			$permissionService,
			$userManager,
			$this->createMock(IConfig::class),
			$this->createMock(IDBConnection::class),
			$l10nFactory,
			$crypto,
		);

		$this->expectException(OutlookIcalSubscriptionAuthException::class);
		try {
			$service->buildAuthenticatedFeed('manager', Constants::OUTLOOK_ICAL_ORG_WIDE_TEAM_ID, 'example.com');
		} catch (OutlookIcalSubscriptionAuthException $e) {
			self::assertSame(OutlookIcalSubscriptionAuthException::ERROR_FORBIDDEN, $e->errorCode);
			self::assertSame(403, $e->httpStatus);
			throw $e;
		}
	}
}
