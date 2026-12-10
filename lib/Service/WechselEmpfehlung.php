<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\AppInfo\Application;
use OCA\Meldestelle\Db\Kanal;
use OCP\IAppConfig;

/**
 * Empfohlener Schlüsselwechsel (Prüfung 2 Nr. 39): Wer aus einem Ende-zu-Ende-Kanal entfernt wird, kennt den
 * Kanalschlüssel weiter. Gemerkt wird die Schlüssel-Generation beim Entfernen; die Empfehlung gilt, bis ein Wechsel
 * die Generation erhöht (kein eigenes Zurücksetzen nötig, auch nicht nach Notfall oder Umstellung).
 *
 * @psalm-api
 */
class WechselEmpfehlung {
	public const SCHLUESSEL = 'wechsel_empfohlen';

	public function __construct(
		private IAppConfig $appConfig,
		private Benachrichtigung $benachrichtigung,
	) {
	}

	/** Nach dem Entfernen einer Person: nur bei Ende-zu-Ende (im Server-Modus hält der Server den Schlüssel). */
	public function merken(Kanal $k, string $zweck): void {
		if ($k->ortFuer($zweck) !== Kanal::ORT_BEARBEITER || $k->pk($zweck) === null) {
			return;
		}
		$alle = $this->alle();
		$schl = $k->id . ':' . $zweck;
		$neu = !isset($alle[$schl]) || $alle[$schl] !== $k->genFuer($zweck);
		$alle[$schl] = $k->genFuer($zweck);
		$this->appConfig->setValueArray(Application::APP_ID, self::SCHLUESSEL, $alle, true);
		if ($neu) {
			$this->benachrichtigung->wechselEmpfohlen($k, $zweck);
		}
	}

	public function offen(Kanal $k, string $zweck): bool {
		$gen = $this->alle()[$k->id . ':' . $zweck] ?? null;
		return $gen !== null && $gen === $k->genFuer($zweck) && $k->ortFuer($zweck) === Kanal::ORT_BEARBEITER;
	}

	/** @return array<string, int> */
	private function alle(): array {
		$aus = [];
		/** @var mixed $v */
		foreach ($this->appConfig->getValueArray(Application::APP_ID, self::SCHLUESSEL, [], true) as $s => $v) {
			if (is_int($v)) {
				$aus[(string)$s] = $v;
			}
		}
		return $aus;
	}
}
