<?php

declare(strict_types=1);

/**
 * CLI: wipe all recorded business data (test-phase cleanup / fresh start).
 *
 * Deletes time entries, absences, business trips, compliance violations,
 * overtime adjustments/payouts, month closures, derived balances and logs.
 * KEEPS: settings, working-time models, teams, assignments, holidays,
 * terminals, kiosk credentials / NFC enrollments, mobile seats, license.
 *
 * Gated: preview-only by default; --execute asks for a typed phrase.
 *
 * @copyright Copyright (c) 2026 Alexander Mäule <info@software-by-design.de>
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Command;

use OCP\IConfig;
use OCP\IDBConnection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class ResetRecordedDataCommand extends Command
{
	private const CONFIRM_PHRASE = 'TESTDATEN-LOESCHEN';

	/**
	 * Deletion order matters for PostgreSQL/SQLite (FK constraints); children
	 * first, parents last. MySQL additionally runs with FOREIGN_KEY_CHECKS=0.
	 * The list mirrors class 'business'/'derived'/'log' tables of
	 * ConfigTransfer\TransferManifest plus the derived year balances (classed
	 * user-data there but required for a true zero start).
	 */
	private const WIPE_TABLES = [
		'at_violations',
		'at_ext_stamp',
		'at_btrip_link',
		'at_btrip_daycalc',
		'at_btrip_ledger',
		'at_btrip_seg',
		'at_btrip_snapshot',   // before at_btrip (circular ref via current_snapshot_id)
		'at_btrip',
		'at_se_ledger',
		'at_se_reserv',
		'at_se_period',
		'at_month_closure_revision',
		'at_month_closure',
		'at_ot_adj',
		'at_ot_payout',
		'at_absences',
		'at_entries',
		'at_entitlement_snapshots',
		'at_user_ot_year_bal',
		'at_user_overtime_year_balance',
		'at_vacation_year_balance',
		'at_audit',
		'at_vacation_rollover_log',
	];

	// Self-check: refuses to run if the wipe list ever overlaps a
	// settings/internal table (e.g. after a careless future edit).
	private const NEVER_TOUCH = [
		'at_models', 'at_user_models', 'at_teams', 'at_team_members', 'at_team_managers',
		'at_settings', 'at_user_vacation_policies',
		'at_org_vacation_defaults', 'at_model_vacation_defaults', 'at_team_vacation_policies',
		'at_tariff_rule_sets', 'at_tariff_rule_modules', 'at_policy_cohort',
		'at_policy_cohort_member', 'at_work_location_def', 'at_work_location_day',
		'at_work_location_policy', 'at_custom_absence', 'at_holidays', 'at_holiday_suppress',
		'at_holiday_rules', 'at_holiday_rule_skips', 'at_se_type', 'at_se_policy',
		'at_btrip_ruleset', 'at_btrip_rule_asn', 'at_btrip_profile',
		'at_kiosk_creds', 'at_kiosk_enrollment', 'at_kiosk_sessions',
		'at_kiosk_stamp_idem', 'at_kiosk_terminals', 'at_mob_stamp_idem',
		'at_balance_epoch', 'at_balance_rev', 'at_mail_budget', 'at_mail_events',
		'at_workforce_delivery', 'at_year_reset_item', 'at_year_reset_ref',
		'at_year_reset_run', 'at_absence_calendar',
		'azc_license_state', 'azc_mobile_seat', 'azc_outlook_ical_tokens',
		'azc_terminal_device', 'azc_widget_tokens',
	];

	public function __construct(
		private IDBConnection $db,
		private IConfig $config,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->setName('arbeitszeitcheck:reset-data')
			->setDescription('Delete ALL recorded business data (time entries, absences, trips, balances, logs). Keeps settings, models, teams, terminals, NFC enrollments and license. Preview without --execute.')
			->addOption('execute', null, InputOption::VALUE_NONE, 'Actually delete. Asks for the confirmation phrase ' . self::CONFIRM_PHRASE . '.')
			->addOption('confirm', null, InputOption::VALUE_REQUIRED, 'Confirmation phrase for non-interactive use (must equal ' . self::CONFIRM_PHRASE . ').');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);

		foreach (self::WIPE_TABLES as $t) {
			if (in_array($t, self::NEVER_TOUCH, true)) {
				$io->error("Internal error: {$t} is in both WIPE_TABLES and NEVER_TOUCH.");
				return Command::FAILURE;
			}
		}

		$targets = [];
		foreach (self::WIPE_TABLES as $table) {
			if (!$this->db->tableExists($table)) {
				continue;   // version drift: table absent in this install
			}
			$qb = $this->db->getQueryBuilder();
			$qb->select($qb->func()->count('*'))->from($table);
			$targets[$table] = (int)$qb->executeQuery()->fetchOne();
		}

		$io->warning([
			'RESET OF ALL RECORDED ARBEITSZEITCHECK BUSINESS DATA',
			'This cannot be undone. Make a database backup first.',
			'Recommended: run "occ maintenance:mode --on" while this executes.',
		]);

		$io->section('The following tables WILL be emptied');
		$total = 0;
		foreach ($targets as $t => $c) {
			$io->writeln(sprintf('  %-40s %8d rows', $t, $c));
			$total += $c;
		}
		$io->writeln(sprintf('  %-40s %8d rows', 'TOTAL', $total));

		$io->section('NOT touched');
		$io->writeln('  settings, working-time models, teams, assignments, holidays,');
		$io->writeln('  terminals, NFC/kiosk enrollments, mobile seats, license.');

		if (!$input->getOption('execute')) {
			$io->note('Preview only. Re-run with --execute to actually delete.');
			return Command::SUCCESS;
		}

		if ($total === 0) {
			$io->success('Nothing to delete — all target tables are already empty.');
			return Command::SUCCESS;
		}

		$phrase = $input->getOption('confirm');
		if ($phrase === null) {
			if (!$input->isInteractive()) {
				$io->error('Non-interactive run requires --confirm=' . self::CONFIRM_PHRASE);
				return Command::FAILURE;
			}
			$phrase = (string)$io->ask('Type ' . self::CONFIRM_PHRASE . ' to confirm deletion', '');
		}
		if ($phrase !== self::CONFIRM_PHRASE) {
			$io->error('Confirmation phrase did not match — nothing was deleted.');
			return Command::FAILURE;
		}

		$isMysql = $this->config->getSystemValueString('dbtype') === 'mysql';
		$this->db->beginTransaction();
		try {
			if ($isMysql) {
				$this->db->executeStatement('SET FOREIGN_KEY_CHECKS=0');
			}
			try {
				// circular ref: trips reference their current snapshot;
				// unquoted identifier — *PREFIX* is substituted, backticks
				// would be a syntax error on PostgreSQL
				$this->db->executeStatement('UPDATE *PREFIX*at_btrip SET current_snapshot_id = NULL');
			} catch (\Throwable $e) {
				// column/table may not exist in this version — fine
			}
			foreach (self::WIPE_TABLES as $table) {
				if (!array_key_exists($table, $targets)) {
					continue;
				}
				$qb = $this->db->getQueryBuilder();
				$qb->delete($table);
				$qb->executeStatement();
			}
			if ($isMysql) {
				$this->db->executeStatement('SET FOREIGN_KEY_CHECKS=1');
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			if ($isMysql) {
				try {
					$this->db->executeStatement('SET FOREIGN_KEY_CHECKS=1');
				} catch (\Throwable $ignored) {
				}
			}
			$io->error('Delete failed, rolled back: ' . $e->getMessage());
			return Command::FAILURE;
		}

		$io->success('All recorded business data has been removed. Disable maintenance mode if it was enabled.');
		return Command::SUCCESS;
	}
}
