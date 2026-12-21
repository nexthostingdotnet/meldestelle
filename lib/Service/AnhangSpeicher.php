<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IAppData;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IConfig;

/**
 * Verschlüsselte Anhänge in den App-Daten (appdata_<instanz>/meldestelle/anhang/<kanal>/<fall>/<anhang>.bin).
 * Bewusst nicht in Nutzer-Dateien: keine Aktivitäten, Versionen, Papierkorb, Vorschau, Suche, Freigaben.
 *
 * @psalm-api
 * @psalm-suppress MissingDependency IRootFolder erbt im Kern von einer Hooks-Klasse, die die OCP-Stubs nicht kennen
 */
class AnhangSpeicher {
	public function __construct(
		private IAppData $appData,
		private IRootFolder $wurzel,
		private IConfig $config,
		private ITimeFactory $zeit,
	) {
	}

	/**
	 * Achtung: Nextcloud schließt einen übergebenen Stream beim Schreiben selbst (View::file_put_contents). Wer ihn
	 * danach noch einmal schließt, bekommt einen TypeError – so scheiterte bis 0.12.1 jede Meldung mit Anhang. Aufrufer
	 * schließen deshalb nur über {@see self::schliessen()}.
	 *
	 * @param string|resource $chiffrat Stream: große Anhänge ohne Kopie im Speicher
	 */
	public function schreiben(int $kanalId, int $fallId, int $anhangId, $chiffrat): string {
		$ordner = $this->ordner($kanalId, $fallId, true);
		$name = $anhangId . '.bin';
		$ordner->newFile($name, $chiffrat);
		$this->zeitRunden($kanalId, $fallId, $name);
		return 'anhang/' . $kanalId . '/' . $fallId . '/' . $name;
	}

	/**
	 * Änderungszeit von Datei und Ordnern (Dateisystem und oc_filecache) auf die volle Stunde zurücksetzen
	 * (Prüfung 2 Nr. 13). Sonst hielte die Datei die Sekunde des Eingangs, und ein Abgleich mit dem Zugriffslog des
	 * Webservers führte zur IP. Von unten nach oben: Nextcloud trägt beim Berühren eines Kindes den größeren Wert
	 * nach oben, erst das Berühren des Elternordners selbst setzt dessen Zeit zurück.
	 * Bleibt: die ctime im Dateisystem (nur mit Shell-Zugang sichtbar) und die fortlaufenden IDs.
	 */
	private function zeitRunden(int $kanalId, int $fallId, string $name): void {
		$jetzt = $this->zeit->getTime();
		$stunde = $jetzt - ($jetzt % 3600);
		$appdata = 'appdata_' . $this->config->getSystemValueString('instanceid');
		$basis = $appdata . '/' . Application::APP_ID;
		$pfade = [
			$basis . '/anhang/' . $kanalId . '/' . $fallId . '/' . $name,
			$basis . '/anhang/' . $kanalId . '/' . $fallId,
			$basis . '/anhang/' . $kanalId,
			$basis . '/anhang',
			$basis,
			$appdata, // Prüfung 3 (Rest von Nr. 13): auch der gemeinsame appdata-Ordner verrät sonst die Sekunde
		];
		foreach ($pfade as $pfad) {
			try {
				$this->wurzel->get($pfad)->touch($stunde);
			} catch (\Throwable) {
				// bewusst still: eine Meldung geht nie an der Zeitrundung verloren, und kein Log mit Pfad
			}
		}
		// Prüfung 4 (Rest von Nr. 13): Nextcloud trägt die Änderungszeit bis zum Wurzeleintrag des Speichers in
		// oc_filecache nach. Der lässt sich nicht per touch() setzen, also im Cache selbst – nur nach unten auf die
		// volle Stunde, wenn er gerade jünger ist.
		try {
			$cache = $this->wurzel->get($appdata)->getStorage()->getCache();
			$wurzel = $cache->get('');
			if ($wurzel !== false && $wurzel->getMTime() > $stunde) {
				$cache->update($wurzel->getId(), ['mtime' => $stunde]);
			}
		} catch (\Throwable) {
			// bewusst still (wie oben)
		}
	}

	public function lesen(int $kanalId, int $fallId, int $anhangId): string {
		$ordner = $this->ordner($kanalId, $fallId, false);
		return $ordner->getFile($anhangId . '.bin')->getContent();
	}

	/** Stream schließen, falls ihn noch niemand geschlossen hat (siehe schreiben()). */
	public static function schliessen(mixed $strom): void {
		if (is_resource($strom)) {
			fclose($strom);
		}
	}

	/** @return resource Lese-Stream (der Aufrufer schließt ihn) */
	public function oeffnen(int $kanalId, int $fallId, int $anhangId) {
		$h = $this->ordner($kanalId, $fallId, false)->getFile($anhangId . '.bin')->read();
		if (!is_resource($h)) {
			throw new NotFoundException();
		}
		return $h;
	}

	public function loeschen(int $kanalId, int $fallId, int $anhangId): void {
		try {
			$this->ordner($kanalId, $fallId, false)->getFile($anhangId . '.bin')->delete();
		} catch (NotFoundException) {
		}
	}

	public function fallLoeschen(int $kanalId, int $fallId): void {
		try {
			$this->ordner($kanalId, $fallId, false)->delete();
		} catch (NotFoundException) {
		}
	}

	public function allesLoeschen(): void {
		try {
			$this->appData->getFolder('anhang')->delete();
		} catch (NotFoundException) {
		}
	}

	private function ordner(int $kanalId, int $fallId, bool $anlegen): ISimpleFolder {
		$pfad = 'anhang/' . $kanalId . '/' . $fallId;
		try {
			return $this->appData->getFolder($pfad);
		} catch (NotFoundException $e) {
			if (!$anlegen) {
				throw $e;
			}
			return $this->appData->newFolder($pfad);
		}
	}
}
