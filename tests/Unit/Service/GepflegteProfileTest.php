<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Tests\Unit\Service;

use OCA\Meldestelle\Lizenz\Inhalte;
use OCA\Meldestelle\Plus\GepflegteInhalte;
use OCA\Meldestelle\Service\NachweisDienst;
use OCA\Meldestelle\Service\ProfilDienst;
use OCA\Meldestelle\Service\ProfilPruefung;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Gepflegte Länderprofile (Inhaltspaket „laenderprofile“, Plus „fristen“): strenge Prüfung, Rückfall auf die
 * eingebauten Profile, nie älter als eingebaut.
 */
class GepflegteProfileTest extends TestCase {
	private const PAKET = '/lizenz-server/src/inhalte/meldestelle/laenderprofile/0001.json';

	/** @return array<array-key, mixed> */
	private static function paket(): array {
		$datei = dirname(__DIR__, 5) . self::PAKET;
		if (!is_file($datei)) {
			self::markTestSkipped('Paketdatei nicht in dieser Kopie');
		}
		$j = json_decode((string)file_get_contents($datei), true);
		self::assertIsArray($j);
		self::assertIsArray($j['inhalt']);
		return $j['inhalt'];
	}

	/** @return array<string, array{array<string, mixed>}> */
	private static function eingebaut(): array {
		$aus = [];
		foreach (ProfilDienst::LAENDER as $land) {
			$aus[$land] = ProfilDienst::eingebaut($land);
		}
		return $aus;
	}

	public function testAlleEingebautenProfileBestehenDiePruefung(): void {
		foreach (self::eingebaut() as $land => $p) {
			self::assertTrue(ProfilPruefung::profilGueltig($land, $p), $land);
		}
		self::assertTrue(ProfilPruefung::paketGueltig(['laender' => self::eingebaut()]));
	}

	public function testPaketDesLizenzserversIstGueltig(): void {
		$q = new GepflegteInhalte();
		self::assertSame(['laenderprofile' => 'fristen', 'cra_fristen' => 'cra'], $q->inhaltPakete());
		self::assertTrue($q->inhaltPruefen('laenderprofile', self::paket()));
		self::assertFalse($q->inhaltPruefen('anderes', self::paket()));
		// Das Länderpaket ist kein CRA-Profil und umgekehrt
		self::assertFalse($q->inhaltPruefen('cra_fristen', self::paket()));
		$cra = dirname(__DIR__, 5) . '/lizenz-server/src/inhalte/meldestelle/cra_fristen/0001.json';
		if (is_file($cra)) {
			$j = json_decode((string)file_get_contents($cra), true);
			self::assertIsArray($j);
			self::assertIsArray($j['inhalt'] ?? null);
			self::assertTrue($q->inhaltPruefen('cra_fristen', $j['inhalt']));
			self::assertFalse($q->inhaltPruefen('laenderprofile', $j['inhalt']));
		}
	}

	/** @return array<string, array{\Closure(array<string, mixed>): array<string, mixed>}> */
	public static function manipulationen(): array {
		return [
			'zusätzlicher Schlüssel' => [static fn (array $p): array => $p + ['boese' => 1]],
			'Pflichtfeld fehlt' => [static function (array $p): array {
				unset($p['loeschung']);
				return $p;
			}],
			'Land falsch' => [static fn (array $p): array => ['land' => 'xx'] + $p],
		];
	}

	/** @param \Closure(array<string, mixed>): array<string, mixed> $f */
	#[DataProvider('manipulationen')]
	public function testManipuliertesProfilWirdAbgelehnt(\Closure $f): void {
		$p = ProfilDienst::eingebaut('de');
		self::assertFalse(ProfilPruefung::profilGueltig('de', $f($p)));
		self::assertFalse(ProfilPruefung::paketGueltig(['laender' => ['de' => $f($p)]]));
	}

	public function testUnbekanntesLandUndFremdeFormAbgelehnt(): void {
		self::assertFalse(ProfilPruefung::paketGueltig(['laender' => ['zz' => ProfilDienst::eingebaut('de')]]));
		self::assertFalse(ProfilPruefung::paketGueltig(['laender' => self::eingebaut(), 'mehr' => true]));
		self::assertFalse(ProfilPruefung::paketGueltig([]));
	}

	public function testUnsichereLinksAbgelehnt(): void {
		$p = ProfilDienst::eingebaut('fr');
		self::assertIsArray($p['externe_stellen']);
		self::assertNotSame([], $p['externe_stellen']);
		foreach (['http://www.cnil.fr', 'javascript:alert(1)', 'https://x.test/"onmouseover=1', 'https://x.test/ a', ''] as $url) {
			$q = $p;
			/** @psalm-suppress MixedArrayAssignment */
			$q['externe_stellen'][0]['url'] = $url;
			self::assertFalse(ProfilPruefung::profilGueltig('fr', $q), $url);
		}
		self::assertTrue(ProfilPruefung::profilGueltig('fr', $p));
	}

	public function testProfilDienstNimmtGepflegtesNurWennGueltigUndNichtAelter(): void {
		$alt = ProfilDienst::eingebaut('de');
		$neu = $alt;
		$neu['stand'] = '2099-01-01';
		$inhalte = $this->createMock(Inhalte::class);
		$inhalte->method('aktuell')->willReturn(['laender' => ['de' => $neu] + self::eingebaut()]);
		$d = new ProfilDienst($inhalte);
		self::assertSame('plus', $d->profil('de')['herkunft']);
		self::assertSame('2099-01-01', $d->profil('de')['stand']);

		// älterer Stand als eingebaut: eingebautes Profil
		$aelter = $alt;
		$aelter['stand'] = '2000-01-01';
		$inhalte = $this->createMock(Inhalte::class);
		$inhalte->method('aktuell')->willReturn(['laender' => ['de' => $aelter] + self::eingebaut()]);
		self::assertSame('app', (new ProfilDienst($inhalte))->profil('de')['herkunft']);

		// ungültiges Profil im (gültig signierten) Paket: eingebautes Profil
		$kaputt = $neu;
		unset($kaputt['loeschung']);
		$inhalte = $this->createMock(Inhalte::class);
		$inhalte->method('aktuell')->willReturn(['laender' => ['de' => $kaputt]]);
		self::assertSame('app', (new ProfilDienst($inhalte))->profil('de')['herkunft']);

		// Paket weg oder Fehler beim Lesen: eingebautes Profil
		$inhalte = $this->createMock(Inhalte::class);
		$inhalte->method('aktuell')->willThrowException(new \RuntimeException('weg'));
		self::assertSame('app', (new ProfilDienst($inhalte))->profil('de')['herkunft']);
		self::assertSame('app', (new ProfilDienst())->profil('de')['herkunft']);
	}

	public function testNachweisKopfHaengtAnAllenFeldern(): void {
		$d = str_repeat('a', 64);
		$k = NachweisDienst::kopf(str_repeat('0', 64), '2026-12-10', 1, 5, 9, 5, $d);
		self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $k);
		foreach ([
			NachweisDienst::kopf(str_repeat('1', 64), '2026-12-10', 1, 5, 9, 5, $d),
			NachweisDienst::kopf(str_repeat('0', 64), '2026-12-11', 1, 5, 9, 5, $d),
			NachweisDienst::kopf(str_repeat('0', 64), '2026-12-10', 2, 5, 9, 5, $d),
			NachweisDienst::kopf(str_repeat('0', 64), '2026-12-10', 1, 6, 9, 5, $d),
			NachweisDienst::kopf(str_repeat('0', 64), '2026-12-10', 1, 5, 8, 5, $d),
			NachweisDienst::kopf(str_repeat('0', 64), '2026-12-10', 1, 5, 9, 4, $d),
			NachweisDienst::kopf(str_repeat('0', 64), '2026-12-10', 1, 5, 9, 5, str_repeat('b', 64)),
		] as $anders) {
			self::assertNotSame($k, $anders);
		}
	}
	/** Prüfung Plus-Server, Befund 6: gepflegte Profile verkürzen nie Löschfristen und ändern die Löschregel nicht. */
	public function testGepflegtesProfilVerkuerztKeineLoeschfristen(): void {
		foreach (['de', 'at'] as $land) {
			$ein = ProfilDienst::eingebaut($land);
			$neu = $ein;
			$neu['stand'] = '2099-01-01';
			$neu['loeschung']['jahre'] = 1;
			$neu['loeschung']['ohne_untersuchung_monate'] = 1;
			$neu['loeschung']['ausserhalb_monate'] = 0;
			$neu['loeschung']['regel'] = 'ohne_untersuchung';
			$neu['protokoll_aufbewahrung_jahre'] = 1;
			$neu['bestaetigung']['tage'] = 5;
			$inhalte = $this->createMock(Inhalte::class);
			$inhalte->method('aktuell')->willReturn(['laender' => [$land => $neu] + self::eingebaut()]);
			$p = (new ProfilDienst($inhalte))->profil($land);
			self::assertSame('plus', $p['herkunft']);
			self::assertSame(5, $p['bestaetigung']['tage'], 'Erinnerungsfristen kommen unverändert');
			self::assertSame($ein['loeschung']['regel'], $p['loeschung']['regel']);
			foreach (['jahre' => 3, 'ohne_untersuchung_monate' => 3, 'ausserhalb_monate' => 2] as $k => $standard) {
				self::assertSame($ein['loeschung'][$k] ?? $standard, $p['loeschung'][$k], $land . ' ' . $k);
			}
			self::assertSame($ein['protokoll_aufbewahrung_jahre'], $p['protokoll_aufbewahrung_jahre']);
		}
		// längere Frist darf kommen
		$ein = ProfilDienst::eingebaut('at');
		$p = ProfilDienst::loeschWerteSichern(['loeschung' => ['jahre' => 99], 'protokoll_aufbewahrung_jahre' => 9] + $ein, $ein);
		self::assertSame(99, $p['loeschung']['jahre']);
		self::assertSame(9, $p['protokoll_aufbewahrung_jahre']);
	}

	/** Befund 4: Die Zeit jedes Eintrags steht im Tages-Digest. */
	public function testNachweisDigestHaengtAnZeitUndHash(): void {
		$e = [5 => ['zeit' => 100, 'hash' => str_repeat('a', 64)], 3 => ['zeit' => 90, 'hash' => str_repeat('b', 64)]];
		$d = NachweisDienst::digest($e);
		self::assertSame($d, NachweisDienst::digest([3 => $e[3], 5 => $e[5]]), 'Reihenfolge egal (nach ID)');
		self::assertNotSame($d, NachweisDienst::digest([5 => ['zeit' => 101, 'hash' => str_repeat('a', 64)], 3 => $e[3]]));
		self::assertNotSame($d, NachweisDienst::digest([5 => ['zeit' => 100, 'hash' => str_repeat('c', 64)], 3 => $e[3]]));
		self::assertNotSame($d, NachweisDienst::digest([5 => $e[5]]));
	}
}
