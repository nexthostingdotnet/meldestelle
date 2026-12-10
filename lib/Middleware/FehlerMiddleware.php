<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Middleware;

use OCA\Meldestelle\Controller\MelderController;
use OCA\Meldestelle\Lizenz\PlusNoetig;
use OCA\Meldestelle\Service\Fehler;
use OCA\Meldestelle\Service\MelderFehler;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;

/**
 * Fehler in Antworten übersetzen.
 *  - Öffentliche Melder-Seiten: JEDER Fehler wird still zu einer neutralen Seite (kein Log-Eintrag, keine Spur
 *    von Fallnummer, Kanal oder Uhrzeit in nextcloud.log – PLAN-A 6.1 Nr. 2).
 *  - API: fachliche Fehler (Fehler, PlusNoetig) als JSON mit Status; alles andere geht an Nextcloud.
 *
 * @psalm-api
 */
class FehlerMiddleware extends Middleware {
	public function __construct(
		private MelderFehler $melderFehler,
	) {
	}

	/**
	 * Melder-Seiten: PHP-Warnungen und Hinweise still schlucken (Prüfung 2 Nr. 35). Der Fehler-Handler von Nextcloud
	 * schriebe sie sonst mit IP-Adresse und User-Agent der anfragenden Person ins nextcloud.log – etwa bei einer
	 * abgeschnittenen Bilddatei. Gilt bis zum Ende der Anfrage (auch beim späteren Rendern der Vorlage) und wird
	 * deshalb nicht zurückgesetzt. Ausnahmen gehen weiter an afterException und werden dort still.
	 */
	#[\Override]
	public function beforeController($controller, $methodName): void {
		if ($controller instanceof MelderController) {
			self::stillSchalten();
		}
	}

	public static function stillSchalten(): void {
		set_error_handler(static fn (): bool => true);
	}

	#[\Override]
	public function afterException($controller, $methodName, \Exception $exception): Response {
		if ($controller instanceof MelderController) {
			// still für die meldende Person, aber nicht unsichtbar für die Admins (Prüfung 3, Rest von Nr. 35)
			$this->melderFehler->melden($exception);
			return $controller->stillerFehler($exception);
		}
		if ($exception instanceof PlusNoetig) {
			return new JSONResponse(['fehler' => 'plus_noetig', 'funktion' => $exception->funktion], 403);
		}
		if ($exception instanceof Fehler) {
			/** @psalm-suppress ArgumentTypeCoercion Status kommt aus den festen Fabrikmethoden von Fehler */
			return new JSONResponse(['fehler' => $exception->kuerzel], $exception->status);
		}
		throw $exception;
	}
}
