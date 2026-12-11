<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\AppInfo\Application;
use OCA\Meldestelle\Db\Zeile;
use OCA\Meldestelle\Lizenz\Anker;
use OCA\Meldestelle\Lizenz\AnkerSchluessel;
use OCA\Meldestelle\Lizenz\LizenzFehler;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\IAppConfig;
use OCP\IDBConnection;

/**
 * Tagesnachweis über das Bearbeitungsprotokoll (gratis), mit Plus „anker“ extern verankert.
 *
 * Je abgeschlossenem UTC-Tag eine Zeile: Bereich der Protokoll-IDs, Zahl der Einträge, Digest über die Hashes der
 * einzelnen Einträge (die Hashes stehen in ms_nachweis_eintrag) und ein Kopf, der den Kopf des Vortags einschließt
 * (Kette). Mit Plus geht der Kopf an den Anker-Dienst (Kette „nachweis“, SCHNITTSTELLE 3.13) und kommt mit signierter
 * Serverzeit zurück; eine Quittung gilt nur, wenn sie am Tag selbst oder höchstens neun Tage danach ausgestellt wurde.
 *
 * Was die Prüfung erkennt (Prüfung Plus-Server, Befunde 2–5, 7, 10):
 * - geänderte, eingefügte oder rückdatierte Einträge, auch an Tagen, an denen andere Einträge gelöscht wurden
 *   (Hash je Eintrag);
 * - gelöschte Einträge vor Ablauf der kürzesten Aufbewahrungsfrist (ein Jahr); später gelöschte gelten als
 *   „nach Frist gelöscht“;
 * - eine neu gerechnete, gekürzte oder neu begonnene Kette: Quittungen passen nicht mehr, und welche Tage schon
 *   verankert waren, steht zusätzlich in einer Datei außerhalb der Datenbank (appdata/nachweis/verankert.json) –
 *   wer Quittungen aus der Datenbank entfernt, fällt auf;
 * - Quittungen, die sich nicht prüfen lassen (unbekannter Schlüssel, kein gültiger Umschlag): Abweichung.
 * Ohne Plus ist die Kette nur rechnerisch geprüft: Wer Datenbank-Zugriff hat, kann sie neu rechnen.
 *
 * Gesendet wird nur der Kopf (Hash), Tag, laufende Nummer und Kettenname – keine Inhalte, keine Fallnummern, keine
 * Personendaten. Einzeln abschaltbar (Einstellung nachweis_anker).
 *
 * @psalm-api
 */
class NachweisDienst {
	public const KETTE = 'nachweis';
	private const NULL_KOPF = '0000000000000000000000000000000000000000000000000000000000000000';
	/** höchstens so viele Tage auf einmal nachtragen (z. B. nach langer Pause des Cron) */
	private const MAX_TAGE = 60;
	/** Zeilen je Block beim Prüfen */
	private const BLOCK = 200;
	/** Uhrabweichung, ab der ein Eintrag als rückdatiert gilt */
	private const RUECK_TOLERANZ = 3600;
	/** Anker werden für Tage der letzten so vielen Tage geholt (der Server nimmt höchstens 8 Tage zurück an) */
	private const ANKER_TAGE = 7;
	private const VERZEICHNIS = 'verankert.json';

	public function __construct(
		private IDBConnection $db,
		private ITimeFactory $zeit,
		private IAppConfig $appConfig,
		private ?Anker $anker = null,
		private ?AnkerSchluessel $ankerSchluessel = null,
		private ?IAppData $appData = null,
	) {
	}

	/** Zeitstempel holen (Plus „anker“ und Schalter an, Standard: an). */
	public function ankerAn(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, 'nachweis_anker', true);
	}

	/**
	 * Alle abgeschlossenen Tage bis gestern versiegeln (fehlende nachtragen) und, mit Plus, verankern.
	 *
	 * @return int Zahl neu versiegelter Tage
	 */
	public function siegeln(): int {
		$heuteBeginn = intdiv($this->zeit->getTime(), 86400) * 86400;
		$letzte = $this->letzte();
		if ($letzte === null) {
			// Erster Lauf: ab dem Tag des ältesten Eintrags, höchstens MAX_TAGE zurück; ohne Einträge ab gestern
			$erste = $this->ersterEintragZeit();
			$start = $erste === null ? $heuteBeginn - 86400 : max(intdiv($erste, 86400) * 86400, $heuteBeginn - self::MAX_TAGE * 86400);
			$seq = 0;
			$kopf = self::NULL_KOPF;
			$abId = 0;
		} else {
			$start = (new \DateTimeImmutable($letzte['tag'] . ' 00:00:00', new \DateTimeZone('UTC')))->getTimestamp() + 86400;
			$start = max($start, $heuteBeginn - self::MAX_TAGE * 86400);
			$seq = $letzte['seq'];
			$kopf = $letzte['kopf'];
			$abId = $letzte['bis_id'];
		}
		$neu = 0;
		for ($t = $start; $t < $heuteBeginn; $t += 86400) {
			$tag = gmdate('Y-m-d', $t);
			$eintraege = $this->tagLesen($abId, $t + 86400);
			[$von, $bis, $anzahl, $digest] = self::zusammenfassen($eintraege);
			$seq++;
			$kopf = self::kopf($kopf, $tag, $seq, $von, $bis, $anzahl, $digest);
			$this->db->beginTransaction();
			try {
				$qb = $this->db->getQueryBuilder();
				$qb->insert('ms_nachweis')->values([
					'seq' => $qb->createNamedParameter($seq, IQueryBuilder::PARAM_INT),
					'tag' => $qb->createNamedParameter($tag),
					'von_id' => $qb->createNamedParameter($von, IQueryBuilder::PARAM_INT),
					'bis_id' => $qb->createNamedParameter($bis, IQueryBuilder::PARAM_INT),
					'anzahl' => $qb->createNamedParameter($anzahl, IQueryBuilder::PARAM_INT),
					'digest' => $qb->createNamedParameter($digest),
					'kopf' => $qb->createNamedParameter($kopf),
					'zeit' => $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT),
				])->executeStatement();
				foreach ($eintraege as $id => $h) {
					$e = $this->db->getQueryBuilder();
					$e->insert('ms_nachweis_eintrag')->values([
						'seq' => $e->createNamedParameter($seq, IQueryBuilder::PARAM_INT),
						'protokoll_id' => $e->createNamedParameter($id, IQueryBuilder::PARAM_INT),
						'zeit' => $e->createNamedParameter($h['zeit'], IQueryBuilder::PARAM_INT),
						'hash' => $e->createNamedParameter($h['hash']),
					])->executeStatement();
				}
				$this->db->commit();
			} catch (\OCP\DB\Exception $e) {
				$this->db->rollBack();
				if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					return $neu; // paralleler Lauf war schneller
				}
				throw $e;
			}
			$abId = max($abId, $bis);
			$neu++;
		}
		$this->verankern();
		return $neu;
	}

	/**
	 * Zeilen der letzten 7 Tage ohne Beleg verankern (neue und nach Ausfall des Servers). Nach einem Netz- oder
	 * Serverfehler höchstens alle 6 Stunden ein neuer Versuch; eine Zeile, die der Server dauerhaft ablehnt (Platz
	 * vergeben, Tag zu alt), wird übersprungen und nicht wieder versucht (Befund 9).
	 *
	 * @return int Zahl neuer Belege
	 */
	public function verankern(): int {
		if ($this->anker === null || !$this->ankerAn() || !$this->anker->moeglich()) {
			return 0;
		}
		$jetzt = $this->zeit->getTime();
		$fehlerAm = $this->appConfig->getValueInt(Application::APP_ID, 'nachweis_fehler_am', 0, true);
		if ($fehlerAm > 0 && $jetzt - $fehlerAm < 6 * 3600 && $jetzt >= $fehlerAm) {
			return 0;
		}
		$verz = $this->verzeichnisLesen();
		$aufgegeben = is_array($verz) ? $verz['aufgegeben'] : [];
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'tag', 'seq', 'kopf')->from('ms_nachweis')
			->where($qb->expr()->isNull('beleg'))
			->andWhere($qb->expr()->gte('tag', $qb->createNamedParameter(gmdate('Y-m-d', $jetzt - self::ANKER_TAGE * 86400))))
			->orderBy('seq', 'ASC')->setMaxResults(16);
		$n = 0;
		$versucht = 0;
		foreach (Zeile::alle($qb->executeQuery()) as $z) {
			$seq = Zeile::int($z, 'seq');
			if (self::enthaelt($aufgegeben, $seq) || $versucht >= 8) {
				continue;
			}
			$versucht++;
			$u = null;
			try {
				$u = $this->anker->verankern(self::KETTE, Zeile::str($z, 'tag'), $seq, Zeile::str($z, 'kopf'));
			} catch (LizenzFehler $e) {
				$this->appConfig->setValueString(Application::APP_ID, 'nachweis_fehler', substr($e->grund . ($e->detail !== '' ? ':' . $e->detail : ''), 0, 64), true);
				if ($e->grund === 'anker_abgelehnt' && in_array($e->detail, ['anker_vergeben', 'anker_tag'], true)) {
					$this->verzeichnisMerken('aufgegeben', $seq);
					continue;
				}
				$this->appConfig->setValueInt(Application::APP_ID, 'nachweis_fehler_am', $jetzt, true);
				return $n;
			} catch (\InvalidArgumentException) {
				continue;
			}
			$j = json_encode($u, JSON_UNESCAPED_SLASHES);
			if ($j === false) {
				continue;
			}
			$up = $this->db->getQueryBuilder();
			$up->update('ms_nachweis')->set('beleg', $up->createNamedParameter($j))
				->where($up->expr()->eq('id', $up->createNamedParameter(Zeile::int($z, 'id'), IQueryBuilder::PARAM_INT)))
				->andWhere($up->expr()->isNull('beleg'))
				->executeStatement();
			$this->verzeichnisMerken('verankert', $seq);
			$n++;
		}
		$this->appConfig->deleteKey(Application::APP_ID, 'nachweis_fehler_am');
		if ($n > 0) {
			$this->appConfig->deleteKey(Application::APP_ID, 'nachweis_fehler');
		}
		return $n;
	}

	/**
	 * Nachweis prüfen, in Blöcken über alle Zeilen.
	 *
	 * abweichung: Tage mit geändertem, eingefügtem, rückdatiertem oder zu früh gelöschtem Eintrag, falsch gerechnetem
	 * Kopf, ungültiger oder entfernter Quittung; nicht_pruefbar: Quittungen mit unbekanntem Schlüssel (App
	 * aktualisieren), zählen ebenfalls als Abweichung. ohne_beleg: Tage ohne Zeitstempel, die nie verankert waren
	 * (ohne Plus, Server lange nicht erreichbar) – Hinweis, keine Abweichung. belegt_bis/beleg_zeit: letzter Tag mit
	 * gültiger Quittung und deren Serverzeit.
	 *
	 * hinweise: 'gekuerzt' (Kette hat weniger Tage, als schon verankert waren), 'verzeichnis_unlesbar' – beides ist eine
	 * Abweichung, kette_ok ist dann false.
	 *
	 * @return array{tage: int, verankert: int, ohne_beleg: int, geloescht: list<string>, abweichung: list<string>, nicht_pruefbar: list<string>, hinweise: list<string>, kette_ok: bool, letzter: ?string, belegt_bis: ?string, beleg_zeit: ?string, verzeichnis_neu: bool, fehler: ?string}
	 */
	public function pruefen(): array {
		$jetzt = $this->zeit->getTime();
		$fristGrenze = $jetzt - ProfilDienst::MINDEST['protokoll_jahre'] * 365 * 86400;
		$verz = $this->verzeichnisLesen();
		$abw = [];
		$hinweise = [];
		$verzeichnisNeu = false;
		if ($verz === false) {
			$hinweise[] = 'verzeichnis_unlesbar';
			$verz = ['verankert' => [], 'aufgegeben' => []];
		} elseif ($verz === null) {
			$verzeichnisNeu = true; // erste Prüfung oder Datei fehlt: aus den gültigen Quittungen neu anlegen (unten)
			$verz = ['verankert' => [], 'aufgegeben' => []];
		}
		$gueltigeSeqs = [];
		$kopf = self::NULL_KOPF;
		$erwartet = 1;
		$ketteOk = true;
		$tage = 0;
		$verankert = 0;
		$ohneBeleg = 0;
		$geloescht = [];
		$nichtPruefbar = [];
		$abId = 0;
		$vorTag = null;
		$letzter = null;
		$belegtBis = null;
		$belegZeit = null;
		$maxSeq = 0;
		for ($ab = 0; ; $ab += self::BLOCK) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from('ms_nachweis')->orderBy('seq', 'ASC')->setFirstResult($ab)->setMaxResults(self::BLOCK);
			$zeilen = Zeile::alle($qb->executeQuery());
			foreach ($zeilen as $z) {
				$tag = Zeile::str($z, 'tag');
				$seq = Zeile::int($z, 'seq');
				$von = Zeile::int($z, 'von_id');
				$bis = Zeile::int($z, 'bis_id');
				$anzahl = Zeile::int($z, 'anzahl');
				$digest = Zeile::str($z, 'digest');
				$gespeichert = Zeile::str($z, 'kopf');
				$maxSeq = max($maxSeq, $seq);
				// Kette: beginnt bei 1, lückenlos, jeder Kopf richtig gerechnet (Befund 3)
				if ($seq !== $erwartet) {
					$ketteOk = false;
					$abw[] = $tag;
				}
				if (!hash_equals(self::kopf($kopf, $tag, $seq, $von, $bis, $anzahl, $digest), $gespeichert)) {
					$ketteOk = false;
					$abw[] = $tag;
				}
				$kopf = $gespeichert;
				$erwartet = $seq + 1;
				// Quittung (Befunde 1–3)
				$beleg = Zeile::strN($z, 'beleg');
				if ($beleg !== null) {
					$zustand = $this->belegZustand($beleg, $tag, $seq, $gespeichert);
					if ($zustand === 'unbekannt') {
						$nichtPruefbar[] = $tag;
					} elseif (is_array($zustand)) {
						$verankert++;
						$gueltigeSeqs[] = $seq;
						$belegtBis = $tag;
						/** @var mixed $zeitRoh */
						$zeitRoh = $zustand['zeit'] ?? null;
						$belegZeit = is_string($zeitRoh) ? $zeitRoh : null;
					} else {
						$abw[] = $tag;
					}
				} elseif (self::enthaelt($verz['verankert'], $seq)) {
					$abw[] = $tag; // war verankert, Quittung entfernt
				} else {
					$ohneBeleg++;
				}
				// Einträge (Befunde 4, 5, 7)
				if (!$this->eintraegePruefen($seq, $tag, $von, $bis, $anzahl, $digest, $abId, $vorTag, $fristGrenze, $geloescht)) {
					$abw[] = $tag;
				}
				$abId = max($abId, $bis);
				$vorTag = $tag;
				$letzter = $tag;
				$tage++;
			}
			if (count($zeilen) < self::BLOCK) {
				break;
			}
		}
		// Verzeichnis: höher verankerte Nummern als die Kette hat = gekürzte Kette
		$hoechste = 0;
		foreach ($verz['verankert'] as [, $b]) {
			$hoechste = max($hoechste, $b);
		}
		if ($hoechste > $maxSeq) {
			$hinweise[] = 'gekuerzt';
		}
		if ($hinweise !== []) {
			$ketteOk = false;
		}
		if ($verzeichnisNeu && $gueltigeSeqs !== []) {
			foreach ($gueltigeSeqs as $s) {
				$this->verzeichnisMerken('verankert', $s);
			}
		}
		return [
			'tage' => $tage,
			'verankert' => $verankert,
			'ohne_beleg' => $ohneBeleg,
			'geloescht' => $geloescht,
			'abweichung' => array_values(array_unique(array_merge($abw, $nichtPruefbar))),
			'nicht_pruefbar' => $nichtPruefbar,
			'hinweise' => $hinweise,
			'kette_ok' => $ketteOk,
			'letzter' => $letzter,
			'belegt_bis' => $belegtBis,
			'beleg_zeit' => $belegZeit,
			'verzeichnis_neu' => $verzeichnisNeu && $gueltigeSeqs !== [],
			'fehler' => $this->letzterFehler(),
		];
	}

	/**
	 * Letzte Tage für die Verwaltung; „verankert“ nur mit gültiger Quittung (Befund 2).
	 *
	 * @return list<array{tag: string, anzahl: int, verankert: bool}>
	 */
	public function liste(int $grenze = 30): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('tag', 'seq', 'kopf', 'anzahl', 'beleg')->from('ms_nachweis')->orderBy('seq', 'DESC')->setMaxResults($grenze);
		return array_map(function (array $z): array {
			$beleg = Zeile::strN($z, 'beleg');
			return [
				'tag' => Zeile::str($z, 'tag'),
				'anzahl' => Zeile::int($z, 'anzahl'),
				'verankert' => $beleg !== null && is_array($this->belegZustand($beleg, Zeile::str($z, 'tag'), Zeile::int($z, 'seq'), Zeile::str($z, 'kopf'))),
			];
		}, Zeile::alle($qb->executeQuery()));
	}

	public function letzterFehler(): ?string {
		$f = $this->appConfig->getValueString(Application::APP_ID, 'nachweis_fehler', '', true);
		return $f === '' ? null : $f;
	}

	public static function kopf(string $vorher, string $tag, int $seq, int $von, int $bis, int $anzahl, string $digest): string {
		return hash('sha256', "nh-meldestelle-nachweis-v1\n" . $vorher . "\n" . $tag . "\n" . $seq . "\n" . $von . "\n" . $bis . "\n" . $anzahl . "\n" . $digest);
	}

	/**
	 * Hash eines Protokolleintrags (Felder mit \x1f getrennt; Texte als SHA-256).
	 *
	 * @param array<string, mixed> $z
	 */
	public static function eintragHash(array $z): string {
		return hash('sha256', implode("\x1f", [
			(string)Zeile::int($z, 'id'), (string)Zeile::int($z, 'kanal_id'), Zeile::strN($z, 'fall_nummer') ?? '', Zeile::strN($z, 'user_id') ?? '',
			Zeile::str($z, 'aktion'), (string)Zeile::int($z, 'zeit'),
			hash('sha256', Zeile::strN($z, 'betrifft') ?? ''), hash('sha256', Zeile::strN($z, 'details') ?? ''),
		]));
	}

	/**
	 * Digest eines Tages aus ID, Zeit und Hash seiner Einträge (ID aufsteigend). Die Zeit steht mit drin, damit die
	 * gespeicherte Zeit (Grundlage für „nach Frist gelöscht“) nicht unbemerkt geändert werden kann.
	 *
	 * @param array<int, array{zeit: int, hash: string}> $eintraege ID => Zeit und Hash
	 */
	public static function digest(array $eintraege): string {
		ksort($eintraege);
		$h = hash_init('sha256');
		foreach ($eintraege as $id => $e) {
			hash_update($h, $id . "\x1f" . $e['zeit'] . "\x1f" . $e['hash'] . "\n");
		}
		return hash_final($h);
	}

	/**
	 * Quittung einer Zeile: Daten bei gültiger Quittung, 'unbekannt' bei unbekanntem Anker-Schlüssel, sonst false.
	 *
	 * @return array<array-key, mixed>|'unbekannt'|false
	 */
	private function belegZustand(string $beleg, string $tag, int $seq, string $kopf): array|string|false {
		$u = json_decode($beleg, true);
		$kid = is_array($u) ? ($u['kid'] ?? null) : null;
		if (!is_array($u) || !is_string($kid) || $this->anker === null) {
			return false;
		}
		if ($this->ankerSchluessel !== null && $this->ankerSchluessel->fuer($kid) === null) {
			return 'unbekannt';
		}
		return $this->anker->pruefen($u, self::KETTE, $tag, $seq, $kopf) ?? false;
	}

	/**
	 * Einträge eines versiegelten Tages gegen die gespeicherten Hashes prüfen.
	 *
	 * @param list<string> $geloescht wird um den Tag ergänzt, wenn Einträge nach Ablauf der Frist fehlen
	 * @return bool false = Abweichung
	 */
	private function eintraegePruefen(int $seq, string $tag, int $von, int $bis, int $anzahl, string $digest, int $abId, ?string $vorTag, int $fristGrenze, array &$geloescht): bool {
		$q = $this->db->getQueryBuilder();
		$q->select('protokoll_id', 'zeit', 'hash')->from('ms_nachweis_eintrag')
			->where($q->expr()->eq('seq', $q->createNamedParameter($seq, IQueryBuilder::PARAM_INT)));
		$gespeichert = [];
		foreach (Zeile::alle($q->executeQuery()) as $e) {
			$gespeichert[Zeile::int($e, 'protokoll_id')] = ['zeit' => Zeile::int($e, 'zeit'), 'hash' => Zeile::str($e, 'hash')];
		}
		// gespeicherte Hashes müssen den versiegelten Tag ergeben
		$ids = array_keys($gespeichert);
		if (count($gespeichert) !== $anzahl || !hash_equals($digest, self::digest($gespeichert))
			|| ($anzahl > 0 && $ids !== [] && (min($ids) !== $von || max($ids) !== $bis))) {
			return false;
		}
		$tagBeginn = (int)gmmktime(0, 0, 0, (int)substr($tag, 5, 2), (int)substr($tag, 8, 2), (int)substr($tag, 0, 4));
		// Rückdatiert prüfen nur, wenn der Vortag regulär versiegelt wurde (nicht erste Zeile, keine Cron-Pause)
		$rueckPruefen = $vorTag !== null && gmdate('Y-m-d', $tagBeginn - 86400) === $vorTag;
		$ok = true;
		$fehlend = $gespeichert;
		foreach ($this->bereichLesen($abId, max($bis, $abId)) as $z) {
			$id = Zeile::int($z, 'id');
			if (!isset($gespeichert[$id]) || !hash_equals($gespeichert[$id]['hash'], self::eintragHash($z))) {
				$ok = false; // eingefügt oder geändert
				continue;
			}
			unset($fehlend[$id]);
			if ($rueckPruefen && Zeile::int($z, 'zeit') < $tagBeginn - self::RUECK_TOLERANZ) {
				$ok = false; // nachträglich mit altem Datum eingefügt (Befund 5)
			}
		}
		if ($fehlend !== []) {
			// fehlende Einträge: erlaubt nur, wenn jeder älter ist als die kürzeste Aufbewahrungsfrist (Befund 4)
			foreach ($fehlend as $e) {
				if ($e['zeit'] >= $fristGrenze) {
					return false;
				}
			}
			$geloescht[] = $tag;
		}
		return $ok;
	}

	/** @return array{tag: string, seq: int, kopf: string, bis_id: int}|null */
	private function letzte(): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('tag', 'seq', 'kopf')->from('ms_nachweis')->orderBy('seq', 'DESC')->setMaxResults(1);
		$z = Zeile::eine($qb->executeQuery());
		if ($z === null) {
			return null;
		}
		$m = $this->db->getQueryBuilder();
		$m->selectAlias($m->func()->max('bis_id'), 'b')->from('ms_nachweis');
		$b = Zeile::eine($m->executeQuery());
		return ['tag' => Zeile::str($z, 'tag'), 'seq' => Zeile::int($z, 'seq'), 'kopf' => Zeile::str($z, 'kopf'), 'bis_id' => $b === null ? 0 : Zeile::int($b, 'b')];
	}

	private function ersterEintragZeit(): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->min('zeit'), 'z')->from('ms_protokoll');
		$z = Zeile::eine($qb->executeQuery());
		return $z === null || ($z['z'] ?? null) === null ? null : Zeile::int($z, 'z');
	}

	/**
	 * Einträge eines Tages, nur über IDs geschnitten (Befund 7): bis = höchste ID über $abId mit Zeit vor Tagesende,
	 * dann alle IDs in ($abId, bis], gleich welche Zeit sie tragen. So lesen Versiegeln und Prüfen denselben Bereich.
	 *
	 * @return array<int, array{zeit: int, hash: string}> ID => Zeit und Hash
	 */
	private function tagLesen(int $abId, int $bisZeit): array {
		$m = $this->db->getQueryBuilder();
		$m->selectAlias($m->func()->max('id'), 'b')->from('ms_protokoll')
			->where($m->expr()->gt('id', $m->createNamedParameter($abId, IQueryBuilder::PARAM_INT)))
			->andWhere($m->expr()->lt('zeit', $m->createNamedParameter($bisZeit, IQueryBuilder::PARAM_INT)));
		$b = Zeile::eine($m->executeQuery());
		if ($b === null || ($b['b'] ?? null) === null) {
			return [];
		}
		$aus = [];
		foreach ($this->bereichLesen($abId, Zeile::int($b, 'b')) as $z) {
			$aus[Zeile::int($z, 'id')] = ['zeit' => Zeile::int($z, 'zeit'), 'hash' => self::eintragHash($z)];
		}
		return $aus;
	}

	/**
	 * @param array<int, array{zeit: int, hash: string}> $eintraege
	 * @return array{int, int, int, string} von-ID, bis-ID, Zahl, Digest
	 */
	private static function zusammenfassen(array $eintraege): array {
		$ids = array_keys($eintraege);
		return [$ids === [] ? 0 : min($ids), $ids === [] ? 0 : max($ids), count($eintraege), self::digest($eintraege)];
	}

	/** @return list<array<string, mixed>> */
	private function bereichLesen(int $abId, int $bisId): array {
		if ($bisId <= $abId) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_protokoll')
			->where($qb->expr()->gt('id', $qb->createNamedParameter($abId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('id', $qb->createNamedParameter($bisId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return Zeile::alle($qb->executeQuery());
	}

	// ----- Verzeichnis verankerter Nummern (appdata, außerhalb der Datenbank) -----

	/** Nur zusammen mit allen Nachweis-Zeilen („Alle Daten löschen“). */
	public function verzeichnisLoeschen(): void {
		try {
			$this->appData?->getFolder('nachweis')->delete();
		} catch (NotFoundException) {
		}
		$this->appConfig->deleteKey(Application::APP_ID, 'nachweis_fehler');
		$this->appConfig->deleteKey(Application::APP_ID, 'nachweis_fehler_am');
	}

	/**
	 * @return array{verankert: list<array{int, int}>, aufgegeben: list<array{int, int}>}|null|false null = keine Datei, false = unlesbar
	 */
	private function verzeichnisLesen(): array|null|false {
		if ($this->appData === null) {
			return null;
		}
		try {
			$inhalt = $this->appData->getFolder('nachweis')->getFile(self::VERZEICHNIS)->getContent();
		} catch (NotFoundException) {
			return null;
		} catch (\Throwable) {
			return false;
		}
		$d = json_decode($inhalt, true);
		if (!is_array($d) || ($d['v'] ?? null) !== 1) {
			return false;
		}
		/** @var array{verankert: list<array{int, int}>, aufgegeben: list<array{int, int}>} $aus */
		$aus = ['verankert' => [], 'aufgegeben' => []];
		foreach (['verankert', 'aufgegeben'] as $k) {
			$liste = $d[$k] ?? null;
			if (!is_array($liste)) {
				return false;
			}
			/** @psalm-suppress MixedAssignment Elemente werden unten einzeln geprüft */
			foreach ($liste as $b) {
				$x = is_array($b) ? ($b[0] ?? null) : null;
				$y = is_array($b) ? ($b[1] ?? null) : null;
				if (!is_array($b) || count($b) !== 2 || !is_int($x) || !is_int($y) || $x > $y) {
					return false;
				}
				$aus[$k][] = [$x, $y];
			}
		}
		return $aus;
	}

	/** @param 'verankert'|'aufgegeben' $art */
	private function verzeichnisMerken(string $art, int $seq): void {
		if ($this->appData === null) {
			return;
		}
		$d = $this->verzeichnisLesen();
		if ($d === false) {
			return; // unlesbar: nicht überschreiben, die Prüfung meldet es
		}
		$d ??= ['verankert' => [], 'aufgegeben' => []];
		if (self::enthaelt($d[$art], $seq)) {
			return;
		}
		$d[$art] = self::hinzufuegen($d[$art], $seq);
		try {
			try {
				$ordner = $this->appData->getFolder('nachweis');
			} catch (NotFoundException) {
				$ordner = $this->appData->newFolder('nachweis');
			}
			$json = (string)json_encode(['v' => 1] + $d);
			if ($ordner->fileExists(self::VERZEICHNIS)) {
				$ordner->getFile(self::VERZEICHNIS)->putContent($json);
			} else {
				$ordner->newFile(self::VERZEICHNIS, $json);
			}
		} catch (\Throwable) {
			// Ablage nicht schreibbar: Quittung bleibt in der Datenbank, die nächste Prüfung legt das Verzeichnis an
		}
	}

	/** @param list<array{int, int}> $bereiche */
	private static function enthaelt(array $bereiche, int $seq): bool {
		foreach ($bereiche as [$a, $b]) {
			if ($seq >= $a && $seq <= $b) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param list<array{int, int}> $bereiche
	 * @return list<array{int, int}>
	 */
	private static function hinzufuegen(array $bereiche, int $seq): array {
		$bereiche[] = [$seq, $seq];
		usort($bereiche, fn (array $x, array $y): int => $x[0] <=> $y[0]);
		/** @var list<array{int, int}> $aus */
		$aus = [];
		foreach ($bereiche as $b) {
			$n = count($aus);
			if ($n > 0 && $b[0] <= $aus[$n - 1][1] + 1) {
				$aus[$n - 1][1] = max($aus[$n - 1][1], $b[1]);
			} else {
				$aus[] = $b;
			}
		}
		/** @var list<array{int, int}> $ergebnis */
		$ergebnis = $aus;
		return $ergebnis;
	}
}
