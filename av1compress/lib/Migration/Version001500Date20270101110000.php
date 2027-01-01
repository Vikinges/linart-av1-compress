<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Av1Compress\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** When a video was finished and how long it took, for the statistics */
class Version001500Date20270101110000 extends SimpleMigrationStep {
	private bool $isNew = false;

	public function __construct(private IDBConnection $db) {}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('av1c_jobs');
		if ($t->hasColumn('finished')) {
			return null;
		}
		$t->addColumn('started', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('finished', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('seconds', Types::INTEGER, ['notnull' => true, 'default' => 0]);
		$this->isNew = true;
		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		if (!$this->isNew) {
			return;
		}
		$q = $this->db->getQueryBuilder();
		$q->update('av1c_jobs')->set('finished', 'updated')
			->where($q->expr()->in('status', $q->createNamedParameter(['done', 'replaced'], IQueryBuilder::PARAM_STR_ARRAY)));
		$q->executeStatement();
	}
}
