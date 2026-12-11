<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Migration;

use Closure;
use OCA\Meldestelle\Service\NachweisDienst;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Hash und Zeit je Protokolleintrag für den Tagesnachweis (Prüfung Plus-Server, Befund 4): Einträge eines Tages bleiben
 * einzeln prüfbar, auch wenn andere desselben Tages nach der Frist gelöscht wurden. Nachweis-Zeilen aus Vorabständen
 * ohne diese Hashes werden verworfen und beim nächsten Lauf neu versiegelt (veröffentlicht war keiner).
 *
 * @psalm-api
 */
class Version1004Date20261211200000 extends SimpleMigrationStep {
	private bool $neu = false;

	public function __construct(
		private IDBConnection $db,
		private NachweisDienst $nachweis,
	) {
	}

	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('ms_nachweis_eintrag')) {
			return null;
		}
		$e = $schema->createTable('ms_nachweis_eintrag');
		$e->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$e->addColumn('seq', Types::BIGINT, ['notnull' => true]);
		$e->addColumn('protokoll_id', Types::BIGINT, ['notnull' => true]);
		$e->addColumn('zeit', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$e->addColumn('hash', Types::STRING, ['notnull' => true, 'length' => 64]);
		$e->setPrimaryKey(['id']);
		$e->addUniqueIndex(['protokoll_id'], 'ms_nwe_protokoll');
		$e->addIndex(['seq'], 'ms_nwe_seq');
		$this->neu = true;
		return $schema;
	}

	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		if (!$this->neu) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_nachweis')->executeStatement();
		$this->nachweis->verzeichnisLoeschen();
	}
}
