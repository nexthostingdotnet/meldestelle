<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

/**
 * Fachlicher Fehler mit HTTP-Status und Kürzel. Die Nachricht enthält nie Inhalte, Namen oder Fallnummern.
 * Fälle, die ein Nutzer nicht sehen darf, gelten als „nicht gefunden“ (404), damit niemand Nummern abtasten kann.
 *
 * @psalm-api
 */
class Fehler extends \RuntimeException {
	public function __construct(
		public readonly int $status,
		public readonly string $kuerzel,
	) {
		parent::__construct($kuerzel);
	}

	public static function verboten(string $kuerzel = 'verboten'): self {
		return new self(403, $kuerzel);
	}

	public static function nichtGefunden(): self {
		return new self(404, 'nicht_gefunden');
	}

	public static function ungueltig(string $kuerzel): self {
		return new self(400, $kuerzel);
	}

	public static function konflikt(string $kuerzel): self {
		return new self(409, $kuerzel);
	}
}
