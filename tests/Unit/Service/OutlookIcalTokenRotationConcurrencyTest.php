<?php

declare(strict_types=1);

/**
 * Regression: two concurrent rotations read the same token row and both
 * wrote unconditionally — the second silently overwrote (and invalidated)
 * the token the first caller had just been handed. Rotation is now an
 * atomic compare-and-swap on the previously read token hash; the loser
 * gets a conflict instead of a silently-lost update.
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\Service;

use OCA\ArbeitszeitCheck\Db\AbsenceMapper;
use OCA\ArbeitszeitCheck\Db\OutlookIcalSubscriptionToken;
use OCA\ArbeitszeitCheck\Db\OutlookIcalSubscriptionTokenMapper;
use OCA\ArbeitszeitCheck\Db\Team;
use OCA\ArbeitszeitCheck\Db\TeamManagerMapper;
use OCA\ArbeitszeitCheck\Db\TeamMapper;
use OCA\ArbeitszeitCheck\Db\TeamMemberMapper;
use OCA\ArbeitszeitCheck\Exception\OutlookIcalSubscriptionBadRequestException;
use OCA\ArbeitszeitCheck\Service\OutlookIcalSubscriptionFeedService;
use OCA\ArbeitszeitCheck\Service\OutlookIcalSubscriptionService;
use OCA\ArbeitszeitCheck\Service\PermissionService;
use OCA\ArbeitszeitCheck\Service\TeamResolverService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;

final class OutlookIcalTokenRotationConcurrencyTest extends TestCase
{
	public function testConcurrentRotationsDoNotSilentlyLoseOne(): void
	{
		$storedHash = hash('sha256', 'old-token');

		$tokenMapper = $this->createMock(OutlookIcalSubscriptionTokenMapper::class);
		// Both concurrent rotators read the row BEFORE either commits: every
		// read returns a fresh entity carrying the original hash.
		$tokenMapper->method('findForScopeLanguage')->willReturnCallback(
			static function () use ($storedHash): OutlookIcalSubscriptionToken {
				$existing = new OutlookIcalSubscriptionToken();
				$existing->setId(99);
				$existing->setTenantId('tenant123');
				$existing->setManagerUserId('manager');
				$existing->setTeamId(7);
				$existing->setTokenHash(hash('sha256', 'old-token'));
				$existing->setIsActive(1);
				return $existing;
			}
		);
		// Faithful CAS store: swap only while the expected hash still matches.
		$tokenMapper->method('replaceTokenForId')->willReturnCallback(
			static function (int $id, string $tenantId, string $expected, string $manager, string $lang, string $newHash) use (&$storedHash): int {
				if ($expected !== $storedHash) {
					return 0;
				}
				$storedHash = $newHash;
				return 1;
			}
		);
		$tokenMapper->expects($this->never())->method('update');

		$service = $this->makeService($tokenMapper);

		$first = $service->rotateToken('manager', 7, 'en');
		self::assertSame(hash('sha256', $first['token']), $storedHash);

		try {
			$service->rotateToken('manager', 7, 'en');
			self::fail('Second concurrent rotation must conflict, not silently overwrite the first token.');
		} catch (OutlookIcalSubscriptionBadRequestException $e) {
			self::assertSame(
				OutlookIcalSubscriptionBadRequestException::ERROR_TOKEN_ROTATION_CONFLICT,
				$e->errorCode,
			);
		}

		// The winner's token is still the stored one — nothing was lost.
		self::assertSame(hash('sha256', $first['token']), $storedHash);
	}

	private function makeService(OutlookIcalSubscriptionTokenMapper $tokenMapper): OutlookIcalSubscriptionService
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('findLanguage')->willReturn('en');
		$l10nFactory->method('get')->willReturn($l10n);
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(static fn (string $v): string => 'enc:' . $v);

		$team = new Team();
		$team->setId(7);
		$team->setName('Support');
		$teamMapper = $this->createMock(TeamMapper::class);
		$teamMapper->method('find')->with(7)->willReturn($team);
		$teamMapper->method('getIdsWithDescendants')->with(7)->willReturn([7]);
		$teamMemberMapper = $this->createMock(TeamMemberMapper::class);
		$teamMemberMapper->method('getMemberUserIdsByTeamIds')->with([7])->willReturn(['alice']);
		$teamManagerMapper = $this->createMock(TeamManagerMapper::class);
		$teamManagerMapper->method('getTeamIdsForManager')->with('manager')->willReturn([7]);
		$teamManagerMapper->method('getManagerUserIdsByTeamIds')->with([7])->willReturn(['manager']);
		$teamResolver = $this->createMock(TeamResolverService::class);
		$teamResolver->method('useAppTeams')->willReturn(true);
		$permissionService = $this->createMock(PermissionService::class);
		$permissionService->method('isAdmin')->with('manager')->willReturn(false);
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturnCallback(function (string $uid): IUser {
			$u = $this->createMock(IUser::class);
			$u->method('getUID')->willReturn($uid);
			$u->method('isEnabled')->willReturn(true);
			return $u;
		});
		$absenceMapper = $this->createMock(AbsenceMapper::class);
		$absenceMapper->method('countByUsersAndDateRange')->willReturn(0);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->with('instanceid', '')->willReturn('tenant123');

		return new OutlookIcalSubscriptionService(
			$tokenMapper,
			new OutlookIcalSubscriptionFeedService($l10nFactory),
			$absenceMapper,
			$teamMapper,
			$teamMemberMapper,
			$teamManagerMapper,
			$teamResolver,
			$permissionService,
			$userManager,
			$config,
			$this->createMock(IDBConnection::class),
			$l10nFactory,
			$crypto,
		);
	}
}
