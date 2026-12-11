<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Db;

use OCP\DB\IResult;

/**
 * Typsichere Hilfen für Datenbankzeilen. SQLite, MariaDB und PostgreSQL liefern Zahlen mal als int, mal als string;
 * hier wird einheitlich umgewandelt.
 *
 * @psalm-api
 */
final class Zeile {
	/** @return list<array<string, mixed>> */
	public static function alle(IResult $r): array {
		$zeilen = [];
		while (($z = $r->fetch()) !== false) {
			$zeilen[] = $z;
		}
		$r->closeCursor();
		return $zeilen;
	}

	/** @return array<string, mixed>|null */
	public static function eine(IResult $r): ?array {
		$z = $r->fetch();
		$r->closeCursor();
		if (!is_array($z)) {
			return null;
		}
		/** @var array<string, mixed> $z */
		return $z;
	}

	/** @param array<string, mixed> $z */
	public static function int(array $z, string $feld): int {
		/** @var mixed $v */
		$v = $z[$feld] ?? 0;
		return is_numeric($v) ? (int)$v : 0;
	}

	/** @param array<string, mixed> $z */
	public static function str(array $z, string $feld): string {
		/** @var mixed $v */
		$v = $z[$feld] ?? '';
		return is_scalar($v) ? (string)$v : '';
	}

	/** @param array<string, mixed> $z */
	public static function strN(array $z, string $feld): ?string {
		/** @var mixed $v */
		$v = $z[$feld] ?? null;
		if ($v === null || $v === '') {
			return null;
		}
		return is_scalar($v) ? (string)$v : null;
	}

	/** @param array<string, mixed> $z */
	public static function intN(array $z, string $feld): ?int {
		/** @var mixed $v */
		$v = $z[$feld] ?? null;
		return is_numeric($v) ? (int)$v : null;
	}

	/** @param array<string, mixed> $z */
	public static function bool(array $z, string $feld): bool {
		return self::int($z, $feld) !== 0;
	}
}
