<?php

declare(strict_types=1);

/**
 * Absence Planning Pack — Slice A request supplements on at_absences.
 *
 * transport_mode: shared transport-mode catalog value (incl. company_car).
 * estimated_cost_amount/currency: informational estimate only — never billed,
 * never exported; currency is server-stamped at write time (NN-09).
 * All three nullable + additive; guards make re-run idempotent.
 *
 * IMPORTANT (upgrade-path contract): never reference the app-wide constant
 * registry or other app classes here — the PREVIOUS release's classes are
 * loaded while a migration runs. Literal column/table names only.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version1069Date20261216000000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('at_absences')) {
			$table = $schema->getTable('at_absences');
			if (!$table->hasColumn('transport_mode')) {
				$table->addColumn('transport_mode', Types::STRING, ['notnull' => false, 'length' => 20]);
			}
			if (!$table->hasColumn('estimated_cost_amount')) {
				$table->addColumn('estimated_cost_amount', Types::DECIMAL, ['notnull' => false, 'precision' => 10, 'scale' => 2]);
			}
			if (!$table->hasColumn('estimated_cost_currency')) {
				$table->addColumn('estimated_cost_currency', Types::STRING, ['notnull' => false, 'length' => 3]);
			}
		}

		return $schema;
	}
}
