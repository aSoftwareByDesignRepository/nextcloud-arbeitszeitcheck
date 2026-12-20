<?php

declare(strict_types=1);

/**
 * Planned end-of-day resolution for AutoClockOutJob.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Service;

use OCA\ArbeitszeitCheck\Constants;
use OCA\ArbeitszeitCheck\Db\Absence;
use OCA\ArbeitszeitCheck\Db\AbsenceMapper;
use OCA\ArbeitszeitCheck\Db\TimeEntry;
use OCA\ArbeitszeitCheck\Db\UserWorkingTimeModelMapper;
use OCA\ArbeitszeitCheck\Db\WorkingTimeModelMapper;
use OCA\ArbeitszeitCheck\Support\AbsenceDayShape;
use OCA\ArbeitszeitCheck\Support\BreakPolicyResolver;
use OCA\ArbeitszeitCheck\Support\WeekdaySchedule;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Resolves the planned end-of-day instant for an open time entry.
 *
 * Fail-closed by design: whenever a planned end cannot be derived from the
 * user's effective working-time model — no assignment, on-demand contract,
 * non-working day, holiday, approved absence, or a schedule without an end
 * — the resolver returns a skip reason instead of guessing. A guessed end
 * would corrupt payroll, so the job must skip rather than improvise.
 */
final class PlannedEndResolver
{
	public const SKIP_MISSING_START = 'missing_start';
	public const SKIP_NO_MODEL = 'no_model';
	public const SKIP_ON_DEMAND_MODEL = 'on_demand_model';
	public const SKIP_HOLIDAY = 'holiday';
	public const SKIP_ABSENCE_DAY = 'absence_day';
	public const SKIP_NO_PLANNED_END = 'no_planned_end';
	public const SKIP_INVALID_PLANNED_END = 'invalid_planned_end';
	public const SKIP_PLANNED_END_AFTER_CUTOVER = 'planned_end_after_cutover';

	/** ISO-8601 weekday number (1=Mon … 7=Sun) → WeekdaySchedule day key. */
	private const N_TO_WEEKDAY = [
		1 => 'mon', 2 => 'tue', 3 => 'wed', 4 => 'thu', 5 => 'fri', 6 => 'sat', 7 => 'sun',
	];

	public function __construct(
		private UserWorkingTimeModelMapper $userWorkingTimeModelMapper,
		private WorkingTimeModelMapper $workingTimeModelMapper,
		private AbsenceMapper $absenceMapper,
		private HolidayService $holidayService,
		private BreakPolicyResolver $breakPolicyResolver,
		private TimeZoneService $timeZoneService,
	) {
	}

	/**
	 * Resolve the planned end for the calendar day (storage TZ) on which
	 * $entry started.
	 *
	 * @param \DateTimeInterface $asOf The run instant ("now" in storage TZ).
	 *   Latest instant at which a planned end may still be pending: ends
	 *   later than this are in the future and retried by the next tick —
	 *   an early planned end is never applied before it is actually reached.
	 * @param array<int, ?\OCA\ArbeitszeitCheck\Db\WorkingTimeModel> $modelCache
	 *   Per-run memo of model id → model entity (null = known-missing). Many
	 *   employees share one model; the job reuses this across all users.
	 * @return array{end: ?\DateTime, skip: ?string} Exactly one key is set.
	 */
	public function resolve(string $userId, TimeEntry $entry, \DateTimeInterface $asOf, array &$modelCache = []): array
	{
		$start = $entry->getStartTime();
		if (!$start instanceof \DateTimeInterface) {
			return $this->skip(self::SKIP_MISSING_START);
		}
		[$dayStart] = $this->timeZoneService->dayWindowInStorage($start);

		$model = $this->effectiveModel($userId, $dayStart, $modelCache);
		if ($model === null) {
			return $this->skip(self::SKIP_NO_MODEL);
		}
		if ($model->isOnDemand()) {
			// On-demand contracts have no planned day shape — nothing to aim at.
			return $this->skip(self::SKIP_ON_DEMAND_MODEL);
		}

		if ($this->holidayService->isHolidayForUser($userId, $dayStart)) {
			return $this->skip(self::SKIP_HOLIDAY);
		}
		// The absence window is the entry's calendar day only — an
		// inclusive date-range query widened to the next midnight would
		// let leave that merely STARTS tomorrow veto today's closure.
		if ($this->hasApprovedAbsence($userId, $dayStart)) {
			return $this->skip(self::SKIP_ABSENCE_DAY);
		}

		$weekdayKey = self::N_TO_WEEKDAY[(int)$dayStart->format('N')] ?? 'mon';
		$end = $this->plannedEndFromModel($model->getWeekdaySchedule(), $model->getDailyHours(), $weekdayKey, $dayStart, $start, $userId);
		if ($end === null) {
			return $this->skip(self::SKIP_NO_PLANNED_END);
		}
		if ($end->getTimestamp() <= $start->getTimestamp()) {
			return $this->skip(self::SKIP_INVALID_PLANNED_END);
		}
		if ($end->getTimestamp() > $asOf->getTimestamp()) {
			// Planned end is still in the future — wait for a later run.
			return $this->skip(self::SKIP_PLANNED_END_AFTER_CUTOVER);
		}

		return ['end' => $end, 'skip' => null];
	}

	/**
	 * Effective working-time model on the entry's calendar day. A deleted
	 * model, an expired assignment and a lookup failure all collapse to
	 * "no model" — the resolver may not guess.
	 */
	private function effectiveModel(string $userId, \DateTime $dayStart, array &$modelCache): ?\OCA\ArbeitszeitCheck\Db\WorkingTimeModel
	{
		try {
			// Lenient assist resolution: uncovered days fall back to the
			// assignment active today — a suggestion must never guess, but it
			// also must not collapse just because a window ended.
			$model = $this->assignmentResolver()->resolveLenient($userId, $dayStart)->model;
			if ($model === null) {
				return null;
			}
			$modelId = (int)$model->getId();
			if (array_key_exists($modelId, $modelCache)) {
				return $modelCache[$modelId];
			}
			return $modelCache[$modelId] = $model;
		} catch (\Throwable) {
			return null;
		}
	}

	private ?WorkingTimeModelAssignmentResolver $lazyAssignmentResolver = null;

	private function assignmentResolver(): WorkingTimeModelAssignmentResolver
	{
		if ($this->lazyAssignmentResolver === null) {
			try {
				$this->lazyAssignmentResolver = \OCP\Server::get(WorkingTimeModelAssignmentResolver::class);
			} catch (\Throwable) {
				$this->lazyAssignmentResolver = new WorkingTimeModelAssignmentResolver(
					$this->userWorkingTimeModelMapper,
					$this->workingTimeModelMapper
				);
			}
		}
		return $this->lazyAssignmentResolver;
	}

	/**
	 * Absence types that mark a *worked* day away from the desk: the Soll
	 * valuation matrix (AbsenceTypeCatalog::SOLL_EFFECT_NONE) defines them
	 * as days the employee fills by stamping — they must never veto the
	 * auto close they exist to benefit from.
	 */
	private const PRESENCE_ABSENCE_TYPES = [
		Absence::TYPE_HOME_OFFICE,
		Absence::TYPE_BUSINESS_TRIP,
	];

	/**
	 * Whether an approved absence makes the entry's day a non-working day
	 * for auto-clock-out purposes.
	 *
	 * Only a non-presence absence that covers the whole day vetoes — that is
	 * the case where writing the planned end would fabricate work hours on
	 * a day off. Presence types (home office, business trip) are stamped
	 * days; hour-mode requests (appointments) claim minutes inside the day;
	 * and a fractional cover on the *morning* slot leaves the worked tail
	 * ending at the real schedule end. A fractional cover claiming the
	 * day's tail (pm slot, or a legacy half without slot info) still vetoes:
	 * the planned end would land inside the absence and the truthful end
	 * cannot be derived — never guess.
	 */
	private function hasApprovedAbsence(string $userId, \DateTime $day): bool
	{
		foreach ($this->absenceMapper->findByUserAndDateRange($userId, $day, $day, \OCA\ArbeitszeitCheck\Db\Absence::REQUEST_STATUSES) as $absence) {
			if ($absence->getStatus() !== Absence::STATUS_APPROVED) {
				continue;
			}
			if (in_array($absence->getType(), self::PRESENCE_ABSENCE_TYPES, true)) {
				continue;
			}
			if ($absence->getDurationMode() === Constants::ABSENCE_DURATION_MODE_HOURS) {
				continue;
			}
			$coverage = AbsenceDayShape::coverageOn($absence, $day, $this->dayWeightFor($userId));
			if ($coverage >= 1.0 - AbsenceDayShape::EPS) {
				return true;
			}
			if ($coverage > AbsenceDayShape::EPS
				&& AbsenceDayShape::slotOn($absence, $day) !== AbsenceDayShape::SLOT_AM) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Working-days weight (≈1.0 for a full workday) for the legacy
	 * `days`-only fallback inside AbsenceDayShape::coverageOn — rows with
	 * explicit fraction columns never reach this callback.
	 *
	 * @return callable(string): float
	 */
	private function dayWeightFor(string $userId): callable
	{
		return function (string $ymd) use ($userId): float {
			$d = \DateTime::createFromFormat('!Y-m-d', $ymd, $this->timeZoneService->storageTimeZone())
				?: new \DateTime($ymd, $this->timeZoneService->storageTimeZone());
			return $this->holidayService->computeWorkingDaysForUser($userId, $d, $d);
		};
	}

	/**
	 * Derive the planned end instant from the model. A fixed weekday
	 * schedule always wins — its last block end is the wall-clock end the
	 * employee and payroll expect. Only a model without a weekday schedule
	 * falls back to `start + dailyHours + required break`.
	 */
	private function plannedEndFromModel(
		?WeekdaySchedule $schedule,
		float $dailyHours,
		string $weekdayKey,
		\DateTime $dayStart,
		\DateTimeInterface $start,
		string $userId
	): ?\DateTime {
		if ($schedule !== null) {
			$blocks = $schedule->blocksForWeekday($weekdayKey);
			if ($blocks === []) {
				// Weekday/weekend row without scheduled work on this day.
				return null;
			}
			$endMinutes = (int)end($blocks)[1];
			return (clone $dayStart)->modify('+' . $endMinutes . ' minutes');
		}

		$weekday = (int)$dayStart->format('N');
		if ($weekday >= 6 || $dailyHours <= 0.0) {
			return null;
		}
		// Flexible model: net target plus the unpaid break the law/org/model
		// demands for that net duration defines the planned wall-clock end.
		$netSeconds = (int)round($dailyHours * 3600);
		$breakSeconds = $this->breakPolicyResolver->requiredBreakMinutes($netSeconds, $userId) * 60;
		// Mutable \DateTime on purpose: callers hand the instant to mapper
		// APIs typed \DateTime (findOverlapping) — an immutable here would
		// TypeError in the job.
		return (new \DateTime('@' . $start->getTimestamp()))
			->setTimezone($this->timeZoneService->storageTimeZone())
			->modify('+' . ($netSeconds + $breakSeconds) . ' seconds');
	}

	/** @return array{end: null, skip: string} */
	private function skip(string $reason): array
	{
		return ['end' => null, 'skip' => $reason];
	}
}
