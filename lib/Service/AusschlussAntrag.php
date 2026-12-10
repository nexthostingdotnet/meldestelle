<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Antrag, einen Ausschluss aufzuheben (Prüfung 3 Nr. 81): Wer nicht selbst ausgeschlossen hat, braucht eine zweite
 * Person. Der Antrag gilt nur für genau diesen Ausschluss (Zeitpunkt des Ausschlusses) und höchstens 7 Tage.
 * Gespeichert in der App-Konfiguration – klein, ohne Schemaänderung; abgelaufene Anträge fallen beim Schreiben weg.
 *
 * Prüfung 5 Nr. 123: Lesen-Ändern-Schreiben läuft unter einer Sperre, sonst schriebe ein gleichzeitiger Antrag zu einem
 * anderen Fall einen eben zurückgezogenen Antrag zurück. Die Entscheidung je Ausschluss (prüfen, beantragen,
 * bestätigen) sperrt der Aufrufer zusätzlich über {@see self::gesperrt()}.
 *
 * @psalm-api
 */
class AusschlussAntrag {
	public const SCHLUESSEL = 'ausschluss_antrag';
	public const GUELTIG = 7 * 86400;
	private const SPERRE = 'meldestelle/ausschluss_antrag';

	public function __construct(
		private IAppConfig $appConfig,
		private ITimeFactory $zeit,
		private ILockingProvider $sperren,
	) {
	}

	/**
	 * Entscheidung zu genau einem Ausschluss unter Sperre ausführen.
	 *
	 * @template T
	 * @param callable(): T $tun
	 * @return T
	 */
	public function gesperrt(int $fallId, string $ziel, callable $tun): mixed {
		return $this->mitSperre(self::SPERRE . '/' . $fallId . ':' . $ziel, $tun);
	}

	/** Wer hat (gültig) beantragt? null = kein gültiger Antrag. */
	public function von(int $fallId, string $ziel, int $seit): ?string {
		$a = $this->alle()[$fallId . ':' . $ziel] ?? null;
		return $a !== null && $a['seit'] === $seit ? $a['von'] : null;
	}

	public function stellen(int $fallId, string $ziel, int $seit, string $von): void {
		$this->mitSperre(self::SPERRE, function () use ($fallId, $ziel, $seit, $von): void {
			$alle = $this->alle();
			$alle[$fallId . ':' . $ziel] = ['von' => $von, 'seit' => $seit, 'um' => $this->zeit->getTime()];
			$this->appConfig->setValueArray(Application::APP_ID, self::SCHLUESSEL, $alle, true);
		});
	}

	public function loeschen(int $fallId, string $ziel): void {
		$this->mitSperre(self::SPERRE, function () use ($fallId, $ziel): void {
			$alle = $this->alle();
			unset($alle[$fallId . ':' . $ziel]);
			$this->appConfig->setValueArray(Application::APP_ID, self::SCHLUESSEL, $alle, true);
		});
	}

	/**
	 * @template T
	 * @param callable(): T $tun
	 * @return T
	 */
	private function mitSperre(string $schluessel, callable $tun): mixed {
		for ($versuch = 1; ; $versuch++) {
			try {
				$this->sperren->acquireLock($schluessel, ILockingProvider::LOCK_EXCLUSIVE);
				break;
			} catch (LockedException) {
				if ($versuch >= 30) {
					throw Fehler::konflikt('beschaeftigt');
				}
				usleep(100000);
			}
		}
		try {
			// IAppConfig hält Werte je Anfrage im Speicher: unter der Sperre frisch lesen, sonst bliebe ein veralteter
			// Stand aus der Zeit vor der Sperre die Grundlage
			$this->appConfig->clearCache();
			return $tun();
		} finally {
			$this->sperren->releaseLock($schluessel, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/** @return array<string, array{von: string, seit: int, um: int}> nur gültige */
	private function alle(): array {
		$grenze = $this->zeit->getTime() - self::GUELTIG;
		$aus = [];
		/** @var mixed $v */
		foreach ($this->appConfig->getValueArray(Application::APP_ID, self::SCHLUESSEL, [], true) as $s => $v) {
			if (!is_array($v)) {
				continue;
			}
			/** @var mixed $von */
			$von = $v['von'] ?? null;
			/** @var mixed $seit */
			$seit = $v['seit'] ?? null;
			/** @var mixed $um */
			$um = $v['um'] ?? null;
			if (is_string($von) && is_int($seit) && is_int($um) && $um > $grenze) {
				$aus[(string)$s] = ['von' => $von, 'seit' => $seit, 'um' => $um];
			}
		}
		return $aus;
	}
}
