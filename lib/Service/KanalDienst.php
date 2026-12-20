<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Db\ProtokollRepo;
use OCA\Meldestelle\Db\Rolle;
use OCA\Meldestelle\Db\SchluesselRepo;
use OCA\Meldestelle\Plus\Plus;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;
use OCP\Security\ICrypto;
use OCP\Security\ISecureRandom;

/**
 * Kanäle und Rollen verwalten (nur Admin). Der Admin sieht nie Fallinhalte und kann bei Ende-zu-Ende
 * niemanden selbst freischalten – neue Bearbeiter warten dann auf einen Bearbeiter.
 *
 * @psalm-api
 */
class KanalDienst {
	public const SPRACHEN = ['de', 'en', 'pl', 'fr', 'it', 'es', 'nl', 'da'];
	public const TEXTE = ['begruessung', 'datenschutz', 'externe', 'abschluss'];
	public const STANDARD_TYPEN = ['jpeg', 'png', 'webp', 'pdf', 'ooxml', 'odf', 'text'];

	public function __construct(
		private KanalRepo $repo,
		private SchluesselRepo $schluessel,
		private ProfilDienst $profile,
		private Plus $plus,
		private ICrypto $crypto,
		private ISecureRandom $zufall,
		private ITimeFactory $zeit,
		private IUserManager $nutzer,
		private ProtokollDienst $protokoll,
		private Benachrichtigung $benachrichtigung,
		private WechselEmpfehlung $wechsel,
		private FallRepo $faelle,
		private ProtokollRepo $protokolle,
		private CraDienst $cra,
	) {
	}

	/**
	 * Standardwerte nur für CRA-Kanäle (Sicherheitslücken).
	 *
	 * @return array<string, mixed>
	 */
	public static function craEinstellungen(): array {
		return [
			'sprachen' => ['en', 'de'],
			'cra_produkte' => [],
			'cra_hersteller' => '',
			'cra_kontakt' => '',
			'cra_richtlinie' => '',
			'cra_csaf_ns' => '',
			'cra_koordinator' => '',
			'cra_offenlegung_tage' => 90,
			'cra_dank' => true,
		];
	}

	/**
	 * Angaben eines CRA-Kanals fürs Protokoll; Produkte als Kennung und Name.
	 *
	 * @return array<string, string>
	 */
	private static function craProtokollWerte(Kanal $k): array {
		$aus = [];
		foreach (['cra_hersteller', 'cra_kontakt', 'cra_richtlinie', 'cra_csaf_ns', 'cra_koordinator'] as $schl) {
			/** @var mixed $v */
			$v = $k->einstellungen[$schl] ?? '';
			$aus[$schl] = is_string($v) ? $v : '';
		}
		$produkte = [];
		foreach ($k->einstellungListeObjekte('cra_produkte') as $p) {
			/** @var mixed $id */
			$id = $p['id'] ?? '';
			/** @var mixed $name */
			$name = $p['name'] ?? '';
			$produkte[] = (is_string($id) ? $id : '') . ' (' . (is_string($name) ? $name : '') . ')';
		}
		$aus['cra_produkte'] = implode(', ', $produkte);
		return $aus;
	}

	/** Ohne Plus-Baustein „cra“ ein aktiver CRA-Kanal, mit Baustein beliebig viele (begrenzt sind die Produkte). */
	private function craGrenzePruefen(): void {
		if ($this->repo->zaehleAktive(Kanal::ART_CRA) >= 1 && !$this->plus->hat('cra')) {
			throw new \OCA\Meldestelle\Lizenz\PlusNoetig('cra');
		}
	}

	/** @return array<string, mixed> */
	public static function standardEinstellungen(): array {
		return [
			'organisation' => '',
			'stelle' => '',
			'sprachen' => ['de', 'en'],
			'kategorien' => [],
			'anonym' => true,
			'ohne_js' => true,
			'nur_browser' => false,
			'anhang_max_mb' => 10,
			'anhang_anzahl' => 5,
			'typen' => self::STANDARD_TYPEN,
			'meldungen_je_stunde' => 30,
			'anhang_mb_je_tag' => MeldungDienst::ANHANG_MB_JE_TAG,
			'verzoegerung' => true,
			'onion' => '',
			'mail_betreff' => '',
			'texte' => [],
		];
	}

	/**
	 * Neuer Kanal. Art „cra“ (Sicherheitslücken): eigenes Fristprofil „cra“, zählt nicht gegen die Plätze der
	 * Hinweisgeber-Stufe; ohne Plus-Baustein „cra“ ist ein aktiver CRA-Kanal möglich.
	 */
	public function anlegen(string $name, string $profil, string $userId, string $art = Kanal::ART_HINWEIS, string $organisation = ''): Kanal {
		$name = trim($name);
		if ($name === '' || mb_strlen($name) > 200) {
			throw Fehler::ungueltig('name');
		}
		if (!in_array($art, Kanal::ARTEN, true)) {
			throw Fehler::ungueltig('art');
		}
		if ($art === Kanal::ART_CRA) {
			$profil = ProfilDienst::CRA;
			$this->craGrenzePruefen();
		} else {
			if (!in_array($profil, ProfilDienst::LAENDER, true)) {
				throw Fehler::ungueltig('profil');
			}
			$grenze = $this->plus->kanalGrenze();
			if ($this->repo->zaehleAktive() >= 1 && !$this->plus->hat('kanaele')) {
				throw new \OCA\Meldestelle\Lizenz\PlusNoetig('kanaele');
			}
			if ($grenze !== 0 && $this->repo->zaehleAktive() >= $grenze) {
				throw Fehler::konflikt('kanal_grenze');
			}
		}
		$paar = Krypto::schluesselpaar();
		$k = new Kanal();
		$k->token = $this->zufall->generate(22, ISecureRandom::CHAR_ALPHANUMERIC);
		$k->name = $name;
		$k->art = $art;
		$k->profil = $profil;
		$k->status = Kanal::AKTIV;
		$k->schluesselOrt = Kanal::ORT_SERVER;
		$k->pkKanal = Krypto::b64($paar['pk']);
		$k->skServer = $this->crypto->encrypt(Krypto::b64($paar['sk']));
		$k->gen = 1;
		$k->einstellungen = $art === Kanal::ART_CRA ? self::craEinstellungen() + self::standardEinstellungen() : self::standardEinstellungen();
		$organisation = trim($organisation);
		if ($art !== Kanal::ART_CRA && $organisation !== '') {
			if (mb_strlen($organisation) > 200) {
				throw Fehler::ungueltig('organisation');
			}
			$k->einstellungen['organisation'] = $organisation;
		}
		if ($this->profile->werte($k)['anonym_pflicht']) {
			$k->einstellungen['anonym'] = true;
		}
		$k->createdAt = $k->updatedAt = $this->zeit->getTime();
		sodium_memzero($paar['sk']);
		$k = $this->repo->anlegen($k);
		$this->protokoll->schreiben($k->id, null, $userId, 'kanal');
		return $k;
	}

	/**
	 * Einstellungen ändern (nur bekannte Schlüssel mit passenden Typen).
	 *
	 * @param array<array-key, mixed> $eingabe
	 */
	public function aendern(int $id, array $eingabe, string $userId): Kanal {
		$k = $this->kanal($id);
		$vorher = $this->profile->werte($k);
		$profilVorher = $k->profil;
		$craVorher = $k->istCra() ? self::craProtokollWerte($k) : [];
		if (isset($eingabe['name']) && is_string($eingabe['name'])) {
			$n = trim($eingabe['name']);
			if ($n === '' || mb_strlen($n) > 200) {
				throw Fehler::ungueltig('name');
			}
			$k->name = $n;
		}
		if (isset($eingabe['profil']) && is_string($eingabe['profil']) && $eingabe['profil'] !== $k->profil) {
			// CRA-Kanäle behalten ihr Profil; Hinweisgeber-Kanäle nehmen nur Länderprofile
			if ($k->istCra() || !in_array($eingabe['profil'], ProfilDienst::LAENDER, true)) {
				throw Fehler::ungueltig('profil');
			}
			$k->profil = $eingabe['profil'];
		}
		if (isset($eingabe['status']) && is_string($eingabe['status'])) {
			if (!in_array($eingabe['status'], [Kanal::AKTIV, Kanal::PAUSE, Kanal::ARCHIV], true)) {
				throw Fehler::ungueltig('status');
			}
			// Archivierten Kanal wieder öffnen zählt als neuer aktiver Kanal
			if ($k->status === Kanal::ARCHIV && $eingabe['status'] !== Kanal::ARCHIV && $k->istCra()) {
				$this->craGrenzePruefen();
				// Prüfung CRA-3: Produkte des wieder geöffneten Kanals zählen gegen die Grenze des Bausteins
				$this->cra->produktGrenzePruefen($k->id, count($k->einstellungListeObjekte('cra_produkte')));
			} elseif ($k->status === Kanal::ARCHIV && $eingabe['status'] !== Kanal::ARCHIV) {
				$grenze = $this->plus->kanalGrenze();
				if ($grenze !== 0 && $this->repo->zaehleAktive() >= $grenze) {
					throw $this->repo->zaehleAktive() >= 1 && !$this->plus->hat('kanaele') ? new \OCA\Meldestelle\Lizenz\PlusNoetig('kanaele') : Fehler::konflikt('kanal_grenze');
				}
			}
			$k->status = $eingabe['status'];
		}
		if (isset($eingabe['einstellungen']) && is_array($eingabe['einstellungen'])) {
			$k->einstellungen = $this->einstellungenPruefen($k, $eingabe['einstellungen']);
		}
		if (isset($eingabe['fristen']) && is_array($eingabe['fristen'])) {
			$f = [];
			/** @var mixed $wert */
			foreach ($eingabe['fristen'] as $name => $wert) {
				if (is_string($name) && (is_int($wert) || is_string($wert) || $wert === null)) {
					// Untergrenzen (Prüfung 6 Nr. 129): ablehnen statt still auf den Profilwert zurückfallen
					if (is_int($wert) && isset(ProfilDienst::MINDEST[$name]) && $wert < ProfilDienst::MINDEST[$name]) {
						throw Fehler::ungueltig('frist_zu_kurz');
					}
					$f[$name] = $wert;
				}
			}
			if ($f !== [] && $f !== $k->fristen) {
				// eigene Fristen statt Länderprofil: Plus fristen
				$this->plus->pruefe('fristen');
			}
			$k->fristen = $f;
		}
		if ($this->profile->werte($k)['anonym_pflicht']) {
			$k->einstellungen['anonym'] = true;
		}
		$k->updatedAt = $this->zeit->getTime();
		$this->repo->speichern($k);
		// Prüfung 6 Nr. 129: geänderte Fristen und Regeln mit Alt- und Neuwert ins Protokoll (wirksame Werte, also auch
		// eine Änderung über das Länderprofil); bei Lösch- oder Protokollregeln zusätzlich alle Beteiligten benachrichtigen.
		$nachher = $this->profile->werte($k);
		$details = [];
		if ($profilVorher !== $k->profil) {
			$details['profil'] = [$profilVorher, $k->profil];
		}
		foreach ($nachher as $schl => $neu) {
			if ($vorher[$schl] !== $neu) {
				$details[$schl] = [$vorher[$schl], $neu];
			}
		}
		// Prüfung CRA-10: öffentliche Angaben eines CRA-Kanals (Formular, Advisory, security.txt) mit Alt- und Neuwert
		foreach ($k->istCra() ? self::craProtokollWerte($k) : [] as $schl => $neu) {
			if (($craVorher[$schl] ?? null) !== $neu) {
				$details[$schl] = [$craVorher[$schl] ?? null, $neu];
			}
		}
		$this->protokoll->schreiben($k->id, null, $userId, 'kanal', null, $details);
		if (array_intersect(array_keys($details), ProfilDienst::LOESCH_SCHLUESSEL) !== []) {
			$this->benachrichtigung->regelnGeaendert($k, $userId);
		}
		return $k;
	}

	/**
	 * @param array<array-key, mixed> $e
	 * @return array<string, mixed>
	 */
	private function einstellungenPruefen(Kanal $k, array $e): array {
		$aus = $k->einstellungen + self::standardEinstellungen();
		$text = function (mixed $v, int $max): ?string {
			return is_string($v) && mb_strlen($v) <= $max ? trim($v) : null;
		};
		if (($v = $text($e['organisation'] ?? null, 200)) !== null) {
			$aus['organisation'] = $v;
		}
		if (($v = $text($e['stelle'] ?? null, 200)) !== null) {
			$aus['stelle'] = $v;
		}
		if (($v = $text($e['onion'] ?? null, 255)) !== null) {
			if ($v !== '' && preg_match('#^https?://[a-z2-7]{56}\.onion(/[\w./-]*)?$#', $v) !== 1) {
				throw Fehler::ungueltig('onion');
			}
			$aus['onion'] = $v;
		}
		if (($v = $text($e['mail_betreff'] ?? null, 120)) !== null) {
			$aus['mail_betreff'] = $v;
		}
		foreach (['anonym', 'ohne_js', 'nur_browser', 'verzoegerung'] as $b) {
			if (isset($e[$b]) && is_bool($e[$b])) {
				$aus[$b] = $e[$b];
			}
		}
		foreach (['anhang_max_mb' => [0, 100], 'anhang_anzahl' => [0, 20], 'meldungen_je_stunde' => [1, 10000], 'anhang_mb_je_tag' => [0, 100000]] as $n => [$min, $max]) {
			if (isset($e[$n]) && is_int($e[$n])) {
				$aus[$n] = max($min, min($max, $e[$n]));
			}
		}
		if (isset($e['sprachen']) && is_array($e['sprachen'])) {
			$s = array_values(array_intersect(self::SPRACHEN, array_filter($e['sprachen'], 'is_string')));
			if ($s === []) {
				throw Fehler::ungueltig('sprachen');
			}
			$aus['sprachen'] = $s;
		}
		if (isset($e['typen']) && is_array($e['typen'])) {
			$aus['typen'] = array_values(array_intersect(array_merge(self::STANDARD_TYPEN, ['andere']), array_filter($e['typen'], 'is_string')));
		}
		if (isset($e['kategorien']) && is_array($e['kategorien'])) {
			$kat = [];
			/** @var mixed $kk */
			foreach ($e['kategorien'] as $kk) {
				if (is_string($kk) && trim($kk) !== '' && mb_strlen($kk) <= 100) {
					$kat[] = trim($kk);
				}
			}
			$aus['kategorien'] = array_slice($kat, 0, 40);
		}
		if (isset($e['texte']) && is_array($e['texte'])) {
			$texte = [];
			foreach (self::TEXTE as $name) {
				$t = $e['texte'][$name] ?? null;
				if (!is_array($t)) {
					continue;
				}
				foreach (self::SPRACHEN as $sp) {
					if (isset($t[$sp]) && is_string($t[$sp]) && mb_strlen($t[$sp]) <= 5000) {
						$texte[$name][$sp] = $t[$sp];
					}
				}
			}
			$aus['texte'] = $texte;
		}
		if ($k->istCra()) {
			$aus = $this->craEinstellungenPruefen($k, $e, $aus + self::craEinstellungen());
		}
		return $aus;
	}

	/**
	 * Einstellungen eines CRA-Kanals: Produkte (begrenzt nach Plus-Stufe), Hersteller, Kontakt für security.txt,
	 * Offenlegungsrichtlinie, CSAF-Namensraum, koordinierendes CSIRT, Offenlegungsfrist, Dank an Meldende.
	 *
	 * @param array<array-key, mixed> $e
	 * @param array<string, mixed> $aus
	 * @return array<string, mixed>
	 */
	private function craEinstellungenPruefen(Kanal $k, array $e, array $aus): array {
		if (array_key_exists('cra_produkte', $e)) {
			$aus['cra_produkte'] = $this->cra->produktePruefen($k, $e['cra_produkte']);
		}
		foreach (['cra_hersteller' => 200, 'cra_koordinator' => 200] as $n => $max) {
			if (array_key_exists($n, $e)) {
				$v = $e[$n];
				if (!is_string($v) || mb_strlen($v) > $max || preg_match('/[\x00-\x1f\x7f]/', $v) === 1) {
					throw Fehler::ungueltig($n);
				}
				$aus[$n] = trim($v);
			}
		}
		if (array_key_exists('cra_kontakt', $e)) {
			$v = is_string($e['cra_kontakt']) ? trim($e['cra_kontakt']) : null;
			if ($v === null || strlen($v) > 254 || ($v !== '' && !self::istMail($v) && !self::istHttps($v))) {
				throw Fehler::ungueltig('cra_kontakt');
			}
			$aus['cra_kontakt'] = $v;
		}
		foreach (['cra_richtlinie', 'cra_csaf_ns'] as $n) {
			if (array_key_exists($n, $e)) {
				$v = is_string($e[$n]) ? trim($e[$n]) : null;
				if ($v === null || strlen($v) > 255 || ($v !== '' && !self::istHttps($v))) {
					throw Fehler::ungueltig($n);
				}
				$aus[$n] = $v;
			}
		}
		if (isset($e['cra_offenlegung_tage']) && is_int($e['cra_offenlegung_tage'])) {
			$aus['cra_offenlegung_tage'] = max(0, min(365, $e['cra_offenlegung_tage']));
		}
		if (isset($e['cra_dank']) && is_bool($e['cra_dank'])) {
			$aus['cra_dank'] = $e['cra_dank'];
		}
		return $aus;
	}

	private static function istMail(string $v): bool {
		return filter_var($v, FILTER_VALIDATE_EMAIL) !== false && preg_match('/[\s<>"]/', $v) !== 1;
	}

	/** Nur https-Adressen ohne Leerzeichen, Anführungszeichen, spitze Klammern oder Backslash (landen in security.txt und CSAF). */
	public static function istHttps(string $v): bool {
		return preg_match('#^https://[^\s<>"\\\\]+$#D', $v) === 1 && filter_var($v, FILTER_VALIDATE_URL) !== false;
	}

	/**
	 * Personensuche für Rollen: Anzeigename UND Benutzername (Gesamtprüfung – vorher nur der Anzeigename, „maria.k“
	 * fand Maria Krüger nicht). Ohne Doppelte, höchstens 20 Treffer. search() durchsucht in jedem Backend (auch LDAP) die
	 * Benutzernamen; searchDisplayName() je nach Backend nur Anzeigenamen. search() ist seit NC 27 als veraltet markiert,
	 * hat aber keinen Ersatz für die Suche im Benutzernamen.
	 *
	 * @psalm-suppress DeprecatedMethod
	 * @return list<array{user_id: string, name: string}>
	 */
	public function nutzerSuchen(string $suche): array {
		$suche = mb_substr(trim($suche), 0, 64);
		if ($suche === '') {
			return [];
		}
		$aus = [];
		foreach ([$this->nutzer->search($suche, 20), $this->nutzer->searchDisplayName($suche, 20)] as $treffer) {
			foreach ($treffer as $u) {
				$aus[$u->getUID()] ??= ['user_id' => $u->getUID(), 'name' => $u->getDisplayName()];
			}
		}
		return array_slice(array_values($aus), 0, 20);
	}

	public function kanal(int $id): Kanal {
		$k = $this->repo->finde($id);
		if ($k === null) {
			throw Fehler::nichtGefunden();
		}
		return $k;
	}

	/** Rolle zuweisen. Mehr als ein Bearbeiter und alle anderen Rollen sind Plus (rollen). */
	public function rolleHinzu(int $kanalId, string $userId, string $rolle, ?string $von, ?string $bis, string $admin): Rolle {
		$k = $this->kanal($kanalId);
		if (!in_array($rolle, Rolle::ALLE, true)) {
			throw Fehler::ungueltig('rolle');
		}
		if ($this->nutzer->get($userId) === null) {
			throw Fehler::ungueltig('nutzer');
		}
		$vorhanden = $this->repo->rollenVonKanal($kanalId);
		foreach ($vorhanden as $r) {
			if ($r->userId === $userId && $r->rolle === $rolle) {
				throw Fehler::konflikt('rolle_vorhanden');
			}
		}
		if ($rolle !== Rolle::BEARBEITER || $vorhanden !== []) {
			$this->plus->pruefe('rollen');
		}
		if ($rolle === Rolle::VERTRETUNG) {
			if (($von !== null && !Tage::gueltig($von)) || ($bis !== null && !Tage::gueltig($bis)) || ($von !== null && $bis !== null && $bis < $von)) {
				throw Fehler::ungueltig('zeitraum');
			}
		} else {
			$von = $bis = null;
		}
		$r = new Rolle();
		$r->kanalId = $kanalId;
		$r->userId = $userId;
		$r->rolle = $rolle;
		$r->aktivVon = $von;
		$r->aktivBis = $bis;
		$r->createdAt = $this->zeit->getTime();
		// Ende-zu-Ende für den Zweck dieser Rolle: Nutzer wartet, bis ein Bearbeiter ihn freischaltet
		$r->status = $k->ortFuer($r->zweck()) === Kanal::ORT_BEARBEITER ? Rolle::WARTET : Rolle::AKTIV;
		// Ausweichstelle braucht ein eigenes Schlüsselpaar. Server-Kanal: beim ersten Mal hier im Server-Modus erzeugt.
		// Ende-zu-Ende-Kanal: nie auf dem Server – die Rolle wartet, bis die Ausweichstelle den Schlüssel in ihrem
		// Browser erzeugt (SchluesselDienst::ausweichEinrichten). Sonst könnte sich ein Admin als erste
		// Ausweichstelle eintragen und alle Ausweich-Meldungen lesen, ohne dass ein Bearbeiter etwas freischaltet.
		if ($rolle === Rolle::AUSWEICH && $k->pkAusweich === null) {
			if ($k->schluesselOrt === Kanal::ORT_BEARBEITER) {
				$r->status = Rolle::WARTET;
			} else {
				$paar = Krypto::schluesselpaar();
				$k->pkAusweich = Krypto::b64($paar['pk']);
				$k->skServerAw = $this->crypto->encrypt(Krypto::b64($paar['sk']));
				$k->ortAw = Kanal::ORT_SERVER;
				$k->genAw = 1;
				sodium_memzero($paar['sk']);
				$k->updatedAt = $this->zeit->getTime();
				$this->repo->speichern($k);
				$r->status = Rolle::AKTIV;
			}
		}
		$r = $this->repo->rolleAnlegen($r);
		$this->protokoll->schreiben($kanalId, null, $admin, 'rolle', $userId);
		if ($rolle === Rolle::AUSWEICH) {
			// eigener Eintrag (sichtbar im Protokoll der Bearbeiter) und Benachrichtigung aller Bearbeiter
			$this->protokoll->schreiben($kanalId, null, $admin, 'ausweich', $userId);
			$this->benachrichtigung->ausweichNeu($k);
		} else {
			// Prüfung 4 Nr. 98 b: neue Bearbeiter nicht still eintragen
			$this->benachrichtigung->rolleNeu($k, $userId, $rolle, $admin);
		}
		return $r;
	}

	/** Rolle entfernen – immer erlaubt (Sicherheit), auch ohne Plus. Hüllen des Nutzers werden sofort gelöscht. */
	public function rolleEntfernen(int $kanalId, int $rolleId, string $admin): void {
		$r = $this->repo->rolle($rolleId);
		if ($r === null || $r->kanalId !== $kanalId) {
			throw Fehler::nichtGefunden();
		}
		$this->repo->rolleLoeschen($r->id);
		// Hat der Nutzer im Kanal keine Rolle dieses Zwecks mehr, verliert er auch die Schlüssel-Hülle
		$weiter = array_filter($this->repo->rollenVonKanal($kanalId), fn (Rolle $x) => $x->userId === $r->userId && $x->zweck() === $r->zweck());
		if ($weiter === []) {
			$this->schluessel->kanalHuellenVonNutzerLoeschen($kanalId, $r->userId, $r->zweck());
			// kannte die Person den Kanalschlüssel (Ende-zu-Ende), Wechsel empfehlen (Prüfung 2 Nr. 39)
			$k = $this->repo->finde($kanalId);
			if ($k !== null && $r->status === Rolle::AKTIV) {
				$this->wechsel->merken($k, $r->zweck());
			}
		}
		// Prüfung 5 Nr. 123: betroffene Person auch beim Entfernen und Ändern einer Rolle im Protokoll
		$this->protokoll->schreiben($kanalId, null, $admin, 'rolle', $r->userId);
	}

	/**
	 * Kanal endgültig löschen: nur ohne Fälle und ohne schützenswertes Protokoll (Prüfung 2 Nr. 14). Sonst ließen sich
	 * erst die Fälle und dann mit dem Kanal Zugriffs- und Löschprotokoll beseitigen – auch der Eintrag über einen
	 * benutzten Notfallschlüssel. Solche Kanäle werden archiviert; ihr Protokoll läuft nach der Aufbewahrungsfrist ab,
	 * danach lässt sich der Kanal löschen.
	 */
	public function loeschen(int $id): void {
		$k = $this->kanal($id);
		$z = $this->faelle->zaehler($k->id);
		if ($z['offen'] + $z['abgeschlossen'] > 0) {
			throw Fehler::konflikt('faelle_vorhanden');
		}
		if ($this->protokolle->hatSchuetzenswertes($k->id)) {
			throw Fehler::konflikt('protokoll_vorhanden');
		}
		$this->repo->loeschen($k->id);
	}

	/** Vertretungszeitraum ändern. */
	public function rolleZeitraum(int $kanalId, int $rolleId, ?string $von, ?string $bis, string $admin): void {
		$r = $this->repo->rolle($rolleId);
		if ($r === null || $r->kanalId !== $kanalId || $r->rolle !== Rolle::VERTRETUNG) {
			throw Fehler::nichtGefunden();
		}
		if (($von !== null && !Tage::gueltig($von)) || ($bis !== null && !Tage::gueltig($bis)) || ($von !== null && $bis !== null && $bis < $von)) {
			throw Fehler::ungueltig('zeitraum');
		}
		$r->aktivVon = $von;
		$r->aktivBis = $bis;
		$this->repo->rolleSpeichern($r);
		$this->protokoll->schreiben($kanalId, null, $admin, 'rolle', $r->userId);
	}
}
