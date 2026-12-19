<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Controller;

use OCA\Meldestelle\AppInfo\Application;
use OCA\Meldestelle\Lizenz\Gratis;
use OCA\Meldestelle\Lizenz\Hinweise;
use OCA\Meldestelle\Lizenz\Uebersicht;
use OCA\Meldestelle\Service\Fehler;
use OCA\Meldestelle\Service\ZugriffDienst;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Util;

/** Bearbeiter-Oberfläche. Nur für Beteiligte (Rolle oder Freigabe); alle anderen bekommen 404. *
 * @psalm-api
 */
class SeiteController extends Controller {
	public function __construct(
		IRequest $request,
		private IUserSession $session,
		private ZugriffDienst $zugriff,
		private IInitialState $initialState,
		private Uebersicht $uebersicht,
		private Hinweise $hinweise,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/')]
	#[Gratis]
	public function index(): TemplateResponse {
		$uid = $this->session->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->zugriff->istBeteiligt($uid)) {
			throw Fehler::nichtGefunden();
		}
		$this->uebersicht->bereitstellen($this->initialState);
		// Test- oder Bewertungskarte (nur Admins, höchstens eine je Aufruf; Beschluss Reichweite 19.12.)
		$this->hinweise->bereitstellen($this->initialState);
		$this->initialState->provideInitialState('nutzer', $uid);
		Util::addScript(Application::APP_ID, Application::APP_ID . '-main');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-main');
		$r = new TemplateResponse(Application::APP_ID, 'main');
		$csp = new ContentSecurityPolicy();
		// libsodium (WebAssembly) für die Entschlüsselung im Browser
		$csp->allowEvalWasm(true);
		$csp->addAllowedWorkerSrcDomain('\'self\'');
		$csp->addAllowedWorkerSrcDomain('blob:');
		$r->setContentSecurityPolicy($csp);
		$r->addHeader('Cache-Control', 'no-store');
		$r->addHeader('Referrer-Policy', 'no-referrer');
		return $r;
	}
}
