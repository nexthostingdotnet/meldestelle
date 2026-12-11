<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Plus;

use OCA\Meldestelle\Lizenz\InhaltQuelle;
use OCA\Meldestelle\Service\CraProfil;
use OCA\Meldestelle\Service\ProfilPruefung;

/**
 * Gepflegte Inhalte dieser App (SCHNITTSTELLE 3.15): die Länderprofile (Fristen, Löschregeln, externe Stellen) in
 * ihrem jeweils neuesten Rechtsstand, mit Plus „fristen“, und das CRA-Fristprofil (Art. 14) mit dem Zusatz „cra“.
 * Ohne Plus gelten die in der App mitgelieferten Profile; ein gepflegtes CRA-Profil kann Fristen nur verkürzen.
 *
 * @psalm-api
 */
class GepflegteInhalte implements InhaltQuelle {
	#[\Override]
	public function inhaltPakete(): array {
		return ['laenderprofile' => 'fristen', 'cra_fristen' => 'cra'];
	}

	#[\Override]
	public function inhaltPruefen(string $paket, array $inhalt): bool {
		return match ($paket) {
			'laenderprofile' => ProfilPruefung::paketGueltig($inhalt),
			'cra_fristen' => CraProfil::paketGueltig($inhalt),
			default => false,
		};
	}
}
