<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\Db\Fall;
use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\Json;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Db\ProtokollRepo;
use OCA\Meldestelle\Plus\Plus;

/**
 * Jahresbericht und Register (Plus berichte). Nur Zahlen und Tage – keine Inhalte. Kategorien nur aus dem
 * anonymisierten Rest abgeschlossener Fälle (beim Abschluss bewusst im Klartext gespeichert) und aus dem
 * Löschprotokoll; Kategorien offener Fälle stehen verschlüsselt im Kopf und ergänzt der Browser.
 *
 * @psalm-api
 */
class BerichtDienst {
	public function __construct(
		private FallRepo $faelle,
		private ProtokollRepo $repo,
		private ProfilDienst $profile,
		private FristDienst $fristen,
		private Plus $plus,
	) {
	}

	/** @return array<string, mixed> */
	public function jahr(Kanal $k, int $jahr): array {
		$this->plus->pruefe('berichte');
		$w = $this->profile->werte($k);
		$z = ['eingang' => 0, 'abgeschlossen' => 0, 'offen' => 0, 'ausweich' => 0, 'von_hand' => 0,
			'bestaetigung_rechtzeitig' => 0, 'bestaetigung_spaet' => 0, 'rueckmeldung_rechtzeitig' => 0, 'rueckmeldung_spaet' => 0,
			'kategorien' => [], 'ergebnisse' => [], 'geloescht' => 0];
		$j = (string)$jahr;
		$zaehleRest = function (?string $rest) use (&$z): void {
			$r = Json::objekt($rest);
			foreach (['kategorie' => 'kategorien', 'ergebnis' => 'ergebnisse'] as $feld => $ziel) {
				/** @var mixed $roh */
				$roh = $r[$feld] ?? null;
				$v = is_string($roh) && $roh !== '' ? $roh : 'unbekannt';
				$z[$ziel][$v] = ($z[$ziel][$v] ?? 0) + 1;
			}
		};
		foreach ($this->faelle->vonKanal($k->id) as $f) {
			if (str_starts_with($f->eingangTag, $j)) {
				$z['eingang']++;
				$f->status === Fall::ABGESCHLOSSEN ? $z['abgeschlossen']++ : $z['offen']++;
				$f->ausweich && $z['ausweich']++;
				str_starts_with($f->quelle, 'hand') && $z['von_hand']++;
				$faellig = $this->fristen->bestaetigungFaellig($f->eingangTag, $w);
				if ($f->bestaetigtTag !== null) {
					$f->bestaetigtTag <= $faellig ? $z['bestaetigung_rechtzeitig']++ : $z['bestaetigung_spaet']++;
				}
				$soll = $f->verlaengertBis ?? $f->rueckmFaellig;
				if ($f->rueckmTag !== null && $soll !== null) {
					$f->rueckmTag <= $soll ? $z['rueckmeldung_rechtzeitig']++ : $z['rueckmeldung_spaet']++;
				}
			}
			if ($f->abschlussTag !== null && str_starts_with($f->abschlussTag, $j)) {
				$zaehleRest($f->rest);
			}
		}
		foreach ($this->repo->loeschprotokollLesen([$k->id]) as $l) {
			if (str_starts_with($l['eingang_tag'], $j)) {
				$z['eingang']++;
				$z['abgeschlossen']++;
				$z['geloescht']++;
			}
			if ($l['abschluss_tag'] !== null && str_starts_with($l['abschluss_tag'], $j)) {
				$zaehleRest($l['rest']);
			}
		}
		return ['kanal' => $k->name, 'jahr' => $jahr, 'zahlen' => $z];
	}

	/**
	 * Register (z. B. PL Pflicht): je Fall Nummer, Eingang, Bestätigung, Rückmeldung, Abschluss, Status.
	 * Gegenstand und Folgemaßnahmen sind verschlüsselt und werden im Browser ergänzt.
	 * Nur Fälle, die der Nutzer sehen darf ($sichtbar aus ZugriffDienst::sichtbareFaelle): Wer ausgeschlossen ist
	 * oder keine Ausweich-Rolle hat, sieht diese Fälle nicht einmal im Register.
	 *
	 * @param list<Fall> $sichtbar
	 * @return list<array<string, mixed>>
	 */
	public function register(Kanal $k, array $sichtbar): array {
		$this->plus->pruefe('berichte');
		$ids = [];
		foreach ($sichtbar as $f) {
			$ids[$f->id] = true;
		}
		$aus = [];
		foreach ($this->faelle->vonKanal($k->id) as $f) {
			if (!isset($ids[$f->id])) {
				continue;
			}
			$aus[] = ['id' => $f->id, 'nummer' => $f->nummer, 'eingang' => $f->eingangTag, 'bestaetigt' => $f->bestaetigtTag, 'rueckmeldung' => $f->rueckmTag,
				'abschluss' => $f->abschlussTag, 'status' => $f->status, 'quelle' => $f->quelle, 'loeschen_ab' => $f->loeschenAb, 'kopf' => $f->kopf];
		}
		// gelöschte Fälle: siehe Grenze bei verborgeneNummern()
		foreach ($this->repo->loeschprotokollLesen([$k->id]) as $l) {
			$aus[] = ['id' => null, 'nummer' => $l['fall_nummer'], 'eingang' => $l['eingang_tag'], 'bestaetigt' => null, 'rueckmeldung' => null,
				'abschluss' => $l['abschluss_tag'], 'status' => 'geloescht', 'quelle' => '', 'loeschen_ab' => $l['geloescht_am'], 'kopf' => null];
		}
		return $aus;
	}

	/**
	 * Nummern der vorhandenen Fälle des Kanals, die der Nutzer nicht sehen darf (für Register und Protokoll).
	 * Grenze: Nach dem Löschen eines Falls weiß die App nicht mehr, ob er ein Ausweich-Fall war oder wer
	 * ausgeschlossen war; Einträge gelöschter Fälle bleiben im Protokoll stehen (Nachweis der Löschung).
	 *
	 * @param list<Fall> $sichtbar
	 * @return array<string, true>
	 */
	public function verborgeneNummern(Kanal $k, array $sichtbar): array {
		$ids = [];
		foreach ($sichtbar as $f) {
			$ids[$f->id] = true;
		}
		$aus = [];
		foreach ($this->faelle->vonKanal($k->id) as $f) {
			if (!isset($ids[$f->id])) {
				$aus[$f->nummer] = true;
			}
		}
		return $aus;
	}
}
