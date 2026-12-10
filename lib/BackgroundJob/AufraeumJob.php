<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\BackgroundJob;

use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\ProtokollRepo;
use OCA\Meldestelle\Service\DrosselDienst;
use OCA\Meldestelle\Service\Tage;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Stündlich: abgelaufene Postfach-Sitzungen, alte Drossel-Zähler und abgelaufene Freigaben entfernen.
 *
 * @psalm-api
 */
class AufraeumJob extends TimedJob {
	public function __construct(
		ITimeFactory $zeit,
		private ProtokollRepo $repo,
		private DrosselDienst $drossel,
		private FallRepo $faelle,
	) {
		parent::__construct($zeit);
		$this->setInterval(3600);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		$jetzt = $this->time->getTime();
		$this->repo->sitzungenAufraeumen($jetzt);
		$this->drossel->aufraeumen();
		$this->faelle->freigabenAufraeumen(Tage::ausZeit($jetzt));
	}
}
