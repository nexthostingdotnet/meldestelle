<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Settings;

use OCA\Meldestelle\AppInfo\Application;
use OCA\Meldestelle\Lizenz\Uebersicht;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IL10N;
use OCP\Settings\IDelegatedSettings;
use OCP\Util;

/**
 * Einstellungsseite der App im eigenen Abschnitt. Admins und Personen, denen ein Admin diese Seite delegiert hat
 * (Nextcloud prüft das; Routen der Seite tragen #[AuthorizedAdminSetting]).
 *
 * @psalm-api
 */
class AdminSettings implements IDelegatedSettings {
	public function __construct(
		private IInitialState $initialState,
		private Uebersicht $uebersicht,
		private IL10N $l,
	) {
	}

	#[\Override]
	public function getForm(): TemplateResponse {
		// Plus-Seite: vollständiger Stand für Admins (ohne Klartext-Schlüssel), dazu der Kurzstand „lizenz“
		$this->initialState->provideInitialState('plus', $this->uebersicht->fuerAdmin());
		$this->uebersicht->bereitstellen($this->initialState);
		Util::addScript(Application::APP_ID, Application::APP_ID . '-einstellungen');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-einstellungen');
		return new TemplateResponse(Application::APP_ID, 'einstellungen', [], TemplateResponse::RENDER_AS_BLANK);
	}

	#[\Override]
	public function getSection(): string {
		return Application::APP_ID;
	}

	#[\Override]
	public function getPriority(): int {
		return 10;
	}

	/** Name in der Verwaltung delegierter Rechte (Administration → Administrationsrechte) */
	#[\Override]
	public function getName(): ?string {
		return $this->l->t('Whistleblowing Channel');
	}

	/** Keine App-Konfiguration per Delegation freigeben: Änderungen laufen nur über die eigenen, geprüften Routen */
	#[\Override]
	public function getAuthorizedAppConfig(): array {
		return [];
	}
}
