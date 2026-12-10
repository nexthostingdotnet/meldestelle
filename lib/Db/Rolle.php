<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Db;

/** Zuweisung eines Nextcloud-Nutzers zu einem Kanal (Tabelle ms_bearbeiter). *
 * @psalm-api
 */
class Rolle {
	public const BEARBEITER = 'bearbeiter';
	public const VERTRETUNG = 'vertretung';
	public const PRUEFER = 'pruefer';
	public const AUSWEICH = 'ausweich';
	public const ALLE = [self::BEARBEITER, self::VERTRETUNG, self::PRUEFER, self::AUSWEICH];

	public const AKTIV = 'aktiv';
	public const WARTET = 'wartet';

	public int $id = 0;
	public int $kanalId = 0;
	public string $userId = '';
	public string $rolle = self::BEARBEITER;
	public string $status = self::AKTIV;
	public ?string $aktivVon = null;
	public ?string $aktivBis = null;
	public int $createdAt = 0;

	/** @param array<string, mixed> $z */
	public static function ausZeile(array $z): self {
		$r = new self();
		$r->id = Zeile::int($z, 'id');
		$r->kanalId = Zeile::int($z, 'kanal_id');
		$r->userId = Zeile::str($z, 'user_id');
		$r->rolle = Zeile::str($z, 'rolle');
		$r->status = Zeile::str($z, 'status');
		$r->aktivVon = Zeile::strN($z, 'aktiv_von');
		$r->aktivBis = Zeile::strN($z, 'aktiv_bis');
		$r->createdAt = Zeile::int($z, 'created_at');
		return $r;
	}

	/** Zweck des Kanalschlüssels, den diese Rolle braucht. */
	public function zweck(): string {
		return $this->rolle === self::AUSWEICH ? 'ausweich' : 'kanal';
	}

	/** Gilt die Rolle am Tag $heute (YYYY-MM-DD)? Vertretungen nur in ihrem Zeitraum. */
	public function gilt(string $heute): bool {
		if ($this->status !== self::AKTIV) {
			return false;
		}
		if ($this->rolle !== self::VERTRETUNG) {
			return true;
		}
		if ($this->aktivVon !== null && $heute < $this->aktivVon) {
			return false;
		}
		if ($this->aktivBis !== null && $heute > $this->aktivBis) {
			return false;
		}
		return true;
	}
}
