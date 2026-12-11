<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Tests\Unit\Service;

use OCA\Meldestelle\Db\Fall;
use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Notification\Hinweise;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\UnknownNotificationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Jeder Betreff der Meldestelle wird lesbar aufbereitet; gelöschte Fälle und Fremdes werden verworfen. */
class HinweiseTest extends TestCase {
	private function hinweise(?Fall $fall = null, ?\OCP\IDateTimeFormatter $format = null): Hinweise {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(fn (string $s, array $p = []) => vsprintf($s, $p));
		$l->method('n')->willReturnCallback(fn (string $a, string $b, int $n, array $p = []) => vsprintf(str_replace('%n', (string)$n, $n === 1 ? $a : $b), $p));
		$f = $this->createMock(IFactory::class);
		$f->method('get')->willReturn($l);
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('finde')->willReturn($fall);
		return new Hinweise($f, $this->createMock(IURLGenerator::class), $faelle, $format ?? $this->formatter());
	}

	private function formatter(): \OCP\IDateTimeFormatter {
		$format = $this->createMock(\OCP\IDateTimeFormatter::class);
		$format->method('formatDate')->willReturn('11 December 2026');
		return $format;
	}

	/** @return array{0: INotification, 1: \ArrayObject<string, string>} */
	private function hinweis(string $betreff, string $typ, string $id, array $parameter): array {
		$gesetzt = new \ArrayObject();
		$n = $this->createMock(INotification::class);
		$n->method('getApp')->willReturn('meldestelle');
		$n->method('getObjectType')->willReturn($typ);
		$n->method('getObjectId')->willReturn($id);
		$n->method('getSubject')->willReturn($betreff);
		$n->method('getSubjectParameters')->willReturn($parameter);
		$n->method('setParsedSubject')->willReturnCallback(function (string $s) use ($n, $gesetzt) {
			$gesetzt['betreff'] = $s;
			return $n;
		});
		$n->method('setParsedMessage')->willReturnCallback(function (string $s) use ($n, $gesetzt) {
			$gesetzt['text'] = $s;
			return $n;
		});
		return [$n, $gesetzt];
	}

	/** @return array<string, array{string, string, string, array<string, mixed>, string}> */
	public static function betreffe(): array {
		return [
			'neue Meldung' => ['neue_meldung', 'kanal', '2', ['kanal' => 'Nord'], 'Nord'],
			'Nachricht' => ['nachricht', 'fall', '5', ['nummer' => 'MS-AAAA-BBBB'], 'MS-AAAA-BBBB'],
			'Frist' => ['frist', 'fall', '5:rueckmeldung', ['nummer' => 'MS-AAAA-BBBB', 'art' => 'rueckmeldung', 'tage' => 3], 'in 3 days'],
			'Frist vorbei' => ['frist', 'fall', '5:bestaetigung', ['nummer' => 'MS-AAAA-BBBB', 'art' => 'bestaetigung', 'tage' => -1], 'has passed'],
			'Löschung bald' => ['loeschung_bald', 'kanal', '2:loeschung', ['anzahl' => 2], '2 cases'],
			'Notfall' => ['notfall', 'kanal', '2', ['kanal' => 'Nord'], 'Emergency'],
			'Drossel' => ['drossel', 'kanal', '2', ['kanal' => 'Nord'], 'paused'],
			'Schlüsselabweichung' => ['schluessel_abweichung', 'kanal', '2:abweichung', ['kanal' => 'Nord'], 'does not match'],
			'Ausweichstelle neu' => ['ausweich_neu', 'kanal', '2:ausweich:1', ['kanal' => 'Nord'], 'New alternative contact'],
			'Ausweich-Schlüssel' => ['ausweich_schluessel', 'kanal', '2:ausweich:2', ['kanal' => 'Nord'], 'has created its key'],
			'Anhang-Tagesgrenze' => ['anhang_grenze', 'kanal', '2:anhang_grenze', ['kanal' => 'Nord'], 'daily limit'],
			'Ausschluss' => ['ausschluss', 'kanal', '2:ausschluss:5:1', ['kanal' => 'Nord', 'nummer' => 'MS-AAAA-BBBB', 'von' => 'anna'], 'anna excluded a person from case MS-AAAA-BBBB'],
			'Ausschluss aufgehoben' => ['ausschluss_aufgehoben', 'kanal', '2:ausschluss:5:2', ['kanal' => 'Nord', 'nummer' => 'MS-AAAA-BBBB', 'von' => 'carl'], 'carl lifted an exclusion'],
			'Ausschluss-Antrag' => ['ausschluss_antrag', 'kanal', '2:ausschluss:5:3', ['kanal' => 'Nord', 'nummer' => 'MS-AAAA-BBBB', 'von' => 'carl'], 'carl requests lifting'],
			'Neue Rolle' => ['rolle_neu', 'kanal', '2:rolle:dora:1', ['kanal' => 'Nord', 'wer' => 'dora', 'rolle' => 'bearbeiter', 'von' => 'anna'], 'anna added dora as case handler in channel "Nord"'],
			'Fall gelöscht' => ['fall_geloescht', 'kanal', '2:fall_geloescht:MS-AAAA-BBBB', ['kanal' => 'Nord', 'nummer' => 'MS-AAAA-BBBB', 'von' => 'anna'], 'anna deleted case MS-AAAA-BBBB'],
			'Melder-Fehler' => ['melder_fehler', 'kanal', 'melder_fehler:20796', ['art' => 'TypeError'], 'report page (TypeError)'],
			'Schlüsselwechsel' => ['schluesselwechsel', 'kanal', '2:wechsel:1', ['kanal' => 'Nord', 'von' => 'anna'], 'anna changed the key of channel "Nord"'],
			'Postfach-Drossel' => ['postfach_drossel', 'kanal', '2:postfach_drossel:20796', ['kanal' => 'Nord'], 'mailbox logins are paused'],
			'Regeln geändert' => ['regeln_geaendert', 'kanal', '2:regeln:1796774400', ['kanal' => 'Nord', 'von' => 'anna'], 'anna changed the deletion or protocol rules of channel "Nord"'],
			'Außerhalb' => ['ausserhalb', 'kanal', '2:ausserhalb:5:1796774400', ['kanal' => 'Nord', 'nummer' => 'MS-AAAA-BBBB', 'von' => 'anna', 'datum' => '2026-12-11'], 'anna closed case MS-AAAA-BBBB in channel "Nord" as outside the scope'],
			'Fristuhr geändert' => ['cra_uhr', 'kanal', '2:cra_uhr:5:1796774400', ['kanal' => 'Produkte', 'nummer' => 'MS-AAAA-BBBB', 'von' => 'anna'], 'anna changed the deadline clock of case MS-AAAA-BBBB in channel "Produkte"'],
			'Wechsel empfohlen' => ['wechsel_empfohlen', 'kanal', '2:wechsel_empfohlen:kanal', ['kanal' => 'Nord'], 'change the channel key'],
		];
	}

	#[DataProvider('betreffe')]
	public function testJederBetreffWirdAufbereitet(string $betreff, string $typ, string $id, array $parameter, string $erwartet): void {
		[$n, $gesetzt] = $this->hinweis($betreff, $typ, $id, $parameter);
		$this->hinweise(new Fall())->prepare($n, 'en');
		self::assertStringContainsString($erwartet, $gesetzt['betreff'] ?? '');
	}

	/** Der Löschtag steht in der Schreibweise der Sprache der Benachrichtigung, nicht als JJJJ-MM-TT. */
	public function testLoeschtagInDerSpracheDerBenachrichtigung(): void {
		$format = $this->createMock(\OCP\IDateTimeFormatter::class);
		$format->expects(self::once())->method('formatDate')->with(self::anything(), 'long', self::anything(), self::anything())->willReturn('11 December 2026');
		[$n, $gesetzt] = $this->hinweis('ausserhalb', 'kanal', '2:ausserhalb:5:1796774400', ['kanal' => 'Nord', 'nummer' => 'MS-AAAA-BBBB', 'von' => 'anna', 'datum' => '2026-12-11']);
		$this->hinweise(new Fall(), $format)->prepare($n, 'en');
		self::assertStringContainsString('11 December 2026', $gesetzt['text'] ?? '');
		self::assertStringNotContainsString('2026-12-11', $gesetzt['text'] ?? '');
	}

	public function testZweiAusweichHinweiseUnterscheidenSich(): void {
		[$a, $ga] = $this->hinweis('ausweich_neu', 'kanal', '2:ausweich:1', ['kanal' => 'Nord']);
		[$b, $gb] = $this->hinweis('ausweich_schluessel', 'kanal', '2:ausweich:2', ['kanal' => 'Nord']);
		$h = $this->hinweise();
		$h->prepare($a, 'en');
		$h->prepare($b, 'en');
		self::assertNotSame($ga['betreff'], $gb['betreff']);
		self::assertNotSame($ga['text'], $gb['text']);
	}

	public function testGeloeschterFallWirdVerworfen(): void {
		[$n] = $this->hinweis('nachricht', 'fall', '5', ['nummer' => 'MS-AAAA-BBBB']);
		$this->expectException(UnknownNotificationException::class);
		$this->hinweise(null)->prepare($n, 'en');
	}

	public function testUnbekannterBetreffWirdVerworfen(): void {
		[$n] = $this->hinweis('gibt_es_nicht', 'kanal', '2', []);
		$this->expectException(UnknownNotificationException::class);
		$this->hinweise()->prepare($n, 'en');
	}
}
