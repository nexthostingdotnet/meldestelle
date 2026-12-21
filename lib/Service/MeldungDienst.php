<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\Db\Fall;
use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Db\Rolle;
use OCA\Meldestelle\Plus\Plus;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Security\ICrypto;

/**
 * Eingang einer Meldung über die öffentliche Seite – mit und ohne JavaScript (PLAN-A 5.4).
 *  - ohne JS: Klartext nur im Arbeitsspeicher; der Server bereinigt Anhänge, erzeugt Code und Schlüssel und
 *    verschlüsselt sofort mit den öffentlichen Schlüsseln des Kanals (modus = server).
 *  - mit JS: der Browser hat schon alles verschlüsselt; der Server prüft nur Formate und Grenzen (modus = browser).
 * Nie: IP-Adresse, Uhrzeit des Eingangs (nur der Tag), Log-Zeilen.
 * Anhänge: einzeln nacheinander verarbeitet und sofort gespeichert (nie alle zugleich im Arbeitsspeicher), Summe je
 * Meldung begrenzt; im Klartext-Weg höchstens ein Viertel von memory_limit je Datei. Ein PHP-Abbruch wegen
 * Speichermangel liefe an FehlerMiddleware vorbei und stünde mit IP-Adresse im Nextcloud-Log.
 *
 * @psalm-api
 */
class MeldungDienst {
	public const MAX_TEXT = 20000;
	/** Höchstsumme aller Anhänge einer Meldung (MB), unabhängig von Anzahl × Einzelgrenze. */
	public const SUMME_MAX_MB = 100;
	/** Standard-Tagesgrenze für Anhänge je Kanal in MB (Prüfung 2 Nr. 38). */
	public const ANHANG_MB_JE_TAG = 1024;
	/** Spielraum für den Aufschlag der Verschlüsselung (Kopf, 17 Byte je MiB). */
	private const TOLERANZ = 1048576;

	public function __construct(
		private FallRepo $faelle,
		private KanalRepo $kanaele,
		private ProfilDienst $profile,
		private FristDienst $fristen,
		private LoeschRegel $loeschRegel,
		private Bereinigung $bereinigung,
		private AnhangSpeicher $speicher,
		private DrosselDienst $drossel,
		private Plus $plus,
		private ICrypto $crypto,
		private ITimeFactory $zeit,
		private Benachrichtigung $benachrichtigung,
	) {
	}

	/** Marke gegen Spam: Zeitpunkt der Formularausgabe mit HMAC (ohne Bezug zum Absender). */
	public function formularMarke(Kanal $k): string {
		$t = (string)$this->zeit->getTime();
		return $t . '.' . bin2hex($this->crypto->calculateHMAC('formular|' . $k->token . '|' . $t));
	}

	/** Marke gültig und Mindest-Ausfüllzeit (3 s) eingehalten, höchstens 24 h alt? */
	public function markeGueltig(Kanal $k, string $marke): bool {
		$teile = explode('.', $marke, 2);
		if (count($teile) !== 2 || !ctype_digit($teile[0])) {
			return false;
		}
		$t = (int)$teile[0];
		$alter = $this->zeit->getTime() - $t;
		return $alter >= 3 && $alter <= 86400 && hash_equals(bin2hex($this->crypto->calculateHMAC('formular|' . $k->token . '|' . $teile[0])), $teile[1]);
	}

	/**
	 * Wurde im Browser für den Schlüssel versiegelt, den der Kanal jetzt hat? Ein Formular kann stundenlang offen
	 * stehen; stellt die Stelle in der Zeit um oder wechselt den Schlüssel, könnte niemand die Meldung je öffnen – die
	 * meldende Person bekäme trotzdem eine Eingangsbestätigung. Leer: ältere Seite ohne diese Angabe.
	 */
	public function schluesselAktuell(Kanal $k, string $pk, bool $ausweich): bool {
		return $pk === '' || $pk === $k->pk($ausweich ? 'ausweich' : 'kanal');
	}

	/** Darf der Kanal gerade Meldungen annehmen (Drossel)? Zählt den Versuch. */
	public function drosselOk(Kanal $k): bool {
		$grenze = $k->einstellungInt('meldungen_je_stunde', 30);
		if ($this->drossel->zaehlen('meldung', $k->id, $grenze)) {
			if (!$this->drossel->zaehlen('meldung_hinweis', $k->id, 1)) {
				$this->benachrichtigung->drossel($k);
			}
			return false;
		}
		return true;
	}

	/**
	 * Anhang-Menge je Kanal und Tag (Prüfung 2 Nr. 38): Ohne Konto ließen sich sonst rund 3 GB je Stunde ablegen.
	 * Zählt die Megabyte dieses Versuchs (aufgerundet); über der Grenze wird der Versuch abgelehnt und die Admins
	 * erfahren es einmal am Tag. 0 MB (keine Anhänge) zählt nicht.
	 *
	 * @param list<int> $groessen Byte je Datei
	 */
	public function anhangTagOk(Kanal $k, array $groessen): bool {
		$summe = array_sum($groessen);
		if ($summe <= 0) {
			return true;
		}
		$mb = intdiv($summe + 1048575, 1048576);
		if ($this->drossel->tagesGrenzeUeberschritten('anhang_mb', $k->id, $mb, $k->einstellungInt('anhang_mb_je_tag', self::ANHANG_MB_JE_TAG))) {
			if (!$this->drossel->zaehlenTag('anhang_hinweis', $k->id, 1, 1)) {
				$this->benachrichtigung->anhangGrenze($k);
			}
			return false;
		}
		return true;
	}

	/**
	 * Meldung ohne JavaScript (Klartext über TLS).
	 *
	 * @param array{kategorie: string, beschreibung: string, wann_wo: string, beteiligte: string, anonym: bool, name: string, kontakt: string, ausweich: bool, gespraech: bool, mail: string, cra?: array{produkt: string, version: string, schritte: string, auswirkung: string, ausgenutzt: string, cvss: string, nennung: bool}|null} $e
	 * @param list<array{tmp: string, groesse: int}> $dateien
	 * @return array{nummer: string, code: string, eingang: string, rueckmeldung: string, nicht_bereinigt: int}
	 */
	public function ohneJs(Kanal $k, array $e, array $dateien): array {
		try {
			return $this->ohneJsVerarbeiten($k, $e, $dateien);
		} finally {
			// auf jedem Weg (auch Fehler mitten in der Verarbeitung): Klartext-Uploads überschreiben und löschen
			foreach ($dateien as $d) {
				self::tmpVernichten($d['tmp']);
			}
		}
	}

	/**
	 * @param array{kategorie: string, beschreibung: string, wann_wo: string, beteiligte: string, anonym: bool, name: string, kontakt: string, ausweich: bool, gespraech: bool, mail: string, cra?: array{produkt: string, version: string, schritte: string, auswirkung: string, ausgenutzt: string, cvss: string, nennung: bool}|null} $e
	 * @param list<array{tmp: string, groesse: int}> $dateien
	 * @return array{nummer: string, code: string, eingang: string, rueckmeldung: string, nicht_bereinigt: int}
	 */
	private function ohneJsVerarbeiten(Kanal $k, array $e, array $dateien): array {
		$beschreibung = trim($e['beschreibung']);
		if ($beschreibung === '' || mb_strlen($beschreibung) > self::MAX_TEXT) {
			throw Fehler::ungueltig('beschreibung');
		}
		foreach (['wann_wo', 'beteiligte', 'name', 'kontakt', 'kategorie'] as $f) {
			if (mb_strlen($e[$f]) > 2000) {
				throw Fehler::ungueltig($f);
			}
		}
		// Kanal nimmt keine anonymen Meldungen an: Angaben bleiben, „anonym“ ist dann aus
		$anonym = $e['anonym'] && $k->einstellungBool('anonym', true);
		$this->dateienPruefen($k, $dateien, true);

		$fallSchl = Krypto::neuerSchluessel();
		$dialogSchl = Krypto::neuerSchluessel();
		$code = Krypto::neuerCode();
		$melder = Krypto::ausCode($code);
		$zweck = $this->zweck($k, $e['ausweich']);
		$pk = Krypto::unb64((string)$k->pk($zweck));

		$cra = $k->istCra() ? self::craFelder($k, $e['cra'] ?? null, $anonym) : null;
		$kopf = Krypto::jsonVerschluesseln(['v' => 1, 'kategorie' => $cra === null ? $e['kategorie'] : '', 'titel' => '', 'anonym' => $anonym] + ($cra === null ? [] : ['art' => 'cra']), $fallSchl);
		$meldung = Krypto::jsonVerschluesseln([
			'v' => 1,
			'beschreibung' => $beschreibung,
			'wann_wo' => $cra === null ? trim($e['wann_wo']) : '',
			'beteiligte' => $cra === null ? trim($e['beteiligte']) : '',
			'name' => $anonym ? '' : trim($e['name']),
			'kontakt' => $anonym ? '' : trim($e['kontakt']),
			'gespraech' => $cra === null && $e['gespraech'],
		] + ($cra === null ? [] : ['art' => 'cra', 'cra' => $cra]), $fallSchl);

		// Anhänge erst beim Speichern lesen, bereinigen, verschlüsseln und schreiben – eine Datei nach der anderen
		$anhaenge = [];
		$nichtBereinigt = 0;
		$typen = $k->einstellungListe('typen');
		foreach ($dateien as $i => $d) {
			$anhaenge[] = function (Fall $fall, int $eintrag) use ($k, $d, $i, $typen, $fallSchl, &$nichtBereinigt): void {
				$b = $this->bereinigt($d['tmp'], $typen);
				if ($b['status'] === Bereinigung::NICHT) {
					$nichtBereinigt++;
				}
				$meta = Krypto::jsonVerschluesseln(['v' => 1, 'name' => 'Anhang-' . ($i + 1) . '.' . $b['endung'], 'typ' => $b['typ'], 'status' => $b['status']], $fallSchl);
				$this->anhangSpeichern($k, $fall, $eintrag, 'fall', $b['daten'], $fallSchl, $meta);
			};
		}

		try {
			$fall = $this->anlegen($k, $e['ausweich'], 'server', $kopf, $e['gespraech'], $e['mail'], $melder['auth_hash'], Krypto::b64($melder['pk']), [
				['art' => 'fall', 'empf_typ' => $zweck, 'huelle' => Krypto::versiegeln($fallSchl, $pk)],
				['art' => 'dialog', 'empf_typ' => $zweck, 'huelle' => Krypto::versiegeln($dialogSchl, $pk)],
				['art' => 'dialog', 'empf_typ' => 'melder', 'huelle' => Krypto::versiegeln($dialogSchl, $melder['pk'])],
			], $meldung, $anhaenge);
		} finally {
			// Closures halten eine Kopie des Fallschlüssels: erst freigeben, dann überschreiben
			unset($anhaenge);
			sodium_memzero($fallSchl);
			sodium_memzero($dialogSchl);
			sodium_memzero($melder['sk']);
		}

		return [
			'nummer' => $fall->nummer,
			'code' => Krypto::gruppiert($code),
			'eingang' => $fall->eingangTag,
			'rueckmeldung' => (string)$fall->rueckmFaellig,
			'nicht_bereinigt' => $nichtBereinigt,
		];
	}

	/**
	 * Zusatzfelder einer Meldung im CRA-Kanal (ohne JavaScript). Mit JavaScript baut der Browser dieselbe Struktur.
	 *
	 * @param array{produkt: string, version: string, schritte: string, auswirkung: string, ausgenutzt: string, cvss: string, nennung: bool}|null $c
	 * @return array{produkt: string, version: string, schritte: string, auswirkung: string, ausgenutzt: string, cvss: string, nennung: bool}
	 */
	public static function craFelder(Kanal $k, ?array $c, bool $anonym): array {
		if ($c === null) {
			throw Fehler::ungueltig('produkt');
		}
		$ids = array_map(fn (array $p) => $p['id'] ?? null, $k->einstellungListeObjekte('cra_produkte'));
		if ($c['produkt'] !== 'andere' && !in_array($c['produkt'], $ids, true)) {
			throw Fehler::ungueltig('produkt');
		}
		if (mb_strlen($c['schritte']) > self::MAX_TEXT) {
			throw Fehler::ungueltig('schritte');
		}
		foreach (['version' => 200, 'auswirkung' => 2000, 'cvss' => 200] as $f => $max) {
			if (mb_strlen($c[$f]) > $max) {
				throw Fehler::ungueltig($f);
			}
		}
		return [
			'produkt' => $c['produkt'],
			'version' => trim($c['version']),
			'schritte' => trim($c['schritte']),
			'auswirkung' => trim($c['auswirkung']),
			'ausgenutzt' => in_array($c['ausgenutzt'], ['ja', 'nein'], true) ? $c['ausgenutzt'] : 'unbekannt',
			'cvss' => trim($c['cvss']),
			'nennung' => !$anonym && $c['nennung'],
		];
	}

	/**
	 * Meldung mit JavaScript: alles schon im Browser verschlüsselt.
	 *
	 * @param array{kopf: string, meldung: string, h_fall: string, h_dialog: string, h_melder: string, melder_pk: string, melder_auth: string, ausweich: bool, gespraech: bool, mail: string} $e
	 * @param list<array{tmp: string, groesse: int, meta: string}> $dateien bereits verschlüsselt
	 * @return array{nummer: string, eingang: string, rueckmeldung: string}
	 */
	public function mitJs(Kanal $k, array $e, array $dateien): array {
		if (!Krypto::istChiffrat($e['kopf'], 8192) || !Krypto::istChiffrat($e['meldung'], 200000)) {
			throw Fehler::ungueltig('chiffrat');
		}
		foreach (['h_fall', 'h_dialog', 'h_melder'] as $h) {
			if (!Krypto::istHuelle($e[$h])) {
				throw Fehler::ungueltig('huelle');
			}
		}
		if (!Krypto::istPk($e['melder_pk']) || preg_match('/^[0-9a-f]{64}$/', $e['melder_auth']) !== 1) {
			throw Fehler::ungueltig('melder');
		}
		$this->dateienPruefen($k, array_map(fn (array $d) => ['tmp' => $d['tmp'], 'groesse' => $d['groesse']], $dateien), false);
		$anhaenge = [];
		foreach ($dateien as $d) {
			if (!Krypto::istChiffrat($d['meta'], 4096)) {
				throw Fehler::ungueltig('anhang_meta');
			}
			// Chiffrat direkt aus der Upload-Datei in den Speicher streamen (nie ganz im Arbeitsspeicher)
			$anhaenge[] = function (Fall $fall, int $eintrag) use ($k, $d): void {
				$n = is_file($d['tmp']) ? (int)filesize($d['tmp']) : 0;
				$h = $n >= 1 + 24 + 4 + 17 ? fopen($d['tmp'], 'rb') : false;
				if ($h === false) {
					throw Fehler::ungueltig('anhang');
				}
				try {
					if (fread($h, 1) !== Krypto::VERSION) {
						throw Fehler::ungueltig('anhang');
					}
					rewind($h);
					$id = $this->faelle->anhangAnlegen($fall->id, $eintrag, 'fall', $fall->gen, max(0, $n - 25), $d['meta']);
					$this->faelle->anhangPfad($id, $this->speicher->schreiben($k->id, $fall->id, $id, $h));
				} finally {
					AnhangSpeicher::schliessen($h);
					self::tmpVernichten($d['tmp']);
				}
			};
		}
		$zweck = $this->zweck($k, $e['ausweich']);
		try {
			$fall = $this->anlegen($k, $e['ausweich'], 'browser', $e['kopf'], $e['gespraech'], $e['mail'], $e['melder_auth'], $e['melder_pk'], [
				['art' => 'fall', 'empf_typ' => $zweck, 'huelle' => $e['h_fall']],
				['art' => 'dialog', 'empf_typ' => $zweck, 'huelle' => $e['h_dialog']],
				['art' => 'dialog', 'empf_typ' => 'melder', 'huelle' => $e['h_melder']],
			], $e['meldung'], $anhaenge);
		} finally {
			foreach ($dateien as $d) {
				self::tmpVernichten($d['tmp']);
			}
		}
		return ['nummer' => $fall->nummer, 'eingang' => $fall->eingangTag, 'rueckmeldung' => (string)$fall->rueckmFaellig];
	}

	/**
	 * Ausweich-Weg anbieten? Solange der Kanal einen Ausweich-Schlüssel und eine aktive Ausweichstelle hat –
	 * unabhängig von Plus: Läuft die Lizenz ab, sperrt das nur Neues (PLAN-A 2.3), der Schutz für Melder bleibt.
	 */
	public function ausweichMoeglich(Kanal $k): bool {
		if ($k->pkAusweich === null) {
			return false;
		}
		foreach ($this->kanaele->rollenVonKanal($k->id) as $r) {
			if ($r->rolle === Rolle::AUSWEICH && $r->status === Rolle::AKTIV) {
				return true;
			}
		}
		return false;
	}

	public function rueckkanal(): bool {
		return $this->plus->hat('rueckkanal');
	}

	public function gespraechMoeglich(): bool {
		return $this->plus->hat('fristen');
	}

	/** Ausweichstelle, wenn der Kanal eine hat (siehe ausweichMoeglich, ohne Plus-Bedingung). */
	private function zweck(Kanal $k, bool $ausweich): string {
		if (!$ausweich) {
			return 'kanal';
		}
		if (!$this->ausweichMoeglich($k)) {
			throw Fehler::ungueltig('ausweich');
		}
		return 'ausweich';
	}

	/** Höchstsumme aller Anhänge einer Meldung in Byte: Anzahl × Einzelgrenze, höchstens SUMME_MAX_MB. */
	public static function summeGrenze(Kanal $k): int {
		return min($k->einstellungInt('anhang_anzahl', 5) * $k->einstellungInt('anhang_max_mb', 10), self::SUMME_MAX_MB) * 1048576;
	}

	/**
	 * Größter Anhang in MB, den diese Nextcloud wirklich annimmt: Einstellung des Kanals, höchstens die Grenzen von PHP
	 * (upload_max_filesize, post_max_size). Sonst verspräche das Formular 10 MB und PHP verwürfe die Datei.
	 */
	public static function anhangMaxMb(Kanal $k, ?string $datei = null, ?string $anfrage = null): int {
		$mb = $k->einstellungInt('anhang_max_mb', 10);
		foreach ([$datei ?? (string)ini_get('upload_max_filesize'), $anfrage ?? (string)ini_get('post_max_size')] as $grenze) {
			$bytes = self::iniBytes($grenze);
			if ($bytes > 0) {
				$mb = min($mb, max(1, intdiv($bytes, 1048576)));
			}
		}
		return $mb;
	}

	/** Summe aller Anhänge in MB, wie das Formular sie nennt: summeGrenze(), höchstens post_max_size von PHP. */
	public static function anhangSummeMb(Kanal $k, ?string $anfrage = null): int {
		$mb = intdiv(self::summeGrenze($k), 1048576);
		$bytes = self::iniBytes($anfrage ?? (string)ini_get('post_max_size'));
		return $bytes > 0 ? min($mb, max(1, intdiv($bytes, 1048576))) : $mb;
	}

	/** Größenangabe aus der php.ini in Byte; 0 = keine Grenze. */
	private static function iniBytes(string $wert): int {
		$roh = strtolower(trim($wert));
		$zahl = (int)$roh;
		if ($zahl <= 0) {
			return 0;
		}
		return match (substr($roh, -1)) {
			'g' => $zahl * 1073741824,
			'm' => $zahl * 1048576,
			'k' => $zahl * 1024,
			default => $zahl,
		};
	}

	/**
	 * Größte Datei, die der Server im Klartext bereinigen kann, ohne an memory_limit zu stoßen: ein Viertel davon
	 * (Rohdaten, bereinigte Fassung, ZIP-Inhalt liegen zeitweise nebeneinander).
	 */
	public static function klartextGrenze(?string $limit = null): int {
		$bytes = self::iniBytes($limit ?? (string)ini_get('memory_limit'));
		return $bytes === 0 ? PHP_INT_MAX : intdiv($bytes, 4);
	}

	/**
	 * Anzahl, Einzelgröße und Summe prüfen. Bei Fehler werden alle Upload-Dateien vernichtet.
	 *
	 * @param list<array{tmp: string, groesse: int}> $dateien
	 * @param bool $klartext Server bereinigt im Klartext (Weg ohne JavaScript, Melder-Antwort)
	 */
	private function dateienPruefen(Kanal $k, array $dateien, bool $klartext): void {
		$fehler = self::dateienFehler($k, array_map(fn (array $d) => $d['groesse'], $dateien), $klartext);
		if ($fehler === null && !$this->anhangTagOk($k, array_map(fn (array $d) => $d['groesse'], $dateien))) {
			$fehler = 'anhang_tag';
		}
		if ($fehler !== null) {
			foreach ($dateien as $d) {
				self::tmpVernichten($d['tmp']);
			}
			throw Fehler::ungueltig($fehler);
		}
	}

	/**
	 * @param list<int> $groessen
	 * @return ?string Fehlerkürzel oder null
	 */
	public static function dateienFehler(Kanal $k, array $groessen, bool $klartext, ?string $memoryLimit = null): ?string {
		if (count($groessen) > $k->einstellungInt('anhang_anzahl', 5)) {
			return 'anhang_anzahl';
		}
		// „0 = keine Anhänge“: Der Spielraum unten ließe sonst trotzdem Dateien bis 1 MB durch
		if ($groessen !== [] && $k->einstellungInt('anhang_max_mb', 10) === 0) {
			return 'anhang_anzahl';
		}
		$max = $k->einstellungInt('anhang_max_mb', 10) * 1048576 + self::TOLERANZ;
		if ($klartext) {
			$max = min($max, self::klartextGrenze($memoryLimit));
		}
		foreach ($groessen as $g) {
			if ($g > $max) {
				return 'anhang_groesse';
			}
		}
		return array_sum($groessen) > self::summeGrenze($k) + self::TOLERANZ ? 'anhang_summe' : null;
	}

	/**
	 * Upload-Datei lesen, sofort vernichten, Typ prüfen, bereinigen. Rohdaten werden überschrieben.
	 *
	 * @param list<string> $typen erlaubte Typen des Kanals
	 * @return array{daten: string, status: string, typ: string, endung: string}
	 */
	public function bereinigt(string $tmp, array $typen): array {
		$roh = is_file($tmp) && filesize($tmp) <= self::klartextGrenze() ? file_get_contents($tmp) : false;
		self::tmpVernichten($tmp);
		if ($roh === false) {
			throw Fehler::ungueltig('anhang');
		}
		if (!in_array(Bereinigung::typ($roh), $typen, true) && !in_array('andere', $typen, true)) {
			sodium_memzero($roh);
			throw Fehler::ungueltig('anhang_typ');
		}
		$b = $this->bereinigung->bereinigen($roh);
		sodium_memzero($roh);
		return $b;
	}

	/**
	 * Anhang verschlüsseln und speichern: Chiffrat in einen Temp-Stream (nur verschlüsselt, nie Klartext), von dort
	 * in die App-Daten. Klartext liegt nur einmal im Speicher.
	 */
	public function anhangSpeichern(Kanal $k, Fall $fall, ?int $eintrag, string $art, string $klar, string $schluessel, string $meta): int {
		$c = self::dateiStrom($klar, $schluessel);
		try {
			$id = $this->faelle->anhangAnlegen($fall->id, $eintrag, $art, $fall->gen, strlen($klar), $meta);
			$this->faelle->anhangPfad($id, $this->speicher->schreiben($k->id, $fall->id, $id, $c));
			return $id;
		} finally {
			AnhangSpeicher::schliessen($c);
		}
	}

	/**
	 * @param list<array{art: string, empf_typ: string, huelle: string}> $huellen
	 * @param list<\Closure(Fall, int): void> $anhaenge schreiben je einen Anhang (nacheinander, in der Transaktion)
	 */
	private function anlegen(Kanal $k, bool $ausweich, string $modus, string $kopf, bool $gespraech, string $mail, string $authHash, string $melderPk, array $huellen, string $meldung, array $anhaenge): Fall {
		$jetzt = $this->zeit->getTime();
		$heute = Tage::ausZeit($jetzt);
		$w = $this->profile->werte($k);
		$f = new Fall();
		$f->kanalId = $k->id;
		do {
			$f->nummer = Krypto::neueNummer();
		} while (!$this->faelle->nummerFrei($f->nummer));
		$f->status = Fall::NEU;
		$f->quelle = 'formular';
		$f->modus = $modus;
		$f->ausweich = $ausweich;
		$f->eingangTag = $heute;
		// Eingangsbestätigung erfolgt sofort auf dem Bildschirm
		$f->bestaetigtTag = $heute;
		$f->rueckmFaellig = $this->fristen->rueckmeldungFaellig($heute, $heute, $w);
		// Prüfung CRA-10: CRA-Kanäle kennen kein Gespräch (das Formular hat das Feld nicht, auch ein Admin-Profil ändert das nicht)
		if ($gespraech && !$k->istCra() && $this->plus->hat('fristen')) {
			$f->gespraechFaellig = $this->fristen->gespraechFaellig($heute, $w);
		}
		$f->letzteVerarbTag = $heute;
		$f->melderAuth = $authHash;
		$f->melderPk = $melderPk;
		$f->kopf = $kopf;
		$f->gen = $k->genFuer($ausweich ? 'ausweich' : 'kanal');
		$f->ungelesen = true;
		// Uhrzeit nur auf die volle Stunde (Abgleich mit fremden Netzwerk-Logs erschweren, PLAN-A 4)
		$stunde = $jetzt - ($jetzt % 3600);
		$f->updatedAt = $stunde;
		$mail = trim($mail);
		if ($mail !== '' && $this->plus->hat('rueckkanal')) {
			if (!filter_var($mail, FILTER_VALIDATE_EMAIL) || strlen($mail) > 254) {
				throw Fehler::ungueltig('mail');
			}
			$f->mailHinweis = $this->crypto->encrypt($mail);
		}
		if ($this->plus->hat('loeschung')) {
			$f->loeschenAb = $this->loeschRegel->loeschenAb($f, $w);
		}
		$angelegt = null;
		try {
			/** @var Fall $fall */
			$fall = $this->faelle->transaktion(function () use ($f, $huellen, $meldung, $anhaenge, $k, $heute, $stunde, &$angelegt): Fall {
				// Seit dem Laden des Kanals den Schlüssel gewechselt? Dann wären die Hüllen für immer unlesbar.
				if ($this->kanaele->genGesperrt($k->id, $f->zweck()) !== $f->gen) {
					throw Fehler::konflikt('schluessel');
				}
				$fall = $this->faelle->anlegen($f);
				$angelegt = $fall->id;
				foreach ($huellen as $h) {
					$this->faelle->huelleAnlegen($fall->id, $h['art'], $fall->gen, $h['empf_typ'], $h['empf_typ'] === 'melder' ? '' : (string)$k->id, $h['huelle']);
				}
				$eintrag = $this->faelle->eintragAnlegen($fall->id, 'meldung', null, 'fall', $fall->gen, $meldung, $heute, $stunde);
				foreach ($anhaenge as $schreiben) {
					$schreiben($fall, $eintrag);
				}
				return $fall;
			});
		} catch (\Throwable $t) {
			// Datenbank ist zurückgerollt; schon geschriebene Anhang-Dateien ebenfalls entfernen
			if ($angelegt !== null) {
				$this->speicher->fallLoeschen($k->id, $angelegt);
			}
			throw $t;
		}
		$this->benachrichtigung->neueMeldung($k, $fall);
		return $fall;
	}

	/**
	 * Klartext verschlüsseln (secretstream) in einen Temp-Stream. Ab 2 MB legt PHP ihn als Datei ab – darin steht
	 * nur Chiffrat. Der Aufrufer schließt den Stream.
	 *
	 * @return resource
	 */
	public static function dateiStrom(string $klar, string $schluessel) {
		$aus = fopen('php://temp/maxmemory:2097152', 'w+b');
		if ($aus === false) {
			throw new \RuntimeException('speicher');
		}
		Krypto::dateiVerschluesselnText($klar, $aus, $schluessel);
		rewind($aus);
		return $aus;
	}

	/** PHP-Upload-Datei überschreiben und löschen (Klartext soll nicht im Upload-Verzeichnis liegen bleiben). */
	public static function tmpVernichten(string $pfad): void {
		if ($pfad === '' || !is_file($pfad)) {
			return;
		}
		$n = (int)filesize($pfad);
		$h = @fopen($pfad, 'r+b');
		if ($h !== false) {
			$block = str_repeat("\0", 65536);
			for ($i = 0; $i < $n; $i += 65536) {
				fwrite($h, $block, min(65536, $n - $i));
			}
			fflush($h);
			fclose($h);
		}
		@unlink($pfad);
	}
}
