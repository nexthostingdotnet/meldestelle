<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

/**
 * Strenge Prüfung gepflegter Länderprofile aus dem Inhaltspaket „laenderprofile“ (Plus, SCHNITTSTELLE 3.15).
 *
 * Auch ein korrekt signiertes Paket wird nur genommen, wenn jedes Profil genau die Form der eingebauten Profile hat,
 * jede Zahl in ihren Grenzen liegt (Untergrenzen aus ProfilDienst::MINDEST) und jede Checklisten-, Kategorie- und
 * Hinweis-Kennung eine ist, die die App kennt und übersetzen kann. Links nur https.
 *
 * @psalm-api
 */
class ProfilPruefung {
	private const PFLICHT = ['land', 'name', 'rechtsordnung', 'version', 'stand', 'bestaetigung', 'rueckmeldung', 'gespraech', 'loeschung',
		'protokoll_aufbewahrung_jahre', 'anonym', 'externe_stellen', 'checkliste', 'kategorien', 'quellen', 'hinweise'];
	private const FREI = ['protokoll_ab'];
	private const ART = ['kalender', 'werktage'];

	/** @var array<string, list<string>>|null bekannte Kennungen aus den eingebauten Profilen */
	private static ?array $bekannt = null;

	/** @param array<array-key, mixed> $inhalt */
	public static function paketGueltig(array $inhalt): bool {
		if (array_keys($inhalt) !== ['laender'] || !is_array($inhalt['laender']) || $inhalt['laender'] === [] || array_is_list($inhalt['laender'])) {
			return false;
		}
		foreach ($inhalt['laender'] as $land => $profil) {
			if (!is_string($land) || !in_array($land, ProfilDienst::LAENDER, true) || !is_array($profil) || !self::profilGueltig($land, $profil)) {
				return false;
			}
		}
		return true;
	}

	/** @param array<array-key, mixed> $p */
	public static function profilGueltig(string $land, array $p): bool {
		$schluessel = array_keys($p);
		if (array_diff(self::PFLICHT, $schluessel) !== [] || array_diff($schluessel, [...self::PFLICHT, ...self::FREI]) !== []) {
			return false;
		}
		if ($p['land'] !== $land || !self::text($p['name'], 200) || !self::text($p['rechtsordnung'], 300)
			|| !is_string($p['version']) || preg_match('/^\d{1,3}\.\d{1,3}$/D', $p['version']) !== 1
			|| !is_string($p['stand']) || !self::datum($p['stand'])) {
			return false;
		}
		if (!self::form($p['bestaetigung'], ['tage', 'art']) || !self::zahl($p['bestaetigung']['tage'], 1, 120) || !in_array($p['bestaetigung']['art'], self::ART, true)) {
			return false;
		}
		$r = $p['rueckmeldung'];
		if (!self::form($r, ['monate', 'ab', 'verlaengerbar_monate']) || !self::zahl($r['monate'], 1, 120)
			|| !in_array($r['ab'], ['bestaetigung', 'eingang'], true) || !self::zahl($r['verlaengerbar_monate'], 0, 120)) {
			return false;
		}
		$g = $p['gespraech'];
		if ($g !== null && (!self::form($g, ['tage', 'art']) || !self::zahl($g['tage'], 1, 120) || !in_array($g['art'], self::ART, true))) {
			return false;
		}
		$l = $p['loeschung'];
		if (!is_array($l) || array_diff(['regel', 'jahre', 'ausserhalb_monate', 'bestaetigen'], array_keys($l)) !== []
			|| array_diff(array_keys($l), ['regel', 'jahre', 'ohne_untersuchung_monate', 'ausserhalb_monate', 'bestaetigen']) !== []
			|| !in_array($l['regel'], LoeschRegel::REGELN, true) || !self::zahl($l['jahre'], 1, 120)
			|| !self::zahl($l['ausserhalb_monate'], 0, 120) || !is_bool($l['bestaetigen'])
			|| (array_key_exists('ohne_untersuchung_monate', $l) && !self::zahl($l['ohne_untersuchung_monate'], ProfilDienst::MINDEST['ohne_untersuchung_monate'], 120))) {
			return false;
		}
		if ($p['protokoll_aufbewahrung_jahre'] !== null && !self::zahl($p['protokoll_aufbewahrung_jahre'], ProfilDienst::MINDEST['protokoll_jahre'], 120)) {
			return false;
		}
		if (array_key_exists('protokoll_ab', $p) && !in_array($p['protokoll_ab'], [ProfilDienst::PROTOKOLL_AB_EINTRAG, ProfilDienst::PROTOKOLL_AB_FALL], true)) {
			return false;
		}
		if (!self::form($p['anonym'], ['pflicht']) || !is_bool($p['anonym']['pflicht'])) {
			return false;
		}
		if (!self::liste($p['externe_stellen'], 30) || !self::liste($p['quellen'], 30)) {
			return false;
		}
		foreach ($p['externe_stellen'] as $s) {
			if (!self::form($s, ['name', 'url']) || !self::text($s['name'], 300) || !self::link($s['url'])) {
				return false;
			}
		}
		foreach ($p['quellen'] as $q) {
			if (!self::form($q, ['text', 'geprueft']) || !self::text($q['text'], 1000) || !is_bool($q['geprueft'])) {
				return false;
			}
		}
		$bekannt = self::bekannt();
		foreach (['checkliste', 'kategorien', 'hinweise'] as $k) {
			$werte = $p[$k] ?? null;
			if (!self::liste($werte, 100) || !is_array($werte)) {
				return false;
			}
			/** @var mixed $w */
			foreach ($werte as $w) {
				if (!is_string($w) || !in_array($w, $bekannt[$k], true)) {
					return false;
				}
			}
		}
		return true;
	}

	/** @return array<string, list<string>> */
	private static function bekannt(): array {
		if (self::$bekannt === null) {
			$b = ['checkliste' => [], 'kategorien' => [], 'hinweise' => []];
			foreach (ProfilDienst::LAENDER as $land) {
				$text = file_get_contents(__DIR__ . '/../Profil/' . $land . '.json');
				/** @var mixed $p */
				$p = json_decode($text === false ? '{}' : $text, true);
				foreach (array_keys($b) as $k) {
					if (is_array($p) && isset($p[$k]) && is_array($p[$k])) {
						/** @var mixed $w */
						foreach ($p[$k] as $w) {
							if (is_string($w)) {
								$b[$k][] = $w;
							}
						}
					}
				}
			}
			self::$bekannt = array_map(fn (array $l) => array_values(array_unique($l)), $b);
		}
		return self::$bekannt;
	}

	/**
	 * @param list<string> $felder
	 * @psalm-assert-if-true array<string, mixed> $v
	 */
	private static function form(mixed $v, array $felder): bool {
		return is_array($v) && array_keys($v) === $felder;
	}

	/** @psalm-assert-if-true list<mixed> $v */
	private static function liste(mixed $v, int $max): bool {
		return is_array($v) && array_is_list($v) && count($v) <= $max;
	}

	private static function zahl(mixed $v, int $min, int $max): bool {
		return is_int($v) && $v >= $min && $v <= $max;
	}

	private static function text(mixed $v, int $max): bool {
		return is_string($v) && $v !== '' && mb_strlen($v) <= $max && preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $v) !== 1;
	}

	private static function link(mixed $v): bool {
		return is_string($v) && strlen($v) <= 500 && str_starts_with($v, 'https://') && filter_var($v, FILTER_VALIDATE_URL) !== false
			&& preg_match('/[\s"\'<>]/', $v) !== 1;
	}

	private static function datum(string $s): bool {
		return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $s, $m) === 1 && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
	}
}
