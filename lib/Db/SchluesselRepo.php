<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Schlüssel der Bearbeiter (ms_nutzer_schl) und für sie versiegelte Kanalschlüssel (ms_kanal_schl).
 * Der Server sieht hier nur öffentliche Schlüssel und Chiffrate; das Meldestellen-Passwort verlässt den Browser nie.
 *
 * @psalm-api
 */
class SchluesselRepo {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	/** @return array{user_id: string, pk: string, sk_verschl: string, salz: string, kdf: string, sk_wiederherst: string, pruefwert: string, created_at: int, rotiert_at: int}|null */
	public function nutzer(string $userId): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_nutzer_schl')->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$z = Zeile::eine($qb->executeQuery());
		if ($z === null || Zeile::str($z, 'user_id') !== $userId) {
			return null;
		}
		return [
			'user_id' => Zeile::str($z, 'user_id'),
			'pk' => Zeile::str($z, 'pk'),
			'sk_verschl' => Zeile::str($z, 'sk_verschl'),
			'salz' => Zeile::str($z, 'salz'),
			'kdf' => Zeile::str($z, 'kdf'),
			'sk_wiederherst' => Zeile::str($z, 'sk_wiederherst'),
			'pruefwert' => Zeile::str($z, 'pruefwert'),
			'created_at' => Zeile::int($z, 'created_at'),
			'rotiert_at' => Zeile::int($z, 'rotiert_at'),
		];
	}

	public function nutzerSpeichern(string $userId, string $pk, string $skVerschl, string $salz, string $kdf, string $skWiederherst, string $pruefwert, int $zeit): void {
		$this->nutzerLoeschen($userId);
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ms_nutzer_schl')->values([
			'user_id' => $qb->createNamedParameter($userId),
			'pk' => $qb->createNamedParameter($pk),
			'sk_verschl' => $qb->createNamedParameter($skVerschl),
			'salz' => $qb->createNamedParameter($salz),
			'kdf' => $qb->createNamedParameter($kdf),
			'sk_wiederherst' => $qb->createNamedParameter($skWiederherst),
			'pruefwert' => $qb->createNamedParameter($pruefwert),
			'created_at' => $qb->createNamedParameter($zeit, IQueryBuilder::PARAM_INT),
			'rotiert_at' => $qb->createNamedParameter($zeit, IQueryBuilder::PARAM_INT),
		]);
		$qb->executeStatement();
	}

	/** Passwort oder Wiederherstellungscode geändert: nur die Hüllen des privaten Schlüssels, pk bleibt. */
	public function nutzerHuellen(string $userId, string $skVerschl, string $salz, string $kdf, ?string $skWiederherst, int $zeit): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ms_nutzer_schl')
			->set('sk_verschl', $qb->createNamedParameter($skVerschl))
			->set('salz', $qb->createNamedParameter($salz))
			->set('kdf', $qb->createNamedParameter($kdf))
			->set('rotiert_at', $qb->createNamedParameter($zeit, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		if ($skWiederherst !== null) {
			$qb->set('sk_wiederherst', $qb->createNamedParameter($skWiederherst));
		}
		$qb->executeStatement();
	}

	public function nutzerLoeschen(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_nutzer_schl')->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_kanal_schl')
			->where($qb->expr()->eq('empf_typ', $qb->createNamedParameter('nutzer')))
			->andWhere($qb->expr()->eq('empf_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}

	// ---- versiegelte Kanalschlüssel ----

	public function kanalHuelle(int $kanalId, string $zweck, int $gen, string $empfTyp, string $empfId): ?string {
		$qb = $this->db->getQueryBuilder();
		$qb->select('sk_huelle', 'empf_id')->from('ms_kanal_schl')
			->where($qb->expr()->eq('kanal_id', $qb->createNamedParameter($kanalId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('zweck', $qb->createNamedParameter($zweck)))
			->andWhere($qb->expr()->eq('gen', $qb->createNamedParameter($gen, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('empf_typ', $qb->createNamedParameter($empfTyp)))
			->andWhere($qb->expr()->eq('empf_id', $qb->createNamedParameter($empfId)));
		$z = Zeile::eine($qb->executeQuery());
		return $z === null || Zeile::str($z, 'empf_id') !== $empfId ? null : Zeile::str($z, 'sk_huelle');
	}

	public function kanalHuelleSetzen(int $kanalId, string $zweck, int $gen, string $empfTyp, string $empfId, string $huelle): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_kanal_schl')
			->where($qb->expr()->eq('kanal_id', $qb->createNamedParameter($kanalId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('zweck', $qb->createNamedParameter($zweck)))
			->andWhere($qb->expr()->eq('gen', $qb->createNamedParameter($gen, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('empf_typ', $qb->createNamedParameter($empfTyp)))
			->andWhere($qb->expr()->eq('empf_id', $qb->createNamedParameter($empfId)));
		$qb->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ms_kanal_schl')->values([
			'kanal_id' => $qb->createNamedParameter($kanalId, IQueryBuilder::PARAM_INT),
			'zweck' => $qb->createNamedParameter($zweck),
			'gen' => $qb->createNamedParameter($gen, IQueryBuilder::PARAM_INT),
			'empf_typ' => $qb->createNamedParameter($empfTyp),
			'empf_id' => $qb->createNamedParameter($empfId),
			'sk_huelle' => $qb->createNamedParameter($huelle),
		]);
		$qb->executeStatement();
	}

	/** Alle Hüllen eines Zwecks außer der Generation $behalten löschen (nach Schlüsselwechsel). */
	public function kanalHuellenAlteLoeschen(int $kanalId, string $zweck, int $behalten): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_kanal_schl')
			->where($qb->expr()->eq('kanal_id', $qb->createNamedParameter($kanalId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('zweck', $qb->createNamedParameter($zweck)))
			->andWhere($qb->expr()->neq('gen', $qb->createNamedParameter($behalten, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function kanalHuellenVonNutzerLoeschen(int $kanalId, string $userId, ?string $zweck = null): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_kanal_schl')
			->where($qb->expr()->eq('kanal_id', $qb->createNamedParameter($kanalId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('empf_typ', $qb->createNamedParameter('nutzer')))
			->andWhere($qb->expr()->eq('empf_id', $qb->createNamedParameter($userId)));
		if ($zweck !== null) {
			$qb->andWhere($qb->expr()->eq('zweck', $qb->createNamedParameter($zweck)));
		}
		$qb->executeStatement();
	}

	/** @return list<string> Nutzer mit Hülle für Zweck und Generation */
	public function kanalEmpfaenger(int $kanalId, string $zweck, int $gen): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('empf_id')->from('ms_kanal_schl')
			->where($qb->expr()->eq('kanal_id', $qb->createNamedParameter($kanalId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('zweck', $qb->createNamedParameter($zweck)))
			->andWhere($qb->expr()->eq('gen', $qb->createNamedParameter($gen, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('empf_typ', $qb->createNamedParameter('nutzer')));
		return array_map(fn (array $z) => Zeile::str($z, 'empf_id'), Zeile::alle($qb->executeQuery()));
	}
}
