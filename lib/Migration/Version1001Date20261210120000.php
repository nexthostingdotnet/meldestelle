<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Protokoll: betroffene Person (Prüfung 4 Nr. 98). Bei Ausschluss, Antrag, Aufhebung und neuen Rollen steht dort,
 * wen die Aktion betrifft – sonst nennt das Protokoll nur den Auslöser.
 *
 * @psalm-api
 */
class Version1001Date20261210120000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if (!$schema->hasTable('ms_protokoll')) {
			return null;
		}
		$t = $schema->getTable('ms_protokoll');
		if ($t->hasColumn('betrifft')) {
			return null;
		}
		$t->addColumn('betrifft', Types::STRING, ['notnull' => false, 'length' => 64]);
		return $schema;
	}
}
