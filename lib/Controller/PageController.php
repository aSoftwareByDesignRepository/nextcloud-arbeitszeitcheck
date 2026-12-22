<?php

declare(strict_types=1);

/**
 * Page controller for the arbeitszeitcheck app
 *
 * @copyright Copyright (c) 2024, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Controller;

use OCA\ArbeitszeitCheck\Constants;
use OCA\ArbeitszeitCheck\Db\TimeEntryMapper;
use OCA\ArbeitszeitCheck\Exception\NotAuthenticatedException;
use OCA\ArbeitszeitCheck\Support\ExceptionHttpStatus;
use OCA\ArbeitszeitCheck\Db\AbsenceMapper;
use OCA\ArbeitszeitCheck\Db\UserSettingsMapper;
use OCA\ArbeitszeitCheck\Service\OvertimeService;
use OCA\ArbeitszeitCheck\Service\TimeTrackingService;
use OCA\ArbeitszeitCheck\Service\AbsenceService;
use OCA\ArbeitszeitCheck\Service\CSPService;
use OCA\ArbeitszeitCheck\Service\LocaleFormatService;
use OCA\ArbeitszeitCheck\Service\NavigationFlagsService;
use OCA\ArbeitszeitCheck\Service\ProjectCheckIntegrationService;
use OCA\ArbeitszeitCheck\Service\TimeCaptureMethodService;
use OCA\ArbeitszeitCheck\Service\TimeEntryDeletionPolicy;
use OCA\ArbeitszeitCheck\Service\PermissionService;
use OCA\ArbeitszeitCheck\Service\TeamResolverService;
use OCA\ArbeitszeitCheck\Service\OvertimeDisplayService;
use OCA\ArbeitszeitCheck\Service\OvertimeBankService;
use OCA\ArbeitszeitCheck\Service\OvertimePayoutService;
use OCA\ArbeitszeitCheck\Service\EmployeeSettingsSectionCatalog;
use OCA\ArbeitszeitCheck\Support\LaborLawProfile;
use OCA\ArbeitszeitCheck\Support\TablePager;
use OCA\ArbeitszeitCheck\Support\LaborLawProfileFactory;
use OCA\ArbeitszeitCheck\Support\MobileAppLinks;
use OCA\ArbeitszeitCheck\Support\WorkLocation;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\TemplateResponse;
use OCA\ArbeitszeitCheck\Service\OvertimeBalancePdfBuilder;
use OCP\AppFramework\Http;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\Util;

/**
 * PageController
 */
class PageController extends Controller
{
	use CSPTrait;
	use NavigationFlagsTrait;
	use PageShellTrait;

	private TimeTrackingService $timeTrackingService;
	private OvertimeService $overtimeService;
	private AbsenceService $absenceService;
	private TimeEntryMapper $timeEntryMapper;
	private AbsenceMapper $absenceMapper;
	private UserSettingsMapper $userSettingsMapper;
	private TeamResolverService $teamResolver;
	private IUserSession $userSession;
	private IGroupManager $groupManager;
	private IURLGenerator $urlGenerator;
	private IConfig $config;
	private PermissionService $permissionService;
	private OvertimeDisplayService $overtimeDisplayService;
	private OvertimeBankService $overtimeBankService;
	private OvertimePayoutService $overtimePayoutService;
	private LocaleFormatService $localeFormat;
	private NavigationFlagsService $navigationFlags;
	private ProjectCheckIntegrationService $projectCheckIntegration;
	private TimeCaptureMethodService $timeCaptureMethodService;
	private TimeEntryDeletionPolicy $deletionPolicy;
	private IL10N $l10n;

	/**
	 * PageController constructor
	 *
	 * @param string $appName
	 * @param IRequest $request
	 * @param TimeTrackingService $timeTrackingService
	 * @param OvertimeService $overtimeService
	 * @param AbsenceService $absenceService
	 * @param TimeEntryMapper $timeEntryMapper
	 * @param AbsenceMapper $absenceMapper
	 * @param IUserSession $userSession
	 * @param CSPService $cspService
	 * @param IL10N $l10n
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		TimeTrackingService $timeTrackingService,
		OvertimeService $overtimeService,
		AbsenceService $absenceService,
		TimeEntryMapper $timeEntryMapper,
		AbsenceMapper $absenceMapper,
		UserSettingsMapper $userSettingsMapper,
		TeamResolverService $teamResolver,
		IUserSession $userSession,
		IGroupManager $groupManager,
		IURLGenerator $urlGenerator,
		IConfig $config,
		PermissionService $permissionService,
		OvertimeDisplayService $overtimeDisplayService,
		OvertimeBankService $overtimeBankService,
		OvertimePayoutService $overtimePayoutService,
		CSPService $cspService,
		LocaleFormatService $localeFormat,
		NavigationFlagsService $navigationFlags,
		ProjectCheckIntegrationService $projectCheckIntegration,
		TimeCaptureMethodService $timeCaptureMethodService,
		TimeEntryDeletionPolicy $deletionPolicy,
		IL10N $l10n,
		private readonly ?\OCA\ArbeitszeitCheck\Service\WorkforceSuiteConfig $workforceSuiteConfig = null,
		private readonly ?\OCA\ArbeitszeitCheck\Service\ExternalStampService $externalStamps = null,
		private readonly ?\OCA\ArbeitszeitCheck\Service\CompDaysEstimateService $compDaysEstimateService = null,
	) {
		parent::__construct($appName, $request);
		$this->timeTrackingService = $timeTrackingService;
		$this->overtimeService = $overtimeService;
		$this->absenceService = $absenceService;
		$this->timeEntryMapper = $timeEntryMapper;
		$this->absenceMapper = $absenceMapper;
		$this->userSettingsMapper = $userSettingsMapper;
		$this->teamResolver = $teamResolver;
		$this->userSession = $userSession;
		$this->groupManager = $groupManager;
		$this->urlGenerator = $urlGenerator;
		$this->config = $config;
		$this->permissionService = $permissionService;
		$this->overtimeDisplayService = $overtimeDisplayService;
		$this->overtimeBankService = $overtimeBankService;
		$this->overtimePayoutService = $overtimePayoutService;
		$this->localeFormat = $localeFormat;
		$this->navigationFlags = $navigationFlags;
		$this->projectCheckIntegration = $projectCheckIntegration;
		$this->timeCaptureMethodService = $timeCaptureMethodService;
		$this->deletionPolicy = $deletionPolicy;
		$this->l10n = $l10n;
		$this->setCspService($cspService);
	}

	/**
	 * Get current user ID
	 *
	 * @return string
	 */
	private function getUserId(): string
	{
		$user = $this->userSession->getUser();
		if (!$user) {
			throw new NotAuthenticatedException();
		}
		return $user->getUID();
	}

	/**
	 * F16/F19b: pending suite draft stamps for the dashboard card. Fail-closed
	 * — a broken staging table must never break the dashboard render.
	 *
	 * @return list<array{id:int,kind:string,sourceApp:string,startTs:int,endTs:?int}>
	 */
	private function listPendingExternalStamps(string $userId): array
	{
		if ($this->externalStamps === null) {
			return [];
		}
		try {
			return array_map(static function (\OCA\ArbeitszeitCheck\Db\ExternalStamp $s): array {
				return [
					'id' => (int)$s->getId(),
					'kind' => $s->getKind(),
					'sourceApp' => $s->getSourceApp(),
					'startTs' => $s->getStartTs(),
					'endTs' => $s->getEndTs(),
				];
			}, $this->externalStamps->listPending($userId));
		} catch (\Throwable) {
			return [];
		}
	}

	/**
	 * Suite conveyor S1 (FM-02): attention items for this actor, with
	 * deep links resolved server-side (NN-I: never render raw hrefs).
	 *
	 * @return list<array{kind:string,count:int,labelKey:string,severity:string,url:string,viewCount:int}>
	 */
	private function loadAttentionItems(string $userId): array
	{
		try {
			$facade = \OCP\Server::get(\OCA\ArbeitszeitCheck\Public\AzcAttentionReadFacade::class);
			$items = $facade->itemsForActor($userId);
		} catch (\Throwable) {
			return [];
		}
		$out = [];
		foreach ($items as $item) {
			if (!is_array($item)) {
				continue;
			}
			$url = $this->resolveAttentionDeepLink((string)($item['deepLink'] ?? ''));
			if ($url === null) {
				continue;
			}
			$out[] = [
				'kind' => (string)($item['kind'] ?? ''),
				'count' => max(0, (int)($item['count'] ?? 0)),
				'labelKey' => (string)($item['labelKey'] ?? ''),
				'severity' => (string)($item['severity'] ?? 'info'),
				'url' => $url,
				'viewCount' => max(0, (int)($item['viewCount'] ?? 0)),
			];
		}
		return $out;
	}

	/**
	 * Resolve a logical deepLink (appid.routeName[#fragment]) to a same-origin
	 * URL. Returns null on any invalid/unknown route (fail closed).
	 */
	private function resolveAttentionDeepLink(string $deepLink): ?string
	{
		if (!preg_match('/^([a-z0-9_]+)\.([A-Za-z0-9_.-]+)(#[A-Za-z0-9_-]+)?$/', $deepLink, $m)) {
			return null;
		}
		$app = $m[1];
		$route = $m[2];
		$fragment = $m[3] ?? '';
		try {
			return $this->urlGenerator->linkToRoute($app . '.' . $route) . $fragment;
		} catch (\Throwable) {
			return null;
		}
	}

	private function workLocationChipContext(string $userId, array $status): ?array
	{
		try {
			$service = \OCP\Server::get(\OCA\ArbeitszeitCheck\Service\UserWorkLocationService::class);
			$effective = $service->effectiveToday($userId);
			$options = $service->selectableOptions($this->l10n->getLocaleCode());
			if ($options === null) {
				return null;
			}
			$labels = array_column($options, 'label', 'code');
			$currentCode = $status['current_entry']['workLocation'] ?? null;
			return [
				'code' => $effective['code'],
				'label' => $labels[$effective['code']] ?? $effective['code'],
				'currentLabel' => is_string($currentCode) && $currentCode !== '' ? ($labels[$currentCode] ?? $currentCode) : null,
				'date' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
			];
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * Configured max daily hours; profile supplies the fallback when unset (DE 10 / AT 12).
	 */
	private function getConfiguredMaxDailyHours(): float
	{
		$country = strtoupper(trim($this->config->getAppValue('arbeitszeitcheck', 'country', 'DE')));
		$default = (string)LaborLawProfileFactory::profileForCountry($country)->dailyMaxHoursDefault;

		return max(1.0, min(24.0, (float)$this->config->getAppValue('arbeitszeitcheck', 'max_daily_hours', $default)));
	}

	/**
	 * Build a sanitized, user-facing error message for the page error fallback.
	 *
	 * Internal exception details (database errors, file paths, stack hints) must never reach
	 * the rendered HTML even though the template itself escapes output. We only surface a
	 * known-safe sentinel for unauthenticated sessions; everything else collapses to a
	 * generic, localized message. The full exception is still recorded via the logger.
	 */
	private function buildSafePageErrorMessage(\Throwable $e): string
	{
		if (ExceptionHttpStatus::isUnauthenticated($e, $this->l10n)) {
			return $this->l10n->t('User not authenticated');
		}
		return $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.');
	}

	/**
	 * Safe defaults when overtime bank / payout queries fail (e.g. pending DB migration).
	 *
	 * @return array{
	 *   overtimeBank: array<string, mixed>,
	 *   overtimeTrafficLight: array<string, mixed>,
	 *   overtimePayoutHistory: array{items: list<mixed>, total: int},
	 *   error: string
	 * }
	 */
	private function loadDashboardOvertimeExtras(string $userId): array
	{
		$defaults = [
			'overtimeBank' => [
				'enabled' => false,
				'bank_max_hours' => 100.0,
				'raw_balance' => 0.0,
				'total_payouts_ytd' => 0.0,
				'total_adjustments_ytd' => 0.0,
				'effective_balance' => 0.0,
				'banked_hours' => 0.0,
				'bank_room_hours' => 100.0,
				'payout_eligible_hours' => 0.0,
				'bank_fill_percent' => 0.0,
				'bank_state' => 'disabled',
				'as_of_date' => (new \DateTime())->format('Y-m-d'),
				'last_payout' => null,
			],
			'overtimeTrafficLight' => [
				'enabled' => false,
				'state' => 'green',
				'direction' => null,
				'level' => null,
				'balance' => 0.0,
				'thresholds' => [
					'yellow_over' => 5.0,
					'red_over' => 15.0,
					'yellow_under' => 5.0,
					'red_under' => 15.0,
				],
				'bank_enabled' => false,
				'bank_state' => null,
				'needs_attention' => false,
			],
			'overtimePayoutHistory' => ['items' => [], 'total' => 0],
			'compDaysEstimate' => null,
			'error' => '',
		];

		try {
			$overtimeBank = $this->overtimeBankService->getBankStatus($userId);
			$trafficLight = $this->overtimeDisplayService->buildTrafficLightViewModel($userId);
			$overtimePayoutHistory = $overtimeBank['enabled']
				? $this->overtimePayoutService->listPayoutHistoryForUser($userId, 24, 0)
				: ['items' => [], 'total' => 0];
			// Abbummeltag estimate — same effective balance the card shows,
			// schedule-aware day divisor. null = hide the affordance (fail-closed).
			$compEstimate = $this->compDaysEstimateService?->estimate($userId);

			return [
				'overtimeBank' => $overtimeBank,
				'overtimeTrafficLight' => $trafficLight,
				'overtimePayoutHistory' => $overtimePayoutHistory,
				'compDaysEstimate' => $compEstimate,
				'error' => '',
			];
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error(
				'Dashboard overtime extras failed: ' . $e->getMessage(),
				['exception' => $e, 'userId' => $userId]
			);

			return $defaults + [
				'error' => $this->l10n->t(
					'Overtime bank and payout data could not be loaded. Your administrator may need to run database updates for ArbeitszeitCheck (occ upgrade).'
				),
			];
		}
	}

	/**
	 * Main index page - redirects to dashboard
	 *
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): TemplateResponse
	{
		return $this->dashboard();
	}

	/**
	 * Download a printable year-to-date overtime balance PDF for the current user.
	 * Mirrors dashboard Saldo numbers (bank-aware when enabled).
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	public function overtimeBalancePdf(): DataDownloadResponse|JSONResponse
	{
		try {
			$userId = $this->getUserId();
			$user = $this->userSession->getUser();
			$displayName = $user ? ($user->getDisplayName() ?: $userId) : $userId;
			$bank = $this->overtimeBankService->getBankStatus($userId);
			$balance = $this->overtimeDisplayService->getYearToDateBalanceForTrafficLight($userId);
			$asOf = (string)($bank['as_of_date'] ?? date('Y-m-d'));

			$pdf = OvertimeBalancePdfBuilder::build([
				'balance' => $balance,
				'balance_label' => !empty($bank['enabled']) ? 'effective' : 'cumulative',
				'bank_enabled' => !empty($bank['enabled']),
				'bank' => $bank,
				'as_of' => $asOf,
				'display_name' => $displayName,
				'user_id' => $userId,
			], $this->l10n);

			$filename = sprintf('overtime-balance-%s-%s.pdf', preg_replace('/[^a-zA-Z0-9_-]+/', '-', $userId) ?: 'user', $asOf);

			return new DataDownloadResponse($pdf, $filename, 'application/pdf');
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error(
				'PageController::overtimeBalancePdf: ' . $e->getMessage(),
				['exception' => $e]
			);
			return new JSONResponse([
				'success' => false,
				'error' => $this->buildSafePageErrorMessage($e),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Dashboard page
	 *
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function dashboard(): TemplateResponse
	{
		$this->registerFrontEndAssets('arbeitszeitcheck-main', 'dashboard', [
			'dashboard-overtime-bank',
			'dashboard-overtime',
			'common/projectcheck',
		], ['external-stamps', 'common/overtime-credit-breakdown']);
		if ($this->workLocationCatalogEnabled()) {
			Util::addScript('arbeitszeitcheck', 'common/work-location-catalog');
		}

		try {
			$userId = $this->getUserId();
			$status = $this->timeTrackingService->getStatus($userId);
			$recentEntries = $this->timeEntryMapper->findByUser($userId, 10);

			$start = (new \DateTime())->modify('-30 days');
			$end = new \DateTime();
			$overtimeData = $this->overtimeService->calculateOvertime($userId, $start, $end);
			try {
				$weekOvertime = $this->overtimeService->getWeeklyOvertime($userId);
			} catch (\Throwable $e) {
				$weekOvertime = [];
			}
			try {
				$dayOvertime = $this->overtimeService->getDailyOvertime($userId);
			} catch (\Throwable $e) {
				$dayOvertime = [];
			}
			try {
				$monthOvertime = $this->overtimeService->calculateMonthlyOvertime($userId);
			} catch (\Throwable $e) {
				$monthOvertime = [];
			}
			try {
				$yearOvertime = $this->overtimeService->calculateYearlyOvertime($userId);
			} catch (\Throwable $e) {
				$yearOvertime = [];
			}
			$hoursGlance = $this->buildHoursGlancePeriods($dayOvertime, $weekOvertime, $monthOvertime, $yearOvertime);
			$absenceCreditHoursYtd = round((float)($yearOvertime['absence_credit_hours'] ?? 0), 2);
			$sollReductionHoursYtd = round((float)($yearOvertime['soll_reduction_hours'] ?? 0), 2);
			$overtimeExtras = $this->loadDashboardOvertimeExtras($userId);
			try {
				$overtimeYtdBalance = $this->overtimeDisplayService->getYearToDateBalanceForTrafficLight($userId);
			} catch (\Throwable $e) {
				$overtimeYtdBalance = 0.0;
			}

			// Get stats for sidebar
			$timeEntryCount = $this->timeEntryMapper->countByUser($userId);
			$absenceCount = $this->absenceMapper->countByUser($userId, \OCA\ArbeitszeitCheck\Db\Absence::REQUEST_STATUSES);

			// Employee welcome: no time entries yet, and not dismissed.
			// Admin setup card: separate flag, until that admin dismisses it.
			$onboardingCompleted = false;
			try {
				$onboardingSetting = $this->userSettingsMapper->getSetting($userId, 'onboarding_completed');
				$onboardingCompleted = $onboardingSetting !== null && $onboardingSetting->getSettingValue() === '1';
			} catch (\Throwable $e) {
				$onboardingCompleted = false;
			}
			$navFlags = $this->getNavigationFlags($userId);
			$showAdminSetupWelcome = !empty($navFlags['showAdminNav']) && !$this->isAdminSetupWelcomeDismissed($userId);
			// The employee welcome stays a first visit. The admin setup card stays
			// until that admin dismisses it, even after they already have time entries.
			$isFirstTimeUser = $timeEntryCount === 0 && !$onboardingCompleted && !$showAdminSetupWelcome;
			$pendingCorrectionCount = count($this->timeEntryMapper->findByUserAndStatus(
				$userId,
				\OCA\ArbeitszeitCheck\Db\TimeEntry::STATUS_PENDING_APPROVAL
			));

			$currentYear = (int)date('Y');
			$vacationStats = $this->absenceService->getVacationStats($userId, $currentYear);
			$workingTimeModelMissing = $this->isWorkingTimeModelMissing($userId);
			$projectCheckLinkingEnabled = $this->projectCheckIntegration->isLinkingEnabledForUser($userId);

			$premiumSummary = [
				'enabled' => false,
				'buckets' => [],
			];
			try {
				$premiumSvc = \OCP\Server::get(\OCA\ArbeitszeitCheck\Service\PremiumSurchargeService::class);
				if ($premiumSvc->isEnabled()) {
					$premiumSummary = $premiumSvc->summariseForUser(
						$userId,
						new \DateTime('first day of this month'),
						new \DateTime('today')
					);
				}
			} catch (\Throwable) {
				$premiumSummary = ['enabled' => false, 'buckets' => []];
			}

			$params = $this->buildShellParams(
				'dashboard',
				$this->l10n->t('Dashboard'),
				$this->l10n->t('See your current work status, today\'s hours, and recent time entries'),
				array_merge($navFlags, ['pendingCorrectionCount' => $pendingCorrectionCount]),
			) + [
				'status' => $status,
				'overtime' => $overtimeData,
				'weekOvertime' => $weekOvertime,
				'hoursGlance' => $hoursGlance,
				'overtimeYtdBalance' => $overtimeYtdBalance,
				'absenceCreditHoursYtd' => $absenceCreditHoursYtd,
				'sollReductionHoursYtd' => $sollReductionHoursYtd,
				'overtimeBalancePdfUrl' => $this->urlGenerator->linkToRoute('arbeitszeitcheck.page.overtimeBalancePdf'),
				'overtimeBank' => $overtimeExtras['overtimeBank'],
				'overtimeTrafficLight' => $overtimeExtras['overtimeTrafficLight'],
				'overtimePayoutHistory' => $overtimeExtras['overtimePayoutHistory'],
				'compDaysEstimate' => $overtimeExtras['compDaysEstimate'],
				// overtime_comp deep-link only when the type is creatable —
				// never render a dead-end CTA (Bachus: hide, don't disable).
				'absenceCreateCompUrl' => \OCA\ArbeitszeitCheck\Support\AbsenceTypeCatalog::isCreatable(\OCA\ArbeitszeitCheck\Db\Absence::TYPE_OVERTIME_COMP)
					? $this->urlGenerator->linkToRoute('arbeitszeitcheck.absence.create') . '?type=' . \OCA\ArbeitszeitCheck\Db\Absence::TYPE_OVERTIME_COMP
					: '',
				'premiumSummary' => $premiumSummary,
				'error' => $overtimeExtras['error'],
				'recentEntries' => $recentEntries,
				'isFirstTimeUser' => $isFirstTimeUser,
				'showAdminSetupWelcome' => $showAdminSetupWelcome,
				'workingTimeModelMissing' => $workingTimeModelMissing,
				'projectCheckAvailable' => $this->projectCheckIntegration->isProjectCheckAvailable(),
				'projectCheckEnabled' => $projectCheckLinkingEnabled,
				'dismissedHints' => $this->dismissedHintIds($userId),
				'projectCheckProjects' => $projectCheckLinkingEnabled ? $this->projectCheckIntegration->getAvailableProjects($userId) : [],
				'workLocation' => $this->workLocationChipContext($userId, $status),
				'pendingExternalStamps' => $this->listPendingExternalStamps($userId),
				'attentionItems' => $this->loadAttentionItems($userId),
				'timeCapture' => $this->timeCaptureMethodService->getSettings($userId),
				'stats' => [
					'total_time_entries' => $timeEntryCount,
					'total_absences' => $absenceCount,
					'vacation_days_remaining' => (float)($vacationStats['remaining'] ?? 0),
					'vacation_days_used_this_year' => (float)($vacationStats['used'] ?? 0),
					'vacation_carryover_days' => (float)($vacationStats['carryover_days'] ?? 0),
					'vacation_carryover_usable' => (float)($vacationStats['carryover_usable'] ?? 0),
					'vacation_carryover_expires_on' => $vacationStats['carryover_expires_on'] ?? null,
					'vacation_carryover_locked_after_deadline' => (bool)($vacationStats['carryover_unused_locked_after_deadline'] ?? false),
					'vacation_annual_remaining' => (float)($vacationStats['annual_remaining_after_approved'] ?? 0),
					'vacation_carryover_remaining' => (float)($vacationStats['carryover_remaining_after_approved'] ?? 0),
					'vacation_carryover_max_cap' => $vacationStats['carryover_max_cap'] ?? null,
					'vacation_annual_entitlement' => (float)($vacationStats['entitlement'] ?? 0),
					'vacation_year' => (int)($vacationStats['year'] ?? $currentYear),
					'vacation_year_mode' => (string)($vacationStats['vacation_year_mode'] ?? 'calendar'),
					'vacation_year_label' => (string)($vacationStats['vacation_year_label'] ?? (string)$currentYear),
					'vacation_year_error' => $vacationStats['vacation_year_error'] ?? null,
					'vacation_unit' => (string)($vacationStats['vacation_unit'] ?? 'days'),
					'vacation_hours_per_day' => (float)($vacationStats['vacation_hours_per_day'] ?? Constants::DEFAULT_VACATION_HOURS_PER_DAY),
					// B-5: sick days shown separately — never merged into vacation.
					'sick_days_this_year' => (float)($vacationStats['sick_days'] ?? 0),
					// Sick days are counted over the calendar year, not the
					// (possibly anniversary-based) vacation year — keep the
					// label honest when the two differ.
					'sick_year' => $currentYear,
				],
			];

			$response = new TemplateResponse('arbeitszeitcheck', 'dashboard', $params);
			return $this->configureCSP($response);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in PageController::dashboard: ' . $e->getMessage(), ["exception" => $e]);
			$errorMessage = $this->buildSafePageErrorMessage($e);
			$user = $this->userSession->getUser();
			$userId = $user !== null ? $user->getUID() : '';
			$navFlags = $this->getNavigationFlagsForSession();
			$response = new TemplateResponse('arbeitszeitcheck', 'dashboard', $this->buildShellParams(
				'dashboard',
				$this->l10n->t('Dashboard'),
				$this->l10n->t('See your current work status, today\'s hours, and recent time entries'),
				$navFlags,
			) + [
				'status' => [],
				'overtime' => [],
				'weekOvertime' => [],
				'hoursGlance' => [],
				'overtimeYtdBalance' => 0.0,
				'absenceCreditHoursYtd' => 0.0,
				'sollReductionHoursYtd' => 0.0,
				'overtimeBank' => ['enabled' => false, 'bank_max_hours' => 100.0, 'banked_hours' => 0.0, 'bank_fill_percent' => 0.0, 'payout_eligible_hours' => 0.0, 'effective_balance' => 0.0, 'bank_state' => 'disabled'],
				'overtimeTrafficLight' => ['enabled' => false, 'state' => 'green', 'direction' => null, 'level' => null, 'balance' => 0.0],
				'overtimePayoutHistory' => ['items' => [], 'total' => 0],
				'premiumSummary' => ['enabled' => false, 'buckets' => []],
				'recentEntries' => [],
				'isFirstTimeUser' => $userId === '' || empty($navFlags['showAdminNav']),
				'showAdminSetupWelcome' => $userId !== '' && !empty($navFlags['showAdminNav']) && !$this->isAdminSetupWelcomeDismissed($userId),
				'workingTimeModelMissing' => false,
				'stats' => [
					'total_time_entries' => 0,
					'total_absences' => 0,
					'vacation_days_remaining' => 0,
					'vacation_days_used_this_year' => 0,
					'vacation_carryover_days' => 0,
					'vacation_carryover_usable' => 0,
					'vacation_carryover_expires_on' => null,
					'vacation_carryover_locked_after_deadline' => false,
					'vacation_annual_remaining' => 0,
					'vacation_carryover_remaining' => 0,
					'vacation_carryover_max_cap' => null,
					'vacation_annual_entitlement' => 0,
					'vacation_year' => (int)date('Y'),
				],
				'error' => $errorMessage,
				'timeCapture' => $userId !== '' ? $this->resolveTimeCaptureSettings($userId) : [
					'clockStampingEnabled' => false,
					'manualTimeEntryEnabled' => false,
				],
			]);
			return $this->configureCSP($response);
		}
	}

	/**
	 * Time entries page
	 *
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function timeEntries(): TemplateResponse
	{
		$extraScripts = ['time-entry-correction', 'time-entry-form-accessibility'];
		$extraStyles = ['common/time-pair-matrix', 'time-entries', 'time-entry-correction', 'time-entry-form-accessibility', 'common/projectcheck'];
		// time-entry-form.js is loaded only on create/edit via TimeEntryController::registerTimeEntryFormAssets()
		$this->registerFrontEndAssets('arbeitszeitcheck-main', null, $extraStyles, [
			'common/datepicker',
			'common/validation',
			'common/table-pager',
		]);
		foreach ($extraScripts as $script) {
			\OCP\Util::addScript('arbeitszeitcheck', $script);
		}
		if ($this->workLocationCatalogEnabled()) {
			\OCP\Util::addScript('arbeitszeitcheck', 'common/work-location-catalog');
		}
		if ($this->config->getAppValue('arbeitszeitcheck', Constants::CONFIG_MONTH_CLOSURE_ENABLED, '0') === '1') {
			\OCP\Util::addScript('arbeitszeitcheck', 'month-closure');
		}

		try {
			$userId = $this->getUserId();
			// KPI basis: the unfiltered newest-100 window (unchanged semantics).
			$allEntries = $this->timeEntryMapper->findByUser($userId, 100);

			// Read filter params (query string: start_date, end_date, status).
			// The list page filter panel navigates with these params — they must
			// actually narrow the list or the Filter UI is dead chrome.
			$startDateParam = $this->request->getParam('start_date');
			$endDateParam = $this->request->getParam('end_date');
			$statusParam = $this->request->getParam('status');
			$filterStartDt = null;
			$filterEndDt = null;
			if (!empty($startDateParam) && !empty($endDateParam)) {
				try {
					$filterStartDt = new \DateTime($startDateParam . ' 00:00:00');
					$filterEndDt = new \DateTime($endDateParam . ' 23:59:59');
				} catch (\Throwable $e) {
					$filterStartDt = null;
					$filterEndDt = null;
				}
			}
			$allowedStatuses = [
				\OCA\ArbeitszeitCheck\Db\TimeEntry::STATUS_ACTIVE,
				\OCA\ArbeitszeitCheck\Db\TimeEntry::STATUS_COMPLETED,
				\OCA\ArbeitszeitCheck\Db\TimeEntry::STATUS_PENDING_APPROVAL,
				\OCA\ArbeitszeitCheck\Db\TimeEntry::STATUS_PAUSED,
			];
			$filterStatus = (!empty($statusParam) && in_array($statusParam, $allowedStatuses, true))
				? $statusParam
				: '';
			$filterWorkLocation = $this->normalizeWorkLocationFilter($this->request->getParam('work_location'));
			$filtersActive = $filterStartDt !== null || $filterStatus !== '' || $filterWorkLocation !== '';
			if ($filtersActive) {
				// The filter scope runs in SQL — filtering the newest-100 window
				// in PHP would silently hide matching rows outside it.
				$entries = $this->timeEntryMapper->findByUserFiltered(
					$userId,
					$filterStartDt,
					$filterEndDt,
					$filterStatus,
					$filterWorkLocation,
				);
			} else {
				$entries = $allEntries;
			}
			// Filter form repopulation (European format for date inputs).
			$filterStartDate = $filterStartDt ? $filterStartDt->format('d.m.Y') : '';
			$filterEndDate = $filterEndDt ? $filterEndDt->format('d.m.Y') : '';

			$pendingCorrectionCount = count($this->timeEntryMapper->findByUserAndStatus(
				$userId,
				\OCA\ArbeitszeitCheck\Db\TimeEntry::STATUS_PENDING_APPROVAL
			));

			$timeEntryCount = $this->timeEntryMapper->countByUser($userId);
			
			// Get compliance configuration for frontend validation
			$maxDailyHours = $this->getConfiguredMaxDailyHours();
			$complianceStrictMode = $this->config->getAppValue('arbeitszeitcheck', 'compliance_strict_mode', '0') === '1';

			$navFlags = $this->getNavigationFlags($userId);
			$navFlags['pendingCorrectionCount'] = $pendingCorrectionCount;
			
			$deletionEligibility = [];
			foreach ($entries as $entry) {
				$deletionEligibility[$entry->getId()] = $this->deletionPolicy->evaluate($entry);
			}

			$entryPagerFilters = [];
			if ($filterStartDt !== null && $filterEndDt !== null) {
				$entryPagerFilters['start_date'] = $filterStartDt->format('Y-m-d');
				$entryPagerFilters['end_date'] = $filterEndDt->format('Y-m-d');
			}
			if ($filterStatus !== '') {
				$entryPagerFilters['status'] = $filterStatus;
			}
			if ($filterWorkLocation !== '') {
				$entryPagerFilters['work_location'] = $filterWorkLocation;
			}
			$entryPager = TablePager::state(
				count($entries),
				$this->request->getParam('page'),
				$this->request->getParam('per_page'),
			);
			$entryPager['filters'] = $entryPagerFilters;

			$params = $this->buildTimeEntriesShellParams('list', $navFlags) + [
				'entries' => $entries,
				'entryPager' => $entryPager,
				// Filtered lists load every match — the "latest N of M" window
				// disclosure only applies to the unfiltered newest-100 list.
				'entryListLoaded' => count($entries),
				'entryListTotal' => $filtersActive ? count($entries) : $timeEntryCount,
				'deletionEligibility' => $deletionEligibility,
				'mode' => 'list',
				'filterStartDate' => $filterStartDate,
				'filterEndDate' => $filterEndDate,
				'filterStatus' => $filterStatus,
				'filterWorkLocation' => $filterWorkLocation,
				// Stats stay global (full list) — filtering must not zero the KPI
				// cards, which would look like a load failure (dishonest empty).
				'stats' => [
					'total_time_entries' => $timeEntryCount,
					'entries_this_month' => count(array_filter($allEntries, function($entry) {
						return $entry->getStartTime() && $entry->getStartTime()->format('Y-m') === date('Y-m');
					})),
					'total_hours' => array_reduce($allEntries, function($sum, $entry) {
						// KPI card — tariff basis (net + paid-break snapshot).
						return $sum + ($entry->getCountedPaidDurationHours() ?? 0.0);
					}, 0)
				],
				'maxDailyHours' => $maxDailyHours,
				'complianceStrictMode' => $complianceStrictMode,
				'monthClosureEnabled' => $this->config->getAppValue('arbeitszeitcheck', Constants::CONFIG_MONTH_CLOSURE_ENABLED, '0') === '1',
				'timeCapture' => $this->timeCaptureMethodService->getSettings($userId),
				'dismissedHints' => $this->dismissedHintIds($userId),
			];

			$response = new TemplateResponse('arbeitszeitcheck', 'time-entries', $params);
			return $this->configureCSP($response);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in PageController::timeEntries: ' . $e->getMessage(), ["exception" => $e]);
			$errorMessage = $this->buildSafePageErrorMessage($e);
			$navFlags = $this->getNavigationFlagsForSession();
			$user = $this->userSession->getUser();
			$userId = $user !== null ? $user->getUID() : '';
			$response = new TemplateResponse('arbeitszeitcheck', 'time-entries', $this->buildTimeEntriesShellParams('list', $navFlags) + [
				'entries' => [],
				'mode' => 'list',
				'error' => $errorMessage,
				'stats' => ['total_time_entries' => 0, 'entries_this_month' => 0, 'total_hours' => 0],
				'maxDailyHours' => 10.0,
				'complianceStrictMode' => false,
				'monthClosureEnabled' => false,
				'timeCapture' => $userId !== '' ? $this->resolveTimeCaptureSettings($userId) : [
					'clockStampingEnabled' => false,
					'manualTimeEntryEnabled' => false,
				],
			]);
			return $this->configureCSP($response);
		}
	}

	/**
	 * Absences page
	 *
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function absences(): TemplateResponse
	{
		$this->registerFrontEndAssets('arbeitszeitcheck-main', 'absences', ['absences'], ['common/datepicker', 'common/table-pager', 'common/absence-sick-conversion', 'common/absence-cancel-request', 'wishes']);
		Util::addScript('arbeitszeitcheck', 'entitlement-explainer');
		if ($this->specialEntitlementsEnabled()) {
			Util::addScript('arbeitszeitcheck', 'absence-entitlements');
		}

		try {
			$userId = $this->getUserId();

		// Read filter params (query string: start_date, end_date, status, type)
		$startDateParam = $this->request->getParam('start_date');
		$endDateParam = $this->request->getParam('end_date');
		$statusParam = $this->request->getParam('status');
		$typeParam = trim((string)$this->request->getParam('type', ''));
		$filterType = ($typeParam !== '' && \OCA\ArbeitszeitCheck\Support\AbsenceTypeCatalog::isCreatable($typeParam))
			? $typeParam
			: '';

		$filters = [];
		$filterStartDt = null;
		$filterEndDt = null;
		if (!empty($startDateParam) && !empty($endDateParam)) {
			try {
				$filterStartDt = new \DateTime($startDateParam);
				$filterEndDt = new \DateTime($endDateParam);
				$filters['date_range'] = ['start' => $filterStartDt, 'end' => $filterEndDt];
			} catch (\Throwable $e) {
				// ignore invalid dates
			}
		}
		if (!empty($statusParam) && in_array($statusParam, \OCA\ArbeitszeitCheck\Db\Absence::REQUEST_STATUSES, true)) {
			$filters['status'] = $statusParam;
		}

		if (!empty($filters)) {
			$absences = $this->absenceService->getAbsencesByUser($userId, $filters);
			// Service uses either date_range or status; if we had both, apply status filter in PHP
			if (isset($filters['date_range']) && isset($filters['status'])) {
				$absences = array_values(array_filter($absences, function ($a) use ($filters) {
					return $a->getStatus() === $filters['status'];
				}));
			}
		} else {
			$absences = $this->absenceMapper->findByUser($userId, null, null, \OCA\ArbeitszeitCheck\Db\Absence::REQUEST_STATUSES);
		}
		if ($filterType !== '') {
			$absences = array_values(array_filter($absences, static function ($absence) use ($filterType): bool {
				$rowType = (string)$absence->getType();
				if ($rowType === $filterType) {
					return true;
				}
				// Older rows stored sick leave as "sick".
				return $filterType === \OCA\ArbeitszeitCheck\Db\Absence::TYPE_SICK_LEAVE && $rowType === 'sick';
			}));
		}

		// Get stats for sidebar (always from full list for consistent sidebar numbers)
		$timeEntryCount = $this->timeEntryMapper->countByUser($userId);
		$absenceCount = $this->absenceMapper->countByUser($userId, \OCA\ArbeitszeitCheck\Db\Absence::REQUEST_STATUSES);

		// Calculate vacation stats: remaining and used for current year only.
		// Only vacation (type=vacation) absences count; sick leave etc. are excluded.
		$currentYear = (int)date('Y');
		$vacationStats = $this->absenceService->getVacationStats($userId, $currentYear);
		$vacationDaysRemaining = (float)($vacationStats['remaining'] ?? 0);
		$vacationDaysUsedThisYear = (float)($vacationStats['used'] ?? 0);
		$vacationCarryoverDays = (float)($vacationStats['carryover_days'] ?? 0);
		$vacationCarryoverUsable = (float)($vacationStats['carryover_usable'] ?? 0);
		$vacationCarryoverExpiresOn = $vacationStats['carryover_expires_on'] ?? null;
		$vacationCarryoverLockedAfterDeadline = (bool)($vacationStats['carryover_unused_locked_after_deadline'] ?? false);
		$vacationAnnualEntitlement = (float)($vacationStats['entitlement'] ?? 0);
		$vacationAnnualRemaining = (float)($vacationStats['annual_remaining_after_approved'] ?? 0);
		$vacationCarryoverRemaining = (float)($vacationStats['carryover_remaining_after_approved'] ?? 0);
		$vacationCarryoverMaxCap = $vacationStats['carryover_max_cap'] ?? null;

		// Current filter values for the form (European format for date inputs)
		$filterStartDate = $filterStartDt ? $filterStartDt->format('d.m.Y') : '';
		$filterEndDate = $filterEndDt ? $filterEndDt->format('d.m.Y') : '';

		// Check if user has colleagues (for substitute field visibility)
		$colleagueIds = $this->teamResolver->getColleagueIds($userId);
		$hasColleagues = count($colleagueIds) > 0;

		// Which absence types require a substitute (admin setting)
		$requireSubstituteJson = $this->config->getAppValue('arbeitszeitcheck', 'require_substitute_types', '[]');
		$requireSubstituteTypes = json_decode($requireSubstituteJson, true);
		$requireSubstituteTypes = is_array($requireSubstituteTypes) ? $requireSubstituteTypes : [];

		// Opt-in half-day types (AZC-HALF-DAY-NON-VACATION) — the day-length
		// control renders only for these; credit-effect types get the
		// "planned time credited at half" preview copy, others the neutral one.
		$halfDayEnabledTypes = \OCA\ArbeitszeitCheck\Support\HalfDayTypePolicy::enabledTypesFromConfig($this->config);
		$halfDayCreditTypes = \OCA\ArbeitszeitCheck\Support\HalfDayTypePolicy::creditEffectTypes($halfDayEnabledTypes);

		$navFlags = $this->getNavigationFlags($userId);

		// FM-06 Urlaubswünsche card: visible whenever wishes exist (disable-
		// drift — the flag may be off while owned wishes must stay
		// deletable); the create/convert CTAs render only when enabled.
		$wishes = [];
		$wishesEnabled = false;
		try {
			$wishes = $this->absenceService->listWishes($userId);
			$wishesEnabled = $this->absenceService->plannedAbsencesEnabled();
		} catch (\Throwable) {
			$wishes = [];
			$wishesEnabled = false;
		}
		// A wish converts to a vacation request, so the org's substitute rule
		// for `vacation` decides whether the submit dialog must offer a picker
		// (FM-06 / D9). Read here, never guessed client-side.
		$requireSubstituteTypes = json_decode(
			$this->config->getAppValue('arbeitszeitcheck', 'require_substitute_types', '[]'),
			true
		);
		$wishSubstituteRequired = in_array(
			\OCA\ArbeitszeitCheck\Db\Absence::TYPE_VACATION,
			is_array($requireSubstituteTypes) ? $requireSubstituteTypes : [],
			true
		);

		$employeeHasAssignableManager = $this->teamResolver->hasAssignableManagerForEmployee($userId);
		$useAppTeams = $this->teamResolver->useAppTeams();

		// Pending requests count: must use full list so filter doesn't affect stats
		$absencesForStats = ($filters === [] && $filterType === '') ? $absences : $this->absenceMapper->findByUser($userId, null, null, \OCA\ArbeitszeitCheck\Db\Absence::REQUEST_STATUSES);
		$pendingCount = count(array_filter($absencesForStats, function ($a) {
			return in_array($a->getStatus(), ['pending', 'substitute_pending'], true);
		}));
		$showHomeOfficeMigrationHint = count(array_filter($absencesForStats, static function ($a) {
			return $a->getType() === 'home_office';
		})) > 0;

		// Precompute working days for absences with days=NULL (HolidayService, state-aware)
		$computedWorkingDays = [];
		foreach ($absences as $a) {
			if ($a->getDays() === null) {
				$computedWorkingDays[$a->getId()] = $this->absenceService->getWorkingDaysForDisplay($a);
			}
		}

		$absencePagerFilters = [];
		if ($filterStartDt && $filterEndDt) {
			$absencePagerFilters['start_date'] = $filterStartDt->format('Y-m-d');
			$absencePagerFilters['end_date'] = $filterEndDt->format('Y-m-d');
		}
		if ($filterType !== '') {
			$absencePagerFilters['type'] = $filterType;
		}
		if (isset($filters['status']) && is_string($filters['status']) && $filters['status'] !== '') {
			$absencePagerFilters['status'] = $filters['status'];
		}
		$absencePager = TablePager::state(
			count($absences),
			$this->request->getParam('page'),
			$this->request->getParam('per_page'),
		);
		$absencePager['filters'] = $absencePagerFilters;

		$params = $this->buildShellParams(
			'absences',
			$this->l10n->t('Absences'),
			$this->l10n->t('Request time off, track vacation balance, and manage your absence history'),
			$navFlags,
		) + [
			'absences' => $absences,
			'absencePager' => $absencePager,
			'computedWorkingDays' => $computedWorkingDays,
			'hasColleagues' => $hasColleagues,
			'requireSubstituteTypes' => $requireSubstituteTypes,
			'halfDayEnabledTypes' => $halfDayEnabledTypes,
			'halfDayCreditTypes' => $halfDayCreditTypes,
			'filterStartDate' => $filterStartDate,
			'filterEndDate' => $filterEndDate,
			'filterStatus' => $statusParam ?? '',
			'filterType' => $filterType,
			'stats' => [
				'total_time_entries' => $timeEntryCount,
				'total_absences' => $absenceCount,
				'vacation_days_remaining' => $vacationDaysRemaining,
				'vacation_days_used_this_year' => $vacationDaysUsedThisYear,
				'vacation_carryover_days' => $vacationCarryoverDays,
				'vacation_carryover_usable' => $vacationCarryoverUsable,
				'vacation_carryover_expires_on' => $vacationCarryoverExpiresOn,
				'vacation_carryover_locked_after_deadline' => $vacationCarryoverLockedAfterDeadline,
				'vacation_annual_remaining' => $vacationAnnualRemaining,
				'vacation_carryover_remaining' => $vacationCarryoverRemaining,
				'vacation_carryover_max_cap' => $vacationCarryoverMaxCap,
				'vacation_annual_entitlement' => $vacationAnnualEntitlement,
				'vacation_year' => (int)($vacationStats['year'] ?? $currentYear),
				'vacation_year_mode' => (string)($vacationStats['vacation_year_mode'] ?? 'calendar'),
				'vacation_year_label' => (string)($vacationStats['vacation_year_label'] ?? (string)$currentYear),
				'vacation_year_error' => $vacationStats['vacation_year_error'] ?? null,
				'vacation_unit' => (string)($vacationStats['vacation_unit'] ?? 'days'),
				'vacation_hours_per_day' => (float)($vacationStats['vacation_hours_per_day'] ?? Constants::DEFAULT_VACATION_HOURS_PER_DAY),
				'pending_requests' => $pendingCount,
			],
			'employeeHasAssignableManager' => $employeeHasAssignableManager,
			'useAppTeams' => $useAppTeams,
			'showHomeOfficeMigrationHint' => $showHomeOfficeMigrationHint,
			// Slice A supplements (FM-03): {type:{transport,estimated_cost}} +
			// org currency for the request form's progressive-disclosure block.
			'absenceSupplements' => \OCA\ArbeitszeitCheck\Support\AbsenceSupplementPolicy::map($this->config),
			'absenceCostCurrency' => \OCA\ArbeitszeitCheck\Support\AbsenceSupplementPolicy::costCurrency($this->config),
			// FM-06 wishes (Urlaubswünsche card).
			'wishes' => $wishes,
			'wishesEnabled' => $wishesEnabled,
			'wishApiBase' => $this->urlGenerator->linkToRoute('arbeitszeitcheck.wish.index'),
			'wishLimit' => \OCA\ArbeitszeitCheck\Service\AbsenceService::PLANNED_WISH_LIMIT,
			'wishSubstituteRequired' => $wishSubstituteRequired,
			'wishColleaguesUrl' => $this->urlGenerator->linkToRoute('arbeitszeitcheck.absence.users'),
		];

			$response = new TemplateResponse('arbeitszeitcheck', 'absences', $params);
			return $this->configureCSP($response);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in PageController::absences: ' . $e->getMessage(), ["exception" => $e]);
			$errorMessage = $this->buildSafePageErrorMessage($e);
			$navFlags = $this->getNavigationFlagsForSession();
			$response = new TemplateResponse('arbeitszeitcheck', 'absences', $this->buildShellParams(
				'absences',
				$this->l10n->t('Absences'),
				$this->l10n->t('Request time off, track vacation balance, and manage your absence history'),
				$navFlags,
			) + [
				'absences' => [],
				'computedWorkingDays' => [],
				'hasColleagues' => false,
				'requireSubstituteTypes' => [],
				'filterStartDate' => '',
				'filterEndDate' => '',
				'filterStatus' => '',
				'filterType' => '',
				'error' => $errorMessage,
				'stats' => ['total_time_entries' => 0, 'total_absences' => 0, 'vacation_days_remaining' => 0, 'vacation_days_used_this_year' => 0, 'vacation_carryover_days' => 0, 'vacation_carryover_usable' => 0, 'vacation_carryover_expires_on' => null, 'vacation_carryover_locked_after_deadline' => false, 'vacation_annual_remaining' => 0, 'vacation_carryover_remaining' => 0, 'vacation_carryover_max_cap' => null, 'vacation_annual_entitlement' => 0, 'vacation_year' => (int)date('Y'), 'pending_requests' => 0],
				'employeeHasAssignableManager' => true,
				'useAppTeams' => false,
				'wishes' => [],
				'wishesEnabled' => false,
			]);
			return $this->configureCSP($response);
		}
	}

	/**
	 * Team planning page (FM-05) — month grid of team absences + wishes.
	 * Flag-off and no-scope callers get the disabled-state template; the
	 * API itself is independently gated (404 / 403), so the page never
	 * becomes a data leak either way.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function teamPlanning(): TemplateResponse
	{
		$this->registerFrontEndAssets('arbeitszeitcheck-main', 'team-planning', [], []);
		Util::addScript('arbeitszeitcheck', 'team-planning');

		$userId = $this->getUserId();
		$navFlags = $this->getNavigationFlags($userId);

		$enabled = false;
		$hasAccess = false;
		try {
			$tps = \OCP\Server::get(\OCA\ArbeitszeitCheck\Service\TeamPlanningService::class);
			$enabled = $tps->planningEnabled();
			$hasAccess = $enabled && $tps->callerHasPlanningAccess($userId);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->warning('TeamPlanningService unavailable in PageController::teamPlanning: ' . $e->getMessage());
		}

		$params = $this->buildShellParams(
			'team-planning',
			$this->l10n->t('Team planning'),
			$this->l10n->t('See who is absent and when vacation wishes overlap in your team'),
			$navFlags,
		) + [
			'teamPlanningEnabled' => $enabled,
			'teamPlanningAccess' => $hasAccess,
			'teamPlanningApi' => $this->urlGenerator->linkToRoute('arbeitszeitcheck.teamPlanning.absences'),
			'dismissedHints' => $this->dismissedHintIds($userId),
		];

		$response = new TemplateResponse('arbeitszeitcheck', 'team-planning', $params);
		return $this->configureCSP($response);
	}

	/**
	 * Employee business-trip page — list and create/detail in one view
	 * (spec §7.2: a dedicated capture route, never a big dialog form).
	 * The page itself is always renderable; the flag-off state explains
	 * that the organisation has not enabled trips. The API stays 404
	 * while disabled, so the JS cannot leak data either way.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function businessTrips(): TemplateResponse
	{
		$this->registerFrontEndAssets('arbeitszeitcheck-main', 'business-trips', ['business-trips'], ['common/datepicker']);
		Util::addScript('arbeitszeitcheck', 'business-trips');

		$userId = $this->getUserId();
		$navFlags = $this->getNavigationFlags($userId);

		$params = $this->buildShellParams(
			'business-trips',
			$this->l10n->t('Business trips'),
			$this->l10n->t('Record business trips, link working time, and submit them for review'),
			$navFlags,
		) + [
			'businessTripsEnabled' => $this->businessTripsEnabled(),
			'initialTripId' => 0,
			'tripApiBase' => $this->urlGenerator->linkToRoute('arbeitszeitcheck.business_trip.index'),
			'timeEntriesApi' => $this->urlGenerator->linkToRoute('arbeitszeitcheck.time_entry.apiIndex'),
		];

		$response = new TemplateResponse('arbeitszeitcheck', 'business-trips', $params);
		return $this->configureCSP($response);
	}

	/**
	 * Deep link into a single trip (emails, dashboard entries). The trip
	 * id is passed through to the client — ownership and existence are
	 * enforced by the API, never by the page.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function businessTripDetail(int $id): TemplateResponse
	{
		$this->registerFrontEndAssets('arbeitszeitcheck-main', 'business-trips', ['business-trips'], ['common/datepicker']);
		Util::addScript('arbeitszeitcheck', 'business-trips');

		$userId = $this->getUserId();
		$navFlags = $this->getNavigationFlags($userId);

		$params = $this->buildShellParams(
			'business-trips',
			$this->l10n->t('Business trip'),
			$this->l10n->t('Review the trip timeline, calculation, and status'),
			$navFlags,
		) + [
			'businessTripsEnabled' => $this->businessTripsEnabled(),
			'initialTripId' => $id,
			'tripApiBase' => $this->urlGenerator->linkToRoute('arbeitszeitcheck.business_trip.index'),
			'timeEntriesApi' => $this->urlGenerator->linkToRoute('arbeitszeitcheck.time_entry.apiIndex'),
		];

		$response = new TemplateResponse('arbeitszeitcheck', 'business-trips', $params);
		return $this->configureCSP($response);
	}

	private function specialEntitlementsEnabled(): bool
	{
		if ($this->workforceSuiteConfig !== null) {
			return $this->workforceSuiteConfig->isEnabled('special_entitlements_enabled');
		}
		return $this->config->getAppValue('arbeitszeitcheck', 'special_entitlements_enabled', '0') === '1';
	}

	/**
	 * Query value for the Zeiteinträge work-location filter.
	 * Unknown or non-string input is ignored so a crafted param cannot 500 the page.
	 */
	private function normalizeWorkLocationFilter(mixed $raw): string
	{
		if (!is_string($raw) || $raw === '') {
			return '';
		}
		try {
			return WorkLocation::normalize($raw) ?? '';
		} catch (\InvalidArgumentException) {
			return '';
		}
	}

	private function workLocationCatalogEnabled(): bool
	{
		if ($this->workforceSuiteConfig !== null) {
			return $this->workforceSuiteConfig->isEnabled('work_location_catalog_enabled');
		}
		return $this->config->getAppValue('arbeitszeitcheck', 'work_location_catalog_enabled', '0') === '1';
	}

	private function businessTripsEnabled(): bool
	{
		if ($this->workforceSuiteConfig !== null) {
			return $this->workforceSuiteConfig->isEnabled('business_trips_enabled');
		}
		// Fallback for constructions that predate the dependency (tests).
		return $this->config->getAppValue('arbeitszeitcheck', 'business_trips_enabled', '0') === '1';
	}

	/**
	 * Reports page
	 *
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function reports(): TemplateResponse|RedirectResponse
	{
		$this->registerFrontEndAssets('reports', 'reports', [], ['common/csv']);
		Util::addScript('arbeitszeitcheck', 'common/datepicker');

		try {
			$userId = $this->getUserId();
			// Use PermissionService as single source of truth for roles and permissions
			$canAccessReports = $this->permissionService->canAccessManagerDashboard($userId);
			$isAdmin = $this->permissionService->isAdmin($userId);
			$isManager = $canAccessReports && !$isAdmin;

			// Hard security gate: only admins and users with manager capabilities may access the reports area.
			// Everyone else is redirected back to the main dashboard so that the Reports page truly only exists
			// for managers and administrators.
			if (!$isAdmin && !$canAccessReports) {
				$redirectUrl = $this->urlGenerator->linkToRoute('arbeitszeitcheck.page.index');
				return new RedirectResponse($redirectUrl);
			}

			// Get stats for sidebar
			$timeEntryCount = $this->timeEntryMapper->countByUser($userId);
			$absenceCount = $this->absenceMapper->countByUser($userId, \OCA\ArbeitszeitCheck\Db\Absence::REQUEST_STATUSES);

			$navFlags = $this->getNavigationFlags($userId);

			$params = $this->buildShellParams(
				'reports',
				$this->l10n->t('Reports'),
				$this->l10n->t('Generate and export time entries, absences, and compliance reports'),
				$navFlags,
			) + [
				'stats' => [
					'total_time_entries' => $timeEntryCount,
					'total_absences' => $absenceCount,
				],
				'isAdmin' => $isAdmin,
				'isManager' => $isManager,
				// All valid types incl. deactivated custom codes — export
				// filtering must also reach historical rows (not just
				// currently-creatable types).
				'absenceTypeFilterOptions' => \OCA\ArbeitszeitCheck\Support\AbsenceTypeCatalog::labels($this->l10n),
				'premiumSurchargesEnabled' => $this->config->getAppValue(
					'arbeitszeitcheck',
					\OCA\ArbeitszeitCheck\Constants::CONFIG_PREMIUM_SURCHARGES_ENABLED,
					'0'
				) === '1',
			];

			$response = new TemplateResponse('arbeitszeitcheck', 'reports', $params);
			return $this->configureCSP($response);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in PageController::reports: ' . $e->getMessage(), ["exception" => $e]);
			$errorMessage = $this->buildSafePageErrorMessage($e);
			$navFlags = $this->getNavigationFlagsForSession();
			$response = new TemplateResponse('arbeitszeitcheck', 'reports', $this->buildShellParams(
				'reports',
				$this->l10n->t('Reports'),
				$this->l10n->t('Generate and export time entries, absences, and compliance reports'),
				$navFlags,
			) + [
				'error' => $errorMessage,
				'stats' => ['total_time_entries' => 0, 'total_absences' => 0],
				'isAdmin' => false,
				'isManager' => false,
				'premiumSurchargesEnabled' => false,
			]);
			return $this->configureCSP($response);
		}
	}

	/**
	 * Calendar page
	 *
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function calendar(): TemplateResponse
	{
		$this->registerFrontEndAssets('arbeitszeitcheck-main', 'calendar', ['calendar']);
		Util::addScript('arbeitszeitcheck', 'common/datepicker');

		try {
			$userId = $this->getUserId();

			// Get month from request parameter or use current month
			$requestMonth = $this->request->getParam('month');
			if ($requestMonth && preg_match('/^\d{4}-\d{2}$/', $requestMonth)) {
				$currentMonth = $requestMonth;
			} else {
				$currentMonth = date('Y-m');
			}

			$timeEntryCount = $this->timeEntryMapper->countByUser($userId);
			$absenceCount = $this->absenceMapper->countByUser($userId, \OCA\ArbeitszeitCheck\Db\Absence::REQUEST_STATUSES);
			$navFlags = $this->getNavigationFlags($userId);
			$timeCapture = $this->timeCaptureMethodService->getSettings($userId);

			$params = $this->buildShellParams(
				'calendar',
				$this->l10n->t('Calendar'),
				$this->l10n->t('See your working hours, absences, and public holidays in a monthly or weekly view'),
				$navFlags,
			) + [
				'currentMonth' => $currentMonth,
				'timeCapture' => $timeCapture,
				'timeEntryCreateUrl' => $this->urlGenerator->linkToRoute('arbeitszeitcheck.time_entry.create'),
				'stats' => [
					'total_time_entries' => $timeEntryCount,
					'total_absences' => $absenceCount,
				],
			];

			$response = new TemplateResponse('arbeitszeitcheck', 'calendar', $params);
			return $this->configureCSP($response);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in PageController::calendar: ' . $e->getMessage(), ['exception' => $e]);
			$errorMessage = $this->buildSafePageErrorMessage($e);
			$navFlags = $this->getNavigationFlagsForSession();
			$response = new TemplateResponse('arbeitszeitcheck', 'calendar', $this->buildShellParams(
				'calendar',
				$this->l10n->t('Calendar'),
				$this->l10n->t('See your working hours, absences, and public holidays in a monthly or weekly view'),
				$navFlags,
			) + [
				'error' => $errorMessage,
				'stats' => ['total_time_entries' => 0, 'total_absences' => 0],
				'currentMonth' => date('Y-m'),
			]);
			return $this->configureCSP($response);
		}
	}

	/**
	 * Timeline page
	 *
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function timeline(): TemplateResponse
	{
		$this->registerFrontEndAssets('arbeitszeitcheck-main', 'timeline', ['timeline']);

		try {
			$userId = $this->getUserId();

			$timeEntryCount = $this->timeEntryMapper->countByUser($userId);
			$absenceCount = $this->absenceMapper->countByUser($userId, \OCA\ArbeitszeitCheck\Db\Absence::REQUEST_STATUSES);
			$navFlags = $this->getNavigationFlags($userId);

			$params = $this->buildShellParams(
				'timeline',
				$this->l10n->t('Timeline'),
				$this->l10n->t('Browse time entries, absences, and holidays in chronological order'),
				$navFlags,
			) + [
				'stats' => [
					'total_time_entries' => $timeEntryCount,
					'total_absences' => $absenceCount,
				],
			];

			$response = new TemplateResponse('arbeitszeitcheck', 'timeline', $params);
			return $this->configureCSP($response);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in PageController::timeline: ' . $e->getMessage(), ['exception' => $e]);
			$errorMessage = $this->buildSafePageErrorMessage($e);
			$navFlags = $this->getNavigationFlagsForSession();
			$response = new TemplateResponse('arbeitszeitcheck', 'timeline', $this->buildShellParams(
				'timeline',
				$this->l10n->t('Timeline'),
				$this->l10n->t('Browse time entries, absences, and holidays in chronological order'),
				$navFlags,
			) + [
				'error' => $errorMessage,
				'stats' => ['total_time_entries' => 0, 'total_absences' => 0],
			]);
			return $this->configureCSP($response);
		}
	}

	/**
	 * Official phone and foyer-terminal apps on Google Play and the App Store.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getTheApp(): TemplateResponse
	{
		$this->registerFrontEndAssets('', 'get-the-app');
		$navFlags = $this->getNavigationFlagsForSession();
		$links = new MobileAppLinks();
		$lang = method_exists($this->l10n, 'getLanguageCode') ? (string)$this->l10n->getLanguageCode() : 'en';
		$params = $this->buildShellParams(
			'get-the-app',
			$this->l10n->t('Get the App'),
			$this->l10n->t('Official apps for Android and iOS, on your phone and at the foyer terminal.'),
			$navFlags,
		);
		$params['urls'] = array_merge($params['urls'] ?? [], [
			'playStore' => $links->playStoreUrl(),
			'kioskPlayStore' => $links->kioskPlayStoreUrl(),
			'appStore' => $links->appStoreUrl(),
			'kioskAppStore' => $links->kioskAppStoreUrl(),
			'mobileProductPage' => $links->productPageUrl($lang),
			'mobilePrivacyPage' => $links->privacyPageUrl($lang),
			'kioskPrivacyPage' => $links->kioskPrivacyPageUrl($lang),
			'vendorApps' => $links->vendorAppsPageUrl($lang),
		]);

		return $this->configureCSP(new TemplateResponse('arbeitszeitcheck', 'get-the-app', $params));
	}

	/**
	 * My settings index → default section (SETTINGS-PAGES-STANDARD).
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function settings(): RedirectResponse
	{
		$catalog = new EmployeeSettingsSectionCatalog();
		return new RedirectResponse(
			$catalog->url($this->urlGenerator, EmployeeSettingsSectionCatalog::DEFAULT_SECTION)
		);
	}

	/**
	 * My settings section page (`/settings/{section}`).
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function settingsSection(string $section): Response
	{
		$catalog = new EmployeeSettingsSectionCatalog();
		if (!$catalog->isSection($section)) {
			return new NotFoundResponse();
		}

		$settingsScripts = ['employee-settings-legacy-redirect'];
		if ($this->workLocationCatalogEnabled()) {
			$settingsScripts[] = 'common/work-location-catalog';
		}
		$this->registerFrontEndAssets(
			'settings',
			'settings',
			['common/projectcheck'],
			$settingsScripts
		);

		try {
			$userId = $this->getUserId();
			$timeEntryCount = $this->timeEntryMapper->countByUser($userId);
			$absenceCount = $this->absenceMapper->countByUser($userId, \OCA\ArbeitszeitCheck\Db\Absence::REQUEST_STATUSES);
			$navFlags = $this->getNavigationFlags($userId);

			$shell = $this->buildShellParams(
				'settings',
				$catalog->label($this->l10n, $section),
				'',
				$navFlags,
			);
			// SETTINGS-PAGES-STANDARD §7: App → My settings (link) → section
			$shell['breadcrumbSection'] = '';
			$shell['breadcrumbParent'] = [
				'label' => $this->l10n->t('My settings'),
				'url' => $catalog->url(
					$this->urlGenerator,
					EmployeeSettingsSectionCatalog::DEFAULT_SECTION
				),
			];

			$params = $shell + [
				'settingsSection' => $section,
				'settingsPages' => $catalog->chipBarPayload($this->l10n, $this->urlGenerator, $section),
				'stats' => [
					'total_time_entries' => $timeEntryCount,
					'total_absences' => $absenceCount,
				],
				'projectCheckAvailable' => $this->projectCheckIntegration->isProjectCheckAvailable(),
				'complianceProfile' => $this->buildComplianceProfileForSettings(),
				'dismissedHints' => $this->dismissedHintIds($userId),
			];

			$response = new TemplateResponse('arbeitszeitcheck', 'settings', $params);
			return $this->configureCSP($response);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in PageController::settingsSection: ' . $e->getMessage(), ['exception' => $e]);
			$errorMessage = $this->buildSafePageErrorMessage($e);
			$navFlags = $this->getNavigationFlagsForSession();
			$shell = $this->buildShellParams(
				'settings',
				$catalog->label($this->l10n, $section),
				'',
				$navFlags,
			);
			$shell['breadcrumbSection'] = '';
			$shell['breadcrumbParent'] = [
				'label' => $this->l10n->t('My settings'),
				'url' => $catalog->url(
					$this->urlGenerator,
					EmployeeSettingsSectionCatalog::DEFAULT_SECTION
				),
			];
			$response = new TemplateResponse('arbeitszeitcheck', 'settings', $shell + [
				'settingsSection' => $section,
				'settingsPages' => $catalog->chipBarPayload($this->l10n, $this->urlGenerator, $section),
				'error' => $errorMessage,
				'stats' => ['total_time_entries' => 0, 'total_absences' => 0],
				'complianceProfile' => $this->buildComplianceProfileForSettings(),
			]);
			return $this->configureCSP($response);
		}
	}

	/**
	 * Country-aware compliance blurbs for the personal settings page.
	 *
	 * @return array{
	 *   country: string,
	 *   lawName: string,
	 *   lead: string,
	 *   maxDailyHours: float,
	 *   minRestHours: float,
	 *   breakLines: list<string>,
	 *   sundayNote: string,
	 *   footerBlurb: string
	 * }
	 */
	/**
	 * B-2: dismissed hint ids for the current user (server-rendered, no layout jump).
	 *
	 * @return string[]
	 */
	private function dismissedHintIds(string $userId): array
	{
		try {
			$setting = $this->userSettingsMapper->getSetting($userId, 'dismissed_hints');
			$raw = $setting !== null ? json_decode((string)$setting->getSettingValue(), true) : null;
			if (!is_array($raw)) {
				return [];
			}
			return array_values(array_filter($raw, static fn ($v) => is_string($v) && $v !== ''));
		} catch (\Throwable) {
			return [];
		}
	}

	private function buildComplianceProfileForSettings(): array
	{
		$user = $this->userSession->getUser();
		$userId = $user !== null ? $user->getUID() : null;
		$profile = $this->timeTrackingService->lawProfile($userId);
		$maxDaily = max(1.0, min(24.0, (float)$this->config->getAppValue(
			'arbeitszeitcheck',
			'max_daily_hours',
			(string)$profile->dailyMaxHoursDefault
		)));
		$minRest = max(1.0, min(24.0, (float)$this->config->getAppValue(
			'arbeitszeitcheck',
			'min_rest_period',
			(string)$profile->minRestHoursDefault
		)));

		$breakLines = [];
		foreach ($profile->breakTiersAscending() as $tier) {
			$breakLines[] = $this->l10n->t(
				'From %1$s hours of work: at least %2$d minutes break (%3$s)',
				[
					LaborLawProfile::formatHoursLabel((float)$tier['afterHours']),
					(int)$tier['breakMinutes'],
					$profile->lawLabel('breaks'),
				]
			);
		}
		$breakPolicyBlock = $this->buildBreakPolicyBlockForSettings($userId);

		if ($profile->country === \OCA\ArbeitszeitCheck\Support\RegionRegistry::COUNTRY_AT) {
			return [
				'country' => 'AT',
				'lawName' => $this->l10n->t('Austrian working time law (AZG / ARG)'),
				'lead' => $this->l10n->t('Key rules from Austrian working time law that this app helps you follow.'),
				'maxDailyHours' => $maxDaily,
				'minRestHours' => $minRest,
				'breakLines' => $breakLines,
				'breakPolicy' => $breakPolicyBlock,
				'sundayNote' => $this->l10n->t('Sunday and public-holiday work is generally restricted (ARG §3) with exceptions.'),
				'footerBlurb' => $this->l10n->t('Working time tracking oriented on Austrian labour law (AZG/ARG) for Nextcloud'),
			];
		}

		if ($profile->country === \OCA\ArbeitszeitCheck\Support\RegionRegistry::COUNTRY_CH) {
			return [
				'country' => 'CH',
				'lawName' => $this->l10n->t('Swiss Labour Act (ArG)'),
				'lead' => $this->l10n->t('Key rules from Swiss working time law that this app helps you follow.'),
				'maxDailyHours' => $maxDaily,
				'minRestHours' => $minRest,
				'breakLines' => $breakLines,
				'breakPolicy' => $breakPolicyBlock,
				'sundayNote' => $this->l10n->t('Sunday and public-holiday work is generally restricted (ArG Art. 18) with exceptions.'),
				'footerBlurb' => $this->l10n->t('Working time tracking oriented on Swiss labour law (ArG) for Nextcloud'),
			];
		}

		return [
			'country' => 'DE',
			'lawName' => $this->l10n->t('German Labor Law (Arbeitszeitgesetz - ArbZG)'),
			'lead' => $this->l10n->t('Key rules from German working time law that this app helps you follow.'),
			'maxDailyHours' => $maxDaily,
			'minRestHours' => $minRest,
			'breakLines' => $breakLines,
			'breakPolicy' => $breakPolicyBlock,
			'sundayNote' => $this->l10n->t('Sunday work is generally prohibited with exceptions'),
			'footerBlurb' => $this->l10n->t('German labor law compliant time tracking for Nextcloud'),
		];
	}

	/**
	 * Effective break-policy view for the employee settings page: merged
	 * law/org/model tiers, windows and presence rules with source labels.
	 * Fails open to a non-enforced empty block.
	 *
	 * @return array{
	 *   enforced: bool,
	 *   ruleLines: list<string>,
	 *   windowLines: list<string>,
	 *   presenceLines: list<string>,
	 *   deductionMode: string
	 * }
	 */
	private function buildBreakPolicyBlockForSettings(?string $userId): array
	{
		$empty = ['enforced' => false, 'ruleLines' => [], 'windowLines' => [], 'presenceLines' => [],
			'deductionMode' => \OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::DEDUCTION_STRICT];
		try {
			$resolver = \OCP\Server::get(\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::class);
		} catch (\Throwable) {
			return $empty;
		}

		try {
			$ruleLines = [];
			foreach ($resolver->effectiveTiers($userId) as $tier) {
				$sourceLabel = match ($tier['source']) {
					\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::SOURCE_ORG => $this->l10n->t('organisation rule'),
					\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::SOURCE_MODEL => $this->l10n->t('working time model'),
					default => null,
				};
				$line = $this->l10n->t(
					'From %1$s hours of work: at least %2$d minutes break',
					[
						LaborLawProfile::formatHoursLabel((float)$tier['afterHours']),
						(int)$tier['breakMinutes'],
					]
				);
				$ruleLines[] = $sourceLabel !== null ? $line . ' (' . $sourceLabel . ')' : $line;
			}

			$windowLines = [];
			foreach ($resolver->windows() as $window) {
				$windowLines[] = $window['mode'] === \OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::MODE_REQUIRED
					? $this->l10n->t('Break must overlap %1$s–%2$s', [$window['start'], $window['end']])
					: $this->l10n->t('Automatic breaks are placed in %1$s–%2$s', [$window['start'], $window['end']]);
			}

			$weekdayNames = [
				1 => $this->l10n->t('Monday'), 2 => $this->l10n->t('Tuesday'),
				3 => $this->l10n->t('Wednesday'), 4 => $this->l10n->t('Thursday'),
				5 => $this->l10n->t('Friday'), 6 => $this->l10n->t('Saturday'),
				7 => $this->l10n->t('Sunday'),
			];
			$presenceLines = [];
			foreach ($resolver->modelRulesForUser($userId)['presence_windows'] as $w) {
				$presenceLines[] = $this->l10n->t(
					'%1$s %2$s–%3$s (working time model)',
					[$weekdayNames[$w['weekday']] ?? (string)$w['weekday'], $w['start'], $w['end']]
				);
			}

			return [
				'enforced' => $resolver->isEnforced(),
				'ruleLines' => $ruleLines,
				'windowLines' => $windowLines,
				'presenceLines' => $presenceLines,
				'deductionMode' => $resolver->deductionModeForUser($userId),
			];
		} catch (\Throwable) {
			return $empty;
		}
	}

	/**
	 * Resolve effective time capture for templates. Never defaults to both enabled —
	 * on failure we fall back to organisation defaults, then to both disabled.
	 *
	 * @return array{clockStampingEnabled: bool, manualTimeEntryEnabled: bool}
	 */
	private function resolveTimeCaptureSettings(string $userId): array
	{
		try {
			return $this->timeCaptureMethodService->getSettings($userId);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->warning(
				'Could not resolve user time capture settings, using organisation defaults',
				['userId' => $userId, 'exception' => $e],
			);
			try {
				return $this->timeCaptureMethodService->getOrganizationDefaults();
			} catch (\Throwable $inner) {
				return [
					'clockStampingEnabled' => false,
					'manualTimeEntryEnabled' => false,
				];
			}
		}
	}

	/**
	 * Whether the user has no active working time model assignment (W9 dashboard callout).
	 */
	private function isAdminSetupWelcomeDismissed(string $userId): bool
	{
		if ($userId === '') {
			return true;
		}
		try {
			$setting = $this->userSettingsMapper->getSetting($userId, 'admin_setup_onboarding_completed');

			return $setting !== null && $setting->getSettingValue() === '1';
		} catch (\Throwable $e) {
			return false;
		}
	}

	private function isWorkingTimeModelMissing(string $userId): bool
	{
		try {
			$mapper = \OCP\Server::get(\OCA\ArbeitszeitCheck\Db\UserWorkingTimeModelMapper::class);

			return $mapper->findCurrentByUser($userId) === null;
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->warning(
				'Could not resolve working time model for user ' . $userId . ': ' . $e->getMessage(),
				['exception' => $e],
			);

			return false;
		}
	}

	/**
	 * Ist/Soll period tiles for “Hours at a glance” (does not replace year Saldo).
	 *
	 * @param array<string, mixed> $day
	 * @param array<string, mixed> $week
	 * @param array<string, mixed> $month
	 * @param array<string, mixed> $year
	 * @return list<array{
	 *   key: string,
	 *   label: string,
	 *   period: string,
	 *   worked: float,
	 *   target: float,
	 *   delta: float
	 * }>
	 */
	private function buildHoursGlancePeriods(array $day, array $week, array $month, array $year): array
	{
		$formatPeriod = static function (array $row): string {
			$start = (string)($row['period_start'] ?? '');
			$end = (string)($row['period_end'] ?? '');
			if ($start !== '' && $end !== '' && $start !== $end) {
				return $start . ' – ' . $end;
			}
			return $start !== '' ? $start : $end;
		};

		$pack = static function (string $key, string $label, array $row) use ($formatPeriod): array {
			// FA-GLANCE: Ist = clocked + paid-absence credit (matches Saldo math;
			// total_hours_worked itself stays clocked-only for reports).
			$worked = round((float)($row['total_hours_worked'] ?? 0) + (float)($row['absence_credit_hours'] ?? 0), 2);
			$target = round((float)($row['required_hours'] ?? 0), 2);
			return [
				'key' => $key,
				'label' => $label,
				'period' => $formatPeriod($row),
				'worked' => $worked,
				'target' => $target,
				'delta' => round($worked - $target, 2),
				'credit' => round((float)($row['absence_credit_hours'] ?? 0), 2),
				// 'on_demand'|'degraded'|'weekly_contract'|'weekday_schedule' —
				// lets the tile render "no fixed target" instead of a bare 0,0 h.
				'basis' => (string)($row['required_hours_basis'] ?? ''),
			];
		};

		return [
			$pack('today', $this->l10n->t('Today'), $day),
			$pack('week', $this->l10n->t('This week'), $week),
			$pack('month', $this->l10n->t('This month'), $month),
			$pack('year', $this->l10n->t('This year'), $year),
		];
	}
}
