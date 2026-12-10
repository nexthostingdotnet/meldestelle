<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Tests\Unit\Service;

use OCA\Meldestelle\Service\KanalDienst;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/** Gesamtprüfung: Personensuche für Rollen findet Anzeigename und Benutzername. */
class NutzerSucheTest extends TestCase {
	private function nutzer(string $uid, string $name): IUser {
		$u = $this->createMock(IUser::class);
		$u->method('getUID')->willReturn($uid);
		$u->method('getDisplayName')->willReturn($name);
		return $u;
	}

	private function dienst(IUserManager $m): KanalDienst {
		$r = new \ReflectionClass(KanalDienst::class);
		$args = [];
		foreach ($r->getConstructor()?->getParameters() ?? [] as $p) {
			$typ = $p->getType();
			self::assertInstanceOf(\ReflectionNamedType::class, $typ);
			/** @var class-string $name */
			$name = $typ->getName();
			$args[] = $name === IUserManager::class ? $m : $this->createMock($name);
		}
		return $r->newInstanceArgs($args);
	}

	public function testBenutzernameUndAnzeigenameOhneDoppelte(): void {
		$maria = $this->nutzer('maria.k', 'Maria Krüger');
		$m = $this->createMock(IUserManager::class);
		$m->method('search')->willReturnCallback(fn (string $s) => stripos('maria.k', $s) !== false ? ['maria.k' => $maria] : []);
		$m->method('searchDisplayName')->willReturnCallback(fn (string $s) => stripos('Maria Krüger', $s) !== false ? [$maria] : []);
		$d = $this->dienst($m);
		self::assertSame([['user_id' => 'maria.k', 'name' => 'Maria Krüger']], $d->nutzerSuchen('maria.k'), 'über den Benutzernamen');
		self::assertSame([['user_id' => 'maria.k', 'name' => 'Maria Krüger']], $d->nutzerSuchen('Krüger'), 'über den Anzeigenamen');
		self::assertSame([['user_id' => 'maria.k', 'name' => 'Maria Krüger']], $d->nutzerSuchen('Maria'), 'einmal, auch wenn beide treffen');
		self::assertSame([], $d->nutzerSuchen('  '));
	}
}
