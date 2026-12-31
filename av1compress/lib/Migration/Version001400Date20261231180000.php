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

/** Results of the sound check */
class Version001400Date20261231180000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('av1c_jobs');
		if ($t->hasColumn('sound')) {
			return null;
		}
		$t->addColumn('sound', Types::STRING, ['notnull' => false, 'length' => 16]);
		$t->addColumn('codecs', Types::STRING, ['notnull' => false, 'length' => 64]);
		return $schema;
	}
}
