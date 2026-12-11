<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\AppInfo\Application;
use OCA\Meldestelle\Db\Fall;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Db\Zeile;
use OCA\Meldestelle\Lizenz\Anker;
use OCA\Meldestelle\Lizenz\Antwort;
use OCA\Meldestelle\Lizenz\Inhalte;
use OCA\Meldestelle\Lizenz\Lizenz;
use OCA\Meldestelle\Lizenz\LizenzFehler;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;

/**
 * Server-Leistungen des Zusatzbausteins „cra“ über das gemeinsame Lizenzpaket (SCHNITTSTELLE 3.13, 3.15):
 *
 *  1. Zeitstempel-Anker (Klasse Anker, Kette „cra“): Für ein Ereignis der Fristuhr (Beginn, Abhilfe verfügbar,
 *     Frühwarnung/Meldung/Abschlussbericht übermittelt) geht nur ein Hash an den Lizenzserver. Der Hash enthält ein
 *     Zufallssalz, das nur hier liegt; der Server erfährt weder Fallnummer noch Inhalt. Die signierte Quittung zeigt
 *     später, dass der Eintrag spätestens zu dieser Zeit so in der Meldestelle stand. Verankert wird einmal am Tag ein
 *     Tageskopf über alle Ereignisse des Tages; der Server sieht, an welchen Tagen es Ereignisse gab. Deshalb aus, bis ein Admin einschaltet
 *     (App-Einstellung cra_server = „an“, Schalter mit Erklärung in den Verwaltungseinstellungen, Prüfung CRA-7).
 *  2. Gepflegtes Fristprofil (Klasse Inhalte, Paket „cra_fristen“): holt der Lizenzjob mit den anderen Paketen; hier wird
 *     es nur gelesen. Ohne gültige Lieferung oder ohne „cra“ gilt das Profil der App.
 *
 * @psalm-api
 */
class CraServer {
	public const KETTE = 'cra';
	public const PAKET = 'cra_fristen';
	/** Benannte Ketten: je Tag genau ein Platz (SCHNITTSTELLE 3.13), daher ein Tageskopf mit dieser Nummer */
	public const SEQ = 0;
	/** Höchstens so viele Ereignisse in einem Tageskopf; der Rest kommt in den nächsten */
	public const MAX_KOPF = 500;
	public const EREIGNISSE = ['beginn', 'massnahme', 'fw', 'mel', 'ab'];

	public function __construct(
		private Lizenz $lizenz,
		private Anker $anker,
		private Inhalte $inhalte,
		private IAppConfig $appConfig,
		private IDBConnection $db,
		private ITimeFactory $zeit,
		private KanalRepo $kanaele,
		private ProtokollDienst $protokoll,
	) {
	}

	/** Anker nur nach ausdrücklichem Einschalten (Prüfung CRA-7: der Lizenzserver sieht Tag und Zahl der Ereignisse). */
	public function an(): bool {
		return $this->appConfig->getValueString(Application::APP_ID, 'cra_server', 'aus') === 'an';
	}

	/** Schalter für die Anker; jede Änderung steht im Protokoll jedes CRA-Kanals (Prüfung CRA-10). */
	public function schalten(bool $an, string $von): void {
		if ($an === $this->an()) {
			return;
		}
		$this->appConfig->setValueString(Application::APP_ID, 'cra_server', $an ? 'an' : 'aus');
		foreach ($this->kanaele->alle() as $k) {
			if ($k->istCra()) {
				$this->protokoll->schreiben($k->id, null, $von, 'cra_server', null, ['cra_server' => [!$an, $an]]);
			}
		}
	}

	/** Anker möglich: Zusatzbaustein „cra“, Schalter an und das Lizenzpaket kann verankern (Plus „anker“, Schlüssel, sodium). */
	public function moeglich(): bool {
		return $this->lizenz->hat('cra') && $this->an() && $this->anker->moeglich();
	}

	// ---------- gepflegtes Fristprofil ----------

	/**
	 * Gültiges gepflegtes Fristprofil (Format von lib/Profil/cra.json, mit stand und version der Lieferung) oder null.
	 * Inhalte prüft bei jedem Lesen Signatur, Bindung und Zeiten neu; zusätzlich gilt die strenge Schemaprüfung.
	 *
	 * @return array<string, mixed>|null
	 */
	public function profil(): ?array {
		if (!$this->lizenz->hat('cra')) {
			return null;
		}
		$inhalt = $this->inhalte->aktuell(self::PAKET);
		if ($inhalt === null || !CraProfil::paketGueltig($inhalt)) {
			return null;
		}
		$stand = $this->inhalte->stand(self::PAKET);
		return ['cra' => $inhalt['cra'], 'stand' => (string)$stand['stand'], 'version' => (string)$stand['version']];
	}

	// ---------- Zeitstempel-Anker ----------

	/**
	 * Ereignis vormerken: Salz und Hash werden sofort gespeichert (auch ohne Plus, dann bleibt es beim lokalen Eintrag).
	 * Die Quittung holt der CraJob im Hintergrund, damit die Oberfläche nicht auf den Lizenzserver wartet.
	 */
	public function verankern(Fall $f, string $ereignis, int $zeitpunkt): void {
		if (!in_array($ereignis, self::EREIGNISSE, true)) {
			return;
		}
		// Prüfung CRA-8: je Fall und Ereignis nur der letzte noch keinem Tageskopf zugeordnete Stand (Hin und Her bläht den
		// Kopf nicht auf); Zeilen eines festgelegten Kopfs bleiben, sonst passte ein Wiederholungsversuch nicht mehr.
		$d = $this->db->getQueryBuilder();
		$d->delete('ms_cra_anker')
			->where($d->expr()->eq('fall_id', $d->createNamedParameter($f->id, IQueryBuilder::PARAM_INT)))
			->andWhere($d->expr()->eq('ereignis', $d->createNamedParameter($ereignis)))
			->andWhere($d->expr()->isNull('tag'))
			->andWhere($d->expr()->isNull('beleg'));
		$d->executeStatement();
		$salz = bin2hex(random_bytes(16));
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ms_cra_anker')->values([
			'fall_id' => $qb->createNamedParameter($f->id, IQueryBuilder::PARAM_INT),
			'ereignis' => $qb->createNamedParameter($ereignis),
			'zeit' => $qb->createNamedParameter($zeitpunkt, IQueryBuilder::PARAM_INT),
			'salz' => $qb->createNamedParameter($salz),
			'hash' => $qb->createNamedParameter(self::hash($salz, $f->nummer, $ereignis, $zeitpunkt)),
			'beleg' => $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL),
			'created_at' => $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT),
		]);
		$qb->executeStatement();
	}

	/**
	 * Vom CraJob: einmal am Tag einen Tageskopf verankern (SCHNITTSTELLE 3.13: benannte Ketten haben je Tag genau einen
	 * Platz). Offene Ereignisse der letzten 7 Tage bekommen den heutigen Tag und ihre Stelle im Kopf; verankert wird
	 * SHA-256 über alle Ereignis-Hashes des Tages (Klasse kopf). Die Liste der Hashes steht mit der Quittung im Beleg
	 * jeder Zeile, damit ein Nachweis auch nach dem Löschen anderer Fälle nachrechenbar bleibt. Was nach dem Kopf des
	 * Tages dazukommt, geht in den Kopf des nächsten Tages. Ein Wiederholungsversuch schickt denselben Tag und dieselbe
	 * Liste (der Server liefert dann dieselbe Zeit). Liefert die Zahl neu verankerter Ereignisse.
	 */
	public function offeneVerankern(): int {
		if (!$this->moeglich()) {
			return 0;
		}
		$jetzt = $this->zeit->getTime();
		$heute = gmdate('Y-m-d', $jetzt);
		$tag = $this->offenerKopf(gmdate('Y-m-d', $jetzt - 8 * 86400));
		if ($tag === null) {
			if ($this->tagBelegt($heute)) {
				return 0;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->select('id')->from('ms_cra_anker')
				->where($qb->expr()->isNull('tag'))
				->andWhere($qb->expr()->isNull('beleg'))
				->andWhere($qb->expr()->gte('created_at', $qb->createNamedParameter($jetzt - 7 * 86400, IQueryBuilder::PARAM_INT)))
				->orderBy('id')
				->setMaxResults(self::MAX_KOPF);
			$ids = array_map(fn (array $z) => Zeile::int($z, 'id'), Zeile::alle($qb->executeQuery()));
			if ($ids === []) {
				return 0;
			}
			foreach ($ids as $stelle => $id) {
				$u = $this->db->getQueryBuilder();
				$u->update('ms_cra_anker')
					->set('tag', $u->createNamedParameter($heute))
					->set('seq', $u->createNamedParameter($stelle, IQueryBuilder::PARAM_INT))
					->where($u->expr()->eq('id', $u->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
				$u->executeStatement();
			}
			$tag = $heute;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('hash')->from('ms_cra_anker')
			->where($qb->expr()->eq('tag', $qb->createNamedParameter($tag)))
			->orderBy('seq')->addOrderBy('id');
		$hashes = array_map(fn (array $z) => Zeile::str($z, 'hash'), Zeile::alle($qb->executeQuery()));
		try {
			$umschlag = $this->anker->verankern(self::KETTE, $tag, self::SEQ, self::kopf($tag, $hashes));
		} catch (LizenzFehler) {
			// Netz, Grenze oder Ablehnung: beim nächsten Lauf noch einmal (der Server nimmt Tage bis heute − 8)
			return 0;
		}
		$beleg = json_encode(['umschlag' => $umschlag, 'hashes' => $hashes], JSON_UNESCAPED_SLASHES);
		if ($beleg === false) {
			return 0;
		}
		$u = $this->db->getQueryBuilder();
		$u->update('ms_cra_anker')->set('beleg', $u->createNamedParameter($beleg))
			->where($u->expr()->eq('tag', $u->createNamedParameter($tag)));
		$u->executeStatement();
		return count($hashes);
	}

	/** Ältester Tag mit festgelegtem, aber noch nicht quittiertem Kopf (nicht älter als $ab); null = keiner. */
	private function offenerKopf(string $ab): ?string {
		$qb = $this->db->getQueryBuilder();
		$qb->select('tag')->from('ms_cra_anker')
			->where($qb->expr()->isNotNull('tag'))
			->andWhere($qb->expr()->isNull('beleg'))
			->andWhere($qb->expr()->gte('tag', $qb->createNamedParameter($ab)))
			->orderBy('tag')
			->setMaxResults(1);
		$z = Zeile::alle($qb->executeQuery());
		return $z === [] ? null : Zeile::str($z[0], 'tag');
	}

	private function tagBelegt(string $tag): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('ms_cra_anker')
			->where($qb->expr()->eq('tag', $qb->createNamedParameter($tag)))
			->setMaxResults(1);
		return Zeile::alle($qb->executeQuery()) !== [];
	}

	/**
	 * Tageskopf: SHA-256 über Tag und alle Ereignis-Hashes in ihrer Reihenfolge.
	 *
	 * @param list<string> $hashes
	 */
	public static function kopf(string $tag, array $hashes): string {
		return hash('sha256', "meldestelle-cra-kopf-v1\n" . $tag . "\n" . implode("\n", $hashes));
	}

	/**
	 * Anker eines Falls mit geprüfter Quittung (Serverzeit) für Anzeige und Export. Geprüft wird, dass der Hash im Kopf
	 * steht und die Quittung für genau diesen Kopf gilt.
	 *
	 * @return list<array{ereignis: string, zeit: int, hash: string, salz: string, tag: ?string, seq: ?int, server_zeit: ?int, beleg: ?string}>
	 */
	public function anker(int $fallId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ms_cra_anker')
			->where($qb->expr()->eq('fall_id', $qb->createNamedParameter($fallId, IQueryBuilder::PARAM_INT)))
			->orderBy('id');
		$aus = [];
		foreach (Zeile::alle($qb->executeQuery()) as $z) {
			$beleg = Zeile::strN($z, 'beleg');
			$tag = Zeile::strN($z, 'tag');
			$hash = Zeile::str($z, 'hash');
			$serverZeit = $beleg !== null && $tag !== null ? $this->belegZeit($beleg, $tag, $hash) : null;
			$aus[] = [
				'ereignis' => Zeile::str($z, 'ereignis'),
				'zeit' => Zeile::int($z, 'zeit'),
				'hash' => $hash,
				'salz' => Zeile::str($z, 'salz'),
				'tag' => $tag,
				'seq' => Zeile::intN($z, 'seq'),
				'server_zeit' => $serverZeit,
				'beleg' => $serverZeit === null ? null : $beleg,
			];
		}
		return $aus;
	}

	/** Serverzeit eines Belegs {umschlag, hashes}, wenn $hash im Kopf steht und die Quittung gültig ist; sonst null. */
	public function belegZeit(string $beleg, string $tag, string $hash): ?int {
		/** @var mixed $b */
		$b = json_decode($beleg, true, 6);
		if (!is_array($b)) {
			return null;
		}
		/** @var mixed $hashes */
		$hashes = $b['hashes'] ?? null;
		/** @var mixed $umschlag */
		$umschlag = $b['umschlag'] ?? null;
		if (!is_array($hashes) || !array_is_list($hashes) || !in_array($hash, $hashes, true)) {
			return null;
		}
		foreach ($hashes as $h) {
			if (!is_string($h)) {
				return null;
			}
		}
		/** @var list<string> $hashes */
		$d = $this->anker->pruefen($umschlag, self::KETTE, $tag, self::SEQ, self::kopf($tag, $hashes));
		/** @var mixed $zeit */
		$zeit = $d['zeit'] ?? null;
		return is_string($zeit) ? Antwort::zeitLesen($zeit) : null;
	}

	/** Hash eines Ereignisses: Salz, Fallnummer, Ereignis und Zeitpunkt. Nur der Hash verlässt die Nextcloud. */
	public static function hash(string $salz, string $nummer, string $ereignis, int $zeitpunkt): string {
		return hash('sha256', "meldestelle-cra-v1\n" . $salz . "\n" . $nummer . "\n" . $ereignis . "\n" . $zeitpunkt);
	}
}
