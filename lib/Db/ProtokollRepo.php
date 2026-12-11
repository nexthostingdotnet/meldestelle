<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Zugriffsprotokoll (ms_protokoll), Löschprotokoll (ms_loeschprot), Drossel (ms_drossel), Postfach-Sitzungen. *
 * @psalm-api
 */
class ProtokollRepo {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function schreiben(int $kanalId, ?string $nummer, ?string $userId, string $aktion, int $zeit, ?string $betrifft = null, ?string $details = null): void {
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ms_protokoll')->values([
			'kanal_id' => $qb->createNamedParameter($kanalId, IQueryBuilder::PARAM_INT),
			'fall_nummer' => $qb->createNamedParameter($nummer),
			'user_id' => $qb->createNamedParameter($userId),
			'aktion' => $qb->createNamedParameter(substr($aktion, 0, 32)),
			'zeit' => $qb->createNamedParameter($zeit, IQueryBuilder::PARAM_INT),
			'betrifft' => $qb->createNamedParameter($betrifft),
			'details' => $qb->createNamedParameter($details),
		]);
		$qb->executeStatement();
	}

	/**
	 * @param list<int> $kanalIds
	 * @param list<string>|null $aktionen nur diese Aktionen
	 * @return list<array{kanal_id: int, fall_nummer: ?string, user_id: ?string, aktion: string, zeit: int, betrifft: ?string, details: ?string}>
	 */
	public function lesen(array $kanalIds, ?array $aktionen = null, int $grenze = 500, ?string $nummer = null): array {
		if ($kanalIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_protokoll')
			->where($qb->expr()->in('kanal_id', $qb->createNamedParameter($kanalIds, IQueryBuilder::PARAM_INT_ARRAY)));
		if ($aktionen !== null) {
			$qb->andWhere($qb->expr()->in('aktion', $qb->createNamedParameter($aktionen, IQueryBuilder::PARAM_STR_ARRAY)));
		}
		if ($nummer !== null) {
			$qb->andWhere($qb->expr()->eq('fall_nummer', $qb->createNamedParameter($nummer)));
		}
		$qb->orderBy('id', 'DESC')->setMaxResults($grenze);
		return array_map(fn (array $z) => [
			'kanal_id' => Zeile::int($z, 'kanal_id'),
			'fall_nummer' => Zeile::strN($z, 'fall_nummer'),
			'user_id' => Zeile::strN($z, 'user_id'),
			'aktion' => Zeile::str($z, 'aktion'),
			'zeit' => Zeile::int($z, 'zeit'),
			'betrifft' => Zeile::strN($z, 'betrifft'),
			'details' => Zeile::strN($z, 'details'),
		], Zeile::alle($qb->executeQuery()));
	}

	/** Alte Protokolleinträge löschen (Aufbewahrung je Profil, z. B. AT). Einträge „notfall“ bleiben. */
	public function protokollAufraeumen(int $kanalId, int $vor): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_protokoll')
			->where($qb->expr()->eq('kanal_id', $qb->createNamedParameter($kanalId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('zeit', $qb->createNamedParameter($vor, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('aktion', $qb->createNamedParameter('notfall')));
		return $qb->executeStatement();
	}

	/**
	 * Protokolleinträge eines Falls (Nummer) oder ohne Fallbezug ($nummer null) löschen, optional nur ältere als $vor.
	 * Einträge „notfall“ bleiben.
	 */
	public function protokollFallAufraeumen(int $kanalId, ?string $nummer, ?int $vor): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_protokoll')
			->where($qb->expr()->eq('kanal_id', $qb->createNamedParameter($kanalId, IQueryBuilder::PARAM_INT)))
			->andWhere($nummer === null ? $qb->expr()->isNull('fall_nummer') : $qb->expr()->eq('fall_nummer', $qb->createNamedParameter($nummer)))
			->andWhere($qb->expr()->neq('aktion', $qb->createNamedParameter('notfall')));
		if ($vor !== null) {
			$qb->andWhere($qb->expr()->lt('zeit', $qb->createNamedParameter($vor, IQueryBuilder::PARAM_INT)));
		}
		return $qb->executeStatement();
	}

	/** @return list<string> Fallnummern, zu denen es Protokolleinträge gibt */
	public function protokollNummern(int $kanalId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('fall_nummer')->from('ms_protokoll')
			->where($qb->expr()->eq('kanal_id', $qb->createNamedParameter($kanalId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('fall_nummer'));
		return array_map(fn (array $z) => Zeile::str($z, 'fall_nummer'), Zeile::alle($qb->executeQuery()));
	}

	/** @return array<string, string> Fallnummer => Löschtag (letzter) aus dem Löschprotokoll eines Kanals */
	public function loeschTage(int $kanalId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('fall_nummer', 'geloescht_am')->from('ms_loeschprot')
			->where($qb->expr()->eq('kanal_id', $qb->createNamedParameter($kanalId, IQueryBuilder::PARAM_INT)));
		$aus = [];
		foreach (Zeile::alle($qb->executeQuery()) as $z) {
			$nr = Zeile::str($z, 'fall_nummer');
			$tag = Zeile::str($z, 'geloescht_am');
			if (!isset($aus[$nr]) || $tag > $aus[$nr]) {
				$aus[$nr] = $tag;
			}
		}
		return $aus;
	}

	/**
	 * $ausweich und $ausgeschlossen (Prüfung 6 Nr. 131): Für wen der Fall verborgen war. Register, Bericht und Protokoll
	 * zeigen die Zeile dann weiter nur denen, die den Fall vor dem Löschen sehen durften.
	 *
	 * @param list<string> $ausgeschlossen
	 */
	public function loeschprotokoll(int $kanalId, string $nummer, string $eingang, ?string $abschluss, string $heute, string $regel, string $art, ?string $userId, ?string $rest, bool $ausweich = false, array $ausgeschlossen = []): void {
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ms_loeschprot')->values([
			'kanal_id' => $qb->createNamedParameter($kanalId, IQueryBuilder::PARAM_INT),
			'fall_nummer' => $qb->createNamedParameter($nummer),
			'eingang_tag' => $qb->createNamedParameter($eingang),
			'abschluss_tag' => $qb->createNamedParameter($abschluss),
			'geloescht_am' => $qb->createNamedParameter($heute),
			'regel' => $qb->createNamedParameter(substr($regel, 0, 64)),
			'art' => $qb->createNamedParameter($art),
			'user_id' => $qb->createNamedParameter($userId),
			'rest' => $qb->createNamedParameter($rest),
			'ausweich' => $qb->createNamedParameter($ausweich ? 1 : 0, IQueryBuilder::PARAM_INT),
			'ausgeschlossen' => $qb->createNamedParameter($ausgeschlossen === [] ? null : Json::text($ausgeschlossen)),
		]);
		$qb->executeStatement();
	}

	/**
	 * @param list<int> $kanalIds
	 * @return list<array{kanal_id: int, fall_nummer: string, eingang_tag: string, abschluss_tag: ?string, geloescht_am: string, regel: string, art: string, user_id: ?string, rest: ?string, ausweich: bool, ausgeschlossen: list<string>}>
	 */
	public function loeschprotokollLesen(array $kanalIds): array {
		if ($kanalIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_loeschprot')
			->where($qb->expr()->in('kanal_id', $qb->createNamedParameter($kanalIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('id', 'DESC')->setMaxResults(1000);
		return array_map(fn (array $z) => [
			'kanal_id' => Zeile::int($z, 'kanal_id'),
			'fall_nummer' => Zeile::str($z, 'fall_nummer'),
			'eingang_tag' => Zeile::str($z, 'eingang_tag'),
			'abschluss_tag' => Zeile::strN($z, 'abschluss_tag'),
			'geloescht_am' => Zeile::str($z, 'geloescht_am'),
			'regel' => Zeile::str($z, 'regel'),
			'art' => Zeile::str($z, 'art'),
			'user_id' => Zeile::strN($z, 'user_id'),
			'rest' => Zeile::strN($z, 'rest'),
			'ausweich' => Zeile::bool($z, 'ausweich'),
			'ausgeschlossen' => self::nutzerListe(Zeile::strN($z, 'ausgeschlossen')),
		], Zeile::alle($qb->executeQuery()));
	}

	/** @return list<string> */
	private static function nutzerListe(?string $json): array {
		$aus = [];
		/** @var mixed $v */
		foreach (Json::objekt($json) as $v) {
			if (is_string($v)) {
				$aus[] = $v;
			}
		}
		return $aus;
	}

	// ---- Drossel ohne IP-Bezug ----

	/**
	 * Zählt einen Vorgang (oder `$um` Einheiten, z. B. Megabyte) im Fenster und liefert den neuen Zählerstand.
	 * Atomar (Prüfung 2 Nr. 37): Erhöhen in der Datenbank (`zaehler = zaehler + n`), nicht Lesen-dann-Schreiben –
	 * sonst zählten gleichzeitige Anfragen nur einmal und kämen gemeinsam über die Grenze.
	 */
	public function zaehlen(string $schluessel, int $fenster, int $um = 1): int {
		for ($versuch = 0; $versuch < 3; $versuch++) {
			// 1. gleiches Fenster: hochzählen
			$qb = $this->db->getQueryBuilder();
			$qb->update('ms_drossel')
				->set('zaehler', $qb->createFunction('zaehler + ' . $um))
				->where($qb->expr()->eq('schluessel', $qb->createNamedParameter($schluessel)))
				->andWhere($qb->expr()->eq('fenster', $qb->createNamedParameter($fenster, IQueryBuilder::PARAM_INT)));
			if ($qb->executeStatement() === 0) {
				// 2. altes Fenster: neu beginnen (nur wer es zuerst umstellt, beginnt bei $um)
				$qb = $this->db->getQueryBuilder();
				$qb->update('ms_drossel')
					->set('fenster', $qb->createNamedParameter($fenster, IQueryBuilder::PARAM_INT))
					->set('zaehler', $qb->createNamedParameter($um, IQueryBuilder::PARAM_INT))
					->where($qb->expr()->eq('schluessel', $qb->createNamedParameter($schluessel)))
					->andWhere($qb->expr()->neq('fenster', $qb->createNamedParameter($fenster, IQueryBuilder::PARAM_INT)));
				if ($qb->executeStatement() === 0) {
					// 3. noch keine Zeile: anlegen; kam jemand zuvor (eindeutiger Schlüssel), von vorn
					try {
						$qb = $this->db->getQueryBuilder();
						$qb->insert('ms_drossel')->values([
							'schluessel' => $qb->createNamedParameter($schluessel),
							'fenster' => $qb->createNamedParameter($fenster, IQueryBuilder::PARAM_INT),
							'zaehler' => $qb->createNamedParameter($um, IQueryBuilder::PARAM_INT),
						]);
						$qb->executeStatement();
					} catch (\OCP\DB\Exception $e) {
						if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
							continue;
						}
						throw $e;
					}
				}
			}
			return $this->stand($schluessel, $fenster);
		}
		return $this->stand($schluessel, $fenster);
	}

	/** Buchung zurücknehmen – nur im selben Fenster und nie unter 0 (ein inzwischen neues Fenster bleibt unberührt). */
	public function abziehen(string $schluessel, int $fenster, int $um): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ms_drossel')
			->set('zaehler', $qb->createFunction('zaehler - ' . $um))
			->where($qb->expr()->eq('schluessel', $qb->createNamedParameter($schluessel)))
			->andWhere($qb->expr()->eq('fenster', $qb->createNamedParameter($fenster, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gte('zaehler', $qb->createNamedParameter($um, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function stand(string $schluessel, int $fenster): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_drossel')->where($qb->expr()->eq('schluessel', $qb->createNamedParameter($schluessel)));
		$z = Zeile::eine($qb->executeQuery());
		return $z !== null && Zeile::int($z, 'fenster') === $fenster ? Zeile::int($z, 'zaehler') : 0;
	}

	/** Stundenzähler vor $vorFenster weg; Tageszähler („tag:…“, Fenster = erste Stunde des Tages) erst nach 48 Stunden. */
	public function drosselAufraeumen(int $vorFenster): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_drossel')
			->where($qb->expr()->lt('fenster', $qb->createNamedParameter($vorFenster, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->notLike('schluessel', $qb->createNamedParameter('tag:%')));
		$n = $qb->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_drossel')
			->where($qb->expr()->lt('fenster', $qb->createNamedParameter($vorFenster - 48, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->like('schluessel', $qb->createNamedParameter('tag:%')));
		return $n + $qb->executeStatement();
	}

	/** Schützenswerte Protokollzeilen eines Kanals: Löschprotokoll oder Einträge mit Fallbezug bzw. Schlüsselereignis. */
	public function hatSchuetzenswertes(int $kanalId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('ms_loeschprot')
			->where($qb->expr()->eq('kanal_id', $qb->createNamedParameter($kanalId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		if (Zeile::eine($qb->executeQuery()) !== null) {
			return true;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('ms_protokoll')
			->where($qb->expr()->eq('kanal_id', $qb->createNamedParameter($kanalId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNotNull('fall_nummer'),
				$qb->expr()->notIn('aktion', $qb->createNamedParameter(['kanal', 'rolle'], IQueryBuilder::PARAM_STR_ARRAY)),
			))
			->setMaxResults(1);
		return Zeile::eine($qb->executeQuery()) !== null;
	}

	// ---- Postfach-Sitzungen (nur Hash der Marke gespeichert) ----

	public function sitzungAnlegen(string $markeHash, int $fallId, int $ablauf, string $huelle): void {
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ms_postfach_sitz')->values([
			'marke_hash' => $qb->createNamedParameter($markeHash),
			'fall_id' => $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT),
			'ablauf' => $qb->createNamedParameter($ablauf, IQueryBuilder::PARAM_INT),
			'huelle' => $qb->createNamedParameter($huelle),
		]);
		$qb->executeStatement();
	}

	/** @return array{fall_id: int, ablauf: int, huelle: string}|null */
	public function sitzung(string $markeHash): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_postfach_sitz')->where($qb->expr()->eq('marke_hash', $qb->createNamedParameter($markeHash)));
		$z = Zeile::eine($qb->executeQuery());
		if ($z === null || !hash_equals(Zeile::str($z, 'marke_hash'), $markeHash)) {
			return null;
		}
		return ['fall_id' => Zeile::int($z, 'fall_id'), 'ablauf' => Zeile::int($z, 'ablauf'), 'huelle' => Zeile::str($z, 'huelle')];
	}

	public function sitzungVerlaengern(string $markeHash, int $ablauf): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ms_postfach_sitz')->set('ablauf', $qb->createNamedParameter($ablauf, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('marke_hash', $qb->createNamedParameter($markeHash)));
		$qb->executeStatement();
	}

	public function sitzungLoeschen(string $markeHash): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_postfach_sitz')->where($qb->expr()->eq('marke_hash', $qb->createNamedParameter($markeHash)));
		$qb->executeStatement();
	}

	public function sitzungenAufraeumen(int $jetzt): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_postfach_sitz')->where($qb->expr()->lt('ablauf', $qb->createNamedParameter($jetzt, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}
}
