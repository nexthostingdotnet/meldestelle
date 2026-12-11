<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\BackgroundJob;

use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Service\Benachrichtigung;
use OCA\Meldestelle\Service\CraDienst;
use OCA\Meldestelle\Service\CraProfil;
use OCA\Meldestelle\Service\CraServer;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * CRA-Fristuhr (alle 5 Minuten, so oft Nextcloud-Cron läuft): Erinnerungen vor Ablauf einer Stufe (Fristprofil
 * „erinnern_stunden“, Standard 12 / 4 / 1 Stunde vorher) und bei Überschreitung, an Zuständige und alle Bearbeiter
 * des Kanals. Jede Stufe nur einmal (Feld cra_erinnert). Gratis – eine verpasste 24-Stunden-Frist ist zu teuer, um
 * die Erinnerung an Plus zu hängen. Mit dem Zusatzbaustein „cra“ außerdem: Anker-Quittungen nachholen.
 *
 * @psalm-api
 */
class CraJob extends TimedJob {
	public function __construct(
		ITimeFactory $zeit,
		private FallRepo $faelle,
		private KanalRepo $kanaele,
		private CraDienst $cra,
		private CraProfil $profil,
		private CraServer $server,
		private Benachrichtigung $benachrichtigung,
	) {
		parent::__construct($zeit);
		$this->setInterval(300);
		$this->setTimeSensitivity(self::TIME_SENSITIVE);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		$jetzt = $this->time->getTime();
		$this->erinnern($jetzt);
		// Das gepflegte Fristprofil holt der Lizenzjob mit den anderen Inhaltspaketen (SCHNITTSTELLE 3.15)
		try {
			$this->server->offeneVerankern();
		} catch (\Throwable) {
			// Server-Leistungen sind Zusatz; die Uhr läuft auch ohne sie
		}
	}

	public function erinnern(int $jetzt): int {
		$stunden = $this->profil->profil()['erinnern_stunden'];
		$n = 0;
		$kanaele = [];
		// Prüfung CRA-2: auch abgeschlossene Fälle erinnern, solange eine Stufe offen ist (der Abschlussbericht ist oft
		// erst nach dem Abschluss des Falls fällig). Beendet wird die Uhr nur über die Uhr selbst (mit Hinweis an alle).
		foreach ($this->faelle->mitCraUhr() as $f) {
			$k = $kanaele[$f->kanalId] ??= $this->kanaele->finde($f->kanalId);
			if ($k === null || !$k->istCra()) {
				continue;
			}
			$uhr = $this->cra->uhr($f, $jetzt);
			if ($uhr === null) {
				continue;
			}
			$erinnert = $f->craErinnert === null ? [] : explode(',', $f->craErinnert);
			$neu = false;
			foreach ($uhr['stufen'] as $s) {
				if ($s['zustand'] === 'erledigt' || $s['bis'] === null) {
					continue;
				}
				$rest = $s['bis'] - $jetzt;
				$marke = null;
				if ($rest < 0) {
					$marke = $s['stufe'][0] . 'u' . $s['bis'];
				} else {
					foreach ($stunden as $h) {
						if ($rest <= $h * 3600) {
							$marke = $s['stufe'][0] . $h . ':' . $s['bis'];
						}
					}
				}
				if ($marke === null || in_array($marke, $erinnert, true)) {
					continue;
				}
				$an = $this->benachrichtigung->empfaenger($k, $f->zweck());
				if ($f->zustaendig !== null) {
					$an[] = $f->zustaendig;
				}
				// Prüfung CRA-4: abrunden, damit -30 Sekunden als überschritten gelten (intdiv ergäbe 0 = „fällig“)
				$this->benachrichtigung->craFrist($an, $f, $s['stufe'], (int)floor($rest / 60));
				$erinnert[] = $marke;
				$neu = true;
				$n++;
			}
			if ($neu) {
				$f->craErinnert = implode(',', array_slice($erinnert, -12));
				if (strlen($f->craErinnert) > 255) {
					$f->craErinnert = implode(',', array_slice($erinnert, -6));
				}
				// Prüfung CRA-5: nur diese Spalte schreiben, nie die ganze (womöglich veraltete) Fallzeile
				$this->faelle->craErinnertSetzen($f->id, $f->craErinnert);
			}
		}
		return $n;
	}
}
