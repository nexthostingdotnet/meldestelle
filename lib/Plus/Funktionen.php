<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Plus;

use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Lizenz\FunktionenQuelle;
use OCP\IL10N;

/**
 * Plus-Funktionen dieser App für das Lizenzpaket (Namen aus PLAN-0 3.8, Quelle der Wahrheit:
 * lizenz-server/config/lizenz.php). Diese Datei gehört der App – sie wird NICHT von lizenz-kopieren überschrieben.
 * Durchsetzung im App-Code: $this->lizenz->hat('<name>') serverseitig an jeder Plus-Aktion.
 *
 * @psalm-api
 */
class Funktionen implements FunktionenQuelle {
	public function __construct(
		private IL10N $l,
		private KanalRepo $kanaele,
	) {
	}

	#[\Override]
	public function plusFunktionen(): array {
		return [
			'fristen' => $this->l->t('Deadline tracking with reminders and escalation, country profiles kept up to date'),
			'rueckkanal' => $this->l->t('Two-way mailbox with the reporter'),
			'rollen' => $this->l->t('Several case handlers, deputies and reviewers'),
			'e2e' => $this->l->t('End-to-end encryption (keys only with case handlers)'),
			'loeschung' => $this->l->t('Automatic deletion by country profile'),
			'berichte' => $this->l->t('Register export, annual report and statistics'),
			'vorlagen' => $this->l->t('Template generator (privacy notice, procedure, poster)'),
			'kanaele' => $this->l->t('Several reporting channels'),
			'anker' => $this->l->t('Tamper-evident processing record with a daily signed timestamp'),
			'cra' => $this->l->t('CRA add-on: maintained signed deadline profile, timestamp anchors and more products'),
		];
	}

	#[\Override]
	public function plaetzeAusStufe(string $stufe): ?int {
		return match ($stufe) {
			'm1' => 3,
			'm2' => 10,
			'm3' => 0,
			'test' => 3,
			default => null,
		};
	}

	#[\Override]
	public function plaetzeBezeichnung(): ?string {
		return $this->l->t('active reporting channels');
	}

	#[\Override]
	public function plaetzeGenutzt(): ?int {
		// Aktive (nicht archivierte) Kanäle. Wird nie an den Server gesendet.
		return $this->kanaele->zaehleAktive();
	}
}
