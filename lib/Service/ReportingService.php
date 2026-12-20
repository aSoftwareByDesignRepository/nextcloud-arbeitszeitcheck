<?php

declare(strict_types=1);

/**
 * Reporting service for the arbeitszeitcheck app
 *
 * @copyright Copyright (c) 2024, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Service;

use OCA\ArbeitszeitCheck\Db\TimeEntryMapper;
use OCA\ArbeitszeitCheck\Db\AbsenceMapper;
use OCA\ArbeitszeitCheck\Db\ComplianceViolationMapper;
use OCA\ArbeitszeitCheck\Db\TimeEntry;
use OCA\ArbeitszeitCheck\Support\WorkLocationDayCounter;
use OCP\IUserManager;
use OCP\IL10N;

/**
 * ReportingService for generating various types of reports
 */
class ReportingService
{
	private TimeEntryMapper $timeEntryMapper;
	private AbsenceMapper $absenceMapper;
	private ComplianceViolationMapper $violationMapper;
	private OvertimeService $overtimeService;
	private OvertimeBankService $overtimeBankService;
	private IUserManager $userManager;
	private IL10N $l10n;
	private HolidayService $holidayCalendarService;
	private PermissionService $permissionService;
	private TimeZoneService $timeZoneService;
	private WorkLocationReportAggregator $workLocationAggregator;

	public function __construct(
		TimeEntryMapper $timeEntryMapper,
		AbsenceMapper $absenceMapper,
		ComplianceViolationMapper $violationMapper,
		OvertimeService $overtimeService,
		OvertimeBankService $overtimeBankService,
		IUserManager $userManager,
		IL10N $l10n,
		HolidayService $holidayCalendarService,
		PermissionService $permissionService,
		?TimeZoneService $timeZoneService = null,
		?WorkLocationReportAggregator $workLocationAggregator = null
	) {
		$this->timeEntryMapper = $timeEntryMapper;
		$this->absenceMapper = $absenceMapper;
		$this->violationMapper = $violationMapper;
		$this->overtimeService = $overtimeService;
		$this->overtimeBankService = $overtimeBankService;
		$this->userManager = $userManager;
		$this->l10n = $l10n;
		$this->holidayCalendarService = $holidayCalendarService;
		$this->permissionService = $permissionService;
		$this->timeZoneService = $timeZoneService ?? \OCP\Server::get(TimeZoneService::class);
		$this->workLocationAggregator = $workLocationAggregator ?? \OCP\Server::get(WorkLocationReportAggregator::class);
	}

	/**
	 * Machine-stable work-location report structure (spec §9.10):
	 * `workLocation => {byCode, byCategory, mixedDays}`. Live view — open
	 * entries count through "now"; finalized closures only pass completed
	 * rows upstream.
	 *
	 * @param iterable<TimeEntry> $entries
	 * @param \DateTimeInterface|null $openAsOf `now` for live views;
	 *        `null` excludes still-open entries (final closures).
	 * @return array{byCode: array, byCategory: array, mixedDays: int}
	 */
	public function workLocationReport(iterable $entries, ?\DateTimeInterface $openAsOf = null): array
	{
		$report = $this->workLocationAggregator->aggregate(
			$entries,
			$this->timeZoneService->storageTimeZone(),
			$openAsOf
		);
		// Localized reporting-category labels (GH #52): the raw `category` code
		// stays for machine consumers; UIs render `category_label`/`label`.
		foreach ($report['byCode'] as $code => $row) {
			if (is_array($row) && isset($row['category']) && is_string($row['category'])) {
				$report['byCode'][$code]['category_label'] = $this->workLocationCategoryLabel($row['category']);
			}
		}
		foreach ($report['byCategory'] as $category => $row) {
			if (is_array($row)) {
				$report['byCategory'][$category]['label'] = $this->workLocationCategoryLabel((string)$category);
			}
		}
		return $report;
	}

	/**
	 * Localized label for a work-location reporting category (catalog
	 * `reporting_category` values plus the `unrecorded` bucket). Unknown
	 * values fall back to the raw code.
	 */
	private function workLocationCategoryLabel(string $category): string
	{
		return match ($category) {
			'office' => $this->l10n->t('Office'),
			'home' => $this->l10n->t('Home office'),
			'external' => $this->l10n->t('External'),
			'mobile' => $this->l10n->t('Mobile'),
			'travel' => $this->l10n->t('Travel'),
			'other' => $this->l10n->t('Other'),
			\OCA\ArbeitszeitCheck\Service\WorkLocationReportAggregator::UNRECORDED => $this->l10n->t('Not recorded'),
			default => $category,
		};
	}

	/**
	 * Generate daily summary report
	 *
	 * @param \DateTime $date Date for the report
	 * @param string|null $userId User ID (null for all users)
	 * @return array Report data
	 */
	public function generateDailyReport(\DateTime $date, ?string $userId = null): array
	{
		$start = clone $date;
		$start->setTime(0, 0, 0);
		$end = clone $date;
		$end->setTime(23, 59, 59);

		$report = [
			'type' => 'daily',
			'date' => $date->format('Y-m-d'),
			'period' => [
				'start' => $start->format('Y-m-d H:i:s'),
				'end' => $end->format('Y-m-d H:i:s')
			],
			'total_users' => 0,
			'active_users' => 0,
			'total_hours' => 0.0,
			'total_break_hours' => 0.0,
			'average_hours_per_user' => 0.0,
			'total_overtime' => 0.0,
			'violations_count' => 0,
			'users' => []
		];

		if ($userId) {
			$user = $this->userManager->get($userId);
			if ($user) {
				$userReport = $this->generateUserDailyReport($userId, $date);
				$report['users'][] = $userReport;
				$report['total_users'] = 1;
				$report['active_users'] = $userReport['has_entries'] ? 1 : 0;
				$report['total_hours'] = $userReport['total_hours'];
				$report['total_break_hours'] = $userReport['break_hours'];
				$report['total_overtime'] = $userReport['overtime_hours'];
				$report['violations_count'] = $userReport['violations_count'];
				$report['average_hours_per_user'] = $userReport['total_hours'];
			}
		} else {
			// Generate report for all users
			$userIds = [];
			$this->userManager->callForAllUsers(function ($user) use (&$userIds) {
				if ($user->isEnabled()) {
					if (!$this->permissionService->isUserAllowedByAccessGroups($user->getUID())) {
						return;
					}
					$userIds[] = $user->getUID();
				}
			});

			$report['total_users'] = count($userIds);
			$activeCount = 0;
			$totalHours = 0.0;
			$totalBreakHours = 0.0;
			$totalOvertime = 0.0;
			$totalViolations = 0;

			foreach ($userIds as $uid) {
				$userReport = $this->generateUserDailyReport($uid, $date);
				$report['users'][] = $userReport;

				if ($userReport['has_entries']) {
					$activeCount++;
					$totalHours += $userReport['total_hours'];
					$totalBreakHours += $userReport['break_hours'];
					$totalOvertime += $userReport['overtime_hours'];
					$totalViolations += $userReport['violations_count'];
				}
			}

			$report['active_users'] = $activeCount;
			$report['total_hours'] = round($totalHours, 2);
			$report['total_break_hours'] = round($totalBreakHours, 2);
			$report['total_overtime'] = round($totalOvertime, 2);
			$report['violations_count'] = $totalViolations;
			$report['average_hours_per_user'] = $activeCount > 0 ? round($totalHours / $activeCount, 2) : 0.0;
		}

		return $report;
	}

	/**
	 * Generate weekly summary report
	 *
	 * @param \DateTime $weekStart Start of week
	 * @param string|null $userId User ID (null for all users)
	 * @return array Report data
	 */
	public function generateWeeklyReport(\DateTime $weekStart, ?string $userId = null): array
	{
		$start = clone $weekStart;
		$start->setTime(0, 0, 0);
		$end = clone $weekStart;
		$end->modify('+6 days');
		$end->setTime(23, 59, 59);

		$report = [
			'type' => 'weekly',
			'week_start' => $start->format('Y-m-d'),
			'week_end' => $end->format('Y-m-d'),
			'period' => [
				'start' => $start->format('Y-m-d H:i:s'),
				'end' => $end->format('Y-m-d H:i:s')
			],
			'total_users' => 0,
			'active_users' => 0,
			'total_hours' => 0.0,
			'total_break_hours' => 0.0,
			'average_hours_per_user' => 0.0,
			'total_overtime' => 0.0,
			'violations_count' => 0,
			'daily_breakdown' => [],
			'users' => []
		];

		// Generate daily breakdown
		$current = clone $start;
		while ($current <= $end) {
			$dayReport = $this->generateDailyReport($current, $userId);
			$report['daily_breakdown'][$current->format('Y-m-d')] = [
				'date' => $current->format('Y-m-d'),
				'day_name' => $current->format('l'),
				'total_hours' => $dayReport['total_hours'],
				'active_users' => $dayReport['active_users'],
				'violations' => $dayReport['violations_count']
			];
			$current->modify('+1 day');
		}

		// Aggregate totals
		$report['total_hours'] = array_sum(array_column($report['daily_breakdown'], 'total_hours'));
		$report['violations_count'] = array_sum(array_column($report['daily_breakdown'], 'violations'));
		$report['active_users'] = max(array_column($report['daily_breakdown'], 'active_users'));

		if ($userId) {
			$user = $this->userManager->get($userId);
			if ($user) {
				$overtimeData = $this->overtimeService->getWeeklyOvertime($userId, $weekStart);
				$entries = $this->timeEntryMapper->findByUserAndDateRange($userId, $start, $end);
				$violations = $this->violationMapper->findByDateRange($start, $end, $userId);

				$totalBreakHours = 0.0;
				foreach ($entries as $entry) {
					if ($entry->getStatus() === TimeEntry::STATUS_COMPLETED) {
						$totalBreakHours += $entry->getBreakDurationHours();
					}
				}

				$report['total_users'] = 1;
				$report['total_hours'] = $overtimeData['total_hours_worked'];
				$report['total_break_hours'] = round($totalBreakHours, 2);
				$report['total_overtime'] = $overtimeData['overtime_hours'];
				$report['violations_count'] = count($violations);
				$report['average_hours_per_user'] = $overtimeData['total_hours_worked'];
			}
		} else {
			$userIds = [];
			$this->userManager->callForAllUsers(function ($user) use (&$userIds) {
				if ($user->isEnabled()) {
					if (!$this->permissionService->isUserAllowedByAccessGroups($user->getUID())) {
						return;
					}
					$userIds[] = $user->getUID();
				}
			});

			$report['total_users'] = count($userIds);
			$activeCount = 0;
			$totalHours = 0.0;
			$totalBreakHours = 0.0;
			$totalOvertime = 0.0;

			foreach ($userIds as $uid) {
				$overtimeData = $this->overtimeService->getWeeklyOvertime($uid, $weekStart);
				$entries = $this->timeEntryMapper->findByUserAndDateRange($uid, $start, $end);

				if (!empty($entries)) {
					$activeCount++;
					$totalHours += $overtimeData['total_hours_worked'];
					$totalOvertime += $overtimeData['overtime_hours'];

					foreach ($entries as $entry) {
						if ($entry->getStatus() === TimeEntry::STATUS_COMPLETED) {
							$totalBreakHours += $entry->getBreakDurationHours();
						}
					}
				}
			}

			$report['active_users'] = $activeCount;
			$report['total_hours'] = round($totalHours, 2);
			$report['total_break_hours'] = round($totalBreakHours, 2);
			$report['total_overtime'] = round($totalOvertime, 2);
			$report['average_hours_per_user'] = $activeCount > 0 ? round($totalHours / $activeCount, 2) : 0.0;
		}

		return $report;
	}

	/**
	 * Generate monthly summary report
	 *
	 * @param \DateTime $month Month to report (any day in the month); used when no period override is given
	 * @param string|null $userId User ID (null for all users)
	 * @param \DateTime|null $periodStartOverride If set with $periodEndOverride, use this inclusive date range instead of the full calendar month
	 * @param \DateTime|null $periodEndOverride
	 * @return array Report data
	 */
	public function generateMonthlyReport(\DateTime $month, ?string $userId = null, ?\DateTime $periodStartOverride = null, ?\DateTime $periodEndOverride = null): array
	{
		if ($periodStartOverride !== null && $periodEndOverride !== null) {
			$start = clone $periodStartOverride;
			$start->setTime(0, 0, 0);
			$end = clone $periodEndOverride;
			$end->setTime(23, 59, 59);
		} else {
			$start = new \DateTime($month->format('Y-m-01'));
			$start->setTime(0, 0, 0);
			$end = clone $start;
			$end->modify('last day of this month');
			$end->setTime(23, 59, 59);
		}

		$report = [
			'type' => 'monthly',
			'month' => $start->format('Y-m'),
			'month_name' => $start->format('F Y'),
			'period' => [
				'start' => $start->format('Y-m-d'),
				'end' => $end->format('Y-m-d')
			],
			'total_users' => 0,
			'active_users' => 0,
			'total_hours' => 0.0,
			'total_break_hours' => 0.0,
			'average_hours_per_user' => 0.0,
			'total_overtime' => 0.0,
			'violations_count' => 0,
			'working_days' => $this->countWorkingDays($start, $end),
			'holiday_summary' => [
				'holiday_days' => 0,
				'holiday_work_hours' => 0.0,
			],
			'users' => []
		];

		if ($userId) {
			$user = $this->userManager->get($userId);
			if ($user) {
				$overtimeData = $this->overtimeService->calculateOvertime($userId, $start, $end);
				$entries = $this->timeEntryMapper->findByUserAndDateRange($userId, $start, $end);
				$violations = $this->violationMapper->findByDateRange($start, $end, $userId);

				$totalBreakHours = 0.0;
				foreach ($entries as $entry) {
					if ($entry->getStatus() === TimeEntry::STATUS_COMPLETED) {
						$totalBreakHours += $entry->getBreakDurationHours();
					}
				}

				$holidaySummary = $this->calculateHolidaySummaryForUser($userId, $start, $end, $entries);

				$report['total_users'] = 1;
				$report['active_users'] = !empty($entries) ? 1 : 0;
				$report['total_hours'] = $overtimeData['total_hours_worked'];
				$report['total_break_hours'] = round($totalBreakHours, 2);
				$report['total_overtime'] = $overtimeData['overtime_hours'];
				$report['violations_count'] = count($violations);
				$report['average_hours_per_user'] = $overtimeData['total_hours_worked'];
				$report['holiday_summary'] = $holidaySummary;
				// GH #43: distinct days with ≥1 entry at that location (mixed days
				// count under both — org timezone, same frame as the period bounds).
				$report['work_location_days'] = WorkLocationDayCounter::countDays(
					$entries,
					$this->timeZoneService->storageTimeZone(),
					new \DateTimeImmutable('now')
				);
				$report['workLocation'] = $this->workLocationReport($entries, new \DateTimeImmutable('now'));
			}
		} else {
			$userIds = [];
			$this->userManager->callForAllUsers(function ($user) use (&$userIds) {
				if ($user->isEnabled()) {
					if (!$this->permissionService->isUserAllowedByAccessGroups($user->getUID())) {
						return;
					}
					$userIds[] = $user->getUID();
				}
			});

			$report['total_users'] = count($userIds);
			$activeCount = 0;
			$totalHours = 0.0;
			$totalBreakHours = 0.0;
			$totalOvertime = 0.0;
			$totalViolations = 0;

			$totalHolidayDays = 0;
			$totalHolidayWorkHours = 0.0;

			foreach ($userIds as $uid) {
				$overtimeData = $this->overtimeService->calculateOvertime($uid, $start, $end);
				$entries = $this->timeEntryMapper->findByUserAndDateRange($uid, $start, $end);
				$violations = $this->violationMapper->findByDateRange($start, $end, $uid);

				if (!empty($entries)) {
					$activeCount++;
					$totalHours += $overtimeData['total_hours_worked'];
					$totalOvertime += $overtimeData['overtime_hours'];
					$totalViolations += count($violations);
					$holidaySummary = $this->calculateHolidaySummaryForUser($uid, $start, $end, $entries);
					$totalHolidayDays += $holidaySummary['holiday_days'];
					$totalHolidayWorkHours += $holidaySummary['holiday_work_hours'];

					foreach ($entries as $entry) {
						if ($entry->getStatus() === TimeEntry::STATUS_COMPLETED) {
							$totalBreakHours += $entry->getBreakDurationHours();
						}
					}

					$report['users'][] = [
						'user_id' => $uid,
						'display_name' => $this->getDisplayName($uid),
						'total_hours' => round($overtimeData['total_hours_worked'], 2),
						'overtime_hours' => round($overtimeData['overtime_hours'], 2),
						'violations_count' => count($violations),
						'work_location_days' => WorkLocationDayCounter::countDays(
							$entries,
							$this->timeZoneService->storageTimeZone(),
							new \DateTimeImmutable('now')
						),
						'workLocation' => $this->workLocationReport($entries, new \DateTimeImmutable('now')),
					];
				}
			}

			$report['active_users'] = $activeCount;
			$report['total_hours'] = round($totalHours, 2);
			$report['total_break_hours'] = round($totalBreakHours, 2);
			$report['total_overtime'] = round($totalOvertime, 2);
			$report['violations_count'] = $totalViolations;
			$report['average_hours_per_user'] = $activeCount > 0 ? round($totalHours / $activeCount, 2) : 0.0;
			$report['holiday_summary'] = [
				'holiday_days' => $totalHolidayDays,
				'holiday_work_hours' => round($totalHolidayWorkHours, 2),
			];
		}

		return $report;
	}

	/**
	 * Generate overtime report
	 *
	 * @param \DateTime $startDate Start date
	 * @param \DateTime $endDate End date
	 * @param string|null $userId User ID (null for all users)
	 * @return array Report data
	 */
	public function generateOvertimeReport(\DateTime $startDate, \DateTime $endDate, ?string $userId = null): array
	{
		$report = [
			'type' => 'overtime',
			'period' => [
				'start' => $startDate->format('Y-m-d'),
				'end' => $endDate->format('Y-m-d')
			],
			'bank_enabled' => $this->overtimeBankService->isEnabled(),
			'total_users' => 0,
			'users_with_overtime' => 0,
			'users_with_undertime' => 0,
			'total_overtime' => 0.0,
			'total_undertime' => 0.0,
			'average_overtime' => 0.0,
			'users' => []
		];

		if ($userId) {
			$user = $this->userManager->get($userId);
			if ($user) {
				$overtimeData = $this->overtimeService->calculateOvertime($userId, $startDate, $endDate);
				$report['total_users'] = 1;
				$userRow = $this->buildOvertimeReportUserRow($userId, $overtimeData);
				$report['users'][] = $userRow;

				if ($userRow['period_overtime_hours'] > 0) {
					$report['users_with_overtime'] = 1;
					$report['total_overtime'] = $userRow['period_overtime_hours'];
				} elseif ($userRow['period_undertime_hours'] > 0) {
					$report['users_with_undertime'] = 1;
					$report['total_undertime'] = $userRow['period_undertime_hours'];
				}
				$report['average_overtime'] = $userRow['overtime_hours'];
			}
		} else {
			$userIds = [];
			$this->userManager->callForAllUsers(function ($user) use (&$userIds) {
				if ($user->isEnabled()) {
					if (!$this->permissionService->isUserAllowedByAccessGroups($user->getUID())) {
						return;
					}
					$userIds[] = $user->getUID();
				}
			});

			$report['total_users'] = count($userIds);
			$overtimeSum = 0.0;
			$overtimeCount = 0;
			$undertimeSum = 0.0;
			$undertimeCount = 0;

			foreach ($userIds as $uid) {
				$overtimeData = $this->overtimeService->calculateOvertime($uid, $startDate, $endDate);
				$userRow = $this->buildOvertimeReportUserRow($uid, $overtimeData);
				$report['users'][] = $userRow;

				if ($userRow['period_overtime_hours'] > 0) {
					$report['users_with_overtime']++;
					$overtimeSum += $userRow['period_overtime_hours'];
					$overtimeCount++;
				} elseif ($userRow['period_undertime_hours'] > 0) {
					$report['users_with_undertime']++;
					$undertimeSum += $userRow['period_undertime_hours'];
					$undertimeCount++;
				}
			}

			$report['total_overtime'] = round($overtimeSum, 2);
			$report['total_undertime'] = round($undertimeSum, 2);
			$report['average_overtime'] = $overtimeCount > 0 ? round($overtimeSum / $overtimeCount, 2) : 0.0;
		}

		$warnings = [];
		foreach ($report['users'] as $row) {
			if ((bool)($row['absence_credit_error'] ?? false)) {
				$warnings[] = 'absence_credit_unavailable';
				break;
			}
		}
		foreach ($report['users'] as $row) {
			if ((bool)($row['soll_reduction_error'] ?? false)) {
				$warnings[] = 'soll_reduction_unavailable';
				break;
			}
		}
		if ($warnings !== []) {
			$report['warnings'] = $warnings;
		}

		return $report;
	}

	/**
	 * Generate absence report
	 *
	 * @param \DateTime $startDate Start date
	 * @param \DateTime $endDate End date
	 * @param string|null $userId User ID (null for all users)
	 * @param string $sort Row order inside each user block: `date` (default, chronological)
	 *                    or `type` (absence type, then start date) for payroll handoff.
	 * @param list<string>|null $userIds Explicit multi-user scope (already
	 *                    authorization-resolved by the caller); takes
	 *                    precedence over $userId when provided.
	 * @return array Report data
	 */
	public function generateAbsenceReport(
		\DateTime $startDate,
		\DateTime $endDate,
		?string $userId = null,
		string $sort = 'date',
		?array $userIds = null,
		?array $typeFilter = null,
		?array $statusFilter = null,
	): array {
		$absences = $userIds !== null
			? $this->absenceMapper->findByUsersAndDateRange($userIds, $startDate, $endDate, \OCA\ArbeitszeitCheck\Db\Absence::REQUEST_STATUSES)
			: ($userId
				? $this->absenceMapper->findByUserAndDateRange($userId, $startDate, $endDate, \OCA\ArbeitszeitCheck\Db\Absence::REQUEST_STATUSES)
				: $this->absenceMapper->findByDateRange($startDate, $endDate, \OCA\ArbeitszeitCheck\Db\Absence::REQUEST_STATUSES));

		if ($typeFilter !== null && $typeFilter !== []) {
			$absences = array_values(array_filter($absences, static fn ($a): bool => in_array($a->getType(), $typeFilter, true)));
		}
		if ($statusFilter !== null && $statusFilter !== []) {
			$absences = array_values(array_filter($absences, static fn ($a): bool => in_array($a->getStatus(), $statusFilter, true)));
		}

		$sortMode = strtolower(trim($sort));
		if (!in_array($sortMode, ['type', 'name'], true)) {
			$sortMode = 'date';
		}

		$report = [
			'type' => 'absence',
			'period' => [
				'start' => $startDate->format('Y-m-d'),
				'end' => $endDate->format('Y-m-d')
			],
			'sort' => $sortMode,
			'total_absences' => count($absences),
			'absences_by_type' => [],
			'absences_by_status' => [],
			'total_days' => 0,
			'users' => [],
			'details' => []
		];

		$userAbsences = [];
		$totalDays = 0;

		// FA-3: per-absence carryover attribution for the payroll "UV" marker.
		$attributions = [];
		try {
			$attributions = \OCP\Server::get(\OCA\ArbeitszeitCheck\Service\VacationAllocationService::class)
				->attributeVacationAbsences($absences);
		} catch (\Throwable $e) {
			\OCP\Log\logger('arbeitszeitcheck')->info('absence report attribution skipped: ' . $e->getMessage());
		}

		// Data minimisation: the browser preview never needs the payroll
		// personalnummer join key. Dedicated export paths add it only for
		// authorised payroll exports; do not expose it in report API payloads.
		$details = [];

		foreach ($absences as $absence) {
			$type = $absence->getType();
			$status = $absence->getStatus();
			$uid = $absence->getUserId();

			// Group by type
			if (!isset($report['absences_by_type'][$type])) {
				$report['absences_by_type'][$type] = 0;
			}
			$report['absences_by_type'][$type]++;

			// Group by status
			if (!isset($report['absences_by_status'][$status])) {
				$report['absences_by_status'][$status] = 0;
			}
			$report['absences_by_status'][$status]++;

			// Group by user
			if (!isset($userAbsences[$uid])) {
				$userAbsences[$uid] = [
					'user_id' => $uid,
					'display_name' => $this->getDisplayName($uid),
					'absences' => [],
					'total_days' => 0
				];
			}

			$startDateRow = $absence->getStartDate();
			$endDateRow = $absence->getEndDate();
			// Use stored days; fallback to HolidayService (state-aware) for legacy null
			if ($absence->getDays() !== null) {
				$days = (float)$absence->getDays();
			} elseif ($startDateRow && $endDateRow) {
				$days = $this->holidayCalendarService->computeWorkingDaysForUser($uid, $startDateRow, $endDateRow);
			} else {
				$days = 0.0;
			}

			$attr = $type === \OCA\ArbeitszeitCheck\Db\Absence::TYPE_VACATION
				? ($attributions[(int)$absence->getId()] ?? null)
				: null;
			$absenceRow = [
				'id' => $absence->getId(),
				'type' => $type,
				'type_label' => \OCA\ArbeitszeitCheck\Support\AbsenceTypeCatalog::label($this->l10n, $type),
				'start_date' => $startDateRow ? $startDateRow->format('Y-m-d') : null,
				'end_date' => $endDateRow ? $endDateRow->format('Y-m-d') : null,
				'days' => $days,
				'status' => $status,
				'status_label' => \OCA\ArbeitszeitCheck\Support\AbsenceTypeCatalog::statusLabel($this->l10n, $status),
				// FA-3 (additive): payroll "UV" attribution — carryover
				// finances the earliest working days (see uv_dates).
				'carryover_amount' => $attr['carryover_amount'] ?? null,
				'annual_amount' => $attr['annual_amount'] ?? null,
				'uv_dates' => $attr['uv_dates'] ?? null,
			];
			$userAbsences[$uid]['absences'][] = $absenceRow;
			$displayName = $userAbsences[$uid]['display_name'];
			$detailRow = [
				'user_id' => $uid,
				'display_name' => $displayName,
				'sort_name' => self::sortNameForDisplay($displayName !== '' ? $displayName : $uid),
			] + $absenceRow;
			$details[] = $detailRow;

			$userAbsences[$uid]['total_days'] += $days;
			$totalDays += $days;
		}

		foreach ($userAbsences as &$userBlock) {
			usort($userBlock['absences'], static function (array $a, array $b) use ($sortMode): int {
				if ($sortMode === 'type' || $sortMode === 'name') {
					$typeCmp = strcasecmp((string)($a['type'] ?? ''), (string)($b['type'] ?? ''));
					if ($typeCmp !== 0) {
						return $typeCmp;
					}
				}
				$startCmp = strcmp((string)($a['start_date'] ?? ''), (string)($b['start_date'] ?? ''));
				if ($startCmp !== 0) {
					return $startCmp;
				}
				return ((int)($a['id'] ?? 0)) <=> ((int)($b['id'] ?? 0));
			});
		}
		unset($userBlock);

		// Summary maps stay alphabetically keyed for stable JSON (counts only).
		ksort($report['absences_by_type'], SORT_STRING);
		ksort($report['absences_by_status'], SORT_STRING);

		// Localized label maps keyed by the raw codes used in the summary maps —
		// reports and exports render these; clients without them fall back to
		// the code (additive, backward compatible).
		$typeLabels = [];
		foreach (array_keys($report['absences_by_type']) as $typeCode) {
			$typeLabels[(string)$typeCode] = \OCA\ArbeitszeitCheck\Support\AbsenceTypeCatalog::label($this->l10n, (string)$typeCode);
		}
		$statusLabels = [];
		foreach (array_keys($report['absences_by_status']) as $statusCode) {
			$statusLabels[(string)$statusCode] = \OCA\ArbeitszeitCheck\Support\AbsenceTypeCatalog::statusLabel($this->l10n, (string)$statusCode);
		}
		$report['absence_type_labels'] = $typeLabels;
		$report['absence_status_labels'] = $statusLabels;

		if ($sortMode === 'name') {
			$collator = class_exists(\Collator::class) ? new \Collator($this->l10n->getLocaleCode()) : null;
			$compareNames = static function (string $a, string $b) use ($collator): int {
				if ($collator !== null) {
					$result = $collator->compare($a, $b);
					if ($result !== false && $result !== 0) {
						return $result;
					}
				}
				return strcasecmp($a, $b);
			};
			uasort($userAbsences, static function (array $a, array $b) use ($compareNames): int {
				$cmp = $compareNames(self::sortNameForDisplay((string)($a['display_name'] ?? $a['user_id'] ?? '')), self::sortNameForDisplay((string)($b['display_name'] ?? $b['user_id'] ?? '')));
				return $cmp !== 0 ? $cmp : strcmp((string)($a['user_id'] ?? ''), (string)($b['user_id'] ?? ''));
			});
			usort($details, static function (array $a, array $b) use ($compareNames): int {
				$cmp = $compareNames((string)($a['sort_name'] ?? ''), (string)($b['sort_name'] ?? ''));
				if ($cmp !== 0) return $cmp;
				$cmp = strcmp((string)($a['user_id'] ?? ''), (string)($b['user_id'] ?? ''));
				if ($cmp !== 0) return $cmp;
				$cmp = strcasecmp((string)($a['type'] ?? ''), (string)($b['type'] ?? ''));
				if ($cmp !== 0) return $cmp;
				$cmp = strcmp((string)($a['start_date'] ?? ''), (string)($b['start_date'] ?? ''));
				return $cmp !== 0 ? $cmp : ((int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0));
			});
		}

		$report['users'] = array_values($userAbsences);
		$report['details'] = $details;
		$report['total_days'] = $totalDays;

		return $report;
	}

	/**
	 * Generate team report
	 *
	 * @param array $userIds Array of user IDs (team members)
	 * @param \DateTime $startDate Start date
	 * @param \DateTime $endDate End date
	 * @return array Report data
	 */
	public function generateTeamReport(array $userIds, \DateTime $startDate, \DateTime $endDate, bool $includeOvertimeDetails = false): array
	{
		// Public contract: inclusive calendar end date, matching the report UI.
		// Time-entry and violation mappers use exclusive end bounds internally;
		// absences and overtime use inclusive calendar days. Keep those contracts
		// explicit here instead of leaking controller-side "+1 day" arithmetic
		// into the overtime calculation.
		$endDateInclusive = clone $endDate;
		$endDateInclusive->setTime(0, 0, 0);
		$endExclusive = (clone $endDateInclusive)->modify('+1 day');

		$report = [
			'type' => 'team',
			'period' => [
				'start' => $startDate->format('Y-m-d'),
				'end' => $endDate->format('Y-m-d')
			],
			'bank_enabled' => $this->overtimeBankService->isEnabled(),
			'team_size' => count($userIds),
			'active_members' => 0,
			'total_hours' => 0.0,
			'total_overtime' => 0.0,
			'total_violations' => 0,
			'average_hours_per_member' => 0.0,
			'members' => []
		];

		$activeCount = 0;
		$totalHours = 0.0;
		$totalOvertime = 0.0;
		$totalViolations = 0;
		$bankStatuses = $includeOvertimeDetails
			? $this->overtimeBankService->getBankStatusForUsers($userIds)
			: [];

		foreach ($userIds as $uid) {
			$user = $this->userManager->get($uid);
			if (!$user || !$user->isEnabled()) {
				continue;
			}

			$overtimeData = $this->overtimeService->calculateOvertime($uid, $startDate, $endDateInclusive);
			$entries = $this->timeEntryMapper->findByUserAndDateRange($uid, $startDate, $endExclusive);
			$violations = $this->violationMapper->findByDateRange($startDate, $endExclusive, $uid);
			$absences = $this->absenceMapper->findByUserAndDateRange($uid, $startDate, $endDateInclusive, \OCA\ArbeitszeitCheck\Db\Absence::REQUEST_STATUSES);

			$totalBreakHours = 0.0;
			foreach ($entries as $entry) {
				if ($entry->getStatus() === TimeEntry::STATUS_COMPLETED) {
					$totalBreakHours += $entry->getBreakDurationHours();
				}
			}

			$absenceDays = 0;
			foreach ($absences as $absence) {
				if ($absence->getStatus() === 'approved') {
					$absenceDays += $absence->getDays();
				}
			}

			if (!empty($entries)) {
				$activeCount++;
				$totalHours += $overtimeData['total_hours_worked'];
				$totalOvertime += $overtimeData['overtime_hours'];
				$totalViolations += count($violations);
			}

			$workLocationDays = WorkLocationDayCounter::countDays(
				$entries,
				$this->timeZoneService->storageTimeZone(),
				new \DateTimeImmutable('now')
			);
			$memberWorked = (float)($overtimeData['total_hours_worked'] ?? 0.0);
			$memberCredit = (float)($overtimeData['absence_credit_hours'] ?? 0.0);
			$memberReduction = (float)($overtimeData['soll_reduction_hours'] ?? 0.0);
			$memberRequired = (float)($overtimeData['required_hours'] ?? 0.0);
			$memberPeriodHours = (float)($overtimeData['overtime_hours'] ?? 0.0);
			$memberBalanceFields = [
				'cumulative_balance' => round((float)($overtimeData['cumulative_balance_after'] ?? 0), 2),
			];
			if ($includeOvertimeDetails) {
				$memberBalanceFields = $this->buildOvertimeBalanceFields(
					$uid,
					$overtimeData,
					$bankStatuses[$uid] ?? null
				);
			}
			$report['members'][] = array_merge([
				'user_id' => $uid,
				'display_name' => $this->getDisplayName($uid),
				'total_hours' => round($memberWorked, 2),
				'absence_credit_hours' => round($memberCredit, 2),
				'absence_credit_error' => (bool)($overtimeData['absence_credit_error'] ?? false),
				'soll_reduction_hours' => round($memberReduction, 2),
				'soll_reduction_error' => (bool)($overtimeData['soll_reduction_error'] ?? false),
				'counted_hours' => round($memberWorked + $memberCredit, 2),
				'required_hours_before_reduction' => round($memberRequired + $memberReduction, 2),
				'period_delta_hours' => round($memberPeriodHours, 2),
				'period_overtime_hours' => round(max(0.0, $memberPeriodHours), 2),
				'period_undertime_hours' => round(max(0.0, -$memberPeriodHours), 2),
				'required_hours' => $overtimeData['required_hours'],
				// 'on_demand'|'degraded'|... — additive so report surfaces can
				// label intent-zero targets instead of showing a bare 0,0.
				'required_hours_basis' => (string)($overtimeData['required_hours_basis'] ?? ''),
				'overtime_hours' => round($overtimeData['overtime_hours'], 2),
				'break_hours' => round($totalBreakHours, 2),
				'violations_count' => count($violations),
				'absence_days' => $absenceDays,
				'entries_count' => count($entries),
				'home_office_days' => $workLocationDays['home'],
				'external_appointment_days' => $workLocationDays['external'],
				'workLocation' => $this->workLocationReport($entries, new \DateTimeImmutable('now')),
			], $memberBalanceFields);
		}

		$report['active_members'] = $activeCount;
		$report['total_hours'] = round($totalHours, 2);
		$report['total_overtime'] = round($totalOvertime, 2);
		$report['total_violations'] = $totalViolations;
		$report['average_hours_per_member'] = $activeCount > 0 ? round($totalHours / $activeCount, 2) : 0.0;

		return $report;
	}

	/**
	 * Generate user daily report
	 *
	 * @param string $userId User ID
	 * @param \DateTime $date Date
	 * @return array User report data
	 */
	private function generateUserDailyReport(string $userId, \DateTime $date): array
	{
		$start = clone $date;
		$start->setTime(0, 0, 0);
		$end = clone $date;
		$end->setTime(23, 59, 59);

		$entries = $this->timeEntryMapper->findByUserAndDateRange($userId, $start, $end);
		$overtimeData = $this->overtimeService->getDailyOvertime($userId, $date);
		$violations = $this->violationMapper->findByDateRange($start, $end, $userId);

		$totalHours = 0.0;
		$breakHours = 0.0;
		foreach ($entries as $entry) {
			if ($entry->getStatus() === TimeEntry::STATUS_COMPLETED) {
				// Reports are payroll-facing: paid basis (net + paid-break snapshot).
				$totalHours += $entry->getCountedPaidDurationHours() ?? 0.0;
				$breakHours += $entry->getBreakDurationHours();
			}
		}

		return [
			'user_id' => $userId,
			'display_name' => $this->getDisplayName($userId),
			'date' => $date->format('Y-m-d'),
			'has_entries' => !empty($entries),
			'total_hours' => round($totalHours, 2),
			'break_hours' => round($breakHours, 2),
			'overtime_hours' => $overtimeData['overtime_hours'],
			'violations_count' => count($violations),
			'entries_count' => count($entries)
		];
	}

	/**
	 * Count working days between two dates (excluding weekends)
	 *
	 * @param \DateTime $start
	 * @param \DateTime $end
	 * @return int
	 */
	private function countWorkingDays(\DateTime $start, \DateTime $end): int
	{
		$workingDays = 0;
		$current = clone $start;

		while ($current <= $end) {
			$dayOfWeek = (int)$current->format('w'); // 0 = Sunday, 6 = Saturday
			if ($dayOfWeek !== 0 && $dayOfWeek !== 6) {
				$workingDays++;
			}
			$current->modify('+1 day');
		}

		return $workingDays;
	}

	/**
	 * Calculate holiday days and hours worked on holidays for a given user and period.
	 *
	 * @param string $userId
	 * @param \DateTime $start
	 * @param \DateTime $end
	 * @param TimeEntry[] $entries
	 * @return array{holiday_days:int,holiday_work_hours:float}
	 */
	private function calculateHolidaySummaryForUser(string $userId, \DateTime $start, \DateTime $end, array $entries): array
	{
		$holidayDays = 0;
		$holidayWorkHours = 0.0;

		$cursor = (clone $start)->setTime(0, 0, 0);
		$endDay = (clone $end)->setTime(0, 0, 0);

		while ($cursor <= $endDay) {
			if ($this->holidayCalendarService->isHolidayForUser($userId, $cursor)) {
				$holidayDays++;
			}
			$cursor->modify('+1 day');
		}

		foreach ($entries as $entry) {
			if ($entry->getStatus() !== TimeEntry::STATUS_COMPLETED || $entry->getEndTime() === null) {
				continue;
			}
			$startTime = $entry->getStartTime();
			if ($startTime === null) {
				continue;
			}
			$entryDate = (clone $startTime)->setTime(0, 0, 0);
			if ($this->holidayCalendarService->isHolidayForUser($userId, $entryDate)) {
				// Payroll report — paid basis (net + paid-break snapshot).
				$hours = $entry->getCountedPaidDurationHours();
				if ($hours !== null) {
					$holidayWorkHours += $hours;
				}
			}
		}

		return [
			'holiday_days' => $holidayDays,
			'holiday_work_hours' => $holidayWorkHours,
		];
	}

	/**
	 * @param array<string, mixed> $overtimeData
	 * @return array<string, mixed>
	 */
	private function buildOvertimeBalanceFields(string $userId, array $overtimeData, ?array $bank = null): array
	{
		$bank = $bank ?? $this->overtimeBankService->getBankStatus($userId);
		$bankEnabled = (bool)($bank['enabled'] ?? false);
		$cumulativeBalance = round((float)($overtimeData['cumulative_balance_after'] ?? 0), 2);

		return [
			'cumulative_balance' => $cumulativeBalance,
			'bank_enabled' => $bankEnabled,
			'effective_balance' => round(
				$bankEnabled
					? (float)($bank['effective_balance'] ?? 0)
					: $cumulativeBalance,
				2
			),
			'banked_hours' => $bankEnabled ? round((float)($bank['banked_hours'] ?? 0), 2) : null,
			'payout_eligible_hours' => $bankEnabled ? round((float)($bank['payout_eligible_hours'] ?? 0), 2) : null,
		];
	}

	/**
	 * @param array<string, mixed> $overtimeData
	 * @return array<string, mixed>
	 */
	private function buildOvertimeReportUserRow(string $userId, array $overtimeData): array
	{
		$periodHours = (float)($overtimeData['overtime_hours'] ?? 0.0);
		$workedHours = (float)($overtimeData['total_hours_worked'] ?? 0.0);
		$absenceCreditHours = (float)($overtimeData['absence_credit_hours'] ?? 0.0);
		$sollReductionHours = (float)($overtimeData['soll_reduction_hours'] ?? 0.0);
		$requiredHours = (float)($overtimeData['required_hours'] ?? 0.0);

		return array_merge([
			'user_id' => $userId,
			'display_name' => $this->getDisplayName($userId),
			'total_hours_worked' => round($workedHours, 2),
			'absence_credit_hours' => round($absenceCreditHours, 2),
			'absence_credit_error' => (bool)($overtimeData['absence_credit_error'] ?? false),
			'soll_reduction_hours' => round($sollReductionHours, 2),
			'soll_reduction_error' => (bool)($overtimeData['soll_reduction_error'] ?? false),
			'counted_hours' => round($workedHours + $absenceCreditHours, 2),
			'required_hours_before_reduction' => round($requiredHours + $sollReductionHours, 2),
			'period_delta_hours' => round($periodHours, 2),
			'required_hours' => round($requiredHours, 2),
			// 'on_demand'|'degraded'|... — additive; report UI labels
			// intent-zero targets instead of rendering a bare 0,0.
			'required_hours_basis' => (string)($overtimeData['required_hours_basis'] ?? ''),
			'overtime_hours' => round($periodHours, 2),
			'period_overtime_hours' => round(max(0.0, $periodHours), 2),
			'period_undertime_hours' => round(max(0.0, -$periodHours), 2),
		], $this->buildOvertimeBalanceFields($userId, $overtimeData));
	}

	/**
	 * Deterministic payroll sort key: surname-ish last display-name word first,
	 * then the full display name. Kept additive so clients can order exactly
	 * like the server without parsing display names themselves.
	 */
	private static function sortNameForDisplay(string $displayName): string
	{
		$trimmed = trim(preg_replace('/\s+/u', ' ', $displayName) ?? $displayName);
		if ($trimmed === '') {
			return '';
		}
		$parts = explode(' ', $trimmed);
		$last = end($parts);
		return (is_string($last) ? $last : $trimmed) . ' ' . $trimmed;
	}

	/**
	 * Get display name for a user
	 *
	 * @param string $userId
	 * @return string
	 */
	private function getDisplayName(string $userId): string
	{
		$user = $this->userManager->get($userId);
		return $user ? $user->getDisplayName() : $userId;
	}
}
