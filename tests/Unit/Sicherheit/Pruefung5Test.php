<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Tests\Unit\Sicherheit;

use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\Rolle;
use OCA\Meldestelle\Service\AusschlussAntrag;
use OCA\Meldestelle\Service\Benachrichtigung;
use OCA\Meldestelle\Service\KanalDienst;
use OCA\Meldestelle\Service\ProtokollDienst;
use OCP\IAppConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Fünfte Sicherheitsprüfung (PRUEFUNG-SICHERHEIT-5), Befunde zur Meldestelle: 113 und die Meldestellen-Punkte aus
 * Sammelpunkt 123. Je Nummer ein Test, der den Angriff nachstellt.
 *
 * Lage wie in Prüfung 3/4: bert wurde um 100 von anna ausgeschlossen; Rollen beginnen standardmäßig um 50.
 */
class Pruefung5Test extends SicherheitTestCase {
	/** @var list<string> */
	private array $sperrLog = [];

	private function antragsLage(): void {
		$this->appWerte();
		$this->teile[AusschlussAntrag::class] = $this->baue(AusschlussAntrag::class);
	}

	// ---- Nr. 113: Das Zweitkonto stellt den Antrag, das Altkonto bestätigt ----

	public function testNr113ZweitkontoStelltKeinenAntrag(): void {
		$this->antragsLage();
		$ben = $this->createMock(Benachrichtigung::class);
		$ben->expects(self::once())->method('ausschlussAntrag')->with(self::anything(), self::anything(), 'carl', 'bert');
		$this->teile[Benachrichtigung::class] = $ben;
		$d = $this->fallDienst($this->fall(), [], []);
		/** @var FallRepo&\PHPUnit\Framework\MockObject\MockObject $faelle */
		$faelle = $this->teile[FallRepo::class];
		$faelle->expects(self::never())->method('ausschlussAufheben');
		$this->teilenSeitWerte = ['zweitkonto' => 150];

		self::assertSame('zweite_person_neu', $this->fehler(fn () => $d->ausschlussAufheben('zweitkonto', 5, 'bert'))->kuerzel);
		self::assertNull($this->baue(AusschlussAntrag::class)->von(5, 'bert', 100), 'kein Antrag gespeichert');
		// das Altkonto (carl, seit 50) kann danach nicht „bestätigen“, es stellt nur selbst einen Antrag
		self::assertFalse($d->ausschlussAufheben('carl', 5, 'bert'));
	}

	public function testNr113AlterAntragEinesNeuenKontosZaehltNicht(): void {
		$this->antragsLage();
		// Antrag stammt noch aus der Zeit vor dem Fix (oder wurde direkt eingetragen)
		$this->baue(AusschlussAntrag::class)->stellen(5, 'bert', 100, 'zweitkonto');
		$this->teilenSeitWerte = ['zweitkonto' => 150];
		$d = $this->fallDienst($this->fall(), [], []);
		/** @var FallRepo&\PHPUnit\Framework\MockObject\MockObject $faelle */
		$faelle = $this->teile[FallRepo::class];
		$faelle->expects(self::never())->method('ausschlussAufheben');

		self::assertFalse($d->ausschlussAufheben('carl', 5, 'bert'), 'carl bestätigt nicht, sondern beantragt neu');
		self::assertSame('carl', $this->baue(AusschlussAntrag::class)->von(5, 'bert', 100));
	}

	// ---- Nr. 123 (Meldestelle): neu angelegtes Konto des Ausschließenden hebt allein auf ----

	public function testNr123NeuesKontoDesAusschliessendenHebtNichtAllein(): void {
		$this->antragsLage();
		$d = $this->fallDienst($this->fall(), [], []);
		/** @var FallRepo&\PHPUnit\Framework\MockObject\MockObject $faelle */
		$faelle = $this->teile[FallRepo::class];
		$faelle->expects(self::never())->method('ausschlussAufheben');
		// anna wurde gelöscht und neu angelegt: Rollen fallen beim Löschen weg, die neue Rolle beginnt nach dem Ausschluss
		$this->teilenSeitWerte = ['anna' => 150];
		self::assertSame('zweite_person_neu', $this->fehler(fn () => $d->ausschlussAufheben('anna', 5, 'bert'))->kuerzel);
	}

	public function testNr123AusschliessendeMitAlterRolleHebtWeiterAllein(): void {
		$this->antragsLage();
		$d = $this->fallDienst($this->fall(), [], []);
		self::assertTrue($d->ausschlussAufheben('anna', 5, 'bert'));
	}

	// ---- Nr. 123 (Meldestelle): Anträge ohne Sperre gelesen und geschrieben ----

	private function sperren(int $fehlversuche = 0): void {
		$sperren = $this->createMock(ILockingProvider::class);
		$sperren->method('acquireLock')->willReturnCallback(function (string $pfad, int $art) use (&$fehlversuche): void {
			if ($fehlversuche-- > 0) {
				$this->sperrLog[] = "besetzt $pfad";
				throw new LockedException($pfad);
			}
			$this->sperrLog[] = "auf $pfad " . ($art === ILockingProvider::LOCK_EXCLUSIVE ? 'x' : 's');
		});
		$sperren->method('releaseLock')->willReturnCallback(function (string $pfad): void {
			$this->sperrLog[] = "frei $pfad";
		});
		$this->teile[ILockingProvider::class] = $sperren;
	}

	public function testNr123SchreibenNurUnterSperreUndFrischGelesen(): void {
		$this->sperren();
		$this->appWerte();
		/** @var IAppConfig&\PHPUnit\Framework\MockObject\MockObject $app */
		$app = $this->teile[IAppConfig::class];
		$app->expects(self::exactly(2))->method('clearCache')->willReturnCallback(function (): void {
			$this->sperrLog[] = 'frisch';
		});
		$a = $this->baue(AusschlussAntrag::class);
		$a->stellen(5, 'bert', 100, 'carl');
		$a->loeschen(5, 'bert');
		self::assertSame([
			'auf meldestelle/ausschluss_antrag x', 'frisch', 'frei meldestelle/ausschluss_antrag',
			'auf meldestelle/ausschluss_antrag x', 'frisch', 'frei meldestelle/ausschluss_antrag',
		], $this->sperrLog);
	}

	public function testNr123EntscheidungJeAusschlussGesperrtUndSperreWirdFreigegeben(): void {
		$this->sperren(1);
		$this->appWerte();
		$a = $this->baue(AusschlussAntrag::class);
		try {
			$a->gesperrt(5, 'bert', function (): void {
				throw new \RuntimeException('Abbruch');
			});
			self::fail('Abbruch erwartet');
		} catch (\RuntimeException) {
		}
		self::assertSame([
			'besetzt meldestelle/ausschluss_antrag/5:bert', 'auf meldestelle/ausschluss_antrag/5:bert x', 'frei meldestelle/ausschluss_antrag/5:bert',
		], $this->sperrLog, 'wartet auf die Sperre und gibt sie auch bei Fehler frei');
	}

	public function testNr123AufhebenUndZurueckziehenLaufenUnterDerSperreDesAusschlusses(): void {
		$gesperrt = [];
		$antraege = $this->createMock(AusschlussAntrag::class);
		$antraege->method('gesperrt')->willReturnCallback(function (int $fall, string $ziel, callable $tun) use (&$gesperrt): mixed {
			$gesperrt[] = "$fall:$ziel";
			return $tun();
		});
		$antraege->method('von')->willReturn('carl');
		$this->teile[AusschlussAntrag::class] = $antraege;
		$d = $this->fallDienst($this->fall(), [], []);
		$d->antragZurueckziehen('carl', 5, 'bert');
		self::assertTrue($d->ausschlussAufheben('dora', 5, 'bert'));
		self::assertSame(['5:bert', '5:bert'], $gesperrt);
	}

	// ---- Nr. 123 (Meldestelle): Protokoll nennt die betroffene Person nicht überall ----

	public function testNr123ProtokollNenntBetroffeneBeiRollenUndFreigaben(): void {
		$prot = $this->createMock(ProtokollDienst::class);
		$eintraege = [];
		$prot->method('schreiben')->willReturnCallback(function (int $k, ?string $n, ?string $wer, string $aktion, ?string $betrifft = null) use (&$eintraege): void {
			$eintraege[] = "$aktion:$betrifft";
		});
		$this->teile[ProtokollDienst::class] = $prot;
		$k = $this->kanal();
		$vertretung = $this->rolle('dora', Rolle::VERTRETUNG);
		$bearbeiter = $this->rolle('bert', Rolle::BEARBEITER);
		$kanaele = $this->kanalRepo($k, []);
		$kanaele->method('rolle')->willReturnCallback(fn (int $id) => $id === $vertretung->id ? $vertretung : $bearbeiter);
		$verw = $this->baue(KanalDienst::class);
		$verw->rolleEntfernen(7, $bearbeiter->id, 'admin');
		$verw->rolleZeitraum(7, $vertretung->id, '2026-12-01', '2026-12-31', 'admin');

		$d = $this->fallDienst($this->fall(), [], []);
		$d->freigabeEntfernen('anna', 5, 'carl');
		self::assertSame(['rolle:bert', 'rolle:dora', 'freigabe:carl'], $eintraege);
	}
}
