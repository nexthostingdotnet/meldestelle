<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Tests\Unit\Sicherheit;

use OCA\Meldestelle\Controller\FallController;
use OCA\Meldestelle\Controller\VerwaltungController;
use OCA\Meldestelle\Db\Fall;
use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Db\ProtokollRepo;
use OCA\Meldestelle\Db\Rolle;
use OCA\Meldestelle\Service\AnhangSpeicher;
use OCA\Meldestelle\Service\Benachrichtigung;
use OCA\Meldestelle\Service\BerichtDienst;
use OCA\Meldestelle\Service\CheckDienst;
use OCA\Meldestelle\Service\DrosselDienst;
use OCA\Meldestelle\Service\FallDienst;
use OCA\Meldestelle\Service\KanalDienst;
use OCA\Meldestelle\Service\Krypto;
use OCA\Meldestelle\Service\LoeschDienst;
use OCA\Meldestelle\Service\LoeschRegel;
use OCA\Meldestelle\Service\PostfachDienst;
use OCA\Meldestelle\Service\ProfilDienst;
use OCA\Meldestelle\Service\ProtokollDienst;
use OCA\Meldestelle\Service\ZugriffDienst;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\IAppConfig;

/**
 * Sechste Sicherheitsprüfung (PRUEFUNG-SICHERHEIT-6), Befunde zur Meldestelle: 125, 128–132.
 * Je Nummer ein Test, der den Angriff nachstellt.
 */
class Pruefung6Test extends SicherheitTestCase {
	private const APP = __DIR__ . '/../../..';

	// ---- Nr. 125: Deaktivieren oder Nextcloud-Upgrade löschte alle Meldungen ----

	public function testNr125EntfernenLaesstDieDatenStehen(): void {
		$xml = (string)file_get_contents(self::APP . '/appinfo/info.xml');
		self::assertStringNotContainsString('DatenEntfernen', $xml, 'kein Löschschritt beim Deaktivieren/Entfernen');
		self::assertFileDoesNotExist(self::APP . '/lib/Migration/DatenEntfernen.php');
		// der Schalter ist weg; gelöscht wird nur über „Alle Daten löschen“ oder occ meldestelle:daten-loeschen
		$parameter = array_map(fn (\ReflectionParameter $p) => $p->getName(), (new \ReflectionMethod(VerwaltungController::class, 'einstellungenSetzen'))->getParameters());
		self::assertNotContains('daten_bei_entfernen', $parameter);
		self::assertStringNotContainsString('daten_bei_entfernen', (string)file_get_contents(self::APP . '/lib/Controller/VerwaltungController.php'));
		self::assertStringNotContainsString('daten_bei_entfernen', (string)file_get_contents(self::APP . '/src/admin/Verwaltung.vue'));
	}

	// ---- Nr. 128: Wer eine Fallnummer kennt, sperrte den Melder aus seinem Postfach aus ----

	private function postfach(DrosselDienst $drossel, Benachrichtigung $ben, Fall $f): PostfachDienst {
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('findeNummer')->willReturn($f);
		$faelle->expects(self::never())->method('speichern');
		$this->teile[FallRepo::class] = $faelle;
		$this->teile[DrosselDienst::class] = $drossel;
		$this->teile[Benachrichtigung::class] = $ben;
		return $this->baue(PostfachDienst::class);
	}

	public function testNr128FehlversucheSperrenDenFallNicht(): void {
		$richtig = Krypto::neuerCode();
		$f = $this->fall();
		$f->melderAuth = Krypto::ausCode($richtig)['auth_hash'];
		$drossel = $this->createMock(DrosselDienst::class);
		$drossel->method('erreicht')->willReturn(false);
		$drossel->method('zaehlen')->willReturn(false);
		$ben = $this->createMock(Benachrichtigung::class);
		$ben->expects(self::never())->method('postfachDrossel');
		$p = $this->postfach($drossel, $ben, $f);
		$k = $this->kanal();
		for ($i = 0; $i < 30; $i++) {
			self::assertFalse($p->anmelden($k, $f->nummer, Krypto::neuerCode())['ok']);
		}
		self::assertTrue($p->anmelden($k, $f->nummer, $richtig)['ok'], 'der Melder kommt weiter in sein Postfach');
	}

	public function testNr128KanalDrosselMeldetDenAdminsEinmalAmTag(): void {
		$f = $this->fall();
		$f->melderAuth = Krypto::ausCode(Krypto::neuerCode())['auth_hash'];
		$tag = 0;
		$drossel = $this->createMock(DrosselDienst::class);
		$drossel->method('erreicht')->willReturn(true);
		$drossel->expects(self::exactly(3))->method('zaehlenTag')->with('postfach_hinweis', 7, 1, 1)
			->willReturnCallback(function () use (&$tag): bool {
				return ++$tag > 1;
			});
		$ben = $this->createMock(Benachrichtigung::class);
		$ben->expects(self::once())->method('postfachDrossel');
		$p = $this->postfach($drossel, $ben, $f);
		for ($i = 0; $i < 3; $i++) {
			self::assertSame(['ok' => false, 'grund' => 'drossel'], $p->anmelden($this->kanal(), $f->nummer, Krypto::neuerCode()));
		}
	}

	public function testNr128DrosselHinweisGehtAnDieAdmins(): void {
		$this->glocke();
		$this->kanalRepo($this->kanal(), [$this->rolle('anna', Rolle::BEARBEITER)]);
		$this->baue(Benachrichtigung::class)->postfachDrossel($this->kanal());
		self::assertSame(['admin'], $this->gesendet);
		self::assertSame(['postfach_drossel'], $this->betreffe);
	}

	// ---- Nr. 129: Fristen auf 0 – Meldungen und Protokoll verschwanden still ----

	public function testNr129UntergrenzenGeltenAuchFuerUeberschreibungen(): void {
		$k = $this->kanal();
		$k->fristen = ['protokoll_jahre' => 0, 'ohne_untersuchung_monate' => 0];
		$w = (new ProfilDienst())->werte($k);
		self::assertNull($w['protokoll_jahre'], '0 wird nicht übernommen (Profilwert bleibt)');
		self::assertGreaterThanOrEqual(1, $w['ohne_untersuchung_monate']);
		$k->fristen = ['protokoll_jahre' => 1, 'ohne_untersuchung_monate' => 1];
		$w = (new ProfilDienst())->werte($k);
		self::assertSame(1, $w['protokoll_jahre']);
		self::assertSame(1, $w['ohne_untersuchung_monate']);
		foreach (ProfilDienst::LAENDER as $land) {
			$k->fristen = [];
			$k->profil = $land;
			$w = (new ProfilDienst())->werte($k);
			self::assertGreaterThanOrEqual(1, $w['ohne_untersuchung_monate'], $land);
			self::assertTrue($w['protokoll_jahre'] === null || $w['protokoll_jahre'] >= 1, $land);
		}
	}

	private function kanalDienst(Kanal $k): KanalDienst {
		$this->plus = true;
		$this->kanalRepo($k, [$this->rolle('anna', Rolle::BEARBEITER)]);
		return $this->baue(KanalDienst::class);
	}

	public function testNr129ServerLehntZuKurzeFristenAb(): void {
		$k = $this->kanal();
		$prot = $this->createMock(ProtokollDienst::class);
		$prot->expects(self::never())->method('schreiben');
		$this->teile[ProtokollDienst::class] = $prot;
		$d = $this->kanalDienst($k);
		foreach (['protokoll_jahre', 'ohne_untersuchung_monate'] as $schl) {
			$e = $this->fehler(fn () => $d->aendern(7, ['fristen' => [$schl => 0]], 'deleg'));
			self::assertSame('frist_zu_kurz', $e->kuerzel);
		}
		self::assertSame([], $k->fristen, 'nichts gespeichert');
	}

	public function testNr129RegelaenderungMitAltUndNeuImProtokollUndHinweis(): void {
		$k = $this->kanal();
		$prot = $this->createMock(ProtokollDienst::class);
		$prot->expects(self::once())->method('schreiben')
			->with(7, null, 'deleg', 'kanal', null, self::callback(function (?array $d): bool {
				self::assertSame(['loesch_jahre' => [3, 1], 'protokoll_jahre' => [null, 1]], $d);
				return true;
			}));
		$this->teile[ProtokollDienst::class] = $prot;
		$ben = $this->createMock(Benachrichtigung::class);
		$ben->expects(self::once())->method('regelnGeaendert')->with($k, 'deleg');
		$this->teile[Benachrichtigung::class] = $ben;
		$this->kanalDienst($k)->aendern(7, ['fristen' => ['protokoll_jahre' => 1, 'loesch_jahre' => 1]], 'deleg');
	}

	public function testNr129AndereFristenOhneHinweis(): void {
		$k = $this->kanal();
		$ben = $this->createMock(Benachrichtigung::class);
		$ben->expects(self::never())->method('regelnGeaendert');
		$this->teile[Benachrichtigung::class] = $ben;
		$this->kanalDienst($k)->aendern(7, ['fristen' => ['bestaetigung_tage' => 5]], 'deleg');
	}

	public function testNr129HinweisAnAlleBeteiligtenAusserDemAusloeser(): void {
		$this->glocke();
		$this->kanalRepo($this->kanal(), [$this->rolle('anna', Rolle::BEARBEITER), $this->rolle('vera', Rolle::VERTRETUNG),
			$this->rolle('bert', Rolle::AUSWEICH), $this->rolle('paul', Rolle::PRUEFER)]);
		$this->baue(Benachrichtigung::class)->regelnGeaendert($this->kanal(), 'admin');
		sort($this->gesendet);
		self::assertSame(['anna', 'bert', 'vera'], $this->gesendet);
	}

	public function testNr129KanalAendernVerlangtPasswort(): void {
		self::assertNotEmpty((new \ReflectionMethod(VerwaltungController::class, 'kanalAendern'))->getAttributes(PasswordConfirmationRequired::class));
	}

	// ---- Nr. 130: „außerhalb des Anwendungsbereichs“ als Löschen ohne Löschrecht ----

	/** @param list<string> $rechte */
	private function statusDienst(Fall $f, array &$rechte): FallDienst {
		$this->plus = true;
		$this->fallDienst($f, [], []);
		$zugriff = $this->createMock(ZugriffDienst::class);
		$zugriff->method('fall')->willReturnCallback(function (string $u, int $id, string $recht) use ($f, &$rechte): Fall {
			$rechte[] = $recht;
			return $f;
		});
		$zugriff->method('heute')->willReturn('2026-12-09');
		$this->teile[ZugriffDienst::class] = $zugriff;
		return $this->baue(FallDienst::class);
	}

	public function testNr130AusserhalbBrauchtLoeschrechtUndWirdGemeldet(): void {
		$f = $this->fall();
		$f->status = Fall::BEARBEITUNG;
		$prot = $this->createMock(ProtokollDienst::class);
		$prot->expects(self::once())->method('schreiben')->with(7, $f->nummer, 'anna', 'ausserhalb');
		$this->teile[ProtokollDienst::class] = $prot;
		$ben = $this->createMock(Benachrichtigung::class);
		$ben->expects(self::once())->method('ausserhalb')->with(self::anything(), $f, 'anna');
		$this->teile[Benachrichtigung::class] = $ben;
		$rechte = [];
		$this->statusDienst($f, $rechte)->status('anna', 5, Fall::ABGESCHLOSSEN, true, null);
		self::assertSame(['loeschen'], $rechte, 'Vertretung (nur bearbeiten) darf es nicht');
		self::assertSame('2027-02-09', $f->loeschenAb, 'DE: zwei Monate');
		self::assertSame('anna', $f->loeschVon, 'gemerkt fürs Löschprotokoll');
	}

	public function testNr130NormalerAbschlussBrauchtNurBearbeiten(): void {
		$f = $this->fall();
		$f->status = Fall::BEARBEITUNG;
		$ben = $this->createMock(Benachrichtigung::class);
		$ben->expects(self::never())->method('ausserhalb');
		$this->teile[Benachrichtigung::class] = $ben;
		$rechte = [];
		$this->statusDienst($f, $rechte)->status('vera', 5, Fall::ABGESCHLOSSEN, false, null);
		self::assertSame(['bearbeiten'], $rechte);
		self::assertNull($f->loeschVon);
	}

	public function testNr130AusserhalbNurBeimAbschliessen(): void {
		$f = $this->fall();
		$f->status = Fall::BEARBEITUNG;
		$rechte = [];
		$d = $this->statusDienst($f, $rechte);
		self::assertSame('ausserhalb', $this->fehler(fn () => $d->status('anna', 5, Fall::BEARBEITUNG, true, null))->kuerzel);
		$f->status = Fall::ABGESCHLOSSEN;
		self::assertSame('ausserhalb', $this->fehler(fn () => $d->status('anna', 5, Fall::ABGESCHLOSSEN, true, null))->kuerzel, 'nicht nachträglich verkürzen');
	}

	public function testNr130WiederOeffnenVergisstDieKurzeFrist(): void {
		$f = $this->fall();
		$f->status = Fall::ABGESCHLOSSEN;
		$f->abschlussTag = '2026-12-01';
		$f->loeschenAb = '2027-02-01';
		$f->loeschVon = 'anna';
		$rechte = [];
		$this->statusDienst($f, $rechte)->status('anna', 5, Fall::BEARBEITUNG, false, null);
		self::assertNull($f->loeschVon);
	}

	public function testNr130AlteRouteNimmtAusserhalbNichtAn(): void {
		$dienst = $this->createMock(FallDienst::class);
		$dienst->expects(self::never())->method('status');
		$this->teile[FallDienst::class] = $dienst;
		$c = $this->baue(FallController::class);
		self::assertSame('ausserhalb', $this->fehler(fn () => $c->status(5, Fall::ABGESCHLOSSEN, true))->kuerzel);
		self::assertNotEmpty((new \ReflectionMethod(FallController::class, 'ausserhalb'))->getAttributes(PasswordConfirmationRequired::class));
	}

	/** Ohne Konstruktor: eine Attrappe von IDBConnection braucht Doctrine, das hier fehlt. */
	private function loeschDienst(FallRepo $faelle, ProtokollRepo $repo): LoeschDienst {
		$r = new \ReflectionClass(LoeschDienst::class);
		$d = $r->newInstanceWithoutConstructor();
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('finde')->willReturn($this->kanal());
		foreach (['faelle' => $faelle, 'kanaele' => $kanaele, 'repo' => $repo, 'speicher' => $this->createMock(AnhangSpeicher::class),
			'profile' => new ProfilDienst(), 'regel' => new LoeschRegel(), 'protokoll' => $this->createMock(ProtokollDienst::class),
			'zeit' => $this->teile[\OCP\AppFramework\Utility\ITimeFactory::class]] as $feld => $wert) {
			$r->getProperty($feld)->setValue($d, $wert);
		}
		return $d;
	}

	public function testNr130Und131LoeschprotokollNenntVerantwortlicheUndVerborgenes(): void {
		$f = $this->fall();
		$f->ausweich = true;
		$f->loeschVon = 'anna';
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('transaktion')->willReturnCallback(fn (callable $c) => $c());
		$faelle->method('ausschluesse')->willReturn([['user_id' => 'carl', 'grund_art' => 'durch_andere', 'von' => 'anna', 'seit' => 100]]);
		$repo = $this->createMock(ProtokollRepo::class);
		$repo->expects(self::once())->method('loeschprotokoll')
			->with(7, $f->nummer, self::anything(), self::anything(), self::anything(), self::anything(), 'ausserhalb', 'anna', self::anything(), true, ['carl']);
		$this->loeschDienst($faelle, $repo)->fallLoeschen($f, 'auto', null);
	}

	public function testNr130AutomatischOhneKurzeFristBleibtSystem(): void {
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('transaktion')->willReturnCallback(fn (callable $c) => $c());
		$faelle->method('ausschluesse')->willReturn([]);
		$repo = $this->createMock(ProtokollRepo::class);
		$repo->expects(self::once())->method('loeschprotokoll')
			->with(7, self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), 'auto', null, self::anything(), false, []);
		$this->loeschDienst($faelle, $repo)->fallLoeschen($this->fall(), 'auto', null);
	}

	// ---- Nr. 131: Bericht, Register und Glocke verrieten verborgene Fälle ----

	/** @param list<array<string, mixed>> $geloescht */
	private function bericht(array $vorhanden, array $geloescht): BerichtDienst {
		$this->plus = true;
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('vonKanal')->willReturn($vorhanden);
		$this->teile[FallRepo::class] = $faelle;
		$repo = $this->createMock(ProtokollRepo::class);
		$repo->method('loeschprotokollLesen')->willReturn($geloescht);
		$this->teile[ProtokollRepo::class] = $repo;
		return $this->baue(BerichtDienst::class);
	}

	/** @return array<string, mixed> */
	private static function geloescht(string $nummer, bool $ausweich, array $ausgeschlossen = []): array {
		return ['kanal_id' => 7, 'fall_nummer' => $nummer, 'eingang_tag' => '2026-02-01', 'abschluss_tag' => '2026-03-01', 'geloescht_am' => '2026-12-01',
			'regel' => 'de', 'art' => 'hand', 'user_id' => 'anna', 'rest' => null, 'ausweich' => $ausweich, 'ausgeschlossen' => $ausgeschlossen];
	}

	public function testNr131GeloeschteVerborgeneFaelleBleibenVerborgen(): void {
		$d = $this->bericht([], [self::geloescht('MS-NORM-0001', false), self::geloescht('MS-AUSW-0002', true), self::geloescht('MS-AUSG-0003', false, ['bert'])]);
		$k = $this->kanal();
		self::assertSame(['MS-AUSW-0002' => true, 'MS-AUSG-0003' => true], $d->verborgeneGeloeschte($k, 'bert', [Rolle::BEARBEITER]));
		self::assertSame(['MS-NORM-0001' => true, 'MS-AUSG-0003' => true], $d->verborgeneGeloeschte($k, 'bert', [Rolle::AUSWEICH]));
		self::assertSame([], $d->verborgeneGeloeschte($k, 'anna', [Rolle::BEARBEITER, Rolle::AUSWEICH]));
		self::assertSame(['MS-AUSW-0002' => true], $d->verborgeneGeloeschte($k, 'paul', [Rolle::PRUEFER]));
	}

	public function testNr131BerichtUndRegisterZaehlenNurSichtbares(): void {
		$sichtbar = $this->fall(1);
		$ausweich = $this->fall(2);
		$ausweich->ausweich = true;
		$d = $this->bericht([$sichtbar, $ausweich], [self::geloescht('MS-NORM-0001', false), self::geloescht('MS-AUSW-0002', true)]);
		$k = $this->kanal();
		$verborgen = $d->verborgen($k, 'bert', [$sichtbar], [Rolle::BEARBEITER]);
		self::assertSame([$ausweich->nummer => true, 'MS-AUSW-0002' => true], $verborgen);
		$j = $d->jahr($k, 2026, $verborgen)['zahlen'];
		self::assertIsArray($j);
		self::assertSame(2, $j['eingang'], 'sichtbarer und gelöschter normaler Fall, nicht die Ausweich-Fälle');
		self::assertSame(0, $j['ausweich']);
		self::assertSame(1, $j['geloescht']);
		$nummern = array_map(fn (array $z) => $z['nummer'], $d->register($k, [$sichtbar], $verborgen));
		self::assertSame([$sichtbar->nummer, 'MS-NORM-0001'], $nummern);
	}

	public function testNr131GebuendelterHinweisNurAnDieZustaendigen(): void {
		$this->glocke();
		$this->appWerte();
		$k = $this->kanal();
		$k->einstellungen['verzoegerung'] = true;
		$this->kanalRepo($k, [$this->rolle('anna', Rolle::BEARBEITER), $this->rolle('bert', Rolle::AUSWEICH)]);
		$b = $this->baue(Benachrichtigung::class);
		$f = $this->fall();
		$f->ausweich = true;
		$b->neueMeldung($k, $f);
		$offen = $this->werte['benachrichtigung_offen'] ?? [];
		self::assertIsArray($offen);
		self::assertSame(['7:ausweich'], array_map('strval', array_keys($offen)));
		$this->werte['benachrichtigung_offen'] = ['7:ausweich' => self::JETZT - 1, '7' => self::JETZT - 1];
		self::assertSame(2, $b->faelligeSenden());
		self::assertSame(['bert', 'anna'], $this->gesendet, 'je Zweck getrennt, nicht beide an beide');
	}

	// ---- Nr. 132: angemeldete Mitarbeiter sind nicht anonym ----

	public function testNr132MelderSeitenWarnenAngemeldete(): void {
		$kopf = (string)file_get_contents(self::APP . '/templates/oeffentlich/_kopf.php');
		self::assertStringContainsString("\$_['angemeldet']", $kopf);
		self::assertStringContainsString('use a private browser window or sign out first', $kopf);
		self::assertStringContainsString("'angemeldet' => \$this->session->isLoggedIn()", (string)file_get_contents(self::APP . '/lib/Service/MelderSeite.php'));
	}

	public function testNr132AnonymitaetsCheckNenntDieAnmeldung(): void {
		foreach ([[true, 'warnung'], [false, 'hinweis']] as [$menue, $stufe]) {
			$app = $this->createMock(IAppConfig::class);
			$app->method('getValueBool')->willReturnCallback(fn (string $a, string $s) => $s === 'menue_link' && $menue);
			$app->method('getValueString')->willReturn('');
			$this->teile[IAppConfig::class] = $app;
			$punkte = array_column($this->baue(CheckDienst::class)->ergebnis(), 'stufe', 'punkt');
			self::assertSame($stufe, $punkte['angemeldet'] ?? null);
		}
	}
}
