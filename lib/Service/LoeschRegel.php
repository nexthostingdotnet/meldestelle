<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\Db\Fall;

/**
 * Löschdatum je Regel (reine Funktion). Regeln aus den Länderprofilen:
 *  nach_abschluss (DE), nach_jahresende_abschluss (PL), nach_letzter_verarbeitung (AT), nach_ergebnismitteilung (IT),
 *  ohne_untersuchung (ES: 3 Monate nach Eingang ohne begonnene Untersuchung), frei (EU, FR, NL, DK: Vorschlag).
 * Ergebnis „außerhalb des Anwendungsbereichs“: eigene kurze Frist.
 *
 * @psalm-api
 */
class LoeschRegel {
	public const REGELN = ['nach_abschluss', 'nach_jahresende_abschluss', 'nach_letzter_verarbeitung', 'nach_ergebnismitteilung', 'ohne_untersuchung', 'frei'];

	/**
	 * @param array{loesch_regel: string, loesch_jahre: int, ohne_untersuchung_monate: int, ausserhalb_monate: int, ...} $w
	 * @return ?string Tag, ab dem gelöscht wird, oder null (noch kein Datum, z. B. Fall offen)
	 */
	public function loeschenAb(Fall $f, array $w, bool $ausserhalb = false): ?string {
		$regel = $w['loesch_regel'];
		$jahre = $w['loesch_jahre'];
		if ($regel === 'ohne_untersuchung' && $f->untersuchungTag === null && $f->abschlussTag === null) {
			return Tage::plusMonate($f->eingangTag, $w['ohne_untersuchung_monate']);
		}
		if ($f->abschlussTag === null) {
			return null;
		}
		if ($ausserhalb) {
			return Tage::plusMonate($f->abschlussTag, $w['ausserhalb_monate']);
		}
		return match ($regel) {
			'nach_jahresende_abschluss' => Tage::plusTage(Tage::plusJahre(substr($f->abschlussTag, 0, 4) . '-12-31', $jahre), 1),
			'nach_letzter_verarbeitung' => Tage::plusJahre(max($f->letzteVerarbTag ?? $f->abschlussTag, $f->abschlussTag), $jahre),
			'nach_ergebnismitteilung' => Tage::plusJahre($f->rueckmTag ?? $f->abschlussTag, $jahre),
			default => Tage::plusJahre($f->abschlussTag, $jahre),
		};
	}

	/**
	 * Löschdatum nach erneuter Verarbeitung eines abgeschlossenen Falls (Änderung, Nachricht, Übermittlung).
	 * Nur bei Regel „nach_letzter_verarbeitung“ (z. B. AT § 8 Abs. 11 HSchG: Frist ab letztmaliger Verarbeitung
	 * oder Übermittlung); andere Regeln rechnen nicht ab der Verarbeitung und bleiben unverändert. Die kurze Frist
	 * „außerhalb des Anwendungsbereichs“ (bis Abschluss + ausserhalb_monate) bleibt ebenfalls. Nie früher als bisher.
	 * Ohne bisheriges Löschdatum (offen oder ohne Plus „loeschung“) kein Datum.
	 *
	 * @param array{loesch_regel: string, loesch_jahre: int, ohne_untersuchung_monate: int, ausserhalb_monate: int, ...} $w
	 */
	public function nachVerarbeitung(Fall $f, array $w): ?string {
		if ($w['loesch_regel'] !== 'nach_letzter_verarbeitung' || $f->abschlussTag === null || $f->loeschenAb === null) {
			return $f->loeschenAb;
		}
		if ($f->loeschenAb <= Tage::plusMonate($f->abschlussTag, $w['ausserhalb_monate'])) {
			return $f->loeschenAb;
		}
		$neu = $this->loeschenAb($f, $w);
		return $neu !== null && $neu > $f->loeschenAb ? $neu : $f->loeschenAb;
	}

	/** Löschsperre wirkt? */
	public function gesperrt(Fall $f, string $heute): bool {
		return $f->loeschSperreBis !== null && $f->loeschSperreBis >= $heute;
	}
}
