<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Command;

use OCA\Meldestelle\Service\NachweisDienst;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ meldestelle:nachweis – Tagesnachweis des Bearbeitungsprotokolls prüfen (Kette, Anker-Belege, Einträge);
 * mit --siegeln vorher fehlende Tage versiegeln und verankern. Exit 1 bei Abweichung.
 *
 * @psalm-api
 */
class NachweisPruefen extends Command {
	public function __construct(
		private NachweisDienst $nachweis,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('meldestelle:nachweis')
			->setDescription('Check the daily proof of the processing log (chain, timestamp anchors, entries)')
			->addOption('siegeln', null, InputOption::VALUE_NONE, 'Seal missing days first (and anchor them with Plus)');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		if ($input->getOption('siegeln') === true) {
			$output->writeln('sealed: ' . $this->nachweis->siegeln());
		}
		$p = $this->nachweis->pruefen();
		$output->writeln(sprintf('days: %d  anchored: %d  without timestamp: %d  last: %s  chain: %s', $p['tage'], $p['verankert'], $p['ohne_beleg'], $p['letzter'] ?? '-', $p['kette_ok'] ? 'ok' : 'BROKEN'));
		if ($p['belegt_bis'] !== null) {
			$output->writeln('last timestamp: ' . $p['belegt_bis'] . ' (issued ' . ($p['beleg_zeit'] ?? '?') . ')');
		} elseif ($p['tage'] > 0) {
			$output->writeln('no timestamps: the chain is only checked arithmetically, anyone with database access could recompute it');
		}
		if ($p['nicht_pruefbar'] !== []) {
			$output->writeln('<error>timestamps with an unknown key (update the app): ' . implode(', ', $p['nicht_pruefbar']) . '</error>');
		}
		foreach ($p['hinweise'] as $h) {
			$output->writeln('<error>' . ($h === 'gekuerzt' ? 'the chain has fewer days than were already anchored' : 'the record of anchored days (app data) cannot be read') . '</error>');
		}
		if ($p['verzeichnis_neu']) {
			$output->writeln('record of anchored days created');
		}
		if ($p['geloescht'] !== []) {
			$output->writeln('entries deleted after retention period on: ' . implode(', ', $p['geloescht']));
		}
		if ($p['fehler'] !== null) {
			$output->writeln('last anchor error: ' . $p['fehler']);
		}
		if ($p['abweichung'] !== [] || !$p['kette_ok']) {
			$output->writeln('<error>deviation on: ' . implode(', ', $p['abweichung']) . '</error>');
			return 1;
		}
		$output->writeln('ok');
		return 0;
	}
}
