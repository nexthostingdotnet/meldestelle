<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Listener;

use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Db\Rolle;
use OCA\Meldestelle\Db\SchluesselRepo;
use OCA\Meldestelle\Service\WechselEmpfehlung;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/**
 * Gelöschter Nutzer: Rollen, eigener Schlüssel und Kanal-Hüllen weg. Fälle bleiben (gehören der Stelle).
 *
 * @template-implements IEventListener<Event>
 * @psalm-api
 */
class NutzerGeloescht implements IEventListener {
	public function __construct(
		private KanalRepo $kanaele,
		private SchluesselRepo $schluessel,
		private FallRepo $faelle,
		private WechselEmpfehlung $wechsel,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof UserDeletedEvent) {
			return;
		}
		$uid = $event->getUser()->getUID();
		$rollen = $this->kanaele->rollenVonNutzer($uid);
		foreach ($rollen as $r) {
			$this->schluessel->kanalHuellenVonNutzerLoeschen($r->kanalId, $uid);
		}
		$this->kanaele->rollenVonNutzerLoeschen($uid);
		$this->schluessel->nutzerLoeschen($uid);
		// Freigaben und Zuständigkeit: ein neues Konto mit derselben ID erbt nichts (Prüfung 2 Nr. 34)
		$this->faelle->nutzerEntfernen($uid);
		// kannte das Konto einen Ende-zu-Ende-Kanalschlüssel, Wechsel empfehlen (Prüfung 2 Nr. 39)
		foreach ($rollen as $r) {
			$k = $this->kanaele->finde($r->kanalId);
			if ($k !== null && $r->status === Rolle::AKTIV) {
				$this->wechsel->merken($k, $r->zweck());
			}
		}
	}
}
