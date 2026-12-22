<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Unit\Service;

use OCA\ArbeitszeitCheck\Constants;
use OCA\ArbeitszeitCheck\Db\Absence;
use OCA\ArbeitszeitCheck\Db\AbsenceMapper;
use OCA\ArbeitszeitCheck\Db\TeamManagerMapper;
use OCA\ArbeitszeitCheck\Db\TeamMember;
use OCA\ArbeitszeitCheck\Db\TeamMemberMapper;
use OCA\ArbeitszeitCheck\Db\TeamMapper;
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
 * FM-04 payload/scope contract (absence-planning-pack):
 *  - peer payload is a whitelist: no id/userId/reason/summary/days;
 *  - health types stay masked, vacation stays typed;
 *  - manager payload is a whitelist: no reason/approverComment/summary;
 *  - scope is server-resolved (peer groups only, managed teams only);
 *  - planned rows are requested only while the feature flag is on;
 *  - pagination is stable and display names resolve once per uid.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */
class TeamPlanningPayloadScopeTest extends TestCase
{
	private AbsenceMapper $absenceMapper;
	private PermissionService $permissionService;
	private TeamResolverService $teamResolver;
	private TeamMemberMapper $teamMemberMapper;
	private IUserManager $userManager;
	private IGroupManager $groupManager;
	private IConfig $config;

	/** @var array<string, string> */
	private array $appConfig = [];

	protected function setUp(): void
	{
		parent::setUp();
		$this->absenceMapper = $this->createMock(AbsenceMapper::class);
		$this->permissionService = $this->createMock(PermissionService::class);
		$this->teamResolver = $this->createMock(TeamResolverService::class);
		$this->teamMemberMapper = $this->createMock(TeamMemberMapper::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->config = $this->createMock(IConfig::class);
		$this->appConfig = [];
		$this->config->method('getAppValue')->willReturnCallback(
			fn (string $app, string $key, $default = '') => $this->appConfig[$key] ?? $default
		);
	}

	private function service(): TeamPlanningService
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $s, array $p = []): string => $p === [] ? $s : vsprintf(str_replace('%d', '%s', $s), $p)
		);
		$oversight = new OversightScopeService(
			$this->permissionService,
			$this->teamResolver,
			$this->createMock(TeamMapper::class),
			$this->teamMemberMapper,
			$this->createMock(TeamManagerMapper::class),
			$this->userManager,
		);
		return new TeamPlanningService(
			$this->absenceMapper,
			$this->permissionService,
			$this->teamResolver,
			$oversight,
			$this->teamMemberMapper,
			$this->createMock(TeamMapper::class),
			$this->userManager,
			$this->groupManager,
			$this->config,
			$l10n,
		);
	}

	private function absence(int $id, string $uid, string $type, string $status, string $start = '2026-08-03', string $end = '2026-08-07'): Absence
	{
		$a = new Absence();
		$a->setId($id);
		$a->setUserId($uid);
		$a->setType($type);
		$a->setStatus($status);
		$a->setStartDate(new \DateTime($start));
		$a->setEndDate(new \DateTime($end));
		$a->setDays(5);
		$a->setReason('private reason must never leave owner/manager');
		return $a;
	}

	/** @param list<string> $uids */
	private function asManager(array $uids): void
	{
		$this->permissionService->method('isAdmin')->willReturn(false);
		$this->permissionService->method('canAccessManagerDashboard')->with('manager1')->willReturn(true);
		$this->teamResolver->method('getTeamMemberIds')->with('manager1')->willReturn($uids);
	}

	private function asPeer(string $uid, string $visibility = 'typed'): void
	{
		$this->appConfig[Constants::CONFIG_TEAM_ABSENCE_PEER_VISIBILITY] = $visibility;
		$this->permissionService->method('isAdmin')->willReturn(false);
		$this->permissionService->method('canAccessManagerDashboard')->willReturn(false);
		$this->teamResolver->method('useAppTeams')->willReturn(true);
	}

	public function testPeerPayloadWhitelistAndHealthMasking(): void
	{
		$this->asPeer('peer1');
		$membership = new TeamMember();
		$membership->setTeamId(4);
		$membership->setUserId('peer1');
		$this->teamMemberMapper->method('findByUserId')->with('peer1')->willReturn([$membership]);
		$this->teamMemberMapper->method('getMemberUserIdsByTeamIds')->with([4])->willReturn(['peer1', 'peer2']);
		$this->userManager->method('getDisplayName')->willReturnCallback(static fn (string $uid): string => $uid === 'peer2' ? 'Peer Two' : 'Peer One');

		$sick = $this->absence(1, 'peer2', Absence::TYPE_SICK_LEAVE, Absence::STATUS_APPROVED);
		$vacation = $this->absence(2, 'peer2', Absence::TYPE_VACATION, Absence::STATUS_PENDING);
		$this->absenceMapper->expects($this->once())
			->method('findByUsersAndDateRange')
			->with(
				['peer1', 'peer2'],
				$this->isInstanceOf(\DateTimeInterface::class),
				$this->isInstanceOf(\DateTimeInterface::class),
				[Absence::STATUS_APPROVED, Absence::STATUS_PENDING, Absence::STATUS_SUBSTITUTE_PENDING],
			)
			->willReturn([$sick, $vacation]);

		$out = $this->service()->query('peer1', new \DateTime('2026-08-01'), new \DateTime('2026-08-31'));
		$this->assertSame(TeamPlanningService::SCOPE_PEER, $out['scope']);
		$this->assertSame('typed', $out['peerVisibility']);
		$this->assertCount(2, $out['absences']);

		$expectedKeys = ['displayName', 'startDate', 'endDate', 'statusClass', 'typeLabel'];
		foreach ($out['absences'] as $row) {
			$this->assertSame($expectedKeys, array_keys($row), 'peer payload must be exactly the whitelist');
		}
		$this->assertSame('Absence', $out['absences'][0]['typeLabel'], 'health type must stay masked');
		$this->assertSame('Vacation', $out['absences'][1]['typeLabel'], 'non-health type stays typed');
		$this->assertSame('pending', $out['absences'][1]['statusClass']);
	}

	public function testPeerBusyModeDegradesEveryTypeToGenericLabel(): void
	{
		$this->asPeer('peer1', 'busy');
		$this->teamMemberMapper->method('findByUserId')->willReturn([$this->membership(4, 'peer1')]);
		$this->teamMemberMapper->method('getMemberUserIdsByTeamIds')->willReturn(['peer1']);
		$this->userManager->method('getDisplayName')->willReturn('Peer One');
		$this->absenceMapper->method('findByUsersAndDateRange')->willReturn([
			$this->absence(2, 'peer1', Absence::TYPE_VACATION, Absence::STATUS_APPROVED),
		]);

		$out = $this->service()->query('peer1', new \DateTime('2026-08-01'), new \DateTime('2026-08-31'));
		$this->assertSame('Absence', $out['absences'][0]['typeLabel']);
	}

	public function testPeerVisibilityOffIsACleanRefusal(): void
	{
		$this->asPeer('peer1', 'off');
		try {
			$this->service()->query('peer1', new \DateTime('2026-08-01'), new \DateTime('2026-08-31'));
			$this->fail('expected peer_visibility_disabled');
		} catch (BusinessRuleException $e) {
			$this->assertSame('peer_visibility_disabled', $e->getReasonCode());
		}
	}

	public function testPeerWithoutGroupsGetsEmptyScopeNotAnError(): void
	{
		$this->asPeer('peer1');
		$this->teamMemberMapper->method('findByUserId')->willReturn([]);
		$out = $this->service()->query('peer1', new \DateTime('2026-08-01'), new \DateTime('2026-08-31'));
		$this->assertSame(TeamPlanningService::SCOPE_NONE, $out['scope']);
		$this->assertSame([], $out['absences']);
	}

	public function testManagerPayloadWhitelistAndScopeIsolation(): void
	{
		$this->asManager(['employee1']);
		$this->userManager->method('getDisplayName')->with('employee1')->willReturn('Employee One');
		$this->absenceMapper->expects($this->once())
			->method('findByUsersAndDateRange')
			->with(
				['employee1'],
				$this->isInstanceOf(\DateTimeInterface::class),
				$this->isInstanceOf(\DateTimeInterface::class),
				[Absence::STATUS_APPROVED, Absence::STATUS_PENDING, Absence::STATUS_SUBSTITUTE_PENDING, Absence::STATUS_SUBSTITUTE_DECLINED],
			)
			->willReturn([$this->absence(7, 'employee1', Absence::TYPE_VACATION, Absence::STATUS_APPROVED)]);

		$out = $this->service()->query('manager1', new \DateTime('2026-08-01'), new \DateTime('2026-08-31'));
		$this->assertSame(TeamPlanningService::SCOPE_MANAGER, $out['scope']);
		$this->assertSame(
			['id', 'userId', 'displayName', 'type', 'typeLabel', 'startDate', 'endDate', 'days', 'status', 'statusClass'],
			array_keys($out['absences'][0]),
			'manager payload must be exactly the whitelist'
		);
		foreach (['reason', 'approverComment', 'cancelReason', 'summary', 'note'] as $banned) {
			$this->assertArrayNotHasKey($banned, $out['absences'][0]);
		}
	}

	public function testPlannedRowsAreRequestedOnlyWhileFlagIsOn(): void
	{
		$this->asManager(['employee1']);
		$this->userManager->method('getDisplayName')->willReturn('Employee One');
		$captured = [];
		$this->absenceMapper->method('findByUsersAndDateRange')->willReturnCallback(
			static function ($uids, $from, $to, $statuses) use (&$captured): array {
				$captured[] = $statuses;
				return [];
			}
		);
		$svc = $this->service();
		$svc->query('manager1', new \DateTime('2026-08-01'), new \DateTime('2026-08-31'));
		$this->appConfig[Constants::CONFIG_PLANNED_ABSENCES_ENABLED] = '1';
		$svc->query('manager1', new \DateTime('2026-08-01'), new \DateTime('2026-08-31'));

		$this->assertNotContains(Absence::STATUS_PLANNED, $captured[0]);
		$this->assertContains(Absence::STATUS_PLANNED, $captured[1]);
	}

	public function testPaginationIsStableAndComplete(): void
	{
		$this->asManager(['employee1']);
		$this->userManager->method('getDisplayName')->willReturn('Employee One');
		$rows = [];
		for ($i = 1; $i <= 201; $i++) {
			$rows[] = $this->absence($i, 'employee1', Absence::TYPE_VACATION, Absence::STATUS_APPROVED, sprintf('2026-08-%02d', ($i % 28) + 1));
		}
		$this->absenceMapper->method('findByUsersAndDateRange')->willReturn($rows);
		$svc = $this->service();

		$page1 = $svc->query('manager1', new \DateTime('2026-08-01'), new \DateTime('2026-08-31'), 1);
		$page2 = $svc->query('manager1', new \DateTime('2026-08-01'), new \DateTime('2026-08-31'), 2);
		$this->assertCount(TeamPlanningService::PAGE_SIZE, $page1['absences']);
		$this->assertTrue($page1['hasMore']);
		$this->assertCount(1, $page2['absences']);
		$this->assertFalse($page2['hasMore']);
		$ids = array_merge(array_column($page1['absences'], 'id'), array_column($page2['absences'], 'id'));
		$this->assertCount(201, array_unique($ids), 'pages must not overlap or drop rows');
	}

	public function testDisplayNamesResolveOncePerUser(): void
	{
		$this->asManager(['employee1', 'employee2']);
		$this->userManager->expects($this->exactly(2))
			->method('getDisplayName')
			->willReturnCallback(static fn (string $uid): string => $uid);
		$this->absenceMapper->method('findByUsersAndDateRange')->willReturn([
			$this->absence(1, 'employee1', Absence::TYPE_VACATION, Absence::STATUS_APPROVED),
			$this->absence(2, 'employee1', Absence::TYPE_SICK_LEAVE, Absence::STATUS_APPROVED),
			$this->absence(3, 'employee2', Absence::TYPE_VACATION, Absence::STATUS_PENDING),
		]);
		$this->service()->query('manager1', new \DateTime('2026-08-01'), new \DateTime('2026-08-31'));
	}

	private function membership(int $teamId, string $uid): TeamMember
	{
		$m = new TeamMember();
		$m->setTeamId($teamId);
		$m->setUserId($uid);
		return $m;
	}
}
