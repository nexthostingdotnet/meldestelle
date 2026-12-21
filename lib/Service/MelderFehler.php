<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\Lizenz\PlusNoetig;

/**
 * Unerwartete Fehler auf Melder-Seiten sichtbar machen, ohne zu loggen (Prüfung 3, Rest von Nr. 35). Die Seiten
 * schreiben nichts ins nextcloud.log, weil Nextcloud jeden Eintrag mit IP-Adresse und Adresse der Anfrage versieht.
 * Stattdessen erfahren die Admins höchstens einmal am Tag die Fehlerart (Klassenname, keine Meldung, kein Pfad).
 * Fachliche Ablehnungen (Fehler, fehlendes Plus) und Abwehr durch Nextcloud (Sicherheit, Drossel) zählen nicht.
 *
 * @psalm-api
 */
class MelderFehler {
	public function __construct(
		private DrosselDienst $drossel,
		private Benachrichtigung $benachrichtigung,
	) {
	}

	public function melden(\Throwable $e): void {
		if ($e instanceof Fehler || $e instanceof PlusNoetig || $e instanceof KryptoFehler || self::abwehr($e)) {
			return;
		}
		try {
			if (!$this->drossel->zaehlenTag('melder_fehler', 'alle', 1, 1)) {
				// Nextcloud verpackt PHP-Fehler (TypeError …) in eine nichtssagende Exception: die Ursache nennen
				$ursache = $e::class === \Exception::class && $e->getPrevious() !== null ? $e->getPrevious() : $e;
				$this->benachrichtigung->melderFehler((new \ReflectionClass($ursache))->getShortName());
			}
		} catch (\Throwable) {
			// nie die neutrale Fehlerseite gefährden
		}
	}

	private static function abwehr(\Throwable $e): bool {
		$klasse = $e::class;
		return str_starts_with($klasse, 'OC\\AppFramework\\Middleware\\Security\\') || str_contains($klasse, 'RateLimit')
			|| str_contains($klasse, 'NotLoggedIn') || str_contains($klasse, 'CrossSiteRequestForgery');
	}
}
