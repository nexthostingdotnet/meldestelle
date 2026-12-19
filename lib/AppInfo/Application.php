<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\AppInfo;

use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Diagnose\AppDiagnose;
use OCA\Meldestelle\Listener\NutzerGeloescht;
use OCA\Meldestelle\Lizenz\DiagnoseQuelle;
use OCA\Meldestelle\Lizenz\FunktionenQuelle;
use OCA\Meldestelle\Lizenz\HinweisQuelle;
use OCA\Meldestelle\Lizenz\InhaltQuelle;
use OCA\Meldestelle\Lizenz\Notifier;
use OCA\Meldestelle\Lizenz\PlusMiddleware;
use OCA\Meldestelle\Middleware\FehlerMiddleware;
use OCA\Meldestelle\Notification\Hinweise;
use OCA\Meldestelle\Plus\Funktionen;
use OCA\Meldestelle\Plus\GepflegteInhalte;
use OCA\Meldestelle\Plus\Hinweise as KartenHinweise;
use OCA\Meldestelle\Service\ZugriffDienst;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\IAppConfig;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\User\Events\UserDeletedEvent;

/** @psalm-api */
class Application extends App implements IBootstrap {
	public const APP_ID = 'meldestelle';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	#[\Override]
	public function register(IRegistrationContext $context): void {
		// Lizenzpaket (lib/Lizenz, erzeugt aus pakete/lizenz): Plus-Funktionen der App und Benachrichtigungen
		$context->registerServiceAlias(FunktionenQuelle::class, Funktionen::class);
		$context->registerServiceAlias(HinweisQuelle::class, KartenHinweise::class);
		$context->registerServiceAlias(DiagnoseQuelle::class, AppDiagnose::class);
		// gepflegte Länderprofile vom Lizenzserver (SCHNITTSTELLE 3.15)
		$context->registerServiceAlias(InhaltQuelle::class, GepflegteInhalte::class);
		$context->registerNotifierService(Notifier::class);
		// Meldestelle selbst
		$context->registerNotifierService(Hinweise::class);
		// Reihenfolge wichtig: afterException läuft rückwärts, FehlerMiddleware sieht Ausnahmen also zuerst
		// (Melder-Seiten bleiben neutral, nie ein 403 plus_noetig an Meldende).
		$context->registerMiddleware(PlusMiddleware::class);
		$context->registerMiddleware(FehlerMiddleware::class);
		$context->registerEventListener(UserDeletedEvent::class, NutzerGeloescht::class);
	}

	#[\Override]
	public function boot(IBootContext $context): void {
		$context->injectFn(function (INavigationManager $nav, IUserSession $session, ZugriffDienst $zugriff, IURLGenerator $url, IFactory $l10n, IAppConfig $config, KanalRepo $kanaele): void {
			$user = $session->getUser();
			if ($user === null) {
				return;
			}
			$l = $l10n->get(self::APP_ID);
			// Arbeitsbereich nur für Beteiligte (Rolle oder Freigabe) – alle anderen sehen nicht, dass es ihn gibt
			if ($zugriff->istBeteiligt($user->getUID())) {
				$nav->add([
					'id' => self::APP_ID,
					'order' => 60,
					'href' => $url->linkToRoute(self::APP_ID . '.seite.index'),
					'icon' => $url->imagePath(self::APP_ID, 'app.svg'),
					'name' => $l->t('Whistleblowing'),
				]);
			}
			// Optional: Link zur Meldeseite für alle Nutzer (die öffentliche Seite, ohne Bezug zum Konto)
			if ($config->getValueBool(self::APP_ID, 'menue_link', false)) {
				foreach ($kanaele->alle() as $k) {
					if ($k->status === Kanal::AKTIV) {
						$nav->add([
							'id' => self::APP_ID . '-melden',
							'order' => 61,
							'href' => $url->linkToRoute(self::APP_ID . '.melder.start', ['kanal' => $k->token]),
							'icon' => $url->imagePath(self::APP_ID, 'app.svg'),
							'name' => $l->t('Report a concern'),
							'type' => 'link',
						]);
						break;
					}
				}
			}
		});
	}
}
