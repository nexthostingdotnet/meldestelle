<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Controller;

use OCA\Meldestelle\AppInfo\Application;
use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Lizenz\Gratis;
use OCA\Meldestelle\Plus\Plus;
use OCA\Meldestelle\Service\CheckDienst;
use OCA\Meldestelle\Service\CraDienst;
use OCA\Meldestelle\Service\CraProfil;
use OCA\Meldestelle\Service\CraServer;
use OCA\Meldestelle\Service\Fehler;
use OCA\Meldestelle\Service\KanalDienst;
use OCA\Meldestelle\Service\Krypto;
use OCA\Meldestelle\Service\LoeschDienst;
use OCA\Meldestelle\Service\NachweisDienst;
use OCA\Meldestelle\Service\ProfilDienst;
use OCA\Meldestelle\Service\WechselEmpfehlung;
use OCA\Meldestelle\Settings\AdminSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Defaults;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;

/**
 * Verwaltung für Nextcloud-Admins: Kanäle, Rollen, Texte, Fristen, Anonymitäts-Check, globale Schalter.
 * ALLE Routen nur für Admins oder Personen, denen die Einstellungsseite delegiert ist (#[AuthorizedAdminSetting];
 * „Alle Daten löschen“ nur echte Admins), immer mit CSRF-Token. Sie sehen hier nur Zähler –
 * keine Fälle, keine Inhalte (die Fall-API kennt keinen Admin-Sonderweg).
 *
 * @psalm-api
 */
class VerwaltungController extends Controller {
	public const BESTAETIGUNG = 'ALLES LOESCHEN';

	public function __construct(
		IRequest $request,
		private IUserSession $session,
		private KanalDienst $kanalDienst,
		private KanalRepo $kanaele,
		private FallRepo $faelle,
		private ProfilDienst $profile,
		private CheckDienst $check,
		private LoeschDienst $loeschen,
		private Plus $plus,
		private IAppConfig $appConfig,
		private IUserManager $nutzer,
		private IURLGenerator $url,
		private WechselEmpfehlung $wechsel,
		private CraDienst $cra,
		private CraProfil $craProfil,
		private CraServer $craServer,
		private Defaults $theming,
		private ?NachweisDienst $nachweis = null,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function uid(): string {
		return $this->session->getUser()?->getUID() ?? '';
	}

	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[FrontpageRoute(verb: 'GET', url: '/api/admin')]
	#[Gratis]
	public function stand(): JSONResponse {
		$kanaele = [];
		foreach ($this->kanaele->alle() as $k) {
			$rollen = [];
			foreach ($this->kanaele->rollenVonKanal($k->id) as $r) {
				$rollen[] = ['id' => $r->id, 'user_id' => $r->userId, 'name' => $this->nutzer->getDisplayName($r->userId) ?? $r->userId,
					'rolle' => $r->rolle, 'status' => $r->status, 'von' => $r->aktivVon, 'bis' => $r->aktivBis];
			}
			$kanaele[] = [
				'id' => $k->id, 'name' => $k->name, 'art' => $k->art, 'profil' => $k->profil, 'status' => $k->status,
				'adresse' => $this->url->getAbsoluteURL($this->url->linkToRoute(Application::APP_ID . '.melder.start', ['kanal' => $k->token])),
				'ort' => $k->schluesselOrt, 'ort_aw' => $k->ortAw, 'ausweich' => $k->pkAusweich !== null,
				'notfall' => $k->pkNotfall !== null,
				'pruefwert' => Krypto::pruefwert(Krypto::unb64($k->pkKanal)),
				'einstellungen' => $k->einstellungen, 'fristen' => $k->fristen, 'werte' => $this->profile->werte($k),
				'zaehler' => $this->faelle->zaehler($k->id), 'rollen' => $rollen,
				'wechsel' => $this->wechsel->offen($k, 'kanal') || $this->wechsel->offen($k, 'ausweich'),
			];
		}
		return new JSONResponse([
			'kanaele' => $kanaele,
			// Das CRA-Profil (Hinweise, Checkliste) steht mit in der Liste; die Länderauswahl blendet es aus
			'profile' => [...$this->profile->alle(), $this->profile->profil(ProfilDienst::CRA)],
			'grenze' => $this->plus->kanalGrenze(),
			'cra' => [
				'plus' => $this->plus->hat('cra'),
				'grenze' => $this->plus->craProduktGrenze(),
				'genutzt' => $this->cra->produkteGenutzt(),
				'profil' => $this->craProfil->profil(),
				'server' => $this->craServer->an(),
			],
			'einstellungen' => $this->einstellungen(),
			'check' => $this->check->ergebnis(),
			'nachweis' => $this->nachweisStand(),
			'sprachen' => KanalDienst::SPRACHEN,
			'instanzname' => $this->theming->getName(),
			'typen' => KanalDienst::STANDARD_TYPEN,
		]);
	}

	/**
	 * Kein Schalter „Daten beim Entfernen löschen“ mehr (Prüfung 6 Nr. 125): Nextcloud führt die Uninstall-Schritte schon
	 * beim Deaktivieren und bei Upgrades aus. Gelöscht wird nur über „Alle Daten löschen“ (echte Admins) oder
	 * occ meldestelle:daten-loeschen.
	 *
	 * @return array{cra_server: bool, menue_link: bool, ip_schutz: bool, nachweis_anker: bool}
	 */
	private function einstellungen(): array {
		return [
			'cra_server' => $this->craServer->an(),
			'menue_link' => $this->appConfig->getValueBool(Application::APP_ID, 'menue_link', false),
			'ip_schutz' => $this->appConfig->getValueBool(Application::APP_ID, 'ip_schutz', false),
			// Zeitstempel für den Tagesnachweis holen (Plus „anker“; eigene Übertragung, daher abschaltbar)
			'nachweis_anker' => $this->appConfig->getValueBool(Application::APP_ID, 'nachweis_anker', true),
		];
	}

	#[UserRateLimit(limit: 20, period: 3600)]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[FrontpageRoute(verb: 'POST', url: '/api/admin/kanal')]
	#[Gratis]
	public function kanalAnlegen(string $name, string $profil = 'eu', string $art = 'hinweis', string $organisation = ''): JSONResponse {
		$k = $this->kanalDienst->anlegen($name, $profil, $this->uid(), $art, $organisation);
		return new JSONResponse(['id' => $k->id]);
	}

	/**
	 * Passwortbestätigung (Prüfung 6 Nr. 129): Fristen und Löschregeln entscheiden, wann Fälle und Protokoll gelöscht werden.
	 *
	 * @param array<string, mixed>|null $einstellungen
	 * @param array<string, mixed>|null $fristen
	 */
	#[PasswordConfirmationRequired]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[FrontpageRoute(verb: 'PUT', url: '/api/admin/kanal/{id}')]
	#[Gratis]
	public function kanalAendern(int $id, ?string $name = null, ?string $profil = null, ?string $status = null, ?array $einstellungen = null, ?array $fristen = null): JSONResponse {
		$e = array_filter(['name' => $name, 'profil' => $profil, 'status' => $status, 'einstellungen' => $einstellungen, 'fristen' => $fristen], fn ($v) => $v !== null);
		$this->kanalDienst->aendern($id, $e, $this->uid());
		return new JSONResponse(['ok' => true]);
	}

	/** Nur leere Kanäle ohne schützenswertes Protokoll lassen sich löschen; sonst bleibt Archivieren. */
	#[PasswordConfirmationRequired]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/admin/kanal/{id}')]
	#[Gratis]
	public function kanalLoeschen(int $id): JSONResponse {
		$this->kanalDienst->loeschen($id);
		return new JSONResponse(['ok' => true]);
	}

	#[PasswordConfirmationRequired]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[FrontpageRoute(verb: 'POST', url: '/api/admin/kanal/{id}/rolle')]
	#[Gratis]
	public function rolleHinzu(int $id, string $user_id, string $rolle, ?string $von = null, ?string $bis = null): JSONResponse {
		if ($this->nutzer->get($user_id) === null) {
			throw Fehler::ungueltig('nutzer');
		}
		$r = $this->kanalDienst->rolleHinzu($id, $user_id, $rolle, $von === '' ? null : $von, $bis === '' ? null : $bis, $this->uid());
		return new JSONResponse(['id' => $r->id, 'status' => $r->status]);
	}

	/** Zeitraum ändern verlängert den Zugriff auf Fälle: wie Rolle hinzufügen mit Passwortbestätigung. */
	#[PasswordConfirmationRequired]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[FrontpageRoute(verb: 'PUT', url: '/api/admin/kanal/{id}/rolle/{rolle}')]
	#[Gratis]
	public function rolleZeitraum(int $id, int $rolle, ?string $von = null, ?string $bis = null): JSONResponse {
		$this->kanalDienst->rolleZeitraum($id, $rolle, $von === '' ? null : $von, $bis === '' ? null : $bis, $this->uid());
		return new JSONResponse(['ok' => true]);
	}

	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/admin/kanal/{id}/rolle/{rolle}')]
	#[Gratis]
	public function rolleEntfernen(int $id, int $rolle): JSONResponse {
		$this->kanalDienst->rolleEntfernen($id, $rolle, $this->uid());
		return new JSONResponse(['ok' => true]);
	}

	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[FrontpageRoute(verb: 'GET', url: '/api/admin/nutzer')]
	#[UserRateLimit(limit: 300, period: 3600)]
	#[Gratis]
	public function nutzer(string $suche = ''): JSONResponse {
		return new JSONResponse($this->kanalDienst->nutzerSuchen($suche));
	}

	/** @return array{tage: list<array{tag: string, anzahl: int, verankert: bool}>, anker: bool, fehler: ?string} */
	private function nachweisStand(): array {
		return [
			'tage' => $this->nachweis?->liste(14) ?? [],
			'anker' => $this->plus->hat('anker'),
			'fehler' => $this->nachweis?->letzterFehler(),
		];
	}

	/** Tagesnachweis des Bearbeitungsprotokolls prüfen (gratis; Anker-Belege mit Plus). Nur Zahlen und Tage, keine Inhalte. */
	#[UserRateLimit(limit: 10, period: 3600)]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[FrontpageRoute(verb: 'POST', url: '/api/admin/nachweis')]
	#[Gratis]
	public function nachweisPruefen(): JSONResponse {
		if ($this->nachweis === null) {
			return new JSONResponse(['fehler' => 'nicht_verfuegbar'], 503);
		}
		$this->nachweis->siegeln();
		return new JSONResponse($this->nachweis->pruefen());
	}

	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[FrontpageRoute(verb: 'POST', url: '/api/admin/check')]
	#[Gratis]
	public function check(string $punkt, bool $an): JSONResponse {
		$this->check->bestaetigen($punkt, $an, $this->uid());
		return new JSONResponse($this->check->ergebnis());
	}

	#[PasswordConfirmationRequired]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[FrontpageRoute(verb: 'POST', url: '/api/admin/einstellungen')]
	#[Gratis]
	public function einstellungenSetzen(?bool $menue_link = null, ?bool $ip_schutz = null, ?bool $cra_server = null, ?bool $nachweis_anker = null): JSONResponse {
		if ($cra_server !== null) {
			$this->craServer->schalten($cra_server, $this->uid());
		}
		foreach (['menue_link' => $menue_link, 'ip_schutz' => $ip_schutz, 'nachweis_anker' => $nachweis_anker] as $k => $v) {
			if ($v !== null) {
				$this->appConfig->setValueBool(Application::APP_ID, $k, $v);
			}
		}
		return new JSONResponse($this->einstellungen());
	}

	/** Alle Fälle, Kanäle und Schlüssel dieser App endgültig löschen (Passwort + Bestätigungstext). */
	#[PasswordConfirmationRequired]
	#[UserRateLimit(limit: 3, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/admin/daten-loeschen')]
	#[Gratis]
	public function datenLoeschen(string $bestaetigung): JSONResponse {
		if ($bestaetigung !== self::BESTAETIGUNG) {
			throw Fehler::ungueltig('bestaetigung');
		}
		$this->loeschen->allesLoeschen();
		return new JSONResponse(['ok' => true]);
	}
}
