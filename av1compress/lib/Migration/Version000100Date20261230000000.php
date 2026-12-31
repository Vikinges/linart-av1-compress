<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Av1Compress\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version000100Date20261230000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('av1c_jobs')) {
			return null;
		}
		$t = $schema->createTable('av1c_jobs');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$t->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
		$t->addColumn('path', Types::TEXT, ['notnull' => false]);
		$t->addColumn('out_path', Types::TEXT, ['notnull' => false]);
		$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16]);
		$t->addColumn('progress', Types::INTEGER, ['notnull' => true, 'default' => 0]);
		$t->addColumn('priority', Types::INTEGER, ['notnull' => true, 'default' => 0]);
		$t->addColumn('attempts', Types::INTEGER, ['notnull' => true, 'default' => 0]);
		$t->addColumn('size_before', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('size_after', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('source_mtime', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('message', Types::TEXT, ['notnull' => false]);
		$t->addColumn('updated', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->setPrimaryKey(['id']);
		$t->addIndex(['status', 'priority'], 'av1c_jobs_status');
		$t->addUniqueIndex(['file_id'], 'av1c_jobs_file');
		return $schema;
	}
}
