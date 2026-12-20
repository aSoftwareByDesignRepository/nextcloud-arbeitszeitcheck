<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Unit\Service;

use OCA\ArbeitszeitCheck\Db\AbsenceMapper;
use OCA\ArbeitszeitCheck\Db\TeamMapper;
use OCA\ArbeitszeitCheck\Db\TeamMemberMapper;
use OCA\ArbeitszeitCheck\Exception\BusinessRuleException;
use OCA\ArbeitszeitCheck\Service\OversightScopeService;
use OCA\ArbeitszeitCheck\Service\PermissionService;
use OCA\ArbeitszeitCheck\Service\TeamPlanningService;
use OCA\ArbeitszeitCheck\Service\TeamResolverService;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/**
 * Momos 2026-12-17 finding 2: normalizeRange must reject structurally
 * invalid calendar dates instead of silently normalizing them, and the
 * span/epoch bounds must hold for both the planning endpoint and the
 * span-only path the legacy delegate uses.
 */
class TeamPlanningRangeValidationTest extends TestCase
{
	private function service(): TeamPlanningService
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);
		$oversight = new OversightScopeService(
			$this->createMock(PermissionService::class),
			$this->createMock(TeamResolverService::class),
			$this->createMock(TeamMapper::class),
			$this->createMock(TeamMemberMapper::class),
			$this->createMock(\OCA\ArbeitszeitCheck\Db\TeamManagerMapper::class),
			$this->createMock(IUserManager::class),
		);
		return new TeamPlanningService(
			$this->createMock(AbsenceMapper::class),
			$this->createMock(PermissionService::class),
			$this->createMock(TeamResolverService::class),
			$oversight,
			$this->createMock(TeamMemberMapper::class),
			$this->createMock(TeamMapper::class),
			$this->createMock(IUserManager::class),
			$this->createMock(IGroupManager::class),
			$this->createMock(IConfig::class),
			$l10n,
		);
	}

	private function assertInvalidRange(callable $fn): void
	{
		try {
			$fn();
			$this->fail('expected BusinessRuleException invalid_range');
		} catch (BusinessRuleException $e) {
			$this->assertSame('invalid_range', $e->getReasonCode());
		}
	}

	public function testRejectsInvalidCalendarDates(): void
	{
		$svc = $this->service();
		// Dates PHP's DateTime would silently normalize instead of failing.
		$this->assertInvalidRange(fn () => $svc->normalizeRange('2026-02-30', '2026-03-05'));
		$this->assertInvalidRange(fn () => $svc->normalizeRange('2026-02-28', '2026-02-31'));
		$this->assertInvalidRange(fn () => $svc->normalizeRange('2026-13-01', '2026-13-10'));
		$this->assertInvalidRange(fn () => $svc->normalizeRange('2026-00-10', '2026-00-20'));
		$this->assertInvalidRange(fn () => $svc->normalizeRange('garbage', '2026-03-01'));
		$this->assertInvalidRange(fn () => $svc->normalizeRange('2026-03-01', 'tomorrow'));
	}

	public function testRejectsInvertedAndOverspanRanges(): void
	{
		$svc = $this->service();
		$this->assertInvalidRange(fn () => $svc->normalizeSpan('2026-06-10', '2026-06-01'));
		$this->assertInvalidRange(fn () => $svc->normalizeSpan('2026-01-01', '2026-04-30')); // >92d
		$this->assertInvalidRange(fn () => $svc->normalizeSpan('1990-01-01', '2100-12-31'));
	}

	public function testEpochWindowStaysPlanningOnly(): void
	{
		$svc = $this->service();
		// Beyond ±bounds rejects on the planning endpoint…
		$this->assertInvalidRange(fn () => $svc->normalizeRange('2000-01-01', '2000-01-31'));
		$this->assertInvalidRange(fn () => $svc->normalizeRange('2030-01-01', '2030-01-31'));
		// …but normalizeSpan (legacy delegate) serves any epoch within 92d.
		[$from, $to] = $svc->normalizeSpan('2024-06-01', '2024-06-30');
		$this->assertSame('2024-06-01', $from->format('Y-m-d'));
		$this->assertSame('2024-06-30', $to->format('Y-m-d'));
	}

	public function testValidRangeRoundTrips(): void
	{
		$svc = $this->service();
		$from = (new \DateTime('today'))->format('Y-m-d');
		$to = (new \DateTime('today +30 days'))->format('Y-m-d');
		[$f, $t] = $svc->normalizeRange($from, $to);
		$this->assertSame($from, $f->format('Y-m-d'));
		$this->assertSame($to, $t->format('Y-m-d'));
		$this->assertSame('23:59:59', $t->format('H:i:s'));
	}
}
