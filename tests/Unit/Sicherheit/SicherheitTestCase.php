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
use OCA\Meldestelle\Db\SchluesselRepo;
use OCA\Meldestelle\Lizenz\Lizenz;
use OCA\Meldestelle\Plus\Plus;
use OCA\Meldestelle\Service\FallDienst;
use OCA\Meldestelle\Service\Fehler;
use OCA\Meldestelle\Service\Krypto;
use OCA\Meldestelle\Service\LoeschRegel;
use OCA\Meldestelle\Service\ProfilDienst;
use OCA\Meldestelle\Service\SchluesselDienst;
use OCA\Meldestelle\Service\ZugriffDienst;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;

/**
 * Gemeinsame Bausteine der Angriffstests aus den Sicherheitsprüfungen 2 und 3: Dienste mit Attrappen bauen
 * (fehlende Abhängigkeiten werden automatisch zu Attrappen), Kanal, Rolle, Fall, mitgeschriebene Benachrichtigungen.
 */
abstract class SicherheitTestCase extends TestCase {
	protected const JETZT = 1796778123; // 2026-12-09, 01:02:03 UTC

	/** @var array<string, object> */
	protected array $teile = [];
	/** @var list<string> */
	protected array $gesendet = [];
	/** @var list<string> */
	protected array $betreffe = [];
	/** @var array<string, mixed> */
	protected array $werte = [];
	protected bool $plus = false;

	protected function setUp(): void {
		$this->teile = [];
		$this->gesendet = [];
		$this->betreffe = [];
		$this->werte = [];
		$this->plus = false;
		$zeit = $this->createMock(ITimeFactory::class);
		$zeit->method('getTime')->willReturn(self::JETZT);
		$this->teile[ITimeFactory::class] = $zeit;
		$lizenz = $this->createMock(Lizenz::class);
		$lizenz->method('hat')->willReturnCallback(fn () => $this->plus);
		$this->teile[Plus::class] = new Plus($lizenz);
		$this->teile[ProfilDienst::class] = new ProfilDienst();
		$this->teile[LoeschRegel::class] = new LoeschRegel();
	}

	/**
	 * @template T of object
	 * @param class-string<T> $klasse
	 * @return T
	 */
	protected function baue(string $klasse): object {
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

	protected function kanal(string $ort = Kanal::ORT_BEARBEITER): Kanal {
		$k = new Kanal();
		$k->id = 7;
		$k->name = 'Kanal';
		$k->profil = 'de';
		$k->schluesselOrt = $ort;
		$k->pkKanal = Krypto::b64(Krypto::schluesselpaar()['pk']);
		$k->gen = 3;
		$k->einstellungen = ['verzoegerung' => false];
		return $k;
	}

	protected function rolle(string $uid, string $rolle, string $status = Rolle::AKTIV): Rolle {
		$r = new Rolle();
		$r->id = crc32($uid) % 1000;
		$r->kanalId = 7;
		$r->userId = $uid;
		$r->rolle = $rolle;
		$r->status = $status;
		return $r;
	}

	protected function fall(int $id = 5): Fall {
		$f = new Fall();
		$f->id = $id;
		$f->kanalId = 7;
		$f->nummer = 'MS-AAAA-000' . $id;
		$f->eingangTag = '2026-01-10';
		return $f;
	}

	/** @var list<string> Nutzer ohne (aktives) Konto */
	protected array $ohneKonto = [];
	/** @var list<int> Zeitpunkte der Benachrichtigungen */
	protected array $glockenZeiten = [];

	/** Benachrichtigungen mitschreiben (Empfänger und Betreff). */
	protected function glocke(): void {
		$n = $this->createMock(INotification::class);
		foreach (['setApp', 'setObject'] as $m) {
			$n->method($m)->willReturnSelf();
		}
		$n->method('setDateTime')->willReturnCallback(function (\DateTime $z) use ($n): INotification {
			$this->glockenZeiten[] = $z->getTimestamp();
			return $n;
		});
		$n->method('setSubject')->willReturnCallback(function (string $s) use ($n): INotification {
			$this->betreffe[] = $s;
			return $n;
		});
		$n->method('setUser')->willReturnCallback(function (string $u) use ($n): INotification {
			$this->gesendet[] = $u;
			return $n;
		});
		$man = $this->createMock(IManager::class);
		$man->method('createNotification')->willReturn($n);
		$this->teile[IManager::class] = $man;
		$admin = $this->createMock(IUser::class);
		$admin->method('getUID')->willReturn('admin');
		$admin->method('isEnabled')->willReturn(true);
		$gruppe = $this->createMock(IGroup::class);
		$gruppe->method('getUsers')->willReturn([$admin]);
		$gm = $this->createMock(IGroupManager::class);
		$gm->method('get')->willReturn($gruppe);
		$this->teile[IGroupManager::class] = $gm;
		$konto = $this->createMock(IUser::class);
		$konto->method('isEnabled')->willReturn(true);
		$nutzer = $this->createMock(\OCP\IUserManager::class);
		$nutzer->method('get')->willReturnCallback(fn (string $u): ?IUser => in_array($u, $this->ohneKonto, true) ? null : $konto);
		$this->teile[\OCP\IUserManager::class] = $nutzer;
	}

	protected function appWerte(): void {
		$app = $this->createMock(IAppConfig::class);
		$app->method('getValueArray')->willReturnCallback(function (string $a, string $s): array {
			$v = $this->werte[$s] ?? [];
			return is_array($v) ? $v : [];
		});
		$app->method('setValueArray')->willReturnCallback(function (string $a, string $s, array $v): bool {
			$this->werte[$s] = $v;
			return true;
		});
		$this->teile[IAppConfig::class] = $app;
	}

	/** @param list<Rolle> $rollen */
	protected function kanalRepo(Kanal $k, array $rollen): KanalRepo {
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('finde')->willReturn($k);
		$kanaele->method('rollenVonKanal')->willReturn($rollen);
		$kanaele->method('genGesperrt')->willReturnCallback(fn (int $id, string $zweck): int => $k->genFuer($zweck));
		$this->teile[KanalRepo::class] = $kanaele;
		return $kanaele;
	}

	/** Schlüsseldienst für einen Wechsel durch anna; der Beweis gilt (HMAC-Attrappe liefert immer dasselbe). */
	protected function wechselDienst(Kanal $k, array $rollen, array $mitSchluessel): SchluesselDienst {
		$zugriff = $this->createMock(ZugriffDienst::class);
		$zugriff->method('kanal')->willReturn($k);
		$zugriff->method('sichtbareFaelle')->willReturn([]);
		$this->teile[ZugriffDienst::class] = $zugriff;
		$this->kanalRepo($k, $rollen);
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('vonKanal')->willReturn([]);
		$faelle->method('huellenVonKanal')->willReturn([]);
		$faelle->method('transaktion')->willReturnCallback(fn (callable $f) => $f());
		$this->teile[FallRepo::class] = $faelle;
		$repo = $this->createMock(SchluesselRepo::class);
		$repo->method('nutzer')->willReturnCallback(fn (string $u) => in_array($u, $mitSchluessel, true) ? ['pk' => 'x'] : null);
		$this->teile[SchluesselRepo::class] = $repo;
		$crypto = $this->createMock(\OCP\Security\ICrypto::class);
		$crypto->method('calculateHMAC')->willReturn('y');
		$this->teile[\OCP\Security\ICrypto::class] = $crypto;
		return $this->baue(SchluesselDienst::class);
	}

	protected function huelle(): string {
		return Krypto::versiegeln(random_bytes(32), Krypto::schluesselpaar()['pk']);
	}

	protected function fehler(callable $f): Fehler {
		try {
			$f();
		} catch (Fehler $e) {
			return $e;
		}
		self::fail('Fehler erwartet');
	}

	/** @var list<string> Nutzer, die den Fall nicht mehr teilen dürfen (Rolle weg) */
	protected array $ohneTeilen = [];
	/** @var list<string> vom Fall ausgeschlossene Nutzer (für FallRepo::ausgeschlossen) */
	protected array $ausgeschlosseneNutzer = [];
	/** @var array<string, int> Beginn der Teilen-Rolle je Nutzer (Standard 50, also vor dem Ausschluss um 100) */
	protected array $teilenSeitWerte = [];

	protected function fallDienst(Fall $f, array $eintraege, array $anhaenge): FallDienst {
		$zugriff = $this->createMock(ZugriffDienst::class);
		$zugriff->method('fall')->willReturn($f);
		$zugriff->method('heute')->willReturn('2026-12-09');
		$zugriff->method('darfFall')->willReturnCallback(fn (string $u) => !in_array($u, $this->ohneTeilen, true));
		$zugriff->method('teilenSeit')->willReturnCallback(fn (string $u) => in_array($u, $this->ohneTeilen, true) ? null : ($this->teilenSeitWerte[$u] ?? 50));
		$this->teile[ZugriffDienst::class] = $zugriff;
		$this->kanalRepo($this->kanal(), [$this->rolle('anna', Rolle::BEARBEITER), $this->rolle('bert', Rolle::BEARBEITER)]);
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('eintraege')->willReturn($eintraege);
		$faelle->method('anhaenge')->willReturn($anhaenge);
		$faelle->method('eintragLoeschen')->willReturn(true);
		$faelle->method('anhangLoeschen')->willReturn(true);
		$faelle->method('ausschlussAufheben')->willReturn(true);
		$faelle->method('ausschluesse')->willReturn([['user_id' => 'bert', 'grund_art' => 'durch_andere', 'von' => 'anna', 'seit' => 100]]);
		$faelle->method('ausgeschlossen')->willReturnCallback(fn (int $id, string $u) => in_array($u, $this->ausgeschlosseneNutzer, true));
		$this->teile[FallRepo::class] = $faelle;
		$konto = $this->createMock(IUser::class);
		$konto->method('isEnabled')->willReturn(true);
		$this->teile[\OCP\IUserManager::class] = $this->createMock(\OCP\IUserManager::class);
		$this->teile[\OCP\IUserManager::class]->method('get')->willReturn($konto);
		if (!isset($this->teile[\OCA\Meldestelle\Service\AusschlussAntrag::class])) {
			$antraege = $this->createMock(\OCA\Meldestelle\Service\AusschlussAntrag::class);
			$antraege->method('gesperrt')->willReturnCallback(fn (int $fall, string $ziel, callable $tun): mixed => $tun());
			$this->teile[\OCA\Meldestelle\Service\AusschlussAntrag::class] = $antraege;
		}
		return $this->baue(FallDienst::class);
	}
}
