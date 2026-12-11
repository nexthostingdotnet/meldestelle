<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\Db\Fall;
use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Plus\Plus;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * CRA-Baustein: Fristuhr für aktiv ausgenutzte Schwachstellen und schwere Sicherheitsvorfälle (Verordnung (EU)
 * 2024/2847 Art. 14). Die App rechnet nur Zeitpunkte aus einem Fristprofil aus und erinnert. Sie übermittelt nichts an
 * ENISA oder ein CSIRT und sagt nie, ob eine Meldepflicht besteht – das entscheidet der Hersteller.
 *
 * Die Triage (CVSS, Produkt, Versionen, Texte) liegt nur als Chiffrat mit dem Fallschlüssel vor; der Browser liest und
 * schreibt sie. Im Klartext stehen nur die Zeitpunkte der Uhr (Beginn, Abhilfe verfügbar, übermittelt am …).
 *
 * @psalm-api
 */
class CraDienst {
	public const SCHWACHSTELLE = 'schwachstelle';
	public const VORFALL = 'vorfall';
	public const ARTEN = [self::SCHWACHSTELLE, self::VORFALL];
	/** Zeitpunkte, die Bearbeiter setzen dürfen (Spalte => Feld der API) */
	public const ZEITEN = ['beginn' => 'craBeginn', 'massnahme' => 'craMassnahme', 'fw' => 'craFw', 'mel' => 'craMel', 'ab' => 'craAb'];
	/** Uhrzeit darf so weit in der Zukunft liegen (abweichende Uhren), Sekunden */
	public const ZUKUNFT = 300;
	/** so weit zurück darf ein Zeitpunkt liegen (Nachtragen), Sekunden */
	public const VERGANGENHEIT = 2 * 366 * 86400;
	public const MAX_TRIAGE = 65536;
	public const MAX_PRODUKTE = 200;

	public function __construct(
		private FallRepo $faelle,
		private KanalRepo $kanaele,
		private ZugriffDienst $zugriff,
		private ProtokollDienst $protokoll,
		private CraProfil $profil,
		private CraServer $server,
		private Plus $plus,
		private ITimeFactory $zeit,
		private Benachrichtigung $benachrichtigung,
	) {
	}

	/**
	 * Fristen eines Falls. null, solange die Uhr nicht läuft (kein Beginn gesetzt).
	 *
	 * @return array{art: string, beginn: int, profil: array{quelle: string, stand: string, version: string},
	 *               stufen: list<array{stufe: string, bis: ?int, erledigt: ?int, zustand: string}>}|null
	 */
	public function uhr(Fall $f, ?int $jetzt = null): ?array {
		if ($f->craBeginn === null || $f->craArt === null) {
			return null;
		}
		$jetzt ??= $this->zeit->getTime();
		$p = $this->profil->profil();
		$art = $f->craArt === self::VORFALL ? self::VORFALL : self::SCHWACHSTELLE;
		if ($art === self::SCHWACHSTELLE) {
			$a = $p['schwachstelle'];
			$fwBis = $f->craBeginn + $a['fruehwarnung_stunden'] * 3600;
			$melBis = $f->craBeginn + $a['meldung_stunden'] * 3600;
			// Abschlussbericht: Frist ab „Abhilfe verfügbar“; vorher gibt es kein Datum
			$abBis = $f->craMassnahme === null ? null : $f->craMassnahme + $a['abschluss_tage'] * 86400;
		} else {
			$a = $p['vorfall'];
			$fwBis = $f->craBeginn + $a['fruehwarnung_stunden'] * 3600;
			$melBis = $f->craBeginn + $a['meldung_stunden'] * 3600;
			// schwerer Vorfall: ab Übermittlung der Vorfallmeldung, solange die fehlt ab ihrer Frist
			$abBis = self::plusMonate($f->craMel ?? $melBis, $a['abschluss_monate']);
		}
		$stufen = [];
		foreach (['fruehwarnung' => [$fwBis, $f->craFw], 'meldung' => [$melBis, $f->craMel], 'abschluss' => [$abBis, $f->craAb]] as $stufe => [$bis, $erledigt]) {
			$zustand = $erledigt !== null ? 'erledigt' : ($bis === null ? 'wartet' : ($jetzt > $bis ? 'ueberfaellig' : 'offen'));
			$stufen[] = ['stufe' => $stufe, 'bis' => $bis, 'erledigt' => $erledigt, 'zustand' => $zustand];
		}
		return [
			'art' => $art,
			'beginn' => $f->craBeginn,
			'profil' => ['quelle' => $p['quelle'], 'stand' => $p['stand'], 'version' => $p['version']],
			'stufen' => $stufen,
		];
	}

	/**
	 * Daten für die Fallansicht (nur für Fälle in CRA-Kanälen).
	 *
	 * @return array<string, mixed>
	 */
	public function fallDaten(Fall $f): array {
		return [
			'triage' => $f->cra,
			'art' => $f->craArt,
			'beginn' => $f->craBeginn,
			'massnahme' => $f->craMassnahme,
			'fw' => $f->craFw,
			'mel' => $f->craMel,
			'ab' => $f->craAb,
			'uhr' => $this->uhr($f),
			// Prüfung CRA-8: mit Salz, Platz und Quittung, damit ein Dritter den Nachweis ohne uns nachrechnen kann
			'anker' => array_map(fn (array $a) => ['ereignis' => $a['ereignis'], 'zeit' => $a['zeit'], 'hash' => $a['hash'], 'server_zeit' => $a['server_zeit'],
				'salz' => $a['salz'], 'tag' => $a['tag'], 'seq' => $a['seq'], 'beleg' => $a['beleg']], $this->server->anker($f->id)),
			'server' => $this->server->moeglich(),
		];
	}

	/** Triage speichern: Chiffrat aus dem Browser (Fallschlüssel). */
	public function triage(string $uid, int $id, string $chiffrat): void {
		[$f] = $this->craFall($uid, $id);
		if (!Krypto::istChiffrat($chiffrat, self::MAX_TRIAGE)) {
			throw Fehler::ungueltig('chiffrat');
		}
		$f->cra = $chiffrat;
		$f->updatedAt = $this->zeit->getTime();
		$this->faelle->speichern($f);
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'cra_triage');
	}

	/**
	 * Uhr stellen: Art (Schwachstelle/Vorfall) und Zeitpunkte. Nur übergebene Felder ändern sich; null löscht einen
	 * Zeitpunkt. Jede Änderung steht mit Alt- und Neuwert im Protokoll.
	 *
	 * @param array<array-key, mixed> $eingabe
	 * @return array<string, mixed> neue Falldaten
	 */
	public function uhrSetzen(string $uid, int $id, array $eingabe): array {
		[$f, $k] = $this->craFall($uid, $id);
		$vorher = ['art' => $f->craArt, 'beginn' => $f->craBeginn, 'massnahme' => $f->craMassnahme];
		$jetzt = $this->zeit->getTime();
		$details = [];
		if (array_key_exists('art', $eingabe)) {
			$art = $eingabe['art'];
			if ($art !== null && !in_array($art, self::ARTEN, true)) {
				throw Fehler::ungueltig('art');
			}
			/** @var ?string $art */
			if ($art !== $f->craArt) {
				$details['art'] = [$f->craArt, $art];
				$f->craArt = $art;
			}
		}
		foreach (self::ZEITEN as $feld => $eigenschaft) {
			if (!array_key_exists($feld, $eingabe)) {
				continue;
			}
			/** @var mixed $v */
			$v = $eingabe[$feld];
			if ($v !== null && (!is_int($v) || $v > $jetzt + self::ZUKUNFT || $v < $jetzt - self::VERGANGENHEIT)) {
				throw Fehler::ungueltig($feld);
			}
			if ($f->{$eigenschaft} !== $v) {
				$details[$feld] = [$f->{$eigenschaft}, $v];
				$f->{$eigenschaft} = $v;
			}
		}
		// Uhr läuft nur mit Art und Beginn; ohne Beginn gibt es keine übermittelten Stufen
		if ($f->craBeginn === null && ($f->craFw !== null || $f->craMel !== null || $f->craAb !== null)) {
			throw Fehler::ungueltig('beginn');
		}
		if ($f->craBeginn !== null && $f->craArt === null) {
			throw Fehler::ungueltig('art');
		}
		foreach (['massnahme' => $f->craMassnahme, 'fw' => $f->craFw, 'mel' => $f->craMel, 'ab' => $f->craAb] as $feld => $wert) {
			if ($wert !== null && $f->craBeginn !== null && $wert < $f->craBeginn) {
				throw Fehler::ungueltig($feld);
			}
		}
		if ($details === []) {
			return $this->fallDaten($f);
		}
		// Erinnerungen neu berechnen, wenn sich Beginn, Art oder Abhilfe ändern
		if (array_intersect(array_keys($details), ['art', 'beginn', 'massnahme', 'mel']) !== []) {
			$f->craErinnert = null;
		}
		$f->updatedAt = $jetzt;
		$this->faelle->speichern($f);
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'cra_uhr', null, $details);
		// Prüfung CRA-1: Was eine Frist beendet oder verlängert, erfahren alle anderen Zuständigen und Admins
		if (self::entschaerft($details, $vorher)) {
			$this->benachrichtigung->craUhr($k, $f, $uid);
		}
		// Ereignisse mit neuem Zeitpunkt verankern (Plus „cra“; ohne Plus bleibt es beim lokalen Hash)
		foreach (array_keys(self::ZEITEN) as $feld) {
			if (isset($details[$feld]) && is_int($details[$feld][1])) {
				$this->server->verankern($f, $feld, $details[$feld][1]);
			}
		}
		return $this->fallDaten($f);
	}

	/**
	 * Beendet oder verlängert die Änderung eine Frist? Beginn oder Abhilfe gelöscht bzw. nach hinten verschoben, Art
	 * einer laufenden Uhr gewechselt, eine Stufe als übermittelt eingetragen oder wieder gelöscht.
	 *
	 * @param array<string, array{0: mixed, 1: mixed}> $details
	 * @param array{art: ?string, beginn: ?int, massnahme: ?int} $vorher
	 */
	public static function entschaerft(array $details, array $vorher): bool {
		if (isset($details['art']) && $vorher['beginn'] !== null) {
			return true;
		}
		foreach (['beginn' => $vorher['beginn'], 'massnahme' => $vorher['massnahme']] as $feld => $alt) {
			if (isset($details[$feld]) && $alt !== null && ($details[$feld][1] === null || $details[$feld][1] > $alt)) {
				return true;
			}
		}
		return isset($details['fw']) || isset($details['mel']) || isset($details['ab']);
	}

	/**
	 * Summe der Produkte aller nicht archivierten CRA-Kanäle ohne $ohne plus $neu gegen die Grenze des Bausteins
	 * (Prüfung CRA-3: auch beim Wiederöffnen eines archivierten Kanals).
	 */
	public function produktGrenzePruefen(?int $ohne, int $neu): void {
		$grenze = $this->plus->craProduktGrenze();
		if ($grenze === 0) {
			return;
		}
		$andere = 0;
		foreach ($this->kanaele->alle() as $kk) {
			if ($kk->istCra() && $kk->id !== $ohne && $kk->status !== Kanal::ARCHIV) {
				$andere += count($kk->einstellungListeObjekte('cra_produkte'));
			}
		}
		if ($andere + $neu > $grenze) {
			if (!$this->plus->hat('cra')) {
				throw new \OCA\Meldestelle\Lizenz\PlusNoetig('cra');
			}
			throw Fehler::konflikt('produkt_grenze');
		}
	}

	/**
	 * Produkte eines CRA-Kanals prüfen (aus den Kanal-Einstellungen). Höchstzahl über alle CRA-Kanäle zusammen:
	 * ohne Plus 1, sonst nach Stufe des Zusatzbausteins (1 / 5 / unbegrenzt).
	 *
	 * @return list<array{id: string, name: string, versionen: string, cpe: string}>
	 */
	public function produktePruefen(Kanal $k, mixed $eingabe): array {
		if (!is_array($eingabe) || !array_is_list($eingabe) || count($eingabe) > self::MAX_PRODUKTE) {
			throw Fehler::ungueltig('produkte');
		}
		$aus = [];
		$ids = [];
		/** @var mixed $p */
		foreach ($eingabe as $p) {
			if (!is_array($p)) {
				throw Fehler::ungueltig('produkte');
			}
			$name = self::text($p, 'name');
			$id = self::text($p, 'id');
			$versionen = self::text($p, 'versionen');
			$cpe = self::text($p, 'cpe');
			// Prüfung CRA-10: keine Steuerzeichen (wie Hersteller und Koordinator), die Werte stehen öffentlich und im Export
			if ($name === '' || mb_strlen($name) > 200 || mb_strlen($versionen) > 200 || mb_strlen($cpe) > 255
				|| preg_match('/[\x00-\x1f\x7f]/u', $name . $versionen . $cpe) === 1
				|| preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/D', $id) !== 1 || isset($ids[$id])
				|| ($cpe !== '' && preg_match('/^cpe:2\.3:[aho]:[^\s]+$/D', $cpe) !== 1)) {
				throw Fehler::ungueltig('produkte');
			}
			$ids[$id] = true;
			$aus[] = ['id' => $id, 'name' => $name, 'versionen' => $versionen, 'cpe' => $cpe];
		}
		// Mehr Produkte als erlaubt: ohne Zusatzbaustein Plus nötig, sonst Stufe zu klein. Weniger oder gleich viele
		// Produkte darf ein Kanal immer speichern (etwa nach dem Ende des Bausteins), auch über der Grenze.
		if (count($aus) > count($k->einstellungListeObjekte('cra_produkte')) && $k->status !== Kanal::ARCHIV) {
			$this->produktGrenzePruefen($k->id, count($aus));
		}
		return $aus;
	}

	/** @param array<array-key, mixed> $p */
	private static function text(array $p, string $schl): string {
		/** @var mixed $v */
		$v = $p[$schl] ?? null;
		return is_string($v) ? trim($v) : '';
	}

	/** Genutzte Produkte über alle aktiven CRA-Kanäle (Anzeige der Plätze, wird nie gesendet). */
	public function produkteGenutzt(): int {
		$n = 0;
		foreach ($this->kanaele->alle() as $k) {
			if ($k->istCra() && $k->status !== Kanal::ARCHIV) {
				$n += count($k->einstellungListeObjekte('cra_produkte'));
			}
		}
		return $n;
	}

	/**
	 * Fall eines CRA-Kanals mit Recht „bearbeiten“.
	 *
	 * @return array{0: Fall, 1: Kanal}
	 */
	private function craFall(string $uid, int $id): array {
		$f = $this->zugriff->fall($uid, $id, 'bearbeiten');
		$k = $this->kanaele->finde($f->kanalId);
		if ($k === null) {
			throw Fehler::nichtGefunden();
		}
		if (!$k->istCra()) {
			throw Fehler::ungueltig('kein_cra');
		}
		return [$f, $k];
	}

	/** Monate auf einen Zeitpunkt addieren (UTC, Monatsende wie DateTime::modify). */
	public static function plusMonate(int $zeit, int $monate): int {
		$d = (new \DateTimeImmutable('@' . $zeit))->modify('+' . $monate . ' month');
		return $d === false ? $zeit + $monate * 31 * 86400 : $d->getTimestamp();
	}
}
