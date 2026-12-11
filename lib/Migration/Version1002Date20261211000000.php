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
 * Prüfung Sicherheit 6:
 *  - ms_protokoll.details: geänderte Kanalwerte mit Alt- und Neuwert (Befund 129).
 *  - ms_fall.loesch_von: wer die kurze Löschfrist „außerhalb des Anwendungsbereichs“ gesetzt hat (Befund 130).
 *  - ms_loeschprot.ausweich / .ausgeschlossen: für wen ein gelöschter Fall verborgen war (Befund 131), damit
 *    Register, Bericht und Protokoll ihn auch nach dem Löschen nicht an Beschuldigte verraten.
 *
 * @psalm-api
 */
class Version1002Date20261211000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$geaendert = false;
		if ($schema->hasTable('ms_protokoll')) {
			$t = $schema->getTable('ms_protokoll');
			if (!$t->hasColumn('details')) {
				$t->addColumn('details', Types::TEXT, ['notnull' => false]);
				$geaendert = true;
			}
		}
		if ($schema->hasTable('ms_fall')) {
			$t = $schema->getTable('ms_fall');
			if (!$t->hasColumn('loesch_von')) {
				$t->addColumn('loesch_von', Types::STRING, ['notnull' => false, 'length' => 64]);
				$geaendert = true;
			}
		}
		if ($schema->hasTable('ms_loeschprot')) {
			$t = $schema->getTable('ms_loeschprot');
			if (!$t->hasColumn('ausweich')) {
				$t->addColumn('ausweich', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
				$geaendert = true;
			}
			if (!$t->hasColumn('ausgeschlossen')) {
				$t->addColumn('ausgeschlossen', Types::TEXT, ['notnull' => false]);
				$geaendert = true;
			}
		}
		return $geaendert ? $schema : null;
	}
}
