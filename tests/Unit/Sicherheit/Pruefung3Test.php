<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Tests\Unit\Sicherheit;

use OCA\Meldestelle\Controller\FallController;
use OCA\Meldestelle\Controller\MelderController;
use OCA\Meldestelle\Controller\VerwaltungController;
use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\ProtokollRepo;
use OCA\Meldestelle\Db\Rolle;
use OCA\Meldestelle\Lizenz\PlusNoetig;
use OCA\Meldestelle\Middleware\FehlerMiddleware;
use OCA\Meldestelle\Service\AusschlussAntrag;
use OCA\Meldestelle\Service\Benachrichtigung;
use OCA\Meldestelle\Service\DrosselDienst;
use OCA\Meldestelle\Service\Fehler;
use OCA\Meldestelle\Service\Krypto;
use OCA\Meldestelle\Service\LoeschDienst;
use OCA\Meldestelle\Service\MelderFehler;
use OCA\Meldestelle\Service\PostfachDienst;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\Response;

/**
 * Dritte Sicherheitsprüfung (PRUEFUNG-SICHERHEIT-3), Befunde zur Meldestelle: je Nummer ein Test, der den Angriff
 * nachstellt. Nr. 80 und Nr. 83 (Von-Hand-Erfassung) zusätzlich in src/bearbeiter/tests/schluessel.spec.ts.
 */
class Pruefung3Test extends SicherheitTestCase {
	/** Antrags-Speicher mit mitgeschriebener App-Konfiguration; der Ausschluss (bert durch anna) kommt aus fallDienst(). */
	private function ausschlussLage(): void {
		$this->appWerte();
		$this->teile[AusschlussAntrag::class] = $this->baue(AusschlussAntrag::class);
	}

	// ---- Nr. 81 (Rückschritt bei Nr. 15): ein Kollege hebt den Ausschluss eines Beschuldigten allein auf ----

	public function testNr81EinKollegeAlleinHebtNichtAuf(): void {
		$this->ausschlussLage();
		$ben = $this->createMock(Benachrichtigung::class);
		$ben->expects(self::once())->method('ausschlussAntrag')->with(self::anything(), self::anything(), 'carl', 'bert');
		$ben->expects(self::never())->method('ausschluss');
		$this->teile[Benachrichtigung::class] = $ben;
		$d = $this->fallDienst($this->fall(), [], []);
		/** @var FallRepo&\PHPUnit\Framework\MockObject\MockObject $faelle */
		$faelle = $this->teile[FallRepo::class];
		$faelle->expects(self::never())->method('ausschlussAufheben');

		self::assertFalse($d->ausschlussAufheben('carl', 5, 'bert'), 'nur Antrag');
		self::assertSame('zweite_person', $this->fehler(fn () => $d->ausschlussAufheben('carl', 5, 'bert'))->kuerzel, 'derselbe zweimal zählt nicht');
	}

	public function testNr81ZweitePersonBestaetigt(): void {
		$this->ausschlussLage();
		$ben = $this->createMock(Benachrichtigung::class);
		$ben->expects(self::once())->method('ausschluss')->with(self::anything(), self::anything(), 'dora', 'bert', true);
		$this->teile[Benachrichtigung::class] = $ben;
		$d = $this->fallDienst($this->fall(), [], []);
		/** @var FallRepo&\PHPUnit\Framework\MockObject\MockObject $faelle */
		$faelle = $this->teile[FallRepo::class];
		$faelle->expects(self::once())->method('ausschlussAufheben')->with(5, 'bert')->willReturn(true);

		self::assertFalse($d->ausschlussAufheben('carl', 5, 'bert'));
		self::assertTrue($d->ausschlussAufheben('dora', 5, 'bert'));
		self::assertSame([], $this->werte['ausschluss_antrag'] ?? [], 'Antrag verbraucht');
	}

	public function testNr81AntragGiltNurFuerDiesenAusschlussUndSiebenTage(): void {
		$this->ausschlussLage();
		$a = $this->teile[AusschlussAntrag::class];
		self::assertInstanceOf(AusschlussAntrag::class, $a);
		$a->stellen(5, 'bert', 100, 'carl');
		self::assertSame('carl', $a->von(5, 'bert', 100));
		self::assertNull($a->von(5, 'bert', 200), 'neuer Ausschluss: alter Antrag zählt nicht');
		$this->werte['ausschluss_antrag']['5:bert']['um'] = self::JETZT - AusschlussAntrag::GUELTIG - 1;
		self::assertNull($a->von(5, 'bert', 100), 'abgelaufen');
	}

	public function testNr81AufhebenNurMitPasswortUndGedrosselt(): void {
		$m = new \ReflectionMethod(FallController::class, 'ausschlussAufheben');
		self::assertNotEmpty($m->getAttributes(PasswordConfirmationRequired::class));
		self::assertNotEmpty($m->getAttributes(UserRateLimit::class));
	}

	// ---- Nr. 82: ein Einzelner löscht einen Fall still ----

	public function testNr82FallLoeschenVonHandWirdGemeldet(): void {
		$f = $this->fall();
		$ben = $this->createMock(Benachrichtigung::class);
		$ben->method('fallEmpfaenger')->willReturn(['bert', 'admin']);
		$ben->expects(self::once())->method('fallGeloescht')->with(self::anything(), $f->nummer, 'anna', ['bert', 'admin']);
		$this->teile[Benachrichtigung::class] = $ben;
		$loeschen = $this->createMock(LoeschDienst::class);
		$loeschen->expects(self::once())->method('fallLoeschen')->with($f, 'hand', 'anna');
		$this->teile[LoeschDienst::class] = $loeschen;
		$this->fallDienst($f, [], [])->loeschenVonHand('anna', 5);
	}

	// ---- Nr. 83: Hinweise an Ausgeschlossene, Sitzungszeit, Tagesgrenze ----

	public function testNr83HinweiseErreichenAusgeschlosseneNicht(): void {
		$this->glocke();
		$f = $this->fall();
		$k = $this->kanal();
		$this->kanalRepo($k, [$this->rolle('anna', Rolle::BEARBEITER), $this->rolle('bert', Rolle::BEARBEITER), $this->rolle('carl', Rolle::BEARBEITER), $this->rolle('eva', Rolle::BEARBEITER)]);
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('ausgeschlossen')->willReturnCallback(fn (int $id, string $u) => $u === 'eva');
		$this->teile[FallRepo::class] = $faelle;
		$b = $this->baue(Benachrichtigung::class);
		$b->ausschluss($k, $f, 'anna', 'bert', true);
		self::assertEqualsCanonicalizing(['carl', 'admin'], $this->gesendet, 'eva (früher ausgeschlossen) erfährt nichts');
		$this->gesendet = [];
		$b->fallGeloescht($k, $f->nummer, 'anna', $b->fallEmpfaenger($k, $f, 'anna'));
		self::assertEqualsCanonicalizing(['bert', 'carl', 'admin'], $this->gesendet);
	}

	public function testNr83PostfachSitzungNurViertelstundengenau(): void {
		$f = $this->fall();
		$code = Krypto::neuerCode();
		$f->melderAuth = Krypto::ausCode($code)['auth_hash'];
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('findeNummer')->willReturn($f);
		$this->teile[FallRepo::class] = $faelle;
		$drossel = $this->createMock(DrosselDienst::class);
		$drossel->method('erreicht')->willReturn(false);
		$this->teile[DrosselDienst::class] = $drossel;
		$ende = null;
		$repo = $this->createMock(ProtokollRepo::class);
		$repo->method('sitzungAnlegen')->willReturnCallback(function (string $h, int $id, int $ablauf) use (&$ende): void {
			$ende = $ablauf;
		});
		$this->teile[ProtokollRepo::class] = $repo;
		self::assertTrue($this->baue(PostfachDienst::class)->anmelden($this->kanal(), $f->nummer, $code)['ok']);
		self::assertIsInt($ende);
		self::assertSame(0, $ende % 900, 'keine Sekunde des Zugriffs in der Datenbank');
		self::assertGreaterThanOrEqual(self::JETZT + 900, $ende);
		self::assertLessThan(self::JETZT + 1800, $ende);
		self::assertSame(PostfachDienst::sitzungsEnde(self::JETZT + 1), PostfachDienst::sitzungsEnde(self::JETZT + 60), 'gleiche Viertelstunde, gleicher Wert');
	}

	public function testNr83AbgelehnteAnhaengeLeerenDasTagesbudgetNicht(): void {
		$stand = 0;
		$repo = $this->createMock(ProtokollRepo::class);
		$repo->method('zaehlen')->willReturnCallback(function (string $s, int $f, int $um) use (&$stand): int {
			return $stand += $um;
		});
		$repo->method('abziehen')->willReturnCallback(function (string $s, int $f, int $um) use (&$stand): void {
			$stand -= $um;
		});
		$this->teile[ProtokollRepo::class] = $repo;
		$d = $this->baue(DrosselDienst::class);
		self::assertFalse($d->tagesGrenzeUeberschritten('anhang_mb', 7, 900, 1024));
		for ($i = 0; $i < 50; $i++) {
			self::assertTrue($d->tagesGrenzeUeberschritten('anhang_mb', 7, 200, 1024), 'Angreifer schickt zu Großes');
		}
		self::assertSame(900, $stand, 'nichts davon verbraucht');
		self::assertFalse($d->tagesGrenzeUeberschritten('anhang_mb', 7, 100, 1024), 'echte Meldung mit Anhang geht weiter');
	}

	// ---- Rest von Nr. 13: gemeinsamer appdata-Ordner → Pruefung2Test::testNr13AnhangDateiUndOrdnerAufVolleStunde ----

	// ---- Rest von Nr. 16: Hinweis-Mail-Adresse ist für den Server lesbar ----

	public function testNr16MailAdresseEhrlichBeschrieben(): void {
		$formular = (string)file_get_contents(__DIR__ . '/../../../templates/oeffentlich/formular.php');
		self::assertStringContainsString('whoever runs the server could read it', $formular);
	}

	// ---- Rest von Nr. 35: Betriebsfehler auf Melder-Seiten unsichtbar ----

	public function testNr35UnerwarteteFehlerErreichenDieAdminsOhneLog(): void {
		$melder = $this->createMock(MelderController::class);
		$melder->method('stillerFehler')->willReturn($this->createMock(Response::class));
		$mf = $this->createMock(MelderFehler::class);
		$mf->expects(self::once())->method('melden');
		(new FehlerMiddleware($mf))->afterException($melder, 'senden', new \RuntimeException('Datenbank weg'));
	}

	public function testNr35NurEinmalAmTagUndNieFuerAblehnungen(): void {
		$this->glocke();
		$stand = 0;
		$repo = $this->createMock(ProtokollRepo::class);
		$repo->method('zaehlen')->willReturnCallback(function () use (&$stand): int {
			return ++$stand;
		});
		$this->teile[ProtokollRepo::class] = $repo;
		$this->teile[DrosselDienst::class] = $this->baue(DrosselDienst::class);
		$this->teile[Benachrichtigung::class] = $this->baue(Benachrichtigung::class);
		$mf = $this->baue(MelderFehler::class);
		$mf->melden(Fehler::verboten('sitzung'));
		$mf->melden(new PlusNoetig('rollen'));
		self::assertSame([], $this->gesendet, 'fachliche Ablehnungen sind keine Betriebsfehler');
		$mf->melden(new \TypeError('x'));
		$mf->melden(new \RuntimeException('y'));
		self::assertSame(['admin'], $this->gesendet);
		self::assertSame(['melder_fehler'], $this->betreffe);
	}

	// ---- Abschnitt E: Personensuche ohne Drossel ----

	public function testPersonensucheGedrosselt(): void {
		self::assertNotEmpty((new \ReflectionMethod(VerwaltungController::class, 'nutzer'))->getAttributes(UserRateLimit::class));
	}
}
