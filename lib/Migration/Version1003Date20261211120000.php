<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Tagesnachweis über das Bearbeitungsprotokoll (NachweisDienst): je UTC-Tag Bereich, Zahl und Hash der Einträge,
 * verkettet; mit Plus „anker“ extern verankert (Kette „nachweis“). Enthält nur Hashes und Zahlen, keine Inhalte.
 *
 * @psalm-api
 */
class Version1003Date20261211120000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('ms_nachweis')) {
			return null;
		}
		$t = $schema->createTable('ms_nachweis');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$t->addColumn('seq', Types::BIGINT, ['notnull' => true]);
		$t->addColumn('tag', Types::STRING, ['notnull' => true, 'length' => 10]);
		$t->addColumn('von_id', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('bis_id', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('anzahl', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('digest', Types::STRING, ['notnull' => true, 'length' => 64]);
		$t->addColumn('kopf', Types::STRING, ['notnull' => true, 'length' => 64]);
		$t->addColumn('beleg', Types::TEXT, ['notnull' => false]);
		$t->addColumn('zeit', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->setPrimaryKey(['id']);
		$t->addUniqueIndex(['seq'], 'ms_nachweis_seq');
		$t->addUniqueIndex(['tag'], 'ms_nachweis_tag');
		return $schema;
	}
}
