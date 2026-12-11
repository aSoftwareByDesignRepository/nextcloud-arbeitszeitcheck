<?php
declare(strict_types=1);
/**
 * FM-04 Connected apps (read-only probe).
 * @var \OCP\IL10N $l
 */
$rows = [
	['name' => $l->t('CustomerCheck (customers)'), 'class' => 'OCA\\CustomerCheck\\Public\\CustomerReadFacade', 'app' => 'customercheck'],
	['name' => $l->t('ProjectCheck (projects & time)'), 'class' => 'OCA\\ProjectCheck\\Public\\ProjectReadFacade', 'app' => 'projectcheck'],
	['name' => $l->t('TourCheck (tours / field service)'), 'class' => 'OCA\\TourCheck\\Public\\TcAttentionReadFacade', 'app' => 'tourcheck'],
	['name' => $l->t('MaintenanceCheck (maintenance)'), 'class' => 'OCA\\MaintenanceCheck\\Public\\MnAttentionReadFacade', 'app' => 'maintenancecheck'],
];
?>
<div class="settings-section">
	<h2><?php p($l->t('Connected apps')); ?></h2>
	<p class="settings-hint"><?php p($l->t('ArbeitszeitCheck can connect to other Check apps when they are installed. Nothing here is required — ArbeitszeitCheck works on its own.')); ?></p>
	<table class="azc-table table--hover azc-table--cards" style="width:100%; max-width:720px;">
		<thead><tr><th><?php p($l->t('App')); ?></th><th><?php p($l->t('Status')); ?></th></tr></thead>
		<tbody>
		<?php foreach ($rows as $row): $live = class_exists($row['class']); ?>
			<tr>
				<td data-cell="<?php p($l->t('App')); ?>"><?php p($row['name']); ?></td>
				<td data-cell="<?php p($l->t('Status')); ?>"><?php p($live ? $l->t('Live') : $l->t('Not installed / integration not available')); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
</div>
