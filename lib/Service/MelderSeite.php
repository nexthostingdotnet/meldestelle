<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\AppInfo\Application;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Http\StilleSeite;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\EmptyContentSecurityPolicy;
use OCP\AppFramework\Http\EmptyFeaturePolicy;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Defaults;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\L10N\IFactory;

/**
 * Bausteine der öffentlichen Melder-Seiten: Sprache (aus Link oder Accept-Language, nie gespeichert), strenge
 * Kopfzeilen (no-store, no-referrer, noindex, eigene CSP ohne fremde Quellen, kein Einbetten), Layout-Daten.
 *
 * @psalm-api
 */
class MelderSeite {
	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $url,
		private Defaults $theming,
		private IAppManager $apps,
		private ProfilDienst $profile,
		private CheckDienst $check,
		private Kategorien $kategorien,
		private IUserSession $session,
	) {
	}

	/** Sprache für den Melder: ?sprache= (nur Sprachen des Kanals), sonst Accept-Language, sonst erste des Kanals. */
	public function sprache(Kanal $k, IRequest $r): string {
		$erlaubt = $k->einstellungListe('sprachen') ?: ['en'];
		/** @var mixed $gewaehlt */
		$gewaehlt = $r->getParam('sprache');
		if (is_string($gewaehlt) && in_array($gewaehlt, $erlaubt, true)) {
			return $gewaehlt;
		}
		$kopf = strtolower($r->getHeader('Accept-Language'));
		foreach (explode(',', $kopf) as $teil) {
			$code = substr(trim(explode(';', $teil)[0]), 0, 2);
			if (in_array($code, $erlaubt, true)) {
				return $code;
			}
		}
		return $erlaubt[0];
	}

	/** Tag „JJJJ-MM-TT“ in der Schreibweise der Sprache (Mittag UTC: keine Verschiebung durch die Zeitzone). */
	public function datum(string $sprache, ?string $tag): string {
		return $tag === null || $tag === '' ? '' : self::datumText($this->l10n($sprache), $tag);
	}

	public static function datumText(IL10N $l, string $tag): string {
		/** @var mixed $t */
		$t = Tage::gueltig($tag) ? $l->l('date', new \DateTime($tag . ' 12:00:00', new \DateTimeZone('UTC')), ['width' => 'long']) : $tag;
		return is_string($t) && $t !== '' ? $t : $tag;
	}

	public function l10n(string $sprache): IL10N {
		// Gebietsschema wie die Sprache: sonst folgten Datumsangaben der Vorgabe der Instanz
		return $this->l10nFactory->get(Application::APP_ID, $sprache, $sprache);
	}

	/**
	 * @param array<string, mixed> $daten
	 */
	public function seite(string $vorlage, Kanal $k, string $sprache, array $daten, int $status = Http::STATUS_OK): TemplateResponse {
		$l = $this->l10n($sprache);
		$w = $this->profile->werte($k);
		$profil = $this->profile->profil($k->profil);
		$version = $this->apps->getAppVersion(Application::APP_ID);
		$basis = [
			'l' => $l,
			'sprache' => $sprache,
			'sprachen' => $k->einstellungListe('sprachen'),
			'kanal' => $k,
			// CRA-Kanal: Produkte des eingetragenen Herstellers (wie im Advisory), sonst Organisation bzw. Instanzname
			'organisation' => ($k->istCra() ? (string)$k->einstellung('cra_hersteller', '') : '')
				?: ((string)$k->einstellung('organisation', '') ?: $this->theming->getName()),
			'css' => $this->url->linkTo(Application::APP_ID, 'css/meldestelle-melder.css') . '?v=' . $version,
			'js' => $this->url->linkTo(Application::APP_ID, 'js/meldestelle-melder.mjs') . '?v=' . $version,
			'farbe' => $this->theming->getColorPrimary(),
			'start' => $this->url->linkToRoute(Application::APP_ID . '.melder.start', ['kanal' => $k->token]),
			'formular' => $this->url->linkToRoute(Application::APP_ID . '.melder.formular', ['kanal' => $k->token]),
			'postfach' => $this->url->linkToRoute(Application::APP_ID . '.melder.postfach', ['kanal' => $k->token]),
			'senden_js' => $this->url->linkToRoute(Application::APP_ID . '.melder.sendenJs', ['kanal' => $k->token]),
			'werte' => $w,
			// Schlüssel-Ort für ehrliche Texte (PLAN-A 3.4): Ende-zu-Ende oder Schlüssel auf dem Server
			'ort' => $k->schluesselOrt,
			'externe' => $this->externe($k, $profil, $sprache),
			'webserver_ok' => $this->check->webserverBestaetigt(),
			'ip_schutz' => $this->check->ipSchutz(),
			'kategorien' => $this->kategorien->fuerKanal($k, $l),
			// Prüfung 6 Nr. 132: Wer im selben Browser bei Nextcloud angemeldet ist, ist nicht anonym (Nextcloud schreibt die
			// Aktivität der Sitzung fort). Die Seiten warnen dann deutlich; gespeichert wird davon nichts.
			'angemeldet' => $this->session->isLoggedIn(),
			// CRA-Kanal: Link zur Offenlegungsrichtlinie (nur https, geprüft in KanalDienst)
			'richtlinie' => $k->istCra() && is_string($k->einstellung('cra_richtlinie', '')) ? (string)$k->einstellung('cra_richtlinie', '') : '',
		];
		$antwort = new StilleSeite(Application::APP_ID, 'oeffentlich/' . $vorlage, array_merge($basis, $daten), TemplateResponse::RENDER_AS_BLANK);
		$antwort->setStatus($status);
		return self::absichern($antwort);
	}

	/** Neutrale Fehlerseite (ohne Kanalbezug), Sprache aus Accept-Language. */
	public function fehler(int $status): TemplateResponse {
		$sprache = $this->l10nFactory->findLanguage(Application::APP_ID);
		$r = new StilleSeite(Application::APP_ID, 'oeffentlich/fehler', [
			'l' => $this->l10nFactory->get(Application::APP_ID, $sprache),
			'sprache' => substr($sprache, 0, 2),
			'css' => $this->url->linkTo(Application::APP_ID, 'css/meldestelle-melder.css') . '?v=' . $this->apps->getAppVersion(Application::APP_ID),
		], TemplateResponse::RENDER_AS_BLANK);
		$r->setStatus($status);
		return self::absichern($r);
	}

	/** @param array<string, mixed> $profil
	 * @return list<array{name: string, url: string}>|string */
	private function externe(Kanal $k, array $profil, string $sprache): array|string {
		$eigen = $k->text('externe', $sprache);
		if ($eigen !== '') {
			return $eigen;
		}
		return self::externeListe($profil);
	}

	/** @template T of Response
	 * @param T $r
	 * @return T */
	public static function absichern(Response $r): Response {
		$csp = new EmptyContentSecurityPolicy();
		$csp->addAllowedScriptDomain('\'self\'');
		$csp->addAllowedStyleDomain('\'self\'');
		$csp->addAllowedImageDomain('\'self\'');
		$csp->addAllowedImageDomain('data:');
		$csp->addAllowedConnectDomain('\'self\'');
		$csp->addAllowedFormActionDomain('\'self\'');
		$csp->addAllowedFrameAncestorDomain('\'none\'');
		$csp->allowEvalWasm(true);
		$r->setContentSecurityPolicy($csp);
		$r->addHeader('Cache-Control', 'no-store, no-cache, must-revalidate, private');
		$r->addHeader('Pragma', 'no-cache');
		$r->addHeader('Referrer-Policy', 'no-referrer');
		$r->addHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
		$r->addHeader('X-Frame-Options', 'DENY');
		// Leere Feature-Policy: sonst schickt Nextcloud dieselben Funktionen doppelt (Warnung in der Browser-Konsole)
		$r->setFeaturePolicy(new EmptyFeaturePolicy());
		$r->addHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), interest-cohort=()');
		$r->addHeader('Cross-Origin-Opener-Policy', 'same-origin');
		return $r;
	}

	/** @param array<array-key, mixed> $daten */
	public static function json(array $daten, int $status = Http::STATUS_OK): JSONResponse {
		/** @psalm-suppress ArgumentTypeCoercion */
		return self::absichern(new JSONResponse($daten, $status));
	}

	/**
	 * @param array<string, mixed> $profil
	 * @return list<array{name: string, url: string}>
	 */
	public static function externeListe(array $profil): array {
		$aus = [];
		/** @var mixed $liste */
		$liste = $profil['externe_stellen'] ?? [];
		if (!is_array($liste)) {
			return [];
		}
		/** @var mixed $s */
		foreach ($liste as $s) {
			if (!is_array($s)) {
				continue;
			}
			/** @var mixed $name */
			$name = $s['name'] ?? null;
			/** @var mixed $url */
			$url = $s['url'] ?? null;
			if (is_string($name) && is_string($url)) {
				$aus[] = ['name' => $name, 'url' => $url];
			}
		}
		return $aus;
	}
}
