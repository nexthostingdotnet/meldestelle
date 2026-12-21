<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Tests\Unit\Sicherheit;

use OCA\Meldestelle\Db\Fall;
use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Db\Rolle;
use OCA\Meldestelle\Service\AnhangSpeicher;
use OCA\Meldestelle\Service\Benachrichtigung;
use OCA\Meldestelle\Service\Bereinigung;
use OCA\Meldestelle\Service\DrosselDienst;
use OCA\Meldestelle\Service\Krypto;
use OCA\Meldestelle\Service\MelderFehler;
use OCA\Meldestelle\Service\MeldungDienst;
use OCA\Meldestelle\Service\PostfachDienst;

/** Prüfrunde vom 21.12.2026: je Befund ein Test, der den Fehler nachstellt. */
class Pruefung7Test extends SicherheitTestCase {
	/** @var list<string> */
	private array $eintraege = [];

	/** Speicher wie Nextcloud: View::file_put_contents() schließt den übergebenen Stream selbst. */
	private function speicherWieNextcloud(): void {
		$speicher = $this->createMock(AnhangSpeicher::class);
		$speicher->method('schreiben')->willReturnCallback(function (int $kanal, int $fall, int $id, mixed $c): string {
			self::assertIsResource($c);
			fclose($c);
			return 'anhang/7/9/11.bin';
		});
		$this->teile[AnhangSpeicher::class] = $speicher;
		$this->teile[Bereinigung::class] = new Bereinigung();
	}

	private function faelle(Fall $f): FallRepo {
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('nummerFrei')->willReturn(true);
		$faelle->method('transaktion')->willReturnCallback(fn (callable $tun): mixed => $tun());
		$faelle->method('anlegen')->willReturnCallback(function (Fall $neu): Fall {
			$neu->id = 9;
			return $neu;
		});
		$faelle->method('eintragAnlegen')->willReturnCallback(function (int $id, string $typ): int {
			$this->eintraege[] = $typ;
			return 3;
		});
		$faelle->method('anhangAnlegen')->willReturn(11);
		$this->teile[FallRepo::class] = $faelle;
		return $faelle;
	}

	private function tmp(string $inhalt): string {
		$t = tempnam(sys_get_temp_dir(), 'ms7');
		self::assertIsString($t);
		file_put_contents($t, $inhalt);
		return $t;
	}

	/** @return array{kopf: string, meldung: string, h_fall: string, h_dialog: string, h_melder: string, melder_pk: string, melder_auth: string, ausweich: bool, gespraech: bool, mail: string} */
	private function jsEingabe(Kanal $k, string $schl): array {
		$pk = Krypto::unb64($k->pkKanal);
		$m = Krypto::schluesselpaar();
		return ['kopf' => Krypto::jsonVerschluesseln(['v' => 1], $schl), 'meldung' => Krypto::jsonVerschluesseln(['v' => 1, 'beschreibung' => 'x'], $schl),
			'h_fall' => Krypto::versiegeln($schl, $pk), 'h_dialog' => Krypto::versiegeln($schl, $pk), 'h_melder' => Krypto::versiegeln($schl, $m['pk']),
			'melder_pk' => Krypto::b64($m['pk']), 'melder_auth' => str_repeat('a', 64), 'ausweich' => false, 'gespraech' => false, 'mail' => ''];
	}

	// ---- 1: Jede Meldung mit Anhang scheiterte (Stream doppelt geschlossen) ----

	public function testMeldungMitAnhangTrotzGeschlossenemStream(): void {
		$k = $this->kanal();
		$this->kanalRepo($k, []);
		$this->faelle($this->fall());
		$this->speicherWieNextcloud();
		$schl = Krypto::neuerSchluessel();
		$c = (string)stream_get_contents(MeldungDienst::dateiStrom('Beleg', $schl));
		$erg = $this->baue(MeldungDienst::class)->mitJs($k, $this->jsEingabe($k, $schl), [
			['tmp' => $this->tmp($c), 'groesse' => strlen($c), 'meta' => Krypto::jsonVerschluesseln(['v' => 1], $schl)],
		]);
		self::assertStringStartsWith('MS-', $erg['nummer']);
	}

	public function testMeldungOhneJavascriptMitAnhang(): void {
		$k = $this->kanal();
		$k->einstellungen = ['typen' => ['text'], 'verzoegerung' => false];
		$this->kanalRepo($k, []);
		$this->faelle($this->fall());
		$this->speicherWieNextcloud();
		$erg = $this->baue(MeldungDienst::class)->ohneJs($k, ['kategorie' => '', 'beschreibung' => 'x', 'wann_wo' => '', 'beteiligte' => '', 'anonym' => true,
			'name' => '', 'kontakt' => '', 'ausweich' => false, 'gespraech' => false, 'mail' => ''], [['tmp' => $this->tmp('Beleg'), 'groesse' => 5]]);
		self::assertStringStartsWith('MS-', $erg['nummer']);
	}

	// ---- 2: Antwort im Postfach: Anhang fiel still weg, Nachricht blieb halb stehen ----

	private function postfachMitDialog(Kanal $k, Fall $f, string $sk): PostfachDienst {
		$this->plus = true;
		$faelle = $this->faelle($f);
		$pk = sodium_crypto_scalarmult_base($sk);
		$faelle->method('huellen')->willReturn([['id' => 1, 'fall_id' => $f->id, 'art' => 'dialog', 'gen' => 1, 'empf_typ' => 'melder', 'empf_id' => '', 'huelle' => Krypto::versiegeln(Krypto::neuerSchluessel(), $pk)]]);
		$this->kanalRepo($k, []);
		$this->speicherWieNextcloud();
		return $this->baue(PostfachDienst::class);
	}

	public function testAntwortMitAnhangUndEhrlicherZahl(): void {
		$k = $this->kanal();
		$k->einstellungen = ['typen' => ['text', 'pdf'], 'verzoegerung' => false];
		$f = $this->fall();
		$sk = Krypto::schluesselpaar()['sk'];
		$n = $this->postfachMitDialog($k, $f, $sk)->antworten($k, $f, $sk, 'Beleg anbei', [
			['tmp' => $this->tmp('Klartext'), 'groesse' => 8],
			['tmp' => $this->tmp('%PDF-1.7 x'), 'groesse' => 10],
		]);
		self::assertSame(1, $n, 'die PDF konnte der Server nicht bereinigen – das erfährt die Person');
		self::assertSame(['von_melder'], $this->eintraege);
	}

	public function testNichtErlaubterAnhangWirdGemeldetStattVerschluckt(): void {
		$k = $this->kanal();
		$k->einstellungen = ['typen' => ['text'], 'verzoegerung' => false];
		$f = $this->fall();
		$sk = Krypto::schluesselpaar()['sk'];
		$p = $this->postfachMitDialog($k, $f, $sk);
		$e = $this->fehler(fn () => $p->antworten($k, $f, $sk, 'Aufnahme anbei', [['tmp' => $this->tmp("\x00\x00\x00\x18ftypheic"), 'groesse' => 12]]));
		self::assertSame('anhang_typ', $e->kuerzel);
	}

	// ---- 3: Meldung an einen inzwischen gewechselten Kanalschlüssel war für immer unlesbar ----

	public function testFormularMitAltemSchluesselWirdErkannt(): void {
		$k = $this->kanal();
		$d = $this->baue(MeldungDienst::class);
		self::assertTrue($d->schluesselAktuell($k, $k->pkKanal, false));
		self::assertFalse($d->schluesselAktuell($k, Krypto::b64(Krypto::schluesselpaar()['pk']), false));
		self::assertFalse($d->schluesselAktuell($k, $k->pkKanal, true), 'Ausweichstelle hat einen eigenen Schlüssel');
	}

	public function testSchluesselwechselWaehrendDesSpeicherns(): void {
		$k = $this->kanal();
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('genGesperrt')->willReturn($k->gen + 1);
		$this->teile[KanalRepo::class] = $kanaele;
		$this->faelle($this->fall());
		$this->speicherWieNextcloud();
		$d = $this->baue(MeldungDienst::class);
		self::assertSame('schluessel', $this->fehler(fn () => $d->mitJs($k, $this->jsEingabe($k, Krypto::neuerSchluessel()), []))->kuerzel);
		self::assertSame([], $this->eintraege);
	}

	// ---- 4: 300 falsche Codes je Stunde sperrten alle Postfächer eines Kanals ----

	public function testRichtigerCodeGiltAuchBeiAktiverDrossel(): void {
		$code = Krypto::neuerCode();
		$f = $this->fall();
		$f->melderAuth = Krypto::ausCode($code)['auth_hash'];
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('findeNummer')->willReturn($f);
		$this->teile[FallRepo::class] = $faelle;
		$drossel = $this->createMock(DrosselDienst::class);
		$drossel->method('erreicht')->willReturn(true);
		$drossel->method('zaehlen')->willReturn(true);
		$this->teile[DrosselDienst::class] = $drossel;
		$p = $this->baue(PostfachDienst::class);
		self::assertSame(['ok' => false, 'grund' => 'drossel'], $p->anmelden($this->kanal(), $f->nummer, Krypto::neuerCode()));
		self::assertTrue($p->anmelden($this->kanal(), $f->nummer, $code)['ok']);
	}

	// ---- 5: Hinweise gingen nur an eine zuständige Person ohne Zugriff ----

	public function testZustaendigeOhneZugriffGebenAnAlleWeiter(): void {
		$k = $this->kanal();
		$this->glocke();
		$this->kanalRepo($k, [$this->rolle('anna', Rolle::BEARBEITER), $this->rolle('bert', Rolle::BEARBEITER)]);
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('ausgeschlossen')->willReturn(false);
		$this->teile[FallRepo::class] = $faelle;
		$b = $this->baue(Benachrichtigung::class);
		$f = $this->fall();
		$f->zustaendig = 'anna';
		self::assertSame(['anna'], $b->zustaendige($k, $f));
		$f->zustaendig = 'weg';
		self::assertSame(['anna', 'bert'], $b->zustaendige($k, $f), 'Rolle entzogen');
		$f->zustaendig = 'anna';
		$this->ohneKonto = ['anna'];
		self::assertSame(['anna', 'bert'], $b->zustaendige($k, $f), 'Konto gesperrt');
	}

	// ---- 6: Die Glocke zeigte die Sekunde des Zugriffs der meldenden Person ----

	public function testVomMelderAusgeloesteHinweiseNurAufDieStunde(): void {
		$k = $this->kanal();
		$this->glocke();
		$this->kanalRepo($k, [$this->rolle('anna', Rolle::BEARBEITER)]);
		$b = $this->baue(Benachrichtigung::class);
		$b->melderFehler('TypeError');
		$b->drossel($k);
		$b->neueMeldung($k, $this->fall());
		self::assertCount(3, $this->glockenZeiten);
		foreach ($this->glockenZeiten as $z) {
			self::assertSame(0, $z % 3600);
		}
	}

	public function testMelderFehlerNenntDieUrsache(): void {
		$drossel = $this->createMock(DrosselDienst::class);
		$drossel->method('zaehlenTag')->willReturn(false);
		$ben = $this->createMock(Benachrichtigung::class);
		$ben->expects(self::once())->method('melderFehler')->with('TypeError');
		(new MelderFehler($drossel, $ben))->melden(new \Exception('x', 0, new \TypeError('fclose()')));
	}

	// ---- 7: Versteckte Daten blieben trotz „bereinigt“ ----

	public function testJpegOhneAngehaengteBilderUndDaten(): void {
		$exif = "Exif\x00\x00GPS-GEHEIM";
		$app1 = "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif;
		$bild = "\xFF\xD8" . $app1 . "\xFF\xDA\x00\x02\x01\xFF\x00\x02\xFF\xD0\x03\xFF\xD9";
		$b = (new Bereinigung())->bereinigen($bild . $bild . 'Image_UTC_Data1797886737195');
		self::assertSame(Bereinigung::BEREINIGT, $b['status']);
		self::assertStringNotContainsString('GEHEIM', $b['daten']);
		self::assertStringNotContainsString('UTC_Data', $b['daten']);
		self::assertSame("\xFF\xD8\xFF\xDA\x00\x02\x01\xFF\x00\x02\xFF\xD0\x03\xFF\xD9", $b['daten']);
	}

	public function testJpegMitMehrerenScans(): void {
		$dht = "\xFF\xC4\x00\x03\x07";
		$bild = "\xFF\xD8\xFF\xDA\x00\x02\x01" . $dht . "\xFF\xFE\x00\x08geheim\xFF\xDA\x00\x02\x02\xFF\xD9";
		self::assertSame("\xFF\xD8\xFF\xDA\x00\x02\x01" . $dht . "\xFF\xDA\x00\x02\x02\xFF\xD9", (new Bereinigung())->bereinigen($bild)['daten']);
	}

	public function testPngOhneUnbekannteChunksUndBildprofil(): void {
		$chunk = fn (string $art, string $d): string => pack('N', strlen($d)) . $art . $d . 'crc!';
		$png = "\x89PNG\r\n\x1A\n" . $chunk('IHDR', str_repeat('x', 13)) . $chunk('iCCP', 'Monitor von Max') . $chunk('caBX', 'Kamera GEHEIM') . $chunk('IDAT', 'bild') . $chunk('IEND', '');
		$b = (new Bereinigung())->bereinigen($png)['daten'];
		self::assertStringNotContainsString('Max', $b);
		self::assertStringNotContainsString('GEHEIM', $b);
		self::assertStringContainsString('IDATbild', $b);
	}

	public function testOfficeOhneFotoExifKontenUndPfade(): void {
		$exif = "Exif\x00\x00GPS-GEHEIM";
		$foto = "\xFF\xD8\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . "\xFF\xDA\x00\x02\x01\xFF\xD9";
		$t = $this->tmp('');
		$z = new \ZipArchive();
		$z->open($t, \ZipArchive::OVERWRITE);
		$z->addFromString('[Content_Types].xml', '<Types/>');
		$z->addFromString('word/document.xml', '<w:document/>');
		$z->addFromString('word/media/image1.jpeg', $foto);
		$z->addFromString('word/people.xml', '<w15:person w15:author="Max Muster"><w15:presenceInfo w15:providerId="AD" w15:userId="S::max@firma.de::1"/></w15:person>');
		$z->addFromString('word/_rels/settings.xml.rels', '<Relationship Id="rId1" Type="http://x/attachedTemplate" Target="file:///C:/Users/max/Vorlage.dotm" TargetMode="External"/>');
		$z->addFromString('xl/workbook.xml', '<x15ac:absPath url="C:\Users\max\Desktop\" xmlns:x15ac="x"/>');
		$z->addFromString('xl/persons/person.xml', '<person displayName="Max Muster" id="{1}" userId="max@firma.de" providerId="AD"/>');
		$z->close();
		$b = (new Bereinigung())->bereinigen((string)file_get_contents($t));
		unlink($t);
		self::assertSame(Bereinigung::TEILWEISE, $b['status']);
		$aus = $this->tmp($b['daten']);
		$z->open($aus);
		$alles = '';
		for ($i = 0; $i < $z->numFiles; $i++) {
			$alles .= (string)$z->getFromIndex($i);
			$st = $z->statIndex($i);
			self::assertIsArray($st);
			self::assertLessThan(strtotime('1981-01-01'), $st['mtime'], 'keine Zeit des Speicherns oder Meldens');
		}
		$z->close();
		unlink($aus);
		foreach (['GEHEIM', 'Muster', 'max@firma', 'Users'] as $spur) {
			self::assertStringNotContainsString($spur, $alles);
		}
		self::assertStringContainsString('"rId1"', $alles);
	}

	// ---- Debug-Modus schreibt Anfragen der Meldeseite mit IP ins Log ----

	public function testCheckWarntVorDebugModus(): void {
		foreach ([true, false] as $debug) {
			$config = $this->createMock(\OCP\IConfig::class);
			$config->method('getSystemValueInt')->willReturn(2);
			$config->method('getSystemValueBool')->willReturn($debug);
			$config->method('getSystemValue')->willReturn('');
			$this->teile[\OCP\IConfig::class] = $config;
			$punkt = $this->baue(\OCA\Meldestelle\Service\CheckDienst::class)->ergebnis()[0];
			self::assertSame('loglevel', $punkt['punkt']);
			self::assertSame($debug ? 'warnung' : 'ok', $punkt['stufe']);
			self::assertSame($debug ? '2, debug' : '2', $punkt['wert'] ?? null);
		}
	}

	// ---- 8: Grenzen von PHP ----

	public function testNullMegabyteHeisstKeineAnhaenge(): void {
		$k = $this->kanal();
		$k->einstellungen['anhang_max_mb'] = 0;
		self::assertSame('anhang_anzahl', MeldungDienst::dateienFehler($k, [500], false));
		self::assertNull(MeldungDienst::dateienFehler($k, [], false));
	}

	public function testAnhangGrenzeFolgtPhp(): void {
		$k = $this->kanal();
		self::assertSame(2, MeldungDienst::anhangMaxMb($k, '2M', '8M'));
		self::assertSame(10, MeldungDienst::anhangMaxMb($k, '512M', '0'));
		self::assertSame(1, MeldungDienst::anhangMaxMb($k, '512K', '8M'));
		self::assertSame(8, MeldungDienst::anhangSummeMb($k, '8M'));
		self::assertSame(50, MeldungDienst::anhangSummeMb($k, '0'));
	}
}
