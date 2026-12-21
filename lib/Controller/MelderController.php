<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Controller;

use OCA\Meldestelle\AppInfo\Application;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Lizenz\Gratis;
use OCA\Meldestelle\Service\CheckDienst;
use OCA\Meldestelle\Service\Fehler;
use OCA\Meldestelle\Service\Krypto;
use OCA\Meldestelle\Service\MelderSeite;
use OCA\Meldestelle\Service\MeldungDienst;
use OCA\Meldestelle\Service\PostfachDienst;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\StreamResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\Security\RateLimiting\ILimiter;
use OCP\Security\RateLimiting\IRateLimitExceededException;

/**
 * Öffentliche Seiten für Hinweisgeber (ohne Konto). Bewusst:
 *  - ohne #[BruteForceProtection] und #[AnonRateLimit]: beide speichern die IP-Adresse. Schutz stattdessen über
 *    Drossel je Kanal (PostfachDienst), ohne IP. Eine Sperre je Fall gibt es bewusst nicht (Prüfung 6 Nr. 128).
 *  - ohne Nextcloud-CSRF-Token (dafür bräuchte der Melder eine Nextcloud-Sitzung): POST nur mit passender
 *    Herkunft (Origin/Referer derselbe Host, wenn der Browser sie sendet); im Postfach ist die geheime
 *    Sitzungsmarke im Formular zugleich das CSRF-Merkmal.
 *  - Fehler werden nie geloggt (FehlerMiddleware → stillerFehler()).
 *
 * @psalm-api
 */
class MelderController extends Controller {
	public function __construct(
		IRequest $request,
		private PostfachDienst $postfach,
		private MeldungDienst $meldung,
		private MelderSeite $seite,
		private CheckDienst $check,
		private ILimiter $limiter,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function kanal(string $token, bool $nurAktiv = false): Kanal {
		$k = $this->postfach->kanal($token);
		if ($k === null || $k->status === Kanal::ARCHIV || ($nurAktiv && $k->status !== Kanal::AKTIV)) {
			throw Fehler::nichtGefunden();
		}
		return $k;
	}

	/**
	 * POST nur von derselben Adresse. Zuerst Sec-Fetch-Site (setzt der Browser selbst, Seiten können es nicht
	 * fälschen): vorhanden → nur same-origin oder none. Ohne den Kopf (ältere Browser): Origin/Referer, wenn
	 * vorhanden. „Origin: null“ (wegen no-referrer) zählt nur dann als fehlend.
	 */
	private function herkunftPruefen(): void {
		$seite = strtolower($this->request->getHeader('Sec-Fetch-Site'));
		if ($seite !== '') {
			if (!in_array($seite, ['same-origin', 'none'], true)) {
				throw Fehler::verboten('herkunft');
			}
			return;
		}
		$eigen = strtolower($this->request->getServerHost());
		foreach (['Origin', 'Referer'] as $kopf) {
			$wert = $this->request->getHeader($kopf);
			if ($wert === '' || $wert === 'null') {
				continue;
			}
			$host = strtolower((string)parse_url($wert, PHP_URL_HOST));
			$port = parse_url($wert, PHP_URL_PORT);
			if ($port !== null && $port !== false) {
				$host .= ':' . $port;
			}
			if ($host !== $eigen) {
				throw Fehler::verboten('herkunft');
			}
			return;
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/m/{kanal}', requirements: ['kanal' => '[A-Za-z0-9]{22}'])]
	#[Gratis]
	public function start(string $kanal): TemplateResponse {
		$k = $this->kanal($kanal);
		$s = $this->seite->sprache($k, $this->request);
		return $this->seite->seite('start', $k, $s, [
			'pruefwert' => Krypto::pruefwert(Krypto::unb64($k->pkKanal)),
		]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/m/{kanal}/melden', requirements: ['kanal' => '[A-Za-z0-9]{22}'])]
	#[Gratis]
	public function formular(string $kanal): TemplateResponse {
		$k = $this->kanal($kanal);
		$s = $this->seite->sprache($k, $this->request);
		if ($k->status !== Kanal::AKTIV) {
			return $this->seite->seite('pause', $k, $s, []);
		}
		return $this->seite->seite(self::vorlage($k), $k, $s, $this->formularDaten($k));
	}

	/** Formular je Kanal-Art: Hinweisgeber oder Sicherheitslücke (CRA). */
	private static function vorlage(Kanal $k): string {
		return $k->istCra() ? 'formular_cra' : 'formular';
	}

	/** @return array<string, mixed> */
	private function formularDaten(Kanal $k): array {
		return [
			'marke' => $this->meldung->formularMarke($k),
			'eingabe' => [],
			'pk_kanal' => $k->pkKanal,
			// Ausweich-Weg auch nach Lizenzablauf, solange Schlüssel und Ausweichstelle da sind (PLAN-A 2.3)
			'pk_ausweich' => $this->meldung->ausweichMoeglich($k) ? $k->pkAusweich : null,
			'ort_aw' => $k->ortFuer('ausweich'),
			'rueckkanal' => $this->meldung->rueckkanal(),
			'gespraech' => $this->meldung->gespraechMoeglich(),
			'anhang_max_mb' => MeldungDienst::anhangMaxMb($k),
			'anhang_anzahl' => $k->einstellungInt('anhang_anzahl', 5),
			'anhang_summe_mb' => MeldungDienst::anhangSummeMb($k),
			'anonym' => $k->einstellungBool('anonym', true),
			'ohne_js' => $k->einstellungBool('ohne_js', true),
			'produkte' => $k->istCra() ? array_map(fn (array $p) => ['id' => is_string($p['id'] ?? null) ? $p['id'] : '', 'name' => is_string($p['name'] ?? null) ? $p['name'] : ''], $k->einstellungListeObjekte('cra_produkte')) : [],
			'dank' => $k->istCra() && $k->einstellungBool('cra_dank', true),
		];
	}

	/** Felder, die nach einem Fehler wieder im Formular stehen (nur in dieser Antwort, nirgends gespeichert). */
	private const FELDER = ['kategorie', 'beschreibung', 'wann_wo', 'beteiligte', 'anonym', 'name', 'kontakt', 'ausweich', 'gespraech', 'mail',
		'produkt', 'version', 'schritte', 'auswirkung', 'ausgenutzt', 'cvss', 'nennung'];

	/** Formular mit Fehlermeldung: Die Eingaben bleiben stehen – sonst wäre eine lange Meldung nach einem Tippfehler weg. */
	private function formularFehler(Kanal $k, string $s, string $fehler, int $status): TemplateResponse {
		$eingabe = [];
		foreach (self::FELDER as $f) {
			$eingabe[$f] = mb_substr($this->text($f), 0, MeldungDienst::MAX_TEXT + 1000);
		}
		return $this->seite->seite(self::vorlage($k), $k, $s, ['fehler' => $fehler, 'eingabe' => $eingabe] + $this->formularDaten($k), $status);
	}

	/** Meldung ohne JavaScript: normales Formular, Antwort ist die Bestätigungsseite mit Nummer und Code. */
	#[PublicPage]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'POST', url: '/m/{kanal}/melden', requirements: ['kanal' => '[A-Za-z0-9]{22}'])]
	#[Gratis]
	public function senden(string $kanal): TemplateResponse {
		$this->herkunftPruefen();
		$k = $this->kanal($kanal, true);
		$s = $this->seite->sprache($k, $this->request);
		$dateien = $this->dateien('anhang');
		if ($this->uploadFehler('anhang')) {
			$this->wegwerfen($dateien);
			return $this->formularFehler($k, $s, 'anhang_groesse', Http::STATUS_BAD_REQUEST);
		}
		if (!$k->einstellungBool('ohne_js', true) || $this->text('website') !== '' || !$this->meldung->markeGueltig($k, $this->text('marke'))) {
			$this->wegwerfen($dateien);
			return $this->formularFehler($k, $s, 'marke', Http::STATUS_BAD_REQUEST);
		}
		if (!$this->meldung->drosselOk($k)) {
			$this->wegwerfen($dateien);
			return $this->formularFehler($k, $s, 'drossel', Http::STATUS_TOO_MANY_REQUESTS);
		}
		try {
			$erg = $this->meldung->ohneJs($k, [
				'kategorie' => $this->text('kategorie'),
				'beschreibung' => $this->text('beschreibung'),
				'wann_wo' => $this->text('wann_wo'),
				'beteiligte' => $this->text('beteiligte'),
				'anonym' => $this->text('anonym', '1') === '1',
				'name' => $this->text('name'),
				'kontakt' => $this->text('kontakt'),
				'ausweich' => $this->text('ausweich') === '1',
				'gespraech' => $this->text('gespraech') === '1',
				'mail' => $this->text('mail'),
				'cra' => $k->istCra() ? [
					'produkt' => $this->text('produkt'),
					'version' => $this->text('version'),
					'schritte' => $this->text('schritte'),
					'auswirkung' => $this->text('auswirkung'),
					'ausgenutzt' => $this->text('ausgenutzt'),
					'cvss' => $this->text('cvss'),
					'nennung' => $this->text('nennung') === '1',
				] : null,
			], $dateien);
		} catch (Fehler $f) {
			$this->wegwerfen($dateien);
			return $this->formularFehler($k, $s, $f->kuerzel, Http::STATUS_BAD_REQUEST);
		}
		return $this->seite->seite('danke', $k, $s, $erg);
	}

	/** Meldung mit JavaScript: alles verschlüsselt. Antwort JSON; Code und Schlüssel kennt nur der Browser. */
	#[PublicPage]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'POST', url: '/m/{kanal}/senden', requirements: ['kanal' => '[A-Za-z0-9]{22}'])]
	#[Gratis]
	public function sendenJs(string $kanal): JSONResponse {
		$this->herkunftPruefen();
		$k = $this->kanal($kanal, true);
		$s = $this->seite->sprache($k, $this->request);
		$dateien = $this->dateien('anhang');
		/** @var mixed $metas */
		$metas = $this->request->getParam('anhang_meta', []);
		if ($this->uploadFehler('anhang')) {
			$this->wegwerfen($dateien);
			return MelderSeite::json(['fehler' => 'anhang_groesse'], Http::STATUS_BAD_REQUEST);
		}
		if ($this->text('website') !== '' || !$this->meldung->markeGueltig($k, $this->text('marke'))) {
			$this->wegwerfen($dateien);
			return MelderSeite::json(['fehler' => 'marke'], Http::STATUS_BAD_REQUEST);
		}
		// vor der Drossel: Der Browser versiegelt mit dem neuen Schlüssel und schickt die Meldung gleich noch einmal
		if (!$this->meldung->schluesselAktuell($k, $this->text('pk'), $this->text('ausweich') === '1')) {
			$this->wegwerfen($dateien);
			return $this->schluesselNeu($k);
		}
		if (!$this->meldung->drosselOk($k)) {
			$this->wegwerfen($dateien);
			return MelderSeite::json(['fehler' => 'drossel'], Http::STATUS_TOO_MANY_REQUESTS);
		}
		$mitMeta = [];
		foreach ($dateien as $i => $d) {
			/** @var mixed $m */
			$m = is_array($metas) ? ($metas[$i] ?? '') : '';
			$mitMeta[] = ['tmp' => $d['tmp'], 'groesse' => $d['groesse'], 'meta' => is_string($m) ? $m : ''];
		}
		try {
			$erg = $this->meldung->mitJs($k, [
				'kopf' => $this->text('kopf'),
				'meldung' => $this->text('meldung'),
				'h_fall' => $this->text('h_fall'),
				'h_dialog' => $this->text('h_dialog'),
				'h_melder' => $this->text('h_melder'),
				'melder_pk' => $this->text('melder_pk'),
				'melder_auth' => $this->text('melder_auth'),
				'ausweich' => $this->text('ausweich') === '1',
				'gespraech' => $this->text('gespraech') === '1',
				'mail' => $this->text('mail'),
			], $mitMeta);
		} catch (Fehler $f) {
			$this->wegwerfen($dateien);
			// Schlüsselwechsel genau während des Speicherns: neuen Stand laden
			return $f->kuerzel === 'schluessel' ? $this->schluesselNeu($this->kanal($kanal, true)) : MelderSeite::json(['fehler' => $f->kuerzel], Http::STATUS_BAD_REQUEST);
		}
		return MelderSeite::json(['eingang' => $this->seite->datum($s, $erg['eingang']), 'rueckmeldung' => $this->seite->datum($s, $erg['rueckmeldung'])] + $erg);
	}

	/** Der Kanal hat inzwischen einen anderen Schlüssel als das offene Formular: die neuen öffentlichen Schlüssel mitgeben. */
	private function schluesselNeu(Kanal $k): JSONResponse {
		return MelderSeite::json([
			'fehler' => 'schluessel',
			'pk' => $k->pkKanal,
			'pk_ausweich' => $this->meldung->ausweichMoeglich($k) ? (string)$k->pkAusweich : '',
		], Http::STATUS_CONFLICT);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/m/{kanal}/postfach', requirements: ['kanal' => '[A-Za-z0-9]{22}'])]
	#[Gratis]
	public function postfach(string $kanal): TemplateResponse {
		$k = $this->kanal($kanal);
		return $this->seite->seite('postfach', $k, $this->seite->sprache($k, $this->request), []);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'POST', url: '/m/{kanal}/postfach', requirements: ['kanal' => '[A-Za-z0-9]{22}'])]
	#[Gratis]
	public function anmelden(string $kanal): TemplateResponse {
		$this->herkunftPruefen();
		$k = $this->kanal($kanal);
		$s = $this->seite->sprache($k, $this->request);
		// Optional (Admin-Schalter, auf der Meldeseite offengelegt): Nextcloud-Drossel nach IP – hält die IP kurz im Cache
		if ($this->check->ipSchutz()) {
			try {
				$this->limiter->registerAnonRequest('meldestelle-postfach', 30, 900, $this->request->getRemoteAddress());
			} catch (IRateLimitExceededException) {
				return $this->seite->seite('postfach', $k, $s, ['fehler' => 'drossel'], Http::STATUS_TOO_MANY_REQUESTS);
			}
		}
		$erg = $this->postfach->anmelden($k, $this->text('nummer'), $this->text('code'));
		if (!$erg['ok'] || !isset($erg['marke'])) {
			return $this->seite->seite('postfach', $k, $s, ['fehler' => $erg['grund'] ?? 'falsch'], Http::STATUS_FORBIDDEN);
		}
		return $this->ansicht($k, $s, $erg['marke'], null);
	}

	private function ansicht(Kanal $k, string $s, string $marke, ?string $hinweis, string $entwurf = '', int $nichtBereinigt = 0): TemplateResponse {
		try {
			$sitz = $this->postfach->sitzung($k, $marke);
		} catch (Fehler) {
			return $this->seite->seite('postfach', $k, $s, ['fehler' => 'abgelaufen'], Http::STATUS_FORBIDDEN);
		}
		$daten = $this->postfach->ansicht($sitz['fall'], $sitz['sk']);
		sodium_memzero($sitz['sk']);
		return $this->seite->seite('ansicht', $k, $s, $daten + [
			'marke' => $marke,
			'nummer' => $sitz['fall']->nummer,
			'hinweis' => $hinweis,
			'entwurf' => $entwurf,
			'nicht_bereinigt' => $nichtBereinigt,
			'anhang_max_mb' => MeldungDienst::anhangMaxMb($k),
			'anhang_anzahl' => $k->einstellungInt('anhang_anzahl', 5),
			'anhang_summe_mb' => MeldungDienst::anhangSummeMb($k),
			'anhaenge' => $this->postfach->anhaengeFuerMelder($sitz['fall']),
		]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'POST', url: '/m/{kanal}/postfach/antwort', requirements: ['kanal' => '[A-Za-z0-9]{22}'])]
	#[Gratis]
	public function antwort(string $kanal): TemplateResponse {
		$this->herkunftPruefen();
		$k = $this->kanal($kanal);
		$s = $this->seite->sprache($k, $this->request);
		$marke = $this->text('marke');
		$dateien = $this->dateien('anhang');
		try {
			$sitz = $this->postfach->sitzung($k, $marke);
		} catch (Fehler) {
			$this->wegwerfen($dateien);
			return $this->seite->seite('postfach', $k, $s, ['fehler' => 'abgelaufen'], Http::STATUS_FORBIDDEN);
		}
		$hinweis = 'gesendet';
		$nichtBereinigt = 0;
		try {
			if ($this->uploadFehler('anhang')) {
				throw Fehler::ungueltig('anhang_groesse');
			}
			$nichtBereinigt = $this->postfach->antworten($k, $sitz['fall'], $sitz['sk'], $this->text('text'), $dateien, $this->text('bestaetigung') === '1');
		} catch (Fehler $f) {
			$this->wegwerfen($dateien);
			$hinweis = $f->kuerzel;
		} catch (\OCA\Meldestelle\Lizenz\PlusNoetig) {
			$this->wegwerfen($dateien);
			$hinweis = 'plus';
		} finally {
			sodium_memzero($sitz['sk']);
		}
		return $this->ansicht($k, $s, $marke, $hinweis, $hinweis === 'gesendet' ? '' : $this->text('text'), $nichtBereinigt);
	}

	/** Anhang aus einer Nachricht der Stelle (Dialogschlüssel), auf dem Server entschlüsselt. */
	#[PublicPage]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'POST', url: '/m/{kanal}/postfach/anhang', requirements: ['kanal' => '[A-Za-z0-9]{22}'])]
	#[Gratis]
	public function anhang(string $kanal): Response {
		$this->herkunftPruefen();
		$k = $this->kanal($kanal);
		$sitz = $this->postfach->sitzung($k, $this->text('marke'));
		try {
			$datei = $this->postfach->anhangFuerMelder($sitz['fall'], $sitz['sk'], (int)$this->text('id'));
		} finally {
			sodium_memzero($sitz['sk']);
		}
		$r = new StreamResponse($datei['strom']);
		$r->addHeader('Content-Type', 'application/octet-stream');
		$r->addHeader('Content-Disposition', 'attachment; filename="' . $datei['name'] . '"');
		return MelderSeite::absichern($r);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'POST', url: '/m/{kanal}/postfach/abmelden', requirements: ['kanal' => '[A-Za-z0-9]{22}'])]
	#[Gratis]
	public function abmelden(string $kanal): TemplateResponse {
		$k = $this->kanal($kanal);
		$this->postfach->abmelden($this->text('marke'));
		return $this->seite->seite('postfach', $k, $this->seite->sprache($k, $this->request), ['hinweis' => 'abgemeldet']);
	}

	/** Neutrale Antwort für jeden Fehler – ohne Log, ohne Details. */
	#[Gratis]
	public function stillerFehler(\Throwable $e): Response {
		$status = $e instanceof Fehler && in_array($e->status, [400, 403, 404, 409, 429], true) ? $e->status : Http::STATUS_NOT_FOUND;
		if (str_contains($this->request->getHeader('Accept'), 'application/json')) {
			return MelderSeite::json(['fehler' => $status === 404 ? 'nicht_gefunden' : 'fehler'], $status);
		}
		return $this->seite->fehler($status);
	}

	private function text(string $name, string $standard = ''): string {
		/** @var mixed $v */
		$v = $this->request->getParam($name, $standard);
		return is_string($v) ? $v : $standard;
	}

	/**
	 * Hat PHP eine Datei verworfen (größer als upload_max_filesize, abgebrochen)? Ohne diese Prüfung ginge die Meldung
	 * ohne den Anhang durch, und die meldende Person hielte ihren Beleg für übermittelt. Ist die ganze Anfrage größer
	 * als post_max_size, verwirft PHP alle Felder – auch das fällt hier auf.
	 */
	private function uploadFehler(string $feld): bool {
		$f = $this->request->getUploadedFile($feld);
		/** @var mixed $e */
		foreach ((array)($f['error'] ?? []) as $e) {
			if (!in_array((int)$e, [UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE], true)) {
				return true;
			}
		}
		return $this->text('marke') === '' && (int)$this->request->getHeader('Content-Length') > 1048576;
	}

	/** @return list<array{tmp: string, groesse: int}> */
	private function dateien(string $feld): array {
		$f = $this->request->getUploadedFile($feld);
		if (!isset($f['tmp_name'])) {
			return [];
		}
		$tmp = (array)$f['tmp_name'];
		$groesse = (array)($f['size'] ?? []);
		$fehler = (array)($f['error'] ?? []);
		$aus = [];
		foreach ($tmp as $i => $t) {
			if (!is_string($t) || $t === '' || (int)($fehler[$i] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($t)) {
				continue;
			}
			$aus[] = ['tmp' => $t, 'groesse' => (int)($groesse[$i] ?? 0)];
		}
		return $aus;
	}

	/** @param list<array{tmp: string, groesse: int}> $dateien */
	private function wegwerfen(array $dateien): void {
		foreach ($dateien as $d) {
			MeldungDienst::tmpVernichten($d['tmp']);
		}
	}
}
