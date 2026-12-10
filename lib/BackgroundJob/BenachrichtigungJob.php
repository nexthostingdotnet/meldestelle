<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\BackgroundJob;

use OCA\Meldestelle\Service\Benachrichtigung;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Alle 5 Minuten: verzögerte Benachrichtigungen über neue Meldungen senden (zufällige Verzögerung bis 60 Minuten,
 * damit die Uhrzeit der Benachrichtigung nichts über den Zeitpunkt der Meldung verrät).
 *
 * @psalm-api
 */
class BenachrichtigungJob extends TimedJob {
	public function __construct(
		ITimeFactory $zeit,
		private Benachrichtigung $benachrichtigung,
	) {
		parent::__construct($zeit);
		$this->setInterval(300);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		$this->benachrichtigung->faelligeSenden();
	}
}
