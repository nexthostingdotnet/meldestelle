<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\AppInfo\Application;
use OCA\Meldestelle\Db\Fall;
use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Db\Rolle;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Mail\IMailer;
use OCP\Notification\IManager;
use OCP\Security\ICrypto;

/**
 * Nextcloud-Benachrichtigungen an Bearbeiter (nur neutraler Text + Fallnummer, nie Inhalt) und die freiwillige
 * Hinweis-Mail an Melder (ohne Fallnummer, ohne Wörter wie „Hinweis“). Keine Aktivitäten (PLAN-A 5.2).
 * Neue Meldungen werden auf Wunsch mit zufälliger Verzögerung bis 60 Minuten gemeldet (BenachrichtigungJob).
 *
 * @psalm-api
 */
class Benachrichtigung {
	/**
	 * Hinweise, die eine meldende Person auslöst: Zeitpunkt nur auf die volle Stunde. Die Glocke zeigte sonst die
	 * Sekunde des Zugriffs, und zusammen mit dem Zugriffslog des Webservers führte das zur IP-Adresse.
	 */
	private const VOM_MELDER = ['neue_meldung', 'nachricht', 'drossel', 'anhang_grenze', 'postfach_drossel', 'melder_fehler'];

	/** App-Wert: Fall-ID => Zeitpunkt, ab dem die Benachrichtigung über eine Melder-Nachricht fällig ist. */
	public const NACHRICHTEN_OFFEN = 'nachricht_offen';

	public function __construct(
		private IManager $notifications,
		private KanalRepo $kanaele,
		private FallRepo $faelle,
		private IGroupManager $gruppen,
		private IAppConfig $appConfig,
		private ITimeFactory $zeit,
		private IMailer $mailer,
		private ICrypto $crypto,
		private IURLGenerator $url,
		private IFactory $l10n,
		private IUserManager $nutzer,
	) {
	}

	/**
	 * Neue Meldung: nur an die, die den Fall sehen (Zweck kanal oder ausweich). Verzögert je Kanal UND Zweck gebündelt
	 * (Prüfung 6 Nr. 131): Früher ging der gebündelte Hinweis an Bearbeiter und Ausweichstelle zusammen – ein
	 * beschuldigter Bearbeiter sah den Hinweis, aber keinen neuen Fall, und wusste so von der Meldung über sich.
	 */
	public function neueMeldung(Kanal $k, Fall $f): void {
		if ($k->einstellungBool('verzoegerung', true)) {
			$offen = $this->offen();
			$schl = $k->id . ($f->ausweich ? ':ausweich' : '');
			if (!isset($offen[$schl])) {
				$offen[$schl] = $this->zeit->getTime() + random_int(60, 3600);
				$this->appConfig->setValueArray(Application::APP_ID, 'benachrichtigung_offen', $offen, true);
			}
			return;
		}
		$this->senden($this->empfaenger($k, $f->zweck()), 'neue_meldung', ['kanal' => $k->name], 'kanal', $k->id . ($f->ausweich ? ':ausweich' : ''));
	}

	/** Vom BenachrichtigungJob: fällige, gebündelte Meldungen und Melder-Nachrichten verschicken. */
	public function faelligeSenden(): int {
		$offen = $this->offen();
		$jetzt = $this->zeit->getTime();
		$n = 0;
		foreach ($offen as $roh => $ab) {
			// PHP macht aus dem Schlüssel „7“ eine Zahl (Typangabe sagt string), darum als Text einsetzen
			$schl = "{$roh}";
			if ($ab > $jetzt) {
				continue;
			}
			unset($offen[$roh]);
			// Schlüssel „<kanal>“ (normale Fälle) oder „<kanal>:ausweich“ (Fälle der Ausweichstelle)
			$teile = explode(':', $schl, 2);
			$zweck = ($teile[1] ?? '') === 'ausweich' ? 'ausweich' : 'kanal';
			$k = $this->kanaele->finde((int)$teile[0]);
			if ($k !== null) {
				$this->senden($this->empfaenger($k, $zweck), 'neue_meldung', ['kanal' => $k->name], 'kanal', $schl);
				$n++;
			}
		}
		$this->appConfig->setValueArray(Application::APP_ID, 'benachrichtigung_offen', $offen, true);

		$nachrichten = $this->offen(self::NACHRICHTEN_OFFEN);
		foreach ($nachrichten as $fallId => $ab) {
			if ($ab > $jetzt) {
				continue;
			}
			unset($nachrichten[$fallId]);
			// Fall und Empfänger erst jetzt laden: gelöschte Fälle melden nichts mehr, Zuständigkeit ist aktuell
			$f = $this->faelle->finde((int)$fallId);
			$k = $f === null ? null : $this->kanaele->finde($f->kanalId);
			if ($f !== null && $k !== null) {
				$this->nachrichtSenden($k, $f);
				$n++;
			}
		}
		$this->appConfig->setValueArray(Application::APP_ID, self::NACHRICHTEN_OFFEN, $nachrichten, true);
		return $n;
	}

	/** @return array<string, int> */
	private function offen(string $schluessel = 'benachrichtigung_offen'): array {
		$aus = [];
		/** @var mixed $v */
		foreach ($this->appConfig->getValueArray(Application::APP_ID, $schluessel, [], true) as $k => $v) {
			if (is_int($v)) {
				$aus[(string)$k] = $v;
			}
		}
		return $aus;
	}

	/**
	 * Neue Nachricht des Melders. Wie neue Meldungen verzögert (zufällig bis 60 Minuten) und je Fall gebündelt, damit
	 * Uhrzeit der Benachrichtigung und Netzwerk-Logs sich nicht abgleichen lassen (PLAN-A 4, 6.1 Nr. 6).
	 */
	public function nachrichtVomMelder(Kanal $k, Fall $f): void {
		if (!$k->einstellungBool('verzoegerung', true)) {
			$this->nachrichtSenden($k, $f);
			return;
		}
		$offen = $this->offen(self::NACHRICHTEN_OFFEN);
		if (!isset($offen[(string)$f->id])) {
			$offen[(string)$f->id] = $this->zeit->getTime() + random_int(60, 3600);
			$this->appConfig->setValueArray(Application::APP_ID, self::NACHRICHTEN_OFFEN, $offen, true);
		}
	}

	private function nachrichtSenden(Kanal $k, Fall $f): void {
		$this->senden($this->ohneAusgeschlossene($f, $this->zustaendige($k, $f)), 'nachricht', ['nummer' => $f->nummer], 'fall', (string)$f->id);
	}

	/**
	 * Wer sich um den Fall kümmert: die zuständige Person, solange sie den Fall heute bearbeiten darf, sonst alle
	 * Bearbeiter dieses Zwecks. Nach Rollenentzug, Ausschluss, Ende der Vertretung oder gesperrtem Konto ginge der
	 * Hinweis sonst an jemanden ohne Zugriff und niemand anderes erführe von der Nachricht oder der Frist.
	 *
	 * @return list<string>
	 */
	public function zustaendige(Kanal $k, Fall $f): array {
		$alle = $this->empfaenger($k, $f->zweck());
		$z = $f->zustaendig;
		if ($z === null || !in_array($z, $alle, true) || $this->faelle->ausgeschlossen($f->id, $z) || $this->nutzer->get($z)?->isEnabled() !== true) {
			return $alle;
		}
		return [$z];
	}

	/**
	 * Wer von diesem Fall ausgeschlossen ist, erfährt nichts über ihn – auch nicht, dass der Melder schreibt oder eine
	 * Frist läuft (Prüfung 4 Nr. 97).
	 *
	 * @param list<string> $an
	 * @return list<string>
	 */
	public function ohneAusgeschlossene(Fall $f, array $an): array {
		return array_values(array_filter(array_unique($an), fn (string $u) => !$this->faelle->ausgeschlossen($f->id, $u)));
	}

	/**
	 * Neue Rolle in einem Kanal (Prüfung 4 Nr. 98 b): Alle Bearbeiter und die Admins erfahren, wer dazukommt – sonst
	 * könnte ein delegierter Admin still ein Zweitkonto eintragen und damit Vier-Augen-Schritte allein erledigen.
	 */
	public function rolleNeu(Kanal $k, string $ziel, string $rolle, string $von): void {
		$an = array_merge($this->empfaenger($k, 'kanal', [Rolle::BEARBEITER, Rolle::VERTRETUNG]), $this->empfaenger($k, 'ausweich'), $this->admins());
		$an = array_values(array_diff(array_unique($an), [$von, $ziel]));
		$this->senden($an, 'rolle_neu', ['kanal' => $k->name, 'wer' => $ziel, 'rolle' => $rolle, 'von' => $von], 'kanal', $k->id . ':rolle:' . $ziel . ':' . $this->zeit->getTime());
	}

	/**
	 * Neue Ausweichstelle (Rolle) oder ihr erster Schlüssel (Ende-zu-Ende-Kanal): alle Bearbeiter des Kanals erfahren es
	 * (Fund M3) – mit eigenem Text je Ereignis, damit zwei Hinweise hintereinander nicht wie eine Dopplung aussehen.
	 */
	public function ausweichNeu(Kanal $k, bool $schluessel = false): void {
		$this->senden($this->empfaenger($k, 'kanal', [Rolle::BEARBEITER]), $schluessel ? 'ausweich_schluessel' : 'ausweich_neu', ['kanal' => $k->name], 'kanal', $k->id . ':ausweich:' . $this->zeit->getTime());
	}

	/** @param list<string> $an */
	public function frist(array $an, Fall $f, string $art, int $tage): void {
		$this->senden($this->ohneAusgeschlossene($f, $an), 'frist', ['nummer' => $f->nummer, 'art' => $art, 'tage' => $tage], 'fall', $f->id . ':' . $art);
	}

	/**
	 * CRA-Fristuhr: Stufe (fruehwarnung|meldung|abschluss) läuft in $minuten ab (negativ: überschritten).
	 *
	 * @param list<string> $an
	 */
	public function craFrist(array $an, Fall $f, string $stufe, int $minuten): void {
		$this->senden($this->ohneAusgeschlossene($f, $an), 'cra_frist', ['nummer' => $f->nummer, 'stufe' => $stufe, 'minuten' => $minuten], 'fall', $f->id . ':cra_' . $stufe);
	}

	public function loeschungBald(Kanal $k, int $anzahl): void {
		$this->senden($this->empfaenger($k, 'kanal', [Rolle::BEARBEITER]), 'loeschung_bald', ['anzahl' => $anzahl], 'kanal', $k->id . ':loeschung');
	}

	public function notfall(Kanal $k): void {
		$an = array_unique(array_merge($this->empfaenger($k, 'kanal'), $this->empfaenger($k, 'ausweich'), $this->admins()));
		$this->senden($an, 'notfall', ['kanal' => $k->name], 'kanal', $k->id . ':notfall:' . $this->zeit->getTime());
	}

	public function drossel(Kanal $k): void {
		$this->senden($this->admins(), 'drossel', ['kanal' => $k->name], 'kanal', $k->id . ':drossel');
	}

	/** Tagesgrenze für Anhänge erreicht (Prüfung 2 Nr. 38): einmal am Tag an die Admins. */
	public function anhangGrenze(Kanal $k): void {
		$this->senden($this->admins(), 'anhang_grenze', ['kanal' => $k->name], 'kanal', $k->id . ':anhang_grenze');
	}

	/** Postfach-Drossel eines Kanals greift (Prüfung 6 Nr. 128): an die Admins; einmal am Tag sorgt PostfachDienst. */
	public function postfachDrossel(Kanal $k): void {
		$this->senden($this->admins(), 'postfach_drossel', ['kanal' => $k->name], 'kanal', $k->id . ':postfach_drossel:' . intdiv($this->zeit->getTime(), 86400));
	}

	/**
	 * Lösch- oder Protokollregeln eines Kanals geändert (Prüfung 6 Nr. 129): alle, die Fälle des Kanals bearbeiten
	 * (auch die Ausweichstelle), und alle Admins – außer dem Auslöser. Sonst ließe ein delegierter Admin neue Meldungen
	 * oder das Protokoll still verschwinden. Welche Werte sich wie geändert haben, steht im Protokoll.
	 */
	public function regelnGeaendert(Kanal $k, string $von): void {
		$an = array_merge($this->empfaenger($k, 'kanal'), $this->empfaenger($k, 'ausweich'), $this->admins());
		$an = array_values(array_diff(array_unique($an), [$von]));
		$this->senden($an, 'regeln_geaendert', ['kanal' => $k->name, 'von' => $von], 'kanal', $k->id . ':regeln:' . $this->zeit->getTime());
	}

	/**
	 * Fall als „außerhalb des Anwendungsbereichs“ abgeschlossen (Prüfung 6 Nr. 130): Das setzt die kurze Löschfrist und
	 * wirkt wie ein Löschen – darum dieselben Empfänger wie beim Löschen von Hand (fallEmpfaenger).
	 */
	public function ausserhalb(Kanal $k, Fall $f, string $von): void {
		$an = $this->fallEmpfaenger($k, $f, $von);
		$this->senden($an, 'ausserhalb', ['kanal' => $k->name, 'nummer' => $f->nummer, 'von' => $von, 'datum' => $f->loeschenAb ?? ''], 'kanal', $k->id . ':ausserhalb:' . $f->id . ':' . $this->zeit->getTime());
	}

	/**
	 * CRA-Fristuhr beendet oder verlängert (Prüfung CRA-1): Beginn/Abhilfe gelöscht oder später, Art gewechselt, Stufe als
	 * übermittelt eingetragen oder gelöscht. An alle Zuständigen und Admins ohne Auslöser und ohne Ausgeschlossene.
	 */
	public function craUhr(Kanal $k, Fall $f, string $von): void {
		$an = $this->fallEmpfaenger($k, $f, $von);
		$this->senden($an, 'cra_uhr', ['kanal' => $k->name, 'nummer' => $f->nummer, 'von' => $von], 'kanal', $k->id . ':cra_uhr:' . $f->id . ':' . $this->zeit->getTime());
	}

	/**
	 * Ausschluss durch andere oder seine Aufhebung (Prüfung 2 Nr. 15): alle, die Fälle dieses Zwecks bearbeiten, und
	 * alle Admins – außer der ausgeschlossenen Person selbst (sie soll nicht erfahren, um welchen Fall es geht) und dem
	 * Auslöser. Ohne Namen des Ausgeschlossenen; die Fallnummer steht im Text, das Protokoll nennt die Personen.
	 */
	public function ausschluss(Kanal $k, Fall $f, string $von, string $ziel, bool $aufgehoben = false): void {
		$an = array_values(array_diff($this->fallEmpfaenger($k, $f, $von), [$ziel]));
		$this->senden($an, $aufgehoben ? 'ausschluss_aufgehoben' : 'ausschluss', ['kanal' => $k->name, 'nummer' => $f->nummer, 'von' => $von], 'kanal', $k->id . ':ausschluss:' . $f->id . ':' . $this->zeit->getTime());
	}

	/** Antrag, einen Ausschluss aufzuheben (Prüfung 3 Nr. 81): eine zweite Person muss bestätigen. */
	public function ausschlussAntrag(Kanal $k, Fall $f, string $von, string $ziel): void {
		$an = array_values(array_diff($this->fallEmpfaenger($k, $f, $von), [$ziel]));
		$this->senden($an, 'ausschluss_antrag', ['kanal' => $k->name, 'nummer' => $f->nummer, 'von' => $von], 'kanal', $k->id . ':ausschluss:' . $f->id . ':' . $this->zeit->getTime());
	}

	/**
	 * Empfänger für Hinweise zu einem Fall: alle, die Fälle dieses Zwecks bearbeiten, und alle Admins – ohne den
	 * Auslöser und ohne alle, die von diesem Fall ausgeschlossen sind (Prüfung 3 Nr. 83: auch früher Ausgeschlossene
	 * sollen nicht erfahren, was mit dem Fall geschieht).
	 *
	 * @return list<string>
	 */
	public function fallEmpfaenger(Kanal $k, Fall $f, string $von): array {
		return $this->ohneAusgeschlossene($f, array_values(array_diff(array_merge($this->empfaenger($k, $f->zweck()), $this->admins()), [$von])));
	}

	/**
	 * Fall von Hand gelöscht (Prüfung 3 Nr. 82): an die vorher bestimmten Empfänger.
	 *
	 * @param list<string> $an
	 */
	public function fallGeloescht(Kanal $k, string $nummer, string $von, array $an): void {
		$this->senden($an, 'fall_geloescht', ['kanal' => $k->name, 'nummer' => $nummer, 'von' => $von], 'kanal', $k->id . ':fall_geloescht:' . $nummer);
	}

	/**
	 * Unerwarteter Fehler auf einer Melder-Seite (Prüfung 3, Rest von Nr. 35): Die Seiten loggen nichts (sonst stünde
	 * die IP im Log). Damit Betriebsfehler nicht unsichtbar bleiben, erfahren die Admins höchstens einmal am Tag die
	 * Fehlerart – ohne Meldung, Adresse oder Uhrzeit.
	 */
	public function melderFehler(string $art): void {
		$this->senden($this->admins(), 'melder_fehler', ['art' => $art], 'kanal', 'melder_fehler:' . intdiv($this->zeit->getTime(), 86400));
	}

	/** Schlüsselwechsel oder Umstellung (Prüfung 2 Nr. 15): alle dieses Zwecks und alle Admins, außer dem Auslöser. */
	public function schluesselwechsel(Kanal $k, string $zweck, string $von): void {
		$an = array_values(array_diff(array_unique(array_merge($this->empfaenger($k, $zweck), $this->admins())), [$von]));
		$this->senden($an, 'schluesselwechsel', ['kanal' => $k->name, 'von' => $von], 'kanal', $k->id . ':wechsel:' . $this->zeit->getTime());
	}

	/** Person aus einem Ende-zu-Ende-Kanal entfernt (Prüfung 2 Nr. 39): den Verbliebenen den Schlüsselwechsel empfehlen. */
	public function wechselEmpfohlen(Kanal $k, string $zweck): void {
		$this->senden($this->empfaenger($k, $zweck), 'wechsel_empfohlen', ['kanal' => $k->name], 'kanal', $k->id . ':wechsel_empfohlen:' . $zweck);
	}

	public function schluesselAbweichung(Kanal $k): void {
		$an = array_unique(array_merge($this->empfaenger($k, 'kanal'), $this->admins()));
		$this->senden($an, 'schluessel_abweichung', ['kanal' => $k->name], 'kanal', $k->id . ':abweichung');
	}

	/**
	 * Hinweis-Mail an den Melder (Plus rueckkanal, freiwillig). Ohne Fallnummer, Betreff einstellbar.
	 */
	public function mailAnMelder(Kanal $k, Fall $f): bool {
		if ($f->mailHinweis === null) {
			return false;
		}
		try {
			$adresse = $this->crypto->decrypt($f->mailHinweis);
			$sprache = $k->einstellungListe('sprachen')[0] ?? 'en';
			$l = $this->l10n->get(Application::APP_ID, $sprache);
			$betreff = (string)$k->einstellung('mail_betreff', '');
			$link = $this->url->getAbsoluteURL($this->url->linkToRoute(Application::APP_ID . '.melder.postfach', ['kanal' => $k->token]));
			$m = $this->mailer->createMessage();
			$m->setTo([$adresse]);
			$m->setSubject($betreff !== '' ? $betreff : $l->t('A new message is waiting for you'));
			$m->setPlainBody($l->t('A new message is waiting for you.') . "\n\n" . $link . "\n");
			$m->setAutoSubmitted('auto-generated');
			$this->mailer->send($m);
			return true;
		} catch (\Throwable) {
			// bewusst still: kein Log mit Adresse oder Fall
			return false;
		}
	}

	/**
	 * @param list<string> $nurRollen
	 * @return list<string> Nutzer, die Fälle dieses Zwecks heute bearbeiten
	 */
	public function empfaenger(Kanal $k, string $zweck, array $nurRollen = [Rolle::BEARBEITER, Rolle::VERTRETUNG]): array {
		$heute = Tage::ausZeit($this->zeit->getTime());
		$aus = [];
		foreach ($this->kanaele->rollenVonKanal($k->id) as $r) {
			if (!$r->gilt($heute)) {
				continue;
			}
			if ($zweck === 'ausweich' ? $r->rolle === Rolle::AUSWEICH : in_array($r->rolle, $nurRollen, true)) {
				$aus[] = $r->userId;
			}
		}
		return array_values(array_unique($aus));
	}

	/** @return list<string> */
	private function admins(): array {
		$g = $this->gruppen->get('admin');
		if ($g === null) {
			return [];
		}
		return array_values(array_map(fn ($u) => $u->getUID(), array_filter($g->getUsers(), fn ($u) => $u->isEnabled())));
	}

	/**
	 * @param array<array-key, string> $an
	 * @param array<string, string|int> $parameter
	 */
	private function senden(array $an, string $betreff, array $parameter, string $objektTyp, string $objektId): void {
		$zeit = $this->zeit->getTime();
		if (in_array($betreff, self::VOM_MELDER, true)) {
			$zeit -= $zeit % 3600;
		}
		foreach (array_unique($an) as $uid) {
			try {
				$n = $this->notifications->createNotification();
				$n->setApp(Application::APP_ID)
					->setUser($uid)
					->setDateTime(new \DateTime('@' . $zeit))
					->setObject($objektTyp, $objektId)
					->setSubject($betreff, $parameter);
				$this->notifications->notify($n);
			} catch (\Throwable) {
			}
		}
	}
}
