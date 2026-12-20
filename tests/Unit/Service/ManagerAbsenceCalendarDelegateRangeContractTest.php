<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Unit\Service;

use OCA\ArbeitszeitCheck\Db\Absence;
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
 * Momos 2026-12-17 finding 1: the legacy manager#absence-calendar
 * delegate must enforce the same span bound as /api/team-planning/absences —
 * never an unbounded whole-history pull, and the payload stays the
 * whitelisted manager row (no reason/summary leak).
 */
class ManagerAbsenceCalendarDelegateRangeContractTest extends TestCase
{
	private AbsenceMapper $absenceMapper;
	private PermissionService $permissionService;
	private TeamResolverService $teamResolver;
	private IUserManager $userManager;
	private IConfig $config;

	private function service(): TeamPlanningService
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s, array $p = []): string => vsprintf(str_replace('%d', '%s', $s), $p));
		$this->absenceMapper = $this->createMock(AbsenceMapper::class);
		$this->permissionService = $this->createMock(PermissionService::class);
		$this->teamResolver = $this->createMock(TeamResolverService::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->config = $this->createMock(IConfig::class);
		// Real service over mocked deps (OversightScopeService is final).
		$oversight = new OversightScopeService(
			$this->permissionService,
			$this->teamResolver,
			$this->createMock(TeamMapper::class),
			$this->createMock(TeamMemberMapper::class),
			$this->createMock(\OCA\ArbeitszeitCheck\Db\TeamManagerMapper::class),
			$this->userManager,
		);
		return new TeamPlanningService(
			$this->absenceMapper,
			$this->permissionService,
			$this->teamResolver,
			$oversight,
			$this->createMock(TeamMemberMapper::class),
			$this->createMock(TeamMapper::class),
			$this->userManager,
			$this->createMock(IGroupManager::class),
			$this->config,
			$l10n,
		);
	}

	public function testRejectsRangesBeyondPlanningBound(): void
	{
		$svc = $this->service();
		foreach ([
			[new \DateTime('1990-01-01'), new \DateTime('2100-12-31')],
			[new \DateTime('2026-01-01'), new \DateTime('2026-06-01')], // 151d
			[new \DateTime('2026-06-10'), new \DateTime('2026-06-01')], // inverted
		] as [$from, $to]) {
			try {
				$svc->managerRowsFor('manager1', $from, $to);
				$this->fail('expected BusinessRuleException for ' . $from->format('Y-m-d') . '..' . $to->format('Y-m-d'));
			} catch (BusinessRuleException $e) {
				$this->assertSame('invalid_range', $e->getReasonCode());
			}
		}
	}

	public function testInBoundRowsStayWhitelistedManagerShape(): void
	{
		$svc = $this->service();
		$this->permissionService->method('isAdmin')->willReturn(false);
		$this->permissionService->method('canAccessManagerDashboard')->with('manager1')->willReturn(true);
		$this->teamResolver->method('getTeamMemberIds')->with('manager1')->willReturn(['employee1']);
		$this->userManager->method('getDisplayName')->with('employee1')->willReturn('Employee One');

		$absence = new Absence();
		$absence->setId(7);
		$absence->setUserId('employee1');
		$absence->setType(Absence::TYPE_VACATION);
		$absence->setStartDate(new \DateTime('2024-06-01'));
		$absence->setEndDate(new \DateTime('2024-06-05'));
		$absence->setDays(5);
		$absence->setStatus(Absence::STATUS_APPROVED);
		$absence->setReason('private reason must not appear');

		$this->absenceMapper->method('findByUsersAndDateRange')->willReturn([$absence]);

		$rows = $svc->managerRowsFor('manager1', new \DateTime('2024-06-01'), new \DateTime('2024-06-30'));
		$this->assertCount(1, $rows);
		$this->assertSame(7, $rows[0]['id']);
		$this->assertSame('employee1', $rows[0]['userId']);
		$this->assertSame('approved', $rows[0]['status']);
		// Whitelist: no reason/approverComment/summary keys — ever.
		foreach (['reason', 'approverComment', 'summary', 'cancelReason', 'note'] as $banned) {
			$this->assertArrayNotHasKey($banned, $rows[0]);
		}
	}

	public function testEmptyScopeReturnsEmpty(): void
	{
		$svc = $this->service();
		$this->permissionService->method('isAdmin')->willReturn(false);
		$this->permissionService->method('canAccessManagerDashboard')->willReturn(true);
		$this->teamResolver->method('getTeamMemberIds')->willReturn([]);
		$this->assertSame([], $svc->managerRowsFor('manager1', new \DateTime('2024-06-01'), new \DateTime('2024-06-30')));
	}
}
