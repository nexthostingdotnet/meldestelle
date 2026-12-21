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
use OCP\IUserManager;

/**
 * Fallbearbeitung für Bearbeiter. Jede Methode beginnt mit ZugriffDienst::fall()/kanal() (Recht + Sichtbarkeit),
 * Plus-Aktionen danach mit Plus::pruefe(). Inhalte kommen und gehen nur als Chiffrat; entschlüsselt wird im Browser.
 *
 * @psalm-api
 */
class FallDienst {
	public const EINTRAG_TYPEN = ['notiz', 'massnahme'];
	/** Löschsperre höchstens so weit im Voraus (verlängerbar). */
	public const SPERRE_JAHRE = 2;
	public const WEGE = ['telefon', 'gespraech', 'brief', 'sonstiges'];

	public function __construct(
		private ZugriffDienst $zugriff,
		private FallRepo $faelle,
		private KanalRepo $kanaele,
		private ProfilDienst $profile,
		private FristDienst $fristen,
		private LoeschRegel $loeschRegel,
		private LoeschDienst $loeschen,
		private AnhangSpeicher $speicher,
		private ProtokollDienst $protokoll,
		private Benachrichtigung $benachrichtigung,
		private Plus $plus,
		private ITimeFactory $zeit,
		private IUserManager $nutzer,
		private SchluesselDienst $schluessel,
		private AusschlussAntrag $antraege,
		private CraDienst $cra,
	) {
	}

	/** @return list<array<string, mixed>> */
	public function liste(string $uid, ?int $kanalId): array {
		$aus = [];
		$kanaele = [];
		foreach ($this->zugriff->sichtbareFaelle($uid, $kanalId) as $f) {
			$k = $kanaele[$f->kanalId] ??= $this->kanaele->finde($f->kanalId);
			if ($k === null) {
				continue;
			}
			$aus[] = $this->kurz($uid, $f, $k);
		}
		return $aus;
	}

	/** @return array<string, mixed> */
	public function detail(string $uid, int $id): array {
		$f = $this->zugriff->fall($uid, $id, 'lesen');
		$k = $this->kanal($f);
		$daten = $this->kurz($uid, $f, $k);
		$daten['eintraege'] = $this->faelle->eintraege($f->id);
		$daten['anhaenge'] = array_map(fn (array $a) => [
			'id' => $a['id'], 'eintrag_id' => $a['eintrag_id'], 'schl_art' => $a['schl_art'], 'groesse' => $a['groesse'], 'meta' => $a['meta'],
		], $this->faelle->anhaenge($f->id));
		$daten['ausschluesse'] = array_map(fn (array $a) => [
			'user_id' => $a['user_id'], 'grund_art' => $a['grund_art'], 'von' => $a['von'],
			'antrag' => $a['grund_art'] === 'durch_andere' ? $this->antraege->von($f->id, $a['user_id'], $a['seit']) : null,
		], $this->faelle->ausschluesse($f->id));
		$daten['freigaben'] = $this->faelle->freigaben($f->id);
		$daten['melder_zugang'] = $f->melderAuth !== null;
		$daten['mail_hinweis'] = $f->mailHinweis !== null;
		$daten['verlaengerung_max'] = $this->fristen->verlaengerungBis($f, $this->profile->werte($k));
		$daten['cra'] = $k->istCra() ? $this->cra->fallDaten($f) : null;
		if ($f->ungelesen && $this->zugriff->darfFall($uid, $f, 'bearbeiten')) {
			$this->faelle->gelesenSetzen($f->id);
		}
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'geoeffnet');
		return $daten;
	}

	/** @return array<string, mixed> */
	private function kurz(string $uid, Fall $f, Kanal $k): array {
		$w = $this->profile->werte($k);
		$nurFreigabe = $this->zugriff->nurFreigabe($uid, $f);
		return [
			'id' => $f->id,
			'kanal_id' => $f->kanalId,
			'nummer' => $f->nummer,
			'status' => $f->status,
			'quelle' => $f->quelle,
			'modus' => $f->modus,
			'ausweich' => $f->ausweich,
			'eingang' => $f->eingangTag,
			'bestaetigt' => $f->bestaetigtTag,
			'bestaetigung_faellig' => $this->fristen->bestaetigungFaellig($f->eingangTag, $w),
			'rueckm_faellig' => $f->rueckmFaellig,
			'rueckm_tag' => $f->rueckmTag,
			'verlaengert_bis' => $f->verlaengertBis,
			'gespraech_faellig' => $f->gespraechFaellig,
			'untersuchung' => $f->untersuchungTag,
			'abschluss' => $f->abschlussTag,
			'loeschen_ab' => $f->loeschenAb,
			'loesch_sperre_bis' => $f->loeschSperreBis,
			'zustaendig' => $f->zustaendig,
			'ungelesen' => $f->ungelesen,
			'kopf' => $f->kopf,
			'huellen' => $this->huellenFuer($uid, $f, $nurFreigabe),
			'ampel' => $this->plus->hat('fristen') ? $this->fristen->ampel($f, $w, $this->zugriff->heute()) : null,
			'rechte' => array_values(array_filter(ZugriffDienst::FALL_RECHTE, fn (string $r) => $this->zugriff->darfFall($uid, $f, $r))),
			'nur_freigabe' => $nurFreigabe,
			'cra_uhr' => $k->istCra() ? $this->cra->uhr($f) : null,
		];
	}

	/**
	 * Hüllen, die dieser Nutzer braucht: die des Kanals/der Ausweichstelle (Schlüssel holt der Browser gesondert),
	 * bei einer Freigabe nur der Fallschlüssel (Server-Modus: vom Server geöffnet; Ende-zu-Ende: für den Nutzer versiegelt).
	 *
	 * @return list<array{art: string, empf_typ: string, gen: int, huelle: string}>
	 */
	private function huellenFuer(string $uid, Fall $f, bool $nurFreigabe): array {
		$aus = [];
		if ($nurFreigabe) {
			$fg = $this->faelle->freigabe($f->id, $uid, $this->zugriff->heute());
			if ($fg !== null && $fg['huelle'] !== null) {
				$aus[] = ['art' => 'fall', 'empf_typ' => 'nutzer', 'gen' => $f->gen, 'huelle' => $fg['huelle']];
			} else {
				$schl = $this->schluessel->fallSchluesselFuerFreigabe($f);
				if ($schl !== null) {
					$aus[] = ['art' => 'fall', 'empf_typ' => 'klar', 'gen' => $f->gen, 'huelle' => $schl];
				}
			}
			return $aus;
		}
		foreach ($this->faelle->huellen($f->id) as $h) {
			if ($h['empf_typ'] === $f->zweck()) {
				$aus[] = ['art' => $h['art'], 'empf_typ' => $h['empf_typ'], 'gen' => $h['gen'], 'huelle' => $h['huelle']];
			}
		}
		return $aus;
	}

	private function kanal(Fall $f): Kanal {
		$k = $this->kanaele->finde($f->kanalId);
		if ($k === null) {
			throw Fehler::nichtGefunden();
		}
		return $k;
	}

	/** Änderung speichern; zählt als Verarbeitung (Löschdatum ggf. nachziehen, z. B. AT § 8 Abs. 11 HSchG). */
	private function geaendert(Fall $f): void {
		$this->loeschen->verarbeitet($f, $this->kanal($f), $this->zugriff->heute());
		$f->updatedAt = $this->zeit->getTime();
		$this->faelle->speichern($f);
	}

	/**
	 * Status ändern. Beim Abschluss: Löschdatum nach Regel (Plus loeschung), anonymisierter Statistik-Rest.
	 * $ausserhalb (Abschluss „außerhalb des Anwendungsbereichs“, kurze Löschfrist – in FR/ES sofort): wirkt wie ein
	 * Löschen und braucht darum das Recht „loeschen“ (Prüfung 6 Nr. 130; die Vertretung hat es nicht), die Route fragt
	 * nach dem Passwort. Die Beteiligten werden wie beim Löschen von Hand benachrichtigt, und der Fall merkt sich, wer
	 * die Frist gesetzt hat (steht später im Löschprotokoll).
	 */
	public function status(string $uid, int $id, string $status, bool $ausserhalb, ?string $rest): void {
		$f = $this->zugriff->fall($uid, $id, $ausserhalb ? 'loeschen' : 'bearbeiten');
		if (!in_array($status, Fall::STATUS, true)) {
			throw Fehler::ungueltig('status');
		}
		$vorher = $f->status;
		if ($ausserhalb && ($status !== Fall::ABGESCHLOSSEN || $vorher === Fall::ABGESCHLOSSEN)) {
			throw Fehler::ungueltig('ausserhalb');
		}
		$k = $this->kanal($f);
		$w = $this->profile->werte($k);
		$heute = $this->zugriff->heute();
		$f->status = $status;
		if ($status === Fall::ABGESCHLOSSEN && $vorher !== Fall::ABGESCHLOSSEN) {
			$f->abschlussTag = $heute;
			$f->rest = $rest !== null ? self::restPruefen($rest, $heute) : null;
			$f->letzteVerarbTag = $heute;
			$f->loeschenAb = $this->loeschdatum($f, $w, $ausserhalb);
			$f->loeschVon = $ausserhalb && $f->loeschenAb !== null ? $uid : null;
		} elseif ($status !== Fall::ABGESCHLOSSEN && $vorher === Fall::ABGESCHLOSSEN) {
			$f->abschlussTag = null;
			$f->loeschenAb = $this->loeschdatum($f, $w);
			$f->loeschVon = null;
		}
		if (in_array($status, [Fall::PRUEFUNG, Fall::BEARBEITUNG], true) && $f->untersuchungTag === null && $k->profil === 'es') {
			// ES: Beginn der Untersuchung hebt die 3-Monats-Löschung auf
			$f->untersuchungTag = $heute;
			if ($f->abschlussTag === null) {
				$f->loeschenAb = null;
			}
		}
		$this->geaendert($f);
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, $ausserhalb ? 'ausserhalb' : 'status');
		if ($ausserhalb && $f->loeschenAb !== null) {
			$this->benachrichtigung->ausserhalb($k, $f, $uid);
		}
	}

	private static function restPruefen(string $rest, string $heute): string {
		$d = \OCA\Meldestelle\Db\Json::objekt($rest);
		/** @var mixed $kat */
		$kat = $d['kategorie'] ?? '';
		/** @var mixed $erg */
		$erg = $d['ergebnis'] ?? '';
		$kat = is_string($kat) ? mb_substr($kat, 0, 60) : '';
		$erg = is_string($erg) && in_array($erg, ['stichhaltig', 'nicht_stichhaltig', 'ausserhalb', 'abgegeben'], true) ? $erg : '';
		return \OCA\Meldestelle\Db\Json::text(['jahr' => (int)substr($heute, 0, 4), 'kategorie' => $kat, 'ergebnis' => $erg]);
	}

	/** Kopf (Titel, Kategorie, Ergebnis) neu setzen – Chiffrat aus dem Browser. */
	public function kopf(string $uid, int $id, string $kopf): void {
		$f = $this->zugriff->fall($uid, $id, 'bearbeiten');
		if (!Krypto::istChiffrat($kopf, 8192)) {
			throw Fehler::ungueltig('chiffrat');
		}
		$f->kopf = $kopf;
		$this->geaendert($f);
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'geaendert');
	}

	public function eintrag(string $uid, int $id, string $typ, string $inhalt): int {
		$f = $this->zugriff->fall($uid, $id, 'bearbeiten');
		if (!in_array($typ, self::EINTRAG_TYPEN, true)) {
			throw Fehler::ungueltig('typ');
		}
		if (!Krypto::istChiffrat($inhalt, 200000)) {
			throw Fehler::ungueltig('chiffrat');
		}
		$neu = $this->faelle->eintragAnlegen($f->id, $typ, $uid, 'fall', $f->gen, $inhalt, $this->zugriff->heute(), $this->zeit->getTime());
		$this->geaendert($f);
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'notiz');
		return $neu;
	}

	/** Nachricht an den Melder (Plus rueckkanal), verschlüsselt mit dem Dialogschlüssel. */
	public function nachricht(string $uid, int $id, string $inhalt, bool $rueckmeldung): int {
		$f = $this->zugriff->fall($uid, $id, 'melder');
		$this->plus->pruefe('rueckkanal');
		if ($f->melderAuth === null) {
			throw Fehler::ungueltig('kein_postfach');
		}
		if (!Krypto::istChiffrat($inhalt, 200000)) {
			throw Fehler::ungueltig('chiffrat');
		}
		$heute = $this->zugriff->heute();
		$neu = $this->faelle->eintragAnlegen($f->id, 'an_melder', $uid, 'dialog', $f->gen, $inhalt, $heute, $this->zeit->getTime());
		if ($rueckmeldung && $f->rueckmTag === null) {
			$f->rueckmTag = $heute;
		} elseif ($f->status !== Fall::ABGESCHLOSSEN) {
			$f->status = Fall::RUECKFRAGE;
		}
		$this->geaendert($f);
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'nachricht');
		$this->benachrichtigung->mailAnMelder($this->kanal($f), $f);
		return $neu;
	}

	/** Rückmeldung (auf anderem Weg) gegeben bzw. Eingang bestätigt – gratis, nur das Datum. */
	public function datum(string $uid, int $id, string $art, ?string $tag): void {
		$f = $this->zugriff->fall($uid, $id, 'bearbeiten');
		$heute = $this->zugriff->heute();
		// nicht in der Zukunft und nicht vor dem Eingang
		if ($tag !== null && (!Tage::gueltig($tag) || $tag > $heute || $tag < $f->eingangTag)) {
			throw Fehler::ungueltig('tag');
		}
		$k = $this->kanal($f);
		$w = $this->profile->werte($k);
		match ($art) {
			'rueckmeldung' => $f->rueckmTag = $tag,
			'bestaetigt' => $f->bestaetigtTag = $tag,
			'untersuchung' => $f->untersuchungTag = $tag,
			default => throw Fehler::ungueltig('art'),
		};
		if ($art === 'bestaetigt') {
			$f->rueckmFaellig = $this->fristen->rueckmeldungFaellig($f->eingangTag, $f->bestaetigtTag, $w);
		}
		if ($art === 'untersuchung' && $this->plus->hat('loeschung')) {
			$f->loeschenAb = $this->loeschRegel->loeschenAb($f, $w);
		}
		$this->geaendert($f);
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'frist');
	}

	public function zustaendig(string $uid, int $id, ?string $ziel): void {
		$f = $this->zugriff->fall($uid, $id, 'bearbeiten');
		if ($ziel !== null) {
			$ok = false;
			foreach ($this->kanaele->rollenVonKanal($f->kanalId) as $r) {
				if ($r->userId === $ziel && $r->status === Rolle::AKTIV && ($f->ausweich ? $r->rolle === Rolle::AUSWEICH : in_array($r->rolle, [Rolle::BEARBEITER, Rolle::VERTRETUNG], true))) {
					$ok = true;
				}
			}
			if (!$ok || $this->faelle->ausgeschlossen($f->id, $ziel)) {
				throw Fehler::ungueltig('ziel');
			}
		}
		$f->zustaendig = $ziel;
		$this->geaendert($f);
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'geaendert');
	}

	/** Frist verlängern mit Begründung (Plus fristen). */
	public function verlaengern(string $uid, int $id, string $bis, string $begruendung): void {
		$f = $this->zugriff->fall($uid, $id, 'bearbeiten');
		$this->plus->pruefe('fristen');
		$k = $this->kanal($f);
		$max = $this->fristen->verlaengerungBis($f, $this->profile->werte($k));
		if (!Tage::gueltig($bis) || $max === null || $bis > $max || $f->rueckmFaellig === null || $bis <= $f->rueckmFaellig) {
			throw Fehler::ungueltig('bis');
		}
		if (!Krypto::istChiffrat($begruendung, 20000)) {
			throw Fehler::ungueltig('begruendung');
		}
		$this->faelle->eintragAnlegen($f->id, 'frist', $uid, 'fall', $f->gen, $begruendung, $this->zugriff->heute(), $this->zeit->getTime());
		$f->verlaengertBis = $bis;
		$this->geaendert($f);
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'frist');
	}

	/** Gesprächswunsch (z. B. nachträglich, Plus fristen). */
	public function gespraech(string $uid, int $id, ?string $wunsch): void {
		$f = $this->zugriff->fall($uid, $id, 'bearbeiten');
		$this->plus->pruefe('fristen');
		if ($wunsch === null) {
			$f->gespraechFaellig = null;
		} else {
			if (!Tage::gueltig($wunsch)) {
				throw Fehler::ungueltig('tag');
			}
			$f->gespraechFaellig = $this->fristen->gespraechFaellig($wunsch, $this->profile->werte($this->kanal($f))) ?? Tage::plusTage($wunsch, 14);
		}
		$this->geaendert($f);
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'frist');
	}

	/**
	 * Löschdatum nach Regel. Ohne Plus „loeschung“ entsteht kein neues Datum, ein vorhandenes (aus der Plus-Zeit)
	 * rechnet aber weiter nach der Regel und wird nie einfach gelöscht (Prüfung 2 Nr. 36) – sonst hob jeder Abschluss
	 * nach Lizenzablauf die Löschpflicht auf.
	 *
	 * @param array{loesch_regel: string, loesch_jahre: int, ohne_untersuchung_monate: int, ausserhalb_monate: int, ...} $w
	 */
	private function loeschdatum(Fall $f, array $w, bool $ausserhalb = false): ?string {
		if (!$this->plus->hat('loeschung') && $f->loeschenAb === null) {
			return null;
		}
		return $this->loeschRegel->loeschenAb($f, $w, $ausserhalb);
	}

	/** Löschsperre (Plus loeschung) mit Begründung; null hebt sie auf. Höchstens zwei Jahre im Voraus (Prüfung 2 Nr. 36). */
	public function sperre(string $uid, int $id, ?string $bis, ?string $begruendung): void {
		$f = $this->zugriff->fall($uid, $id, 'loeschen');
		$this->plus->pruefe('loeschung');
		if ($bis !== null) {
			if (!Tage::gueltig($bis) || $bis < $this->zugriff->heute() || $bis > Tage::plusJahre($this->zugriff->heute(), self::SPERRE_JAHRE) || $begruendung === null || !Krypto::istChiffrat($begruendung, 20000)) {
				throw Fehler::ungueltig('sperre');
			}
			$this->faelle->eintragAnlegen($f->id, 'sperre', $uid, 'fall', $f->gen, $begruendung, $this->zugriff->heute(), $this->zeit->getTime());
		}
		$f->loeschSperreBis = $bis;
		$this->geaendert($f);
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'sperre');
	}

	/** Ausschluss wegen Befangenheit (Plus rollen). Sich selbst darf jede Rolle ausschließen. */
	public function ausschliessen(string $uid, int $id, string $ziel): void {
		$f = $this->zugriff->fall($uid, $id, $ziel === $uid ? 'lesen' : 'teilen');
		$this->plus->pruefe('rollen');
		if ($this->nutzer->get($ziel) === null) {
			throw Fehler::ungueltig('ziel');
		}
		$this->faelle->ausschliessen($f->id, $ziel, $ziel === $uid ? 'selbst' : 'durch_andere', $uid, $this->zeit->getTime());
		if ($f->zustaendig === $ziel) {
			$f->zustaendig = null;
		}
		$this->faelle->freigabeEntfernen($f->id, $ziel);
		$this->geaendert($f);
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'ausschluss', $ziel);
		if ($ziel !== $uid) {
			// nicht still (Prüfung 2 Nr. 15): alle anderen dieses Zwecks und die Admins erfahren es
			$this->benachrichtigung->ausschluss($this->kanal($f), $f, $uid, $ziel);
		}
	}

	/**
	 * Ausschluss durch andere aufheben (Prüfung 2 Nr. 15, Prüfung 3 Nr. 81). Sonst könnte ein Bearbeiter andere
	 * dauerhaft aussperren – aber der Ausschluss eines Beschuldigten darf auch nicht von einem einzelnen Kollegen
	 * zurückgenommen werden. Darum: Wer ausgeschlossen hat, hebt allein auf. Alle anderen (mit Teilen-Recht) brauchen
	 * zwei Personen: die erste beantragt (alle werden benachrichtigt), eine zweite bestätigt. Einen Selbst-Ausschluss
	 * (Befangenheit erklärt) hebt niemand anderes auf. Die Route verlangt das Passwort und ist gedrosselt.
	 *
	 * Beide Personen, auch wer ausgeschlossen hat, müssen ihre Teilen-Rolle schon vor dem Ausschluss gehabt haben
	 * (Prüfung 4 Nr. 98 b, Prüfung 5 Nr. 113 und 123): Ein eilig eingetragenes Zweitkonto stellt keinen Antrag und
	 * bestätigt keinen, und ein gelöschtes und neu angelegtes Konto des Ausschließenden hebt nicht allein auf. Bleiben
	 * dadurch keine zwei älteren Personen, bleibt der Ausschluss bestehen – die sichere Seite.
	 *
	 * @return bool aufgehoben (false: Antrag gestellt, wartet auf eine zweite Person)
	 */
	public function ausschlussAufheben(string $uid, int $id, string $ziel): bool {
		$f = $this->zugriff->fall($uid, $id, 'teilen');
		return $this->antraege->gesperrt($f->id, $ziel, fn (): bool => $this->ausschlussAufhebenGesperrt($uid, $f, $ziel));
	}

	private function ausschlussAufhebenGesperrt(string $uid, Fall $f, string $ziel): bool {
		$a = $this->ausschlussDurchAndere($f, $ziel);
		if ($a === null) {
			throw Fehler::nichtGefunden();
		}
		$aelter = $this->vorAusschlussDabei($uid, $f, $a['seit']);
		if ($a['von'] !== $uid || !$aelter) {
			if (!$aelter) {
				// Prüfung 5 Nr. 113: auch der Antrag nur von Personen, die schon vor dem Ausschluss dabei waren
				throw Fehler::konflikt('zweite_person_neu');
			}
			$antrag = $this->antraege->von($f->id, $ziel, $a['seit']);
			// Prüfung 4 Nr. 98 a, Prüfung 5 Nr. 113: Hat der Antragsteller inzwischen seine Rolle verloren, wurde
			// selbst ausgeschlossen oder ist er nach dem Ausschluss hinzugekommen, zählt sein Antrag nicht.
			if ($antrag !== null && $antrag !== $uid && (!$this->darfNochTeilen($antrag, $f) || !$this->vorAusschlussDabei($antrag, $f, $a['seit']))) {
				$this->antraege->loeschen($f->id, $ziel);
				$antrag = null;
			}
			if ($antrag === null) {
				$this->antraege->stellen($f->id, $ziel, $a['seit'], $uid);
				$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'ausschluss_antrag', $ziel);
				$this->benachrichtigung->ausschlussAntrag($this->kanal($f), $f, $uid, $ziel);
				return false;
			}
			if ($antrag === $uid) {
				throw Fehler::konflikt('zweite_person');
			}
		}
		if (!$this->faelle->ausschlussAufheben($f->id, $ziel)) {
			throw Fehler::nichtGefunden();
		}
		$this->antraege->loeschen($f->id, $ziel);
		$this->geaendert($f);
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'ausschluss_aufgehoben', $ziel);
		$this->benachrichtigung->ausschluss($this->kanal($f), $f, $uid, $ziel, true);
		return true;
	}

	/** @return array{user_id: string, grund_art: string, von: string, seit: int}|null */
	private function ausschlussDurchAndere(Fall $f, string $ziel): ?array {
		$a = null;
		foreach ($this->faelle->ausschluesse($f->id) as $z) {
			if ($z['user_id'] === $ziel && $z['grund_art'] === 'durch_andere') {
				$a = $z;
			}
		}
		return $a;
	}

	/** Hatte der Nutzer seine Teilen-Rolle schon vor dem Ausschluss (Zeitpunkt $seit)? */
	private function vorAusschlussDabei(string $userId, Fall $f, int $seit): bool {
		$rolleSeit = $this->zugriff->teilenSeit($userId, $f);
		return $rolleSeit !== null && $rolleSeit < $seit;
	}

	/** Darf der Nutzer den Fall weiterhin teilen (Rolle gilt, nicht ausgeschlossen, Konto aktiv)? */
	private function darfNochTeilen(string $userId, Fall $f): bool {
		$u = $this->nutzer->get($userId);
		return $u !== null && $u->isEnabled() && $this->zugriff->darfFall($userId, $f, 'teilen') && !$this->faelle->ausgeschlossen($f->id, $userId);
	}

	/** Eigenen Antrag auf Aufhebung zurückziehen (Prüfung 4 Nr. 98 a). Nur wer ihn gestellt hat. */
	public function antragZurueckziehen(string $uid, int $id, string $ziel): void {
		$f = $this->zugriff->fall($uid, $id, 'teilen');
		$this->antraege->gesperrt($f->id, $ziel, function () use ($uid, $f, $ziel): void {
			$a = $this->ausschlussDurchAndere($f, $ziel);
			if ($a === null || $this->antraege->von($f->id, $ziel, $a['seit']) !== $uid) {
				throw Fehler::nichtGefunden();
			}
			$this->antraege->loeschen($f->id, $ziel);
			$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'ausschluss_antrag_zurueck', $ziel);
		});
	}

	/**
	 * Fall an einen Dritten lesend freigeben (Plus rollen). Bei Ende-zu-Ende liefert der Browser den für den
	 * Dritten versiegelten Fallschlüssel; im Server-Modus öffnet der Server beim Abruf.
	 */
	public function freigeben(string $uid, int $id, string $ziel, string $bis, ?string $huelle): void {
		$f = $this->zugriff->fall($uid, $id, 'teilen');
		$this->plus->pruefe('rollen');
		if ($this->nutzer->get($ziel) === null || $ziel === $uid) {
			throw Fehler::ungueltig('ziel');
		}
		$heute = $this->zugriff->heute();
		if (!Tage::gueltig($bis) || $bis < $heute || $bis > Tage::plusJahre($heute, 1)) {
			throw Fehler::ungueltig('bis');
		}
		$k = $this->kanal($f);
		if ($k->ortFuer($f->zweck()) === Kanal::ORT_BEARBEITER) {
			if ($huelle === null || !Krypto::istHuelle($huelle) || $this->schluessel->nutzerPk($ziel) === null) {
				throw Fehler::ungueltig('huelle');
			}
		} else {
			$huelle = null;
		}
		if ($this->faelle->ausgeschlossen($f->id, $ziel)) {
			throw Fehler::ungueltig('ausgeschlossen');
		}
		$this->faelle->freigeben($f->id, $ziel, $bis, $uid, $huelle, $this->zeit->getTime());
		// Freigabe an Dritte ist eine Übermittlung (AT § 8 Abs. 11 HSchG)
		$this->loeschen->verarbeitet($f, $k, $heute);
		$this->faelle->speichern($f);
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'freigabe', $ziel);
	}

	public function freigabeEntfernen(string $uid, int $id, string $ziel): void {
		$f = $this->zugriff->fall($uid, $id, 'teilen');
		$this->faelle->freigabeEntfernen($f->id, $ziel);
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'freigabe', $ziel);
	}

	public function loeschenVonHand(string $uid, int $id): void {
		$f = $this->zugriff->fall($uid, $id, 'loeschen');
		if ($this->loeschRegel->gesperrt($f, $this->zugriff->heute())) {
			throw Fehler::konflikt('loeschsperre');
		}
		// Prüfung 3 Nr. 82: Ein Einzelner darf löschen (Passwort, Protokoll), aber nicht still – alle Bearbeiter und
		// die Admins erfahren es. Empfänger vorher bestimmen, danach gibt es den Fall nicht mehr.
		$k = $this->kanal($f);
		$an = $this->benachrichtigung->fallEmpfaenger($k, $f, $uid);
		$this->loeschen->fallLoeschen($f, 'hand', $uid);
		$this->benachrichtigung->fallGeloescht($k, $f->nummer, $uid, $an);
	}

	/** Einzelnen, nicht benötigten Eintrag entfernen (Richtlinie: nicht relevante Daten unverzüglich löschen). */
	public function eintragLoeschen(string $uid, int $id, int $eintragId): void {
		$f = $this->zugriff->fall($uid, $id, 'loeschen');
		// Nur eigene Arbeitseinträge (Notiz, Maßnahme). Meldung, Melder-Nachrichten, Antworten und Fristen sind
		// Beweis und bleiben (Prüfung 2 Nr. 15); wer sie nicht mehr braucht, löscht den ganzen Fall.
		$typ = null;
		foreach ($this->faelle->eintraege($f->id) as $e) {
			if ($e['id'] === $eintragId) {
				$typ = $e['typ'];
			}
		}
		if ($typ === null) {
			throw Fehler::nichtGefunden();
		}
		if (!in_array($typ, self::EINTRAG_TYPEN, true)) {
			throw Fehler::ungueltig('beweis');
		}
		foreach ($this->faelle->anhaenge($f->id) as $a) {
			if ($a['eintrag_id'] === $eintragId) {
				$this->speicher->loeschen($f->kanalId, $f->id, $a['id']);
				$this->faelle->anhangLoeschen($f->id, $a['id']);
			}
		}
		if (!$this->faelle->eintragLoeschen($f->id, $eintragId)) {
			throw Fehler::nichtGefunden();
		}
		$this->geaendert($f);
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'loeschung');
	}

	public function anhangLoeschen(string $uid, int $id, int $anhangId): void {
		$f = $this->zugriff->fall($uid, $id, 'loeschen');
		// Nur Anhänge der Stelle (ohne Eintrag) oder an Notiz/Maßnahme; Anhänge des Melders sind Beweis (Prüfung 2 Nr. 15)
		$typen = [];
		foreach ($this->faelle->eintraege($f->id) as $e) {
			$typen[$e['id']] = $e['typ'];
		}
		$gefunden = false;
		foreach ($this->faelle->anhaenge($f->id) as $a) {
			if ($a['id'] !== $anhangId) {
				continue;
			}
			$gefunden = true;
			if ($a['eintrag_id'] !== null && !in_array($typen[$a['eintrag_id']] ?? '', self::EINTRAG_TYPEN, true)) {
				throw Fehler::ungueltig('beweis');
			}
		}
		if (!$gefunden) {
			throw Fehler::nichtGefunden();
		}
		if (!$this->faelle->anhangLoeschen($f->id, $anhangId)) {
			throw Fehler::nichtGefunden();
		}
		$this->speicher->loeschen($f->kanalId, $f->id, $anhangId);
		$this->geaendert($f);
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'loeschung');
	}

	/** Verschlüsselten Anhang laden (Entschlüsselung im Browser). */
	public function anhang(string $uid, int $id, int $anhangId): string {
		$f = $this->zugriff->fall($uid, $id, 'lesen');
		foreach ($this->faelle->anhaenge($f->id) as $a) {
			if ($a['id'] === $anhangId) {
				$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'anhang');
				return $this->speicher->lesen($f->kanalId, $f->id, $anhangId);
			}
		}
		throw Fehler::nichtGefunden();
	}

	/** Anhang vom Bearbeiter (im Browser bereinigt und verschlüsselt). */
	public function anhangHinzu(string $uid, int $id, string $chiffrat, string $meta, string $schlArt): int {
		$f = $this->zugriff->fall($uid, $id, 'bearbeiten');
		if ($schlArt === 'dialog') {
			$this->plus->pruefe('rueckkanal');
		}
		if (!in_array($schlArt, ['fall', 'dialog'], true) || !Krypto::istChiffrat($meta, 4096) || !str_starts_with($chiffrat, Krypto::VERSION) || strlen($chiffrat) > 105 * 1048576) {
			throw Fehler::ungueltig('anhang');
		}
		$aid = $this->faelle->anhangAnlegen($f->id, null, $schlArt, $f->gen, max(0, strlen($chiffrat) - 25), $meta);
		$this->faelle->anhangPfad($aid, $this->speicher->schreiben($f->kanalId, $f->id, $aid, $chiffrat));
		$this->geaendert($f);
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'anhang');
		return $aid;
	}

	/** Export (im Browser entschlüsselt) zählt als Übermittlung: letzte Verarbeitung, Löschdatum ggf. nachziehen. */
	public function exportiert(string $uid, int $id): void {
		$f = $this->zugriff->fall($uid, $id, 'lesen');
		$this->loeschen->verarbeitet($f, $this->kanal($f), $this->zugriff->heute());
		$this->faelle->speichern($f);
		$this->protokoll->schreiben($f->kanalId, $f->nummer, $uid, 'export');
	}

	/**
	 * Meldung von Hand erfassen (Telefon, Gespräch, Brief). Schlüssel und Chiffrate entstehen im Browser.
	 * Optional mit Melder-Zugang (Plus rueckkanal), damit der Melder das Protokoll prüfen und bestätigen kann.
	 *
	 * @param array{kanal_id: int, weg: string, eingang: string, kopf: string, meldung: string, h_fall: string, h_dialog: string, ausweich: bool,
	 *              melder_pk: ?string, melder_auth: ?string, h_melder: ?string, protokoll: ?string, pk: ?string} $e
	 * @return array{id: int, nummer: string}
	 */
	public function vonHand(string $uid, array $e): array {
		$k = $this->zugriff->kanal($uid, $e['kanal_id'], 'lesen');
		$rollen = $this->zugriff->rollenImKanal($uid, $k->id);
		$zweck = $e['ausweich'] ? 'ausweich' : 'kanal';
		$darf = $e['ausweich'] ? in_array(Rolle::AUSWEICH, $rollen, true) : array_intersect($rollen, [Rolle::BEARBEITER, Rolle::VERTRETUNG]) !== [];
		if (!$darf) {
			throw Fehler::verboten();
		}
		if (!in_array($e['weg'], self::WEGE, true)) {
			throw Fehler::ungueltig('weg');
		}
		$heute = $this->zugriff->heute();
		if (!Tage::gueltig($e['eingang']) || $e['eingang'] > $heute) {
			throw Fehler::ungueltig('eingang');
		}
		if (!Krypto::istChiffrat($e['kopf'], 8192) || !Krypto::istChiffrat($e['meldung'], 200000) || !Krypto::istHuelle($e['h_fall']) || !Krypto::istHuelle($e['h_dialog'])) {
			throw Fehler::ungueltig('chiffrat');
		}
		// Hüllen für einen inzwischen gewechselten Kanalschlüssel wären für immer unlesbar
		if ($e['pk'] !== null && $e['pk'] !== $k->pk($zweck)) {
			throw Fehler::konflikt('schluessel');
		}
		$mitZugang = $e['melder_pk'] !== null;
		if ($mitZugang) {
			$this->plus->pruefe('rueckkanal');
			if (!Krypto::istPk($e['melder_pk']) || preg_match('/^[0-9a-f]{64}$/', (string)$e['melder_auth']) !== 1 || !Krypto::istHuelle((string)$e['h_melder'])
				|| ($e['protokoll'] !== null && !Krypto::istChiffrat($e['protokoll'], 200000))) {
				throw Fehler::ungueltig('melder');
			}
		}
		$w = $this->profile->werte($k);
		$f = new Fall();
		$f->kanalId = $k->id;
		do {
			$f->nummer = Krypto::neueNummer();
		} while (!$this->faelle->nummerFrei($f->nummer));
		$f->status = Fall::NEU;
		$f->quelle = 'hand:' . $e['weg'];
		$f->modus = 'browser';
		$f->ausweich = $e['ausweich'];
		$f->eingangTag = $e['eingang'];
		$f->rueckmFaellig = $this->fristen->rueckmeldungFaellig($e['eingang'], null, $w);
		$f->letzteVerarbTag = $heute;
		$f->kopf = $e['kopf'];
		$f->gen = $k->genFuer($zweck);
		$f->zustaendig = $uid;
		$f->updatedAt = $this->zeit->getTime();
		if ($mitZugang) {
			$f->melderPk = $e['melder_pk'];
			$f->melderAuth = $e['melder_auth'];
		}
		if ($this->plus->hat('loeschung')) {
			$f->loeschenAb = $this->loeschRegel->loeschenAb($f, $w);
		}
		/** @var Fall $fall */
		$fall = $this->faelle->transaktion(function () use ($f, $e, $k, $zweck, $uid, $heute, $mitZugang): Fall {
			if ($this->kanaele->genGesperrt($k->id, $zweck) !== $f->gen) {
				throw Fehler::konflikt('schluessel');
			}
			$fall = $this->faelle->anlegen($f);
			$this->faelle->huelleAnlegen($fall->id, 'fall', $fall->gen, $zweck, (string)$k->id, $e['h_fall']);
			$this->faelle->huelleAnlegen($fall->id, 'dialog', $fall->gen, $zweck, (string)$k->id, $e['h_dialog']);
			$this->faelle->eintragAnlegen($fall->id, 'meldung', $uid, 'fall', $fall->gen, $e['meldung'], $heute, $this->zeit->getTime());
			if ($mitZugang) {
				$this->faelle->huelleAnlegen($fall->id, 'dialog', $fall->gen, 'melder', '', (string)$e['h_melder']);
				if ($e['protokoll'] !== null) {
					$this->faelle->eintragAnlegen($fall->id, 'protokoll', $uid, 'dialog', $fall->gen, $e['protokoll'], $heute, $this->zeit->getTime());
				}
			}
			return $fall;
		});
		$this->protokoll->schreiben($k->id, $fall->nummer, $uid, 'erfasst');
		return ['id' => $fall->id, 'nummer' => $fall->nummer];
	}
}
