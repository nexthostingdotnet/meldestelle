<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

/**
 * Rechnen mit Tagesdaten 'YYYY-MM-DD' (UTC, ohne Uhrzeit). Reine Funktionen, damit Fristen testbar sind.
 *
 * @psalm-api
 */
final class Tage {
	public static function ausZeit(int $zeit): string {
		return gmdate('Y-m-d', $zeit);
	}

	public static function gueltig(?string $tag): bool {
		if ($tag === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $tag, $m) !== 1) {
			return false;
		}
		return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
	}

	public static function plusTage(string $tag, int $n): string {
		$d = (new \DateTimeImmutable($tag . ' 00:00:00', new \DateTimeZone('UTC')))->modify(($n >= 0 ? '+' : '') . $n . ' days');
		if ($d === false) {
			throw new \InvalidArgumentException('tag');
		}
		return $d->format('Y-m-d');
	}

	/** Werktage Mo–Fr (Feiertage werden nicht abgezogen: die Frist endet eher zu früh als zu spät). */
	public static function plusWerktage(string $tag, int $n): string {
		$d = new \DateTimeImmutable($tag . ' 00:00:00', new \DateTimeZone('UTC'));
		$gezaehlt = 0;
		while ($gezaehlt < $n) {
			$d = $d->modify('+1 day');
			if ((int)$d->format('N') <= 5) {
				$gezaehlt++;
			}
		}
		return $d->format('Y-m-d');
	}

	/** Monate addieren mit Monatsende-Regel: 30.11. + 3 Monate = 28./29.02., 31.01. + 1 Monat = 28./29.02. */
	public static function plusMonate(string $tag, int $n): string {
		[$j, $m, $t] = array_map('intval', explode('-', $tag));
		$gesamt = $j * 12 + ($m - 1) + $n;
		$nj = intdiv($gesamt, 12);
		$nm = $gesamt % 12 + 1;
		$letzter = (int)(new \DateTimeImmutable(sprintf('%04d-%02d-01', $nj, $nm), new \DateTimeZone('UTC')))->format('t');
		return sprintf('%04d-%02d-%02d', $nj, $nm, min($t, $letzter));
	}

	public static function plusJahre(string $tag, int $n): string {
		return self::plusMonate($tag, 12 * $n);
	}

	/** Tage von $a bis $b (negativ, wenn $b vor $a liegt). */
	public static function abstand(string $a, string $b): int {
		$da = new \DateTimeImmutable($a . ' 00:00:00', new \DateTimeZone('UTC'));
		$db = new \DateTimeImmutable($b . ' 00:00:00', new \DateTimeZone('UTC'));
		return intdiv($db->getTimestamp() - $da->getTimestamp(), 86400);
	}
}
