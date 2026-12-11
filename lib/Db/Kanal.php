<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Db;

/**
 * Ein Meldekanal. Schlüssel-Ort „server“: privater Schlüssel mit dem Server-Geheimnis verschlossen (sk_server);
 * „bearbeiter“: nur bei den Bearbeitern (Ende-zu-Ende, Plus). Gleiches für die Ausweichstelle (Suffix _aw).
 *
 * @psalm-api
 */
class Kanal {
	public const AKTIV = 'aktiv';
	public const PAUSE = 'pause';
	public const ARCHIV = 'archiv';
	public const ORT_SERVER = 'server';
	public const ORT_BEARBEITER = 'bearbeiter';
	/** Art: Hinweisgeber (Richtlinie 2019/1937, alle Kanäle bis 0.10) oder Sicherheitslücken (CRA, Verordnung 2024/2847) */
	public const ART_HINWEIS = 'hinweis';
	public const ART_CRA = 'cra';
	public const ARTEN = [self::ART_HINWEIS, self::ART_CRA];

	public int $id = 0;
	public string $token = '';
	public string $name = '';
	public string $art = self::ART_HINWEIS;
	public string $profil = 'eu';
	public string $status = self::AKTIV;
	public string $schluesselOrt = self::ORT_SERVER;
	public string $pkKanal = '';
	public ?string $pkAusweich = null;
	public ?string $pkNotfall = null;
	public ?string $pkNotfallAw = null;
	public ?string $skServer = null;
	public ?string $skServerAw = null;
	public ?string $ortAw = null;
	public int $gen = 1;
	public int $genAw = 1;
	/** @var array<string, mixed> */
	public array $einstellungen = [];
	/** @var array<string, mixed> */
	public array $fristen = [];
	public int $createdAt = 0;
	public int $updatedAt = 0;

	/** @param array<string, mixed> $z */
	public static function ausZeile(array $z): self {
		$k = new self();
		$k->id = Zeile::int($z, 'id');
		$k->token = Zeile::str($z, 'token');
		$k->name = Zeile::str($z, 'name');
		$k->art = Zeile::str($z, 'art') === self::ART_CRA ? self::ART_CRA : self::ART_HINWEIS;
		$k->profil = Zeile::str($z, 'profil');
		$k->status = Zeile::str($z, 'status');
		$k->schluesselOrt = Zeile::str($z, 'schluessel_ort');
		$k->pkKanal = Zeile::str($z, 'pk_kanal');
		$k->pkAusweich = Zeile::strN($z, 'pk_ausweich');
		$k->pkNotfall = Zeile::strN($z, 'pk_notfall');
		$k->pkNotfallAw = Zeile::strN($z, 'pk_notfall_aw');
		$k->skServer = Zeile::strN($z, 'sk_server');
		$k->skServerAw = Zeile::strN($z, 'sk_server_aw');
		$k->ortAw = Zeile::strN($z, 'ort_aw');
		$k->gen = Zeile::int($z, 'gen');
		$k->genAw = Zeile::int($z, 'gen_aw');
		$k->einstellungen = Json::objekt(Zeile::strN($z, 'einstellungen'));
		$k->fristen = Json::objekt(Zeile::strN($z, 'fristen'));
		$k->createdAt = Zeile::int($z, 'created_at');
		$k->updatedAt = Zeile::int($z, 'updated_at');
		return $k;
	}

	/** @return array<string, string|int|null> */
	public function alsZeile(): array {
		return [
			'token' => $this->token,
			'name' => $this->name,
			'art' => $this->art,
			'profil' => $this->profil,
			'status' => $this->status,
			'schluessel_ort' => $this->schluesselOrt,
			'pk_kanal' => $this->pkKanal,
			'pk_ausweich' => $this->pkAusweich,
			'pk_notfall' => $this->pkNotfall,
			'pk_notfall_aw' => $this->pkNotfallAw,
			'sk_server' => $this->skServer,
			'sk_server_aw' => $this->skServerAw,
			'ort_aw' => $this->ortAw,
			'gen' => $this->gen,
			'gen_aw' => $this->genAw,
			'einstellungen' => Json::text($this->einstellungen),
			'fristen' => Json::text($this->fristen),
			'created_at' => $this->createdAt,
			'updated_at' => $this->updatedAt,
		];
	}

	public function istCra(): bool {
		return $this->art === self::ART_CRA;
	}

	/** Öffentlicher Schlüssel und Generation für einen Zweck (kanal|ausweich). */
	public function pk(string $zweck): ?string {
		return $zweck === 'ausweich' ? $this->pkAusweich : $this->pkKanal;
	}

	public function genFuer(string $zweck): int {
		return $zweck === 'ausweich' ? $this->genAw : $this->gen;
	}

	public function ortFuer(string $zweck): string {
		return $zweck === 'ausweich' ? ($this->ortAw ?? self::ORT_SERVER) : $this->schluesselOrt;
	}

	public function einstellung(string $name, mixed $standard = null): mixed {
		return array_key_exists($name, $this->einstellungen) ? $this->einstellungen[$name] : $standard;
	}

	public function einstellungBool(string $name, bool $standard): bool {
		/** @var mixed $v */
		$v = $this->einstellung($name, $standard);
		return is_bool($v) ? $v : $standard;
	}

	public function einstellungInt(string $name, int $standard): int {
		/** @var mixed $v */
		$v = $this->einstellung($name, $standard);
		return is_int($v) ? $v : $standard;
	}

	/** @return list<string> */
	public function einstellungListe(string $name): array {
		$v = $this->einstellung($name, []);
		if (!is_array($v)) {
			return [];
		}
		$aus = [];
		/** @var mixed $e */
		foreach ($v as $e) {
			if (is_string($e) && $e !== '') {
				$aus[] = $e;
			}
		}
		return $aus;
	}

	/** @return list<array<string, mixed>> Liste von Objekten (z. B. cra_produkte); anderes wird übersprungen */
	public function einstellungListeObjekte(string $name): array {
		$v = $this->einstellung($name, []);
		if (!is_array($v)) {
			return [];
		}
		$aus = [];
		/** @var mixed $e */
		foreach ($v as $e) {
			if (is_array($e)) {
				/** @var array<string, mixed> $e */
				$aus[] = $e;
			}
		}
		return $aus;
	}

	/** Mehrsprachiger Text: ['de' => '…', 'en' => '…'] → Text der Sprache oder Englisch/erster. */
	public function text(string $name, string $sprache): string {
		$v = $this->einstellung('texte', []);
		if (!is_array($v) || !isset($v[$name]) || !is_array($v[$name])) {
			return '';
		}
		$t = $v[$name];
		$basis = explode('_', $sprache)[0];
		foreach ([$sprache, $basis, 'en', 'de'] as $s) {
			if (isset($t[$s]) && is_string($t[$s]) && trim($t[$s]) !== '') {
				return $t[$s];
			}
		}
		/** @var mixed $wert */
		foreach ($t as $wert) {
			if (is_string($wert) && trim($wert) !== '') {
				return $wert;
			}
		}
		return '';
	}
}
