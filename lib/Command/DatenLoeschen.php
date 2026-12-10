<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Command;

use OCA\Meldestelle\Service\LoeschDienst;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ meldestelle:daten-loeschen --ja-alles-loeschen – ALLE Kanäle, Fälle, Anhänge und Schlüssel endgültig löschen.
 *
 * @psalm-api
 */
class DatenLoeschen extends Command {
	public function __construct(
		private LoeschDienst $loeschen,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('meldestelle:daten-loeschen')
			->setDescription('Permanently delete ALL channels, cases, attachments and keys of this app')
			->addOption('ja-alles-loeschen', null, InputOption::VALUE_NONE, 'Required confirmation');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		if ($input->getOption('ja-alles-loeschen') !== true) {
			$output->writeln('<error>Nothing deleted. Add --ja-alles-loeschen to confirm.</error>');
			return 1;
		}
		$this->loeschen->allesLoeschen();
		$output->writeln('All data of the app has been deleted.');
		return 0;
	}
}
