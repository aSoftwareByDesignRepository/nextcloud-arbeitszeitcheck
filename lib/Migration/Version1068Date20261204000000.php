<?php

declare(strict_types=1);

/**
 * Durable outbound-mail abuse control.
 *
 * at_mail_events reserves one exact notification edge (kind + actor +
 * recipient + entity/content hash) before SMTP work, so post-commit retries
 * cannot fan out duplicate mail. at_mail_budget stores hourly/daily counters
 * per actor and per actor/recipient pair. Counter rows are incremented with
 * SQL-level atomic updates; budget overflow is fail-closed.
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

class Version1068Date20261204000000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('at_mail_events')) {
			$table = $schema->createTable('at_mail_events');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$table->addColumn('event_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('actor_user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('recipient_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('entity_type', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '-']);
			$table->addColumn('entity_id', Types::BIGINT, ['notnull' => false, 'length' => 20, 'default' => null]);
			$table->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$table->setPrimaryKey(['id'], 'at_me_pk');
			$table->addUniqueIndex(['event_hash'], 'at_me_hash_uq');
			$table->addIndex(['actor_user_id', 'created_at'], 'at_me_actor_idx');
		}

		if (!$schema->hasTable('at_mail_budget')) {
			$table = $schema->createTable('at_mail_budget');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$table->addColumn('scope_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('actor_user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('recipient_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('window_kind', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('window_key', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('send_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$table->addColumn('entity_type', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '-']);
			$table->addColumn('entity_id', Types::BIGINT, ['notnull' => false, 'length' => 20, 'default' => null]);
			$table->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
			$table->setPrimaryKey(['id'], 'at_mb_pk');
			$table->addUniqueIndex(['scope_hash'], 'at_mb_scope_uq');
			$table->addIndex(['actor_user_id', 'window_kind'], 'at_mb_actor_idx');
		}

		return $schema;
	}
}
