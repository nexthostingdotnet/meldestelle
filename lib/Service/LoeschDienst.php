<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\AppInfo\Application;
use OCA\Meldestelle\Db\Fall;
use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Db\ProtokollRepo;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IDBConnection;

/**
 * Löschen: von Hand (gratis), automatisch nach Länderprofil (Plus – läuft aber für schon berechnete Löschdaten
 * auch nach Lizenzablauf weiter, Löschpflicht ist Datenschutz), Löschprotokoll mit anonymisiertem Rest.
 *
 * @psalm-api
 */
class LoeschDienst {
	public const TABELLEN = ['ms_kanal', 'ms_bearbeiter', 'ms_nutzer_schl', 'ms_kanal_schl', 'ms_fall', 'ms_fall_schl', 'ms_eintrag', 'ms_anhang',
		'ms_ausschluss', 'ms_freigabe', 'ms_protokoll', 'ms_loeschprot', 'ms_postfach_sitz', 'ms_drossel', 'ms_cra_anker',
		'ms_nachweis', 'ms_nachweis_eintrag'];
	/** Protokoll-Aufbewahrung ohne Profilwert (Jahre ab Eintrag). */
	public const PROTOKOLL_JAHRE = 10;
	/** Bei Aufbewahrung ab Fall-Löschung: Einträge ohne Fallbezug oder ohne bekannten Löschtag (Jahre ab Eintrag). */
	public const PROTOKOLL_OHNE_FALL_JAHRE = 8;

	public function __construct(
		private FallRepo $faelle,
		private KanalRepo $kanaele,
		private ProtokollRepo $repo,
		private AnhangSpeicher $speicher,
		private ProfilDienst $profile,
		private LoeschRegel $regel,
		private ProtokollDienst $protokoll,
		private ITimeFactory $zeit,
		private IDBConnection $db,
		private IAppConfig $appConfig,
		private ?NachweisDienst $nachweis = null,
	) {
	}

	/**
	 * Fall löschen und im Löschprotokoll festhalten. Prüfung 6:
	 *  - Nr. 130: Läuft die kurze Frist „außerhalb des Anwendungsbereichs“ ab, steht dort Art „ausserhalb“ und die
	 *    Person, die die Frist gesetzt hat – sonst sähe es wie eine Löschung ohne Verantwortlichen aus.
	 *  - Nr. 131: ob der Fall verborgen war (Ausweich-Fall, ausgeschlossene Personen), damit Register, Bericht und
	 *    Protokoll ihn auch nach dem Löschen nicht an die Betroffenen verraten. Vor dem Löschen lesen.
	 */
	public function fallLoeschen(Fall $f, string $art, ?string $uid): void {
		$k = $this->kanaele->finde($f->kanalId);
		$heute = Tage::ausZeit($this->zeit->getTime());
		$ausgeschlossen = array_values(array_unique(array_map(fn (array $a): string => $a['user_id'], $this->faelle->ausschluesse($f->id))));
		if ($art === 'auto' && $f->loeschVon !== null) {
			$art = 'ausserhalb';
			$uid = $f->loeschVon;
		}
		$this->speicher->fallLoeschen($f->kanalId, $f->id);
		$this->faelle->transaktion(function () use ($f): void {
			$this->faelle->loeschen($f->id);
		});
		$this->repo->loeschprotokoll($f->kanalId, $f->nummer, $f->eingangTag, $f->abschlussTag, $heute, $k !== null ? $this->profile->regelKennung($k) : 'unbekannt', $art, $uid, $f->rest, $f->ausweich, $ausgeschlossen);
		// Zugriffsprotokoll: beim automatischen Löschen weiter ohne Person (das System löscht)
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $art === 'ausserhalb' ? null : $uid, 'loeschung');
	}

	/**
	 * Automatischer Lauf: alle Fälle mit Löschdatum bis heute, außer mit Löschsperre.
	 *
	 * @return list<string> gelöschte (bzw. bei $trocken: zu löschende) Fallnummern
	 */
	public function lauf(bool $trocken = false): array {
		$heute = Tage::ausZeit($this->zeit->getTime());
		$aus = [];
		$kanaele = [];
		foreach ($this->faelle->loeschfaellig($heute) as $f) {
			if ($this->regel->gesperrt($f, $heute)) {
				continue;
			}
			// Sicherheitsnetz: nach Abschluss erneut verarbeitet, aber Löschdatum noch alt (Regel ab letzter Verarbeitung)
			$k = $kanaele[$f->kanalId] ??= $this->kanaele->finde($f->kanalId);
			if ($k !== null) {
				$neu = $this->regel->nachVerarbeitung($f, $this->profile->werte($k));
				if ($neu !== null && $neu !== $f->loeschenAb && $neu > $heute) {
					if (!$trocken) {
						$f->loeschenAb = $neu;
						$this->faelle->speichern($f);
					}
					continue;
				}
			}
			$aus[] = $f->nummer;
			if (!$trocken) {
				$this->fallLoeschen($f, 'auto', null);
			}
		}
		if (!$trocken) {
			$this->protokolleAufraeumen();
		}
		return $aus;
	}

	/**
	 * Fall wurde verarbeitet (geändert, Nachricht, Übermittlung): letzte Verarbeitung setzen und das Löschdatum
	 * eines abgeschlossenen Falls nachziehen, wenn das Profil ab letzter Verarbeitung rechnet (LoeschRegel::nachVerarbeitung).
	 * Speichert nicht.
	 */
	public function verarbeitet(Fall $f, Kanal $k, string $heute): void {
		if ($f->letzteVerarbTag === null || $f->letzteVerarbTag < $heute) {
			$f->letzteVerarbTag = $heute;
		}
		$f->loeschenAb = $this->regel->nachVerarbeitung($f, $this->profile->werte($k));
	}

	/**
	 * Protokoll-Aufbewahrung je Profil. protokoll_ab „eintrag“: Einträge älter als protokoll_jahre (ohne Profilwert 10 Jahre).
	 * protokoll_ab „fall_loeschung“ (AT § 8 Abs. 12 HSchG): Einträge eines Falls erst protokoll_jahre nach dessen Löschtag
	 * (ms_loeschprot), zu bestehenden Fällen nie; Einträge ohne Fallbezug oder ohne bekannten Löschtag nach
	 * PROTOKOLL_OHNE_FALL_JAHRE ab Eintrag.
	 */
	public function protokolleAufraeumen(): void {
		$jetzt = $this->zeit->getTime();
		foreach ($this->kanaele->alle() as $k) {
			$w = $this->profile->werte($k);
			$jahre = $w['protokoll_jahre'] ?? self::PROTOKOLL_JAHRE;
			if ($w['protokoll_ab'] !== ProfilDienst::PROTOKOLL_AB_FALL) {
				$this->repo->protokollAufraeumen($k->id, $jetzt - self::jahreSekunden($jahre));
				continue;
			}
			$heute = Tage::ausZeit($jetzt);
			$ersatzVor = $jetzt - self::jahreSekunden(self::PROTOKOLL_OHNE_FALL_JAHRE);
			$bestehend = array_flip(array_map(fn (Fall $f) => $f->nummer, $this->faelle->vonKanal($k->id)));
			$geloescht = $this->repo->loeschTage($k->id);
			foreach ($this->repo->protokollNummern($k->id) as $nr) {
				if (isset($bestehend[$nr])) {
					continue;
				}
				if (isset($geloescht[$nr])) {
					if (Tage::plusJahre($geloescht[$nr], $jahre) < $heute) {
						$this->repo->protokollFallAufraeumen($k->id, $nr, null);
					}
					continue;
				}
				$this->repo->protokollFallAufraeumen($k->id, $nr, $ersatzVor);
			}
			$this->repo->protokollFallAufraeumen($k->id, null, $ersatzVor);
		}
	}

	private static function jahreSekunden(int $jahre): int {
		return (int)round($jahre * 365.25 * 86400);
	}

	/** @return list<Fall> Fälle eines Kanals, die in den nächsten $tage gelöscht werden */
	public function bald(Kanal $k, int $tage = 30): array {
		$grenze = Tage::plusTage(Tage::ausZeit($this->zeit->getTime()), $tage);
		return array_values(array_filter($this->faelle->vonKanal($k->id), fn (Fall $f) => $f->loeschenAb !== null && $f->loeschenAb <= $grenze));
	}

	/** „Alle Daten dieser App löschen“: Tabellen leeren, Anhänge weg, App-Einstellungen bleiben bis auf Fall-Bezüge. */
	public function allesLoeschen(): void {
		$this->speicher->allesLoeschen();
		foreach (self::TABELLEN as $t) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($t)->executeStatement();
		}
		// sonst meldete die Prüfung danach „Quittungen entfernt“ für die neue, leere Kette
		$this->nachweis?->verzeichnisLoeschen();
		$this->appZustandLoeschen();
	}

	/**
	 * Fallbezogene Zustände in der App-Konfiguration (offene Hinweise, Anträge, Wechsel-Empfehlungen, Check).
	 * Prüfung 4 Nr. 107: sonst bliebe nach „Alle Daten löschen“ ein Antrag stehen und träfe auf neue Fälle mit
	 * derselben ID.
	 */
	public function appZustandLoeschen(): void {
		$this->appConfig->deleteKey(Application::APP_ID, 'benachrichtigung_offen');
		$this->appConfig->deleteKey(Application::APP_ID, Benachrichtigung::NACHRICHTEN_OFFEN);
		$this->appConfig->deleteKey(Application::APP_ID, 'check');
		$this->appConfig->deleteKey(Application::APP_ID, AusschlussAntrag::SCHLUESSEL);
		$this->appConfig->deleteKey(Application::APP_ID, WechselEmpfehlung::SCHLUESSEL);
	}
}
