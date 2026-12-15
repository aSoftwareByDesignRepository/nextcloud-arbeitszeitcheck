<?php

declare(strict_types=1);

/**
 * Contract: the public ICS feed endpoints must throttle invalid-token
 * attempts (BruteForceProtection + attempt registration) instead of relying
 * on token entropy alone; failed verifications also leave a log trail.
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\Controller;

use OCA\ArbeitszeitCheck\Controller\OutlookIcalSubscriptionController;
use OCA\ArbeitszeitCheck\Db\AbsenceMapper;
use OCA\ArbeitszeitCheck\Db\OutlookIcalSubscriptionTokenMapper;
use OCA\ArbeitszeitCheck\Db\TeamManagerMapper;
use OCA\ArbeitszeitCheck\Db\TeamMapper;
use OCA\ArbeitszeitCheck\Db\TeamMemberMapper;
use OCA\ArbeitszeitCheck\Service\OutlookIcalSubscriptionFeedService;
use OCA\ArbeitszeitCheck\Service\OutlookIcalSubscriptionService;
use OCA\ArbeitszeitCheck\Service\PermissionService;
use OCA\ArbeitszeitCheck\Service\TeamResolverService;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class OutlookIcalFeedThrottleContractTest extends TestCase
{
	public function testInvalidTokensAreThrottled(): void
	{
		// Both secret-accepting surfaces carry the brute-force attribute.
		foreach (['tokenizedFeed', 'tokenizedFeedLegacy'] as $method) {
			$reflection = new \ReflectionMethod(OutlookIcalSubscriptionController::class, $method);
			$attributes = $reflection->getAttributes(BruteForceProtection::class);
			$this->assertCount(1, $attributes, $method . ' must carry BruteForceProtection');
			$args = $attributes[0]->getArguments();
			$this->assertSame('arbeitszeitcheck_ics_feed', $args['action'] ?? null);
		}

		/** @var list<array{action: string, ip: string, metadata: array}> $attempts */
		$attempts = [];
		$throttler = $this->createMock(IThrottler::class);
		$throttler->method('registerAttempt')->willReturnCallback(
			static function (string $action, string $ip, array $metadata = []) use (&$attempts): void {
				$attempts[] = ['action' => $action, 'ip' => $ip, 'metadata' => $metadata];
			}
		);

		/** @var list<string> $warnings */
		$warnings = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(
			static function (string $message) use (&$warnings): void {
				$warnings[] = $message;
			}
		);

		$controller = $this->makeController($throttler, $logger);

		// Invalid token → 401 empty-body calendar error + registered attempt.
		$response = $controller->tokenizedFeed('not-a-real-token', 7);
		$this->assertSame(401, $response->getStatus());

		// Missing token → 400 + registered attempt.
		$response = $controller->tokenizedFeed(null, 7);
		$this->assertSame(400, $response->getStatus());

		$this->assertCount(2, $attempts);
		$this->assertSame('arbeitszeitcheck_ics_feed', $attempts[0]['action']);
		$this->assertSame('203.0.113.7', $attempts[0]['ip']);
		$this->assertSame('UNAUTHORIZED', $attempts[0]['metadata']['reason'] ?? null);
		$this->assertSame('MISSING_TOKEN_OR_TEAM', $attempts[1]['metadata']['reason'] ?? null);

		$this->assertCount(2, $warnings);
		foreach ($warnings as $warning) {
			$this->assertStringContainsString('failed ICS feed token verification', $warning);
		}
	}

	private function makeController(IThrottler $throttler, LoggerInterface $logger): OutlookIcalSubscriptionController
	{
		$request = $this->createMock(IRequest::class);
		$request->method('getServerHost')->willReturn('cloud.example.test');
		$request->method('getRemoteAddress')->willReturn('203.0.113.7');

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('findLanguage')->willReturn('en');
		$l10nFactory->method('get')->willReturn($l10n);

		// Real service (final class) over a token mapper that knows no token:
		// buildTokenizedFeed therefore throws UNAUTHORIZED.
		$tokenMapper = $this->createMock(OutlookIcalSubscriptionTokenMapper::class);
		$tokenMapper->method('findActiveByTeamAndTokenHash')->willReturn(null);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->with('instanceid', '')->willReturn('tenant123');
		$service = new OutlookIcalSubscriptionService(
			$tokenMapper,
			new OutlookIcalSubscriptionFeedService($l10nFactory),
			$this->createMock(AbsenceMapper::class),
			$this->createMock(TeamMapper::class),
			$this->createMock(TeamMemberMapper::class),
			$this->createMock(TeamManagerMapper::class),
			$this->createMock(TeamResolverService::class),
			$this->createMock(PermissionService::class),
			$this->createMock(IUserManager::class),
			$config,
			$this->createMock(IDBConnection::class),
			$l10nFactory,
			$this->createMock(ICrypto::class),
		);

		return new OutlookIcalSubscriptionController(
			'arbeitszeitcheck',
			$request,
			$this->createMock(IUserSession::class),
			$service,
			$this->createMock(PermissionService::class),
			$this->createMock(TeamResolverService::class),
			$this->createMock(TeamMapper::class),
			$this->createMock(IUserManager::class),
			$this->createMock(IURLGenerator::class),
			$l10n,
			$this->createMock(IConfig::class),
			$this->createMock(IGroupManager::class),
			$throttler,
			$logger,
		);
	}
}
