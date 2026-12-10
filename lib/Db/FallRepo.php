<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Fälle samt Schlüssel-Hüllen, Einträgen, Anhängen, Ausschlüssen und Freigaben.
 * Fälle für Nutzer gibt es nur über sichtbar()/sichtbarerFall(): Die Berechtigung steht dort schon im WHERE.
 *
 * @psalm-api
 */
class FallRepo {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function transaktion(callable $f): mixed {
		$this->db->beginTransaction();
		try {
			/** @var mixed $e */
			$e = $f();
			$this->db->commit();
			return $e;
		} catch (\Throwable $t) {
			$this->db->rollBack();
			throw $t;
		}
	}

	/** Nur für Dienste, die die Berechtigung schon geprüft haben (Melder-Seite, Hintergrundjobs). */
	public function finde(int $id): ?Fall {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_fall')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$z = Zeile::eine($qb->executeQuery());
		return $z === null ? null : Fall::ausZeile($z);
	}

	public function findeNummer(string $nummer): ?Fall {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_fall')->where($qb->expr()->eq('nummer', $qb->createNamedParameter($nummer)));
		$z = Zeile::eine($qb->executeQuery());
		return $z === null || Zeile::str($z, 'nummer') !== $nummer ? null : Fall::ausZeile($z);
	}

	public function nummerFrei(string $nummer): bool {
		return $this->findeNummer($nummer) === null;
	}

	/**
	 * Fälle, die ein Nutzer sehen darf – Berechtigung im WHERE:
	 *  (Kanal in $normal UND kein Ausweich-Fall) ODER (Kanal in $ausweich UND Ausweich-Fall) ODER freigegeben (bis >= heute),
	 *  und nie, wenn der Nutzer vom Fall ausgeschlossen ist.
	 *
	 * @param list<int> $normal Kanäle, in denen der Nutzer heute Bearbeiter/Vertretung/Prüfer ist
	 * @param list<int> $ausweich Kanäle, in denen der Nutzer Ausweichstelle ist
	 * @return list<Fall>
	 */
	public function sichtbar(string $userId, array $normal, array $ausweich, string $heute, ?int $nurFall = null): array {
		$qb = $this->db->getQueryBuilder();
		$oder = [];
		if ($normal !== []) {
			$oder[] = $qb->expr()->andX(
				$qb->expr()->in('f.kanal_id', $qb->createNamedParameter($normal, IQueryBuilder::PARAM_INT_ARRAY)),
				$qb->expr()->eq('f.ausweich', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)),
			);
		}
		if ($ausweich !== []) {
			$oder[] = $qb->expr()->andX(
				$qb->expr()->in('f.kanal_id', $qb->createNamedParameter($ausweich, IQueryBuilder::PARAM_INT_ARRAY)),
				$qb->expr()->eq('f.ausweich', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)),
			);
		}
		$fg = $this->db->getQueryBuilder();
		$fg->select('fg.fall_id')->from('ms_freigabe', 'fg')
			->where($fg->expr()->eq('fg.user_id', $qb->createNamedParameter($userId)))
			->andWhere($fg->expr()->gte('fg.bis', $qb->createNamedParameter($heute)));
		$oder[] = $qb->expr()->in('f.id', $qb->createFunction($fg->getSQL()));

		$aus = $this->db->getQueryBuilder();
		$aus->select('a.fall_id')->from('ms_ausschluss', 'a')
			->where($aus->expr()->eq('a.user_id', $qb->createNamedParameter($userId)));

		$qb->select('f.*')->from('ms_fall', 'f')
			->where($qb->expr()->orX(...$oder))
			->andWhere($qb->expr()->notIn('f.id', $qb->createFunction($aus->getSQL())))
			->orderBy('f.id', 'DESC');
		if ($nurFall !== null) {
			$qb->andWhere($qb->expr()->eq('f.id', $qb->createNamedParameter($nurFall, IQueryBuilder::PARAM_INT)));
		}
		return array_map(fn (array $z) => Fall::ausZeile($z), Zeile::alle($qb->executeQuery()));
	}

	/** @return list<Fall> alle Fälle eines Kanals (Hintergrundjobs, Schlüsselwechsel – Rechte vorher geprüft) */
	public function vonKanal(int $kanalId, ?bool $ausweich = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_fall')->where($qb->expr()->eq('kanal_id', $qb->createNamedParameter($kanalId, IQueryBuilder::PARAM_INT)));
		if ($ausweich !== null) {
			$qb->andWhere($qb->expr()->eq('ausweich', $qb->createNamedParameter($ausweich ? 1 : 0, IQueryBuilder::PARAM_INT)));
		}
		$qb->orderBy('id');
		return array_map(fn (array $z) => Fall::ausZeile($z), Zeile::alle($qb->executeQuery()));
	}

	/** @return list<Fall> */
	public function alle(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_fall')->orderBy('id');
		return array_map(fn (array $z) => Fall::ausZeile($z), Zeile::alle($qb->executeQuery()));
	}

	/** @return list<Fall> Fälle mit Löschdatum bis einschließlich $tag */
	public function loeschfaellig(string $tag): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_fall')
			->where($qb->expr()->isNotNull('loeschen_ab'))
			->andWhere($qb->expr()->lte('loeschen_ab', $qb->createNamedParameter($tag)))
			->orderBy('id');
		return array_map(fn (array $z) => Fall::ausZeile($z), Zeile::alle($qb->executeQuery()));
	}

	public function anlegen(Fall $f): Fall {
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ms_fall');
		foreach ($f->alsZeile() as $feld => $wert) {
			$qb->setValue($feld, $qb->createNamedParameter($wert, is_int($wert) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
		}
		$qb->executeStatement();
		$f->id = $qb->getLastInsertId();
		return $f;
	}

	public function speichern(Fall $f): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ms_fall');
		foreach ($f->alsZeile() as $feld => $wert) {
			$qb->set($feld, $qb->createNamedParameter($wert, is_int($wert) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
		}
		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($f->id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Fehlversuch im Postfach zählen – atomar und nur in den zwei Feldern (Prüfung 2 Nr. 37). Ein Zurückschreiben der
	 * ganzen, vorher gelesenen Zeile überschrieb sonst eine gleichzeitige Änderung des Bearbeiters, und zwei
	 * gleichzeitige Versuche zählten nur einmal.
	 */
	public function fehlversuch(int $fallId, int $jetzt, int $grenze, int $sperre): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ms_fall')
			->set('fehlversuche', $qb->createFunction('fehlversuche + 1'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('gesperrt_bis', $qb->createNamedParameter($jetzt, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->update('ms_fall')
			->set('fehlversuche', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->set('gesperrt_bis', $qb->createNamedParameter($jetzt + $sperre, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gte('fehlversuche', $qb->createNamedParameter($grenze, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('gesperrt_bis', $qb->createNamedParameter($jetzt, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/** Nach erfolgreicher Anmeldung: nur den Zähler zurücksetzen (nicht die ganze Zeile schreiben). */
	public function fehlversucheZuruecksetzen(int $fallId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ms_fall')
			->set('fehlversuche', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('fehlversuche', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Gelöschtes Konto (Prüfung 2 Nr. 34): Freigaben weg und Zuständigkeit leeren. Sonst sähe ein neues Konto mit
	 * derselben ID die freigegebenen Fälle. Ausschlüsse bleiben (sie schränken nur ein).
	 */
	public function nutzerEntfernen(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_freigabe')->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->update('ms_fall')
			->set('zustaendig', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->where($qb->expr()->eq('zustaendig', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}

	/** Löscht einen Fall mit allen Zeilen (Dateien löscht der Aufrufer). */
	public function loeschen(int $fallId): void {
		foreach (['ms_fall_schl', 'ms_eintrag', 'ms_anhang', 'ms_ausschluss', 'ms_freigabe', 'ms_postfach_sitz'] as $tabelle) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($tabelle)->where($qb->expr()->eq('fall_id', $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT)));
			$qb->executeStatement();
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_fall')->where($qb->expr()->eq('id', $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	// ---- Schlüssel-Hüllen eines Falls ----

	public function huelleAnlegen(int $fallId, string $art, int $gen, string $empfTyp, string $empfId, string $huelle): int {
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ms_fall_schl')->values([
			'fall_id' => $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT),
			'art' => $qb->createNamedParameter($art),
			'gen' => $qb->createNamedParameter($gen, IQueryBuilder::PARAM_INT),
			'empf_typ' => $qb->createNamedParameter($empfTyp),
			'empf_id' => $qb->createNamedParameter($empfId),
			'huelle' => $qb->createNamedParameter($huelle),
		]);
		$qb->executeStatement();
		return $qb->getLastInsertId();
	}

	/** @return list<array{id: int, fall_id: int, art: string, gen: int, empf_typ: string, empf_id: string, huelle: string}> */
	public function huellen(int $fallId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_fall_schl')->where($qb->expr()->eq('fall_id', $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT)))->orderBy('id');
		return array_map(fn (array $z) => self::huelleZeile($z), Zeile::alle($qb->executeQuery()));
	}

	/**
	 * Alle Hüllen eines Kanals für einen Empfängertyp (für Schlüsselwechsel/Umstellung).
	 *
	 * @return list<array{id: int, fall_id: int, art: string, gen: int, empf_typ: string, empf_id: string, huelle: string}>
	 */
	public function huellenVonKanal(int $kanalId, string $empfTyp, bool $ausweich): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('s.*')->from('ms_fall_schl', 's')
			->innerJoin('s', 'ms_fall', 'f', $qb->expr()->eq('s.fall_id', 'f.id'))
			->where($qb->expr()->eq('f.kanal_id', $qb->createNamedParameter($kanalId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('f.ausweich', $qb->createNamedParameter($ausweich ? 1 : 0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('s.empf_typ', $qb->createNamedParameter($empfTyp)))
			->orderBy('s.id');
		return array_map(fn (array $z) => self::huelleZeile($z), Zeile::alle($qb->executeQuery()));
	}

	public function huelleErsetzen(int $id, string $huelle, int $gen): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ms_fall_schl')
			->set('huelle', $qb->createNamedParameter($huelle))
			->set('gen', $qb->createNamedParameter($gen, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * @param array<string, mixed> $z
	 * @return array{id: int, fall_id: int, art: string, gen: int, empf_typ: string, empf_id: string, huelle: string}
	 */
	private static function huelleZeile(array $z): array {
		return [
			'id' => Zeile::int($z, 'id'),
			'fall_id' => Zeile::int($z, 'fall_id'),
			'art' => Zeile::str($z, 'art'),
			'gen' => Zeile::int($z, 'gen'),
			'empf_typ' => Zeile::str($z, 'empf_typ'),
			'empf_id' => Zeile::str($z, 'empf_id'),
			'huelle' => Zeile::str($z, 'huelle'),
		];
	}

	// ---- Einträge ----

	public function eintragAnlegen(int $fallId, string $typ, ?string $autor, string $schlArt, int $gen, string $inhalt, string $tag, int $zeit): int {
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ms_eintrag')->values([
			'fall_id' => $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT),
			'typ' => $qb->createNamedParameter($typ),
			'autor' => $qb->createNamedParameter($autor),
			'schl_art' => $qb->createNamedParameter($schlArt),
			'gen' => $qb->createNamedParameter($gen, IQueryBuilder::PARAM_INT),
			'inhalt' => $qb->createNamedParameter($inhalt),
			'tag' => $qb->createNamedParameter($tag),
			'created_at' => $qb->createNamedParameter($zeit, IQueryBuilder::PARAM_INT),
		]);
		$qb->executeStatement();
		return $qb->getLastInsertId();
	}

	/**
	 * @param list<string>|null $typen nur diese Typen
	 * @return list<array{id: int, typ: string, autor: ?string, schl_art: string, gen: int, inhalt: string, tag: string, zeit: int}>
	 */
	public function eintraege(int $fallId, ?array $typen = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_eintrag')->where($qb->expr()->eq('fall_id', $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT)));
		if ($typen !== null) {
			$qb->andWhere($qb->expr()->in('typ', $qb->createNamedParameter($typen, IQueryBuilder::PARAM_STR_ARRAY)));
		}
		$qb->orderBy('id');
		return array_map(fn (array $z) => [
			'id' => Zeile::int($z, 'id'),
			'typ' => Zeile::str($z, 'typ'),
			'autor' => Zeile::strN($z, 'autor'),
			'schl_art' => Zeile::str($z, 'schl_art'),
			'gen' => Zeile::int($z, 'gen'),
			'inhalt' => Zeile::str($z, 'inhalt'),
			'tag' => Zeile::str($z, 'tag'),
			'zeit' => Zeile::int($z, 'created_at'),
		], Zeile::alle($qb->executeQuery()));
	}

	public function eintragLoeschen(int $fallId, int $eintragId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_eintrag')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($eintragId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('fall_id', $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement() > 0;
	}

	// ---- Anhänge ----

	public function anhangAnlegen(int $fallId, ?int $eintragId, string $schlArt, int $gen, int $groesse, string $meta): int {
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ms_anhang')->values([
			'fall_id' => $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT),
			'eintrag_id' => $qb->createNamedParameter($eintragId, $eintragId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
			'schl_art' => $qb->createNamedParameter($schlArt),
			'gen' => $qb->createNamedParameter($gen, IQueryBuilder::PARAM_INT),
			'teile' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
			'groesse' => $qb->createNamedParameter($groesse, IQueryBuilder::PARAM_INT),
			'meta' => $qb->createNamedParameter($meta),
			'pfad' => $qb->createNamedParameter(''),
		]);
		$qb->executeStatement();
		return $qb->getLastInsertId();
	}

	public function anhangPfad(int $id, string $pfad): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ms_anhang')->set('pfad', $qb->createNamedParameter($pfad))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/** @return list<array{id: int, eintrag_id: ?int, schl_art: string, gen: int, groesse: int, meta: string, pfad: string}> */
	public function anhaenge(int $fallId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_anhang')->where($qb->expr()->eq('fall_id', $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT)))->orderBy('id');
		return array_map(fn (array $z) => [
			'id' => Zeile::int($z, 'id'),
			'eintrag_id' => Zeile::strN($z, 'eintrag_id') === null ? null : Zeile::int($z, 'eintrag_id'),
			'schl_art' => Zeile::str($z, 'schl_art'),
			'gen' => Zeile::int($z, 'gen'),
			'groesse' => Zeile::int($z, 'groesse'),
			'meta' => Zeile::str($z, 'meta'),
			'pfad' => Zeile::str($z, 'pfad'),
		], Zeile::alle($qb->executeQuery()));
	}

	public function anhangLoeschen(int $fallId, int $anhangId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_anhang')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($anhangId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('fall_id', $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement() > 0;
	}

	// ---- Ausschluss und Freigabe ----

	public function ausschliessen(int $fallId, string $userId, string $grundArt, string $von, int $zeit): void {
		if ($this->ausgeschlossen($fallId, $userId)) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ms_ausschluss')->values([
			'fall_id' => $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT),
			'user_id' => $qb->createNamedParameter($userId),
			'grund_art' => $qb->createNamedParameter($grundArt),
			'von' => $qb->createNamedParameter($von),
			'created_at' => $qb->createNamedParameter($zeit, IQueryBuilder::PARAM_INT),
		]);
		$qb->executeStatement();
	}

	/** Ausschluss durch andere aufheben (nie einen Selbst-Ausschluss). @return bool ob es ihn gab */
	public function ausschlussAufheben(int $fallId, string $userId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_ausschluss')
			->where($qb->expr()->eq('fall_id', $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('grund_art', $qb->createNamedParameter('durch_andere')));
		return $qb->executeStatement() > 0;
	}

	public function ausgeschlossen(int $fallId, string $userId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('ms_ausschluss')
			->where($qb->expr()->eq('fall_id', $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		return Zeile::eine($qb->executeQuery()) !== null;
	}

	/** @return list<array{user_id: string, grund_art: string, von: string, seit: int}> */
	public function ausschluesse(int $fallId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_ausschluss')->where($qb->expr()->eq('fall_id', $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT)));
		return array_map(fn (array $z) => [
			'user_id' => Zeile::str($z, 'user_id'),
			'grund_art' => Zeile::str($z, 'grund_art'),
			'von' => Zeile::str($z, 'von'),
			'seit' => Zeile::int($z, 'created_at'),
		], Zeile::alle($qb->executeQuery()));
	}

	public function freigeben(int $fallId, string $userId, string $bis, string $von, ?string $huelle, int $zeit): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_freigabe')
			->where($qb->expr()->eq('fall_id', $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ms_freigabe')->values([
			'fall_id' => $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT),
			'user_id' => $qb->createNamedParameter($userId),
			'bis' => $qb->createNamedParameter($bis),
			'von' => $qb->createNamedParameter($von),
			'huelle' => $qb->createNamedParameter($huelle),
			'created_at' => $qb->createNamedParameter($zeit, IQueryBuilder::PARAM_INT),
		]);
		$qb->executeStatement();
	}

	public function freigabeEntfernen(int $fallId, string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_freigabe')
			->where($qb->expr()->eq('fall_id', $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}

	/** @return array{bis: string, huelle: ?string}|null gültige Freigabe des Nutzers für den Fall */
	public function freigabe(int $fallId, string $userId, string $heute): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_freigabe')
			->where($qb->expr()->eq('fall_id', $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->gte('bis', $qb->createNamedParameter($heute)));
		$z = Zeile::eine($qb->executeQuery());
		return $z === null || Zeile::str($z, 'user_id') !== $userId ? null : ['bis' => Zeile::str($z, 'bis'), 'huelle' => Zeile::strN($z, 'huelle')];
	}

	/** @return list<array{user_id: string, bis: string, von: string}> */
	public function freigaben(int $fallId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_freigabe')->where($qb->expr()->eq('fall_id', $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT)));
		return array_map(fn (array $z) => [
			'user_id' => Zeile::str($z, 'user_id'),
			'bis' => Zeile::str($z, 'bis'),
			'von' => Zeile::str($z, 'von'),
		], Zeile::alle($qb->executeQuery()));
	}

	public function freigabenAufraeumen(string $heute): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ms_freigabe')->where($qb->expr()->lt('bis', $qb->createNamedParameter($heute)));
		return $qb->executeStatement();
	}

	/**
	 * Zähler für die Gratis-Anzeige „offen / abgeschlossen“ je Kanal.
	 *
	 * @return array{offen: int, abgeschlossen: int}
	 */
	public function zaehler(int $kanalId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('status')->selectAlias($qb->func()->count('*'), 'n')->from('ms_fall')
			->where($qb->expr()->eq('kanal_id', $qb->createNamedParameter($kanalId, IQueryBuilder::PARAM_INT)))
			->groupBy('status');
		$aus = ['offen' => 0, 'abgeschlossen' => 0];
		foreach (Zeile::alle($qb->executeQuery()) as $z) {
			if (Zeile::str($z, 'status') === Fall::ABGESCHLOSSEN) {
				$aus['abgeschlossen'] += Zeile::int($z, 'n');
			} else {
				$aus['offen'] += Zeile::int($z, 'n');
			}
		}
		return $aus;
	}
}
