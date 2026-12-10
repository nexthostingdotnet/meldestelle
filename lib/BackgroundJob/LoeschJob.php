<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\BackgroundJob;

use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Service\Benachrichtigung;
use OCA\Meldestelle\Service\LoeschDienst;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Täglich: Fälle mit erreichtem Löschdatum löschen (auch ohne Plus, wenn das Datum schon berechnet ist –
 * Löschpflicht ist Datenschutz) und 30 Tage vorher an die Bearbeiter erinnern.
 *
 * @psalm-api
 */
class LoeschJob extends TimedJob {
	public function __construct(
		ITimeFactory $zeit,
		private LoeschDienst $loeschen,
		private KanalRepo $kanaele,
		private Benachrichtigung $benachrichtigung,
	) {
		parent::__construct($zeit);
		$this->setInterval(86400);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		$this->loeschen->lauf();
		foreach ($this->kanaele->alle() as $k) {
			$bald = array_filter($this->loeschen->bald($k, 30), fn ($f) => $f->loeschenAb === \OCA\Meldestelle\Service\Tage::plusTage(\OCA\Meldestelle\Service\Tage::ausZeit($this->time->getTime()), 30));
			if ($bald !== []) {
				$this->benachrichtigung->loeschungBald($k, count($bald));
			}
		}
	}
}
