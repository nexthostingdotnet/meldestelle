<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Command;

use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\KanalRepo;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ meldestelle:kanal:liste – Kanäle mit Status, Schlüssel-Ort und Zahl offener/abgeschlossener Fälle (keine Inhalte).
 *
 * @psalm-api
 */
class KanalListe extends Command {
	public function __construct(
		private KanalRepo $kanaele,
		private FallRepo $faelle,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('meldestelle:kanal:liste')->setDescription('List reporting channels (counts only, no content)');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		foreach ($this->kanaele->alle() as $k) {
			$z = $this->faelle->zaehler($k->id);
			$output->writeln(sprintf('%d  %-30s  %-7s  %-2s  keys=%s  open=%d  closed=%d', $k->id, $k->name, $k->status, $k->profil, $k->schluesselOrt, $z['offen'], $z['abgeschlossen']));
		}
		return 0;
	}
}
