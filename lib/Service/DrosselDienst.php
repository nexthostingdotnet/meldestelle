<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\Db\ProtokollRepo;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Drossel ohne jeden Bezug zum Absender (keine IP, kein Cookie): Zähler je Kanal bzw. Fall und Stundenfenster.
 * Ersetzt auf den Melder-Seiten bewusst den IP-gestützten Brute-Force-Schutz und das Rate-Limit des Kerns
 * (PLAN-A 6.2). Ein Angreifer kann einen Kanal zeitweise blockieren – Anonymität geht hier vor Verfügbarkeit.
 *
 * @psalm-api
 */
class DrosselDienst {
	public const FENSTER = 3600;

	public function __construct(
		private ProtokollRepo $repo,
		private ITimeFactory $zeit,
	) {
	}

	private function fenster(): int {
		return intdiv($this->zeit->getTime(), self::FENSTER);
	}

	/** Zählt und meldet, ob die Grenze überschritten ist. */
	public function zaehlen(string $art, int|string $bezug, int $grenze): bool {
		return $this->repo->zaehlen($art . ':' . $bezug, $this->fenster()) > $grenze;
	}

	/** Grenze schon erreicht (ohne zu zählen)? */
	public function erreicht(string $art, int|string $bezug, int $grenze): bool {
		return $this->repo->stand($art . ':' . $bezug, $this->fenster()) >= $grenze;
	}

	/**
	 * Tageszähler (Fenster = erste Stunde des UTC-Tages): zählt `$um` Einheiten und meldet, ob die Grenze danach
	 * überschritten ist. Für die Anhang-Menge je Kanal und Tag (Prüfung 2 Nr. 38).
	 */
	public function zaehlenTag(string $art, int|string $bezug, int $um, int $grenze): bool {
		$tag = intdiv($this->zeit->getTime(), 86400) * 24;
		return $this->repo->zaehlen('tag:' . $art . ':' . $bezug, $tag, $um) > $grenze;
	}

	/**
	 * Tagesgrenze (Prüfung 3 Nr. 83): $um verbrauchen, wenn es noch hineinpasst (Rückgabe false). Sonst true; die Buchung wird
	 * zurückgenommen. Abgelehnte Versuche verbrauchen nichts, sonst könnte jemand mit übergroßen, ohnehin
	 * abgewiesenen Anhängen das Budget für alle leeren. Atomar: hochzählen, bei Überschreitung wieder abziehen.
	 */
	public function tagesGrenzeUeberschritten(string $art, int|string $bezug, int $um, int $grenze): bool {
		$tag = intdiv($this->zeit->getTime(), 86400) * 24;
		$schl = 'tag:' . $art . ':' . $bezug;
		if ($this->repo->zaehlen($schl, $tag, $um) <= $grenze) {
			return false;
		}
		$this->repo->abziehen($schl, $tag, $um);
		return true;
	}

	public function aufraeumen(): int {
		return $this->repo->drosselAufraeumen($this->fenster() - 1);
	}
}
