<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\Db\Fall;
use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Db\ProtokollRepo;
use OCA\Meldestelle\Plus\Plus;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Postfach des Melders (Fallnummer + Code). Schutz gegen Raten ohne IP-Bezug (PLAN-A 6.1 Nr. 7):
 * 120 Bit Code, globale Drossel je Kanal, gleiche Antwort und gleicher Rechenweg für unbekannte Nummer und falschen
 * Code, Vergleich mit hash_equals.
 * Keine Sperre je Fall mehr (Prüfung 6 Nr. 128): Bei 120 Bit schützte sie nichts, aber wer die Fallnummer kannte
 * (Bearbeiter, Vertretung, Betroffene), sperrte mit 10 falschen Codes je Viertelstunde den Hinweisgeber aus.
 * Aus demselben Grund sperrt die Kanaldrossel niemanden mit richtigem Code aus: Mit 300 falschen Codes je Stunde ließen
 * sich sonst alle Postfächer eines Kanals dauerhaft blockieren. Greift sie, erfahren es die Admins (höchstens einmal je
 * Kanal und Tag) und falsche Eingaben bekommen die Antwort „drossel“.
 * Sitzung: zufällige Marke (nur ihr Hash gespeichert), 15 Minuten, an genau einen Fall gebunden; der private
 * Melder-Schlüssel liegt nur mit einem aus der Marke abgeleiteten Schlüssel verschlossen in der Sitzung.
 * Die ursprüngliche Meldung wird im Postfach nie wieder angezeigt.
 *
 * @psalm-api
 */
class PostfachDienst {
	public const SITZUNG = 900;

	/**
	 * Ende einer Postfach-Sitzung, auf die nächste Viertelstunde aufgerundet (Prüfung 3 Nr. 83): In der Datenbank
	 * stünde sonst sekundengenau der letzte Zugriff der meldenden Person. Die Sitzung gilt 15 bis 30 Minuten.
	 */
	public static function sitzungsEnde(int $jetzt): int {
		$ende = $jetzt + self::SITZUNG;
		return $ende + (self::SITZUNG - $ende % self::SITZUNG) % self::SITZUNG;
	}
	public const FEHL_JE_STUNDE_KANAL = 300;
	public const NACHRICHTEN_JE_STUNDE = 30;

	public function __construct(
		private FallRepo $faelle,
		private KanalRepo $kanaele,
		private ProtokollRepo $repo,
		private DrosselDienst $drossel,
		private Plus $plus,
		private ITimeFactory $zeit,
		private Bereinigung $bereinigung,
		private AnhangSpeicher $speicher,
		private Benachrichtigung $benachrichtigung,
		private LoeschDienst $loeschen,
	) {
	}

	/**
	 * @return array{ok: bool, marke?: string, grund?: string} grund: falsch | drossel
	 */
	public function anmelden(Kanal $k, string $nummerEingabe, #[\SensitiveParameter] string $code): array {
		$nummer = Krypto::nummerNormalisieren($nummerEingabe);
		$fall = $nummer !== '' ? $this->faelle->findeNummer($nummer) : null;
		if ($fall !== null && $fall->kanalId !== $k->id) {
			$fall = null;
		}
		// Gleicher Rechenweg, egal ob es den Fall gibt
		$gueltigesFormat = Krypto::istCode($code);
		$abgeleitet = Krypto::ausCode($gueltigesFormat ? $code : str_repeat('0', 24));
		$soll = $fall?->melderAuth ?? str_repeat('0', 64);
		$stimmt = hash_equals($soll, $abgeleitet['auth_hash']) && $fall !== null && $gueltigesFormat && $fall->melderAuth !== null;
		$jetzt = $this->zeit->getTime();
		if (!$stimmt) {
			sodium_memzero($abgeleitet['sk']);
			if ($this->drossel->zaehlen('postfach_fehl', $k->id, self::FEHL_JE_STUNDE_KANAL)) {
				$this->drosselMelden($k);
				return ['ok' => false, 'grund' => 'drossel'];
			}
			return ['ok' => false, 'grund' => 'falsch'];
		}
		$marke = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
		$huelle = Krypto::verschluesseln($abgeleitet['sk'], Krypto::markeSchluessel($marke));
		sodium_memzero($abgeleitet['sk']);
		$this->repo->sitzungAnlegen(Krypto::markeHash($marke), $fall->id, self::sitzungsEnde($jetzt), $huelle);
		return ['ok' => true, 'marke' => $marke];
	}

	/**
	 * Postfach-Drossel des Kanals greift: Die Admins erfahren es höchstens einmal je Kanal und Tag (Prüfung 6 Nr. 128).
	 * Sonst bliebe unbemerkt, dass jemand alle Postfächer eines Kanals blockiert.
	 */
	private function drosselMelden(Kanal $k): void {
		if (!$this->drossel->zaehlenTag('postfach_hinweis', $k->id, 1, 1)) {
			$this->benachrichtigung->postfachDrossel($k);
		}
	}

	/**
	 * Sitzung prüfen und verlängern.
	 *
	 * @return array{fall: Fall, sk: string, marke_hash: string}
	 */
	public function sitzung(Kanal $k, #[\SensitiveParameter] string $marke): array {
		if (preg_match('/^[A-Za-z0-9_-]{43}$/', $marke) !== 1) {
			throw Fehler::verboten('sitzung');
		}
		$hash = Krypto::markeHash($marke);
		$s = $this->repo->sitzung($hash);
		$jetzt = $this->zeit->getTime();
		if ($s === null || $s['ablauf'] < $jetzt) {
			if ($s !== null) {
				$this->repo->sitzungLoeschen($hash);
			}
			throw Fehler::verboten('sitzung');
		}
		$fall = $this->faelle->finde($s['fall_id']);
		if ($fall === null || $fall->kanalId !== $k->id) {
			throw Fehler::verboten('sitzung');
		}
		$sk = Krypto::entschluesseln($s['huelle'], Krypto::markeSchluessel($marke));
		$this->repo->sitzungVerlaengern($hash, self::sitzungsEnde($jetzt));
		return ['fall' => $fall, 'sk' => $sk, 'marke_hash' => $hash];
	}

	public function abmelden(#[\SensitiveParameter] string $marke): void {
		if (preg_match('/^[A-Za-z0-9_-]{43}$/', $marke) === 1) {
			$this->repo->sitzungLoeschen(Krypto::markeHash($marke));
		}
	}

	/**
	 * Was der Melder sieht: Status, Eingangstag, Rückmeldefrist, Nachrichten (nicht die Meldung selbst).
	 *
	 * @return array{status: string, eingang: string, rueckmeldung: ?string, rueckmeldung_am: ?string, nachrichten: list<array{von: string, text: string, tag: string, typ: string}>, rueckkanal: bool}
	 */
	public function ansicht(Fall $f, string $sk): array {
		$nachrichten = [];
		$dialog = $this->dialogSchluessel($f, $sk);
		if ($dialog !== null) {
			foreach ($this->faelle->eintraege($f->id, ['an_melder', 'von_melder', 'protokoll', 'bestaetigung']) as $e) {
				try {
					$d = Krypto::jsonEntschluesseln($e['inhalt'], $dialog);
				} catch (KryptoFehler) {
					continue;
				}
				$nachrichten[] = [
					'von' => $e['typ'] === 'von_melder' || $e['typ'] === 'bestaetigung' ? 'ich' : 'stelle',
					'text' => self::textAus($d),
					'tag' => $e['tag'],
					'typ' => $e['typ'],
				];
			}
			sodium_memzero($dialog);
		}
		return [
			'status' => $f->status,
			'eingang' => $f->eingangTag,
			'rueckmeldung' => $f->verlaengertBis ?? $f->rueckmFaellig,
			'rueckmeldung_am' => $f->rueckmTag,
			'nachrichten' => $nachrichten,
			'rueckkanal' => $this->plus->hat('rueckkanal'),
		];
	}

	/**
	 * Antwort des Melders (Plus rueckkanal). Anhänge werden auf dem Server bereinigt und mit dem Dialogschlüssel
	 * verschlüsselt (den Fallschlüssel hat der Server bei Ende-zu-Ende nicht).
	 *
	 * @param list<array{tmp: string, groesse: int}> $dateien
	 * @return int Zahl der Anhänge, aus denen versteckte Daten nicht entfernt werden konnten (z. B. PDF)
	 */
	public function antworten(Kanal $k, Fall $f, string $sk, string $text, array $dateien, bool $bestaetigung = false): int {
		$this->plus->pruefe('rueckkanal');
		$text = trim($text);
		if (($text === '' && $dateien === []) || mb_strlen($text) > MeldungDienst::MAX_TEXT) {
			foreach ($dateien as $d) {
				MeldungDienst::tmpVernichten($d['tmp']);
			}
			throw Fehler::ungueltig('text');
		}
		if ($this->drossel->zaehlen('postfach_nachricht', $f->id, self::NACHRICHTEN_JE_STUNDE)) {
			throw Fehler::konflikt('drossel');
		}
		// Prüfung 4 Nr. 107: erst prüfen, ob es einen Dialog gibt – sonst buchte eine abgelehnte Antwort das Tagesbudget
		$dialog = $this->dialogSchluessel($f, $sk);
		if ($dialog === null) {
			throw Fehler::verboten('kein_dialog');
		}
		// Anzahl, Einzelgröße (auch gegen memory_limit: Klartext wird hier bereinigt) und Summe
		$fehler = MeldungDienst::dateienFehler($k, array_map(fn (array $d) => $d['groesse'], $dateien), true);
		$groessen = array_map(fn (array $d) => $d['groesse'], $dateien);
		if ($fehler === null && array_sum($groessen) > 0) {
			// Tagesgrenze je Kanal gilt auch für Antworten im Postfach (Prüfung 2 Nr. 38)
			$mb = intdiv(array_sum($groessen) + 1048575, 1048576);
			if ($this->drossel->tagesGrenzeUeberschritten('anhang_mb', $k->id, $mb, $k->einstellungInt('anhang_mb_je_tag', MeldungDienst::ANHANG_MB_JE_TAG))) {
				$fehler = 'anhang_tag';
			}
		}
		if ($fehler !== null) {
			throw Fehler::ungueltig($fehler);
		}
		$max = MeldungDienst::klartextGrenze();
		$jetzt = $this->zeit->getTime();
		$heute = Tage::ausZeit($jetzt);
		$stunde = $jetzt - ($jetzt % 3600);
		// Nachricht und Anhänge gehören zusammen: Scheitert ein Anhang (Dateityp, Speicher), bleibt nichts Halbes stehen
		// und die meldende Person erfährt es. Vorher fiel ein nicht erlaubter Anhang still weg, trotz „gesendet“.
		$geschrieben = [];
		try {
			/** @var int $nichtBereinigt */
			$nichtBereinigt = $this->faelle->transaktion(function () use ($k, $f, $bestaetigung, $text, $dialog, $heute, $stunde, $dateien, $max, &$geschrieben): int {
				$eintrag = $this->faelle->eintragAnlegen($f->id, $bestaetigung ? 'bestaetigung' : 'von_melder', null, 'dialog', $f->gen, Krypto::jsonVerschluesseln(['v' => 1, 'text' => $text], $dialog), $heute, $stunde);
				return $this->anhaengeSpeichern($k, $f, $eintrag, $dateien, $dialog, $max, $geschrieben);
			});
		} catch (\Throwable $t) {
			// Datenbank ist zurückgerollt; schon geschriebene Dateien ebenfalls entfernen
			foreach ($geschrieben as $id) {
				$this->speicher->loeschen($k->id, $f->id, $id);
			}
			throw $t;
		} finally {
			sodium_memzero($dialog);
		}
		// frisch laden: Große Anhänge dauern, in der Zeit kann die Stelle den Fall geändert haben
		$f = $this->faelle->finde($f->id) ?? $f;
		$f->ungelesen = true;
		// Nachricht des Melders ist eine Verarbeitung: Löschdatum ggf. nachziehen (AT § 8 Abs. 11 HSchG)
		$this->loeschen->verarbeitet($f, $k, $heute);
		// nur volle Stunde (wie Eintrag und Eingang): keine sekundengenaue Spur der Melder-Aktion
		$f->updatedAt = $stunde;
		if ($f->status === Fall::RUECKFRAGE) {
			$f->status = Fall::BEARBEITUNG;
		}
		$this->faelle->speichern($f);
		$this->benachrichtigung->nachrichtVomMelder($k, $f);
		return $nichtBereinigt;
	}

	/**
	 * Anhänge einer Antwort: eine Datei nach der anderen lesen, vernichten, bereinigen und verschlüsselt streamen
	 * (Klartext nur einmal im Speicher).
	 *
	 * @param list<array{tmp: string, groesse: int}> $dateien
	 * @param list<int> $geschrieben IDs der schon gespeicherten Anhänge (für das Aufräumen nach einem Fehler)
	 * @return int Zahl der nicht bereinigten Anhänge
	 */
	private function anhaengeSpeichern(Kanal $k, Fall $f, int $eintrag, array $dateien, string $dialog, int $max, array &$geschrieben): int {
		$typen = $k->einstellungListe('typen');
		$nr = count($this->faelle->anhaenge($f->id));
		$nichtBereinigt = 0;
		foreach ($dateien as $d) {
			$roh = is_file($d['tmp']) && filesize($d['tmp']) <= $max ? file_get_contents($d['tmp']) : false;
			MeldungDienst::tmpVernichten($d['tmp']);
			if ($roh === false) {
				throw Fehler::ungueltig('anhang');
			}
			if (!in_array(Bereinigung::typ($roh), $typen, true) && !in_array('andere', $typen, true)) {
				sodium_memzero($roh);
				throw Fehler::ungueltig('anhang_typ');
			}
			$b = $this->bereinigung->bereinigen($roh);
			sodium_memzero($roh);
			if ($b['status'] === Bereinigung::NICHT) {
				$nichtBereinigt++;
			}
			$nr++;
			$c = MeldungDienst::dateiStrom($b['daten'], $dialog);
			try {
				$id = $this->faelle->anhangAnlegen($f->id, $eintrag, 'dialog', $f->gen, strlen($b['daten']), Krypto::jsonVerschluesseln(['v' => 1, 'name' => 'Anhang-' . $nr . '.' . $b['endung'], 'typ' => $b['typ'], 'status' => $b['status']], $dialog));
				$geschrieben[] = $id;
				$this->faelle->anhangPfad($id, $this->speicher->schreiben($k->id, $f->id, $id, $c));
			} finally {
				AnhangSpeicher::schliessen($c);
			}
		}
		return $nichtBereinigt;
	}

	/**
	 * Anhänge, die der Melder sehen darf: nur die mit Dialogschlüssel (eigene und die der Stelle).
	 *
	 * @return list<array{id: int, eintrag_id: ?int, groesse: int}>
	 */
	public function anhaengeFuerMelder(Fall $f): array {
		$aus = [];
		foreach ($this->faelle->anhaenge($f->id) as $a) {
			if ($a['schl_art'] === 'dialog') {
				$aus[] = ['id' => $a['id'], 'eintrag_id' => $a['eintrag_id'], 'groesse' => $a['groesse']];
			}
		}
		return $aus;
	}

	/** @return array{strom: resource, name: string} Stream mit dem Klartext (php://memory), der Aufrufer gibt ihn aus */
	public function anhangFuerMelder(Fall $f, string $sk, int $id): array {
		$dialog = $this->dialogSchluessel($f, $sk);
		if ($dialog === null) {
			throw Fehler::nichtGefunden();
		}
		try {
			foreach ($this->faelle->anhaenge($f->id) as $a) {
				if ($a['id'] !== $id || $a['schl_art'] !== 'dialog') {
					continue;
				}
				$meta = Krypto::jsonEntschluesseln($a['meta'], $dialog);
				// Chiffrat aus der Datei streamen, Klartext genau einmal im Speicher (vorher etwa viermal: ein Speicherabbruch
				// landete mit IP im Log, Prüfung 2 Nr. 35). Ganz entschlüsselt und geprüft, bevor etwas gesendet wird.
				$ein = $this->speicher->oeffnen($f->kanalId, $f->id, $a['id']);
				$aus = fopen('php://memory', 'w+b');
				if ($aus === false) {
					fclose($ein);
					throw Fehler::nichtGefunden();
				}
				try {
					Krypto::dateiEntschluesseln($ein, $aus, $dialog);
				} catch (KryptoFehler $e) {
					fclose($aus);
					throw $e;
				} finally {
					fclose($ein);
				}
				rewind($aus);
				$name = (string)preg_replace('/[^A-Za-z0-9._-]/', '_', self::textAus($meta, 'name')) ?: 'Anhang';
				return ['strom' => $aus, 'name' => $name];
			}
		} catch (KryptoFehler) {
		} finally {
			sodium_memzero($dialog);
		}
		throw Fehler::nichtGefunden();
	}

	private function dialogSchluessel(Fall $f, string $sk): ?string {
		foreach ($this->faelle->huellen($f->id) as $h) {
			if ($h['empf_typ'] === 'melder' && $h['art'] === 'dialog') {
				try {
					return Krypto::oeffnen($h['huelle'], $sk);
				} catch (KryptoFehler) {
					return null;
				}
			}
		}
		return null;
	}

	public function kanal(string $token): ?Kanal {
		return $this->kanaele->findeToken($token);
	}

	/** @param array<array-key, mixed> $d */
	private static function textAus(array $d, string $feld = 'text'): string {
		/** @var mixed $v */
		$v = $d[$feld] ?? null;
		return is_string($v) ? $v : '';
	}
}
