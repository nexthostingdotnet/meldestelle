<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Migration;

use OCA\Meldestelle\AppInfo\Application;
use OCA\Meldestelle\Service\LoeschDienst;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Beim Entfernen der App: Daten NUR löschen, wenn der Admin das vorher eingeschaltet hat
 * („Daten beim Entfernen löschen“). Sonst bleiben Fälle erhalten (Aufbewahrungspflichten).
 *
 * @psalm-api
 */
class DatenEntfernen implements IRepairStep {
	public function __construct(
		private IAppConfig $appConfig,
		private LoeschDienst $loeschen,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Delete whistleblowing data if configured';
	}

	#[\Override]
	public function run(IOutput $output): void {
		if (!$this->appConfig->getValueBool(Application::APP_ID, 'daten_bei_entfernen', false)) {
			$output->info('Data kept (switch "delete data on removal" is off).');
			return;
		}
		$this->loeschen->allesLoeschen();
		$output->info('All data of the app has been deleted.');
	}
}
