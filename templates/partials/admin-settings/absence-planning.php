<?php
declare(strict_types=1);

/**
 * Admin global settings section partial — Absence Planning Pack.
 * Supplements matrix (Slice A) + team view / wishes toggles (Slice B/C).
 *
 * @var array $_
 * @var \OCP\IL10N $l
 * @var array $settings
 */

/** @var \OCP\IL10N $l */
$settings = is_array($settings ?? null) ? $settings : (is_array($_['settings'] ?? null) ? $_['settings'] : []);
$availableGroups = is_array($availableGroups ?? null) ? $availableGroups : (is_array($_['availableGroups'] ?? null) ? $_['availableGroups'] : []);
$useAppTeams = !empty($useAppTeams) || !empty($_['useAppTeams']);
$azcSettingsShowCardChrome = !empty($azcSettingsShowCardChrome) || !empty($renderAll);

$suppRows = is_array($settings['absenceSupplementRows'] ?? null) ? $settings['absenceSupplementRows'] : [];
$costCcy = (string)($settings['absenceRequestCostCurrency'] ?? 'EUR');
$currencyCatalog = \OCA\ArbeitszeitCheck\Support\AbsenceSupplementPolicy::CURRENCIES;
$teamPlanningOn = !empty($settings['teamAbsencePlanningEnabled']);
$peerVis = (string)($settings['teamAbsencePeerVisibility'] ?? 'off');
$peerGroups = is_array($settings['teamAbsencePeerGroups'] ?? null) ? $settings['teamAbsencePeerGroups'] : [];
$plannedOn = !empty($settings['plannedAbsencesEnabled']);

// Effective-policy summary — the admin reads the truth, not their memory.
$peerSummary = match ($peerVis) {
	'busy' => $l->t('Peers currently see: busy markers only'),
	'typed' => $l->t('Peers currently see: absence types except health-related ones'),
	default => $l->t('Peers currently see: nothing'),
};
?>
                <section class="azc-card admin-settings-section" aria-labelledby="section-absence-planning-heading">
                                        <header class="azc-card__header<?php echo empty($azcSettingsShowCardChrome) ? ' azc-card__header--page-title-only' : ''; ?>">
                        <div class="azc-card__header-text">
                            <?php if (!empty($azcSettingsShowCardChrome)): ?>
                            <h2 id="section-absence-planning-heading" class="azc-card__title"><?php p($l->t('Absence planning')); ?></h2>
                            <p class="azc-card__lead"><?php p($l->t('Extra request fields, the team absence view, and vacation wishes.')); ?></p>
                            <?php else: ?>
                            <h2 id="section-absence-planning-heading" class="azc-card__title visually-hidden"><?php p($l->t('Absence planning')); ?></h2>
                            <?php endif; ?>
                        </div>
                    </header>
                    <div class="azc-card__body">

                <div class="form-group">
                    <label class="form-label"><?php p($l->t('Extra fields on absence requests')); ?></label>
                    <p class="form-help"><?php p($l->t('Checked fields appear on the request form for that type. They are shown to the approver only — never billed or exported.')); ?></p>
                    <table class="form-table table--hover" role="table" aria-label="<?php p($l->t('Supplement fields per absence type')); ?>">
                        <thead>
                            <tr>
                                <th scope="col"><?php p($l->t('Absence type')); ?></th>
                                <th scope="col"><?php p($l->t('Mode of transport')); ?></th>
                                <th scope="col"><?php p($l->t('Estimated cost')); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($suppRows as $row):
                                $code = (string)$row['code']; ?>
                            <tr>
                                <th scope="row"><?php p($row['label']); ?></th>
                                <td>
                                    <input type="hidden" name="supplementTransport[<?php p($code); ?>]" value="0">
                                    <input type="checkbox" name="supplementTransport[<?php p($code); ?>]" value="1"
                                        <?php echo !empty($row['transport']) ? 'checked' : ''; ?>
                                        aria-label="<?php p($l->t('Ask for transport mode on %s', [$row['label']])); ?>">
                                </td>
                                <td>
                                    <input type="hidden" name="supplementCost[<?php p($code); ?>]" value="0">
                                    <input type="checkbox" name="supplementCost[<?php p($code); ?>]" value="1"
                                        <?php echo !empty($row['estimated_cost']) ? 'checked' : ''; ?>
                                        aria-label="<?php p($l->t('Ask for estimated cost on %s', [$row['label']])); ?>">
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="form-group">
                    <label for="absenceRequestCostCurrency" class="form-label"><?php p($l->t('Currency for estimated cost')); ?></label>
                    <select id="absenceRequestCostCurrency" name="absenceRequestCostCurrency" class="form-select" aria-describedby="absenceRequestCostCurrency-help">
                        <?php foreach ($currencyCatalog as $ccy): ?>
                        <option value="<?php p($ccy); ?>"<?php echo $costCcy === $ccy ? ' selected' : ''; ?>><?php p($ccy); ?></option>
                        <?php endforeach; ?>
                        <?php if (!in_array($costCcy, $currencyCatalog, true)): ?>
                        <option value="<?php p($costCcy); ?>" selected><?php p($costCcy); ?></option>
                        <?php endif; ?>
                    </select>
                    <p id="absenceRequestCostCurrency-help" class="form-help"><?php p($l->t('Stamped onto each request as-is — changing it later never rewrites stored values.')); ?></p>
                </div>

                <div class="form-group">
                    <label class="form-label"><?php p($l->t('Team absence view')); ?></label>
                    <div class="form-check">
                        <input type="hidden" name="teamAbsencePlanningEnabled" value="0">
                        <input type="checkbox" id="teamAbsencePlanningEnabled" name="teamAbsencePlanningEnabled" value="1"<?php echo $teamPlanningOn ? ' checked' : ''; ?>>
                        <label for="teamAbsencePlanningEnabled"><?php p($l->t('Show the team planning page (month view of who is away)')); ?></label>
                    </div>
                    <fieldset class="form-group" aria-describedby="peerVis-help">
                        <legend class="form-label"><?php p($l->t('What colleagues may see of each other')); ?></legend>
                        <div class="form-check">
                            <input type="radio" id="peerVisOff" name="teamAbsencePeerVisibility" value="off"<?php echo $peerVis === 'off' ? ' checked' : ''; ?>>
                            <label for="peerVisOff"><?php p($l->t('Nothing — managers only')); ?></label>
                        </div>
                        <div class="form-check">
                            <input type="radio" id="peerVisBusy" name="teamAbsencePeerVisibility" value="busy"<?php echo $peerVis === 'busy' ? ' checked' : ''; ?>>
                            <label for="peerVisBusy"><?php p($l->t('Away markers only (generic absence)')); ?></label>
                        </div>
                        <div class="form-check">
                            <input type="radio" id="peerVisTyped" name="teamAbsencePeerVisibility" value="typed"<?php echo $peerVis === 'typed' ? ' checked' : ''; ?>>
                            <label for="peerVisTyped"><?php p($l->t('Absence types — health-related types stay masked')); ?></label>
                        </div>
                        <p id="peerVis-help" class="form-help"><?php p($peerSummary); ?></p>
                    </fieldset>
                    <?php if (!$useAppTeams): ?>
                    <div class="form-group" id="teamAbsencePeerGroupsGroup"<?php echo $peerVis === 'off' ? ' hidden' : ''; ?>>
                        <label class="form-label"><?php p($l->t('Peer groups (Nextcloud groups)')); ?></label>
                        <div class="form-check-list">
                            <?php foreach ($availableGroups as $groupOption):
                                $gid = (string)($groupOption['id'] ?? ''); ?>
                            <div class="form-check">
                                <input type="checkbox" id="peerGroup-<?php p($gid); ?>" name="teamAbsencePeerGroups[]" value="<?php p($gid); ?>"
                                    <?php echo in_array($gid, $peerGroups, true) ? 'checked' : ''; ?>>
                                <label for="peerGroup-<?php p($gid); ?>"><?php p($groupOption['displayName'] ?? $gid); ?></label>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <p class="form-help"><?php p($l->t('Employees see the absences of everyone who shares a group with them.')); ?></p>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="form-group">
                    <label class="form-label"><?php p($l->t('Vacation wishes (Planurlaub)')); ?></label>
                    <div class="form-check">
                        <input type="hidden" name="plannedAbsencesEnabled" value="0">
                        <input type="checkbox" id="plannedAbsencesEnabled" name="plannedAbsencesEnabled" value="1"<?php echo $plannedOn ? ' checked' : ''; ?>>
                        <label for="plannedAbsencesEnabled"><?php p($l->t('Let employees park tentative vacation wishes before requesting')); ?></label>
                    </div>
                    <p class="form-help"><?php p($l->t('Wishes are private drafts — they never enter the approval queue, balances, or exports.')); ?></p>
                    <?php $azcOpenWishes = (int)($settings['openPlannedWishes'] ?? 0); ?>
                    <?php if ($azcOpenWishes > 0): ?>
                    <p class="form-help" role="status"><?php p($l->n('%n open vacation wish', '%n open vacation wishes', $azcOpenWishes)); ?></p>
                    <?php endif; ?>
                </div>

                    </div><!-- /.azc-card__body -->
                </section>
