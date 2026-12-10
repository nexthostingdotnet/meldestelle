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
 * occ meldestelle:loeschlauf [--trocken] – fällige Fälle löschen (wie der tägliche Job) oder nur anzeigen.
 *
 * @psalm-api
 */
class Loeschlauf extends Command {
	public function __construct(
		private LoeschDienst $loeschen,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('meldestelle:loeschlauf')
			->setDescription('Delete cases whose deletion date has been reached')
			->addOption('trocken', null, InputOption::VALUE_NONE, 'Dry run: only list the case numbers');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$trocken = $input->getOption('trocken') === true;
		$liste = $this->loeschen->lauf($trocken);
		foreach ($liste as $n) {
			$output->writeln(($trocken ? 'would delete ' : 'deleted ') . $n);
		}
		$output->writeln(count($liste) . ($trocken ? ' case(s) due' : ' case(s) deleted'));
		return 0;
	}
}
