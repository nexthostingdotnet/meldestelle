<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\AppInfo\Application;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Plus\Plus;
use OCP\IDateTimeFormatter;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;

/**
 * Vorlagen-Generator (Plus vorlagen, PLAN-A 7.4): füllt nur Stammdaten ein, prüft keinen Einzelfall.
 * Jede Ausgabe beginnt mit der festen Haftungszeile.
 *
 * @psalm-api
 */
class VorlagenDienst {
	public const NAMEN = ['datenschutz-melder', 'datenschutz-betroffene', 'richtlinie', 'aushang', 'vvt', 'dsfa', 'vertraulichkeit', 'bestellung', 'checkliste', 'textbausteine'];
	public const SPRACHEN = ['de', 'en', 'pl', 'fr', 'it', 'es', 'nl', 'da'];

	public function __construct(
		private ProfilDienst $profile,
		private Plus $plus,
		private IURLGenerator $url,
		private IFactory $l10n,
		private IDateTimeFormatter $datumFormat,
	) {
	}

	private static function ordner(): string {
		return dirname(__DIR__, 2) . '/vorlagen';
	}

	/** @return array{sprache: string, land: string} tatsächlich verwendete Fassung */
	public function fassung(string $sprache, string $land): array {
		$sprache = in_array($sprache, self::SPRACHEN, true) ? $sprache : 'en';
		if (is_dir(self::ordner() . '/' . $sprache . '/' . $land)) {
			return ['sprache' => $sprache, 'land' => $land];
		}
		return ['sprache' => $sprache, 'land' => 'eu'];
	}

	/** @return list<array{name: string, titel: string}> */
	public function liste(string $sprache, string $land): array {
		$this->plus->pruefe('vorlagen');
		$f = $this->fassung($sprache, $land);
		$aus = [];
		foreach (self::NAMEN as $n) {
			$roh = $this->roh($f['sprache'], $f['land'], $n);
			if ($roh !== null) {
				$aus[] = ['name' => $n, 'titel' => trim(ltrim(($z = strtok($roh, "\n")) !== false ? $z : $n, '# '))];
			}
		}
		return $aus;
	}

	private function roh(string $sprache, string $land, string $name): ?string {
		if (!in_array($name, self::NAMEN, true) || !in_array($sprache, self::SPRACHEN, true) || preg_match('/^[a-z]{2}$/', $land) !== 1) {
			return null;
		}
		$p = self::ordner() . '/' . $sprache . '/' . $land . '/' . $name . '.md';
		$t = is_file($p) ? file_get_contents($p) : false;
		return $t === false ? null : $t;
	}

	/** @return array{name: string, sprache: string, land: string, text: string, adresse: string} */
	public function erzeugen(Kanal $k, string $name, string $sprache): array {
		$this->plus->pruefe('vorlagen');
		$f = $this->fassung($sprache, $k->profil);
		$roh = $this->roh($f['sprache'], $f['land'], $name);
		if ($roh === null) {
			throw Fehler::nichtGefunden();
		}
		$l = $this->l10n->get(Application::APP_ID, $f['sprache']);
		$w = $this->profile->werte($k);
		$p = $this->profile->profil($k->profil);
		$adresse = $this->url->getAbsoluteURL($this->url->linkToRoute(Application::APP_ID . '.melder.start', ['kanal' => $k->token]));
		$externe = array_map(fn (array $s) => '- ' . $s['name'] . ': ' . $s['url'], MelderSeite::externeListe($p));
		/** @var mixed $ro */
		$ro = $p['rechtsordnung'] ?? null;
		$rechtsordnung = is_string($ro) ? $ro : 'EU 2019/1937';
		/** @var mixed $st */
		$st = $p['stand'] ?? null;
		$stand = is_string($st) ? $st : '';
		$werte = [
			'organisation' => (string)$k->einstellung('organisation', '') ?: '[' . $l->t('Organisation') . ']',
			'kanal_adresse' => $adresse,
			'stelle' => (string)$k->einstellung('stelle', '') ?: '[' . $l->t('Function of the person in charge') . ']',
			'frist_bestaetigung' => $w['bestaetigung_art'] === 'werktage' ? $l->n('%n working day', '%n working days', $w['bestaetigung_tage']) : $l->n('%n day', '%n days', $w['bestaetigung_tage']),
			'frist_rueckmeldung' => $l->n('%n month', '%n months', $w['rueckmeldung_monate']),
			'loeschfrist' => $this->loeschText($w, $l),
			'schluessel_ort' => $k->schluesselOrt === Kanal::ORT_BEARBEITER
				? $l->t('Keys are held only by the persons in charge; server administrators cannot read stored reports. Reports sent with JavaScript are encrypted end-to-end in the browser of the reporting person. Reports without JavaScript and messages in the mailbox are processed by the server unencrypted for a moment and then stored encrypted.')
				: $l->t('Keys are held on the server; server administrators could technically read stored reports.'),
			'externe_stellen' => $externe === [] ? '[' . $l->t('External reporting channels') . ']' : implode("\n", $externe),
			'rechtsordnung' => $rechtsordnung,
			'datum' => $this->datumFormat->formatDate(time(), 'long', null, $l),
			'qr_code' => '![QR](qr)',
		];
		$text = preg_replace_callback('/\{\{([a-z_]+)\}\}/', fn (array $m) => $werte[$m[1]] ?? $m[0], $roh) ?? $roh;
		$kopf = '> **' . $l->t('Sample without warranty. Not legal advice.') . '** '
			. $l->t('As of: %1$s, legal system: %2$s. Please check before use and adapt to your organisation. Friedl & Friedl GbR accepts no liability for correctness, completeness and timeliness.', [$stand !== '' ? $this->datumFormat->formatDate((int)strtotime($stand), 'long', new \DateTimeZone('UTC'), $l) : '', $rechtsordnung]);
		return ['name' => $name, 'sprache' => $f['sprache'], 'land' => $f['land'], 'text' => $kopf . "\n\n" . $text, 'adresse' => $adresse];
	}

	/** @param array<string, mixed> $w */
	private function loeschText(array $w, \OCP\IL10N $l): string {
		$jahre = is_int($w['loesch_jahre']) ? $w['loesch_jahre'] : 3;
		return match ($w['loesch_regel']) {
			'nach_abschluss' => $l->n('%n year after the case is closed', '%n years after the case is closed', $jahre),
			'nach_jahresende_abschluss' => $l->n('%n year after the end of the calendar year in which the follow-up ended', '%n years after the end of the calendar year in which the follow-up ended', $jahre),
			'nach_letzter_verarbeitung' => $l->n('%n year after the last processing', '%n years after the last processing', $jahre),
			'nach_ergebnismitteilung' => $l->n('%n year after the outcome was communicated', '%n years after the outcome was communicated', $jahre),
			'ohne_untersuchung' => $l->t('3 months after receipt if no investigation is started, otherwise after the case is closed'),
			default => $l->t('as soon as the data is no longer needed'),
		};
	}
}
