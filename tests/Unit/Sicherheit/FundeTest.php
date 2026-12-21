<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Tests\Unit\Sicherheit;

use OCA\Meldestelle\Controller\MelderController;
use OCA\Meldestelle\Db\Fall;
use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Db\Rolle;
use OCA\Meldestelle\Db\SchluesselRepo;
use OCA\Meldestelle\Lizenz\Lizenz;
use OCA\Meldestelle\Plus\Plus;
use OCA\Meldestelle\Service\AnhangSpeicher;
use OCA\Meldestelle\Service\Benachrichtigung;
use OCA\Meldestelle\Service\Bereinigung;
use OCA\Meldestelle\Service\BerichtDienst;
use OCA\Meldestelle\Service\Fehler;
use OCA\Meldestelle\Service\KanalDienst;
use OCA\Meldestelle\Service\Krypto;
use OCA\Meldestelle\Service\MeldungDienst;
use OCA\Meldestelle\Service\PostfachDienst;
use OCA\Meldestelle\Service\ProfilDienst;
use OCA\Meldestelle\Service\ProtokollDienst;
use OCA\Meldestelle\Service\SchluesselDienst;
use OCA\Meldestelle\Service\ZugriffDienst;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;

/** Behobene Funde der Sicherheitsprüfung AP 21 (docs/sicherheit-meldestelle.md): H1–H3, M1–M5, N1, N4, N9, N12. */
class FundeTest extends TestCase {
	private const JETZT = 1796778123; // 2026-12-09, 01:02:03 UTC

	/** @var array<string, object> */
	private array $teile = [];

	protected function setUp(): void {
		$this->teile = [];
		$zeit = $this->createMock(ITimeFactory::class);
		$zeit->method('getTime')->willReturnCallback(fn () => $this->jetzt);
		$this->teile[ITimeFactory::class] = $zeit;
		$lizenz = $this->createMock(Lizenz::class);
		$lizenz->method('hat')->willReturn(false);
		$this->teile[Plus::class] = new Plus($lizenz);
		$this->teile[ProfilDienst::class] = new ProfilDienst();
	}

	private int $jetzt = self::JETZT;
	/** @var list<string> */
	private array $gespeichert = [];
	/** @var list<Fall> */
	private array $angelegt = [];
	/** @var list<string> */
	private array $gesendet = [];
	/** @var array<string, mixed> */
	private array $werte = [];

	/**
	 * Echte Klasse mit Attrappen bzw. vorbereiteten Teilen für alle Abhängigkeiten.
	 *
	 * @template T of object
	 * @param class-string<T> $klasse
	 * @return T
	 */
	private function baue(string $klasse): object {
		$r = new \ReflectionClass($klasse);
		$args = [];
		foreach ($r->getConstructor()?->getParameters() ?? [] as $p) {
			$typ = $p->getType();
			self::assertInstanceOf(\ReflectionNamedType::class, $typ);
			/** @var class-string $name */
			$name = $typ->getName();
			$args[] = $this->teile[$name] ??= $this->createMock($name);
		}
		return $r->newInstanceArgs($args);
	}

	private function kanal(string $ort = Kanal::ORT_SERVER): Kanal {
		$k = new Kanal();
		$k->id = 7;
		$k->name = 'Kanal';
		$k->profil = 'de';
		$k->schluesselOrt = $ort;
		$k->pkKanal = Krypto::b64(Krypto::schluesselpaar()['pk']);
		$k->einstellungen = ['typen' => ['jpeg', 'png', 'pdf', 'text'], 'verzoegerung' => false];
		return $k;
	}

	private function rolle(string $uid, string $rolle, string $status = Rolle::AKTIV): Rolle {
		$r = new Rolle();
		$r->kanalId = 7;
		$r->userId = $uid;
		$r->rolle = $rolle;
		$r->status = $status;
		return $r;
	}

	private function fall(int $id, bool $ausweich = false): Fall {
		$f = new Fall();
		$f->id = $id;
		$f->kanalId = 7;
		$f->nummer = 'MS-AAAA-000' . $id;
		$f->ausweich = $ausweich;
		return $f;
	}

	// ---- H3: Ausschluss ----

	public function testH3FallHuellenNurFuerNutzerDieAlleFaelleSehen(): void {
		$k = $this->kanal(Kanal::ORT_BEARBEITER);
		$zugriff = $this->createMock(ZugriffDienst::class);
		$zugriff->method('kanal')->willReturn($k);
		$zugriff->method('sichtbareFaelle')->willReturn([$this->fall(1)]);
		$this->teile[ZugriffDienst::class] = $zugriff;
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('vonKanal')->willReturn([$this->fall(1), $this->fall(2)]);
		$faelle->expects(self::never())->method('huellenVonKanal');
		$this->teile[FallRepo::class] = $faelle;
		$d = $this->baue(SchluesselDienst::class);
		try {
			$d->fallHuellen('anna', 7, 'kanal');
			self::fail('ausgeschlossen von Fall 2');
		} catch (Fehler $e) {
			self::assertSame(403, $e->status);
			self::assertSame('ausschluss', $e->kuerzel);
		}
		try {
			$d->neuerSchluessel('anna', 7, 'kanal', ['wert' => 'x', 'marke' => 'y', 'ablauf' => self::JETZT + 60], Krypto::b64(Krypto::schluesselpaar()['pk']), [], null, null, []);
			self::fail('Schlüsselwechsel nur durch andere');
		} catch (Fehler $e) {
			self::assertContains($e->kuerzel, ['ausschluss', 'beweis']);
		}
	}

	public function testH3RegisterUndProtokollNurSichtbareFaelle(): void {
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('vonKanal')->willReturn([$this->fall(1), $this->fall(2)]);
		$this->teile[FallRepo::class] = $faelle;
		$d = $this->baue(BerichtDienst::class);
		self::assertSame(['MS-AAAA-0002' => true], $d->verborgeneNummern($this->kanal(), [$this->fall(1)]));
		self::assertSame([], $d->verborgeneNummern($this->kanal(), [$this->fall(1), $this->fall(2)]));
	}

	// ---- H1: Freischalten ohne gespeicherten Prüfwert ----

	public function testH1WartendeOhnePruefwertVomServer(): void {
		$k = $this->kanal(Kanal::ORT_BEARBEITER);
		$zugriff = $this->createMock(ZugriffDienst::class);
		$zugriff->method('kanal')->willReturn($k);
		$this->teile[ZugriffDienst::class] = $zugriff;
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('rollenVonKanal')->willReturn([$this->rolle('bert', Rolle::BEARBEITER, Rolle::WARTET)]);
		$this->teile[KanalRepo::class] = $kanaele;
		$repo = $this->createMock(SchluesselRepo::class);
		$repo->method('nutzer')->willReturn(['pk' => 'PK-BERT', 'pruefwert' => 'gespeichert']);
		$this->teile[SchluesselRepo::class] = $repo;
		$w = $this->baue(SchluesselDienst::class)->wartende('anna', 7, 'kanal');
		self::assertSame([['user_id' => 'bert', 'rolle' => Rolle::BEARBEITER, 'pk' => 'PK-BERT']], $w);
	}

	// ---- M3: Ausweichstelle im Ende-zu-Ende-Kanal ----

	public function testM3AusweichRolleImE2eKanalOhneServerSchluessel(): void {
		$k = $this->kanal(Kanal::ORT_BEARBEITER);
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('finde')->willReturn($k);
		$kanaele->method('rollenVonKanal')->willReturn([$this->rolle('anna', Rolle::BEARBEITER)]);
		$kanaele->expects(self::never())->method('speichern');
		$kanaele->method('rolleAnlegen')->willReturnArgument(0);
		$this->teile[KanalRepo::class] = $kanaele;
		$this->mitPlus();
		$um = $this->createMock(IUserManager::class);
		$um->method('get')->willReturn($this->createMock(IUser::class));
		$this->teile[IUserManager::class] = $um;
		$prot = $this->createMock(ProtokollDienst::class);
		$aktionen = [];
		$prot->method('schreiben')->willReturnCallback(function (int $kanal, ?int $fall, ?string $wer, string $aktion) use (&$aktionen): void {
			$aktionen[] = $aktion;
		});
		$this->teile[ProtokollDienst::class] = $prot;
		$ben = $this->createMock(Benachrichtigung::class);
		$ben->expects(self::once())->method('ausweichNeu')->with($k);
		$this->teile[Benachrichtigung::class] = $ben;

		$r = $this->baue(KanalDienst::class)->rolleHinzu(7, 'admin', Rolle::AUSWEICH, null, null, 'admin');
		self::assertSame(Rolle::WARTET, $r->status, 'wartet, bis die Ausweichstelle ihren Schlüssel im Browser erzeugt');
		self::assertNull($k->pkAusweich);
		self::assertNull($k->skServerAw);
		self::assertSame(['rolle', 'ausweich'], $aktionen);
	}

	public function testM3AusweichRolleImServerKanalWieBisher(): void {
		$k = $this->kanal();
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('finde')->willReturn($k);
		$kanaele->method('rollenVonKanal')->willReturn([$this->rolle('anna', Rolle::BEARBEITER)]);
		$kanaele->method('rolleAnlegen')->willReturnArgument(0);
		$this->teile[KanalRepo::class] = $kanaele;
		$this->mitPlus();
		$um = $this->createMock(IUserManager::class);
		$um->method('get')->willReturn($this->createMock(IUser::class));
		$this->teile[IUserManager::class] = $um;
		$ben = $this->createMock(Benachrichtigung::class);
		$ben->expects(self::once())->method('ausweichNeu');
		$this->teile[Benachrichtigung::class] = $ben;
		$r = $this->baue(KanalDienst::class)->rolleHinzu(7, 'bert', Rolle::AUSWEICH, null, null, 'admin');
		self::assertSame(Rolle::AKTIV, $r->status);
		self::assertTrue(Krypto::istPk((string)$k->pkAusweich));
		self::assertSame(Kanal::ORT_SERVER, $k->ortAw);
	}

	public function testM3AusweichSchluesselAusDemBrowser(): void {
		$k = $this->kanal(Kanal::ORT_BEARBEITER);
		$bert = $this->rolle('bert', Rolle::AUSWEICH, Rolle::WARTET);
		$zugriff = $this->createMock(ZugriffDienst::class);
		$zugriff->method('alleRollen')->willReturn([$bert]);
		$zugriff->method('heute')->willReturn('2026-12-09');
		$this->teile[ZugriffDienst::class] = $zugriff;
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('finde')->willReturn($k);
		$kanaele->method('rollenVonKanal')->willReturn([$bert]);
		$this->teile[KanalRepo::class] = $kanaele;
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('transaktion')->willReturnCallback(fn (callable $f) => $f());
		$this->teile[FallRepo::class] = $faelle;
		$repo = $this->createMock(SchluesselRepo::class);
		$repo->method('nutzer')->willReturn(['pk' => 'x']);
		$gesetzt = [];
		$repo->method('kanalHuelleSetzen')->willReturnCallback(function (int $kanal, string $zweck, int $gen, string $typ, string $uid) use (&$gesetzt): void {
			$gesetzt[] = "$zweck/$gen/$typ/$uid";
		});
		$this->teile[SchluesselRepo::class] = $repo;
		$prot = $this->createMock(ProtokollDienst::class);
		$prot->expects(self::once())->method('schreiben')->with(7, null, 'bert', 'ausweich_schluessel');
		$this->teile[ProtokollDienst::class] = $prot;
		$ben = $this->createMock(Benachrichtigung::class);
		$ben->expects(self::once())->method('ausweichNeu')->with($k, true);
		$this->teile[Benachrichtigung::class] = $ben;

		$paar = Krypto::schluesselpaar();
		$nf = Krypto::schluesselpaar();
		$d = $this->baue(SchluesselDienst::class);
		$d->ausweichEinrichten('bert', 7, Krypto::b64($paar['pk']), Krypto::versiegeln($paar['sk'], $paar['pk']), Krypto::b64($nf['pk']), Krypto::versiegeln($paar['sk'], $nf['pk']));
		self::assertSame(Krypto::b64($paar['pk']), $k->pkAusweich);
		self::assertSame(Kanal::ORT_BEARBEITER, $k->ortAw);
		self::assertNull($k->skServerAw, 'kein privater Schlüssel auf dem Server');
		self::assertSame(Krypto::b64($nf['pk']), $k->pkNotfallAw);
		self::assertSame(['ausweich/1/nutzer/bert', 'ausweich/1/notfall/'], $gesetzt);
		self::assertSame(Rolle::AKTIV, $bert->status);

		// zweites Mal: schon vorhanden
		try {
			$d->ausweichEinrichten('bert', 7, Krypto::b64($paar['pk']), Krypto::versiegeln('x', $paar['pk']), Krypto::b64($nf['pk']), Krypto::versiegeln('x', $nf['pk']));
			self::fail();
		} catch (Fehler $e) {
			self::assertSame('vorhanden', $e->kuerzel);
		}
	}

	public function testM3AusweichSchluesselNurMitAusweichRolleUndNurE2e(): void {
		$k = $this->kanal();
		$zugriff = $this->createMock(ZugriffDienst::class);
		$zugriff->method('alleRollen')->willReturn([$this->rolle('bert', Rolle::BEARBEITER)]);
		$zugriff->method('heute')->willReturn('2026-12-09');
		$this->teile[ZugriffDienst::class] = $zugriff;
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('finde')->willReturn($k);
		$this->teile[KanalRepo::class] = $kanaele;
		$p = Krypto::schluesselpaar();
		$pk = Krypto::b64($p['pk']);
		$h = Krypto::versiegeln('x', $p['pk']);
		try {
			$this->baue(SchluesselDienst::class)->ausweichEinrichten('bert', 7, $pk, $h, $pk, $h);
			self::fail();
		} catch (Fehler $e) {
			self::assertSame(404, $e->status);
		}
	}

	// ---- M4 und M5: Eingang ----

	public function testM4AusweichWegOhnePlusSolangeSchluesselUndRolle(): void {
		$k = $this->kanal();
		$k->pkAusweich = Krypto::b64(Krypto::schluesselpaar()['pk']);
		$rollen = [$this->rolle('bert', Rolle::AUSWEICH)];
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('rollenVonKanal')->willReturnCallback(function () use (&$rollen) {
			return $rollen;
		});
		$this->teile[KanalRepo::class] = $kanaele;
		$d = $this->baue(MeldungDienst::class);
		self::assertTrue($d->ausweichMoeglich($k), 'ohne Plus');
		$rollen = [$this->rolle('bert', Rolle::AUSWEICH, Rolle::WARTET)];
		self::assertFalse($d->ausweichMoeglich($k), 'Ausweichstelle noch ohne Schlüssel');
		$rollen = [$this->rolle('bert', Rolle::AUSWEICH)];
		$k->pkAusweich = null;
		self::assertFalse($d->ausweichMoeglich($k));
	}

	public function testM5GrenzenFuerAnhaenge(): void {
		$k = $this->kanal();
		$k->einstellungen = ['anhang_anzahl' => 20, 'anhang_max_mb' => 100];
		$mb = 1048576;
		self::assertSame(100 * $mb, MeldungDienst::summeGrenze($k));
		self::assertSame('anhang_summe', MeldungDienst::dateienFehler($k, [60 * $mb, 60 * $mb], false));
		self::assertNull(MeldungDienst::dateienFehler($k, [60 * $mb, 30 * $mb], false));
		self::assertSame('anhang_groesse', MeldungDienst::dateienFehler($k, [60 * $mb], true, '128M'), 'Klartext höchstens memory_limit/4');
		self::assertNull(MeldungDienst::dateienFehler($k, [20 * $mb], true, '128M'));
		$k->einstellungen = ['anhang_anzahl' => 2, 'anhang_max_mb' => 10];
		self::assertSame(20 * $mb, MeldungDienst::summeGrenze($k));
		self::assertSame('anhang_anzahl', MeldungDienst::dateienFehler($k, [1, 1, 1], false));
		self::assertSame('anhang_groesse', MeldungDienst::dateienFehler($k, [12 * $mb], false));

		self::assertSame(PHP_INT_MAX, MeldungDienst::klartextGrenze('-1'));
		self::assertSame(128 * $mb, MeldungDienst::klartextGrenze('512M'));
		self::assertSame(256 * $mb, MeldungDienst::klartextGrenze('1G'));
		self::assertSame(65536, MeldungDienst::klartextGrenze('262144'));
	}

	public function testM5DateiStromGleichesFormatOhneKopie(): void {
		$schl = Krypto::neuerSchluessel();
		foreach ([0, 1, Krypto::TEIL, Krypto::TEIL + 5, 2 * Krypto::TEIL + 1] as $n) {
			$klar = $n === 0 ? '' : random_bytes($n);
			$c = MeldungDienst::dateiStrom($klar, $schl);
			$chiffrat = (string)stream_get_contents($c);
			fclose($c);
			$ein = fopen('php://memory', 'w+b');
			$alt = fopen('php://memory', 'w+b');
			self::assertIsResource($ein);
			self::assertIsResource($alt);
			fwrite($ein, $klar);
			rewind($ein);
			Krypto::dateiVerschluesseln($ein, $alt, $schl);
			self::assertSame(ftell($alt), strlen($chiffrat), 'gleiche Teilung wie dateiVerschluesseln, n=' . $n);
			$zurueck = fopen('php://memory', 'w+b');
			$quelle = fopen('php://memory', 'w+b');
			self::assertIsResource($zurueck);
			self::assertIsResource($quelle);
			fwrite($quelle, $chiffrat);
			rewind($quelle);
			Krypto::dateiEntschluesseln($quelle, $zurueck, $schl);
			rewind($zurueck);
			self::assertSame($klar, stream_get_contents($zurueck), 'n=' . $n);
		}
	}

	private function eingang(Kanal $k): MeldungDienst {
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('rollenVonKanal')->willReturn([]);
		$kanaele->method('genGesperrt')->willReturn($k->gen);
		$this->teile[KanalRepo::class] = $kanaele;
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('nummerFrei')->willReturn(true);
		$faelle->method('transaktion')->willReturnCallback(fn (callable $f) => $f());

		$faelle->method('anlegen')->willReturnCallback(function (Fall $f) : Fall {
			$f->id = 9;
			$this->angelegt[] = $f;
			return $f;
		});
		$faelle->method('eintragAnlegen')->willReturn(3);
		$faelle->method('anhangAnlegen')->willReturn(11);
		$this->teile[FallRepo::class] = $faelle;

		$speicher = $this->createMock(AnhangSpeicher::class);
		$speicher->method('schreiben')->willReturnCallback(function (int $kanal, int $fall, int $id, mixed $c) : string {
			self::assertIsResource($c, 'als Stream, nicht als String');
			$this->gespeichert[] = (string)stream_get_contents($c);
			return 'anhang/7/9/11.bin';
		});
		$this->teile[AnhangSpeicher::class] = $speicher;
		$this->teile[Bereinigung::class] = new Bereinigung();
		return $this->baue(MeldungDienst::class);
	}

	/** @return array{kopf: string, meldung: string, h_fall: string, h_dialog: string, h_melder: string, melder_pk: string, melder_auth: string, ausweich: bool, gespraech: bool, mail: string} */
	private function jsEingabe(Kanal $k, string $schl): array {
		$pk = Krypto::unb64($k->pkKanal);
		$m = Krypto::schluesselpaar();
		return ['kopf' => Krypto::jsonVerschluesseln(['v' => 1], $schl), 'meldung' => Krypto::jsonVerschluesseln(['v' => 1, 'beschreibung' => 'x'], $schl),
			'h_fall' => Krypto::versiegeln($schl, $pk), 'h_dialog' => Krypto::versiegeln($schl, $pk), 'h_melder' => Krypto::versiegeln($schl, $m['pk']),
			'melder_pk' => Krypto::b64($m['pk']), 'melder_auth' => str_repeat('a', 64), 'ausweich' => false, 'gespraech' => false, 'mail' => ''];
	}

	private function tmp(string $inhalt): string {
		$t = tempnam(sys_get_temp_dir(), 'mst');
		self::assertIsString($t);
		file_put_contents($t, $inhalt);
		return $t;
	}

	public function testM1UndM5EingangMitJsStreamtUndRundetZeit(): void {
		$k = $this->kanal();
		$d = $this->eingang($k);
		$schl = Krypto::neuerSchluessel();
		$c = MeldungDienst::dateiStrom(random_bytes(3000), $schl);
		$chiffrat = (string)stream_get_contents($c);
		fclose($c);
		$tmp = $this->tmp($chiffrat);
		$erg = $d->mitJs($k, $this->jsEingabe($k, $schl), [['tmp' => $tmp, 'groesse' => strlen($chiffrat), 'meta' => Krypto::jsonVerschluesseln(['v' => 1], $schl)]]);
		self::assertSame([$chiffrat], $this->gespeichert);
		self::assertFileDoesNotExist($tmp);
		self::assertCount(1, $this->angelegt);
		self::assertSame(0, $this->angelegt[0]->updatedAt % 3600, 'updated_at nur volle Stunde (M1)');
		self::assertSame(self::JETZT - self::JETZT % 3600, $this->angelegt[0]->updatedAt);
		self::assertNotSame('', $erg['nummer']);
	}

	public function testM5FehlerhafterAnhangRolltZurueckUndLoeschtDateien(): void {
		$k = $this->kanal();
		$d = $this->eingang($k);
		$speicher = $this->teile[AnhangSpeicher::class];
		self::assertInstanceOf(AnhangSpeicher::class, $speicher);
		$speicher->expects(self::once())->method('fallLoeschen')->with(7, 9);
		$this->teile[Benachrichtigung::class] ??= $this->createMock(Benachrichtigung::class);
		$schl = Krypto::neuerSchluessel();
		$gut = MeldungDienst::dateiStrom('gut', $schl);
		$gutC = (string)stream_get_contents($gut);
		fclose($gut);
		$t1 = $this->tmp($gutC);
		$t2 = $this->tmp("\x02" . str_repeat('x', 80));
		try {
			$d->mitJs($k, $this->jsEingabe($k, $schl), [
				['tmp' => $t1, 'groesse' => strlen($gutC), 'meta' => Krypto::jsonVerschluesseln(['v' => 1], $schl)],
				['tmp' => $t2, 'groesse' => 81, 'meta' => Krypto::jsonVerschluesseln(['v' => 1], $schl)],
			]);
			self::fail();
		} catch (Fehler $e) {
			self::assertSame('anhang', $e->kuerzel);
		}
		self::assertFileDoesNotExist($t1);
		self::assertFileDoesNotExist($t2);
	}

	public function testM5SummeWirdVorDemLesenGeprueft(): void {
		$k = $this->kanal();
		$k->einstellungen['anhang_anzahl'] = 2;
		$k->einstellungen['anhang_max_mb'] = 1;
		$d = $this->eingang($k);
		$schl = Krypto::neuerSchluessel();
		$t1 = $this->tmp('a');
		$t2 = $this->tmp('b');
		try {
			$d->mitJs($k, $this->jsEingabe($k, $schl), [
				['tmp' => $t1, 'groesse' => 1990000, 'meta' => Krypto::jsonVerschluesseln(['v' => 1], $schl)],
				['tmp' => $t2, 'groesse' => 1990000, 'meta' => Krypto::jsonVerschluesseln(['v' => 1], $schl)],
			]);
			self::fail();
		} catch (Fehler $e) {
			self::assertSame('anhang_summe', $e->kuerzel);
		}
		self::assertFileDoesNotExist($t1);
		self::assertFileDoesNotExist($t2);
	}

	public function testM5OhneJsBereinigtUndSpeichertEinzeln(): void {
		$k = $this->kanal();
		$d = $this->eingang($k);
		$t1 = $this->tmp("Erste Datei\n");
		$t2 = $this->tmp("Zweite Datei\n");
		$erg = $d->ohneJs($k, ['kategorie' => '', 'beschreibung' => 'Etwas', 'wann_wo' => '', 'beteiligte' => '', 'anonym' => true, 'name' => '', 'kontakt' => '',
			'ausweich' => false, 'gespraech' => false, 'mail' => ''], [['tmp' => $t1, 'groesse' => 12], ['tmp' => $t2, 'groesse' => 13]]);
		self::assertCount(2, $this->gespeichert);
		self::assertSame(0, $erg['nicht_bereinigt']);
		self::assertFileDoesNotExist($t1);
		self::assertFileDoesNotExist($t2);
		foreach ($this->gespeichert as $c) {
			self::assertStringStartsWith(Krypto::VERSION, $c);
			self::assertStringNotContainsString('Datei', $c);
		}
	}

	public function testM5OhneJsFalscherTypVernichtetAlles(): void {
		$k = $this->kanal();
		$d = $this->eingang($k);
		$t1 = $this->tmp("Text\n");
		$t2 = $this->tmp("\x00\x01\x02binär");
		try {
			$d->ohneJs($k, ['kategorie' => '', 'beschreibung' => 'Etwas', 'wann_wo' => '', 'beteiligte' => '', 'anonym' => true, 'name' => '', 'kontakt' => '',
				'ausweich' => false, 'gespraech' => false, 'mail' => ''], [['tmp' => $t1, 'groesse' => 5], ['tmp' => $t2, 'groesse' => 10]]);
			self::fail();
		} catch (Fehler $e) {
			self::assertSame('anhang_typ', $e->kuerzel);
		}
		self::assertFileDoesNotExist($t1);
		self::assertFileDoesNotExist($t2);
	}

	public function testM5ZipBombeWirdNichtEntpackt(): void {
		if (!class_exists(\ZipArchive::class)) {
			self::markTestSkipped('ext-zip fehlt');
		}
		$t = tempnam(sys_get_temp_dir(), 'msz');
		self::assertIsString($t);
		$z = new \ZipArchive();
		self::assertTrue($z->open($t, \ZipArchive::OVERWRITE));
		$z->addFromString('[Content_Types].xml', '<Types/>');
		$z->addFromString('word/document.xml', '<w:document/>');
		$z->addFromString('word/comments.xml', '<w:comment w:author="Max Mustermann"/>');
		$z->addFromString('word/gross.xml', '<x author="Geheim">' . str_repeat('a', Bereinigung::ZIP_TEIL_MAX + 10) . '</x>');
		$z->close();
		$daten = (string)file_get_contents($t);
		MeldungDienst::tmpVernichten($t);
		self::assertLessThan(1048576, strlen($daten), 'klein gepackt, groß entpackt');
		$b = (new Bereinigung())->bereinigen($daten);
		self::assertSame(Bereinigung::TEILWEISE, $b['status']);
		self::assertSame('docx', $b['endung']);
		$neu = tempnam(sys_get_temp_dir(), 'msz');
		self::assertIsString($neu);
		file_put_contents($neu, $b['daten']);
		$z = new \ZipArchive();
		self::assertTrue($z->open($neu));
		self::assertStringNotContainsString('Mustermann', (string)$z->getFromName('word/comments.xml'));
		$z->close();
		MeldungDienst::tmpVernichten($neu);
	}

	// ---- M1: Melder-Nachricht ----

	private function benachrichtigung(Kanal $k, Fall $f): Benachrichtigung {

		$app = $this->createMock(IAppConfig::class);
		$app->method('getValueArray')->willReturnCallback(function (string $a, string $s) : array {
			$v = $this->werte[$s] ?? [];
			return is_array($v) ? $v : [];
		});
		$app->method('setValueArray')->willReturnCallback(function (string $a, string $s, array $v) : bool {
			$this->werte[$s] = $v;
			return true;
		});
		$this->teile[IAppConfig::class] = $app;

		$n = $this->createMock(INotification::class);
		foreach (['setApp', 'setDateTime', 'setObject', 'setSubject'] as $m) {
			$n->method($m)->willReturnSelf();
		}
		$n->method('setUser')->willReturnCallback(function (string $u) use ($n): INotification {
			$this->gesendet[] = $u;
			return $n;
		});
		$man = $this->createMock(IManager::class);
		$man->method('createNotification')->willReturn($n);
		$this->teile[IManager::class] = $man;
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('finde')->willReturn($k);
		$kanaele->method('rollenVonKanal')->willReturn([$this->rolle('anna', Rolle::BEARBEITER), $this->rolle('bert', Rolle::AUSWEICH)]);
		$this->teile[KanalRepo::class] = $kanaele;
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('finde')->willReturn($f);
		$this->teile[FallRepo::class] = $faelle;
		return $this->baue(Benachrichtigung::class);
	}

	public function testM1MelderNachrichtVerzoegertUndGebuendelt(): void {
		$k = $this->kanal();
		$k->einstellungen['verzoegerung'] = true;
		$f = $this->fall(5);
		$b = $this->benachrichtigung($k, $f);
		$b->nachrichtVomMelder($k, $f);
		$b->nachrichtVomMelder($k, $f);
		self::assertSame([], $this->gesendet, 'nicht sofort');
		$offen = $this->werte[Benachrichtigung::NACHRICHTEN_OFFEN] ?? [];
		self::assertIsArray($offen);
		self::assertCount(1, $offen, 'je Fall gebündelt');
		$ab = (int)$offen['5'];
		self::assertGreaterThanOrEqual(self::JETZT + 60, $ab);
		self::assertLessThanOrEqual(self::JETZT + 3600, $ab);
		self::assertSame(0, $b->faelligeSenden());
		$this->jetzt = $ab;
		self::assertSame(1, $b->faelligeSenden());
		self::assertSame(['anna'], $this->gesendet);
		self::assertSame([], $this->werte[Benachrichtigung::NACHRICHTEN_OFFEN]);
	}

	public function testM1OhneVerzoegerungSofort(): void {
		$k = $this->kanal();
		$f = $this->fall(5);
		$b = $this->benachrichtigung($k, $f);
		$b->nachrichtVomMelder($k, $f);
		self::assertSame(['anna'], $this->gesendet);
	}

	public function testM3AusweichNeuAnAlleBearbeiter(): void {
		$k = $this->kanal();
		$b = $this->benachrichtigung($k, $this->fall(5));
		$b->ausweichNeu($k);
		self::assertSame(['anna'], $this->gesendet);
	}

	public function testM1MelderAntwortRundetUpdatedAt(): void {
		$k = $this->kanal();
		$k->einstellungen['typen'] = ['text'];
		$f = $this->fall(5);
		$f->status = Fall::RUECKFRAGE;
		$m = Krypto::schluesselpaar();
		$dialog = Krypto::neuerSchluessel();
		$this->mitPlus();
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('huellen')->willReturn([['empf_typ' => 'melder', 'art' => 'dialog', 'huelle' => Krypto::versiegeln($dialog, $m['pk'])]]);
		$faelle->method('anhaenge')->willReturn([]);
		$faelle->method('anhangAnlegen')->willReturn(12);
		$faelle->method('transaktion')->willReturnCallback(fn (callable $tun): mixed => $tun());
		$faelle->expects(self::once())->method('speichern')->with(self::callback(fn (Fall $x) => $x->updatedAt === self::JETZT - self::JETZT % 3600));
		$this->teile[FallRepo::class] = $faelle;
		$speicher = $this->createMock(AnhangSpeicher::class);
		$speicher->expects(self::once())->method('schreiben')->with(7, 5, 12, self::callback(fn (mixed $c) => is_resource($c)))->willReturn('p');
		$this->teile[AnhangSpeicher::class] = $speicher;
		$this->teile[Bereinigung::class] = new Bereinigung();
		$tmp = $this->tmp("Nachweis\n");
		$this->baue(PostfachDienst::class)->antworten($k, $f, $m['sk'], 'Hallo', [['tmp' => $tmp, 'groesse' => 9]]);
		self::assertFileDoesNotExist($tmp);
		self::assertSame(Fall::BEARBEITUNG, $f->status);
	}

	// ---- N12: wartende Bearbeiter erreichen die App (sonst nie freischaltbar) ----

	public function testN12WartendeRolleIstBeteiligt(): void {
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('rollenVonNutzer')->willReturnCallback(fn (string $u) => $u === 'bert' ? [$this->rolle('bert', Rolle::BEARBEITER, Rolle::WARTET)] : []);
		$this->teile[KanalRepo::class] = $kanaele;
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('sichtbar')->willReturn([]);
		$this->teile[FallRepo::class] = $faelle;
		$z = $this->baue(ZugriffDienst::class);
		self::assertTrue($z->istBeteiligt('bert'));
		self::assertSame([], $z->rollen('bert'), 'aber noch ohne Zugriff auf Fälle');
		self::assertFalse($z->istBeteiligt('carla'));
	}

	// ---- N1: Herkunft ----

	public function testN1SecFetchSite(): void {
		$c = (new \ReflectionClass(MelderController::class))->newInstanceWithoutConstructor();
		$pruefen = new \ReflectionMethod(MelderController::class, 'herkunftPruefen');
		$feld = new \ReflectionProperty(MelderController::class, 'request');
		foreach (['cross-site' => false, 'same-site' => false, 'same-origin' => true, 'none' => true] as $wert => $ok) {
			$r = $this->createMock(IRequest::class);
			$r->method('getHeader')->willReturnCallback(fn (string $n) => match ($n) {
				'Sec-Fetch-Site' => $wert,
				'Origin' => 'null',
				default => '',
			});
			$r->method('getServerHost')->willReturn('cloud.example');
			$feld->setValue($c, $r);
			try {
				$pruefen->invoke($c);
				$erlaubt = true;
			} catch (Fehler) {
				$erlaubt = false;
			}
			self::assertSame($ok, $erlaubt, $wert);
		}
	}

	private function mitPlus(): void {
		$lizenz = $this->createMock(Lizenz::class);
		$lizenz->method('hat')->willReturn(true);
		$lizenz->method('plaetze')->willReturn(3);
		$this->teile[Plus::class] = new Plus($lizenz);
	}
}
