<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Diagnose;

use OCA\Meldestelle\AppInfo\Application;
use OCA\Meldestelle\Db\Fall;
use OCA\Meldestelle\Db\Kanal;
use OCA\Meldestelle\Db\Rolle;
use OCA\Meldestelle\Lizenz\Bereich;
use OCA\Meldestelle\Lizenz\DiagnoseQuelle;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;

/**
 * Beitrag der Meldestelle zu Diagnosebericht und Nutzungsstatistik (Lizenzpaket, DiagnoseQuelle).
 *
 * Hinweisgeberschutz: nur Zählwerte und Schalter. Nie Kanalnamen, Tokens, Bearbeiter, Fallnummern, Inhalte. Fallzahlen
 * auch im Bericht nur als Bereich; aus dem Nextcloud-Log kommt kein Meldungstext (streng()).
 *
 * @psalm-api
 */
class AppDiagnose implements DiagnoseQuelle {
	public function __construct(
		private IDBConnection $db,
		private IAppConfig $appConfig,
		private ITimeFactory $zeit,
	) {
	}

	#[\Override]
	public function gesundheit(): array {
		$heute = gmdate('Y-m-d', $this->zeit->getTime());
		return [
			'channels_active' => $this->kanaele(Kanal::AKTIV),
			'channels_paused' => $this->kanaele(Kanal::PAUSE),
			'channels_archived' => $this->kanaele(Kanal::ARCHIV),
			'channels_key_on_server' => $this->kanaeleMit('schluessel_ort', Kanal::ORT_SERVER),
			'channels_key_with_handlers' => $this->kanaeleMit('schluessel_ort', Kanal::ORT_BEARBEITER),
			'channels_with_fallback_office' => $this->ausweichKanaele(),
			'channel_profiles' => implode(',', $this->profile()),
			'handlers_active' => $this->rollen(Rolle::AKTIV),
			'handlers_waiting_for_key' => $this->rollen(Rolle::WARTET),
			'handler_keys' => $this->zaehlen('ms_nutzer_schl'),
			'reports_open' => Bereich::klein($this->faelle(false)),
			'reports_closed' => Bereich::klein($this->faelle(true)),
			'reports_feedback_overdue' => Bereich::klein($this->ueberfaellig($heute)),
			'menu_link' => $this->appConfig->getValueBool(Application::APP_ID, 'menue_link', false),
			'ip_protection' => $this->appConfig->getValueBool(Application::APP_ID, 'ip_schutz', false),
		];
	}

	#[\Override]
	public function nutzung(): array {
		$seit = gmdate('Y-m-d', $this->zeit->getTime() - 30 * 86400);
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from('ms_fall')
			->where($qb->expr()->gte('eingang_tag', $qb->createNamedParameter($seit)));
		return [
			'kanaele' => $this->kanaele(Kanal::AKTIV) + $this->kanaele(Kanal::PAUSE),
			'meldungen_30_tage' => $this->zahl($qb),
			'bearbeiter' => $this->bearbeiter(),
		];
	}

	#[\Override]
	public function nutzungGross(): array {
		return [];
	}

	#[\Override]
	public function funktionenAktiv(): array {
		return [
			'e2e' => $this->kanaeleMit('schluessel_ort', Kanal::ORT_BEARBEITER) > 0,
			'ausweichstelle' => $this->ausweichKanaele() > 0,
			'mehrere_kanaele' => $this->kanaele(Kanal::AKTIV) + $this->kanaele(Kanal::PAUSE) > 1,
			'ip_schutz' => $this->appConfig->getValueBool(Application::APP_ID, 'ip_schutz', false),
			'menue_link' => $this->appConfig->getValueBool(Application::APP_ID, 'menue_link', false),
		];
	}

	#[\Override]
	public function erweiterungen(): array {
		return [];
	}

	#[\Override]
	public function streng(): bool {
		return true;
	}

	private function kanaele(string $status): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from('ms_kanal')
			->where($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		return $this->zahl($qb);
	}

	/** Nicht archivierte Kanäle mit $spalte = $wert. */
	private function kanaeleMit(string $spalte, string $wert): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from('ms_kanal')
			->where($qb->expr()->eq($spalte, $qb->createNamedParameter($wert)))
			->andWhere($qb->expr()->neq('status', $qb->createNamedParameter(Kanal::ARCHIV)));
		return $this->zahl($qb);
	}

	private function ausweichKanaele(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from('ms_kanal')
			->where($qb->expr()->isNotNull('pk_ausweich'))
			->andWhere($qb->expr()->neq('status', $qb->createNamedParameter(Kanal::ARCHIV)));
		return $this->zahl($qb);
	}

	/** @return list<string> Länderprofile der Kanäle (feste Kürzel wie „de“, „at“) */
	private function profile(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('profil')->from('ms_kanal')
			->where($qb->expr()->neq('status', $qb->createNamedParameter(Kanal::ARCHIV)));
		$r = $qb->executeQuery();
		$aus = [];
		while (true) {
			/** @var mixed $w */
			$w = $r->fetchOne();
			if ($w === false) {
				break;
			}
			if (is_string($w) && preg_match('/^[a-z]{2,8}$/D', $w) === 1) {
				$aus[] = $w;
			}
		}
		$r->closeCursor();
		sort($aus);
		return $aus;
	}

	private function rollen(string $status): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from('ms_bearbeiter')
			->where($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		return $this->zahl($qb);
	}

	/** Verschiedene Personen mit aktiver Rolle (gezählt, nicht genannt). */
	private function bearbeiter(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('user_id')->from('ms_bearbeiter')
			->where($qb->expr()->eq('status', $qb->createNamedParameter(Rolle::AKTIV)));
		$r = $qb->executeQuery();
		$n = 0;
		while ($r->fetchOne() !== false) {
			$n++;
		}
		$r->closeCursor();
		return $n;
	}

	private function faelle(bool $abgeschlossen): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from('ms_fall')
			->where($abgeschlossen
				? $qb->expr()->eq('status', $qb->createNamedParameter(Fall::ABGESCHLOSSEN))
				: $qb->expr()->neq('status', $qb->createNamedParameter(Fall::ABGESCHLOSSEN)));
		return $this->zahl($qb);
	}

	private function ueberfaellig(string $heute): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from('ms_fall')
			->where($qb->expr()->neq('status', $qb->createNamedParameter(Fall::ABGESCHLOSSEN)))
			->andWhere($qb->expr()->isNotNull('rueckm_faellig'))
			->andWhere($qb->expr()->isNull('rueckm_tag'))
			->andWhere($qb->expr()->lt('rueckm_faellig', $qb->createNamedParameter($heute)));
		return $this->zahl($qb);
	}

	private function zaehlen(string $tabelle): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from($tabelle);
		return $this->zahl($qb);
	}

	private function zahl(IQueryBuilder $qb): int {
		$r = $qb->executeQuery();
		/** @var mixed $w */
		$w = $r->fetchOne();
		$r->closeCursor();
		return is_numeric($w) ? (int)$w : 0;
	}
}
