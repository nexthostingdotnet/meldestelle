<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Tests\Unit\Sicherheit;

use OCA\Meldestelle\Controller\ArbeitController;
use OCA\Meldestelle\Controller\CraController;
use OCA\Meldestelle\Controller\FallController;
use OCA\Meldestelle\Controller\MelderController;
use OCA\Meldestelle\Controller\SeiteController;
use OCA\Meldestelle\Controller\VerwaltungController;
use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Lizenz\Lizenz;
use OCA\Meldestelle\Plus\Plus;
use OCA\Meldestelle\Service\Fehler;
use OCA\Meldestelle\Service\ZugriffDienst;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Rechte je Route:
 *  1. Zugriffsart je Route steht fest (Liste unten). Neue Routen MÜSSEN hier eingetragen werden – sonst rot.
 *  2. Jede Arbeits-Route weist Unbeteiligte ab (404/403), bevor sie etwas tut – mit echtem ZugriffDienst.
 */
class RoutenRechteTest extends TestCase {
	private const OEFFENTLICH = 'oeffentlich'; // PublicPage + NoCSRFRequired (Melder, ohne Konto; Herkunft + Formularmarke statt CSRF-Token)
	private const NUTZER = 'nutzer';           // angemeldet, CSRF, Rechte im ZugriffDienst
	private const SEITE = 'seite';             // angemeldet, GET-Seite ohne CSRF
	private const ADMIN = 'admin';             // nur Administratoren (Nextcloud-Standard), CSRF

	/** @var array<string, string> */
	private const ROUTEN = [
		'MelderController::start GET /m/{kanal}' => self::OEFFENTLICH,
		'MelderController::formular GET /m/{kanal}/melden' => self::OEFFENTLICH,
		'MelderController::senden POST /m/{kanal}/melden' => self::OEFFENTLICH,
		'MelderController::sendenJs POST /m/{kanal}/senden' => self::OEFFENTLICH,
		'MelderController::postfach GET /m/{kanal}/postfach' => self::OEFFENTLICH,
		'MelderController::anmelden POST /m/{kanal}/postfach' => self::OEFFENTLICH,
		'MelderController::antwort POST /m/{kanal}/postfach/antwort' => self::OEFFENTLICH,
		'MelderController::anhang POST /m/{kanal}/postfach/anhang' => self::OEFFENTLICH,
		'MelderController::abmelden POST /m/{kanal}/postfach/abmelden' => self::OEFFENTLICH,
		'SeiteController::index GET /' => self::SEITE,
		'FallController::liste GET /api/faelle' => self::NUTZER,
		'FallController::detail GET /api/faelle/{id}' => self::NUTZER,
		'FallController::vonHand POST /api/faelle' => self::NUTZER,
		'FallController::status POST /api/faelle/{id}/status' => self::NUTZER,
		'CraController::triage POST /api/faelle/{id}/cra/triage' => self::NUTZER,
		'CraController::uhr POST /api/faelle/{id}/cra/uhr' => self::NUTZER,
		'FallController::ausserhalb POST /api/faelle/{id}/ausserhalb' => self::NUTZER,
		'FallController::kopf POST /api/faelle/{id}/kopf' => self::NUTZER,
		'FallController::eintrag POST /api/faelle/{id}/eintrag' => self::NUTZER,
		'FallController::eintragLoeschen DELETE /api/faelle/{id}/eintrag/{eintrag}' => self::NUTZER,
		'FallController::nachricht POST /api/faelle/{id}/nachricht' => self::NUTZER,
		'FallController::datum POST /api/faelle/{id}/datum' => self::NUTZER,
		'FallController::zustaendig POST /api/faelle/{id}/zustaendig' => self::NUTZER,
		'FallController::verlaengern POST /api/faelle/{id}/verlaengern' => self::NUTZER,
		'FallController::gespraech POST /api/faelle/{id}/gespraech' => self::NUTZER,
		'FallController::sperre POST /api/faelle/{id}/sperre' => self::NUTZER,
		'FallController::ausschliessen POST /api/faelle/{id}/ausschluss' => self::NUTZER,
		'FallController::ausschlussAufheben DELETE /api/faelle/{id}/ausschluss/{ziel}' => self::NUTZER,
		'FallController::antragZurueckziehen DELETE /api/faelle/{id}/ausschluss/{ziel}/antrag' => self::NUTZER,
		'FallController::freigeben POST /api/faelle/{id}/freigabe' => self::NUTZER,
		'FallController::freigabeEntfernen DELETE /api/faelle/{id}/freigabe/{ziel}' => self::NUTZER,
		'FallController::loeschen DELETE /api/faelle/{id}' => self::NUTZER,
		'FallController::anhang GET /api/faelle/{id}/anhang/{anhang}' => self::NUTZER,
		'FallController::anhangHinzu POST /api/faelle/{id}/anhang' => self::NUTZER,
		'FallController::anhangLoeschen DELETE /api/faelle/{id}/anhang/{anhang}' => self::NUTZER,
		'FallController::export POST /api/faelle/{id}/export' => self::NUTZER,
		'ArbeitController::start GET /api/start' => self::NUTZER,
		'ArbeitController::meiner GET /api/schluessel' => self::NUTZER,
		'ArbeitController::anlegen POST /api/schluessel' => self::NUTZER,
		'ArbeitController::huellen PUT /api/schluessel' => self::NUTZER,
		'ArbeitController::nutzerPk GET /api/nutzer/{ziel}/pk' => self::NUTZER,
		'ArbeitController::kanalSchluessel GET /api/kanal/{id}/schluessel' => self::NUTZER,
		'ArbeitController::wartende GET /api/kanal/{id}/wartende' => self::NUTZER,
		'ArbeitController::empfaenger GET /api/kanal/{id}/empfaenger' => self::NUTZER,
		'ArbeitController::freischalten POST /api/kanal/{id}/freischalten' => self::NUTZER,
		'ArbeitController::beweis POST /api/kanal/{id}/beweis' => self::NUTZER,
		'ArbeitController::fallHuellen GET /api/kanal/{id}/fall-huellen' => self::NUTZER,
		'ArbeitController::neuerSchluessel POST /api/kanal/{id}/neuer-schluessel' => self::NUTZER,
		'ArbeitController::notfallHuelle GET /api/kanal/{id}/notfall' => self::NUTZER,
		'ArbeitController::notfall POST /api/kanal/{id}/notfall' => self::NUTZER,
		'ArbeitController::abweichung POST /api/kanal/{id}/abweichung' => self::NUTZER,
		'ArbeitController::ausweichEinrichten POST /api/kanal/{id}/ausweich-schluessel' => self::NUTZER,
		'ArbeitController::bericht GET /api/kanal/{id}/bericht' => self::NUTZER,
		'ArbeitController::register GET /api/kanal/{id}/register' => self::NUTZER,
		'ArbeitController::protokoll GET /api/kanal/{id}/protokoll' => self::NUTZER,
		'ArbeitController::loeschvorschau GET /api/kanal/{id}/loeschung' => self::NUTZER,
		'ArbeitController::vorlagen GET /api/kanal/{id}/vorlagen' => self::NUTZER,
		'ArbeitController::vorlage GET /api/kanal/{id}/vorlagen/{name}' => self::NUTZER,
		'VerwaltungController::stand GET /api/admin' => self::ADMIN,
		'VerwaltungController::kanalAnlegen POST /api/admin/kanal' => self::ADMIN,
		'VerwaltungController::kanalAendern PUT /api/admin/kanal/{id}' => self::ADMIN,
		'VerwaltungController::kanalLoeschen DELETE /api/admin/kanal/{id}' => self::ADMIN,
		'VerwaltungController::rolleHinzu POST /api/admin/kanal/{id}/rolle' => self::ADMIN,
		'VerwaltungController::rolleZeitraum PUT /api/admin/kanal/{id}/rolle/{rolle}' => self::ADMIN,
		'VerwaltungController::rolleEntfernen DELETE /api/admin/kanal/{id}/rolle/{rolle}' => self::ADMIN,
		'VerwaltungController::nutzer GET /api/admin/nutzer' => self::ADMIN,
		'VerwaltungController::check POST /api/admin/check' => self::ADMIN,
		'VerwaltungController::nachweisPruefen POST /api/admin/nachweis' => self::ADMIN,
		'VerwaltungController::einstellungenSetzen POST /api/admin/einstellungen' => self::ADMIN,
		'VerwaltungController::datenLoeschen POST /api/admin/daten-loeschen' => self::ADMIN,
	];

	/** Kritische Aktionen: Nextcloud fragt erneut nach dem Passwort. */
	private const PASSWORT = [
		'CraController::uhr',
		'FallController::loeschen',
		'FallController::ausserhalb',
		'FallController::eintragLoeschen',
		'FallController::anhangLoeschen',
		'FallController::ausschliessen',
		'FallController::ausschlussAufheben',
		'ArbeitController::neuerSchluessel',
		'ArbeitController::ausweichEinrichten',
		'VerwaltungController::kanalAendern',
		'VerwaltungController::kanalLoeschen',
		'VerwaltungController::rolleHinzu',
		'VerwaltungController::rolleZeitraum',
		'VerwaltungController::einstellungenSetzen',
		'VerwaltungController::datenLoeschen',
	];

	/** Diese Routen liefern Unbeteiligten eine leere Antwort statt 404 (nur eigene Daten). */
	private const LEER_ERLAUBT = ['FallController::liste', 'ArbeitController::start', 'ArbeitController::meiner'];

	/** @var array<string, object> */
	private array $teile = [];

	/** @return array<string, array{0: \ReflectionMethod, 1: string}> */
	private static function gefunden(): array {
		$aus = [];
		foreach ([MelderController::class, SeiteController::class, FallController::class, ArbeitController::class, VerwaltungController::class, CraController::class] as $klasse) {
			foreach ((new \ReflectionClass($klasse))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
				foreach ($m->getAttributes(FrontpageRoute::class) as $a) {
					/** @var array{verb?: string, url?: string} $arg */
					$arg = $a->getArguments();
					$kurz = (new \ReflectionClass($klasse))->getShortName() . '::' . $m->getName();
					$aus[$kurz . ' ' . ($arg['verb'] ?? 'GET') . ' ' . ($arg['url'] ?? '')] = [$m, $kurz];
				}
			}
		}
		return $aus;
	}

	public function testAlleRoutenSindEingetragen(): void {
		$gefunden = array_keys(self::gefunden());
		sort($gefunden);
		$erwartet = array_keys(self::ROUTEN);
		sort($erwartet);
		self::assertSame($erwartet, $gefunden, 'Neue oder geänderte Route: Zugriffsart in RoutenRechteTest::ROUTEN eintragen');
	}

	public function testAttributeJeZugriffsart(): void {
		foreach (self::gefunden() as $route => [$m, $kurz]) {
			$hat = fn (string $attr) => $m->getAttributes($attr) !== [];
			$art = self::ROUTEN[$route];
			$verb = explode(' ', $route)[1];
			self::assertSame($art === self::OEFFENTLICH, $hat(PublicPage::class), $route . ': PublicPage');
			self::assertSame(in_array($art, [self::OEFFENTLICH, self::SEITE], true), $hat(NoCSRFRequired::class), $route . ': NoCSRFRequired');
			self::assertSame(in_array($art, [self::NUTZER, self::SEITE], true), $hat(NoAdminRequired::class), $route . ': NoAdminRequired');
			if ($art === self::SEITE) {
				self::assertSame('GET', $verb, $route . ': Seite ohne CSRF nur per GET');
			}
			self::assertSame(in_array($kurz, self::PASSWORT, true), $hat(PasswordConfirmationRequired::class), $route . ': PasswordConfirmationRequired');
		}
	}

	public function testOeffentlicheRoutenNurImMelderController(): void {
		foreach (self::gefunden() as $route => [$m]) {
			if ($m->getAttributes(PublicPage::class) !== []) {
				self::assertSame(MelderController::class, $m->getDeclaringClass()->getName(), $route);
			}
		}
	}

	/** @return array<string, array{0: string}> */
	public static function arbeitsRouten(): array {
		$aus = [];
		foreach (self::ROUTEN as $route => $art) {
			if ($art === self::NUTZER || $art === self::SEITE) {
				$aus[$route] = [$route];
			}
		}
		return $aus;
	}

	/** Ein Konto ohne Rolle und ohne Freigabe kommt an keiner Arbeits-Route an Fälle, Kanäle oder Schlüssel. */
	#[DataProvider('arbeitsRouten')]
	public function testUnbeteiligteWerdenAbgewiesen(string $route): void {
		$this->aufbauen();
		[$m, $kurz] = self::gefunden()[$route];
		$controller = $this->baue($m->getDeclaringClass()->getName());
		$args = array_map(fn (\ReflectionParameter $p) => self::wert($p), $m->getParameters());
		try {
			$antwort = $m->invokeArgs($controller, $args);
		} catch (Fehler $e) {
			self::assertContains($e->status, [403, 404], $route . ' → ' . $e->kuerzel);
			return;
		}
		self::assertContains($kurz, self::LEER_ERLAUBT, $route . ' hat Unbeteiligte nicht abgewiesen');
		self::assertInstanceOf(JSONResponse::class, $antwort);
		$daten = $antwort->getData();
		self::assertTrue($daten === [] || $daten === null || (is_array($daten) && ($daten['kanaele'] ?? null) === [] && ($daten['freigaben'] ?? null) === false), $route . ' gibt Daten heraus');
	}

	private static function wert(\ReflectionParameter $p): mixed {
		$name = $p->getName();
		$fest = ['zweck' => 'kanal', 'sprache' => 'de', 'ziel' => 'bert', 'status' => 'neu', 'typ' => 'notiz', 'weg' => 'telefon', 'art' => 'bestaetigt',
			'schl_art' => 'fall', 'bis' => '2027-01-01', 'eingang' => '2026-12-01', 'wunsch' => '2026-12-20', 'tag' => '2026-12-01', 'name' => 'richtlinie',
			'jahr' => 2026];
		if (array_key_exists($name, $fest)) {
			return $fest[$name];
		}
		$typ = $p->getType();
		$t = $typ instanceof \ReflectionNamedType ? $typ->getName() : 'mixed';
		return match ($t) {
			'int' => 1,
			'bool' => false,
			'array' => [],
			'string' => 'x',
			default => null,
		};
	}

	private function aufbauen(): void {
		$this->teile = [];
		$lizenz = $this->createMock(Lizenz::class);
		$lizenz->method('hat')->willReturn(true);
		$this->teile[Plus::class] = new Plus($lizenz);
		$nutzer = $this->createMock(IUser::class);
		$nutzer->method('getUID')->willReturn('aussen');
		$sitzung = $this->createMock(IUserSession::class);
		$sitzung->method('getUser')->willReturn($nutzer);
		$this->teile[IUserSession::class] = $sitzung;
		$zeit = $this->createMock(ITimeFactory::class);
		$zeit->method('getTime')->willReturn(1796774400);
		$this->teile[ITimeFactory::class] = $zeit;
		$k = new Kanal();
		$k->id = 1;
		$k->pkKanal = base64_encode(str_repeat("\1", 32));
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('finde')->willReturn($k);   // Kanal existiert – aber der Nutzer hat dort keine Rolle
		$kanaele->method('rollenVonNutzer')->willReturn([]);
		$kanaele->method('rollenVonKanal')->willReturn([]);
		$this->teile[KanalRepo::class] = $kanaele;
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('sichtbar')->willReturn([]);
		$faelle->method('nummerFrei')->willReturn(true);
		$this->teile[FallRepo::class] = $faelle;
	}

	/**
	 * Echte Controller, echte Dienste (inkl. ZugriffDienst), Attrappen für Speicher und Nextcloud.
	 *
	 * @param class-string $klasse
	 */
	private function baue(string $klasse): object {
		if (isset($this->teile[$klasse])) {
			return $this->teile[$klasse];
		}
		$echt = str_starts_with($klasse, 'OCA\\Meldestelle\\Controller\\') || str_starts_with($klasse, 'OCA\\Meldestelle\\Service\\')
			&& !in_array($klasse, ['OCA\\Meldestelle\\Service\\Benachrichtigung', 'OCA\\Meldestelle\\Service\\AnhangSpeicher', 'OCA\\Meldestelle\\Service\\MelderSeite',
				// braucht IDBConnection (deren Attrappe zieht Doctrine nach, das es im Unit-Test nicht gibt)
				'OCA\\Meldestelle\\Service\\LoeschDienst', 'OCA\\Meldestelle\\Service\\CraServer'], true);
		if (!$echt) {
			return $this->teile[$klasse] = $this->createMock($klasse);
		}
		$r = new \ReflectionClass($klasse);
		$args = [];
		foreach ($r->getConstructor()?->getParameters() ?? [] as $p) {
			$typ = $p->getType();
			self::assertInstanceOf(\ReflectionNamedType::class, $typ);
			/** @var class-string $n */
			$n = $typ->getName();
			$args[] = $this->baue($n);
		}
		return $this->teile[$klasse] = $r->newInstanceArgs($args);
	}

	public function testZugriffDienstWirdEchtVerwendet(): void {
		$this->aufbauen();
		self::assertInstanceOf(ZugriffDienst::class, $this->baue(ZugriffDienst::class));
		self::assertNotInstanceOf(\PHPUnit\Framework\MockObject\MockObject::class, $this->baue(ZugriffDienst::class));
	}
}
