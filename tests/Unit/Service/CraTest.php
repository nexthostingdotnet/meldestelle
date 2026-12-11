<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Tests\Unit\Service;

use OCA\Meldestelle\BackgroundJob\CraJob;
use OCA\Meldestelle\Controller\CraController;
use OCA\Meldestelle\Db\Fall;
use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Lizenz\Lizenz;
use OCA\Meldestelle\Lizenz\PlusNoetig;
use OCA\Meldestelle\Plus\Plus;
use OCA\Meldestelle\Service\Benachrichtigung;
use OCA\Meldestelle\Service\CraDienst;
use OCA\Meldestelle\Service\CraProfil;
use OCA\Meldestelle\Service\CraServer;
use OCA\Meldestelle\Service\Fehler;
use OCA\Meldestelle\Service\MeldungDienst;
use OCA\Meldestelle\Service\ProtokollDienst;
use OCA\Meldestelle\Service\ZugriffDienst;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;

/** CRA-Baustein: Fristuhr nach Art. 14, Eingabeprüfung, Produktgrenzen, Formularfelder. */
class CraTest extends TestCase {
	private const JETZT = 1797000000;

	private Fall $fall;
	private Kanal $kanal;
	/** @var list<array{0: string, 1: ?array}> */
	private array $protokoll = [];
	/** @var list<array{0: string, 1: int}> */
	private array $anker = [];
	/** @var list<string> Auslöser der Hinweise „Fristuhr geändert“ */
	private array $uhrHinweise = [];

	protected function setUp(): void {
		$this->fall = new Fall();
		$this->fall->id = 5;
		$this->fall->kanalId = 2;
		$this->fall->nummer = 'M-2026-0001';
		$this->kanal = $this->kanal(2, []);
	}

	/** @param list<array<string, string>> $produkte */
	private function kanal(int $id, array $produkte, string $art = Kanal::ART_CRA): Kanal {
		$k = new Kanal();
		$k->id = $id;
		$k->art = $art;
		$k->profil = 'cra';
		$k->status = Kanal::AKTIV;
		$k->einstellungen = ['cra_produkte' => $produkte];
		return $k;
	}

	/**
	 * @param list<string> $funktionen
	 * @param list<Kanal> $alle
	 */
	private function dienst(array $funktionen = [], array $alle = []): CraDienst {
		$zugriff = $this->createMock(ZugriffDienst::class);
		$zugriff->method('fall')->willReturn($this->fall);
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('finde')->willReturnCallback(fn (int $id) => $id === $this->kanal->id ? $this->kanal : null);
		$kanaele->method('alle')->willReturn($alle === [] ? [$this->kanal] : $alle);
		$protokoll = $this->createMock(ProtokollDienst::class);
		$protokoll->method('schreiben')->willReturnCallback(function (int $k, ?string $n, ?string $u, string $aktion, ?string $b = null, ?array $d = null): void {
			$this->protokoll[] = [$aktion, $d];
		});
		$profil = $this->createMock(CraProfil::class);
		$profil->method('profil')->willReturn(CraProfil::normalisieren(CraProfil::lokal(), 'app'));
		$server = $this->createMock(CraServer::class);
		$server->method('anker')->willReturn([]);
		$server->method('verankern')->willReturnCallback(function (Fall $f, string $e, int $z): void {
			$this->anker[] = [$e, $z];
		});
		$lizenz = $this->createMock(Lizenz::class);
		$lizenz->method('hat')->willReturnCallback(fn (string $f) => in_array($f, $funktionen, true));
		$zeit = $this->createMock(ITimeFactory::class);
		$zeit->method('getTime')->willReturn(self::JETZT);
		$hinweis = $this->createMock(Benachrichtigung::class);
		$hinweis->method('craUhr')->willReturnCallback(function (Kanal $k, Fall $f, string $von): void {
			$this->uhrHinweise[] = $von;
		});
		return new CraDienst($this->createMock(FallRepo::class), $kanaele, $zugriff, $protokoll, $profil, $server, new Plus($lizenz), $zeit, $hinweis);
	}

	public function testProfilDerAppEntsprichtArtikel14(): void {
		$p = CraProfil::normalisieren(CraProfil::lokal(), 'app');
		self::assertSame(['fruehwarnung_stunden' => 24, 'meldung_stunden' => 72, 'abschluss_tage' => 14], $p['schwachstelle']);
		self::assertSame(['fruehwarnung_stunden' => 24, 'meldung_stunden' => 72, 'abschluss_monate' => 1], $p['vorfall']);
		self::assertSame('2026-09-11', $p['gilt_ab']);
		self::assertNotSame('', $p['version']);
	}

	public function testProfilNimmtKeineUnsinnigenWerte(): void {
		$p = CraProfil::normalisieren(['stand' => '<b>', 'version' => '2', 'cra' => ['schwachstelle' => ['fruehwarnung_stunden' => 0, 'meldung_stunden' => '72', 'abschluss_tage' => 9999],
			'vorfall' => 'kaputt', 'erinnern_stunden' => [500, 2, 'x', 1, 3, 4, 5, 6, 7]]], 'signiert');
		self::assertSame('', $p['stand']);
		self::assertSame(['fruehwarnung_stunden' => 24, 'meldung_stunden' => 72, 'abschluss_tage' => 14], $p['schwachstelle']);
		self::assertSame(1, $p['vorfall']['abschluss_monate']);
		self::assertSame([6, 5, 4, 3, 2, 1], $p['erinnern_stunden']);
	}

	public function testGepflegtesPaketWirdStrengGeprueft(): void {
		$gut = CraProfil::lokal();
		self::assertTrue(CraProfil::paketGueltig($gut));
		$schlecht = $gut;
		$schlecht['cra']['schwachstelle']['meldung_stunden'] = 0;
		self::assertFalse(CraProfil::paketGueltig($schlecht));
		$schlecht = $gut;
		$schlecht['cra']['erinnern_stunden'] = [];
		self::assertFalse(CraProfil::paketGueltig($schlecht));
		$schlecht = $gut;
		$schlecht['cra']['vorfall']['abschluss_monate'] = '1';
		self::assertFalse(CraProfil::paketGueltig($schlecht));
		self::assertFalse(CraProfil::paketGueltig(['cra' => 'x']));
	}

	public function testUhrSchwachstelle(): void {
		$d = $this->dienst();
		self::assertNull($d->uhr($this->fall));
		$this->fall->craArt = CraDienst::SCHWACHSTELLE;
		$this->fall->craBeginn = self::JETZT - 3600;
		$u = $d->uhr($this->fall, self::JETZT);
		self::assertNotNull($u);
		self::assertSame(['fruehwarnung', 'meldung', 'abschluss'], array_column($u['stufen'], 'stufe'));
		self::assertSame(self::JETZT - 3600 + 24 * 3600, $u['stufen'][0]['bis']);
		self::assertSame(self::JETZT - 3600 + 72 * 3600, $u['stufen'][1]['bis']);
		// Abschlussbericht erst ab „Abhilfe verfügbar“
		self::assertSame('wartet', $u['stufen'][2]['zustand']);
		$this->fall->craMassnahme = self::JETZT;
		$this->fall->craFw = self::JETZT - 60;
		$u = $d->uhr($this->fall, self::JETZT + 80 * 3600);
		self::assertNotNull($u);
		self::assertSame('erledigt', $u['stufen'][0]['zustand']);
		self::assertSame('ueberfaellig', $u['stufen'][1]['zustand']);
		self::assertSame(self::JETZT + 14 * 86400, $u['stufen'][2]['bis']);
		self::assertSame('offen', $u['stufen'][2]['zustand']);
	}

	public function testUhrVorfallAbschlussEinenMonatNachMeldung(): void {
		$d = $this->dienst();
		$this->fall->craArt = CraDienst::VORFALL;
		$this->fall->craBeginn = 1798675200; // 2026-12-31 00:00 UTC
		$u = $d->uhr($this->fall, self::JETZT);
		self::assertNotNull($u);
		// ohne übermittelte Meldung ab deren Frist
		self::assertSame(CraDienst::plusMonate(1798675200 + 72 * 3600, 1), $u['stufen'][2]['bis']);
		$this->fall->craMel = 1798675200 + 3600;
		$u = $d->uhr($this->fall, self::JETZT);
		self::assertNotNull($u);
		self::assertSame(CraDienst::plusMonate(1798675200 + 3600, 1), $u['stufen'][2]['bis']);
	}

	public function testPlusMonate(): void {
		self::assertSame('2027-02-11 10:00', gmdate('Y-m-d H:i', CraDienst::plusMonate(strtotime('2027-01-11 10:00 UTC'), 1)));
	}

	public function testUhrSetzenProtokolliertUndVerankert(): void {
		$d = $this->dienst();
		$this->fall->craErinnert = 'fruehwarnung:12';
		$d->uhrSetzen('anna', 5, ['art' => 'schwachstelle', 'beginn' => self::JETZT - 7200, 'fw' => self::JETZT]);
		self::assertSame(self::JETZT - 7200, $this->fall->craBeginn);
		self::assertNull($this->fall->craErinnert);
		self::assertSame('cra_uhr', $this->protokoll[0][0]);
		self::assertSame([null, 'schwachstelle'], $this->protokoll[0][1]['art'] ?? null);
		self::assertSame([['beginn', self::JETZT - 7200], ['fw', self::JETZT]], $this->anker);
		// dasselbe noch einmal ändert nichts
		$d->uhrSetzen('anna', 5, ['art' => 'schwachstelle', 'beginn' => self::JETZT - 7200]);
		self::assertCount(1, $this->protokoll);
	}

	/** Prüfung CRA-1: Uhr stellen nur mit Passwort; was eine Frist beendet oder verlängert, erfahren die anderen. */
	public function testUhrEntschaerfenMeldetAllen(): void {
		self::assertNotEmpty((new \ReflectionMethod(CraController::class, 'uhr'))->getAttributes(PasswordConfirmationRequired::class));
		$d = $this->dienst();
		// Erstes Stellen der Uhr: kein Hinweis
		$d->uhrSetzen('anna', 5, ['art' => 'schwachstelle', 'beginn' => self::JETZT - 7200]);
		self::assertSame([], $this->uhrHinweise);
		// Beginn früher: verkürzt, kein Hinweis
		$d->uhrSetzen('anna', 5, ['beginn' => self::JETZT - 9000]);
		self::assertSame([], $this->uhrHinweise);
		// Beginn später, Art gewechselt, Stufe übermittelt, Beginn gelöscht: jeweils ein Hinweis
		$d->uhrSetzen('anna', 5, ['beginn' => self::JETZT - 3600]);
		$d->uhrSetzen('bert', 5, ['art' => 'vorfall']);
		$d->uhrSetzen('carl', 5, ['fw' => self::JETZT]);
		$d->uhrSetzen('dora', 5, ['fw' => null, 'beginn' => null]);
		self::assertSame(['anna', 'bert', 'carl', 'dora'], $this->uhrHinweise);
	}

	public function testEntschaerft(): void {
		$vorher = ['art' => 'schwachstelle', 'beginn' => 100, 'massnahme' => 500];
		self::assertFalse(CraDienst::entschaerft(['beginn' => [100, 50]], $vorher));
		self::assertFalse(CraDienst::entschaerft(['massnahme' => [500, 400]], $vorher));
		self::assertTrue(CraDienst::entschaerft(['massnahme' => [500, null]], $vorher));
		self::assertTrue(CraDienst::entschaerft(['massnahme' => [500, 600]], $vorher));
		self::assertTrue(CraDienst::entschaerft(['ab' => [null, 700]], $vorher));
		self::assertFalse(CraDienst::entschaerft(['art' => [null, 'vorfall'], 'beginn' => [null, 100]], ['art' => null, 'beginn' => null, 'massnahme' => null]));
	}

	/** Prüfung CRA-2/4/5: abgeschlossene Fälle mit offener Stufe erinnern, -30 s gilt als überschritten, nur die Spalte. */
	public function testFristjob(): void {
		$d = $this->dienst();
		$this->fall->status = Fall::ABGESCHLOSSEN;
		$this->fall->craArt = CraDienst::SCHWACHSTELLE;
		$this->fall->craBeginn = self::JETZT - 24 * 3600 - 30;
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('mitCraUhr')->willReturn([$this->fall]);
		$faelle->expects(self::never())->method('speichern');
		$faelle->expects(self::once())->method('craErinnertSetzen')->with(5, self::stringContains('u'));
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('finde')->willReturn($this->kanal);
		$hinweis = $this->createMock(Benachrichtigung::class);
		$hinweis->method('empfaenger')->willReturn(['anna']);
		$minuten = [];
		$hinweis->method('craFrist')->willReturnCallback(function (array $an, Fall $f, string $stufe, int $m) use (&$minuten): void {
			$minuten[$stufe] = $m;
		});
		$profil = $this->createMock(CraProfil::class);
		$profil->method('profil')->willReturn(CraProfil::normalisieren(CraProfil::lokal(), 'app'));
		$job = new CraJob($this->createMock(ITimeFactory::class), $faelle, $kanaele, $d, $profil, $this->createMock(CraServer::class), $hinweis);
		self::assertSame(1, $job->erinnern(self::JETZT));
		self::assertSame(['fruehwarnung' => -1], $minuten);
	}

	/** Prüfung CRA-9: Ein gelieferter Fristplan verkürzt höchstens, er verlängert nie. */
	public function testSigniertesProfilVerkuerztNur(): void {
		$server = $this->createMock(CraServer::class);
		$server->method('profil')->willReturn(['version' => '7', 'stand' => '2027-01-01', 'cra' => ['gilt_ab' => '2027-01-01',
			'schwachstelle' => ['fruehwarnung_stunden' => 48, 'meldung_stunden' => 12, 'abschluss_tage' => 30],
			'vorfall' => ['fruehwarnung_stunden' => 24, 'meldung_stunden' => 72, 'abschluss_monate' => 3], 'erinnern_stunden' => [6]]]);
		$p = (new CraProfil($server))->profil();
		self::assertSame('signiert', $p['quelle']);
		self::assertSame(['fruehwarnung_stunden' => 24, 'meldung_stunden' => 12, 'abschluss_tage' => 14], $p['schwachstelle']);
		self::assertSame(1, $p['vorfall']['abschluss_monate']);
		self::assertSame('2026-09-11', $p['gilt_ab']);
		self::assertSame([6], $p['erinnern_stunden']);
	}

	/** Prüfung CRA-3: Wiederöffnen eines archivierten Kanals zählt seine Produkte gegen die Grenze. */
	public function testProduktGrenzeBeimWiederoeffnen(): void {
		$archiv = $this->kanal(3, array_map(fn (int $i) => ['id' => 'p' . $i, 'name' => 'P' . $i], range(1, 4)));
		$archiv->status = Kanal::ARCHIV;
		$this->kanal = $this->kanal(2, [['id' => 'a', 'name' => 'A'], ['id' => 'b', 'name' => 'B']]);
		$d = $this->dienst(['cra', 'cra_p5'], [$this->kanal, $archiv]);
		$d->produktGrenzePruefen(null, 2);
		try {
			$d->produktGrenzePruefen(3, 4);
			self::fail('Grenze 5 beim Wiederöffnen überschritten');
		} catch (Fehler $e) {
			self::assertSame('produkt_grenze', $e->kuerzel);
		}
	}

	/** @return array<string, array{0: array<string, mixed>, 1: string}> */
	public static function falscheUhr(): array {
		return [
			'unbekannte Art' => [['art' => 'irgendwas'], 'art'],
			'Zukunft' => [['art' => 'vorfall', 'beginn' => self::JETZT + 3600], 'beginn'],
			'zu alt' => [['art' => 'vorfall', 'beginn' => self::JETZT - 3 * 366 * 86400], 'beginn'],
			'Text' => [['art' => 'vorfall', 'beginn' => 'gestern'], 'beginn'],
			'Übermittlung ohne Beginn' => [['fw' => self::JETZT], 'beginn'],
			'Beginn ohne Art' => [['beginn' => self::JETZT], 'art'],
			'Meldung vor Beginn' => [['art' => 'vorfall', 'beginn' => self::JETZT, 'mel' => self::JETZT - 60], 'mel'],
		];
	}

	/** @param array<string, mixed> $eingabe */
	#[\PHPUnit\Framework\Attributes\DataProvider('falscheUhr')]
	public function testUhrSetzenLehntAb(array $eingabe, string $feld): void {
		try {
			$this->dienst()->uhrSetzen('anna', 5, $eingabe);
			self::fail('nicht abgelehnt');
		} catch (Fehler $e) {
			self::assertSame($feld, $e->kuerzel);
		}
		self::assertSame([], $this->protokoll);
	}

	public function testNurInCraKanaelen(): void {
		$this->kanal = $this->kanal(2, [], Kanal::ART_HINWEIS);
		$this->expectException(Fehler::class);
		$this->dienst()->triage('anna', 5, 'x');
	}

	public function testTriageNurAlsChiffrat(): void {
		try {
			$this->dienst()->triage('anna', 5, '{"titel":"Klartext"}');
			self::fail('Klartext angenommen');
		} catch (Fehler $e) {
			self::assertSame('chiffrat', $e->kuerzel);
		}
	}

	public function testProduktePruefen(): void {
		$d = $this->dienst(['cra', 'cra_p5']);
		$ok = $d->produktePruefen($this->kanal, [['id' => 'router-x', 'name' => ' Router X ', 'versionen' => '2.x', 'cpe' => 'cpe:2.3:h:muster:router_x:*:*:*:*:*:*:*:*']]);
		self::assertSame([['id' => 'router-x', 'name' => 'Router X', 'versionen' => '2.x', 'cpe' => 'cpe:2.3:h:muster:router_x:*:*:*:*:*:*:*:*']], $ok);
		foreach ([
			[['id' => 'Router', 'name' => 'R']],
			[['id' => 'r', 'name' => '']],
			[['id' => 'r', 'name' => 'R'], ['id' => 'r', 'name' => 'S']],
			[['id' => 'r', 'name' => 'R', 'cpe' => 'cpe:/a:alt']],
			// Prüfung CRA-10: keine Steuerzeichen
			[['id' => 'r', 'name' => "R\nX"]],
			[['id' => 'r', 'name' => 'R', 'versionen' => "1.0\u{1b}[31m"]],
			['kein-array'],
			['a' => ['id' => 'r', 'name' => 'R']],
		] as $falsch) {
			try {
				$d->produktePruefen($this->kanal, $falsch);
				self::fail('angenommen: ' . json_encode($falsch));
			} catch (Fehler $e) {
				self::assertSame('produkte', $e->kuerzel);
			}
		}
	}

	public function testProduktGrenzeOhnePlus(): void {
		$zwei = [['id' => 'a', 'name' => 'A'], ['id' => 'b', 'name' => 'B']];
		$this->expectException(PlusNoetig::class);
		$this->dienst()->produktePruefen($this->kanal, $zwei);
	}

	public function testProduktGrenzeUeberAlleKanaele(): void {
		$anderer = $this->kanal(3, array_map(fn (int $i) => ['id' => 'p' . $i, 'name' => 'P' . $i], range(1, 4)));
		$d = $this->dienst(['cra', 'cra_p5'], [$this->kanal, $anderer]);
		self::assertCount(1, $d->produktePruefen($this->kanal, [['id' => 'a', 'name' => 'A']]));
		try {
			$d->produktePruefen($this->kanal, [['id' => 'a', 'name' => 'A'], ['id' => 'b', 'name' => 'B']]);
			self::fail('Grenze 5 überschritten');
		} catch (Fehler $e) {
			self::assertSame('produkt_grenze', $e->kuerzel);
		}
		$d = $this->dienst(['cra', 'cra_pu'], [$this->kanal, $anderer]);
		self::assertCount(30, $d->produktePruefen($this->kanal, array_map(fn (int $i) => ['id' => 'x' . $i, 'name' => 'X'], range(1, 30))));
	}

	public function testMeldeformularFelder(): void {
		$k = $this->kanal(2, [['id' => 'router-x', 'name' => 'Router X']]);
		$c = ['produkt' => 'router-x', 'version' => ' 2.4 ', 'schritte' => 'a', 'auswirkung' => 'b', 'ausgenutzt' => 'vielleicht', 'cvss' => '', 'nennung' => true];
		$aus = MeldungDienst::craFelder($k, $c, true);
		self::assertSame('2.4', $aus['version']);
		self::assertSame('unbekannt', $aus['ausgenutzt']);
		self::assertFalse($aus['nennung'], 'anonym: keine Namensnennung');
		self::assertTrue(MeldungDienst::craFelder($k, ['produkt' => 'andere'] + $c, false)['nennung']);
		$this->expectException(Fehler::class);
		MeldungDienst::craFelder($k, ['produkt' => 'fremd'] + $c, false);
	}
}
