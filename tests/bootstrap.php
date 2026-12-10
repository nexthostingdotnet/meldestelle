<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

// Unit-Tests laufen ohne Nextcloud: Composer lädt den App-Code (lib/) und die OCP-Schnittstellen
// aus nextcloud/ocp. Abhängigkeiten werden in den Tests als Attrappen gebaut.
require_once __DIR__ . '/../vendor/autoload.php';

// nextcloud/ocp bringt die OCP-Schnittstellen ohne eigenen Autoloader mit.
spl_autoload_register(static function (string $klasse): void {
	if (str_starts_with($klasse, 'OCP\\') || str_starts_with($klasse, 'NCU\\')) {
		$datei = __DIR__ . '/../vendor/nextcloud/ocp/' . str_replace('\\', '/', $klasse) . '.php';
		if (is_file($datei)) {
			require_once $datei;
		}
	}
	// IRootFolder erbt von OC\Hooks\Emitter (Kern, nicht in nextcloud/ocp): leere Schnittstelle, damit sich Attrappen bauen lassen
	if ($klasse === 'OC\\Hooks\\Emitter') {
		eval('namespace OC\\Hooks; interface Emitter {}');
	}
});
