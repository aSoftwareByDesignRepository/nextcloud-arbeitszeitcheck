<?php

declare(strict_types=1);

/**
 * Team planning endpoint (absence-planning-pack FM-04) — the read API
 * behind the Team-Planung grid. Dual-scope payloads (manager unmasked,
 * peer whitelist-masked) live in TeamPlanningService.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Controller;

use OCA\ArbeitszeitCheck\Exception\BusinessRuleException;
use OCA\ArbeitszeitCheck\Exception\NotAuthenticatedException;
use OCA\ArbeitszeitCheck\Service\TeamPlanningService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

class TeamPlanningController extends Controller
{
	public function __construct(
		string $appName,
		IRequest $request,
		private TeamPlanningService $teamPlanningService,
		private IUserSession $userSession,
		private IL10N $l10n,
	) {
		parent::__construct($appName, $request);
	}

	private function getUserId(): string
	{
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new NotAuthenticatedException($this->l10n->t('User not authenticated'));
		}
		return $user->getUID();
	}

	/**
	 * GET /api/team-planning/absences?from=YYYY-MM-DD&to=YYYY-MM-DD&page=N
	 *
	 * Flag-gated by `team_absence_planning_enabled` — the endpoint does not
	 * exist for planning when the feature is off (uniform 404, no oracle).
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function absences(?string $from = null, ?string $to = null, ?int $page = 1): JSONResponse
	{
		try {
			$userId = $this->getUserId();
			if (!$this->teamPlanningService->planningEnabled()) {
				return new JSONResponse([
					'success' => false,
					'error' => $this->l10n->t('Not found'),
				], Http::STATUS_NOT_FOUND);
			}
			[$start, $end] = $this->teamPlanningService->normalizeRange($from, $to);
			$result = $this->teamPlanningService->query($userId, $start, $end, $page ?? 1);
			return new JSONResponse([
				'success' => true,
			] + $result);
		} catch (NotAuthenticatedException $e) {
			return new JSONResponse([
				'success' => false,
				'error' => $e->getMessage(),
			], Http::STATUS_UNAUTHORIZED);
		} catch (BusinessRuleException $e) {
			$status = $e->getReasonCode() === 'peer_visibility_disabled'
				? Http::STATUS_FORBIDDEN
				: Http::STATUS_BAD_REQUEST;
			return new JSONResponse([
				'success' => false,
				'error' => $e->getMessage(),
				'error_code' => $e->getReasonCode(),
			], $status);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->error(
				'Error in TeamPlanningController::absences: ' . $e->getMessage(),
				['exception' => $e]
			);
			// Fail-closed 500: a half-rendered plan is worse than an error
			// (spec FM-04 failure modes — never return a partial grid).
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('An internal error occurred. Please contact your administrator.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
