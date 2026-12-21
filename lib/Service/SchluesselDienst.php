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
use OCA\Meldestelle\Db\SchluesselRepo;
use OCA\Meldestelle\Plus\Plus;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Security\ICrypto;

/**
 * Schlüssel (PLAN-A 5.4). Entschlüsselt wird immer im Browser des Bearbeiters.
 *  - Ort „server“: der Server händigt berechtigten Nutzern den privaten Kanalschlüssel aus (gratis; der Admin
 *    könnte technisch lesen – das sagt die App offen).
 *  - Ort „bearbeiter“ (Plus e2e): je Bearbeiter versiegelt; der Server sieht nur Hüllen.
 * Wer Schlüssel austauscht (Umstellung, Wechsel, Notfall), muss beweisen, dass er den aktuellen Kanalschlüssel kennt
 * (Beweis: Zufallswert, für den Kanal versiegelt; der Browser öffnet ihn). So kann kein Nutzer ohne Schlüssel die
 * Hüllen durch unbrauchbare ersetzen.
 *
 * @psalm-api
 */
class SchluesselDienst {
	public const BEWEIS_DAUER = 600;

	public function __construct(
		private ZugriffDienst $zugriff,
		private KanalRepo $kanaele,
		private FallRepo $faelle,
		private SchluesselRepo $repo,
		private Plus $plus,
		private ICrypto $crypto,
		private ITimeFactory $zeit,
		private ProtokollDienst $protokoll,
		private Benachrichtigung $benachrichtigung,
	) {
	}

	/**
	 * Was der Browser zum Öffnen der Fälle eines Kanals braucht.
	 *
	 * @return array{ort: string, gen: int, pk: ?string, sk?: string, huelle?: ?string, notfall: bool}
	 */
	public function kanalSchluessel(string $uid, int $kanalId, string $zweck): array {
		$k = $this->zugriff->kanal($uid, $kanalId, 'schluessel', $zweck);
		$ort = $k->ortFuer($zweck);
		$gen = $k->genFuer($zweck);
		$aus = ['ort' => $ort, 'gen' => $gen, 'pk' => $k->pk($zweck), 'notfall' => ($zweck === 'ausweich' ? $k->pkNotfallAw : $k->pkNotfall) !== null];
		if ($ort === Kanal::ORT_SERVER) {
			$verschlossen = $zweck === 'ausweich' ? $k->skServerAw : $k->skServer;
			if ($verschlossen === null) {
				throw Fehler::nichtGefunden();
			}
			$aus['sk'] = $this->crypto->decrypt($verschlossen);
			return $aus;
		}
		$aus['huelle'] = $this->repo->kanalHuelle($k->id, $zweck, $gen, 'nutzer', $uid);
		return $aus;
	}

	/** Im Server-Modus: Fallschlüssel für einen Dritten mit Freigabe (Server öffnet die Kanal-Hülle). */
	public function fallSchluesselFuerFreigabe(Fall $f): ?string {
		$k = $this->kanaele->finde($f->kanalId);
		if ($k === null || $k->ortFuer($f->zweck()) !== Kanal::ORT_SERVER) {
			return null;
		}
		$verschlossen = $f->ausweich ? $k->skServerAw : $k->skServer;
		if ($verschlossen === null) {
			return null;
		}
		$sk = Krypto::unb64($this->crypto->decrypt($verschlossen));
		foreach ($this->faelle->huellen($f->id) as $h) {
			if ($h['art'] === 'fall' && $h['empf_typ'] === $f->zweck()) {
				try {
					return Krypto::b64(Krypto::oeffnen($h['huelle'], $sk));
				} catch (KryptoFehler) {
					return null;
				} finally {
					sodium_memzero($sk);
				}
			}
		}
		return null;
	}

	// ---- eigene Schlüssel der Bearbeiter ----

	/** @return array<string, mixed>|null */
	public function meiner(string $uid): ?array {
		$s = $this->repo->nutzer($uid);
		if ($s === null) {
			return null;
		}
		return [
			'pk' => $s['pk'], 'sk_verschl' => $s['sk_verschl'], 'salz' => $s['salz'], 'kdf' => $s['kdf'],
			'sk_wiederherst' => $s['sk_wiederherst'], 'pruefwert' => $s['pruefwert'],
		];
	}

	public function nutzerPk(string $uid): ?string {
		return $this->repo->nutzer($uid)['pk'] ?? null;
	}

	/** Eigenes Schlüsselpaar anlegen (im Browser erzeugt). Nur wer eine Rolle hat. */
	public function anlegen(string $uid, string $pk, string $skVerschl, string $salz, string $kdf, string $skWiederherst): void {
		if ($this->zugriff->alleRollen($uid) === [] && $this->zugriff->sichtbareFaelle($uid) === []) {
			throw Fehler::verboten();
		}
		if (!Krypto::istPk($pk) || !Krypto::istChiffrat($skVerschl, 400) || !Krypto::istChiffrat($skWiederherst, 400) || preg_match('#^[A-Za-z0-9+/=]{16,64}$#', $salz) !== 1 || preg_match('/^argon2id13:\d{1,2}:\d{6,10}$/', $kdf) !== 1) {
			throw Fehler::ungueltig('schluessel');
		}
		$alt = $this->repo->nutzer($uid);
		$this->repo->nutzerSpeichern($uid, $pk, $skVerschl, $salz, $kdf, $skWiederherst, Krypto::pruefwert(Krypto::unb64($pk)), $this->zeit->getTime());
		if ($alt !== null && $alt['pk'] !== $pk) {
			// neues Schlüsselpaar: alte Hüllen sind wertlos, Rollen mit Ende-zu-Ende warten auf neue Freischaltung
			foreach ($this->zugriff->alleRollen($uid) as $r) {
				$k = $this->kanaele->finde($r->kanalId);
				if ($k !== null && $k->ortFuer($r->zweck()) === Kanal::ORT_BEARBEITER) {
					$r->status = Rolle::WARTET;
					$this->kanaele->rolleSpeichern($r);
				}
			}
		}
		foreach (array_unique(array_map(fn (Rolle $r) => $r->kanalId, $this->zugriff->alleRollen($uid))) as $kid) {
			$this->protokoll->schreiben($kid, null, $uid, 'schluessel');
		}
	}

	/** Passwort oder Wiederherstellungscode geändert: nur neue Hüllen um denselben privaten Schlüssel. */
	public function huellenAendern(string $uid, string $skVerschl, string $salz, string $kdf, ?string $skWiederherst): void {
		if ($this->repo->nutzer($uid) === null) {
			throw Fehler::nichtGefunden();
		}
		if (!Krypto::istChiffrat($skVerschl, 400) || ($skWiederherst !== null && !Krypto::istChiffrat($skWiederherst, 400)) || preg_match('#^[A-Za-z0-9+/=]{16,64}$#', $salz) !== 1 || preg_match('/^argon2id13:\d{1,2}:\d{6,10}$/', $kdf) !== 1) {
			throw Fehler::ungueltig('schluessel');
		}
		$this->repo->nutzerHuellen($uid, $skVerschl, $salz, $kdf, $skWiederherst, $this->zeit->getTime());
	}

	/**
	 * Wartende Personen mit ihrem öffentlichen Schlüssel. Bewusst ohne gespeicherten Prüfwert: Der Browser berechnet
	 * ihn aus genau dem pk, an den er beim Freischalten versiegelt (sonst ließe sich der pk in der DB tauschen und
	 * der alte Prüfwert stehen lassen).
	 *
	 * @return list<array{user_id: string, rolle: string, pk: ?string}>
	 */
	public function wartende(string $uid, int $kanalId, string $zweck): array {
		$k = $this->zugriff->kanal($uid, $kanalId, 'schluessel_verwalten', $zweck);
		$aus = [];
		foreach ($this->kanaele->rollenVonKanal($k->id) as $r) {
			if ($r->status !== Rolle::WARTET || $r->zweck() !== $zweck) {
				continue;
			}
			$aus[] = ['user_id' => $r->userId, 'rolle' => $r->rolle, 'pk' => $this->repo->nutzer($r->userId)['pk'] ?? null];
		}
		return $aus;
	}

	/** @return list<array{user_id: string, pk: string}> aktive Empfänger mit Schlüssel (für Wechsel/Umstellung im Browser) */
	public function empfaenger(string $uid, int $kanalId, string $zweck): array {
		$k = $this->zugriff->kanal($uid, $kanalId, 'schluessel_verwalten', $zweck);
		$aus = [];
		foreach ($this->kanaele->rollenVonKanal($k->id) as $r) {
			if ($r->zweck() !== $zweck || $r->status !== Rolle::AKTIV) {
				continue;
			}
			$s = $this->repo->nutzer($r->userId);
			if ($s !== null) {
				$aus[$r->userId] = ['user_id' => $r->userId, 'pk' => $s['pk']];
			}
		}
		return array_values($aus);
	}

	/** Neuen Bearbeiter freischalten (Plus e2e): Kanalschlüssel für ihn versiegelt. */
	public function freischalten(string $uid, int $kanalId, string $zweck, string $ziel, string $huelle): void {
		$k = $this->zugriff->kanal($uid, $kanalId, 'schluessel_verwalten', $zweck);
		$this->plus->pruefe('e2e');
		if ($k->ortFuer($zweck) !== Kanal::ORT_BEARBEITER || !Krypto::istHuelle($huelle) || $this->repo->nutzer($ziel) === null) {
			throw Fehler::ungueltig('freischalten');
		}
		$gen = $k->genFuer($zweck);
		if ($this->repo->kanalHuelle($k->id, $zweck, $gen, 'nutzer', $uid) === null) {
			throw Fehler::verboten('keine_huelle');
		}
		$wartend = array_filter($this->kanaele->rollenVonKanal($k->id), fn (Rolle $r) => $r->userId === $ziel && $r->zweck() === $zweck);
		if ($wartend === []) {
			throw Fehler::ungueltig('ziel');
		}
		$this->repo->kanalHuelleSetzen($k->id, $zweck, $gen, 'nutzer', $ziel, $huelle);
		foreach ($wartend as $r) {
			$r->status = Rolle::AKTIV;
			$this->kanaele->rolleSpeichern($r);
		}
		$this->protokoll->schreiben($k->id, null, $uid, 'freischaltung');
	}

	/**
	 * Beweis anfordern: Zufallswert für den aktuellen Kanalschlüssel versiegelt + HMAC-Marke (zustandslos).
	 *
	 * @return array{huelle: string, marke: string, ablauf: int}
	 */
	public function beweis(string $uid, int $kanalId, string $zweck): array {
		$k = $this->kanaele->finde($kanalId);
		if ($k === null || $this->zugriff->alleRollen($uid) === [] || !in_array($zweck, ['kanal', 'ausweich'], true) || $k->pk($zweck) === null) {
			throw Fehler::nichtGefunden();
		}
		$wert = random_bytes(32);
		$ablauf = $this->zeit->getTime() + self::BEWEIS_DAUER;
		return [
			'huelle' => Krypto::versiegeln($wert, Krypto::unb64((string)$k->pk($zweck))),
			'marke' => bin2hex($this->crypto->calculateHMAC(implode('|', ['beweis', $uid, $k->id, $zweck, $k->genFuer($zweck), $ablauf, Krypto::b64($wert)]))),
			'ablauf' => $ablauf,
		];
	}

	/** @param array{wert: string, marke: string, ablauf: int} $b */
	private function beweisPruefen(string $uid, Kanal $k, string $zweck, array $b): void {
		if ($b['ablauf'] < $this->zeit->getTime()
			|| !hash_equals(bin2hex($this->crypto->calculateHMAC(implode('|', ['beweis', $uid, $k->id, $zweck, $k->genFuer($zweck), $b['ablauf'], $b['wert']]))), $b['marke'])) {
			throw Fehler::verboten('beweis');
		}
	}

	/**
	 * Alle Fall-Hüllen dieses Zwecks – der Browser öffnet sie mit dem alten und versiegelt sie mit dem neuen Kanalschlüssel.
	 * Nur für Nutzer, die jeden Fall dieses Zwecks sehen: Wer von einem Fall ausgeschlossen ist, bekommt dessen Hülle
	 * nicht (sonst öffnete er mit dem Kanalschlüssel und dem Kopf aus dem Register Titel und Kategorie); den
	 * Schlüsselwechsel macht dann ein anderer Bearbeiter.
	 *
	 * @return list<array{id: int, huelle: string}>
	 */
	public function fallHuellen(string $uid, int $kanalId, string $zweck): array {
		$k = $this->zugriff->kanal($uid, $kanalId, 'schluessel_verwalten', $zweck);
		$this->siehtAlleFaelle($uid, $k, $zweck);
		return array_map(fn (array $h) => ['id' => $h['id'], 'huelle' => $h['huelle']], $this->faelle->huellenVonKanal($k->id, $zweck, $zweck === 'ausweich'));
	}

	/** Ausgeschlossen von einem Fall dieses Zwecks → 403 „ausschluss“ (Schlüsselwechsel nur durch andere). */
	private function siehtAlleFaelle(string $uid, Kanal $k, string $zweck): void {
		$ausweich = $zweck === 'ausweich';
		$sichtbar = [];
		foreach ($this->zugriff->sichtbareFaelle($uid, $k->id) as $f) {
			$sichtbar[$f->id] = true;
		}
		foreach ($this->faelle->vonKanal($k->id, $ausweich) as $f) {
			if (!isset($sichtbar[$f->id])) {
				throw Fehler::verboten('ausschluss');
			}
		}
	}

	/**
	 * Umstellung „Server → nur Bearbeiter“ (Plus e2e) oder Schlüsselwechsel (immer erlaubt, Sicherheit):
	 * neues Kanal-Schlüsselpaar, alle Fall-Hüllen dieses Zwecks neu versiegelt, Hüllen für Bearbeiter und Notfall.
	 *
	 * @param array{wert: string, marke: string, ablauf: int} $beweis
	 * @param array<array-key, string> $nutzerHuellen user_id => Hülle
	 * @param array<int, string> $fallHuellen ms_fall_schl.id => Hülle
	 */
	public function neuerSchluessel(string $uid, int $kanalId, string $zweck, array $beweis, string $pkNeu, array $nutzerHuellen, ?string $notfallPk, ?string $notfallHuelle, array $fallHuellen): int {
		$k = $this->zugriff->kanal($uid, $kanalId, 'schluessel_verwalten', $zweck);
		$umstellung = $k->ortFuer($zweck) === Kanal::ORT_SERVER;
		if ($umstellung) {
			$this->plus->pruefe('e2e');
		}
		$this->beweisPruefen($uid, $k, $zweck, $beweis);
		// wer einen Fall nicht sehen darf, darf auch dessen Hülle nicht ersetzen
		$this->siehtAlleFaelle($uid, $k, $zweck);
		if (!Krypto::istPk($pkNeu) || !isset($nutzerHuellen[$uid])) {
			throw Fehler::ungueltig('schluessel');
		}
		// Empfänger nur mit Rolle dieses Zwecks im Kanal (sonst bekäme ein frei gewähltes Konto den Kanalschlüssel),
		// und jeder bisher aktive Empfänger muss dabei sein: ein Wechsel darf niemanden still aussperren (Prüfung 2 Nr. 15).
		$mitRolle = [];
		$aktiv = [];
		foreach ($this->kanaele->rollenVonKanal($k->id) as $r) {
			if ($r->zweck() !== $zweck) {
				continue;
			}
			$mitRolle[$r->userId] = true;
			if ($r->status === Rolle::AKTIV && $this->repo->nutzer($r->userId) !== null) {
				$aktiv[$r->userId] = true;
			}
		}
		foreach ($nutzerHuellen as $u => $h) {
			if (!Krypto::istHuelle($h) || !isset($mitRolle[(string)$u]) || $this->repo->nutzer((string)$u) === null) {
				throw Fehler::ungueltig('nutzer_huelle');
			}
		}
		foreach (array_keys($aktiv) as $u) {
			if (!isset($nutzerHuellen[$u])) {
				throw Fehler::ungueltig('empfaenger_fehlen');
			}
		}
		$alterNotfall = $zweck === 'ausweich' ? $k->pkNotfallAw : $k->pkNotfall;
		// Notfallschlüssel darf nicht unbemerkt verschwinden (Prüfung 2 Nr. 15)
		if ($alterNotfall !== null && $notfallHuelle === null) {
			throw Fehler::ungueltig('notfall_fehlt');
		}
		if ($notfallPk !== null && (!Krypto::istPk($notfallPk) || $notfallHuelle === null || !Krypto::istHuelle($notfallHuelle))) {
			throw Fehler::ungueltig('notfall');
		}
		if ($notfallPk === null && $notfallHuelle !== null && ($alterNotfall === null || !Krypto::istHuelle($notfallHuelle))) {
			throw Fehler::ungueltig('notfall');
		}
		$gen = $k->genFuer($zweck) + 1;
		$this->faelle->transaktion(function () use ($k, $zweck, $gen, $pkNeu, $nutzerHuellen, $notfallPk, $notfallHuelle, $alterNotfall, $fallHuellen): void {
			// Kanalzeile sperren: Bis zum Ende entsteht kein Fall mit dem alten Schlüssel, und zwei Wechsel
			// gleichzeitig gibt es nicht (der zweite sieht die neue Generation)
			if ($this->kanaele->genGesperrt($k->id, $zweck) !== $gen - 1) {
				throw Fehler::konflikt('schluessel');
			}
			// Vollständig: jede vorhandene Fall-Hülle dieses Zwecks muss neu versiegelt mitkommen
			$vorhanden = $this->faelle->huellenVonKanal($k->id, $zweck, $zweck === 'ausweich');
			if (count($vorhanden) !== count($fallHuellen)) {
				throw Fehler::ungueltig('unvollstaendig');
			}
			foreach ($vorhanden as $h) {
				if (!isset($fallHuellen[$h['id']]) || !Krypto::istHuelle($fallHuellen[$h['id']])) {
					throw Fehler::ungueltig('unvollstaendig');
				}
			}
			foreach ($vorhanden as $h) {
				$this->faelle->huelleErsetzen($h['id'], $fallHuellen[$h['id']], $gen);
			}
			foreach ($nutzerHuellen as $u => $h) {
				$this->repo->kanalHuelleSetzen($k->id, $zweck, $gen, 'nutzer', (string)$u, $h);
			}
			if ($notfallPk !== null && $notfallHuelle !== null) {
				$this->repo->kanalHuelleSetzen($k->id, $zweck, $gen, 'notfall', '', $notfallHuelle);
			}
			$this->repo->kanalHuellenAlteLoeschen($k->id, $zweck, $gen);
			if ($zweck === 'ausweich') {
				$k->pkAusweich = $pkNeu;
				$k->genAw = $gen;
				$k->skServerAw = null;
				$k->ortAw = Kanal::ORT_BEARBEITER;
				$k->pkNotfallAw = $notfallPk ?? ($notfallHuelle === null ? null : $alterNotfall);
			} else {
				$k->pkKanal = $pkNeu;
				$k->gen = $gen;
				$k->skServer = null;
				$k->schluesselOrt = Kanal::ORT_BEARBEITER;
				$k->pkNotfall = $notfallPk ?? ($notfallHuelle === null ? null : $alterNotfall);
			}
			$k->updatedAt = $this->zeit->getTime();
			$this->kanaele->speichern($k);
			// Rollen dieses Zwecks: wer eine Hülle bekommen hat, ist aktiv, alle anderen warten auf Freischaltung
			foreach ($this->kanaele->rollenVonKanal($k->id) as $r) {
				if ($r->zweck() !== $zweck) {
					continue;
				}
				$r->status = isset($nutzerHuellen[$r->userId]) ? Rolle::AKTIV : Rolle::WARTET;
				$this->kanaele->rolleSpeichern($r);
			}
		});
		$this->protokoll->schreiben($k->id, null, $uid, $umstellung ? 'umstellung' : 'schluesselwechsel');
		$this->benachrichtigung->schluesselwechsel($k, $zweck, $uid);
		return $gen;
	}

	/** Notfallhülle des aktuellen Schlüssels (der Browser öffnet sie mit Teil A + B). */
	public function notfallHuelle(string $uid, int $kanalId, string $zweck): ?string {
		$k = $this->kanalMitRolle($uid, $kanalId, $zweck);
		return $this->repo->kanalHuelle($k->id, $zweck, $k->genFuer($zweck), 'notfall', '');
	}

	/**
	 * Notfallzugang eingelöst: Kanalschlüssel für den aufrufenden Nutzer versiegelt. Unlöschbarer Protokolleintrag,
	 * Benachrichtigung an alle Bearbeiter und Admins.
	 *
	 * @param array{wert: string, marke: string, ablauf: int} $beweis
	 */
	public function notfall(string $uid, int $kanalId, string $zweck, array $beweis, string $huelle): void {
		$k = $this->kanalMitRolle($uid, $kanalId, $zweck);
		$this->beweisPruefen($uid, $k, $zweck, $beweis);
		if (!Krypto::istHuelle($huelle) || $this->repo->nutzer($uid) === null) {
			throw Fehler::ungueltig('huelle');
		}
		$this->repo->kanalHuelleSetzen($k->id, $zweck, $k->genFuer($zweck), 'nutzer', $uid, $huelle);
		foreach ($this->kanaele->rollenVonKanal($k->id) as $r) {
			if ($r->userId === $uid && $r->zweck() === $zweck) {
				$r->status = Rolle::AKTIV;
				$this->kanaele->rolleSpeichern($r);
			}
		}
		$this->protokoll->schreiben($k->id, null, $uid, 'notfall');
		$this->benachrichtigung->notfall($k);
	}

	/** Browser meldet: Kanalschlüssel passt nicht zum öffentlichen Schlüssel (Warnung + Protokoll). */
	public function abweichung(string $uid, int $kanalId, string $zweck): void {
		$k = $this->kanalMitRolle($uid, $kanalId, $zweck);
		$this->protokoll->schreiben($k->id, null, $uid, 'schluessel_abweichung');
		$this->benachrichtigung->schluesselAbweichung($k);
	}

	/**
	 * Erster Schlüssel der Ausweichstelle in einem Ende-zu-Ende-Kanal (PLAN-A 5.4, Fund M3): im Browser der
	 * Ausweichstelle erzeugt, der Server bekommt nur den öffentlichen Schlüssel, die Hülle für den eigenen Schlüssel
	 * und die Notfallhülle. Frei (Sicherheitsfunktion; die Rolle selbst brauchte Plus). Protokoll und Benachrichtigung
	 * an alle Bearbeiter, damit niemand unbemerkt die Ausweich-Meldungen an sich zieht.
	 */
	public function ausweichEinrichten(string $uid, int $kanalId, string $pk, string $huelle, string $notfallPk, string $notfallHuelle): void {
		$k = $this->kanalMitRolle($uid, $kanalId, 'ausweich');
		if ($k->pkAusweich !== null) {
			throw Fehler::konflikt('vorhanden');
		}
		if ($k->schluesselOrt !== Kanal::ORT_BEARBEITER) {
			throw Fehler::ungueltig('ort');
		}
		if (!Krypto::istPk($pk) || !Krypto::istHuelle($huelle) || !Krypto::istPk($notfallPk) || !Krypto::istHuelle($notfallHuelle) || $this->repo->nutzer($uid) === null) {
			throw Fehler::ungueltig('schluessel');
		}
		$this->faelle->transaktion(function () use ($k, $uid, $pk, $huelle, $notfallPk, $notfallHuelle): void {
			$k->pkAusweich = $pk;
			$k->ortAw = Kanal::ORT_BEARBEITER;
			$k->genAw = 1;
			$k->skServerAw = null;
			$k->pkNotfallAw = $notfallPk;
			$k->updatedAt = $this->zeit->getTime();
			$this->kanaele->speichern($k);
			$this->repo->kanalHuelleSetzen($k->id, 'ausweich', 1, 'nutzer', $uid, $huelle);
			$this->repo->kanalHuelleSetzen($k->id, 'ausweich', 1, 'notfall', '', $notfallHuelle);
			$this->repo->kanalHuellenAlteLoeschen($k->id, 'ausweich', 1);
			foreach ($this->kanaele->rollenVonKanal($k->id) as $r) {
				if ($r->userId === $uid && $r->rolle === Rolle::AUSWEICH) {
					$r->status = Rolle::AKTIV;
					$this->kanaele->rolleSpeichern($r);
				}
			}
		});
		$this->protokoll->schreiben($k->id, null, $uid, 'ausweich_schluessel');
		$this->benachrichtigung->ausweichNeu($k, true);
	}

	/** Kanal, in dem der Nutzer eine Rolle dieses Zwecks hat (auch wartend) – für Notfall und Beweis. */
	private function kanalMitRolle(string $uid, int $kanalId, string $zweck): Kanal {
		$k = $this->kanaele->finde($kanalId);
		$hat = array_filter($this->zugriff->alleRollen($uid), fn (Rolle $r) => $r->kanalId === $kanalId && $r->zweck() === $zweck
			&& ($r->rolle !== Rolle::PRUEFER) && ($r->status === Rolle::WARTET || $r->gilt($this->zugriff->heute())));
		if ($k === null || $hat === []) {
			throw Fehler::nichtGefunden();
		}
		return $k;
	}
}
