<?php

declare(strict_types=1);

use OCA\ArbeitszeitCheck\Service\IconCatalog;

/** @var \OCP\IL10N $l */
/** @var \OCP\IURLGenerator $urlGenerator */
$tpEnabled = !empty($_['teamPlanningEnabled']);
$tpAccess = !empty($_['teamPlanningAccess']);
$tpDismissedHints = is_array($_['dismissedHints'] ?? null) ? $_['dismissedHints'] : [];
$tpCoachDismissed = in_array('team-planning-teacher', $tpDismissedHints, true);
?>

<?php include __DIR__ . '/common/page-start.php'; ?>

<div class="azc-page-stack azc-team-planning"
	id="tp-root"
	data-enabled="<?php p($tpAccess ? '1' : '0'); ?>"
	data-api-url="<?php p($_['teamPlanningApi'] ?? ''); ?>">

	<?php if (!$tpEnabled): ?>
	<div class="azc-callout azc-callout--info" role="status">
		<div class="azc-callout__body">
			<p class="azc-callout__title"><?php p($l->t('Team planning is not enabled')); ?></p>
			<p class="azc-callout__text"><?php p($l->t('Your organisation has not activated the team absence planning view. An administrator can turn it on in the app settings.')); ?></p>
		</div>
	</div>
	<?php elseif (!$tpAccess): ?>
	<div class="azc-callout azc-callout--info" role="status">
		<div class="azc-callout__body">
			<p class="azc-callout__title"><?php p($l->t('No team visible')); ?></p>
			<p class="azc-callout__text"><?php p($l->t('You are not part of a shared planning group, so there is no team calendar to show for you.')); ?></p>
		</div>
	</div>
	<?php else: ?>

	<script type="application/json" id="azc-dismissed-hints-data"><?php print_unescaped(json_encode(array_values($tpDismissedHints), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)); ?></script>

	<div class="azc-hint" data-hint="team-planning-teacher">
		<div class="azc-callout azc-callout--neutral azc-hint__body" id="team-planning-teacher" role="note" aria-labelledby="team-planning-teacher-title"<?php echo $tpCoachDismissed ? ' hidden' : ''; ?>>
			<div class="azc-hint__header">
				<span class="azc-hint__icon" aria-hidden="true"><?php print_unescaped(IconCatalog::render('lightbulb')); ?></span>
				<p class="azc-callout__title azc-hint__title" id="team-planning-teacher-title"><?php p($l->t('How it works')); ?></p>
				<button type="button"
					class="azc-hint__dismiss"
					data-hint-dismiss="team-planning-teacher"
					aria-expanded="<?php echo $tpCoachDismissed ? 'false' : 'true'; ?>"
					aria-controls="team-planning-teacher"
					aria-label="<?php p($l->t('Hide this help text permanently')); ?>">
					<?php print_unescaped(IconCatalog::render('x', 'azc-hint__dismiss-icon')); ?>
				</button>
			</div>
			<p class="azc-callout__text"><?php p($l->t('See approved absences, open requests and vacation wishes side by side — so you can plan time off without colliding with your colleagues.')); ?></p>
		</div>
		<button type="button"
			class="azc-hint__show azc-btn azc-btn--tertiary azc-btn--small"
			data-hint-show="team-planning-teacher"
			aria-expanded="<?php echo $tpCoachDismissed ? 'true' : 'false'; ?>"
			aria-controls="team-planning-teacher"
			<?php echo $tpCoachDismissed ? '' : 'hidden'; ?>>
			<?php p($l->t('Show hint')); ?>
		</button>
	</div>

	<section class="azc-card" aria-labelledby="tp-grid-title">
		<header class="azc-card__header">
			<div class="azc-card__header-text">
				<h3 id="tp-grid-title" class="azc-card__title"><?php p($l->t('Team calendar')); ?></h3>
			</div>
			<div class="azc-card__header-actions tp-month-nav">
				<button type="button" id="tp-prev-month" class="azc-btn azc-btn--tertiary azc-btn--small" aria-label="<?php p($l->t('Previous month')); ?>">
					<?php print_unescaped(IconCatalog::render('chevron-left')); ?>
				</button>
				<span id="tp-month-label" class="tp-month-nav__label" aria-live="polite"></span>
				<button type="button" id="tp-next-month" class="azc-btn azc-btn--tertiary azc-btn--small" aria-label="<?php p($l->t('Next month')); ?>">
					<?php print_unescaped(IconCatalog::render('chevron-right')); ?>
				</button>
			</div>
		</header>

		<div class="azc-filter-panel__body tp-filters">
			<form class="azc-filter-panel__form" id="tp-filter-form" novalidate>
				<div class="azc-filter-grid" role="group" aria-label="<?php p($l->t('Filter options')); ?>">
					<div class="azc-filter-field" id="tp-filter-person-field">
						<label for="tp-filter-person" class="azc-filter-field__label"><?php p($l->t('Person')); ?></label>
						<div class="azc-filter-field__control">
							<input type="search" id="tp-filter-person" class="azc-input" autocomplete="off"
								placeholder="<?php p($l->t('All people')); ?>">
						</div>
					</div>
					<div class="azc-filter-field">
						<label for="tp-filter-status" class="azc-filter-field__label"><?php p($l->t('Status')); ?></label>
						<div class="azc-filter-field__control">
							<select id="tp-filter-status" class="azc-input">
								<option value=""><?php p($l->t('All statuses')); ?></option>
								<option value="approved"><?php p($l->t('Approved')); ?></option>
								<option value="pending"><?php p($l->t('Requested')); ?></option>
								<option value="planned"><?php p($l->t('Vacation wishes')); ?></option>
							</select>
						</div>
					</div>
					<div class="azc-filter-field">
						<label for="tp-filter-type" class="azc-filter-field__label"><?php p($l->t('Type')); ?></label>
						<div class="azc-filter-field__control">
							<select id="tp-filter-type" class="azc-input">
								<option value=""><?php p($l->t('All types')); ?></option>
							</select>
						</div>
					</div>
					<div class="azc-filter-actions">
						<button type="button" id="tp-filter-reset" class="azc-btn azc-btn--tertiary azc-btn--small"><?php p($l->t('Reset')); ?></button>
					</div>
				</div>
			</form>
		</div>

		<div class="tp-legend" role="list" aria-label="<?php p($l->t('Legend')); ?>">
			<span class="tp-legend__item" role="listitem"><span class="tp-chip tp-chip--approved tp-legend__chip" aria-hidden="true"></span><?php p($l->t('Approved')); ?></span>
			<span class="tp-legend__item" role="listitem"><span class="tp-chip tp-chip--pending tp-legend__chip" aria-hidden="true"></span><?php p($l->t('Requested')); ?></span>
			<span class="tp-legend__item" role="listitem"><span class="tp-chip tp-chip--planned tp-legend__chip" aria-hidden="true"></span><?php p($l->t('Vacation wish')); ?></span>
		</div>

		<p id="tp-status" class="azc-visually-hidden" role="status" aria-live="polite"></p>

		<div id="tp-grid" class="tp-grid" role="region" aria-label="<?php p($l->t('Team absence calendar')); ?>" aria-busy="true"></div>
		<div id="tp-cards" class="tp-cards"></div>
		<div id="tp-empty" class="azc-empty-state" hidden>
			<p class="azc-empty-state__text"><?php p($l->t('No absences or vacation wishes in this month.')); ?></p>
		</div>
		<div id="tp-pager" class="tp-pager" hidden>
			<button type="button" id="tp-load-more" class="azc-btn azc-btn--secondary azc-btn--small"><?php p($l->t('Load more')); ?></button>
		</div>
	</section>
	<?php endif; ?>
</div>

<?php include __DIR__ . '/common/page-end.php'; ?>
