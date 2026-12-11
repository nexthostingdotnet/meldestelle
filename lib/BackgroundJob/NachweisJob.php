<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\BackgroundJob;

use OCA\Meldestelle\Service\NachweisDienst;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Stündlich: abgeschlossene Tage des Bearbeitungsprotokolls versiegeln und mit Plus „anker“ verankern; Tage ohne
 * Beleg (Server nicht erreichbar) bis zu 7 Tage lang nachholen.
 *
 * @psalm-api
 */
class NachweisJob extends TimedJob {
	public function __construct(
		ITimeFactory $zeit,
		private NachweisDienst $nachweis,
	) {
		parent::__construct($zeit);
		$this->setInterval(3600);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
		$this->setAllowParallelRuns(false);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		$this->nachweis->siegeln();
	}
}
