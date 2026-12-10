<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

use OCA\Meldestelle\Db\Kanal;
use OCP\IL10N;

/**
 * Kategorien für das Meldeformular: eigene des Kanals (freie Texte) oder die des Länderprofils (Schlüssel,
 * übersetzt). Der Wert im Formular ist bei Profil-Kategorien der Schlüssel, bei eigenen der Text.
 *
 * @psalm-api
 */
class Kategorien {
	public function __construct(
		private ProfilDienst $profile,
	) {
	}

	/** @return list<array{wert: string, text: string}> */
	public function fuerKanal(Kanal $k, IL10N $l): array {
		$eigene = $k->einstellungListe('kategorien');
		if ($eigene !== []) {
			$aus = array_map(fn (string $t) => ['wert' => $t, 'text' => $t], $eigene);
			$aus[] = ['wert' => 'other', 'text' => $l->t('Other')];
			return $aus;
		}
		/** @var mixed $liste */
		$liste = $this->profile->profil($k->profil)['kategorien'] ?? [];
		$aus = [];
		/** @var mixed $schl */
		foreach (is_array($liste) ? $liste : [] as $schl) {
			if (is_string($schl)) {
				$aus[] = ['wert' => $schl, 'text' => self::text($schl, $l)];
			}
		}
		return $aus;
	}

	public static function text(string $schl, IL10N $l): string {
		return match ($schl) {
			'corruption' => $l->t('Corruption and bribery'),
			'fraud' => $l->t('Fraud and embezzlement'),
			'money_laundering' => $l->t('Money laundering and terrorist financing'),
			'competition' => $l->t('Competition and antitrust law'),
			'tax' => $l->t('Tax law'),
			'data_protection' => $l->t('Data protection and privacy'),
			'it_security' => $l->t('IT security'),
			'environment' => $l->t('Environmental protection'),
			'product_safety' => $l->t('Product safety'),
			'health_safety' => $l->t('Occupational health and safety'),
			'public_procurement' => $l->t('Public procurement'),
			'consumer_protection' => $l->t('Consumer protection'),
			'harassment' => $l->t('Harassment'),
			'discrimination' => $l->t('Discrimination'),
			'financial_services' => $l->t('Financial services'),
			'transport' => $l->t('Transport safety'),
			'food_safety' => $l->t('Food and feed safety'),
			'animal_welfare' => $l->t('Animal health and welfare'),
			'nuclear' => $l->t('Radiation protection and nuclear safety'),
			'public_health' => $l->t('Public health'),
			'eu_finance' => $l->t('Financial interests of the EU'),
			'internal_market' => $l->t('Internal market'),
			'ai' => $l->t('Artificial intelligence (AI Act)'),
			'other' => $l->t('Other'),
			default => $schl,
		};
	}
}
