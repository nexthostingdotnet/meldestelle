<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Controller;

use OCA\Meldestelle\AppInfo\Application;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Db\ProtokollRepo;
use OCA\Meldestelle\Db\Rolle;
use OCA\Meldestelle\Lizenz\Gratis;
use OCA\Meldestelle\Lizenz\Plus as PlusPflicht;
use OCA\Meldestelle\Plus\Plus;
use OCA\Meldestelle\Service\BerichtDienst;
use OCA\Meldestelle\Service\Fehler;
use OCA\Meldestelle\Service\Kategorien;
use OCA\Meldestelle\Service\Krypto;
use OCA\Meldestelle\Service\LoeschDienst;
use OCA\Meldestelle\Service\ProfilDienst;
use OCA\Meldestelle\Service\SchluesselDienst;
use OCA\Meldestelle\Service\VorlagenDienst;
use OCA\Meldestelle\Service\WechselEmpfehlung;
use OCA\Meldestelle\Service\ZugriffDienst;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;

/**
 * Arbeitsbereich der Bearbeiter: Kanäle mit eigener Rolle, Schlüssel, Berichte, Protokoll, Vorlagen.
 * Alle Routen: angemeldet, CSRF Pflicht; Rechte über ZugriffDienst / SchluesselDienst.
 *
 * @psalm-api
 */
class ArbeitController extends Controller {
	public function __construct(
		IRequest $request,
		private IUserSession $session,
		private ZugriffDienst $zugriff,
		private KanalRepo $kanaele,
		private SchluesselDienst $schluessel,
		private BerichtDienst $berichte,
		private VorlagenDienst $vorlagen,
		private LoeschDienst $loeschen,
		private ProtokollRepo $protokoll,
		private ProfilDienst $profile,
		private Kategorien $kategorien,
		private Plus $plus,
		private IURLGenerator $url,
		private IUserManager $nutzer,
		private WechselEmpfehlung $wechsel,
		private IL10N $l,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function uid(): string {
		return $this->session->getUser()?->getUID() ?? '';
	}

	/** Startdaten: eigene Kanäle mit Rollen, öffentliche Schlüssel, Profilwerte, eigener Schlüsselstand. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/start')]
	#[Gratis]
	public function start(): JSONResponse {
		$uid = $this->uid();
		/** @var array<int, Kanal> $kanaele */
		$kanaele = [];
		/** @var array<int, list<array<string, mixed>>> $rollen */
		$rollen = [];
		foreach ($this->zugriff->alleRollen($uid) as $r) {
			$k = $kanaele[$r->kanalId] ?? $this->kanaele->finde($r->kanalId);
			if ($k === null) {
				continue;
			}
			$kanaele[$r->kanalId] = $k;
			$rollen[$r->kanalId][] = ['rolle' => $r->rolle, 'status' => $r->status, 'von' => $r->aktivVon, 'bis' => $r->aktivBis, 'gilt' => $r->gilt($this->zugriff->heute())];
		}
		$aus = [];
		foreach ($kanaele as $kid => $k) {
			$aus[] = [
				'id' => $k->id, 'name' => $k->name, 'profil' => $k->profil, 'status' => $k->status,
				'adresse' => $this->url->getAbsoluteURL($this->url->linkToRoute(Application::APP_ID . '.melder.start', ['kanal' => $k->token])),
				'ort' => $k->schluesselOrt, 'ort_aw' => $k->ortAw, 'pk' => $k->pkKanal, 'pk_aw' => $k->pkAusweich, 'gen' => $k->gen, 'gen_aw' => $k->genAw,
				'pruefwert' => Krypto::pruefwert(Krypto::unb64($k->pkKanal)),
				'notfall' => $k->pkNotfall !== null, 'notfall_aw' => $k->pkNotfallAw !== null,
				'wechsel' => $this->wechsel->offen($k, 'kanal'), 'wechsel_aw' => $this->wechsel->offen($k, 'ausweich'),
				'rollen' => $rollen[$kid] ?? [], 'werte' => $this->profile->werte($k),
				'kategorien' => $this->kategorien->fuerKanal($k, $this->l),
				'bearbeiter' => $this->mitglieder($k),
				'sprachen' => $k->einstellungListe('sprachen'),
				'art' => $k->art,
				// CRA-Kanal: Angaben für Triage und Exporte (ENISA-Ausfüllhilfe, CSAF) im Browser
				'cra' => $k->istCra() ? [
					'produkte' => $k->einstellungListeObjekte('cra_produkte'),
					'hersteller' => (string)$k->einstellung('cra_hersteller', ''),
					'kontakt' => (string)$k->einstellung('cra_kontakt', ''),
					'csaf_ns' => (string)$k->einstellung('cra_csaf_ns', ''),
					'koordinator' => (string)$k->einstellung('cra_koordinator', ''),
					'offenlegung_tage' => $k->einstellungInt('cra_offenlegung_tage', 90),
				] : null,
			];
		}
		$mein = $this->schluessel->meiner($uid);
		return new JSONResponse([
			'kanaele' => $aus,
			'schluessel' => $mein === null ? null : ['pk' => $mein['pk'], 'pruefwert' => $mein['pruefwert']],
			'freigaben' => count($this->zugriff->sichtbareFaelle($uid)) > 0,
			'heute' => $this->zugriff->heute(),
		]);
	}

	/** @return list<array{user_id: string, name: string, rolle: string, status: string}> */
	private function mitglieder(Kanal $k): array {
		$aus = [];
		foreach ($this->kanaele->rollenVonKanal($k->id) as $r) {
			$aus[] = ['user_id' => $r->userId, 'name' => $this->nutzer->getDisplayName($r->userId) ?? $r->userId, 'rolle' => $r->rolle, 'status' => $r->status];
		}
		return $aus;
	}

	// ---- eigener Schlüssel ----

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/schluessel')]
	#[Gratis]
	public function meiner(): JSONResponse {
		return new JSONResponse($this->schluessel->meiner($this->uid()));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/schluessel')]
	#[Gratis]
	public function anlegen(string $pk, string $sk_verschl, string $salz, string $kdf, string $sk_wiederherst): JSONResponse {
		$this->schluessel->anlegen($this->uid(), $pk, $sk_verschl, $salz, $kdf, $sk_wiederherst);
		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 3600)]
	#[FrontpageRoute(verb: 'PUT', url: '/api/schluessel')]
	#[Gratis]
	public function huellen(string $sk_verschl, string $salz, string $kdf, ?string $sk_wiederherst = null): JSONResponse {
		$this->schluessel->huellenAendern($this->uid(), $sk_verschl, $salz, $kdf, $sk_wiederherst);
		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/nutzer/{ziel}/pk')]
	#[Gratis]
	public function nutzerPk(string $ziel): JSONResponse {
		// nur zum Versiegeln einer Freigabe: Recht „teilen“ haben nur Bearbeiter und Ausweichstellen (heute gültig).
		// Sonst ließe sich für beliebige Konten abfragen, wer einen Meldestellen-Schlüssel hat.
		$teilen = array_filter($this->zugriff->rollen($this->uid()), fn (Rolle $r) => in_array($r->rolle, [Rolle::BEARBEITER, Rolle::AUSWEICH], true));
		if ($teilen === []) {
			throw Fehler::nichtGefunden();
		}
		return new JSONResponse(['pk' => $this->schluessel->nutzerPk($ziel)]);
	}

	// ---- Kanalschlüssel ----

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/kanal/{id}/schluessel')]
	#[Gratis]
	public function kanalSchluessel(int $id, string $zweck = 'kanal'): JSONResponse {
		$r = new JSONResponse($this->schluessel->kanalSchluessel($this->uid(), $id, self::zweck($zweck)));
		$r->addHeader('Cache-Control', 'no-store');
		return $r;
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/kanal/{id}/wartende')]
	#[Gratis]
	public function wartende(int $id, string $zweck = 'kanal'): JSONResponse {
		return new JSONResponse($this->schluessel->wartende($this->uid(), $id, self::zweck($zweck)));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/kanal/{id}/empfaenger')]
	#[Gratis]
	public function empfaenger(int $id, string $zweck = 'kanal'): JSONResponse {
		return new JSONResponse($this->schluessel->empfaenger($this->uid(), $id, self::zweck($zweck)));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/kanal/{id}/freischalten')]
	#[PlusPflicht('e2e')]
	public function freischalten(int $id, string $ziel, string $huelle, string $zweck = 'kanal'): JSONResponse {
		$this->schluessel->freischalten($this->uid(), $id, self::zweck($zweck), $ziel, $huelle);
		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/kanal/{id}/beweis')]
	#[Gratis]
	public function beweis(int $id, string $zweck = 'kanal'): JSONResponse {
		return new JSONResponse($this->schluessel->beweis($this->uid(), $id, self::zweck($zweck)));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/kanal/{id}/fall-huellen')]
	#[Gratis]
	public function fallHuellen(int $id, string $zweck = 'kanal'): JSONResponse {
		return new JSONResponse($this->schluessel->fallHuellen($this->uid(), $id, self::zweck($zweck)));
	}

	/**
	 * @param array{wert?: string, marke?: string, ablauf?: int} $beweis
	 * @param array<string, string> $nutzer_huellen
	 * @param array<string, string> $fall_huellen
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 3600)]
	#[PasswordConfirmationRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/kanal/{id}/neuer-schluessel')]
	#[Gratis]
	public function neuerSchluessel(int $id, array $beweis, string $pk, array $nutzer_huellen, array $fall_huellen, string $zweck = 'kanal',
		?string $notfall_pk = null, ?string $notfall_huelle = null): JSONResponse {
		$fall = [];
		foreach ($fall_huellen as $k => $v) {
			$fall[(int)$k] = $v;
		}
		$gen = $this->schluessel->neuerSchluessel($this->uid(), $id, self::zweck($zweck), self::beweisDaten($beweis), $pk,
			array_map('strval', $nutzer_huellen), $notfall_pk, $notfall_huelle, $fall);
		return new JSONResponse(['gen' => $gen]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/kanal/{id}/notfall')]
	#[Gratis]
	public function notfallHuelle(int $id, string $zweck = 'kanal'): JSONResponse {
		return new JSONResponse(['huelle' => $this->schluessel->notfallHuelle($this->uid(), $id, self::zweck($zweck))]);
	}

	/** @param array{wert?: string, marke?: string, ablauf?: int} $beweis */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 5, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/kanal/{id}/notfall')]
	#[Gratis]
	public function notfall(int $id, array $beweis, string $huelle, string $zweck = 'kanal'): JSONResponse {
		$this->schluessel->notfall($this->uid(), $id, self::zweck($zweck), self::beweisDaten($beweis), $huelle);
		return new JSONResponse(['ok' => true]);
	}

	/** Erster Schlüssel der Ausweichstelle in einem Ende-zu-Ende-Kanal, im Browser erzeugt. */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 3600)]
	#[PasswordConfirmationRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/kanal/{id}/ausweich-schluessel')]
	#[Gratis]
	public function ausweichEinrichten(int $id, string $pk, string $huelle, string $notfall_pk, string $notfall_huelle): JSONResponse {
		$this->schluessel->ausweichEinrichten($this->uid(), $id, $pk, $huelle, $notfall_pk, $notfall_huelle);
		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/kanal/{id}/abweichung')]
	#[Gratis]
	public function abweichung(int $id, string $zweck = 'kanal'): JSONResponse {
		$this->schluessel->abweichung($this->uid(), $id, self::zweck($zweck));
		return new JSONResponse(['ok' => true]);
	}

	// ---- Berichte, Protokoll, Löschvorschau, Vorlagen ----

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/kanal/{id}/bericht')]
	#[PlusPflicht('berichte')]
	public function bericht(int $id, int $jahr): JSONResponse {
		$k = $this->zugriff->kanal($this->uid(), $id, 'bericht');
		// Der Bericht vergleicht den Anfang des Datums: „2“ zählte sonst alle Jahre mit
		if ($jahr < 1000 || $jahr > 9999) {
			throw Fehler::ungueltig('jahr');
		}
		return new JSONResponse($this->berichte->jahr($k, $jahr, $this->verborgen($k)));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/kanal/{id}/register')]
	#[PlusPflicht('berichte')]
	public function register(int $id): JSONResponse {
		$k = $this->zugriff->kanal($this->uid(), $id, 'bericht');
		$sichtbar = $this->zugriff->sichtbareFaelle($this->uid(), $k->id);
		return new JSONResponse($this->berichte->register($k, $sichtbar, $this->berichte->verborgen($k, $this->uid(), $sichtbar, $this->zugriff->rollenImKanal($this->uid(), $k->id))));
	}

	/**
	 * Nummern vorhandener und gelöschter Fälle, die der Nutzer nicht sehen darf (Prüfung 6 Nr. 131).
	 *
	 * @return array<string, true>
	 */
	private function verborgen(Kanal $k): array {
		return $this->berichte->verborgen($k, $this->uid(), $this->zugriff->sichtbareFaelle($this->uid(), $k->id), $this->zugriff->rollenImKanal($this->uid(), $k->id));
	}

	/**
	 * Zugriffs- und Löschprotokoll des Kanals. Einträge zu Fällen, die der Nutzer nicht sehen darf (ausgeschlossen,
	 * Ausweich-Fälle), fehlen – sonst erführe ein Beschuldigter, dass es einen Fall gibt, wann er einging und wer
	 * ihn bearbeitet (PLAN-A 6.1 Nr. 14, 6.4).
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/kanal/{id}/protokoll')]
	#[Gratis]
	public function protokoll(int $id, ?string $nummer = null): JSONResponse {
		$k = $this->zugriff->kanal($this->uid(), $id, 'protokoll');
		$verborgen = $this->verborgen($k);
		$sichtbar = function (array $e) use ($verborgen): bool {
			/** @var mixed $nr */
			$nr = $e['fall_nummer'] ?? null;
			return !is_string($nr) || !isset($verborgen[$nr]);
		};
		$loeschungen = [];
		foreach (array_filter($this->protokoll->loeschprotokollLesen([$k->id]), $sichtbar) as $l) {
			// wer ausgeschlossen war, steht im Zugriffsprotokoll (Einträge „ausschluss“), hier nicht noch einmal
			unset($l['ausgeschlossen'], $l['ausweich']);
			$loeschungen[] = $l;
		}
		return new JSONResponse([
			'eintraege' => array_values(array_filter($this->protokoll->lesen([$k->id], null, 1000, $nummer !== null && Krypto::istNummer($nummer) ? $nummer : null), $sichtbar)),
			'loeschungen' => $loeschungen,
		]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/kanal/{id}/loeschung')]
	#[Gratis]
	public function loeschvorschau(int $id): JSONResponse {
		$k = $this->zugriff->kanal($this->uid(), $id, 'bericht');
		$aus = [];
		foreach ($this->loeschen->bald($k, 60) as $f) {
			if (in_array($f, $this->zugriff->sichtbareFaelle($this->uid(), $k->id), false)) {
				$aus[] = ['id' => $f->id, 'nummer' => $f->nummer, 'loeschen_ab' => $f->loeschenAb, 'sperre' => $f->loeschSperreBis];
			}
		}
		return new JSONResponse(['plus' => $this->plus->hat('loeschung'), 'faelle' => $aus]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/kanal/{id}/vorlagen')]
	#[PlusPflicht('vorlagen')]
	public function vorlagen(int $id, string $sprache = 'de'): JSONResponse {
		$k = $this->zugriff->kanal($this->uid(), $id, 'lesen');
		return new JSONResponse(['fassung' => $this->vorlagen->fassung($sprache, $k->profil), 'liste' => $this->vorlagen->liste($sprache, $k->profil)]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/kanal/{id}/vorlagen/{name}')]
	#[PlusPflicht('vorlagen')]
	public function vorlage(int $id, string $name, string $sprache = 'de'): JSONResponse {
		$k = $this->zugriff->kanal($this->uid(), $id, 'lesen');
		$rollen = $this->zugriff->rollenImKanal($this->uid(), $k->id);
		if (!in_array(Rolle::BEARBEITER, $rollen, true) && !in_array(Rolle::PRUEFER, $rollen, true)) {
			throw Fehler::verboten();
		}
		return new JSONResponse($this->vorlagen->erzeugen($k, $name, $sprache));
	}

	private static function zweck(string $z): string {
		if (!in_array($z, ['kanal', 'ausweich'], true)) {
			throw Fehler::ungueltig('zweck');
		}
		return $z;
	}

	/**
	 * @param array<array-key, mixed> $b
	 * @return array{wert: string, marke: string, ablauf: int}
	 */
	private static function beweisDaten(array $b): array {
		/** @var mixed $wert */
		$wert = $b['wert'] ?? null;
		/** @var mixed $marke */
		$marke = $b['marke'] ?? null;
		/** @var mixed $ablauf */
		$ablauf = $b['ablauf'] ?? null;
		// Unbrauchbare Werte werden leer weitergegeben: Der Dienst prüft erst die Rechte, dann den Beweis (HMAC schlägt fehl).
		return ['wert' => is_string($wert) ? $wert : '', 'marke' => is_string($marke) ? $marke : '', 'ablauf' => is_numeric($ablauf) ? (int)$ablauf : 0];
	}
}
