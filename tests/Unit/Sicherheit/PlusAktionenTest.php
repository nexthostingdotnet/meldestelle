<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Tests\Unit\Sicherheit;

use OCA\Meldestelle\Controller\ArbeitController;
use OCA\Meldestelle\Controller\FallController;
use OCA\Meldestelle\Controller\MelderController;
use OCA\Meldestelle\Controller\VerwaltungController;
use OCA\Meldestelle\Db\Fall;
use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Lizenz\Lizenz;
use OCA\Meldestelle\Lizenz\Plus as PlusAttribut;
use OCA\Meldestelle\Lizenz\PlusMiddleware;
use OCA\Meldestelle\Lizenz\PlusNoetig;
use OCA\Meldestelle\Middleware\FehlerMiddleware;
use OCA\Meldestelle\Plus\Plus;
use OCA\Meldestelle\Service\BerichtDienst;
use OCA\Meldestelle\Service\FallDienst;
use OCA\Meldestelle\Service\KanalDienst;
use OCA\Meldestelle\Service\Krypto;
use OCA\Meldestelle\Service\MelderFehler;
use OCA\Meldestelle\Service\PostfachDienst;
use OCA\Meldestelle\Service\ProfilDienst;
use OCA\Meldestelle\Service\SchluesselDienst;
use OCA\Meldestelle\Service\VorlagenDienst;
use OCA\Meldestelle\Service\ZugriffDienst;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Jede Plus-Aktion ist auf dem Server abgesichert – auch Routen, die nur über die API erreichbar sind:
 * ohne Plus → 403 {fehler: plus_noetig, funktion}. Mit Plus darf an derselben Stelle KEIN PlusNoetig mehr kommen
 * (sonst prüft die Route die falsche Funktion). Echte Controller und Dienste, Attrappen nur für Speicher und Nextcloud.
 */
class PlusAktionenTest extends TestCase {
	/** @var array<string, object> */
	private array $teile = [];

	/** @return array<string, array{0: string, 1: string}> Route => [Fall, Plus-Funktion] */
	public static function plusRouten(): array {
		return [
			'POST /api/faelle/{id}/nachricht' => ['nachricht', 'rueckkanal'],
			'POST /api/faelle (mit Melder-Zugang)' => ['vonHand', 'rueckkanal'],
			'POST /api/faelle/{id}/anhang (Dialog)' => ['anhangDialog', 'rueckkanal'],
			'POST /api/faelle/{id}/verlaengern' => ['verlaengern', 'fristen'],
			'POST /api/faelle/{id}/gespraech' => ['gespraech', 'fristen'],
			'POST /api/faelle/{id}/sperre' => ['sperre', 'loeschung'],
			'POST /api/faelle/{id}/ausschluss' => ['ausschluss', 'rollen'],
			'POST /api/faelle/{id}/freigabe' => ['freigabe', 'rollen'],
			'POST /api/kanal/{id}/freischalten' => ['freischalten', 'e2e'],
			'POST /api/kanal/{id}/neuer-schluessel (Umstellung)' => ['umstellen', 'e2e'],
			'GET /api/kanal/{id}/bericht' => ['bericht', 'berichte'],
			'GET /api/kanal/{id}/register' => ['register', 'berichte'],
			'GET /api/kanal/{id}/vorlagen' => ['vorlagen', 'vorlagen'],
			'GET /api/kanal/{id}/vorlagen/{name}' => ['vorlage', 'vorlagen'],
			'POST /api/admin/kanal (zweiter Kanal)' => ['kanalAnlegen', 'kanaele'],
			'PUT /api/admin/kanal/{id} (archivierten Kanal öffnen)' => ['kanalOeffnen', 'kanaele'],
			'PUT /api/admin/kanal/{id} (eigene Fristen)' => ['kanalFristen', 'fristen'],
			'POST /api/admin/kanal/{id}/rolle (Vertretung)' => ['rolleVertretung', 'rollen'],
			'POST /api/admin/kanal/{id}/rolle (zweiter Bearbeiter)' => ['rolleZweiter', 'rollen'],
		];
	}

	#[DataProvider('plusRouten')]
	public function testOhnePlus403PlusNoetig(string $fall, string $funktion): void {
		$this->aufbauen(false);
		try {
			$this->ausfuehren($fall);
			self::fail('Ohne Plus wurde die Aktion nicht gesperrt: ' . $fall);
		} catch (PlusNoetig $e) {
			self::assertSame($funktion, $e->funktion);
			$antwort = (new FehlerMiddleware($this->createMock(MelderFehler::class)))->afterException($this->createMock(FallController::class), 'x', $e);
			self::assertInstanceOf(JSONResponse::class, $antwort);
			self::assertSame(403, $antwort->getStatus());
			self::assertSame(['fehler' => 'plus_noetig', 'funktion' => $funktion], $antwort->getData());
		}
	}

	#[DataProvider('plusRouten')]
	public function testMitPlusKeinPlusNoetig(string $fall, string $funktion): void {
		$this->aufbauen(true);
		try {
			$this->ausfuehren($fall);
		} catch (PlusNoetig $e) {
			self::fail('Mit Plus trotzdem gesperrt (' . $e->funktion . '): ' . $fall);
		} catch (\Throwable) {
			// andere Fehler kommen von den Attrappen (z. B. leere Datenbank) – hier geht es nur um die Plus-Sperre
		}
		self::assertTrue(true);
	}

	/**
	 * Routen, die immer Plus sind, tragen zusätzlich #[Plus('…')]: PlusMiddleware sperrt sie, bevor der Controller
	 * läuft. Routen, bei denen nur ein Teil Plus ist (zweiter Kanal, Vertretung, Dialog-Anhang …), sind #[Gratis]
	 * und werden im Dienst geprüft (Tests oben).
	 *
	 * @return array<string, array{0: class-string, 1: string, 2: string}>
	 */
	public static function immerPlus(): array {
		return [
			'nachricht' => [FallController::class, 'nachricht', 'rueckkanal'],
			'verlaengern' => [FallController::class, 'verlaengern', 'fristen'],
			'gespraech' => [FallController::class, 'gespraech', 'fristen'],
			'sperre' => [FallController::class, 'sperre', 'loeschung'],
			'ausschliessen' => [FallController::class, 'ausschliessen', 'rollen'],
			'freigeben' => [FallController::class, 'freigeben', 'rollen'],
			'freischalten' => [ArbeitController::class, 'freischalten', 'e2e'],
			'bericht' => [ArbeitController::class, 'bericht', 'berichte'],
			'register' => [ArbeitController::class, 'register', 'berichte'],
			'vorlagen' => [ArbeitController::class, 'vorlagen', 'vorlagen'],
			'vorlage' => [ArbeitController::class, 'vorlage', 'vorlagen'],
		];
	}

	/** @param class-string $klasse */
	#[DataProvider('immerPlus')]
	public function testMiddlewareSperrtImmerPlusRouten(string $klasse, string $methode, string $funktion): void {
		$attribute = (new \ReflectionMethod($klasse, $methode))->getAttributes(PlusAttribut::class);
		self::assertCount(1, $attribute, $klasse . '::' . $methode . ' ohne #[Plus]');
		self::assertSame($funktion, $attribute[0]->newInstance()->funktion);
		$this->aufbauen(false);
		/** @var Lizenz $lizenz */
		$lizenz = (new \ReflectionProperty(Plus::class, 'lizenz'))->getValue($this->teile[Plus::class]);
		$mw = new PlusMiddleware($lizenz, $this->createMock(\OCP\IRequest::class));
		// echte Klasse (eine Attrappe überschreibt die Methoden und verliert dabei die Attribute)
		$controller = (new \ReflectionClass($klasse))->newInstanceWithoutConstructor();
		try {
			$mw->beforeController($controller, $methode);
			self::fail('PlusMiddleware ließ ' . $methode . ' ohne Plus durch');
		} catch (PlusNoetig $e) {
			self::assertSame(403, $mw->afterException($controller, $methode, $e)->getStatus());
		}
	}

	public function testMelderRoutenNieMiddlewarePlus(): void {
		// öffentliche Seiten: nie 403 plus_noetig, die Prüfung liegt still im Dienst
		foreach ((new \ReflectionClass(MelderController::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
			self::assertSame([], $m->getAttributes(PlusAttribut::class), $m->getName());
		}
	}

	public function testPostfachAntwortOhnePlusGesperrtUndNeutral(): void {
		$this->aufbauen(false);
		$dienst = $this->baue(PostfachDienst::class);
		try {
			$dienst->antworten(new Kanal(), new Fall(), str_repeat('x', 32), 'Hallo', []);
			self::fail('Antwort des Melders ohne Plus nicht gesperrt');
		} catch (PlusNoetig $e) {
			self::assertSame('rueckkanal', $e->funktion);
			// öffentliche Seite: keine Auskunft über Lizenzen, sondern die neutrale Fehlerseite des Melder-Controllers
			$melder = $this->createMock(MelderController::class);
			$neutral = new Response();
			$melder->expects(self::once())->method('stillerFehler')->willReturn($neutral);
			self::assertSame($neutral, (new FehlerMiddleware($this->createMock(MelderFehler::class)))->afterException($melder, 'antworten', $e));
		}
	}

	private function aufbauen(bool $plus): void {
		$this->teile = [];
		$lizenz = $this->createMock(Lizenz::class);
		$lizenz->method('hat')->willReturn($plus);
		$lizenz->method('verlange')->willReturnCallback(function (string $f) use ($plus): void {
			if (!$plus) {
				throw new PlusNoetig($f);
			}
		});
		$lizenz->method('plaetze')->willReturn($plus ? 3 : null);
		$this->teile[Plus::class] = new Plus($lizenz);

		$nutzer = $this->createMock(IUser::class);
		$nutzer->method('getUID')->willReturn('anna');
		$sitzung = $this->createMock(IUserSession::class);
		$sitzung->method('getUser')->willReturn($nutzer);
		$this->teile[IUserSession::class] = $sitzung;
		$um = $this->createMock(IUserManager::class);
		$um->method('get')->willReturn($nutzer);
		$this->teile[IUserManager::class] = $um;

		$k = new Kanal();
		$k->id = 7;
		$k->profil = 'de';
		$k->pkKanal = Krypto::b64(sodium_crypto_box_publickey(sodium_crypto_box_keypair()));
		$this->teile['kanal'] = $k;
		$f = new Fall();
		$f->id = 11;
		$f->kanalId = 7;
		$f->nummer = 'MS-ABCD-EFGH';
		$f->melderAuth = str_repeat('a', 64);
		$zugriff = $this->createMock(ZugriffDienst::class);
		$zugriff->method('fall')->willReturn($f);
		$zugriff->method('kanal')->willReturn($k);
		$zugriff->method('heute')->willReturn('2026-12-09');
		$zugriff->method('rollenImKanal')->willReturn(['bearbeiter']);
		$this->teile[ZugriffDienst::class] = $zugriff;

		$repo = $this->createMock(KanalRepo::class);
		$repo->method('finde')->willReturn($k);
		$repo->method('zaehleAktive')->willReturn(1);
		$repo->method('rollenVonKanal')->willReturn([]);
		$this->teile[KanalRepo::class] = $repo;
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('nummerFrei')->willReturn(true);
		$faelle->method('transaktion')->willReturnCallback(fn (callable $f) => $f());
		$faelle->method('anlegen')->willReturnArgument(0);
		$this->teile[FallRepo::class] = $faelle;
	}

	private function ausfuehren(string $fall): void {
		$fallC = fn () => $this->baue(FallController::class);
		$arbeit = fn () => $this->baue(ArbeitController::class);
		$verw = fn () => $this->baue(VerwaltungController::class);
		$schl = random_bytes(32);
		$c = Krypto::verschluesseln('{"v":1}', $schl);
		$pk = Krypto::unb64($this->kanal()->pkKanal);
		match ($fall) {
			'nachricht' => $fallC()->nachricht(11, $c),
			'vonHand' => $fallC()->vonHand(7, 'telefon', '2026-12-01', $c, $c, Krypto::versiegeln($schl, $pk), Krypto::versiegeln($schl, $pk), false,
				Krypto::b64($pk), str_repeat('b', 64), Krypto::versiegeln($schl, $pk)),
			'anhangDialog' => $fallC()->anhangHinzu(11, $c, 'dialog'),
			'verlaengern' => $fallC()->verlaengern(11, '2027-04-01', $c),
			'gespraech' => $fallC()->gespraech(11, '2026-12-20'),
			'sperre' => $fallC()->sperre(11, '2027-12-01', $c),
			'ausschluss' => $fallC()->ausschliessen(11, 'bert'),
			'freigabe' => $fallC()->freigeben(11, 'bert', '2027-01-01'),
			'freischalten' => $arbeit()->freischalten(7, 'bert', Krypto::versiegeln($schl, $pk)),
			'umstellen' => $arbeit()->neuerSchluessel(7, ['wert' => 'x', 'marke' => 'y', 'ablauf' => 1], Krypto::b64($pk), ['anna' => Krypto::versiegeln($schl, $pk)], []),
			'bericht' => $arbeit()->bericht(7, 2026),
			'register' => $arbeit()->register(7),
			'vorlagen' => $arbeit()->vorlagen(7, 'de'),
			'vorlage' => $arbeit()->vorlage(7, 'richtlinie', 'de'),
			'kanalAnlegen' => $verw()->kanalAnlegen('Zweiter Kanal', 'de'),
			'kanalOeffnen' => $this->archiviert(fn () => $verw()->kanalAendern(7, null, null, 'aktiv')),
			'kanalFristen' => $verw()->kanalAendern(7, null, null, null, null, ['bestaetigung_tage' => 5]),
			'rolleVertretung' => $verw()->rolleHinzu(7, 'bert', 'vertretung'),
			'rolleZweiter' => $this->mitBearbeiter(fn () => $verw()->rolleHinzu(7, 'bert', 'bearbeiter')),
		};
	}

	private function kanal(): Kanal {
		$k = $this->teile['kanal'];
		self::assertInstanceOf(Kanal::class, $k);
		return $k;
	}

	private function archiviert(callable $fn): mixed {
		$this->kanal()->status = Kanal::ARCHIV;
		return $fn();
	}

	private function mitBearbeiter(callable $fn): mixed {
		$r = new \OCA\Meldestelle\Db\Rolle();
		$r->userId = 'carla';
		$r->rolle = 'bearbeiter';
		$repo = $this->createMock(KanalRepo::class);
		$repo->method('finde')->willReturn($this->kanal());
		$repo->method('zaehleAktive')->willReturn(1);
		$repo->method('rollenVonKanal')->willReturn([$r]);
		$this->teile[KanalRepo::class] = $repo;
		return $fn();
	}

	/**
	 * Echte Klassen der App (Controller und Dienste mit Plus-Prüfung), alles andere als Attrappe.
	 *
	 * @template T of object
	 * @param class-string<T> $klasse
	 * @return T
	 */
	private function baue(string $klasse): object {
		$echt = [FallController::class, ArbeitController::class, VerwaltungController::class, FallDienst::class, SchluesselDienst::class,
			BerichtDienst::class, VorlagenDienst::class, KanalDienst::class, PostfachDienst::class, ProfilDienst::class];
		if (isset($this->teile[$klasse])) {
			/** @var T */
			return $this->teile[$klasse];
		}
		if (!in_array($klasse, $echt, true)) {
			/** @var T */
			return $this->teile[$klasse] = $this->createMock($klasse);
		}
		$r = new \ReflectionClass($klasse);
		$args = [];
		foreach ($r->getConstructor()?->getParameters() ?? [] as $p) {
			$typ = $p->getType();
			self::assertInstanceOf(\ReflectionNamedType::class, $typ);
			/** @var class-string $name */
			$name = $typ->getName();
			$args[] = $this->baue($name);
		}
		/** @var T */
		return $this->teile[$klasse] = $r->newInstanceArgs($args);
	}
}
