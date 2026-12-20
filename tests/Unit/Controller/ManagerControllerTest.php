<?php

declare(strict_types=1);

/**
 * Unit tests for ManagerController
 *
 * @copyright Copyright (c) 2024, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\Controller;

use OCA\ArbeitszeitCheck\Constants;
use OCA\ArbeitszeitCheck\Controller\ManagerController;
use OCA\ArbeitszeitCheck\Db\Absence;
use OCA\ArbeitszeitCheck\Db\AbsenceMapper;
use OCA\ArbeitszeitCheck\Db\AuditLogMapper;
use OCA\ArbeitszeitCheck\Db\TeamManagerMapper;
use OCA\ArbeitszeitCheck\Db\TeamMapper;
use OCA\ArbeitszeitCheck\Db\TimeEntry;
use OCA\ArbeitszeitCheck\Db\TimeEntryMapper;
use OCA\ArbeitszeitCheck\Service\AbsenceService;
use OCA\ArbeitszeitCheck\Service\ComplianceService;
use OCA\ArbeitszeitCheck\Service\CSPService;
use OCA\ArbeitszeitCheck\Service\NotificationService;
use OCA\ArbeitszeitCheck\Service\OvertimeService;
use OCA\ArbeitszeitCheck\Service\PermissionService;
use OCA\ArbeitszeitCheck\Service\TeamResolverService;
use OCA\ArbeitszeitCheck\Service\TimeTrackingService;
use OCA\ArbeitszeitCheck\Service\TimeZoneService;
use OCA\ArbeitszeitCheck\Service\TimeEntryCorrectionService;
use OCA\ArbeitszeitCheck\Service\MonthClosureGuard;
use OCA\ArbeitszeitCheck\Service\MonthClosureService;
use OCA\ArbeitszeitCheck\Service\NavigationFlagsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IGroup;
use OCP\IConfig;
use OCP\IDateTimeZone;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Class ManagerControllerTest
 */
class ManagerControllerTest extends TestCase
{
	private bool $isAdminAccess = false;
	private bool $canAccessManagerDashboard = true;

	/** @var array<string,bool> uid => true when the account must look deleted */
	private array $missingUsers = [];

	/** @var array<string,bool> uid => true when the account is disabled */
	private array $disabledUsers = [];

	/** @var \OCA\ArbeitszeitCheck\Db\TeamMemberMapper|\PHPUnit\Framework\MockObject\MockObject */
	private $teamMemberMapper;

	/** @var \OCA\ArbeitszeitCheck\Service\OversightScopeService */
	private $oversightScopeService;

	/** @var \OCA\ArbeitszeitCheck\Db\ComplianceViolationMapper|\PHPUnit\Framework\MockObject\MockObject */
	private $complianceViolationMapper;

	/** @var ManagerController */
	private $controller;

	/** @var AbsenceService|\PHPUnit\Framework\MockObject\MockObject */
	private $absenceService;

	/** @var TimeTrackingService|\PHPUnit\Framework\MockObject\MockObject */
	private $timeTrackingService;

	/** @var ComplianceService|\PHPUnit\Framework\MockObject\MockObject */
	private $complianceService;

	/** @var AbsenceMapper|\PHPUnit\Framework\MockObject\MockObject */
	private $absenceMapper;

	/** @var IUserSession|\PHPUnit\Framework\MockObject\MockObject */
	private $userSession;

	/** @var PermissionService|\PHPUnit\Framework\MockObject\MockObject */
	private $permissionService;

	/** @var IUserManager|\PHPUnit\Framework\MockObject\MockObject */
	private $userManager;

	/** @var IRequest|\PHPUnit\Framework\MockObject\MockObject */
	private $request;

	/** @var TeamResolverService|\PHPUnit\Framework\MockObject\MockObject */
	private $teamResolver;

	/** @var CSPService|\PHPUnit\Framework\MockObject\MockObject */
	private $cspService;

	/** @var IL10N|\PHPUnit\Framework\MockObject\MockObject */
	private $l10n;

	/** @var TeamMapper|\PHPUnit\Framework\MockObject\MockObject */
	private $teamMapper;

	/** @var TeamManagerMapper|\PHPUnit\Framework\MockObject\MockObject */
	private $teamManagerMapper;

	/** @var OvertimeService|\PHPUnit\Framework\MockObject\MockObject */
	private $overtimeService;

	/** @var AuditLogMapper|\PHPUnit\Framework\MockObject\MockObject */
	private $auditLogMapper;

	/** @var NotificationService|\PHPUnit\Framework\MockObject\MockObject */
	private $notificationService;

	/** @var TimeEntryMapper|\PHPUnit\Framework\MockObject\MockObject */
	private $timeEntryMapper;

	/** @var IURLGenerator|\PHPUnit\Framework\MockObject\MockObject */
	private $urlGenerator;

	/** @var IConfig|\PHPUnit\Framework\MockObject\MockObject */
	private $config;

	/** @var MonthClosureGuard|\PHPUnit\Framework\MockObject\MockObject */
	private $monthClosureGuard;

	/** @var MonthClosureService|\PHPUnit\Framework\MockObject\MockObject */
	private $monthClosureService;

	/** @var TimeEntryCorrectionService|\PHPUnit\Framework\MockObject\MockObject */
	private $correctionService;

	/** @var \OCA\ArbeitszeitCheck\Service\OvertimeDisplayService|\PHPUnit\Framework\MockObject\MockObject */
	private $overtimeDisplayService;

	/** @var TimeZoneService */
	private $timeZoneService;

	/** @var \OCA\ArbeitszeitCheck\Service\LocaleFormatService|\PHPUnit\Framework\MockObject\MockObject */
	private $localeFormatService;

	protected function setUp(): void
	{
		parent::setUp();

		$this->absenceService = $this->createMock(AbsenceService::class);
		$this->timeTrackingService = $this->createMock(TimeTrackingService::class);
		$this->complianceService = $this->createMock(ComplianceService::class);
		$this->absenceMapper = $this->createMock(AbsenceMapper::class);
		$this->teamResolver = $this->createMock(TeamResolverService::class);
		$this->permissionService = $this->createMock(PermissionService::class);
		$this->teamMapper = $this->createMock(TeamMapper::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->cspService = $this->createMock(CSPService::class);
		$this->cspService->method('applyPolicyWithNonce')->willReturnCallback(static fn ($response) => $response);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnCallback(fn ($s) => $s);
		$this->request = $this->createMock(IRequest::class);
		$this->teamManagerMapper = $this->createMock(TeamManagerMapper::class);
		$this->teamMemberMapper = $this->createMock(\OCA\ArbeitszeitCheck\Db\TeamMemberMapper::class);
		$this->complianceViolationMapper = $this->createMock(\OCA\ArbeitszeitCheck\Db\ComplianceViolationMapper::class);
		// Oversight scope checks uid existence/enabled state via
		// userManager->get(). Default: every uid resolves to an enabled
		// account — tests mark deleted/disabled uids via the maps.
		$this->userManager->method('get')->willReturnCallback(function (string $uid): ?IUser {
			if ($uid === '' || isset($this->missingUsers[$uid])) {
				return null;
			}
			$stub = $this->createMock(IUser::class);
			$stub->method('getUID')->willReturn($uid);
			$stub->method('isEnabled')->willReturn(!isset($this->disabledUsers[$uid]));
			$stub->method('getDisplayName')->willReturn($uid);
			return $stub;
		});
		// The real scope service (final class — not mockable) wired to the
		// same mocks exercises the production delegation path end-to-end.
		$this->oversightScopeService = new \OCA\ArbeitszeitCheck\Service\OversightScopeService(
			$this->permissionService,
			$this->teamResolver,
			$this->teamMapper,
			$this->teamMemberMapper,
			$this->teamManagerMapper,
			$this->userManager,
		);
		$this->overtimeService = $this->createMock(OvertimeService::class);
		$this->overtimeDisplayService = $this->createMock(\OCA\ArbeitszeitCheck\Service\OvertimeDisplayService::class);
		$this->auditLogMapper = $this->createMock(AuditLogMapper::class);
		$this->notificationService = $this->createMock(NotificationService::class);
		$this->timeEntryMapper = $this->createMock(TimeEntryMapper::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->config = $this->createMock(IConfig::class);

		$this->teamPlanningService = new \OCA\ArbeitszeitCheck\Service\TeamPlanningService(
			$this->absenceMapper,
			$this->permissionService,
			$this->teamResolver,
			$this->oversightScopeService,
			$this->teamMemberMapper,
			$this->teamMapper,
			$this->userManager,
			$this->createMock(\OCP\IGroupManager::class),
			$this->config,
			$this->l10n,
		);
		$this->permissionService->method('canAccessManagerDashboard')
			->willReturnCallback(function (string $userId): bool {
				return $this->canAccessManagerDashboard;
			});
		$this->permissionService->method('isAdmin')
			->willReturnCallback(function (string $userId): bool {
				return $this->isAdminAccess;
			});
		$this->monthClosureGuard = $this->createMock(MonthClosureGuard::class);
		$this->monthClosureService = $this->createMock(MonthClosureService::class);
		$this->correctionService = $this->createMock(TimeEntryCorrectionService::class);
		$this->correctionService->method('reject')->willReturnCallback(static function (TimeEntry $entry): TimeEntry {
			$entry->setStatus(TimeEntry::STATUS_COMPLETED);
			return $entry;
		});
		$this->correctionService->method('approve')->willReturnCallback(static function (TimeEntry $entry): TimeEntry {
			$justificationData = json_decode($entry->getJustification() ?? '{}', true);
			$proposal = is_array($justificationData) ? ($justificationData['proposed'] ?? []) : [];
			if (isset($proposal['endTime'])) {
				$entry->setEndTime(new \DateTime((string)$proposal['endTime']));
			}
			$entry->setStatus(TimeEntry::STATUS_COMPLETED);
			return $entry;
		});

		// Build a real TimeZoneService so its contract (storage-TZ wall clock,
		// display-TZ formatting, day windows) is exercised end-to-end.
		$tzConfig = $this->createMock(IConfig::class);
		$tzConfig->method('getAppValue')->willReturnCallback(static fn ($app, $key, $default) => match ($key) {
			'app_timezone' => 'Europe/Berlin',
			default => $default,
		});
		$tzDateTime = $this->createMock(IDateTimeZone::class);
		$tzDateTime->method('getTimeZone')->willReturn(new \DateTimeZone('Europe/Berlin'));
		$tzUserSession = $this->createMock(IUserSession::class);
		$tzUserSession->method('getUser')->willReturn(null);
		$this->timeZoneService = new TimeZoneService($tzConfig, $tzDateTime, $tzUserSession, new NullLogger());
		$localeFormat = $this->createMock(\OCA\ArbeitszeitCheck\Service\LocaleFormatService::class);
		$this->localeFormatService = $localeFormat;
		$localeFormat->method('clientHints')->willReturn([
			'locale' => 'en-US',
			'htmlLang' => 'en-US',
			'timezone' => 'Europe/Berlin',
		]);

		$this->controller = new ManagerController(
			'arbeitszeitcheck',
			$this->request,
			$this->absenceService,
			$this->timeTrackingService,
			$this->complianceService,
			$this->absenceMapper,
			$this->teamResolver,
			$this->permissionService,
			$this->teamMapper,
			$this->userSession,
			$this->userManager,
			$this->cspService,
			$this->l10n,
			$this->teamManagerMapper,
			$this->overtimeService,
			$this->overtimeDisplayService,
			$this->createMock(\OCA\ArbeitszeitCheck\Service\OvertimeBankService::class),
			$this->createMock(\OCA\ArbeitszeitCheck\Service\OvertimeTrafficLightService::class),
			$this->auditLogMapper,
			$this->notificationService,
			$this->timeEntryMapper,
			$this->urlGenerator,
			$this->config,
			$this->monthClosureGuard,
			$this->monthClosureService,
			$this->timeZoneService,
			$this->correctionService,
			$this->createMock(\OCA\ArbeitszeitCheck\Service\ProjectCheckIntegrationService::class),
			$localeFormat,
			new NavigationFlagsService(
				$this->absenceMapper,
				$this->permissionService,
				$this->config
			),
			null,
			$this->oversightScopeService,
			$this->complianceViolationMapper,
			$this->teamPlanningService,
		);
	}

	/**
	 * Test dashboard returns template when user has team or is admin
	 */
	public function testDashboardReturnsTemplate(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$employee = $this->createMock(IUser::class);
		$employee->method('getDisplayName')->willReturn('Employee One');
		$this->userSession->method('getUser')->willReturn($user);
		$this->permissionService->method('canAccessManagerDashboard')->with('manager1')->willReturn(true);
		$this->teamResolver->method('getTeamMemberIds')->with('manager1')->willReturn(['employee1']);
		$this->userManager->method('get')->with('employee1')->willReturn($employee);
		$this->timeTrackingService->method('getTodayHours')->willReturn(0.0);
		$this->timeTrackingService->method('getStatus')->willReturn(['status' => 'clocked_out']);
		$this->absenceService->method('getAbsencesByUser')->willReturn([]);

		$response = $this->controller->dashboard();

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertEquals('arbeitszeitcheck', $response->getApp());
		$this->assertEquals('manager-dashboard', $response->getTemplateName());
	}

	/**
	 * Test dashboard redirects non-managers (no team, not admin)
	 */
	public function testDashboardRedirectsNonManagers(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('employee1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->canAccessManagerDashboard = false;

		$response = $this->controller->dashboard();

		$this->assertInstanceOf(\OCP\AppFramework\Http\RedirectResponse::class, $response);
	}

	/**
	 * Test getTeamOverview returns team members
	 */
	public function testGetTeamOverviewReturnsTeamMembers(): void
	{
		$managerId = 'manager1';
		$teamMemberId = 'employee1';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$teamMember = $this->createMock(IUser::class);
		$teamMember->method('getUID')->willReturn($teamMemberId);

		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$teamMember]);

		$this->userSession->method('getUser')->willReturn($user);
		$this->teamResolver->method('getTeamMemberIds')->with($managerId)->willReturn([$teamMemberId]);
		$this->userManager->method('get')->with($teamMemberId)->willReturn($teamMember);
		$this->userManager->method('getDisplayName')->with($teamMemberId)->willReturn('Employee One');

		$this->timeTrackingService->method('getWorkingHoursForUsersInPeriod')
			->willReturn([$teamMemberId => 8.0]);
		// Batched paths cover the whole page — per-row fallbacks must not fire.
		$this->timeTrackingService->expects($this->never())->method('getTodayHours');
		$this->timeTrackingService->method('getStatus')->willReturn(['status' => 'clocked_out']);

		$this->absenceMapper->method('countPendingApprovalByUser')
			->willReturn([]);
		$this->absenceService->expects($this->never())->method('getAbsencesByUser');

		$this->complianceService->method('getComplianceStatusForUsers')
			->willReturn([$teamMemberId => ['compliant' => true]]);

		$this->overtimeService->expects($this->once())
			->method('calculateOvertime')
			->with(
				$teamMemberId,
				$this->callback(static function (\DateTime $start): bool {
					return $start->format('w') === '0' && $start->format('H:i:s') === '00:00:00';
				}),
				$this->callback(static function (\DateTime $end): bool {
					// Inclusive week end: Saturday midnight of the same displayed
					// week. Passing the DB-exclusive Sunday bound would leak one day.
					return $end->format('w') === '6' && $end->format('H:i:s') === '00:00:00';
				})
			)
			->willReturn([
				'total_hours_worked' => 40.0,
				'overtime_hours' => 0.0,
			]);
		$this->overtimeService->method('getDailyOvertime')->willReturn([
			'overtime_hours' => 0.0
		]);

		$response = $this->controller->getTeamOverview();
		$data = $response->getData();

		$this->assertTrue($data['success'], json_encode($data));
		$this->assertArrayHasKey('teamMembers', $data);
	}

	/**
	 * Test getTeamOverview returns empty when no team members
	 */
	public function testGetTeamOverviewReturnsEmptyWhenNoTeamMembers(): void
	{
		$managerId = 'manager1';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$this->userSession->method('getUser')->willReturn($user);
		$this->teamResolver->method('getTeamMemberIds')->with($managerId)->willReturn([]);

		$response = $this->controller->getTeamOverview();
		$data = $response->getData();

		$this->assertTrue($data['success'], json_encode($data));
		$this->assertEmpty($data['teamMembers']);
		$this->assertEquals(0, $data['total']);
	}

	/**
	 * Test getPendingApprovals returns absences and time entries
	 */
	public function testGetPendingApprovalsReturnsBothTypes(): void
	{
		$managerId = 'manager1';
		$teamMemberId = 'employee1';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$teamMember = $this->createMock(IUser::class);
		$teamMember->method('getUID')->willReturn($teamMemberId);

		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$teamMember]);

		$this->userSession->method('getUser')->willReturn($user);
		$this->teamResolver->method('getTeamMemberIds')->with($managerId)->willReturn([$teamMemberId]);
		$this->userManager->method('getDisplayName')->willReturn('Employee One');

		$absence = new Absence();
		$absence->setId(1);
		$absence->setUserId($teamMemberId);
		$absence->setType(Absence::TYPE_VACATION);
		$absence->setStartDate(new \DateTime('2024-06-01'));
		$absence->setEndDate(new \DateTime('2024-06-05'));
		$absence->setStatus(Absence::STATUS_PENDING);
		$absence->setCreatedAt(new \DateTime());
		$absence->setUpdatedAt(new \DateTime());

		$this->absenceMapper->method('findPendingForUsers')
			->willReturn([$absence]);

		$timeEntry = new TimeEntry();
		$timeEntry->setId(1);
		$timeEntry->setUserId($teamMemberId);
		$timeEntry->setStartTime(new \DateTime('2024-01-15 09:00:00'));
		$timeEntry->setEndTime(new \DateTime('2024-01-15 17:00:00'));
		$timeEntry->setBreakStartTime(null);
		$timeEntry->setBreakEndTime(null);
		$timeEntry->setBreaks(null);
		$timeEntry->setDescription('Work');
		$timeEntry->setStatus(TimeEntry::STATUS_PENDING_APPROVAL);
		$timeEntry->setIsManualEntry(false);
		$timeEntry->setJustification(json_encode([
			'justification' => 'Correction needed',
			'original' => [],
			'proposed' => [],
			'requested_at' => '2024-01-15T10:00:00Z'
		]));
		$timeEntry->setCreatedAt(new \DateTime());
		$timeEntry->setUpdatedAt(new \DateTime());

		$this->timeEntryMapper->method('findPendingApprovalForUsers')
			->willReturn([$timeEntry]);

		$response = $this->controller->getPendingApprovals();
		$data = $response->getData();

		$this->assertTrue($data['success']);
		$this->assertArrayHasKey('pendingApprovals', $data);
		$timeEntryRows = array_values(array_filter(
			$data['pendingApprovals'],
			static fn(array $row): bool => ($row['type'] ?? '') === 'time_entry'
		));
		$this->assertCount(1, $timeEntryRows);
		$this->assertSame('correction', $timeEntryRows[0]['summary']['requestType']);
		$this->assertSame('Correction needed', $timeEntryRows[0]['summary']['justification']);
		$this->assertArrayHasKey('date', $timeEntryRows[0]['summary']);
		$this->assertArrayHasKey('startTime', $timeEntryRows[0]['summary']);
		$this->assertArrayHasKey('endTime', $timeEntryRows[0]['summary']);
	}

	/**
	 * Manual create pending approvals expose requestType=manual_create inside summary.
	 */
	public function testGetPendingApprovalsExposesManualCreateRequestType(): void
	{
		$managerId = 'manager1';
		$teamMemberId = 'employee1';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$this->userSession->method('getUser')->willReturn($user);
		$this->teamResolver->method('getTeamMemberIds')->with($managerId)->willReturn([$teamMemberId]);
		$this->userManager->method('getDisplayName')->willReturn('Iban Sesma');

		$this->absenceMapper->method('findPendingForUsers')->willReturn([]);

		$timeEntry = new TimeEntry();
		$timeEntry->setId(8);
		$timeEntry->setUserId($teamMemberId);
		$timeEntry->setStartTime(new \DateTime('2026-09-17 09:00:00'));
		$timeEntry->setEndTime(new \DateTime('2026-09-17 14:00:00'));
		$timeEntry->setBreakStartTime(null);
		$timeEntry->setBreakEndTime(null);
		$timeEntry->setBreaks(null);
		$timeEntry->setDescription('');
		$timeEntry->setStatus(TimeEntry::STATUS_PENDING_APPROVAL);
		$timeEntry->setIsManualEntry(true);
		$timeEntry->setJustification(json_encode([
			'type' => 'manual_create',
			'justification' => 'estoy probando',
			'proposed' => [
				'startTime' => '2026-09-17T09:00:00+02:00',
				'endTime' => '2026-09-17T14:00:00+02:00',
				'description' => '',
			],
			'requested_at' => '2026-09-18T06:14:19+00:00',
		]));
		$timeEntry->setCreatedAt(new \DateTime('2026-09-18T06:14:19+00:00'));
		$timeEntry->setUpdatedAt(new \DateTime('2026-09-18T06:14:19+00:00'));

		$this->timeEntryMapper->method('findPendingApprovalForUsers')
			->willReturn([$timeEntry]);

		$response = $this->controller->getPendingApprovals('time_entry');
		$data = $response->getData();

		$this->assertTrue($data['success']);
		$this->assertCount(1, $data['pendingApprovals']);
		$row = $data['pendingApprovals'][0];
		$this->assertSame('time_entry', $row['type']);
		$this->assertSame('manual_create', $row['summary']['requestType']);
		$this->assertSame('estoy probando', $row['summary']['justification']);
		$this->assertSame([], $row['summary']['original']);
		$this->assertIsArray($row['summary']['proposed']);
	}

	/**
	 * Test getPendingApprovals filters by type
	 */
	public function testGetPendingApprovalsFiltersByType(): void
	{
		$managerId = 'manager1';
		$teamMemberId = 'employee1';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$teamMember = $this->createMock(IUser::class);
		$teamMember->method('getUID')->willReturn($teamMemberId);

		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$teamMember]);

		$this->userSession->method('getUser')->willReturn($user);
		$this->userManager->method('get')->with($managerId)->willReturn($user);
		$this->teamResolver->method('getTeamMemberIds')->with($managerId)->willReturn([$teamMemberId]);
		$this->userManager->method('getDisplayName')->willReturn('Employee One');

		$absence = new Absence();
		$absence->setId(1);
		$absence->setUserId($teamMemberId);
		$absence->setType(Absence::TYPE_VACATION);
		$absence->setStartDate(new \DateTime('2024-06-01'));
		$absence->setEndDate(new \DateTime('2024-06-05'));
		$absence->setStatus(Absence::STATUS_PENDING);
		$absence->setCreatedAt(new \DateTime());
		$absence->setUpdatedAt(new \DateTime());

		$this->absenceMapper->expects($this->once())
			->method('findPendingForUsers')
			->willReturn([$absence]);

		$response = $this->controller->getPendingApprovals('absence');
		$data = $response->getData();

		$this->assertTrue($data['success']);
		$this->assertCount(1, $data['pendingApprovals']);
		$this->assertEquals('absence', $data['pendingApprovals'][0]['type']);
	}

	/**
	 * Test getTeamCompliance returns compliance overview
	 */
	public function testGetTeamComplianceReturnsOverview(): void
	{
		$managerId = 'manager1';
		$teamMemberId = 'employee1';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$teamMember = $this->createMock(IUser::class);
		$teamMember->method('getUID')->willReturn($teamMemberId);

		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$teamMember]);

		$this->userSession->method('getUser')->willReturn($user);
		$this->userManager->method('get')->with($managerId)->willReturn($user);
		$this->teamResolver->method('getTeamMemberIds')->with($managerId)->willReturn([$teamMemberId]);

		$this->complianceService->method('getComplianceStatusForUsers')
			->willReturn([
				$teamMemberId => [
					'compliant' => true,
					'critical_violations' => 0,
					'warning_violations' => 0,
					'violation_count' => 0,
					'score' => 100,
				],
			]);
		// The batched map covers every scoped uid — a per-user fallback call
		// here would mean the N+1 regression is back.
		$this->complianceService->expects($this->never())->method('getComplianceStatus');
		$this->userManager->method('getDisplayName')->with($teamMemberId)->willReturn('Employee One');
		$this->urlGenerator->method('linkToRoute')
			->with('arbeitszeitcheck.compliance.violations', ['userId' => $teamMemberId])
			->willReturn('/apps/arbeitszeitcheck/compliance/violations?userId=employee1');

		$response = $this->controller->getTeamCompliance();
		$data = $response->getData();

		$this->assertTrue($data['success']);
		$this->assertArrayHasKey('compliance', $data);
		$this->assertEquals(1, $data['compliance']['totalMembers']);
		$this->assertEquals(1, $data['compliance']['compliantMembers']);
		$this->assertArrayHasKey('members', $data['compliance']);
		$this->assertCount(1, $data['compliance']['members']);
		$this->assertEquals('employee1', $data['compliance']['members'][0]['userId']);
		$this->assertEquals('compliant', $data['compliance']['members'][0]['bucket']);
		$this->assertArrayHasKey('violationsUrl', $data['compliance']['members'][0]);
	}

	/**
	 * Test getTeamHoursSummary returns hours summary
	 */
	public function testGetTeamHoursSummaryReturnsSummary(): void
	{
		$managerId = 'manager1';
		$teamMemberId = 'employee1';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$teamMember = $this->createMock(IUser::class);
		$teamMember->method('getUID')->willReturn($teamMemberId);

		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$teamMember]);

		$this->userSession->method('getUser')->willReturn($user);
		$this->userManager->method('get')->with($managerId)->willReturn($user);
		$this->teamResolver->method('getTeamMemberIds')->with($managerId)->willReturn([$teamMemberId]);
		$this->userManager->method('getDisplayName')->willReturn('Employee One');

		$this->timeTrackingService->method('getWorkingHoursForUsersInPeriod')->willReturn([$teamMemberId => 8.0]);
		$this->timeTrackingService->expects($this->never())->method('getTodayHours');
		$this->timeTrackingService->expects($this->never())->method('getWorkingHoursForPeriod');
		$this->overtimeService->method('getDailyOvertime')->willReturn(['overtime_hours' => 0.0]);

		$response = $this->controller->getTeamHoursSummary('today');
		$data = $response->getData();

		$this->assertTrue($data['success']);
		$this->assertArrayHasKey('summary', $data);
		$this->assertEquals(8.0, $data['summary']['totalHours']);
		$this->assertEquals(8.0, $data['summary']['averageHours']);
	}

	/**
	 * Test approveAbsence returns 409 already_decided when absence is no longer pending
	 */
	public function testApproveAbsenceReturnsConflictWhenAlreadyDecided(): void
	{
		$managerId = 'manager1';
		$employeeId = 'employee1';
		$absenceId = 1;
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$this->userSession->method('getUser')->willReturn($user);

		$absence = new Absence();
		$absence->setId($absenceId);
		$absence->setUserId($employeeId);
		$absence->setType(Absence::TYPE_VACATION);
		$absence->setStartDate(new \DateTime('2024-01-01'));
		$absence->setEndDate(new \DateTime('2024-01-02'));
		$absence->setStatus(Absence::STATUS_APPROVED);
		$absence->setCreatedAt(new \DateTime());
		$absence->setUpdatedAt(new \DateTime());

		$this->absenceMapper->expects($this->once())
			->method('find')
			->with($absenceId)
			->willReturn($absence);
		// Scope check runs BEFORE the status check — the manager is in scope here,
		// so the already-decided 409 is still reachable (BOLA oracle fix).
		$this->permissionService->expects($this->once())
			->method('canDecideEntryApproval')
			->with($managerId, $employeeId)
			->willReturn(true);
		$this->absenceService->expects($this->never())->method('approveAbsence');

		$response = $this->controller->approveAbsence($absenceId, 'Approved');
		$this->assertEquals(Http::STATUS_CONFLICT, $response->getStatus());
		$data = $response->getData();
		$this->assertFalse($data['success']);
		$this->assertSame('already_decided', $data['error_code']);
	}

	/**
	 * Test approveAbsence approves absence when employee is in manager's team
	 */
	public function testApproveAbsenceApprovesAbsence(): void
	{
		$managerId = 'manager1';
		$employeeId = 'employee1';
		$absenceId = 1;
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$this->userSession->method('getUser')->willReturn($user);

		$absence = new Absence();
		$absence->setId($absenceId);
		$absence->setUserId($employeeId);
		$absence->setType(Absence::TYPE_VACATION);
		$absence->setStartDate(new \DateTime('2024-01-01'));
		$absence->setEndDate(new \DateTime('2024-01-02'));
		$absence->setStatus(Absence::STATUS_PENDING);
		$absence->setCreatedAt(new \DateTime());
		$absence->setUpdatedAt(new \DateTime());

		$this->absenceMapper->expects($this->once())
			->method('find')
			->with($absenceId)
			->willReturn($absence);
		$this->permissionService->expects($this->once())
			->method('canDecideEntryApproval')
			->with($managerId, $employeeId)
			->willReturn(true);
		$this->absenceService->expects($this->once())
			->method('approveAbsence')
			->with($absenceId, $managerId, 'Approved')
			->willReturn($absence);

		$response = $this->controller->approveAbsence($absenceId, 'Approved');
		$data = $response->getData();

		$this->assertTrue($data['success']);
		$this->assertArrayHasKey('absence', $data);
	}

	/**
	 * Test rejectAbsence rejects absence when employee is in manager's team
	 */
	public function testRejectAbsenceRejectsAbsence(): void
	{
		$managerId = 'manager1';
		$employeeId = 'employee1';
		$absenceId = 1;
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$this->userSession->method('getUser')->willReturn($user);

		$absence = new Absence();
		$absence->setId($absenceId);
		$absence->setUserId($employeeId);
		$absence->setType(Absence::TYPE_VACATION);
		$absence->setStartDate(new \DateTime('2024-01-01'));
		$absence->setEndDate(new \DateTime('2024-01-02'));
		$absence->setStatus(Absence::STATUS_PENDING);
		$absence->setCreatedAt(new \DateTime());
		$absence->setUpdatedAt(new \DateTime());

		$this->absenceMapper->expects($this->once())
			->method('find')
			->with($absenceId)
			->willReturn($absence);
		$this->permissionService->expects($this->once())
			->method('canDecideEntryApproval')
			->with($managerId, $employeeId)
			->willReturn(true);
		$this->absenceService->expects($this->once())
			->method('rejectAbsence')
			->with($absenceId, $managerId, 'Not enough vacation days')
			->willReturn($absence);

		$response = $this->controller->rejectAbsence($absenceId, 'Not enough vacation days');
		$data = $response->getData();

		$this->assertTrue($data['success']);
		$this->assertArrayHasKey('absence', $data);
	}

	/**
	 * Test approveAbsence returns 403 when employee is not in manager's team
	 */
	public function testApproveAbsenceReturns403WhenEmployeeNotInTeam(): void
	{
		$managerId = 'manager1';
		$employeeId = 'otheruser';
		$absenceId = 1;
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$this->userSession->method('getUser')->willReturn($user);

		$absence = new Absence();
		$absence->setId($absenceId);
		$absence->setUserId($employeeId);
		$absence->setType(Absence::TYPE_VACATION);
		$absence->setStartDate(new \DateTime('2024-01-01'));
		$absence->setEndDate(new \DateTime('2024-01-02'));
		$absence->setStatus(Absence::STATUS_PENDING);
		$absence->setCreatedAt(new \DateTime());
		$absence->setUpdatedAt(new \DateTime());

		$this->absenceMapper->expects($this->once())
			->method('find')
			->with($absenceId)
			->willReturn($absence);
		$this->permissionService->expects($this->once())
			->method('canDecideEntryApproval')
			->with($managerId, $employeeId)
			->willReturn(false);
		$this->absenceService->expects($this->never())->method('approveAbsence');

		$response = $this->controller->approveAbsence($absenceId, 'Approved');
		$data = $response->getData();

		$this->assertEquals(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertFalse($data['success']);
		$this->assertSame('Absence not found', $data['error']);
	}

	/**
	 * Test rejectAbsence returns 403 when employee is not in manager's team
	 */
	public function testRejectAbsenceReturns403WhenEmployeeNotInTeam(): void
	{
		$managerId = 'manager1';
		$employeeId = 'otheruser';
		$absenceId = 1;
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$this->userSession->method('getUser')->willReturn($user);

		$absence = new Absence();
		$absence->setId($absenceId);
		$absence->setUserId($employeeId);
		$absence->setType(Absence::TYPE_VACATION);
		$absence->setStartDate(new \DateTime('2024-01-01'));
		$absence->setEndDate(new \DateTime('2024-01-02'));
		$absence->setStatus(Absence::STATUS_PENDING);
		$absence->setCreatedAt(new \DateTime());
		$absence->setUpdatedAt(new \DateTime());

		$this->absenceMapper->expects($this->once())
			->method('find')
			->with($absenceId)
			->willReturn($absence);
		$this->permissionService->expects($this->once())
			->method('canDecideEntryApproval')
			->with($managerId, $employeeId)
			->willReturn(false);
		$this->absenceService->expects($this->never())->method('rejectAbsence');

		$response = $this->controller->rejectAbsence($absenceId, 'Rejected');
		$data = $response->getData();

		$this->assertEquals(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertFalse($data['success']);
		$this->assertSame('Absence not found', $data['error']);
	}

	/**
	 * Test approveAbsence returns 404 when absence does not exist
	 */
	public function testApproveAbsenceReturns404WhenAbsenceNotFound(): void
	{
		$managerId = 'manager1';
		$absenceId = 999;
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$this->userSession->method('getUser')->willReturn($user);
		$this->absenceMapper->expects($this->once())
			->method('find')
			->with($absenceId)
			->willThrowException(new DoesNotExistException('Absence not found'));
		$this->teamResolver->expects($this->never())->method('getTeamMemberIds');
		$this->absenceService->expects($this->never())->method('approveAbsence');

		$response = $this->controller->approveAbsence($absenceId, 'Approved');

		$this->assertEquals(Http::STATUS_NOT_FOUND, $response->getStatus());
		$data = $response->getData();
		$this->assertFalse($data['success']);
	}

	/**
	 * Test rejectAbsence returns 404 when absence does not exist
	 */
	public function testRejectAbsenceReturns404WhenAbsenceNotFound(): void
	{
		$managerId = 'manager1';
		$absenceId = 999;
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$this->userSession->method('getUser')->willReturn($user);
		$this->absenceMapper->expects($this->once())
			->method('find')
			->with($absenceId)
			->willThrowException(new DoesNotExistException('Absence not found'));
		$this->teamResolver->expects($this->never())->method('getTeamMemberIds');
		$this->absenceService->expects($this->never())->method('rejectAbsence');

		$response = $this->controller->rejectAbsence($absenceId, 'Rejected');

		$this->assertEquals(Http::STATUS_NOT_FOUND, $response->getStatus());
		$data = $response->getData();
		$this->assertFalse($data['success']);
	}

	/**
	 * Test approveTimeEntryCorrection approves correction
	 */
	public function testApproveTimeEntryCorrectionApprovesCorrection(): void
	{
		$managerId = 'manager1';
		$teamMemberId = 'employee1';
		$entryId = 1;
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$teamMember = $this->createMock(IUser::class);
		$teamMember->method('getUID')->willReturn($teamMemberId);

		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$teamMember]);

		$this->userSession->method('getUser')->willReturn($user);
		$this->permissionService->method('canDecideEntryApproval')->with($managerId, $teamMemberId)->willReturn(true);
		$this->teamResolver->method('getTeamMemberIds')->with($managerId)->willReturn([$teamMemberId]);

		$entry = new TimeEntry();
		$entry->setId($entryId);
		$entry->setUserId($teamMemberId);
		$entry->setStatus(TimeEntry::STATUS_PENDING_APPROVAL);
		$entry->setStartTime(new \DateTime('2024-01-15 09:00:00'));
		$entry->setEndTime(new \DateTime('2024-01-15 17:00:00'));
		$entry->setJustification(json_encode(['justification' => 'Correction']));
		$entry->setCreatedAt(new \DateTime());
		$entry->setUpdatedAt(new \DateTime());

		$updatedEntry = new TimeEntry();
		$updatedEntry->setId($entryId);
		$updatedEntry->setUserId($teamMemberId);
		$updatedEntry->setStatus(TimeEntry::STATUS_COMPLETED);
		$updatedEntry->setStartTime($entry->getStartTime());
		$updatedEntry->setEndTime(new \DateTime());
		$updatedEntry->setCreatedAt(new \DateTime());
		$updatedEntry->setUpdatedAt(new \DateTime());

		$this->timeEntryMapper->method('find')->with($entryId)->willReturn($entry);
		$this->timeEntryMapper->method('update')->willReturn($updatedEntry);
		$this->config->method('getAppValue')->willReturn('1');

		$this->auditLogMapper->expects($this->once())->method('logAction');
		$this->notificationService->expects($this->once())->method('notifyTimeEntryCorrectionApproved');

		$response = $this->controller->approveTimeEntryCorrection($entryId, 'Approved');
		$data = $response->getData();

		$this->assertTrue($data['success']);
		$this->assertArrayHasKey('entry', $data);
		$this->assertArrayHasKey('message', $data);
	}

	/**
	 * App admin approving their own pending correction — the decision gate
	 * (canDecideEntryApproval) is the only authorization consulted; the
	 * management scope check is not part of the decision path.
	 */
	public function testApproveTimeEntryCorrectionAdminSelfApproves(): void
	{
		$managerId = 'admin1';
		$entryId = 1;
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$this->userSession->method('getUser')->willReturn($user);
		$this->permissionService->method('canDecideEntryApproval')->with($managerId, $managerId)->willReturn(true);
		$this->permissionService->expects($this->never())->method('canManageEmployee');

		$entry = new TimeEntry();
		$entry->setId($entryId);
		$entry->setUserId($managerId);
		$entry->setStatus(TimeEntry::STATUS_PENDING_APPROVAL);
		$entry->setStartTime(new \DateTime('2024-01-15 09:00:00'));
		$entry->setEndTime(new \DateTime('2024-01-15 17:00:00'));
		$entry->setJustification(json_encode(['justification' => 'Correction']));
		$entry->setCreatedAt(new \DateTime());
		$entry->setUpdatedAt(new \DateTime());

		$updatedEntry = new TimeEntry();
		$updatedEntry->setId($entryId);
		$updatedEntry->setUserId($managerId);
		$updatedEntry->setStatus(TimeEntry::STATUS_COMPLETED);
		$updatedEntry->setCreatedAt(new \DateTime());
		$updatedEntry->setUpdatedAt(new \DateTime());

		$this->timeEntryMapper->method('find')->with($entryId)->willReturn($entry);
		$this->timeEntryMapper->method('update')->willReturn($updatedEntry);
		$this->config->method('getAppValue')->willReturn('1');

		$this->auditLogMapper->expects($this->once())->method('logAction');
		$this->notificationService->expects($this->once())->method('notifyTimeEntryCorrectionApproved');

		$response = $this->controller->approveTimeEntryCorrection($entryId, 'Approved');
		$data = $response->getData();

		$this->assertTrue($data['success']);
		$this->assertArrayHasKey('entry', $data);
	}

	/**
	 * Test approveTimeEntryCorrection returns 409 when not pending (already decided).
	 */
	public function testApproveTimeEntryCorrectionReturnsErrorWhenNotPending(): void
	{
		$managerId = 'manager1';
		$entryId = 1;
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$this->userSession->method('getUser')->willReturn($user);

		$entry = new TimeEntry();
		$entry->setId($entryId);
		$entry->setUserId($managerId);
		$entry->setStatus(TimeEntry::STATUS_COMPLETED);
		$entry->setStartTime(new \DateTime('2024-01-15 09:00:00'));
		$entry->setCreatedAt(new \DateTime());
		$entry->setUpdatedAt(new \DateTime());

		$this->timeEntryMapper->method('find')->willReturn($entry);
		// Scope check runs BEFORE the status check — in scope → 409 still reachable.
		$this->permissionService->method('canDecideEntryApproval')->with($managerId, $managerId)->willReturn(true);

		$response = $this->controller->approveTimeEntryCorrection($entryId);

		$this->assertEquals(Http::STATUS_CONFLICT, $response->getStatus());
		$data = $response->getData();
		$this->assertFalse($data['success']);
		$this->assertSame('already_decided', $data['error_code'] ?? null);
	}

	/**
	 * Test approveTimeEntryCorrection returns forbidden when not in team
	 */
	public function testApproveTimeEntryCorrectionReturnsForbiddenWhenNotInTeam(): void
	{
		$managerId = 'manager1';
		$otherUserId = 'otheruser';
		$entryId = 1;
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$this->userSession->method('getUser')->willReturn($user);
		$this->permissionService->method('canDecideEntryApproval')->with($managerId, $otherUserId)->willReturn(false);

		$entry = new TimeEntry();
		$entry->setId($entryId);
		$entry->setUserId($otherUserId);
		$entry->setStatus(TimeEntry::STATUS_PENDING_APPROVAL);
		$entry->setStartTime(new \DateTime('2024-01-15 09:00:00'));
		$entry->setCreatedAt(new \DateTime());
		$entry->setUpdatedAt(new \DateTime());

		$this->timeEntryMapper->method('find')->willReturn($entry);

		$response = $this->controller->approveTimeEntryCorrection($entryId);

		$this->assertEquals(Http::STATUS_NOT_FOUND, $response->getStatus());
		$data = $response->getData();
		$this->assertFalse($data['success']);
		$this->assertSame('Time entry not found', $data['error']);
	}

	/**
	 * Test rejectTimeEntryCorrection rejects correction
	 */
	public function testRejectTimeEntryCorrectionRejectsCorrection(): void
	{
		$managerId = 'manager1';
		$teamMemberId = 'employee1';
		$entryId = 1;
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$teamMember = $this->createMock(IUser::class);
		$teamMember->method('getUID')->willReturn($teamMemberId);

		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$teamMember]);

		$this->userSession->method('getUser')->willReturn($user);
		$this->permissionService->method('canDecideEntryApproval')->with($managerId, $teamMemberId)->willReturn(true);
		$this->teamResolver->method('getTeamMemberIds')->with($managerId)->willReturn([$teamMemberId]);

		$entry = new TimeEntry();
		$entry->setId($entryId);
		$entry->setUserId($teamMemberId);
		$entry->setStatus(TimeEntry::STATUS_PENDING_APPROVAL);
		$entry->setJustification(json_encode([
			'original' => [
				'date' => '2024-01-15',
				'hours' => 8.0,
				'description' => 'Original'
			]
		]));
		$entry->setStartTime(new \DateTime('2024-01-15 09:00:00'));
		$entry->setEndTime(new \DateTime('2024-01-15 17:00:00'));
		$entry->setDescription('Correction');
		$entry->setCreatedAt(new \DateTime());
		$entry->setUpdatedAt(new \DateTime());

		$this->timeEntryMapper->method('find')->willReturn($entry);

		$this->auditLogMapper->expects($this->once())->method('logAction');
		$this->notificationService->expects($this->once())->method('notifyTimeEntryCorrectionRejected');

		$response = $this->controller->rejectTimeEntryCorrection($entryId, 'Invalid correction');
		$data = $response->getData();

		$this->assertTrue($data['success']);
		$this->assertArrayHasKey('entry', $data);
		$this->assertArrayHasKey('message', $data);
		$this->assertSame(TimeEntry::STATUS_COMPLETED, $data['entry']['status']);
	}

	public function testApproveTimeEntryCorrectionAppliesProposedValuesOnApproval(): void
	{
		$managerId = 'manager1';
		$teamMemberId = 'employee1';
		$entryId = 3;
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);
		$this->userSession->method('getUser')->willReturn($user);
		$this->permissionService->method('canDecideEntryApproval')->with($managerId, $teamMemberId)->willReturn(true);

		$entry = new TimeEntry();
		$entry->setId($entryId);
		$entry->setUserId($teamMemberId);
		$entry->setStatus(TimeEntry::STATUS_PENDING_APPROVAL);
		$entry->setStartTime(new \DateTime('2024-01-15 09:00:00'));
		$entry->setEndTime(new \DateTime('2024-01-15 17:00:00'));
		$entry->setJustification(json_encode([
			'justification' => 'Adjust end time',
			'proposed' => [
				'startTime' => '2024-01-15T09:00:00Z',
				'endTime' => '2024-01-15T17:30:00Z',
			],
		]));
		$entry->setCreatedAt(new \DateTime());
		$entry->setUpdatedAt(new \DateTime());

		$this->timeEntryMapper->method('find')->willReturn($entry);
		$this->timeEntryMapper->method('findOverlapping')->willReturn([]);
		$this->complianceService->method('checkRestPeriodForStartTime')->willReturn(['valid' => true, 'message' => 'ok']);
		$this->config->method('getAppValue')->willReturn('1');
		$this->auditLogMapper->expects($this->once())->method('logAction');
		$this->notificationService->expects($this->once())->method('notifyTimeEntryCorrectionApproved');

		$response = $this->controller->approveTimeEntryCorrection($entryId, 'Approved');
		$data = $response->getData();
		$this->assertTrue($data['success']);
		$this->assertSame(TimeEntry::STATUS_COMPLETED, $data['entry']['status']);
	}

	/**
	 * Test getTeamAbsenceCalendar returns calendar data
	 */
	public function testGetTeamAbsenceCalendarReturnsCalendarData(): void
	{
		$managerId = 'manager1';
		$teamMemberId = 'employee1';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$teamMember = $this->createMock(IUser::class);
		$teamMember->method('getUID')->willReturn($teamMemberId);

		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$teamMember]);

		$this->userSession->method('getUser')->willReturn($user);
		$this->userManager->method('get')->with($managerId)->willReturn($user);
		$this->teamResolver->method('getTeamMemberIds')->with($managerId)->willReturn([$teamMemberId]);
		$this->userManager->method('getDisplayName')->willReturn('Employee One');

		$absence = new Absence();
		$absence->setId(1);
		$absence->setUserId($teamMemberId);
		$absence->setType(Absence::TYPE_VACATION);
		$absence->setStartDate(new \DateTime('2024-06-01'));
		$absence->setEndDate(new \DateTime('2024-06-05'));
		$absence->setDays(5);
		$absence->setStatus(Absence::STATUS_APPROVED);
		$absence->setCreatedAt(new \DateTime());
		$absence->setUpdatedAt(new \DateTime());

		$this->absenceMapper->method('findByUsersAndDateRange')
			->willReturn([$absence]);

		$response = $this->controller->getTeamAbsenceCalendar('2024-06-01', '2024-06-30');
		$data = $response->getData();

		$this->assertTrue($data['success']);
		$this->assertArrayHasKey('absences', $data);
		$this->assertCount(1, $data['absences']);
	}

	/**
	 * Momos 2026-12-17 finding 1: the delegate must refuse spans beyond the
	 * planning bound (and unparsable dates) with a 400 — no unbounded pull.
	 */
	public function testGetTeamAbsenceCalendarRejectsOutOfBoundRange(): void
	{
		$managerId = 'manager1';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);
		$this->userSession->method('getUser')->willReturn($user);
		$this->teamResolver->method('getTeamMemberIds')->with($managerId)->willReturn(['employee1']);

		foreach ([['1990-01-01', '2100-12-31'], ['2026-01-01', '2026-06-01'], ['garbage', '2026-06-01']] as [$from, $to]) {
			$response = $this->controller->getTeamAbsenceCalendar($from, $to);
			$data = $response->getData();
			$this->assertFalse($data['success'], "$from..$to must be refused");
			$this->assertSame(400, $response->getStatus());
			$this->assertSame('invalid_range', $data['error_code']);
		}
	}

	/**
	 * Test getTeamAbsenceCalendar returns empty when no team members
	 */
	public function testGetTeamAbsenceCalendarReturnsEmptyWhenNoTeamMembers(): void
	{
		$managerId = 'manager1';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$this->userSession->method('getUser')->willReturn($user);
		$this->teamResolver->method('getTeamMemberIds')->with($managerId)->willReturn([]);

		$response = $this->controller->getTeamAbsenceCalendar();
		$data = $response->getData();

		$this->assertTrue($data['success']);
		$this->assertEmpty($data['absences']);
	}

	/**
	 * Test getTeamOverview returns error when user not authenticated
	 */
	public function testGetTeamOverviewReturnsErrorWhenNotAuthenticated(): void
	{
		$this->userSession->method('getUser')->willReturn(null);

		$response = $this->controller->getTeamOverview();

		$this->assertEquals(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$data = $response->getData();
		$this->assertFalse($data['success']);
		$this->assertEquals('An internal error occurred. Please contact your administrator.', $data['error']);
	}

	public function testGetTeamOverviewReturnsForbiddenWhenNoManagerAccess(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('employee1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->isAdminAccess = false;
		$this->canAccessManagerDashboard = false;

		$response = $this->controller->getTeamOverview();
		$data = $response->getData();

		$this->assertEquals(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertFalse($data['success']);
	}

	public function testGetEmployeeAbsencesRequiresDateRange(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$employee = $this->createMock(IUser::class);
		$employee->method('isEnabled')->willReturn(true);
		$this->userSession->method('getUser')->willReturn($user);
		$this->teamResolver->method('getTeamMemberIds')->with('manager1')->willReturn(['employee1']);
		$this->userManager->method('get')->willReturn($employee);
		$this->userManager->method('getDisplayName')->willReturn('Employee One');

		$response = $this->controller->getEmployeeAbsences();
		$data = $response->getData();

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$this->assertTrue($data['success']);
		$this->assertTrue($data['requiresFilters']);
		$this->assertEquals(0, $data['total']);
		$this->assertCount(1, $data['employees']);
	}

	public function testGetEmployeeAbsencesReturnsForbiddenForOutOfScopeEmployee(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$employee = $this->createMock(IUser::class);
		$employee->method('isEnabled')->willReturn(true);
		$this->userSession->method('getUser')->willReturn($user);
		$this->teamResolver->method('getTeamMemberIds')->with('manager1')->willReturn(['employee1']);
		$this->userManager->method('get')->willReturn($employee);
		$this->userManager->method('getDisplayName')->willReturn('Employee One');

		$response = $this->controller->getEmployeeAbsences(
			'employee2',
			'2026-03-01',
			'2026-03-31',
			null,
			null,
			25,
			0
		);
		$data = $response->getData();

		$this->assertEquals(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertFalse($data['success']);
	}

	public function testGetEmployeeTimeEntriesReturnsForbiddenForOutOfScopeEmployee(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$employee = $this->createMock(IUser::class);
		$employee->method('isEnabled')->willReturn(true);
		$this->userSession->method('getUser')->willReturn($user);
		$this->teamResolver->method('getTeamMemberIds')->with('manager1')->willReturn(['employee1']);
		$this->userManager->method('get')->willReturn($employee);
		$this->userManager->method('getDisplayName')->willReturn('Employee One');

		$response = $this->controller->getEmployeeTimeEntries(
			'employee2',
			'2026-03-01',
			'2026-03-31',
		);
		$data = $response->getData();

		$this->assertEquals(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertFalse($data['success']);
	}

	public function testGetEmployeeAbsencesRejectsDateRangeOverMaxDays(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$employee = $this->createMock(IUser::class);
		$employee->method('isEnabled')->willReturn(true);
		$this->userSession->method('getUser')->willReturn($user);
		$this->teamResolver->method('getTeamMemberIds')->with('manager1')->willReturn(['employee1']);
		$this->userManager->method('get')->willReturn($employee);
		$this->userManager->method('getDisplayName')->willReturn('Employee One');
		$this->absenceMapper->expects($this->never())->method('findByUsersAndDateRange');

		$response = $this->controller->getEmployeeAbsences(
			'employee1',
			'2024-01-01',
			'2025-12-31',
		);
		$data = $response->getData();

		$this->assertEquals(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertFalse($data['success']);
	}

	public function testGetEmployeeTimeEntriesRejectsDateRangeOverMaxDays(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$employee = $this->createMock(IUser::class);
		$employee->method('isEnabled')->willReturn(true);
		$this->userSession->method('getUser')->willReturn($user);
		$this->teamResolver->method('getTeamMemberIds')->with('manager1')->willReturn(['employee1']);
		$this->userManager->method('get')->willReturn($employee);
		$this->userManager->method('getDisplayName')->willReturn('Employee One');
		$this->timeEntryMapper->expects($this->never())->method('findByUsersAndDateRange');

		$response = $this->controller->getEmployeeTimeEntries(
			'employee1',
			'2024-01-01',
			'2025-12-31',
		);
		$data = $response->getData();

		$this->assertEquals(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertFalse($data['success']);
	}

	public function testGetEmployeeAbsencesReturnsFilteredRows(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$employee = $this->createMock(IUser::class);
		$employee->method('isEnabled')->willReturn(true);
		$this->userSession->method('getUser')->willReturn($user);
		$this->teamResolver->method('getTeamMemberIds')->with('manager1')->willReturn(['employee1']);
		$this->userManager->method('get')->willReturn($employee);
		$this->userManager->method('getDisplayName')->willReturn('Employee One');

		$absence = new Absence();
		$absence->setId(10);
		$absence->setUserId('employee1');
		$absence->setType(Absence::TYPE_VACATION);
		$absence->setStartDate(new \DateTime('2026-03-10'));
		$absence->setEndDate(new \DateTime('2026-03-12'));
		$absence->setDays(3.0);
		$absence->setStartDayFraction(0.5);
		$absence->setStartDaySlot('am');
		$absence->setEndDayFraction(0.5);
		$absence->setEndDaySlot('pm');
		$absence->setReason('Family trip');
		$absence->setStatus(Absence::STATUS_APPROVED);
		$absence->setCreatedAt(new \DateTime('2026-03-01 09:00:00'));
		$absence->setUpdatedAt(new \DateTime('2026-03-01 09:00:00'));

		$this->absenceMapper->expects($this->once())
			->method('findByUsersAndDateRange')
			->willReturn([$absence]);
		$this->absenceMapper->expects($this->once())
			->method('countByUsersAndDateRange')
			->willReturn(1);

		$response = $this->controller->getEmployeeAbsences(
			'employee1',
			'2026-03-01',
			'2026-03-31',
			Absence::STATUS_APPROVED,
			Absence::TYPE_VACATION,
			25,
			0
		);
		$data = $response->getData();

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$this->assertTrue($data['success'], json_encode($data));
		$this->assertFalse($data['requiresFilters']);
		$this->assertEquals(1, $data['total']);
		$this->assertCount(1, $data['entries']);
		$this->assertSame('employee1', $data['entries'][0]['userId']);
		$this->assertSame('vacation', $data['entries'][0]['type']);
		// Day-shape columns the companion day-length label + web tooltip read.
		$this->assertSame(0.5, $data['entries'][0]['startDayFraction']);
		$this->assertSame('am', $data['entries'][0]['startDaySlot']);
		$this->assertSame(0.5, $data['entries'][0]['endDayFraction']);
		$this->assertSame('pm', $data['entries'][0]['endDaySlot']);
	}

	public function testRevisionPdfUsersForbiddenWhenNeitherAdminNorManager(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('nobody');
		$this->userSession->method('getUser')->willReturn($user);
		$this->canAccessManagerDashboard = false;
		$this->isAdminAccess = false;
		$this->config->method('getAppValue')->willReturnCallback(
			static function (string $appId, string $key, string $default = ''): string {
				if ($appId === 'arbeitszeitcheck' && $key === Constants::CONFIG_MONTH_CLOSURE_ENABLED) {
					return '1';
				}

				return $default;
			}
		);

		$response = $this->controller->revisionPdfUsers();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$data = $response->getData();
		$this->assertFalse($data['success']);
	}

	public function testRevisionPdfUsersReturnsTeamMembersForManager(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->canAccessManagerDashboard = true;
		$this->isAdminAccess = false;
		$this->config->method('getAppValue')->willReturnCallback(
			static function (string $appId, string $key, string $default = ''): string {
				if ($appId === 'arbeitszeitcheck' && $key === Constants::CONFIG_MONTH_CLOSURE_ENABLED) {
					return '1';
				}

				return $default;
			}
		);
		$this->teamResolver->method('getTeamMemberIds')->with('manager1')->willReturn(['emp1']);
		$employee = $this->createMock(IUser::class);
		$employee->method('getUID')->willReturn('emp1');
		$employee->method('getDisplayName')->willReturn('Emp One');
		$employee->method('getEMailAddress')->willReturn('e@example.org');
		$this->userManager->method('get')->with('emp1')->willReturn($employee);
		$this->permissionService->method('canManageEmployee')->willReturnCallback(
			static function (string $managerId, string $employeeId): bool {
				return $managerId === 'manager1' && $employeeId === 'emp1';
			}
		);

		$response = $this->controller->revisionPdfUsers(null, 25);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertTrue($data['success']);
		$this->assertArrayHasKey('users', $data);
		$this->assertCount(1, $data['users']);
		$this->assertSame('emp1', $data['users'][0]['userId']);
	}

	public function testRevisionPdfAvailableMonthsForManagerUsesTeamScope(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->canAccessManagerDashboard = true;
		$this->isAdminAccess = false;
		$this->config->method('getAppValue')->willReturnCallback(
			static function (string $appId, string $key, string $default = ''): string {
				if ($appId === 'arbeitszeitcheck' && $key === Constants::CONFIG_MONTH_CLOSURE_ENABLED) {
					return '1';
				}

				return $default;
			}
		);
		$this->teamResolver->method('getTeamMemberIds')->with('manager1')->willReturn(['e1', 'e2']);
		$this->monthClosureService->expects($this->once())->method('listDistinctFinalizedYearMonthsForUserIds')->with(['e1', 'e2'])->willReturn([
			['year' => 2026, 'month' => 1],
		]);

		$response = $this->controller->revisionPdfAvailableMonths();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertTrue($data['success']);
		$this->assertSame(2026, $data['months'][0]['year']);
		$this->assertSame(1, $data['months'][0]['month']);
	}

	public function testRevisionPdfUsersForMonthReturnsUsers(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->canAccessManagerDashboard = true;
		$this->isAdminAccess = false;
		$this->config->method('getAppValue')->willReturnCallback(
			static function (string $appId, string $key, string $default = ''): string {
				if ($appId === 'arbeitszeitcheck' && $key === Constants::CONFIG_MONTH_CLOSURE_ENABLED) {
					return '1';
				}

				return $default;
			}
		);
		$this->teamResolver->method('getTeamMemberIds')->with('manager1')->willReturn(['emp1']);
		$this->monthClosureService->method('listUserIdsWithFinalizedMonth')->with(2026, 3, ['emp1'])->willReturn(['emp1']);
		$emp = $this->createMock(IUser::class);
		$emp->method('getUID')->willReturn('emp1');
		$emp->method('getDisplayName')->willReturn('Emp');
		$emp->method('getEMailAddress')->willReturn('e@test');
		$this->userManager->method('get')->with('emp1')->willReturn($emp);
		$this->permissionService->method('canManageEmployee')->willReturnCallback(
			static function (string $m, string $e): bool {
				return $m === 'manager1' && $e === 'emp1';
			}
		);

		$this->request->method('getParam')->willReturnCallback(static function (string $name, $default = null) {
			if ($name === 'year') {
				return '2026';
			}
			if ($name === 'month') {
				return '3';
			}

			return $default;
		});

		$response = $this->controller->revisionPdfUsersForMonth();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertTrue($data['success']);
		$this->assertCount(1, $data['users']);
		$this->assertSame('emp1', $data['users'][0]['userId']);
	}

	public function testGetScopedEmployeesRequiresMinSearchLength(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);

		$response = $this->controller->getScopedEmployees('a', 25);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertTrue($data['success']);
		$this->assertSame([], $data['users']);
		$this->assertSame(Constants::PICKER_MIN_SEARCH_LENGTH, $data['requiresMinSearch']);
	}

	public function testAdminEmployeeTimeEntriesAcceptsPickerUserOutsideListPreload(): void
	{
		$admin = $this->createMock(IUser::class);
		$admin->method('getUID')->willReturn('admin1');
		$this->userSession->method('getUser')->willReturn($admin);
		$this->isAdminAccess = true;

		$this->userManager->method('search')->with('', Constants::MAX_LIST_LIMIT, 0)->willReturn([]);

		$remote = $this->createMock(IUser::class);
		$remote->method('getUID')->willReturn('remote-user');
		$remote->method('isEnabled')->willReturn(true);
		$this->userManager->method('get')->with('remote-user')->willReturn($remote);
		$this->userManager->method('getDisplayName')->with('remote-user')->willReturn('Remote User');

		$this->timeEntryMapper->expects($this->once())
			->method('findByUsersAndDateRange')
			->with(
				['remote-user'],
				$this->isInstanceOf(\DateTimeImmutable::class),
				$this->isInstanceOf(\DateTimeImmutable::class),
				null,
				$this->anything(),
				$this->anything(),
			)
			->willReturn([]);
		$this->timeEntryMapper->method('countByUsersAndDateRange')->willReturn(0);

		$response = $this->controller->getEmployeeTimeEntries(
			'remote-user',
			'2026-01-01',
			'2026-01-31',
		);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertTrue($data['success']);
		$this->assertSame('remote-user', $data['employees'][0]['userId']);
	}

	public function testGetScopedEmployeesReturnsTeamMembersForManager(): void
	{
		$manager = $this->createMock(IUser::class);
		$manager->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($manager);
		$this->isAdminAccess = false;
		$this->teamResolver->method('getTeamMemberIds')->with('manager1')->willReturn(['alice', 'bob']);

		$alice = $this->createMock(IUser::class);
		$alice->method('getUID')->willReturn('alice');
		$alice->method('getDisplayName')->willReturn('Alice Example');
		$alice->method('isEnabled')->willReturn(true);
		$bob = $this->createMock(IUser::class);
		$bob->method('getUID')->willReturn('bob');
		$bob->method('isEnabled')->willReturn(true);

		$this->userManager->method('get')->willReturnCallback(static function (string $uid) use ($alice, $bob) {
			return match ($uid) {
				'alice' => $alice,
				'bob' => $bob,
				default => null,
			};
		});
		$this->userManager->method('getDisplayName')->willReturnCallback(static fn (string $uid) => match ($uid) {
			'alice' => 'Alice Example',
			default => $uid,
		});

		$response = $this->controller->getScopedEmployees('ali', 25);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertTrue($data['success']);
		$this->assertCount(1, $data['users']);
		$this->assertSame('alice', $data['users'][0]['userId']);
	}

	/**
	 * Manager-recorded absence must read JSON via public IRequest::getParams() (NC 34).
	 */
	public function testCreateEmployeeAbsenceCreatesApprovedAbsenceFromGetParams(): void
	{
		$managerId = 'manager1';
		$employeeId = 'employee1';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);
		$this->userSession->method('getUser')->willReturn($user);

		$employee = $this->createMock(IUser::class);
		$employee->method('isEnabled')->willReturn(true);
		$this->userManager->method('get')->with($employeeId)->willReturn($employee);

		$this->permissionService->expects($this->once())
			->method('canManageEmployee')
			->with($managerId, $employeeId)
			->willReturn(true);

		$this->request->expects($this->once())
			->method('getParams')
			->willReturn([
				'userId' => $employeeId,
				'type' => Absence::TYPE_SICK_LEAVE,
				'startDate' => '2026-07-28',
				'endDate' => '2026-07-31',
				'reason' => 'Doctor note',
			]);

		$absence = new Absence();
		$absence->setId(42);
		$absence->setUserId($employeeId);
		$absence->setType(Absence::TYPE_SICK_LEAVE);
		$absence->setStartDate(new \DateTime('2026-07-28'));
		$absence->setEndDate(new \DateTime('2026-07-31'));
		$absence->setStatus(Absence::STATUS_APPROVED);
		$absence->setApprovedByUserId($managerId);
		$absence->setCreatedAt(new \DateTime());
		$absence->setUpdatedAt(new \DateTime());

		$this->absenceService->expects($this->once())
			->method('createApprovedAbsenceForEmployeeByManager')
			->with(
				$managerId,
				$employeeId,
				$this->callback(static function (array $data): bool {
					return ($data['type'] ?? null) === Absence::TYPE_SICK_LEAVE
						&& ($data['start_date'] ?? null) === '2026-07-28'
						&& ($data['end_date'] ?? null) === '2026-07-31'
						&& ($data['reason'] ?? null) === 'Doctor note';
				})
			)
			->willReturn($absence);

		$response = $this->controller->createEmployeeAbsence();
		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$data = $response->getData();
		$this->assertTrue($data['success']);
		$this->assertSame(42, $data['absence']['id']);
		$this->assertSame($employeeId, $data['absence']['userId']);
		$this->assertSame(Absence::TYPE_SICK_LEAVE, $data['absence']['type']);
	}

	public function testCreateEmployeeAbsenceCreatesVacationWithHoursFlags(): void
	{
		$managerId = 'manager1';
		$employeeId = 'employee1';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);
		$this->userSession->method('getUser')->willReturn($user);

		$employee = $this->createMock(IUser::class);
		$employee->method('isEnabled')->willReturn(true);
		$this->userManager->method('get')->with($employeeId)->willReturn($employee);

		$this->permissionService->method('canManageEmployee')->willReturn(true);
		$this->request->method('getParams')->willReturn([
			'userId' => $employeeId,
			'type' => Absence::TYPE_VACATION,
			'startDate' => '2026-08-03',
			'endDate' => '2026-08-07',
			'durationHours' => 32.5,
			'requireDurationHours' => true,
			'serverMayFillHours' => true,
		]);

		$absence = new Absence();
		$absence->setId(7);
		$absence->setUserId($employeeId);
		$absence->setType(Absence::TYPE_VACATION);
		$absence->setStartDate(new \DateTime('2026-08-03'));
		$absence->setEndDate(new \DateTime('2026-08-07'));
		$absence->setStatus(Absence::STATUS_APPROVED);
		$absence->setApprovedByUserId($managerId);
		$absence->setCreatedAt(new \DateTime());
		$absence->setUpdatedAt(new \DateTime());

		$this->absenceService->expects($this->once())
			->method('createApprovedAbsenceForEmployeeByManager')
			->with(
				$managerId,
				$employeeId,
				$this->callback(static function (array $data): bool {
					return ($data['type'] ?? null) === Absence::TYPE_VACATION
						&& ($data['duration_hours'] ?? null) === '32.5'
						&& !empty($data['require_duration_hours'])
						&& !empty($data['server_may_fill_hours']);
				})
			)
			->willReturn($absence);

		$response = $this->controller->createEmployeeAbsence();
		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertTrue($response->getData()['success']);
	}

	public function testCreateEmployeeAbsenceIgnoresFormEncodedFalseFlags(): void
	{
		// A form/API client posting "false"/"0" must NOT mark the duration
		// authoritative — !empty("false") is true and would silently flip it.
		$managerId = 'manager1';
		$employeeId = 'employee1';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);
		$this->userSession->method('getUser')->willReturn($user);

		$employee = $this->createMock(IUser::class);
		$employee->method('isEnabled')->willReturn(true);
		$this->userManager->method('get')->with($employeeId)->willReturn($employee);
		$this->permissionService->method('canManageEmployee')->willReturn(true);

		$this->request->method('getParams')->willReturn([
			'userId' => $employeeId,
			'type' => Absence::TYPE_VACATION,
			'startDate' => '2026-08-03',
			'endDate' => '2026-08-04',
			'durationHours' => 8,
			'requireDurationHours' => 'false',
			'serverMayFillHours' => '0',
		]);

		$absence = new Absence();
		$absence->setId(11);
		$absence->setStatus(Absence::STATUS_APPROVED);

		$this->absenceService->expects($this->once())
			->method('createApprovedAbsenceForEmployeeByManager')
			->with(
				$managerId,
				$employeeId,
				$this->callback(static function (array $data): bool {
					return empty($data['require_duration_hours'])
						&& empty($data['server_may_fill_hours']);
				})
			)
			->willReturn($absence);

		$response = $this->controller->createEmployeeAbsence();
		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
	}

	public function testCreateEmployeeAbsenceRejectsMissingRequiredFields(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->request->method('getParams')->willReturn([
			'userId' => 'employee1',
			'type' => Absence::TYPE_VACATION,
			// missing dates
		]);
		$this->absenceService->expects($this->never())->method('createApprovedAbsenceForEmployeeByManager');

		$response = $this->controller->createEmployeeAbsence();
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertFalse($response->getData()['success']);
		$this->assertStringContainsString('required', strtolower($response->getData()['error']));
	}

	public function testCreateEmployeeAbsenceCoercesArrayParamsToScalars(): void
	{
		$managerId = 'manager1';
		$employeeId = 'employee1';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);
		$this->userSession->method('getUser')->willReturn($user);

		$employee = $this->createMock(IUser::class);
		$employee->method('isEnabled')->willReturn(true);
		$this->userManager->method('get')->with($employeeId)->willReturn($employee);
		$this->permissionService->method('canManageEmployee')->willReturn(true);

		$this->request->method('getParams')->willReturn([
			'userId' => [$employeeId, 'ignored'],
			'type' => [Absence::TYPE_SICK_LEAVE],
			'startDate' => ['2026-07-28'],
			'endDate' => ['2026-07-29'],
			'reason' => ['ok'],
		]);

		$absence = new Absence();
		$absence->setId(9);
		$absence->setUserId($employeeId);
		$absence->setType(Absence::TYPE_SICK_LEAVE);
		$absence->setStartDate(new \DateTime('2026-07-28'));
		$absence->setEndDate(new \DateTime('2026-07-29'));
		$absence->setStatus(Absence::STATUS_APPROVED);
		$absence->setApprovedByUserId($managerId);
		$absence->setCreatedAt(new \DateTime());
		$absence->setUpdatedAt(new \DateTime());

		$this->absenceService->expects($this->once())
			->method('createApprovedAbsenceForEmployeeByManager')
			->with(
				$managerId,
				$employeeId,
				$this->callback(static function (array $data): bool {
					return ($data['type'] ?? null) === Absence::TYPE_SICK_LEAVE
						&& ($data['start_date'] ?? null) === '2026-07-28'
						&& ($data['end_date'] ?? null) === '2026-07-29'
						&& ($data['reason'] ?? null) === 'ok';
				})
			)
			->willReturn($absence);

		$response = $this->controller->createEmployeeAbsence();
		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
	}

	public function testCreateEmployeeAbsenceForbidsUnmanagedEmployee(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->request->method('getParams')->willReturn([
			'userId' => 'outsider',
			'type' => Absence::TYPE_SICK_LEAVE,
			'startDate' => '2026-07-28',
			'endDate' => '2026-07-29',
		]);
		$this->permissionService->expects($this->once())
			->method('canManageEmployee')
			->with('manager1', 'outsider')
			->willReturn(false);
		$this->permissionService->expects($this->once())
			->method('logPermissionDenied')
			->with('manager1', 'create_employee_absence', 'user', 'outsider');
		$this->absenceService->expects($this->never())->method('createApprovedAbsenceForEmployeeByManager');

		$response = $this->controller->createEmployeeAbsence();
		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertFalse($response->getData()['success']);
	}

	public function testCreateEmployeeAbsenceRejectsDisabledUser(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->request->method('getParams')->willReturn([
			'userId' => 'employee1',
			'type' => Absence::TYPE_SICK_LEAVE,
			'startDate' => '2026-07-28',
			'endDate' => '2026-07-29',
		]);
		$this->permissionService->method('canManageEmployee')->willReturn(true);
		$this->disabledUsers['employee1'] = true;
		$this->absenceService->expects($this->never())->method('createApprovedAbsenceForEmployeeByManager');

		$response = $this->controller->createEmployeeAbsence();
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testCreateEmployeeAbsenceRejectsInvalidDateFormat(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->request->method('getParams')->willReturn([
			'userId' => 'employee1',
			'type' => Absence::TYPE_SICK_LEAVE,
			'startDate' => '28.07.2026',
			'endDate' => '2026-07-29',
		]);
		$this->permissionService->method('canManageEmployee')->willReturn(true);
		$employee = $this->createMock(IUser::class);
		$employee->method('isEnabled')->willReturn(true);
		$this->userManager->method('get')->willReturn($employee);
		$this->absenceService->expects($this->never())->method('createApprovedAbsenceForEmployeeByManager');

		$response = $this->controller->createEmployeeAbsence();
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertStringContainsString('YYYY-MM-DD', $response->getData()['error']);
	}

	public function testCreateEmployeeAbsenceReturnsConflictWhenMonthFinalized(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->request->method('getParams')->willReturn([
			'userId' => 'employee1',
			'type' => Absence::TYPE_SICK_LEAVE,
			'startDate' => '2026-07-28',
			'endDate' => '2026-07-29',
		]);
		$this->permissionService->method('canManageEmployee')->willReturn(true);
		$employee = $this->createMock(IUser::class);
		$employee->method('isEnabled')->willReturn(true);
		$this->userManager->method('get')->willReturn($employee);
		$this->monthClosureService->method('assertDateRangeMutable')
			->willThrowException(new \OCA\ArbeitszeitCheck\Exception\MonthFinalizedException('finalized'));
		$this->absenceService->expects($this->never())->method('createApprovedAbsenceForEmployeeByManager');

		$response = $this->controller->createEmployeeAbsence();
		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertFalse($response->getData()['success']);
	}

	public function testCreateEmployeeAbsenceSurfacesBusinessRuleErrorCode(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->request->method('getParams')->willReturn([
			'userId' => 'employee1',
			'type' => Absence::TYPE_VACATION,
			'startDate' => '2026-07-28',
			'endDate' => '2026-07-29',
		]);
		$this->permissionService->method('canManageEmployee')->willReturn(true);
		$employee = $this->createMock(IUser::class);
		$employee->method('isEnabled')->willReturn(true);
		$this->userManager->method('get')->willReturn($employee);

		$ex = new \OCA\ArbeitszeitCheck\Exception\BusinessRuleException(
			'Please enter vacation hours.',
			'ABSENCE_HOURS_CLIENT_REQUIRED'
		);
		$this->absenceService->method('createApprovedAbsenceForEmployeeByManager')->willThrowException($ex);

		$response = $this->controller->createEmployeeAbsence();
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$data = $response->getData();
		$this->assertFalse($data['success']);
		$this->assertSame('ABSENCE_HOURS_CLIENT_REQUIRED', $data['code']);
		$this->assertSame('ABSENCE_HOURS_CLIENT_REQUIRED', $data['error_code']);
	}

	public function testCreateEmployeeAbsenceDeniesNonManagers(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('employee1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->canAccessManagerDashboard = false;
		$this->isAdminAccess = false;
		$this->request->expects($this->never())->method('getParams');
		$this->absenceService->expects($this->never())->method('createApprovedAbsenceForEmployeeByManager');

		$response = $this->controller->createEmployeeAbsence();
		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testAtlasManagerPageSurfacesRedirectOrTemplate(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('mgr');
		$this->userSession->method('getUser')->willReturn($user);
		$this->permissionService->method('isAdmin')->willReturn(false);
		$this->permissionService->method('canAccessManagerDashboard')->willReturn(false);
		$this->urlGenerator->method('linkToRoute')->willReturn('/apps/arbeitszeitcheck/');

		foreach (['employeeTimeEntriesPage', 'employeeAbsencesPage', 'monthClosuresPage'] as $method) {
			$res = $this->controller->$method();
			$this->assertTrue(
				$res instanceof \OCP\AppFramework\Http\TemplateResponse
				|| $res instanceof \OCP\AppFramework\Http\RedirectResponse,
				$method
			);
		}
	}

	public function testAtlasManagerRemainingApiSurfaces(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('mgr');
		$this->userSession->method('getUser')->willReturn($user);
		$this->permissionService->method('isAdmin')->willReturn(false);
		$this->permissionService->method('canAccessManagerDashboard')->willReturn(true);
		$this->permissionService->method('canManageEmployee')->willReturn(false);
		$this->request->method('getParams')->willReturn([]);
		$this->request->method('getParam')->willReturn(null);

		$this->assertInstanceOf(JSONResponse::class, $this->controller->getManagedTeams());
		$this->assertInstanceOf(JSONResponse::class, $this->controller->getTeamOvertimeAlerts());
		$this->assertInstanceOf(JSONResponse::class, $this->controller->getPendingTimeEntryCorrections());
		$this->assertInstanceOf(JSONResponse::class, $this->controller->estimateEmployeeVacationHours());
		$this->assertInstanceOf(JSONResponse::class, $this->controller->getManagerAssignableProjectcheckProjects('emp'));
		$this->assertInstanceOf(JSONResponse::class, $this->controller->createEmployeeTimeEntry());
		$this->assertInstanceOf(JSONResponse::class, $this->controller->correctTimeEntry(1));
		$export = $this->controller->exportTeamOvertimeCsv();
		$this->assertTrue(
			$export instanceof JSONResponse || $export instanceof \OCP\AppFramework\Http\DataDownloadResponse
		);
	}

	public function testGetManagerAssignableProjectcheckProjectsReturnsForbiddenForOutOfScopeEmployee(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->canAccessManagerDashboard = true;
		$this->permissionService->method('canManageEmployee')->with('manager1', 'outsider')->willReturn(false);

		$response = $this->controller->getManagerAssignableProjectcheckProjects('outsider');
		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertFalse($response->getData()['success']);
		$this->assertStringContainsString('Access denied', $response->getData()['error']);
	}

	public function testRejectTimeEntryCorrectionReturnsForbiddenWhenNotInTeam(): void
	{
		$managerId = 'manager1';
		$otherUserId = 'otheruser';
		$entryId = 11;
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);
		$this->userSession->method('getUser')->willReturn($user);
		$this->permissionService->method('canDecideEntryApproval')->with($managerId, $otherUserId)->willReturn(false);

		$entry = new TimeEntry();
		$entry->setId($entryId);
		$entry->setUserId($otherUserId);
		$entry->setStatus(TimeEntry::STATUS_PENDING_APPROVAL);
		$entry->setStartTime(new \DateTime('2024-01-15 09:00:00'));
		$entry->setCreatedAt(new \DateTime());
		$entry->setUpdatedAt(new \DateTime());
		$this->timeEntryMapper->method('find')->willReturn($entry);

		$response = $this->controller->rejectTimeEntryCorrection($entryId, 'Nope');
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertFalse($response->getData()['success']);
		$this->assertSame('Time entry not found', $response->getData()['error']);
	}

	public function testCorrectTimeEntryReturnsForbiddenWhenNotInTeam(): void
	{
		$managerId = 'manager1';
		$otherUserId = 'otheruser';
		$entryId = 12;
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);
		$this->userSession->method('getUser')->willReturn($user);
		$this->permissionService->method('canManageEmployee')->with($managerId, $otherUserId)->willReturn(false);
		$this->request->method('getParams')->willReturn([
			'reason' => 'Manager correction for testing',
		]);

		$entry = new TimeEntry();
		$entry->setId($entryId);
		$entry->setUserId($otherUserId);
		$entry->setStatus(TimeEntry::STATUS_COMPLETED);
		$entry->setStartTime(new \DateTime('2024-01-15 09:00:00'));
		$entry->setEndTime(new \DateTime('2024-01-15 17:00:00'));
		$entry->setCreatedAt(new \DateTime());
		$entry->setUpdatedAt(new \DateTime());
		$this->timeEntryMapper->method('find')->willReturn($entry);

		$response = $this->controller->correctTimeEntry($entryId);
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertFalse($response->getData()['success']);
		$this->assertSame('Time entry not found', $response->getData()['error']);
	}

	/**
	 * BOLA oracle regression (Atlas web_api 2026-09-23): the scope check must run
	 * BEFORE the pending-status check. Previously an out-of-scope caller could
	 * distinguish exists+decided (409) from exists+pending (403) from absent (404).
	 */
	public function testApproveAbsenceDeniesBeforeConflictForOutOfScopeDecided(): void
	{
		$managerId = 'manager1';
		$employeeId = 'otheruser';
		$absenceId = 1;
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$this->userSession->method('getUser')->willReturn($user);

		$absence = new Absence();
		$absence->setId($absenceId);
		$absence->setUserId($employeeId);
		$absence->setStatus(Absence::STATUS_APPROVED);

		$this->absenceMapper->expects($this->once())
			->method('find')
			->with($absenceId)
			->willReturn($absence);
		$this->permissionService->expects($this->once())
			->method('canDecideEntryApproval')
			->with($managerId, $employeeId)
			->willReturn(false);
		$this->absenceService->expects($this->never())->method('approveAbsence');

		$response = $this->controller->approveAbsence($absenceId, 'Approved');
		$data = $response->getData();

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertFalse($data['success']);
		$this->assertSame('Absence not found', $data['error']);
		$this->assertArrayNotHasKey('error_code', $data);
	}

	public function testRejectAbsenceDeniesBeforeConflictForOutOfScopeDecided(): void
	{
		$managerId = 'manager1';
		$employeeId = 'otheruser';
		$absenceId = 1;
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$this->userSession->method('getUser')->willReturn($user);

		$absence = new Absence();
		$absence->setId($absenceId);
		$absence->setUserId($employeeId);
		$absence->setStatus(Absence::STATUS_REJECTED);

		$this->absenceMapper->expects($this->once())
			->method('find')
			->with($absenceId)
			->willReturn($absence);
		$this->permissionService->expects($this->once())
			->method('canDecideEntryApproval')
			->with($managerId, $employeeId)
			->willReturn(false);
		$this->absenceService->expects($this->never())->method('rejectAbsence');

		$response = $this->controller->rejectAbsence($absenceId, 'Nope');
		$data = $response->getData();

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertFalse($data['success']);
		$this->assertSame('Absence not found', $data['error']);
		$this->assertArrayNotHasKey('error_code', $data);
	}

	public function testApproveTimeEntryCorrectionDeniesBeforeConflictForOutOfScopeDecided(): void
	{
		$managerId = 'manager1';
		$otherUserId = 'otheruser';
		$entryId = 1;
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$this->userSession->method('getUser')->willReturn($user);
		$this->permissionService->method('canDecideEntryApproval')->with($managerId, $otherUserId)->willReturn(false);

		$entry = new TimeEntry();
		$entry->setId($entryId);
		$entry->setUserId($otherUserId);
		$entry->setStatus(TimeEntry::STATUS_COMPLETED);
		$entry->setStartTime(new \DateTime('2024-01-15 09:00:00'));
		$entry->setCreatedAt(new \DateTime());
		$entry->setUpdatedAt(new \DateTime());

		$this->timeEntryMapper->method('find')->willReturn($entry);

		$response = $this->controller->approveTimeEntryCorrection($entryId);
		$data = $response->getData();

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertFalse($data['success']);
		$this->assertSame('Time entry not found', $data['error']);
		$this->assertArrayNotHasKey('error_code', $data);
	}

	public function testRejectTimeEntryCorrectionDeniesBeforeConflictForOutOfScopeDecided(): void
	{
		$managerId = 'manager1';
		$otherUserId = 'otheruser';
		$entryId = 12;
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);

		$this->userSession->method('getUser')->willReturn($user);
		$this->permissionService->method('canDecideEntryApproval')->with($managerId, $otherUserId)->willReturn(false);

		$entry = new TimeEntry();
		$entry->setId($entryId);
		$entry->setUserId($otherUserId);
		$entry->setStatus(TimeEntry::STATUS_COMPLETED);
		$entry->setStartTime(new \DateTime('2024-01-15 09:00:00'));
		$entry->setCreatedAt(new \DateTime());
		$entry->setUpdatedAt(new \DateTime());

		$this->timeEntryMapper->method('find')->willReturn($entry);

		$response = $this->controller->rejectTimeEntryCorrection($entryId, 'Nope');
		$data = $response->getData();

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertFalse($data['success']);
		$this->assertSame('Time entry not found', $data['error']);
		$this->assertArrayNotHasKey('error_code', $data);
	}


	public function testGetManagedTeamsReturnsDtosAndSkipsBrokenTeams(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('mgr');
		$this->userSession->method('getUser')->willReturn($user);
		$this->isAdminAccess = false;
		$this->canAccessManagerDashboard = true;
		$this->teamResolver->method('useAppTeams')->willReturn(true);
		$this->teamManagerMapper->method('getTeamIdsForManager')->with('mgr')->willReturn([10, 11]);
		$this->teamMapper->method('getParentMap')->willReturn([10 => null, 11 => null]);

		$team = new \OCA\ArbeitszeitCheck\Db\Team();
		$team->setId(10);
		$team->setName('Engineering');
		$this->teamMapper->method('find')->willReturnCallback(static function (int $id) use ($team) {
			if ($id === 10) {
				return $team;
			}
			throw new \OCP\AppFramework\Db\DoesNotExistException('gone');
		});

		$d = $this->controller->getManagedTeams()->getData();
		$this->assertTrue($d['success']);
		$this->assertCount(1, $d['teams']);
		$this->assertSame(10, $d['teams'][0]['id']);
		$this->assertSame('Engineering', $d['teams'][0]['name']);
	}

	public function testMonthClosuresPageRedirectsWhenFeatureDisabled(): void
	{
		$this->config->method('getAppValue')->willReturn('0');
		$response = $this->controller->monthClosuresPage();
		$this->assertInstanceOf(\OCP\AppFramework\Http\RedirectResponse::class, $response);
	}

	public function testMonthClosuresPageRendersForManager(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('mgr');
		$this->userSession->method('getUser')->willReturn($user);
		$this->config->method('getAppValue')->willReturnCallback(static function ($app, $key, $default = '') {
			return $key === \OCA\ArbeitszeitCheck\Constants::CONFIG_MONTH_CLOSURE_ENABLED ? '1' : $default;
		});
		$this->isAdminAccess = false;
		$this->canAccessManagerDashboard = true;

		$response = $this->controller->monthClosuresPage();
		$this->assertInstanceOf(TemplateResponse::class, $response);
		$params = $response->getParams();
		$this->assertTrue($params['monthClosureEnabled']);
		$this->assertFalse($params['isAdmin']);
	}

	public function testMonthClosuresPageRedirectsForPlainEmployee(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('emp');
		$this->userSession->method('getUser')->willReturn($user);
		$this->config->method('getAppValue')->willReturnCallback(static function ($app, $key, $default = '') {
			return $key === \OCA\ArbeitszeitCheck\Constants::CONFIG_MONTH_CLOSURE_ENABLED ? '1' : $default;
		});
		$this->isAdminAccess = false;
		$this->canAccessManagerDashboard = false;

		$response = $this->controller->monthClosuresPage();
		$this->assertInstanceOf(\OCP\AppFramework\Http\RedirectResponse::class, $response);
	}

	public function testCreateEmployeeTimeEntryNormalizesProjectCheckId(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('mgr');
		$this->userSession->method('getUser')->willReturn($user);
		$this->canAccessManagerDashboard = true;
		$this->permissionService->method('canManageEmployee')->with('mgr', 'emp1')->willReturn(true);
		$target = $this->createMock(IUser::class);
		$target->method('isEnabled')->willReturn(true);
		$this->userManager->method('get')->with('emp1')->willReturn($target);

		$this->request->method('getParams')->willReturn([
			'userId' => 'emp1',
			'reason' => 'Retroactive entry after shift.',
			'startTime' => '2026-03-10T08:00:00',
			'endTime' => '2026-03-10T12:00:00+00:00',
			'projectCheckProjectId' => '42',
		]);

		$this->correctionService->expects($this->once())
			->method('createManagerRecordedEntry')
			->with(
				$this->isInstanceOf(TimeEntry::class),
				$this->callback(static function (array $proposal) {
					return ($proposal['projectCheckProjectId'] ?? null) === '42';
				}),
				'mgr',
				'Retroactive entry after shift.'
			)
			->willReturn(new TimeEntry());

		$d = $this->controller->createEmployeeTimeEntry()->getData();
		$this->assertTrue($d['success']);
	}

	public function testCreateEmployeeTimeEntryDropsInvalidProjectCheckId(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('mgr');
		$this->userSession->method('getUser')->willReturn($user);
		$this->canAccessManagerDashboard = true;
		$this->permissionService->method('canManageEmployee')->willReturn(true);
		$target = $this->createMock(IUser::class);
		$target->method('isEnabled')->willReturn(true);
		$this->userManager->method('get')->willReturn($target);

		$this->request->method('getParams')->willReturn([
			'userId' => 'emp1',
			'reason' => 'Retroactive entry after shift.',
			'startTime' => '2026-03-10T08:00:00',
			'endTime' => '2026-03-10T12:00:00',
			'projectCheckProjectId' => 'abc',
		]);

		$this->correctionService->expects($this->once())
			->method('createManagerRecordedEntry')
			->with(
				$this->isInstanceOf(TimeEntry::class),
				$this->callback(static function (array $proposal) {
					return !array_key_exists('projectCheckProjectId', $proposal);
				})
			)
			->willReturn(new TimeEntry());

		$d = $this->controller->createEmployeeTimeEntry()->getData();
		$this->assertTrue($d['success']);
	}


	/**
	 * B-4: the overtime CSV must contain a row per team member — the
	 * unassigned-$teamUserIds regression produced a silent header-only file.
	 */
	public function testExportTeamOvertimeCsvContainsMemberRows(): void
	{
		$managerId = 'manager1';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);
		$this->userSession->method('getUser')->willReturn($user);
		$this->canAccessManagerDashboard = true;

		$this->teamResolver->method('getTeamMemberIds')->with($managerId)->willReturn(['employee1']);
		$this->userManager->method('getDisplayName')->with('employee1')->willReturn('Employee One');
		$this->overtimeDisplayService->method('buildManagerMemberSnapshots')->with(['employee1'])->willReturn([
			'employee1' => [
				'balance' => 3.5,
				'balance_label' => 'credit',
				'traffic_light_state' => 'green',
				'bank_state' => 'active',
				'bank_fill_percent' => 12.5,
				'payout_eligible_hours' => 1.0,
				'needs_attention' => false,
			],
		]);
		$this->overtimeDisplayService->expects($this->never())->method('buildManagerMemberSnapshot');

		$response = $this->controller->exportTeamOvertimeCsv();
		$this->assertInstanceOf(\OCP\AppFramework\Http\DataDownloadResponse::class, $response);

		$csv = $response->render();
		$this->assertStringContainsString('employee1', $csv);
		$this->assertStringContainsString('Employee One', $csv);
		$this->assertStringContainsString('3.50', $csv);
	}

	/**
	 * B-4(b): months=N adds one delta column per month, capped at 24, and
	 * each column is computed via getCumulativeWorkDelta (one formula).
	 */
	public function testExportTeamOvertimeCsvMonthlyDeltas(): void
	{
		$managerId = 'manager1';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);
		$this->userSession->method('getUser')->willReturn($user);
		$this->canAccessManagerDashboard = true;

		$this->teamResolver->method('getTeamMemberIds')->with($managerId)->willReturn(['employee1']);
		$this->userManager->method('getDisplayName')->willReturn('Emp');
		$this->overtimeDisplayService->method('buildManagerMemberSnapshots')->willReturn([
			'employee1' => [
				'balance' => 0.0, 'balance_label' => '', 'traffic_light_state' => 'green',
				'bank_state' => '', 'bank_fill_percent' => null, 'payout_eligible_hours' => null,
				'needs_attention' => false,
			],
		]);

		$deltaCalls = 0;
		$this->overtimeService->method('getCumulativeWorkDelta')->willReturnCallback(
			function ($uid, $from, $to) use (&$deltaCalls) {
				$deltaCalls++;
				return 1.25;
			}
		);

		$response = $this->controller->exportTeamOvertimeCsv(3);
		$csv = $response->render();
		$this->assertSame(3, $deltaCalls, 'one getCumulativeWorkDelta call per month window per member');
		$this->assertMatchesRegularExpression('/delta_\d{4}-\d{2}_h/', $csv);
		// 3 delta columns → header carries three delta_ entries
		$this->assertSame(3, substr_count(explode("\n", $csv)[0], 'delta_'));
	}

	/** B-4(b): months is capped at 24. */
	public function testExportTeamOvertimeCsvCapsMonthsAt24(): void
	{
		$managerId = 'manager1';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);
		$this->userSession->method('getUser')->willReturn($user);
		$this->canAccessManagerDashboard = true;

		$this->teamResolver->method('getTeamMemberIds')->willReturn(['employee1']);
		$this->overtimeDisplayService->method('buildManagerMemberSnapshots')->willReturn([
			'employee1' => [
				'balance' => 0.0, 'balance_label' => '', 'traffic_light_state' => 'green',
				'bank_state' => '', 'bank_fill_percent' => null, 'payout_eligible_hours' => null,
				'needs_attention' => false,
			],
		]);
		$this->overtimeService->method('getCumulativeWorkDelta')->willReturn(0.0);

		$csv = $this->controller->exportTeamOvertimeCsv(99)->render();
		$this->assertSame(24, substr_count(explode("\n", $csv)[0], 'delta_'));
	}

	/** B-4: non-managers get a uniform 403, never a CSV. */
	public function testExportTeamOvertimeCsvForbiddenForNonManagers(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('employee1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->canAccessManagerDashboard = false;
		$this->isAdminAccess = false;

		$response = $this->controller->exportTeamOvertimeCsv();
		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	/**
	 * B-4(a): team absences aggregate per member x type, are CSV-injection
	 * safe, and only ever query the manager's own team ids.
	 */
	public function testExportTeamAbsencesCsvAggregatesAndEscapes(): void
	{
		$managerId = 'manager1';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);
		$this->userSession->method('getUser')->willReturn($user);
		$this->canAccessManagerDashboard = true;

		$this->teamResolver->method('getTeamMemberIds')->with($managerId)->willReturn(['employee1']);

		$a1 = new \OCA\ArbeitszeitCheck\Db\Absence();
		$a1->setUserId('employee1');
		$a1->setType(\OCA\ArbeitszeitCheck\Db\Absence::TYPE_VACATION);
		$a1->setDays(5.0);
		$a2 = new \OCA\ArbeitszeitCheck\Db\Absence();
		$a2->setUserId('employee1');
		$a2->setType(\OCA\ArbeitszeitCheck\Db\Absence::TYPE_VACATION);
		$a2->setDays(3.0);
		$a3 = new \OCA\ArbeitszeitCheck\Db\Absence();
		$a3->setUserId('employee1');
		$a3->setType(\OCA\ArbeitszeitCheck\Db\Absence::TYPE_SICK_LEAVE);
		$a3->setDays(1.0);

		// The mapper must be queried with the manager's team ids ONLY.
		$this->absenceMapper->expects($this->once())
			->method('findByUsersAndDateRange')
			->with(['employee1'], $this->anything(), $this->anything(), 'approved', null)
			->willReturn([$a1, $a2, $a3]);

		// Formula-injection display name must be '-prefixed.
		$this->userManager->method('getDisplayName')->with('employee1')->willReturn('=cmd|calc');

		$response = $this->controller->exportTeamAbsencesCsv('2024-01-01', '2024-12-31');
		$this->assertInstanceOf(\OCP\AppFramework\Http\DataDownloadResponse::class, $response);
		$csv = $response->render();

		$this->assertStringContainsString('employee1;\'=cmd|calc;;vacation;8.00;2', $csv);
		$this->assertStringContainsString('employee1;\'=cmd|calc;;sick_leave;1.00;1', $csv);
		$this->assertStringContainsString('team-absences-2024-01-01_bis_2024-12-31.csv',
			$response->getHeaders()['Content-Disposition'] ?? '');
	}

	/** B-4(a): invalid type rejected; inverted range rejected. */
	public function testExportTeamAbsencesCsvValidatesInputs(): void
	{
		$managerId = 'manager1';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($managerId);
		$this->userSession->method('getUser')->willReturn($user);
		$this->canAccessManagerDashboard = true;
		$this->teamResolver->method('getTeamMemberIds')->willReturn(['employee1']);

		$this->assertSame(Http::STATUS_BAD_REQUEST,
			$this->controller->exportTeamAbsencesCsv('2024-01-01', '2024-12-31', 'bogus_type')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST,
			$this->controller->exportTeamAbsencesCsv('2024-12-31', '2024-01-01')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST,
			$this->controller->exportTeamAbsencesCsv('2024-13-45', '2024-01-01')->getStatus());
	}

	/**
	 * Wire the happy-path collaborators the people overview aggregates from.
	 *
	 * @param list<string> $memberIds
	 */
	private function stubPeopleOverviewMembers(
		array $memberIds,
		array $violationsSev = [],
		array $pending = [],
		?callable $statsFn = null,
		?callable $snapshotFn = null,
	): void {
		$this->teamResolver->method('getTeamMemberIds')->willReturn($memberIds);
		$this->complianceViolationMapper->method('countUnresolvedByUserIdsPerSeverity')->willReturn($violationsSev);
		$this->absenceMapper->method('countPendingApprovalByUser')->willReturn($pending);
		$this->absenceMapper->method('findByUsersAndDateRange')->willReturn([]);
		$this->absenceService->method('getVacationStats')->willReturnCallback(
			$statsFn ?? static fn (string $uid, int $year): array => [
				'year' => $year,
				'vacation_year_label' => (string)$year,
				'entitlement' => 30.0,
				'carryover_days' => 0.0,
				'total_available' => 30.0,
				'used' => 10.0,
				'remaining' => 20.0,
				'vacation_unit' => Constants::VACATION_UNIT_DAYS,
				'vacation_hours_per_day' => 8.0,
				'vacation_year_error' => null,
			]
		);
		$this->overtimeDisplayService->method('buildManagerMemberSnapshots')->willReturnCallback(
			$snapshotFn ?? static fn (array $uids): array => array_fill_keys($uids, [
				'balance' => 2.5,
				'needs_attention' => false,
				'traffic_light_state' => 'green',
				'bank_state' => null,
				'payout_eligible_hours' => null,
			])
		);
		// Happy path is fully batched — a reverted per-row loop must fail loudly.
		$this->overtimeDisplayService->expects($this->never())->method('buildManagerMemberSnapshot');
		$this->userManager->method('getDisplayName')->willReturnCallback(static fn (string $uid): string => 'Name ' . $uid);
	}

	public function testPeopleOverviewRequiresManagerAccess(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('employee1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->canAccessManagerDashboard = false;

		$response = $this->controller->getPeopleOverview();

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertFalse($response->getData()['success']);
	}

	public function testPeopleOverviewRejectsInvalidYear(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->stubPeopleOverviewMembers(['employee1']);

		foreach ([1800, 2200] as $badYear) {
			$response = $this->controller->getPeopleOverview(null, $badYear);
			$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus(), "year=$badYear must be rejected");
			$this->assertFalse($response->getData()['success']);
		}
	}

	public function testPeopleOverviewManagerSeesTeamMembers(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->stubPeopleOverviewMembers(['zulu', 'alpha']);

		$response = $this->controller->getPeopleOverview(null, 2026);
		$data = $response->getData();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertTrue($data['success']);
		$this->assertSame('managed', $data['scope']);
		$this->assertSame(2026, $data['year']);
		$this->assertSame(2, $data['total']);
		$this->assertSame(0, $data['partialErrors']);
		// Sorted by display name: 'Name alpha' before 'Name zulu'.
		$this->assertSame(['alpha', 'zulu'], array_column($data['employees'], 'userId'));
		$row = $data['employees'][0];
		$this->assertSame(20.0, $row['vacation']['remaining']);
		$this->assertSame('days', $row['vacation']['unit']);
		$this->assertSame(2.5, $row['overtime']['balance']);
		$this->assertSame(0, $row['openViolations']);
		$this->assertSame(0, $row['pendingAbsences']);
	}

	public function testPeopleOverviewAdminGetsOrganizationScope(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('admin1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->isAdminAccess = true;
		$this->permissionService->method('listAppAccessUserIds')->willReturn(['orguser1', 'orguser2']);
		$this->stubPeopleOverviewMembers([]); // manager path must NOT be consulted
		$this->teamResolver->expects($this->never())->method('getTeamMemberIds');

		$response = $this->controller->getPeopleOverview(null, 2026);
		$data = $response->getData();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('organization', $data['scope']);
		$this->assertSame(2, $data['total']);
		$this->assertSame(['orguser1', 'orguser2'], array_column($data['employees'], 'userId'));
	}

	public function testPeopleOverviewExcludesDisabledAndDeletedMembers(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		// Ghost member row (deleted user) + disabled member must be excluded.
		$this->stubPeopleOverviewMembers(['employee1', 'ghost', 'offboarded']);
		$this->missingUsers['ghost'] = true;
		$this->disabledUsers['offboarded'] = true;

		$response = $this->controller->getPeopleOverview(null, 2026);
		$data = $response->getData();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['employee1'], array_column($data['employees'], 'userId'));
		$this->assertSame(1, $data['total']);
	}

	public function testPeopleOverviewEmployeeFilterInScope(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->stubPeopleOverviewMembers(['employee1', 'employee2']);

		$response = $this->controller->getPeopleOverview('employee2', 2026);
		$data = $response->getData();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(1, $data['total']);
		$this->assertSame(['employee2'], array_column($data['employees'], 'userId'));
	}

	public function testPeopleOverviewEmployeeFilterOutOfScopeDenied(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->stubPeopleOverviewMembers(['employee1']);
		$this->permissionService->expects($this->once())
			->method('logPermissionDenied')
			->with('manager1', 'view_people_overview_user_filter', 'user', 'foreign-user');

		$response = $this->controller->getPeopleOverview('foreign-user', 2026);

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertFalse($response->getData()['success']);
	}

	public function testPeopleOverviewEmployeeFilterGhostUserDenied(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		// 'ghost' is a stale member row (deleted account): excluded from the
		// enabled scope, so the filter must fail closed like any foreign uid.
		$this->stubPeopleOverviewMembers(['employee1', 'ghost']);
		$this->missingUsers['ghost'] = true;

		$response = $this->controller->getPeopleOverview('ghost', 2026);

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testPeopleOverviewPaginationSlicesAndClamps(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->stubPeopleOverviewMembers(['u-b', 'u-a', 'u-c']);

		// limit beyond MAX_LIST_LIMIT clamps; offset slices the sorted set.
		$response = $this->controller->getPeopleOverview(null, 2026, 1, 1);
		$data = $response->getData();

		$this->assertSame(3, $data['total']);
		$this->assertSame(1, $data['limit']);
		$this->assertSame(1, $data['offset']);
		$this->assertSame(['u-b'], array_column($data['employees'], 'userId'));
	}

	public function testPeopleOverviewCountsViolationsAndPendingAbsences(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->stubPeopleOverviewMembers(['employee1']);

		$this->complianceViolationMapper = $this->createMock(\OCA\ArbeitszeitCheck\Db\ComplianceViolationMapper::class);
		$this->complianceViolationMapper->method('countUnresolvedByUserIdsPerSeverity')
			->willReturn(['employee1' => ['warning' => 2, 'error' => 1]]);

		$this->absenceMapper = $this->createMock(AbsenceMapper::class);
		$this->absenceMapper->method('countPendingApprovalByUser')->willReturn(['employee1' => 1]);
		$this->absenceMapper->method('findByUsersAndDateRange')->willReturn([]);

		$controller = new ManagerController(
			'arbeitszeitcheck',
			$this->request,
			$this->absenceService,
			$this->timeTrackingService,
			$this->complianceService,
			$this->absenceMapper,
			$this->teamResolver,
			$this->permissionService,
			$this->teamMapper,
			$this->userSession,
			$this->userManager,
			$this->cspService,
			$this->l10n,
			$this->teamManagerMapper,
			$this->overtimeService,
			$this->overtimeDisplayService,
			$this->createMock(\OCA\ArbeitszeitCheck\Service\OvertimeBankService::class),
			$this->createMock(\OCA\ArbeitszeitCheck\Service\OvertimeTrafficLightService::class),
			$this->auditLogMapper,
			$this->notificationService,
			$this->timeEntryMapper,
			$this->urlGenerator,
			$this->config,
			$this->monthClosureGuard,
			$this->monthClosureService,
			$this->timeZoneService,
			$this->correctionService,
			$this->createMock(\OCA\ArbeitszeitCheck\Service\ProjectCheckIntegrationService::class),
			$this->createMock(\OCA\ArbeitszeitCheck\Service\LocaleFormatService::class),
			new NavigationFlagsService(
			$this->absenceMapper,
			$this->permissionService,
			$this->config
		),
			null,
			$this->oversightScopeService,
			$this->complianceViolationMapper,
			$this->teamPlanningService,
		);

		$response = $controller->getPeopleOverview(null, 2026);
		$row = $response->getData()['employees'][0];

		$this->assertSame(3, $row['openViolations']);
		$this->assertSame(1, $row['criticalViolations']);
		$this->assertSame(1, $row['pendingAbsences']);
	}

	public function testPeopleOverviewPartialErrorsKeepRowHonest(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->stubPeopleOverviewMembers(['employee1']);
		$this->absenceService = $this->createMock(AbsenceService::class);
		$this->absenceService->method('getVacationStats')->willThrowException(new \RuntimeException('boom'));
		$this->overtimeDisplayService = $this->createMock(\OCA\ArbeitszeitCheck\Service\OvertimeDisplayService::class);
		$this->overtimeDisplayService->method('buildManagerMemberSnapshots')
			->willThrowException(new \RuntimeException('boom'));
		$this->overtimeDisplayService->method('buildManagerMemberSnapshot')
			->willThrowException(new \RuntimeException('boom'));

		$controller = new ManagerController(
			'arbeitszeitcheck',
			$this->request,
			$this->absenceService,
			$this->timeTrackingService,
			$this->complianceService,
			$this->absenceMapper,
			$this->teamResolver,
			$this->permissionService,
			$this->teamMapper,
			$this->userSession,
			$this->userManager,
			$this->cspService,
			$this->l10n,
			$this->teamManagerMapper,
			$this->overtimeService,
			$this->overtimeDisplayService,
			$this->createMock(\OCA\ArbeitszeitCheck\Service\OvertimeBankService::class),
			$this->createMock(\OCA\ArbeitszeitCheck\Service\OvertimeTrafficLightService::class),
			$this->auditLogMapper,
			$this->notificationService,
			$this->timeEntryMapper,
			$this->urlGenerator,
			$this->config,
			$this->monthClosureGuard,
			$this->monthClosureService,
			$this->timeZoneService,
			$this->correctionService,
			$this->createMock(\OCA\ArbeitszeitCheck\Service\ProjectCheckIntegrationService::class),
			$this->createMock(\OCA\ArbeitszeitCheck\Service\LocaleFormatService::class),
			new NavigationFlagsService(
			$this->absenceMapper,
			$this->permissionService,
			$this->config
		),
			null,
			$this->oversightScopeService,
			$this->complianceViolationMapper,
			$this->teamPlanningService,
		);

		$response = $controller->getPeopleOverview(null, 2026);
		$data = $response->getData();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertTrue($data['success']);
		$this->assertSame(2, $data['partialErrors']);
		$this->assertNull($data['employees'][0]['vacation']);
		$this->assertNull($data['employees'][0]['overtime']);
	}

	public function testPeopleOverviewCountsApprovedUpcomingVacation(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->stubPeopleOverviewMembers(['employee1']);

		$future = new Absence();
		$future->setUserId('employee1');
		$future->setStartDate(new \DateTime('tomorrow +5 days'));
		$future->setDays(3.0);
		// An absence spanning today is returned by the overlap query but must
		// NOT count as upcoming (days already consumed are not "future").
		$spanning = new Absence();
		$spanning->setUserId('employee1');
		$spanning->setStartDate(new \DateTime('yesterday'));
		$spanning->setDays(9.0);

		$this->absenceMapper = $this->createMock(AbsenceMapper::class);
		$this->absenceMapper->method('countPendingApprovalByUser')->willReturn([]);
		$this->absenceMapper->method('findByUsersAndDateRange')->willReturn([$future, $spanning]);

		$controller = new ManagerController(
			'arbeitszeitcheck',
			$this->request,
			$this->absenceService,
			$this->timeTrackingService,
			$this->complianceService,
			$this->absenceMapper,
			$this->teamResolver,
			$this->permissionService,
			$this->teamMapper,
			$this->userSession,
			$this->userManager,
			$this->cspService,
			$this->l10n,
			$this->teamManagerMapper,
			$this->overtimeService,
			$this->overtimeDisplayService,
			$this->createMock(\OCA\ArbeitszeitCheck\Service\OvertimeBankService::class),
			$this->createMock(\OCA\ArbeitszeitCheck\Service\OvertimeTrafficLightService::class),
			$this->auditLogMapper,
			$this->notificationService,
			$this->timeEntryMapper,
			$this->urlGenerator,
			$this->config,
			$this->monthClosureGuard,
			$this->monthClosureService,
			$this->timeZoneService,
			$this->correctionService,
			$this->createMock(\OCA\ArbeitszeitCheck\Service\ProjectCheckIntegrationService::class),
			$this->createMock(\OCA\ArbeitszeitCheck\Service\LocaleFormatService::class),
			new NavigationFlagsService(
			$this->absenceMapper,
			$this->permissionService,
			$this->config
		),
			null,
			$this->oversightScopeService,
			$this->complianceViolationMapper,
			$this->teamPlanningService,
		);

		$response = $controller->getPeopleOverview(null, 2026);
		$row = $response->getData()['employees'][0];

		$this->assertSame(3.0, $row['vacation']['approvedUpcoming']);
	}

	public function testPeopleOverviewRejectsInvalidFilterAndSort(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->stubPeopleOverviewMembers(['employee1']);

		foreach (['bogus', 'NEEDS_ATTENTION ', 'all;drop'] as $i => $bad) {
			// 'NEEDS_ATTENTION ' normalizes to a valid value — only true
			// garbage must 400.
			if ($bad === 'NEEDS_ATTENTION ') {
				continue;
			}
			$response = $this->controller->getPeopleOverview(null, 2026, null, null, null, $bad);
			$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus(), "filter=$bad must be rejected");
		}
		foreach (['bogus', 'Violations!!'] as $bad) {
			$response = $this->controller->getPeopleOverview(null, 2026, null, null, null, null, $bad);
			$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus(), "sort=$bad must be rejected");
		}
		// Case-insensitive + trimmed enums are accepted.
		$response = $this->controller->getPeopleOverview(null, 2026, null, null, null, ' NEEDS_ATTENTION ', 'Violations');
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertSame('needs_attention', $data['filter']);
		$this->assertSame('violations', $data['sort']);
	}

	public function testPeopleOverviewSearchMatchesNameAndUidCaseInsensitive(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->stubPeopleOverviewMembers(['hupr01', 'schmi02', 'hupx77']);
		// display names are 'Name <uid>' — search 'hup' hits uids only.
		$response = $this->controller->getPeopleOverview(null, 2026, null, null, 'HUP');
		$data = $response->getData();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(2, $data['total']);
		$this->assertSame(['hupr01', 'hupx77'], array_column($data['employees'], 'userId'));
		$this->assertSame('HUP', $data['search']);

		// Display-name leg is case-insensitive too: 'name' (lowercase)
		// matches every stubbed display name 'Name <uid>'.
		$response = $this->controller->getPeopleOverview(null, 2026, null, null, 'name');
		$this->assertSame(3, $response->getData()['total']);

		// Search can never surface out-of-scope rows.
		$response = $this->controller->getPeopleOverview(null, 2026, null, null, 'foreign');
		$this->assertSame(0, $response->getData()['total']);
	}

	public function testPeopleOverviewFilterPendingAbsences(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->stubPeopleOverviewMembers(
			['a1', 'a2', 'a3'],
			[],
			['a2' => 1, 'a3' => 2]
		);

		$response = $this->controller->getPeopleOverview(null, 2026, null, null, null, 'pending_absences');
		$data = $response->getData();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(2, $data['total']);
		$this->assertSame(['a2', 'a3'], array_column($data['employees'], 'userId'));
	}

	public function testPeopleOverviewFilterNeedsAttention(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->stubPeopleOverviewMembers(
			['clean', 'viol', 'ot', 'vacerr'],
			['viol' => ['warning' => 1]],
			[],
			static function (string $uid, int $year): array {
				return [
					'year' => $year,
					'vacation_year_label' => (string)$year,
					'entitlement' => 30.0,
					'total_available' => 30.0,
					'used' => 10.0,
					'remaining' => 20.0,
					'vacation_unit' => Constants::VACATION_UNIT_DAYS,
					// Only 'vacerr' carries a config error.
					'vacation_year_error' => $uid === 'vacerr' ? 'missing_hire_date' : null,
				];
			},
			static function (array $uids): array {
				$map = [];
				foreach ($uids as $uid) {
					$map[$uid] = [
						'balance' => 2.5,
						// Only 'ot' trips the traffic light.
						'needs_attention' => $uid === 'ot',
						'traffic_light_state' => 'green',
						'bank_state' => null,
						'payout_eligible_hours' => null,
					];
				}
				return $map;
			}
		);

		$response = $this->controller->getPeopleOverview(null, 2026, null, null, null, 'needs_attention');
		$data = $response->getData();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(3, $data['total']);
		$this->assertSame(['viol', 'ot', 'vacerr'], array_column($data['employees'], 'userId'));
	}

	public function testPeopleOverviewSortViolationsDefaultAndExplicit(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->stubPeopleOverviewMembers(
			['aa', 'bb', 'cc'],
			['cc' => ['error' => 2], 'aa' => ['info' => 1]],
		);
		// Names: 'Name aa' < 'Name bb' < 'Name cc'.

		// Default sort = violations desc, then name asc.
		$response = $this->controller->getPeopleOverview(null, 2026);
		$this->assertSame(['cc', 'aa', 'bb'], array_column($response->getData()['employees'], 'userId'));

		// Explicit name sort.
		$response = $this->controller->getPeopleOverview(null, 2026, null, null, null, null, 'name');
		$this->assertSame(['aa', 'bb', 'cc'], array_column($response->getData()['employees'], 'userId'));
	}

	public function testPeopleOverviewSortVacationAndOvertimeNullsLast(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->stubPeopleOverviewMembers(
			['low', 'high', 'none'],
			[],
			[],
			static function (string $uid, int $year): array {
				return [
					'year' => $year,
					'vacation_year_label' => (string)$year,
					'entitlement' => 30.0,
					'total_available' => 30.0,
					'used' => 10.0,
					// 'none' has no remaining (unconfigured) — must sort last.
					'remaining' => $uid === 'high' ? 25.0 : ($uid === 'low' ? 5.0 : null),
					'vacation_unit' => Constants::VACATION_UNIT_DAYS,
					'vacation_year_error' => null,
				];
			},
			static function (array $uids): array {
				$map = [];
				foreach ($uids as $uid) {
					$map[$uid] = [
						'balance' => $uid === 'high' ? 9.0 : ($uid === 'low' ? 1.0 : null),
						'needs_attention' => false,
						'traffic_light_state' => 'green',
						'bank_state' => null,
						'payout_eligible_hours' => null,
					];
				}
				return $map;
			}
		);

		$response = $this->controller->getPeopleOverview(null, 2026, null, null, null, null, 'vacation');
		$this->assertSame(['high', 'low', 'none'], array_column($response->getData()['employees'], 'userId'));

		$response = $this->controller->getPeopleOverview(null, 2026, null, null, null, null, 'overtime');
		$this->assertSame(['high', 'low', 'none'], array_column($response->getData()['employees'], 'userId'));
	}

	public function testPeopleOverviewSearchIsClampedAndTotalReflectsFilteredSet(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->stubPeopleOverviewMembers(['a1', 'a2']);

		$long = str_repeat('x', 250) . 'a1';
		$response = $this->controller->getPeopleOverview(null, 2026, null, null, $long);
		$data = $response->getData();
		// Clamped to 200 chars — the trailing 'a1' needle is cut, no match.
		$this->assertSame(200, strlen($data['search']));
		$this->assertSame(0, $data['total']);
	}

	// ---------- convertEmployeeAbsenceToSick (spec: vacation-to-sick-conversion-2026-10) ----------

	private function managedVacation(int $id = 77, string $owner = 'bob'): \OCA\ArbeitszeitCheck\Db\Absence
	{
		$a = new \OCA\ArbeitszeitCheck\Db\Absence();
		$a->setId($id);
		$a->setUserId($owner);
		$a->setType(\OCA\ArbeitszeitCheck\Db\Absence::TYPE_VACATION);
		$a->setStatus(\OCA\ArbeitszeitCheck\Db\Absence::STATUS_APPROVED);
		$a->setStartDate(new \DateTime('-10 days'));
		$a->setEndDate(new \DateTime('-2 days'));
		$a->setDays(5.0);
		$a->setCreatedAt(new \DateTime('-30 days'));
		$a->setUpdatedAt(new \DateTime('-30 days'));
		return $a;
	}

	private function managerConvertParams(): array
	{
		return [
			'sickStart' => (new \DateTime('-8 days'))->format('Y-m-d'),
			'sickEnd' => (new \DateTime('-5 days'))->format('Y-m-d'),
			'expectedUpdatedAt' => '2026-10-28T12:00:00+02:00',
			'reason' => 'AU vorliegend',
		];
	}

	private function stubManagerActor(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager1');
		$this->userSession->method('getUser')->willReturn($user);
		$this->canAccessManagerDashboard = true;
	}

	public function testConvertEmployeeAbsenceToSickSuccess(): void
	{
		$this->stubManagerActor();
		$this->absenceMapper->method('find')->willReturn($this->managedVacation());
		$this->permissionService->method('canManageEmployee')->with('manager1', 'bob')->willReturn(true);
		$this->request->method('getParams')->willReturn($this->managerConvertParams());
		$payload = ['vacation' => ['id' => 77], 'sick' => ['id' => 90, 'status' => 'approved'], 'tail' => null];
		$this->absenceService->expects($this->once())
			->method('convertVacationToSick')
			->with(77, $this->callback(fn ($d) => $d['reason'] === 'AU vorliegend'), 'manager1', true)
			->willReturn($payload);

		$response = $this->controller->convertEmployeeAbsenceToSick(77);
		$data = $response->getData();
		$this->assertTrue($data['success']);
		$this->assertSame(90, $data['sick']['id']);
	}

	public function testConvertEmployeeAbsenceToSickScopeDenied(): void
	{
		$this->stubManagerActor();
		$this->absenceMapper->method('find')->willReturn($this->managedVacation());
		$this->permissionService->method('canManageEmployee')->willReturn(false);
		$this->absenceService->expects($this->never())->method('convertVacationToSick');

		$response = $this->controller->convertEmployeeAbsenceToSick(77);
		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testConvertEmployeeAbsenceToSickSelfTargetForbidden(): void
	{
		$this->stubManagerActor();
		$this->absenceMapper->method('find')->willReturn($this->managedVacation(78, 'manager1'));
		$this->absenceService->expects($this->never())->method('convertVacationToSick');

		$response = $this->controller->convertEmployeeAbsenceToSick(78);
		$data = $response->getData();
		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertTrue($data['selfTarget']);
		$this->assertSame('absences', $data['selfServiceArea']);
	}

	public function testConvertEmployeeAbsenceToSickNotFound(): void
	{
		$this->stubManagerActor();
		$this->absenceMapper->method('find')->willThrowException(new DoesNotExistException('x'));
		$response = $this->controller->convertEmployeeAbsenceToSick(999);
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testConvertEmployeeAbsenceToSickAccessDenied(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('nobody');
		$this->userSession->method('getUser')->willReturn($user);
		$this->canAccessManagerDashboard = false;
		$this->isAdminAccess = false;

		$response = $this->controller->convertEmployeeAbsenceToSick(77);
		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testConvertEmployeeAbsenceToSickLockContentionReturns423(): void
	{
		$this->stubManagerActor();
		$this->absenceMapper->method('find')->willReturn($this->managedVacation());
		$this->permissionService->method('canManageEmployee')->with('manager1', 'bob')->willReturn(true);
		$this->request->method('getParams')->willReturn($this->managerConvertParams());
		$this->absenceService->method('convertVacationToSick')
			->willThrowException(new \OCA\ArbeitszeitCheck\Exception\AbsenceMutationBusyException('held'));

		$response = $this->controller->convertEmployeeAbsenceToSick(77);
		$this->assertSame(Http::STATUS_LOCKED, $response->getStatus());
		$this->assertFalse($response->getData()['success']);
	}

	/* ------------------------------------------------------------------
	 * DC-06b (US-408 AC-5): GET /api/manager/employee-absences/estimate-days
	 * — manager-scoped day estimate, same shape as the self endpoint.
	 * ----------------------------------------------------------------- */

	private function stubEstimateParams(array $params): void
	{
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $k, $d = null) => $params[$k] ?? $d
		);
	}

	public function testEstimateEmployeeAbsenceDaysReturnsEstimate(): void
	{
		$this->stubManagerActor();
		$this->stubEstimateParams([
			'userId' => 'bob', 'startDate' => '2026-11-16', 'endDate' => '2026-11-20',
		]);
		$this->permissionService->method('canManageEmployee')->with('manager1', 'bob')->willReturn(true);
		$this->absenceService->expects($this->once())
			->method('estimateAbsenceDays')
			->with('bob', $this->isInstanceOf(\DateTime::class), $this->isInstanceOf(\DateTime::class))
			->willReturn(['days' => 4.0, 'basis' => 'weekday_schedule', 'single_day' => false]);

		$response = $this->controller->estimateEmployeeAbsenceDays();
		$data = $response->getData();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertTrue($data['success']);
		$this->assertSame(4.0, $data['days']);
		$this->assertSame('weekday_schedule', $data['basis']);
	}

	public function testEstimateEmployeeAbsenceDaysResolvesTargetNotActor(): void
	{
		// TH-09: the estimate must run against the *employee's* schedule —
		// never the manager's, never a self-scope fallback.
		$this->stubManagerActor();
		$this->stubEstimateParams([
			'userId' => 'bob', 'startDate' => '2026-11-16', 'endDate' => '2026-11-16',
		]);
		$this->permissionService->method('canManageEmployee')->with('manager1', 'bob')->willReturn(true);
		$this->absenceService->expects($this->once())
			->method('estimateAbsenceDays')
			->with('bob', $this->anything(), $this->anything())
			->willReturn(['days' => 1.0, 'basis' => 'weekdays_mon_fri', 'single_day' => true]);

		$data = $this->controller->estimateEmployeeAbsenceDays()->getData();
		$this->assertTrue($data['success']);
	}

	public function testEstimateEmployeeAbsenceDaysForbiddenOutOfScope(): void
	{
		$this->stubManagerActor();
		$this->stubEstimateParams([
			'userId' => 'stranger', 'startDate' => '2026-11-16', 'endDate' => '2026-11-20',
		]);
		$this->permissionService->method('canManageEmployee')->willReturn(false);
		$this->permissionService->expects($this->once())->method('logPermissionDenied');
		$this->absenceService->expects($this->never())->method('estimateAbsenceDays');

		$response = $this->controller->estimateEmployeeAbsenceDays();
		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertFalse($response->getData()['success']);
	}

	public function testEstimateEmployeeAbsenceDaysMissingParams(): void
	{
		$this->stubManagerActor();
		$this->stubEstimateParams(['userId' => 'bob']);
		$this->absenceService->expects($this->never())->method('estimateAbsenceDays');

		$response = $this->controller->estimateEmployeeAbsenceDays();
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testEstimateEmployeeAbsenceDaysBadDateFormat(): void
	{
		$this->stubManagerActor();
		$this->stubEstimateParams([
			'userId' => 'bob', 'startDate' => '16.11.2026', 'endDate' => '2026-11-20',
		]);
		$this->permissionService->method('canManageEmployee')->willReturn(true);
		$this->absenceService->expects($this->never())->method('estimateAbsenceDays');

		$response = $this->controller->estimateEmployeeAbsenceDays();
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testEstimateEmployeeAbsenceDaysGhostUid(): void
	{
		// api-security-patterns §2: scope check alone is not enough — a uid
		// that no longer exists must 404, not silently estimate.
		$this->stubManagerActor();
		$this->missingUsers['ghost'] = true;
		$this->stubEstimateParams([
			'userId' => 'ghost', 'startDate' => '2026-11-16', 'endDate' => '2026-11-20',
		]);
		$this->permissionService->method('canManageEmployee')->willReturn(true);
		$this->absenceService->expects($this->never())->method('estimateAbsenceDays');

		$response = $this->controller->estimateEmployeeAbsenceDays();
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	/* ------------------------------------------------------------------
	 * FA-MSHORTEN (US-407, DC-04): POST …/employee-absences/{id}/shorten
	 * ----------------------------------------------------------------- */

	private function managerShortenParams(array $overrides = []): array
	{
		return array_merge([
			'end_date' => (new \DateTime())->format('Y-m-d'),
			'expectedUpdatedAt' => '2026-10-28T12:00:00+02:00',
			'reason' => 'Employee returned early',
		], $overrides);
	}

	public function testShortenEmployeeAbsenceSuccess(): void
	{
		$this->stubManagerActor();
		$this->absenceMapper->method('find')->willReturn($this->managedVacation());
		$this->permissionService->method('canDecideEntryApproval')->with('manager1', 'bob')->willReturn(true);
		$this->request->method('getParams')->willReturn($this->managerShortenParams());
		$this->absenceService->expects($this->once())
			->method('managerShortenAbsence')
			->with(77, $this->callback(fn ($d) => $d['reason'] === 'Employee returned early'), 'manager1')
			->willReturn($this->managedVacation());

		$response = $this->controller->shortenEmployeeAbsence(77);
		$data = $response->getData();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertTrue($data['success']);
		$this->assertArrayHasKey('absence', $data);
	}

	public function testShortenEmployeeAbsenceUniform404OutOfScope(): void
	{
		// NN-05: out-of-scope collapses into the same 404 envelope as a
		// missing row — no existence oracle.
		$this->stubManagerActor();
		$this->absenceMapper->method('find')->willReturn($this->managedVacation());
		$this->permissionService->method('canDecideEntryApproval')->willReturn(false);
		$this->request->method('getParams')->willReturn($this->managerShortenParams());
		$this->absenceService->expects($this->never())->method('managerShortenAbsence');

		$response = $this->controller->shortenEmployeeAbsence(77);
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertFalse($response->getData()['success']);
	}

	public function testShortenEmployeeAbsenceNotFound(): void
	{
		$this->stubManagerActor();
		$this->absenceMapper->method('find')->willThrowException(new DoesNotExistException('x'));

		$response = $this->controller->shortenEmployeeAbsence(999);
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testShortenEmployeeAbsenceSelfTargetForbiddenForNonAdmin(): void
	{
		// Four-eyes: a regular manager must never mutate their own record
		// through the manager path (the admin exception is covered by the
		// entry-approval precedent).
		$this->stubManagerActor();
		$this->absenceMapper->method('find')->willReturn($this->managedVacation(77, 'manager1'));
		$this->isAdminAccess = false;
		$this->request->method('getParams')->willReturn($this->managerShortenParams());
		$this->absenceService->expects($this->never())->method('managerShortenAbsence');

		$response = $this->controller->shortenEmployeeAbsence(77);
		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testShortenEmployeeAbsenceSelfTargetAllowedForAdmin(): void
	{
		$this->stubManagerActor();
		$this->isAdminAccess = true;
		$this->absenceMapper->method('find')->willReturn($this->managedVacation(77, 'manager1'));
		$this->permissionService->method('canDecideEntryApproval')->willReturn(true);
		$this->request->method('getParams')->willReturn($this->managerShortenParams());
		$this->absenceService->expects($this->once())
			->method('managerShortenAbsence')
			->willReturn($this->managedVacation(77, 'manager1'));

		$response = $this->controller->shortenEmployeeAbsence(77);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testShortenEmployeeAbsenceMissingRequiredFields(): void
	{
		$this->stubManagerActor();
		$this->absenceMapper->method('find')->willReturn($this->managedVacation());
		$this->permissionService->method('canDecideEntryApproval')->willReturn(true);
		$this->request->method('getParams')->willReturn($this->managerShortenParams(['reason' => '']));
		$this->absenceService->expects($this->never())->method('managerShortenAbsence');

		$response = $this->controller->shortenEmployeeAbsence(77);
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('reason_required', $response->getData()['error_code']);
	}

	public function testShortenEmployeeAbsenceBadDateFormat(): void
	{
		$this->stubManagerActor();
		$this->absenceMapper->method('find')->willReturn($this->managedVacation());
		$this->permissionService->method('canDecideEntryApproval')->willReturn(true);
		$this->request->method('getParams')->willReturn(
			$this->managerShortenParams(['end_date' => '12.11.2026'])
		);
		$this->absenceService->expects($this->never())->method('managerShortenAbsence');

		$response = $this->controller->shortenEmployeeAbsence(77);
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testShortenEmployeeAbsenceRevisionStaleReturns409(): void
	{
		$this->stubManagerActor();
		$this->absenceMapper->method('find')->willReturn($this->managedVacation());
		$this->permissionService->method('canDecideEntryApproval')->willReturn(true);
		$this->request->method('getParams')->willReturn($this->managerShortenParams());
		$this->absenceService->method('managerShortenAbsence')
			->willThrowException(new \Exception('revision_stale'));

		$response = $this->controller->shortenEmployeeAbsence(77);
		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('revision_stale', $response->getData()['error_code']);
	}

	public function testShortenEmployeeAbsenceMonthFinalizedReturns409(): void
	{
		$this->stubManagerActor();
		$this->absenceMapper->method('find')->willReturn($this->managedVacation());
		$this->permissionService->method('canDecideEntryApproval')->willReturn(true);
		$this->request->method('getParams')->willReturn($this->managerShortenParams());
		$this->absenceService->method('managerShortenAbsence')
			->willThrowException(new \OCA\ArbeitszeitCheck\Exception\MonthFinalizedException('sealed'));

		$response = $this->controller->shortenEmployeeAbsence(77);
		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('month_finalized', $response->getData()['error_code']);
	}

	public function testShortenEmployeeAbsenceCancelRequestPendingReturns409(): void
	{
		$this->stubManagerActor();
		$this->absenceMapper->method('find')->willReturn($this->managedVacation());
		$this->permissionService->method('canDecideEntryApproval')->willReturn(true);
		$this->request->method('getParams')->willReturn($this->managerShortenParams());
		$this->absenceService->method('managerShortenAbsence')
			->willThrowException(new \Exception('cancel_request_pending'));

		$response = $this->controller->shortenEmployeeAbsence(77);
		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('cancel_request_pending', $response->getData()['error_code']);
	}

	public function testShortenEmployeeAbsenceEligibilityErrorsReturn422(): void
	{
		$this->stubManagerActor();
		$this->absenceMapper->method('find')->willReturn($this->managedVacation());
		$this->permissionService->method('canDecideEntryApproval')->willReturn(true);
		$this->request->method('getParams')->willReturn($this->managerShortenParams());
		$this->absenceService->method('managerShortenAbsence')
			->willThrowException(new \Exception('already_ended'));

		$response = $this->controller->shortenEmployeeAbsence(77);
		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertSame('already_ended', $response->getData()['error_code']);
	}

	// ── FM-04: manager manual close of open sessions ─────────────────────

	private function fm04Actor(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('mgr');
		$this->userSession->method('getUser')->willReturn($user);
		$this->canAccessManagerDashboard = true;
	}

	private function fm04OpenEntry(string $status = TimeEntry::STATUS_ACTIVE, string $uid = 'emp1'): TimeEntry
	{
		$entry = new TimeEntry();
		$entry->setId(77);
		$entry->setUserId($uid);
		$entry->setStatus($status);
		$entry->setStartTime(new \DateTime('2026-03-10 08:00:00'));
		$entry->setCreatedAt(new \DateTime('2026-03-10 08:00:00'));
		$entry->setUpdatedAt(new \DateTime('2026-03-10 08:05:00'));
		return $entry;
	}

	private function fm04Params(array $override = []): array
	{
		return array_merge([
			'endTime' => '2026-03-10T12:00:00',
			'reason' => 'Employee forgot to clock out.',
			'expectedUpdatedAt' => '2026-03-10T08:05:00+00:00',
		], $override);
	}

	public function testClockOutEmployeeTimeEntryForeignEntryUniform404(): void
	{
		$this->fm04Actor();
		$entry = $this->fm04OpenEntry();
		$this->timeEntryMapper->method('find')->willReturn($entry);
		$this->permissionService->method('canManageEmployee')->willReturn(false);
		$this->request->method('getParams')->willReturn($this->fm04Params());

		$r = $this->controller->clockOutEmployeeTimeEntry(77);
		$this->assertSame(Http::STATUS_NOT_FOUND, $r->getStatus());
	}

	public function testClockOutEmployeeTimeEntryNonexistentUniform404(): void
	{
		$this->fm04Actor();
		$this->timeEntryMapper->method('find')->willThrowException(new DoesNotExistException('nope'));
		$this->request->method('getParams')->willReturn($this->fm04Params());

		$r = $this->controller->clockOutEmployeeTimeEntry(999);
		// Existence oracle check: identical status and body shape as foreign-entry 404.
		$this->assertSame(Http::STATUS_NOT_FOUND, $r->getStatus());
		$this->assertArrayNotHasKey('entry', $r->getData());
	}

	public function testClockOutEmployeeTimeEntrySelfTargetForbidden(): void
	{
		$this->fm04Actor();
		$entry = $this->fm04OpenEntry(TimeEntry::STATUS_ACTIVE, 'mgr');
		$this->timeEntryMapper->method('find')->willReturn($entry);
		$this->request->method('getParams')->willReturn($this->fm04Params());

		$r = $this->controller->clockOutEmployeeTimeEntry(77);
		$this->assertSame(Http::STATUS_FORBIDDEN, $r->getStatus());
	}

	public function testClockOutEmployeeTimeEntryReasonValidation(): void
	{
		$this->fm04Actor();
		$entry = $this->fm04OpenEntry();
		$this->timeEntryMapper->method('find')->willReturn($entry);
		$this->permissionService->method('canManageEmployee')->willReturn(true);

		$this->request->method('getParams')->willReturn($this->fm04Params(['reason' => 'short']));
		$r = $this->controller->clockOutEmployeeTimeEntry(77);
		$d = $r->getData();
		$this->assertSame(Http::STATUS_BAD_REQUEST, $r->getStatus());
		$this->assertSame('invalid_reason', $d['error_code']);
		$this->assertArrayHasKey('reason', $d['fields']);
	}

	public function testClockOutEmployeeTimeEntryRejectsCompletedEntry(): void
	{
		$this->fm04Actor();
		$entry = $this->fm04OpenEntry(TimeEntry::STATUS_COMPLETED);
		$entry->setEndTime(new \DateTime('2026-03-10 12:00:00'));
		$this->timeEntryMapper->method('find')->willReturn($entry);
		$this->permissionService->method('canManageEmployee')->willReturn(true);
		$this->request->method('getParams')->willReturn($this->fm04Params());

		$r = $this->controller->clockOutEmployeeTimeEntry(77);
		$this->assertSame(Http::STATUS_CONFLICT, $r->getStatus());
		$this->assertSame('entry_not_open', $r->getData()['error_code']);
	}

	public function testClockOutEmployeeTimeEntryRejectsPendingCorrection(): void
	{
		$this->fm04Actor();
		$entry = $this->fm04OpenEntry(TimeEntry::STATUS_PENDING_APPROVAL);
		// A pending proposal lives inside the justification JSON — getSummary()
		// surfaces it as hasPendingProposal; the row carries pending_approval.
		$entry->setJustification(json_encode(['proposed' => ['endTime' => '2026-03-10T17:00:00']]));
		$this->timeEntryMapper->method('find')->willReturn($entry);
		$this->permissionService->method('canManageEmployee')->willReturn(true);
		$this->request->method('getParams')->willReturn($this->fm04Params());

		$r = $this->controller->clockOutEmployeeTimeEntry(77);
		$this->assertSame(Http::STATUS_CONFLICT, $r->getStatus());
		$this->assertSame('correction_pending', $r->getData()['error_code']);
	}

	public function testClockOutEmployeeTimeEntryCasMismatchConflict(): void
	{
		$this->fm04Actor();
		$entry = $this->fm04OpenEntry();
		$this->timeEntryMapper->method('find')->willReturn($entry);
		$this->permissionService->method('canManageEmployee')->willReturn(true);
		$this->request->method('getParams')->willReturn($this->fm04Params([
			'expectedUpdatedAt' => '1999-01-01T00:00:00+00:00',
		]));

		$r = $this->controller->clockOutEmployeeTimeEntry(77);
		$this->assertSame(Http::STATUS_CONFLICT, $r->getStatus());
		$this->assertSame('entry_modified', $r->getData()['error_code']);
	}


	public function testClockOutEmployeeTimeEntryMissingCasTokenConflict(): void
	{
		$this->fm04Actor();
		$entry = $this->fm04OpenEntry();
		$this->timeEntryMapper->method('find')->willReturn($entry);
		$this->permissionService->method('canManageEmployee')->willReturn(true);
		$this->request->method('getParams')->willReturn($this->fm04Params(['expectedUpdatedAt' => '']));

		$this->timeTrackingService->expects($this->never())->method('clockOutAt');
		$r = $this->controller->clockOutEmployeeTimeEntry(77);
		$this->assertSame(Http::STATUS_CONFLICT, $r->getStatus());
		$this->assertSame('missing_expected_updated_at', $r->getData()['error_code']);
	}

	public function testClockOutEmployeeTimeEntryDryRunPreflightsWithoutWriteOrReason(): void
	{
		$this->fm04Actor();
		$entry = $this->fm04OpenEntry();
		$this->timeEntryMapper->method('find')->willReturn($entry);
		$this->timeEntryMapper->method('findOverlapping')->willReturn([]);
		$this->permissionService->method('canManageEmployee')->willReturn(true);
		$this->request->method('getParams')->willReturn($this->fm04Params([
			'dryRun' => '1',
			'reason' => '',
		]));

		$this->timeTrackingService->expects($this->never())->method('clockOutAt');
		$this->timeTrackingService->expects($this->never())->method('completePausedEntry');
		$this->notificationService->expects($this->never())->method('notifyTimeEntryManagerClockOut');

		$r = $this->controller->clockOutEmployeeTimeEntry(77);
		$d = $r->getData();
		$this->assertTrue($d['success']);
		$this->assertTrue($d['dryRun']);
		$this->assertGreaterThan(0.0, $d['preview']['gross_hours']);
		$this->assertSame('before_automatic_break_adjustments', $d['preview']['estimate_note']);
	}

	public function testClockOutEmployeeTimeEntryRejectsFutureEnd(): void
	{
		$this->fm04Actor();
		$entry = $this->fm04OpenEntry();
		$entry->setStartTime(new \DateTime('-2 hours'));
		$this->timeEntryMapper->method('find')->willReturn($entry);
		$this->permissionService->method('canManageEmployee')->willReturn(true);
		$this->request->method('getParams')->willReturn($this->fm04Params([
			'endTime' => (new \DateTime('+2 hours'))->format('c'),
		]));

		$r = $this->controller->clockOutEmployeeTimeEntry(77);
		$this->assertSame(Http::STATUS_BAD_REQUEST, $r->getStatus());
		$this->assertSame('invalid_end_time', $r->getData()['error_code']);
	}

	public function testClockOutEmployeeTimeEntryRejectsEndBeforeStart(): void
	{
		$this->fm04Actor();
		$entry = $this->fm04OpenEntry();
		$entry->setStartTime(new \DateTime('-1 hour'));
		$this->timeEntryMapper->method('find')->willReturn($entry);
		$this->permissionService->method('canManageEmployee')->willReturn(true);
		$this->request->method('getParams')->willReturn($this->fm04Params([
			'endTime' => (new \DateTime('-2 hours'))->format('c'),
		]));

		$r = $this->controller->clockOutEmployeeTimeEntry(77);
		$this->assertSame(Http::STATUS_BAD_REQUEST, $r->getStatus());
		$this->assertSame('invalid_end_time', $r->getData()['error_code']);
	}

	public function testClockOutEmployeeTimeEntryActiveHappyPathDelegatesAndNotifies(): void
	{
		$this->fm04Actor();
		$entry = $this->fm04OpenEntry();
		$this->timeEntryMapper->method('find')->willReturn($entry);
		$this->permissionService->method('canManageEmployee')->willReturn(true);
		$this->request->method('getParams')->willReturn($this->fm04Params());

		$this->timeTrackingService->expects($this->once())
			->method('clockOutAt')
			->with(
				'emp1',
				77,
				$this->isInstanceOf(\DateTimeInterface::class),
				'mgr', // performedBy — audit actor
				'manager_clock_out',
				'manager_clock_out',
				$this->callback(static function (array $meta): bool {
					return ($meta['manager_clock_out_reason'] ?? null) === 'Employee forgot to clock out.'
						&& ($meta['performed_by'] ?? null) === 'mgr'
						&& ($meta['original_status'] ?? null) === TimeEntry::STATUS_ACTIVE;
				})
			)
			->willReturn($entry);
		$this->timeTrackingService->expects($this->never())->method('completePausedEntry');

		$this->notificationService->expects($this->once())
			->method('notifyTimeEntryManagerClockOut')
			->with('emp1', $this->anything(), $this->anything(), 'Employee forgot to clock out.');

		$r = $this->controller->clockOutEmployeeTimeEntry(77);
		$this->assertTrue($r->getData()['success']);
	}

	public function testClockOutEmployeeTimeEntryPausedDelegatesToPausedPath(): void
	{
		$this->fm04Actor();
		$entry = $this->fm04OpenEntry(TimeEntry::STATUS_PAUSED);
		$this->timeEntryMapper->method('find')->willReturn($entry);
		$this->permissionService->method('canManageEmployee')->willReturn(true);
		$this->request->method('getParams')->willReturn($this->fm04Params());

		$this->timeTrackingService->expects($this->once())
			->method('completePausedEntry')
			->with('emp1', 77, $this->isInstanceOf(\DateTime::class), 'mgr', 'manager_clock_out')
			->willReturn($entry);
		$this->timeTrackingService->expects($this->never())->method('clockOutAt');

		$r = $this->controller->clockOutEmployeeTimeEntry(77);
		$this->assertTrue($r->getData()['success']);
	}

	public function testClockOutEmployeeTimeEntryNotificationFailureNonBlocking(): void
	{
		$this->fm04Actor();
		$entry = $this->fm04OpenEntry();
		$this->timeEntryMapper->method('find')->willReturn($entry);
		$this->permissionService->method('canManageEmployee')->willReturn(true);
		$this->request->method('getParams')->willReturn($this->fm04Params());
		$this->timeTrackingService->method('clockOutAt')->willReturn($entry);
		$this->notificationService->method('notifyTimeEntryManagerClockOut')
			->willThrowException(new \RuntimeException('notification backend down'));

		$r = $this->controller->clockOutEmployeeTimeEntry(77);
		$this->assertTrue($r->getData()['success'], 'notification failure must never fail the close');
	}
}

