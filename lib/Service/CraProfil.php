<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\Db\Json;

/**
 * Fristprofil der CRA-Uhr. Grundlage ist lib/Profil/cra.json (Stand und Quelle stehen darin). Mit dem Plus-Baustein
 * „cra“ kann ein vom Lizenzserver signiertes, gepflegtes Profil an seine Stelle treten (CraServer); fehlt es oder ist
 * es ungültig, gilt immer das Profil der App. Werte außerhalb vernünftiger Grenzen werden nie übernommen.
 *
 * @psalm-api
 */
class CraProfil {
	public function __construct(
		private CraServer $server,
	) {
	}

	/**
	 * @return array{quelle: string, stand: string, version: string, gilt_ab: string,
	 *               schwachstelle: array{fruehwarnung_stunden: int, meldung_stunden: int, abschluss_tage: int},
	 *               vorfall: array{fruehwarnung_stunden: int, meldung_stunden: int, abschluss_monate: int},
	 *               erinnern_stunden: list<int>}
	 */
	public function profil(): array {
		$lokal = self::normalisieren(self::lokal(), 'app');
		$signiert = $this->server->profil();
		if ($signiert !== null) {
			$s = self::normalisieren($signiert, 'signiert');
			// Nur ein vollständiges, gültiges Profil ersetzt das der App. Prüfung CRA-9: Fristen nur verkürzen, nie
			// verlängern (eine falsche Lieferung kann so keine Meldung verspäten); Geltungsbeginn nur früher.
			if ($s['version'] !== '') {
				$sw = $s['schwachstelle'];
				$lw = $lokal['schwachstelle'];
				$s['schwachstelle'] = [
					'fruehwarnung_stunden' => min($sw['fruehwarnung_stunden'], $lw['fruehwarnung_stunden']),
					'meldung_stunden' => min($sw['meldung_stunden'], $lw['meldung_stunden']),
					'abschluss_tage' => min($sw['abschluss_tage'], $lw['abschluss_tage']),
				];
				$vf = $s['vorfall'];
				$lv = $lokal['vorfall'];
				$s['vorfall'] = [
					'fruehwarnung_stunden' => min($vf['fruehwarnung_stunden'], $lv['fruehwarnung_stunden']),
					'meldung_stunden' => min($vf['meldung_stunden'], $lv['meldung_stunden']),
					'abschluss_monate' => min($vf['abschluss_monate'], $lv['abschluss_monate']),
				];
				if ($s['gilt_ab'] > $lokal['gilt_ab']) {
					$s['gilt_ab'] = $lokal['gilt_ab'];
				}
				return $s;
			}
		}
		return $lokal;
	}

	/** @return array<string, mixed> Rohdaten aus lib/Profil/cra.json */
	public static function lokal(): array {
		$text = file_get_contents(__DIR__ . '/../Profil/cra.json');
		return Json::objekt($text === false ? null : $text);
	}

	/**
	 * @param array<string, mixed> $p
	 * @return array{quelle: string, stand: string, version: string, gilt_ab: string,
	 *               schwachstelle: array{fruehwarnung_stunden: int, meldung_stunden: int, abschluss_tage: int},
	 *               vorfall: array{fruehwarnung_stunden: int, meldung_stunden: int, abschluss_monate: int},
	 *               erinnern_stunden: list<int>}
	 */
	public static function normalisieren(array $p, string $quelle): array {
		$c = self::teil($p, 'cra');
		$sw = self::teil($c, 'schwachstelle');
		$vf = self::teil($c, 'vorfall');
		$zahl = static function (array $a, string $k, int $standard, int $min, int $max): int {
			/** @var mixed $v */
			$v = $a[$k] ?? null;
			return is_int($v) && $v >= $min && $v <= $max ? $v : $standard;
		};
		$erinnern = [];
		/** @var mixed $h */
		foreach (self::teil($c, 'erinnern_stunden') as $h) {
			if (is_int($h) && $h >= 1 && $h <= 168 && count($erinnern) < 6) {
				$erinnern[] = $h;
			}
		}
		rsort($erinnern);
		$text = static function (array $a, string $k): string {
			/** @var mixed $v */
			$v = $a[$k] ?? '';
			return is_string($v) && preg_match('/^[0-9A-Za-z.\-]{1,20}$/D', $v) === 1 ? $v : '';
		};
		return [
			'quelle' => $quelle,
			'stand' => $text($p, 'stand'),
			'version' => $text($p, 'version'),
			'gilt_ab' => $text($c, 'gilt_ab'),
			'schwachstelle' => [
				'fruehwarnung_stunden' => $zahl($sw, 'fruehwarnung_stunden', 24, 1, 720),
				'meldung_stunden' => $zahl($sw, 'meldung_stunden', 72, 1, 720),
				'abschluss_tage' => $zahl($sw, 'abschluss_tage', 14, 1, 365),
			],
			'vorfall' => [
				'fruehwarnung_stunden' => $zahl($vf, 'fruehwarnung_stunden', 24, 1, 720),
				'meldung_stunden' => $zahl($vf, 'meldung_stunden', 72, 1, 720),
				'abschluss_monate' => $zahl($vf, 'abschluss_monate', 1, 1, 24),
			],
			'erinnern_stunden' => $erinnern === [] ? [12, 4, 1] : $erinnern,
		];
	}

	/**
	 * Strenge Prüfung des gepflegten Pakets „cra_fristen“ vom Lizenzserver (SCHNITTSTELLE 3.15): jeder Wert vorhanden,
	 * ganzzahlig und in den Grenzen von normalisieren(). Ein Paket mit fehlenden oder abweichenden Werten wird nicht
	 * genommen (dann gilt das Profil der App), statt einzelne Werte still zu ersetzen.
	 *
	 * @param array<array-key, mixed> $inhalt
	 */
	public static function paketGueltig(array $inhalt): bool {
		$c = $inhalt['cra'] ?? null;
		/** @var mixed $ab */
		$ab = is_array($c) ? ($c['gilt_ab'] ?? null) : null;
		if (!is_array($c) || !is_string($ab) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $ab) !== 1) {
			return false;
		}
		$grenzen = [
			'schwachstelle' => ['fruehwarnung_stunden' => [1, 720], 'meldung_stunden' => [1, 720], 'abschluss_tage' => [1, 365]],
			'vorfall' => ['fruehwarnung_stunden' => [1, 720], 'meldung_stunden' => [1, 720], 'abschluss_monate' => [1, 24]],
		];
		foreach ($grenzen as $teil => $felder) {
			$t = $c[$teil] ?? null;
			if (!is_array($t)) {
				return false;
			}
			foreach ($felder as $feld => [$min, $max]) {
				/** @var mixed $v */
				$v = $t[$feld] ?? null;
				if (!is_int($v) || $v < $min || $v > $max) {
					return false;
				}
			}
		}
		$e = $c['erinnern_stunden'] ?? null;
		if (!is_array($e) || !array_is_list($e) || $e === [] || count($e) > 6) {
			return false;
		}
		/** @var mixed $h */
		foreach ($e as $h) {
			if (!is_int($h) || $h < 1 || $h > 168) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param array<array-key, mixed> $a
	 * @return array<array-key, mixed>
	 */
	private static function teil(array $a, string $schl): array {
		/** @var mixed $v */
		$v = $a[$schl] ?? null;
		return is_array($v) ? $v : [];
	}
}
