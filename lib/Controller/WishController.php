<?php

declare(strict_types=1);

/**
 * Wish controller — Planurlaub / Urlaubswünsche (absence-planning-pack FM-06)
 *
 * Owner-only surface. List/delete are available even when the feature flag
 * is off (disable-drift: existing wishes must stay visible + deletable,
 * never orphaned); create/submit refuse with 403 when disabled.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Controller;

use OCA\ArbeitszeitCheck\Db\Absence;
use OCA\ArbeitszeitCheck\Exception\AbsenceMutationBusyException;
use OCA\ArbeitszeitCheck\Exception\BusinessRuleException;
use OCA\ArbeitszeitCheck\Service\AbsenceService;
use OCA\ArbeitszeitCheck\Service\TimeZoneService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

class WishController extends Controller
{
	public function __construct(
		string $appName,
		IRequest $request,
		private AbsenceService $absenceService,
		private IUserSession $userSession,
		private TimeZoneService $timeZoneService,
		private IL10N $l10n,
	) {
		parent::__construct($appName, $request);
	}

	private function getUserId(): string
	{
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new \OCA\ArbeitszeitCheck\Exception\NotAuthenticatedException($this->l10n->t('User not authenticated'));
		}
		return $user->getUID();
	}

	/**
	 * Owner-serializer: the note is included (it is the owner's own field —
	 * never exposed to peers, and managers see it only on the converted
	 * request detail, which they are already authorized for).
	 */
	private function wishPayload(Absence $wish): array
	{
		$today = $this->timeZoneService->nowInStorage();
		$today->setTime(0, 0, 0);
		$end = $wish->getEndDate();
		// Wall-clock +00:00 — same convention as Absence::getSummary() so the
		// CAS token (expectedUpdatedAt) is byte-identical between this
		// response and any later mutation response.
		$isoUtc = static fn (?\DateTimeInterface $d): ?string => $d === null ? null : $d->format('Y-m-d\TH:i:s') . '+00:00';
		return [
			'id' => $wish->getId(),
			'startDate' => $wish->getStartDate()?->format('Y-m-d'),
			'endDate' => $end?->format('Y-m-d'),
			'days' => $wish->getDays() !== null ? (float)$wish->getDays() : null,
			'note' => $wish->getReason(),
			'status' => $wish->getStatus(),
			'expired' => $end !== null && $end < $today,
			'createdAt' => $isoUtc($wish->getCreatedAt()),
			'updatedAt' => $isoUtc($wish->getUpdatedAt()),
		];
	}

	/**
	 * GET /api/wishes — the caller's own open wishes, expired-flagged.
	 * Works regardless of the feature flag (disable-drift visibility).
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): JSONResponse
	{
		try {
			$userId = $this->getUserId();
			$wishes = array_map(
				fn (Absence $w): array => $this->wishPayload($w),
				$this->absenceService->listWishes($userId)
			);
			return new JSONResponse([
				'success' => true,
				'wishes' => $wishes,
				'enabled' => $this->absenceService->plannedAbsencesEnabled(),
			]);
		} catch (\Throwable $e) {
			return $this->errorResponse($e, 'WishController::index');
		}
	}

	/**
	 * POST /api/wishes {start_date, end_date, note?} — create a wish.
	 * Idempotent by natural key: same span replays the existing wish (200).
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function store(): JSONResponse
	{
		try {
			$userId = $this->getUserId();
			$params = $this->request->getParams();
			$result = $this->absenceService->createWish($params, $userId);
			return new JSONResponse([
				'success' => true,
				'wish' => $this->wishPayload($result['wish']),
				'replayed' => $result['replayed'],
			]);
		} catch (\Throwable $e) {
			return $this->errorResponse($e, 'WishController::store');
		}
	}

	/**
	 * POST /api/wishes/{id}/submit {substitute_user_id?, expectedUpdatedAt}
	 * — convert a wish into a real request (full validation at submit).
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	public function submit(int $id): JSONResponse
	{
		try {
			$userId = $this->getUserId();
			$absence = $this->absenceService->submitWish($id, $this->request->getParams(), $userId);
			return new JSONResponse([
				'success' => true,
				'absence' => $absence->getSummary(),
			]);
		} catch (\Throwable $e) {
			return $this->errorResponse($e, 'WishController::submit');
		}
	}

	/**
	 * DELETE /api/wishes/{id} — hard-delete a wish. Foreign or non-planned
	 * ids collapse to uniform 404. Allowed when the flag is off.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function delete(int $id): JSONResponse
	{
		try {
			$userId = $this->getUserId();
			$this->absenceService->deleteWish($id, $userId);
			return new JSONResponse(['success' => true]);
		} catch (\Throwable $e) {
			return $this->errorResponse($e, 'WishController::delete');
		}
	}

	/**
	 * Exception → JSON mapping. Business rules keep their message + reason
	 * code; unknowns collapse to a generic 500 (no internals leak).
	 */
	private function errorResponse(\Throwable $e, string $context): JSONResponse
	{
		if ($e instanceof \OCA\ArbeitszeitCheck\Exception\NotAuthenticatedException) {
			return new JSONResponse([
				'success' => false,
				'error' => $e->getMessage(),
			], Http::STATUS_UNAUTHORIZED);
		}
		if ($e instanceof DoesNotExistException) {
			return new JSONResponse([
				'success' => false,
				'error' => $this->l10n->t('Absence not found'),
			], Http::STATUS_NOT_FOUND);
		}
		if ($e instanceof AbsenceMutationBusyException) {
			return new JSONResponse([
				'success' => false,
				'error' => $e->getMessage(),
				'error_code' => 'locked',
			], Http::STATUS_CONFLICT);
		}
		if ($e instanceof BusinessRuleException) {
			$code = $e->getReasonCode();
			$status = match ($code) {
				'planned_absences_disabled' => Http::STATUS_FORBIDDEN,
				'planned_wish_limit_reached', 'conflict' => Http::STATUS_CONFLICT,
				default => Http::STATUS_BAD_REQUEST,
			};
			return new JSONResponse([
				'success' => false,
				'error' => $e->getMessage(),
				'error_code' => $code,
			], $status);
		}
		// Plain \Exception carries user-facing copy in this codebase's
		// convention (same treatment as AbsenceController::getSafeErrorMessage).
		if (get_class($e) === \Exception::class) {
			$msg = trim($e->getMessage());
			if ($msg !== '' && strlen($msg) <= 500) {
				return new JSONResponse([
					'success' => false,
					'error' => $msg,
				], Http::STATUS_BAD_REQUEST);
			}
		}
		\OCP\Log\logger('arbeitszeitcheck')->error("Error in {$context}: " . $e->getMessage(), ['exception' => $e]);
		return new JSONResponse([
			'success' => false,
			'error' => $this->l10n->t('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.'),
		], Http::STATUS_INTERNAL_SERVER_ERROR);
	}
}
