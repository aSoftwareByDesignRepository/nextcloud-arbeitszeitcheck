<?php
declare(strict_types=1);

use OCA\ArbeitszeitCheck\Db\Absence;
use OCA\ArbeitszeitCheck\Service\IconCatalog;
use OCA\ArbeitszeitCheck\Support\BadgeVariant;
use OCA\ArbeitszeitCheck\Util\AbsenceTypeLabel;
use OCA\ArbeitszeitCheck\Util\TemplateL10n;

/**
 * Absences template for arbeitszeitcheck app
 *
 * @copyright Copyright (c) 2024, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

/** @var array $_ */
/** @var \OCP\IL10N $l */

// Assets registered by PageController / AbsenceController

$absences = $_['absences'] ?? [];
$urlGenerator = $_['urlGenerator'] ?? \OCP\Server::get(\OCP\IURLGenerator::class);
$stats = $_['stats'] ?? [];
$mode = $_['mode'] ?? 'list'; // 'list', 'create', 'edit'
$absence = $_['absence'] ?? null;
$error = $_['error'] ?? null;
$currentUserId = $_['currentUserId'] ?? '';
$usersUrl = $_['usersUrl'] ?? '';
$substituteDisplayName = $_['substituteDisplayName'] ?? null;
$requireSubstituteTypes = $_['requireSubstituteTypes'] ?? [];
$colleagues = $_['colleagues'] ?? [];
$employeeHasAssignableManager = $_['employeeHasAssignableManager'] ?? true;
$useAppTeams = $_['useAppTeams'] ?? false;
$prefillStart = $_['prefillStart'] ?? null;
$prefillEnd = $_['prefillEnd'] ?? null;
$prefillHalf = !empty($_['prefillHalf']);
$prefillType = is_string($_['prefillType'] ?? null) ? $_['prefillType'] : '';
$today = new \DateTimeImmutable('today');
$entitlementTraceUrl = $urlGenerator->linkToRoute('arbeitszeitcheck.absence.entitlementTrace');
if (preg_match('#^https?://[^/]+(/.*)$#', $entitlementTraceUrl, $entitlementTraceMatch)) {
	$entitlementTraceUrl = $entitlementTraceMatch[1];
}
$absenceFormStartDisplay = ($mode === 'create')
	? (is_string($prefillStart) ? $prefillStart : '')
	: (($absence && $absence->getStartDate()) ? $absence->getStartDate()->format('d.m.Y') : '');
$absenceFormEndDisplay = ($mode === 'create')
	? (is_string($prefillEnd) ? $prefillEnd : (is_string($prefillStart) ? $prefillStart : ''))
	: (($absence && $absence->getEndDate()) ? $absence->getEndDate()->format('d.m.Y') : '');
$vacationUnit = (string)($stats['vacation_unit'] ?? 'days');
$isVacationHours = $vacationUnit === 'hours';
// Days-mode create: default both dates to today so Length / Half day appear immediately (Bachus).
if ($mode === 'create' && !$isVacationHours && $absenceFormStartDisplay === '' && $absenceFormEndDisplay === '') {
	$todayDisplay = $today->format('d.m.Y');
	$absenceFormStartDisplay = $todayDisplay;
	$absenceFormEndDisplay = $todayDisplay;
}
$reportSickTodayUrl = '';
if ($mode === 'list') {
	$reportSickTodayUrl = $urlGenerator->linkToRoute('arbeitszeitcheck.absence.create', [
		'start' => $today->format('Y-m-d'),
		'end' => $today->format('Y-m-d'),
		'type' => Absence::TYPE_SICK_LEAVE,
	]);
}
// Day-length control (AZC-HALF-DAY-NON-VACATION): shows for every type the
// org enabled for half days, not only vacation. The server allowlist is the
// authority; these template flags only decide first paint + preselect.
$halfDayEnabledTypes = is_array($halfDayEnabledTypes ?? null) ? $halfDayEnabledTypes : [];
$hourlyTypes = is_array($hourlyTypes ?? null) ? $hourlyTypes : [];
$correctionUiEnabled = ($correctionUiEnabled ?? false) === true;
$halfDayCreditTypes = is_array($halfDayCreditTypes ?? null) ? $halfDayCreditTypes : [];
// Server-derived stored fraction for edit mode ('0.5'|'1'); '1' when absent.
$absenceDayFraction = ($absenceDayFraction ?? '1') === '0.5' ? '0.5' : '1';
$absenceFormType = ($absence && $absence->getType() !== null && $absence->getType() !== '')
	? (string)$absence->getType()
	: (($mode === 'create' && is_string($prefillType) && $prefillType !== '')
		? $prefillType
		: Absence::TYPE_VACATION);
// AC-G11: in a vacation_unit=hours org only *vacation* loses the control
// (hours presets own vacation); enabled non-vacation types stay offerable.
$typeSupportsHalfDay = in_array($absenceFormType, $halfDayEnabledTypes, true)
	&& ($absenceFormType !== Absence::TYPE_VACATION || !$isVacationHours);
// Weight-aware: the controller derives the stored fraction as days ÷
// single-day schedule weight, so a half on a half-weight day (0.25 stored)
// still preselects "Half day" instead of inflating on save.
$editIsHalf = $absence
	&& in_array((string)$absence->getType(), $halfDayEnabledTypes, true)
	&& ($absence->getType() !== Absence::TYPE_VACATION || !$isVacationHours)
	&& $absenceDayFraction === '0.5';
$halfSelected = $editIsHalf || (
	$mode === 'create'
	&& $prefillHalf
	&& $typeSupportsHalfDay
);
// Stored boundary shape for edit preselect (NULL columns = legacy/full).
$storedStartFraction = $absence && $absence->getStartDayFraction() !== null ? (float)$absence->getStartDayFraction() : null;
$storedStartSlot = is_string($absence?->getStartDaySlot()) ? $absence->getStartDaySlot() : null;
$storedEndFraction = $absence && $absence->getEndDayFraction() !== null ? (float)$absence->getEndDayFraction() : null;
$storedEndSlot = is_string($absence?->getEndDaySlot()) ? $absence->getEndDaySlot() : null;
$showDayFractionInitially = in_array($mode, ['create', 'edit'], true)
	&& $typeSupportsHalfDay
	&& $absenceFormStartDisplay !== ''
	&& $absenceFormStartDisplay === $absenceFormEndDisplay;
$unitWord = $isVacationHours ? $l->t('hours') : $l->t('days');
$unitSublabel = $isVacationHours ? $l->t('vacation hours') : $l->t('vacation days');
$hoursPerDay = (float)($stats['vacation_hours_per_day'] ?? 8);
if ($hoursPerDay < 0.25) {
	$hoursPerDay = 8.0;
}
$oneDayHours = (float)($stats['vacation_one_day_hours'] ?? $hoursPerDay);
if ($oneDayHours < 0.25) {
	$oneDayHours = $hoursPerDay;
}
$averageDailyHours = (float)($stats['vacation_average_daily'] ?? $oneDayHours);
$weekdayNetsJson = json_encode($stats['vacation_weekday_nets'] ?? null, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$vacationDebitBasis = (string)($stats['vacation_debit_basis'] ?? '');
$showOrgDebitFallbackWarn = $isVacationHours
	&& ($mode === 'create' || $mode === 'edit')
	&& $vacationDebitBasis === 'org_hours_per_day';
$estimateHoursUrl = \OCP\Server::get(\OCP\IURLGenerator::class)
	->linkToRoute('arbeitszeitcheck.absence.estimateVacationHours');
$absenceDurationHoursPrefill = '';
if ($absence && method_exists($absence, 'getDurationHours')) {
	$dh = $absence->getDurationHours();
	if ($dh !== null && (float)$dh > 0) {
		$absenceDurationHoursPrefill = (string)round((float)$dh, 2);
	}
}
$pageHeaderActions = '';
if ($mode === 'list') {
	ob_start();
	?>
            <button id="btn-request-absence"
                    class="azc-btn azc-btn--primary"
                    type="button"
                    aria-label="<?php p($l->t('Request time off for vacation or sick leave')); ?>">
                <?php p($l->t('Request Time Off')); ?>
            </button>
            <?php if ($reportSickTodayUrl !== ''): ?>
            <a id="btn-report-sick-today"
               class="azc-btn azc-btn--secondary"
               href="<?php p($reportSickTodayUrl); ?>">
                <?php p($l->t('Report sick today')); ?>
            </a>
            <?php endif; ?>
            <button id="btn-filter"
                    class="azc-btn azc-btn--secondary"
                    type="button"
                    aria-label="<?php p($l->t('Filter absence requests by date or status')); ?>">
                <?php p($l->t('Filter')); ?>
            </button>
	<?php
	$captured = ob_get_clean();
	$compact = preg_replace('/>\s+</', '><', $captured);
	$pageHeaderActions = is_string($compact) ? $compact : $captured;
}
?>

<?php include __DIR__ . '/common/page-start.php'; ?>

        <div class="azc-page-stack">
        <?php if ($mode === 'list' && $error): ?>
            <div class="azc-callout azc-callout--danger absences-page__list-error" role="alert">
                <span class="azc-callout__icon azc-notif-icon-well" aria-hidden="true"><?php print_unescaped(IconCatalog::render('alert-triangle', 'azc-callout__icon-svg')); ?></span>
                <p class="azc-callout__text"><?php p($error); ?></p>
            </div>
        <?php endif; ?>
        <?php if (in_array($mode, ['create', 'edit'], true) && $useAppTeams): ?>
            <?php if (!$employeeHasAssignableManager): ?>
            <div class="azc-callout azc-callout--info absence-request-callout" role="status" aria-live="polite" aria-labelledby="approval-hint-title">
                <span class="azc-callout__icon azc-notif-icon-well" aria-hidden="true"><?php print_unescaped(IconCatalog::render('info', 'azc-callout__icon-svg')); ?></span>
                <div class="azc-callout__body">
                    <p id="approval-hint-title" class="azc-callout__title"><?php p($l->t('How your request is approved')); ?></p>
                    <p class="azc-callout__text"><?php p($l->t('No approver is assigned to your team in the app. Requests you submit without a substitute are approved automatically when you send them.')); ?></p>
                </div>
            </div>
            <?php else: ?>
            <div class="azc-callout azc-callout--info absence-request-callout" role="status" aria-labelledby="approval-hint-manager-title">
                <span class="azc-callout__icon azc-notif-icon-well" aria-hidden="true"><?php print_unescaped(IconCatalog::render('user-check', 'azc-callout__icon-svg')); ?></span>
                <div class="azc-callout__body">
                    <p id="approval-hint-manager-title" class="azc-callout__title"><?php p($l->t('How your request is approved')); ?></p>
                    <p class="azc-callout__text"><?php p($l->t('After you submit, your manager reviews the request. If you choose a substitute, they must approve first, then your manager.')); ?></p>
                </div>
            </div>
            <?php endif; ?>
        <?php elseif ($useAppTeams && !$employeeHasAssignableManager && $mode === 'list'): ?>
            <div class="azc-callout azc-callout--info absence-request-callout" role="status" aria-live="polite" aria-labelledby="approval-hint-list-title">
                <span class="azc-callout__icon azc-notif-icon-well" aria-hidden="true"><?php print_unescaped(IconCatalog::render('info', 'azc-callout__icon-svg')); ?></span>
                <div class="azc-callout__body">
                    <p id="approval-hint-list-title" class="azc-callout__title"><?php p($l->t('How your request is approved')); ?></p>
                    <p class="azc-callout__text"><?php p($l->t('No approver is assigned to your team in the app. Requests you submit without a substitute are approved automatically when you send them.')); ?></p>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($mode === 'list'): ?>
            <?php
            $filterStartDate = $_['filterStartDate'] ?? '';
            $filterEndDate = $_['filterEndDate'] ?? '';
            $filterStatus = $_['filterStatus'] ?? '';
            $filterType = is_string($_['filterType'] ?? null) ? $_['filterType'] : '';
            $absenceFilterTypes = \OCA\ArbeitszeitCheck\Support\AbsenceTypeCatalog::creatableLabels($l);
            $azcListFiltered = $filterStartDate !== '' || $filterEndDate !== '' || $filterStatus !== '' || $filterType !== '';
            ?>
            <section id="filter-section" class="azc-card azc-filter-panel absences-page__filter<?php if ($azcListFiltered): ?> is-open<?php endif; ?>"<?php if (!$azcListFiltered): ?> style="display: none;"<?php endif; ?> aria-labelledby="absences-filter-title">
                <header class="azc-filter-panel__head">
                    <h2 id="absences-filter-title"><?php p($l->t('Filter')); ?></h2>
                </header>
                <div class="azc-filter-panel__body">
                    <form class="azc-filter-panel__form" novalidate>
                        <div class="azc-filter-grid absences-page__filter-grid" role="group" aria-label="<?php p($l->t('Filter options')); ?>">
                            <div class="azc-filter-field">
                                <label for="filter-start-date" class="azc-filter-field__label"><?php p($l->t('Start Date')); ?></label>
                                <div class="azc-filter-field__control">
                                    <input type="text" id="filter-start-date" name="start_date" class="form-input datepicker-input" placeholder="<?php p($l->t('dd.mm.yyyy')); ?>" value="<?php p($filterStartDate); ?>" pattern="\d{2}\.\d{2}\.\d{4}" maxlength="10">
                                </div>
                            </div>
                            <div class="azc-filter-field">
                                <label for="filter-end-date" class="azc-filter-field__label"><?php p($l->t('End Date')); ?></label>
                                <div class="azc-filter-field__control">
                                    <input type="text" id="filter-end-date" name="end_date" class="form-input datepicker-input" placeholder="<?php p($l->t('dd.mm.yyyy')); ?>" value="<?php p($filterEndDate); ?>" pattern="\d{2}\.\d{2}\.\d{4}" maxlength="10">
                                </div>
                            </div>
                            <div class="azc-filter-field">
                                <label for="filter-type" class="azc-filter-field__label"><?php p($l->t('Type')); ?></label>
                                <div class="azc-filter-field__control">
                                    <select id="filter-type" name="type" class="form-select">
                                        <option value="" <?php echo $filterType === '' ? 'selected' : ''; ?>><?php p($l->t('All')); ?></option>
                                        <?php foreach ($absenceFilterTypes as $typeKey => $typeLabel): ?>
                                            <option value="<?php p((string)$typeKey); ?>" <?php echo $filterType === (string)$typeKey ? 'selected' : ''; ?>><?php p((string)$typeLabel); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="azc-filter-field">
                                <label for="filter-status" class="azc-filter-field__label"><?php p($l->t('Status')); ?></label>
                                <div class="azc-filter-field__control">
                                    <select id="filter-status" name="status" class="form-select">
                                        <option value=""><?php p($l->t('All')); ?></option>
                                        <option value="pending" <?php echo ($filterStatus === 'pending') ? 'selected' : ''; ?>><?php p($l->t('Pending')); ?></option>
                                        <option value="approved" <?php echo ($filterStatus === 'approved') ? 'selected' : ''; ?>><?php p($l->t('Approved')); ?></option>
                                        <option value="rejected" <?php echo ($filterStatus === 'rejected') ? 'selected' : ''; ?>><?php p($l->t('Rejected')); ?></option>
                                        <option value="substitute_declined" <?php echo ($filterStatus === 'substitute_declined') ? 'selected' : ''; ?>><?php p($l->t('Declined by substitute')); ?></option>
                                    </select>
                                </div>
                            </div>
                            <div class="azc-filter-field azc-filter-field--actions">
                                <span class="azc-filter-field__label" aria-hidden="true">&nbsp;</span>
                                <div class="azc-filter-field__control azc-filter-field__control--actions absences-page__filter-actions">
                                    <button id="btn-apply-filter" class="azc-btn azc-btn--primary" type="button"><?php p($l->t('Apply')); ?></button>
                                    <button id="btn-clear-filter"
                                        class="azc-btn azc-btn--secondary absences-page__filter-reset"
                                        type="button"
                                        title="<?php p($l->t('Clear')); ?>"
                                        aria-label="<?php p($l->t('Clear')); ?>">
                                        <?php print_unescaped(IconCatalog::render('rotate', 'azc-btn__icon')); ?>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
            </section>

            <?php
            // FM-06 Urlaubswünsche card: render whenever wishes exist (even
            // flag-off — residue stays owner-visible/deletable); create and
            // convert CTAs only while the feature flag is on.
            $azcWishes = is_array($_['wishes'] ?? null) ? $_['wishes'] : [];
            $azcWishesEnabled = !empty($_['wishesEnabled']);
            $azcWishSubstituteRequired = !empty($_['wishSubstituteRequired']);
            $azcWishColleaguesUrl = (string)($_['wishColleaguesUrl'] ?? '');
            $azcWishToday = new \DateTime('today');
            ?>
            <?php if ($azcWishesEnabled || $azcWishes !== []): ?>
            <section class="azc-card azc-wishes" id="azc-wishes" aria-labelledby="azc-wishes-title"
                data-api-base="<?php p($_['wishApiBase'] ?? ''); ?>"
                data-substitute-required="<?php p($azcWishSubstituteRequired ? '1' : '0'); ?>"
                data-colleagues-url="<?php p($azcWishColleaguesUrl); ?>">
                <header class="azc-card__header">
                    <div class="azc-card__header-text">
                        <h2 id="azc-wishes-title" class="azc-card__title"><?php p($l->t('Vacation wishes')); ?></h2>
                        <p class="azc-card__subtitle"><?php p($l->t('Non-binding vacation ideas — visible in team planning, not requests yet.')); ?></p>
                    </div>
                </header>
                <div class="azc-card__body">
                    <?php if ($azcWishes !== []): ?>
                    <ul class="azc-wishes__list">
                        <?php foreach ($azcWishes as $azcWish): ?>
                            <?php
                            $azcWishStart = $azcWish->getStartDate();
                            $azcWishEnd = $azcWish->getEndDate();
                            $azcWishExpired = $azcWishEnd !== null && $azcWishEnd < $azcWishToday;
                            ?>
                            <li class="azc-wishes__item" data-wish-id="<?php p((string)$azcWish->getId()); ?>">
                                <span class="azc-wishes__dates">
                                    <?php p($azcWishStart ? $azcWishStart->format('d.m.Y') : ''); ?>
                                    –
                                    <?php p($azcWishEnd ? $azcWishEnd->format('d.m.Y') : ''); ?>
                                </span>
                                <?php if ($azcWish->getReason()): ?>
                                    <span class="azc-wishes__note"><?php p($azcWish->getReason()); ?></span>
                                <?php endif; ?>
                                <?php if ($azcWishExpired): ?>
                                    <span class="badge badge--secondary"><?php p($l->t('Expired')); ?></span>
                                <?php endif; ?>
                                <span class="azc-wishes__actions">
                                    <?php if ($azcWishesEnabled && !$azcWishExpired): ?>
                                    <button type="button" class="azc-btn azc-btn--primary azc-btn--small azc-wish-submit"
                                        data-wish-id="<?php p((string)$azcWish->getId()); ?>"
                                        data-wish-range="<?php p(($azcWishStart ? $azcWishStart->format('d.m.Y') : '') . ' – ' . ($azcWishEnd ? $azcWishEnd->format('d.m.Y') : '')); ?>"
                                        data-wish-updated="<?php p($azcWish->getUpdatedAt() ? $azcWish->getUpdatedAt()->format('Y-m-d\TH:i:s') . '+00:00' : ''); ?>">
                                        <?php p($l->t('Request now')); ?>
                                    </button>
                                    <?php endif; ?>
                                    <button type="button" class="azc-btn azc-btn--tertiary azc-btn--small azc-wish-delete"
                                        data-wish-id="<?php p((string)$azcWish->getId()); ?>"
                                        data-wish-range="<?php p(($azcWishStart ? $azcWishStart->format('d.m.Y') : '') . ' – ' . ($azcWishEnd ? $azcWishEnd->format('d.m.Y') : '')); ?>"
                                        aria-label="<?php p($l->t('Delete this vacation wish')); ?>">
                                        <?php p($l->t('Delete')); ?>
                                    </button>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>

                    <?php if ($azcWishesEnabled): ?>
                    <form id="azc-wish-form" class="azc-wishes__form" novalidate>
                        <div class="azc-wishes__form-row">
                            <div class="azc-filter-field">
                                <label for="wish-start-date" class="azc-filter-field__label"><?php p($l->t('From')); ?></label>
                                <div class="azc-filter-field__control">
                                    <input type="date" id="wish-start-date" class="azc-input" required
                                        min="<?php p($azcWishToday->format('Y-m-d')); ?>">
                                </div>
                            </div>
                            <div class="azc-filter-field">
                                <label for="wish-end-date" class="azc-filter-field__label"><?php p($l->t('To')); ?></label>
                                <div class="azc-filter-field__control">
                                    <input type="date" id="wish-end-date" class="azc-input" required
                                        min="<?php p($azcWishToday->format('Y-m-d')); ?>">
                                </div>
                            </div>
                            <div class="azc-filter-field azc-wishes__note-field">
                                <label for="wish-note" class="azc-filter-field__label"><?php p($l->t('Note (optional)')); ?></label>
                                <div class="azc-filter-field__control">
                                    <input type="text" id="wish-note" class="azc-input" maxlength="500"
                                        placeholder="<?php p($l->t('e.g. summer holiday with the family')); ?>">
                                </div>
                            </div>
                            <div class="azc-filter-actions">
                                <button type="submit" id="azc-wish-add" class="azc-btn azc-btn--secondary"><?php p($l->t('Add wish')); ?></button>
                            </div>
                        </div>
                        <p id="azc-wish-error" class="azc-field-error" role="alert" hidden></p>
                    </form>
                    <?php else: ?>
                    <p class="azc-callout__text"><?php p($l->t('Vacation wishes are turned off — you can still delete existing wishes.')); ?></p>
                    <?php endif; ?>
                </div>
            </section>

            <dialog id="azc-wish-confirm" class="azc-dialog"
                aria-labelledby="azc-wish-confirm-title" aria-describedby="azc-wish-confirm-body">
                <h2 id="azc-wish-confirm-title" class="azc-dialog__title"></h2>
                <div class="azc-dialog__body">
                    <p id="azc-wish-confirm-body"></p>
                    <div class="azc-filter-field" id="azc-wish-substitute-field" hidden>
                        <label for="azc-wish-substitute" class="azc-filter-field__label"><?php p($l->t('Who will cover for you?')); ?></label>
                        <div class="azc-filter-field__control">
                            <select id="azc-wish-substitute" class="azc-input"
                                aria-describedby="azc-wish-substitute-help azc-wish-substitute-error">
                                <option value=""><?php p($l->t('No substitute')); ?></option>
                            </select>
                        </div>
                        <p id="azc-wish-substitute-help" class="form-help"><?php p($l->t('Choose a colleague from your team who will cover your tasks during your absence. Only team members appear in this list.')); ?></p>
                        <p id="azc-wish-substitute-status" class="form-help" role="status" aria-live="polite"></p>
                        <p id="azc-wish-substitute-error" class="azc-field-error" role="alert" hidden><?php p($l->t('A substitute is required for this absence type. Please select who will cover for you.')); ?></p>
                    </div>
                </div>
                <div class="azc-dialog__actions">
                    <button type="button" class="azc-btn azc-btn--tertiary" id="azc-wish-confirm-cancel"><?php p($l->t('Cancel')); ?></button>
                    <button type="button" class="azc-btn azc-btn--primary" id="azc-wish-confirm-ok"><?php p($l->t('Confirm')); ?></button>
                </div>
            </dialog>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($mode === 'create' || $mode === 'edit'): ?>
            <section class="azc-card absence-request-card" aria-labelledby="azc-page-title">
                <div class="azc-card__body">
                <p class="form-required-note">
                    <span class="form-required" aria-hidden="true">*</span>
                    <?php p($l->t('Required field')); ?>
                </p>
                <div class="azc-callout azc-callout--danger" role="alert" id="absence-form-error"<?php echo $error ? '' : ' hidden'; ?>>
                    <span class="azc-callout__icon azc-notif-icon-well" aria-hidden="true"><?php print_unescaped(IconCatalog::render('alert-triangle', 'azc-callout__icon-svg')); ?></span>
                    <p id="absence-form-error-text" class="azc-callout__text"><?php echo $error ? htmlspecialchars($error, ENT_QUOTES, 'UTF-8') : ''; ?></p>
                </div>

                <form id="absence-form" class="form absence-request-form" method="POST" novalidate
                      action="<?php 
                    if ($mode === 'create') {
                        p($urlGenerator->linkToRoute('arbeitszeitcheck.absence.store'));
                    } else {
                        p($urlGenerator->linkToRoute('arbeitszeitcheck.absence.updatePost', ['id' => $absence->getId()]));
                    }
                ?>">
                    <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>">
                    <fieldset class="absence-form-fieldset" id="absence-form-details-fieldset">
                        <legend class="absence-form-fieldset__legend"><?php p($l->t('Request details')); ?></legend>

                    <div class="form-group">
                        <label for="absence-type" class="form-label">
                            <?php p($l->t('Type')); ?> <span class="form-required" aria-hidden="true">*</span>
                        </label>
                        <select id="absence-type" name="type" class="form-select" required aria-describedby="absence-type-help">
                            <?php if ($mode === 'edit'): ?>
                            <option value=""><?php p($l->t('Choose absence type…')); ?></option>
                            <?php endif; ?>
                            <?php
                            // Create mode offers only creatable (built-in + active custom) types.
                            // Edit mode keeps the full set so an absence whose custom type was
                            // later deactivated still renders and keeps its current value.
                            $absenceTypeOptions = $mode === 'edit'
                                ? \OCA\ArbeitszeitCheck\Support\AbsenceTypeCatalog::labels($l)
                                : \OCA\ArbeitszeitCheck\Support\AbsenceTypeCatalog::creatableLabels($l);
                            foreach ($absenceTypeOptions as $typeKey => $typeLabel): ?>
                            <option value="<?php p($typeKey); ?>" <?php echo (($absence && $absence->getType() === $typeKey) || (!$absence && $prefillType !== '' && $prefillType === $typeKey)) ? 'selected' : ''; ?>>
                                <?php p($typeLabel); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <p id="absence-type-help" class="form-help"><?php p($l->t('Vacation, sick leave, and other types each follow your organisation’s rules.')); ?></p>
                        <p id="absence-halfday-disabled-hint"
                           class="form-help absence-halfday-disabled-hint"
                           hidden
                           role="status"
                           data-eligible-types="<?php
                                $azcHalfDayHintEligible = array_values(array_filter(
                                    array_keys($absenceTypeOptions),
                                    static fn (string $type): bool => \OCA\ArbeitszeitCheck\Support\HalfDayTypePolicy::isEligibleType($type)
                                ));
                                p(json_encode($azcHalfDayHintEligible, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '[]');
                           ?>">
                            <?php if (!empty($_['showAdminNav'])): ?>
                                <a href="<?php p($urlGenerator->linkToRoute('arbeitszeitcheck.admin.settingsSection', ['section' => 'compliance'])); ?>#half-day-enabled-legend"><?php p($l->t('Half-day entries for this type are currently disabled. You can enable them under Administration → Settings → Compliance.')); ?></a>
                            <?php else: ?>
                                <?php p($l->t('Half-day entries for this type are currently disabled. Please contact your administrator to enable them.')); ?>
                            <?php endif; ?>
                        </p>
                        <?php if ($mode !== 'edit' && !empty($showHomeOfficeMigrationHint)): ?>
                        <div class="azc-callout azc-callout--info" role="note">
                            <div class="azc-callout__body">
                                <p class="azc-callout__title"><?php p($l->t('Home office is working time.')); ?></p>
                                <p class="azc-callout__text"><?php p($l->t('Choose Home office as your work location when you clock in.')); ?></p>
                                <a class="azc-btn azc-btn--secondary" href="<?php p($urlGenerator->linkToRoute('arbeitszeitcheck.page.dashboard')); ?>#dashboard-work-location"><?php p($l->t('Change today’s work location')); ?></a>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>

                    <div class="absence-form-dates" role="group" aria-labelledby="absence-dates-legend">
                        <p id="absence-dates-legend" class="absence-form-dates__legend"><?php p($l->t('Period')); ?> <span class="form-required" aria-hidden="true">*</span></p>
                        <div class="absence-form-dates__grid">
                            <div class="form-group">
                                <label for="absence-start-date" class="form-label">
                                    <?php p($l->t('Start Date')); ?> <span class="form-required" aria-hidden="true">*</span>
                                </label>
                                <input type="text"
                                       id="absence-start-date"
                                       name="start_date"
                                       class="form-input datepicker-input"
                                       data-datepicker-min=""
                                       data-datepicker-sync-month-with="absence-end-date"
                                       value="<?php p($absenceFormStartDisplay); ?>"
                                       placeholder="<?php p($l->t('dd.mm.yyyy')); ?>"
                                       pattern="\d{2}\.\d{2}\.\d{4}"
                                       maxlength="10"
                                       inputmode="numeric"
                                       autocomplete="off"
                                       spellcheck="false"
                                       required
                                       aria-required="true"
                                       aria-describedby="absence-start-date-help">
                                <p id="absence-start-date-help" class="form-help"><?php p($l->t('First day away')); ?></p>
                            </div>
                            <div class="form-group">
                                <label for="absence-end-date" class="form-label">
                                    <?php p($l->t('End Date')); ?> <span class="form-required" aria-hidden="true">*</span>
                                </label>
                                <input type="text"
                                       id="absence-end-date"
                                       name="end_date"
                                       class="form-input datepicker-input"
                                       data-datepicker-min=""
                                       data-datepicker-sync-month-with="absence-start-date"
                                       value="<?php p($absenceFormEndDisplay); ?>"
                                       placeholder="<?php p($l->t('dd.mm.yyyy')); ?>"
                                       pattern="\d{2}\.\d{2}\.\d{4}"
                                       maxlength="10"
                                       inputmode="numeric"
                                       autocomplete="off"
                                       spellcheck="false"
                                       required
                                       aria-required="true"
                                       aria-describedby="absence-end-date-help">
                                <p id="absence-end-date-help" class="form-help"><?php p($l->t('Last day away (can match start for one day)')); ?></p>
                            </div>
                        </div>
                        <p id="absence-multi-day-half-tip"
                           class="form-help absence-multi-day-half-tip"
                           hidden
                           role="status"
                           aria-live="polite"
                           data-days-mode="<?php echo $isVacationHours ? '0' : '1'; ?>">
                            <?php p($l->t('Need a half day plus full days? Submit the half day as its own request, then the remaining days.')); ?>
                        </p>
                        <p id="absence-days-consumption"
                           class="azc-callout azc-callout--info absence-days-consumption"
                           role="status"
                           aria-live="polite"
                           hidden></p>
                    </div>

                    <div id="absence-day-fraction-group"
                         class="form-group absence-day-fraction"
                         data-days-mode="<?php echo $isVacationHours ? '0' : '1'; ?>"
                         data-enabled-types="<?php p(json_encode(array_values($halfDayEnabledTypes), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '[]'); ?>"
                         data-credit-types="<?php p(json_encode(array_values($halfDayCreditTypes), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '[]'); ?>"
                         <?php echo $showDayFractionInitially ? '' : 'hidden'; ?>>
                        <fieldset class="absence-day-fraction__fieldset">
                            <legend id="absence-day-fraction-legend" class="form-label absence-day-fraction__legend"><?php p($l->t('Day length')); ?></legend>
                            <div class="absence-day-fraction__segments"
                                 role="radiogroup"
                                 aria-labelledby="absence-day-fraction-legend"
                                 aria-describedby="absence-day-fraction-help absence-day-fraction-preview absence-day-fraction-error">
                                <label class="absence-day-fraction__segment">
                                    <input type="radio"
                                           name="day_fraction"
                                           id="absence-day-fraction-full"
                                           value="1"
                                           <?php echo $halfSelected ? '' : 'checked'; ?>
                                           class="absence-day-fraction__input">
                                    <span class="absence-day-fraction__face"><?php p($l->t('Full day')); ?></span>
                                </label>
                                <label class="absence-day-fraction__segment">
                                    <input type="radio"
                                           name="day_fraction"
                                           id="absence-day-fraction-half"
                                           value="0.5"
                                           <?php echo $halfSelected ? 'checked' : ''; ?>
                                           class="absence-day-fraction__input">
                                    <span class="absence-day-fraction__face"><?php p($l->t('Half day')); ?></span>
                                </label>
                            </div>
                        </fieldset>
                        <fieldset id="absence-day-slot-group"
                                  class="absence-day-slot__fieldset"
                                  <?php echo $halfSelected ? '' : 'hidden'; ?>>
                            <legend id="absence-day-slot-legend" class="form-label absence-day-slot__legend"><?php p($l->t('Which half?')); ?></legend>
                            <div class="absence-day-fraction__segments"
                                 role="radiogroup"
                                 aria-labelledby="absence-day-slot-legend"
                                 aria-describedby="absence-day-slot-help">
                                <label class="absence-day-fraction__segment">
                                    <input type="radio"
                                           name="day_slot"
                                           id="absence-day-slot-am"
                                           value="am"
                                           <?php echo ($storedStartSlot === 'am') ? 'checked' : ''; ?>
                                           class="absence-day-fraction__input">
                                    <span class="absence-day-fraction__face"><?php p($l->t('Morning')); ?></span>
                                </label>
                                <label class="absence-day-fraction__segment">
                                    <input type="radio"
                                           name="day_slot"
                                           id="absence-day-slot-pm"
                                           value="pm"
                                           <?php echo ($storedStartSlot === 'pm') ? 'checked' : ''; ?>
                                           class="absence-day-fraction__input">
                                    <span class="absence-day-fraction__face"><?php p($l->t('Afternoon')); ?></span>
                                </label>
                            </div>
                        </fieldset>
                        <p id="absence-day-slot-help" class="form-help" <?php echo $halfSelected ? '' : 'hidden'; ?>><?php p($l->t('Pick the half you are away. The other half stays free — e.g. a morning doctor visit plus afternoon vacation fits on one day.')); ?></p>
                        <p id="absence-day-fraction-help" class="form-help"><?php p($l->t('Full day or half day for this date.')); ?></p>
                        <p id="absence-day-fraction-preview" class="azc-callout azc-callout--info absence-day-fraction__preview" role="status" aria-live="polite"></p>
                        <p id="absence-day-fraction-live" class="sr-only" aria-live="polite"></p>
                        <p id="absence-day-fraction-error" class="form-error" role="alert" hidden></p>
                    </div>

                    <div id="absence-boundary-half-group"
                         class="form-group absence-boundary-half"
                         data-days-mode="<?php echo $isVacationHours ? '0' : '1'; ?>"
                         data-enabled-types="<?php p(json_encode(array_values($halfDayEnabledTypes), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '[]'); ?>"
                         hidden>
                        <fieldset class="absence-day-fraction__fieldset">
                            <legend id="absence-start-half-legend" class="form-label absence-day-fraction__legend"><?php p($l->t('First day')); ?></legend>
                            <div class="absence-day-fraction__segments"
                                 role="radiogroup"
                                 aria-labelledby="absence-start-half-legend">
                                <label class="absence-day-fraction__segment">
                                    <input type="radio" name="start_day_fraction" id="absence-start-frac-full" value="1" <?php echo ($storedStartFraction !== null && $storedStartFraction < 1.0) ? '' : 'checked'; ?> class="absence-day-fraction__input">
                                    <span class="absence-day-fraction__face"><?php p($l->t('Full')); ?></span>
                                </label>
                                <label class="absence-day-fraction__segment">
                                    <input type="radio" name="start_day_fraction" id="absence-start-frac-am" value="0.5" data-slot="am" <?php echo ($storedStartFraction !== null && $storedStartFraction < 1.0 && $storedStartSlot === 'am') ? 'checked' : ''; ?> class="absence-day-fraction__input">
                                    <span class="absence-day-fraction__face"><?php p($l->t('Morning half')); ?></span>
                                </label>
                                <label class="absence-day-fraction__segment">
                                    <input type="radio" name="start_day_fraction" id="absence-start-frac-pm" value="0.5" data-slot="pm" <?php echo ($storedStartFraction !== null && $storedStartFraction < 1.0 && $storedStartSlot === 'pm') ? 'checked' : ''; ?> class="absence-day-fraction__input">
                                    <span class="absence-day-fraction__face"><?php p($l->t('Afternoon half')); ?></span>
                                </label>
                            </div>
                            <input type="hidden" name="start_day_slot" id="absence-start-day-slot" value="<?php p((string)$storedStartSlot); ?>">
                        </fieldset>
                        <fieldset class="absence-day-fraction__fieldset">
                            <legend id="absence-end-half-legend" class="form-label absence-day-fraction__legend"><?php p($l->t('Last day')); ?></legend>
                            <div class="absence-day-fraction__segments"
                                 role="radiogroup"
                                 aria-labelledby="absence-end-half-legend">
                                <label class="absence-day-fraction__segment">
                                    <input type="radio" name="end_day_fraction" id="absence-end-frac-full" value="1" <?php echo ($storedEndFraction !== null && $storedEndFraction < 1.0) ? '' : 'checked'; ?> class="absence-day-fraction__input">
                                    <span class="absence-day-fraction__face"><?php p($l->t('Full')); ?></span>
                                </label>
                                <label class="absence-day-fraction__segment">
                                    <input type="radio" name="end_day_fraction" id="absence-end-frac-am" value="0.5" data-slot="am" <?php echo ($storedEndFraction !== null && $storedEndFraction < 1.0 && $storedEndSlot === 'am') ? 'checked' : ''; ?> class="absence-day-fraction__input">
                                    <span class="absence-day-fraction__face"><?php p($l->t('Morning half')); ?></span>
                                </label>
                                <label class="absence-day-fraction__segment">
                                    <input type="radio" name="end_day_fraction" id="absence-end-frac-pm" value="0.5" data-slot="pm" <?php echo ($storedEndFraction !== null && $storedEndFraction < 1.0 && $storedEndSlot === 'pm') ? 'checked' : ''; ?> class="absence-day-fraction__input">
                                    <span class="absence-day-fraction__face"><?php p($l->t('Afternoon half')); ?></span>
                                </label>
                            </div>
                            <input type="hidden" name="end_day_slot" id="absence-end-day-slot" value="<?php p((string)$storedEndSlot); ?>">
                        </fieldset>
                        <p class="form-help"><?php p($l->t('Take half of the first or last day — the days in between stay full.')); ?></p>
                    </div>

                    <div id="absence-duration-hours-group"
                         class="form-group absence-duration-hours"
                         data-hours-mode="<?php echo $isVacationHours ? '1' : '0'; ?>"
                         data-hours-per-day="<?php p((string)$hoursPerDay); ?>"
                         data-one-day-hours="<?php p((string)$oneDayHours); ?>"
                         data-average-daily="<?php p((string)$averageDailyHours); ?>"
                         data-debit-basis="<?php p($vacationDebitBasis); ?>"
                         data-weekday-nets="<?php echo $weekdayNetsJson !== false ? $weekdayNetsJson : 'null'; ?>"
                         data-estimate-url="<?php p($estimateHoursUrl); ?>"
                         <?php echo $isVacationHours ? '' : 'hidden'; ?>>
                        <label for="absence-duration-hours" class="form-label">
                            <?php p($l->t('Hours')); ?>
                            <span id="absence-duration-hours-req" class="form-required" aria-hidden="true">*</span>
                        </label>
                        <input type="number"
                               id="absence-duration-hours"
                               name="duration_hours"
                               class="form-input form-input--hours"
                               min="0.25"
                               max="744"
                               step="0.25"
                               inputmode="decimal"
                               value="<?php p($absenceDurationHoursPrefill); ?>"
                               placeholder="<?php p($l->t('e.g. 4')); ?>"
                               aria-describedby="absence-duration-hours-help absence-duration-hours-presets<?php echo $showOrgDebitFallbackWarn ? ' absence-org-debit-warn-text' : ''; ?>"
                               <?php echo $isVacationHours ? '' : 'disabled'; ?>>
                        <div id="absence-duration-hours-presets" class="absence-hours-presets" role="group" aria-label="<?php p($l->t('Quick hours')); ?>">
                            <button type="button" class="azc-btn azc-btn--secondary absence-hours-preset" data-hours="4" aria-label="<?php p($l->t('Set 4 hours')); ?>"><?php p($l->t('4 hours')); ?></button>
                            <button type="button" class="azc-btn azc-btn--secondary absence-hours-preset" data-hours-half="1" aria-label="<?php p($l->t('Set half day')); ?>"><?php p($l->t('Half day')); ?></button>
                            <button type="button" class="azc-btn azc-btn--secondary absence-hours-preset" data-hours-full="1" aria-label="<?php p($l->t('Set one full day')); ?>"><?php p($l->t('1 full day')); ?></button>
                            <button type="button" class="azc-btn azc-btn--primary absence-hours-preset" data-hours-range="1" aria-label="<?php p($l->t('Fill planned hours for the date range')); ?>"><?php p($l->t('Full range')); ?></button>
                        </div>
                        <p id="absence-duration-hours-help" class="form-help">
                            <?php p($l->t('Total vacation hours for the whole request (not per day). “Full range” and “1 full day” use your work model (e.g. shorter Friday), not a fixed 8 hours. Public holidays reduce the final debit.')); ?>
                        </p>
                        <?php if ($showOrgDebitFallbackWarn): ?>
                        <div id="absence-org-debit-warn" class="azc-callout azc-callout--warning absence-org-debit-warn" role="status" aria-live="polite">
                            <span class="azc-callout__icon azc-notif-icon-well" aria-hidden="true"><?php print_unescaped(IconCatalog::render('alert-triangle', 'azc-callout__icon-svg')); ?></span>
                            <div class="azc-callout__body">
                                <p class="azc-callout__title"><?php p($l->t('No working-time model assigned')); ?></p>
                                <p id="absence-org-debit-warn-text" class="azc-callout__text"><?php p($l->t('Hours for this request use the organisation conversion factor until your administrator assigns a working-time model. Ask them to set your schedule so shorter Fridays and weekday nets apply correctly.')); ?></p>
                            </div>
                        </div>
                        <?php endif; ?>
                        <p id="absence-duration-hours-preview" class="azc-callout azc-callout--info absence-hours-preview" role="status" aria-live="polite" hidden></p>
                        <input type="hidden" id="absence-require-duration-hours" name="require_duration_hours" value="1" <?php echo $isVacationHours ? '' : 'disabled'; ?>>
                    </div>

                    <div id="absence-hour-mode-group"
                         class="form-group absence-hour-mode"
                         data-hourly-types="<?php p(implode(',', $hourlyTypes)); ?>"
                         <?php echo 'hidden'; ?>>
                        <label for="absence-duration-minutes" class="form-label">
                            <?php p($l->t('Duration in minutes')); ?>
                            <span class="form-required" aria-hidden="true">*</span>
                        </label>
                        <input type="number"
                               id="absence-duration-minutes"
                               name="duration_minutes"
                               class="form-input form-input--hours"
                               min="1"
                               max="1440"
                               step="1"
                               inputmode="numeric"
                               value="<?php p($absence && $absence->getDurationMode() === 'hours' && $absence->getDurationMinutes() !== null ? (string)$absence->getDurationMinutes() : ''); ?>"
                               aria-describedby="absence-hour-mode-help"
                               disabled>
                        <input type="hidden" id="absence-duration-mode" name="duration_mode" value="hours" disabled>
                        <p id="absence-hour-mode-help" class="form-help">
                            <?php p($l->t('Part of a single day — enter the exact minutes (e.g. 120 for 2 hours). The request must start and end on the same day.')); ?>
                        </p>
                    </div>

                    <fieldset class="absence-form-fieldset absence-supplement-group" id="absence-supplement-group" hidden
                              data-supplements="<?php p(json_encode(is_array($absenceSupplements ?? null) ? $absenceSupplements : [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)); ?>">
                        <legend class="absence-form-fieldset__legend"><?php p($l->t('Details for your approver — never billed')); ?></legend>
                        <div class="form-group" id="absence-transport-group" hidden>
                            <label for="absence-transport-mode" class="form-label"><?php p($l->t('Mode of transport')); ?></label>
                            <select id="absence-transport-mode" name="transport_mode" class="form-select" disabled>
                                <option value=""><?php p($l->t('Please select')); ?></option>
                                <?php foreach (\OCA\ArbeitszeitCheck\Support\TransportModeCatalog::CODES as $tmCode): ?>
                                <option value="<?php p($tmCode); ?>"<?php echo ($absence && $absence->getTransportMode() === $tmCode) ? ' selected' : ''; ?>><?php p(\OCA\ArbeitszeitCheck\Support\TransportModeCatalog::label($l, $tmCode)); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="form-help"><?php p($l->t('Shown to your approver as context for this request.')); ?></p>
                        </div>
                        <div class="form-group" id="absence-cost-group" hidden>
                            <label for="absence-estimated-cost" class="form-label">
                                <?php p($l->t('Estimated cost')); ?>
                                <span class="form-help">(<?php p((string)($absenceCostCurrency ?? 'EUR')); ?>)</span>
                            </label>
                            <input type="text" id="absence-estimated-cost" name="estimated_cost" class="form-input"
                                   inputmode="decimal" autocomplete="off" maxlength="10" placeholder="0.00"
                                   value="<?php p($absence && $absence->getEstimatedCostAmount() !== null ? number_format((float)$absence->getEstimatedCostAmount(), 2, '.', '') : ''); ?>"
                                   aria-describedby="absence-estimated-cost-help" disabled>
                            <p id="absence-estimated-cost-help" class="form-help"><?php p($l->t('Rough figure only — shown to your approver, never billed or exported.')); ?></p>
                        </div>
                    </fieldset>

                    <div id="absence-historical-hint"
                         class="azc-callout azc-callout--warning absence-historical-hint"
                         role="status"
                         aria-live="polite"
                         hidden>
                        <span class="azc-callout__icon azc-notif-icon-well" aria-hidden="true"><?php print_unescaped(IconCatalog::render('clock', 'azc-callout__icon-svg')); ?></span>
                        <div class="azc-callout__body">
                            <p class="azc-callout__title"><?php p($l->t('Historical entry – the dates you selected are in the past')); ?></p>
                            <p class="azc-callout__text" id="absence-historical-hint-default-text"><?php p($l->t('You can submit this as a regular request. Your manager will still review and approve or reject it like any other request, and the substitute workflow does not apply to dates that already passed.')); ?></p>
                            <p class="azc-callout__text absence-historical-hint__text--auto" id="absence-historical-hint-auto-text" hidden><?php p($l->t('No approver is assigned to your team in the app, so this historical absence will be auto-approved as soon as you submit it.')); ?></p>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="absence-reason" class="form-label">
                            <?php p($l->t('Note (optional)')); ?>
                        </label>
                        <textarea id="absence-reason"
                                  name="reason"
                                  class="form-textarea"
                                  rows="4"
                                  maxlength="500"
                                  aria-describedby="absence-reason-help"
                                  placeholder="<?php p($l->t('Optional notes for your manager')); ?>"><?php p($absence ? ($absence->getReason() ?? '') : ''); ?></textarea>
                        <p id="absence-reason-help" class="form-help"><?php p($l->t('Short note only — not shown on calendars. Maximum 500 characters.')); ?></p>
                    </div>
                    </fieldset>

                    <fieldset class="absence-form-fieldset absence-form-fieldset--substitute" id="absence-substitute-group">
                        <legend class="absence-form-fieldset__legend" id="absence-substitute-legend">
                            <?php p($l->t('Substitute (Vertretung)')); ?>
                            <span id="absence-substitute-required-mark" class="form-required" hidden aria-hidden="true">*</span>
                        </legend>
                        <div class="form-group form-group--substitute">
                        <label for="absence-substitute" class="form-label" id="absence-substitute-label">
                            <?php p($l->t('Who will cover for you?')); ?>
                        </label>
                        <select id="absence-substitute"
                                name="substitute_user_id"
                                class="form-select"
                                aria-describedby="absence-substitute-help absence-substitute-status"
                                aria-required="false"
                                aria-busy="false">
                            <option value=""><?php p($l->t('No substitute')); ?></option>
                        </select>
                        <p id="absence-substitute-help" class="form-help"><?php p($l->t('Choose a colleague from your team who will cover your tasks during your absence. Only team members appear in this list.')); ?></p>
                        <p id="absence-substitute-past-warning" class="form-help form-help--warning" hidden role="status"><?php p($l->t('The substitute applies to upcoming absences only — this request goes directly to your approver.')); ?></p>
                        <p id="absence-substitute-status" class="form-help form-help--status" aria-live="polite" role="status"></p>
                        <p id="absence-substitute-empty" class="form-help form-help--info" hidden role="status"><?php p($l->t('No team members found. Add yourself to a team or group to select a substitute.')); ?></p>
                        <p id="absence-substitute-error" class="form-help form-help--error" hidden role="alert"><?php p($l->t('Could not load team members. Please try again.')); ?></p>
                        <p id="absence-substitute-required-msg" class="form-help form-help--error" hidden role="alert"><?php p($l->t('A substitute is required for this absence type. Please select who will cover for you.')); ?></p>
                        </div>
                    </fieldset>

                    <div class="form-actions absence-request-form__actions">
                        <button type="submit" class="azc-btn azc-btn--primary">
                            <?php p($mode === 'create' ? $l->t('Submit Request') : $l->t('Update Request')); ?>
                        </button>
                        <a href="<?php p($urlGenerator->linkToRoute('arbeitszeitcheck.page.absences')); ?>" class="azc-btn azc-btn--secondary">
                            <?php p($l->t('Cancel')); ?>
                        </a>
                    </div>
                </form>
                <?php
                $azcDismissedHints = is_array($_['dismissedHints'] ?? null) ? $_['dismissedHints'] : [];
                $azcPastEntryHintDismissed = in_array('absence-past-entry-hint', $azcDismissedHints, true);
                ?>
                <script type="application/json" id="azc-dismissed-hints-data"><?php print_unescaped(json_encode(array_values($azcDismissedHints), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)); ?></script>
                <div class="azc-hint absence-past-entry-hint" data-hint="absence-past-entry-hint">
                    <div class="azc-callout azc-callout--neutral azc-hint__body" id="absence-past-entry-hint" role="note" aria-labelledby="absence-past-entry-title"<?php echo $azcPastEntryHintDismissed ? ' hidden' : ''; ?>>
                        <div class="azc-hint__header">
                            <span class="azc-hint__icon" aria-hidden="true"><?php print_unescaped(IconCatalog::render('lightbulb')); ?></span>
                            <p class="azc-callout__title azc-hint__title" id="absence-past-entry-title"><?php p($l->t('Past absences are allowed')); ?></p>
                            <button type="button"
                                class="azc-hint__dismiss"
                                data-hint-dismiss="absence-past-entry-hint"
                                aria-expanded="true"
                                aria-controls="absence-past-entry-hint"
                                aria-label="<?php p($l->t('Hide this help text permanently')); ?>">
                                <?php print_unescaped(IconCatalog::render('x', 'azc-hint__dismiss-icon')); ?>
                            </button>
                        </div>
                        <p class="azc-callout__text"><?php p($l->t('Use the same form for old vacation, sick leave, migration records, and future requests. Closed months stay protected and cannot be changed unless an administrator reopens them.')); ?></p>
                    </div>
                    <button type="button"
                        class="azc-hint__show azc-btn azc-btn--tertiary azc-btn--small"
                        data-hint-show="absence-past-entry-hint"
                        aria-expanded="false"
                        aria-controls="absence-past-entry-hint"
                        <?php echo $azcPastEntryHintDismissed ? '' : 'hidden'; ?>>
                        <?php p($l->t('Show hint')); ?>
                    </button>
                </div>
                </div>
            </section>
        <?php elseif ($mode === 'view' && $absence): ?>
            <?php
            $start = $absence->getStartDate();
            $end = $absence->getEndDate();
            $days = $absence->getDays();
            if ($days === null) {
                $days = $_['displayDays'] ?? ($_['computedWorkingDays'][$absence->getId()] ?? $absence->calculateWorkingDays());
            }
            $canCancel = $start > $today
                && !in_array($absence->getStatus(), ['cancelled', 'rejected', 'substitute_declined'], true);
            $isPastAbsence = $end < $today;
            ?>
            <!-- Read-only Absence Details -->
            <section class="section section--detail absence-detail-view" aria-labelledby="detail-title">
                <h2 id="detail-title" class="section__title visually-hidden"><?php p($l->t('Absence details')); ?></h2>

                <?php if ($absence->getStatus() === 'pending' && $useAppTeams && !$employeeHasAssignableManager): ?>
                    <div class="absence-detail-stuck-callout">
                        <?php
                        $calloutVariant = 'warning';
                        $calloutRole = 'alert';
                        $calloutBanner = false;
                        $calloutIcon = 'alert-triangle';
                        $calloutTitle = $l->t('Waiting for approval');
                        $calloutText = $l->t('This request is waiting for approval, but no approver is assigned to your team in the app. Contact your administrator to fix the team setup, or wait until the system can process it.');
                        $calloutHint = '';
                        include __DIR__ . '/common/alert-callout.php';
                        ?>
                    </div>
                <?php endif; ?>

                <!-- Header: type, status, period summary -->
                <div class="absence-detail-hero">
                    <div class="absence-detail-badges" role="group" aria-label="<?php p($l->t('Type and status')); ?>">
                        <span class="absence-type-badge type-<?php p($absence->getType()); ?>">
                            <?php
                            $typeKey = $absence->getType();
                            if ($typeKey === 'sick') { $typeKey = 'sick_leave'; }
                            p(\OCA\ArbeitszeitCheck\Support\AbsenceTypeCatalog::label($l, (string)$typeKey));
                            ?>
                        </span>
                        <span class="badge badge--<?php p(BadgeVariant::forAbsenceStatus((string)$absence->getStatus())); ?>">
                            <?php
                            $statusKey = $absence->getStatus();
                            $statusLabel = match($statusKey) {
                                'approved' => $l->t('Approved'),
                                'pending' => $l->t('Awaiting manager approval'),
                                'substitute_pending' => $l->t('Awaiting substitute approval'),
                                'rejected' => $l->t('Rejected'),
                                'substitute_declined' => $l->t('Declined by substitute'),
                                'cancelled' => $l->t('Cancelled'),
                                default => $l->t(ucfirst(str_replace('_', ' ', $statusKey)))
                            };
                            p($statusLabel);
                            ?>
                        </span>
                        <?php if ($isPastAbsence): ?>
                            <span class="badge badge--past-record"><?php p($l->t('Past record')); ?></span>
                        <?php endif; ?>
                        <?php
                        // Sealed shape columns are authoritative (1.0 = explicit
                        // full day); the literal 0.5 stays the unsealed-legacy
                        // fallback for vacation only.
                        $detailFrac = $absence->getStartDayFraction();
                        $detailIsHalf = !$isVacationHours
                            && $start->format('Y-m-d') === $end->format('Y-m-d')
                            && ($detailFrac !== null
                                ? (float)$detailFrac < 0.999
                                : ($absence->getType() === 'vacation'
                                    && $days !== null
                                    && abs((float)$days - 0.5) < 0.011));
                        if ($detailIsHalf): ?>
                            <span class="badge badge--info absence-half-day-badge"><?php p($l->t('Half day')); ?></span>
                        <?php endif; ?>
                    </div>
                    <p class="absence-detail-period" aria-label="<?php p($l->t('Period and duration')); ?>">
                        <?php p($start->format('d.m.Y')); ?><?php echo ' – '; ?><?php p($end->format('d.m.Y')); ?>
                        <span class="absence-detail-period-sep" aria-hidden="true">·</span>
                        <?php
                        $detailHours = $absence->getDurationHours();
                        $showHoursDetail = $absence->getType() === 'vacation'
                            && $detailHours !== null && (float)$detailHours > 0;
                        if ($showHoursDetail) {
                            p(sprintf('%s %s', (string)round((float)$detailHours, 1), $l->t('hours')));
                        } else {
                            $dayNum = round((float)$days, 2);
                            // n() needs an integer for plural selection; show the real amount separately when fractional.
                            if (abs($dayNum - (int)$dayNum) < 0.005) {
                                p($l->n('%n working day', '%n working days', (int)round($dayNum)));
                            } else {
                                p($l->t('%s working days', [AbsenceTypeLabel::formatDaysAmount($dayNum)]));
                            }
                        }
                        ?>
                    </p>
                </div>

                <?php
                // Slice A supplements — read-only approval details.
                $suppMode = $absence->getTransportMode();
                $suppCost = $absence->getEstimatedCostAmount();
                if ($suppMode !== null && $suppMode !== '' || $suppCost !== null): ?>
                <section class="absence-detail-supplements" aria-labelledby="absence-supplements-heading">
                    <h3 id="absence-supplements-heading" class="absence-detail-section__title"><?php p($l->t('Details for approval — not billed')); ?></h3>
                    <dl class="absence-detail-supplements__list">
                        <?php if ($suppMode !== null && $suppMode !== ''): ?>
                        <div class="absence-detail-supplements__row">
                            <dt><?php p($l->t('Mode of transport')); ?></dt>
                            <dd><?php p(\OCA\ArbeitszeitCheck\Support\TransportModeCatalog::label($l, (string)$suppMode)); ?></dd>
                        </div>
                        <?php endif; ?>
                        <?php if ($suppCost !== null): ?>
                        <div class="absence-detail-supplements__row">
                            <dt><?php p($l->t('Estimated cost')); ?></dt>
                            <dd><?php p(number_format((float)$suppCost, 2, '.', '') . ' ' . (string)($absence->getEstimatedCostCurrency() ?? '')); ?></dd>
                        </div>
                        <?php endif; ?>
                    </dl>
                </section>
                <?php endif; ?>

                <?php
                $canEditAfterDecline = $absence->getStatus() === 'substitute_declined';
                ?>
                <?php if ($canEditAfterDecline): ?>
                    <div class="absence-detail-actions absence-detail-actions--top" role="group" aria-label="<?php p($l->t('Actions after substitute declined')); ?>">
                        <a href="<?php p($urlGenerator->linkToRoute('arbeitszeitcheck.absence.edit', ['id' => $absence->getId()])); ?>" class="btn btn--primary" aria-label="<?php p($l->t('Edit to select a different substitute')); ?>">
                            <?php p($l->t('Edit and select different substitute')); ?>
                        </a>
                        <p class="absence-detail-hint"><?php p($l->t('You can edit to select a different substitute or delete this request from the overview.')); ?></p>
                    </div>
                <?php elseif ($canCancel): ?>
                    <div class="absence-detail-actions absence-detail-actions--top">
                        <form method="POST"
                              action="<?php p($urlGenerator->linkToRoute('arbeitszeitcheck.absence.cancel', ['id' => $absence->getId()])); ?>"
                              class="js-confirm-form">
                            <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>">
                            <button type="submit"
                                    class="btn btn--secondary btn--danger js-confirm-submit"
                                    data-confirm-title="<?php p($l->t('Cancel absence')); ?>"
                                    data-confirm-message="<?php p($l->t('Do you really want to cancel this absence? This cannot be undone.')); ?>"
                                    data-confirm-variant="danger"
                                    data-confirm-label="<?php p($l->t('Yes, cancel absence')); ?>"
                                    aria-label="<?php p($l->t('Cancel this absence request')); ?>">
                                <?php p($l->t('Cancel absence')); ?>
                            </button>
                        </form>
                    </div>
                <?php endif; ?>

                <?php
                $canShorten = $absence->getStatus() === 'approved'
                    && $start <= $today
                    && $end > $today;
                ?>
                <?php if ($canShorten): ?>
                <div class="absence-detail-section absence-detail-shorten" role="region" aria-labelledby="shorten-heading">
                    <h3 id="shorten-heading" class="absence-detail-section__title"><?php p($l->t('I returned early')); ?></h3>
                    <p class="absence-detail-shorten__desc"><?php p($l->t('Set the actual last day of your absence so your records and your substitute\'s calendar stay accurate.')); ?></p>
                    <form id="form-shorten-absence" class="form form--inline absence-detail-shorten__form" method="POST"
                          action="<?php p($urlGenerator->linkToRoute('arbeitszeitcheck.absence.shortenForm', ['id' => $absence->getId()])); ?>">
                        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>">
                        <div class="form-group">
                            <label for="shorten-end-date" class="form-label"><?php p($l->t('New end date')); ?></label>
                            <input type="text"
                                   id="shorten-end-date"
                                   name="end_date"
                                   class="form-input datepicker-input"
                                   data-datepicker-min="<?php p($start->format('d.m.Y')); ?>"
                                   data-datepicker-max="<?php p((clone $end)->modify('-1 day')->format('d.m.Y')); ?>"
                                   value="<?php p((new \DateTime())->format('d.m.Y')); ?>"
                                   placeholder="<?php p($l->t('dd.mm.yyyy')); ?>"
                                   pattern="\d{2}\.\d{2}\.\d{4}"
                                   maxlength="10"
                                   required
                                   aria-required="true"
                                   aria-describedby="shorten-help">
                            <p id="shorten-help" class="form-help"><?php p($l->t('Pick the day you actually returned. Must be before the original end date.')); ?></p>
                        </div>
                        <div class="form-group form-group--actions">
                            <button type="submit" class="btn btn--primary" aria-label="<?php p($l->t('Update end date and shorten absence')); ?>">
                                <?php p($l->t('Update end date')); ?>
                            </button>
                        </div>
                    </form>
                </div>
                <?php endif; ?>

                <?php
                $isConvertible = \OCA\ArbeitszeitCheck\Support\AbsenceTypeCatalog::isConvertibleToSick((string)$absence->getType());
                $isRunningApproved = $absence->getStatus() === 'approved'
                    && $start <= $today
                    && $end >= $today;
                $canConvertToSick = $isConvertible && $isRunningApproved;
                $absenceTypeLabel = \OCA\ArbeitszeitCheck\Support\AbsenceTypeCatalog::resolvedLabel((string)$absence->getType());
                ?>
                <?php if ($canConvertToSick): ?>
                <div class="absence-detail-section absence-detail-sick-convert" role="region" aria-labelledby="sick-convert-heading">
                    <h3 id="sick-convert-heading" class="absence-detail-section__title"><?php p($l->t('Sick during this absence')); ?></h3>
                    <p class="absence-detail-sick-convert__desc"><?php p($l->t('Sick days during an absence do not count against it. Select the days you were sick and the absence is shortened and credited back.')); ?></p>
                    <button type="button"
                            class="btn btn--primary"
                            data-sick-convert
                            data-sick-convert-flow="owner"
                            data-sick-convert-url="<?php p($urlGenerator->linkToRoute('arbeitszeitcheck.absence.convertToSick', ['id' => $absence->getId()])); ?>"
                            data-type-label="<?php p($absenceTypeLabel); ?>"
                            data-source-type="<?php p((string)$absence->getType()); ?>"
                            data-vac-start="<?php p($start->format('Y-m-d')); ?>"
                            data-vac-end="<?php p($end->format('Y-m-d')); ?>"
                            data-updated-at="<?php p($absence->getUpdatedAt() ? $absence->getUpdatedAt()->format('c') : ''); ?>">
                        <?php p($l->t('Convert to sick leave')); ?>
                    </button>
                </div>
                <?php endif; ?>

                <?php if ($correctionUiEnabled && $isPastAbsence && in_array($absence->getStatus(), ['approved'], true)): ?>
                    <?php $correctionRequested = $absence->getCancelRequestedAt() !== null; ?>
                    <div class="absence-detail-section absence-detail-cancel-request" role="region" aria-labelledby="correction-request-heading">
                        <?php if ($correctionRequested): ?>
                            <h3 id="correction-request-heading" class="absence-detail-section__title"><?php p($l->t('Correction requested')); ?></h3>
                            <p class="absence-detail-cancel-request__desc">
                                <span class="azc-status-chip" data-status="cancel_requested"><?php p($l->t('Correction requested')); ?></span>
                                <?php p($l->t('Your manager has been notified. The absence record stays unchanged until a decision is made.')); ?>
                                <?php if ($absence->getCancelReason()): ?>
                                    <em><?php p($l->t('Your reason:')); ?> <?php p($absence->getCancelReason()); ?></em>
                                <?php endif; ?>
                            </p>
                            <button type="button"
                                    class="btn btn--secondary"
                                    data-correction-withdraw
                                    data-withdraw-url="<?php p($urlGenerator->linkToRoute('arbeitszeitcheck.absence.withdrawCorrectionRequest', ['id' => $absence->getId()])); ?>"
                                    data-updated-at="<?php p($absence->getUpdatedAt() ? $absence->getUpdatedAt()->format('c') : ''); ?>">
                                <?php p($l->t('Withdraw request')); ?>
                            </button>
                        <?php else: ?>
                            <h3 id="correction-request-heading" class="absence-detail-section__title"><?php p($l->t('Something wrong with this record?')); ?></h3>
                            <p class="absence-detail-cancel-request__desc"><?php p($l->t('File a correction request — your manager reviews and adjusts the record. Nothing changes until they decide.')); ?></p>
                            <button type="button"
                                    class="btn btn--secondary"
                                    data-correction-request
                                    data-correction-request-url="<?php p($urlGenerator->linkToRoute('arbeitszeitcheck.absence.requestCorrection', ['id' => $absence->getId()])); ?>"
                                    data-updated-at="<?php p($absence->getUpdatedAt() ? $absence->getUpdatedAt()->format('c') : ''); ?>">
                                <?php p($l->t('Request correction')); ?>
                            </button>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if ($isRunningApproved && !$isPastAbsence): ?>
                    <?php $cancelRequested = $absence->getCancelRequestedAt() !== null; ?>
                    <div class="absence-detail-section absence-detail-cancel-request" role="region" aria-labelledby="cancel-request-heading">
                        <?php if ($cancelRequested): ?>
                            <h3 id="cancel-request-heading" class="absence-detail-section__title"><?php p($l->t('Cancellation requested')); ?></h3>
                            <p class="absence-detail-cancel-request__desc">
                                <span class="azc-status-chip" data-status="cancel_requested"><?php p($l->t('Cancellation requested')); ?></span>
                                <?php p($l->t('Your manager has been notified. The absence stays approved until a decision is made.')); ?>
                                <?php if ($absence->getCancelReason()): ?>
                                    <em><?php p($l->t('Your reason:')); ?> <?php p($absence->getCancelReason()); ?></em>
                                <?php endif; ?>
                            </p>
                            <button type="button"
                                    class="btn btn--secondary"
                                    data-cancel-request-withdraw
                                    data-withdraw-url="<?php p($urlGenerator->linkToRoute('arbeitszeitcheck.absence.withdrawCancelRequest', ['id' => $absence->getId()])); ?>"
                                    data-updated-at="<?php p($absence->getUpdatedAt() ? $absence->getUpdatedAt()->format('c') : ''); ?>">
                                <?php p($l->t('Withdraw request')); ?>
                            </button>
                        <?php else: ?>
                            <h3 id="cancel-request-heading" class="absence-detail-section__title"><?php p($l->t('Withdraw from this absence')); ?></h3>
                            <p class="absence-detail-cancel-request__desc"><?php p($l->t('Need to step back from this running absence? File a cancellation request — your manager decides. Until then the absence stays approved and counts fully.')); ?></p>
                            <button type="button"
                                    class="btn btn--secondary"
                                    data-cancel-request
                                    data-cancel-request-url="<?php p($urlGenerator->linkToRoute('arbeitszeitcheck.absence.requestCancel', ['id' => $absence->getId()])); ?>"
                                    data-updated-at="<?php p($absence->getUpdatedAt() ? $absence->getUpdatedAt()->format('c') : ''); ?>">
                                <?php p($l->t('Request cancellation')); ?>
                            </button>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <!-- Dates & Duration -->
                <div class="absence-detail-section" role="region" aria-labelledby="absence-detail-dates-heading">
                    <h3 id="absence-detail-dates-heading" class="absence-detail-section__title"><?php p($l->t('Dates and duration')); ?></h3>
                    <dl class="absence-detail-list">
                        <div class="absence-detail-row">
                            <dt class="absence-detail-label"><?php p($l->t('Period')); ?></dt>
                            <dd class="absence-detail-value"><?php p($start->format('d.m.Y')); ?> – <?php p($end->format('d.m.Y')); ?></dd>
                        </div>
                        <div class="absence-detail-row">
                            <dt class="absence-detail-label"><?php
                                $detailHoursVal = $absence->getDurationHours();
                                $detailShowHours = $absence->getType() === 'vacation'
                                    && $detailHoursVal !== null && (float)$detailHoursVal > 0;
                                echo $detailShowHours ? $l->t('Duration') : $l->t('Working days');
                            ?></dt>
                            <dd class="absence-detail-value"><?php
                                if ($detailShowHours) {
                                    p((string)round((float)$detailHoursVal, 1) . ' ' . $l->t('hours'));
                                } else {
                                    p((string)$days);
                                }
                            ?></dd>
                        </div>
                        <?php if ($detailShowHours && (float)$days > 0) { ?>
                        <details class="absence-detail-more">
                            <summary><?php p($l->t('Schedule note (working days in range)')); ?></summary>
                            <dl class="absence-detail-list">
                                <div class="absence-detail-row">
                                    <dt class="absence-detail-label"><?php p($l->t('Working days in range')); ?></dt>
                                    <dd class="absence-detail-value"><?php p(AbsenceTypeLabel::formatDaysAmount((float)$days)); ?></dd>
                                </div>
                            </dl>
                            <p class="form-help"><?php p($l->t('This is the calendar weight for your schedule — not a second vacation balance in days.')); ?></p>
                        </details>
                        <?php } ?>
                    </dl>
                </div>

                <!-- Details: Reason, Substitute, Approval comment -->
                <div class="absence-detail-section" role="region" aria-labelledby="absence-detail-info-heading">
                    <h3 id="absence-detail-info-heading" class="absence-detail-section__title"><?php p($l->t('Details')); ?></h3>
                    <dl class="absence-detail-list">
                        <div class="absence-detail-row">
                            <dt class="absence-detail-label"><?php p($l->t('Reason')); ?></dt>
                            <dd class="absence-detail-value"><?php
                                $reason = $absence->getReason();
                                p($reason ?: $l->t('No additional reason provided'));
                            ?></dd>
                        </div>
                        <div class="absence-detail-row">
                            <dt class="absence-detail-label"><?php p($l->t('Substitute')); ?></dt>
                            <dd class="absence-detail-value"><?php p($substituteDisplayName ?? $absence->getSubstituteUserId() ?? $l->t('None')); ?></dd>
                        </div>
                        <div class="absence-detail-row">
                            <dt class="absence-detail-label"><?php p($absence->getStatus() === 'substitute_declined' ? $l->t('Reason for declining') : $l->t('Approval comment')); ?></dt>
                            <dd class="absence-detail-value"><?php
                                $comment = $absence->getApproverComment();
                                p($comment ?: $l->t('No approval comment available'));
                            ?></dd>
                        </div>
                    </dl>
                </div>

                <!-- Audit trail: Created, Last updated, Approved at -->
                <div class="absence-detail-section" role="region" aria-labelledby="absence-detail-audit-heading">
                    <h3 id="absence-detail-audit-heading" class="absence-detail-section__title"><?php p($l->t('History')); ?></h3>
                    <dl class="absence-detail-list">
                        <div class="absence-detail-row">
                            <dt class="absence-detail-label"><?php p($l->t('Created')); ?></dt>
                            <dd class="absence-detail-value"><?php p($absence->getCreatedAt()->format('d.m.Y H:i')); ?></dd>
                        </div>
                        <div class="absence-detail-row">
                            <dt class="absence-detail-label"><?php p($l->t('Last updated')); ?></dt>
                            <dd class="absence-detail-value"><?php p($absence->getUpdatedAt()->format('d.m.Y H:i')); ?></dd>
                        </div>
                        <?php if ($absence->getApprovedAt() !== null): ?>
                        <div class="absence-detail-row">
                            <dt class="absence-detail-label"><?php p($l->t('Approved at')); ?></dt>
                            <dd class="absence-detail-value"><?php p($absence->getApprovedAt()->format('d.m.Y H:i')); ?></dd>
                        </div>
                        <?php endif; ?>
                    </dl>
                </div>

                <div class="absence-detail-actions">
                    <a href="<?php p($urlGenerator->linkToRoute('arbeitszeitcheck.page.absences')); ?>" class="btn btn--secondary">
                        <?php p($l->t('Back to overview')); ?>
                    </a>
                </div>
            </section>
        <?php else: ?>
            <?php
            $absencePager = is_array($_['absencePager'] ?? null) ? $_['absencePager'] : null;
            $absencePagerTotal = (int)($absencePager['total'] ?? 0);
            $absencePagerPage = (int)($absencePager['page'] ?? 1);
            $absencePagerPages = (int)($absencePager['pages'] ?? 1);
            $absencePagerPerPage = (int)($absencePager['perPage'] ?? \OCA\ArbeitszeitCheck\Support\TablePager::DEFAULT_SIZE);
            $absencePagerOffset = (int)($absencePager['offset'] ?? 0);
            $absencePagerItems = is_array($absencePager['items'] ?? null) ? $absencePager['items'] : [1];
            $absencePagerFilters = is_array($absencePager['filters'] ?? null) ? $absencePager['filters'] : [];
            $absenceListUrl = $urlGenerator->linkToRoute('arbeitszeitcheck.page.absences');
            $absenceRowIndex = 0;
            ?>
            <!-- Absences List -->
            <section class="section section--list" aria-labelledby="list-title">
                <h2 id="list-title" class="section__title visually-hidden"><?php p($l->t('Your absence requests')); ?></h2>
                <div class="table-container">
                    <div class="absences-table-scroll">
                    <table class="table table--hover absences-table azc-table--responsive" id="absences-table" role="table" aria-labelledby="list-title">
                        <thead>
                            <tr>
                                <th scope="col"><?php p($l->t('Type')); ?></th>
                                <th scope="col"><?php p($l->t('Start Date')); ?></th>
                                <th scope="col"><?php p($l->t('End Date')); ?></th>
                                <th scope="col"><?php p($isVacationHours ? $l->t('Duration') : $l->t('Days')); ?></th>
                                <th scope="col"><?php p($l->t('Reason')); ?></th>
                                <th scope="col"><?php p($l->t('Status')); ?></th>
                                <th scope="col" class="azc-table-actions-col"><?php p($l->t('Actions')); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($absences)): ?>
                                <?php foreach (($absences ?? []) as $absence): ?>
                                    <?php
                                    $isPastAbsence = $absence->getEndDate() < $today;
                                    $hideAbsenceRow = $absencePagerTotal > $absencePagerPerPage
                                    	&& ($absenceRowIndex < $absencePagerOffset || $absenceRowIndex >= $absencePagerOffset + $absencePagerPerPage);
                                    $absenceRowIndex++;
                                    ?>
                                    <tr data-azc-row data-absence-id="<?php p($absence->getId()); ?>" data-status="<?php p($absence->getStatus()); ?>"<?php echo $hideAbsenceRow ? ' hidden' : ''; ?>>
                                        <td data-label="<?php p($l->t('Type')); ?>">
                                            <span class="absence-type-badges">
                                                <span class="absence-type-badge type-<?php p($absence->getType()); ?>">
                                                    <?php
                                                    $typeKey = $absence->getType();
                                                    if ($typeKey === 'sick') { $typeKey = 'sick_leave'; }
                                                    p(\OCA\ArbeitszeitCheck\Support\AbsenceTypeCatalog::label($l, (string)$typeKey));
                                                    ?>
                                                </span>
                                                <?php if ($isPastAbsence): ?>
                                                    <span class="badge badge--past-record absence-past-record-badge"><?php p($l->t('Past record')); ?></span>
                                                <?php endif; ?>
                                            </span>
                                        </td>
                                        <td data-label="<?php p($l->t('Start Date')); ?>"><?php p($absence->getStartDate()->format('d.m.Y')); ?></td>
                                        <td data-label="<?php p($l->t('End Date')); ?>"><?php p($absence->getEndDate()->format('d.m.Y')); ?></td>
                                        <td data-label="<?php p($isVacationHours ? $l->t('Duration') : $l->t('Days')); ?>"><?php
                                            $rowHours = $absence->getDurationHours();
                                            if ($absence->getType() === 'vacation' && $isVacationHours && $rowHours !== null && (float)$rowHours > 0) {
                                                p((string)round((float)$rowHours, 1) . ' ' . $l->t('h'));
                                            } elseif ($absence->getType() === 'vacation' && $isVacationHours) {
                                                // Missing duration_hours: never invent org×days (BANSS-wrong).
                                                $d = $absence->getDays();
                                                $displayD = $d !== null ? (float)$d : (float)(($_['computedWorkingDays'] ?? [])[$absence->getId()] ?? $absence->calculateWorkingDays());
                                                p((string)round($displayD, 1));
                                            } else {
                                                $d = $absence->getDays();
                                                $displayD = $d !== null ? (float)$d : (float)(($_['computedWorkingDays'] ?? [])[$absence->getId()] ?? $absence->calculateWorkingDays());
                                                $listIsHalf = $absence->getType() === 'vacation'
                                                    && !$isVacationHours
                                                    && abs($displayD - 0.5) < 0.011;
                                                if ($listIsHalf) {
                                                    echo '<span class="absence-days-cell absence-days-cell--half">';
                                                    p($l->t('Half day'));
                                                    echo ' <span class="absence-days-cell__qty" aria-hidden="true">(0.5)</span>';
                                                    echo '</span>';
                                                } else {
                                                    p((string)round($displayD, 1));
                                                }
                                            }
                                        ?></td>
                                        <td class="reason-cell" data-label="<?php p($l->t('Reason')); ?>">
                                            <?php 
                                            $reason = $absence->getReason();
                                            if (!$reason): ?>
                                                <span class="text-muted">-</span>
                                            <?php elseif (strlen($reason) <= 60): ?>
                                                <?php p($reason); ?>
                                            <?php else: ?>
                                                <span class="reason-truncated">
                                                    <span class="reason-truncated__short"><?php p(substr($reason, 0, 60)); ?>&hellip;</span>
                                                    <span class="reason-truncated__full" hidden><?php p($reason); ?></span>
                                                    <button type="button"
                                                            class="btn btn--tertiary btn--sm reason-truncated__toggle"
                                                            aria-expanded="false"
                                                            aria-label="<?php p($l->t('Show full reason')); ?>">
                                                        <?php p($l->t('more')); ?>
                                                    </button>
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                        <td data-label="<?php p($l->t('Status')); ?>">
                                            <span class="badge badge--<?php p(BadgeVariant::forAbsenceStatus((string)$absence->getStatus())); ?>">
                                                <?php 
                                                $statusKey = $absence->getStatus();
                                                $statusLabel = match($statusKey) {
                                                    'approved' => $l->t('Approved'),
                                                    'pending' => $l->t('Awaiting manager approval'),
                                                    'substitute_pending' => $l->t('Awaiting substitute approval'),
                                                    'rejected' => $l->t('Rejected'),
                                                    'substitute_declined' => $l->t('Declined by substitute'),
                                                    default => $l->t(ucfirst(str_replace('_', ' ', $statusKey)))
                                                };
                                                p($statusLabel);
                                                ?>
                                            </span>
                                            <?php if ($absence->getCancelRequestedAt() !== null): ?>
                                                <span class="azc-status-chip" data-status="cancel_requested"><?php p($l->t('Cancellation requested')); ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="actions-cell" data-label="<?php p($l->t('Actions')); ?>">
                                            <div class="azc-table-actions" role="group" aria-label="<?php p($l->t('Actions')); ?>">
                                            <?php if (in_array($absence->getStatus(), ['pending', 'substitute_pending', 'substitute_declined'], true)): ?>
                                                <button type="button" class="btn btn--sm btn--secondary azc-icon-btn btn-icon btn-icon--edit"
                                                        data-absence-id="<?php p($absence->getId()); ?>"
                                                        aria-label="<?php p($l->t('Edit this absence request')); ?>"
                                                        title="<?php p($l->t('Edit')); ?>">
                                                    <?php print_unescaped(IconCatalog::render('edit')); ?>
                                                </button>
                                                <button type="button" class="btn btn--sm btn--danger azc-icon-btn btn-icon btn-icon--cancel"
                                                        data-absence-id="<?php p($absence->getId()); ?>"
                                                        aria-label="<?php p($l->t('Cancel this absence request')); ?>"
                                                        title="<?php p($l->t('Cancel')); ?>">
                                                    <?php print_unescaped(IconCatalog::render('trash')); ?>
                                                </button>
                                            <?php else: ?>
                                                <button type="button" class="btn btn--sm btn--secondary azc-icon-btn btn-icon btn-icon--view"
                                                        data-absence-id="<?php p($absence->getId()); ?>"
                                                        aria-label="<?php p($l->t('View details of this absence')); ?>"
                                                        title="<?php p($l->t('View Details')); ?>">
                                                    <?php print_unescaped(IconCatalog::render('info')); ?>
                                                </button>
                                                <?php
                                                // U-2: approved, not-yet-started absences get the row-level
                                                // cancel affordance too — one visible owner per action.
                                                $rowStart = $absence->getStartDate();
                                                if ($absence->getStatus() === 'approved' && $rowStart !== null && $rowStart > $today): ?>
                                                <button type="button" class="btn btn--sm btn--danger azc-icon-btn btn-icon btn-icon--cancel"
                                                        data-absence-id="<?php p($absence->getId()); ?>"
                                                        data-cancel-approved="1"
                                                        aria-label="<?php p($l->t('Cancel this absence')); ?>"
                                                        title="<?php p($l->t('Cancel')); ?>">
                                                    <?php print_unescaped(IconCatalog::render('trash')); ?>
                                                </button>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="7" class="azc-table-empty">
                                        <div class="azc-empty-state">
                                            <h3 class="azc-empty-state__title"><?php p($l->t('No absences yet')); ?></h3>
                                            <p class="azc-empty-state__text">
                                                <?php p($l->t('You have not requested any absences yet. Use the button below to request vacation, sick leave, or other time off.')); ?>
                                            </p>
                                            <div class="absence-empty-actions">
                                            <button id="btn-request-first-absence"
                                                class="btn btn--primary"
                                                type="button"
                                                aria-label="<?php p($l->t('Request your first absence')); ?>">
                                                <?php p($l->t('Request Time Off')); ?>
                                            </button>
                                            <?php if ($reportSickTodayUrl !== ''): ?>
                                            <a id="btn-report-sick-today-empty"
                                               class="azc-btn azc-btn--secondary"
                                               href="<?php p($reportSickTodayUrl); ?>">
                                                <?php p($l->t('Report sick today')); ?>
                                            </a>
                                            <?php endif; ?>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                    </div>
                <?php
                $azcTablePager = [
                	'id' => 'absences-table-pager',
                	'tableId' => 'absences-table',
                	'label' => $l->t('Absences pagination'),
                	'base' => $absenceListUrl,
                	'filters' => $absencePagerFilters,
                	'allow' => ['start_date', 'end_date', 'type', 'status'],
                	'state' => [
                		'total' => $absencePagerTotal,
                		'page' => $absencePagerPage,
                		'pages' => $absencePagerPages,
                		'perPage' => $absencePagerPerPage,
                		'items' => $absencePagerItems,
                	],
                	'pageParam' => 'page',
                	'sizeParam' => 'per_page',
                	'mode' => 'navigate',
                ];
                include __DIR__ . '/partials/table-pager.php';
                ?>
                </div>
            </section>

            <!-- Stats Cards: Vacation only (sick leave etc. excluded) -->
            <section class="section section--stats vacation-stats" aria-labelledby="stats-title">
                <?php
                // Unit labels computed once at top of template ($isVacationHours, $unitWord, …).
                ?>
                <div class="stats-section-heading">
                    <h2 id="stats-title" class="section__title stats-section-title">
                        <?php
                        $vyLabel = (string)($stats['vacation_year_label'] ?? ($stats['vacation_year'] ?? date('Y')));
                        p($l->t('Vacation balance') . ' ' . $vyLabel);
                        ?>
                        <?php $balanceHelpLabel = $l->t('How this balance is calculated'); ?>
                        <button type="button" id="entitlement-explain"
                                class="stats-balance-help button-vue tooltip tooltip--below"
                                aria-haspopup="dialog" aria-controls="entitlement-explain-dialog"
                                aria-label="<?php p($balanceHelpLabel); ?>"
                                data-tooltip="<?php p($balanceHelpLabel); ?>">
                            <span class="stats-balance-help__mark" aria-hidden="true">?</span>
                        </button>
                    </h2>
                </div>
                <?php if (!empty($stats['vacation_year_error'])) { ?>
                <p class="azc-callout azc-callout--warning" role="status" id="absences-vacation-year-error">
                    <?php p($l->t('Your vacation year uses hire anniversary, but no employment start date is set. Ask your admin to set it under Employees.')); ?>
                </p>
                <?php } ?>
                <p id="stats-desc" class="stats-section-desc visually-hidden">
                    <?php
                    echo $isVacationHours
                        ? $l->t('Remaining vacation hours for this year (annual entitlement plus carryover minus approved vacation). Sick leave and other absences are not deducted.')
                        : $l->t('Remaining vacation days for this year (annual entitlement plus carryover minus approved vacation). Sick leave and other absences are not deducted.');
                    ?>
                </p>
                <?php
                $carryoverExpiresOn = $stats['vacation_carryover_expires_on'] ?? null;
                $carryoverExpiresFmt = '';
                if ($carryoverExpiresOn) {
                    try {
                        $carryoverExpiresFmt = (new \DateTimeImmutable((string)$carryoverExpiresOn))->format('d.m.Y');
                    } catch (\Throwable $e) {
                        $carryoverExpiresFmt = (string)$carryoverExpiresOn;
                    }
                }
                $carryoverLockedAfterDeadline = !empty($stats['vacation_carryover_locked_after_deadline']);
                ?>
                <?php if (!empty($stats)): ?>
                    <?php if ($carryoverLockedAfterDeadline && $carryoverExpiresFmt !== '') { ?>
					<div class="vacation-stats__notice vacation-stats__notice--deadline" role="status" aria-live="polite" id="stats-carryover-deadline-notice">
                        <p class="vacation-stats__notice-text"><?php
                            echo $isVacationHours
                                ? $l->t('Carryover deadline has passed (%1$s). New requests can no longer use last year’s remaining hours. The opening balance above is your HR record; approved vacation already reduced it.', [$carryoverExpiresFmt])
                                : $l->t('Carryover deadline has passed (%1$s). New requests can no longer use last year’s remaining days. The opening balance above is your HR record; approved vacation already reduced it.', [$carryoverExpiresFmt]);
                        ?></p>
                        <p class="vacation-stats__notice-text vacation-stats__notice-text--secondary"><?php
                            echo $isVacationHours
                                ? $l->t('You still have hours left on paper, but they can no longer be booked as carryover—use your regular annual entitlement for new requests.')
                                : $l->t('You still have days left on paper, but they can no longer be booked as carryover—use your regular annual entitlement for new requests.');
                        ?></p>
                    </div>
                    <?php } ?>
                    <div class="stats-grid" role="group" aria-labelledby="stats-title" aria-describedby="stats-desc<?php echo $carryoverLockedAfterDeadline ? ' stats-carryover-deadline-notice' : ''; ?>">
                        <div class="stat-card stat-card--entitlement">
                            <span class="stat-label" id="stat-entitlement-label"><?php p($l->t('Annual entitlement')); ?></span>
                            <span class="stat-value" aria-labelledby="stat-entitlement-label"><?php p((string)round($stats['vacation_annual_entitlement'] ?? 0, 1)); ?></span>
                            <span class="stat-sublabel"><?php p($unitSublabel); ?></span>
                        </div>
                        <div class="stat-card stat-card--carryover-pool<?php echo $carryoverLockedAfterDeadline ? ' stat-card--carryover-locked' : ''; ?>">
                            <span class="stat-label" id="stat-carryover-pool-label"><?php p($l->t('Resturlaub')); ?></span>
                            <span class="stat-value" aria-labelledby="stat-carryover-pool-label"><?php p((string)round((float)($stats['vacation_carryover_remaining'] ?? 0), 1)); ?></span>
                            <span class="stat-sublabel"><?php p($unitSublabel); ?></span>
                            <ul class="stat-card__facts">
                                <li id="stat-carryover-opening"><?php p($l->t('Opening balance at year start: %s', [(string)round((float)($stats['vacation_carryover_days'] ?? 0), 1)])); ?></li>
                                <?php if ($carryoverExpiresFmt !== '') { ?>
                                <li id="stat-carryover-expiry"><?php p($l->t('Expiry date: %s', [$carryoverExpiresFmt])); ?></li>
                                <?php } ?>
                            </ul>
                        </div>
                        <div class="stat-card stat-card--used">
                            <span class="stat-label" id="stat-used-label"><?php p($l->t('Used this year')); ?></span>
                            <span class="stat-value stat-value--secondary" aria-labelledby="stat-used-label"><?php p(AbsenceTypeLabel::formatDaysAmount((float)($stats['vacation_days_used_this_year'] ?? 0))); ?></span>
                            <span class="stat-sublabel"><?php p($unitSublabel); ?></span>
                        </div>
                        <div class="stat-card stat-card--remaining stat-card--hero">
                            <span class="stat-label" id="stat-remaining-label"><?php p($l->t('Remaining')); ?></span>
                            <span class="stat-value stat-value--hero" aria-labelledby="stat-remaining-label"><?php p((string)round($stats['vacation_days_remaining'] ?? 0, 1)); ?></span>
                            <span class="stat-sublabel"><?php p($unitSublabel); ?></span>
                        </div>
                        <div class="stat-card stat-card--pending">
                            <span class="stat-label" id="stat-pending-label"><?php p($l->t('Pending requests')); ?></span>
                            <span class="stat-value stat-value--secondary" aria-labelledby="stat-pending-label"><?php p((string)($stats['pending_requests'] ?? 0)); ?></span>
                            <span class="stat-sublabel"><?php p($l->t('awaiting approval')); ?></span>
                        </div>
                    </div>
                <?php endif; ?>
                <?php /* Special-entitlement accounts render as stat-cards in this grid (absence-entitlements.js). */ ?>
                <div id="se-accounts" class="se-accounts" hidden
                     role="group" aria-label="<?php p($l->t('Additional leave accounts')); ?>"
                     data-url="<?php p($urlGenerator->linkToRoute('arbeitszeitcheck.special_entitlement.index')); ?>">
                    <div id="se-accounts-grid" class="stats-grid"></div>
                    <p id="se-accounts-status" role="status" aria-live="polite" class="form-help"></p>
                </div>
            </section>

        <?php endif; ?>

</div><!-- /.azc-page-stack -->
<?php include __DIR__ . '/common/page-end.php'; ?>

<!--
    Employee-facing entitlement explainer dialog (REQ-UX-04).
    Built as a native <dialog> so focus is trapped, ESC closes,
    and screen readers read the title + content as a modal.
-->
<dialog id="entitlement-explain-dialog" class="entitlement-explain-dialog azc-native-dialog"
        aria-modal="true"
        aria-labelledby="entitlement-explain-title"
        aria-describedby="entitlement-explain-intro">
    <div class="entitlement-explain-dialog__panel">
        <header class="entitlement-explain-dialog__header">
            <h2 id="entitlement-explain-title" class="entitlement-explain-dialog__title">
                <?php p($l->t('How your vacation entitlement is calculated')); ?>
            </h2>
            <button type="button"
                    id="entitlement-explain-dismiss"
                    class="entitlement-explain-dialog__dismiss btn btn--tertiary btn--icon"
                    aria-label="<?php p($l->t('Close')); ?>">
                <span class="entitlement-explain-dialog__dismiss-icon" aria-hidden="true">&times;</span>
            </button>
        </header>
        <p id="entitlement-explain-intro" class="entitlement-explain-dialog__intro">
            <?php p($l->t('Your entitlement is resolved through a precedence chain. The first matching layer wins. Internal IDs, descriptions, and other employees’ policy names are hidden.')); ?>
        </p>
        <div id="entitlement-explain-body" class="entitlement-explain-dialog__body" aria-live="polite" aria-busy="false"></div>
        <div class="entitlement-explain-dialog__actions">
            <button type="button" id="entitlement-explain-retry" class="btn btn--secondary" hidden>
                <?php p($l->t('Try again')); ?>
            </button>
        </div>
    </div>
</dialog>
<script id="entitlement-explainer-bootstrap" type="application/json" nonce="<?php p($_['cspNonce'] ?? ''); ?>"><?php
	echo json_encode([
		'traceUrl' => $entitlementTraceUrl,
		'vacationUnit' => $isVacationHours ? 'hours' : 'days',
		'individualRule' => $l->t('Individual rule'),
		'teamPolicy' => $l->t('Team policy'),
		'workingTimeModel' => $l->t('Working time model'),
		'organisationDefault' => $l->t('Organisation default'),
		'defaultFallback' => $l->t('Default fallback'),
		'applied' => $l->t('Applied'),
		'skipped' => $l->t('Skipped'),
		'partialHistoryHint' => $l->t('(team membership for past dates is best-effort)'),
		'degradedBanner' => $l->t('Your entitlement was resolved with a safety default. Please contact your HR administrator if this looks wrong.'),
		'clampedBanner' => $isVacationHours
			? $l->t('Your computed entitlement was outside the allowed 0–4000 hour range and has been adjusted. Please contact HR if you expected a different value.')
			: $l->t('Your computed entitlement was outside the allowed 0–366 day range and has been adjusted. Please contact HR if you expected a different value.'),
		'summaryTitle' => $l->t('Your annual vacation entitlement'),
		'daysPerYear' => $isVacationHours ? $l->t('hours per year') : $l->t('days per year'),
		'asOfDate' => $l->t('Calculated as of %s', ['%s']),
		'prorationNoteTwelfths' => $isVacationHours
			? $l->t('Reduced for your employment period this year: {prorated} of {full} hours (employed {months} of 12 months).')
			: $l->t('Reduced for your employment period this year: {prorated} of {full} days (employed {months} of 12 months).'),
		'prorationNoteDaily' => $isVacationHours
			? $l->t('Reduced for your employment period this year: {prorated} of {full} hours.')
			: $l->t('Reduced for your employment period this year: {prorated} of {full} days.'),
		'prorationNoteNone' => $l->t('You were not employed during this calendar year, so no vacation is granted for it.'),
		'chainTitle' => $l->t('How the system checked each layer'),
		'layerDeterminedLead' => $l->t('Determined by:'),
		'hintContactHr' => $l->t('If you think the result is wrong, please contact your HR administrator.'),
		'loading' => $l->t('Loading explanation…'),
		'loadError' => $l->t('Could not load explanation. Please try again later.'),
		'closeLabel' => $l->t('Close'),
	], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
?></script>

<?php include __DIR__ . '/common/main-ui-l10n.php'; ?>

<!-- Initialize JavaScript -->
<script nonce="<?php p($_['cspNonce'] ?? ''); ?>">
    window.ArbeitszeitCheck = window.ArbeitszeitCheck || {};
    window.ArbeitszeitCheck.page = 'absences';
    window.ArbeitszeitCheck.mode = <?php echo json_encode($mode, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    window.ArbeitszeitCheck.currentUserId = <?php echo json_encode($currentUserId ?? '', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    window.ArbeitszeitCheck.usersUrl = <?php echo json_encode($usersUrl ?? '', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    window.ArbeitszeitCheck.colleagues = <?php echo json_encode($colleagues, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    window.ArbeitszeitCheck.selectedSubstituteId = <?php echo json_encode(($absence && $absence->getSubstituteUserId()) ? $absence->getSubstituteUserId() : '', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    window.ArbeitszeitCheck.requireSubstituteTypes = <?php echo json_encode($requireSubstituteTypes ?? [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    window.ArbeitszeitCheck.absences = <?php echo json_encode(array_map(function($a) {
        return [
            'id' => $a->getId(),
            'type' => $a->getType(),
            'startDate' => $a->getStartDate()->format('Y-m-d'),
            'endDate' => $a->getEndDate()->format('Y-m-d'),
            'status' => $a->getStatus()
        ];
    }, $absences), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    
    window.ArbeitszeitCheck.l10n = window.ArbeitszeitCheck.l10n || {};
    window.ArbeitszeitCheck.l10n.confirmCancel = <?php echo json_encode($l->t('Are you sure you want to cancel this absence request?'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    window.ArbeitszeitCheck.l10n.confirmCancelAbsenceTitle = <?php echo json_encode($l->t('Cancel absence request'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    window.ArbeitszeitCheck.entitlementExplainer = <?php echo json_encode([
    	'traceUrl' => $entitlementTraceUrl,
    	'vacationUnit' => $isVacationHours ? 'hours' : 'days',
    	'individualRule' => $l->t('Individual rule'),
    	'teamPolicy' => $l->t('Team policy'),
    	'workingTimeModel' => $l->t('Working time model'),
    	'organisationDefault' => $l->t('Organisation default'),
    	'defaultFallback' => $l->t('Default fallback'),
    	'applied' => $l->t('Applied'),
    	'skipped' => $l->t('Skipped'),
    	'partialHistoryHint' => $l->t('(team membership for past dates is best-effort)'),
    	'degradedBanner' => $l->t('Your entitlement was resolved with a safety default. Please contact your HR administrator if this looks wrong.'),
    	'clampedBanner' => $isVacationHours
    		? $l->t('Your computed entitlement was outside the allowed 0–4000 hour range and has been adjusted. Please contact HR if you expected a different value.')
    		: $l->t('Your computed entitlement was outside the allowed 0–366 day range and has been adjusted. Please contact HR if you expected a different value.'),
    	'summaryTitle' => $l->t('Your annual vacation entitlement'),
    	'daysPerYear' => $isVacationHours ? $l->t('hours per year') : $l->t('days per year'),
    	'asOfDate' => $l->t('Calculated as of %s', ['%s']),
    	'prorationNoteTwelfths' => $isVacationHours
    		? $l->t('Reduced for your employment period this year: {prorated} of {full} hours (employed {months} of 12 months).')
    		: $l->t('Reduced for your employment period this year: {prorated} of {full} days (employed {months} of 12 months).'),
    	'prorationNoteDaily' => $isVacationHours
    		? $l->t('Reduced for your employment period this year: {prorated} of {full} hours.')
    		: $l->t('Reduced for your employment period this year: {prorated} of {full} days.'),
    	'prorationNoteNone' => $l->t('You were not employed during this calendar year, so no vacation is granted for it.'),
    	'chainTitle' => $l->t('How the system checked each layer'),
    	'layerDeterminedLead' => $l->t('Determined by:'),
    	'hintContactHr' => $l->t('If you think the result is wrong, please contact your HR administrator.'),
    	'loading' => $l->t('Loading explanation…'),
    	'loadError' => $l->t('Could not load explanation. Please try again later.'),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
    
    window.ArbeitszeitCheck.apiUrl = {
        absences: <?php echo json_encode($urlGenerator->linkToRoute('arbeitszeitcheck.absence.index'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        create: <?php echo json_encode($urlGenerator->linkToRoute('arbeitszeitcheck.absence.store'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        show: <?php echo json_encode(\OCA\ArbeitszeitCheck\Support\RouteUrlTemplate::for($urlGenerator, 'arbeitszeitcheck.absence.show'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        edit: <?php echo json_encode(\OCA\ArbeitszeitCheck\Support\RouteUrlTemplate::for($urlGenerator, 'arbeitszeitcheck.absence.edit'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        update: <?php echo json_encode(\OCA\ArbeitszeitCheck\Support\RouteUrlTemplate::for($urlGenerator, 'arbeitszeitcheck.absence.updatePost'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        delete: <?php echo json_encode(\OCA\ArbeitszeitCheck\Support\RouteUrlTemplate::for($urlGenerator, 'arbeitszeitcheck.absence.delete'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        cancel: <?php echo json_encode(\OCA\ArbeitszeitCheck\Support\RouteUrlTemplate::for($urlGenerator, 'arbeitszeitcheck.absence.cancel'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
    };
    
    // Handle form submission for create/edit
    <?php if ($mode === 'create' || $mode === 'edit'): ?>
    document.addEventListener('DOMContentLoaded', function() {
        const form = document.getElementById('absence-form');
        const startDateInput = document.getElementById('absence-start-date');
        const endDateInput = document.getElementById('absence-end-date');

        /* Ensure calendar pickers attach (global init + form fields that load with the page). */
        (function initAbsenceFormDatepickers() {
            const dp = window.ArbeitszeitCheckDatepicker;
            if (!dp) return;
            if (typeof dp.initInRoot === 'function') {
                dp.initInRoot(form || document);
            } else if (typeof dp.initializeDatepicker === 'function') {
                [startDateInput, endDateInput].forEach(function (el) {
                    if (!el || el.dataset.datepickerInit === '1') return;
                    dp.initializeDatepicker(el, {});
                });
            }
        })();
        const typeSelect = document.getElementById('absence-type');
        const substituteSelect = document.getElementById('absence-substitute');
        const substituteLabel = document.getElementById('absence-substitute-label');
        const substituteRequiredMsg = document.getElementById('absence-substitute-required-msg');
        const requireSubstituteTypes = (window.ArbeitszeitCheck && window.ArbeitszeitCheck.requireSubstituteTypes) || [];
        const currentUserId = (window.ArbeitszeitCheck && window.ArbeitszeitCheck.currentUserId) || '';
        const usersUrl = (window.ArbeitszeitCheck && window.ArbeitszeitCheck.usersUrl) || '';
        const selectedSubstituteId = (window.ArbeitszeitCheck && window.ArbeitszeitCheck.selectedSubstituteId) || '';
        if (substituteSelect) {
            var substituteGroup = document.getElementById('absence-substitute-group');
            var emptyHint = document.getElementById('absence-substitute-empty');
            var errorHint = document.getElementById('absence-substitute-error');
            var statusEl = document.getElementById('absence-substitute-status');
            var loadingText = (window.t && window.t('arbeitszeitcheck', 'Loading team members…')) || 'Loading team members…';
            var errorText = (window.t && window.t('arbeitszeitcheck', 'Could not load team members. Please try again.')) || 'Could not load team members. Please try again.';
            var colleagues = (window.ArbeitszeitCheck && window.ArbeitszeitCheck.colleagues) || [];

            function setSubstituteState(loading, error, empty) {
                if (substituteSelect) {
                    substituteSelect.setAttribute('aria-busy', loading ? 'true' : 'false');
                    substituteSelect.disabled = loading;
                }
                if (statusEl) {
                    statusEl.textContent = loading ? loadingText : '';
                    statusEl.hidden = !loading;
                }
                if (errorHint) {
                    errorHint.textContent = errorText;
                    errorHint.hidden = !error;
                }
                if (emptyHint) emptyHint.hidden = !(empty && !error);
            }

            function fillSubstituteOptions(users) {
                var opts = substituteSelect.querySelectorAll('option:not([value=""])');
                opts.forEach(function(o) { o.remove(); });
                var count = 0;
                (users || []).forEach(function(u) {
                    if (u.userId === currentUserId) return;
                    var opt = document.createElement('option');
                    opt.value = u.userId;
                    opt.textContent = u.displayName || u.display_name || u.userId;
                    if (u.userId === selectedSubstituteId) opt.selected = true;
                    substituteSelect.appendChild(opt);
                    count++;
                });
                if (emptyHint) emptyHint.hidden = count !== 0;
            }

            if (Array.isArray(colleagues) && colleagues.length > 0) {
                setSubstituteState(false, false, false);
                fillSubstituteOptions(colleagues);
            } else if (usersUrl) {
                setSubstituteState(true, false, false);
                var requestToken = (typeof OC !== 'undefined' && OC.requestToken) ? OC.requestToken : (document.querySelector('head') && document.querySelector('head').getAttribute('data-requesttoken')) || '';
                fetch(usersUrl, {
                    headers: { 'requesttoken': requestToken },
                    credentials: 'same-origin'
                })
                    .then(function(r) {
                        if (!r.ok) {
                            setSubstituteState(false, false, true);
                            return null;
                        }
                        return r.json().catch(function() { return null; });
                    })
                    .then(function(data) {
                        setSubstituteState(false, false, false);
                        var users = (data && Array.isArray(data.users)) ? data.users : [];
                        fillSubstituteOptions(users);
                    })
                    .catch(function() {
                        setSubstituteState(false, false, true);
                    });
            } else {
                setSubstituteState(false, false, true);
            }
        }

        function updateSubstituteRequiredState() {
            if (!typeSelect || !substituteSelect || !substituteRequiredMsg) return;
            const type = typeSelect.value || '';
            const required = requireSubstituteTypes.indexOf(type) !== -1;
            substituteSelect.setAttribute('aria-required', required ? 'true' : 'false');
            substituteSelect.required = required;
            const requiredMark = document.getElementById('absence-substitute-required-mark');
            if (requiredMark) {
                requiredMark.hidden = !required;
                requiredMark.setAttribute('aria-hidden', required ? 'false' : 'true');
            }
            if (substituteLabel) {
                substituteLabel.textContent = <?php echo json_encode($l->t('Who will cover for you?'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            }
            substituteRequiredMsg.hidden = true;
        }
        if (typeSelect) {
            typeSelect.addEventListener('change', updateSubstituteRequiredState);
            updateSubstituteRequiredState();
        }

        // Slice A supplements: the block appears only when the chosen type is
        // flagged (progressive disclosure); hidden inputs stay disabled so a
        // flag-off type never submits supplement fields at all.
        function updateSupplementVisibility() {
            var grp = document.getElementById('absence-supplement-group');
            if (!grp) return;
            var map = {};
            try { map = JSON.parse(grp.getAttribute('data-supplements') || '{}'); } catch (e) { map = {}; }
            var flags = map[typeSelect ? (typeSelect.value || '') : ''] || {};
            var tGrp = document.getElementById('absence-transport-group');
            var cGrp = document.getElementById('absence-cost-group');
            var tIn = document.getElementById('absence-transport-mode');
            var cIn = document.getElementById('absence-estimated-cost');
            var wantsT = !!flags.transport;
            var wantsC = !!flags.estimated_cost;
            grp.hidden = !(wantsT || wantsC);
            if (tGrp) tGrp.hidden = !wantsT;
            if (cGrp) cGrp.hidden = !wantsC;
            if (tIn) tIn.disabled = !wantsT;
            if (cIn) cIn.disabled = !wantsC;
        }
        if (typeSelect) {
            typeSelect.addEventListener('change', updateSupplementVisibility);
            updateSupplementVisibility();
        }

        (function initDayFractionField() {
            const group = document.getElementById('absence-day-fraction-group');
            if (!group) {
                return;
            }
            // AC-G11: in a hours-unit org only vacation loses the control —
            // enabled non-vacation types keep it (hours presets are vacation-only).
            const daysMode = group.getAttribute('data-days-mode') === '1';
            const fullRadio = document.getElementById('absence-day-fraction-full');
            const halfRadio = document.getElementById('absence-day-fraction-half');
            const previewEl = document.getElementById('absence-day-fraction-preview');
            const liveEl = document.getElementById('absence-day-fraction-live');
            const errorEl = document.getElementById('absence-day-fraction-error');
            const multiTip = document.getElementById('absence-multi-day-half-tip');
            const startEl = document.getElementById('absence-start-date');
            const endEl = document.getElementById('absence-end-date');
            const typeEl = document.getElementById('absence-type');
            const rangeAnnounce = <?php echo json_encode($l->t('Half day is only for a single day. This request will use full working days.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            const previewHalfVacation = <?php echo json_encode($l->t('This request uses 0.5 vacation day.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            const previewFullVacation = <?php echo json_encode($l->t('This request uses 1 vacation day.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            const previewHalfGeneric = <?php echo json_encode($l->t('This request uses 0.5 day.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            const previewFullGeneric = <?php echo json_encode($l->t('This request uses 1 day.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            const previewHalfCredit = <?php echo json_encode($l->t('This request uses 0.5 day and credits half of the planned working time for that day.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            const previewFullCredit = <?php echo json_encode($l->t('This request uses 1 day and credits the planned working time for that day.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            let enabledTypes = [];
            let creditTypes = [];
            try { enabledTypes = JSON.parse(group.getAttribute('data-enabled-types') || '[]') || []; } catch (e) { enabledTypes = []; }
            try { creditTypes = JSON.parse(group.getAttribute('data-credit-types') || '[]') || []; } catch (e) { creditTypes = []; }
            const disabledHint = document.getElementById('absence-halfday-disabled-hint');
            let halfDayHintEligible = [];
            try { halfDayHintEligible = JSON.parse(disabledHint ? (disabledHint.getAttribute('data-eligible-types') || '[]') : '[]') || []; } catch (e) { halfDayHintEligible = []; }
            let lastAnnounced = '';

            function updateHalfDayDisabledHint() {
                if (!disabledHint) return;
                const t = currentType();
                const eligible = halfDayHintEligible.indexOf(t) !== -1;
                const enabled = enabledTypes.indexOf(t) !== -1;
                const suppressVacationHours = t === 'vacation' && !daysMode;
                disabledHint.hidden = !(eligible && !enabled && !suppressVacationHours);
            }

            function parseDDMMYYYY(s) {
                if (!s || !/^\d{2}\.\d{2}\.\d{4}$/.test(s)) return null;
                const p = s.split('.');
                return p[2] + '-' + p[1] + '-' + p[0];
            }

            function isSingleDay() {
                if (!startEl || !endEl) return false;
                const a = parseDDMMYYYY(String(startEl.value || '').trim());
                const b = parseDDMMYYYY(String(endEl.value || '').trim());
                return !!(a && b && a === b);
            }

            function isMultiDayRange() {
                if (!startEl || !endEl) return false;
                const a = parseDDMMYYYY(String(startEl.value || '').trim());
                const b = parseDDMMYYYY(String(endEl.value || '').trim());
                return !!(a && b && a !== b);
            }

            function currentType() {
                return typeEl ? String(typeEl.value || '') : '';
            }

            function isEligibleType() {
                const t = currentType();
                if (t === '' || enabledTypes.indexOf(t) === -1) {
                    return false;
                }
                return t !== 'vacation' || daysMode;
            }

            function selectedFraction() {
                if (halfRadio && halfRadio.checked) return '0.5';
                return '1';
            }

            function updatePreview() {
                if (!previewEl || group.hidden) {
                    if (previewEl) previewEl.textContent = '';
                    return;
                }
                const isHalf = selectedFraction() === '0.5';
                const t = currentType();
                if (t === 'vacation') {
                    previewEl.textContent = isHalf ? previewHalfVacation : previewFullVacation;
                } else if (creditTypes.indexOf(t) !== -1) {
                    previewEl.textContent = isHalf ? previewHalfCredit : previewFullCredit;
                } else {
                    previewEl.textContent = isHalf ? previewHalfGeneric : previewFullGeneric;
                }
            }

            const slotGroup = document.getElementById('absence-day-slot-group');
            const slotHelp = document.getElementById('absence-day-slot-help');
            const slotAm = document.getElementById('absence-day-slot-am');
            const slotPm = document.getElementById('absence-day-slot-pm');
            const boundaryGroup = document.getElementById('absence-boundary-half-group');
            const startSlotHidden = document.getElementById('absence-start-day-slot');
            const endSlotHidden = document.getElementById('absence-end-day-slot');

            function syncSlotVisibility() {
                const isHalf = halfRadio && halfRadio.checked && isEligibleType() && isSingleDay();
                if (slotGroup) slotGroup.hidden = !isHalf;
                if (slotHelp) slotHelp.hidden = !isHalf;
            }

            function syncBoundaryGroup() {
                if (!boundaryGroup) return;
                const show = isEligibleType() && isMultiDayRange();
                boundaryGroup.hidden = !show;
                if (!show) {
                    const sf = document.getElementById('absence-start-frac-full');
                    const ef = document.getElementById('absence-end-frac-full');
                    if (sf) sf.checked = true;
                    if (ef) ef.checked = true;
                    if (startSlotHidden) startSlotHidden.value = '';
                    if (endSlotHidden) endSlotHidden.value = '';
                }
            }

            function syncBoundarySlot(prefix) {
                const hidden = prefix === 'start' ? startSlotHidden : endSlotHidden;
                if (!hidden) return;
                const sel = document.querySelector('input[name="' + prefix + '_day_fraction"]:checked');
                hidden.value = (sel && sel.getAttribute('data-slot')) || '';
            }

            function syncMultiTip() {
                if (!multiTip) {
                    return;
                }
                // Boundary halves replace the "submit separately" tip.
                multiTip.hidden = true;
            }

            function syncVisibility() {
                const show = isEligibleType() && isSingleDay();
                const wasVisible = !group.hidden;
                group.hidden = !show;
                if (!show) {
                    if (fullRadio) fullRadio.checked = true;
                    if (halfRadio) halfRadio.checked = false;
                    if (wasVisible && liveEl && lastAnnounced !== rangeAnnounce) {
                        liveEl.textContent = rangeAnnounce;
                        lastAnnounced = rangeAnnounce;
                    }
                    if (errorEl) {
                        errorEl.hidden = true;
                        errorEl.textContent = '';
                    }
                    group.removeAttribute('aria-invalid');
                } else {
                    lastAnnounced = '';
                    if (liveEl) liveEl.textContent = '';
                }
                updatePreview();
                syncSlotVisibility();
                syncBoundaryGroup();
                syncMultiTip();
                updateHalfDayDisabledHint();
            }

            if (fullRadio) fullRadio.addEventListener('change', function () { updatePreview(); syncSlotVisibility(); });
            if (halfRadio) halfRadio.addEventListener('change', function () { updatePreview(); syncSlotVisibility(); });
            if (boundaryGroup) {
                boundaryGroup.addEventListener('change', function (ev) {
                    const name = ev.target && ev.target.name;
                    if (name === 'start_day_fraction') syncBoundarySlot('start');
                    if (name === 'end_day_fraction') syncBoundarySlot('end');
                });
                syncBoundarySlot('start');
                syncBoundarySlot('end');
            }
            if (typeEl) typeEl.addEventListener('change', syncVisibility);
            if (startEl) {
                startEl.addEventListener('change', syncVisibility);
                startEl.addEventListener('input', syncVisibility);
            }
            if (endEl) {
                endEl.addEventListener('change', syncVisibility);
                endEl.addEventListener('input', syncVisibility);
            }
            syncVisibility();

            window.ArbeitszeitCheck = window.ArbeitszeitCheck || {};
            window.ArbeitszeitCheck.getAbsenceDayFraction = function () {
                if (group.hidden) return null;
                return selectedFraction();
            };
            window.ArbeitszeitCheck.getAbsenceDayShape = function () {
                const shape = {};
                if (!group.hidden) {
                    shape.day_fraction = selectedFraction();
                    if (slotGroup && !slotGroup.hidden && selectedFraction() === '0.5') {
                        const slot = (slotAm && slotAm.checked) ? 'am' : ((slotPm && slotPm.checked) ? 'pm' : '');
                        if (slot) shape.day_slot = slot;
                    }
                }
                if (boundaryGroup && !boundaryGroup.hidden) {
                    const sf = document.querySelector('input[name="start_day_fraction"]:checked');
                    const ef = document.querySelector('input[name="end_day_fraction"]:checked');
                    if (sf && sf.value === '0.5') {
                        shape.start_day_fraction = '0.5';
                        if (sf.getAttribute('data-slot')) shape.start_day_slot = sf.getAttribute('data-slot');
                    }
                    if (ef && ef.value === '0.5') {
                        shape.end_day_fraction = '0.5';
                        if (ef.getAttribute('data-slot')) shape.end_day_slot = ef.getAttribute('data-slot');
                    }
                }
                return shape;
            };
            window.ArbeitszeitCheck.showDayFractionError = function (msg) {
                if (!errorEl) return;
                errorEl.textContent = msg || '';
                errorEl.hidden = !msg;
                group.setAttribute('aria-invalid', msg ? 'true' : 'false');
                if (msg && fullRadio) fullRadio.focus();
            };
        })();

        (function initDaysConsumptionPreview() {
            const el = document.getElementById('absence-days-consumption');
            const startEl = document.getElementById('absence-start-date');
            const endEl = document.getElementById('absence-end-date');
            const typeEl = document.getElementById('absence-type');
            if (!el || !startEl || !endEl || !typeEl) return;
            const toISO = (v) => {
                const p = /^\d{2}\.\d{2}\.\d{4}$/.test(String(v || '').trim())
                    ? String(v).trim().split('.') : null;
                return p ? p[2] + '-' + p[1] + '-' + p[0] : '';
            };
            // Boundary halves reduce the debit by half a day each — vacation
            // halves are only accepted on full-weight days, so −0.5 per
            // selected boundary is exact (SF-Z2 client-side multiplication).
            const boundaryHalvesSelected = () => {
                const bg = document.getElementById('absence-boundary-half-group');
                if (!bg || bg.hidden) return 0;
                let n = 0;
                const sf = document.querySelector('input[name="start_day_fraction"]:checked');
                const ef = document.querySelector('input[name="end_day_fraction"]:checked');
                if (sf && sf.value === '0.5') n++;
                if (ef && ef.value === '0.5') n++;
                return n;
            };
            let seq = 0, timer = null;
            const hide = () => { el.hidden = true; el.textContent = ''; };
            const run = async () => {
                const startISO = toISO(startEl.value), endISO = toISO(endEl.value);
                if (typeEl.value !== 'vacation' || !startISO || !endISO || startISO === endISO) { hide(); return; }
                const mySeq = ++seq;
                try {
                    const url = <?php echo json_encode($urlGenerator->linkToRoute('arbeitszeitcheck.absence.estimateDays')); ?>
                        + '?start=' + encodeURIComponent(startISO) + '&end=' + encodeURIComponent(endISO);
                    const api = window.AzcApi;
                    const res = api && api.fetch ? await api.fetch(url) : null;
                    if (mySeq !== seq) return;
                    if (res && res.ok && res.data && res.data.success !== false && res.data.days > 0) {
                        const n = Math.max(0, Math.round((res.data.days - boundaryHalvesSelected() * 0.5) * 100) / 100);
                        if (n <= 0) { hide(); return; }
                        const basisSuffix = res.data.basis === 'weekday_schedule'
                            ? ' ' + <?php echo json_encode($l->t('(per work model)')); ?>
                            : ' ' + <?php echo json_encode($l->t('(Mon–Fri)')); ?>;
                        el.textContent = <?php echo json_encode($l->t('This request uses %s vacation days.', ['%s'])); ?>.replace('%s', String(n)) + basisSuffix;
                        el.hidden = false;
                    } else { hide(); }
                } catch (e) { if (mySeq === seq) hide(); }
            };
            const deb = () => { clearTimeout(timer); timer = setTimeout(run, 400); };
            [startEl, endEl].forEach(i => { i.addEventListener('change', deb); i.addEventListener('input', deb); });
            typeEl.addEventListener('change', deb);
            const boundaryGroupEl = document.getElementById('absence-boundary-half-group');
            if (boundaryGroupEl) boundaryGroupEl.addEventListener('change', deb);
            run();
        })();

        (function initVacationHoursField() {
            const hoursGroup = document.getElementById('absence-duration-hours-group');
            const hoursInput = document.getElementById('absence-duration-hours');
            const requireInput = document.getElementById('absence-require-duration-hours');
            const previewEl = document.getElementById('absence-duration-hours-preview');
            if (!hoursGroup || !hoursInput) {
                return;
            }
            const hoursMode = hoursGroup.getAttribute('data-hours-mode') === '1';
            if (!hoursMode) {
                return;
            }
            const orgHoursPerDay = Math.max(0.25, parseFloat(hoursGroup.getAttribute('data-hours-per-day') || '8') || 8);
            let oneDayHours = Math.max(0.25, parseFloat(hoursGroup.getAttribute('data-one-day-hours') || String(orgHoursPerDay)) || orgHoursPerDay);
            let averageDaily = Math.max(0.25, parseFloat(hoursGroup.getAttribute('data-average-daily') || String(oneDayHours)) || oneDayHours);
            let weekdayNets = null;
            try {
                weekdayNets = JSON.parse(hoursGroup.getAttribute('data-weekday-nets') || 'null');
            } catch (e) {
                weekdayNets = null;
            }
            const estimateUrl = hoursGroup.getAttribute('data-estimate-url') || '';
            let userTouchedHours = false;
            let lastAutoFill = null;
            let estimateTimer = null;
            let estimateSeq = 0;
            let estimateAbort = null;

            const DOW_TO_NET = { 1: 'mon', 2: 'tue', 3: 'wed', 4: 'thu', 5: 'fri', 6: 'sat', 0: 'sun' };

            function parseDDMMYYYYLocal(s) {
                if (!s || !/^\d{2}\.\d{2}\.\d{4}$/.test(s)) return null;
                const p = s.split('.');
                return new Date(parseInt(p[2], 10), parseInt(p[1], 10) - 1, parseInt(p[0], 10));
            }

            function toYmd(d) {
                if (!d) return '';
                const y = d.getFullYear();
                const m = String(d.getMonth() + 1).padStart(2, '0');
                const day = String(d.getDate()).padStart(2, '0');
                return y + '-' + m + '-' + day;
            }

            /** Local estimate from weekday nets (holiday-aware on server). */
            function countWeekdays(start, end) {
                if (!start || !end || end < start) {
                    return 0;
                }
                let n = 0;
                const cur = new Date(start.getFullYear(), start.getMonth(), start.getDate());
                const last = new Date(end.getFullYear(), end.getMonth(), end.getDate());
                while (cur <= last) {
                    const dow = cur.getDay();
                    if (dow !== 0 && dow !== 6) {
                        n += 1;
                    }
                    cur.setDate(cur.getDate() + 1);
                }
                return n;
            }

            function netForDate(d) {
                if (!weekdayNets || typeof weekdayNets !== 'object') {
                    return averageDaily;
                }
                const key = DOW_TO_NET[d.getDay()];
                const v = Number(weekdayNets[key]);
                return Number.isFinite(v) && v > 0 ? v : 0;
            }

            function rangeHoursEstimateLocal() {
                const start = parseDDMMYYYYLocal(startDateInput && startDateInput.value);
                const end = parseDDMMYYYYLocal(endDateInput && endDateInput.value);
                if (!start || !end || end < start) {
                    return 0;
                }
                if (weekdayNets && typeof weekdayNets === 'object') {
                    let sum = 0;
                    const cur = new Date(start.getFullYear(), start.getMonth(), start.getDate());
                    const last = new Date(end.getFullYear(), end.getMonth(), end.getDate());
                    while (cur <= last) {
                        sum += netForDate(cur);
                        cur.setDate(cur.getDate() + 1);
                    }
                    if (sum > 0.009) {
                        return Math.round(sum * 100) / 100;
                    }
                    return 0;
                }
                const days = countWeekdays(start, end);
                if (days < 1) {
                    return 0;
                }
                return Math.round(days * averageDaily * 100) / 100;
            }

            function fullDayHoursForStart() {
                const start = parseDDMMYYYYLocal(startDateInput && startDateInput.value);
                if (!start) {
                    return 0;
                }
                if (weekdayNets) {
                    const n = netForDate(start);
                    if (n >= 0.25) {
                        return Math.round(n * 100) / 100;
                    }
                    return 0;
                }
                const dow = start.getDay();
                if (dow === 0 || dow === 6) {
                    return 0;
                }
                return oneDayHours;
            }

            function updatePreview() {
                if (!previewEl) {
                    return;
                }
                const isVacation = typeSelect && typeSelect.value === 'vacation';
                if (!isVacation) {
                    previewEl.hidden = true;
                    previewEl.textContent = '';
                    return;
                }
                const raw = parseFloat(String(hoursInput.value || '').replace(',', '.'));
                if (!isFinite(raw) || raw <= 0) {
                    previewEl.hidden = true;
                    previewEl.textContent = '';
                    return;
                }
                const start = parseDDMMYYYYLocal(startDateInput && startDateInput.value);
                const end = parseDDMMYYYYLocal(endDateInput && endDateInput.value);
                const weekdays = countWeekdays(start, end);
                const factorLabel = weekdayNets
                    ? <?php echo json_encode($l->t('per your work schedule'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
                    : (String(averageDaily) + ' h/day');
                const tpl = <?php echo json_encode(TemplateL10n::translate($l, 'This request: %s hours across about %s weekdays (%s). Public holidays reduce the final debit on the server.'), TemplateL10n::JSON_ENCODE_FLAGS); ?>;
                previewEl.textContent = tpl
                    .replace('%s', String(raw))
                    .replace('%s', String(weekdays || 1))
                    .replace('%s', factorLabel);
                previewEl.hidden = false;
            }

            function applyEstimate(estimate) {
                const current = String(hoursInput.value || '').trim();
                const matchesLastAuto = lastAutoFill !== null && current === String(lastAutoFill);
                if (!userTouchedHours || current === '' || matchesLastAuto || current === String(oneDayHours) || current === String(orgHoursPerDay)) {
                    hoursInput.value = String(estimate);
                    lastAutoFill = estimate;
                    userTouchedHours = false;
                }
                updatePreview();
            }

            function applyAutoRangeIfNeeded() {
                const isVacation = typeSelect && typeSelect.value === 'vacation';
                if (!isVacation) {
                    return;
                }
                const localEstimate = rangeHoursEstimateLocal();
                applyEstimate(localEstimate);
                oneDayHours = fullDayHoursForStart();

                if (!estimateUrl || !startDateInput || !endDateInput) {
                    return;
                }
                const start = parseDDMMYYYYLocal(startDateInput.value);
                const end = parseDDMMYYYYLocal(endDateInput.value);
                if (!start || !end) {
                    return;
                }
                if (estimateTimer) {
                    clearTimeout(estimateTimer);
                }
                estimateTimer = setTimeout(function () {
                    if (estimateAbort) {
                        try { estimateAbort.abort(); } catch (e) { /* ignore */ }
                    }
                    const seq = ++estimateSeq;
                    const controller = (typeof AbortController !== 'undefined') ? new AbortController() : null;
                    estimateAbort = controller;
                    const qs = 'start_date=' + encodeURIComponent(toYmd(start))
                        + '&end_date=' + encodeURIComponent(toYmd(end));
                    const token = (window.ArbeitszeitCheck && window.ArbeitszeitCheck.getRequestToken && window.ArbeitszeitCheck.getRequestToken())
                        || (typeof OC !== 'undefined' && OC.requestToken) || '';
                    fetch(estimateUrl + (estimateUrl.indexOf('?') >= 0 ? '&' : '?') + qs, {
                        credentials: 'same-origin',
                        headers: token ? { requesttoken: token } : {},
                        signal: controller ? controller.signal : undefined
                    }).then(function (r) { return r.json(); }).then(function (j) {
                        if (seq !== estimateSeq) {
                            return;
                        }
                        if (!j || !j.success || !isFinite(j.hours) || j.hours < 0) {
                            return;
                        }
                        if (j.one_day_hours && isFinite(j.one_day_hours)) {
                            oneDayHours = Math.max(0.25, Number(j.one_day_hours));
                        }
                        if (j.average_daily && isFinite(j.average_daily)) {
                            averageDaily = Math.max(0.25, Number(j.average_daily));
                        }
                        if (j.weekday_nets && typeof j.weekday_nets === 'object') {
                            weekdayNets = j.weekday_nets;
                        }
                        applyEstimate(Math.round(Number(j.hours) * 100) / 100);
                    }).catch(function () { /* keep local estimate / abort */ });
                }, 200);
            }

            function syncHoursVisibility() {
                const isVacation = typeSelect && typeSelect.value === 'vacation';
                hoursGroup.hidden = !isVacation;
                hoursInput.disabled = !isVacation;
                if (requireInput) {
                    requireInput.disabled = !isVacation;
                }
                if (isVacation) {
                    hoursInput.setAttribute('required', 'required');
                    hoursInput.setAttribute('aria-required', 'true');
                    applyAutoRangeIfNeeded();
                } else {
                    hoursInput.removeAttribute('required');
                    hoursInput.setAttribute('aria-required', 'false');
                    hoursInput.value = '';
                    userTouchedHours = false;
                    lastAutoFill = null;
                    updatePreview();
                }
            }

            hoursInput.addEventListener('input', function () {
                userTouchedHours = true;
                updatePreview();
            });

            hoursGroup.querySelectorAll('.absence-hours-preset').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    let h = parseFloat(btn.getAttribute('data-hours') || '');
                    if (btn.hasAttribute('data-hours-half')) {
                        h = Math.round((fullDayHoursForStart() / 2) * 100) / 100;
                        userTouchedHours = true;
                    } else if (btn.hasAttribute('data-hours-full')) {
                        h = fullDayHoursForStart();
                        userTouchedHours = true;
                    } else if (btn.hasAttribute('data-hours-range')) {
                        h = rangeHoursEstimateLocal();
                        userTouchedHours = false;
                        lastAutoFill = h;
                        applyAutoRangeIfNeeded();
                    } else {
                        userTouchedHours = true;
                    }
                    if (!isFinite(h) || h <= 0) {
                        return;
                    }
                    hoursInput.value = String(h);
                    hoursInput.dispatchEvent(new Event('input', { bubbles: true }));
                    updatePreview();
                    hoursInput.focus();
                });
            });

            if (typeSelect) {
                typeSelect.addEventListener('change', syncHoursVisibility);
            }

            if (startDateInput) {
                startDateInput.addEventListener('change', applyAutoRangeIfNeeded);
                startDateInput.addEventListener('blur', applyAutoRangeIfNeeded);
            }
            if (endDateInput) {
                endDateInput.addEventListener('change', applyAutoRangeIfNeeded);
                endDateInput.addEventListener('blur', applyAutoRangeIfNeeded);
            }
            syncHoursVisibility();
        })();

        // Hour mode (SPEC optional-workforce §9.2): policy-enabled types
        // switch the form to single-day + integer minutes. Deliberately
        // independent of the vacation-hours feature — the previous wiring
        // lived inside initVacationHoursField's hours-mode early return,
        // which left the control permanently dead for orgs that enable
        // hourly absence types without vacation hours.
        (function initHourlyModeField() {
            const hourGroup = document.getElementById('absence-hour-mode-group');
            const minutesInput = document.getElementById('absence-duration-minutes');
            const modeInput = document.getElementById('absence-duration-mode');
            const enabledHourly = hourGroup
                ? String(hourGroup.dataset.hourlyTypes || '').split(',').filter(Boolean)
                : [];

            function syncHourMode() {
                if (!hourGroup || !minutesInput || !modeInput) {
                    return;
                }
                const type = typeSelect ? typeSelect.value : '';
                const on = enabledHourly.indexOf(type) !== -1;
                hourGroup.hidden = !on;
                minutesInput.disabled = !on;
                modeInput.disabled = !on;
                if (on && endDateInput && startDateInput && startDateInput.value !== '') {
                    endDateInput.value = startDateInput.value;
                }
            }
            if (typeSelect) {
                typeSelect.addEventListener('change', syncHourMode);
            }
            if (startDateInput) {
                startDateInput.addEventListener('change', function () {
                    if (hourGroup && !hourGroup.hidden && endDateInput) {
                        endDateInput.value = startDateInput.value;
                    }
                });
            }
            syncHourMode();
        })();

        // Validate end date is not before start date
        function parseDDMMYYYY(s) {
            if (!s || !/^\d{2}\.\d{2}\.\d{4}$/.test(s)) return null;
            const p = s.split('.');
            return new Date(parseInt(p[2],10), parseInt(p[1],10)-1, parseInt(p[0],10));
        }
        function validateDates() {
            if (startDateInput.value && endDateInput.value) {
                const start = parseDDMMYYYY(startDateInput.value);
                const end = parseDDMMYYYY(endDateInput.value);
                if (start && end && end < start) {
                    endDateInput.setCustomValidity('<?php echo addslashes($l->t('End date cannot be before start date')); ?>');
                    return false;
                } else {
                    endDateInput.setCustomValidity('');
                }
            }
            return true;
        }

        /* Past-date awareness for the request form.
         *
         * When both dates have been entered AND the end date lies strictly
         * before today (in the user's local timezone, matching the visible
         * datepicker), we surface a clearly worded "historical entry" hint
         * and adjust adjacent affordances (substitute selection is meaningless
         * for past dates). The hint exists in the markup with aria-live so
         * the layout never jumps and screen readers announce the change.
         */
        const historicalHint = document.getElementById('absence-historical-hint');
        const historicalAutoText = document.getElementById('absence-historical-hint-auto-text');
        const historicalDefaultText = document.getElementById('absence-historical-hint-default-text');
        const substituteGroupEl = document.getElementById('absence-substitute-group');
        const substituteSelectEl = document.getElementById('absence-substitute');
        const substituteHelpEl = document.getElementById('absence-substitute-help');
        const substitutePastWarningEl = document.getElementById('absence-substitute-past-warning');
        const employeeHasAssignableManagerForJs = <?php echo $employeeHasAssignableManager ? 'true' : 'false'; ?>;
        const useAppTeamsForJs = <?php echo $useAppTeams ? 'true' : 'false'; ?>;
        const willAutoApprovePastEntry = useAppTeamsForJs && !employeeHasAssignableManagerForJs;
        const substituteHelpDefaultText = substituteHelpEl ? substituteHelpEl.textContent : '';
        const substituteHelpHistoricalText = (window.t && window.t('arbeitszeitcheck', 'Substitute selection is disabled for past dates – the workflow only applies to upcoming absences.')) || 'Substitute selection is disabled for past dates – the workflow only applies to upcoming absences.';

        function updateHistoricalState() {
            if (!historicalHint || !startDateInput || !endDateInput) return;
            const end = parseDDMMYYYY(endDateInput.value);
            if (!end) {
                historicalHint.hidden = true;
                if (substituteGroupEl) {
                    substituteGroupEl.classList.remove('absence-form-fieldset--disabled');
                }
                if (substituteSelectEl) {
                    substituteSelectEl.disabled = false;
                    substituteSelectEl.removeAttribute('aria-disabled');
                }
                if (substituteHelpEl) substituteHelpEl.textContent = substituteHelpDefaultText;
                if (substitutePastWarningEl) substitutePastWarningEl.hidden = true;
                return;
            }
            const today = new Date();
            today.setHours(0, 0, 0, 0);
            const isPast = end < today;
            historicalHint.hidden = !isPast;
            if (historicalAutoText && historicalDefaultText) {
                historicalAutoText.hidden = !(isPast && willAutoApprovePastEntry);
                historicalDefaultText.hidden = !(isPast && !willAutoApprovePastEntry);
            }
            /* For past dates, the substitute workflow is not meaningful – nobody
             * can cover a shift that already happened. Disable the select (a
             * disabled field is not submitted) and explain it in form-help so
             * the user is not confused. When a substitute was picked before the
             * dates went retroactive, keep the choice visible and show an inline
             * warning — the waived mandate must be announced, not silently
             * dropped (FM-05). The required flag is also dropped so type-based
             * requirements do not block historical submission. */
            if (substituteSelectEl) {
                if (isPast) {
                    substituteSelectEl.disabled = true;
                    substituteSelectEl.setAttribute('aria-disabled', 'true');
                    substituteSelectEl.required = false;
                    substituteSelectEl.setAttribute('aria-required', 'false');
                } else {
                    substituteSelectEl.disabled = false;
                    substituteSelectEl.removeAttribute('aria-disabled');
                    if (typeof updateSubstituteRequiredState === 'function') {
                        updateSubstituteRequiredState();
                    }
                }
            }
            if (substitutePastWarningEl) {
                substitutePastWarningEl.hidden = !(isPast && substituteSelectEl && substituteSelectEl.value !== '');
            }
            if (substituteGroupEl) {
                substituteGroupEl.classList.toggle('absence-form-fieldset--disabled', isPast);
            }
            if (substituteHelpEl) {
                substituteHelpEl.textContent = isPast ? substituteHelpHistoricalText : substituteHelpDefaultText;
            }
        }

        if (startDateInput) {
            startDateInput.addEventListener('change', function() {
                if (!endDateInput.value && startDateInput.value && /^\d{2}\.\d{2}\.\d{4}$/.test(startDateInput.value)) {
                    endDateInput.value = startDateInput.value;
                    endDateInput.dispatchEvent(new Event('change', { bubbles: true }));
                } else if (endDateInput.value) {
                    validateDates();
                }
                updateHistoricalState();
            });
        }

        if (endDateInput) {
            endDateInput.addEventListener('change', function() {
                if (!startDateInput.value && endDateInput.value && /^\d{2}\.\d{2}\.\d{4}$/.test(endDateInput.value)) {
                    startDateInput.value = endDateInput.value;
                    startDateInput.dispatchEvent(new Event('change', { bubbles: true }));
                }
                validateDates();
                updateHistoricalState();
            });
        }

        /* Run once on load so prefilled values (e.g. coming from the calendar
         * "Request absence for this day" link with a past date) immediately
         * show the historical hint. */
        updateHistoricalState();
        
        function hideFormError() {
            var errEl = document.getElementById('absence-form-error');
            if (errEl) { errEl.hidden = true; }
        }
        function showFormError(message) {
            var errEl = document.getElementById('absence-form-error');
            var errText = document.getElementById('absence-form-error-text');
            if (errText && message) { errText.textContent = message; }
            if (errEl) {
                errEl.hidden = false;
                /* Make the callout focusable so we can move keyboard focus to it
                 * (WCAG 2.1 SC 3.3.1: errors must be programmatically associated
                 * with the field that triggered them; for cross-field errors a
                 * focused alert region is the recommended fallback). */
                if (!errEl.hasAttribute('tabindex')) {
                    errEl.setAttribute('tabindex', '-1');
                }
                try { errEl.focus({ preventScroll: false }); } catch (e) { errEl.focus(); }
                if (errEl.scrollIntoView) {
                    errEl.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }
            }
        }
        if (typeSelect) typeSelect.addEventListener('change', hideFormError);
        if (startDateInput) startDateInput.addEventListener('input', hideFormError);
        if (endDateInput) endDateInput.addEventListener('input', hideFormError);

        /* When the page boots and a server-rendered error is already visible
         * (e.g. coming back from a failed no-JS POST via ?error=…), move focus
         * there so keyboard / screen-reader users land on the explanation. */
        (function() {
            var errEl = document.getElementById('absence-form-error');
            if (errEl && !errEl.hidden) {
                if (!errEl.hasAttribute('tabindex')) {
                    errEl.setAttribute('tabindex', '-1');
                }
                try { errEl.focus({ preventScroll: false }); } catch (e) { errEl.focus(); }
            }
        })();

        if (form) {
            form.addEventListener('submit', function(e) {
                e.preventDefault();
                hideFormError();
                if (!validateDates()) {
                    return;
                }
                var type = typeSelect ? typeSelect.value : '';
                /* For historical entries (end date strictly before today) we do
                 * not enforce the substitute requirement, because Vertretung is
                 * meaningless once the day is over. The same rule applies on
                 * the backend (createAbsence / createApprovedAbsenceForEmployeeByManager). */
                var subSubmitEnd = parseDDMMYYYY(endDateInput ? endDateInput.value : '');
                var subSubmitToday = new Date();
                subSubmitToday.setHours(0, 0, 0, 0);
                var subSubmitIsPast = subSubmitEnd ? (subSubmitEnd < subSubmitToday) : false;
                var subRequired = !subSubmitIsPast && (requireSubstituteTypes.indexOf(type) !== -1);
                if (subRequired && substituteSelect && (!substituteSelect.value || substituteSelect.value === '')) {
                    if (substituteRequiredMsg) substituteRequiredMsg.hidden = false;
                    substituteSelect.setAttribute('aria-invalid', 'true');
                    substituteSelect.focus();
                    return;
                }
                if (substituteSelect) substituteSelect.setAttribute('aria-invalid', 'false');
                if (substituteRequiredMsg) substituteRequiredMsg.hidden = true;
                
                const formData = new FormData(form);
                const dp = window.ArbeitszeitCheckDatepicker;
                const toISO = dp ? dp.convertEuropeanToISO : function(s) { return s; };
                const startDate = toISO(formData.get('start_date') || '');
                const endDate = toISO(formData.get('end_date') || '');
                const reason = formData.get('reason') || '';

                const url = <?php echo $mode === 'create'
                    ? json_encode($urlGenerator->linkToRoute('arbeitszeitcheck.absence.store'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
                    : json_encode($urlGenerator->linkToRoute('arbeitszeitcheck.absence.updatePost', ['id' => $absence->getId()]), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                ?>;
                const listUrl = <?php echo json_encode($urlGenerator->linkToRoute('arbeitszeitcheck.page.absences'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
                const isCreate = <?php echo $mode === 'create' ? 'true' : 'false'; ?>;

                const submitBtn = form.querySelector('button[type="submit"]');
                const originalText = submitBtn ? submitBtn.textContent : '';
                if (submitBtn) {
                    submitBtn.disabled = true;
                    submitBtn.textContent = (window.t && window.t('arbeitszeitcheck', 'Submitting...')) || 'Submitting...';
                }

                // Submit as form-urlencoded so backend returns redirect (303), never JSON – user never sees raw JSON
                const body = new URLSearchParams();
                body.set('type', formData.get('type') || '');
                body.set('start_date', startDate);
                body.set('end_date', endDate);
                if (reason) body.set('reason', reason);
                body.set('substitute_user_id', substituteSelect ? substituteSelect.value : '');
                const durationHoursEl = document.getElementById('absence-duration-hours');
                const requireHoursEl = document.getElementById('absence-require-duration-hours');
                if (durationHoursEl && !durationHoursEl.disabled && durationHoursEl.value !== '') {
                    body.set('duration_hours', String(durationHoursEl.value).replace(',', '.'));
                }
                if (requireHoursEl && !requireHoursEl.disabled) {
                    body.set('require_duration_hours', '1');
                    // Web may fill from working days if the hours field is empty (backup path).
                    body.set('server_may_fill_hours', '1');
                }
                if (window.ArbeitszeitCheck && typeof window.ArbeitszeitCheck.getAbsenceDayShape === 'function') {
                    const dayShape = window.ArbeitszeitCheck.getAbsenceDayShape();
                    if (dayShape.day_fraction === '0.5' || dayShape.day_fraction === '1') {
                        body.set('day_fraction', dayShape.day_fraction);
                    }
                    ['day_slot', 'start_day_fraction', 'start_day_slot', 'end_day_fraction', 'end_day_slot'].forEach(function (k) {
                        if (dayShape[k] !== undefined && dayShape[k] !== '') body.set(k, dayShape[k]);
                    });
                }
                const submittedDayFraction = body.get('day_fraction')
                    || ((body.get('start_day_fraction') === '0.5' || body.get('end_day_fraction') === '0.5') ? '0.5' : null);
                /* Slice A supplements: the explicit whitelist below is the same
                 * gate as updateSupplementVisibility — fields are only enabled
                 * (and thus collected) when the org policy flags this type. */
                var suppTransportEl = document.getElementById('absence-transport-mode');
                var suppCostEl = document.getElementById('absence-estimated-cost');
                if (suppTransportEl && !suppTransportEl.disabled && suppTransportEl.value !== '') {
                    body.set('transport_mode', suppTransportEl.value);
                }
                if (suppCostEl && !suppCostEl.disabled && suppCostEl.value !== '') {
                    body.set('estimated_cost', suppCostEl.value);
                }
                const requestToken = (window.ArbeitszeitCheck && window.ArbeitszeitCheck.getRequestToken && window.ArbeitszeitCheck.getRequestToken()) || (typeof OC !== 'undefined' && OC.requestToken) || '';
                if (requestToken) body.set('requesttoken', requestToken);

                // Hour mode (SPEC optional-workforce §9.2): the server only
                // accepts duration_mode/duration_minutes under the
                // X-AZC-Absence-Contract: 2 handshake — attach both together,
                // exactly like the companion client does.
                const durationModeEl = document.getElementById('absence-duration-mode');
                const durationMinutesEl = document.getElementById('absence-duration-minutes');
                const headers = { 'Content-Type': 'application/x-www-form-urlencoded', 'requesttoken': requestToken };
                if (durationModeEl && !durationModeEl.disabled && durationMinutesEl && !durationMinutesEl.disabled) {
                    body.set('duration_mode', durationModeEl.value || 'hours');
                    body.set('duration_minutes', String(durationMinutesEl.value || ''));
                    headers['X-AZC-Absence-Contract'] = '2';
                }

                fetch(url, {
                    method: 'POST',
                    headers: headers,
                    body: body.toString(),
                    redirect: 'follow',
                    credentials: 'same-origin'
                })
                    .then(function(response) {
                        if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = originalText; }
                        if (response.redirected || response.ok) {
                            const submittedType = String(formData.get('type') || '');
                            const successMsg = isCreate
                                ? (submittedDayFraction === '0.5'
                                    ? (submittedType === 'vacation'
                                        ? ((window.t && window.t('arbeitszeitcheck', 'Half-day vacation request submitted successfully')) || 'Half-day vacation request submitted successfully')
                                        : ((window.t && window.t('arbeitszeitcheck', 'Half-day absence request submitted successfully')) || 'Half-day absence request submitted successfully'))
                                    : ((window.t && window.t('arbeitszeitcheck', 'Absence request submitted successfully')) || 'Absence request submitted successfully'))
                                : ((window.t && window.t('arbeitszeitcheck', 'Absence request updated')) || 'Absence request updated');
                            if (window.AzcMessaging && typeof window.AzcMessaging.showSuccess === 'function') {
                                window.AzcMessaging.showSuccess(successMsg);
                            } else if (window.OC && window.OC.Notification && window.OC.Notification.showTemporary) {
                                window.OC.Notification.showTemporary(successMsg, { type: 'success' });
                            } else {
                                const live = document.getElementById('azc-live-region');
                                if (live) { live.textContent = successMsg; }
                            }
                            window.location.href = response.redirected ? response.url : listUrl;
                            return;
                        }
                        return response.text().then(function(text) {
                            let errMsg = (window.t && window.t('arbeitszeitcheck', 'Failed to submit absence request')) || 'Failed to submit absence request';
                            let errCode = '';
                            try {
                                const j = JSON.parse(text);
                                if (j && typeof j.error === 'string' && j.error) errMsg = j.error;
                                if (j && (j.code || j.error_code)) errCode = String(j.code || j.error_code);
                            } catch (e) { /* ignore */ }
                            if ((errCode.indexOf('VAC_HALF_DAY_') === 0 || errCode.indexOf('HALF_DAY_') === 0) && window.ArbeitszeitCheck && typeof window.ArbeitszeitCheck.showDayFractionError === 'function') {
                                window.ArbeitszeitCheck.showDayFractionError(errMsg);
                                if (errCode === 'HALF_DAY_TYPE_NOT_ENABLED') {
                                    const typeField = document.getElementById('absence-type');
                                    if (typeField) {
                                        typeField.setAttribute('aria-invalid', 'true');
                                        typeField.focus();
                                    }
                                }
                            }
                            showFormError(errMsg);
                            if (window.AzcMessaging && typeof window.AzcMessaging.showError === 'function') {
                                window.AzcMessaging.showError(errMsg);
                            } else if (window.OC && window.OC.Notification && window.OC.Notification.showTemporary) {
                                window.OC.Notification.showTemporary(errMsg, { type: 'error', timeout: 8000 });
                            } else {
                                const alertRegion = document.getElementById('azc-alert-region');
                                if (alertRegion) { alertRegion.textContent = errMsg; }
                            }
                        });
                    })
                    .catch(function(err) {
                        if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = originalText; }
                        const errMsg = (err && err.message) || (window.t && window.t('arbeitszeitcheck', 'Failed to submit absence request')) || 'Failed to submit absence request';
                        showFormError(errMsg);
                        if (window.AzcMessaging && typeof window.AzcMessaging.showError === 'function') {
                            window.AzcMessaging.showError(errMsg);
                        } else if (window.OC && window.OC.Notification && window.OC.Notification.showTemporary) {
                            window.OC.Notification.showTemporary(errMsg, { type: 'error', timeout: 8000 });
                        } else {
                            const alertRegion = document.getElementById('azc-alert-region');
                            if (alertRegion) { alertRegion.textContent = errMsg; }
                        }
                    });
            });
        }
    });
    <?php endif; ?>

    // ===== REASON EXPAND/COLLAPSE =====
    document.querySelectorAll('.reason-truncated__toggle').forEach(function(btn) {
        btn.addEventListener('click', function() {
            const container = btn.closest('.reason-truncated');
            if (!container) return;
            const short = container.querySelector('.reason-truncated__short');
            const full  = container.querySelector('.reason-truncated__full');
            const expanded = btn.getAttribute('aria-expanded') === 'true';
            btn.setAttribute('aria-expanded', expanded ? 'false' : 'true');
            if (short) short.hidden = !expanded;
            if (full)  full.hidden  =  expanded;
            btn.textContent = expanded
                ? (window.t ? window.t('arbeitszeitcheck', 'more') : 'more')
                : (window.t ? window.t('arbeitszeitcheck', 'less') : 'less');
            btn.setAttribute('aria-label', expanded
                ? (window.t ? window.t('arbeitszeitcheck', 'Show full reason') : 'Show full reason')
                : (window.t ? window.t('arbeitszeitcheck', 'Show less') : 'Show less'));
        });
    });

    // ===== ACCESSIBLE CONFIRM DIALOGS =====
    // Replace native confirm() on any .js-confirm-submit button.
    // Uses ArbeitszeitCheckComponents.showConfirmDialog which returns a Promise.
    document.querySelectorAll('.js-confirm-submit').forEach(function(btn) {
        btn.addEventListener('click', async function(e) {
            e.preventDefault();
            const form = btn.closest('form');
            if (!form) return;

            const comp = window.AzcComponents || window.ArbeitszeitCheckComponents;
            const confirmFn = comp && (
                typeof comp.confirmDialog === 'function'
                    ? comp.confirmDialog
                    : typeof comp.showConfirmDialog === 'function'
                        ? comp.showConfirmDialog
                        : null
            );
            if (!confirmFn) {
                return;
            }

            const confirmed = await confirmFn.call(comp, {
                title:        btn.dataset.confirmTitle   || '',
                message:      btn.dataset.confirmMessage || '',
                variant:      btn.dataset.confirmVariant || 'info',
                confirmLabel: btn.dataset.confirmLabel   || undefined,
            });

            if (confirmed) {
                form.submit();
            }
        });
    });

</script>
