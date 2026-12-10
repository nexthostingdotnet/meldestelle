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
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Rechteprüfung (PLAN-A 6.4). Jeder Bearbeiter-Endpunkt ruft hier als Erstes; Fälle kommen nur über
 * FallRepo::sichtbar(), das die Berechtigung im WHERE trägt. Der Nextcloud-Admin hat hier KEINE Sonderrechte.
 *
 * Rechte am Fall:   lesen | bearbeiten | melder | loeschen | teilen
 * Rechte am Kanal:  lesen | bericht | protokoll | schluessel (Zweck kanal/ausweich)
 *
 * @psalm-api
 */
class ZugriffDienst {
	public const FALL_RECHTE = ['lesen', 'bearbeiten', 'melder', 'loeschen', 'teilen'];

	/** @var array<string, list<Rolle>> */
	private array $cache = [];

	public function __construct(
		private KanalRepo $kanaele,
		private FallRepo $faelle,
		private ITimeFactory $zeit,
	) {
	}

	public function heute(): string {
		return Tage::ausZeit($this->zeit->getTime());
	}

	/** @return list<Rolle> heute gültige Rollen des Nutzers */
	public function rollen(string $userId): array {
		if (!isset($this->cache[$userId])) {
			$heute = $this->heute();
			$this->cache[$userId] = array_values(array_filter($this->kanaele->rollenVonNutzer($userId), fn (Rolle $r) => $r->gilt($heute)));
		}
		return $this->cache[$userId];
	}

	/** @return list<Rolle> alle Rollen (auch wartende, Vertretungen außerhalb des Zeitraums) */
	public function alleRollen(string $userId): array {
		return $this->kanaele->rollenVonNutzer($userId);
	}

	public function vergessen(): void {
		$this->cache = [];
	}

	/** @return list<string> Rollen des Nutzers im Kanal (heute gültig) */
	public function rollenImKanal(string $userId, int $kanalId): array {
		$aus = [];
		foreach ($this->rollen($userId) as $r) {
			if ($r->kanalId === $kanalId) {
				$aus[] = $r->rolle;
			}
		}
		return $aus;
	}

	/**
	 * Hat der Nutzer überhaupt eine Rolle oder Freigabe (Navigationseintrag, Seite)? Auch wartende Rollen und
	 * Vertretungen außerhalb ihres Zeitraums: Wer auf Freischaltung wartet, muss seinen Schlüssel anlegen können.
	 * Rechte an Fällen und Kanälen gibt das nicht (die prüfen rollen()).
	 */
	public function istBeteiligt(string $userId): bool {
		return $this->alleRollen($userId) !== [] || $this->faelle->sichtbar($userId, [], [], $this->heute()) !== [];
	}

	/**
	 * @return list<Fall> alle Fälle, die der Nutzer sehen darf
	 */
	public function sichtbareFaelle(string $userId, ?int $kanalId = null): array {
		[$normal, $ausweich] = $this->kanalListen($userId);
		if ($kanalId !== null) {
			$normal = array_values(array_filter($normal, fn (int $k) => $k === $kanalId));
			$ausweich = array_values(array_filter($ausweich, fn (int $k) => $k === $kanalId));
		}
		$liste = $this->faelle->sichtbar($userId, $normal, $ausweich, $this->heute());
		if ($kanalId !== null) {
			$liste = array_values(array_filter($liste, fn (Fall $f) => $f->kanalId === $kanalId));
		}
		return $liste;
	}

	/**
	 * Fall laden UND Recht prüfen. Nicht sichtbar → 404 (keine Auskunft, ob es den Fall gibt); sichtbar, aber
	 * Recht fehlt → 403.
	 */
	public function fall(string $userId, int $fallId, string $recht): Fall {
		[$normal, $ausweich] = $this->kanalListen($userId);
		$treffer = $this->faelle->sichtbar($userId, $normal, $ausweich, $this->heute(), $fallId);
		if ($treffer === []) {
			throw Fehler::nichtGefunden();
		}
		$fall = $treffer[0];
		if (!$this->darfFall($userId, $fall, $recht)) {
			throw Fehler::verboten();
		}
		return $fall;
	}

	public function darfFall(string $userId, Fall $fall, string $recht): bool {
		$rollen = $this->rollenImKanal($userId, $fall->kanalId);
		if ($fall->ausweich) {
			$rollen = in_array(Rolle::AUSWEICH, $rollen, true) ? [Rolle::AUSWEICH] : [];
		} else {
			$rollen = array_values(array_diff($rollen, [Rolle::AUSWEICH]));
		}
		if ($rollen === []) {
			// nur über eine Freigabe sichtbar: genau lesen
			return $recht === 'lesen' && $this->faelle->freigabe($fall->id, $userId, $this->heute()) !== null;
		}
		$bearbeitend = array_intersect($rollen, [Rolle::BEARBEITER, Rolle::VERTRETUNG, Rolle::AUSWEICH]) !== [];
		return match ($recht) {
			'lesen' => true,
			'bearbeiten', 'melder' => $bearbeitend,
			'loeschen', 'teilen' => array_intersect($rollen, [Rolle::BEARBEITER, Rolle::AUSWEICH]) !== [],
			default => false,
		};
	}

	/**
	 * Seit wann darf der Nutzer diesen Fall teilen (älteste heute gültige Rolle, die das Recht gibt)? null: gar nicht.
	 * Für Vier-Augen-Schritte (Prüfung 4 Nr. 98): Wer erst nach einem Ausschluss dazukam, bestätigt dessen Aufhebung nicht.
	 */
	public function teilenSeit(string $userId, Fall $fall): ?int {
		$seit = null;
		foreach ($this->rollen($userId) as $r) {
			if ($r->kanalId !== $fall->kanalId || $r->rolle !== ($fall->ausweich ? Rolle::AUSWEICH : Rolle::BEARBEITER)) {
				continue;
			}
			$seit = $seit === null ? $r->createdAt : min($seit, $r->createdAt);
		}
		return $seit;
	}

	/** Nur über eine Freigabe (Dritter) sichtbar? */
	public function nurFreigabe(string $userId, Fall $fall): bool {
		$rollen = $this->rollenImKanal($userId, $fall->kanalId);
		return $fall->ausweich ? !in_array(Rolle::AUSWEICH, $rollen, true) : array_diff($rollen, [Rolle::AUSWEICH]) === [];
	}

	public function kanal(string $userId, int $kanalId, string $recht, string $zweck = 'kanal'): Kanal {
		$kanal = $this->kanaele->finde($kanalId);
		$rollen = $this->rollenImKanal($userId, $kanalId);
		if ($kanal === null || $rollen === []) {
			throw Fehler::nichtGefunden();
		}
		$ok = match ($recht) {
			'lesen' => true,
			'bericht' => array_intersect($rollen, [Rolle::BEARBEITER, Rolle::VERTRETUNG, Rolle::PRUEFER]) !== [],
			'protokoll' => array_intersect($rollen, [Rolle::BEARBEITER, Rolle::PRUEFER]) !== [],
			// Kanalschlüssel holen: wer Fälle dieses Zwecks lesen darf
			'schluessel' => $zweck === 'ausweich'
				? in_array(Rolle::AUSWEICH, $rollen, true)
				: array_intersect($rollen, [Rolle::BEARBEITER, Rolle::VERTRETUNG, Rolle::PRUEFER]) !== [],
			// Schlüssel verwalten (freischalten, wechseln, umstellen): nur Bearbeiter bzw. Ausweichstelle
			'schluessel_verwalten' => $zweck === 'ausweich'
				? in_array(Rolle::AUSWEICH, $rollen, true)
				: in_array(Rolle::BEARBEITER, $rollen, true),
			default => false,
		};
		if (!$ok) {
			throw Fehler::verboten();
		}
		return $kanal;
	}

	/** @return array{0: list<int>, 1: list<int>} Kanäle mit normalem Zugriff, Kanäle als Ausweichstelle */
	private function kanalListen(string $userId): array {
		$normal = [];
		$ausweich = [];
		foreach ($this->rollen($userId) as $r) {
			if ($r->rolle === Rolle::AUSWEICH) {
				$ausweich[] = $r->kanalId;
			} else {
				$normal[] = $r->kanalId;
			}
		}
		return [array_values(array_unique($normal)), array_values(array_unique($ausweich))];
	}
}
