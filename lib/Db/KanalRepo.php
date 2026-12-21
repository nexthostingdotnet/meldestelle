<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Kanäle und Rollen (ms_kanal, ms_bearbeiter). *
 * @psalm-api
 */
class KanalRepo {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function finde(int $id): ?Kanal {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_kanal')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$z = Zeile::eine($qb->executeQuery());
		return $z === null ? null : Kanal::ausZeile($z);
	}

	/**
	 * Schlüssel-Generation lesen und die Kanalzeile bis zum Ende der Transaktion sperren. Neue Fälle und der
	 * Schlüsselwechsel laufen so nacheinander: Sonst entstünde während eines Wechsels ein Fall, dessen Hülle noch für
	 * den alten Schlüssel versiegelt ist – den könnte danach niemand mehr öffnen. Nur innerhalb einer Transaktion.
	 * Gesperrt wird mit einem UPDATE ohne Wirkung statt SELECT … FOR UPDATE: Das kennt SQLite nicht.
	 */
	public function genGesperrt(int $id, string $zweck): ?int {
		$spalte = $zweck === 'ausweich' ? 'gen_aw' : 'gen';
		$qb = $this->db->getQueryBuilder();
		$qb->update('ms_kanal')->set($spalte, $spalte)->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->select($spalte)->from('ms_kanal')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$z = Zeile::eine($qb->executeQuery());
		return $z === null ? null : Zeile::int($z, $spalte);
	}

	public function findeToken(string $token): ?Kanal {
		if (!preg_match('/^[A-Za-z0-9]{16,32}$/', $token)) {
			return null;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_kanal')->where($qb->expr()->eq('token', $qb->createNamedParameter($token)));
		$z = Zeile::eine($qb->executeQuery());
		// Gleichheit noch einmal genau (SQLite/MariaDB vergleichen je nach Sortierung ohne Groß/klein)
		return $z === null || Zeile::str($z, 'token') !== $token ? null : Kanal::ausZeile($z);
	}

	/** @return list<Kanal> */
	public function alle(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_kanal')->orderBy('id');
		return array_map(fn (array $z) => Kanal::ausZeile($z), Zeile::alle($qb->executeQuery()));
	}

	/** Nicht archivierte Kanäle einer Art (Standard: Hinweisgeber-Kanäle; nur sie zählen gegen die Plätze der Stufe). */
	public function zaehleAktive(string $art = Kanal::ART_HINWEIS): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from('ms_kanal')
			->where($qb->expr()->neq('status', $qb->createNamedParameter(Kanal::ARCHIV)))
			->andWhere($qb->expr()->eq('art', $qb->createNamedParameter($art)));
		$z = Zeile::eine($qb->executeQuery());
		return $z === null ? 0 : Zeile::int($z, 'n');
	}

	public function anlegen(Kanal $k): Kanal {
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ms_kanal');
		foreach ($k->alsZeile() as $feld => $wert) {
			$qb->setValue($feld, $qb->createNamedParameter($wert, is_int($wert) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
		}
		$qb->executeStatement();
		$k->id = $qb->getLastInsertId();
		return $k;
	}

	public function speichern(Kanal $k): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ms_kanal');
		foreach ($k->alsZeile() as $feld => $wert) {
			$qb->set($feld, $qb->createNamedParameter($wert, is_int($wert) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
		}
		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($k->id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function loeschen(int $id): void {
		foreach (['ms_bearbeiter', 'ms_kanal_schl', 'ms_protokoll', 'ms_loeschprot'] as $tabelle) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($tabelle)->where($qb->expr()->eq('kanal_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
			$qb->executeStatement();
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_kanal')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	// ---- Rollen ----

	/** @return list<Rolle> */
	public function rollenVonKanal(int $kanalId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_bearbeiter')
			->where($qb->expr()->eq('kanal_id', $qb->createNamedParameter($kanalId, IQueryBuilder::PARAM_INT)))
			->orderBy('id');
		return array_map(fn (array $z) => Rolle::ausZeile($z), Zeile::alle($qb->executeQuery()));
	}

	/** @return list<Rolle> */
	public function rollenVonNutzer(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_bearbeiter')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('id');
		// Groß/Kleinschreibung der Nutzer-ID exakt (MariaDB vergleicht sonst ohne)
		return array_values(array_filter(
			array_map(fn (array $z) => Rolle::ausZeile($z), Zeile::alle($qb->executeQuery())),
			fn (Rolle $r) => $r->userId === $userId,
		));
	}

	public function rolle(int $id): ?Rolle {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_bearbeiter')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$z = Zeile::eine($qb->executeQuery());
		return $z === null ? null : Rolle::ausZeile($z);
	}

	public function rolleAnlegen(Rolle $r): Rolle {
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ms_bearbeiter')->values([
			'kanal_id' => $qb->createNamedParameter($r->kanalId, IQueryBuilder::PARAM_INT),
			'user_id' => $qb->createNamedParameter($r->userId),
			'rolle' => $qb->createNamedParameter($r->rolle),
			'status' => $qb->createNamedParameter($r->status),
			'aktiv_von' => $qb->createNamedParameter($r->aktivVon),
			'aktiv_bis' => $qb->createNamedParameter($r->aktivBis),
			'created_at' => $qb->createNamedParameter($r->createdAt, IQueryBuilder::PARAM_INT),
		]);
		$qb->executeStatement();
		$r->id = $qb->getLastInsertId();
		return $r;
	}

	public function rolleSpeichern(Rolle $r): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ms_bearbeiter')
			->set('status', $qb->createNamedParameter($r->status))
			->set('aktiv_von', $qb->createNamedParameter($r->aktivVon))
			->set('aktiv_bis', $qb->createNamedParameter($r->aktivBis))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($r->id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function rolleLoeschen(int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_bearbeiter')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/** Alle Rollen eines Nutzers löschen (Nutzer wurde in Nextcloud gelöscht). */
	public function rollenVonNutzerLoeschen(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_bearbeiter')->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}
}
