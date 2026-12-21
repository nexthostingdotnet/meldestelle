<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Controller;

use OCA\Meldestelle\AppInfo\Application;
use OCA\Meldestelle\Db\Fall;
use OCA\Meldestelle\Lizenz\Gratis;
use OCA\Meldestelle\Lizenz\Plus as PlusPflicht;
use OCA\Meldestelle\Service\FallDienst;
use OCA\Meldestelle\Service\Fehler;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Fall-API für Bearbeiter. Alle Routen: angemeldet (#[NoAdminRequired] – Admins haben KEINEN Sonderzugang),
 * CSRF-Token Pflicht (Nextcloud-Vorgabe). Rechte und Sichtbarkeit prüft FallDienst → ZugriffDienst bei jedem Aufruf;
 * Plus-Aktionen prüft FallDienst mit Plus::pruefe().
 *
 * @psalm-api
 */
class FallController extends Controller {
	public function __construct(
		IRequest $request,
		private IUserSession $session,
		private FallDienst $dienst,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function uid(): string {
		return $this->session->getUser()?->getUID() ?? '';
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/faelle')]
	#[Gratis]
	public function liste(?int $kanal = null): JSONResponse {
		return new JSONResponse($this->dienst->liste($this->uid(), $kanal));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/faelle/{id}')]
	#[Gratis]
	public function detail(int $id): JSONResponse {
		return new JSONResponse($this->dienst->detail($this->uid(), $id));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/faelle')]
	#[Gratis]
	public function vonHand(int $kanal_id, string $weg, string $eingang, string $kopf, string $meldung, string $h_fall, string $h_dialog, bool $ausweich = false,
		?string $melder_pk = null, ?string $melder_auth = null, ?string $h_melder = null, ?string $protokoll = null, ?string $pk = null): JSONResponse {
		return new JSONResponse($this->dienst->vonHand($this->uid(), [
			'kanal_id' => $kanal_id, 'weg' => $weg, 'eingang' => $eingang, 'kopf' => $kopf, 'meldung' => $meldung, 'h_fall' => $h_fall,
			'h_dialog' => $h_dialog, 'ausweich' => $ausweich, 'melder_pk' => $melder_pk, 'melder_auth' => $melder_auth, 'h_melder' => $h_melder,
			'protokoll' => $protokoll, 'pk' => $pk,
		]));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/faelle/{id}/status')]
	#[Gratis]
	public function status(int $id, string $status, bool $ausserhalb = false, ?string $rest = null): JSONResponse {
		// „außerhalb des Anwendungsbereichs“ nur über die eigene Route mit Passwort (Prüfung 6 Nr. 130)
		if ($ausserhalb) {
			throw Fehler::ungueltig('ausserhalb');
		}
		$this->dienst->status($this->uid(), $id, $status, false, $rest);
		return new JSONResponse(['ok' => true]);
	}

	/**
	 * Abschluss „außerhalb des Anwendungsbereichs“: setzt die kurze Löschfrist (FR, ES: sofort) und wirkt damit wie ein
	 * Löschen. Darum Recht „loeschen“ (prüft FallDienst) und Passwortbestätigung (Prüfung 6 Nr. 130).
	 */
	#[NoAdminRequired]
	#[PasswordConfirmationRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/faelle/{id}/ausserhalb')]
	#[Gratis]
	public function ausserhalb(int $id, ?string $rest = null): JSONResponse {
		$this->dienst->status($this->uid(), $id, Fall::ABGESCHLOSSEN, true, $rest);
		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/faelle/{id}/kopf')]
	#[Gratis]
	public function kopf(int $id, string $kopf): JSONResponse {
		$this->dienst->kopf($this->uid(), $id, $kopf);
		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/faelle/{id}/eintrag')]
	#[Gratis]
	public function eintrag(int $id, string $typ, string $inhalt): JSONResponse {
		return new JSONResponse(['id' => $this->dienst->eintrag($this->uid(), $id, $typ, $inhalt)]);
	}

	#[NoAdminRequired]
	#[PasswordConfirmationRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/faelle/{id}/eintrag/{eintrag}')]
	#[Gratis]
	public function eintragLoeschen(int $id, int $eintrag): JSONResponse {
		$this->dienst->eintragLoeschen($this->uid(), $id, $eintrag);
		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/faelle/{id}/nachricht')]
	#[PlusPflicht('rueckkanal')]
	public function nachricht(int $id, string $inhalt, bool $rueckmeldung = false): JSONResponse {
		return new JSONResponse(['id' => $this->dienst->nachricht($this->uid(), $id, $inhalt, $rueckmeldung)]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/faelle/{id}/datum')]
	#[Gratis]
	public function datum(int $id, string $art, ?string $tag = null): JSONResponse {
		$this->dienst->datum($this->uid(), $id, $art, $tag === '' ? null : $tag);
		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/faelle/{id}/zustaendig')]
	#[Gratis]
	public function zustaendig(int $id, ?string $ziel = null): JSONResponse {
		$this->dienst->zustaendig($this->uid(), $id, $ziel === '' ? null : $ziel);
		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/faelle/{id}/verlaengern')]
	#[PlusPflicht('fristen')]
	public function verlaengern(int $id, string $bis, string $begruendung): JSONResponse {
		$this->dienst->verlaengern($this->uid(), $id, $bis, $begruendung);
		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/faelle/{id}/gespraech')]
	#[PlusPflicht('fristen')]
	public function gespraech(int $id, ?string $wunsch = null): JSONResponse {
		$this->dienst->gespraech($this->uid(), $id, $wunsch === '' ? null : $wunsch);
		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/faelle/{id}/sperre')]
	#[PlusPflicht('loeschung')]
	public function sperre(int $id, ?string $bis = null, ?string $begruendung = null): JSONResponse {
		$this->dienst->sperre($this->uid(), $id, $bis === '' ? null : $bis, $begruendung);
		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	#[PasswordConfirmationRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/faelle/{id}/ausschluss')]
	#[PlusPflicht('rollen')]
	public function ausschliessen(int $id, string $ziel): JSONResponse {
		$this->dienst->ausschliessen($this->uid(), $id, $ziel);
		return new JSONResponse(['ok' => true]);
	}

	/**
	 * Ausschluss durch andere aufheben – auch ohne Plus (Schutz gegen Aussperren, Prüfung 2 Nr. 15). Mit Passwort,
	 * gedrosselt und für andere als den Ausschließenden nur zu zweit (Prüfung 3 Nr. 81).
	 */
	#[NoAdminRequired]
	#[PasswordConfirmationRequired]
	#[UserRateLimit(limit: 10, period: 3600)]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/faelle/{id}/ausschluss/{ziel}')]
	#[Gratis]
	public function ausschlussAufheben(int $id, string $ziel): JSONResponse {
		return new JSONResponse(['aufgehoben' => $this->dienst->ausschlussAufheben($this->uid(), $id, $ziel)]);
	}

	/** Eigenen Antrag auf Aufhebung zurückziehen (Prüfung 4 Nr. 98) – macht nichts lockerer, darum ohne Passwort. */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 3600)]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/faelle/{id}/ausschluss/{ziel}/antrag')]
	#[Gratis]
	public function antragZurueckziehen(int $id, string $ziel): JSONResponse {
		$this->dienst->antragZurueckziehen($this->uid(), $id, $ziel);
		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/faelle/{id}/freigabe')]
	#[PlusPflicht('rollen')]
	public function freigeben(int $id, string $ziel, string $bis, ?string $huelle = null): JSONResponse {
		$this->dienst->freigeben($this->uid(), $id, $ziel, $bis, $huelle);
		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/faelle/{id}/freigabe/{ziel}')]
	#[Gratis]
	public function freigabeEntfernen(int $id, string $ziel): JSONResponse {
		$this->dienst->freigabeEntfernen($this->uid(), $id, $ziel);
		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	#[PasswordConfirmationRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/faelle/{id}')]
	#[Gratis]
	public function loeschen(int $id): JSONResponse {
		$this->dienst->loeschenVonHand($this->uid(), $id);
		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/faelle/{id}/anhang/{anhang}')]
	#[Gratis]
	public function anhang(int $id, int $anhang): DataDownloadResponse {
		$r = new DataDownloadResponse($this->dienst->anhang($this->uid(), $id, $anhang), 'anhang.bin', 'application/octet-stream');
		$r->addHeader('Cache-Control', 'no-store');
		return $r;
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/faelle/{id}/anhang')]
	#[Gratis]
	public function anhangHinzu(int $id, string $meta, string $schl_art = 'fall'): JSONResponse {
		$f = $this->request->getUploadedFile('datei');
		/** @var mixed $tmp */
		$tmp = $f['tmp_name'] ?? null;
		$chiffrat = is_string($tmp) && ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file($tmp) ? (string)file_get_contents($tmp) : '';
		return new JSONResponse(['id' => $this->dienst->anhangHinzu($this->uid(), $id, $chiffrat, $meta, $schl_art)]);
	}

	#[NoAdminRequired]
	#[PasswordConfirmationRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/faelle/{id}/anhang/{anhang}')]
	#[Gratis]
	public function anhangLoeschen(int $id, int $anhang): JSONResponse {
		$this->dienst->anhangLoeschen($this->uid(), $id, $anhang);
		return new JSONResponse(['ok' => true]);
	}

	/** Export geschieht im Browser (entschlüsselt); der Server protokolliert ihn nur. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/faelle/{id}/export')]
	#[Gratis]
	public function export(int $id): JSONResponse {
		$this->dienst->exportiert($this->uid(), $id);
		return new JSONResponse(['ok' => true]);
	}
}
