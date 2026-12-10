<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

/** Chiffrat kaputt, falscher Schlüssel oder falsches Format. Nachricht ist ein Kürzel ohne Inhalt. *
 * @psalm-api
 */
class KryptoFehler extends \RuntimeException {
}
