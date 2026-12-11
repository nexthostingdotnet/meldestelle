<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\Db\Json;
use OCA\Meldestelle\Db\Kanal;

/**
 * Länderprofile (lib/Profil/<land>.json): Fristen, Löschregel, externe Stellen, Checkliste, Kategorien.
 * Vorschläge mit Quelle und Stand, keine Rechtsberatung. Jeder Wert ist je Kanal überschreibbar (Kanal::$fristen).
 *
 * @psalm-api
 */
class ProfilDienst {
	public const LAENDER = ['eu', 'de', 'at', 'fr', 'nl', 'pl', 'it', 'es', 'dk'];
	public const PROTOKOLL_AB_EINTRAG = 'eintrag';
	public const PROTOKOLL_AB_FALL = 'fall_loeschung';
	/**
	 * Untergrenzen (Prüfung 6 Nr. 129), gelten für Länderprofile und Überschreibungen: Mit 0 Jahren löschte der nächste
	 * Löschlauf das ganze Zugriffsprotokoll, mit 0 Monaten jede neue Meldung binnen eines Tages.
	 */
	public const MINDEST = ['protokoll_jahre' => 1, 'ohne_untersuchung_monate' => 1];
	/** Werte, die das Löschen von Fällen oder Protokoll steuern (Änderung → Protokoll mit Alt/Neu und Benachrichtigung). */
	public const LOESCH_SCHLUESSEL = ['loesch_regel', 'loesch_jahre', 'ohne_untersuchung_monate', 'ausserhalb_monate', 'protokoll_jahre', 'protokoll_ab'];

	/** @var array<string, array<string, mixed>> */
	private array $cache = [];

	/** @return array<string, mixed> */
	public function profil(string $land): array {
		if (!in_array($land, self::LAENDER, true)) {
			$land = 'eu';
		}
		if (!isset($this->cache[$land])) {
			$text = file_get_contents(__DIR__ . '/../Profil/' . $land . '.json');
			$this->cache[$land] = Json::objekt($text === false ? null : $text);
		}
		return $this->cache[$land];
	}

	/** @return list<array<string, mixed>> */
	public function alle(): array {
		return array_map(fn (string $l) => $this->profil($l), self::LAENDER);
	}

	/**
	 * Wirksame Fristwerte eines Kanals: Profil, überschrieben durch Kanal-Einstellungen.
	 *
	 * @return array{bestaetigung_tage: int, bestaetigung_art: string, rueckmeldung_monate: int, rueckmeldung_ab: string,
	 *               verlaengerbar_monate: int, gespraech_tage: ?int, gespraech_art: string, loesch_regel: string, loesch_jahre: int,
	 *               ohne_untersuchung_monate: int, ausserhalb_monate: int, protokoll_jahre: ?int, protokoll_ab: string, anonym_pflicht: bool}
	 *
	 * protokoll_ab: „eintrag“ (Protokoll-Aufbewahrung ab Entstehung des Eintrags, Standard) oder „fall_loeschung“
	 * (ab Löschung des Falls, z. B. AT § 8 Abs. 12 HSchG: bis 3 Jahre nach Entfall der Aufbewahrungspflicht).
	 */
	public function werte(Kanal $kanal): array {
		$p = $this->profil($kanal->profil);
		$b = self::arr($p, 'bestaetigung');
		$r = self::arr($p, 'rueckmeldung');
		$g = self::arr($p, 'gespraech');
		$l = self::arr($p, 'loeschung');
		$a = self::arr($p, 'anonym');
		$w = [
			'bestaetigung_tage' => self::int($b, 'tage', 7),
			'bestaetigung_art' => self::str($b, 'art', 'kalender'),
			'rueckmeldung_monate' => self::int($r, 'monate', 3),
			'rueckmeldung_ab' => self::str($r, 'ab', 'bestaetigung'),
			'verlaengerbar_monate' => self::int($r, 'verlaengerbar_monate', 0),
			'gespraech_tage' => $g === [] ? null : self::int($g, 'tage', 14),
			'gespraech_art' => self::str($g, 'art', 'kalender'),
			'loesch_regel' => self::str($l, 'regel', 'frei'),
			'loesch_jahre' => self::int($l, 'jahre', 3),
			'ohne_untersuchung_monate' => max(self::MINDEST['ohne_untersuchung_monate'], self::int($l, 'ohne_untersuchung_monate', 3)),
			'ausserhalb_monate' => self::int($l, 'ausserhalb_monate', 2),
			'protokoll_jahre' => isset($p['protokoll_aufbewahrung_jahre']) && is_int($p['protokoll_aufbewahrung_jahre']) ? max(self::MINDEST['protokoll_jahre'], $p['protokoll_aufbewahrung_jahre']) : null,
			'protokoll_ab' => ($p['protokoll_ab'] ?? null) === self::PROTOKOLL_AB_FALL ? self::PROTOKOLL_AB_FALL : self::PROTOKOLL_AB_EINTRAG,
			'anonym_pflicht' => ($a['pflicht'] ?? false) === true,
		];
		// Überschreibungen des Kanals (nur bekannte Schlüssel, nur passende Typen, vernünftige Grenzen)
		/** @var mixed $v */
		foreach ($kanal->fristen as $k => $v) {
			if (!array_key_exists($k, $w) || $k === 'anonym_pflicht') {
				continue;
			}
			if (is_int($v) && $v >= (self::MINDEST[$k] ?? 0) && $v <= 120 && in_array($k, ['bestaetigung_tage', 'rueckmeldung_monate', 'verlaengerbar_monate', 'loesch_jahre', 'ohne_untersuchung_monate', 'ausserhalb_monate'], true)) {
				$w[$k] = $v;
			} elseif ($k === 'gespraech_tage' || $k === 'protokoll_jahre') {
				if ($v === null) {
					$w[$k] = null;
				} elseif (is_int($v) && $v >= (self::MINDEST[$k] ?? 0) && $v <= 120) {
					$w[$k] = $v;
				}
			} elseif ($k === 'bestaetigung_art' && in_array($v, ['kalender', 'werktage'], true)) {
				$w[$k] = $v;
			} elseif ($k === 'gespraech_art' && in_array($v, ['kalender', 'werktage'], true)) {
				$w[$k] = $v;
			} elseif ($k === 'protokoll_ab' && in_array($v, [self::PROTOKOLL_AB_EINTRAG, self::PROTOKOLL_AB_FALL], true)) {
				$w[$k] = $v;
			} elseif ($k === 'rueckmeldung_ab' && in_array($v, ['bestaetigung', 'eingang'], true)) {
				$w[$k] = $v;
			} elseif ($k === 'loesch_regel' && in_array($v, LoeschRegel::REGELN, true)) {
				$w[$k] = $v;
			}
		}
		return $w;
	}

	/** Regel-Kennung für das Löschprotokoll: Profil + Regel + Version. */
	public function regelKennung(Kanal $kanal): string {
		$p = $this->profil($kanal->profil);
		$w = $this->werte($kanal);
		$v = isset($p['version']) && is_string($p['version']) ? $p['version'] : '1.0';
		return $kanal->profil . ':' . $w['loesch_regel'] . ':' . $w['loesch_jahre'] . ':' . $v;
	}

	/**
	 * @param array<string, mixed> $p
	 * @return array<string, mixed>
	 */
	private static function arr(array $p, string $k): array {
		$v = $p[$k] ?? null;
		if (!is_array($v)) {
			return [];
		}
		return array_combine(array_map('strval', array_keys($v)), array_values($v));
	}

	/** @param array<string, mixed> $p */
	private static function int(array $p, string $k, int $standard): int {
		return isset($p[$k]) && is_int($p[$k]) ? $p[$k] : $standard;
	}

	/** @param array<string, mixed> $p */
	private static function str(array $p, string $k, string $standard): string {
		return isset($p[$k]) && is_string($p[$k]) ? $p[$k] : $standard;
	}
}
