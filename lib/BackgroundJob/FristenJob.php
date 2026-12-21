<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\BackgroundJob;

use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Plus\Plus;
use OCA\Meldestelle\Service\Benachrichtigung;
use OCA\Meldestelle\Service\FristDienst;
use OCA\Meldestelle\Service\ProfilDienst;
use OCA\Meldestelle\Service\Tage;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Täglich (Plus fristen): Erinnerungen vor Fristablauf (Bestätigung: 2 Tage vorher; Rückmeldung: 14 und 3 Tage
 * vorher; Gespräch: 3 Tage vorher) und bei Überschreitung. Jede Stufe nur einmal (Feld „erinnert“, kurz: Art + Stufe + Fälligkeit, z. B. r1420270310).
 * Eskalation: überschrittene Fristen gehen zusätzlich an alle Bearbeiter des Kanals.
 *
 * @psalm-api
 */
class FristenJob extends TimedJob {
	public const STUFEN = ['bestaetigung' => [2], 'rueckmeldung' => [14, 3], 'gespraech' => [3]];

	public function __construct(
		ITimeFactory $zeit,
		private Plus $plus,
		private FallRepo $faelle,
		private KanalRepo $kanaele,
		private ProfilDienst $profile,
		private FristDienst $fristen,
		private Benachrichtigung $benachrichtigung,
	) {
		parent::__construct($zeit);
		$this->setInterval(43200);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		if (!$this->plus->hat('fristen')) {
			return;
		}
		$heute = Tage::ausZeit($this->time->getTime());
		$kanaele = [];
		foreach ($this->faelle->alle() as $f) {
			if (!$f->offen()) {
				continue;
			}
			$k = $kanaele[$f->kanalId] ??= $this->kanaele->finde($f->kanalId);
			if ($k === null) {
				continue;
			}
			$w = $this->profile->werte($k);
			$offen = [];
			if ($f->bestaetigtTag === null) {
				$offen['bestaetigung'] = $this->fristen->bestaetigungFaellig($f->eingangTag, $w);
			}
			if ($f->rueckmTag === null && ($f->verlaengertBis ?? $f->rueckmFaellig) !== null) {
				$offen['rueckmeldung'] = (string)($f->verlaengertBis ?? $f->rueckmFaellig);
			}
			if ($f->gespraechFaellig !== null) {
				$offen['gespraech'] = $f->gespraechFaellig;
			}
			$erinnert = $f->erinnert === null ? [] : explode(',', $f->erinnert);
			$neu = false;
			foreach ($offen as $art => $faellig) {
				$tage = Tage::abstand($heute, $faellig);
				$stufe = null;
				if ($tage < 0) {
					$stufe = $art[0] . 'u' . str_replace('-', '', $faellig);
				} else {
					foreach (self::STUFEN[$art] as $s) {
						if ($tage <= $s) {
							$stufe = $art[0] . $s . str_replace('-', '', $faellig);
						}
					}
				}
				if ($stufe === null || in_array($stufe, $erinnert, true)) {
					continue;
				}
				// Zuständige Person – hat sie keinen Zugriff mehr oder ist die Frist überschritten, alle Bearbeiter
				$an = $tage >= 0 ? $this->benachrichtigung->zustaendige($k, $f) : $this->benachrichtigung->empfaenger($k, $f->zweck());
				$this->benachrichtigung->frist($an, $f, $art, $tage);
				$erinnert[] = $stufe;
				$neu = true;
			}
			if ($neu) {
				$f->erinnert = implode(',', array_slice($erinnert, -5));
				// nur diese Spalte: Der Lauf hält alle Fälle im Speicher, die ganze Zeile wäre womöglich veraltet (wie CRA-5)
				$this->faelle->erinnertSetzen($f->id, $f->erinnert);
			}
		}
	}
}
