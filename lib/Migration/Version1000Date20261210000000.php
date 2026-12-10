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
 * Startmigration: alle Tabellen der Meldestelle (PLAN-A Abschnitt 4).
 * Nur Typen, die auf SQLite, MySQL/MariaDB und PostgreSQL gleich laufen; JSON als Text, Tagesdaten als 'YYYY-MM-DD'.
 * Klartext stehen nur Verwaltungsdaten (Nummer, Status, Tage, Fristen); alles Inhaltliche ist verschlüsselt.
 *
 * @psalm-api
 */
class Version1000Date20261210000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		if (!$schema->hasTable('ms_kanal')) {
			$t = $schema->createTable('ms_kanal');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('token', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 200]);
			$t->addColumn('profil', Types::STRING, ['notnull' => true, 'length' => 8]);
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('schluessel_ort', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('pk_kanal', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('pk_ausweich', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('pk_notfall', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('pk_notfall_aw', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('sk_server', Types::TEXT, ['notnull' => false]);
			$t->addColumn('sk_server_aw', Types::TEXT, ['notnull' => false]);
			$t->addColumn('ort_aw', Types::STRING, ['notnull' => false, 'length' => 16]);
			$t->addColumn('gen', Types::INTEGER, ['notnull' => true, 'default' => 1]);
			$t->addColumn('gen_aw', Types::INTEGER, ['notnull' => true, 'default' => 1]);
			$t->addColumn('einstellungen', Types::TEXT, ['notnull' => false]);
			$t->addColumn('fristen', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['token'], 'ms_kanal_token');
		}

		if (!$schema->hasTable('ms_bearbeiter')) {
			$t = $schema->createTable('ms_bearbeiter');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('kanal_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('rolle', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('aktiv_von', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('aktiv_bis', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['kanal_id', 'user_id', 'rolle'], 'ms_bearb_kanal_user');
			$t->addIndex(['user_id'], 'ms_bearb_user');
		}

		if (!$schema->hasTable('ms_nutzer_schl')) {
			$t = $schema->createTable('ms_nutzer_schl');
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('pk', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('sk_verschl', Types::TEXT, ['notnull' => true]);
			$t->addColumn('salz', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('kdf', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('sk_wiederherst', Types::TEXT, ['notnull' => true]);
			$t->addColumn('pruefwert', Types::STRING, ['notnull' => true, 'length' => 128]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('rotiert_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['user_id']);
		}

		if (!$schema->hasTable('ms_kanal_schl')) {
			$t = $schema->createTable('ms_kanal_schl');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('kanal_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('zweck', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('gen', Types::INTEGER, ['notnull' => true]);
			$t->addColumn('empf_typ', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('empf_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('sk_huelle', Types::TEXT, ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['kanal_id', 'zweck', 'gen', 'empf_typ', 'empf_id'], 'ms_kschl_eindeutig');
		}

		if (!$schema->hasTable('ms_fall')) {
			$t = $schema->createTable('ms_fall');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('kanal_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('nummer', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('quelle', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('modus', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('ausweich', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('eingang_tag', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('bestaetigt_tag', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('rueckm_faellig', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('rueckm_tag', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('verlaengert_bis', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('gespraech_faellig', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('untersuchung_tag', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('abschluss_tag', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('letzte_verarb_tag', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('loeschen_ab', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('loesch_sperre_bis', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('zustaendig', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('melder_auth', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('melder_pk', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('fehlversuche', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('gesperrt_bis', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('mail_hinweis', Types::TEXT, ['notnull' => false]);
			$t->addColumn('kopf', Types::TEXT, ['notnull' => true]);
			$t->addColumn('gen', Types::INTEGER, ['notnull' => true, 'default' => 1]);
			$t->addColumn('ungelesen', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('erinnert', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('rest', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['nummer'], 'ms_fall_nummer');
			$t->addIndex(['kanal_id', 'status'], 'ms_fall_kanal_status');
			$t->addIndex(['loeschen_ab'], 'ms_fall_loeschen');
			$t->addIndex(['rueckm_faellig'], 'ms_fall_rueckm');
		}

		if (!$schema->hasTable('ms_fall_schl')) {
			$t = $schema->createTable('ms_fall_schl');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('fall_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('art', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('gen', Types::INTEGER, ['notnull' => true]);
			$t->addColumn('empf_typ', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('empf_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('huelle', Types::TEXT, ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['fall_id', 'empf_typ', 'empf_id'], 'ms_fschl_fall');
		}

		if (!$schema->hasTable('ms_eintrag')) {
			$t = $schema->createTable('ms_eintrag');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('fall_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('typ', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('autor', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('schl_art', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('gen', Types::INTEGER, ['notnull' => true, 'default' => 1]);
			$t->addColumn('inhalt', Types::TEXT, ['notnull' => true]);
			$t->addColumn('tag', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['fall_id', 'id'], 'ms_eintrag_fall');
		}

		if (!$schema->hasTable('ms_anhang')) {
			$t = $schema->createTable('ms_anhang');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('fall_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('eintrag_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('schl_art', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('gen', Types::INTEGER, ['notnull' => true, 'default' => 1]);
			$t->addColumn('teile', Types::INTEGER, ['notnull' => true, 'default' => 1]);
			$t->addColumn('groesse', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('meta', Types::TEXT, ['notnull' => true]);
			$t->addColumn('pfad', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['fall_id'], 'ms_anhang_fall');
		}

		if (!$schema->hasTable('ms_ausschluss')) {
			$t = $schema->createTable('ms_ausschluss');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('fall_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('grund_art', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('von', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['fall_id', 'user_id'], 'ms_ausschluss_fall_user');
		}

		if (!$schema->hasTable('ms_freigabe')) {
			$t = $schema->createTable('ms_freigabe');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('fall_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('bis', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('von', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('huelle', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['user_id'], 'ms_freigabe_user');
			$t->addIndex(['fall_id'], 'ms_freigabe_fall');
		}

		if (!$schema->hasTable('ms_protokoll')) {
			$t = $schema->createTable('ms_protokoll');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('kanal_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('fall_nummer', Types::STRING, ['notnull' => false, 'length' => 16]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('aktion', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('zeit', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['kanal_id', 'zeit'], 'ms_prot_kanal_zeit');
			$t->addIndex(['fall_nummer'], 'ms_prot_nummer');
		}

		if (!$schema->hasTable('ms_loeschprot')) {
			$t = $schema->createTable('ms_loeschprot');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('kanal_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('fall_nummer', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('eingang_tag', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('abschluss_tag', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('geloescht_am', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('regel', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('art', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('rest', Types::TEXT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['kanal_id', 'geloescht_am'], 'ms_lprot_kanal');
		}

		if (!$schema->hasTable('ms_postfach_sitz')) {
			$t = $schema->createTable('ms_postfach_sitz');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('marke_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('fall_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('ablauf', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('huelle', Types::TEXT, ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['marke_hash'], 'ms_sitz_marke');
			$t->addIndex(['ablauf'], 'ms_sitz_ablauf');
		}

		if (!$schema->hasTable('ms_drossel')) {
			$t = $schema->createTable('ms_drossel');
			$t->addColumn('schluessel', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('fenster', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('zaehler', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['schluessel']);
		}

		return $schema;
	}
}
