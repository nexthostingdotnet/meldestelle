<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Controller;

use OCA\Meldestelle\AppInfo\Application;
use OCA\Meldestelle\Lizenz\Gratis;
use OCA\Meldestelle\Service\CraDienst;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * CRA-Baustein für Bearbeiter: Triage (Chiffrat) und Fristuhr eines Falls in einem CRA-Kanal. Angemeldet, CSRF-Token
 * Pflicht, Recht „bearbeiten“ am Fall (ZugriffDienst). Der Gratis-Teil (Uhr, Triage, Exporte im Browser) hängt nie an
 * Plus; die Server-Leistungen (Anker, signiertes Profil) prüft CraServer selbst.
 *
 * @psalm-api
 */
class CraController extends Controller {
	public function __construct(
		IRequest $request,
		private IUserSession $session,
		private CraDienst $dienst,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function uid(): string {
		return $this->session->getUser()?->getUID() ?? '';
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 300, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/faelle/{id}/cra/triage')]
	#[Gratis]
	public function triage(int $id, string $triage): JSONResponse {
		$this->dienst->triage($this->uid(), $id, $triage);
		return new JSONResponse(['ok' => true]);
	}

	/**
	 * Uhr stellen. Nur mitgeschickte Felder ändern sich (null löscht): art, beginn, massnahme, fw, mel, ab
	 * (Zeitpunkte als Unix-Sekunden). Mit Passwortbestätigung (Prüfung CRA-1): Wer eine Frist beendet oder verschiebt,
	 * muss es selbst sein; was eine Frist beendet oder verlängert, erfahren außerdem alle anderen Zuständigen.
	 */
	#[NoAdminRequired]
	#[PasswordConfirmationRequired]
	#[UserRateLimit(limit: 300, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/faelle/{id}/cra/uhr')]
	#[Gratis]
	public function uhr(int $id): JSONResponse {
		$p = $this->request->getParams();
		$eingabe = [];
		foreach (['art', 'beginn', 'massnahme', 'fw', 'mel', 'ab'] as $feld) {
			if (array_key_exists($feld, $p)) {
				/** @var mixed $v */
				$v = $p[$feld];
				// Formulare schicken Zahlen manchmal als Text; andere Typen prüft der Dienst (false ist immer ungültig)
				if (is_string($v) && $feld !== 'art' && preg_match('/^[0-9]{1,12}$/D', $v) === 1) {
					$eingabe[$feld] = (int)$v;
				} elseif (is_int($v) || is_string($v) || $v === null) {
					$eingabe[$feld] = $v;
				} else {
					$eingabe[$feld] = false;
				}
			}
		}
		return new JSONResponse($this->dienst->uhrSetzen($this->uid(), $id, $eingabe));
	}
}
