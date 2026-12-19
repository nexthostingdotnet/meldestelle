<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Plus;

use OCA\Meldestelle\Lizenz\HinweisQuelle;

/**
 * Was diese App für Test- und Bewertungskarte liefert (Beschluss Reichweite 19.12., 1.3). Gehört der App, wird NICHT
 * von lizenz-kopieren überschrieben. Gezählt wird nur COUNT(*) der Tabellen, kein Inhalt.
 * Nutzung: Meldekanäle und Meldungen. Plätze im Test = aktive Meldekanäle (Funktionen::plaetzeAusStufe).
 *
 * @psalm-api
 */
class Hinweise implements HinweisQuelle {
	#[\Override]
	public function nutzungsTabellen(): array {
		return ['ms_kanal', 'ms_fall'];
	}

	#[\Override]
	public function schwelleTest(): int {
		return 1;
	}

	#[\Override]
	public function schwelleBewertung(): int {
		return 5;
	}

	#[\Override]
	public function imTestWerte(): array {
		return [];
	}
}
