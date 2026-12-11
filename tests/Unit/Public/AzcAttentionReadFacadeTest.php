<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Unit\Public;

use OCA\ArbeitszeitCheck\Db\AbsenceMapper;
use OCA\ArbeitszeitCheck\Db\TimeEntryMapper;
use OCA\ArbeitszeitCheck\Public\AzcAttentionReadFacade;
use OCA\ArbeitszeitCheck\Service\ExternalStampService;
use OCA\ArbeitszeitCheck\Service\TeamResolverService;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Suite conveyor FM-01 (S1 pilot): actor-scoped, aggregate-only counts.
 */
final class AzcAttentionReadFacadeTest extends TestCase
{
	private function facade(
		ExternalStampService $stamps,
		TimeEntryMapper $timeEntries,
		AbsenceMapper $absences,
		TeamResolverService $teams,
		?IUser $user,
	): AzcAttentionReadFacade {
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($user);
		return new AzcAttentionReadFacade($stamps, $timeEntries, $absences, $teams, $users, $this->createMock(LoggerInterface::class));
	}

	private function quietDeps(): array
	{
		$stamps = $this->createMock(ExternalStampService::class);
		$stamps->method('countPending')->willReturn(0);
		$timeEntries = $this->createMock(TimeEntryMapper::class);
		$timeEntries->method('countPendingApprovalForUsers')->willReturn(0);
		$absences = $this->createMock(AbsenceMapper::class);
		$absences->method('countPendingForUsers')->willReturn(0);
		$teams = $this->createMock(TeamResolverService::class);
		$teams->method('getTeamMemberIds')->willReturn([]);
		return [$stamps, $timeEntries, $absences, $teams];
	}

	public function testUnknownOrEmptyActorGetsNothing(): void
	{
		[$s, $t, $a, $tm] = $this->quietDeps();
		$f = $this->facade($s, $t, $a, $tm, null);
		$this->assertSame([], $f->itemsForActor('ghost'));
		$this->assertSame([], $f->itemsForActor(''));
	}

	public function testZeroPendingEverywhereIsEmpty(): void
	{
		[$s, $t, $a, $tm] = $this->quietDeps();
		$f = $this->facade($s, $t, $a, $tm, $this->createMock(IUser::class));
		$this->assertSame([], $f->itemsForActor('alice'));
	}

	public function testActOnlyAggregatesWithPinnedShape(): void
	{
		$stamps = $this->createMock(ExternalStampService::class);
		$stamps->method('countPending')->with('alice')->willReturn(3);
		$timeEntries = $this->createMock(TimeEntryMapper::class);
		$timeEntries->method('countPendingApprovalForUsers')
			->willReturnCallback(static fn (array $uids): int => $uids === ['alice'] ? 2 : 1);
		$absences = $this->createMock(AbsenceMapper::class);
		$absences->method('countPendingForUsers')->with(['bob', 'carol'])->willReturn(1);
		$teams = $this->createMock(TeamResolverService::class);
		$teams->method('getTeamMemberIds')->with('alice')->willReturn(['bob', 'carol']);

		$f = $this->facade($stamps, $timeEntries, $absences, $teams, $this->createMock(IUser::class));
		$items = $f->itemsForActor('alice');

		$this->assertCount(3, $items);
		// Identifiers/counts only — no row content keys (NN-D allow-list).
		foreach ($items as $item) {
			$this->assertSame(['kind', 'count', 'labelKey', 'severity', 'deepLink', 'viewCount'], array_keys($item));
			$this->assertSame(0, $item['viewCount']);
		}
		$this->assertSame('draft_confirm', $items[0]['kind']);
		$this->assertSame(3, $items[0]['count']);
		$this->assertSame('attention.stamp_suggestions', $items[0]['labelKey']);
		$this->assertSame('arbeitszeitcheck.page.dashboard#azc-ext-stamps', $items[0]['deepLink']);
		$this->assertSame('review_required', $items[1]['kind']);
		$this->assertSame(2, $items[1]['count']);
		// Team approvals aggregate absences (1) + time entries (1) for members only.
		$this->assertSame(2, $items[2]['count']);
		$this->assertSame('attention.team_approvals', $items[2]['labelKey']);
		$this->assertSame('arbeitszeitcheck.manager.dashboard', $items[2]['deepLink']);
	}

	public function testNoTeamNoTeamItemEvenWhenOthersPending(): void
	{
		$stamps = $this->createMock(ExternalStampService::class);
		$stamps->method('countPending')->with('alice')->willReturn(0);
		$timeEntries = $this->createMock(TimeEntryMapper::class);
		$timeEntries->method('countPendingApprovalForUsers')->with(['alice'])->willReturn(0);
		$absences = $this->createMock(AbsenceMapper::class);
		$absences->method('countPendingForUsers')->willReturn(9);
		$teams = $this->createMock(TeamResolverService::class);
		$teams->method('getTeamMemberIds')->with('alice')->willReturn([]);

		$f = $this->facade($stamps, $timeEntries, $absences, $teams, $this->createMock(IUser::class));
		$this->assertSame([], $f->itemsForActor('alice'));
	}

	public function testOneFailingCounterDoesNotDropOtherItems(): void
	{
		$stamps = $this->createMock(ExternalStampService::class);
		$stamps->method('countPending')->willThrowException(new \RuntimeException('db gone'));
		$timeEntries = $this->createMock(TimeEntryMapper::class);
		$timeEntries->method('countPendingApprovalForUsers')->with(['alice'])->willReturn(2);
		$absences = $this->createMock(AbsenceMapper::class);
		$teams = $this->createMock(TeamResolverService::class);
		$teams->method('getTeamMemberIds')->willReturn([]);

		$f = $this->facade($stamps, $timeEntries, $absences, $teams, $this->createMock(IUser::class));
		$items = $f->itemsForActor('alice');
		$this->assertCount(1, $items);
		$this->assertSame('attention.own_corrections', $items[0]['labelKey']);
		$this->assertSame(2, $items[0]['count']);
	}
}
