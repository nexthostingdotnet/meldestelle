<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\Db\ProtokollRepo;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Zugriffsprotokoll: wer (Bearbeiter/Admin) hat was wann getan. Nie Inhalte, nie Daten über Melder.
 * Kürzel: geoeffnet, geaendert, status, notiz, nachricht, anhang, export, freigabe, ausschluss, ausschluss_aufgehoben, ausschluss_antrag, ausschluss_antrag_zurueck, schluessel, freischaltung,
 *         schluesselwechsel, umstellung, notfall, loeschung, frist, sperre, kanal, rolle, check, daten_geloescht, schluessel_abweichung,
 *         ausserhalb (Abschluss außerhalb des Anwendungsbereichs, kurze Löschfrist)
 *
 * @psalm-api
 */
class ProtokollDienst {
	public function __construct(
		private ProtokollRepo $repo,
		private ITimeFactory $zeit,
	) {
	}

	/**
	 * $betrifft: Person, die die Aktion betrifft (Ausschluss, Antrag, neue Rolle; Prüfung 4 Nr. 98).
	 * $details: geänderte Werte als Schlüssel => [alt, neu] (Kanaländerung, Prüfung 6 Nr. 129). Nie Inhalte.
	 *
	 * @param array<string, array{0: mixed, 1: mixed}>|null $details
	 */
	public function schreiben(int $kanalId, ?string $nummer, ?string $userId, string $aktion, ?string $betrifft = null, ?array $details = null): void {
		$text = $details === null || $details === [] ? null : \OCA\Meldestelle\Db\Json::text($details);
		$this->repo->schreiben($kanalId, $nummer, $userId, $aktion, $this->zeit->getTime(), $betrifft, $text);
	}
}
