<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Db;

/**
 * Ein Fall. Klartext nur Verwaltungsdaten; Titel, Kategorie, Ergebnis, „anonym“ stehen verschlüsselt in $kopf.
 * Tagesdaten als 'YYYY-MM-DD'; der Eingang wird bewusst nur als Tag gespeichert.
 *
 * @psalm-api
 */
class Fall {
	public const NEU = 'neu';
	public const PRUEFUNG = 'pruefung';
	public const BEARBEITUNG = 'bearbeitung';
	public const RUECKFRAGE = 'rueckfrage';
	public const ABGESCHLOSSEN = 'abgeschlossen';
	public const STATUS = [self::NEU, self::PRUEFUNG, self::BEARBEITUNG, self::RUECKFRAGE, self::ABGESCHLOSSEN];

	public int $id = 0;
	public int $kanalId = 0;
	public string $nummer = '';
	public string $status = self::NEU;
	public string $quelle = 'formular';
	public string $modus = 'server';
	public bool $ausweich = false;
	public string $eingangTag = '';
	public ?string $bestaetigtTag = null;
	public ?string $rueckmFaellig = null;
	public ?string $rueckmTag = null;
	public ?string $verlaengertBis = null;
	public ?string $gespraechFaellig = null;
	public ?string $untersuchungTag = null;
	public ?string $abschlussTag = null;
	public ?string $letzteVerarbTag = null;
	public ?string $loeschenAb = null;
	public ?string $loeschSperreBis = null;
	/** Wer die kurze Frist „außerhalb des Anwendungsbereichs“ gesetzt hat (Prüfung 6 Nr. 130); sonst null. */
	public ?string $loeschVon = null;
	public ?string $zustaendig = null;
	public ?string $melderAuth = null;
	public ?string $melderPk = null;
	// Spalten fehlversuche/gesperrt_bis bleiben in der Tabelle, werden aber nicht mehr benutzt (Prüfung 6 Nr. 128)
	public ?string $mailHinweis = null;
	public string $kopf = '';
	public int $gen = 1;
	public bool $ungelesen = false;
	public ?string $erinnert = null;
	/** anonymisierter Statistik-Rest (Jahr, Kategorie-Schlüssel, Ergebnis), vom Browser beim Abschluss geliefert */
	public ?string $rest = null;
	public int $updatedAt = 0;
	/** CRA-Kanal: Triage als Chiffrat (Fallschlüssel); Zeitpunkte der Fristuhr in Unix-Sekunden */
	public ?string $cra = null;
	public ?string $craArt = null;
	public ?int $craBeginn = null;
	public ?int $craMassnahme = null;
	public ?int $craFw = null;
	public ?int $craMel = null;
	public ?int $craAb = null;
	public ?string $craErinnert = null;

	/** @param array<string, mixed> $z */
	public static function ausZeile(array $z): self {
		$f = new self();
		$f->id = Zeile::int($z, 'id');
		$f->kanalId = Zeile::int($z, 'kanal_id');
		$f->nummer = Zeile::str($z, 'nummer');
		$f->status = Zeile::str($z, 'status');
		$f->quelle = Zeile::str($z, 'quelle');
		$f->modus = Zeile::str($z, 'modus');
		$f->ausweich = Zeile::bool($z, 'ausweich');
		$f->eingangTag = Zeile::str($z, 'eingang_tag');
		$f->bestaetigtTag = Zeile::strN($z, 'bestaetigt_tag');
		$f->rueckmFaellig = Zeile::strN($z, 'rueckm_faellig');
		$f->rueckmTag = Zeile::strN($z, 'rueckm_tag');
		$f->verlaengertBis = Zeile::strN($z, 'verlaengert_bis');
		$f->gespraechFaellig = Zeile::strN($z, 'gespraech_faellig');
		$f->untersuchungTag = Zeile::strN($z, 'untersuchung_tag');
		$f->abschlussTag = Zeile::strN($z, 'abschluss_tag');
		$f->letzteVerarbTag = Zeile::strN($z, 'letzte_verarb_tag');
		$f->loeschenAb = Zeile::strN($z, 'loeschen_ab');
		$f->loeschSperreBis = Zeile::strN($z, 'loesch_sperre_bis');
		$f->loeschVon = Zeile::strN($z, 'loesch_von');
		$f->zustaendig = Zeile::strN($z, 'zustaendig');
		$f->melderAuth = Zeile::strN($z, 'melder_auth');
		$f->melderPk = Zeile::strN($z, 'melder_pk');
		$f->mailHinweis = Zeile::strN($z, 'mail_hinweis');
		$f->kopf = Zeile::str($z, 'kopf');
		$f->gen = Zeile::int($z, 'gen');
		$f->ungelesen = Zeile::bool($z, 'ungelesen');
		$f->erinnert = Zeile::strN($z, 'erinnert');
		$f->rest = Zeile::strN($z, 'rest');
		$f->updatedAt = Zeile::int($z, 'updated_at');
		$f->cra = Zeile::strN($z, 'cra');
		$f->craArt = Zeile::strN($z, 'cra_art');
		$f->craBeginn = Zeile::intN($z, 'cra_beginn');
		$f->craMassnahme = Zeile::intN($z, 'cra_massnahme');
		$f->craFw = Zeile::intN($z, 'cra_fw');
		$f->craMel = Zeile::intN($z, 'cra_mel');
		$f->craAb = Zeile::intN($z, 'cra_ab');
		$f->craErinnert = Zeile::strN($z, 'cra_erinnert');
		return $f;
	}

	/** @return array<string, string|int|null> */
	public function alsZeile(): array {
		return [
			'kanal_id' => $this->kanalId,
			'nummer' => $this->nummer,
			'status' => $this->status,
			'quelle' => $this->quelle,
			'modus' => $this->modus,
			'ausweich' => $this->ausweich ? 1 : 0,
			'eingang_tag' => $this->eingangTag,
			'bestaetigt_tag' => $this->bestaetigtTag,
			'rueckm_faellig' => $this->rueckmFaellig,
			'rueckm_tag' => $this->rueckmTag,
			'verlaengert_bis' => $this->verlaengertBis,
			'gespraech_faellig' => $this->gespraechFaellig,
			'untersuchung_tag' => $this->untersuchungTag,
			'abschluss_tag' => $this->abschlussTag,
			'letzte_verarb_tag' => $this->letzteVerarbTag,
			'loeschen_ab' => $this->loeschenAb,
			'loesch_sperre_bis' => $this->loeschSperreBis,
			'loesch_von' => $this->loeschVon,
			'zustaendig' => $this->zustaendig,
			'melder_auth' => $this->melderAuth,
			'melder_pk' => $this->melderPk,
			'mail_hinweis' => $this->mailHinweis,
			'kopf' => $this->kopf,
			'gen' => $this->gen,
			'ungelesen' => $this->ungelesen ? 1 : 0,
			'erinnert' => $this->erinnert,
			'rest' => $this->rest,
			'updated_at' => $this->updatedAt,
			'cra' => $this->cra,
			'cra_art' => $this->craArt,
			'cra_beginn' => $this->craBeginn,
			'cra_massnahme' => $this->craMassnahme,
			'cra_fw' => $this->craFw,
			'cra_mel' => $this->craMel,
			'cra_ab' => $this->craAb,
			'cra_erinnert' => $this->craErinnert,
		];
	}

	/** Zweck des Schlüssels, mit dem der Fall verschlüsselt ist. */
	public function zweck(): string {
		return $this->ausweich ? 'ausweich' : 'kanal';
	}

	public function offen(): bool {
		return $this->status !== self::ABGESCHLOSSEN;
	}
}
