<?php

declare(strict_types=1);

/**
 * Admin controller for the arbeitszeitcheck app
 *
 * @copyright Copyright (c) 2024, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Controller;

use OCA\ArbeitszeitCheck\Service\DbLockGuard;
use OCA\ArbeitszeitCheck\Support\AbsenceTypeCatalog;

use OCA\ArbeitszeitCheck\Support\SplitServiceAccounting;
use OCA\ArbeitszeitCheck\Support\WeekdaySchedule;
use OCA\ArbeitszeitCheck\Constants;
use OCA\ArbeitszeitCheck\Db\TimeEntryMapper;
use OCA\ArbeitszeitCheck\Db\ComplianceViolationMapper;
use OCA\ArbeitszeitCheck\Db\UserWorkingTimeModelMapper;
use OCA\ArbeitszeitCheck\Db\WorkingTimeModelMapper;
use OCA\ArbeitszeitCheck\Db\AuditLog;
use OCA\ArbeitszeitCheck\Db\AuditLogMapper;
use OCA\ArbeitszeitCheck\Db\UserSettingsMapper;
use OCA\ArbeitszeitCheck\Db\VacationYearBalanceMapper;
use OCA\ArbeitszeitCheck\Db\Team;
use OCA\ArbeitszeitCheck\Db\TeamMapper;
use OCA\ArbeitszeitCheck\Db\TeamMemberMapper;
use OCA\ArbeitszeitCheck\Db\TeamManagerMapper;
use OCA\ArbeitszeitCheck\Db\TariffRuleModule;
use OCA\ArbeitszeitCheck\Db\TariffRuleModuleMapper;
use OCA\ArbeitszeitCheck\Db\TariffRuleSet;
use OCA\ArbeitszeitCheck\Db\TariffRuleSetMapper;
use OCA\ArbeitszeitCheck\Db\UserVacationPolicyAssignment;
use OCA\ArbeitszeitCheck\Db\UserVacationPolicyAssignmentMapper;
use OCA\ArbeitszeitCheck\Exception\AdminUserProfileUpdateException;
use OCA\ArbeitszeitCheck\Exception\BusinessRuleException;
use OCA\ArbeitszeitCheck\Exception\InvalidEmployeeListFilterException;
use OCA\ArbeitszeitCheck\Service\AdminEmployeeDirectoryService;
use OCA\ArbeitszeitCheck\Service\AdminUserProfileUpdateService;
use OCA\ArbeitszeitCheck\Service\AuditLogPresenter;
use OCA\ArbeitszeitCheck\Service\CSPService;
use OCA\ArbeitszeitCheck\Db\Holiday;
use OCA\ArbeitszeitCheck\Db\HolidayMapper;
use OCA\ArbeitszeitCheck\Service\HolidayAdminService;
use OCA\ArbeitszeitCheck\Service\HolidayService;
use OCA\ArbeitszeitCheck\Service\LayeredVacationConflictException;
use OCA\ArbeitszeitCheck\Service\LayeredVacationDefaultsService;
use OCA\ArbeitszeitCheck\Service\LayeredVacationNotFoundException;
use OCA\ArbeitszeitCheck\Service\LayeredVacationValidationException;
use OCA\ArbeitszeitCheck\Service\VacationAllocationService;
use OCA\ArbeitszeitCheck\Service\VacationEntitlementEngine;
use OCA\ArbeitszeitCheck\Service\VacationProrationService;
use OCA\ArbeitszeitCheck\Service\VacationYearWindowResolver;
use OCA\ArbeitszeitCheck\Service\UserOvertimeSettingsService;
use OCA\ArbeitszeitCheck\Service\UserEmploymentSettingsService;
use OCA\ArbeitszeitCheck\Service\TimeCaptureMethodService;
use OCA\ArbeitszeitCheck\Service\PermissionService;
use OCA\ArbeitszeitCheck\Service\LocaleFormatService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use OCA\ArbeitszeitCheck\Support\HolidayCatalogResolver;
use OCA\ArbeitszeitCheck\Support\LaborLawProfileFactory;
use OCA\ArbeitszeitCheck\Support\OpeningBalanceYearValidator;
use OCA\ArbeitszeitCheck\Support\PeopleSearchQuery;
use OCA\ArbeitszeitCheck\Support\RegionRegistry;
use OCA\ArbeitszeitCheck\Support\SchemaHealth;
use OCA\ArbeitszeitCheck\Support\StrictYmdDates;
use OCA\ArbeitszeitCheck\Support\TariffRuleModuleValidator;
use OCA\ArbeitszeitCheck\Support\UserDirectorySearch;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IAppConfig;
use OCP\DB\Exception as DBException;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUser;
use OCP\IUserSession;
use OCP\IURLGenerator;
use OCP\IL10N;
use OCP\Util;

/**
 * Admin controller – all routes require ArbeitszeitCheck app-admin privileges.
 *
 * Every public action MUST carry #[NoAdminRequired] so Nextcloud's
 * SecurityMiddleware does not demand a system admin. AppAdminMiddleware
 * then enforces PermissionService::isAdmin() (system admin OR delegated
 * app administrator from app_admin_user_ids).
	 * unique-conflict:ok — the only unique-table insert (tariff rule set) sits in atomic() whose enclosing catch checks isUniqueConstraintViolation and returns the duplicate response; update endpoints reject unique-column mutation (tariffCode/version forbidden); member/manager link writes go through mappers that catch REASON_UNIQUE_CONSTRAINT_VIOLATION idempotently; other flagged sites write non-unique-indexed tables or are idempotent catch-and-log migration inserts.
 */
class AdminController extends Controller
{
	use CSPTrait;
	use PageShellTrait;
	use TTransactional;
	private const MAX_NOTIFICATION_RECIPIENTS = 20;
	private const MAX_NOTIFICATION_RECIPIENT_LENGTH = 254;
	private const MAX_NOTIFICATION_RECIPIENTS_RAW_LENGTH = 4000;

	/** Hard cap on candidate users scanned by getDashboardEmployees to bound memory/CPU. */
	private const DASHBOARD_EMPLOYEES_MAX_SCAN = 5000;

	/** Maximum length of the search string for getDashboardEmployees. */
	private const DASHBOARD_EMPLOYEES_MAX_SEARCH_LENGTH = 200;

	/** Max date range for admin exports (prevents heavy queries / DoS) */
	private TimeEntryMapper $timeEntryMapper;
	private ComplianceViolationMapper $violationMapper;
	private UserWorkingTimeModelMapper $userWorkingTimeModelMapper;
	private WorkingTimeModelMapper $workingTimeModelMapper;
	private AuditLogMapper $auditLogMapper;
	private ?\OCA\ArbeitszeitCheck\Service\AbsenceNotificationMailService $absenceNotificationMailService = null;
	private IUserManager $userManager;
	private IAppConfig $appConfig;
	private ?\OCP\IAppConfig $coreAppConfig = null;
	protected IL10N $l10n;
	private UserSettingsMapper $userSettingsMapper;
	private TeamMapper $teamMapper;
	private TeamMemberMapper $teamMemberMapper;
	private TeamManagerMapper $teamManagerMapper;
	private IGroupManager $groupManager;
	private IAppManager $appManager;
	protected IUserSession $userSession;
	protected IURLGenerator $urlGenerator;
	protected PermissionService $permissionService;
	protected LocaleFormatService $localeFormat;
	private HolidayMapper $holidayMapper;
	private HolidayService $holidayCalendarService;
	private HolidayAdminService $holidayAdminService;
	private VacationYearBalanceMapper $vacationYearBalanceMapper;
	private VacationAllocationService $vacationAllocationService;
	private TariffRuleSetMapper $tariffRuleSetMapper;
	private TariffRuleModuleMapper $tariffRuleModuleMapper;
	private UserVacationPolicyAssignmentMapper $userVacationPolicyAssignmentMapper;
	private VacationEntitlementEngine $vacationEntitlementEngine;
	private LayeredVacationDefaultsService $layeredVacationDefaultsService;
	private UserOvertimeSettingsService $userOvertimeSettingsService;
	private UserEmploymentSettingsService $userEmploymentSettingsService;
	private VacationProrationService $vacationProrationService;
	private TimeCaptureMethodService $timeCaptureMethodService;
	private AdminUserProfileUpdateService $adminUserProfileUpdateService;
	private AdminEmployeeDirectoryService $adminEmployeeDirectoryService;
	private AuditLogPresenter $auditLogPresenter;
	private IDBConnection $db;
	private ?LaborLawProfileFactory $laborLawProfileFactory;
	private ?\OCP\IConfig $config;
	private ?\OCP\Lock\ILockingProvider $lockingProvider;
	private ?\OCA\ArbeitszeitCheck\Service\VacationUnitMigrationService $vacationUnitMigrationService;
	private ?\OCA\ArbeitszeitCheck\Service\AdminBatchMutationService $adminBatchMutationService;
	private ?\OCA\ArbeitszeitCheck\Service\OvertimeAdjustmentService $overtimeAdjustmentService;

	private const AUDIT_LOG_PAGE_SIZE = 50;

	public function __construct(
		string $appName,
		IRequest $request,
		TimeEntryMapper $timeEntryMapper,
		ComplianceViolationMapper $violationMapper,
		UserWorkingTimeModelMapper $userWorkingTimeModelMapper,
		WorkingTimeModelMapper $workingTimeModelMapper,
		AuditLogMapper $auditLogMapper,
		IUserManager $userManager,
		IAppConfig $appConfig,
		UserSettingsMapper $userSettingsMapper,
		TeamMapper $teamMapper,
		TeamMemberMapper $teamMemberMapper,
		TeamManagerMapper $teamManagerMapper,
		IGroupManager $groupManager,
		IAppManager $appManager,
		IUserSession $userSession,
		CSPService $cspService,
		IL10N $l10n,
		IURLGenerator $urlGenerator,
		HolidayMapper $holidayMapper,
		HolidayService $holidayCalendarService,
		HolidayAdminService $holidayAdminService,
		VacationYearBalanceMapper $vacationYearBalanceMapper,
		VacationAllocationService $vacationAllocationService,
		TariffRuleSetMapper $tariffRuleSetMapper,
		TariffRuleModuleMapper $tariffRuleModuleMapper,
		UserVacationPolicyAssignmentMapper $userVacationPolicyAssignmentMapper,
		VacationEntitlementEngine $vacationEntitlementEngine,
		LayeredVacationDefaultsService $layeredVacationDefaultsService,
		UserOvertimeSettingsService $userOvertimeSettingsService,
		UserEmploymentSettingsService $userEmploymentSettingsService,
		VacationProrationService $vacationProrationService,
		TimeCaptureMethodService $timeCaptureMethodService,
		AdminUserProfileUpdateService $adminUserProfileUpdateService,
		AdminEmployeeDirectoryService $adminEmployeeDirectoryService,
		AuditLogPresenter $auditLogPresenter,
		PermissionService $permissionService,
		LocaleFormatService $localeFormat,
		IDBConnection $db,
		?LaborLawProfileFactory $laborLawProfileFactory = null,
		?\OCP\IConfig $config = null,
		?\OCP\Lock\ILockingProvider $lockingProvider = null,
		?\OCA\ArbeitszeitCheck\Service\VacationUnitMigrationService $vacationUnitMigrationService = null,
		?\OCA\ArbeitszeitCheck\Service\AdminBatchMutationService $adminBatchMutationService = null,
		?\OCA\ArbeitszeitCheck\Service\OvertimeAdjustmentService $overtimeAdjustmentService = null,
		?\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver $breakPolicyResolver = null,
		?\OCA\ArbeitszeitCheck\Support\BreakPolicyStore $breakPolicyStore = null,
		?\OCA\ArbeitszeitCheck\Service\TimeZoneService $timeZoneService = null,
		?\OCA\ArbeitszeitCheck\ConfigTransfer\TransferReceiptStore $transferReceiptStore = null,
		?\OCA\ArbeitszeitCheck\Service\UserWorkingTimeAssignmentService $userWorkingTimeAssignmentService = null,
		?\OCA\ArbeitszeitCheck\Service\CalculationProofExportService $calculationProofExportService = null,
		?\OCA\ArbeitszeitCheck\Service\WorkforcePolicyService $workforcePolicyService = null,
		?\OCA\ArbeitszeitCheck\Service\YearEndResetService $yearEndResetService = null,
		?\OCA\ArbeitszeitCheck\Service\HolidayRuleService $holidayRuleService = null,
		?\OCA\ArbeitszeitCheck\Service\AbsenceNotificationMailService $absenceNotificationMailService = null,
		?\OCP\IAppConfig $coreAppConfig = null,
	) {
		parent::__construct($appName, $request);
		$this->timeEntryMapper = $timeEntryMapper;
		$this->violationMapper = $violationMapper;
		$this->userWorkingTimeModelMapper = $userWorkingTimeModelMapper;
		$this->workingTimeModelMapper = $workingTimeModelMapper;
		$this->auditLogMapper = $auditLogMapper;
		$this->userManager = $userManager;
		$this->appConfig = $appConfig;
		$this->userSettingsMapper = $userSettingsMapper;
		$this->teamMapper = $teamMapper;
		$this->teamMemberMapper = $teamMemberMapper;
		$this->teamManagerMapper = $teamManagerMapper;
		$this->groupManager = $groupManager;
		$this->appManager = $appManager;
		$this->userSession = $userSession;
		$this->l10n = $l10n;
		$this->urlGenerator = $urlGenerator;
		$this->holidayMapper = $holidayMapper;
		$this->holidayCalendarService = $holidayCalendarService;
		$this->holidayAdminService = $holidayAdminService;
		$this->vacationYearBalanceMapper = $vacationYearBalanceMapper;
		$this->vacationAllocationService = $vacationAllocationService;
		$this->tariffRuleSetMapper = $tariffRuleSetMapper;
		$this->tariffRuleModuleMapper = $tariffRuleModuleMapper;
		$this->userVacationPolicyAssignmentMapper = $userVacationPolicyAssignmentMapper;
		$this->vacationEntitlementEngine = $vacationEntitlementEngine;
		$this->layeredVacationDefaultsService = $layeredVacationDefaultsService;
		$this->userOvertimeSettingsService = $userOvertimeSettingsService;
		$this->userEmploymentSettingsService = $userEmploymentSettingsService;
		$this->vacationProrationService = $vacationProrationService;
		$this->timeCaptureMethodService = $timeCaptureMethodService;
		$this->adminUserProfileUpdateService = $adminUserProfileUpdateService;
		$this->adminEmployeeDirectoryService = $adminEmployeeDirectoryService;
		$this->auditLogPresenter = $auditLogPresenter;
		$this->permissionService = $permissionService;
		$this->localeFormat = $localeFormat;
		$this->db = $db;
		$this->laborLawProfileFactory = $laborLawProfileFactory;
		$this->config = $config;
		$this->lockingProvider = $lockingProvider;
		$this->vacationUnitMigrationService = $vacationUnitMigrationService;
		$this->adminBatchMutationService = $adminBatchMutationService;
		$this->overtimeAdjustmentService = $overtimeAdjustmentService;
		$this->breakPolicyResolver = $breakPolicyResolver;
		$this->breakPolicyStore = $breakPolicyStore;
		$this->timeZoneService = $timeZoneService;
		$this->transferReceiptStore = $transferReceiptStore;
		$this->userWorkingTimeAssignmentService = $userWorkingTimeAssignmentService;
		$this->calculationProofExportService = $calculationProofExportService;
		$this->workforcePolicyService = $workforcePolicyService;
		$this->yearEndResetService = $yearEndResetService;
		$this->holidayRuleService = $holidayRuleService;
		$this->absenceNotificationMailService = $absenceNotificationMailService;
		$this->coreAppConfig = $coreAppConfig;
		$this->setCspService($cspService);
	}

	private ?\OCA\ArbeitszeitCheck\Service\HolidayRuleService $holidayRuleService = null;

	private function holidayRuleService(): \OCA\ArbeitszeitCheck\Service\HolidayRuleService
	{
		if ($this->holidayRuleService === null) {
			$this->holidayRuleService = \OCP\Server::get(
				\OCA\ArbeitszeitCheck\Service\HolidayRuleService::class
			);
		}
		return $this->holidayRuleService;
	}

	private ?\OCA\ArbeitszeitCheck\Service\UserWorkingTimeAssignmentService $userWorkingTimeAssignmentService = null;

	private function userWorkingTimeAssignmentService(): \OCA\ArbeitszeitCheck\Service\UserWorkingTimeAssignmentService
	{
		if ($this->userWorkingTimeAssignmentService === null) {
			$this->userWorkingTimeAssignmentService = \OCP\Server::get(
				\OCA\ArbeitszeitCheck\Service\UserWorkingTimeAssignmentService::class
			);
		}
		return $this->userWorkingTimeAssignmentService;
	}

	private ?\OCA\ArbeitszeitCheck\Service\WorkforcePolicyService $workforcePolicyService = null;
	private ?\OCA\ArbeitszeitCheck\Service\YearEndResetService $yearEndResetService = null;

	private function workforcePolicyService(): \OCA\ArbeitszeitCheck\Service\WorkforcePolicyService
	{
		if ($this->workforcePolicyService === null) {
			$this->workforcePolicyService = \OCP\Server::get(
				\OCA\ArbeitszeitCheck\Service\WorkforcePolicyService::class
			);
		}
		return $this->workforcePolicyService;
	}

	private function yearEndResetService(): \OCA\ArbeitszeitCheck\Service\YearEndResetService
	{
		return $this->yearEndResetService ??= \OCP\Server::get(\OCA\ArbeitszeitCheck\Service\YearEndResetService::class);
	}

	private ?\OCA\ArbeitszeitCheck\Service\CalculationProofExportService $calculationProofExportService = null;

	private function calculationProofExportService(): \OCA\ArbeitszeitCheck\Service\CalculationProofExportService
	{
		if ($this->calculationProofExportService === null) {
			$this->calculationProofExportService = \OCP\Server::get(
				\OCA\ArbeitszeitCheck\Service\CalculationProofExportService::class
			);
		}
		return $this->calculationProofExportService;
	}

	private ?\OCA\ArbeitszeitCheck\ConfigTransfer\TransferReceiptStore $transferReceiptStore = null;

	private function transferReceiptStore(): ?\OCA\ArbeitszeitCheck\ConfigTransfer\TransferReceiptStore
	{
		if ($this->transferReceiptStore === null) {
			try {
				$this->transferReceiptStore = \OCP\Server::get(\OCA\ArbeitszeitCheck\ConfigTransfer\TransferReceiptStore::class);
			} catch (\Throwable) {
				// Container without the transfer pack registered — page still renders.
			}
		}
		return $this->transferReceiptStore;
	}

	private function timeZoneService(): \OCA\ArbeitszeitCheck\Service\TimeZoneService
	{
		if ($this->timeZoneService === null) {
			$this->timeZoneService = \OCP\Server::get(\OCA\ArbeitszeitCheck\Service\TimeZoneService::class);
		}
		return $this->timeZoneService;
	}

	private function batchMutationService(): \OCA\ArbeitszeitCheck\Service\AdminBatchMutationService
	{
		if ($this->adminBatchMutationService === null) {
			$this->adminBatchMutationService = \OCP\Server::get(\OCA\ArbeitszeitCheck\Service\AdminBatchMutationService::class);
		}
		return $this->adminBatchMutationService;
	}

	private function overtimeAdjustmentService(): \OCA\ArbeitszeitCheck\Service\OvertimeAdjustmentService
	{
		if ($this->overtimeAdjustmentService === null) {
			$this->overtimeAdjustmentService = \OCP\Server::get(\OCA\ArbeitszeitCheck\Service\OvertimeAdjustmentService::class);
		}
		return $this->overtimeAdjustmentService;
	}

	/**
	 * @return array{showSubstitutionLink: bool, showManagerLink: bool, showReportsLink: bool, showAdminNav: bool}
	 */
	private function buildAdminNavFlags(): array
	{
		return [
			'showSubstitutionLink' => false,
			'showManagerLink' => true,
			'showReportsLink' => true,
			'showAdminNav' => true,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function buildAdminShellParams(string $pageId, string $title, string $help): array
	{
		return $this->buildShellParams($pageId, $title, $help, $this->buildAdminNavFlags(), $this->l10n->t('Administration')) + [
			'schema_health' => SchemaHealth::assess($this->db),
		];
	}

	/**
	 * Get the current admin's user ID for audit logging (performedBy).
	 * Falls back to 'system' if session is unavailable (e.g. CLI).
	 */
	/**
	 * Org gap policy — validated allowlist read.
	 */
	private function assignmentsGapPolicy(): string
	{
		$raw = $this->appConfig->getAppValueString(
			Constants::CONFIG_ASSIGNMENTS_GAP_POLICY,
			Constants::CONFIG_ASSIGNMENTS_GAP_POLICY_DEFAULT
		);
		return in_array($raw, Constants::ASSIGNMENTS_GAP_POLICIES, true)
			? $raw
			: Constants::CONFIG_ASSIGNMENTS_GAP_POLICY_DEFAULT;
	}

	/**
	 * Admin-facing workforce policy payload: full normalized shape plus the
	 * monotonic revision the settings CAS requires (§9.1 GET parity).
	 *
	 * @return array<string, mixed>
	 */
	private function workforcePolicyPayload(): array
	{
		$svc = $this->workforcePolicyService();
		try {
			return $svc->get()->toArray() + [
				'revision' => $svc->revision(),
			];
		} catch (\Throwable) {
			// Degraded read (e.g. mid-upgrade before the migration ran): the
			// settings surface must still render — defaults, revision 0.
			return \OCA\ArbeitszeitCheck\Support\WorkforcePolicy::defaults('UTC')->toArray() + ['revision' => 0];
		}
	}

	private function getPerformedBy(): string
	{
		$user = $this->userSession->getUser();
		return $user !== null ? $user->getUID() : 'system';
	}

	/**
	 * ProjectCheck enabled on this Nextcloud — not "enabled for the current admin".
	 */
	private function isProjectCheckInstalledOnInstance(): bool
	{
		return $this->appManager->isInstalled(Constants::APP_ID_PROJECTCHECK) === true;
	}

	/**
	 * Nextcloud Apps page so admins can enable ProjectCheck when it is missing.
	 */
	private function projectCheckAppsSettingsUrl(): string
	{
		try {
			return $this->urlGenerator->linkToRoute('settings.AppSettings.viewApps');
		} catch (\Throwable $e) {
			return '';
		}
	}

	/**
	 * Build a JSON-serializable audit snapshot of a TariffRuleSet so that
	 * mutations (create/update/activate/retire/delete) leave a deterministic
	 * trail for compliance reviewers.
	 *
	 * @return array<string,mixed>
	 */
	private function tariffRuleSetToAuditValues(TariffRuleSet $ruleSet): array
	{
		$validFrom = $ruleSet->getValidFrom();
		$validTo = $ruleSet->getValidTo();
		$updatedAt = $ruleSet->getUpdatedAt();
		return [
			'id' => $ruleSet->getId(),
			'tariffCode' => $ruleSet->getTariffCode(),
			'version' => $ruleSet->getVersion(),
			'jurisdiction' => $ruleSet->getJurisdiction(),
			'status' => $ruleSet->getStatus(),
			'activationMode' => $ruleSet->getActivationMode(),
			'validFrom' => $validFrom ? $validFrom->format('Y-m-d') : null,
			'validTo' => $validTo ? $validTo->format('Y-m-d') : null,
			'updatedAt' => $updatedAt ? $updatedAt->format('c') : null,
		];
	}

	/**
	 * Vacation/entitlement layer tables carrying a nullable
	 * `tariff_rule_set_id` (no FK by design). Mirror of
	 * CleanDanglingTariffRuleSetRefs::TABLES — keep in sync.
	 */
	/**
	 * Known top-level `break_rules` keys on WorkingTimeModel. Case/separator
	 * variants of these are rejected at the write boundary (near-miss keys
	 * silently bypass validation and never apply).
	 */
	private const BREAK_RULE_KEYS = [
		'weekday_schedule',
		WeekdaySchedule::SPLIT_SERVICE_KEY,
		'presence_windows',
		'breaks_count_as_work',
		'paid_break_cap_minutes',
		'ue_label',
		'allow_sunday_work',
		'tiers',
		'min_break_minutes',
		'break_policy',
		'auto_fallback_minutes',
		'deduction_mode',
		'earliest_counted_start',
		'early_start_mode',
		'early_start_anchor',
	];

	/**
	 * Optional per-model clamp of the counted work start (spec B). Stored
	 * inside `break_rules` — balance-relevant, so immutable under a v2
	 * assignment like `deduction_mode` (B-R7) and preserve-on-absent at the
	 * write boundary (B-R8): an old client that never sends them must not
	 * wipe a configured clamp with a full-document replace.
	 */
	private const EARLY_START_KEYS = [
		'earliest_counted_start',
		'early_start_mode',
		'early_start_anchor',
	];

	/** Serialized size ceiling for the whole break_rules document. */
	private const BREAK_RULES_MAX_BYTES = 32768;

	/** overtime_rules is an opaque (currently unread) JSON map — bounded. */
	private const OVERTIME_RULES_MAX_BYTES = 8192;

	private const TARIFF_RULE_SET_REFERENCE_TABLES = [
		'org_vacation_defaults' => 'at_org_vacation_defaults',
		'model_vacation_defaults' => 'at_model_vacation_defaults',
		'team_vacation_policies' => 'at_team_vacation_policies',
		'user_vacation_policies' => 'at_user_vacation_policies',
		'special_entitlement_policies' => 'at_se_policy',
	];

	/**
	 * Count live `tariff_rule_set_id` references per layer. Literal table
	 * names match the repair step so both views agree on what "referenced"
	 * means.
	 *
	 * @return array<string,int>
	 */
	private function tariffRuleSetReferenceCounts(int $ruleSetId): array
	{
		$counts = [];
		foreach (self::TARIFF_RULE_SET_REFERENCE_TABLES as $layer => $table) {
			if (!$this->db->tableExists($table)) {
				$counts[$layer] = 0;
				continue;
			}
			$result = $this->db->executeQuery(
				'SELECT COUNT(*) FROM `*PREFIX*' . $table . '` WHERE `tariff_rule_set_id` = ?',
				[$ruleSetId]
			);
			try {
				$counts[$layer] = (int)$result->fetchOne();
			} finally {
				$result->closeCursor();
			}
		}
		return $counts;
	}

	/**
	 * Convert UserWorkingTimeModel to JSON-serializable array for audit log.
	 */
	/**
	 * Convert WorkingTimeModel to JSON-serializable array for audit log.
	 */
	private function workingTimeModelToAuditValues(\OCA\ArbeitszeitCheck\Db\WorkingTimeModel $model): array
	{
		$created = $model->getCreatedAt();
		$updated = $model->getUpdatedAt();
		return [
			'id' => $model->getId(),
			'name' => $model->getName(),
			'description' => $model->getDescription(),
			'type' => $model->getType(),
			'weeklyHours' => $model->getWeeklyHours(),
			'dailyHours' => $model->getDailyHours(),
			'workDaysPerWeek' => $model->getWorkDaysPerWeek(),
			'breakRules' => $model->getBreakRulesArray(),
			'overtimeRules' => $model->getOvertimeRulesArray(),
			'isDefault' => $model->getIsDefault(),
			'createdAt' => $created ? $created->format('c') : null,
			'updatedAt' => $updated ? $updated->format('c') : null,
		];
	}

	/**
	 * Convert Holiday entity to JSON-serializable array for audit log.
	 */
	private function holidayToAuditValues(Holiday $holiday): array
	{
		$date = $holiday->getDate();

		return [
			'id' => $holiday->getId(),
			'state' => $holiday->getState(),
			'date' => $date ? $date->format('Y-m-d') : null,
			'name' => $holiday->getName(),
			'kind' => $holiday->getKind(),
			'scope' => $holiday->getScope(),
			'source' => $holiday->getSource(),
		];
	}

	/**
	 * Normalize working time model type from API (accepts full-time/part-time for backward compat).
	 */
	private function normalizeWorkingTimeModelType(string $type): string
	{
		$type = trim($type);
		if ($type === '') {
			return \OCA\ArbeitszeitCheck\Db\WorkingTimeModel::TYPE_FULL_TIME;
		}
		$hyphenToUnderscore = ['full-time' => 'full_time', 'part-time' => 'part_time'];
		return $hyphenToUnderscore[$type] ?? $type;
	}

	private function parseDecimalInput(mixed $value, float $default): float
	{
		if ($value === null || $value === '') {
			return $default;
		}
		if (is_int($value) || is_float($value)) {
			return (float)$value;
		}
		$normalized = str_replace(',', '.', trim((string)$value));
		$normalized = preg_replace('/\s+/', '', $normalized ?? '');
		if ($normalized === null || $normalized === '' || !is_numeric($normalized)) {
			return $default;
		}
		return (float)$normalized;
	}

	/**
	 * `split_service` only exists as a sub-tree of the v2 weekday_schedule
	 * document — a bare top-level request key is a client bug (spec §9.3),
	 * the same rule the split-preview boundary enforces. Reject it instead
	 * of silently dropping the client's split configuration.
	 *
	 * @param array<string, mixed> $params
	 * @return JSONResponse|null error response
	 */
	private function splitServiceTopLevelError(array $params): ?JSONResponse
	{
		if (!array_key_exists(WeekdaySchedule::SPLIT_SERVICE_KEY, $params)) {
			return null;
		}
		return new JSONResponse([
			'success' => false,
			'error' => $this->l10n->t('Validation failed'),
			'errors' => ['weekday_schedule' => 'SPLIT_REQUIRES_SCHEDULE_V2'],
			'codes' => ['SPLIT_REQUIRES_SCHEDULE_V2'],
			'fields' => [
				'weekday_schedule' => $this->l10n->t('Split service is only available with a block-based weekday schedule.'),
			],
			'code' => 'SPLIT_REQUIRES_SCHEDULE_V2',
		], Http::STATUS_BAD_REQUEST);
	}

	/**
	 * Apply the scalar/breakRules/overtimeRules params of a model save to the
	 * given entity. Shared between in-place update and the successor-copy
	 * path so both apply identical semantics.
	 *
	 * @param array<string, mixed> $params
	 * @param array{0:mixed,1:mixed}|null $paidPolicyBefore out-param
	 * @param array{0:mixed,1:mixed}|null $paidPolicyAfter out-param
	 * @return JSONResponse|null error response
	 */
	private function applyWorkingTimeModelParams(
		\OCA\ArbeitszeitCheck\Db\WorkingTimeModel $model,
		array $params,
		?array &$paidPolicyBefore,
		?array &$paidPolicyAfter,
	): ?JSONResponse {
		if (($topLevelError = $this->splitServiceTopLevelError($params)) !== null) {
			return $topLevelError;
		}
		if (isset($params['name'])) {
			$model->setName($params['name']);
		}
		if (isset($params['description'])) {
			$model->setDescription($params['description']);
		}
		if (isset($params['type'])) {
			$model->setType($this->normalizeWorkingTimeModelType($params['type']));
		}
		if (isset($params['weeklyHours'])) {
			$model->setWeeklyHours($this->parseDecimalInput($params['weeklyHours'], $model->getWeeklyHours()));
		}
		if (isset($params['dailyHours'])) {
			$model->setDailyHours($this->parseDecimalInput($params['dailyHours'], $model->getDailyHours()));
		}
		if (isset($params['workDaysPerWeek'])) {
			$model->setWorkDaysPerWeek($this->parseDecimalInput($params['workDaysPerWeek'], $model->getWorkDaysPerWeek()));
		}
		if (isset($params['isDefault'])) {
			$model->setIsDefault(filter_var($params['isDefault'], FILTER_VALIDATE_BOOLEAN));
		}
		// Paid-break recompute trigger (US-PB-06): only flag/cap deltas
		// change the snapshot — other break_rules keys are irrelevant here.
		if (isset($params['breakRules']) && is_array($params['breakRules'])) {
			$resolverForPaid = $this->breakPolicyResolver();
			if ($resolverForPaid !== null) {
				$normBefore = $resolverForPaid->normalizeModelRules($model->getBreakRulesArray() ?? []);
				$paidPolicyBefore = [$normBefore['breaks_count_as_work'], $normBefore['paid_break_cap_minutes']];
				$normAfter = $resolverForPaid->normalizeModelRules($params['breakRules']);
				$paidPolicyAfter = [$normAfter['breaks_count_as_work'], $normAfter['paid_break_cap_minutes']];
			}
			$scheduleError = $this->applyBreakRulesToWorkingTimeModel($model, $params['breakRules']);
			if ($scheduleError !== null) {
				return $scheduleError;
			}
		}
		if (isset($params['overtimeRules'])) {
			$overtimeError = $this->applyOvertimeRulesToWorkingTimeModel($model, $params['overtimeRules']);
			if ($overtimeError !== null) {
				return $overtimeError;
			}
		}
		return null;
	}

	/**
	 * Weekday-schedule transition guards for model updates.
	 *
	 * @param array{before: array<string,mixed>|null, after: array<string,mixed>|null}|null $splitServiceChange
	 *        out-param: set when an assigned v2 model's (mutable) split_service
	 *        sub-tree changes — the caller audits it after a successful write.
	 * @return JSONResponse|string|null error response, 'successor' when the
	 *         caller must clone the model instead of updating in place, or
	 *         null when the update may proceed.
	 */
	/**
	 * break_rules keys whose change alters stored-entry accounting or
	 * derived targets — immutable once a v2 schedule is assigned.
	 * @var list<string>
	 */
	private const V2_IMMUTABLE_BREAK_RULE_KEYS = [
		'breaks_count_as_work',
		'paid_break_cap_minutes',
		'tiers',
		'min_break_minutes',
		'break_policy',
		'auto_fallback_minutes',
		'deduction_mode',
		'earliest_counted_start',
		'early_start_mode',
		'early_start_anchor',
	];

	private function guardWorkingTimeModelScheduleTransition(
		\OCA\ArbeitszeitCheck\Db\WorkingTimeModel $model,
		array $params,
		?array &$splitServiceChange = null,
	): JSONResponse|string|null {
		$splitServiceChange = null;
		if (!isset($params['breakRules']) || !is_array($params['breakRules'])) {
			return null;
		}

		$storedRules = $model->getBreakRulesArray();
		$stored = is_array($storedRules[WeekdaySchedule::KEY] ?? null)
			? $storedRules[WeekdaySchedule::KEY]
			: null;
		// Stored version: absent → 0 (no downgrade concept); unparseable →
		// PHP_INT_MAX so any incoming write fails closed as a downgrade.
		$storedVersion = $stored === null
			? 0
			: (WeekdaySchedule::versionOf($stored) ?? PHP_INT_MAX);

		// Stale-write guard: clients that know the schedule send the base
		// revision they loaded. Checked first — it also covers clears and
		// same-version edits.
		if (array_key_exists('scheduleBaseRevision', $params)) {
			$expected = WeekdaySchedule::revisionOf($stored);
			if ((string)($params['scheduleBaseRevision'] ?? '') !== $expected) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('The weekday times were changed in the meantime. Reload the model and try again.'),
					'code' => 'SCHEDULE_CONFLICT',
				], Http::STATUS_CONFLICT);
			}
		}

		// breakRules replaces the whole document: an absent key CLEARS the
		// stored schedule. On a stored v2 document that is ambiguous with
		// "v1 client that never knew v2" — fail closed.
		if (!array_key_exists(WeekdaySchedule::KEY, $params['breakRules'])) {
			if ($storedVersion >= WeekdaySchedule::VERSION_V2) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('This schedule uses a newer format that this client cannot write. Reload the model.'),
					'code' => 'SCHEDULE_DOWNGRADE',
				], Http::STATUS_CONFLICT);
			}
			return null;
		}

		$assigned = $model->isPersonal()
			|| ($model->getId() !== null
				&& $this->userWorkingTimeModelMapper->findByWorkingTimeModel($model->getId(), false) !== []);

		$incoming = $params['breakRules'][WeekdaySchedule::KEY];
		if ($incoming === null) {
			// Explicit clear. On v2 it needs a fresh scheduleBaseRevision —
			// an implicit delete is not distinguishable from an old client.
			if ($storedVersion >= WeekdaySchedule::VERSION_V2) {
				if (!array_key_exists('scheduleBaseRevision', $params)) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('This schedule uses a newer format that this client cannot write. Reload the model.'),
						'code' => 'SCHEDULE_DOWNGRADE',
					], Http::STATUS_CONFLICT);
				}
				// Clearing the schedule changes derived target hours for
				// assignees — same impact class as a v1→v2 conversion, so it
				// gets the same successor requirement.
				if ($assigned) {
					$wantsSuccessor = filter_var($params['createSuccessor'] ?? false, FILTER_VALIDATE_BOOLEAN);
					if ($wantsSuccessor) {
						return 'successor';
					}
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('This model is assigned to employees. Clearing its weekday times requires saving as a new copy.'),
						'code' => 'MODEL_IN_USE_REQUIRES_SUCCESSOR',
					], Http::STATUS_CONFLICT);
				}
			}
			return null;
		}
		if (!is_array($incoming)) {
			return null; // applyBreakRules returns the shape error
		}
		$incomingVersion = WeekdaySchedule::versionOf($incoming);
		if ($incomingVersion === null
			|| !in_array($incomingVersion, [WeekdaySchedule::VERSION, WeekdaySchedule::VERSION_V2], true)) {
			return null; // validation reports SCHEDULE_UNKNOWN_VERSION as 400
		}

		if ($incomingVersion < $storedVersion) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('This schedule uses a newer format that this client cannot write. Reload the model.'),
				'code' => 'SCHEDULE_DOWNGRADE',
			], Http::STATUS_CONFLICT);
		}

		if ($incomingVersion === WeekdaySchedule::VERSION_V2
			&& $storedVersion === WeekdaySchedule::VERSION
			&& $assigned) {
			$wantsSuccessor = filter_var($params['createSuccessor'] ?? false, FILTER_VALIDATE_BOOLEAN);
			if ($wantsSuccessor) {
				return 'successor';
			}
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('This model is assigned to employees. Converting its weekday times to blocks requires saving as a new copy.'),
				'code' => 'MODEL_IN_USE_REQUIRES_SUCCESSOR',
			], Http::STATUS_CONFLICT);
		}

		// Assigned v2 model: accounting-relevant fields are immutable — past
		// targets/absences derive from the model for past dates, so any change
		// must land on a new revision (successor), never in place. Exception
		// (§9.4): the `split_service` sub-tree stays mutable — it only affects
		// entries whose context is pinned after the save. The documents are
		// therefore compared with that sub-tree stripped; a diff anywhere else
		// (days / version / interruption_mode) still forces a successor.
		if ($storedVersion === WeekdaySchedule::VERSION_V2 && $assigned) {
			$immutableChanged = false;
			if ($incomingVersion === WeekdaySchedule::VERSION_V2
				&& WeekdaySchedule::validate($incoming) === []) {
				$incomingNormalized = WeekdaySchedule::fromValidated($incoming)->toArray();
				$storedSansSplit = $stored;
				unset($storedSansSplit[WeekdaySchedule::SPLIT_SERVICE_KEY]);
				$incomingSansSplit = $incomingNormalized;
				unset($incomingSansSplit[WeekdaySchedule::SPLIT_SERVICE_KEY]);
				if ($incomingSansSplit != $storedSansSplit) {
					$immutableChanged = true;
				}
				$incomingSplit = $incomingNormalized[WeekdaySchedule::SPLIT_SERVICE_KEY] ?? null;
				$storedSplit = $stored[WeekdaySchedule::SPLIT_SERVICE_KEY] ?? null;
				if ($incomingSplit != $storedSplit) {
					$splitServiceChange = ['before' => $storedSplit, 'after' => $incomingSplit];
				}
			}
			foreach (self::V2_IMMUTABLE_BREAK_RULE_KEYS as $key) {
				if (array_key_exists($key, $params['breakRules'])
					&& ($params['breakRules'][$key] ?? null) != ($storedRules[$key] ?? null)) {
					$immutableChanged = true;
					break;
				}
			}
			if (!$immutableChanged
				&& isset($params['type'])
				&& $this->normalizeWorkingTimeModelType($params['type']) !== $model->getType()) {
				$immutableChanged = true;
			}
			if ($immutableChanged) {
				$wantsSuccessor = filter_var($params['createSuccessor'] ?? false, FILTER_VALIDATE_BOOLEAN);
				if ($wantsSuccessor) {
					return 'successor';
				}
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('This model is assigned to employees. Changing its schedule or break accounting requires saving as a new copy.'),
					'code' => 'SCHEDULE_IMMUTABLE',
				], Http::STATUS_CONFLICT);
			}
		}

		return null;
	}

	/**
	 * Calc-relevant projection of a working-time model (MH-14/R-16):
	 * everything that changes stored-entry accounting or derived Soll —
	 * hours, type, overtime + break rules, the weekday schedule. Cosmetic
	 * fields (name, description, isDefault, timestamps) are excluded, and
	 * the §9.4 split_service sub-tree stays mutable like everywhere else.
	 *
	 * @return array<string,mixed>
	 */
	private function workingTimeModelCalcSignature(\OCA\ArbeitszeitCheck\Db\WorkingTimeModel $model): array
	{
		$rules = $model->getBreakRulesArray() ?? [];
		if (isset($rules[WeekdaySchedule::KEY]) && is_array($rules[WeekdaySchedule::KEY])) {
			unset($rules[WeekdaySchedule::KEY][WeekdaySchedule::SPLIT_SERVICE_KEY]);
		}
		return [
			'type' => (string)$model->getType(),
			'weekly_hours' => number_format((float)$model->getWeeklyHours(), 4, '.', ''),
			'daily_hours' => number_format((float)$model->getDailyHours(), 4, '.', ''),
			'work_days_per_week' => number_format((float)$model->getWorkDaysPerWeek(), 4, '.', ''),
			'break_rules' => $rules,
			'overtime_rules' => $model->getOvertimeRulesArray(),
		];
	}

	/**
	 * MH-14 residual net: the schedule-transition guard only watches the
	 * breakRules payload — hours/type/overtime edits and v1 schedule writes
	 * would otherwise mutate an assigned model in place and silently
	 * re-write past Soll. Any calc-signature change on a model with ≥1
	 * started assignment must land on a successor revision.
	 *
	 * @return JSONResponse|'successor'|null
	 */
	private function guardCalcInputImmutability(
		\OCA\ArbeitszeitCheck\Db\WorkingTimeModel $model,
		array $params,
	): JSONResponse|string|null {
		if ($model->getId() === null) {
			return null;
		}
		$today = $this->timeZoneService()->nowInStorage()->format('Y-m-d');
		if (!$this->userWorkingTimeModelMapper->hasNonFutureAssignment((int)$model->getId(), $today)) {
			return null;
		}

		$probe = clone $model;
		$paidBefore = null;
		$paidAfter = null;
		if ($this->applyWorkingTimeModelParams($probe, $params, $paidBefore, $paidAfter) !== null) {
			return null; // real path will surface the same validation error
		}
		if ($this->workingTimeModelCalcSignature($probe) == $this->workingTimeModelCalcSignature($model)) {
			return null;
		}

		$wantsSuccessor = filter_var($params['createSuccessor'] ?? false, FILTER_VALIDATE_BOOLEAN);
		if ($wantsSuccessor) {
			return 'successor';
		}
		return new JSONResponse([
			'success' => false,
			'error' => $this->l10n->t('This model is assigned to employees. Changing its contract hours or rules requires saving as a new copy.'),
			'code' => 'MODEL_IN_USE_REQUIRES_SUCCESSOR',
		], Http::STATUS_CONFLICT);
	}

	/**
	 * v1→v2 conversion on an assigned model: the source stays byte-identical
	 * and a new model carrying the submitted values is created.
	 */
	private function createWorkingTimeModelSuccessor(
		\OCA\ArbeitszeitCheck\Db\WorkingTimeModel $source,
		array $params,
	): JSONResponse {
		$clone = new \OCA\ArbeitszeitCheck\Db\WorkingTimeModel();
		$clone->setName($source->getName());
		$clone->setDescription($source->getDescription());
		$clone->setType($source->getType());
		$clone->setUserId($source->getUserId());
		$clone->setWeeklyHours($source->getWeeklyHours());
		$clone->setDailyHours($source->getDailyHours());
		$clone->setWorkDaysPerWeek($source->getWorkDaysPerWeek());
		$clone->setBreakRulesArray($source->getBreakRulesArray());
		$clone->setOvertimeRulesArray($source->getOvertimeRulesArray());
		$clone->setIsDefault(false);

		$paidBefore = null;
		$paidAfter = null;
		$applyError = $this->applyWorkingTimeModelParams($clone, $params, $paidBefore, $paidAfter);
		if ($applyError !== null) {
			return $applyError;
		}
		if ($clone->getName() === $source->getName()) {
			$clone->setName($source->getName() . ' ' . $this->l10n->t('(new)'));
		}
		// A successor is a separate model: never default. userId is copied so a
		// personal model stays scoped to the same employee.
		$clone->setIsDefault(false);
		$clone->setUpdatedAt($this->timeZoneService()->nowInStorage());

		$errors = $clone->validate();
		if (!empty($errors)) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Validation failed'),
				'errors' => array_map(fn(string $m): string => $this->l10n->t($m), $errors),
			], Http::STATUS_BAD_REQUEST);
		}

		$performedBy = $this->getPerformedBy();
		$sourceValues = $this->workingTimeModelToAuditValues($source);
		$created = $this->atomic(function () use ($source, $clone, $performedBy, $sourceValues) {
			$inserted = $this->workingTimeModelMapper->insert($clone);
			// MH-14: pin the revision chain — the source stays byte-identical
			// for historical resolution but leaves the assignable pool (R-12).
			if ($source->getId() !== null && $source->getSupersededByModelId() === null) {
				$source->setSupersededByModelId((int)$inserted->getId());
				$this->workingTimeModelMapper->update($source);
			}
			$this->auditLogMapper->logAction(
				$performedBy,
				'working_time_model_successor_created',
				'working_time_model',
				$inserted->getId(),
				$sourceValues,
				$this->workingTimeModelToAuditValues($inserted),
				$performedBy
			);
			return $inserted;
		}, $this->db);

		return new JSONResponse([
			'success' => true,
			'createdSuccessor' => true,
			'successor' => $created->getSummary(),
			'model' => $created->getSummary(),
		]);
	}

	/**
	 * Apply break_rules; validate weekday_schedule and sync weekly/daily hours when present.
	 *
	 * @param array<string, mixed> $breakRules
	 * @return JSONResponse|null error response
	 */
	private function applyBreakRulesToWorkingTimeModel(
		\OCA\ArbeitszeitCheck\Db\WorkingTimeModel $model,
		array $breakRules,
	): ?JSONResponse {
		// List-encoded payloads (e.g. JS `[]` fallback) corrupt weekday_schedule
		// storage — reject so clients must send a map or omit the field.
		if ($breakRules !== [] && array_is_list($breakRules)) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Validation failed'),
				'errors' => ['breakRules' => 'SCHEDULE_INVALID'],
				'code' => 'SCHEDULE_INVALID',
			], Http::STATUS_BAD_REQUEST);
		}

		// Preserve-on-absent (B-R8): breakRules replaces the whole document,
		// so a client that never sends the early-start keys would silently
		// clear a configured clamp. Keys explicitly sent as null/'' are a
		// deliberate clear — remember them so the post-validation restore
		// below does not resurrect them.
		$earlyStartExplicitClear = [];
		foreach (self::EARLY_START_KEYS as $earlyKey) {
			if (array_key_exists($earlyKey, $breakRules)
				&& ($breakRules[$earlyKey] === null || $breakRules[$earlyKey] === '')) {
				$earlyStartExplicitClear[$earlyKey] = true;
			}
		}

		// Near-miss key guard: a case/separator variant of a known key
		// (`breaksCountAsWork`, `paidBreakCapMinutes`, …) silently bypasses the
		// typed validation below and persists verbatim — the flag then never
		// applies. Reject with a field-level error naming the correct key;
		// genuinely unknown keys stay passthrough-by-design ({...existing}).
		foreach (array_keys($breakRules) as $key) {
			if (!is_string($key) || in_array($key, self::BREAK_RULE_KEYS, true)) {
				continue;
			}
			$normalized = strtolower(str_replace(['-', '_'], '', trim($key)));
			foreach (self::BREAK_RULE_KEYS as $known) {
				if ($normalized === strtolower(str_replace('_', '', $known))) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('Validation failed'),
						'errors' => ['breakRules' => 'BREAK_RULE_KEY_UNKNOWN'],
						'fields' => [$key => 'BREAK_RULE_KEY_UNKNOWN'],
						'code' => 'BREAK_RULE_KEY_UNKNOWN',
					], Http::STATUS_BAD_REQUEST);
				}
			}
		}

		// `split_service` only exists as a sub-tree of the v2 weekday_schedule
		// document — a top-level break_rules key is a client bug (spec §9.3),
		// not a second place to store the same options.
		if (array_key_exists(WeekdaySchedule::SPLIT_SERVICE_KEY, $breakRules)) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Validation failed'),
				'errors' => ['breakRules' => 'SPLIT_REQUIRES_SCHEDULE_V2'],
				'codes' => ['SPLIT_REQUIRES_SCHEDULE_V2'],
				'fields' => [
					'weekday_schedule' => $this->l10n->t('Split service is only available with a block-based weekday schedule.'),
				],
				'code' => 'SPLIT_REQUIRES_SCHEDULE_V2',
			], Http::STATUS_BAD_REQUEST);
		}

		// presence_windows (Feature A-2): strict shape validation at the write
		// boundary — weekday∈1..7, HH:MM, ≤8, no same-weekday overlap.
		if (array_key_exists('presence_windows', $breakRules)) {
			$resolver = $this->breakPolicyResolver();
			$checked = $resolver !== null
				? $resolver->validatePresenceWindows($breakRules['presence_windows'])
				: ['errors' => [], 'normalized' => []];
			if ($checked['errors'] !== []) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Validation failed'),
					'errors' => ['breakRules' => reset($checked['errors'])],
					'fields' => $checked['errors'],
					'code' => 'VALIDATION',
				], Http::STATUS_BAD_REQUEST);
			}
			$breakRules['presence_windows'] = $checked['normalized'];
		}

		// Resolver-owned keys (tiers, min_break_minutes, break_policy,
		// auto_fallback_minutes, allow_sunday_work): strict validation —
		// previously passthrough-by-design, so malformed shapes silently
		// persisted and never applied.
		$resolverForRules = $this->breakPolicyResolver();
		if ($resolverForRules !== null) {
			$checkedRules = $resolverForRules->validateModelBreakRules($breakRules);
			if ($checkedRules['errors'] !== []) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Validation failed'),
					'errors' => ['breakRules' => reset($checkedRules['errors'])],
					'fields' => $checkedRules['errors'],
					'code' => 'VALIDATION',
				], Http::STATUS_BAD_REQUEST);
			}
			foreach ($checkedRules['normalized'] as $ruleKey => $ruleValue) {
				if ($ruleValue === null) {
					unset($breakRules[$ruleKey]);
				} else {
					$breakRules[$ruleKey] = $ruleValue;
				}
			}
		}

		// Preserve-on-absent restore (B-R8): keys the client never sent keep
		// their stored value — validated-at-write, so they skip revalidation
		// here (a Phase-2 value must not brick unrelated edits). Keys the
		// client explicitly cleared via null/'' stay cleared.
		$storedEarlyRules = is_array($model->getBreakRulesArray()) ? $model->getBreakRulesArray() : [];
		foreach (self::EARLY_START_KEYS as $earlyKey) {
			if (!array_key_exists($earlyKey, $breakRules)
				&& !isset($earlyStartExplicitClear[$earlyKey])
				&& array_key_exists($earlyKey, $storedEarlyRules)) {
				$breakRules[$earlyKey] = $storedEarlyRules[$earlyKey];
			}
		}

		// Paid-break flag (TVöD §6 Abs. 1 S. 2): explicit parse — a form-encoded
		// "false"/"0" string must never become truthy. Anything not clearly
		// truthy falls back to false (fail closed = unpaid).
		if (array_key_exists('breaks_count_as_work', $breakRules)) {
			$flagRaw = $breakRules['breaks_count_as_work'];
			$breakRules['breaks_count_as_work'] = $flagRaw === true
				|| $flagRaw === 1
				|| $flagRaw === '1'
				|| (is_string($flagRaw) && strtolower(trim($flagRaw)) === 'true');
		}

		// Paid-break daily cap: strict write-boundary validation (US-PB-01
		// AC-3). Absent/empty = volle Einberechnung (no cap, MF-01); integers
		// 0..480 only — "abc", "-5", "999" and float smuggling are rejected
		// with a field-level error instead of being silently clamped.
		if (array_key_exists('paid_break_cap_minutes', $breakRules)) {
			$capRaw = $breakRules['paid_break_cap_minutes'];
			if ($capRaw === null || $capRaw === '') {
				unset($breakRules['paid_break_cap_minutes']);
			} else {
				$capInt = null;
				if (is_int($capRaw)) {
					$capInt = $capRaw;
				} elseif (is_string($capRaw) && preg_match('/^\d+$/', trim($capRaw))) {
					$capInt = (int)trim($capRaw);
				} elseif (is_float($capRaw) && floor($capRaw) === $capRaw) {
					$capInt = (int)$capRaw;
				}
				if ($capInt === null || $capInt < 0 || $capInt > 480) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('Validation failed'),
						'errors' => ['breakRules' => 'PAID_BREAK_CAP_INVALID'],
						'fields' => ['paid_break_cap_minutes' => 'PAID_BREAK_CAP_INVALID'],
						'code' => 'PAID_BREAK_CAP_INVALID',
					], Http::STATUS_BAD_REQUEST);
				}
				$breakRules['paid_break_cap_minutes'] = $capInt;
			}
		}

		// B-6 ue_label: display-only metadata from the teaching-unit helper.
		// Keep it a bounded plain string; anything else is dropped, not stored.
		if (array_key_exists('ue_label', $breakRules)) {
			$ueLabel = $breakRules['ue_label'];
			if (is_string($ueLabel) && $ueLabel !== '' && mb_strlen($ueLabel) <= 80) {
				$breakRules['ue_label'] = $ueLabel;
			} else {
				unset($breakRules['ue_label']);
			}
		}

		// Whole-document ceiling — passthrough keys are allowed by design,
		// but the stored JSON must stay bounded.
		if (strlen((string)json_encode($breakRules)) > self::BREAK_RULES_MAX_BYTES) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Validation failed'),
				'errors' => ['breakRules' => 'VALIDATION_SIZE'],
				'code' => 'VALIDATION_SIZE',
			], Http::STATUS_BAD_REQUEST);
		}

		// Explicit null = deliberate clear (CAS-guarded for v2 upstream):
		// remove the key instead of persisting a null placeholder.
		if (array_key_exists(WeekdaySchedule::KEY, $breakRules) && $breakRules[WeekdaySchedule::KEY] === null) {
			unset($breakRules[WeekdaySchedule::KEY]);
		}

		$scheduleRaw = $breakRules[WeekdaySchedule::KEY] ?? null;
		if ($scheduleRaw !== null) {
			if (!is_array($scheduleRaw)) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Validation failed'),
					'errors' => ['breakRules' => 'SCHEDULE_INVALID'],
					'code' => 'SCHEDULE_INVALID',
				], Http::STATUS_BAD_REQUEST);
			}
			$errors = WeekdaySchedule::validate($scheduleRaw);
			if ($errors !== []) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Validation failed'),
					'errors' => ['breakRules' => $errors[0]],
					'codes' => $errors,
					'fields' => $this->scheduleValidationErrorFields($scheduleRaw, $errors),
					'code' => $errors[0],
				], Http::STATUS_BAD_REQUEST);
			}
			$schedule = WeekdaySchedule::fromValidated($scheduleRaw);
			$breakRules[WeekdaySchedule::KEY] = $schedule->toArray();
			$model->setBreakRulesArray($breakRules);
			$model->setWeeklyHours($schedule->weeklyNetHours());
			$model->setDailyHours($schedule->averageDailyNetHours());
			$model->setWorkDaysPerWeek($schedule->workDaysPerWeek());
			return null;
		}

		$model->setBreakRulesArray($breakRules);
		return null;
	}

	/**
	 * Apply overtime_rules; the document is currently opaque (no reader
	 * consumes typed keys), so validation is limited to map shape and a
	 * serialized size ceiling — anything else would silently persist junk.
	 *
	 * @return JSONResponse|null error response
	 */
	private function applyOvertimeRulesToWorkingTimeModel(
		\OCA\ArbeitszeitCheck\Db\WorkingTimeModel $model,
		mixed $overtimeRules,
	): ?JSONResponse {
		if (!is_array($overtimeRules) || ($overtimeRules !== [] && array_is_list($overtimeRules))) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Validation failed'),
				'errors' => ['overtimeRules' => 'VALIDATION_SHAPE'],
				'code' => 'VALIDATION_SHAPE',
			], Http::STATUS_BAD_REQUEST);
		}
		if (strlen((string)json_encode($overtimeRules)) > self::OVERTIME_RULES_MAX_BYTES) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Validation failed'),
				'errors' => ['overtimeRules' => 'VALIDATION_SIZE'],
				'code' => 'VALIDATION_SIZE',
			], Http::STATUS_BAD_REQUEST);
		}
		$model->setOvertimeRulesArray($overtimeRules);
		return null;
	}

	// ------------------------------------------------------------------ //
	// Weekday-schedule validation → field-targeted errors (spec §9.3)      //
	// ------------------------------------------------------------------ //

	/**
	 * Map `WeekdaySchedule::validate()` codes to field-targeted, translated
	 * messages (spec §9.3). Field names follow the submitted document path
	 * so the model editor can attach the inline error to the exact control.
	 * Codes without a dedicated field keep the generic `errors` surface.
	 *
	 * @param array<string, mixed> $raw submitted (possibly invalid) document
	 * @param list<string> $codes
	 * @return array<string, string> field path → translated message
	 */
	private function scheduleValidationErrorFields(array $raw, array $codes): array
	{
		$fields = [];
		foreach ($codes as $code) {
			switch ($code) {
				case 'SPLIT_CONFIG_INVALID':
					$fields['weekday_schedule.split_service'] = $this->l10n->t('Choose on or off.');
					break;
				case 'SPLIT_CUTOFF_INVALID':
					$fields['weekday_schedule.split_service.split_when_clock_out_after'] =
						$this->l10n->t('Enter a time such as 16:00.');
					break;
				case 'SPLIT_CUTOFF_BEFORE_INTERRUPTION_END':
					$gapEnd = $this->scheduleLatestGapEndHm($raw);
					$fields['weekday_schedule.split_service.split_when_clock_out_after'] = $gapEnd !== null
						? $this->l10n->t('The time must be at or after the end of the interruption (%s).', [$gapEnd])
						: $this->l10n->t('The time must be at or after the end of the interruption.');
					break;
				case 'SPLIT_NO_INTERRUPTION':
					$fields['weekday_schedule.split_service'] =
						$this->l10n->t('Add a second working block to at least one weekday.');
					break;
				case 'SPLIT_REQUIRES_SCHEDULE_V2':
					$fields['weekday_schedule'] =
						$this->l10n->t('Split service is only available with a block-based weekday schedule.');
					break;
				case 'SCHEDULE_BLOCK_TOUCHING':
					$day = $this->scheduleFirstTouchingBlocksDay($raw);
					$fields['weekday_schedule.days.' . ($day ?? '*') . '.blocks'] =
						$this->l10n->t('Blocks must not touch; merge them or leave a gap.');
					break;
				case 'SCHEDULE_UNKNOWN_KEY':
					$fields[$this->scheduleFirstUnknownKey($raw) ?? 'weekday_schedule'] =
						$this->l10n->t('This option is not supported here. Remove it and try again.');
					break;
			}
		}
		return $fields;
	}

	/**
	 * Strict HH:MM minutes-of-day (`^([01]\d|2[0-3]):[0-5]\d$`, no 24:00).
	 */
	private static function parseScheduleHm(mixed $hm): ?int
	{
		if (!is_string($hm)) {
			return null;
		}
		$hm = trim($hm);
		if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $hm, $m) !== 1) {
			return null;
		}
		return ((int)$m[1]) * 60 + (int)$m[2];
	}

	private static function scheduleHmFromMinutes(int $minutes): string
	{
		return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
	}

	/**
	 * Latest interruption (gap) end over all weekdays of a raw — possibly
	 * invalid — schedule document, formatted HH:MM. Mirrors the geometry
	 * loop in `WeekdaySchedule::validateV2` (submission order, parseable
	 * blocks only) so the error message names the same boundary the
	 * validator compared the cut-off against.
	 */
	private function scheduleLatestGapEndHm(array $raw): ?string
	{
		$days = is_array($raw['days'] ?? null) ? $raw['days'] : [];
		$latest = null;
		foreach (WeekdaySchedule::DAYS as $day) {
			$row = $days[$day] ?? null;
			if (!is_array($row)) {
				continue;
			}
			$intervals = [];
			foreach ((array)($row['blocks'] ?? []) as $block) {
				if (!is_array($block)) {
					continue;
				}
				$bStart = self::parseScheduleHm($block['start'] ?? null);
				$bEnd = self::parseScheduleHm($block['end'] ?? null);
				if ($bStart === null || $bEnd === null || $bEnd <= $bStart) {
					continue;
				}
				$intervals[] = [$bStart, $bEnd];
			}
			for ($i = 1, $n = count($intervals); $i < $n; $i++) {
				if ($intervals[$i][0] > $intervals[$i - 1][1]) {
					$latest = max($latest ?? 0, $intervals[$i][0]);
				}
			}
		}
		return $latest === null ? null : self::scheduleHmFromMinutes($latest);
	}

	/**
	 * First weekday whose consecutive blocks share a boundary (end == next
	 * start) — same submission-order comparison the validator applies.
	 */
	private function scheduleFirstTouchingBlocksDay(array $raw): ?string
	{
		$days = is_array($raw['days'] ?? null) ? $raw['days'] : [];
		foreach (WeekdaySchedule::DAYS as $day) {
			$row = $days[$day] ?? null;
			if (!is_array($row)) {
				continue;
			}
			$prevEnd = null;
			foreach ((array)($row['blocks'] ?? []) as $block) {
				if (!is_array($block)) {
					continue;
				}
				$bStart = self::parseScheduleHm($block['start'] ?? null);
				$bEnd = self::parseScheduleHm($block['end'] ?? null);
				if ($bStart === null || $bEnd === null || $bEnd <= $bStart) {
					continue;
				}
				if ($prevEnd !== null && $bStart === $prevEnd) {
					return $day;
				}
				$prevEnd = $bEnd;
			}
		}
		return null;
	}

	/**
	 * Dotted path of the first unknown key the v2 validator would reject —
	 * top-level first (it returns early there), then split_service nested
	 * keys, then day-level keys. Null when nothing unknown is found.
	 */
	private function scheduleFirstUnknownKey(array $raw): ?string
	{
		foreach (array_keys($raw) as $key) {
			if (!in_array($key, ['version', 'interruption_mode', 'days', WeekdaySchedule::SPLIT_SERVICE_KEY], true)) {
				return 'weekday_schedule.' . $key;
			}
		}
		$split = $raw[WeekdaySchedule::SPLIT_SERVICE_KEY] ?? null;
		if (is_array($split)) {
			foreach (array_keys($split) as $key) {
				if (!in_array($key, ['automatic_split', 'split_when_clock_out_after', 'interruption_counts_as_break'], true)) {
					return 'weekday_schedule.split_service.' . $key;
				}
			}
		}
		$days = is_array($raw['days'] ?? null) ? $raw['days'] : [];
		foreach ($days as $day => $row) {
			if (!is_array($row)) {
				continue;
			}
			foreach (array_keys($row) as $key) {
				if (!in_array($key, ['work', 'blocks', 'breaks'], true)) {
					return 'weekday_schedule.days.' . $day . '.' . $key;
				}
			}
		}
		return null;
	}

	/**
	 * Strict calendar day for admin vacation APIs (`YYYY-MM-DD` only — rejects
	 * timestamps and locale-formatted dates so parsing cannot throw or drift).
	 *
	 * @return array{\DateTime, null}|array{null, JSONResponse} Tuple of `[date, null]` or `[null, error]`.
	 */
	private function parseStrictYmdDateParam(string $raw): array
	{
		$parsed = StrictYmdDates::parseRequired($raw);
		if ($parsed === null) {
			return [null, new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Invalid date; use YYYY-MM-DD.'),
			], Http::STATUS_BAD_REQUEST)];
		}

		return [$parsed, null];
	}

	/**
	 * Optional end-of-range date: empty input yields `null` without error.
	 *
	 * @return array{\DateTime|null, null}|array{null, JSONResponse}
	 */
	private function parseOptionalEffectiveToParam(mixed $raw): array
	{
		if ($raw === null || $raw === '') {
			return [null, null];
		}
		if (!is_scalar($raw)) {
			return [null, new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Invalid date; use YYYY-MM-DD.'),
			], Http::STATUS_BAD_REQUEST)];
		}
		$trimmed = trim((string)$raw);
		if ($trimmed === '') {
			return [null, null];
		}

		return $this->parseStrictYmdDateParam($trimmed);
	}

	/**
	 * Optional calendar day as {@see \DateTimeImmutable} at midnight.
	 *
	 * @return array{\DateTimeImmutable|null, null}|array{null, JSONResponse}
	 */
	private function parseOptionalImmutableYmdParam(mixed $raw): array
	{
		[$dt, $err] = $this->parseOptionalEffectiveToParam($raw);
		if ($err !== null) {
			return [null, $err];
		}
		if ($dt === null) {
			return [null, null];
		}

		return [\DateTimeImmutable::createFromMutable($dt)->setTime(0, 0, 0), null];
	}

	/**
	 * Employment period for entitlement simulation: draft values from the
	 * request override stored settings when an `employment` object is present
	 * (admin user-edit preview). Absent keys inside that object fall back to
	 * the persisted value so partial payloads remain safe.
	 *
	 * @param array<string, mixed> $params
	 * @return array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable, 2: ?JSONResponse}
	 */
	private function resolveSimulateEmploymentDates(string $userId, array $params): array
	{
		$employment = $params['employment'] ?? null;
		if (!is_array($employment)) {
			return [
				$this->userEmploymentSettingsService->getEmploymentStart($userId),
				$this->userEmploymentSettingsService->getEmploymentEnd($userId),
				null,
			];
		}

		if (array_key_exists('start', $employment)) {
			[$start, $err] = $this->parseOptionalImmutableYmdParam($employment['start']);
			if ($err !== null) {
				return [null, null, $err];
			}
		} else {
			$start = $this->userEmploymentSettingsService->getEmploymentStart($userId);
		}

		if (array_key_exists('end', $employment)) {
			[$end, $err] = $this->parseOptionalImmutableYmdParam($employment['end']);
			if ($err !== null) {
				return [null, null, $err];
			}
		} else {
			$end = $this->userEmploymentSettingsService->getEmploymentEnd($userId);
		}

		if ($start !== null && $end !== null && $start > $end) {
			return [null, null, new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Employment start date must be on or before the employment end date.'),
				'errors' => ['employment' => [
					'end' => $this->l10n->t('The employment end date must be on or after the employment start date.'),
				]],
			], Http::STATUS_BAD_REQUEST)];
		}

		return [$start, $end, null];
	}

	private function profileUpdateExceptionResponse(AdminUserProfileUpdateException $e): JSONResponse
	{
		$payload = [
			'success' => false,
			'error' => $e->userMessage,
		];
		if ($e->fieldErrors !== []) {
			$payload['errors'] = $e->fieldErrors;
		}
		if ($e->errorCode !== null) {
			$payload['code'] = $e->errorCode;
		}
		foreach ($e->details as $key => $value) {
			$payload[$key] = $value;
		}

		return new JSONResponse($payload, $e->httpStatus);
	}

	/**
	 * Vacation policy row shown in the employee edit dialog. For assignments that
	 * start in the future, lookup must use that start date — not only "today" —
	 * or the dialog mis-defaults to "inherit" and the next save fails validation
	 * or overwrites the intended individual rule.
	 */
	private function findVacationPolicyForAdminEdit(string $userId, ?\DateTime $assignmentStart): ?UserVacationPolicyAssignment
	{
		$asOf = new \DateTimeImmutable('today');
		if ($assignmentStart !== null) {
			$start = \DateTimeImmutable::createFromMutable($assignmentStart)->setTime(0, 0, 0);
			if ($start > $asOf) {
				$asOf = $start;
			}
		}

		return $this->userVacationPolicyAssignmentMapper->findCurrentByUser($userId, $asOf);
	}

	/**
	 * Atomically update all employee profile sections (work schedule, vacation
	 * policy, time capture, overtime) in a single DB transaction.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function updateUserProfile(string $userId): JSONResponse
	{
		try {
			$params = $this->request->getParams();
			$payload = [
				'workingTimeModel' => is_array($params['workingTimeModel'] ?? null) ? $params['workingTimeModel'] : [],
				'vacationPolicy' => is_array($params['vacationPolicy'] ?? null) ? $params['vacationPolicy'] : [],
				'timeCapture' => is_array($params['timeCapture'] ?? null) ? $params['timeCapture'] : [],
				'overtime' => is_array($params['overtime'] ?? null) ? $params['overtime'] : [],
				'employment' => is_array($params['employment'] ?? null) ? $params['employment'] : [],
				'datev' => is_array($params['datev'] ?? null) ? $params['datev'] : [],
			];
			$result = $this->adminUserProfileUpdateService->updateProfile(
				$userId,
				$payload,
				$this->getPerformedBy()
			);

			return new JSONResponse($result);
		} catch (AdminUserProfileUpdateException $e) {
			return $this->profileUpdateExceptionResponse($e);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('updateUserProfile failed', ['exception' => $e]);

			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	private function resolveActivationStartDate(string $activationMode, \DateTimeImmutable $today): \DateTimeImmutable
	{
		return match ($activationMode) {
			'next_month' => new \DateTimeImmutable($today->format('Y-m-01') . ' +1 month'),
			'next_year' => new \DateTimeImmutable(((int)$today->format('Y') + 1) . '-01-01'),
			default => $today,
		};
	}

	/**
	 * One-sentence overview lead. The second sentence used to collapse into
	 * "More help" under the title; this page does not show that disclosure.
	 */
	private function adminOverviewPageHelp(): string
	{
		$help = $this->l10n->t('Current key metrics and open working-time compliance issues. Detailed settings are available in the left navigation.');
		$parts = preg_split('/(?<=[.!?])\s+/u', $help, 2);
		if (is_array($parts) && ($parts[0] ?? '') !== '') {
			return $parts[0];
		}

		return $help;
	}

	/**
	 * Admin dashboard page (gated by AppAdminMiddleware / PermissionService::isAdmin)
	 *
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function dashboard(): TemplateResponse
	{
		$this->registerFrontEndAssets('admin-dashboard', 'admin-dashboard');

		try {
			// Get statistics
			$totalUsers = $this->userManager->countUsersTotal(0, false);
			if ($totalUsers === false) {
				$totalUsers = 0;
			}

			$today = $this->timeZoneService()->nowInStorage();
			$activeUsersToday = $this->timeEntryMapper->countDistinctUsersByDate($today);
			$unresolvedCount = $this->violationMapper->count(['resolved' => false]);

			// Get recent violations
			$recentViolations = $this->violationMapper->findUnresolved(10);
			$violationsData = [];
			foreach ($recentViolations as $violation) {
				$user = $this->userManager->get($violation->getUserId());
				$violationsData[] = [
					'id' => $violation->getId(),
					'userId' => $violation->getUserId(),
					'userDisplayName' => $user ? $user->getDisplayName() : $violation->getUserId(),
					'type' => $violation->getViolationType(),
					'severity' => $violation->getSeverity(),
					'date' => $violation->getDate() ? $violation->getDate()->format('Y-m-d') : null,
					'resolved' => $violation->getResolved()
				];
			}

			$withOvertimeTracking = $this->userOvertimeSettingsService->countUsersWithTrackingFrom();
			$withoutOvertimeTracking = max(0, $totalUsers - $withOvertimeTracking);

			$overtimePolicy = [
				'traffic_light_enabled' => $this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_TRAFFIC_LIGHT_ENABLED, '0') === '1',
				'bank_enabled' => $this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_BANK_ENABLED, '0') === '1',
				'bank_max_hours' => (float)$this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_BANK_MAX_HOURS, '100'),
				'bank_yellow_percent' => (int)$this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_BANK_YELLOW_PERCENT, '80'),
				'bank_red_percent' => (int)$this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_BANK_RED_PERCENT, '95'),
				'block_month_closure_pending_payout' => $this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_BLOCK_MONTH_CLOSURE_PENDING_PAYOUT, '0') === '1',
				'threshold_yellow_over' => (float)$this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_THRESHOLD_YELLOW_OVER, '20'),
				'threshold_red_over' => (float)$this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_THRESHOLD_RED_OVER, '40'),
				'threshold_yellow_under' => (float)$this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_THRESHOLD_YELLOW_UNDER, '-20'),
				'threshold_red_under' => (float)$this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_THRESHOLD_RED_UNDER, '-40'),
			];

			$response = new TemplateResponse('arbeitszeitcheck', 'admin-dashboard', $this->buildAdminShellParams(
				'admin-dashboard',
				$this->l10n->t('Administration - Status'),
				$this->adminOverviewPageHelp(),
			) + [
				'collapsePageHelp' => false,
				'statistics' => [
					'total_users' => $totalUsers,
					'active_users_today' => $activeUsersToday,
					'unresolved_violations' => $unresolvedCount,
					// §6 observability: split-day entries in state `review`.
					'split_review_entries' => $this->timeEntryMapper->countSplitReviewStateEntries(),
				],
				'overtime_onboarding' => [
					'show_banner' => $totalUsers > 0 && $withoutOvertimeTracking > 0,
					'without_tracking' => $withoutOvertimeTracking,
					'with_tracking' => $withOvertimeTracking,
					'total_users' => $totalUsers,
				],
				'overtime_policy' => $overtimePolicy,
				'recent_violations' => $violationsData,
			]);
			return $this->configureCSP($response, 'admin');
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::dashboard failed: ' . $e->getMessage(), ['exception' => $e]);
			$response = new TemplateResponse('arbeitszeitcheck', 'admin-dashboard', $this->buildAdminShellParams(
				'admin-dashboard',
				$this->l10n->t('Administration - Status'),
				$this->adminOverviewPageHelp(),
			) + [
				'collapsePageHelp' => false,
				'statistics' => [
					'total_users' => 0,
					'active_users_today' => 0,
					'unresolved_violations' => 0
				],
				'recent_violations' => [],
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			]);
			return $this->configureCSP($response, 'admin');
		}
	}

	/**
	 * Admin users management page (admin-only by default)
	 *
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function users(): TemplateResponse
	{
		$this->registerFrontEndAssets('admin-users', 'admin-users', [], ['common/datepicker']);

		$pageSize = 50;
		$filterParam = $this->request->getParam('filter');
		$filterRaw = is_string($filterParam) && trim($filterParam) !== '' ? trim($filterParam) : null;
		$searchParam = $this->request->getParam('search');
		$searchTerm = is_string($searchParam) ? trim($searchParam) : '';
		if (mb_strlen($searchTerm) > self::DASHBOARD_EMPLOYEES_MAX_SEARCH_LENGTH) {
			$searchTerm = mb_substr($searchTerm, 0, self::DASHBOARD_EMPLOYEES_MAX_SEARCH_LENGTH);
		}
		$filterError = null;
		try {
			$listResult = $this->adminEmployeeDirectoryService->listUsers(
				$filterRaw,
				$searchTerm,
				$pageSize,
				0,
				false,
				$this->readEmployeeListToken('model'),
				$this->readEmployeeListToken('status'),
			);
		} catch (InvalidEmployeeListFilterException $e) {
			$filterError = $this->l10n->t('Invalid employee list filter.');
			$searchTerm = '';
			$listResult = $this->adminEmployeeDirectoryService->listUsers(
				null,
				'',
				$pageSize,
				0,
				false,
			);
		}

		$usersData = [];
		foreach ($listResult['users'] as $user) {
			$usersData[] = $this->buildAdminUserSsrPayload($user);
		}

		$totalCount = $listResult['total'];
		$accessFilter = $listResult['filter'];
		$defaultFilter = $listResult['defaultFilter'];
		$hiddenCount = $listResult['hiddenCount'] ?? 0;
		$isAccessRestricted = $this->permissionService->isAccessRestrictionEnabled();
		$workingTimeModelOptions = [];
		try {
			foreach ($this->workingTimeModelMapper->findAll() as $model) {
				$workingTimeModelOptions[] = [
					'id' => (int)$model->getId(),
					'name' => (string)$model->getName(),
				];
			}
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->warning('Admin employee filter could not load working time models: ' . $e->getMessage());
		}

		$response = new TemplateResponse('arbeitszeitcheck', 'admin-users', array_merge(
			$this->buildAdminShellParams(
				'admin-users',
				$this->l10n->t('Employees'),
				$this->l10n->t('Manage employees and working time models'),
			),
			[
				'users' => $usersData,
				'total' => $totalCount,
				'accessFilter' => $accessFilter,
				'defaultFilter' => $defaultFilter,
				'hiddenCount' => $hiddenCount,
				'isAccessRestricted' => $isAccessRestricted,
				'truncated' => $listResult['truncated'],
				'workingTimeModels' => $workingTimeModelOptions,
				'search' => $searchTerm,
				'modelFilter' => $listResult['model'],
				'statusFilter' => $listResult['status'],
				'filterError' => $filterError,
				'urlGenerator' => $this->urlGenerator,
				'l' => $this->l10n,
				'organizationTimeCapture' => $this->timeCaptureMethodService->getOrganizationDefaults(),
				'holidayRegionContext' => [
					'country' => $this->getConfiguredCountry(),
					'defaultRegion' => $this->getConfiguredDefaultRegion(),
					'vacationDaysSuggestion' => LaborLawProfileFactory::profileForCountry($this->getConfiguredCountry())->vacationDaysSuggestion,
				],
			],
		));
		return $this->configureCSP($response, 'admin');
	}

	/**
	 * Dedicated employee profile page (replaces the former edit-user modal).
	 *
	 * Security: AppAdminMiddleware gates all AdminController methods. The
	 * userId path segment is resolved via the Nextcloud user manager; unknown
	 * accounts render a clear not-found state (no data leakage).
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function userDetail(string $userId): TemplateResponse
	{
		$this->registerFrontEndAssets('admin-user-detail', 'admin-users', [], ['common/datepicker', 'common/weekday-schedule']);

		$userId = trim($userId);
		$user = $userId !== '' ? $this->userManager->get($userId) : null;
		$found = $user !== null;
		$displayName = $found ? (string)$user->getDisplayName() : $userId;
		$pageTitle = $found
			? $displayName
			: $this->l10n->t('Employee not found');
		// Found profiles put User ID and Status under the name (page header slot).
		// The old review sentence is not shown. Unknown accounts keep a not-found lead.
		$pageHelp = $found
			? ''
			: $this->l10n->t('The requested employee account could not be found.');

		$response = new TemplateResponse('arbeitszeitcheck', 'admin-user-detail', array_merge(
			$this->buildAdminShellParams(
				'admin-user-detail',
				$pageTitle,
				$pageHelp,
			),
			[
				'detailUserId' => $userId,
				'detailUserFound' => $found,
				'detailDisplayName' => $displayName,
				'detailEmail' => $found ? ($user->getEMailAddress() ?? '') : '',
				'detailEnabled' => $found ? $user->isEnabled() : false,
				'employeesListUrl' => $this->urlGenerator->linkToRoute('arbeitszeitcheck.admin.users'),
				// Deep-link into Kiosk → Badges & PIN with this employee pre-selected.
				'kioskCredentialsUrl' => $found
					? $this->urlGenerator->linkToRoute(
						'arbeitszeitcheck.kiosk_admin.index',
						['user' => $userId],
					) . '#azc-kiosk-creds-heading'
					: $this->urlGenerator->linkToRoute('arbeitszeitcheck.kiosk_admin.index'),
				'urlGenerator' => $this->urlGenerator,
				'l' => $this->l10n,
				'organizationTimeCapture' => $this->timeCaptureMethodService->getOrganizationDefaults(),
				'holidayRegionContext' => [
					'country' => $this->getConfiguredCountry(),
					'defaultRegion' => $this->getConfiguredDefaultRegion(),
					'vacationDaysSuggestion' => LaborLawProfileFactory::profileForCountry($this->getConfiguredCountry())->vacationDaysSuggestion,
				],
			],
		));
		if (!$found) {
			$response->setStatus(Http::STATUS_NOT_FOUND);
		}
		return $this->configureCSP($response, 'admin');
	}

	/**
	 * Admin settings page (admin-only by default)
	 *
	 */
	/**
	 * Global settings index → default section (SETTINGS-PAGES-STANDARD).
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function settings(): RedirectResponse
	{
		$catalog = new \OCA\ArbeitszeitCheck\Service\AdminSettingsSectionCatalog();
		return new RedirectResponse(
			$catalog->url($this->urlGenerator, \OCA\ArbeitszeitCheck\Service\AdminSettingsSectionCatalog::DEFAULT_SECTION)
		);
	}

	/**
	 * Global settings section page (`/admin/settings/{section}`).
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function settingsSection(string $section): Response
	{
		$catalog = new \OCA\ArbeitszeitCheck\Service\AdminSettingsSectionCatalog();
		if (!$catalog->isSection($section)) {
			return new NotFoundResponse();
		}

		// The transfer section is engine-owned: it renders the synced partial
		// (templates/parts/settings/transfer.php) with its own script bundle,
		// outside the admin-settings form (nested <form> is invalid HTML).
		$isTransferSection = $section === \OCA\ArbeitszeitCheck\Service\AdminSettingsSectionCatalog::SECTION_TRANSFER;
		$this->registerFrontEndAssets(
			'admin-settings',
			'admin-settings',
			array_merge(
				['common/projectcheck', 'common/country-region', 'common/view-components'],
				$isTransferSection ? ['common/transfer'] : [],
			),
			array_merge(
				['common/admin-user-picker', 'admin-settings-legacy-redirect', 'admin-outlook-ical-subscription', 'admin-work-locations'],
				$isTransferSection ? ['transfer-bridge', 'transfer'] : [],
			)
		);

		$requireSubstituteJson = $this->appConfig->getAppValueString('require_substitute_types', '[]');
		$requireSubstituteTypes = json_decode($requireSubstituteJson, true);
		if (!is_array($requireSubstituteTypes)) {
			$requireSubstituteTypes = [];
		}
		$settings = $this->halfDaySettingsPayload() + [
			'assignmentsGapPolicy' => $this->assignmentsGapPolicy(),
			'workforcePolicy' => $this->workforcePolicyPayload(),
			'adminSettingsRevision' => $this->adminSettingsRevision(),
			'autoComplianceCheck' => $this->appConfig->getAppValueString('auto_compliance_check', '1') === '1',
			'realtimeComplianceCheck' => $this->appConfig->getAppValueString('realtime_compliance_check', '1') === '1',
			'complianceStrictMode' => $this->appConfig->getAppValueString('compliance_strict_mode', '0') === '1',
			'enableViolationNotifications' => $this->appConfig->getAppValueString('enable_violation_notifications', '1') === '1',
			'breakAutoFallbackEnabled' => $this->appConfig->getAppValueString('break_auto_fallback_enabled', '1') === '1',
			'breakAutoFallbackMinutes' => max(15, min(720, (int)$this->appConfig->getAppValueString('break_auto_fallback_minutes', '180'))),
			'breakAutoFallbackFlexWindowStart' => max(0, min(23, (int)$this->appConfig->getAppValueString('break_auto_fallback_flex_window_start', '11'))),
			'breakAutoFallbackFlexWindowEnd' => max(1, min(24, (int)$this->appConfig->getAppValueString('break_auto_fallback_flex_window_end', '16'))),
			'missingClockInRemindersEnabled' => $this->appConfig->getAppValueString('missing_clock_in_reminders_enabled', '1') === '1',
			'exportMidnightSplitEnabled' => $this->appConfig->getAppValueString('export_midnight_split_enabled', '1') === '1',
			'datevBeraternummer' => $this->appConfig->getAppValueString(Constants::CONFIG_DATEV_BERATERNUMMER, ''),
			'datevMandantennummer' => $this->appConfig->getAppValueString(Constants::CONFIG_DATEV_MANDANTENNUMMER, ''),
			'datevLohnartNormal' => $this->appConfig->getAppValueString(Constants::CONFIG_DATEV_LOHNART_NORMAL, '1000'),
			'datevLohnartUeberstunden' => $this->appConfig->getAppValueString(Constants::CONFIG_DATEV_LOHNART_UEBERSTUNDEN, '2000'),
			'monthClosureEnabled' => $this->appConfig->getAppValueString(Constants::CONFIG_MONTH_CLOSURE_ENABLED, '0') === '1',
			'monthClosureGraceDaysAfterEom' => max(0, min(90, (int)$this->appConfig->getAppValueString(Constants::CONFIG_MONTH_CLOSURE_GRACE_DAYS_AFTER_EOM, '0'))),
			'requireSubstituteTypes' => $requireSubstituteTypes,
			'sendIcalApprovedAbsences' => $this->appConfig->getAppValueString('send_ical_approved_absences', '1') === '1',
			'sendIcalToSubstitute' => $this->appConfig->getAppValueString('send_ical_to_substitute', '0') === '1',
			'sendIcalToManagers' => $this->appConfig->getAppValueString('send_ical_to_managers', '0') === '1',
			'sendEmailSubstitutionRequest' => $this->appConfig->getAppValueString('send_email_substitution_request', '1') === '1',
			'sendEmailSubstituteApprovedToEmployee' => $this->appConfig->getAppValueString('send_email_substitute_approved_to_employee', '1') === '1',
			'sendEmailSubstituteApprovedToManager' => $this->appConfig->getAppValueString('send_email_substitute_approved_to_manager', '1') === '1',
			'managerPendingEmailAbsences' => $this->appConfig->getAppValueString(Constants::CONFIG_MANAGER_PENDING_EMAIL_ABSENCES, '1') === '1',
			'managerPendingEmailManualEntries' => $this->appConfig->getAppValueString(Constants::CONFIG_MANAGER_PENDING_EMAIL_MANUAL_ENTRIES, '1') === '1',
			'managerPendingEmailCorrections' => $this->appConfig->getAppValueString(Constants::CONFIG_MANAGER_PENDING_EMAIL_CORRECTIONS, '1') === '1',
			'managerPendingEmailMode' => $this->appConfig->getAppValueString(Constants::CONFIG_MANAGER_PENDING_EMAIL_MODE, Constants::MANAGER_PENDING_EMAIL_MODE_IMMEDIATE) === Constants::MANAGER_PENDING_EMAIL_MODE_DIGEST
				? Constants::MANAGER_PENDING_EMAIL_MODE_DIGEST
				: Constants::MANAGER_PENDING_EMAIL_MODE_IMMEDIATE,
			'maxDailyHours' => (float)$this->appConfig->getAppValueString('max_daily_hours', $this->getProfileMaxDailyHoursDefault()),
			'minRestPeriod' => (float)$this->appConfig->getAppValueString('min_rest_period', $this->getProfileMinRestHoursDefault()),
			'timePickerMinuteStep' => \OCA\ArbeitszeitCheck\Support\TimePickerMinuteStep::normalize(
				(int)$this->appConfig->getAppValueString(
					Constants::CONFIG_TIME_PICKER_MINUTE_STEP,
					(string)\OCA\ArbeitszeitCheck\Constants::TIME_PICKER_MINUTE_STEP
				)
			),
			'country' => $this->getConfiguredCountry(),
			'germanState' => $this->getConfiguredDefaultRegion(),
			'weeklyAbsoluteMaxHours' => $this->getConfiguredSwissWeeklyAbsoluteMax(),
			'vacationDaysSuggestion' => LaborLawProfileFactory::profileForCountry($this->getConfiguredCountry())->vacationDaysSuggestion,
			'statutoryAutoReseed' => $this->appConfig->getAppValueString('statutory_auto_reseed', '1') === '1',
			'retentionPeriod' => (int)$this->appConfig->getAppValueString('retention_period', '2'),
			'absenceRequestSupplements' => \OCA\ArbeitszeitCheck\Support\AbsenceSupplementPolicy::map($this->appConfig),
			'absenceRequestCostCurrency' => \OCA\ArbeitszeitCheck\Support\AbsenceSupplementPolicy::costCurrency($this->appConfig),
			'teamAbsencePlanningEnabled' => $this->appConfig->getAppValueString(Constants::CONFIG_TEAM_ABSENCE_PLANNING_ENABLED, '0') === '1',
			'teamAbsencePeerVisibility' => in_array(
				$pv = $this->appConfig->getAppValueString(Constants::CONFIG_TEAM_ABSENCE_PEER_VISIBILITY, 'off'),
				['off', 'busy', 'typed'], true) ? $pv : 'off',
			'teamAbsencePeerGroups' => json_decode($this->appConfig->getAppValueString(Constants::CONFIG_TEAM_ABSENCE_PEER_GROUPS, '[]'), true) ?: [],
			'plannedAbsencesEnabled' => $this->appConfig->getAppValueString(Constants::CONFIG_PLANNED_ABSENCES_ENABLED, '0') === '1',
				'openPlannedWishes' => $this->openPlannedWishCount(),
			'absenceSupplementRows' => \OCA\ArbeitszeitCheck\Support\AbsenceSupplementPolicy::adminRows($this->appConfig, $this->l10n),
			'defaultWorkingHours' => (float)$this->appConfig->getAppValueString('default_working_hours', '8'),
			'vacationCarryoverExpiryMonth' => max(1, min(12, (int)$this->appConfig->getAppValueString(Constants::CONFIG_VACATION_CARRYOVER_EXPIRY_MONTH, '3'))),
			'vacationCarryoverExpiryDay' => max(1, min(31, (int)$this->appConfig->getAppValueString(Constants::CONFIG_VACATION_CARRYOVER_EXPIRY_DAY, '31'))),
			'vacationCarryoverMaxDays' => $this->appConfig->getAppValueString(Constants::CONFIG_VACATION_CARRYOVER_MAX_DAYS, ''),
			'vacationRolloverEnabled' => $this->appConfig->getAppValueString(Constants::CONFIG_VACATION_ROLLOVER_ENABLED, '1') === '1',
			'vacationRolloverIncludeUnusedAnnual' => $this->appConfig->getAppValueString(Constants::CONFIG_VACATION_ROLLOVER_INCLUDE_UNUSED_ANNUAL, '0') === '1',
			'timeEntryChangesRequireApproval' => $this->appConfig->getAppValueString(Constants::CONFIG_TIME_ENTRY_CHANGES_REQUIRE_APPROVAL, '0') === '1',
			'manualTimeEntriesRequireApproval' => $this->appConfig->getAppValueString(Constants::CONFIG_MANUAL_TIME_ENTRIES_REQUIRE_APPROVAL, '0') === '1',
			'clockStampingEnabled' => $this->timeCaptureMethodService->isOrganizationClockStampingEnabled(),
			'manualTimeEntryEnabled' => $this->timeCaptureMethodService->isOrganizationManualTimeEntryEnabled(),
			'offlineStampMaxPastHours' => \OCA\ArbeitszeitCheck\Support\OfflineStampSkewPolicy::fromAppConfigString(
				$this->appConfig->getAppValueString(
					Constants::CONFIG_OFFLINE_STAMP_MAX_PAST_HOURS,
					(string)\OCA\ArbeitszeitCheck\Support\OfflineStampSkewPolicy::DEFAULT_PAST_HOURS
				)
			),
			'autoClockOutEnabled' => $this->appConfig->getAppValueString(Constants::CONFIG_AUTO_CLOCK_OUT_ENABLED, '0') === '1',
			'autoClockOutHour' => $this->autoClockOutHourFromConfig(),
			'autoClockOutScope' => $this->autoClockOutScopeFromConfig(),
			'autoClockOutLastRun' => $this->autoClockOutLastRunFromConfig(),
			'accessRestrictionEnabled' => $this->isAccessRestrictionEnabledFromConfig(),
			'accessAllowedGroups' => $this->getAllowedAccessGroupsFromConfig(),
			'accessAllowedUserIds' => $this->getConfiguredAccessAllowedUserIds(),
			'appAdminUserIds' => $this->getConfiguredAppAdminUserIds(),
			'projectCheckIntegrationEnabled' => $this->isProjectCheckInstalledOnInstance()
				&& $this->appConfig->getAppValueString(Constants::CONFIG_PROJECTCHECK_INTEGRATION_ENABLED, Constants::CONFIG_PROJECTCHECK_INTEGRATION_DEFAULT) === '1',
			'breakPolicy' => $this->breakPolicyPayloadForSettings(),
		];

		$projectCheckAvailable = $this->isProjectCheckInstalledOnInstance();

		$extraTemplateData = [];

		$shell = $this->buildAdminShellParams(
			'admin-settings',
			$catalog->label($this->l10n, $section),
			$catalog->help($this->l10n, $section),
		);
		// Admin IA (sidebar hierarchy): App → Administration (plain text, same as
		// every admin page) → Global settings (link to the section index) → section.
		$shell['breadcrumbParents'] = [
			['label' => $this->l10n->t('Administration')],
			[
				'label' => $this->l10n->t('Global settings'),
				'url' => $catalog->url(
					$this->urlGenerator,
					\OCA\ArbeitszeitCheck\Service\AdminSettingsSectionCatalog::DEFAULT_SECTION
				),
			],
		];

		$response = new TemplateResponse('arbeitszeitcheck', 'admin-settings', array_merge(
			$shell,
			[
				'settings' => $settings,
				'settingsSection' => $section,
				'settingsPages' => $catalog->chipBarPayload($this->l10n, $this->urlGenerator, $section),
				'availableGroups' => $this->getAvailableGroupsForAccessControl(),
				'availableAppAdmins' => $this->getAvailableAppAdminsForAccessControl(),
				'availableAccessUsers' => $this->getAvailableAccessUsersForAccessControl(),
				'urlGenerator' => $this->urlGenerator,
				'settingsShell' => 'app',
				'inAppAdminSettingsUrl' => $catalog->url(
					$this->urlGenerator,
					\OCA\ArbeitszeitCheck\Service\AdminSettingsSectionCatalog::DEFAULT_SECTION
				),
				'supportUsUrl' => $this->urlGenerator->linkToRoute('arbeitszeitcheck.admin.supportUs'),
				'projectCheckAvailable' => $projectCheckAvailable,
				'projectCheckEnabledForCurrentUser' => $this->appManager->isEnabledForUser(Constants::APP_ID_PROJECTCHECK) === true,
				'projectCheckAppsUrl' => $this->projectCheckAppsSettingsUrl(),
				'requesttoken' => Util::callRegister(),
				'useAppTeams' => $this->appConfig->getAppValueString('use_app_teams', '0') === '1',
				// Synced transfer partial contract (parts/settings/transfer.php).
				'isSystemAdmin' => $this->groupManager->isAdmin(
					(string)($this->userSession->getUser()?->getUID() ?? '')
				),
				'transferLastReceipt' => $isTransferSection
					? $this->transferReceiptStore()?->lastReceipt()
					: null,
			],
			$extraTemplateData,
		));
		return $this->configureCSP($response, 'admin');
	}

	/**
	 * Support & us — partner care / invoiceable options (admin-only; informational CTAs).
	 *
	 * Security: AppAdminMiddleware gates all AdminController methods. This page
	 * never gates AGPL use; it only surfaces mailto/https CTAs with noopener on
	 * external targets.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function supportUs(): TemplateResponse
	{
		$this->registerFrontEndAssets('', 'admin-support-us');

		$response = new TemplateResponse('arbeitszeitcheck', 'admin-support-us', array_merge(
			$this->buildAdminShellParams(
				'admin-support-us',
				$this->l10n->t('Support & us'),
				$this->l10n->t('Partner care, workshops, commissioned features, and voluntary sponsors — the app stays free under AGPL.'),
			),
			[
				'urlGenerator' => $this->urlGenerator,
			],
		));
		return $this->configureCSP($response, 'admin');
	}

	/**
	 * Admin notifications page (alerts, calendar email, HR mailbox).
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function notifications(): TemplateResponse
	{
		$this->registerFrontEndAssets(
			'admin-notifications',
			'admin-notifications',
			['admin-settings'],
			['admin-policy-legacy-redirect']
		);

		$response = new TemplateResponse('arbeitszeitcheck', 'admin-notifications', array_merge(
			$this->buildAdminShellParams(
				'admin-notifications',
				$this->l10n->t('Notifications'),
				$this->l10n->t('Reminders, calendar emails, overtime alerts, and HR mailbox.'),
			),
			[
				'settings' => $this->buildNotificationSettingsPayload(),
				'absenceTypes' => $this->getNotificationAbsenceTypes(),
				'eventTypes' => $this->getNotificationEventTypes(),
				'urlGenerator' => $this->urlGenerator,
				'l' => $this->l10n,
				'requesttoken' => Util::callRegister(),
			],
		));

		return $this->configureCSP($response, 'admin');
	}

	/**
	 * Admin overtime settings (bank cap + hour premiums).
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function overtimeSettings(): TemplateResponse
	{
		$this->registerFrontEndAssets('admin-notifications', 'admin-notifications', ['admin-settings']);

		// Calculate premium night preset for the template
		$settings = $this->buildNotificationSettingsPayload();
		$premiumNightPreset = 'at';
		$pp = is_array($settings['premiumPolicy'] ?? null) ? $settings['premiumPolicy'] : [];
		foreach ((array)($pp['categories'] ?? []) as $pc) {
			if (is_array($pc) && ($pc['id'] ?? '') === 'night' && ($pc['window_start'] ?? '') === '23:00') {
				$premiumNightPreset = 'de';
				break;
			}
		}

		$response = new TemplateResponse('arbeitszeitcheck', 'admin-overtime-settings', array_merge(
			$this->buildAdminShellParams(
				'admin-overtime-settings',
				$this->l10n->t('Overtime & premiums'),
				$this->l10n->t('Overtime bank and hour premiums for reports.'),
			),
			[
				'settings' => $settings,
				'urlGenerator' => $this->urlGenerator,
				'l' => $this->l10n,
				'requesttoken' => Util::callRegister(),
				'premiumNightPreset' => $premiumNightPreset,
			],
		));

		return $this->configureCSP($response, 'admin');
	}

	private function getConfiguredSwissWeeklyAbsoluteMax(): int
	{
		if ($this->laborLawProfileFactory !== null) {
			return (int)$this->laborLawProfileFactory->resolveSwissWeeklyAbsoluteMax();
		}
		$raw = (int)$this->appConfig->getAppValueString(
			LaborLawProfileFactory::CONFIG_KEY_WEEKLY_ABSOLUTE_MAX,
			'45'
		);

		return $raw === 50 ? 50 : 45;
	}

	private function clearLaborLawProfileCache(): void
	{
		if ($this->laborLawProfileFactory !== null) {
			$this->laborLawProfileFactory->clearCache();
			return;
		}
		try {
			\OCP\Server::get(LaborLawProfileFactory::class)->clearCache();
		} catch (\Throwable) {
			// Unit tests may not have a DI container.
		}
	}

	/**
	 * Instance country ('DE'/'AT'/'CH'), validated with a safe German fallback.
	 */
	private function getConfiguredCountry(): string
	{
		$country = strtoupper(trim($this->appConfig->getAppValueString('country', RegionRegistry::COUNTRY_DE)));

		return RegionRegistry::isSupportedCountry($country) ? $country : RegionRegistry::COUNTRY_DE;
	}

	/**
	 * Open-wish residue for the admin "Absence planning" card (FM-06
	 * disable-drift): "N verbleibende Urlaubswünsche" before disabling.
	 */
	private function openPlannedWishCount(): int
	{
		try {
			return \OCP\Server::get(\OCA\ArbeitszeitCheck\Db\AbsenceMapper::class)->countPlanned();
		} catch (\Throwable) {
			return 0;
		}
	}

	/** Stored auto clock-out hour normalised to 0–23 for GET payloads. */
	private function autoClockOutHourFromConfig(): int
	{
		$raw = $this->appConfig->getAppValueString(Constants::CONFIG_AUTO_CLOCK_OUT_HOUR, (string)Constants::AUTO_CLOCK_OUT_DEFAULT_HOUR);
		$hour = is_numeric($raw) ? (int)$raw : Constants::AUTO_CLOCK_OUT_DEFAULT_HOUR;
		return max(0, min(23, $hour));
	}

	/** Stored auto clock-out scope normalised to the allowlist for GET payloads. */
	private function autoClockOutScopeFromConfig(): string
	{
		$scope = $this->appConfig->getAppValueString(Constants::CONFIG_AUTO_CLOCK_OUT_SCOPE, Constants::AUTO_CLOCK_OUT_SCOPE_TODAY);
		return in_array($scope, [Constants::AUTO_CLOCK_OUT_SCOPE_TODAY, Constants::AUTO_CLOCK_OUT_SCOPE_ALL_OPEN], true)
			? $scope
			: Constants::AUTO_CLOCK_OUT_SCOPE_TODAY;
	}

	/**
	 * Last-run diagnostics report persisted by AutoClockOutJob — read-only;
	 * corrupt JSON degrades to null (template shows "no run recorded yet").
	 */
	private function autoClockOutLastRunFromConfig(): ?array
	{
		$raw = $this->appConfig->getAppValueString(Constants::CONFIG_AUTO_CLOCK_OUT_LAST_RUN, '');
		if ($raw === '') {
			return null;
		}
		$decoded = json_decode($raw, true);
		return is_array($decoded) ? $decoded : null;
	}

	/**
	 * Bachus: admin APIs always speak calendar days; storage may be hours.
	 */
	private function vacationUnitService(): \OCA\ArbeitszeitCheck\Service\VacationUnitService
	{
		$config = $this->config;
		if ($config === null) {
			$config = \OCP\Server::get(\OCP\IConfig::class);
			$this->config = $config;
		}

		return new \OCA\ArbeitszeitCheck\Service\VacationUnitService($config);
	}

	private function presentAdminVacationDays(?float $stored): ?float
	{
		if ($stored === null) {
			return null;
		}

		return $this->vacationUnitService()->storedAmountToAdminDays($stored);
	}

	/**
	 * Optional YYYY query param for admin balance fields (carryover / overtime).
	 * Empty → current calendar year. Invalid → null (caller returns 400).
	 */
	private function resolveAdminBalanceYearParam(string $paramName): ?int
	{
		$raw = $this->request->getParam($paramName);
		if ($raw === null || $raw === '') {
			return (int)date('Y');
		}
		if (!is_scalar($raw)) {
			return null;
		}
		$trimmed = trim((string)$raw);
		if (!preg_match('/^\d{4}$/', $trimmed)) {
			return null;
		}
		$year = (int)$trimmed;
		if ($year < 2000 || $year > 2100) {
			return null;
		}

		return $year;
	}

	/**
	 * @param array<string, mixed> $summary
	 * @return array<string, mixed>
	 */
	private function presentUserWorkingTimeModelSummary(array $summary): array
	{
		if (isset($summary['vacationDaysPerYear']) && $summary['vacationDaysPerYear'] !== null) {
			$summary['vacationDaysPerYear'] = $this->presentAdminVacationDays((float)$summary['vacationDaysPerYear']);
		}

		return $summary;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function buildAdminUserSsrPayload(\OCP\IUser $user): array
	{
		$userId = $user->getUID();
		$currentModel = $this->userWorkingTimeModelMapper->findCurrentByUser($userId);
		$workingTimeModel = null;
		if ($currentModel) {
			try {
				$workingTimeModel = $this->workingTimeModelMapper->find($currentModel->getWorkingTimeModelId());
			} catch (\Throwable $e) {
				// Model might have been deleted
			}
		}

		$startDate = $currentModel ? $currentModel->getStartDate() : null;
		$endDate = $currentModel ? $currentModel->getEndDate() : null;

		return [
			'userId' => $userId,
			'displayName' => $user->getDisplayName(),
			'email' => $user->getEMailAddress(),
			'enabled' => $user->isEnabled(),
			'workingTimeModel' => $workingTimeModel ? [
				'id' => $workingTimeModel->getId(),
				'name' => $workingTimeModel->getName(),
			] : null,
			'vacationDaysPerYear' => $currentModel ? $currentModel->getVacationDaysPerYear() : null,
			'workingTimeModelStartDate' => $startDate ? $startDate->format('Y-m-d') : null,
			'workingTimeModelEndDate' => $endDate ? $endDate->format('Y-m-d') : null,
			'workingTimeModelAssignments' => $this->safeAssignmentsList($userId),
			'overtimeTrackingFrom' => $this->userOvertimeSettingsService->getTrackingFrom($userId)?->format('Y-m-d'),
		];
	}

	/**
	 * Assignment list for the profile payload — fails soft so a resolver
	 * outage never takes the whole user payload down.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function safeAssignmentsList(string $userId): array
	{
		try {
			return $this->userWorkingTimeAssignmentService()->listForUser($userId);
		} catch (\Throwable) {
			return [];
		}
	}

	/**
	 * Deleted planned periods for the profile. Fails soft so an audit
	 * outage never takes the employee page down.
	 *
	 * @return array{entries: list<array<string, mixed>>, truncated: bool}
	 */
	private function safeRemovedList(string $userId): array
	{
		try {
			return $this->userWorkingTimeAssignmentService()->listRemovedForUser($userId);
		} catch (\Throwable) {
			return ['entries' => [], 'truncated' => false];
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function buildAdminUserApiPayload(\OCP\IUser $user): array
	{
		$userId = (string)$user->getUID();
		$currentYear = (int)date('Y');
		$policy = $this->userVacationPolicyAssignmentMapper->findCurrentByUser($userId);
		$entitlementPreview = $this->vacationEntitlementEngine->computeForDate($userId, new \DateTimeImmutable('today'));
		$entitlementFullDays = round((float)$entitlementPreview['days'], 2);
		$entitlementProration = $this->vacationProrationService->prorateForYear($userId, $currentYear, $entitlementFullDays);

		$currentModel = $this->userWorkingTimeModelMapper->findCurrentByUser($userId);
		$workingTimeModel = null;
		if ($currentModel) {
			try {
				$workingTimeModel = $this->workingTimeModelMapper->find($currentModel->getWorkingTimeModelId());
			} catch (\Throwable $e) {
				// Model might have been deleted
			}
		}

		$today = $this->timeZoneService()->nowInStorage();
		$today->setTime(0, 0, 0);
		$hasTimeEntriesToday = $this->timeEntryMapper->hasEntriesOnDate($userId, $today);

		return [
			'userId' => $userId,
			'displayName' => (string)$user->getDisplayName(),
			'email' => $user->getEMailAddress(),
			'enabled' => $user->isEnabled(),
			'workingTimeModel' => $workingTimeModel ? [
				'id' => $workingTimeModel->getId(),
				'name' => $workingTimeModel->getName(),
				'type' => $workingTimeModel->getType(),
				'weeklyHours' => $workingTimeModel->getWeeklyHours(),
				'dailyHours' => $workingTimeModel->getDailyHours(),
				'workDaysPerWeek' => $workingTimeModel->getWorkDaysPerWeek(),
				'isPersonal' => $workingTimeModel->isPersonal(),
				'weekdaySchedule' => $workingTimeModel->getWeekdaySchedule()?->toArray(),
			] : null,
			'vacationDaysPerYear' => $currentModel
				? $this->presentAdminVacationDays((float)$currentModel->getVacationDaysPerYear())
				: null,
			'workingTimeModelStartDate' => $currentModel && ($startDate = $currentModel->getStartDate()) ? $startDate->format('Y-m-d') : null,
			'workingTimeModelEndDate' => $currentModel && ($endDate = $currentModel->getEndDate()) ? $endDate->format('Y-m-d') : null,
			'workingTimeModelAssignments' => $this->safeAssignmentsList($userId),
			'hasTimeEntriesToday' => $hasTimeEntriesToday,
			'vacationCarryoverDays' => $this->presentAdminVacationDays(
				(float)$this->vacationYearBalanceMapper->getCarryoverDays($userId, $currentYear)
			),
			'vacationCarryoverYear' => $currentYear,
			'vacationPolicy' => $policy ? [
				'id' => $policy->getId(),
				'vacationMode' => $policy->getVacationMode(),
				'manualDays' => $this->presentAdminVacationDays(
					$policy->getManualDays() !== null ? (float)$policy->getManualDays() : null
				),
				'tariffRuleSetId' => $policy->getTariffRuleSetId(),
				'overrideReason' => $policy->getOverrideReason(),
				'effectiveFrom' => $policy->getEffectiveFrom()?->format('Y-m-d'),
				'effectiveTo' => $policy->getEffectiveTo()?->format('Y-m-d'),
				'inheritLowerLayers' => $policy->isInherit(),
			] : null,
			'entitlementPreview' => [
				'days' => (float)$entitlementProration['days'],
				'fullYearDays' => $entitlementFullDays,
				'prorated' => (bool)$entitlementProration['prorated'],
				'prorationMethod' => $entitlementProration['method'],
				'monthsCovered' => $entitlementProration['months_covered'],
				'source' => $entitlementPreview['source'],
				'ruleSetId' => $entitlementPreview['ruleSetId'],
			],
			'overtimeTrackingFrom' => $this->userOvertimeSettingsService->getTrackingFrom($userId)?->format('Y-m-d'),
			'employmentStart' => $this->userEmploymentSettingsService->getEmploymentStart($userId)?->format('Y-m-d'),
			'employmentEnd' => $this->userEmploymentSettingsService->getEmploymentEnd($userId)?->format('Y-m-d'),
		];
	}

	/**
	 * Profile default for max_daily_hours when the key is unset (DE 10 / AT 12).
	 * Explicit admin values always win — this is only the getAppValue fallback.
	 */
	private function getProfileMaxDailyHoursDefault(): string
	{
		return (string)LaborLawProfileFactory::profileForCountry($this->getConfiguredCountry())->dailyMaxHoursDefault;
	}

	/**
	 * Profile default for min_rest_period when the key is unset.
	 */
	private function getProfileMinRestHoursDefault(): string
	{
		return (string)LaborLawProfileFactory::profileForCountry($this->getConfiguredCountry())->minRestHoursDefault;
	}

	/**
	 * Instance default holiday region, validated against the registry with a
	 * country-aware fallback (DE => NW, AT => AT-W).
	 */
	private function getConfiguredDefaultRegion(): string
	{
		$country = $this->getConfiguredCountry();
		$stored = $this->appConfig->getAppValueString(
			'german_state',
			RegionRegistry::defaultRegionForCountry($country)
		);

		return RegionRegistry::resolveDefaultRegionForCountry($country, $stored);
	}

	/**
	 * Admin holidays / calendars page (admin-only by default)
	 *
	 * Dedicated UI to explain and manage holiday calendars per region.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function holidays(): TemplateResponse
	{
		// One-time legacy migration: import old company_holidays JSON into at_holidays
		$this->migrateLegacyCompanyHolidaysIfNeeded();

		$this->registerFrontEndAssets('admin-holidays', 'admin-holidays', ['common/country-region'], ['common/datepicker']);

		$defaultState = $this->getConfiguredDefaultRegion();
		$statutoryAutoReseed = $this->appConfig->getAppValueString('statutory_auto_reseed', '1') === '1';
		$settingsCatalog = new \OCA\ArbeitszeitCheck\Service\AdminSettingsSectionCatalog();

		$response = new TemplateResponse('arbeitszeitcheck', 'admin-holidays', array_merge(
			$this->buildAdminShellParams(
				'admin-holidays',
				$this->l10n->t('Holidays and calendars'),
				$this->l10n->t('Manage regional holiday calendars and the organisation default calendar.'),
			),
			[
				'defaultState' => $defaultState,
				'country' => $this->getConfiguredCountry(),
				'statutoryAutoReseed' => $statutoryAutoReseed,
				'settingsUrl' => $this->urlGenerator->linkToRoute('arbeitszeitcheck.admin.settings'),
				'calendarSubscriptionUrl' => $settingsCatalog->url(
					$this->urlGenerator,
					\OCA\ArbeitszeitCheck\Service\AdminSettingsSectionCatalog::SECTION_OUTLOOK_SUBSCRIPTION,
				),
				'adminSettingsRevision' => $this->adminSettingsRevision(),
				'urlGenerator' => $this->urlGenerator,
				'l' => $this->l10n,
			],
		));

		return $this->configureCSP($response, 'admin');
	}

	/**
	 * Get additional company holidays configuration (legacy, app-wide list).
	 *
	 * New code should use getStateHolidays() which is backed by at_holidays.
	 *
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getCompanyHolidays(): JSONResponse
	{
		try {
			$json = $this->appConfig->getAppValueString('company_holidays', '[]');
			$items = json_decode($json, true);
			if (!is_array($items)) {
				$items = [];
			}

			// Normalize items
			$holidays = [];
			foreach ($items as $item) {
				if (!is_array($item)) {
					continue;
				}
				$date = isset($item['date']) ? (string)$item['date'] : '';
				$name = isset($item['name']) ? (string)$item['name'] : '';
				if ($date === '' || $name === '') {
					continue;
				}
				$holidays[] = [
					'date' => $date,
					'name' => $name,
					'scope' => isset($item['scope']) ? (string)$item['scope'] : '',
					'kind' => isset($item['kind']) && $item['kind'] === 'half' ? 'half' : 'full',
				];
			}

			return new JSONResponse([
				'success' => true,
				'holidays' => $holidays,
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::getCompanyHolidays failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Create or update a single company holiday entry (identified by date).
	 *
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	public function saveCompanyHoliday(): JSONResponse
	{
		try {
			$params = $this->request->getParams();
			$date = isset($params['date']) ? trim((string)$params['date']) : '';
			$name = isset($params['name']) ? trim((string)$params['name']) : '';
			$scope = isset($params['scope']) ? trim((string)$params['scope']) : '';
			$kind = isset($params['kind']) && (string)$params['kind'] === 'half' ? 'half' : 'full';

			if ($date === '' || $name === '') {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Date and name are required for a holiday'),
				], Http::STATUS_BAD_REQUEST);
			}

			// Basic date validation (ISO yyyy-mm-dd)
			try {
				$d = new \DateTime($date);
				// Normalize format
				$date = $d->format('Y-m-d');
			} catch (\Throwable $e) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Invalid date format. Expected yyyy-mm-dd.'),
				], Http::STATUS_BAD_REQUEST);
			}

			// Load existing entries
			$json = $this->appConfig->getAppValueString('company_holidays', '[]');
			$items = json_decode($json, true);
			if (!is_array($items)) {
				$items = [];
			}

			// Upsert by date
			$found = false;
			foreach ($items as &$item) {
				if (isset($item['date']) && (string)$item['date'] === $date) {
					$item['name'] = $name;
					$item['scope'] = $scope;
					$item['kind'] = $kind;
					$found = true;
					break;
				}
			}
			unset($item);

			if (!$found) {
				$items[] = [
					'date' => $date,
					'name' => $name,
					'scope' => $scope,
					'kind' => $kind,
				];
			}

			$this->appConfig->setAppValueString('company_holidays', json_encode($items));

			return new JSONResponse([
				'success' => true,
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::saveCompanyHoliday failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Delete a company holiday identified by date.
	 *
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	public function deleteCompanyHoliday(): JSONResponse
	{
		try {
			$date = isset($this->request->getParams()['date']) ? trim((string)$this->request->getParams()['date']) : '';
			if ($date === '') {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Date is required to delete a holiday'),
				], Http::STATUS_BAD_REQUEST);
			}

			$json = $this->appConfig->getAppValueString('company_holidays', '[]');
			$items = json_decode($json, true);
			if (!is_array($items)) {
				$items = [];
			}

			$newItems = [];
			foreach ($items as $item) {
				if (!is_array($item) || !isset($item['date']) || (string)$item['date'] !== $date) {
					$newItems[] = $item;
				}
			}

			$this->appConfig->setAppValueString('company_holidays', json_encode($newItems));

			return new JSONResponse([
				'success' => true,
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::deleteCompanyHoliday failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Get holidays for a given state and year (backed by at_holidays).
	 *
	 * @param string $state
	 * @param int $year
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getStateHolidays(string $state, int $year): JSONResponse
	{
		try {
			$this->migrateLegacyCompanyHolidaysIfNeeded();

			$state = strtoupper(trim($state));
			if (!RegionRegistry::isValidRegion($state)) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Invalid region code'),
				], Http::STATUS_BAD_REQUEST);
			}
			if ($year < 1970 || $year > 2100) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Invalid year'),
				], Http::STATUS_BAD_REQUEST);
			}

			$start = new \DateTimeImmutable(sprintf('%04d-01-01', $year));
			$end = new \DateTimeImmutable(sprintf('%04d-12-31', $year));

			// Use HolidayService as primary source (DB-backed, incl. any
			// manually erfasste Firmen-/Custom-Feiertage).
			$dtoList = $this->holidayCalendarService->getHolidaysForRange(
				$state,
				new \DateTime($start->format('Y-m-d')),
				new \DateTime($end->format('Y-m-d'))
			);

			return new JSONResponse([
				'success' => true,
				'state' => $state,
				'year' => $year,
				'statutoryAutoReseed' => $this->appConfig->getAppValueString('statutory_auto_reseed', '1') === '1',
				'holidays' => $dtoList,
				// B-R7: rules (with skipped years) power the ↻-badges,
				// skip/stop actions and the shadow-hint in the admin list.
				'rules' => $this->holidayRuleService()->listForState($state),
				'skipped_rules' => $this->holidayRuleService()->skippedInstancesForStateYear($state, $year),
				'period' => [
					'start' => $start->format('Y-m-d'),
					'end' => $end->format('Y-m-d'),
				],
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::getStateHolidays failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Suggested (non-statutory) company holidays for a region and year.
	 *
	 * Returns the catalog suggestions (e.g. Good Friday, patron saint days,
	 * 24/31 December for Austria) together with an "exists" flag telling the
	 * UI whether a holiday is already present on that date. Suggestions are
	 * never seeded automatically — the admin adds them explicitly (plan §5.3).
	 *
	 * @param string $state Region code (e.g. 'NW', 'AT-W')
	 * @param int $year Four-digit year
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getHolidaySuggestions(string $state, int $year): JSONResponse
	{
		try {
			$state = strtoupper(trim($state));
			if (!RegionRegistry::isValidRegion($state)) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Invalid region code'),
				], Http::STATUS_BAD_REQUEST);
			}
			if ($year < 1970 || $year > 2100) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Invalid year'),
				], Http::STATUS_BAD_REQUEST);
			}

			// B-R4: anchor metadata comes from the catalog, never inferred
			// from date equality (a fixed MM-DD day can coincidentally land
			// on easter+offset in a given year).
			$suggested = HolidayCatalogResolver::suggestedCompanyHolidayEntriesForRegionAndYear($state, $year);

			// Existing holidays (any scope) on the same dates, so the UI can
			// disable "Add" buttons for dates that are already covered.
			$existingByDate = [];
			foreach ($this->holidayCalendarService->getHolidaysForRange(
				$state,
				new \DateTime(sprintf('%04d-01-01', $year)),
				new \DateTime(sprintf('%04d-12-31', $year))
			) as $dto) {
				if (!empty($dto['date'])) {
					$existingByDate[(string)$dto['date']] = true;
				}
			}

			// EC-B9: active rules of the state keyed by rule_key so the UI
			// can disable "add annually" where a rule already covers the day.
			$activeRuleKeys = [];
			foreach ($this->holidayRuleService()->listForState($state) as $rule) {
				if (!empty($rule['active'])) {
					$activeRuleKeys[(string)$rule['rule_key']] = true;
				}
			}

			$suggestions = [];
			$country = RegionRegistry::countryOf($state);
			foreach ($suggested as $date => $entry) {
				$anchor = $entry['anchor'] ?? ['type' => 'date'];
				$ruleKey = ($anchor['type'] ?? '') === 'easter'
					? \OCA\ArbeitszeitCheck\Db\HolidayRule::ruleKeyFor('easter', 0, 0, (int)($anchor['offset'] ?? 0))
					: \OCA\ArbeitszeitCheck\Db\HolidayRule::ruleKeyFor('date', (int)($anchor['month'] ?? 0), (int)($anchor['day'] ?? 0), 0);
				$suggestions[] = [
					'date' => $date,
					'name' => $this->l10n->t($entry['name']),
					'name_msgid' => $entry['name'],
					'anchor' => $anchor,
					'kind' => $this->suggestedCompanyHolidayKind((string)$date, $country),
					'exists' => isset($existingByDate[$date]),
					'recurring_exists' => isset($activeRuleKeys[$ruleKey]),
				];
			}

			return new JSONResponse([
				'success' => true,
				'state' => $state,
				'year' => $year,
				'country' => $country,
				'suggestions' => $suggestions,
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::getHolidaySuggestions failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Default kind when promoting a catalog suggestion to a company holiday.
	 * AT/CH 24 Dec and 31 Dec are almost always half-days in practice.
	 */
	private function suggestedCompanyHolidayKind(string $date, string $country): string
	{
		if (($country === RegionRegistry::COUNTRY_AT || $country === RegionRegistry::COUNTRY_CH)
			&& preg_match('/^\d{4}-12-(24|31)$/', $date) === 1) {
			return 'half';
		}

		return 'full';
	}

	/**
	 * Create or update a state holiday (backed by at_holidays).
	 *
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	public function saveStateHoliday(): JSONResponse
	{
		try {
			$this->migrateLegacyCompanyHolidaysIfNeeded();

			// Support both traditional form-encoded requests and modern JSON bodies
			$params = $this->request->getParams();
			if ($params === [] || $params === null) {
				$contentType = (string)$this->request->getHeader('Content-Type');
				if (str_contains($contentType, 'application/json')) {
					$raw = @file_get_contents('php://input');
					if (is_string($raw) && $raw !== '') {
						$decoded = json_decode($raw, true);
						if (is_array($decoded)) {
							$params = $decoded;
						}
					}
				}
				if (!is_array($params)) {
					$params = [];
				}
			}
			$id = isset($params['id']) ? (int)$params['id'] : 0;
			$state = isset($params['state']) ? strtoupper(trim((string)$params['state'])) : '';
			$date = isset($params['date']) ? trim((string)$params['date']) : '';
			$name = isset($params['name']) ? trim((string)$params['name']) : '';
			$kind = isset($params['kind']) && (string)$params['kind'] === Holiday::KIND_HALF ? Holiday::KIND_HALF : Holiday::KIND_FULL;
			$scope = isset($params['scope']) ? trim((string)$params['scope']) : Holiday::SCOPE_COMPANY;

			if ($state === '' || $date === '' || $name === '') {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('State, date, and name are required for a holiday'),
				], Http::STATUS_BAD_REQUEST);
			}
			if (!RegionRegistry::isValidRegion($state)) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Invalid region code'),
				], Http::STATUS_BAD_REQUEST);
			}

			try {
				$dateObj = new \DateTime($date);
				$dateObj->setTime(0, 0, 0);
			} catch (\Throwable $e) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Invalid date format. Expected yyyy-mm-dd.'),
				], Http::STATUS_BAD_REQUEST);
			}

			if (!in_array($scope, [Holiday::SCOPE_STATUTORY, Holiday::SCOPE_COMPANY, Holiday::SCOPE_CUSTOM], true)) {
				$scope = Holiday::SCOPE_COMPANY;
			}

			// Statutory holidays may be half-day in Switzerland (E-6). Do not
			// force full-day here — the catalog seeds the correct kind, and
			// admins may correct kind without being overwritten.
			if ($scope === Holiday::SCOPE_STATUTORY && $kind !== Holiday::KIND_HALF) {
				$kind = Holiday::KIND_FULL;
			}

			// Conflict pre-check against the unique (state, date, scope) index:
			// a friendly 409 instead of a DB-level constraint error.
			$conflictId = $this->holidayMapper->findIdForStateDateScope($state, $dateObj->format('Y-m-d'), $scope);
			if ($conflictId !== null && $conflictId !== $id) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('A holiday with this scope already exists on this date for this region. Edit the existing entry instead.'),
				], Http::STATUS_CONFLICT);
			}

			// B-R5: recurring=true stores an annual rule instead of a
			// single-year row. Rules are company/custom scope only —
			// statutory days stay exclusively catalog-managed.
			$recurringParam = $params['recurring'] ?? null;
			if ($recurringParam !== null
				&& !in_array($recurringParam, [true, 1, '1', 'true', 'on', false, 0, '0', 'false', 'off'], true)) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('The recurring flag is invalid.'),
					'reason' => 'invalid_param',
				], Http::STATUS_BAD_REQUEST);
			}
			$recurring = in_array($recurringParam, [true, 1, '1', 'true', 'on'], true);
			if ($recurring && $id > 0) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('An existing single-day entry cannot be updated into an annual rule — use the "Repeat every year" action instead.'),
				], Http::STATUS_BAD_REQUEST);
			}
			if ($recurring && $scope === Holiday::SCOPE_STATUTORY) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Statutory holidays cannot become annual rules.'),
				], Http::STATUS_BAD_REQUEST);
			}
			if ($recurring) {
				$performedBy = $this->getPerformedBy();
				// Only pass keys the client actually sent — nulls would
				// read as explicit values in the service's param map.
				$ruleParams = [
					'state' => $state,
					'date' => $dateObj->format('Y-m-d'),
					'name' => $name,
					'kind' => $kind,
					'scope' => $scope,
				];
				foreach (['anchor', 'month', 'day', 'easterOffset', 'easter_offset', 'nameMsgid', 'name_msgid', 'startYear', 'start_year'] as $k) {
					if (array_key_exists($k, $params) && $params[$k] !== null && $params[$k] !== '') {
						$ruleParams[$k] = $params[$k];
					}
				}
				try {
					$rule = $this->holidayRuleService()->createRule($ruleParams, $performedBy);
				} catch (\OCA\ArbeitszeitCheck\Exception\BusinessRuleException $e) {
					return $this->holidayRuleErrorResponse($e);
				}

				$ruleValues = $rule->toArray();
				$this->auditLogMapper->logAction(
					$performedBy,
					'holiday_rule_created',
					'holiday_rule',
					$rule->getId(),
					null,
					$ruleValues,
					$performedBy
				);

				return new JSONResponse([
					'success' => true,
					'recurring' => true,
					'rule' => $ruleValues,
				]);
			}

			$holiday = new Holiday();
			$oldValues = null;
			if ($id > 0) {
				$holiday->setId($id);
				// Load existing holiday for audit log (best-effort).
				try {
					$existing = $this->holidayMapper->findById($id);
					$oldValues = $this->holidayToAuditValues($existing);
				} catch (\Throwable) {
					$oldValues = null;
				}
			}
			if ($holiday->getCreatedAt() === null) {
				$holiday->setCreatedAt($this->timeZoneService()->nowInStorage());
			}

			$holiday->setState($state);
			$holiday->setDate($dateObj);
			$holiday->setName($name);
			$holiday->setKind($kind);
			$holiday->setScope($scope);
			$holiday->setSource(Holiday::SOURCE_MANUAL);
			$holiday->setUpdatedAt($this->timeZoneService()->nowInStorage());

			if (!$holiday->isValid()) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Holiday definition is invalid'),
				], Http::STATUS_BAD_REQUEST);
			}

			if ($id > 0) {
				$holiday = $this->holidayMapper->update($holiday);
				$action = 'state_holiday_updated';
			} else {
				$holiday = $this->holidayMapper->insert($holiday);
				$action = 'state_holiday_created';
			}

			if ($scope === Holiday::SCOPE_STATUTORY) {
				$this->holidayAdminService->onStatutoryHolidaySaved($state, $dateObj->format('Y-m-d'));
			}

			// Ensure subsequent reads see the updated set of holidays
			$this->holidayCalendarService->clearCacheForStateYear($state, (int)$dateObj->format('Y'));

			// Audit log
			$newValues = $this->holidayToAuditValues($holiday);
			$performedBy = $this->getPerformedBy();
			$this->auditLogMapper->logAction(
				$performedBy,
				$action,
				'state_holiday',
				$holiday->getId(),
				$oldValues,
				$newValues,
				$performedBy
			);

			// Shadow-check (B-R5): when an active rule already covers this
			// date the persisted row wins silently — surface that so the UI
			// can explain "your entry replaces the rule instance for {year}".
			$coveringRule = null;
			try {
				$rule = $this->holidayRuleService()->ruleCoveringDate($state, $dateObj->format('Y-m-d'));
				if ($rule !== null) {
					$coveringRule = ['rule_id' => $rule->getId(), 'name' => $rule->getName()];
				}
			} catch (\Throwable) {
				$coveringRule = null;
			}

			return new JSONResponse([
				'success' => true,
				'holiday' => [
					'id' => $holiday->getId(),
					'state' => $holiday->getState(),
					'date' => $holiday->getDate() ? $holiday->getDate()->format('Y-m-d') : null,
					'name' => $holiday->getName(),
					'kind' => $holiday->getKind(),
					'scope' => $holiday->getScope(),
					'source' => $holiday->getSource(),
				],
				'covered_by_rule' => $coveringRule,
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::saveStateHoliday failed: ' . $e->getMessage(), ['exception' => $e]);
			if ($this->isUniqueConstraintViolation($e)) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('A holiday with this scope already exists on this date for this region. Edit the existing entry instead.'),
				], Http::STATUS_CONFLICT);
			}
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Delete a state holiday by ID (backed by at_holidays).
	 *
	 * @param int $id
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	public function deleteStateHoliday(int $id): JSONResponse
	{
		try {
			if ($id <= 0) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Invalid holiday ID'),
				], Http::STATUS_BAD_REQUEST);
			}

			$oldValues = null;
			try {
				$existing = $this->holidayMapper->findById($id);
				$oldValues = $this->holidayToAuditValues($existing);
			} catch (DoesNotExistException $e) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Holiday not found'),
				], Http::STATUS_NOT_FOUND);
			}

			$performedBy = $this->getPerformedBy();
			$deleteResult = $this->holidayAdminService->deleteStateHolidayById($id, $performedBy);
			if (($deleteResult['success'] ?? false) !== true) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Holiday could not be removed.'),
				], Http::STATUS_BAD_REQUEST);
			}

			// Audit log: deletion
			$this->auditLogMapper->logAction(
				$performedBy,
				'state_holiday_deleted',
				'state_holiday',
				$id,
				$oldValues,
				null,
				$performedBy
			);

			return new JSONResponse([
				'success' => true,
			]);
		} catch (DoesNotExistException $e) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Holiday not found'),
			], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::deleteStateHoliday failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Convert an existing single-date holiday row into an annual rule
	 * (B-R7 "Repeat every year" action) — rule insert + row delete are
	 * atomic under the named holiday-catalog lock.
	 *
	 * @param int $id
	 */
	#[NoAdminRequired]
	public function convertStateHolidayToRule(int $id): JSONResponse
	{
		try {
			$performedBy = $this->getPerformedBy();
			$deletedRow = null;
			$rule = $this->holidayRuleService()->convertHolidayToRule($id, $performedBy, $deletedRow);

			// The row left at_holidays — log its deletion under the
			// state_holiday entity so the audit trail stays complete.
			if ($deletedRow !== null) {
				$this->auditLogMapper->logAction(
					$performedBy,
					'state_holiday_deleted',
					'state_holiday',
					$id,
					$this->holidayToAuditValues($deletedRow),
					null,
					$performedBy
				);
			}

			$this->auditLogMapper->logAction(
				$performedBy,
				'state_holiday_converted_to_rule',
				'holiday_rule',
				$rule->getId(),
				null,
				$rule->toArray(),
				$performedBy
			);

			return new JSONResponse(['success' => true, 'rule' => $rule->toArray()]);
		} catch (\OCA\ArbeitszeitCheck\Exception\BusinessRuleException $e) {
			return $this->holidayRuleErrorResponse($e);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::convertStateHolidayToRule failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Create an annual holiday rule (B-R6). Params mirror the saveStateHoliday
	 * recurring path: state, name, kind, scope (company|custom), anchor
	 * ('date' + month/day, or 'easter' + easterOffset), startYear, nameMsgid.
	 */
	#[NoAdminRequired]
	public function createHolidayRule(): JSONResponse
	{
		try {
			$params = $this->request->getParams();
			if (!is_array($params)) {
				$params = [];
			}
			$performedBy = $this->getPerformedBy();
			$rule = $this->holidayRuleService()->createRule($params, $performedBy);

			$this->auditLogMapper->logAction(
				$performedBy,
				'holiday_rule_created',
				'holiday_rule',
				$rule->getId(),
				null,
				$rule->toArray(),
				$performedBy
			);

			return new JSONResponse(['success' => true, 'rule' => $rule->toArray()]);
		} catch (\OCA\ArbeitszeitCheck\Exception\BusinessRuleException $e) {
			return $this->holidayRuleErrorResponse($e);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::createHolidayRule failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Edit an annual rule's name/kind/start_year/anchor — applies to every
	 * year the rule produces (B-R6; the UI explains that edits are global).
	 *
	 * @param int $id
	 */
	#[NoAdminRequired]
	public function updateHolidayRule(int $id): JSONResponse
	{
		try {
			$params = $this->request->getParams();
			if (!is_array($params)) {
				$params = [];
			}
			$performedBy = $this->getPerformedBy();
			// Old values are captured inside the service under the named
			// lock — a pre-read here could race another admin writer.
			$oldValues = null;
			$rule = $this->holidayRuleService()->updateRule($id, $params, $performedBy, $oldValues);

			$this->auditLogMapper->logAction(
				$performedBy,
				'holiday_rule_updated',
				'holiday_rule',
				$id,
				$oldValues,
				$rule->toArray(),
				$performedBy
			);

			return new JSONResponse(['success' => true, 'rule' => $rule->toArray()]);
		} catch (\OCA\ArbeitszeitCheck\Exception\BusinessRuleException $e) {
			return $this->holidayRuleErrorResponse($e);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::updateHolidayRule failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Per-year exception on a rule ("skip 2027 only", B-R6).
	 *
	 * @param int $id
	 */
	#[NoAdminRequired]
	public function addHolidayRuleSkip(int $id): JSONResponse
	{
		try {
			$year = (int)$this->request->getParam('year', 0);
			$performedBy = $this->getPerformedBy();
			$this->holidayRuleService()->addSkip($id, $year, $performedBy);

			$this->auditLogMapper->logAction(
				$performedBy,
				'holiday_rule_skip_added',
				'holiday_rule',
				$id,
				null,
				['year' => $year],
				$performedBy
			);

			return new JSONResponse(['success' => true]);
		} catch (\OCA\ArbeitszeitCheck\Exception\BusinessRuleException $e) {
			return $this->holidayRuleErrorResponse($e);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::addHolidayRuleSkip failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Undo a per-year exception — the rule instance reappears for that year.
	 *
	 * @param int $id
	 * @param int $year
	 */
	#[NoAdminRequired]
	public function deleteHolidayRuleSkip(int $id, int $year): JSONResponse
	{
		try {
			$performedBy = $this->getPerformedBy();
			$this->holidayRuleService()->removeSkip($id, $year);

			$this->auditLogMapper->logAction(
				$performedBy,
				'holiday_rule_skip_removed',
				'holiday_rule',
				$id,
				['year' => $year],
				null,
				$performedBy
			);

			return new JSONResponse(['success' => true]);
		} catch (\OCA\ArbeitszeitCheck\Exception\BusinessRuleException $e) {
			return $this->holidayRuleErrorResponse($e);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::deleteHolidayRuleSkip failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Stop/continue an annual rule (reversible, B-R6).
	 *
	 * @param int $id
	 */
	#[NoAdminRequired]
	public function setHolidayRuleActive(int $id): JSONResponse
	{
		try {
			$activeParam = $this->request->getParam('active', null);
			// A missing/unknown value must NOT silently read as "stop the
			// series" — require an explicit boolean-ish payload.
			$truthy = [true, 1, '1', 'true', 'on'];
			$falsy = [false, 0, '0', 'false', 'off'];
			if (in_array($activeParam, $truthy, true)) {
				$active = true;
			} elseif (in_array($activeParam, $falsy, true)) {
				$active = false;
			} else {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('The active flag is required.'),
					'reason' => 'invalid_param',
				], Http::STATUS_BAD_REQUEST);
			}
			$performedBy = $this->getPerformedBy();
			// Old values are captured inside the service under the named
			// lock — a pre-read here could race another admin writer.
			$oldValues = null;
			$rule = $this->holidayRuleService()->setActive($id, $active, $performedBy, $oldValues);

			$this->auditLogMapper->logAction(
				$performedBy,
				$active ? 'holiday_rule_activated' : 'holiday_rule_deactivated',
				'holiday_rule',
				$id,
				$oldValues,
				$rule->toArray(),
				$performedBy
			);

			return new JSONResponse(['success' => true, 'rule' => $rule->toArray()]);
		} catch (\OCA\ArbeitszeitCheck\Exception\BusinessRuleException $e) {
			return $this->holidayRuleErrorResponse($e);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::setHolidayRuleActive failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	private function holidayRuleErrorResponse(\OCA\ArbeitszeitCheck\Exception\BusinessRuleException $e): JSONResponse
	{
		$code = $e->getReasonCode() ?? '';
		$status = match (true) {
			$code === 'holiday_rule_exists' => Http::STATUS_CONFLICT,
			$code === 'holiday_rule_not_found', $code === 'holiday_not_found' => Http::STATUS_NOT_FOUND,
			$code === 'locked' => Http::STATUS_CONFLICT,
			default => Http::STATUS_BAD_REQUEST,
		};
		// Service messages are authored EN literals — localize them here so
		// admin-holidays.js never renders an uncatalogued string verbatim.
		$message = match ($code) {
			'holiday_rule_exists' => $this->l10n->t('An annual holiday for this day already exists in this region.'),
			'holiday_rule_skip_before_start' => $this->l10n->t('The rule does not produce a day before its start year.'),
			'holiday_rule_skip_no_instance' => $this->l10n->t('The rule does not produce a day in this year.'),
			'holiday_not_found' => $this->l10n->t('Holiday not found'),
			'holiday_no_date' => $this->l10n->t('Holiday has no date'),
			'holiday_is_rule_instance' => $this->l10n->t('This entry already belongs to an annual rule'),
			'holiday_rule_statutory_scope' => $this->l10n->t('Statutory holidays cannot become annual rules.'),
			'holiday_rule_invalid' => $this->l10n->t('The holiday rule is invalid.'),
			'invalid_region' => $this->l10n->t('Invalid region code'),
			'invalid_year' => $this->l10n->t('Invalid year'),
			'invalid_id' => $this->l10n->t('Invalid holiday rule ID'),
			'locked' => $this->l10n->t('The holiday catalog is currently locked by another operation. Please try again.'),
			default => $e->getMessage(),
		};
		return new JSONResponse([
			'success' => false,
			'error' => $message,
			'reason' => $code !== '' ? $code : null,
		], $status);
	}

	/**
	 * One-time migration of legacy app config "company_holidays" into at_holidays.
	 * After successful migration a flag "company_holidays_migrated" is set so this
	 * method becomes a cheap no-op.
	 */
	private function migrateLegacyCompanyHolidaysIfNeeded(): void
	{
		try {
			$alreadyMigrated = $this->appConfig->getAppValueString('company_holidays_migrated', '0') === '1';
			if ($alreadyMigrated) {
				return;
			}

			$json = $this->appConfig->getAppValueString('company_holidays', '[]');
			$items = json_decode($json, true);
			if (!is_array($items) || $items === []) {
				$this->appConfig->setAppValueString('company_holidays_migrated', '1');
				return;
			}

			// Legacy company_holidays predate multi-country support and were
			// organisation-wide, i.e. applied to every German Bundesland.
			$states = array_keys(RegionRegistry::regionsForCountry(RegionRegistry::COUNTRY_DE));

			$now = $this->timeZoneService()->nowInStorage();

			foreach ($items as $item) {
				if (!is_array($item)) {
					continue;
				}
				$dateStr = isset($item['date']) ? (string)$item['date'] : '';
				$name = isset($item['name']) ? trim((string)$item['name']) : '';
				if ($dateStr === '' || $name === '') {
					continue;
				}
				$kind = (isset($item['kind']) && (string)$item['kind'] === 'half') ? Holiday::KIND_HALF : Holiday::KIND_FULL;

				try {
					$date = new \DateTime($dateStr);
					$date->setTime(0, 0, 0);
				} catch (\Throwable) {
					continue;
				}

				foreach ($states as $state) {
					$existing = $this->holidayMapper->findByStateAndRange($state, $date, $date);
					$duplicate = false;
					foreach ($existing as $existingHoliday) {
						if ($existingHoliday->getScope() === Holiday::SCOPE_COMPANY
							&& $existingHoliday->getName() === $name) {
							$duplicate = true;
							break;
						}
					}
					if ($duplicate) {
						continue;
					}

					$holiday = new Holiday();
					$holiday->setState($state);
					$holiday->setDate(clone $date);
					$holiday->setName($name);
					$holiday->setKind($kind);
					$holiday->setScope(Holiday::SCOPE_COMPANY);
					$holiday->setSource(Holiday::SOURCE_MANUAL);
					$holiday->setCreatedAt(clone $now);
					$holiday->setUpdatedAt(clone $now);

					if (!$holiday->isValid()) {
						continue;
					}

					try {
						$this->holidayMapper->insert($holiday);
					} catch (\Throwable $e) {
						// non-fatal: skip this row, keep migrating the rest — a
						// dropped insert would otherwise vanish silently once the
						// migrated flag is set below.
						\OCP\Log\logger('arbeitszeitcheck')->warning(
							'Legacy company holiday insert skipped for ' . $name . ' ' . $dateStr . ' in ' . $state . ': ' . $e->getMessage()
						);
					}
				}
			}

			$this->appConfig->setAppValueString('company_holidays_migrated', '1');
		} catch (\Throwable $e) {
			// non-fatal: never break admin UI over a failed migration — it is
			// retried on the next run, and the failure stays observable.
			\OCP\Log\logger('arbeitszeitcheck')->warning(
				'Legacy company holidays migration failed (will retry): ' . $e->getMessage()
			);
		}
	}

	/**
	 * Admin working time models management page (admin-only by default)
	 *
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function workingTimeModels(): TemplateResponse
	{
		$this->registerFrontEndAssets('working-time-models', 'working-time-models', [], ['common/weekday-schedule']);



		$models = $this->workingTimeModelMapper->findAll();
		$modelsData = [];
		foreach ($models as $model) {
			$modelsData[] = [
				'id' => $model->getId(),
				'name' => $model->getName(),
				'description' => $model->getDescription(),
				'type' => $model->getType(),
				'weeklyHours' => $model->getWeeklyHours(),
				'dailyHours' => $model->getDailyHours(),
				'workDaysPerWeek' => $model->getWorkDaysPerWeek(),
				'isDefault' => $model->getIsDefault()
			];
		}

		$response = new TemplateResponse('arbeitszeitcheck', 'working-time-models', array_merge(
			$this->buildAdminShellParams(
				'admin-working-time-models',
				$this->l10n->t('Working time models'),
				$this->l10n->t('Configure working time models'),
			),
			[
				'models' => $modelsData,
				'urlGenerator' => $this->urlGenerator,
				'l' => $this->l10n,
			],
		));
		return $this->configureCSP($response, 'admin');
	}

	/**
	 * Tariff rule sets admin CRUD page.
	 *
	 * Provides an auditable UI for the existing
	 * GET/POST/PUT/DELETE /api/admin/tariff-rule-sets API surface so that
	 * payroll auditors can review and manage tariff rule sets without
	 * resorting to direct API calls or DB edits. Existing assignment
	 * dropdowns (admin-users → vacation policy) are unaffected.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function tariffRuleSets(): TemplateResponse
	{
		$this->registerFrontEndAssets('admin-tariff-rules', 'admin-tariff-rules', [], ['common/datepicker']);

		$response = new TemplateResponse('arbeitszeitcheck', 'admin-tariff-rules', array_merge(
			$this->buildAdminShellParams(
				'admin-tariff-rules',
				$this->l10n->t('Tariff rule sets'),
				$this->l10n->t('Manage tariff rule sets used for vacation entitlement calculations.'),
			),
			[
				'urlGenerator' => $this->urlGenerator,
				'l' => $this->l10n,
			],
		));
		return $this->configureCSP($response, 'admin');
	}

	/**
	 * Admin audit log viewer page (admin-only by default)
	 *
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function auditLog(): TemplateResponse
	{
		$this->registerFrontEndAssets('audit-log-viewer', 'audit-log', [], ['common/datepicker', 'common/admin-user-picker']);

		$endDate = $this->timeZoneService()->nowInStorage();
		$endDate->setTime(23, 59, 59);
		$startDate = clone $endDate;
		$startDate->modify('-30 days');
		$startDate->setTime(0, 0, 0);

		$searchFilters = [];
		$total = $this->auditLogMapper->countByDateRange($startDate, $endDate, $searchFilters);
		$logs = $this->auditLogMapper->searchByDateRange($startDate, $endDate, array_merge($searchFilters, [
			'limit' => self::AUDIT_LOG_PAGE_SIZE,
			'offset' => 0,
		]));

		$logsData = array_map(fn (AuditLog $log): array => $this->formatAuditLogEntry($log), $logs);

		$response = new TemplateResponse('arbeitszeitcheck', 'audit-log', array_merge(
			$this->buildAdminShellParams(
				'admin-audit-log',
				$this->l10n->t('Audit log'),
				$this->l10n->t('Search, filter, and export administrative actions for compliance and accountability.'),
			),
			[
				'logs' => $logsData,
				'total' => $total,
				'limit' => self::AUDIT_LOG_PAGE_SIZE,
				'offset' => 0,
				'startDate' => $startDate->format('d.m.Y'),
				'endDate' => $endDate->format('d.m.Y'),
				'actionCategoryOptions' => $this->auditLogPresenter->getActionCategoryFilterOptions(),
				'entityTypeOptions' => $this->auditLogPresenter->getEntityTypeFilterOptions(),
				'maxDateRangeDays' => Constants::MAX_EXPORT_DATE_RANGE_DAYS,
				'urlGenerator' => $this->urlGenerator,
				'l' => $this->l10n,
			],
		));
		return $this->configureCSP($response, 'admin');
	}

	/**
	 * @return array<string, mixed>|JSONResponse
	 */
	private function parseAuditLogDateFilters(array $params): array|JSONResponse
	{
		$startDate = null;
		$endDate = null;
		if (isset($params['start_date']) && $params['start_date']) {
			try {
				$startDate = new \DateTime((string)$params['start_date']);
				$startDate->setTime(0, 0, 0);
			} catch (\Throwable) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Invalid start date'),
				], Http::STATUS_BAD_REQUEST);
			}
		}
		if (isset($params['end_date']) && $params['end_date']) {
			try {
				$endDate = new \DateTime((string)$params['end_date']);
				$endDate->setTime(23, 59, 59);
			} catch (\Throwable) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Invalid end date'),
				], Http::STATUS_BAD_REQUEST);
			}
		}

		if ($startDate === null && $endDate === null) {
			$endDate = $this->timeZoneService()->nowInStorage();
			$endDate->setTime(23, 59, 59);
			$startDate = clone $endDate;
			$startDate->modify('-30 days');
			$startDate->setTime(0, 0, 0);
		} elseif ($startDate === null || $endDate === null) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Please provide both a start date and an end date.'),
			], Http::STATUS_BAD_REQUEST);
		}

		if ($startDate > $endDate) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Start date must be before or equal to end date'),
			], Http::STATUS_BAD_REQUEST);
		}

		$diff = $startDate->diff($endDate);
		$days = (int)$diff->format('%a');
		if ($days > Constants::MAX_EXPORT_DATE_RANGE_DAYS) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Date range must not exceed %d days. Please narrow the range.', [Constants::MAX_EXPORT_DATE_RANGE_DAYS]),
			], Http::STATUS_BAD_REQUEST);
		}

		return [
			'startDate' => $startDate,
			'endDate' => $endDate,
		];
	}

	/**
	 * @return array<string, mixed>|JSONResponse
	 */
	private function buildAuditLogSearchFilters(array $params): array|JSONResponse
	{
		$filters = [];

		$userQuery = isset($params['user_id']) ? trim((string)$params['user_id']) : '';
		if ($userQuery !== '') {
			if (strlen($userQuery) > 200) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('User filter is too long.'),
				], Http::STATUS_BAD_REQUEST);
			}
			$filters['user_id_like'] = $userQuery;
		}

		$exactAction = isset($params['action']) ? trim((string)$params['action']) : '';
		if ($exactAction !== '') {
			$filters['action'] = $exactAction;
		} else {
			$actionCategory = isset($params['action_category']) ? trim((string)$params['action_category']) : '';
			if ($actionCategory === '' && isset($params['action_type'])) {
				$actionCategory = trim((string)$params['action_type']);
			}
			if ($actionCategory !== '') {
				if (!$this->auditLogPresenter->isValidActionCategory($actionCategory)) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('Unknown action category.'),
					], Http::STATUS_BAD_REQUEST);
				}
				$categoryActions = $this->auditLogPresenter->resolveCategoryActions($actionCategory);
				if ($categoryActions === []) {
					$filters['actions_in'] = ['__no_matching_actions__'];
				} elseif ($categoryActions !== null) {
					$filters['actions_in'] = $categoryActions;
				}
			}
		}

		$entityType = isset($params['entity_type']) ? trim((string)$params['entity_type']) : '';
		if ($entityType !== '') {
			$filters['entity_type'] = $entityType;
		}

		$offlineSyncRaw = $params['offlineSync'] ?? $params['offline_sync'] ?? $params['captureSource'] ?? $params['capture_source'] ?? null;
		if ($offlineSyncRaw !== null && $offlineSyncRaw !== '') {
			$offlineFlag = is_bool($offlineSyncRaw)
				? $offlineSyncRaw
				: in_array(strtolower(trim((string)$offlineSyncRaw)), ['1', 'true', 'yes', 'offline_sync'], true);
			if ($offlineFlag || strtolower(trim((string)$offlineSyncRaw)) === 'offline_sync') {
				$filters['offline_sync'] = true;
			}
		}

		return $filters;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function formatAuditLogEntry(AuditLog $log): array
	{
		$user = $this->userManager->get($log->getUserId());
		$performedByUser = $log->getPerformedBy() ? $this->userManager->get($log->getPerformedBy()) : null;
		$offlineMeta = $this->resolveOfflineSyncAuditMeta($log);

		return [
			'id' => $log->getId(),
			'userId' => $log->getUserId(),
			'userDisplayName' => $this->auditLogPresenter->formatActor($log->getUserId(), $user ?: null),
			'action' => $this->auditLogPresenter->formatAction($log->getAction(), $log->getNewValues()),
			'actionKey' => $log->getAction(),
			'entityType' => $this->auditLogPresenter->formatEntityType($log->getEntityType()),
			'entityTypeKey' => $log->getEntityType(),
			'entityId' => $log->getEntityId(),
			'performedBy' => $log->getPerformedBy(),
			'performedByDisplayName' => $this->auditLogPresenter->formatActor($log->getPerformedBy() ?? $log->getUserId(), $performedByUser ?: null),
			'createdAt' => $this->auditLogPresenter->formatCreatedAt($log->getCreatedAt()),
			'createdAtIso' => ($createdAt = $log->getCreatedAt()) ? $createdAt->format('c') : null,
			'captureSource' => $offlineMeta['captureSource'],
			'clientOccurredAtIso' => $offlineMeta['clientOccurredAtIso'],
			'isOfflineSync' => $offlineMeta['isOfflineSync'],
		];
	}

	/**
	 * Prefer indexed capture_source column; fall back to newValues JSON for display of client_occurred_at.
	 *
	 * @return array{captureSource: ?string, clientOccurredAtIso: ?string, isOfflineSync: bool}
	 */
	private function resolveOfflineSyncAuditMeta(AuditLog $log): array
	{
		$fromJson = $this->parseOfflineSyncAuditMeta($log->getNewValues());
		$col = $log->getCaptureSource();
		if (is_string($col) && trim($col) === Constants::AUDIT_CAPTURE_SOURCE_OFFLINE_SYNC) {
			return [
				'captureSource' => Constants::AUDIT_CAPTURE_SOURCE_OFFLINE_SYNC,
				'clientOccurredAtIso' => $fromJson['clientOccurredAtIso'],
				'isOfflineSync' => true,
			];
		}
		if (is_string($col) && \in_array(trim($col), Constants::AUDIT_CAPTURE_SOURCES, true)) {
			return [
				'captureSource' => trim($col),
				'clientOccurredAtIso' => null,
				'isOfflineSync' => false,
			];
		}

		return $fromJson;
	}

	/**
	 * Present existing offline_sync meta from audit newValues — do not invent action keys.
	 *
	 * @return array{captureSource: ?string, clientOccurredAtIso: ?string, isOfflineSync: bool}
	 */
	private function parseOfflineSyncAuditMeta(?string $newValuesJson): array
	{
		$empty = [
			'captureSource' => null,
			'clientOccurredAtIso' => null,
			'isOfflineSync' => false,
		];
		if ($newValuesJson === null || $newValuesJson === '') {
			return $empty;
		}
		$decoded = json_decode($newValuesJson, true);
		if (!is_array($decoded)) {
			return $empty;
		}
		$source = isset($decoded['capture_source']) ? trim((string)$decoded['capture_source']) : '';
		if (!\in_array($source, Constants::AUDIT_CAPTURE_SOURCES, true)) {
			return $empty;
		}
		if ($source !== Constants::AUDIT_CAPTURE_SOURCE_OFFLINE_SYNC) {
			return [
				'captureSource' => $source,
				'clientOccurredAtIso' => null,
				'isOfflineSync' => false,
			];
		}
		$occurred = isset($decoded['client_occurred_at']) ? trim((string)$decoded['client_occurred_at']) : '';
		return [
			'captureSource' => Constants::AUDIT_CAPTURE_SOURCE_OFFLINE_SYNC,
			'clientOccurredAtIso' => $occurred !== '' ? $occurred : null,
			'isOfflineSync' => true,
		];
	}

	/**
	 * Get admin settings (admin-only by default)
	 *
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getAdminSettings(): JSONResponse
	{
		try {
			$requireSubstituteJson = $this->appConfig->getAppValueString('require_substitute_types', '[]');
			$requireSubstituteTypes = json_decode($requireSubstituteJson, true);
			if (!is_array($requireSubstituteTypes)) {
				$requireSubstituteTypes = [];
			}
			$settings = $this->halfDaySettingsPayload() + [
				'autoComplianceCheck' => $this->appConfig->getAppValueString('auto_compliance_check', '1') === '1',
				'enableViolationNotifications' => $this->appConfig->getAppValueString('enable_violation_notifications', '1') === '1',
				'breakAutoFallbackEnabled' => $this->appConfig->getAppValueString('break_auto_fallback_enabled', '1') === '1',
				'breakAutoFallbackMinutes' => max(15, min(720, (int)$this->appConfig->getAppValueString('break_auto_fallback_minutes', '180'))),
				'breakAutoFallbackFlexWindowStart' => max(0, min(23, (int)$this->appConfig->getAppValueString('break_auto_fallback_flex_window_start', '11'))),
				'breakAutoFallbackFlexWindowEnd' => max(1, min(24, (int)$this->appConfig->getAppValueString('break_auto_fallback_flex_window_end', '16'))),
				'missingClockInRemindersEnabled' => $this->appConfig->getAppValueString('missing_clock_in_reminders_enabled', '1') === '1',
				'exportMidnightSplitEnabled' => $this->appConfig->getAppValueString('export_midnight_split_enabled', '1') === '1',
				'datevBeraternummer' => $this->appConfig->getAppValueString(Constants::CONFIG_DATEV_BERATERNUMMER, ''),
				'datevMandantennummer' => $this->appConfig->getAppValueString(Constants::CONFIG_DATEV_MANDANTENNUMMER, ''),
				'datevLohnartNormal' => $this->appConfig->getAppValueString(Constants::CONFIG_DATEV_LOHNART_NORMAL, '1000'),
				'datevLohnartUeberstunden' => $this->appConfig->getAppValueString(Constants::CONFIG_DATEV_LOHNART_UEBERSTUNDEN, '2000'),
				'monthClosureEnabled' => $this->appConfig->getAppValueString(Constants::CONFIG_MONTH_CLOSURE_ENABLED, '0') === '1',
				'monthClosureGraceDaysAfterEom' => max(0, min(90, (int)$this->appConfig->getAppValueString(Constants::CONFIG_MONTH_CLOSURE_GRACE_DAYS_AFTER_EOM, '0'))),
				'requireSubstituteTypes' => $requireSubstituteTypes,
				'sendIcalApprovedAbsences' => $this->appConfig->getAppValueString('send_ical_approved_absences', '1') === '1',
				'sendIcalToSubstitute' => $this->appConfig->getAppValueString('send_ical_to_substitute', '0') === '1',
				'sendIcalToManagers' => $this->appConfig->getAppValueString('send_ical_to_managers', '0') === '1',
				'sendEmailSubstitutionRequest' => $this->appConfig->getAppValueString('send_email_substitution_request', '1') === '1',
				'sendEmailSubstituteApprovedToEmployee' => $this->appConfig->getAppValueString('send_email_substitute_approved_to_employee', '1') === '1',
				'sendEmailSubstituteApprovedToManager' => $this->appConfig->getAppValueString('send_email_substitute_approved_to_manager', '1') === '1',
				'managerPendingEmailAbsences' => $this->appConfig->getAppValueString(Constants::CONFIG_MANAGER_PENDING_EMAIL_ABSENCES, '1') === '1',
				'managerPendingEmailManualEntries' => $this->appConfig->getAppValueString(Constants::CONFIG_MANAGER_PENDING_EMAIL_MANUAL_ENTRIES, '1') === '1',
				'managerPendingEmailCorrections' => $this->appConfig->getAppValueString(Constants::CONFIG_MANAGER_PENDING_EMAIL_CORRECTIONS, '1') === '1',
				'managerPendingEmailMode' => $this->appConfig->getAppValueString(Constants::CONFIG_MANAGER_PENDING_EMAIL_MODE, Constants::MANAGER_PENDING_EMAIL_MODE_IMMEDIATE) === Constants::MANAGER_PENDING_EMAIL_MODE_DIGEST
					? Constants::MANAGER_PENDING_EMAIL_MODE_DIGEST
					: Constants::MANAGER_PENDING_EMAIL_MODE_IMMEDIATE,
				'maxDailyHours' => (float)$this->appConfig->getAppValueString('max_daily_hours', $this->getProfileMaxDailyHoursDefault()),
				'minRestPeriod' => (float)$this->appConfig->getAppValueString('min_rest_period', $this->getProfileMinRestHoursDefault()),
				'timePickerMinuteStep' => \OCA\ArbeitszeitCheck\Support\TimePickerMinuteStep::normalize(
					(int)$this->appConfig->getAppValueString(
						Constants::CONFIG_TIME_PICKER_MINUTE_STEP,
						(string)\OCA\ArbeitszeitCheck\Constants::TIME_PICKER_MINUTE_STEP
					)
				),
				'country' => $this->getConfiguredCountry(),
				'germanState' => $this->getConfiguredDefaultRegion(),
				'weeklyAbsoluteMaxHours' => $this->getConfiguredSwissWeeklyAbsoluteMax(),
				'vacationDaysSuggestion' => LaborLawProfileFactory::profileForCountry($this->getConfiguredCountry())->vacationDaysSuggestion,
				'statutoryAutoReseed' => $this->appConfig->getAppValueString('statutory_auto_reseed', '1') === '1',
				'retentionPeriod' => (int)$this->appConfig->getAppValueString('retention_period', '2'),
				'absenceRequestSupplements' => \OCA\ArbeitszeitCheck\Support\AbsenceSupplementPolicy::map($this->appConfig),
				'absenceRequestCostCurrency' => \OCA\ArbeitszeitCheck\Support\AbsenceSupplementPolicy::costCurrency($this->appConfig),
				'teamAbsencePlanningEnabled' => $this->appConfig->getAppValueString(Constants::CONFIG_TEAM_ABSENCE_PLANNING_ENABLED, '0') === '1',
				'teamAbsencePeerVisibility' => in_array(
					$pv = $this->appConfig->getAppValueString(Constants::CONFIG_TEAM_ABSENCE_PEER_VISIBILITY, 'off'),
					['off', 'busy', 'typed'], true) ? $pv : 'off',
				'teamAbsencePeerGroups' => json_decode($this->appConfig->getAppValueString(Constants::CONFIG_TEAM_ABSENCE_PEER_GROUPS, '[]'), true) ?: [],
				'plannedAbsencesEnabled' => $this->appConfig->getAppValueString(Constants::CONFIG_PLANNED_ABSENCES_ENABLED, '0') === '1',
				'openPlannedWishes' => $this->openPlannedWishCount(),
				'absenceSupplementRows' => \OCA\ArbeitszeitCheck\Support\AbsenceSupplementPolicy::adminRows($this->appConfig, $this->l10n),
				'defaultWorkingHours' => (float)$this->appConfig->getAppValueString('default_working_hours', '8'),
				'vacationCarryoverExpiryMonth' => max(1, min(12, (int)$this->appConfig->getAppValueString(Constants::CONFIG_VACATION_CARRYOVER_EXPIRY_MONTH, '3'))),
				'vacationCarryoverExpiryDay' => max(1, min(31, (int)$this->appConfig->getAppValueString(Constants::CONFIG_VACATION_CARRYOVER_EXPIRY_DAY, '31'))),
				'vacationCarryoverMaxDays' => $this->appConfig->getAppValueString(Constants::CONFIG_VACATION_CARRYOVER_MAX_DAYS, ''),
				'vacationRolloverEnabled' => $this->appConfig->getAppValueString(Constants::CONFIG_VACATION_ROLLOVER_ENABLED, '1') === '1',
				'vacationRolloverIncludeUnusedAnnual' => $this->appConfig->getAppValueString(Constants::CONFIG_VACATION_ROLLOVER_INCLUDE_UNUSED_ANNUAL, '0') === '1',
				'timeEntryChangesRequireApproval' => $this->appConfig->getAppValueString(Constants::CONFIG_TIME_ENTRY_CHANGES_REQUIRE_APPROVAL, '0') === '1',
				'manualTimeEntriesRequireApproval' => $this->appConfig->getAppValueString(Constants::CONFIG_MANUAL_TIME_ENTRIES_REQUIRE_APPROVAL, '0') === '1',
				'clockStampingEnabled' => $this->timeCaptureMethodService->isOrganizationClockStampingEnabled(),
				'manualTimeEntryEnabled' => $this->timeCaptureMethodService->isOrganizationManualTimeEntryEnabled(),
				'offlineStampMaxPastHours' => \OCA\ArbeitszeitCheck\Support\OfflineStampSkewPolicy::fromAppConfigString(
					$this->appConfig->getAppValueString(
						Constants::CONFIG_OFFLINE_STAMP_MAX_PAST_HOURS,
						(string)\OCA\ArbeitszeitCheck\Support\OfflineStampSkewPolicy::DEFAULT_PAST_HOURS
					)
				),
				'autoClockOutEnabled' => $this->appConfig->getAppValueString(Constants::CONFIG_AUTO_CLOCK_OUT_ENABLED, '0') === '1',
				'autoClockOutHour' => $this->autoClockOutHourFromConfig(),
				'autoClockOutScope' => $this->autoClockOutScopeFromConfig(),
				'autoClockOutLastRun' => $this->autoClockOutLastRunFromConfig(),
				'accessRestrictionEnabled' => $this->isAccessRestrictionEnabledFromConfig(),
				'accessAllowedGroups' => $this->getAllowedAccessGroupsFromConfig(),
				'accessAllowedUserIds' => $this->getConfiguredAccessAllowedUserIds(),
				'appAdminUserIds' => $this->getConfiguredAppAdminUserIds(),
				// Same shape the compliance page render embeds — the API must
				// not be a write-only surface for the org break policy.
				'breakPolicy' => $this->breakPolicyPayloadForSettings(),
				// Spec §418: gap policy is an org flag clients must read (not
				// write-only) — same contract as the admin-settings page.
				'assignmentsGapPolicy' => $this->assignmentsGapPolicy(),
				// Optional-workforce policy + revision (CAS token for saves)
				// — §9.1 GET parity for web and companion clients.
				'workforcePolicy' => $this->workforcePolicyPayload(),
				// Same parity for the flat-settings CAS token echoed back
				// as `adminSettingsRevision` on writes.
				'adminSettingsRevision' => $this->adminSettingsRevision(),
			];

			return new JSONResponse([
				'success' => true,
				'settings' => $settings,
				'availableGroups' => $this->getAvailableGroupsForAccessControl(),
				'availableAppAdmins' => $this->getAvailableAppAdminsForAccessControl(),
				'availableAccessUsers' => $this->getAvailableAccessUsersForAccessControl(),
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::getAdminSettings failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getNotificationSettings(): JSONResponse
	{
		try {
			return new JSONResponse([
				'success' => true,
				'settings' => $this->buildNotificationSettingsPayload(),
				'absenceTypes' => $this->getNotificationAbsenceTypes(),
				'eventTypes' => $this->getNotificationEventTypes(),
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::getNotificationSettings failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Update admin settings (admin-only by default)
	 *
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	public function updateAdminSettings(): JSONResponse
	{
		$locking = null;
		$adminSettingsLock = \OCA\ArbeitszeitCheck\Service\DbLockKeys::adminSettings();
		$notificationLock = \OCA\ArbeitszeitCheck\Service\DbLockKeys::notificationSettings();
		$heldAdminSettingsExclusive = false;
		$heldNotificationExclusive = false;
		$migrationIdleSharedHeld = false;
		$migration = null;
		try {
			$locking = $this->lockingProvider ?? \OCP\Server::get(\OCP\Lock\ILockingProvider::class);

			// One authoritative serialization boundary for the whole composite
			// compare+commit transaction. adminSettings is outermost; the nested
			// notificationSettings lock is required because the two settings
			// endpoints overlap on vacation/workforce/gap keys; the migration
			// idle shared boundary then prevents a days↔hours migration from
			// rescaling hash-covered carryover config mid-write. Lock order:
			// adminSettings → notificationSettings → vacationUnitMigration(shared)
			// (see DbLockKeys::adminSettings()). Contention is retryable busy,
			// never a silent success and never the same contract as a stale CAS token.
			try {
				DbLockGuard::acquire($locking, $adminSettingsLock, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE, 'Admin settings save');
				$heldAdminSettingsExclusive = true;
				DbLockGuard::acquire($locking, $notificationLock, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE, 'Admin settings save');
				$heldNotificationExclusive = true;
			} catch (\OCP\Lock\LockedException) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Please wait until the current save finishes.'),
					'code' => 'ADMIN_SETTINGS_BUSY',
				], Http::STATUS_CONFLICT);
			}

			$migration = $this->vacationUnitMigrationService
				?? \OCP\Server::get(\OCA\ArbeitszeitCheck\Service\VacationUnitMigrationService::class);
			try {
				$migration->acquireIdleShared('Admin settings write boundary');
				$migrationIdleSharedHeld = true;
			} catch (\RuntimeException $e) {
				if ($e->getMessage() === Constants::VAC_UNIT_MIGRATE_IN_PROGRESS) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('Vacation unit migration is in progress. Please try again in a moment.'),
						'code' => Constants::VAC_UNIT_MIGRATE_IN_PROGRESS,
					], Http::STATUS_CONFLICT);
				}
				throw $e;
			}

			// HTTP workers can populate the shared AppConfig cache before this
			// endpoint wins the lock. Without an explicit post-lock reload, a
			// request that waited just past the winner could still compare the
			// stale pre-lock snapshot and overwrite the winner. Clear the cache
			// only inside the exclusive boundary so every revision input below
			// is re-read after serialization actually begins.
			$this->clearAdminSettingsAppConfigCache();

			$params = $this->request->getParams();
			$catalog = new \OCA\ArbeitszeitCheck\Service\AdminSettingsSectionCatalog();
			$scopeRaw = (string)($params['settings_section'] ?? $params['settingsSection'] ?? '');
			$scope = $scopeRaw === ''
				? \OCA\ArbeitszeitCheck\Service\AdminSettingsSectionCatalog::SECTION_ALL
				: $scopeRaw;
			if (!$catalog->isWritableScope($scope)) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Invalid settings section.'),
				], Http::STATUS_BAD_REQUEST);
			}
			$allowedForScope = $catalog->allowedParamKeys($scope);
			$paramAllowed = static function (string $key) use ($allowedForScope): bool {
				return $allowedForScope === null || in_array($key, $allowedForScope, true);
			};
			$accessScopeOk = $scope === \OCA\ArbeitszeitCheck\Service\AdminSettingsSectionCatalog::SECTION_ALL
				|| $scope === \OCA\ArbeitszeitCheck\Service\AdminSettingsSectionCatalog::SECTION_ACCESS;
			$timeCaptureScopeOk = $scope === \OCA\ArbeitszeitCheck\Service\AdminSettingsSectionCatalog::SECTION_ALL
				|| $scope === \OCA\ArbeitszeitCheck\Service\AdminSettingsSectionCatalog::SECTION_TIME_RECORDING;
			$complianceScopeOk = $scope === \OCA\ArbeitszeitCheck\Service\AdminSettingsSectionCatalog::SECTION_ALL
				|| $scope === \OCA\ArbeitszeitCheck\Service\AdminSettingsSectionCatalog::SECTION_COMPLIANCE;

			// Workforce revision CAS must compare BEFORE any write: a stale
			// token aborts the whole save here instead of half-committing
			// earlier sections and then failing inside the service.
			$workforceKeys = [
				'pastCorrectionEnabled', 'employeeCorrectionRequestsEnabled',
				'scopedManagerCorrectionApprovalEnabled', 'hourlyAbsenceTypes',
				'hourlyUnpaidLeaveEnabled', 'hourlyOvertimeCompEnabled',
				'yearEndManualEnabled', 'yearEndAnnualEnabled',
				'yearEndResetPositive', 'yearEndWaiveNegative',
				'yearEndTargetGroupIds', 'workforcePolicyRevision',
			];
			$hasWorkforceWrite = false;
			foreach ($workforceKeys as $wk) {
				if ($paramAllowed($wk) && array_key_exists($wk, $params)) {
					$hasWorkforceWrite = true;
					break;
				}
			}
			if ($hasWorkforceWrite) {
				// Fail-closed CAS: compare the client's revision token against
				// the stored revision here, before any sibling write — a
				// missing/stale token aborts the whole save with 409 instead
				// of half-committing earlier sections. save() re-checks.
				$revisionToken = $params['workforcePolicyRevision'] ?? null;
				if ($revisionToken === null
					|| !is_numeric($revisionToken)
					|| (int)$revisionToken !== $this->workforcePolicyService()->revision()) {
					throw new AdminUserProfileUpdateException(
						$this->l10n->t('The company policy changed. Review the action again.'),
						409,
						['workforcePolicyRevision' => $this->l10n->t('Reload the settings before saving.')],
						\OCA\ArbeitszeitCheck\Service\WorkforcePolicyService::ERROR_REVISION_CONFLICT,
					);
				}
				// Semantic validation belongs to the validation phase too:
				// composite settings writes must not persist sibling sections
				// and only then discover a workforce field error. save()
				// re-validates at commit time.
				$this->workforcePolicyService()->validateSave($params);
			}

			// Supplements matrix (Slice A): the admin UI posts two parallel
			// arrays (supplementTransport[type]=0|1, supplementCost[type]=0|1);
			// API clients may post absenceRequestSupplements as a JSON object.
			// Both shapes collapse into one canonical sparse JSON param BEFORE
			// the revision/CAS checks below so the write lands in the normal
			// scalar path. Unknown type keys fail the whole request with
			// 400 unknown_absence_type — atomic, nothing else persisted.
			if ($paramAllowed('absenceRequestSupplements')) {
				$submittedMatrix = null;
				if (array_key_exists('absenceRequestSupplements', $params)) {
					$rawJson = is_string($params['absenceRequestSupplements']) ? $params['absenceRequestSupplements'] : '';
					$submittedMatrix = json_decode($rawJson, true);
					if (!is_array($submittedMatrix)) {
						return new JSONResponse([
							'success' => false,
							'error' => $this->l10n->t('The supplement settings are malformed.'),
							'code' => 'invalid_supplements',
							'field' => 'absenceRequestSupplements',
						], Http::STATUS_BAD_REQUEST);
					}
				} elseif (isset($params['supplementTransport']) || isset($params['supplementCost'])) {
					$submittedMatrix = [];
					foreach ([
						'supplementTransport' => 'transport',
						'supplementCost' => 'estimated_cost',
					] as $paramName => $flagName) {
						$arr = $params[$paramName] ?? [];
						if (!is_array($arr)) {
							continue;
						}
						foreach ($arr as $typeCode => $flagVal) {
							$typeCode = (string)$typeCode;
							$submittedMatrix[$typeCode][$flagName] = ($flagVal === '1' || $flagVal === 1 || $flagVal === true || $flagVal === 'true');
						}
					}
				}
				if ($submittedMatrix !== null) {
					try {
						$params['absenceRequestSupplements'] = \OCA\ArbeitszeitCheck\Support\AbsenceSupplementPolicy::normalizeForSave(
							$submittedMatrix,
							\OCA\ArbeitszeitCheck\Support\AbsenceSupplementPolicy::map($this->appConfig)
						);
					} catch (\InvalidArgumentException $e) {
						return new JSONResponse([
							'success' => false,
							'error' => $this->l10n->t('The supplements contain an absence type that does not exist.'),
							'code' => $e->getMessage() === 'unknown_absence_type' ? 'unknown_absence_type' : 'invalid_supplements',
							'field' => 'absenceRequestSupplements',
						], Http::STATUS_BAD_REQUEST);
					}
				}
			}

			// The flat settings form posts a full snapshot of every scalar key
			// below, so a stale tab would silently revert all of them — same
			// defect class the notification CAS covers. One shared
			// `adminSettingsRevision` guards the whole writable family
			// (DATEV credentials and the assignments gap policy included).
			// The rendered token is mandatory: omitting it is a malformed or
			// non-rendered client and must fail closed before any mutation.
			$allowedKeys = $this->adminSettingsWritableKeyMap();
			$hasScopedWrite = false;
			foreach (array_keys($allowedKeys) as $pk) {
				if ($paramAllowed($pk) && array_key_exists($pk, $params)) {
					$hasScopedWrite = true;
					break;
				}
			}
			if (!$hasScopedWrite && $paramAllowed('datevBeraternummer')) {
				foreach (['datevBeraternummer', 'datevMandantennummer',
					'datevLohnartNormal', 'datevLohnartUeberstunden'] as $pk) {
					if (array_key_exists($pk, $params)) {
						$hasScopedWrite = true;
						break;
					}
				}
			}
			if (!$hasScopedWrite && $accessScopeOk) {
				foreach (['accessRestrictionEnabled', 'accessAllowedGroups',
					'accessAllowedUserIds', 'appAdminUserIds'] as $pk) {
					if (array_key_exists($pk, $params)) {
						$hasScopedWrite = true;
						break;
					}
				}
			}
			if (!$hasScopedWrite && $timeCaptureScopeOk) {
				foreach (['clockStampingEnabled', 'manualTimeEntryEnabled'] as $pk) {
					if (array_key_exists($pk, $params)) {
						$hasScopedWrite = true;
						break;
					}
				}
			}
			// Fail-fast validation for the auto clock-out settings: reject the
			// whole request before any key is written, so a bad hour or scope
			// can never leave a half-saved configuration behind.
			if ($paramAllowed('autoClockOutHour') && isset($params['autoClockOutHour'])) {
				$rawHour = $params['autoClockOutHour'];
				$hourValue = filter_var($rawHour, FILTER_VALIDATE_INT);
				if ($hourValue === false || $hourValue < 0 || $hourValue > 23) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('Automatic clock-out hour must be a whole number between 0 and 23'),
						'code' => 'invalid_auto_clock_out_hour',
						'field' => 'autoClockOutHour',
					], Http::STATUS_BAD_REQUEST);
				}
			}
			if ($paramAllowed('autoClockOutScope') && isset($params['autoClockOutScope'])) {
				$rawScope = (string)$params['autoClockOutScope'];
				if (!in_array($rawScope, [Constants::AUTO_CLOCK_OUT_SCOPE_TODAY, Constants::AUTO_CLOCK_OUT_SCOPE_ALL_OPEN], true)) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('Automatic clock-out scope must be "%1$s" or "%2$s"', [
							$this->l10n->t('Only sessions started today'),
							$this->l10n->t('All open sessions, including older days'),
						]),
						'code' => 'invalid_auto_clock_out_scope',
						'field' => 'autoClockOutScope',
					], Http::STATUS_BAD_REQUEST);
				}
			}

			$requestedAssignmentsGapPolicy = null;
			$datevWritePlan = null;
			if ($paramAllowed('assignmentsGapPolicy') && array_key_exists('assignmentsGapPolicy', $params)) {
				$requestedAssignmentsGapPolicy = is_string($params['assignmentsGapPolicy'])
					? trim($params['assignmentsGapPolicy'])
					: '';
				if (!in_array($requestedAssignmentsGapPolicy, Constants::ASSIGNMENTS_GAP_POLICIES, true)) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('Invalid gap policy. Allowed: %s', [implode(', ', Constants::ASSIGNMENTS_GAP_POLICIES)]),
						'errors' => ['assignmentsGapPolicy' => $this->l10n->t('Must be one of: %s', [implode(', ', Constants::ASSIGNMENTS_GAP_POLICIES)])],
						'code' => 'ASSIGNMENTS_GAP_POLICY_INVALID',
					], Http::STATUS_BAD_REQUEST);
				}
			}

			$updatedSettings = [];
			$scalarWritePlan = [];
			$accessDoorWritePlan = null;
			$appAdminUserIdsWritePlan = null;
			$timeCaptureWritePlan = null;

			// Validate and normalize each scalar setting before the commit phase.
			// No appConfig write may happen in this loop: a later invalid key must
			// leave every earlier sibling unchanged.
			foreach ($allowedKeys as $paramKey => $configKey) {
				if (!$paramAllowed($paramKey)) {
					continue;
				}
				if (isset($params[$paramKey])) {
					$value = $params[$paramKey];

					// Validate and convert value based on type
					if (in_array($paramKey, [
						'autoComplianceCheck', 'realtimeComplianceCheck', 'complianceStrictMode', 'enableViolationNotifications',
						'breakAutoFallbackEnabled',
						'missingClockInRemindersEnabled',
						'exportMidnightSplitEnabled', 'monthClosureEnabled',
						'sendIcalApprovedAbsences', 'sendIcalToSubstitute', 'sendIcalToManagers',
						'sendEmailSubstitutionRequest', 'sendEmailSubstituteApprovedToEmployee', 'sendEmailSubstituteApprovedToManager',
						'managerPendingEmailAbsences', 'managerPendingEmailManualEntries', 'managerPendingEmailCorrections',
						'statutoryAutoReseed',
						'vacationRolloverEnabled', 'vacationRolloverIncludeUnusedAnnual',
						'timeEntryChangesRequireApproval', 'manualTimeEntriesRequireApproval',
						'projectCheckIntegrationEnabled', 'autoClockOutEnabled',
						'teamAbsencePlanningEnabled', 'plannedAbsencesEnabled',
					], true)) {
						$value = ($value === true || $value === 'true' || $value === '1') ? '1' : '0';
						if ($paramKey === 'projectCheckIntegrationEnabled' && $value === '1' && !$this->isProjectCheckInstalledOnInstance()) {
							return new JSONResponse([
								'success' => false,
								'error' => $this->l10n->t('Enable the ProjectCheck app before turning on this connection.'),
							], Http::STATUS_BAD_REQUEST);
						}
					} elseif ($paramKey === 'managerPendingEmailMode') {
						$value = ((string)$value === Constants::MANAGER_PENDING_EMAIL_MODE_DIGEST)
							? Constants::MANAGER_PENDING_EMAIL_MODE_DIGEST
							: Constants::MANAGER_PENDING_EMAIL_MODE_IMMEDIATE;
					} elseif ($paramKey === 'absenceRequestCostCurrency') {
						$value = strtoupper(trim((string)$value));
						if (!\OCA\ArbeitszeitCheck\Support\AbsenceSupplementPolicy::isValidCurrency($value)) {
							return new JSONResponse([
								'success' => false,
								'error' => $this->l10n->t('Currency must be a three-letter ISO code (e.g. EUR).'),
								'code' => 'invalid_cost_currency',
								'field' => 'absenceRequestCostCurrency',
							], Http::STATUS_BAD_REQUEST);
						}
					} elseif ($paramKey === 'teamAbsencePeerVisibility') {
						$value = (string)$value;
						if (!in_array($value, ['off', 'busy', 'typed'], true)) {
							return new JSONResponse([
								'success' => false,
								'error' => $this->l10n->t('Invalid peer visibility setting.'),
								'code' => 'invalid_peer_visibility',
								'field' => 'teamAbsencePeerVisibility',
							], Http::STATUS_BAD_REQUEST);
						}
					} elseif ($paramKey === 'teamAbsencePeerGroups') {
						// gid-typed list: only real NC groups persist (existence
						// check per api-security-patterns); unknown ids dropped.
						$gids = is_array($value) ? $value : [$value];
						$valid = [];
						foreach ($gids as $gid) {
							$gid = trim((string)$gid);
							if ($gid !== '' && $this->groupManager->groupExists($gid)) {
								$valid[] = $gid;
							}
						}
						$value = json_encode(array_values(array_unique($valid))) ?: '[]';
					} elseif ($paramKey === 'absenceRequestSupplements') {
						// Already normalized+validated above; keep JSON verbatim.
						$value = (string)$value;
					} elseif ($paramKey === 'maxDailyHours' || $paramKey === 'minRestPeriod' || $paramKey === 'defaultWorkingHours') {
						$value = (string)max(0, (float)$value);
						// Validate ranges
						if ($paramKey === 'maxDailyHours' && ((float)$value < 1 || (float)$value > 24)) {
							return new JSONResponse([
								'success' => false,
								'error' => $this->l10n->t('Maximum daily hours must be between 1 and 24')
							], Http::STATUS_BAD_REQUEST);
						}
						if ($paramKey === 'minRestPeriod' && ((float)$value < 1 || (float)$value > 24)) {
							return new JSONResponse([
								'success' => false,
								'error' => $this->l10n->t('Minimum rest period must be between 1 and 24 hours')
							], Http::STATUS_BAD_REQUEST);
						}
					} elseif ($paramKey === 'retentionPeriod') {
						$value = (string)max(1, min(10, (int)$value));
					} elseif ($paramKey === 'country') {
						$value = strtoupper(trim((string)$value));
						if (!RegionRegistry::isSupportedCountry($value)) {
							return new JSONResponse([
								'success' => false,
								'error' => $this->l10n->t('Invalid country code')
							], Http::STATUS_BAD_REQUEST);
						}
					} elseif ($paramKey === 'weeklyAbsoluteMaxHours') {
						$value = ((int)$value === 50) ? '50' : '45';
					} elseif ($paramKey === 'germanState') {
						$value = strtoupper(trim((string)$value));
						if (!RegionRegistry::isValidRegion($value)) {
							return new JSONResponse([
								'success' => false,
								'error' => $this->l10n->t('Invalid region code')
							], Http::STATUS_BAD_REQUEST);
						}
						// Re-read country at write time (not only from request params) so a
						// concurrent country-change cannot validate NW against stale DE.
						$targetCountry = isset($params['country'])
							? strtoupper(trim((string)$params['country']))
							: $this->getConfiguredCountry();
						if (!RegionRegistry::isSupportedCountry($targetCountry)) {
							$targetCountry = $this->getConfiguredCountry();
						}
						if (RegionRegistry::countryOf($value) !== $targetCountry) {
							return new JSONResponse([
								'success' => false,
								'error' => $this->l10n->t('The selected region does not belong to the selected country')
							], Http::STATUS_BAD_REQUEST);
						}
					} elseif ($paramKey === 'vacationCarryoverExpiryMonth') {
						$m = max(1, min(12, (int)$value));
						$value = (string)$m;
					} elseif ($paramKey === 'vacationCarryoverExpiryDay') {
						$d = max(1, min(31, (int)$value));
						$value = (string)$d;
					} elseif ($paramKey === 'vacationCarryoverMaxDays') {
						$s = trim((string)$value);
						if ($s === '') {
							$value = '';
						} else {
							$max = (float)str_replace(',', '.', $s);
							$hoursMode = (new \OCA\ArbeitszeitCheck\Service\VacationUnitService($this->config))->peekUnit()
								=== Constants::VACATION_UNIT_HOURS;
							$ceiling = $hoursMode ? 4000.0 : 366.0;
							if (!is_finite($max) || $max < 0 || $max > $ceiling) {
								return new JSONResponse([
									'success' => false,
									'error' => $hoursMode
										? $this->l10n->t('Maximum carryover hours must be empty (unlimited) or between 0 and 4000')
										: $this->l10n->t('Maximum carryover days must be empty (unlimited) or between 0 and 366')
								], Http::STATUS_BAD_REQUEST);
							}
							$value = (string)$max;
						}
					} elseif ($paramKey === 'monthClosureGraceDaysAfterEom') {
						$g = max(0, min(90, (int)$value));
						$value = (string)$g;
					} elseif ($paramKey === 'breakAutoFallbackMinutes') {
						$m = max(15, min(720, (int)$value));
						$value = (string)$m;
					} elseif ($paramKey === 'offlineStampMaxPastHours') {
						$hours = (int)$value;
						if (!\OCA\ArbeitszeitCheck\Support\OfflineStampSkewPolicy::isAllowedPastHours($hours)) {
							return new JSONResponse([
								'success' => false,
								'error' => $this->l10n->t('Offline stamp retention must be between 24 and 72 hours'),
							], Http::STATUS_BAD_REQUEST);
						}
						$value = (string)\OCA\ArbeitszeitCheck\Support\OfflineStampSkewPolicy::normalizePastHours($hours);
					} elseif ($paramKey === 'autoClockOutHour') {
						// Pre-validated above — here only the storage form.
						$value = (string)(int)$value;
					} elseif ($paramKey === 'autoClockOutScope') {
						// Pre-validated above — allowlist already enforced.
						$value = (string)$value;
					} elseif ($paramKey === 'timePickerMinuteStep') {
						$value = (string)\OCA\ArbeitszeitCheck\Support\TimePickerMinuteStep::normalize((int)$value);
					} elseif ($paramKey === 'breakAutoFallbackFlexWindowStart') {
						$value = (string)max(0, min(23, (int)$value));
					} elseif ($paramKey === 'breakAutoFallbackFlexWindowEnd') {
						$value = (string)max(1, min(24, (int)$value));
					} elseif ($paramKey === 'requireSubstituteTypes') {
						$validTypes = AbsenceTypeCatalog::all();
						$arr = is_array($value) ? $value : (is_string($value) ? json_decode($value, true) : []);
						if (!is_array($arr)) {
							$arr = [];
						}
						$arr = array_values(array_unique(array_filter($arr, function ($t) use ($validTypes) {
							return in_array((string)$t, $validTypes, true);
						})));
						$value = json_encode($arr);
					} elseif ($paramKey === 'halfDayEnabledTypes') {
						// Regex-validated ids; unknown/deactivated ids are kept
						// (reactivation must not lose the flag) — the eligible
						// gate is applied at read time, not on save.
						$value = \OCA\ArbeitszeitCheck\Support\HalfDayTypePolicy::normalizeSaveValue($value);
					} elseif ($paramKey === 'assignmentsGapPolicy') {
						// Already enum-validated before the loop; keep the
						// normalized value in the scalar write plan so this key
						// shares the same CAS hash/write coverage as every
						// other scalar admin setting.
						$value = $requestedAssignmentsGapPolicy ?? trim((string)$value);
					} else {
						$value = (string)$value;
					}

					$scalarWritePlan[$paramKey] = [$configKey, $value];
					$updatedSettings[$paramKey] = $value;
				}
			}

			if ($paramAllowed('datevBeraternummer') && (
				array_key_exists('datevBeraternummer', $params)
				|| array_key_exists('datevMandantennummer', $params)
				|| array_key_exists('datevLohnartNormal', $params)
				|| array_key_exists('datevLohnartUeberstunden', $params)
			)) {
				$berater = array_key_exists('datevBeraternummer', $params)
					? \OCA\ArbeitszeitCheck\Support\DatevOrgCredentials::normalizeDigits($params['datevBeraternummer'])
					: $this->appConfig->getAppValueString(Constants::CONFIG_DATEV_BERATERNUMMER, '');
				$mandant = array_key_exists('datevMandantennummer', $params)
					? \OCA\ArbeitszeitCheck\Support\DatevOrgCredentials::normalizeDigits($params['datevMandantennummer'])
					: $this->appConfig->getAppValueString(Constants::CONFIG_DATEV_MANDANTENNUMMER, '');
				$pairErrors = \OCA\ArbeitszeitCheck\Support\DatevOrgCredentials::validatePair($berater, $mandant);
				if ($pairErrors !== []) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('Validation failed'),
						'code' => $pairErrors[0],
						'codes' => $pairErrors,
					], Http::STATUS_BAD_REQUEST);
				}
				$lohnNormal = array_key_exists('datevLohnartNormal', $params)
					? \OCA\ArbeitszeitCheck\Support\DatevOrgCredentials::normalizeDigits($params['datevLohnartNormal'])
					: $this->appConfig->getAppValueString(Constants::CONFIG_DATEV_LOHNART_NORMAL, '1000');
				if ($lohnNormal === '') {
					$lohnNormal = '1000';
				}
				$lohnOt = array_key_exists('datevLohnartUeberstunden', $params)
					? \OCA\ArbeitszeitCheck\Support\DatevOrgCredentials::normalizeDigits($params['datevLohnartUeberstunden'])
					: $this->appConfig->getAppValueString(Constants::CONFIG_DATEV_LOHNART_UEBERSTUNDEN, '2000');
				if ($lohnOt === '') {
					$lohnOt = '2000';
				}
				$lohnErrors = array_merge(
					\OCA\ArbeitszeitCheck\Support\DatevOrgCredentials::validateLohnart($lohnNormal, false),
					\OCA\ArbeitszeitCheck\Support\DatevOrgCredentials::validateLohnart($lohnOt, false)
				);
				if ($lohnErrors !== []) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('Validation failed'),
						'code' => $lohnErrors[0],
						'codes' => $lohnErrors,
					], Http::STATUS_BAD_REQUEST);
				}
				$datevWritePlan = [
					Constants::CONFIG_DATEV_BERATERNUMMER => $berater,
					Constants::CONFIG_DATEV_MANDANTENNUMMER => $mandant,
					Constants::CONFIG_DATEV_LOHNART_NORMAL => $lohnNormal,
					Constants::CONFIG_DATEV_LOHNART_UEBERSTUNDEN => $lohnOt,
				];
				$updatedSettings['datevBeraternummer'] = $berater;
				$updatedSettings['datevMandantennummer'] = $mandant;
				$updatedSettings['datevLohnartNormal'] = $lohnNormal;
				$updatedSettings['datevLohnartUeberstunden'] = $lohnOt;
			}

			// Consistency: default region must always belong to the configured
			// country. Runs after a non-empty settings write (not on no-op POSTs)
			// so interleaved region-only + country POSTs cannot leave orphan pairs
			// like country=AT + german_state=NW. Prefer values written in this
			// request — AppConfig mocks (and same-request readers) may not see
			// a just-set key via getAppValueString yet.
			if (!empty($updatedSettings)) {
				$effectiveCountry = isset($updatedSettings['country'])
					? (string)$updatedSettings['country']
					: $this->getConfiguredCountry();
				$currentRegion = isset($updatedSettings['germanState'])
					? strtoupper((string)$updatedSettings['germanState'])
					: strtoupper($this->appConfig->getAppValueString('german_state', ''));
				$resolvedRegion = RegionRegistry::resolveDefaultRegionForCountry($effectiveCountry, $currentRegion);
				if ($resolvedRegion !== $currentRegion) {
					$scalarWritePlan['germanState'] = ['german_state', $resolvedRegion];
					$updatedSettings['germanState'] = $resolvedRegion;
				}
			}
			if (isset($updatedSettings['country']) || isset($updatedSettings['weeklyAbsoluteMaxHours']) || isset($updatedSettings['germanState'])) {
				// Drop request-cached labour-law profile so same-request readers
				// (compliance, capabilities) see the new country / weekly cap immediately.
				$this->clearLaborLawProfileCache();
			}

			if ($accessScopeOk && (
				array_key_exists('accessRestrictionEnabled', $params)
				|| array_key_exists('accessAllowedGroups', $params)
				|| array_key_exists('accessAllowedUserIds', $params)
			)) {
				$restrictionEnabled = array_key_exists('accessRestrictionEnabled', $params)
					? $this->toBool($params['accessRestrictionEnabled'])
					: $this->isAccessRestrictionEnabledFromConfig();

				$groups = $this->getAllowedAccessGroupsFromConfig();
				if (array_key_exists('accessAllowedGroups', $params)) {
					$groupsRaw = $params['accessAllowedGroups'];
					$groupsList = is_array($groupsRaw) ? $groupsRaw : (is_string($groupsRaw) ? json_decode($groupsRaw, true) : []);
					if (!is_array($groupsList)) {
						$groupsList = [];
					}
					$groups = $this->normalizeExistingGroupIds($groupsList);
				}

				$users = $this->getConfiguredAccessAllowedUserIds();
				if (array_key_exists('accessAllowedUserIds', $params)) {
					$userIdsRaw = $params['accessAllowedUserIds'];
					$userIds = is_array($userIdsRaw) ? $userIdsRaw : (is_string($userIdsRaw) ? json_decode($userIdsRaw, true) : []);
					if (!is_array($userIds)) {
						$userIds = [];
					}
					$users = $this->normalizeAppAdminUserIds($userIds);
				}

				// Normalize/validate the door policy here; the central permission
				// writer runs only in the commit phase (NN-02 / azc #46).
				$accessDoorWritePlan = [
					'restrictionEnabled' => $restrictionEnabled,
					'allowedUserIds' => $users,
					'allowedGroupIds' => $groups,
				];

				$updatedSettings['accessRestrictionEnabled'] = $restrictionEnabled;
				$updatedSettings['accessAllowedGroups'] = $groups;
				$updatedSettings['accessAllowedUserIds'] = $users;
			}

			if ($accessScopeOk && array_key_exists('appAdminUserIds', $params)) {
				$userIdsRaw = $params['appAdminUserIds'];
				$userIds = is_array($userIdsRaw) ? $userIdsRaw : (is_string($userIdsRaw) ? json_decode($userIdsRaw, true) : []);
				if (!is_array($userIds)) {
					$userIds = [];
				}
				$normalizedAdminUserIds = $this->normalizeAppAdminUserIds($userIds);
				$actor = $this->userSession->getUser();
				$actorId = $actor !== null ? $actor->getUID() : '';
				// Delegated app admins must not wipe the last seat (incl. themselves)
				// without leaving another delegated admin — Nextcloud system admins
				// always retain break-glass access and may clear the list.
				if (
					$actorId !== ''
					&& !$this->groupManager->isAdmin($actorId)
					&& $this->permissionService->isAdmin($actorId)
				) {
					$removingSelf = !in_array($actorId, $normalizedAdminUserIds, true);
					if ($removingSelf && $normalizedAdminUserIds === []) {
						return new JSONResponse([
							'success' => false,
							'error' => $this->l10n->t('You cannot remove your own app administrator access without assigning another administrator first.'),
						], Http::STATUS_BAD_REQUEST);
					}
				}
				$appAdminUserIdsWritePlan = $normalizedAdminUserIds;
				$updatedSettings['appAdminUserIds'] = $normalizedAdminUserIds;
			}

			if ($timeCaptureScopeOk && (array_key_exists('clockStampingEnabled', $params) || array_key_exists('manualTimeEntryEnabled', $params))) {
				try {
					$timeCaptureWritePlan = $this->timeCaptureMethodService->validateOrganizationDefaults([
						'clockStampingEnabled' => array_key_exists('clockStampingEnabled', $params)
							? filter_var($params['clockStampingEnabled'], FILTER_VALIDATE_BOOLEAN)
							: $this->timeCaptureMethodService->isOrganizationClockStampingEnabled(),
						'manualTimeEntryEnabled' => array_key_exists('manualTimeEntryEnabled', $params)
							? filter_var($params['manualTimeEntryEnabled'], FILTER_VALIDATE_BOOLEAN)
							: $this->timeCaptureMethodService->isOrganizationManualTimeEntryEnabled(),
					]);
					$updatedSettings['clockStampingEnabled'] = $timeCaptureWritePlan['clockStampingEnabled'];
					$updatedSettings['manualTimeEntryEnabled'] = $timeCaptureWritePlan['manualTimeEntryEnabled'];
				} catch (BusinessRuleException $e) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t($e->getMessage()),
					], Http::STATUS_BAD_REQUEST);
				}
			}

			$breakPolicySubmitted = false;
			if ($complianceScopeOk && $this->hasBreakPolicyWriteParams($params)) {
				// Deterministic merge+validate with no persistence. The locked
				// write in the commit phase re-validates against the row-locked
				// merge base.
				$breakPreflight = $this->preflightBreakPolicyParams($params);
				if ($breakPreflight instanceof JSONResponse) {
					return $breakPreflight;
				}
				$breakPolicySubmitted = $breakPreflight !== null;
				if ($breakPolicySubmitted) {
					// Break-policy CAS belongs to the validation phase too. The
					// locked write re-checks the same token inside its row
					// transaction, but checking only there would let scalar/access
					// sibling writes commit before a stale break token was seen.
					$breakRevision = $params['breakPolicyRevision'] ?? null;
					$currentBreakRevision = (int)$this->appConfig->getAppValueString(Constants::CONFIG_BREAK_POLICY_VERSION, '0');
					if (!$this->isValidIntegerRevisionToken($breakRevision) || (int)$breakRevision !== $currentBreakRevision) {
						return $this->breakPolicyConflictResponse();
					}
				}
			}

			$previousAssignmentsGapPolicy = null;
			if ($requestedAssignmentsGapPolicy !== null) {
				$previousAssignmentsGapPolicy = $this->assignmentsGapPolicy();
				$updatedSettings['assignmentsGapPolicy'] = $requestedAssignmentsGapPolicy;
			}

			// CAS compare after all deterministic validation but before the first
			// mutation: invalid input keeps its field-level 400, while a valid
			// write with a missing/malformed/stale token still cannot mutate.
			if ($hasScopedWrite) {
				$baseRevision = $params['adminSettingsRevision'] ?? null;
				$baseRevisionString = (is_string($baseRevision) || is_int($baseRevision))
					? (string)$baseRevision
					: '';
				if (preg_match('/^[0-9a-f]{16}$/', $baseRevisionString) !== 1
					|| $baseRevisionString !== $this->adminSettingsRevision()) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('The settings were changed in the meantime. Reload the page and save again.'),
						'code' => 'ADMIN_SETTINGS_CONFLICT',
					], Http::STATUS_CONFLICT);
				}
			}

			// ── Commit phase ─────────────────────────────────────────────
			// Every deterministic validator above has passed. Only now may any
			// persistence happen — a validation failure in ANY section must
			// leave every sibling section byte-identical (azc-r90-mf-02).
			foreach ($scalarWritePlan as $paramKey => [$configKey, $value]) {
				$this->appConfig->setAppValueString($configKey, $value);
			}
			if ($datevWritePlan !== null) {
				foreach ($datevWritePlan as $configKey => $value) {
					$this->appConfig->setAppValueString($configKey, $value);
				}
			}
			if ($accessDoorWritePlan !== null) {
				// One atomic door-policy write through the central permission
				// writer (NN-02 / azc #46): appconfig keys + NC platform
				// app-restriction mirror move together — never raw setAppValue.
				$this->permissionService->saveAccessDoorPolicy($accessDoorWritePlan);
			}
			if ($appAdminUserIdsWritePlan !== null) {
				$this->permissionService->saveAccessDoorPolicy([
					'appAdminUserIds' => $appAdminUserIdsWritePlan,
				]);
			}
			if ($timeCaptureWritePlan !== null) {
				try {
					$this->timeCaptureMethodService->setOrganizationDefaults(
						$timeCaptureWritePlan,
						$this->getPerformedBy()
					);
				} catch (BusinessRuleException $e) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t($e->getMessage()),
					], Http::STATUS_BAD_REQUEST);
				}
			}
			if ($breakPolicySubmitted) {
				$policyResult = $this->persistBreakPolicyFromParams($params);
				if ($policyResult instanceof JSONResponse) {
					return $policyResult;
				}
				if ($policyResult !== null) {
					$updatedSettings['breakPolicy'] = $policyResult;
				}
			}
			if ($requestedAssignmentsGapPolicy !== null
				&& $previousAssignmentsGapPolicy !== null
				&& $requestedAssignmentsGapPolicy !== $previousAssignmentsGapPolicy) {
				// The scalar write plan already persisted the key above. Keep
				// the privileged audit transition here without a second write.
				$this->auditLogMapper->logAction(
					$this->getPerformedBy(),
					'assignments_gap_policy_changed',
					'app_config',
					null,
					['value' => $previousAssignmentsGapPolicy],
					['value' => $requestedAssignmentsGapPolicy],
					$this->getPerformedBy()
				);
			}

			if ($hasWorkforceWrite) {
				$workforceSave = $this->workforcePolicyService()->save($params, $this->getPerformedBy());
				$updatedSettings['workforcePolicy'] = $workforceSave['policy'] + [
					'revision' => $workforceSave['revision'],
				];
			}

			if (empty($updatedSettings)) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('No valid settings provided')
				], Http::STATUS_BAD_REQUEST);
			}

			// Fresh CAS tokens so a second save from the same page does not
			// self-conflict on the revision it just advanced. AppConfig writes do
			// not necessarily invalidate values already cached by this request,
			// so reload once inside the still-held boundary before deriving the
			// token returned to the client.
			$this->clearAdminSettingsAppConfigCache();
			$updatedSettings['adminSettingsRevision'] = $this->adminSettingsRevision();
			$updatedSettings['workforcePolicy'] = $this->workforcePolicyPayload();

			return new JSONResponse([
				'success' => true,
				'message' => $this->l10n->t('Settings updated successfully'),
				'settings' => $updatedSettings
			]);
		} catch (AdminUserProfileUpdateException $e) {
			return $this->profileUpdateExceptionResponse($e);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::updateAdminSettings failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		} finally {
			// Release in reverse acquisition order. The migration shared hold is
			// innermost; notification/admin settings are sibling settings
			// boundaries nested only in this fixed direction.
			if ($migrationIdleSharedHeld && $migration !== null) {
				$migration->releaseIdleShared();
			}
			if ($heldNotificationExclusive && $locking !== null) {
				try {
					$locking->releaseLock($notificationLock, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE);
				} catch (\Throwable) {
					// best-effort; the provider's request-end releaseAll is the backstop
				}
			}
			if ($heldAdminSettingsExclusive && $locking !== null) {
				try {
					$locking->releaseLock($adminSettingsLock, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE);
				} catch (\Throwable) {
					// best-effort; the provider's request-end releaseAll is the backstop
				}
			}
		}
	}

	/**
	 * param-key => appConfig-key map for every scalar key
	 * {@see updateAdminSettings()} may persist. Single source for the write
	 * loop and the {@see adminSettingsRevision()} CAS hash so a newly added
	 * key can never drift out of the guarded family.
	 *
	 * @return array<string,string>
	 */
	private function adminSettingsWritableKeyMap(): array
	{
		return [

			'autoComplianceCheck' => 'auto_compliance_check',
			'realtimeComplianceCheck' => 'realtime_compliance_check',
			'complianceStrictMode' => 'compliance_strict_mode',
			'enableViolationNotifications' => 'enable_violation_notifications',
			'breakAutoFallbackEnabled' => 'break_auto_fallback_enabled',
			'breakAutoFallbackMinutes' => 'break_auto_fallback_minutes',
			'breakAutoFallbackFlexWindowStart' => 'break_auto_fallback_flex_window_start',
			'breakAutoFallbackFlexWindowEnd' => 'break_auto_fallback_flex_window_end',
			'missingClockInRemindersEnabled' => 'missing_clock_in_reminders_enabled',
			'exportMidnightSplitEnabled' => 'export_midnight_split_enabled',
			'monthClosureEnabled' => Constants::CONFIG_MONTH_CLOSURE_ENABLED,
			'monthClosureGraceDaysAfterEom' => Constants::CONFIG_MONTH_CLOSURE_GRACE_DAYS_AFTER_EOM,
			'requireSubstituteTypes' => 'require_substitute_types',
			'halfDayEnabledTypes' => Constants::CONFIG_HALF_DAY_ENABLED_TYPES,
			'sendIcalApprovedAbsences' => 'send_ical_approved_absences',
			'sendIcalToSubstitute' => 'send_ical_to_substitute',
			'sendIcalToManagers' => 'send_ical_to_managers',
			'sendEmailSubstitutionRequest' => 'send_email_substitution_request',
			'sendEmailSubstituteApprovedToEmployee' => 'send_email_substitute_approved_to_employee',
			'sendEmailSubstituteApprovedToManager' => 'send_email_substitute_approved_to_manager',
			'managerPendingEmailAbsences' => Constants::CONFIG_MANAGER_PENDING_EMAIL_ABSENCES,
			'managerPendingEmailManualEntries' => Constants::CONFIG_MANAGER_PENDING_EMAIL_MANUAL_ENTRIES,
			'managerPendingEmailCorrections' => Constants::CONFIG_MANAGER_PENDING_EMAIL_CORRECTIONS,
			'managerPendingEmailMode' => Constants::CONFIG_MANAGER_PENDING_EMAIL_MODE,
			'maxDailyHours' => 'max_daily_hours',
			'minRestPeriod' => 'min_rest_period',
			'timePickerMinuteStep' => Constants::CONFIG_TIME_PICKER_MINUTE_STEP,
			// 'country' must precede 'germanState' so a combined save
			// validates the region against the country from this request.
			'country' => 'country',
			'germanState' => 'german_state',
			'weeklyAbsoluteMaxHours' => 'weekly_absolute_max_hours',
			'statutoryAutoReseed' => 'statutory_auto_reseed',
			'retentionPeriod' => 'retention_period',
			'defaultWorkingHours' => 'default_working_hours',
			'vacationCarryoverExpiryMonth' => Constants::CONFIG_VACATION_CARRYOVER_EXPIRY_MONTH,
			'vacationCarryoverExpiryDay' => Constants::CONFIG_VACATION_CARRYOVER_EXPIRY_DAY,
			'vacationCarryoverMaxDays' => Constants::CONFIG_VACATION_CARRYOVER_MAX_DAYS,
			'vacationRolloverEnabled' => Constants::CONFIG_VACATION_ROLLOVER_ENABLED,
			'vacationRolloverIncludeUnusedAnnual' => Constants::CONFIG_VACATION_ROLLOVER_INCLUDE_UNUSED_ANNUAL,
			'timeEntryChangesRequireApproval' => Constants::CONFIG_TIME_ENTRY_CHANGES_REQUIRE_APPROVAL,
			'manualTimeEntriesRequireApproval' => Constants::CONFIG_MANUAL_TIME_ENTRIES_REQUIRE_APPROVAL,
			'projectCheckIntegrationEnabled' => Constants::CONFIG_PROJECTCHECK_INTEGRATION_ENABLED,
			'offlineStampMaxPastHours' => Constants::CONFIG_OFFLINE_STAMP_MAX_PAST_HOURS,
			'autoClockOutEnabled' => Constants::CONFIG_AUTO_CLOCK_OUT_ENABLED,
			'autoClockOutHour' => Constants::CONFIG_AUTO_CLOCK_OUT_HOUR,
			'autoClockOutScope' => Constants::CONFIG_AUTO_CLOCK_OUT_SCOPE,
			'assignmentsGapPolicy' => Constants::CONFIG_ASSIGNMENTS_GAP_POLICY,
			// Absence Planning Pack (Slice A supplements + Slice B/C toggles)
			'absenceRequestSupplements' => Constants::CONFIG_ABSENCE_REQUEST_SUPPLEMENTS_V1,
			'absenceRequestCostCurrency' => Constants::CONFIG_ABSENCE_REQUEST_COST_CURRENCY,
			'teamAbsencePlanningEnabled' => Constants::CONFIG_TEAM_ABSENCE_PLANNING_ENABLED,
			'teamAbsencePeerVisibility' => Constants::CONFIG_TEAM_ABSENCE_PEER_VISIBILITY,
			'teamAbsencePeerGroups' => Constants::CONFIG_TEAM_ABSENCE_PEER_GROUPS,
			'plannedAbsencesEnabled' => Constants::CONFIG_PLANNED_ABSENCES_ENABLED,
		];
	}

	/**
	 * Reload the process-local app-config cache while the settings boundary is
	 * held. The public AppFramework service wrapper deliberately does not expose
	 * cache control; CAS correctness needs the core config object here.
	 */
	private function clearAdminSettingsAppConfigCache(): void
	{
		$this->coreAppConfig?->clearCache();
	}

	/**
	 * Optimistic-lock revision over every appConfig key
	 * {@see updateAdminSettings()} can persist (the writable-key map plus
	 * the four DATEV credential keys), hashed over the RAW stored
	 * `key=value` pairs — plus the access-door snapshot, folded in via the
	 * same render-side accessors the page displays (written back through
	 * PermissionService::saveAccessDoorPolicy, so hashing raw config keys
	 * there would hit a different storage path). Excluded on purpose:
	 * workforce policy (service revision CAS) and the org break policy
	 * (breakPolicyRevision CAS).
	 */
	private function adminSettingsRevision(): string
	{
		$keys = array_values($this->adminSettingsWritableKeyMap());
		$keys[] = Constants::CONFIG_DATEV_BERATERNUMMER;
		$keys[] = Constants::CONFIG_DATEV_MANDANTENNUMMER;
		$keys[] = Constants::CONFIG_DATEV_LOHNART_NORMAL;
		$keys[] = Constants::CONFIG_DATEV_LOHNART_UEBERSTUNDEN;
		$keys = array_values(array_unique($keys));
		sort($keys);
		$doc = '';
		foreach ($keys as $k) {
			$doc .= $k . '=' . $this->appConfig->getAppValueString($k, '') . "\x00";
		}
		$doc .= 'access=' . json_encode([
			$this->isAccessRestrictionEnabledFromConfig(),
			$this->getAllowedAccessGroupsFromConfig(),
			$this->getConfiguredAccessAllowedUserIds(),
			$this->getConfiguredAppAdminUserIds(),
		]);
		// Org time-capture flags are persisted through the service's own
		// IConfig write (persistOrganizationBoolean), not the writable map —
		// hashed via the same render-side accessors the page displays.
		$doc .= 'capture=' . json_encode([
			$this->timeCaptureMethodService->isOrganizationClockStampingEnabled(),
			$this->timeCaptureMethodService->isOrganizationManualTimeEntryEnabled(),
		]);
		return substr(hash('sha256', $doc), 0, 16);
	}

	/**
	 * FM-05 diagnostics: send one employee-data-free test email to the first
	 * configured HR recipient or an explicitly supplied valid recipient.
	 * The browser only learns success/failure — SMTP internals stay in logs.
	 * Audited with recipient hash + count, never raw addresses.
	 */
	#[NoAdminRequired]
	public function sendHrTestEmail(): JSONResponse
	{
		try {
			$actorUserId = (string)($this->userSession->getUser()?->getUID() ?? '');
			if (!$this->permissionService->isAdmin($actorUserId)) {
				return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Not found')], Http::STATUS_NOT_FOUND);
			}
			$recipient = strtolower(trim((string)($this->request->getParam('recipient') ?? '')));
			if ($recipient === '') {
				$configured = $this->normalizeNotificationRecipients(
					$this->appConfig->getAppValueString(Constants::CONFIG_HR_NOTIFICATION_RECIPIENTS, '')
				);
				$recipient = $configured[0] ?? '';
			}
			if ($recipient === '' || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Please enter a valid recipient email address.'),
					'fields' => ['recipient' => $this->l10n->t('Please enter a valid recipient email address.')],
				], Http::STATUS_BAD_REQUEST);
			}

			$service = $this->absenceNotificationMailService ?? \OCP\Server::get(\OCA\ArbeitszeitCheck\Service\AbsenceNotificationMailService::class);
			$ok = $service->sendHrTestEmail($recipient, $actorUserId);

			try {
				$this->auditLogMapper->logAction(
					$actorUserId,
					'hr_test_email_sent',
					'admin_settings',
					null,
					null,
					[
						'recipientHash' => hash('sha256', $recipient),
						'recipientCount' => 1,
						'outcome' => $ok ? 'sent' : 'failed',
					],
					$actorUserId,
				);
			} catch (\Throwable $auditError) {
				// Audit failure must never block diagnostics.
			}

			if (!$ok) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Test email could not be sent. Please check the mail server configuration.'),
				], Http::STATUS_SERVICE_UNAVAILABLE);
			}
			return new JSONResponse(['success' => true]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::sendHrTestEmail failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Test email could not be sent. Please check the mail server configuration.'),
			], Http::STATUS_SERVICE_UNAVAILABLE);
		}
	}

	#[NoAdminRequired]
	public function updateNotificationSettings(): JSONResponse
	{
		$locking = null;
		$notificationLock = \OCA\ArbeitszeitCheck\Service\DbLockKeys::notificationSettings();
		$heldNotificationExclusive = false;
		$migrationIdleSharedHeld = false;
		$migration = null;
		try {
			$params = $this->request->getParams();
			$locking = $this->lockingProvider ?? \OCP\Server::get(\OCP\Lock\ILockingProvider::class);

			// One authoritative serialization boundary for the three revision
			// families below. Validation reads, every CAS compare, and the commit
			// phase all run inside this exclusive lock so two same-base admins
			// cannot both pass the compare and overwrite each other. Lock order:
			// notificationSettings → vacationUnitMigration(shared) → premiumPolicy →
			// vacationYearMode; specialized paths never nest in the
			// reverse direction (see DbLockKeys::notificationSettings()).
			try {
				DbLockGuard::acquire($locking, $notificationLock, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE, 'Notification settings save');
				$heldNotificationExclusive = true;
			} catch (\OCP\Lock\LockedException) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Please wait until the current save finishes.'),
					'code' => 'NOTIFICATION_SETTINGS_BUSY',
				], Http::STATUS_CONFLICT);
			}

			// A pending days↔hours migration rescales the CAS-hashed carryover
			// cap. Do not heal it from this write endpoint: hold the read-only
			// migration idle shared lock for the whole compare+commit boundary and
			// fail closed with the established retryable migration conflict while
			// the crash window exists. This also blocks a new migration from
			// starting until the notification write has finished.
			$migration = $this->vacationUnitMigrationService
				?? \OCP\Server::get(\OCA\ArbeitszeitCheck\Service\VacationUnitMigrationService::class);
			try {
				$migration->acquireIdleShared('Notification settings write boundary');
				$migrationIdleSharedHeld = true;
			} catch (\RuntimeException $e) {
				if ($e->getMessage() === Constants::VAC_UNIT_MIGRATE_IN_PROGRESS) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('Vacation unit migration is in progress. Please try again in a moment.'),
						'code' => Constants::VAC_UNIT_MIGRATE_IN_PROGRESS,
					], Http::STATUS_CONFLICT);
				}
				throw $e;
			}

			// Validation must be genuinely read-only before CAS. peekUnit() is
			// the config-only no-heal read; getUnit()/isHoursMode() may complete
			// a pending migration and are therefore forbidden in this endpoint.
			$vacationUnitIsHours = (new \OCA\ArbeitszeitCheck\Service\VacationUnitService($this->config))->peekUnit()
				=== Constants::VACATION_UNIT_HOURS;

			// Never gate HR on bare `enabled` alone — query/body pollution could wipe HR.
			$hasHrSection = array_key_exists('hrNotificationsEnabled', $params)
				|| array_key_exists('recipients', $params)
				|| array_key_exists('matrix', $params);
			$hasTrafficSection = array_key_exists('overtimeTrafficLightEnabled', $params);
			$hasBankSection = array_key_exists('overtimeBankEnabled', $params);

			// ── Validate all section payloads before any IConfig writes (atomic UX) ──
			$hrWrite = null;
			if ($hasHrSection) {
				$writeHrEnabled = array_key_exists('hrNotificationsEnabled', $params)
					|| array_key_exists('enabled', $params);
				$writeHrRecipients = array_key_exists('recipients', $params);
				$writeHrMatrix = array_key_exists('matrix', $params);
				$enabled = $writeHrEnabled
					? $this->toBool($params['hrNotificationsEnabled'] ?? $params['enabled'] ?? false)
					: null;

				$recipients = [];
				$matrix = [];
				if ($writeHrRecipients) {
					$rawRecipients = $params['recipients'] ?? '';
					$rawRecipientsString = is_array($rawRecipients)
						? implode(',', array_map(static fn (mixed $v): string => (string)$v, $rawRecipients))
						: (string)$rawRecipients;
					if (mb_strlen($rawRecipientsString) > self::MAX_NOTIFICATION_RECIPIENTS_RAW_LENGTH) {
						return new JSONResponse([
							'success' => false,
							'error' => $this->l10n->t('Recipient input is too long. Please reduce the number of addresses.'),
						], Http::STATUS_BAD_REQUEST);
					}

					$recipients = $this->normalizeNotificationRecipients($rawRecipients);
					$invalidRecipients = $this->collectInvalidNotificationRecipients($rawRecipients);
					if ($invalidRecipients !== []) {
						return new JSONResponse([
							'success' => false,
							'error' => $this->l10n->t('Invalid recipient email: %s', [implode(', ', $invalidRecipients)]),
						], Http::STATUS_BAD_REQUEST);
					}
					if (count($recipients) > self::MAX_NOTIFICATION_RECIPIENTS) {
						return new JSONResponse([
							'success' => false,
							'error' => $this->l10n->t('A maximum of 20 HR recipients is allowed.'),
						], Http::STATUS_BAD_REQUEST);
					}
				}
				if ($writeHrMatrix) {
					$matrix = $this->normalizeNotificationMatrix($params['matrix'] ?? []);
				}

				$effectiveEnabled = $writeHrEnabled
					? (bool)$enabled
					: $this->toBool($this->appConfig->getAppValueString(Constants::CONFIG_HR_NOTIFICATIONS_ENABLED, '0'));
				// FM-05: an enabled config without any matrix edge is a silent
				// no-op — reject the save instead of pretending notifications exist.
				$effectiveMatrix = $writeHrMatrix
					? $matrix
					: $this->normalizeNotificationMatrix(json_decode(
						$this->appConfig->getAppValueString(Constants::CONFIG_HR_NOTIFICATION_MATRIX_V1, '[]'),
						true
					) ?: []);
				if ($effectiveEnabled) {
					$hasAnyEdge = false;
					foreach ($effectiveMatrix as $typeRow) {
						foreach ((array)$typeRow as $cell) {
							if ($cell === true) { $hasAnyEdge = true; break 2; }
						}
					}
					if (!$hasAnyEdge) {
						return new JSONResponse([
							'success' => false,
							'error' => $this->l10n->t('Select at least one event in the notification matrix, or disable HR notifications.'),
							'fields' => ['matrix' => $this->l10n->t('Select at least one event in the notification matrix, or disable HR notifications.')],
						], Http::STATUS_BAD_REQUEST);
					}
					if ($writeHrRecipients && $recipients === []) {
						return new JSONResponse([
							'success' => false,
							'error' => $this->l10n->t('Please enter at least one valid recipient email address.'),
						], Http::STATUS_BAD_REQUEST);
					}
					if ($writeHrEnabled && $enabled === true && !$writeHrRecipients) {
						$existingRecipients = $this->normalizeNotificationRecipients(
							$this->appConfig->getAppValueString(Constants::CONFIG_HR_NOTIFICATION_RECIPIENTS, '')
						);
						if ($existingRecipients === []) {
							return new JSONResponse([
								'success' => false,
								'error' => $this->l10n->t('Please enter at least one valid recipient email address.'),
							], Http::STATUS_BAD_REQUEST);
						}
					}
				}

				$hrWrite = [
					'writeEnabled' => $writeHrEnabled,
					'enabled' => $enabled,
					'recipients' => $recipients,
					'matrix' => $matrix,
					'writeRecipients' => $writeHrRecipients,
					'writeMatrix' => $writeHrMatrix,
				];
			}

			$trafficWrite = null;
			if ($hasTrafficSection) {
				$trafficEnabled = $this->toBool($params['overtimeTrafficLightEnabled'] ?? false);
				$writeRecipients = array_key_exists('overtimeRecipients', $params);
				$writeMatrix = array_key_exists('overtimeMatrix', $params);
				$writeThresholds = array_key_exists('overtimeYellowOver', $params)
					|| array_key_exists('overtimeRedOver', $params)
					|| array_key_exists('overtimeYellowUnder', $params)
					|| array_key_exists('overtimeRedUnder', $params);

				$overtimeRecipients = [];
				$overtimeMatrix = [];
				$yellowOver = $redOver = $yellowUnder = $redUnder = null;
				if ($writeRecipients || $trafficEnabled) {
					$overtimeRecipientsRaw = $params['overtimeRecipients'] ?? '';
					$overtimeRecipients = $this->normalizeNotificationRecipients($overtimeRecipientsRaw);
					$overtimeInvalidRecipients = $this->collectInvalidNotificationRecipients($overtimeRecipientsRaw);
					if ($overtimeInvalidRecipients !== []) {
						return new JSONResponse([
							'success' => false,
							'error' => $this->l10n->t('Invalid recipient email: %s', [implode(', ', $overtimeInvalidRecipients)]),
						], Http::STATUS_BAD_REQUEST);
					}
					if (count($overtimeRecipients) > self::MAX_NOTIFICATION_RECIPIENTS) {
						return new JSONResponse([
							'success' => false,
							'error' => $this->l10n->t('A maximum of 20 balance traffic light recipients is allowed.'),
						], Http::STATUS_BAD_REQUEST);
					}
					if ($trafficEnabled && $writeRecipients && $overtimeRecipients === []) {
						return new JSONResponse([
							'success' => false,
							'error' => $this->l10n->t('Please enter at least one valid balance traffic light recipient email address (overtime/undertime).'),
						], Http::STATUS_BAD_REQUEST);
					}
				}
				if ($writeMatrix) {
					$overtimeMatrix = $this->normalizeOvertimeNotificationMatrix($params['overtimeMatrix'] ?? []);
				}
				if ($writeThresholds) {
					$yellowOver = max(0.0, min(500.0, (float)($params['overtimeYellowOver'] ?? 5)));
					$redOver = max(0.0, min(500.0, (float)($params['overtimeRedOver'] ?? 15)));
					$yellowUnder = max(0.0, min(500.0, (float)($params['overtimeYellowUnder'] ?? 5)));
					$redUnder = max(0.0, min(500.0, (float)($params['overtimeRedUnder'] ?? 15)));
					if ($yellowOver > $redOver || $yellowUnder > $redUnder) {
						return new JSONResponse([
							'success' => false,
							'error' => $this->l10n->t('Yellow thresholds must be less than or equal to red thresholds.'),
						], Http::STATUS_BAD_REQUEST);
					}
				}
				$trafficWrite = [
					'enabled' => $trafficEnabled,
					'writeRecipients' => $writeRecipients,
					'writeMatrix' => $writeMatrix,
					'writeThresholds' => $writeThresholds,
					'recipients' => $overtimeRecipients,
					'matrix' => $overtimeMatrix,
					'yellowOver' => $yellowOver,
					'redOver' => $redOver,
					'yellowUnder' => $yellowUnder,
					'redUnder' => $redUnder,
				];
			}

			$bankWrite = null;
			if ($hasBankSection) {
				$bankEnabled = $this->toBool($params['overtimeBankEnabled'] ?? false);
				$writeMax = array_key_exists('overtimeBankMaxHours', $params);
				$writeYellow = array_key_exists('overtimeBankYellowPercent', $params);
				$writeRed = array_key_exists('overtimeBankRedPercent', $params);
				$bankMax = null;
				$bankYellowPct = null;
				$bankRedPct = null;
				if ($writeMax) {
					$bankMaxRaw = (float)str_replace(',', '.', trim((string)($params['overtimeBankMaxHours'] ?? '100')));
					$bankMax = is_finite($bankMaxRaw)
						? max(1.0, min(500.0, round($bankMaxRaw, 2)))
						: 100.0;
				}
				if ($writeYellow) {
					$bankYellowPct = max(0, min(100, (int)$params['overtimeBankYellowPercent']));
				}
				if ($writeRed) {
					$bankRedPct = max(0, min(100, (int)$params['overtimeBankRedPercent']));
				}
				if ($writeYellow && $writeRed && $bankYellowPct > $bankRedPct) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('Bank fill yellow percent must be less than or equal to red percent.'),
					], Http::STATUS_BAD_REQUEST);
				}
				$bankWrite = [
					'enabled' => $bankEnabled,
					'writeMax' => $writeMax,
					'writeYellow' => $writeYellow,
					'writeRed' => $writeRed,
					'max' => $bankMax,
					'yellow' => $bankYellowPct,
					'red' => $bankRedPct,
				];
			}

			// Premium / DATEV: validate before any section writes so bank/HR are not half-committed.
			$premiumWrite = null;
			if (array_key_exists('premiumPolicy', $params)) {
				$policyRaw = $params['premiumPolicy'];
				if (!is_array($policyRaw)) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('Validation failed'),
						'code' => 'PREMIUM_POLICY_INVALID',
					], Http::STATUS_BAD_REQUEST);
				}
				$errors = \OCA\ArbeitszeitCheck\Support\PremiumPolicy::validate($policyRaw);
				if ($errors !== []) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('Validation failed'),
						'code' => $errors[0],
						'codes' => $errors,
					], Http::STATUS_BAD_REQUEST);
				}
				$premiumWrite = \OCA\ArbeitszeitCheck\Support\PremiumPolicy::fromValidated($policyRaw);
			}
			$datevMapWrite = null;
			if (array_key_exists('datevLohnartPremiumMap', $params)) {
				$mapRaw = $params['datevLohnartPremiumMap'];
				$mapErrors = \OCA\ArbeitszeitCheck\Support\DatevPremiumLohnartMap::validate($mapRaw);
				if ($mapErrors !== []) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('Validation failed'),
						'code' => $mapErrors[0],
						'codes' => $mapErrors,
					], Http::STATUS_BAD_REQUEST);
				}
				$datevMapWrite = \OCA\ArbeitszeitCheck\Support\DatevPremiumLohnartMap::normalize($mapRaw);
			}

			// Vacation year-mode ack must fail closed before sibling vacation keys write.
			if (isset($params['vacationYearMode'])) {
				$previous = VacationYearWindowResolver::normalizeMode(
					$this->appConfig->getAppValueString(Constants::CONFIG_VACATION_YEAR_MODE, Constants::DEFAULT_VACATION_YEAR_MODE)
				);
				$nextMode = VacationYearWindowResolver::normalizeMode((string)$params['vacationYearMode']);
				if ($nextMode !== $previous && $nextMode === Constants::VACATION_YEAR_MODE_ANNIVERSARY) {
					$missingHire = $this->countUsersMissingEmploymentStart();
					$ack = $params['vacationYearMissingHireAcknowledged'] ?? $params['vacation_year_missing_hire_acknowledged'] ?? false;
					$ackOk = $ack === true || $ack === 'true' || $ack === '1' || $ack === 1;
					if ($missingHire > 0 && !$ackOk) {
						return new JSONResponse([
							'success' => false,
							'error' => $this->l10n->t(
								'%s people are missing a hire date. Set their employment start under Employees, or confirm you understand they will have no vacation entitlement until then.',
								[(string)$missingHire]
							),
							'code' => Constants::VAC_YEAR_MISSING_HIRE_ACK_REQUIRED,
							'missingHireCount' => $missingHire,
						], Http::STATUS_CONFLICT);
					}
				}
			}

			// Pre-validate carryover max so invalid values cannot half-commit earlier vacation keys.
			if (isset($params['vacationCarryoverMaxDays'])) {
				$s = trim((string)$params['vacationCarryoverMaxDays']);
				if ($s !== '') {
					$max = (float)str_replace(',', '.', $s);
					$hoursMode = $vacationUnitIsHours;
					$ceiling = $hoursMode ? 4000.0 : 366.0;
					if (!is_finite($max) || $max < 0 || $max > $ceiling) {
						return new JSONResponse([
							'success' => false,
							'error' => $hoursMode
								? $this->l10n->t('Maximum carryover hours must be empty (unlimited) or between 0 and 4000')
								: $this->l10n->t('Maximum carryover days must be empty (unlimited) or between 0 and 366')
						], Http::STATUS_BAD_REQUEST);
					}
				}
			}

			// Precompute year-mode flip before any IConfig writes (fail closed on lock busy).
			$yearModeFlip = null;
			if (isset($params['vacationYearMode'])) {
				$previousYearMode = VacationYearWindowResolver::normalizeMode(
					$this->appConfig->getAppValueString(Constants::CONFIG_VACATION_YEAR_MODE, Constants::DEFAULT_VACATION_YEAR_MODE)
				);
				$nextYearMode = VacationYearWindowResolver::normalizeMode((string)$params['vacationYearMode']);
				if ($nextYearMode !== $previousYearMode) {
					$missingHireForFlip = 0;
					if ($nextYearMode === Constants::VACATION_YEAR_MODE_ANNIVERSARY) {
						$missingHireForFlip = $this->countUsersMissingEmploymentStart();
					}
					$yearModeFlip = [
						'previous' => $previousYearMode,
						'next' => $nextYearMode,
						'missing_hire_count' => $missingHireForFlip,
						'missing_hire_acknowledged' => $missingHireForFlip > 0,
					];
				}
			}

			// Optimistic-lock CAS: each notification section echoes the
			// revision its form rendered (`hrNotificationRevision` /
			// `overtimeNotificationRevision`). A stale tab/parallel admin
			// holding an older revision must never silently overwrite the
			// newer document — same guard breakPolicyRevision applies to
			// break rules. Checked before ANY sibling write so a conflict
			// leaves nothing half-committed. Absent/empty token fails closed:
			// a client that never rendered the current revision cannot prove
			// it is editing the document it saw, so it must reload first.
			if ($hrWrite !== null) {
				$baseRevision = $params['hrNotificationRevision'] ?? null;
				if (($baseRevision === null || $baseRevision === '')
					|| (string)$baseRevision !== $this->hrNotificationSettingsRevision()) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('The notification settings were changed in the meantime. Reload the page and save again.'),
						'code' => 'NOTIFICATION_SETTINGS_CONFLICT',
					], Http::STATUS_CONFLICT);
				}
			}
			if ($trafficWrite !== null) {
				$baseRevision = $params['overtimeNotificationRevision'] ?? null;
				if (($baseRevision === null || $baseRevision === '')
					|| (string)$baseRevision !== $this->overtimeNotificationSettingsRevision()) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('The notification settings were changed in the meantime. Reload the page and save again.'),
						'code' => 'NOTIFICATION_SETTINGS_CONFLICT',
					], Http::STATUS_CONFLICT);
				}
			}
			// Same CAS for the rest of the monolithic form: the page always
			// posts a full snapshot of every remaining settings key (bank,
			// payout flags, paid-absence/leave-soll, gap policy, DATEV map,
			// e-mail/iCal toggles, vacation carryover/rollover/proration…).
			// A stale tab would therefore revert ALL of them, so one shared
			// `generalNotificationRevision` covers the whole family. Premium
			// policy JSON and workforce policy carry their own locks/CAS and
			// stay excluded; vacation year mode remains hash-covered so a
			// stale rendered snapshot cannot silently flip it.
			$hasGeneralWrite = $bankWrite !== null || $datevMapWrite !== null;
			if (!$hasGeneralWrite) {
				foreach ([
					'overtimePayoutNotifyInApp', 'overtimePayoutNotifyEmail',
					'overtimeBlockMonthClosurePendingPayout',
					'paidAbsencePlannedHoursCreditEnabled', 'leaveSollEffectsEnabled',
					'assignmentsGapPolicy',
					'missingClockInRemindersEnabled', 'sendIcalApprovedAbsences',
					'sendIcalToSubstitute', 'sendIcalToManagers',
					'sendEmailSubstitutionRequest', 'sendEmailSubstituteApprovedToEmployee',
					'sendEmailSubstituteApprovedToManager',
					'managerPendingEmailAbsences', 'managerPendingEmailManualEntries',
					'managerPendingEmailCorrections', 'managerPendingEmailMode',
					'vacationCarryoverExpiryMonth', 'vacationCarryoverExpiryDay',
					'vacationCarryoverMaxDays', 'vacationRolloverEnabled',
					'vacationRolloverIncludeUnusedAnnual', 'vacationProrationMethod',
					'vacationYearMode', 'premiumSurchargesEnabled',
				] as $generalKey) {
					if (array_key_exists($generalKey, $params)) {
						$hasGeneralWrite = true;
						break;
					}
				}
			}
			if ($hasGeneralWrite) {
				$baseRevision = $params['generalNotificationRevision'] ?? null;
				if (($baseRevision === null || $baseRevision === '')
					|| (string)$baseRevision !== $this->generalNotificationSettingsRevision()) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('The notification settings were changed in the meantime. Reload the page and save again.'),
						'code' => 'NOTIFICATION_SETTINGS_CONFLICT',
					], Http::STATUS_CONFLICT);
				}
			}

			// Workforce policy validation belongs to the validation phase:
			// previously `$hasWorkforceWrite` was never even defined in this
			// endpoint, so the save call below could never run — and had it
			// run, an invalid payload would have failed AFTER sibling keys
			// were already committed (azc-r90-mf-02). validateSave() performs
			// the fail-closed revision CAS and every semantic check without
			// persisting; save() re-validates at commit time.
			$workforceKeys = [
				'pastCorrectionEnabled', 'employeeCorrectionRequestsEnabled',
				'scopedManagerCorrectionApprovalEnabled', 'hourlyAbsenceTypes',
				'hourlyUnpaidLeaveEnabled', 'hourlyOvertimeCompEnabled',
				'yearEndManualEnabled', 'yearEndAnnualEnabled',
				'yearEndResetPositive', 'yearEndWaiveNegative',
				'yearEndTargetGroupIds', 'workforcePolicyRevision',
			];
			$hasWorkforceWrite = false;
			foreach ($workforceKeys as $wk) {
				if (array_key_exists($wk, $params)) {
					$hasWorkforceWrite = true;
					break;
				}
			}
			if ($hasWorkforceWrite) {
				$this->workforcePolicyService()->validateSave($params);
			}

			// Gap policy is deterministic validation — it must pass BEFORE
			// any sibling write below, not after them.
			$validatedGapPolicy = null;
			if (array_key_exists('assignmentsGapPolicy', $params)) {
				$requestedGapPolicy = is_string($params['assignmentsGapPolicy'])
					? trim($params['assignmentsGapPolicy'])
					: '';
				if (!in_array($requestedGapPolicy, Constants::ASSIGNMENTS_GAP_POLICIES, true)) {
					throw new AdminUserProfileUpdateException(
						$this->l10n->t('Invalid gap policy. Allowed: %s', [implode(', ', Constants::ASSIGNMENTS_GAP_POLICIES)]),
						Http::STATUS_BAD_REQUEST,
						['assignmentsGapPolicy' => $this->l10n->t('Must be one of: %s', [implode(', ', Constants::ASSIGNMENTS_GAP_POLICIES)])],
						'ASSIGNMENTS_GAP_POLICY_INVALID'
					);
				}
				$validatedGapPolicy = $requestedGapPolicy;
			}

			$locking = $this->lockingProvider ?? \OCP\Server::get(\OCP\Lock\ILockingProvider::class);
			$policyLock = \OCA\ArbeitszeitCheck\Service\DbLockKeys::premiumPolicy();
			$yearLock = \OCA\ArbeitszeitCheck\Service\DbLockKeys::vacationYearMode();
			$heldPremiumExclusive = false;
			$heldYearExclusive = false;

			try {
				// Acquire contested locks BEFORE any writes — otherwise a 409 leaves half-saved siblings.
				if ($premiumWrite !== null) {
					try {
						DbLockGuard::acquire($locking, $policyLock, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE, 'Premium policy save');
						$heldPremiumExclusive = true;
					} catch (\OCP\Lock\LockedException $e) {
						return new JSONResponse([
							'success' => false,
							'error' => $this->l10n->t('Premium policy is being updated or sealed. Please try again.'),
							'code' => 'PREMIUM_POLICY_BUSY',
						], Http::STATUS_CONFLICT);
					}
				}
				if ($yearModeFlip !== null) {
					try {
						DbLockGuard::acquire($locking, $yearLock, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE, 'Vacation year mode flip');
						$heldYearExclusive = true;
					} catch (\OCP\Lock\LockedException $e) {
						return new JSONResponse([
							'success' => false,
							'error' => $this->l10n->t('Vacation year mode cannot be changed right now. Wait a moment and try again.'),
							'code' => 'VAC_YEAR_MODE_BUSY',
						], Http::STATUS_CONFLICT);
					}
				}

				$allocationsRefreshed = 0;
				$allocationsFailed = [];

				// Year-mode flip first (still under exclusive + migrate idle shared) so a migrate
				// conflict cannot leave carryover/HR/premium half-committed.
				if ($yearModeFlip !== null) {
					$migration = $this->vacationUnitMigrationService
						?? \OCP\Server::get(\OCA\ArbeitszeitCheck\Service\VacationUnitMigrationService::class);
					try {
						$refreshResult = $migration->withIdleShared(function () use ($yearModeFlip) {
							$this->appConfig->setAppValueString(
								Constants::CONFIG_VACATION_YEAR_MODE,
								$yearModeFlip['next']
							);
							$userIds = [];
							$this->userManager->callForAllUsers(function (IUser $user) use (&$userIds): void {
								if ($user->isEnabled() !== true) {
									return;
								}
								$uid = $user->getUID();
								if (!$this->permissionService->isUserAllowedByAccessGroups($uid)) {
									return;
								}
								$userIds[] = $uid;
							});
							return $this->vacationAllocationService->refreshOpenAllocationsForUsers($userIds);
						});
					} catch (\RuntimeException $e) {
						if ($e->getMessage() === Constants::VAC_UNIT_MIGRATE_IN_PROGRESS) {
							return new JSONResponse([
								'success' => false,
								'error' => $this->l10n->t('Vacation unit migration is in progress. Please try again in a moment.'),
								'code' => Constants::VAC_UNIT_MIGRATE_IN_PROGRESS,
							], Http::STATUS_CONFLICT);
						}
						throw $e;
					}
					$allocationsRefreshed = (int)($refreshResult['refreshed'] ?? 0);
					$allocationsFailed = array_values(array_filter(
						(array)($refreshResult['failed'] ?? []),
						static fn ($id) => is_string($id) && $id !== ''
					));
					$performedBy = $this->getPerformedBy();
					$this->auditLogMapper->logAction(
						$performedBy,
						'vacation_year_mode_changed',
						'app_config',
						0,
						['vacation_year_mode' => $yearModeFlip['previous']],
						[
							'vacation_year_mode' => $yearModeFlip['next'],
							'missing_hire_count' => $yearModeFlip['missing_hire_count'],
							'missing_hire_acknowledged' => $yearModeFlip['missing_hire_acknowledged'],
							'allocations_refreshed' => $allocationsRefreshed,
							'allocations_failed_count' => count($allocationsFailed),
							'allocations_failed' => array_slice($allocationsFailed, 0, 50),
						],
						$performedBy
					);
				}

			// ── Commit phase (sibling settings) ──
			if ($hrWrite !== null) {
				if ($hrWrite['writeEnabled']) {
					$this->appConfig->setAppValueString(
						Constants::CONFIG_HR_NOTIFICATIONS_ENABLED,
						$hrWrite['enabled'] ? '1' : '0'
					);
				}
				if ($hrWrite['writeRecipients']) {
					$this->appConfig->setAppValueString(Constants::CONFIG_HR_NOTIFICATION_RECIPIENTS, implode(',', $hrWrite['recipients']));
				}
				if ($hrWrite['writeMatrix']) {
					$this->appConfig->setAppValueString(Constants::CONFIG_HR_NOTIFICATION_MATRIX_V1, (string)json_encode($hrWrite['matrix']));
				}
				// Recipient changes redirect personal absence data by mail —
				// they must leave an audit trail like every other privileged
				// app_config write in this method.
				$this->auditLogMapper->logAction(
					$this->getPerformedBy(),
					'hr_notification_settings_changed',
					'app_config',
					null,
					null,
					[
						'enabled' => $hrWrite['writeEnabled'] ? $hrWrite['enabled'] : null,
						'recipients_written' => $hrWrite['writeRecipients'],
						'recipients_count' => $hrWrite['writeRecipients'] ? count($hrWrite['recipients']) : null,
						'matrix_written' => $hrWrite['writeMatrix'],
					],
					$this->getPerformedBy()
				);
			}

			if ($trafficWrite !== null) {
				$this->appConfig->setAppValueString(Constants::CONFIG_OVERTIME_TRAFFIC_LIGHT_ENABLED, $trafficWrite['enabled'] ? '1' : '0');
				if ($trafficWrite['writeRecipients']) {
					$this->appConfig->setAppValueString(Constants::CONFIG_OVERTIME_NOTIFICATION_RECIPIENTS, implode(',', $trafficWrite['recipients']));
				}
				if ($trafficWrite['writeMatrix']) {
					$this->appConfig->setAppValueString(Constants::CONFIG_OVERTIME_NOTIFICATION_MATRIX_V1, (string)json_encode($trafficWrite['matrix']));
				}
				if ($trafficWrite['writeThresholds']) {
					$this->appConfig->setAppValueString(Constants::CONFIG_OVERTIME_THRESHOLD_YELLOW_OVER, (string)$trafficWrite['yellowOver']);
					$this->appConfig->setAppValueString(Constants::CONFIG_OVERTIME_THRESHOLD_RED_OVER, (string)$trafficWrite['redOver']);
					$this->appConfig->setAppValueString(Constants::CONFIG_OVERTIME_THRESHOLD_YELLOW_UNDER, (string)$trafficWrite['yellowUnder']);
					$this->appConfig->setAppValueString(Constants::CONFIG_OVERTIME_THRESHOLD_RED_UNDER, (string)$trafficWrite['redUnder']);
				}
			}

			if ($bankWrite !== null) {
				$this->appConfig->setAppValueString(Constants::CONFIG_OVERTIME_BANK_ENABLED, $bankWrite['enabled'] ? '1' : '0');
				if ($bankWrite['writeMax']) {
					$this->appConfig->setAppValueString(Constants::CONFIG_OVERTIME_BANK_MAX_HOURS, (string)$bankWrite['max']);
				}
				if ($bankWrite['writeYellow']) {
					$this->appConfig->setAppValueString(Constants::CONFIG_OVERTIME_BANK_YELLOW_PERCENT, (string)$bankWrite['yellow']);
				}
				if ($bankWrite['writeRed']) {
					$this->appConfig->setAppValueString(Constants::CONFIG_OVERTIME_BANK_RED_PERCENT, (string)$bankWrite['red']);
				}
			}

			if (isset($params['overtimePayoutNotifyInApp'])) {
				$this->appConfig->setAppValueString(
					Constants::CONFIG_OVERTIME_PAYOUT_NOTIFY_IN_APP,
					$this->toBool($params['overtimePayoutNotifyInApp']) ? '1' : '0'
				);
			}
			if (isset($params['overtimePayoutNotifyEmail'])) {
				$this->appConfig->setAppValueString(
					Constants::CONFIG_OVERTIME_PAYOUT_NOTIFY_EMAIL,
					$this->toBool($params['overtimePayoutNotifyEmail']) ? '1' : '0'
				);
			}
			if (isset($params['overtimeBlockMonthClosurePendingPayout'])) {
				$this->appConfig->setAppValueString(
					Constants::CONFIG_OVERTIME_BLOCK_MONTH_CLOSURE_PENDING_PAYOUT,
					$this->toBool($params['overtimeBlockMonthClosurePendingPayout']) ? '1' : '0'
				);
			}
			if (array_key_exists('paidAbsencePlannedHoursCreditEnabled', $params)) {
				$this->appConfig->setAppValueString(
					Constants::CONFIG_PAID_ABSENCE_PLANNED_HOURS_CREDIT,
					$this->toBool($params['paidAbsencePlannedHoursCreditEnabled']) ? '1' : '0'
				);
			}
			if (array_key_exists('leaveSollEffectsEnabled', $params)) {
				$this->appConfig->setAppValueString(
					Constants::CONFIG_LEAVE_SOLL_EFFECTS,
					$this->toBool($params['leaveSollEffectsEnabled']) ? '1' : '0'
				);
			}
			// Optional workforce policy (SPEC §9.1): any submitted workforce
			// key routes the whole section through the service — strict
			// boolean parse, dependency rules and revision CAS live there.
			if ($hasWorkforceWrite) {
				$this->workforcePolicyService()->save($params, $this->getPerformedBy());
			}
			if ($validatedGapPolicy !== null) {
				$requestedPolicy = $validatedGapPolicy;
				$previousPolicy = $this->assignmentsGapPolicy();
				if ($requestedPolicy !== $previousPolicy) {
					$this->appConfig->setAppValueString(Constants::CONFIG_ASSIGNMENTS_GAP_POLICY, $requestedPolicy);
					$this->auditLogMapper->logAction(
						$this->getPerformedBy(),
						'assignments_gap_policy_changed',
						'app_config',
						null,
						['value' => $previousPolicy],
						['value' => $requestedPolicy],
						$this->getPerformedBy()
					);
				}
			}

			$allowedKeys = [
				'missingClockInRemindersEnabled' => 'missing_clock_in_reminders_enabled',
				'sendIcalApprovedAbsences' => 'send_ical_approved_absences',
				'sendIcalToSubstitute' => 'send_ical_to_substitute',
				'sendIcalToManagers' => 'send_ical_to_managers',
				'sendEmailSubstitutionRequest' => 'send_email_substitution_request',
				'sendEmailSubstituteApprovedToEmployee' => 'send_email_substitute_approved_to_employee',
				'sendEmailSubstituteApprovedToManager' => 'send_email_substitute_approved_to_manager',
				'managerPendingEmailAbsences' => Constants::CONFIG_MANAGER_PENDING_EMAIL_ABSENCES,
				'managerPendingEmailManualEntries' => Constants::CONFIG_MANAGER_PENDING_EMAIL_MANUAL_ENTRIES,
				'managerPendingEmailCorrections' => Constants::CONFIG_MANAGER_PENDING_EMAIL_CORRECTIONS,
				'managerPendingEmailMode' => Constants::CONFIG_MANAGER_PENDING_EMAIL_MODE,
				'vacationCarryoverExpiryMonth' => Constants::CONFIG_VACATION_CARRYOVER_EXPIRY_MONTH,
				'vacationCarryoverExpiryDay' => Constants::CONFIG_VACATION_CARRYOVER_EXPIRY_DAY,
				'vacationCarryoverMaxDays' => Constants::CONFIG_VACATION_CARRYOVER_MAX_DAYS,
				'vacationRolloverEnabled' => Constants::CONFIG_VACATION_ROLLOVER_ENABLED,
				'vacationRolloverIncludeUnusedAnnual' => Constants::CONFIG_VACATION_ROLLOVER_INCLUDE_UNUSED_ANNUAL,
				'vacationProrationMethod' => Constants::CONFIG_VACATION_PRORATION_METHOD,
				'vacationYearMode' => Constants::CONFIG_VACATION_YEAR_MODE,
				'premiumSurchargesEnabled' => Constants::CONFIG_PREMIUM_SURCHARGES_ENABLED,
			];

			// Premium policy JSON is validated separately (not a simple string map).
			// Exclusive lock already held from preflight when $premiumWrite !== null.
			if ($premiumWrite !== null) {
				$this->appConfig->setAppValueString(
					Constants::CONFIG_PREMIUM_POLICY_JSON,
					json_encode($premiumWrite->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
				);
				$ver = (int)$this->appConfig->getAppValueString(Constants::CONFIG_PREMIUM_POLICY_VERSION, '0');
				$this->appConfig->setAppValueString(Constants::CONFIG_PREMIUM_POLICY_VERSION, (string)($ver + 1));
			}

			if ($datevMapWrite !== null) {
				$this->appConfig->setAppValueString(
					Constants::CONFIG_DATEV_LOHNART_PREMIUM_MAP,
					\OCA\ArbeitszeitCheck\Support\DatevPremiumLohnartMap::toJson($datevMapWrite)
				);
			}

			foreach ($allowedKeys as $paramKey => $configKey) {
				if (!isset($params[$paramKey])) {
					continue;
				}

				$value = $params[$paramKey];
				if (in_array($paramKey, [
					'missingClockInRemindersEnabled',
					'sendIcalApprovedAbsences',
					'sendIcalToSubstitute',
					'sendIcalToManagers',
					'sendEmailSubstitutionRequest',
					'sendEmailSubstituteApprovedToEmployee',
					'sendEmailSubstituteApprovedToManager',
					'managerPendingEmailAbsences',
					'managerPendingEmailManualEntries',
					'managerPendingEmailCorrections',
					'vacationRolloverEnabled',
					'vacationRolloverIncludeUnusedAnnual',
					'premiumSurchargesEnabled',
				], true)) {
					$value = ($value === true || $value === 'true' || $value === '1') ? '1' : '0';
				} elseif ($paramKey === 'managerPendingEmailMode') {
					$value = ((string)$value === Constants::MANAGER_PENDING_EMAIL_MODE_DIGEST)
						? Constants::MANAGER_PENDING_EMAIL_MODE_DIGEST
						: Constants::MANAGER_PENDING_EMAIL_MODE_IMMEDIATE;
				} elseif ($paramKey === 'vacationProrationMethod') {
					// Whitelist to the two known methods; anything else falls
					// back to the safe default (full-month Zwölftelung).
					$value = VacationProrationService::normalizeMethod((string)$value);
				} elseif ($paramKey === 'vacationYearMode') {
					// Flip already applied under exclusive lock above; unchanged mode is a no-op write.
					if ($yearModeFlip !== null) {
						continue;
					}
					$value = VacationYearWindowResolver::normalizeMode((string)$value);
				} elseif ($paramKey === 'vacationCarryoverExpiryMonth') {
					$value = (string)max(1, min(12, (int)$value));
				} elseif ($paramKey === 'vacationCarryoverExpiryDay') {
					$value = (string)max(1, min(31, (int)$value));
				} elseif ($paramKey === 'vacationCarryoverMaxDays') {
					$s = trim((string)$value);
					if ($s === '') {
						$value = '';
					} else {
						$max = (float)str_replace(',', '.', $s);
						$hoursMode = $vacationUnitIsHours;
						$ceiling = $hoursMode ? 4000.0 : 366.0;
						if (!is_finite($max) || $max < 0 || $max > $ceiling) {
							return new JSONResponse([
								'success' => false,
								'error' => $hoursMode
									? $this->l10n->t('Maximum carryover hours must be empty (unlimited) or between 0 and 4000')
									: $this->l10n->t('Maximum carryover days must be empty (unlimited) or between 0 and 366')
							], Http::STATUS_BAD_REQUEST);
						}
						$value = (string)$max;
					}
				} else {
					$value = (string)$value;
				}

				$this->appConfig->setAppValueString($configKey, $value);
			}

			$policyScope = (string)($params['policyScope'] ?? '');
			$message = match ($policyScope) {
				'overtime' => $this->l10n->t('Overtime settings updated successfully'),
				'vacation' => $this->l10n->t('Vacation settings updated successfully'),
				default => $this->l10n->t('Notification settings updated successfully'),
			};
			if ($yearModeFlip !== null) {
				if ($allocationsFailed !== []) {
					$message = $this->l10n->t(
						'Vacation year mode updated. Open vacation balances were refreshed for %s people (%s could not be refreshed — check employment data).',
						[(string)$allocationsRefreshed, (string)count($allocationsFailed)]
					);
				} else {
					$message = $this->l10n->t(
						'Vacation year mode updated. Open vacation balances were refreshed for %s people.',
						[(string)$allocationsRefreshed]
					);
				}
			}

			return new JSONResponse([
				'success' => true,
				'message' => $message,
				'settings' => $this->buildNotificationSettingsPayload(),
				'vacationYearModeFlip' => $yearModeFlip === null ? null : [
					'from' => $yearModeFlip['previous'],
					'to' => $yearModeFlip['next'],
					'allocationsRefreshed' => $allocationsRefreshed,
					'allocationsFailedCount' => count($allocationsFailed),
					'missingHireCount' => $yearModeFlip['missing_hire_count'],
				],
			]);
			} finally {
				if ($heldYearExclusive) {
					try {
						$locking->releaseLock($yearLock, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE);
					} catch (\Throwable) {
						// best-effort
					}
				}
				if ($heldPremiumExclusive) {
					try {
						$locking->releaseLock($policyLock, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE);
					} catch (\Throwable) {
						// best-effort
					}
				}
			}
		} catch (AdminUserProfileUpdateException $e) {
			return $this->profileUpdateExceptionResponse($e);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::updateNotificationSettings failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		} finally {
			// Release in reverse acquisition order. Specialized premium/year locks
			// are already released by the inner finally above before this boundary.
			if ($migrationIdleSharedHeld && $migration !== null) {
				$migration->releaseIdleShared();
			}
			if ($heldNotificationExclusive && $locking !== null) {
				try {
					$locking->releaseLock($notificationLock, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE);
				} catch (\Throwable) {
					// best-effort; the provider's request-end releaseAll is the backstop
				}
			}
		}
	}

	/**
	 * Migrate org vacation unit (days ↔ hours) with balance conversion (US-102 / Q3=A / Q8).
	 */
	#[NoAdminRequired]
	public function migrateVacationUnit(): JSONResponse
	{
		try {
			$user = $this->userSession->getUser();
			if ($user === null) {
				return new JSONResponse(['success' => false, 'error' => $this->l10n->t('User not authenticated')], Http::STATUS_UNAUTHORIZED);
			}
			$userId = $user->getUID();
			if (!$this->permissionService->isAdmin($userId)) {
				$this->permissionService->logPermissionDenied($userId, 'migrate_vacation_unit', 'app_config');
				return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Access denied')], Http::STATUS_FORBIDDEN);
			}

			$params = $this->request->getParams();
			$target = strtolower(trim((string)($params['targetUnit'] ?? '')));
			$hoursPerDay = (float)str_replace(',', '.', (string)($params['hoursPerDay'] ?? Constants::DEFAULT_VACATION_HOURS_PER_DAY));
			$clientConfirmed = ($params['clientConfirmed'] === true || $params['clientConfirmed'] === 'true' || $params['clientConfirmed'] === '1');

			if ($target !== Constants::VACATION_UNIT_HOURS && $target !== Constants::VACATION_UNIT_DAYS) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Validation failed'),
					'code' => 'VAC_UNIT_INVALID',
				], Http::STATUS_BAD_REQUEST);
			}

			/** @var \OCA\ArbeitszeitCheck\Service\VacationUnitMigrationService $migration */
			$migration = \OCP\Server::get(\OCA\ArbeitszeitCheck\Service\VacationUnitMigrationService::class);
			try {
				$result = $migration->migrate($target, $hoursPerDay, $clientConfirmed, $userId);
			} catch (\RuntimeException $e) {
				if ($e->getMessage() === Constants::VAC_UNIT_CLIENT_GATE) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('Confirm that Employee apps are updated before enabling vacation in hours.'),
						'code' => Constants::VAC_UNIT_CLIENT_GATE,
					], Http::STATUS_CONFLICT);
				}
				if ($e->getMessage() === 'VAC_UNIT_MIGRATE_IN_PROGRESS') {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('A vacation unit conversion is already running. Wait a moment and try again.'),
						'code' => 'VAC_UNIT_MIGRATE_IN_PROGRESS',
					], Http::STATUS_CONFLICT);
				}
				throw $e;
			} catch (\InvalidArgumentException $e) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Hours per day must be between 0.25 and 24.'),
					'code' => 'VAC_UNIT_HOURS_PER_DAY_INVALID',
				], Http::STATUS_BAD_REQUEST);
			}

			return new JSONResponse([
				'success' => true,
				'message' => $this->l10n->t('Vacation unit converted successfully.'),
				'result' => $result,
				'settings' => $this->buildNotificationSettingsPayload(),
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('migrateVacationUnit failed: ' . $e->getMessage(), ['exception' => $e]);
			if ($this->isVacationUnitSchemaOutdatedError($e)) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('The database schema is outdated. Run Nextcloud upgrade (occ upgrade) or update ArbeitszeitCheck, then try again.'),
					'code' => Constants::VAC_UNIT_SCHEMA_OUTDATED,
				], Http::STATUS_CONFLICT);
			}
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	private function isVacationUnitSchemaOutdatedError(\Throwable $e): bool
	{
		if ($e instanceof \RuntimeException && $e->getMessage() === Constants::VAC_UNIT_SCHEMA_OUTDATED) {
			return true;
		}
		$prev = $e->getPrevious();
		if ($prev instanceof \Throwable && $this->isVacationUnitSchemaOutdatedError($prev)) {
			return true;
		}
		$haystack = strtolower($e->getMessage());
		if (!str_contains($haystack, 'unknown column') && !str_contains($haystack, 'no such column')) {
			return false;
		}

		return str_contains($haystack, 'duration_hours') || str_contains($haystack, 'carryover_hours');
	}

	/**
	 * @return list<string>
	 */
	private function getAllowedAccessGroupsFromConfig(): array
	{
		return $this->normalizeExistingGroupIds($this->permissionService->getAllowedAccessGroups());
	}

	/**
	 * @return list<string>
	 */
	private function getConfiguredAccessAllowedUserIds(): array
	{
		$raw = $this->appConfig->getAppValueString(Constants::CONFIG_ACCESS_ALLOWED_USER_IDS, '[]');
		$decoded = json_decode($raw, true);
		if (!is_array($decoded)) {
			return [];
		}

		return $this->normalizeAppAdminUserIds($decoded);
	}

	private function isAccessRestrictionEnabledFromConfig(): bool
	{
		return $this->permissionService->isAccessRestrictionEnabled();
	}

	private function toBool(mixed $value): bool
	{
		return $value === true || $value === 1 || $value === '1' || $value === 'true' || $value === 'on';
	}

	/**
	 * Composite org break-policy document save.
	 *
	 * Merge semantics per field: absent = unchanged, null/''/'[]' = cleared.
	 * Returns:
	 *  - null when no policy field was submitted (no-op, no audit),
	 *  - JSONResponse on validation / CONFIRM_REQUIRED / overlap errors,
	 *  - the normalized policy array on success (echoed under `settings.breakPolicy`).
	 *
	 * @param array<string,mixed> $params
	 * @return array<string,mixed>|JSONResponse|null
	 */
	private function persistBreakPolicyFromParams(array $params)
	{
		$resolver = $this->breakPolicyResolver();
		if ($resolver === null) {
			return null;
		}

		if (!$this->hasBreakPolicyWriteParams($params)) {
			return null;
		}

		// Serialise the whole read→merge→validate→write on the stored row:
		// the per-request appconfig/orgConfig caches can hold a stale merge
		// base, so a second concurrent admin save must re-read under a row
		// lock instead of reverting the first save's fields.
		$store = $this->breakPolicyStore();
		try {
			$outcome = $this->atomic(
				function () use ($params, $resolver, $store) {
					return $this->persistBreakPolicyLocked($params, $resolver, $store);
				},
				$this->db
			);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error(
				'Break policy save failed: ' . $e->getMessage(),
				['exception' => $e]
			);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('The break policy could not be saved. Please try again.'),
				'code' => 'SAVE_FAILED',
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		if ($outcome instanceof JSONResponse) {
			return $outcome;
		}
		if ($outcome['written']) {
			$resolver->clearCache();
			$this->clearLaborLawProfileCache();
			// Post-commit enqueue: the policy write is durable, so the
			// recompute jobs and their dedupe markers now correspond to
			// committed state (dedupe collapses repeats; the job re-reads
			// the policy at execution).
			foreach ((array)($outcome['recompute_model_ids'] ?? []) as $wtmId) {
				try {
					\OCA\ArbeitszeitCheck\BackgroundJob\PaidBreakRecomputeJob::enqueueForModel(
						\OCP\Server::get(\OCP\BackgroundJob\IJobList::class),
						(int)$wtmId
					);
				} catch (\Throwable $e) {
					\OCP\Log\logger('arbeitszeitcheck')->warning(
						'Org paid-break-cap recompute enqueue failed: ' . $e->getMessage(),
						['exception' => $e, 'working_time_model_id' => (int)$wtmId]
					);
				}
			}
		}
		return $outcome['doc'];
	}

	/**
	 * @param array<string,mixed> $params
	 */
	private function hasBreakPolicyWriteParams(array $params): bool
	{
		foreach ([
			\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_ENFORCED,
			\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_MIN_BREAK,
			\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_TIERS,
			\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_WINDOWS,
			\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_EXEMPTIONS,
			\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_PAID_CAP,
			\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_DEDUCTION_MODE,
		] as $field) {
			if (array_key_exists($field, $params)) {
				return true;
			}
		}
		return false;
	}

	private function isValidIntegerRevisionToken(mixed $token): bool
	{
		if (is_int($token)) {
			return $token >= 0;
		}
		return is_string($token) && preg_match('/^(0|[1-9][0-9]*)$/', $token) === 1;
	}

	private function breakPolicyConflictResponse(): JSONResponse
	{
		return new JSONResponse([
			'success' => false,
			'error' => $this->l10n->t('The break rules were changed in the meantime. Reload the page and save again.'),
			'code' => 'POLICY_CONFLICT',
			'fields' => [\OCA\Arbeitszeitcheck\Support\BreakPolicyResolver::FIELD_DEDUCTION_MODE => 'POLICY_CONFLICT'],
		], Http::STATUS_CONFLICT);
	}

	/**
	 * Validation-phase break-policy preflight for composite endpoint saves.
	 * Runs the same deterministic merge+validate as the locked write path
	 * against a non-locking read of the current document — no writes, no
	 * row seeding, no audit. Returns null when no policy field was
	 * submitted, a JSONResponse on deterministic validation failure, or the
	 * normalized document when valid. The locked write path re-validates
	 * everything at commit time, so a racing concurrent save cannot use
	 * this preflight as a confused deputy.
	 *
	 * @param array<string,mixed> $params
	 * @return array<string,mixed>|JSONResponse|null
	 */
	private function preflightBreakPolicyParams(array $params)
	{
		$resolver = $this->breakPolicyResolver();
		if ($resolver === null) {
			return null;
		}
		if (!$this->hasBreakPolicyWriteParams($params)) {
			return null;
		}
		$merged = $this->mergeValidateBreakPolicy($params, $resolver->orgConfig(), $resolver);
		if ($merged instanceof JSONResponse) {
			return $merged;
		}
		return $merged['normalized'];
	}

	/**
	 * Merge submitted break-policy fields over a current document and run
	 * every deterministic validation / CONFIRM_REQUIRED gate — without any
	 * persistence. Shared by the composite-endpoint validation phase
	 * (preflight) and the locked write path, so an invalid policy can never
	 * slip past preflight and then fail differently under the lock.
	 *
	 * @param array<string,mixed> $params
	 * @param array<string,mixed> $current normalized current policy document
	 * @return array{normalized: array<string,mixed>}|JSONResponse
	 */
	private function mergeValidateBreakPolicy(
		array $params,
		array $current,
		\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver $resolver
	) {

		$decodeList = function (string $key, array $currentList) use ($params): ?array {
			if (!array_key_exists($key, $params)) {
				return $currentList;
			}
			$raw = $params[$key];
			if ($raw === null || $raw === '') {
				return [];
			}
			if (is_string($raw)) {
				$decoded = json_decode($raw, true);
				return is_array($decoded) ? $decoded : null; // null ⇒ shape error
			}
			return is_array($raw) ? $raw : null;
		};

		$shapeError = null;
		$tiers = $decodeList(\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_TIERS, $current['tiers']);
		$windows = $decodeList(\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_WINDOWS, $current['windows']);
		$exemptions = $decodeList(\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_EXEMPTIONS, $current['presence_exemptions']);

		$input = [
			'enforced' => array_key_exists(\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_ENFORCED, $params)
				? $params[\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_ENFORCED]
				: $current['enforced'],
			'min_break_minutes' => array_key_exists(\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_MIN_BREAK, $params)
				? $params[\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_MIN_BREAK]
				: $current['min_break_minutes'],
			'tiers' => $tiers ?? [],
			'windows' => $windows ?? [],
			'presence_exemptions' => $exemptions ?? [],
			// NH-04: org-level default paid-break cap. Absent param ⇒ keep
			// current; '' ⇒ clear; value ⇒ validated by validatePolicy.
			'paid_break_cap_minutes' => array_key_exists(
				\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_PAID_CAP, $params)
				? $params[\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_PAID_CAP]
				: $current['paid_break_cap_minutes'],
			// Deduction mode: absent param ⇒ keep current — a partial write
			// from an older client must never flip the convention silently.
			'deduction_mode' => array_key_exists(
				\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_DEDUCTION_MODE, $params)
				? $params[\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_DEDUCTION_MODE]
				: $current['deduction_mode'],
		];

		$errors = [];
		if ($tiers === null) {
			$errors[\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_TIERS] = 'VALIDATION_SHAPE';
		}
		if ($windows === null) {
			$errors[\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_WINDOWS] = 'VALIDATION_SHAPE';
		}
		if ($exemptions === null) {
			$errors[\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_EXEMPTIONS] = 'VALIDATION_SHAPE';
		}

		$validated = $resolver->validatePolicy($input);
		$errors = array_merge($errors, $validated['errors']);
		if ($errors !== []) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Please review the break policy fields.'),
				'code' => 'VALIDATION',
				'fields' => $errors,
			], Http::STATUS_BAD_REQUEST);
		}

		$normalized = $validated['normalized'];

		// CONFIRM_REQUIRED gate: a fully statutory-shadowed policy silently
		// does nothing — require an explicit confirmation the first time.
		$confirmed = $this->toBool($params['breakPolicyConfirm'] ?? false);
		if (!$confirmed && $normalized['enforced'] && $resolver->policyIneffectiveEverywhere($normalized)) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('The configured break rules never exceed the statutory minimum. They will not change any required break.'),
				'code' => 'CONFIRM_REQUIRED',
				'warnings' => $resolver->policyWarnings($normalized),
				'fields' => [\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_ENFORCED => 'CONFIRM_REQUIRED'],
			], Http::STATUS_BAD_REQUEST);
		}

		// CONFIRM_REQUIRED gate for enabling cap-overhang: the organisation
		// declares that automatically-recorded tail minutes beyond a statutory
		// threshold were not worked. Only the strict→cap transition asks —
		// every other save must not keep nagging (form would dead-lock).
		if (!$confirmed
			&& ($normalized['deduction_mode'] ?? null) === \OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::DEDUCTION_CAP_OVERHANG
			&& ($current['deduction_mode'] ?? null) !== \OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::DEDUCTION_CAP_OVERHANG) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('With cap-overhang, only the minutes beyond a statutory break threshold are recorded as automatic break. You declare that employees were not working during these minutes.'),
				'code' => 'CONFIRM_REQUIRED',
				'warnings' => [
					$this->l10n->t('Cap-overhang changes how automatic breaks are recorded for future entries. Already recorded entries are not changed.'),
				],
				'fields' => [\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::FIELD_DEDUCTION_MODE => 'CONFIRM_REQUIRED'],
			], Http::STATUS_BAD_REQUEST);
		}

		return ['normalized' => $normalized];
	}

	/**
	 * Merge submitted fields over the locked stored document, validate the
	 * result, and persist document + revision + audit row atomically.
	 *
	 * Returns either a JSONResponse (validation / CONFIRM_REQUIRED marker —
	 * nothing written) or ['doc' => array, 'written' => bool].
	 */
	private function persistBreakPolicyLocked(
		array $params,
		\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver $resolver,
		\OCA\ArbeitszeitCheck\Support\BreakPolicyStore $store
	) {
		$store->ensureRowsExist();
		[$rawBase, $oldVersion] = $store->lockAndRead();

		// Optimistic-lock CAS: the form echoes back the revision it rendered
		// (breakPolicyRevision). A missing, malformed, or stale token fails
		// closed; token omission is not a concurrency exemption for a write.
		$baseRevision = $params['breakPolicyRevision'] ?? null;
		if (!$this->isValidIntegerRevisionToken($baseRevision) || (int)$baseRevision !== $oldVersion) {
			return $this->breakPolicyConflictResponse();
		}

		$current = $resolver->policyFromStoredDocument($rawBase);

		$merged = $this->mergeValidateBreakPolicy($params, $current, $resolver);
		if ($merged instanceof JSONResponse) {
			return $merged;
		}
		$normalized = $merged['normalized'];

		$oldJson = (string)json_encode($current, JSON_UNESCAPED_UNICODE);
		$newJson = (string)json_encode($normalized, JSON_UNESCAPED_UNICODE);
		if ($newJson === $oldJson) {
			return ['doc' => $normalized + ['revision' => $oldVersion], 'written' => false];
		}

		$store->write($newJson, $oldVersion + 1);
		$performedBy = $this->getPerformedBy();
		// Inside atomic(): a failing audit insert rolls the policy write
		// back — a policy change that cannot be audited must not take
		// effect silently.
		$this->auditLogMapper->logAction(
			$performedBy,
			'break_policy_updated',
			Constants::AUDIT_ENTITY_BREAK_POLICY,
			null,
			['policy' => $current, 'version' => $oldVersion],
			['policy' => $normalized, 'version' => $oldVersion + 1],
			$performedBy
		);

		$paidCapChanged = ($current['paid_break_cap_minutes'] ?? null) !== ($normalized['paid_break_cap_minutes'] ?? null);
		$recomputeModelIds = [];
		if ($paidCapChanged) {
			// NH-04: the org-cap delta changes the effective cap of every model
			// that inherits it (flag on, no own cap — explicit caps incl. 0 win).
			// Only the target scan runs under the lock; the enqueue itself is
			// deferred to post-commit in persistBreakPolicyFromParams() — a
			// rolled-back policy write must not leave a phantom oc_jobs row
			// OR an orphaned non-transactional enqueue marker that would
			// swallow the next save's recompute.
			foreach ($this->workingTimeModelMapper->findAll() as $wtm) {
				$rules = $resolver->normalizeModelRules($wtm->getBreakRulesArray() ?? []);
				if ($rules['breaks_count_as_work'] === true && $rules['paid_break_cap_minutes'] === null) {
					$recomputeModelIds[] = (int)$wtm->getId();
				}
			}
		}

		return [
			'doc' => $normalized + ['revision' => $oldVersion + 1],
			'written' => true,
			'recompute_model_ids' => $recomputeModelIds,
		];
	}

	private ?\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver $breakPolicyResolver = null;
	private ?\OCA\ArbeitszeitCheck\Support\BreakPolicyStore $breakPolicyStore = null;
	private ?\OCA\ArbeitszeitCheck\Service\TimeZoneService $timeZoneService = null;

	private function breakPolicyResolver(): ?\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver
	{
		if ($this->breakPolicyResolver !== null) {
			return $this->breakPolicyResolver;
		}
		try {
			return $this->breakPolicyResolver = \OCP\Server::get(\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::class);
		} catch (\Throwable) {
			return null;
		}
	}

	private function breakPolicyStore(): \OCA\ArbeitszeitCheck\Support\BreakPolicyStore
	{
		if ($this->breakPolicyStore !== null) {
			return $this->breakPolicyStore;
		}
		return $this->breakPolicyStore = \OCP\Server::get(\OCA\ArbeitszeitCheck\Support\BreakPolicyStore::class);
	}

	/**
	 * Break-policy payload for the admin compliance editor card.
	 */
	private function breakPolicyPayloadForSettings(): array
	{
		$resolver = $this->breakPolicyResolver();
		if ($resolver === null) {
			return [
				'policy' => [
					'version' => 1,
					'enforced' => false,
					'min_break_minutes' => null,
					'tiers' => [],
					'windows' => [],
					'presence_exemptions' => [],
				],
				'revision' => 0,
				'warnings' => [],
				'malformed' => false,
				'storageTimezone' => 'Europe/Berlin',
			];
		}
		try {
			return $resolver->adminPayload();
		} catch (\Throwable) {
			return [
				'policy' => [
					'version' => 1,
					'enforced' => false,
					'min_break_minutes' => null,
					'tiers' => [],
					'windows' => [],
					'presence_exemptions' => [],
				],
				'revision' => 0,
				'warnings' => [],
				'malformed' => false,
				'storageTimezone' => 'Europe/Berlin',
			];
		}
	}

	/**
	 * @param mixed $raw
	 * @return list<string>
	 */
	private function normalizeNotificationRecipients(mixed $raw): array
	{
		$source = [];
		if (is_array($raw)) {
			$source = $raw;
		} elseif (is_string($raw)) {
			$source = explode(',', $raw);
		}

		$unique = [];
		foreach ($source as $entry) {
			$email = strtolower(trim((string)$entry));
			if ($email === '') {
				continue;
			}
			if (mb_strlen($email) > self::MAX_NOTIFICATION_RECIPIENT_LENGTH) {
				continue;
			}
			if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
				continue;
			}
			$unique[$email] = true;
		}

		return array_keys($unique);
	}

	/**
	 * @param mixed $raw
	 * @return list<string>
	 */
	private function collectInvalidNotificationRecipients(mixed $raw): array
	{
		$source = [];
		if (is_array($raw)) {
			$source = $raw;
		} elseif (is_string($raw)) {
			$source = explode(',', $raw);
		}

		$invalid = [];
		foreach ($source as $entry) {
			$email = trim((string)$entry);
			if ($email === '') {
				continue;
			}
			if (mb_strlen($email) > self::MAX_NOTIFICATION_RECIPIENT_LENGTH) {
				$invalid[$email] = true;
				continue;
			}
			if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
				$invalid[$email] = true;
			}
		}

		return array_keys($invalid);
	}

	/**
	 * @param mixed $rawMatrix
	 * @return array<string, array<string, bool>>
	 */
	private function normalizeNotificationMatrix(mixed $rawMatrix): array
	{
		$input = is_array($rawMatrix) ? $rawMatrix : (is_string($rawMatrix) ? json_decode($rawMatrix, true) : []);
		if (!is_array($input)) {
			$input = [];
		}
		// Preserve-on-absent (A-R4/C-R9): custom-type rows hidden in the UI
		// (deactivated) are not resubmitted — they keep their stored flags so
		// a reactivated type regains its matrix config. Unknown codes are
		// dropped fail-closed inside the shared normalizer.
		$stored = json_decode(
			$this->appConfig->getAppValueString(Constants::CONFIG_HR_NOTIFICATION_MATRIX_V1, '[]'),
			true
		);
		return AbsenceTypeCatalog::normalizeEventMatrix(
			$input,
			Constants::HR_NOTIFICATION_EVENTS,
			is_array($stored) ? $stored : null
		);
	}

	/**
	 * @param mixed $rawMatrix
	 * @return array<string, array<string, bool>>
	 */
	private function normalizeOvertimeNotificationMatrix(mixed $rawMatrix): array
	{
		$matrix = [];
		$input = is_array($rawMatrix) ? $rawMatrix : (is_string($rawMatrix) ? json_decode($rawMatrix, true) : []);
		if (!is_array($input)) {
			$input = [];
		}
		foreach (Constants::OVERTIME_DIRECTIONS as $direction) {
			$matrix[$direction] = [];
			$typeInput = (isset($input[$direction]) && is_array($input[$direction])) ? $input[$direction] : [];
			foreach (Constants::OVERTIME_LEVELS as $level) {
				$matrix[$direction][$level] = $this->toBool($typeInput[$level] ?? false);
			}
		}

		return $matrix;
	}

	/**
	 * Half-day opt-in settings (AZC-HALF-DAY-NON-VACATION): the stored
	 * allowlist plus the eligible multiselect options. Shared by every
	 * settings surface so NC-admin form, in-app admin page and the JSON
	 * API can never drift apart (a missing key on one surface silently
	 * resets the flag on save — parity contract).
	 *
	 * @return array{halfDayEnabledTypes: list<string>, halfDayEligibleTypes: array{builtin: list<array{id: string, label: string}>, custom: list<array{id: string, label: string}>}}
	 */
	private function halfDaySettingsPayload(): array
	{
		return [
			'halfDayEnabledTypes' => \OCA\ArbeitszeitCheck\Support\HalfDayTypePolicy::enabledTypesFromRaw(
				$this->appConfig->getAppValueString(
					Constants::CONFIG_HALF_DAY_ENABLED_TYPES
				)
			),
			'halfDayEligibleTypes' => \OCA\ArbeitszeitCheck\Support\HalfDayTypePolicy::adminOptions(
				$this->l10n,
				\OCA\ArbeitszeitCheck\Support\HalfDayTypePolicy::entitlementBoundDaysTypeCodes()
			),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function buildNotificationSettingsPayload(): array
	{
		$enabled = $this->appConfig->getAppValueString(Constants::CONFIG_HR_NOTIFICATIONS_ENABLED, '0') === '1';
		$recipients = $this->normalizeNotificationRecipients(
			$this->appConfig->getAppValueString(Constants::CONFIG_HR_NOTIFICATION_RECIPIENTS, '')
		);
		$requireSubstituteJson = $this->appConfig->getAppValueString('require_substitute_types', '[]');
		$requireSubstituteTypes = json_decode($requireSubstituteJson, true);
		if (!is_array($requireSubstituteTypes)) {
			$requireSubstituteTypes = [];
		}
		$decoded = json_decode(
			$this->appConfig->getAppValueString(Constants::CONFIG_HR_NOTIFICATION_MATRIX_V1, '[]'),
			true
		);
		$overtimeDecoded = json_decode(
			$this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_NOTIFICATION_MATRIX_V1, '[]'),
			true
		);
		$overtimeRecipients = $this->normalizeNotificationRecipients(
			$this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_NOTIFICATION_RECIPIENTS, '')
		);

		return $this->halfDaySettingsPayload() + [
			'enabled' => $enabled,
			'hrNotificationRevision' => $this->hrNotificationSettingsRevision(),
			'overtimeNotificationRevision' => $this->overtimeNotificationSettingsRevision(),
			'generalNotificationRevision' => $this->generalNotificationSettingsRevision(),
			'recipients' => implode(', ', $recipients),
			'matrix' => $this->normalizeNotificationMatrix($decoded),
			'missingClockInRemindersEnabled' => $this->appConfig->getAppValueString('missing_clock_in_reminders_enabled', '1') === '1',
			'vacationCarryoverExpiryMonth' => max(1, min(12, (int)$this->appConfig->getAppValueString(Constants::CONFIG_VACATION_CARRYOVER_EXPIRY_MONTH, '3'))),
			'vacationCarryoverExpiryDay' => max(1, min(31, (int)$this->appConfig->getAppValueString(Constants::CONFIG_VACATION_CARRYOVER_EXPIRY_DAY, '31'))),
			'vacationCarryoverMaxDays' => $this->appConfig->getAppValueString(Constants::CONFIG_VACATION_CARRYOVER_MAX_DAYS, ''),
			'vacationRolloverEnabled' => $this->appConfig->getAppValueString(Constants::CONFIG_VACATION_ROLLOVER_ENABLED, '1') === '1',
			'vacationRolloverIncludeUnusedAnnual' => $this->appConfig->getAppValueString(Constants::CONFIG_VACATION_ROLLOVER_INCLUDE_UNUSED_ANNUAL, '0') === '1',
			'vacationProrationMethod' => VacationProrationService::normalizeMethod(
				$this->appConfig->getAppValueString(Constants::CONFIG_VACATION_PRORATION_METHOD, Constants::DEFAULT_VACATION_PRORATION_METHOD)
			),
			'vacationYearMode' => VacationYearWindowResolver::normalizeMode(
				$this->appConfig->getAppValueString(Constants::CONFIG_VACATION_YEAR_MODE, Constants::DEFAULT_VACATION_YEAR_MODE)
			),
			'vacationYearMissingHireCount' => $this->countUsersMissingEmploymentStart(),
			'employeesAdminUrl' => $this->urlGenerator->linkToRoute('arbeitszeitcheck.admin.users'),
			'vacationUnit' => (string)$this->appConfig->getAppValueString(Constants::CONFIG_VACATION_UNIT, Constants::DEFAULT_VACATION_UNIT) === Constants::VACATION_UNIT_HOURS
				? Constants::VACATION_UNIT_HOURS
				: Constants::VACATION_UNIT_DAYS,
			'vacationHoursPerDay' => (string)$this->appConfig->getAppValueString(
				Constants::CONFIG_VACATION_HOURS_PER_DAY,
				(string)Constants::DEFAULT_VACATION_HOURS_PER_DAY
			),
			'vacationUnitClientConfirmed' => $this->appConfig->getAppValueString(Constants::CONFIG_VACATION_UNIT_CLIENT_CONFIRMED, '0') === '1',
			'requireSubstituteTypes' => $requireSubstituteTypes,
			'sendIcalApprovedAbsences' => $this->appConfig->getAppValueString('send_ical_approved_absences', '1') === '1',
			'sendIcalToSubstitute' => $this->appConfig->getAppValueString('send_ical_to_substitute', '0') === '1',
			'sendIcalToManagers' => $this->appConfig->getAppValueString('send_ical_to_managers', '0') === '1',
			'sendEmailSubstitutionRequest' => $this->appConfig->getAppValueString('send_email_substitution_request', '1') === '1',
			'sendEmailSubstituteApprovedToEmployee' => $this->appConfig->getAppValueString('send_email_substitute_approved_to_employee', '1') === '1',
			'sendEmailSubstituteApprovedToManager' => $this->appConfig->getAppValueString('send_email_substitute_approved_to_manager', '1') === '1',
			'managerPendingEmailAbsences' => $this->appConfig->getAppValueString(Constants::CONFIG_MANAGER_PENDING_EMAIL_ABSENCES, '1') === '1',
			'managerPendingEmailManualEntries' => $this->appConfig->getAppValueString(Constants::CONFIG_MANAGER_PENDING_EMAIL_MANUAL_ENTRIES, '1') === '1',
			'managerPendingEmailCorrections' => $this->appConfig->getAppValueString(Constants::CONFIG_MANAGER_PENDING_EMAIL_CORRECTIONS, '1') === '1',
			'managerPendingEmailMode' => $this->appConfig->getAppValueString(Constants::CONFIG_MANAGER_PENDING_EMAIL_MODE, Constants::MANAGER_PENDING_EMAIL_MODE_IMMEDIATE) === Constants::MANAGER_PENDING_EMAIL_MODE_DIGEST
				? Constants::MANAGER_PENDING_EMAIL_MODE_DIGEST
				: Constants::MANAGER_PENDING_EMAIL_MODE_IMMEDIATE,
			'overtimeTrafficLightEnabled' => $this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_TRAFFIC_LIGHT_ENABLED, '0') === '1',
			'overtimeRecipients' => implode(', ', $overtimeRecipients),
			'overtimeMatrix' => $this->normalizeOvertimeNotificationMatrix($overtimeDecoded),
			'overtimeYellowOver' => (float)$this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_THRESHOLD_YELLOW_OVER, '5'),
			'overtimeRedOver' => (float)$this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_THRESHOLD_RED_OVER, '15'),
			'overtimeYellowUnder' => (float)$this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_THRESHOLD_YELLOW_UNDER, '5'),
			'overtimeRedUnder' => (float)$this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_THRESHOLD_RED_UNDER, '15'),
			'overtimeBankEnabled' => $this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_BANK_ENABLED, '0') === '1',
			'overtimeBankMaxHours' => (float)$this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_BANK_MAX_HOURS, '100'),
			'overtimeBankYellowPercent' => (int)$this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_BANK_YELLOW_PERCENT, '80'),
			'overtimeBankRedPercent' => (int)$this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_BANK_RED_PERCENT, '95'),
			'overtimePayoutNotifyInApp' => $this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_PAYOUT_NOTIFY_IN_APP, '1') === '1',
			'overtimePayoutNotifyEmail' => $this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_PAYOUT_NOTIFY_EMAIL, '1') === '1',
			'overtimeBlockMonthClosurePendingPayout' => $this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_BLOCK_MONTH_CLOSURE_PENDING_PAYOUT, '0') === '1',
			'paidAbsencePlannedHoursCreditEnabled' => $this->appConfig->getAppValueString(
				Constants::CONFIG_PAID_ABSENCE_PLANNED_HOURS_CREDIT,
				Constants::CONFIG_PAID_ABSENCE_PLANNED_HOURS_CREDIT_DEFAULT
			) === '1',
			'leaveSollEffectsEnabled' => $this->appConfig->getAppValueString(
				Constants::CONFIG_LEAVE_SOLL_EFFECTS,
				Constants::CONFIG_LEAVE_SOLL_EFFECTS_DEFAULT
			) === '1',
			'assignmentsGapPolicy' => $this->assignmentsGapPolicy(),
			'workforcePolicy' => $this->workforcePolicyPayload(),
			'premiumSurchargesEnabled' => $this->appConfig->getAppValueString(Constants::CONFIG_PREMIUM_SURCHARGES_ENABLED, '0') === '1',
			'premiumPolicy' => $this->decodePremiumPolicyForAdmin(),
			'premiumPolicyVersion' => (int)$this->appConfig->getAppValueString(Constants::CONFIG_PREMIUM_POLICY_VERSION, '0'),
			'datevLohnartPremiumMap' => \OCA\ArbeitszeitCheck\Support\DatevPremiumLohnartMap::fromJson(
				$this->appConfig->getAppValueString(Constants::CONFIG_DATEV_LOHNART_PREMIUM_MAP, '')
			),
		];
	}

	/**
	 * Optimistic-lock revision of the stored HR notification document
	 * (enabled + recipients + matrix), hashed over the RAW stored strings
	 * so page render and write boundary see byte-identical input. The form
	 * echoes it back as `hrNotificationRevision`; a stale echo → 409.
	 */
	private function hrNotificationSettingsRevision(): string
	{
		return substr(hash('sha256',
			$this->appConfig->getAppValueString(Constants::CONFIG_HR_NOTIFICATIONS_ENABLED, '0')
			. '|' . $this->appConfig->getAppValueString(Constants::CONFIG_HR_NOTIFICATION_RECIPIENTS, '')
			. '|' . $this->appConfig->getAppValueString(Constants::CONFIG_HR_NOTIFICATION_MATRIX_V1, '[]')
		), 0, 16);
	}

	/**
	 * Optimistic-lock revision of the stored balance-traffic-light
	 * document (enabled + recipients + matrix + four thresholds), hashed
	 * over the RAW stored strings. Echoed back as
	 * `overtimeNotificationRevision`; a stale echo → 409.
	 */
	private function overtimeNotificationSettingsRevision(): string
	{
		return substr(hash('sha256',
			$this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_TRAFFIC_LIGHT_ENABLED, '0')
			. '|' . $this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_NOTIFICATION_RECIPIENTS, '')
			. '|' . $this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_NOTIFICATION_MATRIX_V1, '[]')
			. '|' . $this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_THRESHOLD_YELLOW_OVER, '5')
			. '|' . $this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_THRESHOLD_RED_OVER, '15')
			. '|' . $this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_THRESHOLD_YELLOW_UNDER, '5')
			. '|' . $this->appConfig->getAppValueString(Constants::CONFIG_OVERTIME_THRESHOLD_RED_UNDER, '15')
		), 0, 16);
	}

	/**
	 * Optimistic-lock revision covering every remaining appConfig key the
	 * notification settings endpoint persists (bank, payout flags,
	 * paid-absence/leave-soll, gap policy, DATEV premium map, e-mail/iCal
	 * toggles, manager-pending, vacation carryover/rollover/proration,
	 * year mode, premium-surcharge flag) — hashed over the RAW stored
	 * `key=value` pairs so page render and write boundary see
	 * byte-identical input. Excluded on purpose: premium policy JSON +
	 * version (own lock + CAS), workforce policy (service CAS).
	 */
	private function generalNotificationSettingsRevision(): string
	{
		$keys = [
			Constants::CONFIG_ASSIGNMENTS_GAP_POLICY,
			Constants::CONFIG_DATEV_LOHNART_PREMIUM_MAP,
			Constants::CONFIG_LEAVE_SOLL_EFFECTS,
			Constants::CONFIG_MANAGER_PENDING_EMAIL_ABSENCES,
			Constants::CONFIG_MANAGER_PENDING_EMAIL_CORRECTIONS,
			Constants::CONFIG_MANAGER_PENDING_EMAIL_MANUAL_ENTRIES,
			Constants::CONFIG_MANAGER_PENDING_EMAIL_MODE,
			Constants::CONFIG_OVERTIME_BANK_ENABLED,
			Constants::CONFIG_OVERTIME_BANK_MAX_HOURS,
			Constants::CONFIG_OVERTIME_BANK_RED_PERCENT,
			Constants::CONFIG_OVERTIME_BANK_YELLOW_PERCENT,
			Constants::CONFIG_OVERTIME_BLOCK_MONTH_CLOSURE_PENDING_PAYOUT,
			Constants::CONFIG_OVERTIME_PAYOUT_NOTIFY_EMAIL,
			Constants::CONFIG_OVERTIME_PAYOUT_NOTIFY_IN_APP,
			Constants::CONFIG_PAID_ABSENCE_PLANNED_HOURS_CREDIT,
			Constants::CONFIG_PREMIUM_SURCHARGES_ENABLED,
			Constants::CONFIG_VACATION_CARRYOVER_EXPIRY_DAY,
			Constants::CONFIG_VACATION_CARRYOVER_EXPIRY_MONTH,
			Constants::CONFIG_VACATION_CARRYOVER_MAX_DAYS,
			Constants::CONFIG_VACATION_PRORATION_METHOD,
			Constants::CONFIG_VACATION_ROLLOVER_ENABLED,
			Constants::CONFIG_VACATION_ROLLOVER_INCLUDE_UNUSED_ANNUAL,
			Constants::CONFIG_VACATION_YEAR_MODE,
			'missing_clock_in_reminders_enabled',
			'send_email_substitute_approved_to_employee',
			'send_email_substitute_approved_to_manager',
			'send_email_substitution_request',
			'send_ical_approved_absences',
			'send_ical_to_managers',
			'send_ical_to_substitute',
		];
		sort($keys);
		$doc = '';
		foreach ($keys as $k) {
			$doc .= $k . '=' . $this->appConfig->getAppValueString($k, '') . "\x00";
		}
		return substr(hash('sha256', $doc), 0, 16);
	}

	/**
	 * How many enabled, access-group-allowed users lack employment_start (Bachus A4).
	 */
	private function countUsersMissingEmploymentStart(): int
	{
		$count = 0;
		$this->userManager->callForAllUsers(function (IUser $user) use (&$count): void {
			if ($user->isEnabled() !== true) {
				return;
			}
			$uid = $user->getUID();
			if (!$this->permissionService->isUserAllowedByAccessGroups($uid)) {
				return;
			}
			if ($this->userEmploymentSettingsService->getEmploymentStart($uid) === null) {
				$count++;
			}
		});

		return $count;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function decodePremiumPolicyForAdmin(): array
	{
		$raw = $this->appConfig->getAppValueString(Constants::CONFIG_PREMIUM_POLICY_JSON, '');
		if ($raw === '') {
			return \OCA\ArbeitszeitCheck\Support\PremiumPolicy::atStarterPreset();
		}
		try {
			$decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return \OCA\ArbeitszeitCheck\Support\PremiumPolicy::atStarterPreset();
		}
		if (!is_array($decoded)) {
			return \OCA\ArbeitszeitCheck\Support\PremiumPolicy::atStarterPreset();
		}
		$policy = \OCA\ArbeitszeitCheck\Support\PremiumPolicy::tryFromArray($decoded);

		return $policy !== null ? $policy->toArray() : \OCA\ArbeitszeitCheck\Support\PremiumPolicy::atStarterPreset();
	}

	/**
	 * @return list<array{key: string, label: string}>
	 */
	private function getNotificationAbsenceTypes(): array
	{
		$out = [];
		foreach (AbsenceTypeCatalog::labels($this->l10n) as $key => $label) {
			$isCustom = AbsenceTypeCatalog::isCustom($key);
			// A-R1/A-R4: the matrix renders one row per *active* custom type;
			// deactivated rows stay stored but are hidden (reversible switch).
			if ($isCustom && !AbsenceTypeCatalog::isCreatable($key)) {
				continue;
			}
			$out[] = ['key' => $key, 'label' => $label, 'custom' => $isCustom];
		}
		return $out;
	}

	/**
	 * @return list<array{key: string, label: string}>
	 */
	private function getNotificationEventTypes(): array
	{
		return [
			['key' => 'request_created', 'label' => $this->l10n->t('Request created')],
			['key' => 'substitute_approved', 'label' => $this->l10n->t('Substitute approved')],
			['key' => 'substitute_declined', 'label' => $this->l10n->t('Substitute declined')],
			['key' => 'manager_approved', 'label' => $this->l10n->t('Manager approved')],
			['key' => 'manager_rejected', 'label' => $this->l10n->t('Manager rejected')],
			['key' => 'employee_cancelled', 'label' => $this->l10n->t('Employee cancelled')],
			['key' => 'employee_shortened', 'label' => $this->l10n->t('Employee shortened')],
			['key' => 'manager_cancelled', 'label' => $this->l10n->t('Manager cancelled')],
		];
	}

	/**
	 * @return list<string>
	 */
	private function getConfiguredAppAdminUserIds(): array
	{
		$raw = $this->appConfig->getAppValueString(Constants::CONFIG_APP_ADMIN_USER_IDS, '[]');
		$decoded = json_decode($raw, true);
		if (!is_array($decoded)) {
			return [];
		}

		return $this->normalizeAppAdminUserIds($decoded);
	}

	/**
	 * @param array<mixed> $userIds
	 * @return list<string>
	 */
	private function normalizeAppAdminUserIds(array $userIds): array
	{
		$unique = [];
		foreach ($userIds as $userId) {
			$candidate = trim((string)$userId);
			if ($candidate === '' || isset($unique[$candidate]) || strlen($candidate) > 64) {
				continue;
			}
			$user = $this->userManager->get($candidate);
			if ($user === null || !$user->isEnabled()) {
				continue;
			}
			$unique[$candidate] = true;
		}

		return array_keys($unique);
	}

	/**
	 * @param array<mixed> $groupIds
	 * @return list<string>
	 */
	private function normalizeExistingGroupIds(array $groupIds): array
	{
		$unique = [];
		foreach ($groupIds as $groupId) {
			$candidate = trim((string)$groupId);
			if ($candidate === '' || isset($unique[$candidate])) {
				continue;
			}
			if ($this->groupManager->get($candidate) === null) {
				continue;
			}
			$unique[$candidate] = true;
		}

		return array_keys($unique);
	}

	/**
	 * @return list<array{id: string, displayName: string}>
	 */
	private function getAvailableGroupsForAccessControl(): array
	{
		$out = [];
		try {
			$groups = $this->groupManager->search('');
			foreach ($groups as $group) {
				$gid = (string)$group->getGID();
				if ($gid === '') {
					continue;
				}
				$displayName = trim((string)$group->getDisplayName());
				$out[] = [
					'id' => $gid,
					'displayName' => $displayName !== '' ? $displayName : $gid,
				];
			}
		} catch (\Throwable) {
			return [];
		}

		usort($out, static function (array $a, array $b): int {
			return strcasecmp($a['displayName'], $b['displayName']);
		});
		return $out;
	}

	/**
	 * Dedicated + Nextcloud admins for the App Admin picker (portfolio §2.1).
	 *
	 * @return list<array{id: string, displayName: string}>
	 */
	private function getAvailableAppAdminsForAccessControl(): array
	{
		$byId = [];
		foreach ($this->getConfiguredAppAdminUserIds() as $userId) {
			$user = $this->userManager->get($userId);
			$displayName = $user !== null ? trim((string)$user->getDisplayName()) : '';
			$byId[$userId] = [
				'id' => $userId,
				'displayName' => $displayName !== '' ? $displayName : $userId,
			];
		}
		$adminGroup = $this->groupManager->get('admin');
		if ($adminGroup !== null) {
			foreach ($adminGroup->getUsers() as $adminUser) {
				$userId = trim((string)$adminUser->getUID());
				if ($userId === '' || isset($byId[$userId])) {
					continue;
				}
				$displayName = trim((string)$adminUser->getDisplayName());
				$byId[$userId] = [
					'id' => $userId,
					'displayName' => $displayName !== '' ? $displayName : $userId,
				];
			}
		}

		$out = array_values($byId);
		usort($out, static fn (array $a, array $b): int => strcasecmp($a['displayName'], $b['displayName']));
		return $out;
	}

	/**
	 * Currently allow-listed users for the access-door picker.
	 *
	 * @return list<array{id: string, displayName: string}>
	 */
	private function getAvailableAccessUsersForAccessControl(): array
	{
		$byId = [];
		foreach ($this->getConfiguredAccessAllowedUserIds() as $userId) {
			$user = $this->userManager->get($userId);
			$displayName = $user !== null ? trim((string)$user->getDisplayName()) : '';
			$byId[$userId] = [
				'id' => $userId,
				'displayName' => $displayName !== '' ? $displayName : $userId,
			];
		}
		$out = array_values($byId);
		usort($out, static fn (array $a, array $b): int => strcasecmp($a['displayName'], $b['displayName']));
		return $out;
	}


	/**
	 * Get admin dashboard statistics (admin-only by default)
	 *
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getStatistics(): JSONResponse
	{
		try {
			// Get total users count
			$totalUsers = $this->userManager->countUsersTotal(0, false);
			if ($totalUsers === false) {
				$totalUsers = 0;
			}

			// Get active users today (users with time entries today)
			$today = $this->timeZoneService()->nowInStorage();
			$activeUsersToday = $this->timeEntryMapper->countDistinctUsersByDate($today);

			// Get system compliance status (unresolved violations count)
			$unresolvedCount = $this->violationMapper->count(['resolved' => false]);

			// Calculate compliance percentage (users with no unresolved violations)
			// Use findUnresolved to get distinct users with violations (limited to avoid memory issues)
			// For large installations, we'll use a more efficient approach
			$unresolvedViolations = $this->violationMapper->findUnresolved(1000); // Limit to 1000 for performance
			$usersWithViolations = [];
			foreach ($unresolvedViolations as $violation) {
				$userId = $violation->getUserId();
				if (!isset($usersWithViolations[$userId])) {
					$usersWithViolations[$userId] = true;
				}
			}
			$usersWithViolationsCount = count($usersWithViolations);
			// If we hit the limit, estimate that there might be more users with violations
			// For accuracy, we'd need to query distinct user_ids, but this is a reasonable approximation
			$compliantUsers = max(0, $totalUsers - $usersWithViolationsCount);
			$compliancePercentage = $totalUsers > 0 ? round(($compliantUsers / $totalUsers) * 100, 1) : 100.0;

			$withOvertimeTracking = $this->userOvertimeSettingsService->countUsersWithTrackingFrom();
			$withoutOvertimeTracking = max(0, $totalUsers - $withOvertimeTracking);

			return new JSONResponse([
				'success' => true,
				'statistics' => [
					'total_users' => $totalUsers,
					'active_users_today' => $activeUsersToday,
					'unresolved_violations' => $unresolvedCount,
					'compliance_percentage' => $compliancePercentage,
					'compliant_users' => $compliantUsers,
					'split_review_entries' => $this->timeEntryMapper->countSplitReviewStateEntries(),
					'overtime_tracking' => [
						'users_with_tracking_from' => $withOvertimeTracking,
						'users_without_tracking_from' => $withoutOvertimeTracking,
						'show_onboarding_hint' => $totalUsers > 0 && $withoutOvertimeTracking > 0,
					],
				]
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::getStatistics failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Lightweight employee list for admin dashboard drill-down modals.
	 *
	 * Performance considerations:
	 * - Time-entry and overtime-setting lookups are resolved through bulk-built
	 *   in-memory hash maps to avoid N+1 round-trips even on installs with
	 *   thousands of users.
	 * - The number of candidate users scanned is hard-capped at
	 *   {@see self::DASHBOARD_EMPLOYEES_MAX_SCAN} so this endpoint never
	 *   degrades into an unbounded query for very large directories. Clients
	 *   are expected to narrow further via the `search` parameter when the
	 *   `truncated` flag in the response is set.
	 *
	 * Security:
	 * - App-admin only (`#[NoAdminRequired]` + AppAdminMiddleware).
	 * - `#[NoCSRFRequired]` is set because this is a GET endpoint used both by
	 *   the modal (AJAX with auth cookie) and the CSV download (top-level
	 *   navigation), neither of which can attach a CSRF token portably.
	 * - The CSV output is hardened against formula injection
	 *   ({@see self::sanitizeCsvCellValue()}); display names and emails are
	 *   user-controlled in Nextcloud.
	 *
	 * @param string $filter `all` (default) or `active_today`
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getDashboardEmployees(
		string $filter = 'all',
		?string $search = null,
		?int $limit = 100,
		?int $offset = 0,
		?string $format = null,
	): JSONResponse|DataDownloadResponse {
		try {
			$filter = strtolower(trim($filter));
			if (!in_array($filter, ['all', 'active_today'], true)) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Invalid filter.'),
				], Http::STATUS_BAD_REQUEST);
			}

			$format = $format !== null ? strtolower(trim($format)) : null;
			if ($format !== null && !in_array($format, ['', 'csv'], true)) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Invalid export format.'),
				], Http::STATUS_BAD_REQUEST);
			}

			$normalizedLimit = max(1, min((int)($limit ?? 100), Constants::MAX_LIST_LIMIT));
			$normalizedOffset = max(0, (int)($offset ?? 0));
			$search = $search !== null ? trim($search) : '';
			if (mb_strlen($search) > self::DASHBOARD_EMPLOYEES_MAX_SEARCH_LENGTH) {
				$search = mb_substr($search, 0, self::DASHBOARD_EMPLOYEES_MAX_SEARCH_LENGTH);
			}

			$today = $this->timeZoneService()->nowInStorage();
			$today->setTime(0, 0, 0);
			$activeTodayIds = $this->timeEntryMapper->findDistinctUserIdsByDate($today);
			$activeTodayLookup = array_fill_keys($activeTodayIds, true);
			$trackingFromLookup = array_fill_keys(
				$this->userOvertimeSettingsService->listUserIdsWithTrackingFrom(),
				true
			);

			$scanCap = self::DASHBOARD_EMPLOYEES_MAX_SCAN;
			if ($search !== '') {
				// Match by user id OR display name (issue #14) before the
				// in-PHP filter/sort/paginate below.
				$candidateUsers = UserDirectorySearch::mergeUnique(
					$this->userManager->search($search, $scanCap + 1, 0),
					$this->userManager->searchDisplayName($search, $scanCap + 1, 0),
				);
			} else {
				$candidateUsers = $this->userManager->search($search, $scanCap + 1, 0);
			}
			$truncated = count($candidateUsers) > $scanCap;
			if ($truncated) {
				$candidateUsers = array_slice($candidateUsers, 0, $scanCap);
			}

			$rows = [];
			foreach ($candidateUsers as $user) {
				$userId = (string)$user->getUID();
				$isActiveToday = isset($activeTodayLookup[$userId]);
				if ($filter === 'active_today' && !$isActiveToday) {
					continue;
				}
				$rows[] = [
					'userId' => $userId,
					'displayName' => (string)$user->getDisplayName(),
					'email' => $user->getEMailAddress() ?? '',
					'enabled' => $user->isEnabled(),
					'hasTimeEntriesToday' => $isActiveToday,
					'hasOvertimeTrackingFrom' => isset($trackingFromLookup[$userId]),
				];
			}

			usort($rows, static function (array $a, array $b): int {
				$displayNameComparison = strcasecmp((string)$a['displayName'], (string)$b['displayName']);
				if ($displayNameComparison !== 0) {
					return $displayNameComparison;
				}
				// Secondary key keeps pagination deterministic for duplicate names.
				return strcmp((string)$a['userId'], (string)$b['userId']);
			});

			$total = count($rows);
			$page = array_slice($rows, $normalizedOffset, $normalizedLimit);

			if ($format === 'csv') {
				$exportRows = array_map(static function (array $row): array {
					return [
						'user_id' => self::sanitizeCsvCellValue((string)$row['userId']),
						'display_name' => self::sanitizeCsvCellValue((string)$row['displayName']),
						'email' => self::sanitizeCsvCellValue((string)$row['email']),
						'enabled' => $row['enabled'] ? 'yes' : 'no',
						'active_today' => $row['hasTimeEntriesToday'] ? 'yes' : 'no',
						'overtime_tracking_from_set' => $row['hasOvertimeTrackingFrom'] ? 'yes' : 'no',
					];
				}, $rows);

				$filename = 'employees-' . $filter . '-' . date('Y-m-d') . '.csv';
				return $this->exportAsCsv($exportRows, $filename);
			}

			return new JSONResponse([
				'success' => true,
				'filter' => $filter,
				'employees' => $page,
				'total' => $total,
				'limit' => $normalizedLimit,
				'offset' => $normalizedOffset,
				'truncated' => $truncated,
				'scan_cap' => $scanCap,
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error(
				'Error in AdminController::getDashboardEmployees: ' . $e->getMessage(),
				['exception' => $e]
			);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Mitigate CSV-formula injection for downstream spreadsheet consumers.
	 *
	 * Excel / LibreOffice interpret cells starting with `=`, `+`, `-`, `@`,
	 * or control characters as formulas. Some clients also ignore leading
	 * whitespace before formula markers. Prefixing such values with a single
	 * quote neutralises them without changing the visible text once imported.
	 */
	private static function sanitizeCsvCellValue(string $value): string
	{
		if ($value === '') {
			return $value;
		}
		if (preg_match('/^[\x00-\x20]*[=+\-@]/u', $value) === 1) {
			return "'" . $value;
		}
		$first = $value[0];
		if ($first === "\t" || $first === "\r" || $first === "\n") {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * Optional employee-list query token. Arrays and other non-strings are rejected
	 * so a crafted `model[]` cannot skip validation.
	 */
	private function readEmployeeListToken(string $key): ?string
	{
		$raw = $this->request->getParam($key);
		if ($raw === null || $raw === '') {
			return null;
		}
		if (!is_string($raw)) {
			throw new InvalidEmployeeListFilterException(
				$this->l10n->t('Invalid employee list filter.')
			);
		}
		return $raw;
	}

	/**
	 * Get list of all users with their working time models
	 *
	 * @param string|null $search Search query
	 * @param int|null $limit
	 * @param int|null $offset
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	public function getUsers(?string $search = null, ?int $limit = 50, ?int $offset = 0): JSONResponse
	{
		try {
			$pickerMode = $this->request->getParam('picker') === '1'
				|| $this->request->getParam('picker') === 'true';
			if ($pickerMode) {
				return $this->getUsersForPicker($search, $limit);
			}

			$activeTodayOnly = $this->request->getParam('active_today') === '1'
				|| $this->request->getParam('active_today') === 'true';

			$normalizedLimit = max(1, min((int)($limit ?? 50), Constants::MAX_LIST_LIMIT));
			$normalizedOffset = max(0, (int)($offset ?? 0));
			$searchTerm = $search !== null ? trim($search) : '';
			if (mb_strlen($searchTerm) > self::DASHBOARD_EMPLOYEES_MAX_SEARCH_LENGTH) {
				$searchTerm = mb_substr($searchTerm, 0, self::DASHBOARD_EMPLOYEES_MAX_SEARCH_LENGTH);
			}

			$filterParam = $this->request->getParam('filter');
			$filterRaw = is_string($filterParam) && trim($filterParam) !== '' ? trim($filterParam) : null;

			$listResult = $this->adminEmployeeDirectoryService->listUsers(
				$filterRaw,
				$searchTerm,
				$normalizedLimit,
				$normalizedOffset,
				$activeTodayOnly,
				$this->readEmployeeListToken('model'),
				$this->readEmployeeListToken('status'),
			);

			$usersData = [];
			foreach ($listResult['users'] as $user) {
				try {
					$usersData[] = $this->buildAdminUserApiPayload($user);
				} catch (\Throwable $e) {
					\OCP\Log\logger('arbeitszeitcheck')->error('Error building admin user payload: ' . $e->getMessage(), [
						'exception' => $e,
					]);
				}
			}

			$response = [
				'success' => true,
				'users' => $usersData,
				'total' => $listResult['total'],
				'limit' => $listResult['limit'],
				'offset' => $listResult['offset'],
				'truncated' => $listResult['truncated'],
				'filter' => $listResult['filter'],
				'defaultFilter' => $listResult['defaultFilter'],
				'activeToday' => $listResult['activeToday'],
				'model' => $listResult['model'],
				'status' => $listResult['status'],
			];
			if ($listResult['directoryTotal'] !== null) {
				$response['directoryTotal'] = $listResult['directoryTotal'];
			}
			if ($listResult['hiddenCount'] !== null) {
				$response['hiddenCount'] = $listResult['hiddenCount'];
			}

			return new JSONResponse($response);
		} catch (InvalidEmployeeListFilterException $e) {
			return new JSONResponse([
				'success' => false,
				'code' => InvalidEmployeeListFilterException::CODE,
				'error' => $this->l10n->t($e->getMessage()),
			], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in AdminController::getUsers: ' . $e->getMessage(), [
				'exception' => $e,
			]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Lightweight user list for combobox pickers (teams, filters, etc.).
	 *
	 * Triggered via {@see getUsers()} when query param {@code picker=1} is set.
	 * Does not load vacation entitlements or working-time-model joins per user.
	 *
	 * @param string|null $search
	 * @param int|null $limit
	 */
	private function getUsersForPicker(?string $search, ?int $limit): JSONResponse
	{
		// Prefer explicit method arg, then `search`, then legacy `q` (license/kiosk-style clients).
		$searchTerm = PeopleSearchQuery::clamp(
			PeopleSearchQuery::fromRequest($this->request, $search),
			self::DASHBOARD_EMPLOYEES_MAX_SEARCH_LENGTH
		);

		$requestLimit = $this->request->getParam('limit');
		$normalizedLimit = max(1, min((int)($requestLimit ?? $limit ?? 20), Constants::PICKER_MAX_RESULTS));

		if (mb_strlen($searchTerm) < Constants::PICKER_MIN_SEARCH_LENGTH) {
			return new JSONResponse([
				'success' => true,
				'users' => [],
				'picker' => true,
				'limit' => $normalizedLimit,
				'requiresMinSearch' => Constants::PICKER_MIN_SEARCH_LENGTH,
			]);
		}

		// People already assigned (members/managers of this team) are excluded
		// server-side so a heavily-staffed unit cannot fill the whole capped
		// page with already-assigned people and hide everyone still available.
		$excludeUserIds = $this->readExcludeUserIdsParam();

		// Match by user id OR display name (issue #14): admins search by name,
		// but many instances key accounts by email/UUID/employee number.
		$result = UserDirectorySearch::searchByIdOrName(
			$this->userManager,
			$searchTerm,
			$normalizedLimit,
			0,
			true,
			$excludeUserIds,
		);

		$usersData = array_map(static function (IUser $user): array {
			return [
				'userId' => (string)$user->getUID(),
				'displayName' => (string)$user->getDisplayName(),
			];
		}, $result['users']);

		return new JSONResponse([
			'success' => true,
			'users' => $usersData,
			'picker' => true,
			'limit' => $normalizedLimit,
			'truncated' => $result['truncated'],
		]);
	}

	/**
	 * Read the optional `exclude`/`exclude[]` query parameter for people
	 * pickers (already-assigned user ids). Bounded to keep the request safe.
	 *
	 * @return list<string>
	 */
	private function readExcludeUserIdsParam(): array
	{
		$raw = $this->request->getParam('exclude');
		if ($raw === null || $raw === '') {
			return [];
		}
		if (is_string($raw)) {
			$raw = [$raw];
		}
		if (!is_array($raw)) {
			return [];
		}
		$ids = [];
		foreach ($raw as $value) {
			$id = trim((string)$value);
			if ($id !== '') {
				$ids[$id] = true;
			}
			if (count($ids) >= Constants::MAX_LIST_LIMIT) {
				break;
			}
		}
		return array_keys($ids);
	}

	/**
	 * Get user details including working time model
	 *
	 * @param string $userId
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	public function getUser(string $userId): JSONResponse
	{
		try {
			$user = $this->userManager->get($userId);
			if (!$user) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('User not found')
				], Http::STATUS_NOT_FOUND);
			}

			// Resolve the assignment the edit dialog will edit in place. This
			// matches AdminUserProfileUpdateService so a future-dated or ended
			// assignment is shown (and updated), instead of appearing empty and
			// then being duplicated on save.
			$currentModel = $this->userWorkingTimeModelMapper->findEditableByUser($userId);

			// Get working time model details if assigned
			$workingTimeModel = null;
			if ($currentModel) {
				try {
					$workingTimeModel = $this->workingTimeModelMapper->find($currentModel->getWorkingTimeModelId());
				} catch (\Throwable $e) {
					// Model might have been deleted
				}
			}

			// Get all available working time models
			$allModels = $this->workingTimeModelMapper->findAll();

			// Resolve holiday region for this user: per-user setting falls back
			// to the country-aware organisation default (never hardcode NW —
			// AT/CH instances must surface AT-W / CH-ZH when config is empty).
			$defaultState = $this->getConfiguredDefaultRegion();
			$userGermanState = $this->userSettingsMapper->getStringSetting($userId, 'german_state', $defaultState);
			$userLaborLawCountry = $this->userSettingsMapper->getStringSetting(
				$userId,
				LaborLawProfileFactory::USER_SETTING_LABOR_LAW_COUNTRY,
				''
			);
			$userWorkLocationDefault = $this->userSettingsMapper->getStringSetting(
				$userId,
				Constants::SETTING_WORK_LOCATION_DEFAULT,
				''
			);

			$startDate = $currentModel ? $currentModel->getStartDate() : null;
			$endDate = $currentModel ? $currentModel->getEndDate() : null;
			$currentYear = (int)date('Y');
			$carryoverYear = $this->resolveAdminBalanceYearParam('carryoverYear');
			$overtimeOpeningYear = $this->resolveAdminBalanceYearParam('overtimeOpeningBalanceYear');
			if ($carryoverYear === null) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Invalid year for vacation carryover'),
				], Http::STATUS_BAD_REQUEST);
			}
			if ($overtimeOpeningYear === null) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Opening balance year must be between 2000 and 2100'),
				], Http::STATUS_BAD_REQUEST);
			}
			$policy = $this->findVacationPolicyForAdminEdit($userId, $startDate);
			// Entitlement preview is optional enrichment for the edit dialog:
			// a broken policy reference (e.g. a deleted tariff rule set — the
			// table carries no FK) must degrade to an explicit `unavailable`
			// payload instead of taking down the whole employee editor.
			try {
				$entitlementPreview = $this->vacationEntitlementEngine->computeForDate($userId, new \DateTimeImmutable('today'));
				$entitlementFullDays = round((float)$entitlementPreview['days'], 2);
				$entitlementProration = $this->vacationProrationService->prorateForYear($userId, $currentYear, $entitlementFullDays);
				$entitlementPreviewPayload = [
					'days' => (float)$entitlementProration['days'],
					'fullYearDays' => $entitlementFullDays,
					'prorated' => (bool)$entitlementProration['prorated'],
					'prorationMethod' => $entitlementProration['method'],
					'monthsCovered' => $entitlementProration['months_covered'],
					'employedInYear' => (bool)($entitlementProration['employed_in_year'] ?? true),
					'source' => $entitlementPreview['source'],
					'ruleSetId' => $entitlementPreview['ruleSetId'],
					'calculationTrace' => $entitlementPreview['trace'],
					'prorationTrace' => $entitlementProration,
				];
			} catch (\Throwable $e) {
				\OCP\Log\logger('arbeitszeitcheck')->error(
					'AdminController::getUser entitlement preview failed for user ' . $userId . ': ' . $e->getMessage(),
					['exception' => $e]
				);
				$entitlementPreviewPayload = ['unavailable' => true];
			}

			return new JSONResponse([
				'success' => true,
				'user' => [
					'userId' => $userId,
					'displayName' => $user->getDisplayName(),
					'email' => $user->getEMailAddress(),
					'enabled' => $user->isEnabled(),
					'vacationCarryoverDays' => $this->presentAdminVacationDays(
						(float)$this->vacationYearBalanceMapper->getCarryoverDays($userId, $carryoverYear)
					),
					'vacationCarryoverYear' => $carryoverYear,
					'overtimeTrackingFrom' => $this->userOvertimeSettingsService->getTrackingFrom($userId)?->format('Y-m-d'),
					'overtimeOpeningBalanceHours' => $this->userOvertimeSettingsService->getOpeningBalanceHours($userId, $overtimeOpeningYear),
					'overtimeOpeningBalanceYear' => $overtimeOpeningYear,
					'employmentStart' => $this->userEmploymentSettingsService->getEmploymentStart($userId)?->format('Y-m-d'),
					'employmentEnd' => $this->userEmploymentSettingsService->getEmploymentEnd($userId)?->format('Y-m-d'),
					'datevPersonalnummer' => $this->config !== null
						? (string)$this->config->getUserValue(
							$userId,
							'arbeitszeitcheck',
							Constants::USER_DATEV_PERSONALNUMMER,
							''
						)
						: '',
					'workingTimeModel' => $workingTimeModel ? [
						'id' => $workingTimeModel->getId(),
						'name' => $workingTimeModel->getName(),
						'type' => $workingTimeModel->getType(),
						'weeklyHours' => $workingTimeModel->getWeeklyHours(),
						'dailyHours' => $workingTimeModel->getDailyHours(),
						'workDaysPerWeek' => $workingTimeModel->getWorkDaysPerWeek(),
						'isPersonal' => $workingTimeModel->isPersonal(),
						'weekdaySchedule' => $workingTimeModel->getWeekdaySchedule()?->toArray(),
					] : null,
					'vacationDaysPerYear' => $currentModel
						? $this->presentAdminVacationDays((float)$currentModel->getVacationDaysPerYear())
						: null,
					'workingTimeModelStartDate' => $startDate ? $startDate->format('Y-m-d') : null,
					'workingTimeModelEndDate' => $endDate ? $endDate->format('Y-m-d') : null,
					'germanState' => $userGermanState,
					'laborLawCountry' => RegionRegistry::isSupportedCountry($userLaborLawCountry)
						? strtoupper($userLaborLawCountry)
						: '',
					'instanceCountry' => $this->getConfiguredCountry(),
					'workLocationDefault' => \OCA\ArbeitszeitCheck\Support\WorkLocation::isValid($userWorkLocationDefault)
						? $userWorkLocationDefault
						: '',
					'userWorkingTimeModel' => $currentModel ? $this->presentUserWorkingTimeModelSummary($currentModel->getSummary()) : null,
					'workingTimeModelAssignments' => $this->safeAssignmentsList($userId),
					'removedWorkSchedulePeriods' => $this->safeRemovedList($userId),
					'vacationPolicy' => $policy ? [
						'id' => $policy->getId(),
						'vacationMode' => $policy->getVacationMode(),
						'manualDays' => $this->presentAdminVacationDays(
							$policy->getManualDays() !== null ? (float)$policy->getManualDays() : null
						),
						'tariffRuleSetId' => $policy->getTariffRuleSetId(),
						'overrideReason' => $policy->getOverrideReason(),
						'effectiveFrom' => $policy->getEffectiveFrom()?->format('Y-m-d'),
						'effectiveTo' => $policy->getEffectiveTo()?->format('Y-m-d'),
						'inheritLowerLayers' => $policy->isInherit(),
					] : null,
					'entitlementPreview' => $entitlementPreviewPayload,
					'timeCapture' => array_merge(
						$this->timeCaptureMethodService->getSettings($userId),
						['preferences' => $this->timeCaptureMethodService->getUserPreferences($userId)],
					),
					'organizationTimeCapture' => $this->timeCaptureMethodService->getOrganizationDefaults(),
					'availableWorkingTimeModels' => array_map(function ($model) {
						return [
							'id' => $model->getId(),
							'name' => $model->getName(),
							'type' => $model->getType(),
							'weeklyHours' => $model->getWeeklyHours(),
							'dailyHours' => $model->getDailyHours(),
							'workDaysPerWeek' => $model->getWorkDaysPerWeek(),
							'assignable' => !$model->isSuperseded(),
							'superseded' => $model->isSuperseded(),
						];
					}, $allModels)
				]
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error(
				'AdminController::getUser failed for user ' . $userId . ': ' . $e->getMessage(),
				['exception' => $e]
			);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Update user working time model assignment
	 *
	 * @param string $userId
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	public function updateUserWorkingTimeModel(string $userId): JSONResponse
	{
		try {
			$data = $this->adminUserProfileUpdateService->applyWorkingTimeModel(
				$userId,
				$this->request->getParams(),
				$this->getPerformedBy()
			);
			return new JSONResponse(array_merge(['success' => true], $data));
		} catch (AdminUserProfileUpdateException $e) {
			return $this->profileUpdateExceptionResponse($e);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('updateUserWorkingTimeModel failed', ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Get assignment history for a user (all past and current work schedule assignments)
	 *
	 * @param string $userId
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getUserAssignmentHistory(string $userId): JSONResponse
	{
		try {
			$user = $this->userManager->get($userId);
			if (!$user) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('User not found')
				], Http::STATUS_NOT_FOUND);
			}

			$assignments = $this->userWorkingTimeModelMapper->findByUser($userId);
			$history = [];
			foreach ($assignments as $assignment) {
				$modelName = null;
				try {
					$model = $this->workingTimeModelMapper->find($assignment->getWorkingTimeModelId());
					$modelName = $model->getName();
				} catch (\Throwable $e) {
					$modelName = $this->l10n->t('Unknown (deleted)');
				}
				$startDate = $assignment->getStartDate();
				$endDate = $assignment->getEndDate();
				$history[] = [
					'id' => $assignment->getId(),
					'workingTimeModelId' => $assignment->getWorkingTimeModelId(),
					'modelName' => $modelName,
					'vacationDaysPerYear' => $assignment->getVacationDaysPerYear(),
					'startDate' => $startDate ? $startDate->format('Y-m-d') : null,
					'endDate' => $endDate ? $endDate->format('Y-m-d') : null,
					'isActive' => $assignment->isActive(),
				];
			}

			return new JSONResponse([
				'success' => true,
				'history' => $history
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::getUserAssignmentHistory failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Effective-dated working-time-model assignment — create (POST).
	 *
	 * Body: {model_id|workingTimeModelId | custom_model|customModel{enabled,…},
	 *        start_date|startDate, end_date?|endDate?,
	 *        vacation_days_per_year?|vacationDaysPerYear?}
	 *
	 * Auto-ends only the immediate predecessor at start−1; every other
	 * overlap → 409 ASSIGNMENT_OVERLAP carrying the colliding rows.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function createUserWorkingTimeAssignment(string $userId): JSONResponse
	{
		try {
			$result = $this->userWorkingTimeAssignmentService()->createAssignment(
				$userId,
				$this->request->getParams(),
				$this->getPerformedBy()
			);
			$this->afterAssignmentWrite($userId, (bool)$result['assignment_changed']);
			return new JSONResponse(array_merge(['success' => true], $result));
		} catch (AdminUserProfileUpdateException $e) {
			return $this->profileUpdateExceptionResponse($e);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::createUserWorkingTimeAssignment failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Effective-dated assignment — explicit edit (PATCH). Never auto-ends
	 * neighbours; every overlap with another row → 409 ASSIGNMENT_OVERLAP.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function updateUserWorkingTimeAssignment(string $userId, int $id): JSONResponse
	{
		try {
			$result = $this->userWorkingTimeAssignmentService()->updateAssignment(
				$userId,
				$id,
				$this->request->getParams(),
				$this->getPerformedBy()
			);
			$this->afterAssignmentWrite($userId, (bool)$result['assignment_changed']);
			return new JSONResponse(array_merge(['success' => true], $result));
		} catch (AdminUserProfileUpdateException $e) {
			return $this->profileUpdateExceptionResponse($e);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::updateUserWorkingTimeAssignment failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Effective-dated assignment — delete (DELETE). Only never-effective
	 * windows (start > today) are deletable; a started window is ended via
	 * PATCH instead → 409 ASSIGNMENT_NOT_DELETABLE.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function deleteUserWorkingTimeAssignment(string $userId, int $id): JSONResponse
	{
		try {
			$result = $this->userWorkingTimeAssignmentService()->deleteAssignment(
				$userId,
				$id,
				$this->getPerformedBy()
			);
			$this->afterAssignmentWrite($userId, (bool)$result['assignment_changed']);
			return new JSONResponse(array_merge(['success' => true], $result));
		} catch (AdminUserProfileUpdateException $e) {
			return $this->profileUpdateExceptionResponse($e);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::deleteUserWorkingTimeAssignment failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * MH-17: Berechnungsnachweis — the auditor-facing calculation proof for
	 * one user and range (assignments + model inputs, holiday context,
	 * absences, soll_segments, balance derivation). Same resolver output as
	 * the live calculation (NN-01).
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function exportUserCalculationProof(string $userId): JSONResponse|DataDownloadResponse
	{
		try {
			$user = $this->userManager->get($userId);
			if (!$user) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('User not found')
				], Http::STATUS_NOT_FOUND);
			}

			$from = $this->parseProofDate($this->request->getParam('from')) ?? $this->timeZoneService()->nowInStorage()->modify('first day of this month');
			$to = $this->parseProofDate($this->request->getParam('to')) ?? $this->timeZoneService()->nowInStorage()->setTime(0, 0, 0);
			if ($to < $from) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('The end date must not be before the start date.'),
					'code' => 'PROOF_RANGE_INVALID',
				], Http::STATUS_BAD_REQUEST);
			}
			// Bound the export window — a 50-year range would build a
			// five-figure line count and stall the request.
			$maxEnd = (clone $from)->modify('+5 years');
			if ($to > $maxEnd) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('The selected range is too large (maximum 5 years).'),
					'code' => 'PROOF_RANGE_TOO_LARGE',
				], Http::STATUS_BAD_REQUEST);
			}

			$format = strtolower((string)$this->request->getParam('format', 'csv'));
			if (!in_array($format, ['csv', 'pdf', 'json'], true)) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Unsupported export format.'),
					'code' => 'PROOF_FORMAT_INVALID',
				], Http::STATUS_BAD_REQUEST);
			}

			$service = $this->calculationProofExportService();
			$doc = $service->buildDocument($userId, $from, $to);
			$base = sprintf('berechnungsnachweis-%s-%s-%s',
				preg_replace('/[^A-Za-z0-9_.-]/', '_', $userId),
				$from->format('Y-m-d'),
				$to->format('Y-m-d'));

			return match ($format) {
				'json' => new JSONResponse(['success' => true, 'proof' => $doc]),
				'pdf' => new DataDownloadResponse(
					\OCA\ArbeitszeitCheck\Service\MinimalPdfBuilder::build(
						$this->l10n->t('Calculation proof'),
						$service->buildPdfLines($doc)
					),
					$base . '.pdf',
					'application/pdf'
				),
				default => new DataDownloadResponse(
					$service->buildCsv($doc),
					$base . '.csv',
					'text/csv; charset=utf-8'
				),
			};
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::exportUserCalculationProof failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	private function parseProofDate(mixed $value): ?\DateTime
	{
		if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
			return null;
		}
		$dt = \DateTime::createFromFormat('!Y-m-d', $value);
		return ($dt !== false && $dt->format('Y-m-d') === $value) ? $dt : null;
	}

	/**
	 * Post-commit side effects of an assignment write: stats-cache
	 * invalidation + paid-break snapshot recompute + resolver memoization
	 * drop so same-request readers see the new windows.
	 */
	private function afterAssignmentWrite(string $userId, bool $assignmentChanged): void
	{
		try {
			\OCP\Server::get(\OCA\ArbeitszeitCheck\Service\AbsenceService::class)
				->invalidateVacationStatsCache($userId);
		} catch (\Throwable) {
			// invalidation is best-effort post-commit
		}
		try {
			\OCP\Server::get(\OCA\ArbeitszeitCheck\Service\WorkingTimeModelAssignmentResolver::class)
				->invalidateUser($userId);
		} catch (\Throwable) {
			// resolver may be unresolvable in test contexts — fine
		}
		if ($assignmentChanged) {
			try {
				\OCA\ArbeitszeitCheck\BackgroundJob\PaidBreakRecomputeJob::enqueueForUser(
					\OCP\Server::get(\OCP\BackgroundJob\IJobList::class),
					$userId
				);
			} catch (\Throwable $e) {
				\OCP\Log\logger('arbeitszeitcheck')->warning(
					'Paid-break recompute enqueue for user failed: ' . $e->getMessage(),
					['exception' => $e, 'user_id' => $userId]
				);
			}
		}
	}

	/**
	 * Get all available working time models (admin-only by default)
	 *
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getWorkingTimeModels(): JSONResponse
	{
		try {
			$models = $this->workingTimeModelMapper->findAll();

			// R-12: ?assignable=1 hides superseded revisions — pickers must
			// not offer dead model versions; history keeps resolving them.
			$assignableOnly = filter_var($this->request->getParam('assignable', false), FILTER_VALIDATE_BOOLEAN);
			if ($assignableOnly) {
				$models = array_values(array_filter(
					$models,
					static fn ($model): bool => !$model->isSuperseded()
				));
			}

			return new JSONResponse([
				'success' => true,
				'models' => array_map(function ($model) {
					return [
						'id' => $model->getId(),
						'name' => $model->getName(),
						'description' => $model->getDescription(),
						'type' => $model->getType(),
						'weeklyHours' => $model->getWeeklyHours(),
						'dailyHours' => $model->getDailyHours(),
						'workDaysPerWeek' => $model->getWorkDaysPerWeek(),
						'isDefault' => $model->getIsDefault(),
						'superseded' => $model->isSuperseded(),
						'assignable' => !$model->isSuperseded(),
					];
				}, $models)
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::getWorkingTimeModels failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Get working time model by ID
	 *
	 * @param int $id
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getWorkingTimeModel(int $id): JSONResponse
	{
		try {
			$model = $this->workingTimeModelMapper->find($id);

			// Personal models are managed through the employee profile, not
			// through global model CRUD — same 404 as a missing row so the id
			// cannot be used as an existence oracle.
			if ($model->isPersonal()) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Working time model not found')
				], Http::STATUS_NOT_FOUND);
			}

			return new JSONResponse([
				'success' => true,
				'model' => [
					'id' => $model->getId(),
					'name' => $model->getName(),
					'description' => $model->getDescription(),
					'type' => $model->getType(),
					'weeklyHours' => $model->getWeeklyHours(),
					'dailyHours' => $model->getDailyHours(),
					'workDaysPerWeek' => $model->getWorkDaysPerWeek(),
					'breakRules' => $model->getBreakRulesArray(),
					'overtimeRules' => $model->getOvertimeRulesArray(),
					'isDefault' => $model->getIsDefault(),
					'scheduleRevision' => $model->getScheduleRevision(),
				]
			]);
		} catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Working time model not found')
			], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::getWorkingTimeModel failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Create a new working time model
	 *
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	public function createWorkingTimeModel(): JSONResponse
	{
		try {
			$params = $this->request->getParams();

			if (($topLevelError = $this->splitServiceTopLevelError($params)) !== null) {
				return $topLevelError;
			}

			$model = new \OCA\ArbeitszeitCheck\Db\WorkingTimeModel();
			$model->setName($params['name'] ?? '');
			$model->setDescription($params['description'] ?? null);
			$defaultDaily = max(0.5, min(24.0, (float)$this->appConfig->getAppValueString('default_working_hours', '8')));
			$model->setType($this->normalizeWorkingTimeModelType($params['type'] ?? ''));
			$model->setWeeklyHours($this->parseDecimalInput($params['weeklyHours'] ?? null, 40.0));
			$model->setDailyHours($this->parseDecimalInput($params['dailyHours'] ?? null, $defaultDaily));
			$model->setWorkDaysPerWeek($this->parseDecimalInput($params['workDaysPerWeek'] ?? null, 5.0));
			$model->setIsDefault(isset($params['isDefault']) ? filter_var($params['isDefault'], FILTER_VALIDATE_BOOLEAN) : false);
			$model->setCreatedAt($this->timeZoneService()->nowInStorage());
			$model->setUpdatedAt($this->timeZoneService()->nowInStorage());

			// Handle break rules and overtime rules if provided
			if (isset($params['breakRules']) && is_array($params['breakRules'])) {
				$scheduleError = $this->applyBreakRulesToWorkingTimeModel($model, $params['breakRules']);
				if ($scheduleError !== null) {
					return $scheduleError;
				}
			}
			if (isset($params['overtimeRules'])) {
				$overtimeError = $this->applyOvertimeRulesToWorkingTimeModel($model, $params['overtimeRules']);
				if ($overtimeError !== null) {
					return $overtimeError;
				}
			}

			// Validate
			$errors = $model->validate();
			if (!empty($errors)) {
				// Translate validation errors
				$translatedErrors = [];
				foreach ($errors as $field => $message) {
					$translatedErrors[$field] = $this->l10n->t($message);
				}
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Validation failed'),
					'errors' => $translatedErrors
				], Http::STATUS_BAD_REQUEST);
			}

			// Atomic: clear other defaults + insert so concurrent creates cannot
			// leave two is_default=1 rows (TOCTOU on findDefault/update).
			$savedModel = $this->atomic(function () use ($model) {
				if ($model->getIsDefault()) {
					$this->workingTimeModelMapper->clearDefaults();
				}
				$saved = $this->workingTimeModelMapper->insert($model);
				$performedBy = $this->getPerformedBy();
				$this->auditLogMapper->logAction(
					$performedBy,
					'working_time_model_created',
					'working_time_model',
					$saved->getId(),
					null,
					$this->workingTimeModelToAuditValues($saved),
					$performedBy
				);
				return $saved;
			}, $this->db);

			return new JSONResponse([
				'success' => true,
				'model' => [
					'id' => $savedModel->getId(),
					'name' => $savedModel->getName(),
					'description' => $savedModel->getDescription(),
					'type' => $savedModel->getType(),
					'weeklyHours' => $savedModel->getWeeklyHours(),
					'dailyHours' => $savedModel->getDailyHours(),
					'workDaysPerWeek' => $savedModel->getWorkDaysPerWeek(),
					'isDefault' => $savedModel->getIsDefault(),
					'breakRules' => $savedModel->getBreakRulesArray(),
					'overtimeRules' => $savedModel->getOvertimeRulesArray(),
					'scheduleRevision' => $savedModel->getScheduleRevision(),
				]
			], Http::STATUS_CREATED);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::createWorkingTimeModel failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Update a working time model
	 *
	 * @param int $id
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	public function updateWorkingTimeModel(int $id): JSONResponse
	{
		$locking = null;
		$catalogLock = \OCA\ArbeitszeitCheck\Service\DbLockKeys::workingTimeModelCatalog();
		$heldCatalogExclusive = false;
		try {
			// scheduleBaseRevision is only meaningful when the compare and the
			// model update are serialized. The catalog lock is already the
			// canonical delete-vs-assignment boundary; taking it exclusive here
			// also prevents two same-base model editors from both passing CAS
			// and overwriting one another. Assignment writes only ever take the
			// shared edge and never acquire this lock in reverse order.
			$locking = $this->lockingProvider ?? \OCP\Server::get(\OCP\Lock\ILockingProvider::class);
			try {
				DbLockGuard::acquire($locking, $catalogLock, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE, 'Working time model update');
				$heldCatalogExclusive = true;
			} catch (\OCP\Lock\LockedException) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('A working time model is being updated. Please try again.'),
					'code' => 'WORKING_TIME_MODEL_BUSY',
				], Http::STATUS_CONFLICT);
			}

			$model = $this->workingTimeModelMapper->find($id);
			if ($model->isPersonal()) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Working time model not found')
				], Http::STATUS_NOT_FOUND);
			}
			$oldValues = $this->workingTimeModelToAuditValues($model);
			$params = $this->request->getParams();

			// Weekday-schedule transition guards (additive schedule v2):
			// stale base revision → 409, version downgrade → 409, and a
			// v1→v2 conversion on an assigned model → explicit successor copy.
			// $splitServiceChange is set when only the (mutable) split_service
			// sub-tree changed on an assigned v2 model → dedicated audit event.
			$splitServiceChange = null;
			$scheduleTransition = $this->guardWorkingTimeModelScheduleTransition($model, $params, $splitServiceChange);
			if ($scheduleTransition instanceof JSONResponse) {
				return $scheduleTransition;
			}
			if ($scheduleTransition === 'successor') {
				return $this->createWorkingTimeModelSuccessor($model, $params);
			}

			$calcTransition = $this->guardCalcInputImmutability($model, $params);
			if ($calcTransition instanceof JSONResponse) {
				return $calcTransition;
			}
			if ($calcTransition === 'successor') {
				return $this->createWorkingTimeModelSuccessor($model, $params);
			}

			$paidPolicyBefore = null;
			$paidPolicyAfter = null;
			$applyError = $this->applyWorkingTimeModelParams($model, $params, $paidPolicyBefore, $paidPolicyAfter);
			if ($applyError !== null) {
				return $applyError;
			}

			$model->setUpdatedAt($this->timeZoneService()->nowInStorage());

			// Validate
			$errors = $model->validate();
			if (!empty($errors)) {
				// Translate validation errors
				$translatedErrors = [];
				foreach ($errors as $field => $message) {
					$translatedErrors[$field] = $this->l10n->t($message);
				}
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Validation failed'),
					'errors' => $translatedErrors
				], Http::STATUS_BAD_REQUEST);
			}

			// Atomic: clear other defaults + update (same TOCTOU fix as create).
			$updatedModel = $this->atomic(function () use ($model, $oldValues, $splitServiceChange) {
				if ($model->getIsDefault()) {
					$this->workingTimeModelMapper->clearDefaults($model->getId());
				}
				$updated = $this->workingTimeModelMapper->update($model);
				$newValues = $this->workingTimeModelToAuditValues($updated);
				$performedBy = $this->getPerformedBy();
				$this->auditLogMapper->logAction(
					$performedBy,
					'working_time_model_updated',
					'working_time_model',
					$updated->getId(),
					$oldValues,
					$newValues,
					$performedBy
				);
				if ($splitServiceChange !== null) {
					$this->auditLogMapper->logAction(
						$performedBy,
						'working_time_model_split_options_changed',
						'working_time_model',
						$updated->getId(),
						['split_service' => $splitServiceChange['before']],
						['split_service' => $splitServiceChange['after']],
						$performedBy
					);
				}
				return $updated;
			}, $this->db);

			// Flag/cap changed → queue the chunked snapshot recompute for all
			// assignment windows of this model (deduplicated inside the job).
			if ($paidPolicyBefore !== null && $paidPolicyBefore !== $paidPolicyAfter) {
				try {
					\OCA\ArbeitszeitCheck\BackgroundJob\PaidBreakRecomputeJob::enqueueForModel(
						\OCP\Server::get(\OCP\BackgroundJob\IJobList::class),
						$updatedModel->getId()
					);
				} catch (\Throwable $e) {
					\OCP\Log\logger('arbeitszeitcheck')->warning(
						'Paid-break recompute enqueue failed: ' . $e->getMessage(),
						['exception' => $e]
					);
				}
			}

			return new JSONResponse([
				'success' => true,
				'model' => [
					'id' => $updatedModel->getId(),
					'name' => $updatedModel->getName(),
					'description' => $updatedModel->getDescription(),
					'type' => $updatedModel->getType(),
					'weeklyHours' => $updatedModel->getWeeklyHours(),
					'dailyHours' => $updatedModel->getDailyHours(),
					'workDaysPerWeek' => $updatedModel->getWorkDaysPerWeek(),
					'isDefault' => $updatedModel->getIsDefault(),
					'breakRules' => $updatedModel->getBreakRulesArray(),
					'overtimeRules' => $updatedModel->getOvertimeRulesArray(),
					'scheduleRevision' => $updatedModel->getScheduleRevision(),
				]
			]);
		} catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Working time model not found')
			], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::updateWorkingTimeModel failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		} finally {
			if ($heldCatalogExclusive && $locking !== null) {
				try {
					$locking->releaseLock($catalogLock, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE);
				} catch (\Throwable) {
					// best-effort; the provider's request-end releaseAll is the backstop
				}
			}
		}
	}

	/**
	 * Delete a working time model
	 *
	 * @param int $id
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	public function deleteWorkingTimeModel(int $id): JSONResponse
	{
		try {
			$model = $this->workingTimeModelMapper->find($id);

			if ($model->isPersonal()) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Working time model not found')
				], Http::STATUS_NOT_FOUND);
			}

			// Fail closed: never leave the org without an explicit default schedule.
			if ($model->getIsDefault()) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Cannot delete the default working time model. Set another model as default first.'),
					'code' => 'DEFAULT_MODEL',
				], Http::STATUS_CONFLICT);
			}

			$oldValues = $this->workingTimeModelToAuditValues($model);
			$performedBy = $this->getPerformedBy();

			// Exclusive catalog lock + atomic re-check + vacation-default purge +
			// delete closes the assign-during-delete TOCTOU and avoids orphan L1
			// vacation rows. The lock is what the txn alone cannot provide: a
			// concurrent assignment insert shares DbLockKeys::workingTimeModelCatalog().
			$locking = $this->lockingProvider ?? \OCP\Server::get(\OCP\Lock\ILockingProvider::class);
			$catalogKey = \OCA\ArbeitszeitCheck\Service\DbLockKeys::workingTimeModelCatalog();
			try {
				DbLockGuard::acquire($locking, $catalogKey, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE, 'Working time model delete');
			} catch (\OCP\Lock\LockedException $e) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('The working time model catalog is being updated. Please wait a moment and try again.'),
					'code' => 'MODEL_CATALOG_BUSY',
				], Http::STATUS_CONFLICT);
			}
			try {
			$this->atomic(function () use ($id, $model, $oldValues, $performedBy): void {
				$fresh = $this->workingTimeModelMapper->find($id);
				if ($fresh->getIsDefault()) {
					throw new BusinessRuleException(
						$this->l10n->t('Cannot delete the default working time model. Set another model as default first.'),
						'DEFAULT_MODEL'
					);
				}
				$userAssignments = $this->userWorkingTimeModelMapper->findByWorkingTimeModel($id, false);
				if (!empty($userAssignments)) {
					throw new BusinessRuleException(
						$this->l10n->n(
							'Cannot delete working time model: %n user is assigned to this model. Reassign them first.',
							'Cannot delete working time model: %n users are assigned to this model. Reassign them first.',
							count($userAssignments)
						),
						'MODEL_IN_USE'
					);
				}
				$this->layeredVacationDefaultsService->deleteDefaultsForWorkingTimeModel($id);
				$this->workingTimeModelMapper->delete($fresh);
				$this->auditLogMapper->logAction(
					$performedBy,
					'working_time_model_deleted',
					'working_time_model',
					$id,
					$oldValues,
					null,
					$performedBy
				);
			}, $this->db);
			} finally {
				$locking->releaseLock($catalogKey, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE);
			}

			return new JSONResponse([
				'success' => true,
				'message' => $this->l10n->t('Working time model deleted successfully'),
			]);
		} catch (BusinessRuleException $e) {
			$status = $e->getReasonCode() === 'DEFAULT_MODEL' ? Http::STATUS_CONFLICT : Http::STATUS_BAD_REQUEST;
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t($e->getMessage()),
				'code' => $e->getReasonCode(),
			], $status);
		} catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Working time model not found')
			], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::deleteWorkingTimeModel failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Split-service preview (spec §7.4 / §9.8): evaluate a draft
	 * weekday_schedule with the organisation's law profile and return the
	 * cut-off cliff rows. Read-only — no writes, no locks; the platform
	 * rate limit applies as on every admin API.
	 *
	 * Body: {weekday_schedule: <draft doc>, sample?: {weekday, start, end}}
	 *
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	public function workingTimeModelSplitPreview(): JSONResponse
	{
		try {
			$params = $this->request->getParams();
			$raw = $params[WeekdaySchedule::KEY] ?? null;
			if ($raw === null && is_array($params['breakRules'] ?? null)) {
				$raw = $params['breakRules'][WeekdaySchedule::KEY] ?? null;
			}
			if (is_string($raw)) {
				$decoded = json_decode($raw, true);
				if (is_array($decoded)) {
					$raw = $decoded;
				}
			}
			if (!is_array($raw) || $raw === [] || array_is_list($raw)) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Validation failed'),
					'errors' => ['weekday_schedule' => 'SCHEDULE_INVALID'],
					'code' => 'SCHEDULE_INVALID',
				], Http::STATUS_BAD_REQUEST);
			}
			if (strlen((string)json_encode($raw)) > self::BREAK_RULES_MAX_BYTES) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('The schedule is too large to preview.'),
					'code' => 'SCHEDULE_PAYLOAD_LIMIT',
				], Http::STATUS_REQUEST_ENTITY_TOO_LARGE);
			}
			// A top-level split_service outside weekday_schedule is a client
			// bug — same rule as the model save boundary (§9.3).
			if (array_key_exists(WeekdaySchedule::SPLIT_SERVICE_KEY, $params)
				|| (is_array($params['breakRules'] ?? null)
					&& array_key_exists(WeekdaySchedule::SPLIT_SERVICE_KEY, $params['breakRules']))) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Validation failed'),
					'errors' => ['weekday_schedule' => 'SPLIT_REQUIRES_SCHEDULE_V2'],
					'codes' => ['SPLIT_REQUIRES_SCHEDULE_V2'],
					'fields' => [
						'weekday_schedule' => $this->l10n->t('Split service is only available with a block-based weekday schedule.'),
					],
					'code' => 'SPLIT_REQUIRES_SCHEDULE_V2',
				], Http::STATUS_BAD_REQUEST);
			}

			$errors = WeekdaySchedule::validate($raw);
			if ($errors !== []) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Validation failed'),
					'errors' => ['weekday_schedule' => $errors[0]],
					'codes' => $errors,
					'fields' => $this->scheduleValidationErrorFields($raw, $errors),
					'code' => $errors[0],
				], Http::STATUS_BAD_REQUEST);
			}

			$sample = $params['sample'] ?? null;
			if (is_string($sample)) {
				$decoded = json_decode($sample, true);
				if (is_array($decoded)) {
					$sample = $decoded;
				}
			}
			$sampleSpec = null;
			if ($sample !== null) {
				if (!is_array($sample)) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('Validation failed'),
						'errors' => ['sample' => 'VALIDATION_SHAPE'],
						'code' => 'VALIDATION_SHAPE',
					], Http::STATUS_BAD_REQUEST);
				}
				$sampleWeekday = strtolower(trim((string)($sample['weekday'] ?? '')));
				if (!in_array($sampleWeekday, WeekdaySchedule::DAYS, true)) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('Validation failed'),
						'errors' => ['sample' => 'VALIDATION'],
						'fields' => ['sample.weekday' => $this->l10n->t('Choose a weekday.')],
						'code' => 'VALIDATION',
					], Http::STATUS_BAD_REQUEST);
				}
				$sampleStart = self::parseScheduleHm($sample['start'] ?? null);
				$sampleEnd = self::parseScheduleHm($sample['end'] ?? null);
				if ($sampleStart === null || $sampleEnd === null || $sampleEnd <= $sampleStart) {
					return new JSONResponse([
						'success' => false,
						'error' => $this->l10n->t('Validation failed'),
						'errors' => ['sample' => 'VALIDATION'],
						'fields' => ['sample.end' => $this->l10n->t('Enter a clock-in and a later clock-out time such as 06:00 and 16:30.')],
						'code' => 'VALIDATION',
					], Http::STATUS_BAD_REQUEST);
				}
				$sampleSpec = [
					'weekday' => $sampleWeekday,
					'startMinutes' => $sampleStart,
					'endMinutes' => $sampleEnd,
				];
			}

			$schedule = WeekdaySchedule::fromValidated($raw);
			$normalizedDoc = $schedule->toArray();
			$tz = $this->timeZoneService()->storageTimeZone();
			$tzName = $tz->getName();
			$now = $this->timeZoneService()->nowInStorage();
			$split = $schedule->getSplitService();

			// §7.4: the first weekday with an interruption — or the sample
			// weekday when one is given.
			$weekday = $sampleSpec['weekday']
				?? $this->firstMultiBlockWeekday($schedule)
				?? $this->firstWorkWeekday($schedule)
				?? 'mon';
			$blocks = $schedule->blocksForWeekday($weekday);
			$firstStartMin = $blocks[0][0] ?? 8 * 60;
			$lastEndMin = $blocks !== [] ? $blocks[count($blocks) - 1][1] : 17 * 60;
			$gaps = $schedule->gapsForWeekday($weekday);

			// Reference cut-off: the effective one for the preview weekday
			// (per-weekday override ?? model default); for drafts without an
			// automatic split (no cut-off stored) the day's latest
			// interruption end is the boundary that matters.
			$cutoffMin = $schedule->splitCutoffMinutesForWeekday($weekday);
			if ($cutoffMin === null) {
				$cutoffMin = $gaps !== [] ? $gaps[count($gaps) - 1][1] : $lastEndMin;
			}

			$ymd = $this->upcomingWeekdayYmd($now, $weekday);
			$context = $this->splitPreviewContext($schedule, $normalizedDoc, $weekday, $tzName);
			$startTs = $this->splitPreviewEpoch($tz, $ymd, $firstStartMin);
			$cutoffTs = $this->splitPreviewEpoch($tz, $ymd, $cutoffMin);
			$lastEndTs = $this->splitPreviewEpoch($tz, $ymd, $lastEndMin);

			$rows = [];
			$rows[] = ['key' => 'at_cutoff']
				+ $this->computeSplitPreviewRow($context, $tz, $startTs, $cutoffTs);
			$rows[] = ['key' => 'just_after']
				+ $this->computeSplitPreviewRow($context, $tz, $startTs, $cutoffTs + 60);
			$rows[] = ['key' => 'planned_day']
				+ $this->computeSplitPreviewRow($context, $tz, $startTs, $lastEndTs);

			if ($sampleSpec !== null) {
				$sampleYmd = $this->upcomingWeekdayYmd($now, $sampleSpec['weekday']);
				$sampleContext = $this->splitPreviewContext($schedule, $normalizedDoc, $sampleSpec['weekday'], $tzName);
				$sampleStartTs = $this->splitPreviewEpoch($tz, $sampleYmd, $sampleSpec['startMinutes']);
				$sampleEndTs = $this->splitPreviewEpoch($tz, $sampleYmd, $sampleSpec['endMinutes']);
				$rows[] = ['key' => 'sample', 'weekday' => $sampleSpec['weekday']]
					+ $this->computeSplitPreviewRow($sampleContext, $tz, $sampleStartTs, $sampleEndTs);
			}

			$cliffDelta = abs($rows[0]['creditedSeconds'] - $rows[1]['creditedSeconds']);

			return new JSONResponse([
				'success' => true,
				'weekday' => $weekday,
				'date' => $ymd,
				'timezone' => $tzName,
				'cutoff' => self::scheduleHmFromMinutes($cutoffMin),
				'scheduleRevision' => WeekdaySchedule::revisionOf($normalizedDoc),
				'rows' => $rows,
				'cliffDeltaSeconds' => $cliffDelta,
				'cliffNotice' => $cliffDelta >= 3600,
			]);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Validation failed'),
				'code' => 'VALIDATION',
			], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::workingTimeModelSplitPreview failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * NH-02 split-service audit: entries that ended just before the
	 * effective cut-off (gaming signal) plus clock-ins during a scheduled
	 * interruption, over a bounded date range. Read-only; frozen context
	 * carries the resolved cut-off, so each row is judged by the rule that
	 * applied at clock-in — never by the current model.
	 *
	 * Query: from=Y-m-d, to=Y-m-d (≤ 92 days), window=minutes (1–120,
	 * default 15).
	 */
	#[NoAdminRequired]
	public function splitServiceAudit(): JSONResponse
	{
		$fromRaw = trim((string)$this->request->getParam('from', ''));
		$toRaw = trim((string)$this->request->getParam('to', ''));
		$from = \DateTimeImmutable::createFromFormat('!Y-m-d', $fromRaw);
		$to = \DateTimeImmutable::createFromFormat('!Y-m-d', $toRaw);
		if ($from === false || $to === false || $from > $to) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Validation failed'),
				'fields' => ['from' => $this->l10n->t('Enter a valid date range (YYYY-MM-DD).')],
				'code' => 'VALIDATION',
			], Http::STATUS_BAD_REQUEST);
		}
		if ($to->diff($from)->days > 92) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Validation failed'),
				'fields' => ['to' => $this->l10n->t('Choose a range of at most 92 days.')],
				'code' => 'VALIDATION',
			], Http::STATUS_BAD_REQUEST);
		}
		$window = (int)$this->request->getParam('window', 15);
		if ($window < 1 || $window > 120) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Validation failed'),
				'fields' => ['window' => $this->l10n->t('Choose a value between 1 and 120 minutes.')],
				'code' => 'VALIDATION',
			], Http::STATUS_BAD_REQUEST);
		}

		$limit = 500;
		$start = new \DateTime($from->format('Y-m-d') . ' 00:00:00');
		$end = new \DateTime($to->modify('+1 day')->format('Y-m-d') . ' 00:00:00');
		$candidates = $this->timeEntryMapper->findSplitAuditCandidates($start, $end, $limit + 1);
		$truncated = count($candidates) > $limit;
		if ($truncated) {
			$candidates = array_slice($candidates, 0, $limit);
		}

		$justBeforeCutoff = [];
		$duringInterruption = [];
		$nameCache = [];
		foreach ($candidates as $entry) {
			$context = $entry->getWorkContext();
			if ($context === null) {
				continue;
			}
			$reason = (string)($context['result']['reason'] ?? '');
			$tzName = (string)($context['timezone'] ?? 'UTC');
			try {
				$tz = new \DateTimeZone($tzName !== '' ? $tzName : 'UTC');
			} catch (\Throwable) {
				$tz = new \DateTimeZone('UTC');
			}
			$startTs = $entry->getStartTime()?->getTimestamp();
			$endTs = $entry->getEndTime()?->getTimestamp();
			if ($startTs === null || $endTs === null) {
				continue;
			}
			$uid = (string)$entry->getUserId();
			if (!array_key_exists($uid, $nameCache)) {
				$user = $this->userManager->get($uid);
				$nameCache[$uid] = $user !== null ? (string)$user->getDisplayName() : $uid;
			}
			$row = [
				'entryId' => (int)$entry->getId(),
				'userId' => $uid,
				'displayName' => $nameCache[$uid],
				'date' => (new \DateTimeImmutable('@' . $startTs))->setTimezone($tz)->format('Y-m-d'),
				'clockIn' => (new \DateTimeImmutable('@' . $startTs))->setTimezone($tz)->format('H:i'),
				'clockOut' => (new \DateTimeImmutable('@' . $endTs))->setTimezone($tz)->format('H:i'),
				'reason' => $reason,
			];

			if ($reason === 'clock_in_during_interruption') {
				$duringInterruption[] = $row;
				continue;
			}
			if ($reason !== 'not_after_cutoff') {
				continue;
			}
			$cutoffHm = $context['split']['cutoff'] ?? null;
			if (!is_string($cutoffHm) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $cutoffHm) !== 1) {
				continue;
			}
			$cutoffMin = ((int)substr($cutoffHm, 0, 2)) * 60 + (int)substr($cutoffHm, 3, 2);
			$endLocal = (new \DateTimeImmutable('@' . $endTs))->setTimezone($tz);
			$endMin = ((int)$endLocal->format('H')) * 60 + (int)$endLocal->format('i') + ((int)$endLocal->format('s') > 0 ? 1 : 0);
			$delta = $cutoffMin - $endMin;
			if ($delta >= 0 && $delta <= $window) {
				$row['minutesBeforeCutoff'] = $delta;
				$justBeforeCutoff[] = $row;
			}
		}

		return new JSONResponse([
			'success' => true,
			'from' => $from->format('Y-m-d'),
			'to' => $to->format('Y-m-d'),
			'windowMinutes' => $window,
			'truncated' => $truncated,
			'endedJustBeforeCutoff' => $justBeforeCutoff,
			'clockInsDuringInterruption' => $duringInterruption,
		]);
	}

	/**
	 * First weekday carrying ≥ 2 blocks (an interruption exists), null when
	 * no day qualifies.
	 */
	private function firstMultiBlockWeekday(WeekdaySchedule $schedule): ?string
	{
		foreach (WeekdaySchedule::DAYS as $day) {
			if (count($schedule->blocksForWeekday($day)) >= 2) {
				return $day;
			}
		}
		return null;
	}

	private function firstWorkWeekday(WeekdaySchedule $schedule): ?string
	{
		foreach (WeekdaySchedule::DAYS as $day) {
			if ($schedule->isWorkDay($day)) {
				return $day;
			}
		}
		return null;
	}

	/**
	 * The next local date (today included) falling on $weekday in the
	 * caller's "now" — the representative date the preview evaluates.
	 */
	private function upcomingWeekdayYmd(\DateTimeInterface $now, string $weekday): string
	{
		$iso = ['mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6, 'sun' => 7][$weekday] ?? 1;
		$date = \DateTimeImmutable::createFromInterface($now);
		$delta = ($iso - (int)$date->format('N') + 7) % 7;
		return $date->modify('+' . $delta . ' days')->format('Y-m-d');
	}

	/**
	 * Epoch of wall time "$ymd + $minutesOfDay" in $tz. Block/cut-off
	 * boundary DST ambiguity stays inside the engine (it yields state
	 * `review`); the clock-in/out walls resolve leniently like any other
	 * wall-clock input.
	 */
	private function splitPreviewEpoch(\DateTimeZone $tz, string $ymd, int $minutesOfDay): int
	{
		$hm = self::scheduleHmFromMinutes($minutesOfDay);
		return (new \DateTimeImmutable($ymd . 'T' . $hm . ':00', $tz))->getTimestamp();
	}

	/**
	 * `[start,end]` "HH:MM" block pairs for one weekday.
	 *
	 * @return list<array{0:string,1:string}>
	 */
	private function scheduleBlockPairs(WeekdaySchedule $schedule, string $day): array
	{
		$pairs = [];
		foreach ($schedule->blocksForWeekday($day) as [$start, $end]) {
			$pairs[] = [self::scheduleHmFromMinutes($start), self::scheduleHmFromMinutes($end)];
		}
		return $pairs;
	}

	/**
	 * The §9.5 context a real entry would carry — built from the draft
	 * schedule so the preview runs the identical engine inputs.
	 *
	 * @param array<string, mixed> $normalizedDoc stored-form schedule doc
	 * @return array<string, mixed>
	 */
	private function splitPreviewContext(
		WeekdaySchedule $schedule,
		array $normalizedDoc,
		string $weekday,
		string $tzName,
	): array {
		$week = [];
		foreach (WeekdaySchedule::DAYS as $day) {
			$week[$day] = $this->scheduleBlockPairs($schedule, $day);
		}
		$split = $schedule->getSplitService();
		$cutoffMinutes = $schedule->splitCutoffMinutesForWeekday($weekday);
		$splitDoc = [
			'automatic' => $split['automatic'],
			'cutoff' => $cutoffMinutes !== null
				? sprintf('%02d:%02d', intdiv($cutoffMinutes, 60), $cutoffMinutes % 60)
				: $split['cutoff'],
			'break_cover' => $split['breakCover'],
		];
		$weekdayCutoffs = $schedule->splitWeekdayCutoffsHm();
		if ($weekdayCutoffs !== []) {
			$splitDoc['weekday_cutoffs'] = $weekdayCutoffs;
		}
		return [
			'v' => 1,
			'model_id' => 0,
			'schedule_revision' => WeekdaySchedule::revisionOf($normalizedDoc),
			'timezone' => $tzName,
			'day' => ['blocks' => $week[$weekday]],
			'week' => $week,
			'split' => $splitDoc,
			'overrides' => ['decision' => 'auto', 'worked' => []],
		];
	}

	/**
	 * One §7.4 preview row: run the split engine on R=[$startTs,$endTs) and
	 * derive the credited seconds (own work minus statutory break; zero when
	 * the interruption covers the break requirement).
	 *
	 * @return array{
	 *   clockIn: string, clockOut: string, split: bool, state: string,
	 *   reason: ?string, segments: list<array{0:string,1:string}>,
	 *   interruptionSeconds: int, creditedSeconds: int, breakCovered: bool,
	 * }
	 */
	private function computeSplitPreviewRow(
		array $context,
		\DateTimeZone $tz,
		int $startTs,
		int $endTs,
	): array {
		$result = SplitServiceAccounting::resolveSplit($context, $startTs, $endTs);
		$excluded = (int)$result['excludedSeconds'];
		$ownWork = max(0, ($endTs - $startTs) - $excluded);
		$segmentsEpoch = $result['segmentsEpoch'];

		$profile = $this->previewLawProfile();
		$resolver = $this->breakPolicyResolver();
		if ($resolver !== null) {
			$mode = $resolver->deductionModeForUser(null);
			$breakCalc = $resolver->minimalConsistentBreakSeconds($ownWork, 0, $mode, null);
			$autoBreakSeconds = (int)$breakCalc['total_seconds'];
			$requiredBreakMinutes = intdiv($autoBreakSeconds, 60);
			$floorMinutes = $resolver->effectiveFloor(null);
			$tiers = $resolver->effectiveTiers(null);
		} else {
			// No resolver (bare unit environment): law-profile-only strict
			// fixpoint — deterministic, never laxer than the real merge.
			$autoBreakSeconds = self::lawProfileFixpointBreakSeconds(
				$profile->breakTiers,
				$ownWork
			);
			$requiredBreakMinutes = intdiv($autoBreakSeconds, 60);
			$floorMinutes = $profile->minBreakMinutes;
			$tiers = $profile->breakTiers;
		}

		$maxStretchSeconds = null;
		foreach ($tiers as $tier) {
			$threshold = (int)round(((float)$tier['afterHours']) * 3600);
			if ($threshold > 0) {
				$maxStretchSeconds = $maxStretchSeconds === null
					? $threshold
					: min($maxStretchSeconds, $threshold);
			}
		}

		$breakCovered = false;
		if (($context['split']['break_cover'] ?? false) === true) {
			// I_day = scheduled interruptions inside the presence window,
			// minus own work (§9.6 step 10b).
			$gapEpochs = SplitServiceAccounting::localGapEpochs($context, $startTs) ?? [];
			$iDay = SplitServiceAccounting::subtract(
				SplitServiceAccounting::intersect($gapEpochs, [[$startTs, $endTs]]),
				$segmentsEpoch
			);
			$iDayPortions = array_map(
				static fn (array $i): int => intdiv($i[1] - $i[0], 60),
				$iDay
			);
			$stretches = array_map(
				static fn (array $s): int => $s[1] - $s[0],
				$segmentsEpoch
			);
			$coverage = SplitServiceAccounting::coverageCheck(
				$requiredBreakMinutes,
				$iDayPortions,
				[],
				$stretches,
				$profile->allowedBreakSplitPatterns,
				$floorMinutes,
				$maxStretchSeconds
			);
			if ($coverage === SplitServiceAccounting::BREAK_COVERED_BY_INTERRUPTION) {
				$breakCovered = true;
				$autoBreakSeconds = 0;
			}
		}

		$formatHm = static function (int $ts) use ($tz): string {
			return (new \DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('H:i');
		};
		$segments = [];
		foreach ($segmentsEpoch as [$s, $e]) {
			$segments[] = [$formatHm($s), $formatHm($e)];
		}

		return [
			'clockIn' => $formatHm($startTs),
			'clockOut' => $formatHm($endTs),
			'split' => $result['split'],
			'state' => $result['state'],
			'reason' => $result['reason'],
			'segments' => $segments,
			'interruptionSeconds' => $excluded,
			'creditedSeconds' => max(0, $ownWork - $autoBreakSeconds),
			'breakCovered' => $breakCovered,
		];
	}

	/**
	 * Organisation/instance labour-law profile — static factory, no DI
	 * needed, so the preview never depends on container availability.
	 */
	private function previewLawProfile(): \OCA\ArbeitszeitCheck\Support\LaborLawProfile
	{
		return LaborLawProfileFactory::profileForCountry($this->getConfiguredCountry());
	}

	/**
	 * Strict-mode minimal consistent break deduction (seconds) from a raw
	 * tier list — mirror of BreakPolicyResolver's fixpoint for the fallback
	 * path when no resolver is injectable.
	 *
	 * @param list<array{afterHours: float, breakMinutes: int}> $tiers
	 */
	private static function lawProfileFixpointBreakSeconds(array $tiers, int $presenceSeconds): int
	{
		$candidates = [0];
		foreach ($tiers as $tier) {
			$candidates[] = (int)$tier['breakMinutes'] * 60;
		}
		$candidates = array_values(array_unique($candidates));
		sort($candidates);
		foreach ($candidates as $candidate) {
			$net = max(0, $presenceSeconds - $candidate);
			$required = 0;
			foreach ($tiers as $tier) {
				$threshold = (int)round(((float)$tier['afterHours']) * 3600);
				if ($net > $threshold) {
					$required = max($required, (int)$tier['breakMinutes'] * 60);
				}
			}
			if ($required <= $candidate) {
				return $candidate;
			}
		}
		$top = end($candidates);
		return $top === false ? 0 : (int)$top;
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getTariffRuleSets(): JSONResponse
	{
		try {
			$allRuleSets = $this->tariffRuleSetMapper->findAllOrdered();
			$all = [];
			foreach ($allRuleSets as $ruleSet) {
				$displayName = trim(sprintf(
					'%s %s%s',
					(string)$ruleSet->getTariffCode(),
					(string)$ruleSet->getVersion(),
					$ruleSet->getJurisdiction() ? ' - ' . (string)$ruleSet->getJurisdiction() : ''
				));
				$storedModules = [];
				foreach ($this->tariffRuleModuleMapper->findByRuleSetId($ruleSet->getId()) as $module) {
					$storedModules[] = [
						'moduleType' => $module->getModuleType(),
						'config' => $module->getConfig(),
					];
				}
				$isComplete = TariffRuleModuleValidator::validateList($storedModules) === [];
				$all[] = [
					'id' => $ruleSet->getId(),
					'tariffCode' => $ruleSet->getTariffCode(),
					'version' => $ruleSet->getVersion(),
					'jurisdiction' => $ruleSet->getJurisdiction(),
					'displayName' => $displayName,
					'validFrom' => $ruleSet->getValidFrom()?->format('Y-m-d'),
					'validTo' => $ruleSet->getValidTo()?->format('Y-m-d'),
					'status' => $ruleSet->getStatus(),
					'statusLabel' => $this->formatTariffRuleSetStatusLabel($ruleSet->getStatus()),
					'activationMode' => $ruleSet->getActivationMode(),
					'referenceModel' => $ruleSet->getReferenceModel(),
					'modulesCount' => count($storedModules),
					'isComplete' => $isComplete,
					'canActivate' => $ruleSet->getStatus() === Constants::TARIFF_RULE_SET_STATUS_DRAFT && $isComplete,
					'assignable' => $ruleSet->getStatus() === Constants::TARIFF_RULE_SET_STATUS_ACTIVE && $isComplete,
				];
			}
			return new JSONResponse(['success' => true, 'ruleSets' => $all]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::getTariffRuleSets failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Failed to load tariff rule sets')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Fetch a single tariff rule set with its modules for the edit modal.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getTariffRuleSet(int $id): JSONResponse
	{
		try {
			$ruleSet = $this->tariffRuleSetMapper->find($id);
		} catch (DoesNotExistException $e) {
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Tariff rule set not found')], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::getTariffRuleSet failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Failed to load tariff rule set')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		$modules = [];
		try {
			foreach ($this->tariffRuleModuleMapper->findByRuleSetId($ruleSet->getId()) as $module) {
				$modules[] = [
					'id' => $module->getId(),
					'moduleType' => $module->getModuleType(),
					'config' => $module->getConfig(),
					'sortOrder' => $module->getSortOrder(),
				];
			}
		} catch (\Throwable $e) {
			// Modules are auxiliary; an empty list is a safe fallback so the modal can still open.
			$modules = [];
		}

		$displayName = trim(sprintf(
			'%s %s%s',
			(string)$ruleSet->getTariffCode(),
			(string)$ruleSet->getVersion(),
			$ruleSet->getJurisdiction() ? ' - ' . (string)$ruleSet->getJurisdiction() : ''
		));

		$storedForValidation = array_map(static fn ($m) => [
			'moduleType' => $m['moduleType'],
			'config' => $m['config'],
		], $modules);
		$isComplete = TariffRuleModuleValidator::validateList($storedForValidation) === [];

		return new JSONResponse(['success' => true, 'ruleSet' => [
			'id' => $ruleSet->getId(),
			'tariffCode' => $ruleSet->getTariffCode(),
			'version' => $ruleSet->getVersion(),
			'jurisdiction' => $ruleSet->getJurisdiction(),
			'displayName' => $displayName,
			'validFrom' => $ruleSet->getValidFrom()?->format('Y-m-d'),
			'validTo' => $ruleSet->getValidTo()?->format('Y-m-d'),
			'status' => $ruleSet->getStatus(),
			'statusLabel' => $this->formatTariffRuleSetStatusLabel($ruleSet->getStatus()),
			'activationMode' => $ruleSet->getActivationMode(),
			'modules' => $modules,
			'isComplete' => $isComplete,
			'canActivate' => $ruleSet->getStatus() === Constants::TARIFF_RULE_SET_STATUS_DRAFT && $isComplete,
			'assignable' => $ruleSet->getStatus() === Constants::TARIFF_RULE_SET_STATUS_ACTIVE && $isComplete,
		]]);
	}

	/**
	 * Delete a tariff rule set. Only DRAFT rule sets may be removed.
	 * Once a set has been activated the audit trail requires it to be retired,
	 * not deleted.
	 */
	#[NoAdminRequired]
	public function deleteTariffRuleSet(int $id): JSONResponse
	{
		try {
			$ruleSet = $this->tariffRuleSetMapper->find($id);
		} catch (DoesNotExistException $e) {
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Tariff rule set not found')], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::deleteTariffRuleSet failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Failed to delete tariff rule set')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		if ($ruleSet->getStatus() !== Constants::TARIFF_RULE_SET_STATUS_DRAFT) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Only draft tariff rule sets can be deleted. Active or retired sets must remain for audit purposes.'),
			], Http::STATUS_CONFLICT);
		}

		// B3 delete guard: a draft set must not be removed while vacation /
		// entitlement layers still reference it — that is exactly how the
		// dangling `tariff_rule_set_id` rows the CleanDanglingTariffRuleSetRefs
		// repair step exists for were produced.
		try {
			$references = $this->tariffRuleSetReferenceCounts($id);
		} catch (\Throwable $e) {
			// Fail closed: if the reference inventory cannot be established,
			// deleting would risk producing dangling rows.
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::deleteTariffRuleSet reference check failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Failed to delete tariff rule set')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		$totalRefs = array_sum($references);
		if ($totalRefs > 0) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->n('This tariff rule set is still referenced by %n vacation or entitlement policy row and cannot be deleted.', 'This tariff rule set is still referenced by %n vacation or entitlement policy rows and cannot be deleted.', $totalRefs),
				'error_code' => 'tariff_rule_set_in_use',
				'references' => $references,
			], Http::STATUS_CONFLICT);
		}

		try {
			$oldValues = $this->tariffRuleSetToAuditValues($ruleSet);
			$this->atomic(function () use ($ruleSet, $id, $oldValues): void {
				$this->tariffRuleModuleMapper->deleteByRuleSetId($ruleSet->getId());
				$this->tariffRuleSetMapper->delete($ruleSet);
				$performedBy = $this->getPerformedBy();
				$this->auditLogMapper->logAction(
					$performedBy,
					'tariff_rule_set_deleted',
					'tariff_rule_set',
					$id,
					$oldValues,
					null,
					$performedBy
				);
			}, $this->db);
			return new JSONResponse(['success' => true]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in AdminController::deleteTariffRuleSet: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Failed to delete tariff rule set')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	public function createTariffRuleSet(): JSONResponse
	{
		try {
			$params = $this->request->getParams();
			$rejected = $this->rejectForbiddenTariffRuleSetRequestFields(
				$params,
				['status', 'createdAt', 'updatedAt'],
				$this->l10n->t('Some request fields are not allowed when creating a tariff rule set.'),
			);
			if ($rejected !== null) {
				return $rejected;
			}
			$ruleSet = new TariffRuleSet();
			$ruleSet->setTariffCode($this->normalizeTariffIdentity((string)($params['tariffCode'] ?? '')));
			$ruleSet->setVersion($this->normalizeTariffIdentity((string)($params['version'] ?? '')));
			$ruleSet->setJurisdiction(isset($params['jurisdiction']) ? $this->normalizeTariffIdentity((string)$params['jurisdiction']) : null);
			if ($ruleSet->getJurisdiction() === '') {
				$ruleSet->setJurisdiction(null);
			}
			// Invalid dates are client errors (400), not server errors (500):
			// \DateTime throws on garbage input such as "not-a-date".
			$dateErrors = [];
			$validFrom = null;
			if (isset($params['validFrom']) && trim((string)$params['validFrom']) !== '') {
				try {
					$validFrom = new \DateTime((string)$params['validFrom']);
				} catch (\Throwable) {
					$dateErrors['validFrom'] = 'Valid from must be a valid date';
				}
			}
			$validTo = null;
			if (isset($params['validTo']) && trim((string)$params['validTo']) !== '') {
				try {
					$validTo = new \DateTime((string)$params['validTo']);
				} catch (\Throwable) {
					$dateErrors['validTo'] = 'Valid to must be a valid date';
				}
			}
			$ruleSet->setValidFrom($validFrom ?? new \DateTime($this->timeZoneService()->nowInStorage()->format('Y-01-01')));
			$ruleSet->setValidTo($validTo);
			$ruleSet->setActivationMode((string)($params['activationMode'] ?? 'immediate'));
			// New rule sets are always created as drafts. Status transitions are
			// only allowed through activate/retire so module completeness and
			// overlapping-active-set handling cannot be bypassed via POST.
			$ruleSet->setStatus(Constants::TARIFF_RULE_SET_STATUS_DRAFT);
			$ruleSet->setReferenceModel(isset($params['referenceModel']) ? json_encode($params['referenceModel']) : null);
			$ruleSet->setCreatedAt($this->timeZoneService()->nowInStorage());
			$ruleSet->setUpdatedAt($this->timeZoneService()->nowInStorage());
			$errors = $ruleSet->validate();
			$modules = $this->normalizeTariffModulesPayload(is_array($params['modules'] ?? null) ? $params['modules'] : []);
			$moduleErrors = TariffRuleModuleValidator::validateList($modules);
			$errors = array_merge($errors, $moduleErrors, $dateErrors);
			if (!empty($errors)) {
				$translatedErrors = $this->translateFieldErrors($errors);
				return new JSONResponse([
					'success' => false,
					'error' => $this->summarizeLayeredValidationUserMessage($translatedErrors, 'Validation failed'),
					'errors' => $translatedErrors,
				], Http::STATUS_BAD_REQUEST);
			}
			$duplicate = $this->tariffRuleSetMapper->findByCodeAndVersion($ruleSet->getTariffCode(), $ruleSet->getVersion());
			if ($duplicate !== null) {
				return $this->duplicateTariffRuleSetResponse($duplicate);
			}
			try {
				// Rule set + its modules + the audit entry are written as one
				// atomic unit: if module persistence fails, the rule set row is
				// rolled back instead of being left as an orphan draft that
				// blocks every later retry with a 409.
				return $this->atomic(function () use ($ruleSet, $modules): JSONResponse {
					$saved = $this->tariffRuleSetMapper->insert($ruleSet);
					$moduleSnapshot = $this->persistTariffRuleModules($saved->getId(), $modules);
					$performedBy = $this->getPerformedBy();
					$this->auditLogMapper->logAction(
						$performedBy,
						'tariff_rule_set_created',
						'tariff_rule_set',
						$saved->getId(),
						null,
						$this->tariffRuleSetToAuditValues($saved) + ['modules' => $moduleSnapshot],
						$performedBy
					);
					return new JSONResponse(['success' => true, 'ruleSetId' => $saved->getId()], Http::STATUS_CREATED);
				}, $this->db);
			} catch (\Throwable $insertException) {
				// Re-query only after the transaction has been rolled back, so
				// the lookup never runs inside an aborted transaction (Postgres).
				if ($this->isUniqueConstraintViolation($insertException)) {
					$raceDuplicate = $this->tariffRuleSetMapper->findByCodeAndVersion($ruleSet->getTariffCode(), $ruleSet->getVersion());
					if ($raceDuplicate !== null) {
						return $this->duplicateTariffRuleSetResponse($raceDuplicate);
					}
				}
				throw $insertException;
			}
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in AdminController::createTariffRuleSet: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Failed to create tariff rule set')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	public function updateTariffRuleSet(int $id): JSONResponse
	{
		try {
			$ruleSet = $this->tariffRuleSetMapper->find($id);
			if ($ruleSet->getStatus() !== Constants::TARIFF_RULE_SET_STATUS_DRAFT) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Only draft tariff rule sets can be edited. Active or retired sets are kept unchanged for audit purposes.'),
				], Http::STATUS_BAD_REQUEST);
			}
			$oldValues = $this->tariffRuleSetToAuditValues($ruleSet);
			$params = $this->request->getParams();
			$rejected = $this->rejectForbiddenTariffRuleSetRequestFields(
				$params,
				['status', 'tariffCode', 'version', 'createdAt', 'updatedAt'],
				$this->l10n->t('Some request fields cannot be changed when updating a tariff rule set.'),
			);
			if ($rejected !== null) {
				return $rejected;
			}
			// Invalid dates are client errors (400), not server errors (500).
			$dateErrors = [];
			if (isset($params['validFrom'])) {
				try {
					$ruleSet->setValidFrom(new \DateTime((string)$params['validFrom']));
				} catch (\Throwable) {
					$dateErrors['validFrom'] = 'Valid from must be a valid date';
				}
			}
			if (array_key_exists('validTo', $params)) {
				if (!empty($params['validTo'])) {
					try {
						$ruleSet->setValidTo(new \DateTime((string)$params['validTo']));
					} catch (\Throwable) {
						$dateErrors['validTo'] = 'Valid to must be a valid date';
					}
				} else {
					$ruleSet->setValidTo(null);
				}
			}
			if (isset($params['activationMode'])) {
				$ruleSet->setActivationMode((string)$params['activationMode']);
			}
			// Status transitions are deliberately NOT editable here: a draft can
			// only become active/retired through the dedicated activate/retire
			// endpoints, which enforce module completeness and close the validity
			// window of any overlapping active set. Allowing a raw status change
			// via PUT would let an admin create two simultaneously-active sets
			// for the same tariff code (ambiguous, audit-breaking entitlement).
			if (isset($params['referenceModel'])) {
				$ruleSet->setReferenceModel(json_encode($params['referenceModel']));
			}
			if (isset($params['jurisdiction'])) {
				$jurisdiction = $this->normalizeTariffIdentity((string)$params['jurisdiction']);
				$ruleSet->setJurisdiction($jurisdiction !== '' ? $jurisdiction : null);
			}
			$ruleSet->setUpdatedAt($this->timeZoneService()->nowInStorage());
			$errors = $ruleSet->validate();
			$replaceModules = isset($params['modules']) && is_array($params['modules']);
			$modules = [];
			if ($replaceModules) {
				$modules = $this->normalizeTariffModulesPayload($params['modules']);
				$moduleErrors = TariffRuleModuleValidator::validateList($modules);
				$errors = array_merge($errors, $moduleErrors);
			}
			$errors = array_merge($errors, $dateErrors);
			if (!empty($errors)) {
				$translatedErrors = $this->translateFieldErrors($errors);
				return new JSONResponse([
					'success' => false,
					'error' => $this->summarizeLayeredValidationUserMessage($translatedErrors, 'Validation failed'),
					'errors' => $translatedErrors,
				], Http::STATUS_BAD_REQUEST);
			}
			// Header changes and the full module replacement must commit together,
			// so a mid-write failure can never leave a draft without its modules.
			$this->atomic(function () use ($ruleSet, $replaceModules, $modules, $oldValues): void {
				$this->tariffRuleSetMapper->update($ruleSet);
				$moduleSnapshot = [];
				if ($replaceModules) {
					$this->tariffRuleModuleMapper->deleteByRuleSetId($ruleSet->getId());
					$moduleSnapshot = $this->persistTariffRuleModules($ruleSet->getId(), $modules);
				}
				$performedBy = $this->getPerformedBy();
				$this->auditLogMapper->logAction(
					$performedBy,
					'tariff_rule_set_updated',
					'tariff_rule_set',
					$ruleSet->getId(),
					$oldValues,
					$this->tariffRuleSetToAuditValues($ruleSet) + ($moduleSnapshot ? ['modules' => $moduleSnapshot] : []),
					$performedBy
				);
			}, $this->db);
			return new JSONResponse(['success' => true]);
		} catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Tariff rule set not found')], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in AdminController::updateTariffRuleSet: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Failed to update tariff rule set')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	public function activateTariffRuleSet(int $id): JSONResponse
	{
		try {
			$ruleSet = $this->tariffRuleSetMapper->find($id);
			if ($ruleSet->getStatus() !== Constants::TARIFF_RULE_SET_STATUS_DRAFT) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Only draft tariff rule sets can be activated.'),
				], Http::STATUS_CONFLICT);
			}
			$storedModules = [];
			foreach ($this->tariffRuleModuleMapper->findByRuleSetId($ruleSet->getId()) as $module) {
				$storedModules[] = [
					'moduleType' => $module->getModuleType(),
					'config' => $module->getConfig(),
				];
			}
			$moduleErrors = TariffRuleModuleValidator::validateList($storedModules);
			if ($moduleErrors !== []) {
				$translatedErrors = $this->translateFieldErrors($moduleErrors);
				return new JSONResponse([
					'success' => false,
					'error' => $this->summarizeLayeredValidationUserMessage($translatedErrors, 'Cannot activate an incomplete tariff rule set'),
					'errors' => $translatedErrors,
				], Http::STATUS_BAD_REQUEST);
			}
			$now = new \DateTimeImmutable('today');
			$activationStartDate = $this->resolveActivationStartDate($ruleSet->getActivationMode(), $now);
			$validFrom = $ruleSet->getValidFrom();
			if ($validFrom < new \DateTime($activationStartDate->format('Y-m-d'))) {
				$ruleSet->setValidFrom(new \DateTime($activationStartDate->format('Y-m-d')));
			}
			$validTo = $ruleSet->getValidTo();
			if ($validTo !== null && $validTo < $ruleSet->getValidFrom()) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Rule set validity window is invalid')
				], Http::STATUS_BAD_REQUEST);
			}

			// The handoff boundary is the new set's *effective* start, i.e. its
			// (possibly forward-adjusted) validFrom — never the bare activation
			// date. With a future-dated validFrom this keeps the outgoing set in
			// force right up to the day before the new one begins, leaving no
			// coverage gap and no overlap.
			$effectiveStart = new \DateTimeImmutable($ruleSet->getValidFrom()->format('Y-m-d'));

			// Closing the validity window of any overlapping active rule set and
			// promoting this draft to active must happen together: a partial
			// failure here would otherwise leave two active rule sets for the
			// same tariff code (an ambiguous, security-relevant state).
			$this->atomic(function () use ($ruleSet, $effectiveStart): void {
				$activeWithSameCode = $this->tariffRuleSetMapper->findActiveByTariffCode($ruleSet->getTariffCode());
				foreach ($activeWithSameCode as $activeRuleSet) {
					if ($activeRuleSet->getId() === $ruleSet->getId()) {
						continue;
					}
					$endBeforeActivation = $effectiveStart->modify('-1 day');
					if ($activeRuleSet->getValidTo() === null || $activeRuleSet->getValidTo() >= $effectiveStart) {
						if ($endBeforeActivation < new \DateTimeImmutable($activeRuleSet->getValidFrom()->format('Y-m-d'))) {
							$activeRuleSet->setStatus(Constants::TARIFF_RULE_SET_STATUS_RETIRED);
							$activeRuleSet->setValidTo(new \DateTime($activeRuleSet->getValidFrom()->format('Y-m-d')));
						} else {
							$activeRuleSet->setValidTo(new \DateTime($endBeforeActivation->format('Y-m-d')));
						}
						$activeRuleSet->setUpdatedAt($this->timeZoneService()->nowInStorage());
						$this->tariffRuleSetMapper->update($activeRuleSet);
					}
				}

				$oldValues = $this->tariffRuleSetToAuditValues($ruleSet);
				$ruleSet->setStatus(Constants::TARIFF_RULE_SET_STATUS_ACTIVE);
				$ruleSet->setUpdatedAt($this->timeZoneService()->nowInStorage());
				$this->tariffRuleSetMapper->update($ruleSet);
				$performedBy = $this->getPerformedBy();
				$this->auditLogMapper->logAction(
					$performedBy,
					'tariff_rule_set_activated',
					'tariff_rule_set',
					$ruleSet->getId(),
					$oldValues,
					$this->tariffRuleSetToAuditValues($ruleSet),
					$performedBy
				);
			}, $this->db);
			return new JSONResponse(['success' => true]);
		} catch (DoesNotExistException $e) {
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Tariff rule set not found')], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in AdminController::activateTariffRuleSet: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Failed to activate tariff rule set')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	public function retireTariffRuleSet(int $id): JSONResponse
	{
		try {
			$ruleSet = $this->tariffRuleSetMapper->find($id);
			if ($ruleSet->getStatus() !== Constants::TARIFF_RULE_SET_STATUS_ACTIVE) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Only active tariff rule sets can be retired.'),
				], Http::STATUS_CONFLICT);
			}
			$oldValues = $this->tariffRuleSetToAuditValues($ruleSet);
			$ruleSet->setStatus(Constants::TARIFF_RULE_SET_STATUS_RETIRED);
			$ruleSet->setUpdatedAt($this->timeZoneService()->nowInStorage());
			$this->atomic(function () use ($ruleSet, $oldValues): void {
				$this->tariffRuleSetMapper->update($ruleSet);
				$performedBy = $this->getPerformedBy();
				$this->auditLogMapper->logAction(
					$performedBy,
					'tariff_rule_set_retired',
					'tariff_rule_set',
					$ruleSet->getId(),
					$oldValues,
					$this->tariffRuleSetToAuditValues($ruleSet),
					$performedBy
				);
			}, $this->db);
			return new JSONResponse(['success' => true]);
		} catch (DoesNotExistException $e) {
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Tariff rule set not found')], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in AdminController::retireTariffRuleSet: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Failed to retire tariff rule set')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	public function assignVacationPolicy(string $userId): JSONResponse
	{
		try {
			$data = $this->adminUserProfileUpdateService->applyVacationPolicy(
				$userId,
				$this->request->getParams(),
				$this->getPerformedBy()
			);
			$status = !empty($data['created']) ? Http::STATUS_CREATED : Http::STATUS_OK;
			unset($data['created'], $data['updated']);
			return new JSONResponse(array_merge(['success' => true], $data), $status);
		} catch (AdminUserProfileUpdateException $e) {
			return $this->profileUpdateExceptionResponse($e);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::assignVacationPolicy failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Failed to assign vacation policy')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Update per-user overtime Stichtag and opening balance (Eröffnungssaldo).
	 */
	#[NoAdminRequired]
	public function updateUserOvertimeSettings(string $userId): JSONResponse
	{
		try {
			$data = $this->adminUserProfileUpdateService->applyOvertimeSettings(
				$userId,
				$this->request->getParams(),
				$this->getPerformedBy()
			);
			return new JSONResponse(array_merge(['success' => true], $data));
		} catch (AdminUserProfileUpdateException $e) {
			return $this->profileUpdateExceptionResponse($e);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('updateUserOvertimeSettings failed', ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Failed to update overtime settings'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * List audited overtime balance adjustments (Nullung / manual payout ledger).
	 */
	#[NoAdminRequired]
	public function listUserOvertimeAdjustments(string $userId): JSONResponse
	{
		try {
			if ($this->userManager->get($userId) === null) {
				return new JSONResponse(['success' => false, 'error' => $this->l10n->t('User not found')], Http::STATUS_NOT_FOUND);
			}
			$yearRaw = $this->request->getParam('year');
			$year = $yearRaw !== null && $yearRaw !== '' ? (int)$yearRaw : null;
			$limit = max(1, min(100, (int)($this->request->getParam('limit') ?? 50)));
			$offset = max(0, (int)($this->request->getParam('offset') ?? 0));
			$svc = $this->overtimeAdjustmentService();
			$data = $svc->listForUser($userId, $year, $limit, $offset);
			return new JSONResponse(array_merge(['success' => true], $data));
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('listUserOvertimeAdjustments failed', ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Failed to load overtime adjustments'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Create an audited overtime balance adjustment. Does not change time entries.
	 */
	#[NoAdminRequired]
	public function createUserOvertimeAdjustment(string $userId): JSONResponse
	{
		try {
			if ($this->userManager->get($userId) === null) {
				return new JSONResponse(['success' => false, 'error' => $this->l10n->t('User not found')], Http::STATUS_NOT_FOUND);
			}
			$params = $this->request->getParams();
			$hoursRaw = str_replace(',', '.', trim((string)($params['hoursDelta'] ?? $params['hours_delta'] ?? '')));
			if ($hoursRaw === '' || !is_numeric($hoursRaw)) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Hours delta must be a number (use negative to reduce the balance).'),
				], Http::STATUS_BAD_REQUEST);
			}
			$reason = trim((string)($params['reasonCode'] ?? $params['reason_code'] ?? \OCA\ArbeitszeitCheck\Db\OvertimeAdjustment::REASON_CUSTOM));
			$note = isset($params['note']) ? (string)$params['note'] : null;
			$svc = $this->overtimeAdjustmentService();
			$result = $svc->createAdjustment(
				$userId,
				(float)$hoursRaw,
				$reason,
				$note,
				$this->getPerformedBy()
			);
			return new JSONResponse(array_merge(['success' => true], $result), Http::STATUS_CREATED);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t($e->getMessage())], Http::STATUS_BAD_REQUEST);
		} catch (\OCP\Lock\LockedException $e) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('This overtime balance is being updated by another request. Please wait a moment and try again.'),
				'code' => 'OVERTIME_BALANCE_BUSY',
			], Http::STATUS_CONFLICT);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('createUserOvertimeAdjustment failed', ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Failed to create overtime adjustment'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Zero the employee overtime Saldo via one compensating ledger row (Nullung).
	 */
	#[NoAdminRequired]
	public function resetUserOvertimeBalance(string $userId): JSONResponse
	{
		try {
			if ($this->userManager->get($userId) === null) {
				return new JSONResponse(['success' => false, 'error' => $this->l10n->t('User not found')], Http::STATUS_NOT_FOUND);
			}
			$note = $this->request->getParam('note');
			$svc = $this->overtimeAdjustmentService();
			$result = $svc->resetBalanceToZero(
				$userId,
				$this->getPerformedBy(),
				is_string($note) ? $note : null
			);
			return new JSONResponse(array_merge(['success' => true], $result));
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t($e->getMessage())], Http::STATUS_BAD_REQUEST);
		} catch (\OCP\Lock\LockedException $e) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('This overtime balance is being updated by another request. Please wait a moment and try again.'),
				'code' => 'OVERTIME_BALANCE_BUSY',
			], Http::STATUS_CONFLICT);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('resetUserOvertimeBalance failed', ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Failed to reset overtime balance'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Update per-user time recording methods (clock stamping / manual entries).
	 */
	#[NoAdminRequired]
	public function updateUserTimeCaptureSettings(string $userId): JSONResponse
	{
		try {
			$data = $this->adminUserProfileUpdateService->applyTimeCaptureSettings(
				$userId,
				$this->request->getParams(),
				$this->getPerformedBy()
			);
			return new JSONResponse(array_merge(['success' => true], $data));
		} catch (AdminUserProfileUpdateException $e) {
			return $this->profileUpdateExceptionResponse($e);
		} catch (BusinessRuleException $e) {
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t($e->getMessage())], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('updateUserTimeCaptureSettings failed', ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Failed to update time recording settings'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	public function simulateVacationPolicy(): JSONResponse
	{
		try {
			$params = $this->request->getParams();
			$userId = (string)($params['userId'] ?? '');
			if ($userId === '') {
				return new JSONResponse(['success' => false, 'error' => $this->l10n->t('User ID is required')], Http::STATUS_BAD_REQUEST);
			}
			// REQ-EC-10 / IDOR guard: verify the simulated user actually exists.
			// Without this an admin probing a typo'd UID would get a synthetic
			// "legacy fallback 25 d." result and we would have no clean way to
			// distinguish "no policy configured" from "no such user".
			if ($this->userManager->get($userId) === null) {
				return new JSONResponse(['success' => false, 'error' => $this->l10n->t('User not found')], Http::STATUS_NOT_FOUND);
			}
			[$asOfDate, $asOfErr] = $this->parseStrictYmdDateParam((string)($params['asOfDate'] ?? date('Y-m-d')));
			if ($asOfErr !== null) {
				return $asOfErr;
			}
			[$employmentStart, $employmentEnd, $employmentErr] = $this->resolveSimulateEmploymentDates($userId, $params);
			if ($employmentErr !== null) {
				return $employmentErr;
			}
			$draftPolicy = $params['draftPolicy'] ?? null;
			// REQ-WF-05: optional hypothetical team membership for what-if
			// scenarios ("what would this user's entitlement be if we moved
			// them to team X?"). Accepts a list of team IDs; engine treats
			// them as L2 membership candidates for *this call only* (no
			// persistence). Invalid / unknown IDs are silently filtered out
			// so admins can pass mixed UI state without an error 400.
			$hypotheticalTeamIds = null;
			if (isset($params['hypotheticalTeamIds']) && is_array($params['hypotheticalTeamIds'])) {
				$hypotheticalTeamIds = [];
				foreach ($params['hypotheticalTeamIds'] as $raw) {
					if ($raw === null || $raw === '') {
						continue;
					}
					$tid = (int)$raw;
					if ($tid > 0) {
						$hypotheticalTeamIds[] = $tid;
					}
				}
				$hypotheticalTeamIds = array_values(array_unique($hypotheticalTeamIds));
			}
			if ($hypotheticalTeamIds !== null) {
				$this->vacationEntitlementEngine->setHypotheticalTeams($userId, $hypotheticalTeamIds);
			}
			try {
				if (is_array($draftPolicy)) {
					$policy = new UserVacationPolicyAssignment();
					$policy->setUserId($userId);
					$draftMode = (string)($draftPolicy['vacationMode'] ?? Constants::VACATION_MODE_MANUAL_FIXED);
					$draftInherit = !empty($draftPolicy['inheritLowerLayers'])
						|| $draftMode === Constants::VACATION_MODE_INHERIT;
					if ($draftInherit) {
						$draftMode = Constants::VACATION_MODE_INHERIT;
					}
					$policy->setVacationMode($draftMode);
					$draftManual = null;
					if (!$draftInherit && isset($draftPolicy['manualDays'])) {
						$draftManual = $this->parseDecimalInput($draftPolicy['manualDays'], 0.0);
						// Bachus: simulator draft is always calendar days; store unit may be hours.
						$draftManual = $this->vacationUnitService()->adminDaysToStoredAmount($draftManual);
					}
					$policy->setManualDays($draftManual);
					$policy->setTariffRuleSetId(
						$draftInherit
							? null
							: (isset($draftPolicy['tariffRuleSetId']) && $draftPolicy['tariffRuleSetId'] !== '' ? (int)$draftPolicy['tariffRuleSetId'] : null)
					);
					$policy->setOverrideReason(isset($draftPolicy['overrideReason']) ? trim((string)$draftPolicy['overrideReason']) : null);
					$policy->setInheritLowerLayers($draftInherit);
					$policy->setEffectiveFrom($asOfDate);
					$policy->setEffectiveTo(null);
					$policy->setCreatedBy('simulation');
					$policy->setCreatedAt($this->timeZoneService()->nowInStorage());
					$policy->setUpdatedAt($this->timeZoneService()->nowInStorage());
					$errors = $policy->validate();
					// A manual exception still needs a reason before it can be saved.
					// The day count does not depend on that text, so the preview
					// must run while the reason field is still empty.
					unset($errors['overrideReason']);
					if (!empty($errors)) {
						$translatedErrors = [];
						foreach ($errors as $field => $message) {
							$translatedErrors[$field] = $this->l10n->t($message);
						}
						return new JSONResponse([
							'success' => false,
							'error' => $this->l10n->t('Validation failed'),
							'errors' => $translatedErrors,
						], Http::STATUS_BAD_REQUEST);
					}
					$result = $this->vacationEntitlementEngine->computeForPolicy($userId, $policy, $asOfDate);
				} else {
					$result = $this->vacationEntitlementEngine->computeForDate($userId, $asOfDate);
				}
			} finally {
				if ($hypotheticalTeamIds !== null) {
					$this->vacationEntitlementEngine->clearHypotheticalTeams($userId);
				}
			}

			$fullYearDays = $this->vacationEntitlementEngine->roundDays((float)$result['days']);
			$simYear = (int)$asOfDate->format('Y');
			$proration = VacationProrationService::computeProration(
				$simYear,
				$fullYearDays,
				$employmentStart,
				$employmentEnd,
				$this->vacationProrationService->getConfiguredMethod()
			);

			return new JSONResponse([
				'success' => true,
				'userId' => $userId,
				'asOfDate' => $asOfDate->format('Y-m-d'),
				// Full calendar-year entitlement from the policy engine (layer sim).
				'effectiveEntitlementDays' => $fullYearDays,
				'fullYearEntitlementDays' => $fullYearDays,
				'proratedEntitlementDays' => (float)$proration['days'],
				'prorated' => (bool)$proration['prorated'],
				'prorationMethod' => (string)$proration['method'],
				'monthsCovered' => (int)$proration['months_covered'],
				'employedInYear' => (bool)$proration['employed_in_year'],
				'source' => $result['source'],
				'ruleSetId' => $result['ruleSetId'],
				'hypotheticalTeamIds' => $hypotheticalTeamIds,
				'calculationTrace' => $result['trace'],
				'prorationTrace' => $proration,
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('simulateVacationPolicy failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Failed to simulate vacation policy')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/* ====================================================================
	 * Layered vacation entitlement (L0 / L1 / L2) admin endpoints
	 *
	 * Authorisation: AdminController is server-admin / app-admin gated by
	 * AppAdminMiddleware (#[NoAdminRequired] + PermissionService::isAdmin).
	 * Delegated HR managers are NOT allowed to mutate organisation or
	 * model defaults — REQ-SEC-03. Future delegation work must align with
	 * `TeamManagerMapper` instead of weakening this gate.
	 * ==================================================================== */

	/**
	 * GET — Full overview of the layered configuration for the admin UI.
	 */
	#[NoAdminRequired]
	public function getVacationLayers(): JSONResponse
	{
		try {
			$asOfRaw = trim((string)($this->request->getParam('asOfDate') ?? date('Y-m-d')));
			[$asOfDate, $asOfErr] = $this->parseStrictYmdDateParam($asOfRaw);
			if ($asOfErr !== null) {
				return $asOfErr;
			}
			$orgDefaults = $this->layeredVacationDefaultsService->listOrgDefaults();
			$activeOrg = $this->layeredVacationDefaultsService->getActiveOrgDefault($asOfDate);
			$modelDefaults = $this->layeredVacationDefaultsService->listModelDefaults();
			$teamPolicies = $this->layeredVacationDefaultsService->listTeamPolicies();
			$models = $this->workingTimeModelMapper->findAll();
			$teams = $this->teamMapper->findAll();
			$rulesets = $this->tariffRuleSetMapper->findAllOrdered();

			$present = fn ($e) => $this->layeredVacationDefaultsService->presentLayerSummary($e->getSummary());

			return new JSONResponse([
				'success' => true,
				'feature' => [
					'layeredEnabled' => $this->vacationEntitlementEngine->isLayeredEnabled(),
				],
				'asOfDate' => $asOfDate->format('Y-m-d'),
				'org' => [
					'active' => $activeOrg ? $present($activeOrg) : null,
					'history' => array_map($present, $orgDefaults),
				],
				'model' => [
					'defaults' => array_map($present, $modelDefaults),
					'availableModels' => array_map(static fn ($m) => [
						'id' => $m->getId(),
						'name' => $m->getName(),
						'workDaysPerWeek' => $m->getWorkDaysPerWeek(),
					], $models),
				],
				'team' => [
					'policies' => array_map($present, $teamPolicies),
					'availableTeams' => array_map(static fn ($t) => [
						'id' => $t->getId(),
						'name' => $t->getName(),
						'parentId' => $t->getParentId(),
					], $teams),
				],
				'ruleSets' => array_map(function ($r) {
					return [
						'id' => $r->getId(),
						'tariffCode' => $r->getTariffCode(),
						'version' => $r->getVersion(),
						'status' => $r->getStatus(),
						'statusLabel' => $this->formatTariffRuleSetStatusLabel($r->getStatus()),
					];
				}, $rulesets),
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('getVacationLayers failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Could not load vacation entitlement layers')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	public function saveOrgVacationDefault(): JSONResponse
	{
		return $this->handleLayeredSave(function () {
			$payload = $this->request->getParams();
			$saved = $this->layeredVacationDefaultsService->upsertOrgDefault($payload, $this->getPerformedBy());
			return $saved->getSummary();
		});
	}

	#[NoAdminRequired]
	public function deleteOrgVacationDefault(int $id): JSONResponse
	{
		return $this->handleLayeredDelete(function () use ($id) {
			$this->layeredVacationDefaultsService->deleteOrgDefault($id, $this->getPerformedBy());
		});
	}

	#[NoAdminRequired]
	public function saveModelVacationDefault(): JSONResponse
	{
		return $this->handleLayeredSave(function () {
			$payload = $this->request->getParams();
			$saved = $this->layeredVacationDefaultsService->upsertModelDefault($payload, $this->getPerformedBy());
			return $saved->getSummary();
		});
	}

	#[NoAdminRequired]
	public function deleteModelVacationDefault(int $id): JSONResponse
	{
		return $this->handleLayeredDelete(function () use ($id) {
			$this->layeredVacationDefaultsService->deleteModelDefault($id, $this->getPerformedBy());
		});
	}

	#[NoAdminRequired]
	public function saveTeamVacationPolicy(): JSONResponse
	{
		return $this->handleLayeredSave(function () {
			$payload = $this->request->getParams();
			$saved = $this->layeredVacationDefaultsService->upsertTeamPolicy($payload, $this->getPerformedBy());
			return $saved->getSummary();
		});
	}

	#[NoAdminRequired]
	public function deleteTeamVacationPolicy(int $id): JSONResponse
	{
		return $this->handleLayeredDelete(function () use ($id) {
			$this->layeredVacationDefaultsService->deleteTeamPolicy($id, $this->getPerformedBy());
		});
	}

	/**
	 * Impact preview for vacation-layer writes (REQ-UX-03).
	 *
	 * Used by the admin UI to display "this change will affect ~N users"
	 * before the admin clicks Save. The endpoint is read-only and never
	 * acquires the write lock; the returned `affected_user_count` is an
	 * upper bound based on current assignments, not a full re-simulation.
	 *
	 * Query params:
	 *  - `scope`: one of `org`, `model`, `team`
	 *  - `targetId`: required for `model` / `team`
	 *
	 * Authorisation: app-admin only (`#[NoAdminRequired]` + AppAdminMiddleware).
	 */
	#[NoAdminRequired]
	public function previewVacationLayerImpact(): JSONResponse
	{
		try {
			$scope = trim((string)($this->request->getParam('scope') ?? ''));
			$targetIdRaw = $this->request->getParam('targetId');
			$targetId = ($targetIdRaw === null || $targetIdRaw === '') ? null : (int)$targetIdRaw;
			$preview = $this->layeredVacationDefaultsService->previewImpact($scope, $targetId);
			$scopeNorm = strtolower((string)($preview['scope'] ?? $scope));
			$preview['note'] = match ($scopeNorm) {
				'org' => $this->l10n->t('Upper bound: counts users without an L1/L2/L3 override at all. Some users may still be served by a higher layer.'),
				'model' => $this->l10n->t('Counts active assignments of this working time model. Users with an L2/L3 override will not be re-resolved by an L1 change.'),
				'team' => $this->l10n->t('Counts members of the team and its descendants. Users with an L3 override will not be re-resolved by an L2 change.'),
				default => (string)($preview['note'] ?? ''),
			};
			return new JSONResponse(['success' => true, 'data' => $preview]);
		} catch (LayeredVacationValidationException $e) {
			$translatedFieldErrors = $this->translateFieldErrors($e->fieldErrors);
			return new JSONResponse([
				'success' => false,
				'error' => $this->summarizeLayeredValidationUserMessage($translatedFieldErrors, $e->getMessage()),
				'errors' => $translatedFieldErrors,
			], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('previewVacationLayerImpact failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Impact preview failed')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Impact preview for the paid-break controls on the working-time-model
	 * editor (NH-03): how many users/entries a flag-or-cap save would touch.
	 *
	 * Counts the exact scope the recompute job scans — every assignment row
	 * of the model (current and historical) and the entries inside each
	 * window. Read-only; safe to call while editing, before any write.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getPaidBreakImpact(int $id): JSONResponse
	{
		try {
			$model = $this->workingTimeModelMapper->find($id);

			// Personal models are managed through the employee profile, not
			// through global model CRUD — same 404 as a missing row so the id
			// cannot be used as an existence oracle.
			if ($model->isPersonal()) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Working time model not found')
				], Http::STATUS_NOT_FOUND);
			}

			// Collect half-open [start, end+1d) windows per user, then merge
			// overlaps: the recompute job scans each user's entries once, so
			// overlapping assignment rows must not double-count entries.
			$windowsByUser = [];
			foreach ($this->userWorkingTimeModelMapper->findByWorkingTimeModel($model->getId(), false) as $assignment) {
				$end = $assignment->getEndDate();
				$windowsByUser[$assignment->getUserId()][] = [
					$assignment->getStartDate(),
					$end !== null ? (clone $end)->modify('+1 day') : null,
				];
			}

			$entries = 0;
			foreach ($windowsByUser as $userId => $windows) {
				usort($windows, static function (array $a, array $b): int {
					if ($a[0] === null) {
						return $b[0] === null ? 0 : -1;
					}
					return $b[0] === null ? 1 : ($a[0] <=> $b[0]);
				});
				$merged = [];
				foreach ($windows as [$ws, $we]) {
					$last = count($merged) - 1;
					if ($last < 0) {
						$merged[] = [$ws, $we];
						continue;
					}
					[$ms, $me] = $merged[$last];
					if ($me === null) {
						continue; // open-ended window swallows the rest
					}
					if ($ws === null || $ws <= $me) {
						// Overlapping or adjacent — extend (null end = open).
						if ($we === null || $we > $me) {
							$merged[$last][1] = $we;
						}
						if ($ws === null) {
							$merged[$last][0] = null;
						}
						continue;
					}
					$merged[] = [$ws, $we];
				}
				foreach ($merged as [$ms, $me]) {
					$entries += $this->timeEntryMapper->countByUserStartBetween($userId, $ms, $me);
				}
			}

			return new JSONResponse([
				'success' => true,
				'data' => [
					'modelId' => $model->getId(),
					'affected_user_count' => count($windowsByUser),
					'affected_entry_count' => $entries,
				],
			]);
		} catch (DoesNotExistException $e) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Working time model not found'),
			], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::getPaidBreakImpact failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Impact preview failed'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Legacy user-search endpoint (vacation-layers simulator and older integrations).
	 *
	 * Delegates to {@see getUsersForPicker()} so behaviour matches
	 * {@code GET /api/admin/users?picker=1} (enabled users only, min search length).
	 *
	 * Authorisation: app-admin only (`#[NoAdminRequired]` + AppAdminMiddleware).
	 */
	#[NoAdminRequired]
	public function searchVacationLayersUsers(): JSONResponse
	{
		try {
			$search = PeopleSearchQuery::fromRequest($this->request);
			$limit = (int)($this->request->getParam('limit') ?? 10);

			return $this->getUsersForPicker($search, $limit);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('searchVacationLayersUsers failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('User search failed')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Translate the field-error map returned by the layered service into
	 * the same l10n-translated shape the existing assignVacationPolicy
	 * endpoint emits, so the admin JS form-error renderer can be reused.
	 *
	 * @param array<string, string> $errors
	 * @return array<string, string>
	 */
	private function translateFieldErrors(array $errors): array
	{
		$translated = [];
		foreach ($errors as $field => $message) {
			if ($field === 'effectiveFrom'
				&& preg_match(
					'/^Overlaps existing organisation default #(\d+) \((.+)\)\. Adjust the date range or delete the existing row\.$/',
					$message,
					$m
				)) {
				$translated[$field] = $this->l10n->t(
					'Overlaps existing organisation default %1$d (%2$s). Adjust the date range or delete the existing row.',
					[(int)$m[1], (string)$m[2]]
				);
				continue;
			}
			$translated[$field] = $this->l10n->t($message);
		}
		return $translated;
	}

	/**
	 * Human-readable tariff rule set lifecycle label for JSON APIs (admin UI).
	 */
	private function formatTariffRuleSetStatusLabel(string $status): string
	{
		return match ($status) {
			Constants::TARIFF_RULE_SET_STATUS_DRAFT => $this->l10n->t('Draft'),
			Constants::TARIFF_RULE_SET_STATUS_ACTIVE => $this->l10n->t('Active'),
			Constants::TARIFF_RULE_SET_STATUS_RETIRED => $this->l10n->t('Retired'),
			default => $this->l10n->t('Unknown tariff rule set status (%s)', [$status]),
		};
	}

	/**
	 * Reject payloads that attempt to set fields owned by other workflow steps
	 * (status transitions, immutable identity, system timestamps).
	 *
	 * @param list<string> $forbiddenFields
	 */
	private function rejectForbiddenTariffRuleSetRequestFields(
		array $params,
		array $forbiddenFields,
		string $summaryMessage,
	): ?JSONResponse {
		$fieldErrors = [];
		foreach ($forbiddenFields as $field) {
			if (!array_key_exists($field, $params)) {
				continue;
			}
			$fieldErrors[$field] = match ($field) {
				'status' => $this->l10n->t('Status can only be changed via Activate or Retire.'),
				'tariffCode', 'version' => $this->l10n->t('Tariff code and version are fixed after creation.'),
				'createdAt', 'updatedAt' => $this->l10n->t('Timestamps are managed by the system.'),
				default => $this->l10n->t('This field cannot be set through this endpoint.'),
			};
		}
		if ($fieldErrors === []) {
			return null;
		}

		return new JSONResponse([
			'success' => false,
			'error' => $summaryMessage,
			'errors' => $fieldErrors,
		], Http::STATUS_BAD_REQUEST);
	}

	private function normalizeTariffIdentity(string $value): string
	{
		$trimmed = trim($value);
		if ($trimmed === '') {
			return '';
		}
		return (string)preg_replace('/\s+/u', ' ', $trimmed);
	}

	/**
	 * @param list<array<string, mixed>> $modules
	 * @return list<array<string, mixed>>
	 */
	private function normalizeTariffModulesPayload(array $modules): array
	{
		$normalized = [];
		foreach ($modules as $module) {
			if (!is_array($module) || empty($module['moduleType'])) {
				continue;
			}
			$config = is_array($module['config'] ?? null) ? $module['config'] : [];
			$normalized[] = [
				'moduleType' => trim((string)$module['moduleType']),
				'config' => $config,
			];
		}
		return $normalized;
	}

	/**
	 * @param list<array<string, mixed>> $modules
	 * @return list<array{moduleType: string, sortOrder: int}>
	 */
	private function persistTariffRuleModules(int $ruleSetId, array $modules): array
	{
		$moduleSnapshot = [];
		$sort = 0;
		foreach ($modules as $module) {
			$entity = new TariffRuleModule();
			$entity->setRuleSetId($ruleSetId);
			$entity->setModuleType((string)$module['moduleType']);
			$entity->setConfig(is_array($module['config'] ?? null) ? $module['config'] : []);
			$entity->setSortOrder($sort++);
			$entity->setCreatedAt($this->timeZoneService()->nowInStorage());
			$entity->setUpdatedAt($this->timeZoneService()->nowInStorage());
			$this->tariffRuleModuleMapper->insert($entity);
			$moduleSnapshot[] = [
				'moduleType' => $entity->getModuleType(),
				'sortOrder' => $entity->getSortOrder(),
			];
		}
		return $moduleSnapshot;
	}

	/**
	 * Detect a unique-constraint violation regardless of which exception layer
	 * surfaced it (Doctrine DBAL directly, or Nextcloud's wrapping
	 * OCP\DB\Exception with REASON_UNIQUE_CONSTRAINT_VIOLATION).
	 */
	private function isUniqueConstraintViolation(\Throwable $e): bool
	{
		if ($e instanceof UniqueConstraintViolationException) {
			return true;
		}
		if ($e instanceof DBException && $e->getReason() === DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
			return true;
		}
		$previous = $e->getPrevious();
		return $previous instanceof UniqueConstraintViolationException;
	}

	private function duplicateTariffRuleSetResponse(TariffRuleSet $duplicate): JSONResponse
	{
		return new JSONResponse([
			'success' => false,
			'code' => 'duplicate_code_version',
			'error' => $this->l10n->t(
				'A tariff rule set with tariff code "%1$s" and version "%2$s" already exists.',
				[
					$duplicate->getTariffCode(),
					$duplicate->getVersion(),
				],
			),
			'errors' => [
				'tariffCode' => $this->l10n->t('This tariff code is already used with this version.'),
				'version' => $this->l10n->t('Choose a different version label, or open the existing rule set.'),
			],
			'existing' => [
				'id' => $duplicate->getId(),
				'tariffCode' => $duplicate->getTariffCode(),
				'version' => $duplicate->getVersion(),
				'status' => $duplicate->getStatus(),
				'statusLabel' => $this->formatTariffRuleSetStatusLabel($duplicate->getStatus()),
			],
		], Http::STATUS_CONFLICT);
	}

	/**
	 * Top-level `error` string for validation responses: one concrete message
	 * when a single field failed, otherwise a short umbrella message (WCAG
	 * 3.3.1 — errors described in text, not only "Validation failed").
	 *
	 * @param array<string, string> $translatedFieldErrors
	 */
	private function summarizeLayeredValidationUserMessage(array $translatedFieldErrors, string $exceptionMessage): string
	{
		if ($translatedFieldErrors === []) {
			return $this->l10n->t($exceptionMessage);
		}
		if (count($translatedFieldErrors) === 1) {
			return (string)reset($translatedFieldErrors);
		}
		return $this->l10n->t('Several fields need attention. Review each highlighted field below.');
	}

	private function handleLayeredSave(callable $action): JSONResponse
	{
		try {
			$summary = $action();
			if (is_array($summary)) {
				$summary = $this->layeredVacationDefaultsService->presentLayerSummary($summary);
			}
			return new JSONResponse(['success' => true, 'data' => $summary], Http::STATUS_CREATED);
		} catch (LayeredVacationValidationException $e) {
			$translatedFieldErrors = $this->translateFieldErrors($e->fieldErrors);
			return new JSONResponse([
				'success' => false,
				'error' => $this->summarizeLayeredValidationUserMessage($translatedFieldErrors, $e->getMessage()),
				'errors' => $translatedFieldErrors,
			], Http::STATUS_BAD_REQUEST);
		} catch (LayeredVacationNotFoundException $e) {
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t($e->getMessage())], Http::STATUS_NOT_FOUND);
		} catch (LayeredVacationConflictException $e) {
			// REQ-SEC-04 / EC-07 — surface concurrent-edit conflicts as 409
			// so the admin JS can show "refresh and retry" instead of a 500.
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t($e->getMessage())], Http::STATUS_CONFLICT);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Layered vacation save failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Failed to save vacation entitlement layer')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	private function handleLayeredDelete(callable $action): JSONResponse
	{
		try {
			$action();
			return new JSONResponse(['success' => true]);
		} catch (LayeredVacationNotFoundException $e) {
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t($e->getMessage())], Http::STATUS_NOT_FOUND);
		} catch (LayeredVacationConflictException $e) {
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t($e->getMessage())], Http::STATUS_CONFLICT);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Layered vacation delete failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Failed to delete vacation entitlement layer')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Admin vacation rules (year, carryover, unit, pro-rata) — policy Leave → Rules.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function vacationRules(): TemplateResponse
	{
		$this->registerFrontEndAssets(
			'admin-notifications',
			'admin-notifications',
			['admin-settings'],
			['admin-policy-legacy-redirect']
		);

		$catalog = new \OCA\ArbeitszeitCheck\Service\AdminPolicyPagesCatalog();
		$response = new TemplateResponse('arbeitszeitcheck', 'admin-vacation-rules', array_merge(
			$this->buildAdminShellParams(
				'admin-vacation-rules',
				$catalog->label($this->l10n, \OCA\ArbeitszeitCheck\Service\AdminPolicyPagesCatalog::SECTION_VACATION),
				$this->l10n->t('Vacation year, carryover, day/hour unit, and pro-rata for the organisation.'),
			),
			[
				'l' => $this->l10n,
				'urlGenerator' => $this->urlGenerator,
				'requesttoken' => Util::callRegister(),
				'vacationPolicySettings' => $this->buildNotificationSettingsPayload(),
			],
		));
		return $this->configureCSP($response, 'admin');
	}

	/**
	 * Page route: vacation entitlement layers (L0/L1/L2 + simulator).
	 * Server-rendered shell + JS hydration mirroring the pattern used by
	 * `admin#teams`, `admin#workingTimeModels`, etc.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function vacationLayers(): TemplateResponse
	{
		$this->registerFrontEndAssets(
			'admin-vacation-layers',
			'admin-vacation-layers',
			['admin-settings', 'admin-notifications'],
			['admin-policy-legacy-redirect']
		);

		$catalog = new \OCA\ArbeitszeitCheck\Service\AdminPolicyPagesCatalog();
		$response = new TemplateResponse('arbeitszeitcheck', 'admin-vacation-layers', array_merge(
			$this->buildAdminShellParams(
				'admin-vacation-layers',
				$catalog->label($this->l10n, \OCA\ArbeitszeitCheck\Service\AdminPolicyPagesCatalog::SECTION_VACATION_ENTITLEMENT),
				$this->l10n->t('Organisation, model, and team vacation amounts — higher layer wins.'),
			),
			[
				'l' => $this->l10n,
				'urlGenerator' => $this->urlGenerator,
				'requesttoken' => Util::callRegister(),
				'layeredEnabled' => $this->vacationEntitlementEngine->isLayeredEnabled(),
				'vacationUnit' => (new \OCA\ArbeitszeitCheck\Service\VacationUnitService($this->config))->getUnit(),
				'vacationHoursPerDay' => (new \OCA\ArbeitszeitCheck\Service\VacationUnitService($this->config))->getHoursPerDay(),
			],
		));
		return $this->configureCSP($response, 'admin');
	}

	/**
	 * Export users data
	 *
	 * @param string $format Format: csv, json
	 * @return DataDownloadResponse|JSONResponse
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	public function exportUsers(string $format = 'csv'): DataDownloadResponse|JSONResponse
	{
		try {
			$filterParam = $this->request->getParam('filter');
			$filterRaw = is_string($filterParam) && trim($filterParam) !== '' ? trim($filterParam) : null;
			$searchParam = $this->request->getParam('search');
			$searchTerm = is_string($searchParam) ? trim($searchParam) : '';
			if (mb_strlen($searchTerm) > self::DASHBOARD_EMPLOYEES_MAX_SEARCH_LENGTH) {
				$searchTerm = mb_substr($searchTerm, 0, self::DASHBOARD_EMPLOYEES_MAX_SEARCH_LENGTH);
			}

			$listResult = $this->adminEmployeeDirectoryService->listUsers(
				$filterRaw,
				$searchTerm,
				Constants::ADMIN_EMPLOYEE_FILTER_MAX_SCAN,
				0,
				false,
				$this->readEmployeeListToken('model'),
				$this->readEmployeeListToken('status'),
			);

			$data = [];
			foreach ($listResult['users'] as $user) {
				$userId = $user->getUID();
				$currentModel = $this->userWorkingTimeModelMapper->findCurrentByUser($userId);
				$workingTimeModelName = null;
				if ($currentModel) {
					try {
						$workingTimeModel = $this->workingTimeModelMapper->find($currentModel->getWorkingTimeModelId());
						$workingTimeModelName = $workingTimeModel->getName();
					} catch (\Throwable $e) {
						// Model might have been deleted
					}
				}

				$data[] = [
					'user_id' => $userId,
					'display_name' => $user->getDisplayName(),
					'personalnummer' => \OCA\ArbeitszeitCheck\Support\Personalnummer::forUser($this->config, $userId),
					'email' => $user->getEMailAddress() ?? '',
					'enabled' => $user->isEnabled() ? 'Yes' : 'No',
					'working_time_model' => $workingTimeModelName ?? '',
					'vacation_days_per_year' => $currentModel ? $currentModel->getVacationDaysPerYear() : '',
					'working_time_model_start_date' => $currentModel && ($startDate = $currentModel->getStartDate()) ? $startDate->format('Y-m-d') : '',
					'working_time_model_end_date' => $currentModel && ($endDate = $currentModel->getEndDate()) ? $endDate->format('Y-m-d') : '',
				];
			}

			$filterSuffix = $listResult['filter'] === AdminEmployeeDirectoryService::FILTER_APP_ACCESS ? 'app-access' : 'all';
			if ($listResult['model'] !== '') {
				$filterSuffix .= '-model-' . $listResult['model'];
			}
			if ($listResult['status'] !== '') {
				$filterSuffix .= '-' . $listResult['status'];
			}
			// AS-05 / NFR: surface scan-cap truncation in the download name so HR
			// never mistakes a capped export for a complete directory dump.
			$truncSuffix = !empty($listResult['truncated']) ? '-truncated' : '';
			$filename = 'users-export-' . $filterSuffix . $truncSuffix . '-' . date('Y-m-d') . '.' . $format;

			return match ($format) {
				'csv' => $this->exportAsCsv($data, $filename),
				'json' => $this->exportAsJson($data, $filename),
				default => $this->exportAsCsv($data, $filename)
			};
		} catch (InvalidEmployeeListFilterException $e) {
			// Same stable contract as getUsers — never dump a download or opaque 500 for a bad filter.
			return new JSONResponse([
				'success' => false,
				'code' => InvalidEmployeeListFilterException::CODE,
				'error' => $this->l10n->t($e->getMessage()),
			], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			throw new \Exception($this->l10n->t('Failed to export users.'));
		}
	}

	/**
	 * Export data as CSV
	 *
	 * @param array $data Data to export
	 * @param string $filename Filename for download
	 * @return DataDownloadResponse
	 */
	private function exportAsCsv(array $data, string $filename): DataDownloadResponse
	{
		if (empty($data)) {
			$csv = "No data available\n";
		} else {
			// Get headers from first row
			$headers = array_keys($data[0]);

			// Create CSV content
			$csv = '';

			// Add headers
			$csv .= implode(',', array_map(function ($header) {
				return '"' . str_replace('"', '""', $header) . '"';
			}, $headers)) . "\n";

			// Add data rows
			foreach ($data as $row) {
				$csv .= implode(',', array_map(function ($value) {
					$sanitized = self::sanitizeCsvCellValue((string)$value);
					return '"' . str_replace('"', '""', $sanitized) . '"';
				}, array_values($row))) . "\n";
			}
		}

		return new DataDownloadResponse($csv, $filename, 'text/csv; charset=utf-8');
	}

	/**
	 * Export data as JSON
	 *
	 * @param array $data Data to export
	 * @param string $filename Filename for download
	 * @return DataDownloadResponse
	 */
	private function exportAsJson(array $data, string $filename): DataDownloadResponse
	{
		$json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
		return new DataDownloadResponse($json, $filename, 'application/json');
	}

	/**
	 * Get audit logs with filters
	 *
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getAuditLogs(): JSONResponse
	{
		try {
			$params = $this->request->getParams();

			$dates = $this->parseAuditLogDateFilters($params);
			if ($dates instanceof JSONResponse) {
				return $dates;
			}

			$searchFilters = $this->buildAuditLogSearchFilters($params);
			if ($searchFilters instanceof JSONResponse) {
				return $searchFilters;
			}

			$limit = isset($params['limit']) ? max(1, min(100, (int)$params['limit'])) : self::AUDIT_LOG_PAGE_SIZE;
			$offset = isset($params['offset']) ? max(0, (int)$params['offset']) : 0;

			$startDate = $dates['startDate'];
			$endDate = $dates['endDate'];

			$totalCount = $this->auditLogMapper->countByDateRange($startDate, $endDate, $searchFilters);
			$paginatedLogs = $this->auditLogMapper->searchByDateRange($startDate, $endDate, array_merge($searchFilters, [
				'limit' => $limit,
				'offset' => $offset,
			]));

			$formattedLogs = array_map(function (AuditLog $log): array {
				$entry = $this->formatAuditLogEntry($log);
				$user = $this->userManager->get($log->getUserId());
				$performedByUser = $log->getPerformedBy() ? $this->userManager->get($log->getPerformedBy()) : null;

				return [
					'id' => $entry['id'],
					'user_id' => $entry['userId'],
					'user_display_name' => $entry['userDisplayName'],
					'action' => $entry['action'],
					'action_key' => $entry['actionKey'],
					'entity_type' => $entry['entityType'],
					'entity_type_key' => $entry['entityTypeKey'],
					'entity_id' => $entry['entityId'],
					'old_values' => $log->getOldValues() ? json_decode($log->getOldValues(), true) : null,
					'new_values' => $log->getNewValues() ? json_decode($log->getNewValues(), true) : null,
					'performed_by' => $entry['performedBy'],
					'performed_by_display_name' => $entry['performedByDisplayName'],
					'ip_address' => $log->getIpAddress(),
					'user_agent' => $log->getUserAgent(),
					'created_at' => $entry['createdAtIso'],
					'created_at_display' => $entry['createdAt'],
					'capture_source' => $entry['captureSource'],
					'client_occurred_at' => $entry['clientOccurredAtIso'],
					'is_offline_sync' => $entry['isOfflineSync'],
					'captureSource' => $entry['captureSource'],
					'clientOccurredAtIso' => $entry['clientOccurredAtIso'],
					'isOfflineSync' => $entry['isOfflineSync'],
				];
			}, $paginatedLogs);

			return new JSONResponse([
				'success' => true,
				'logs' => $formattedLogs,
				'total' => $totalCount,
				'limit' => $limit,
				'offset' => $offset,
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::getAuditLogs failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Get audit log statistics
	 *
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getAuditLogStats(): JSONResponse
	{
		try {
			$params = $this->request->getParams();

			$filters = [];
			foreach (['start_date' => 'Invalid start date', 'end_date' => 'Invalid end date'] as $key => $errMsg) {
				if (isset($params[$key]) && $params[$key]) {
					try {
						$filters[$key] = new \DateTime((string)$params[$key]);
					} catch (\Throwable) {
						return new JSONResponse([
							'success' => false,
							'error' => $this->l10n->t($errMsg)
						], Http::STATUS_BAD_REQUEST);
					}
				}
			}

			$stats = $this->auditLogMapper->getStatistics($filters);

			return new JSONResponse([
				'success' => true,
				'statistics' => $stats
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('AdminController::getAuditLogStats failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Export audit logs
	 *
	 * @param string $format Format: csv, json
	 * @return DataDownloadResponse
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function exportAuditLogs(string $format = 'csv'): DataDownloadResponse
	{
		try {
			$params = $this->request->getParams();

			$dates = $this->parseAuditLogDateFilters($params);
			if ($dates instanceof JSONResponse) {
				throw new \Exception((string)$dates->getData()['error']);
			}

			$searchFilters = $this->buildAuditLogSearchFilters($params);
			if ($searchFilters instanceof JSONResponse) {
				throw new \Exception((string)$searchFilters->getData()['error']);
			}

			$startDate = $dates['startDate'];
			$endDate = $dates['endDate'];

			$logs = $this->auditLogMapper->searchByDateRange($startDate, $endDate, $searchFilters);

			$exportData = [];
			foreach ($logs as $log) {
				$entry = $this->formatAuditLogEntry($log);

				$exportData[] = [
					'id' => $log->getId(),
					'date_time' => $entry['createdAt'],
					'user_id' => $log->getUserId(),
					'user_display_name' => $entry['userDisplayName'],
					'action' => $entry['action'],
					'action_key' => $entry['actionKey'],
					'entity_type' => $entry['entityType'],
					'entity_type_key' => $entry['entityTypeKey'],
					'entity_id' => $log->getEntityId(),
					'performed_by' => $log->getPerformedBy() ?? $log->getUserId(),
					'performed_by_display_name' => $entry['performedByDisplayName'],
					'ip_address' => $log->getIpAddress() ?? '',
					'user_agent' => $log->getUserAgent() ?? '',
					'old_values' => $log->getOldValues() ?? '',
					'new_values' => $log->getNewValues() ?? '',
					'capture_source' => $entry['captureSource'] ?? '',
					'client_occurred_at' => $entry['clientOccurredAtIso'] ?? '',
					'is_offline_sync' => !empty($entry['isOfflineSync']) ? '1' : '0',
				];
			}

			$filename = 'audit-logs-export-' . date('Y-m-d') . '.' . $format;

			return match ($format) {
				'csv' => $this->exportAsCsv($exportData, $filename),
				'json' => $this->exportAsJson($exportData, $filename),
				default => $this->exportAsCsv($exportData, $filename),
			};
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in AdminController::exportAuditLogs: ' . $e->getMessage(), ['exception' => $e]);
			throw new \Exception($this->l10n->t('Failed to export audit logs.'));
		}
	}

	// ---------- Admin Teams (app-owned teams/departments) ----------

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function teams(): TemplateResponse
	{
		$this->registerFrontEndAssets('admin-teams', 'admin-teams', [], ['common/admin-user-picker', 'team-bulk-selection']);
		$useAppTeams = $this->appConfig->getAppValueString('use_app_teams', '0') === '1';

		$response = new TemplateResponse('arbeitszeitcheck', 'admin-teams', $this->buildAdminShellParams(
			'admin-teams',
			$this->l10n->t('Teams'),
			$this->l10n->t('Define organizational units, assign members, and designate managers for approvals.'),
		) + [
			'useAppTeams' => $useAppTeams,
			'adminTeamsUrl' => $this->urlGenerator->linkToRoute('arbeitszeitcheck.admin.teams'),
			'adminUserSearchUrl' => $this->urlGenerator->linkToRoute('arbeitszeitcheck.admin.getUsers'),
		]);
		return $this->configureCSP($response, 'admin');
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getTeams(): JSONResponse
	{
		try {
			$teams = $this->teamMapper->findAll();
			$tree = $this->buildTeamTree($teams, null);
			return new JSONResponse(['success' => true, 'teams' => $tree]);
		} catch (\Throwable $e) {
			if ($this->isMissingTableException($e)) {
				\OCP\Log\logger('arbeitszeitcheck')->info('Admin teams table not yet available, returning empty teams.');
				return new JSONResponse(['success' => true, 'teams' => []]);
			}
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in AdminController::getTeams: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Locale-independent detection of "table/object does not exist" errors.
	 *
	 * Inspects Nextcloud's DB exception reason codes (which the DBAL wrapper
	 * provides on every supported database) rather than parsing localised
	 * driver error messages. The string fallback only fires for non-DBAL
	 * paths (e.g. test doubles raising raw PDO exceptions).
	 */
	private function isMissingTableException(\Throwable $e): bool
	{
		if ($e instanceof DBException && $e->getReason() === DBException::REASON_DATABASE_OBJECT_NOT_FOUND) {
			return true;
		}
		$previous = $e->getPrevious();
		if ($previous instanceof DBException && $previous->getReason() === DBException::REASON_DATABASE_OBJECT_NOT_FOUND) {
			return true;
		}
		$msg = (string)$e->getMessage();
		return str_contains($msg, "doesn't exist")
			|| str_contains($msg, 'does not exist')
			|| str_contains($msg, 'no such table')
			|| str_contains($msg, 'undefined table');
	}

	/**
	 * Get a summary of what will be affected if a team is deleted.
	 *
	 * Returns counts of members, managers, and direct sub-teams. This is used
	 * by the admin UI to present a clear, WCAG-compliant confirmation dialog
	 * before performing the destructive action.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getTeamDeleteImpact(int $id): JSONResponse
	{
		try {
			$team = $this->teamMapper->find($id);

			$members = $this->teamMemberMapper->findByTeamId($id);
			$managers = $this->teamManagerMapper->findByTeamId($id);
			$children = $this->teamMapper->findByParentId($id);

			return new JSONResponse([
				'success' => true,
				'impact' => [
					'teamId' => $team->getId(),
					'teamName' => $team->getName(),
					'memberCount' => count($members),
					'managerCount' => count($managers),
					'childTeamCount' => count($children),
				],
			]);
		} catch (DoesNotExistException $e) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Team not found'),
			], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in AdminController::getTeamDeleteImpact: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/** @param Team[] $teams */
	private function buildTeamTree(array $teams, ?int $parentId): array
	{
		$out = [];
		foreach ($teams as $team) {
			if ($team->getParentId() !== $parentId) {
				continue;
			}
			$node = $team->getSummary();
			$node['children'] = $this->buildTeamTree($teams, $team->getId());
			$out[] = $node;
		}
		return $out;
	}

	#[NoAdminRequired]
	public function createTeam(): JSONResponse
	{
		try {
			$params = $this->request->getParams();
			$name = trim((string)($params['name'] ?? ''));
			$parentId = isset($params['parentId']) ? (int)$params['parentId'] : null;
			if ($parentId === 0) {
				$parentId = null;
			}
			$sortOrder = isset($params['sortOrder']) ? (int)$params['sortOrder'] : 0;
			if ($name === '') {
				return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Team name is required')], Http::STATUS_BAD_REQUEST);
			}
			$team = new Team();
			$team->setName($name);
			$team->setParentId($parentId);
			$team->setSortOrder($sortOrder);
			$team->setCreatedAt($this->timeZoneService()->nowInStorage());
			$inserted = $this->teamMapper->insert($team);
			$performedBy = $this->getPerformedBy();
			$this->auditLogMapper->logAction(
				$performedBy,
				'team_created',
				'team',
				$inserted->getId(),
				null,
				$inserted->getSummary(),
				$performedBy
			);
			return new JSONResponse(['success' => true, 'team' => $inserted->getSummary()], Http::STATUS_CREATED);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in AdminController::createTeam: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	public function updateTeam(int $id): JSONResponse
	{
		try {
			$params = $this->request->getParams();
			$team = $this->teamMapper->find($id);
			$name = trim((string)($params['name'] ?? ''));
			$parentId = isset($params['parentId']) ? (int)$params['parentId'] : null;
			if ($parentId === 0) {
				$parentId = null;
			}
			$sortOrder = isset($params['sortOrder']) ? (int)$params['sortOrder'] : 0;
			if ($name === '') {
				return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Team name is required')], Http::STATUS_BAD_REQUEST);
			}
			if ($parentId === $id) {
				return new JSONResponse(['success' => false, 'error' => $this->l10n->t('A team cannot be its own parent')], Http::STATUS_BAD_REQUEST);
			}
			$oldValues = $team->getSummary();
			$team->setName($name);
			$team->setParentId($parentId);
			$team->setSortOrder($sortOrder);
			$this->teamMapper->update($team);
			$newValues = $team->getSummary();
			$performedBy = $this->getPerformedBy();
			$this->auditLogMapper->logAction(
				$performedBy,
				'team_updated',
				'team',
				$id,
				$oldValues,
				$newValues,
				$performedBy
			);
			return new JSONResponse(['success' => true, 'team' => $team->getSummary()]);
		} catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Team not found')], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in AdminController::updateTeam: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	public function deleteTeam(int $id): JSONResponse
	{
		try {
			$team = $this->teamMapper->find($id);
			$children = $this->teamMapper->findByParentId($id);
			if (count($children) > 0) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Cannot delete a team that has sub-teams. Move or delete sub-teams first.')
				], Http::STATUS_BAD_REQUEST);
			}
			$oldValues = $team->getSummary();
			$performedBy = $this->getPerformedBy();
			$this->teamMemberMapper->deleteByTeamId($id);
			$this->teamManagerMapper->deleteByTeamId($id);
			$this->teamMapper->delete($team);
			$this->auditLogMapper->logAction(
				$performedBy,
				'team_deleted',
				'team',
				$id,
				$oldValues,
				null,
				$performedBy
			);
			return new JSONResponse(['success' => true]);
		} catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Team not found')], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in AdminController::deleteTeam: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getTeamMembers(int $id): JSONResponse
	{
		try {
			$this->teamMapper->find($id);
			$members = $this->teamMemberMapper->findByTeamId($id);
			$list = [];
			foreach ($members as $m) {
				$u = $this->userManager->get($m->getUserId());
				$list[] = ['userId' => $m->getUserId(), 'displayName' => $u ? $u->getDisplayName() : $m->getUserId()];
			}
			return new JSONResponse(['success' => true, 'members' => $list]);
		} catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Team not found')], Http::STATUS_NOT_FOUND);
		}
	}

	#[NoAdminRequired]
	public function addTeamMember(int $id): JSONResponse
	{
		try {
			$userId = (string)($this->request->getParams()['userId'] ?? '');
			if ($userId === '') {
				return new JSONResponse(['success' => false, 'error' => $this->l10n->t('User is required')], Http::STATUS_BAD_REQUEST);
			}
			$team = $this->teamMapper->find($id);
			$user = $this->userManager->get($userId);
			if ($user === null) {
				return new JSONResponse(['success' => false, 'error' => $this->l10n->t('User not found')], Http::STATUS_BAD_REQUEST);
			}
			if (!$user->isEnabled()) {
				return new JSONResponse(['success' => false, 'error' => $this->l10n->t('User account is disabled')], Http::STATUS_BAD_REQUEST);
			}
			$existing = $this->teamMemberMapper->findByTeamId($id);
			foreach ($existing as $m) {
				if ($m->getUserId() === $userId) {
					return new JSONResponse(['success' => false, 'error' => $this->l10n->t('User is already a member of this team')], Http::STATUS_BAD_REQUEST);
				}
			}
			$this->teamMemberMapper->addMember($id, $userId);
			$u = $this->userManager->get($userId);
			$performedBy = $this->getPerformedBy();
			$this->auditLogMapper->logAction(
				$userId,
				'team_member_added',
				'team_member',
				$id,
				null,
				['teamId' => $id, 'teamName' => $team->getName(), 'userId' => $userId],
				$performedBy
			);
			return new JSONResponse(['success' => true, 'member' => ['userId' => $userId, 'displayName' => $u ? $u->getDisplayName() : $userId]]);
		} catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Team not found')], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in AdminController::addTeamMember: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	public function removeTeamMember(int $id, string $userId): JSONResponse
	{
		try {
			$team = $this->teamMapper->find($id);
			$performedBy = $this->getPerformedBy();
			$this->teamMemberMapper->removeMember($id, $userId);
			$this->auditLogMapper->logAction(
				$userId,
				'team_member_removed',
				'team_member',
				$id,
				['teamId' => $id, 'teamName' => $team->getName(), 'userId' => $userId],
				null,
				$performedBy
			);
			return new JSONResponse(['success' => true]);
		} catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Team not found')], Http::STATUS_NOT_FOUND);
		}
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getTeamManagers(int $id): JSONResponse
	{
		try {
			$this->teamMapper->find($id);
			$managers = $this->teamManagerMapper->findByTeamId($id);
			$list = [];
			foreach ($managers as $m) {
				$u = $this->userManager->get($m->getUserId());
				$list[] = ['userId' => $m->getUserId(), 'displayName' => $u ? $u->getDisplayName() : $m->getUserId()];
			}
			return new JSONResponse(['success' => true, 'managers' => $list]);
		} catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Team not found')], Http::STATUS_NOT_FOUND);
		}
	}

	#[NoAdminRequired]
	public function addTeamManager(int $id): JSONResponse
	{
		try {
			$userId = (string)($this->request->getParams()['userId'] ?? '');
			if ($userId === '') {
				return new JSONResponse(['success' => false, 'error' => $this->l10n->t('User is required')], Http::STATUS_BAD_REQUEST);
			}
			$team = $this->teamMapper->find($id);
			$user = $this->userManager->get($userId);
			if ($user === null) {
				return new JSONResponse(['success' => false, 'error' => $this->l10n->t('User not found')], Http::STATUS_BAD_REQUEST);
			}
			if (!$user->isEnabled()) {
				return new JSONResponse(['success' => false, 'error' => $this->l10n->t('User account is disabled')], Http::STATUS_BAD_REQUEST);
			}
			$existing = $this->teamManagerMapper->findByTeamId($id);
			foreach ($existing as $m) {
				if ($m->getUserId() === $userId) {
					return new JSONResponse(['success' => false, 'error' => $this->l10n->t('User is already a manager of this team')], Http::STATUS_BAD_REQUEST);
				}
			}
			$this->teamManagerMapper->addManager($id, $userId);
			$u = $this->userManager->get($userId);
			$performedBy = $this->getPerformedBy();
			$this->auditLogMapper->logAction(
				$userId,
				'team_manager_added',
				'team_manager',
				$id,
				null,
				['teamId' => $id, 'teamName' => $team->getName(), 'userId' => $userId],
				$performedBy
			);
			return new JSONResponse(['success' => true, 'manager' => ['userId' => $userId, 'displayName' => $u ? $u->getDisplayName() : $userId]]);
		} catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Team not found')], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in AdminController::addTeamManager: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	public function removeTeamManager(int $id, string $userId): JSONResponse
	{
		try {
			$team = $this->teamMapper->find($id);
			$performedBy = $this->getPerformedBy();
			$this->teamManagerMapper->removeManager($id, $userId);
			$this->auditLogMapper->logAction(
				$userId,
				'team_manager_removed',
				'team_manager',
				$id,
				['teamId' => $id, 'teamName' => $team->getName(), 'userId' => $userId],
				null,
				$performedBy
			);
			return new JSONResponse(['success' => true]);
		} catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
			return new JSONResponse(['success' => false, 'error' => $this->l10n->t('Team not found')], Http::STATUS_NOT_FOUND);
		}
	}

	#[NoAdminRequired]
	public function addTeamMembersBatch(int $id): JSONResponse
	{
		$params = $this->request->getParams();
		$result = $this->batchMutationService()->addTeamMembersBatch(
			$id,
			$params['userIds'] ?? null,
			$this->getPerformedBy()
		);
		return $this->batchMutationJsonResponse($result, 'members');
	}

	#[NoAdminRequired]
	public function addTeamManagersBatch(int $id): JSONResponse
	{
		$params = $this->request->getParams();
		$result = $this->batchMutationService()->addTeamManagersBatch(
			$id,
			$params['userIds'] ?? null,
			$this->getPerformedBy()
		);
		return $this->batchMutationJsonResponse($result, 'managers');
	}

	#[NoAdminRequired]
	public function batchUpdateUserProfiles(): JSONResponse
	{
		$params = $this->request->getParams();
		$fields = is_array($params['fields'] ?? null) ? $params['fields'] : [];
		$dryRun = !empty($params['dryRun']) || !empty($params['dry_run']);
		$result = $this->batchMutationService()->batchProfile(
			$params['userIds'] ?? null,
			$fields,
			$this->getPerformedBy(),
			$dryRun
		);
		return $this->batchMutationJsonResponse($result);
	}

	#[NoAdminRequired]
	public function batchAssignVacationPolicy(): JSONResponse
	{
		$params = $this->request->getParams();
		$policy = is_array($params['vacationPolicy'] ?? null) ? $params['vacationPolicy'] : [];
		$dryRun = !empty($params['dryRun']) || !empty($params['dry_run']);
		$result = $this->batchMutationService()->batchVacationPolicy(
			$params['userIds'] ?? null,
			$policy,
			$this->getPerformedBy(),
			$dryRun
		);
		return $this->batchMutationJsonResponse($result);
	}

	/**
	 * @param array<string, mixed> $result
	 */
	private function batchMutationJsonResponse(array $result, ?string $listKey = null): JSONResponse
	{
		if (empty($result['ok'])) {
			$error = (string)($result['error'] ?? 'unknown');
			$status = (int)($result['httpStatus'] ?? Http::STATUS_BAD_REQUEST);
			$message = match ($error) {
				'user_ids_required' => $this->l10n->t('Select at least one person.'),
				'batch_too_large' => $this->l10n->t('Too many people selected (maximum %s).', [(string)Constants::MAX_BATCH_USERS]),
				'team_not_found' => $this->l10n->t('Team not found'),
				'fields_required' => $this->l10n->t('Choose a work schedule and/or holiday region to apply.'),
				'vacation_policy_required' => $this->l10n->t('Vacation policy is required.'),
				'validation_failed' => (string)($result['message'] ?? $this->l10n->t('Validation failed.')),
				default => $this->l10n->t('Could not complete the bulk action.'),
			};
			return new JSONResponse([
				'success' => false,
				'error' => $error,
				'message' => $message,
			], $status);
		}

		$payload = [
			'success' => true,
			'summary' => $result['summary'] ?? [],
			'results' => $result['results'] ?? [],
		];
		if (isset($result['dryRun'])) {
			$payload['dryRun'] = $result['dryRun'];
		}
		if ($listKey !== null && isset($result[$listKey])) {
			$payload[$listKey] = $result[$listKey];
		}
		return new JSONResponse($payload);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getTeamsUseAppTeams(): JSONResponse
	{
		$use = $this->appConfig->getAppValueString('use_app_teams', '0') === '1';
		return new JSONResponse(['success' => true, 'useAppTeams' => $use]);
	}

	#[NoAdminRequired]
	public function setTeamsUseAppTeams(): JSONResponse
	{
		$params = $this->request->getParams();
		// Missing key must not silently disable team mode, and the form-encoded
		// string "false" must never be treated as truthy.
		if (!array_key_exists('useAppTeams', $params)) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Missing required parameter: useAppTeams'),
			], Http::STATUS_BAD_REQUEST);
		}
		$use = $this->toBool($params['useAppTeams']);
		$this->appConfig->setAppValueString('use_app_teams', $use ? '1' : '0');
		return new JSONResponse(['success' => true, 'useAppTeams' => $use]);
	}

	/**
	 * Guided year-end overtime reset wizard (SPEC §9.5).
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function yearEndPage(): TemplateResponse
	{
		$this->registerFrontEndAssets('admin-year-end', 'admin-year-end', ['common/view-components']);
		$policy = $this->workforcePolicyService()->get();
		$users = [];
		foreach ($this->userManager->search('', 500) as $u) {
			if ($u->isEnabled()) {
				$users[] = ['id' => $u->getUID(), 'name' => $u->getDisplayName()];
			}
		}
		$response = new TemplateResponse('arbeitszeitcheck', 'admin-year-end', array_merge(
			$this->buildAdminShellParams(
				'admin-year-end',
				$this->l10n->t('Year-end overtime reset'),
				$this->l10n->t('Preview, confirm and track the audited reset of overtime balances.'),
			),
			[
				'yearEndEnabled' => $policy->yearEndManualEnabled,
				'yearEndDefaults' => [
					'resetPositive' => $policy->yearEndResetPositive,
					'waiveNegative' => $policy->yearEndWaiveNegative,
				],
				'policyRevision' => $this->workforcePolicyService()->revision(),
				'workforceSettingsUrl' => $this->urlGenerator->linkToRoute(
					'arbeitszeitcheck.admin.settingsSection',
					['section' => \OCA\ArbeitszeitCheck\Service\AdminSettingsSectionCatalog::SECTION_WORKFORCE],
				),
				'apiBase' => $this->urlGenerator->linkToRoute('arbeitszeitcheck.admin.yearEndList'),
				'users' => $users,
				'urlGenerator' => $this->urlGenerator,
				'l' => $this->l10n,
			],
		));
		return $this->configureCSP($response, 'admin');
	}

	// ------------------------------------------------------ year-end reset ---

	private function yearEndError(\Throwable $e): JSONResponse
	{
		$code = $e instanceof \OCA\ArbeitszeitCheck\Exception\BusinessRuleException
			? $e->getReasonCode() : null;
		$map = [
			'FEATURE_DISABLED' => \OCP\AppFramework\Http::STATUS_FORBIDDEN,
			'REVISION_CONFLICT' => \OCP\AppFramework\Http::STATUS_CONFLICT,
			'POLICY_CHANGED' => \OCP\AppFramework\Http::STATUS_CONFLICT,
			'OPERATION_CONFLICT' => \OCP\AppFramework\Http::STATUS_CONFLICT,
			'PREVIEW_EXPIRED' => \OCP\AppFramework\Http::STATUS_GONE,
			'NOT_FOUND' => \OCP\AppFramework\Http::STATUS_NOT_FOUND,
			'REASON_REQUIRED' => \OCP\AppFramework\Http::STATUS_UNPROCESSABLE_ENTITY,
			'POLICY_INVALID' => \OCP\AppFramework\Http::STATUS_UNPROCESSABLE_ENTITY,
		];
		if ($code !== null && isset($map[$code])) {
			return new JSONResponse([
				'success' => false, 'code' => $code,
				'error' => $this->l10n->t($e->getMessage()),
			], $map[$code]);
		}
		\OCP\Log\logger('arbeitszeitcheck')->error('year-end reset failed', ['exception' => $e]);
		return new JSONResponse([
			'success' => false, 'error' => $this->l10n->t('Year-end reset operation failed'),
		], \OCP\AppFramework\Http::STATUS_INTERNAL_SERVER_ERROR);
	}

	/** POST /api/admin/year-end-runs/preview — bind a 15-minute preview handle. */
	#[NoAdminRequired]
	public function yearEndPreview(): JSONResponse
	{
		try {
			$r = $this->request;
			$userIds = $r->getParam('userIds', []);
			if (!is_array($userIds)) {
				$userIds = [];
			}
			$result = $this->yearEndResetService()->createPreview(
				$this->getPerformedBy(),
				(int)$r->getParam('closingYear', 0),
				array_map('strval', $userIds),
				$r->getParam('resetPositive') === true || $r->getParam('resetPositive') === 'true',
				$r->getParam('waiveNegative') === true || $r->getParam('waiveNegative') === 'true',
				(string)$r->getParam('reason', ''),
				(int)$r->getParam('expectedPolicyRevision', -1),
			);
			return new JSONResponse(['success' => true] + $result);
		} catch (\Throwable $e) {
			return $this->yearEndError($e);
		}
	}

	/** POST /api/admin/year-end-runs — consume a preview handle, execute. */
	#[NoAdminRequired]
	public function yearEndExecute(): JSONResponse
	{
		try {
			$r = $this->request;
			$result = $this->yearEndResetService()->execute(
				$this->getPerformedBy(),
				(string)$r->getParam('previewId', ''),
				(string)$r->getParam('operationId', ''),
				(int)$r->getParam('expectedPolicyRevision', -1),
			);
			return new JSONResponse(['success' => true, 'run' => $result]);
		} catch (\Throwable $e) {
			return $this->yearEndError($e);
		}
	}

	/** GET /api/admin/year-end-runs — paginated run history. */
	#[NoAdminRequired]
	public function yearEndList(): JSONResponse
	{
		try {
			if (!$this->workforcePolicyService()->isYearEndManualEnabled()
				&& !$this->workforcePolicyService()->isYearEndAnnualEnabled()) {
				return new JSONResponse([
					'success' => false, 'code' => 'FEATURE_DISABLED',
					'error' => $this->l10n->t('Year-end reset is disabled'),
				], \OCP\AppFramework\Http::STATUS_FORBIDDEN);
			}
			$r = $this->request;
			$result = $this->yearEndResetService()->listRuns(
				(int)$r->getParam('limit', 25),
				(int)$r->getParam('offset', 0),
			);
			return new JSONResponse(['success' => true] + $result);
		} catch (\Throwable $e) {
			return $this->yearEndError($e);
		}
	}

	/** GET /api/admin/year-end-runs/{id} — run status poll for the admin UI. */
	#[NoAdminRequired]
	public function yearEndGet(int $id): JSONResponse
	{
		try {
			return new JSONResponse([
				'success' => true,
				'run' => $this->yearEndResetService()->runStatus($id),
			]);
		} catch (\Throwable $e) {
			return $this->yearEndError($e);
		}
	}

	/** POST /api/admin/year-end-runs/{id}/resume — fresh preview re-queue. */
	#[NoAdminRequired]
	public function yearEndResume(int $id): JSONResponse
	{
		try {
			$r = $this->request;
			$result = $this->yearEndResetService()->resume(
				$this->getPerformedBy(),
				$id,
				(string)$r->getParam('previewId', ''),
				(string)$r->getParam('operationId', ''),
				(int)$r->getParam('expectedPolicyRevision', -1),
			);
			return new JSONResponse(['success' => true, 'run' => $result]);
		} catch (\Throwable $e) {
			return $this->yearEndError($e);
		}
	}
}
