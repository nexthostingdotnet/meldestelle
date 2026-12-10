<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Command;

use OCA\Meldestelle\Service\CheckDienst;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ meldestelle:check – Anonymitäts-Check (was außerhalb der App IP-Adressen speichern kann).
 *
 * @psalm-api
 */
class Check extends Command {
	public function __construct(
		private CheckDienst $check,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('meldestelle:check')->setDescription('Anonymity check: what outside the app may store IP addresses');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$warnung = false;
		foreach ($this->check->ergebnis() as $p) {
			$warnung = $warnung || $p['stufe'] === 'warnung';
			$output->writeln(sprintf('%-8s %-16s %s', $p['stufe'], $p['punkt'], $p['wert'] ?? ''));
		}
		return $warnung ? 1 : 0;
	}
}
