<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Tests\Unit\Service;

use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Lizenz\Anker;
use OCA\Meldestelle\Lizenz\Inhalte;
use OCA\Meldestelle\Lizenz\Lizenz;
use OCA\Meldestelle\Service\CraProfil;
use OCA\Meldestelle\Service\CraServer;
use OCA\Meldestelle\Service\ProtokollDienst;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/**
 * Server-Leistungen des Zusatzbausteins „cra“ über das gemeinsame Lizenzpaket: gepflegtes Fristprofil nur mit „cra“ und
 * nur, wenn die Lieferung die strenge Schemaprüfung besteht; Anker nur mit „cra“, Schalter an und möglichem Anker.
 */
final class CraServerTest extends TestCase {
	/** @var array<string, string> */
	private array $config = [];
	/** @var list<array{0: string, 1: ?string, 2: ?int, 3: ?string}> Aufrufe von Anker::pruefen */
	private array $geprueft = [];

	/**
	 * @param list<string> $funktionen
	 * @param array<array-key, mixed>|null $inhalt
	 */
	private function server(array $funktionen, ?array $inhalt = null, bool $ankerMoeglich = true): CraServer {
		$lizenz = $this->createMock(Lizenz::class);
		$lizenz->method('hat')->willReturnCallback(fn (string $f) => in_array($f, $funktionen, true));
		$anker = $this->createMock(Anker::class);
		$anker->method('moeglich')->willReturn($ankerMoeglich);
		$anker->method('pruefen')->willReturnCallback(function (mixed $u, string $kette, ?string $tag = null, ?int $seq = null, ?string $kopf = null): ?array {
			$this->geprueft[] = [$kette, $tag, $seq, $kopf];
			return $u === 'gut' ? ['zeit' => '2027-01-15T10:00:00Z'] : null;
		});
		$inhalte = $this->createMock(Inhalte::class);
		$inhalte->method('aktuell')->willReturnCallback(fn (string $p) => $p === CraServer::PAKET ? $inhalt : null);
		$inhalte->method('stand')->willReturn(['paket' => CraServer::PAKET, 'funktion' => 'cra', 'zustand' => 'aktuell', 'version' => 3,
			'stand' => '2027-01-15', 'pruefen_bis' => null, 'nutzbar_bis' => null, 'letzter_abruf' => null, 'letzter_fehler' => null]);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $k, string $d = '') => $this->config[$k] ?? $d);
		$appConfig->method('setValueString')->willReturnCallback(function (string $app, string $k, string $v): bool {
			$this->config[$k] = $v;
			return true;
		});
		// Ohne Konstruktor: eine Attrappe von IDBConnection braucht Doctrine, das hier fehlt (db nur für die Anker-Tabelle)
		$r = new \ReflectionClass(CraServer::class);
		$s = $r->newInstanceWithoutConstructor();
		foreach (['lizenz' => $lizenz, 'anker' => $anker, 'inhalte' => $inhalte, 'appConfig' => $appConfig, 'zeit' => $this->createMock(ITimeFactory::class),
			'kanaele' => $this->createMock(KanalRepo::class), 'protokoll' => $this->createMock(ProtokollDienst::class)] as $feld => $wert) {
			$r->getProperty($feld)->setValue($s, $wert);
		}
		return $s;
	}

	public function testGepflegtesProfilNurMitBaustein(): void {
		$paket = ['cra' => CraProfil::lokal()['cra']];
		self::assertNull($this->server([], $paket)->profil());
		$p = $this->server(['cra'], $paket)->profil();
		self::assertNotNull($p);
		self::assertSame('2027-01-15', $p['stand']);
		self::assertSame('3', $p['version']);
		$n = CraProfil::normalisieren($p, 'signiert');
		self::assertSame('signiert', $n['quelle']);
		self::assertSame(72, $n['schwachstelle']['meldung_stunden']);
	}

	public function testUngueltigeLieferungGiltNicht(): void {
		$paket = ['cra' => CraProfil::lokal()['cra']];
		$paket['cra']['vorfall']['abschluss_monate'] = 0;
		self::assertNull($this->server(['cra'], $paket)->profil());
		self::assertNull($this->server(['cra'], ['etwas' => 'anderes'])->profil());
		self::assertNull($this->server(['cra'], null)->profil());
	}

	public function testAnkerNurMitBausteinSchalterUndPaket(): void {
		self::assertFalse($this->server([])->moeglich());
		$this->config['cra_server'] = 'an';
		self::assertFalse($this->server(['cra'], null, false)->moeglich());
		unset($this->config['cra_server']);
		$s = $this->server(['cra']);
		// Prüfung CRA-7: aus, bis ein Admin einschaltet
		self::assertFalse($s->moeglich());
		$s->schalten(true, 'admin');
		self::assertTrue($s->moeglich());
		$s->schalten(false, 'admin');
		self::assertFalse($s->moeglich());
		self::assertSame('aus', $this->config['cra_server']);
	}

	public function testHashBindetAlleTeileUndBrauchtDasSalz(): void {
		$h = CraServer::hash('aa', 'MS-AAAA-BBBB', 'fw', 1000);
		self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $h);
		self::assertSame($h, CraServer::hash('aa', 'MS-AAAA-BBBB', 'fw', 1000));
		self::assertNotSame($h, CraServer::hash('ab', 'MS-AAAA-BBBB', 'fw', 1000));
		self::assertNotSame($h, CraServer::hash('aa', 'MS-AAAA-BBBC', 'fw', 1000));
		self::assertNotSame($h, CraServer::hash('aa', 'MS-AAAA-BBBB', 'mel', 1000));
		self::assertNotSame($h, CraServer::hash('aa', 'MS-AAAA-BBBB', 'fw', 1001));
	}

	/** Tageskopf (benannte Ketten: ein Platz je Tag): Quittung gilt nur für einen Hash, der im Kopf steht. */
	public function testTageskopf(): void {
		$a = str_repeat('a', 64);
		$b = str_repeat('b', 64);
		$kopf = CraServer::kopf('2027-01-15', [$a, $b]);
		self::assertNotSame($kopf, CraServer::kopf('2027-01-15', [$b, $a]));
		self::assertNotSame($kopf, CraServer::kopf('2027-01-16', [$a, $b]));
		$s = $this->server(['cra']);
		$beleg = (string)json_encode(['umschlag' => 'gut', 'hashes' => [$a, $b]]);
		self::assertNotNull($s->belegZeit($beleg, '2027-01-15', $b));
		self::assertSame([['cra', '2027-01-15', CraServer::SEQ, $kopf]], $this->geprueft);
		self::assertNull($s->belegZeit($beleg, '2027-01-15', str_repeat('c', 64)), 'Hash nicht im Kopf');
		self::assertNull($s->belegZeit((string)json_encode(['umschlag' => 'schlecht', 'hashes' => [$a]]), '2027-01-15', $a));
		self::assertNull($s->belegZeit('{"umschlag":"gut","hashes":[1]}', '2027-01-15', $a));
		self::assertNull($s->belegZeit('kaputt', '2027-01-15', $a));
	}
}
