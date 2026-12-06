<?php

declare(strict_types=1);

/**
 * Settings controller for the arbeitszeitcheck app
 *
 * @copyright Copyright (c) 2024, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Controller;

use OCA\ArbeitszeitCheck\Constants;
use OCA\ArbeitszeitCheck\Db\UserSettingsMapper;
use OCA\ArbeitszeitCheck\Exception\NotAuthenticatedException;
use OCA\ArbeitszeitCheck\Support\ExceptionHttpStatus;
use OCA\ArbeitszeitCheck\Db\AuditLogMapper;
use OCA\ArbeitszeitCheck\Service\CSPService;
use OCA\ArbeitszeitCheck\Service\FrontEndAssetService;
use OCA\ArbeitszeitCheck\Service\PermissionService;
use OCA\ArbeitszeitCheck\Support\SchemaHealth;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\Server;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\DB\Exception as DBException;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\IL10N;
use OCP\Util;

/**
 * SettingsController
 */
class SettingsController extends Controller
{
	use CSPTrait;

	private IUserSession $userSession;
	private UserSettingsMapper $userSettingsMapper;
	private AuditLogMapper $auditLogMapper;
	private IL10N $l10n;
	private IURLGenerator $urlGenerator;
	private PermissionService $permissionService;
	private ?\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver $breakPolicyResolver;
	private ?\OCA\ArbeitszeitCheck\Service\WorkforcePolicyService $workforcePolicyService;

	public function __construct(
		string $appName,
		IRequest $request,
		IUserSession $userSession,
		UserSettingsMapper $userSettingsMapper,
		AuditLogMapper $auditLogMapper,
		IL10N $l10n,
		CSPService $cspService,
		IURLGenerator $urlGenerator,
		PermissionService $permissionService,
		?\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver $breakPolicyResolver = null,
		?\OCA\ArbeitszeitCheck\Service\WorkforcePolicyService $workforcePolicyService = null
	) {
		$this->breakPolicyResolver = $breakPolicyResolver;
		$this->workforcePolicyService = $workforcePolicyService;
		parent::__construct($appName, $request);
		$this->userSession = $userSession;
		$this->userSettingsMapper = $userSettingsMapper;
		$this->auditLogMapper = $auditLogMapper;
		$this->l10n = $l10n;
		$this->urlGenerator = $urlGenerator;
		$this->permissionService = $permissionService;
		$this->setCspService($cspService);
	}

	/**
	 * Legacy API: Get settings (alias for index)
	 *
	 * Legacy endpoint for backward compatibility. Returns settings data as JSON.
	 *
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	public function index_api(): JSONResponse
	{
		try {
			$user = $this->userSession->getUser();
			if (!$user) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('User not authenticated')
				], Http::STATUS_UNAUTHORIZED);
			}

			$userId = $user->getUID();
			$settings = [];

			// Get all user settings
			try {
				// Use getUserSettings method which returns all settings for the user
				$allSettings = $this->userSettingsMapper->getUserSettings($userId);
				foreach ($allSettings as $setting) {
					$settings[$setting->getSettingKey()] = $setting->getSettingValue();
				}
			} catch (\Throwable $e) {
				if ($this->isMissingTableException($e)) {
					\OCP\Log\logger('arbeitszeitcheck')->info('Settings table not yet available, returning empty user settings.');
				} else {
					\OCP\Log\logger('arbeitszeitcheck')->warning('Error getting settings: ' . $e->getMessage(), ['exception' => $e]);
				}
			}

			// Org-enforced break policy: report the effective value, not the
			// (possibly stale) stored opt-out — companions and the settings UI
			// must both see '1' while enforcement is active.
			$policyEnforced = $this->isBreakPolicyEnforced();
			if ($policyEnforced) {
				$settings['auto_break_calculation'] = '1';
			}

			return new JSONResponse([
				'success' => true,
				'settings' => $settings,
				'break_policy_enforced' => $policyEnforced,
				// Effective automatic-break convention (model ?? org ??
				// 'strict'); informational only — employees cannot override it.
				'break_policy_deduction_mode' => $this->breakDeductionMode($userId ?? null),
				// Spec §418 (BQ-01): org gap policy must be readable by
				// every client — companions render gap days the same way.
				'assignments_gap_policy' => $this->assignmentsGapPolicy(),
				// Optional-workforce parity (§9.1): hour-request and
				// correction affordances gate on these effective flags.
				'workforce_policy' => $this->workforcePolicyForClient(),
			]);
		} catch (\Throwable $e) {
			if ($this->isMissingTableException($e)) {
				\OCP\Log\logger('arbeitszeitcheck')->info('Settings API: table not yet available, returning empty settings.');
				return new JSONResponse(['success' => true, 'settings' => []]);
			}
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in SettingsController::index_api: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Employee-facing optional-workforce flags — the same effective values
	 * the write paths enforce (§9.1 GET parity). Fail closed to all-off.
	 *
	 * @return array<string, mixed>
	 */
	private function workforcePolicyForClient(): array
	{
		$off = [
			'employeeCorrectionRequests' => false,
			'hourlyAbsenceTypes' => [],
			'absenceContractVersion' => 1,
		];
		try {
			$svc = $this->workforcePolicyService
				?? \OCP\Server::get(\OCA\ArbeitszeitCheck\Service\WorkforcePolicyService::class);
			$policy = $svc->get();
			return [
				'employeeCorrectionRequests' => $policy->pastCorrectionEnabled && $policy->employeeCorrectionRequests,
				'hourlyAbsenceTypes' => $policy->hourlyAbsenceTypes,
				'absenceContractVersion' => Constants::ABSENCE_CONTRACT_VERSION,
			];
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->warning(
				'Workforce-policy read failed — failing closed to off: ' . $e->getMessage(),
				['exception' => $e]
			);
			return $off;
		}
	}

	/**
	 * Locale-independent detection of "table/object does not exist" errors.
	 *
	 * Uses Nextcloud's DB exception reason codes when available (the
	 * portable, locale-independent contract from OCP\DB\Exception) and falls
	 * back to a small set of message substrings for legacy/non-DBAL paths.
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
		// Defensive fallback for non-DBAL paths (e.g. raw PDO exceptions
		// raised by test doubles). Message-based detection is intentionally
		// last so localised driver errors never reach this branch on a
		// healthy install.
		$msg = (string)$e->getMessage();
		return str_contains($msg, "doesn't exist")
			|| str_contains($msg, 'does not exist')
			|| str_contains($msg, 'no such table')
			|| str_contains($msg, 'undefined table');
	}

	/**
	 * Legacy API (CamelCase alias): Nextcloud routes may call `indexApi()` when the route is defined as `index_api`.
	 *
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	public function indexApi(): JSONResponse
	{
		return $this->index_api();
	}

	/**
	 * Personal settings page
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): TemplateResponse
	{
		FrontEndAssetService::registerCore();

		$user = $this->userSession->getUser();
		$userId = $user ? $user->getUID() : null;

		$showManagerLink = false;
		$showReportsLink = false;
		$showAdminNav = false;
		$showSubstitutionLink = false;

		if ($userId !== null) {
			try {
				$showManagerLink = $this->permissionService->canAccessManagerDashboard($userId);
				$showReportsLink = $showManagerLink || $this->permissionService->isAdmin($userId);
				$showAdminNav = $this->permissionService->isAdmin($userId);
			} catch (\Throwable $e) {
				$showManagerLink = false;
				$showReportsLink = false;
				$showAdminNav = false;
			}
		}

		$response = new TemplateResponse('arbeitszeitcheck', 'personal-settings', [
			'l' => $this->l10n,
			'urlGenerator' => $this->urlGenerator,
			'showSubstitutionLink' => $showSubstitutionLink,
			'showManagerLink' => $showManagerLink,
			'showReportsLink' => $showReportsLink,
			'showAdminNav' => $showAdminNav,
		]);
		return $this->configureCSP($response);
	}

	/**
	 * Update personal settings (called via AJAX with JSON).
	 *
	 * CSRF protection is enabled (default) — the frontend AJAX wrapper sends
	 * the requesttoken header on every state-changing call.
	 */
	#[NoAdminRequired]
	public function update(): JSONResponse
	{
		try {
			$user = $this->userSession->getUser();
			if (!$user) {
				throw new NotAuthenticatedException();
			}

			$userId = $user->getUID();
			$params = $this->request->getParams();

			// List of allowed settings keys (only user preferences, not HR/Admin settings)
			$allowedKeys = [
				'notifications_enabled',
				'break_reminders_enabled',
				'auto_break_calculation',
				'missing_clock_in_reminders_enabled',
				'hours_display',
				'dismissed_hints',
				'work_location_default',
			];

			$updatedSettings = [];
			$oldValues = [];
			$policyEnforced = $this->isBreakPolicyEnforced();

			// Update each setting if provided
			foreach ($allowedKeys as $key) {
				if (isset($params[$key])) {
					// Get old value for audit log
					$oldSetting = $this->userSettingsMapper->getSetting($userId, $key);
					$oldValues[$key] = $oldSetting ? $oldSetting->getSettingValue() : null;

					// Update setting
					$value = $params[$key];

					if ($key === 'hours_display') {
						$value = \OCA\ArbeitszeitCheck\Support\HoursDisplay::normalize(
							is_scalar($value) ? (string)$value : null
						);
					} elseif ($key === 'work_location_default') {
						// GH #43: allowlist only; '' clears to the org fallback.
						try {
							$value = \OCA\ArbeitszeitCheck\Support\WorkLocation::normalize($value) ?? '';
						} catch (\InvalidArgumentException) {
							return new JSONResponse([
								'success' => false,
								'error' => $this->l10n->t('Invalid work location.'),
								'fields' => ['work_location_default' => $this->l10n->t('Invalid work location.')],
							], Http::STATUS_BAD_REQUEST);
						}
					} elseif ($key === 'dismissed_hints') {
						// B-2: JSON array of stable hint ids (a-z0-9_-, ≤64 chars,
						// ≤64 entries). Unknown ids are kept (forward-compat for
						// hints added by later versions); malformed input is
						// rejected rather than silently emptied.
						$raw = is_string($value) ? json_decode($value, true) : $value;
						if (!is_array($raw) || array_is_list($raw) === false || count($raw) > 64) {
							continue;
						}
						$clean = [];
						foreach ($raw as $id) {
							if (!is_string($id) || !preg_match('/^[a-z0-9_-]{1,64}$/', $id)) {
								continue;
							}
							$clean[$id] = true;
						}
						$value = json_encode(array_keys($clean));
					} else {
						// Boolean toggles: coerce to canonical '1' / '0'.
						$value = ($value === true || $value === 'true' || $value === '1' || $value === 1) ? '1' : '0';
					}

					// Org-enforced break policy: employees cannot opt out of
					// automatic break calculation. Skip the write but still
					// report the effective value so the UI reflects reality.
					if ($key === 'auto_break_calculation' && $value === '0' && $policyEnforced) {
						$updatedSettings[$key] = '1';
						continue;
					}

					$this->userSettingsMapper->setSetting($userId, $key, $value);
					$updatedSettings[$key] = $value;
				}
			}

			if (empty($updatedSettings)) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('No valid settings provided')
				], Http::STATUS_BAD_REQUEST);
			}

			// Create audit log entry
			$this->auditLogMapper->logAction(
				$userId,
				'settings_updated',
				'user_settings',
				null,
				$oldValues,
				$updatedSettings
			);

			return new JSONResponse([
				'success' => true,
				'message' => $this->l10n->t('Settings updated successfully'),
				'settings' => $updatedSettings,
				'breakPolicy' => ['enforced' => $policyEnforced],
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in SettingsController::update: ' . $e->getMessage(), ["exception" => $e]);
			$rawMessage = $e->getMessage();
			if (ExceptionHttpStatus::isUnauthenticated($e, $this->l10n)) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('User not authenticated')
				], Http::STATUS_UNAUTHORIZED);
			}
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Effective-dated working-time model changes inside a date range.
	 *
	 * Powers the calendar "contract model changed" day badge. Only ever
	 * returns the caller's own assignments — no uid parameter exists, so
	 * there is no cross-user surface by construction.
	 *
	 * Response: { success: true, changes: [{ date: 'Y-m-d', model_name: string }] }
	 */
	#[NoAdminRequired]
	public function workingTimeModelChanges(): JSONResponse
	{
		$user = $this->userSession->getUser();
		if (!$user) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('User not authenticated')
			], Http::STATUS_UNAUTHORIZED);
		}

		$startRaw = (string)$this->request->getParam('start_date', '');
		$endRaw = (string)$this->request->getParam('end_date', '');
		if ($startRaw === '' && $endRaw === '') {
			// Default: current month (the calendar always asks for a range;
			// absent params mean "this month" rather than a 400).
			$startRaw = (new \DateTime('first day of this month'))->format('Y-m-d');
			$endRaw = (new \DateTime('last day of this month'))->format('Y-m-d');
		}
		$start = $this->parseStrictYmd($startRaw);
		$end = $this->parseStrictYmd($endRaw);
		if ($start === null || $end === null || $start > $end) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Invalid date range.'),
			], Http::STATUS_BAD_REQUEST);
		}
		// Re-parse to reset error state and bound the range (calendar asks for ≤ ~42 days).
		if ($start->diff($end)->days > 370) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Invalid date range.'),
			], Http::STATUS_BAD_REQUEST);
		}

		try {
			$assignmentMapper = Server::get(\OCA\ArbeitszeitCheck\Db\UserWorkingTimeModelMapper::class);
			$modelMapper = Server::get(\OCA\ArbeitszeitCheck\Db\WorkingTimeModelMapper::class);
			$assignments = $assignmentMapper->findByUser($user->getUID());
			$changes = [];
			foreach ($assignments as $a) {
				$sd = $a->getStartDate();
				if ($sd === null) {
					continue;
				}
				$s = $sd->format('Y-m-d');
				// Badge marks the effective day of a model — only assignments
				// that START inside the requested range are a visible "change".
				if ($s < $startRaw || $s > $endRaw) {
					continue;
				}
				$modelName = '';
				try {
					$model = $modelMapper->find($a->getWorkingTimeModelId());
					$modelName = (string)$model->getName();
				} catch (\Throwable) {
					// Model row gone (pruned) — still report the boundary date.
				}
				$changes[] = ['date' => $s, 'model_name' => $modelName];
			}
			usort($changes, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));

			return new JSONResponse(['success' => true, 'changes' => $changes]);
		} catch (\Throwable $e) {
			if ($this->isMissingTableException($e)) {
				// Pre-migration installs simply have no model changes.
				return new JSONResponse(['success' => true, 'changes' => []]);
			}
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in workingTimeModelChanges: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Strict date parse: accepts ISO Y-m-d and the app's German-form
	 * convention DD.MM.YYYY (same as TimeEntryController::parseDate).
	 * Returns null for malformed or impossible dates ("2024-13-40")
	 * instead of silently clamping them.
	 */
	private function parseStrictYmd(string $raw): ?\DateTime
	{
		$raw = trim($raw);
		if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', $raw, $m)) {
			if (!checkdate((int)$m[2], (int)$m[1], (int)$m[3])) {
				return null;
			}
			return \DateTime::createFromFormat('!d.m.Y', $raw) ?: null;
		}
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
			return null;
		}
		$dt = \DateTime::createFromFormat('!Y-m-d', $raw);
		if ($dt === false || $dt->format('Y-m-d') !== $raw) {
			return null;
		}
		return $dt;
	}

	/**
	 * Check if user has completed onboarding tour
	 *
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	public function getOnboardingCompleted(): JSONResponse
	{
		try {
			$user = $this->userSession->getUser();
			if (!$user) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('User not authenticated')
				], Http::STATUS_UNAUTHORIZED);
			}

			$userId = $user->getUID();

			// Try to get the setting, but handle table not existing gracefully
			try {
				$setting = $this->userSettingsMapper->getSetting($userId, 'onboarding_completed');
				$completed = $setting && $setting->getSettingValue() === '1';
			} catch (DBException $e) {
				// Table doesn't exist yet - return default
				\OCP\Log\logger('arbeitszeitcheck')->warning('Settings table not found, returning default', ['exception' => $e]);
				$completed = false;
			} catch (\Throwable $e) {
				// Any other error (including PDO exceptions) - return default
				\OCP\Log\logger('arbeitszeitcheck')->warning('Error getting onboarding setting: ' . $e->getMessage() . ' | Class: ' . get_class($e), ["exception" => $e]);
				$completed = false;
			}

			return new JSONResponse([
				'success' => true,
				'completed' => $completed
			]);
		} catch (\Throwable $e) {
			// Log error but return a safe default response
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in getOnboardingCompleted: ' . $e->getMessage() . ' | Trace: ' . $e->getTraceAsString(), ["exception" => $e]);
			return new JSONResponse([
				'success' => true,
				'completed' => false // Default to false if there's an error
			]);
		}
	}

	/**
	 * Mark onboarding tour as completed
	 *
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	public function setOnboardingCompleted(): JSONResponse
	{
		try {
			$user = $this->userSession->getUser();
			if (!$user) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('User not authenticated')
				], Http::STATUS_UNAUTHORIZED);
			}

			$userId = $user->getUID();
			$completed = $this->request->getParam('completed', true);
			$settingKey = $this->request->getParam('scope') === 'admin'
				? 'admin_setup_onboarding_completed'
				: 'onboarding_completed';

			if (!$this->isDatabaseSchemaReady()) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Database update required. Ask an administrator to run “Update apps” or `php occ upgrade`, then try again.'),
					'code' => 'SCHEMA_NOT_READY',
				], Http::STATUS_SERVICE_UNAVAILABLE);
			}

			try {
				$this->userSettingsMapper->setSetting($userId, $settingKey, $completed ? '1' : '0');
			} catch (DBException $e) {
				\OCP\Log\logger('arbeitszeitcheck')->error('Settings table not found while schema was reported ready', ['exception' => $e]);
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Database update required. Ask an administrator to run “Update apps” or `php occ upgrade`, then try again.'),
					'code' => 'SCHEMA_NOT_READY',
				], Http::STATUS_SERVICE_UNAVAILABLE);
			}

			// Create audit log entry (only if mapper is available)
			try {
				$this->auditLogMapper->logAction(
					$userId,
					$settingKey,
					'user_settings',
					null,
					null,
					[$settingKey => $completed ? '1' : '0']
				);
			} catch (\Throwable $e) {
				// Log audit error but don't fail the request
				\OCP\Log\logger('arbeitszeitcheck')->warning('Error logging onboarding action: ' . $e->getMessage(), ["exception" => $e]);
			}

			return new JSONResponse([
				'success' => true,
				'message' => $this->l10n->t('Onboarding status updated')
			]);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error('Error in setOnboardingCompleted: ' . $e->getMessage() . ' | Trace: ' . $e->getTraceAsString(), ["exception" => $e]);
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Failed to update onboarding status')
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Whether the org break policy currently forces automatic break
	 * calculation. Fails open to false — a resolver fault must never lock
	 * employees out of their own preferences.
	 */
	/**
	 * Org gap policy (`assignments_gap_policy`), fail-open to lenient —
	 * the install default; a config read fault must not invent a stricter
	 * rule than the administrator configured.
	 */
	private function assignmentsGapPolicy(): string
	{
		try {
			$value = Server::get(\OCP\IAppConfig::class)->getValueString(
				'arbeitszeitcheck',
				\OCA\ArbeitszeitCheck\Constants::CONFIG_ASSIGNMENTS_GAP_POLICY,
				\OCA\ArbeitszeitCheck\Constants::CONFIG_ASSIGNMENTS_GAP_POLICY_DEFAULT
			);
			return in_array($value, \OCA\ArbeitszeitCheck\Constants::ASSIGNMENTS_GAP_POLICIES, true)
				? $value
				: \OCA\ArbeitszeitCheck\Constants::CONFIG_ASSIGNMENTS_GAP_POLICY_DEFAULT;
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->warning(
				'Gap-policy read failed — defaulting to lenient: ' . $e->getMessage(),
				['exception' => $e]
			);
			return \OCA\ArbeitszeitCheck\Constants::CONFIG_ASSIGNMENTS_GAP_POLICY_DEFAULT;
		}
	}

	private function isBreakPolicyEnforced(): bool
	{
		try {
			$resolver = $this->breakPolicyResolver
				?? Server::get(\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::class);
			return $resolver->isEnforced();
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->warning(
				'Break-policy enforcement check failed — failing open to non-enforced: ' . $e->getMessage(),
				['exception' => $e]
			);
			return false;
		}
	}

	/**
	 * Effective automatic-break deduction mode for the current user.
	 * Fails safe to 'strict' — a resolver fault must never report a laxer
	 * convention than the one actually applied.
	 */
	private function breakDeductionMode(?string $userId): string
	{
		try {
			$resolver = $this->breakPolicyResolver
				?? Server::get(\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::class);
			return $resolver->deductionModeForUser($userId);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->warning(
				'Break-policy deduction-mode lookup failed — defaulting to strict: ' . $e->getMessage(),
				['exception' => $e]
			);
			return \OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::DEDUCTION_STRICT;
		}
	}

	private function isDatabaseSchemaReady(): bool
	{
		try {
			return SchemaHealth::isReady(Server::get(IDBConnection::class));
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->warning('Schema readiness check failed', ['exception' => $e]);
			return false;
		}
	}
}
