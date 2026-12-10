<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Tests\Unit\Service;

use OCA\Meldestelle\Db\Fall;
use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Db\ProtokollRepo;
use OCA\Meldestelle\Plus\Plus;
use OCA\Meldestelle\Service\AnhangSpeicher;
use OCA\Meldestelle\Service\AusschlussAntrag;
use OCA\Meldestelle\Service\Benachrichtigung;
use OCA\Meldestelle\Service\Bereinigung;
use OCA\Meldestelle\Service\DrosselDienst;
use OCA\Meldestelle\Service\FallDienst;
use OCA\Meldestelle\Service\FristDienst;
use OCA\Meldestelle\Service\Kategorien;
use OCA\Meldestelle\Service\Krypto;
use OCA\Meldestelle\Service\LoeschDienst;
use OCA\Meldestelle\Service\LoeschRegel;
use OCA\Meldestelle\Service\PostfachDienst;
use OCA\Meldestelle\Service\ProfilDienst;
use OCA\Meldestelle\Service\ProtokollDienst;
use OCA\Meldestelle\Service\SchluesselDienst;
use OCA\Meldestelle\Service\Tage;
use OCA\Meldestelle\Service\VorlagenDienst;
use OCA\Meldestelle\Service\ZugriffDienst;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Fristen, Löschregeln je Länderprofil, Krypto, Bereinigung, Postfach-Sperre, Vorlagen. */
class FachlogikTest extends TestCase {
	private function werte(string $profil): array {
		$k = new Kanal();
		$k->profil = $profil;
		return (new ProfilDienst())->werte($k);
	}

	private function kanal(int $id, string $profil): Kanal {
		$k = new Kanal();
		$k->id = $id;
		$k->profil = $profil;
		return $k;
	}

	/** Ohne Konstruktor: eine Attrappe von IDBConnection braucht Doctrine, das hier fehlt (db/appConfig nur für allesLoeschen). */
	private function loeschDienst(FallRepo $faelle, KanalRepo $kanaele, ProtokollRepo $repo, int $jetzt): LoeschDienst {
		$zeit = $this->createMock(ITimeFactory::class);
		$zeit->method('getTime')->willReturn($jetzt);
		$r = new \ReflectionClass(LoeschDienst::class);
		$d = $r->newInstanceWithoutConstructor();
		foreach (['faelle' => $faelle, 'kanaele' => $kanaele, 'repo' => $repo, 'speicher' => $this->createMock(AnhangSpeicher::class),
			'profile' => new ProfilDienst(), 'regel' => new LoeschRegel(), 'protokoll' => $this->createMock(ProtokollDienst::class), 'zeit' => $zeit] as $feld => $wert) {
			$r->getProperty($feld)->setValue($d, $wert);
		}
		return $d;
	}

	/** Abgeschlossener AT-Fall: Abschluss 15.06.2026, Löschdatum 5 Jahre danach. */
	private function atFall(int $kanalId = 1): Fall {
		$f = new Fall();
		$f->id = 5;
		$f->kanalId = $kanalId;
		$f->nummer = 'MS-AAAA-BBBB';
		$f->status = Fall::ABGESCHLOSSEN;
		$f->eingangTag = '2026-01-10';
		$f->abschlussTag = '2026-06-15';
		$f->letzteVerarbTag = '2026-06-15';
		$f->loeschenAb = '2031-06-15';
		return $f;
	}

	public function testFristenOesterreich(): void {
		$w = $this->werte('at');
		$d = new FristDienst();
		self::assertSame('2026-12-08', $d->bestaetigungFaellig('2026-12-01', $w), '7 Kalendertage (§ 9 Abs. 1 HSchG)');
		// 3 Monate ab Entgegennahme (§ 13 Abs. 9 HSchG) – eine spätere Bestätigung verschiebt die Frist nicht
		self::assertSame('2027-03-01', $d->rueckmeldungFaellig('2026-12-01', '2026-12-07', $w));
		self::assertSame('2027-03-01', $d->rueckmeldungFaellig('2026-12-01', null, $w));
		// Zusammenkunft auf Ersuchen binnen 14 Kalendertagen (§ 13 Abs. 5 HSchG)
		self::assertSame(14, $w['gespraech_tage']);
		self::assertSame('2026-12-18', $d->gespraechFaellig('2026-12-04', $w));
		// DE unverändert: ab Bestätigung, keine Gesprächsfrist
		self::assertSame('2027-03-07', $d->rueckmeldungFaellig('2026-12-01', '2026-12-07', $this->werte('de')));
		self::assertNull($d->gespraechFaellig('2026-12-04', $this->werte('de')));
	}

	public function testProfileUndIhreSchluessel(): void {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		$texte = (string)file_get_contents(dirname(__DIR__, 3) . '/src/admin/profilTexte.ts');
		$dienst = new ProfilDienst();
		foreach (ProfilDienst::LAENDER as $land) {
			$p = $dienst->profil($land);
			self::assertSame($land, $p['land'] ?? null, $land . '.json fehlt oder ist kein gültiges JSON');
			foreach ((array)($p['kategorien'] ?? []) as $k) {
				self::assertNotSame($k, Kategorien::text((string)$k, $l), $land . ': Kategorie ohne Text: ' . (string)$k);
			}
			foreach (['hinweise', 'checkliste'] as $feld) {
				foreach ((array)($p[$feld] ?? []) as $s) {
					self::assertMatchesRegularExpression('/^\s*' . preg_quote((string)$s, '/') . ": t\\('meldestelle', '/m", $texte, $land . ': ' . $feld . ' ohne Text: ' . (string)$s);
				}
			}
		}
		$at = $dienst->profil('at');
		self::assertNotContains('dpia', (array)$at['checkliste'], 'keine DSFA-Pflicht (§ 8 Abs. 13 HSchG)');
		self::assertNotContains('health_safety', (array)$at['kategorien'], 'Arbeitsschutz nicht im HSchG (§ 3)');
		self::assertSame(ProfilDienst::PROTOKOLL_AB_FALL, $this->werte('at')['protokoll_ab']);
		self::assertSame(3, $this->werte('at')['protokoll_jahre']);
		self::assertSame(ProfilDienst::PROTOKOLL_AB_EINTRAG, $this->werte('de')['protokoll_ab']);
	}

	public function testProtokollAufbewahrungAbFallLoeschung(): void {
		$jetzt = gmmktime(12, 0, 0, 6, 1, 2037);
		$faelle = $this->createMock(FallRepo::class);
		$bestehend = new Fall();
		$bestehend->nummer = 'MS-BEST-EHEN';
		$faelle->method('vonKanal')->willReturnCallback(fn (int $id) => $id === 1 ? [$bestehend] : []);
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('alle')->willReturn([$this->kanal(1, 'at'), $this->kanal(2, 'de')]);
		$repo = $this->createMock(ProtokollRepo::class);
		$repo->method('protokollNummern')->willReturnCallback(fn (int $id) => $id === 1 ? ['MS-BEST-EHEN', 'MS-ALT1-ALT1', 'MS-NEU1-NEU1', 'MS-ORPH-AAAA'] : []);
		// ALT: vor mehr als 3 Jahren gelöscht → Protokoll weg; NEU: genau 3 Jahre → bleibt noch (§ 8 Abs. 12 HSchG „bis drei Jahre“)
		$repo->method('loeschTage')->willReturn(['MS-ALT1-ALT1' => '2034-05-31', 'MS-NEU1-NEU1' => '2034-06-01']);
		$fallAufrufe = [];
		$repo->method('protokollFallAufraeumen')->willReturnCallback(function (int $k, ?string $nr, ?int $vor) use (&$fallAufrufe): int {
			$fallAufrufe[] = [$k, $nr, $vor];
			return 0;
		});
		$alterAufrufe = [];
		$repo->method('protokollAufraeumen')->willReturnCallback(function (int $k, int $vor) use (&$alterAufrufe): int {
			$alterAufrufe[] = [$k, $vor];
			return 0;
		});
		$this->loeschDienst($faelle, $kanaele, $repo, $jetzt)->protokolleAufraeumen();
		$ersatz = $jetzt - (int)round(LoeschDienst::PROTOKOLL_OHNE_FALL_JAHRE * 365.25 * 86400);
		self::assertSame([[1, 'MS-ALT1-ALT1', null], [1, 'MS-ORPH-AAAA', $ersatz], [1, null, $ersatz]], $fallAufrufe, 'AT: ab Fall-Löschung, bestehende Fälle nie');
		// DE wie bisher: ab Entstehung des Eintrags, ohne Profilwert 10 Jahre
		self::assertSame([[2, $jetzt - (int)round(10 * 365.25 * 86400)]], $alterAufrufe);
	}

	public function testLoeschdatumNachErneuterVerarbeitung(): void {
		$r = new LoeschRegel();
		$at = $this->werte('at');
		$f = $this->atFall();
		self::assertSame('2031-06-15', $r->loeschenAb($f, $at));
		// Melder-Nachricht oder Bearbeitung nach Abschluss: 5 Jahre ab letzter Verarbeitung (§ 8 Abs. 11 HSchG)
		$f->letzteVerarbTag = '2027-02-01';
		self::assertSame('2032-02-01', $r->nachVerarbeitung($f, $at));
		// „außerhalb des Anwendungsbereichs“: kurze Frist ab Abschluss bleibt
		$g = clone $f;
		$g->loeschenAb = '2026-08-15';
		self::assertSame('2026-08-15', $r->nachVerarbeitung($g, $at));
		// DE rechnet ab Abschluss: unverändert
		$h = clone $f;
		$h->loeschenAb = '2029-06-15';
		self::assertSame('2029-06-15', $r->nachVerarbeitung($h, $this->werte('de')));
		// ohne Löschdatum (offen oder ohne Plus „loeschung“) entsteht keins
		$o = clone $f;
		$o->loeschenAb = null;
		self::assertNull($r->nachVerarbeitung($o, $at));

		// über LoeschDienst::verarbeitet (Änderung, Postfach-Nachricht, Freigabe, Export)
		$f = $this->atFall();
		$dienst = $this->loeschDienst($this->createMock(FallRepo::class), $this->createMock(KanalRepo::class), $this->createMock(ProtokollRepo::class), 0);
		$dienst->verarbeitet($f, $this->kanal(1, 'at'), '2028-03-03');
		self::assertSame('2028-03-03', $f->letzteVerarbTag);
		self::assertSame('2033-03-03', $f->loeschenAb);
		$d = $this->atFall();
		$dienst->verarbeitet($d, $this->kanal(1, 'de'), '2028-03-03');
		self::assertSame('2031-06-15', $d->loeschenAb, 'DE: Löschdatum ab Abschluss bleibt');
	}

	public function testExportZaehltAlsUebermittlung(): void {
		$f = $this->atFall();
		$zugriff = $this->createMock(ZugriffDienst::class);
		$zugriff->method('fall')->willReturn($f);
		$zugriff->method('heute')->willReturn('2029-01-10');
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('finde')->willReturn($this->kanal(1, 'at'));
		$faelle = $this->createMock(FallRepo::class);
		$faelle->expects(self::once())->method('speichern')->with($f);
		$loeschen = $this->loeschDienst($faelle, $kanaele, $this->createMock(ProtokollRepo::class), 0);
		$d = new FallDienst($zugriff, $faelle, $kanaele, new ProfilDienst(), new FristDienst(), new LoeschRegel(), $loeschen,
			$this->createMock(AnhangSpeicher::class), $this->createMock(ProtokollDienst::class), $this->createMock(Benachrichtigung::class),
			$this->createMock(Plus::class), $this->createMock(ITimeFactory::class), $this->createMock(IUserManager::class), $this->createMock(SchluesselDienst::class),
			$this->createMock(AusschlussAntrag::class));
		$d->exportiert('anna', 5);
		self::assertSame('2029-01-10', $f->letzteVerarbTag);
		self::assertSame('2034-01-10', $f->loeschenAb);
	}

	public function testLoeschlaufZiehtLoeschdatumNachStattZuLoeschen(): void {
		$jetzt = gmmktime(12, 0, 0, 6, 20, 2031);
		$at = $this->atFall();
		$at->letzteVerarbTag = '2027-02-01';
		$de = $this->atFall(2);
		$de->id = 6;
		$de->nummer = 'MS-CCCC-DDDD';
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('loeschfaellig')->willReturn([$at, $de]);
		$faelle->expects(self::once())->method('speichern')->with($at);
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('finde')->willReturnCallback(fn (int $id) => $this->kanal($id, $id === 1 ? 'at' : 'de'));
		$kanaele->method('alle')->willReturn([]);
		$aus = $this->loeschDienst($faelle, $kanaele, $this->createMock(ProtokollRepo::class), $jetzt)->lauf();
		self::assertSame(['MS-CCCC-DDDD'], $aus, 'nur der DE-Fall wird gelöscht');
		self::assertSame('2032-02-01', $at->loeschenAb);
	}

	public function testFristenDeutschland(): void {
		$w = $this->werte('de');
		$f = new FristDienst();
		self::assertSame('2026-12-08', $f->bestaetigungFaellig('2026-12-01', $w), '7 Tage');
		// 3 Monate ab Bestätigung (HinSchG § 17 Abs. 2)
		self::assertSame('2027-03-03', $f->rueckmeldungFaellig('2026-12-01', '2026-12-03', $w));
		// ohne Bestätigung: 3 Monate ab Ablauf der 7-Tage-Frist
		self::assertSame('2027-03-08', $f->rueckmeldungFaellig('2026-12-01', null, $w));
	}

	public function testMonatsendeUndWerktage(): void {
		self::assertSame('2027-02-28', Tage::plusMonate('2026-11-30', 3));
		self::assertSame('2028-02-29', Tage::plusMonate('2027-11-30', 3));
		self::assertSame('2026-12-14', Tage::plusWerktage('2026-12-04', 6), 'Fr + 6 Werktage = Mo der übernächsten Woche');
		self::assertFalse(Tage::gueltig('2026-02-30'));
	}

	public function testAmpel(): void {
		$w = $this->werte('de');
		$f = new Fall();
		$f->eingangTag = '2026-12-01';
		$f->rueckmFaellig = '2027-03-08';
		$d = new FristDienst();
		self::assertSame('gruen', $d->ampel($f, $w, '2026-12-02')['ampel']);
		self::assertSame('gelb', $d->ampel($f, $w, '2026-12-07')['ampel'], '≤ 2 Tage vor der Bestätigungsfrist');
		self::assertSame('rot', $d->ampel($f, $w, '2026-12-09')['ampel'], 'Bestätigung überfällig');
		$f->bestaetigtTag = '2026-12-03';
		self::assertSame('rueckmeldung', $d->ampel($f, $w, '2026-12-09')['art']);
		$f->status = Fall::ABGESCHLOSSEN;
		self::assertSame('aus', $d->ampel($f, $w, '2026-12-09')['ampel']);
	}

	/** @return array<string, array{0: string, 1: array<string, ?string>, 2: bool, 3: ?string}> */
	public static function loeschFaelle(): array {
		$zu = ['eingang' => '2026-01-10', 'abschluss' => '2026-06-15', 'letzte' => '2026-09-01', 'rueckm' => '2026-04-01', 'untersuchung' => '2026-01-20'];
		return [
			'DE: 3 Jahre nach Abschluss' => ['de', $zu, false, '2029-06-15'],
			'DE: offen → noch kein Datum' => ['de', ['abschluss' => null] + $zu, false, null],
			'DE: außerhalb des Gesetzes 2 Monate' => ['de', $zu, true, '2026-08-15'],
			'PL: 3 Jahre nach Ende des Kalenderjahres' => ['pl', $zu, false, '2030-01-01'],
			'AT: 5 Jahre nach letzter Verarbeitung' => ['at', $zu, false, '2031-09-01'],
			'IT: 5 Jahre nach Ergebnismitteilung' => ['it', $zu, false, '2031-04-01'],
			'ES: 3 Monate ohne Untersuchung' => ['es', ['untersuchung' => null, 'abschluss' => null] + $zu, false, '2026-04-10'],
			'ES: mit Untersuchung, offen' => ['es', ['abschluss' => null] + $zu, false, null],
			'FR: 2 Jahre (frei)' => ['fr', $zu, false, '2028-06-15'],
		];
	}

	#[DataProvider('loeschFaelle')]
	public function testLoeschregeln(string $profil, array $t, bool $ausserhalb, ?string $erwartet): void {
		$f = new Fall();
		$f->eingangTag = (string)$t['eingang'];
		$f->abschlussTag = $t['abschluss'];
		$f->letzteVerarbTag = $t['letzte'];
		$f->rueckmTag = $t['rueckm'];
		$f->untersuchungTag = $t['untersuchung'];
		self::assertSame($erwartet, (new LoeschRegel())->loeschenAb($f, $this->werte($profil), $ausserhalb));
	}

	public function testLoeschsperre(): void {
		$f = new Fall();
		$f->loeschSperreBis = '2027-01-01';
		self::assertTrue((new LoeschRegel())->gesperrt($f, '2026-12-09'));
		self::assertFalse((new LoeschRegel())->gesperrt($f, '2027-01-02'));
	}

	public function testKryptoRundlaufUndManipulation(): void {
		$s = Krypto::neuerSchluessel();
		$c = Krypto::verschluesseln('geheim', $s);
		self::assertSame('geheim', Krypto::entschluesseln($c, $s));
		$roh = Krypto::unb64($c);
		$roh[30] = $roh[30] === 'a' ? 'b' : 'a';
		$this->expectException(\Throwable::class);
		Krypto::entschluesseln(Krypto::b64($roh), $s);
	}

	public function testHuelleUndCode(): void {
		$p = Krypto::schluesselpaar();
		$s = Krypto::neuerSchluessel();
		$h = Krypto::versiegeln($s, $p['pk']);
		self::assertTrue(Krypto::istHuelle($h));
		self::assertSame($s, Krypto::oeffnen($h, $p['sk']));
		$code = Krypto::neuerCode();
		self::assertTrue(Krypto::istCode(strtolower(Krypto::gruppiert($code))));
		self::assertSame(Krypto::ausCode($code)['auth_hash'], Krypto::ausCode(str_replace('0', 'O', Krypto::gruppiert($code)))['auth_hash']);
		self::assertSame('MS-ABCD-EFGH', Krypto::nummerNormalisieren(' ms abcd efgh '));
		self::assertSame('', Krypto::nummerNormalisieren('MS-ABC'));
	}

	public function testDateiStromMitMehrerenTeilen(): void {
		$s = Krypto::neuerSchluessel();
		$klar = random_bytes(1048576 * 2 + 77);
		$ein = fopen('php://memory', 'w+b');
		$aus = fopen('php://memory', 'w+b');
		$zurueck = fopen('php://memory', 'w+b');
		self::assertIsResource($ein);
		self::assertIsResource($aus);
		self::assertIsResource($zurueck);
		fwrite($ein, $klar);
		rewind($ein);
		Krypto::dateiVerschluesseln($ein, $aus, $s);
		rewind($aus);
		Krypto::dateiEntschluesseln($aus, $zurueck, $s);
		rewind($zurueck);
		self::assertSame($klar, stream_get_contents($zurueck));
	}

	public function testBereinigungJpegUndKaputt(): void {
		$tiff = "MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00\x00\x00\x00\x00\x00\x00";
		$exif = "Exif\x00\x00" . $tiff . 'GPS 51.05 Kamera Testmodell';
		$jpeg = "\xFF\xD8" . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . "\xFF\xFE\x00\x09geheim!" . "\xFF\xDA\x00\x02\x01\x02\xFF\xD9";
		$b = new Bereinigung();
		$e = $b->bereinigen($jpeg);
		self::assertSame(Bereinigung::BEREINIGT, $e['status']);
		self::assertStringNotContainsString('GPS', $e['daten']);
		self::assertStringNotContainsString('geheim', $e['daten']);
		self::assertStringContainsString('Exif', $e['daten'], 'Ausrichtung bleibt');
		$kaputt = $b->bereinigen("\xFF\xD8\xFF\xE1\x00\x10Exif");
		self::assertSame(Bereinigung::NICHT, $kaputt['status']);
	}

	public function testPostfachSperreNachZehnFehlversuchen(): void {
		$f = new Fall();
		$f->id = 3;
		$f->kanalId = 1;
		$f->nummer = 'MS-ABCD-EFGH';
		$f->melderAuth = Krypto::ausCode(Krypto::neuerCode())['auth_hash'];
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('findeNummer')->willReturn($f);
		// wie die Datenbank: atomar hochzählen, ab der Grenze sperren (Prüfung 2 Nr. 37)
		$faelle->method('fehlversuch')->willReturnCallback(function (int $id, int $jetzt, int $grenze, int $sperre) use ($f): void {
			if ($f->gesperrtBis <= $jetzt && ++$f->fehlversuche >= $grenze) {
				$f->fehlversuche = 0;
				$f->gesperrtBis = $jetzt + $sperre;
			}
		});
		$zeit = $this->createMock(ITimeFactory::class);
		$zeit->method('getTime')->willReturn(1796774400);
		$drossel = $this->createMock(DrosselDienst::class);
		$drossel->method('erreicht')->willReturn(false);
		$p = new PostfachDienst($faelle, $this->createMock(KanalRepo::class), $this->createMock(ProtokollRepo::class), $drossel,
			$this->createMock(Plus::class), $zeit, new Bereinigung(), $this->createMock(AnhangSpeicher::class), $this->createMock(Benachrichtigung::class),
			$this->createMock(LoeschDienst::class));
		$k = new Kanal();
		$k->id = 1;
		for ($i = 0; $i < PostfachDienst::FEHLVERSUCHE; $i++) {
			self::assertFalse($p->anmelden($k, $f->nummer, Krypto::neuerCode())['ok']);
		}
		self::assertSame(1796774400 + PostfachDienst::SPERRE, $f->gesperrtBis);
		// während der Sperre hilft auch der richtige Code nicht – ohne Hinweis darauf
		$richtig = Krypto::neuerCode();
		$f->melderAuth = Krypto::ausCode($richtig)['auth_hash'];
		self::assertSame(['ok' => false, 'grund' => 'falsch'], $p->anmelden($k, $f->nummer, $richtig));
	}

	public function testPostfachGleicheAntwortFuerUnbekannteNummer(): void {
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('findeNummer')->willReturn(null);
		$drossel = $this->createMock(DrosselDienst::class);
		$drossel->method('erreicht')->willReturn(false);
		$drossel->expects(self::once())->method('zaehlen');
		$p = new PostfachDienst($faelle, $this->createMock(KanalRepo::class), $this->createMock(ProtokollRepo::class), $drossel,
			$this->createMock(Plus::class), $this->createMock(ITimeFactory::class), new Bereinigung(), $this->createMock(AnhangSpeicher::class), $this->createMock(Benachrichtigung::class),
			$this->createMock(LoeschDienst::class));
		self::assertSame(['ok' => false, 'grund' => 'falsch'], $p->anmelden(new Kanal(), 'MS-ZZZZ-ZZZZ', Krypto::neuerCode()));
	}

	/** Regression: ICrypto::calculateHMAC liefert Binärdaten – im HTML-Feld wurde daraus eine leere Marke. */
	public function testFormularMarkeIstTextUndPrueftSich(): void {
		$crypto = $this->createMock(\OCP\Security\ICrypto::class);
		$crypto->method('calculateHMAC')->willReturnCallback(fn (string $m) => hash_hmac('sha512', $m, 'geheim', true));
		$zeit = $this->createMock(ITimeFactory::class);
		$jetzt = 1796774400;
		$zeit->method('getTime')->willReturnCallback(function () use (&$jetzt) {
			return $jetzt;
		});
		$r = new \ReflectionClass(\OCA\Meldestelle\Service\MeldungDienst::class);
		$d = $r->newInstanceWithoutConstructor();
		$r->getProperty('crypto')->setValue($d, $crypto);
		$r->getProperty('zeit')->setValue($d, $zeit);
		$k = new Kanal();
		$k->token = 'abcdefghijklmnopqrstuv';
		$marke = $d->formularMarke($k);
		self::assertMatchesRegularExpression('/^\d+\.[0-9a-f]{128}$/', $marke);
		self::assertSame($marke, htmlspecialchars($marke), 'unverändert im HTML');
		self::assertFalse($d->markeGueltig($k, $marke), 'zu schnell');
		$jetzt += 5;
		self::assertTrue($d->markeGueltig($k, $marke));
		$k->token = 'anderer_kanal_xxxxxxxx';
		self::assertFalse($d->markeGueltig($k, $marke));
	}

	public function testJedeVorlageHatDenHaftungshinweis(): void {
		$ordner = dirname(__DIR__, 3) . '/vorlagen';
		$dateien = glob($ordner . '/*/*/*.md') ?: [];
		self::assertCount(100, $dateien, '10 Fassungen × 10 Vorlagen');
		foreach (VorlagenDienst::NAMEN as $name) {
			self::assertFileExists($ordner . '/de/de/' . $name . '.md');
		}
		$r = new \ReflectionClass(VorlagenDienst::class);
		$quelle = (string)file_get_contents((string)$r->getFileName());
		self::assertStringContainsString('Not legal advice', $quelle);
		self::assertStringContainsString('Friedl & Friedl GbR accepts no liability', $quelle);
	}
}
