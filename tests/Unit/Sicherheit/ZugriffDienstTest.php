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
use OCA\Meldestelle\Service\Fehler;
use OCA\Meldestelle\Service\ZugriffDienst;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Rechte-Matrix (PLAN-A AP 5): wer darf was am Fall und am Kanal. */
class ZugriffDienstTest extends TestCase {
	private const HEUTE = 1796774400; // 2026-12-09

	/** @param list<array{0: string, 1?: ?string, 2?: ?string, 3?: string}> $rollen [rolle, von, bis, status] */
	private function dienst(array $rollen, bool $ausweichFall = false, bool $freigabe = false): array {
		$liste = [];
		foreach ($rollen as $r) {
			$x = new Rolle();
			$x->kanalId = 1;
			$x->userId = 'anna';
			$x->rolle = $r[0];
			$x->aktivVon = $r[1] ?? null;
			$x->aktivBis = $r[2] ?? null;
			$x->status = $r[3] ?? Rolle::AKTIV;
			$liste[] = $x;
		}
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('rollenVonNutzer')->willReturn($liste);
		$k = new Kanal();
		$k->id = 1;
		$kanaele->method('finde')->willReturn($k);
		$f = new Fall();
		$f->id = 5;
		$f->kanalId = 1;
		$f->ausweich = $ausweichFall;
		$faelle = $this->createMock(FallRepo::class);
		// sichtbar: wie die Datenbank – normale Fälle für normale Rollen, Ausweich-Fälle nur für die Ausweichstelle, sonst Freigabe
		$faelle->method('sichtbar')->willReturnCallback(function (string $uid, array $normal, array $ausweich) use ($f, $freigabe) {
			$ok = $f->ausweich ? in_array(1, $ausweich, true) : in_array(1, $normal, true);
			return $ok || $freigabe ? [$f] : [];
		});
		$faelle->method('freigabe')->willReturn($freigabe ? ['huelle' => null, 'bis' => '2027-01-01'] : null);
		$zeit = $this->createMock(ITimeFactory::class);
		$zeit->method('getTime')->willReturn(self::HEUTE);
		return [new ZugriffDienst($kanaele, $faelle, $zeit), $f];
	}

	/** @return array<string, array{0: list<array>, 1: bool, 2: bool, 3: list<string>}> */
	public static function fallMatrix(): array {
		return [
			'Bearbeiter' => [[['bearbeiter']], false, false, ['lesen', 'bearbeiten', 'melder', 'loeschen', 'teilen']],
			'Vertretung im Zeitraum' => [[['vertretung', '2026-12-01', '2026-12-31']], false, false, ['lesen', 'bearbeiten', 'melder']],
			'Vertretung außerhalb' => [[['vertretung', '2027-01-01', '2027-01-31']], false, false, []],
			'Prüfer' => [[['pruefer']], false, false, ['lesen']],
			'Ausweichstelle, normaler Fall' => [[['ausweich']], false, false, []],
			'Ausweichstelle, Ausweich-Fall' => [[['ausweich']], true, false, ['lesen', 'bearbeiten', 'melder', 'loeschen', 'teilen']],
			'Bearbeiter, Ausweich-Fall' => [[['bearbeiter']], true, false, []],
			'Freigabe (Dritter)' => [[], false, true, ['lesen']],
			'Unbeteiligt' => [[], false, false, []],
		];
	}

	#[DataProvider('fallMatrix')]
	public function testFallRechte(array $rollen, bool $ausweich, bool $freigabe, array $erlaubt): void {
		[$z] = $this->dienst($rollen, $ausweich, $freigabe);
		foreach (ZugriffDienst::FALL_RECHTE as $recht) {
			try {
				$z->fall('anna', 5, $recht);
				$ok = true;
			} catch (Fehler $e) {
				$ok = false;
				self::assertContains($e->status, [403, 404]);
			}
			self::assertSame(in_array($recht, $erlaubt, true), $ok, 'Recht ' . $recht);
		}
	}

	public function testUnsichtbarerFallIst404NichtVerboten(): void {
		[$z] = $this->dienst([]);
		try {
			$z->fall('anna', 5, 'lesen');
			self::fail();
		} catch (Fehler $e) {
			self::assertSame(404, $e->status, 'keine Auskunft, ob es den Fall gibt');
		}
	}

	/** @return array<string, array{0: string, 1: list<string>}> */
	public static function kanalMatrix(): array {
		return [
			'bearbeiter' => ['bearbeiter', ['lesen', 'bericht', 'protokoll', 'schluessel', 'schluessel_verwalten']],
			'vertretung' => ['vertretung', ['lesen', 'bericht', 'schluessel']],
			'pruefer' => ['pruefer', ['lesen', 'bericht', 'protokoll', 'schluessel']],
			'ausweich' => ['ausweich', ['lesen', 'schluessel_aw', 'verwalten_aw']],
		];
	}

	#[DataProvider('kanalMatrix')]
	public function testKanalRechte(string $rolle, array $erlaubt): void {
		[$z] = $this->dienst([[$rolle]]);
		$faelle = [
			'lesen' => ['lesen', 'kanal'], 'bericht' => ['bericht', 'kanal'], 'protokoll' => ['protokoll', 'kanal'],
			'schluessel' => ['schluessel', 'kanal'], 'schluessel_verwalten' => ['schluessel_verwalten', 'kanal'],
			'schluessel_aw' => ['schluessel', 'ausweich'], 'verwalten_aw' => ['schluessel_verwalten', 'ausweich'],
		];
		foreach ($faelle as $name => [$recht, $zweck]) {
			try {
				$z->kanal('anna', 1, $recht, $zweck);
				$ok = true;
			} catch (Fehler) {
				$ok = false;
			}
			self::assertSame(in_array($name, $erlaubt, true), $ok, $rolle . ': ' . $name);
		}
	}

	public function testOhneRolleKanal404(): void {
		[$z] = $this->dienst([]);
		$this->expectException(Fehler::class);
		$z->kanal('anna', 1, 'lesen');
	}

	public function testWartendeRolleGibtNochKeinenZugriff(): void {
		// wartend = Schlüssel noch nicht freigeschaltet: weder Fälle noch Kanal
		[$z] = $this->dienst([['bearbeiter', null, null, Rolle::WARTET]]);
		self::assertSame([], $z->rollenImKanal('anna', 1));
		$this->expectException(Fehler::class);
		$z->fall('anna', 5, 'lesen');
	}
}
