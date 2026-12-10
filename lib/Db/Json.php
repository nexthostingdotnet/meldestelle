<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Db;

/** JSON in Textspalten (keine JSON-Spaltentypen, damit alle drei Datenbanken gleich laufen). *
 * @psalm-api
 */
final class Json {
	/** @return array<string, mixed> */
	public static function objekt(?string $text): array {
		if ($text === null || $text === '') {
			return [];
		}
		try {
			$v = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return [];
		}
		if (!is_array($v)) {
			return [];
		}
		return array_combine(array_map('strval', array_keys($v)), array_values($v));
	}

	/** @param array<array-key, mixed> $wert */
	public static function text(array $wert): string {
		return json_encode($wert, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
	}
}
