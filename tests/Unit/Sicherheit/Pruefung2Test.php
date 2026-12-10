<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Tests\Unit\Sicherheit;

use OCA\Meldestelle\Controller\FallController;
use OCA\Meldestelle\Controller\MelderController;
use OCA\Meldestelle\Db\Fall;
use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Db\ProtokollRepo;
use OCA\Meldestelle\Db\Rolle;
use OCA\Meldestelle\Listener\NutzerGeloescht;
use OCA\Meldestelle\Middleware\FehlerMiddleware;
use OCA\Meldestelle\Plus\Plus;
use OCA\Meldestelle\Service\AnhangSpeicher;
use OCA\Meldestelle\Service\Benachrichtigung;
use OCA\Meldestelle\Service\Bereinigung;
use OCA\Meldestelle\Service\DrosselDienst;
use OCA\Meldestelle\Service\KanalDienst;
use OCA\Meldestelle\Service\Krypto;
use OCA\Meldestelle\Service\MelderFehler;
use OCA\Meldestelle\Service\MeldungDienst;
use OCA\Meldestelle\Service\PostfachDienst;
use OCA\Meldestelle\Service\WechselEmpfehlung;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IConfig;
use OCP\IUser;
use OCP\User\Events\UserDeletedEvent;

/**
 * Zweite unabhängige Sicherheitsprüfung (PRUEFUNG-SICHERHEIT-2), Befunde zur Meldestelle: je Nummer ein Test, der den
 * Angriff nachstellt. Nr. 11 und 12 (Prüfwerte im Browser) zusätzlich in src/bearbeiter/tests/schluessel.spec.ts.
 */
class Pruefung2Test extends SicherheitTestCase {

	// ---- Nr. 11: Schlüsselwechsel an ein frei eingeschleustes Konto ----

	public function testNr11WechselVersiegeltNichtAnKontoOhneRolle(): void {
		$k = $this->kanal();
		$d = $this->wechselDienst($k, [$this->rolle('anna', Rolle::BEARBEITER)], ['anna', 'mallory']);
		$e = $this->fehler(fn () => $d->neuerSchluessel('anna', 7, 'kanal', ['wert' => 'x', 'marke' => bin2hex('y'), 'ablauf' => self::JETZT + 60],
			Krypto::b64(Krypto::schluesselpaar()['pk']), ['anna' => $this->huelle(), 'mallory' => $this->huelle()], Krypto::b64(Krypto::schluesselpaar()['pk']), $this->huelle(), []));
		self::assertSame('nutzer_huelle', $e->kuerzel, 'mallory hat keine Rolle im Kanal');
	}

	// ---- Nr. 15: Wechsel sperrt Kollegen aus / löscht den Notfallschlüssel ----

	public function testNr15WechselOhneHuelleFuerKollegenAbgelehnt(): void {
		$k = $this->kanal();
		$d = $this->wechselDienst($k, [$this->rolle('anna', Rolle::BEARBEITER), $this->rolle('bert', Rolle::BEARBEITER)], ['anna', 'bert']);
		$e = $this->fehler(fn () => $d->neuerSchluessel('anna', 7, 'kanal', ['wert' => 'x', 'marke' => bin2hex('y'), 'ablauf' => self::JETZT + 60],
			Krypto::b64(Krypto::schluesselpaar()['pk']), ['anna' => $this->huelle()], Krypto::b64(Krypto::schluesselpaar()['pk']), $this->huelle(), []));
		self::assertSame('empfaenger_fehlen', $e->kuerzel);
	}

	public function testNr15WechselOhneNotfallAbgelehntWennEsEinenGab(): void {
		$k = $this->kanal();
		$k->pkNotfall = Krypto::b64(Krypto::schluesselpaar()['pk']);
		$d = $this->wechselDienst($k, [$this->rolle('anna', Rolle::BEARBEITER)], ['anna']);
		$e = $this->fehler(fn () => $d->neuerSchluessel('anna', 7, 'kanal', ['wert' => 'x', 'marke' => bin2hex('y'), 'ablauf' => self::JETZT + 60],
			Krypto::b64(Krypto::schluesselpaar()['pk']), ['anna' => $this->huelle()], null, null, []));
		self::assertSame('notfall_fehlt', $e->kuerzel);
		self::assertNotNull($k->pkNotfall, 'Notfallschlüssel unverändert');
	}

	public function testNr15WechselBenachrichtigtAlleUndAdmins(): void {
		$k = $this->kanal();
		$ben = $this->createMock(Benachrichtigung::class);
		$ben->expects(self::once())->method('schluesselwechsel')->with($k, 'kanal', 'anna');
		$this->teile[Benachrichtigung::class] = $ben;
		$d = $this->wechselDienst($k, [$this->rolle('anna', Rolle::BEARBEITER), $this->rolle('bert', Rolle::BEARBEITER)], ['anna', 'bert']);
		$gen = $d->neuerSchluessel('anna', 7, 'kanal', ['wert' => 'x', 'marke' => bin2hex('y'), 'ablauf' => self::JETZT + 60],
			Krypto::b64(Krypto::schluesselpaar()['pk']), ['anna' => $this->huelle(), 'bert' => $this->huelle()], Krypto::b64(Krypto::schluesselpaar()['pk']), $this->huelle(), []);
		self::assertSame(4, $gen);

		// Empfänger: alle des Zwecks und Admins, nicht der Auslöser
		$this->teile = array_diff_key($this->teile, [Benachrichtigung::class => 1]);
		$this->glocke();
		$this->kanalRepo($k, [$this->rolle('anna', Rolle::BEARBEITER), $this->rolle('bert', Rolle::BEARBEITER)]);
		$this->baue(Benachrichtigung::class)->schluesselwechsel($k, 'kanal', 'anna');
		self::assertEqualsCanonicalizing(['bert', 'admin'], $this->gesendet);
		self::assertSame(['schluesselwechsel', 'schluesselwechsel'], $this->betreffe);
	}

	// ---- Nr. 13: sekundengenaue Zeit der Anhang-Datei ----

	public function testNr13AnhangDateiUndOrdnerAufVolleStunde(): void {
		$ordner = $this->createMock(ISimpleFolder::class);
		$ordner->expects(self::once())->method('newFile')->with('11.bin', 'chiffrat')->willReturn($this->createMock(ISimpleFile::class));
		$appData = $this->createMock(\OCP\Files\IAppData::class);
		$appData->method('getFolder')->willReturn($ordner);
		$this->teile[\OCP\Files\IAppData::class] = $appData;
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('ocabc');
		$this->teile[IConfig::class] = $config;
		$beruehrt = [];
		$wurzel = $this->createMock(IRootFolder::class);
		$wurzel->method('get')->willReturnCallback(function (string $pfad) use (&$beruehrt): Folder {
			$n = $this->createMock(Folder::class);
			$n->method('touch')->willReturnCallback(function (?int $zeit) use ($pfad, &$beruehrt): void {
				$beruehrt[] = $pfad . '@' . $zeit;
			});
			return $n;
		});
		$this->teile[IRootFolder::class] = $wurzel;
		$this->baue(AnhangSpeicher::class)->schreiben(7, 9, 11, 'chiffrat');
		$stunde = self::JETZT - self::JETZT % 3600;
		self::assertSame([
			'appdata_ocabc/meldestelle/anhang/7/9/11.bin@' . $stunde,
			'appdata_ocabc/meldestelle/anhang/7/9@' . $stunde,
			'appdata_ocabc/meldestelle/anhang/7@' . $stunde,
			'appdata_ocabc/meldestelle/anhang@' . $stunde,
			'appdata_ocabc/meldestelle@' . $stunde,
			'appdata_ocabc@' . $stunde, // Prüfung 3, Rest von Nr. 13
		], $beruehrt, 'von unten nach oben, jeweils volle Stunde');
	}

	// ---- Nr. 14: Kanal löschen vernichtet das Protokoll ----

	public function testNr14KanalMitProtokollNurArchivieren(): void {
		$k = $this->kanal();
		$this->kanalRepo($k, []);
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('zaehler')->willReturn(['offen' => 0, 'abgeschlossen' => 0]);
		$this->teile[FallRepo::class] = $faelle;
		$prot = $this->createMock(ProtokollRepo::class);
		$prot->method('hatSchuetzenswertes')->willReturn(true);
		$this->teile[ProtokollRepo::class] = $prot;
		/** @var KanalRepo&\PHPUnit\Framework\MockObject\MockObject $repo */
		$repo = $this->teile[KanalRepo::class];
		$repo->expects(self::never())->method('loeschen');
		$e = $this->fehler(fn () => $this->baue(KanalDienst::class)->loeschen(7));
		self::assertSame('protokoll_vorhanden', $e->kuerzel);
		self::assertSame(409, $e->status);
	}

	public function testNr14LeererKanalOhneProtokollLoeschbar(): void {
		$k = $this->kanal();
		$repo = $this->kanalRepo($k, []);
		$repo->expects(self::once())->method('loeschen')->with(7);
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('zaehler')->willReturn(['offen' => 0, 'abgeschlossen' => 0]);
		$this->teile[FallRepo::class] = $faelle;
		$this->baue(KanalDienst::class)->loeschen(7);
	}

	// ---- Nr. 15: Beweise entfernen, Kollegen aussperren ----

	public function testNr15MeldungUndMelderNachrichtNichtEinzelnLoeschbar(): void {
		$speicher = $this->createMock(AnhangSpeicher::class);
		$speicher->expects(self::never())->method('loeschen');
		$this->teile[AnhangSpeicher::class] = $speicher;
		$d = $this->fallDienst($this->fall(), [
			['id' => 1, 'typ' => 'meldung'], ['id' => 2, 'typ' => 'von_melder'], ['id' => 3, 'typ' => 'an_melder'], ['id' => 4, 'typ' => 'notiz'],
		], [
			['id' => 10, 'eintrag_id' => 1], ['id' => 11, 'eintrag_id' => 2], ['id' => 12, 'eintrag_id' => null], ['id' => 13, 'eintrag_id' => 4],
		]);
		foreach ([1, 2, 3] as $eintrag) {
			self::assertSame('beweis', $this->fehler(fn () => $d->eintragLoeschen('anna', 5, $eintrag))->kuerzel, "Eintrag $eintrag");
		}
		foreach ([10, 11] as $anhang) {
			self::assertSame('beweis', $this->fehler(fn () => $d->anhangLoeschen('anna', 5, $anhang))->kuerzel, "Anhang $anhang");
		}
	}

	public function testNr15NotizUndEigeneAnhaengeBleibenLoeschbar(): void {
		$speicher = $this->createMock(AnhangSpeicher::class);
		$speicher->expects(self::exactly(3))->method('loeschen');
		$this->teile[AnhangSpeicher::class] = $speicher;
		$d = $this->fallDienst($this->fall(), [['id' => 4, 'typ' => 'notiz']], [['id' => 12, 'eintrag_id' => null], ['id' => 13, 'eintrag_id' => 4]]);
		$d->anhangLoeschen('anna', 5, 12);
		$d->anhangLoeschen('anna', 5, 13);
		$d->eintragLoeschen('anna', 5, 4);
	}

	public function testNr15LoeschenUndAusschliessenNurMitPasswort(): void {
		foreach (['eintragLoeschen', 'anhangLoeschen', 'ausschliessen', 'loeschen'] as $m) {
			self::assertNotEmpty((new \ReflectionMethod(FallController::class, $m))->getAttributes(PasswordConfirmationRequired::class), $m);
		}
	}

	public function testNr15AusschlussWirdGemeldetUndIstAufhebbar(): void {
		$this->plus = true;
		$f = $this->fall();
		$ben = $this->createMock(Benachrichtigung::class);
		$ben->expects(self::exactly(2))->method('ausschluss')->willReturnCallback(function (Kanal $k, Fall $fall, string $von, string $ziel, bool $auf = false) use (&$aufrufe): void {
			$aufrufe[] = "$von>$ziel:" . ($auf ? 'auf' : 'aus');
		});
		$this->teile[Benachrichtigung::class] = $ben;
		$aufrufe = [];
		$d = $this->fallDienst($f, [], []);
		$d->ausschliessen('anna', 5, 'bert');
		self::assertTrue($d->ausschlussAufheben('anna', 5, 'bert'), 'wer ausgeschlossen hat, hebt allein auf (andere: Prüfung 3 Nr. 81)');
		self::assertSame(['anna>bert:aus', 'anna>bert:auf'], $aufrufe);

		// Meldung geht an alle anderen und die Admins, nie an den Ausgeschlossenen
		$this->glocke();
		$k = $this->kanal();
		$this->kanalRepo($k, [$this->rolle('anna', Rolle::BEARBEITER), $this->rolle('bert', Rolle::BEARBEITER), $this->rolle('carl', Rolle::BEARBEITER)]);
		$this->baue(Benachrichtigung::class)->ausschluss($k, $f, 'anna', 'bert');
		self::assertEqualsCanonicalizing(['carl', 'admin'], $this->gesendet);
	}

	// ---- Nr. 16: ehrlicher Ende-zu-Ende-Text ----

	public function testNr16TextVersprichtKeinVollesEndeZuEnde(): void {
		$fuss = (string)file_get_contents(__DIR__ . '/../../../templates/oeffentlich/_fuss.php');
		self::assertStringNotContainsString('Your report is stored end-to-end encrypted. Only the persons', $fuss);
		self::assertStringContainsString('Without JavaScript, and in the mailbox', $fuss);
		$vorlagen = (string)file_get_contents(__DIR__ . '/../../../lib/Service/VorlagenDienst.php');
		self::assertStringContainsString('messages in the mailbox are processed by the server unencrypted for a moment', $vorlagen);
	}

	// ---- Nr. 34: Freigaben überleben das Löschen eines Kontos ----

	public function testNr34KontoLoeschenEntferntFreigabenUndZustaendigkeit(): void {
		$faelle = $this->createMock(FallRepo::class);
		$faelle->expects(self::once())->method('nutzerEntfernen')->with('bert');
		$this->teile[FallRepo::class] = $faelle;
		$this->kanalRepo($this->kanal(), [])->method('rollenVonNutzer')->willReturn([]);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('bert');
		$this->baue(NutzerGeloescht::class)->handle(new UserDeletedEvent($user));
	}

	// ---- Nr. 35: Warnungen auf Melder-Routen landen mit IP im Log ----

	public function testNr35MelderRoutenSchluckenWarnungen(): void {
		$geloggt = [];
		set_error_handler(function (int $nr, string $text) use (&$geloggt): bool {
			$geloggt[] = $text;
			return true;
		});
		try {
			(new FehlerMiddleware($this->createMock(MelderFehler::class)))->beforeController($this->createMock(MelderController::class), 'senden');
			try {
				trigger_error('würde mit IP geloggt', E_USER_WARNING);
			} finally {
				restore_error_handler();
			}
			self::assertSame([], $geloggt, 'Warnung erreicht den Nextcloud-Handler nicht');
			(new FehlerMiddleware($this->createMock(MelderFehler::class)))->beforeController($this->createMock(FallController::class), 'x');
			trigger_error('normale Route', E_USER_WARNING);
			self::assertSame(['normale Route'], $geloggt, 'API-Routen unverändert');
		} finally {
			restore_error_handler();
		}
	}

	public function testNr35AbgeschnittenesWebpOhneWarnung(): void {
		// VP8X-Block ohne Inhalt statt 10 Byte: vorher Zugriff hinter das Ende (Warnung „Uninitialized string offset“)
		$webp = 'RIFF' . pack('V', 12) . 'WEBP' . 'VP8X' . pack('V', 0);
		$warnung = false;
		set_error_handler(function () use (&$warnung): bool {
			$warnung = true;
			return true;
		});
		try {
			$b = (new Bereinigung())->bereinigen($webp);
		} finally {
			restore_error_handler();
		}
		self::assertFalse($warnung);
		self::assertSame(Bereinigung::NICHT, $b['status']);
	}

	public function testNr35DownloadStreamtStattViermalImSpeicher(): void {
		$dialog = Krypto::neuerSchluessel();
		$melder = Krypto::schluesselpaar();
		$c = MeldungDienst::dateiStrom('Inhalt der Antwort', $dialog);
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('huellen')->willReturn([['empf_typ' => 'melder', 'art' => 'dialog', 'huelle' => Krypto::versiegeln($dialog, $melder['pk'])]]);
		$faelle->method('anhaenge')->willReturn([['id' => 3, 'eintrag_id' => null, 'schl_art' => 'dialog', 'meta' => Krypto::jsonVerschluesseln(['v' => 1, 'name' => 'a b.txt'], $dialog), 'groesse' => 1]]);
		$this->teile[FallRepo::class] = $faelle;
		$speicher = $this->createMock(AnhangSpeicher::class);
		$speicher->expects(self::never())->method('lesen');
		$speicher->expects(self::once())->method('oeffnen')->willReturn($c);
		$this->teile[AnhangSpeicher::class] = $speicher;
		$erg = $this->baue(PostfachDienst::class)->anhangFuerMelder($this->fall(), $melder['sk'], 3);
		self::assertIsResource($erg['strom']);
		self::assertSame('Inhalt der Antwort', stream_get_contents($erg['strom']));
		self::assertSame('a_b.txt', $erg['name']);
	}

	// ---- Nr. 36: Löschsperre bis 9999, Abschluss ohne Plus löscht das Datum ----

	public function testNr36SperreHoechstensZweiJahre(): void {
		$this->plus = true;
		$d = $this->fallDienst($this->fall(), [], []);
		$grund = Krypto::jsonVerschluesseln(['v' => 1], Krypto::neuerSchluessel());
		self::assertSame('sperre', $this->fehler(fn () => $d->sperre('anna', 5, '9999-12-31', $grund))->kuerzel);
		self::assertSame('sperre', $this->fehler(fn () => $d->sperre('anna', 5, '2029-01-01', $grund))->kuerzel);
		$d->sperre('anna', 5, '2028-12-09', $grund);
	}

	public function testNr36AbschlussOhnePlusBehaeltLoeschdatum(): void {
		$f = $this->fall();
		$f->status = Fall::BEARBEITUNG;
		$f->loeschenAb = '2027-01-10';
		$d = $this->fallDienst($f, [], []);
		$d->status('anna', 5, Fall::ABGESCHLOSSEN, false, null);
		self::assertNotNull($f->loeschenAb, 'Datum aus der Plus-Zeit bleibt und rechnet nach der Regel weiter');
		self::assertSame('2029-12-09', $f->loeschenAb, 'DE: 3 Jahre nach Abschluss');

		$g = $this->fall(6);
		$g->status = Fall::BEARBEITUNG;
		$d = $this->fallDienst($g, [], []);
		$d->status('anna', 6, Fall::ABGESCHLOSSEN, false, null);
		self::assertNull($g->loeschenAb, 'ohne Plus kein neues Datum');
	}

	// ---- Nr. 37: Zähler nicht atomar, Fehlversuch überschreibt die Fall-Zeile ----

	public function testNr37FehlversuchSchreibtNurDenZaehler(): void {
		$f = $this->fall();
		$f->melderAuth = Krypto::ausCode(Krypto::neuerCode())['auth_hash'];
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('findeNummer')->willReturn($f);
		$faelle->expects(self::never())->method('speichern');
		$faelle->expects(self::once())->method('fehlversuch')->with(5, self::JETZT, PostfachDienst::FEHLVERSUCHE, PostfachDienst::SPERRE);
		$this->teile[FallRepo::class] = $faelle;
		$drossel = $this->createMock(DrosselDienst::class);
		$drossel->method('erreicht')->willReturn(false);
		$this->teile[DrosselDienst::class] = $drossel;
		$k = $this->kanal();
		self::assertFalse($this->baue(PostfachDienst::class)->anmelden($k, $f->nummer, Krypto::neuerCode())['ok']);
	}

	// ---- Nr. 38: Gigabytes ohne Konto ----

	public function testNr38TagesgrenzeFuerAnhaengeJeKanal(): void {
		$this->glocke();
		$this->kanalRepo($this->kanal(), []);
		$stand = [];
		$repo = $this->createMock(ProtokollRepo::class);
		$repo->method('zaehlen')->willReturnCallback(function (string $s, int $fenster, int $um = 1) use (&$stand): int {
			$stand[$s] = ($stand[$s] ?? 0) + $um;
			return $stand[$s];
		});
		$repo->method('abziehen')->willReturnCallback(function (string $s, int $fenster, int $um) use (&$stand): void {
			$stand[$s] -= $um;
		});
		$this->teile[ProtokollRepo::class] = $repo;
		$this->teile[DrosselDienst::class] = $this->baue(DrosselDienst::class);
		$this->teile[Benachrichtigung::class] = $this->baue(Benachrichtigung::class);
		$d = $this->baue(MeldungDienst::class);
		$k = $this->kanal();
		$k->einstellungen['anhang_mb_je_tag'] = 250;
		$mb = 1048576;
		self::assertTrue($d->anhangTagOk($k, []), 'ohne Anhang zählt nichts');
		self::assertTrue($d->anhangTagOk($k, [100 * $mb]));
		self::assertTrue($d->anhangTagOk($k, [100 * $mb]));
		self::assertFalse($d->anhangTagOk($k, [60 * $mb]), 'über 250 MB am Tag');
		self::assertTrue($d->anhangTagOk($k, [1]), 'Abgelehntes zählt nicht (Prüfung 3 Nr. 83)');
		self::assertFalse($d->anhangTagOk($k, [50 * $mb]));
		self::assertSame(['admin'], $this->gesendet, 'Admin einmal am Tag');
		self::assertSame(['anhang_grenze'], $this->betreffe);
		self::assertArrayHasKey('tag:anhang_mb:7', $stand, 'eigener Tageszähler je Kanal');
	}

	// ---- Nr. 39: entfernte Bearbeiter kennen den Kanalschlüssel ----

	public function testNr39EntfernenEmpfiehltWechselBisZurNaechstenGeneration(): void {
		$this->appWerte();
		$this->glocke();
		$k = $this->kanal();
		$bert = $this->rolle('bert', Rolle::BEARBEITER);
		$repo = $this->kanalRepo($k, [$this->rolle('anna', Rolle::BEARBEITER)]);
		$repo->method('rolle')->willReturn($bert);
		$this->teile[Benachrichtigung::class] = $this->baue(Benachrichtigung::class);
		$w = $this->baue(WechselEmpfehlung::class);
		$this->teile[WechselEmpfehlung::class] = $w;
		self::assertFalse($w->offen($k, 'kanal'));
		$this->baue(KanalDienst::class)->rolleEntfernen(7, $bert->id, 'admin');
		self::assertTrue($w->offen($k, 'kanal'));
		self::assertContains('wechsel_empfohlen', $this->betreffe);
		self::assertContains('anna', $this->gesendet);
		$k->gen++;
		self::assertFalse($w->offen($k, 'kanal'), 'nach dem Wechsel erledigt');

		// Server-Modus: der Server hält den Schlüssel, nichts zu empfehlen
		$s = $this->kanal(Kanal::ORT_SERVER);
		$w->merken($s, 'kanal');
		self::assertFalse($w->offen($s, 'kanal'));
	}
}
