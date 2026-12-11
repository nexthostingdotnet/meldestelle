<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Plus;

use OCA\Meldestelle\Lizenz\Lizenz;

/**
 * Adapter zum Lizenzpaket – die einzige Stelle im App-Code, die es fragt (PLAN-A 2.2).
 * Lesen und Exportieren vorhandener Daten hängen nie hieran; „Plus aus“ sperrt nur Neues (PLAN-0 3.8).
 *
 * @psalm-api
 */
class Plus {
	public const FUNKTIONEN = ['fristen', 'rueckkanal', 'rollen', 'e2e', 'loeschung', 'berichte', 'vorlagen', 'kanaele', 'cra'];

	public function __construct(
		private Lizenz $lizenz,
	) {
	}

	public function hat(string $funktion): bool {
		return $this->lizenz->hat($funktion);
	}

	/** Wirft Lizenz\PlusNoetig (→ HTTP 403 {fehler: plus_noetig, funktion}), wenn die Funktion nicht freigeschaltet ist. */
	public function pruefe(string $funktion): void {
		$this->lizenz->verlange($funktion);
	}

	/** Höchstzahl aktiver Kanäle: 1 ohne Plus, 0 = unbegrenzt. */
	public function kanalGrenze(): int {
		if (!$this->hat('kanaele')) {
			return 1;
		}
		$p = $this->lizenz->plaetze();
		return $p ?? 1;
	}

	/**
	 * Höchstzahl der Produkte in CRA-Kanälen (alle zusammen): ohne Zusatzbaustein 1; Baustein „cra“ 1, mit „cra_p5“ 5,
	 * mit „cra_pu“ unbegrenzt (0). Die Stufen liefert der Lizenzserver als Funktionsnamen.
	 */
	public function craProduktGrenze(): int {
		if ($this->hat('cra_pu')) {
			return 0;
		}
		return $this->hat('cra_p5') ? 5 : 1;
	}

	public function plusAn(): bool {
		return $this->lizenz->zustand()->plusAn();
	}

	public function zustand(): string {
		return $this->lizenz->zustand()->value;
	}
}
