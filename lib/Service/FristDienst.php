<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\Db\Fall;

/**
 * Fristberechnung (reine Funktionen, Werte aus ProfilDienst::werte()).
 *  - Bestätigung: Eingang + 7 Kalendertage (FR: 7 Werktage).
 *  - Rückmeldung: Bestätigung + 3 Monate; ohne Bestätigung Eingang + 7 Tage + 3 Monate; ES ab Eingang, verlängerbar.
 *  - Gespräch: Wunsch + Profilfrist (FR 20 Werktage, ES 7 Tage, PL 14 Tage).
 *
 * @psalm-api
 */
class FristDienst {
	/** @param array{bestaetigung_tage: int, bestaetigung_art: string, ...} $w */
	public function bestaetigungFaellig(string $eingang, array $w): string {
		return $w['bestaetigung_art'] === 'werktage'
			? Tage::plusWerktage($eingang, $w['bestaetigung_tage'])
			: Tage::plusTage($eingang, $w['bestaetigung_tage']);
	}

	/** @param array{bestaetigung_tage: int, bestaetigung_art: string, rueckmeldung_monate: int, rueckmeldung_ab: string, ...} $w */
	public function rueckmeldungFaellig(string $eingang, ?string $bestaetigt, array $w): string {
		if ($w['rueckmeldung_ab'] === 'eingang') {
			return Tage::plusMonate($eingang, $w['rueckmeldung_monate']);
		}
		$basis = $bestaetigt ?? $this->bestaetigungFaellig($eingang, $w);
		return Tage::plusMonate($basis, $w['rueckmeldung_monate']);
	}

	/** @param array{gespraech_tage: ?int, gespraech_art: string, ...} $w */
	public function gespraechFaellig(string $wunschTag, array $w): ?string {
		if ($w['gespraech_tage'] === null) {
			return null;
		}
		return $w['gespraech_art'] === 'werktage'
			? Tage::plusWerktage($wunschTag, $w['gespraech_tage'])
			: Tage::plusTage($wunschTag, $w['gespraech_tage']);
	}

	/**
	 * Höchstes zulässiges Datum einer Verlängerung (null = nicht verlängerbar).
	 *
	 * @param array{verlaengerbar_monate: int, ...} $w
	 */
	public function verlaengerungBis(Fall $f, array $w): ?string {
		if ($f->rueckmFaellig === null) {
			return null;
		}
		// ES: einmal um bis zu 3 Monate; andere Profile: frei mit Begründung, höchstens 3 Monate (Vorschlag)
		$monate = $w['verlaengerbar_monate'] > 0 ? $w['verlaengerbar_monate'] : 3;
		return Tage::plusMonate($f->rueckmFaellig, $monate);
	}

	/**
	 * Ampel für die Fallliste: gruen | gelb (≤ 14 Tage bzw. ≤ 2 Tage bei der Bestätigung) | rot (überfällig) | aus.
	 * Rechnet die nächste offene Frist (Bestätigung, Gespräch, Rückmeldung).
	 *
	 * @return array{ampel: string, art: ?string, faellig: ?string, tage: ?int}
	 */
	/** @param array{bestaetigung_tage: int, bestaetigung_art: string, rueckmeldung_monate: int, rueckmeldung_ab: string, ...} $w */
	public function ampel(Fall $f, array $w, string $heute): array {
		if (!$f->offen()) {
			return ['ampel' => 'aus', 'art' => null, 'faellig' => null, 'tage' => null];
		}
		$offen = [];
		if ($f->bestaetigtTag === null) {
			$offen[] = ['bestaetigung', $this->bestaetigungFaellig($f->eingangTag, $w), 2];
		}
		if ($f->gespraechFaellig !== null) {
			$offen[] = ['gespraech', $f->gespraechFaellig, 3];
		}
		if ($f->rueckmTag === null) {
			$r = $f->verlaengertBis ?? $f->rueckmFaellig ?? $this->rueckmeldungFaellig($f->eingangTag, $f->bestaetigtTag, $w);
			$offen[] = ['rueckmeldung', $r, 14];
		}
		if ($offen === []) {
			return ['ampel' => 'gruen', 'art' => null, 'faellig' => null, 'tage' => null];
		}
		usort($offen, fn (array $a, array $b) => strcmp((string)$a[1], (string)$b[1]));
		[$art, $faellig, $gelb] = $offen[0];
		$tage = Tage::abstand($heute, $faellig);
		$ampel = $tage < 0 ? 'rot' : ($tage <= $gelb ? 'gelb' : 'gruen');
		return ['ampel' => $ampel, 'art' => $art, 'faellig' => $faellig, 'tage' => $tage];
	}
}
