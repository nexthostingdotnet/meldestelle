<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\AppInfo\Application;
use OCA\Meldestelle\Db\Json;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;

/**
 * Anonymitäts-Check (PLAN-A 6.2): Was außerhalb der App IP-Adressen speichern kann. Teils automatisch erkannt,
 * teils Selbstauskunft des Admins mit Bestätigung („eingerichtet am … durch …“). Keine Garantie – so steht es auch dort.
 *
 * @psalm-api
 */
class CheckDienst {
	/** Punkte, die nur der Admin bestätigen kann. */
	public const BESTAETIGBAR = ['webserver_log', 'proxy', 'php_upload', 'sicherungen', 'internet'];
	/** Apps, die Anfragen protokollieren oder auswerten können. */
	public const APPS = ['admin_audit', 'suspicious_login', 'analytics', 'logreader_extended', 'user_retention', 'activity'];

	public function __construct(
		private IConfig $config,
		private IAppConfig $appConfig,
		private IAppManager $apps,
		private ITimeFactory $zeit,
	) {
	}

	/** @return array<string, array{am: int, von: string}> */
	public function bestaetigungen(): array {
		$aus = [];
		/** @var mixed $v */
		foreach (Json::objekt($this->appConfig->getValueString(Application::APP_ID, 'check', '', true)) as $k => $v) {
			if (is_array($v) && isset($v['am'], $v['von']) && is_int($v['am']) && is_string($v['von'])) {
				$aus[$k] = ['am' => $v['am'], 'von' => $v['von']];
			}
		}
		return $aus;
	}

	public function bestaetigen(string $punkt, bool $an, string $uid): void {
		if (!in_array($punkt, self::BESTAETIGBAR, true)) {
			throw Fehler::ungueltig('punkt');
		}
		$b = $this->bestaetigungen();
		if ($an) {
			$b[$punkt] = ['am' => $this->zeit->getTime(), 'von' => $uid];
		} else {
			unset($b[$punkt]);
		}
		$this->appConfig->setValueString(Application::APP_ID, 'check', Json::text($b), true);
	}

	public function webserverBestaetigt(): bool {
		$b = $this->bestaetigungen();
		return isset($b['webserver_log'], $b['proxy']);
	}

	public function ipSchutz(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, 'ip_schutz', false);
	}

	/**
	 * @return list<array{punkt: string, stufe: string, wert?: string, bestaetigt?: array{am: int, von: string}|null}>
	 *                                                                                                                 stufe: ok | warnung | hinweis | offen
	 */
	public function ergebnis(): array {
		$b = $this->bestaetigungen();
		$aus = [];
		$loglevel = $this->config->getSystemValueInt('loglevel', 2);
		// debug => true: Nextcloud schreibt dann auch bei Stufe 2 Anfragen mit vielen Datenbankabfragen ins Log – samt
		// IP-Adresse und Adresse der Meldeseite (Meldungen mit Anhang kommen auf rund 300 Abfragen)
		$debug = $this->config->getSystemValueBool('debug', false);
		$aus[] = ['punkt' => 'loglevel', 'stufe' => $loglevel <= 1 || $debug ? 'warnung' : 'ok', 'wert' => $loglevel . ($debug ? ', debug' : '')];
		/** @var mixed $bedingung */
		$bedingung = $this->config->getSystemValue('log.condition', []);
		$aus[] = ['punkt' => 'log_condition', 'stufe' => is_array($bedingung) && $bedingung !== [] ? 'warnung' : 'ok'];
		$aktiv = array_values(array_filter(self::APPS, fn (string $a) => $this->apps->isEnabledForAnyone($a)));
		$aus[] = ['punkt' => 'apps', 'stufe' => $aktiv === [] ? 'ok' : 'hinweis', 'wert' => implode(', ', $aktiv)];
		$aus[] = ['punkt' => 'ip_schutz', 'stufe' => $this->ipSchutz() ? 'hinweis' : 'ok'];
		$cli = (string)$this->config->getSystemValue('overwrite.cli.url', '');
		$lokal = preg_match('#^https?://(localhost|127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)#', $cli) === 1 || $cli === '';
		// PDF ohne JavaScript: auf dem Server nicht bereinigbar (mit JavaScript bereinigt der Browser)
		$aus[] = ['punkt' => 'pdf_ohne_js', 'stufe' => 'hinweis'];
		// Prüfung 6 Nr. 132: Wer im selben Browser angemeldet ist, ist nicht anonym (Nextcloud schreibt die Aktivität des
		// Kontos fort). Die Melder-Seiten warnen; der Menü-Link lädt angemeldete Mitarbeiter genau dazu ein.
		$aus[] = ['punkt' => 'angemeldet', 'stufe' => $this->appConfig->getValueBool(Application::APP_ID, 'menue_link', false) ? 'warnung' : 'hinweis'];
		foreach (self::BESTAETIGBAR as $p) {
			$stufe = isset($b[$p]) ? 'ok' : 'offen';
			if ($p === 'internet' && $lokal && !isset($b[$p])) {
				$stufe = 'warnung';
			}
			$aus[] = ['punkt' => $p, 'stufe' => $stufe, 'bestaetigt' => $b[$p] ?? null];
		}
		return $aus;
	}
}
