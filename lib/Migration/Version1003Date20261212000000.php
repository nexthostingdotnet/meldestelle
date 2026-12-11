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
 * CRA-Baustein (Version 0.11.0):
 *  - ms_kanal.art: „hinweis“ (Hinweisgeber, bisher alle Kanäle) oder „cra“ (Sicherheitslücken nach Verordnung (EU) 2024/2847).
 *    Getrennte Kanäle heißen getrennte Schlüssel, Bearbeiter, Register und Berichte.
 *  - ms_fall.cra: Triage (CVSS, Produkt, Versionen, Hinweistext) als Chiffrat mit dem Fallschlüssel – der Server sieht sie nie.
 *  - ms_fall.cra_*: was die Fristuhr braucht, im Klartext: Art (aktiv ausgenutzte Schwachstelle oder schwerer
 *    Vorfall), Zeitpunkt der Kenntnis, der Abhilfe und der übermittelten Meldungen (Unix-Sekunden). Wer die Datenbank
 *    liest, sieht also, dass und wann ein Fall meldepflichtig war und wie weit er gemeldet ist – nicht worum es geht.
 *
 * @psalm-api
 */
class Version1003Date20261212000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$geaendert = false;
		if ($schema->hasTable('ms_kanal')) {
			$t = $schema->getTable('ms_kanal');
			if (!$t->hasColumn('art')) {
				$t->addColumn('art', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'hinweis']);
				$geaendert = true;
			}
		}
		if ($schema->hasTable('ms_fall')) {
			$t = $schema->getTable('ms_fall');
			if (!$t->hasColumn('cra')) {
				$t->addColumn('cra', Types::TEXT, ['notnull' => false]);
				$geaendert = true;
			}
			if (!$t->hasColumn('cra_art')) {
				$t->addColumn('cra_art', Types::STRING, ['notnull' => false, 'length' => 16]);
				$geaendert = true;
			}
			foreach (['cra_beginn', 'cra_massnahme', 'cra_fw', 'cra_mel', 'cra_ab'] as $spalte) {
				if (!$t->hasColumn($spalte)) {
					$t->addColumn($spalte, Types::BIGINT, ['notnull' => false]);
					$geaendert = true;
				}
			}
			if (!$t->hasColumn('cra_erinnert')) {
				$t->addColumn('cra_erinnert', Types::STRING, ['notnull' => false, 'length' => 255]);
				$geaendert = true;
			}
		}
		// Plus „cra“: Zeitstempel-Anker für Ereignisse der Fristuhr (Beleg des Lizenzservers, nur Hash gesendet)
		if (!$schema->hasTable('ms_cra_anker')) {
			$t = $schema->createTable('ms_cra_anker');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('fall_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('ereignis', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('zeit', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('salz', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			// Tag und laufende Nummer der Anfrage an den Lizenzserver (Kette „cra“), gesetzt beim ersten Versuch
			$t->addColumn('tag', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('seq', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('beleg', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['fall_id'], 'ms_craank_fall');
			$geaendert = true;
		}
		return $geaendert ? $schema : null;
	}
}
