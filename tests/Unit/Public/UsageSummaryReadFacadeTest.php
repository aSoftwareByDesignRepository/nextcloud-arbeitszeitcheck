<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Unit\Public;

use OCA\ArbeitszeitCheck\Db\LicenseState;
use OCA\ArbeitszeitCheck\Db\LicenseStateMapper;
use OCA\ArbeitszeitCheck\Db\MobileSeatMapper;
use OCA\ArbeitszeitCheck\Db\TimeEntryMapper;
use OCA\ArbeitszeitCheck\Public\UsageSummaryReadFacade;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * SU-FM-06 AC-6.1: whitelist shape + counts passthrough (3 distinct actors
 * in 30d; the 31d actor never reaches the facade — the window lives in the
 * mapper predicates) and no user identifier leaks into the payload.
 * AC-6.4-adjacent: a throwing mapper degrades to null (muted), never throws.
 */
class UsageSummaryReadFacadeTest extends TestCase
{
	private function facade(int $actors, int $entries, ?int $licensed, int $assigned, bool $throw = false): UsageSummaryReadFacade
	{
		$entriesMapper = $this->createMock(TimeEntryMapper::class);
		$entriesMapper->method('countDistinctActorsStartedSince')->willReturn($actors);
		$entriesMapper->method('countStartedSince')->willReturn($entries);

		$states = $this->createMock(LicenseStateMapper::class);
		$state = $licensed === null ? null : (function () use ($licensed) {
			$s = new LicenseState();
			$s->setMobileSeats($licensed);
			return $s;
		})();
		$states->method('findCurrent')->willReturn($state);

		$seats = $this->createMock(MobileSeatMapper::class);
		$seats->method('countSeats')->willReturn($assigned);

		return new UsageSummaryReadFacade($entriesMapper, $states, $seats, $this->createMock(LoggerInterface::class));
	}

	public function testWhitelistShapeAndCounts(): void
	{
		$summary = $this->facade(3, 42, 50, 50)->summary('', new \DateTimeImmutable('2026-12-11T10:00:00+00:00'));

		self::assertSame(['appId', 'asOf', 'activeActors30d', 'entitiesCreated30d', 'seatsLicensed', 'seatsAssigned'], array_keys($summary));
		self::assertSame(3, $summary['activeActors30d']);
		self::assertSame(42, $summary['entitiesCreated30d']);
		self::assertSame(50, $summary['seatsLicensed']);
		self::assertSame(50, $summary['seatsAssigned']);
		self::assertSame('arbeitszeitcheck', $summary['appId']);
		// No identifier-shaped values anywhere in the payload (NN-03).
		foreach ($summary as $value) {
			self::assertIsNotObject($value);
			if (is_string($value)) {
				self::assertStringNotContainsString('@', $value);
			}
		}
	}

	public function testNoLicenseStateGivesNullSeatsLicensed(): void
	{
		$summary = $this->facade(0, 0, null, 0)->summary('', new \DateTimeImmutable());
		self::assertNull($summary['seatsLicensed']);
		self::assertSame(0, $summary['seatsAssigned']);
	}

	public function testMapperThrowDegradesToNull(): void
	{
		$entriesMapper = $this->createMock(TimeEntryMapper::class);
		$entriesMapper->method('countDistinctActorsStartedSince')->willThrowException(new \RuntimeException('db down'));
		$facade = new UsageSummaryReadFacade(
			$entriesMapper,
			$this->createMock(LicenseStateMapper::class),
			$this->createMock(MobileSeatMapper::class),
			$this->createMock(LoggerInterface::class),
		);
		self::assertNull($facade->summary('', new \DateTimeImmutable()));
	}
}
