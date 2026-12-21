<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/** @var array<string, mixed> $_ */
/** @var \OCP\IL10N $l */
$l = $_['l'];
/** @var \OCA\Meldestelle\Db\Kanal $kanal */
$kanal = $_['kanal'];
$namen = ['de' => 'Deutsch', 'en' => 'English', 'pl' => 'Polski', 'fr' => 'Français', 'it' => 'Italiano', 'es' => 'Español', 'nl' => 'Nederlands', 'da' => 'Dansk'];
// Geöffnetes Postfach: Die Adresse (/postfach/antwort) gibt es nur als POST, ein relativer Link endete auf einer Fehlerseite
$sprachZiel = isset($_['nachrichten']) ? (string)$_['postfach'] : '';
?>
<!DOCTYPE html>
<html lang="<?php p($_['sprache']); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow, noarchive">
	<meta name="referrer" content="no-referrer">
	<meta name="color-scheme" content="light dark">
	<title><?php p($_['titel'] ?? ($kanal->istCra() ? $l->t('Report a security vulnerability') : $l->t('Report a concern'))); ?> – <?php p($_['organisation']); ?></title>
	<link rel="stylesheet" href="<?php p($_['css']); ?>">
</head>
<body>
<a class="ms-skip" href="#inhalt"><?php p($l->t('Skip to content')); ?></a>
<header class="ms-kopf">
	<div class="ms-kopf__innen">
		<a class="ms-kopf__name" href="<?php p($_['start']); ?>?sprache=<?php p($_['sprache']); ?>"><?php p($_['organisation']); ?></a>
		<?php if (count($_['sprachen']) > 1): ?>
		<nav class="ms-sprachen" aria-label="<?php p($l->t('Language')); ?>">
			<ul>
			<?php foreach ($_['sprachen'] as $s): ?>
				<li><a href="<?php p($sprachZiel); ?>?sprache=<?php p($s); ?>" lang="<?php p($s); ?>" hreflang="<?php p($s); ?>"<?php if ($s === $_['sprache']): ?> aria-current="true"<?php endif; ?>><?php p($namen[$s] ?? $s); ?></a></li>
			<?php endforeach; ?>
			</ul>
		</nav>
		<?php endif; ?>
	</div>
</header>
<main id="inhalt" class="ms-inhalt" tabindex="-1">
<?php if (($_['angemeldet'] ?? false) === true): ?>
	<?php /* Prüfung 6 Nr. 132: angemeldete Mitarbeiter sind nicht anonym */ ?>
	<div class="ms-meldung ms-meldung--warnung ms-meldung--angemeldet" role="alert">
		<strong><?php p($l->t('You are signed in to Nextcloud in this browser.')); ?></strong>
		<?php p($l->t('Nextcloud records when your account is active, which can link your visit here to your account. For an anonymous report, use a private browser window or sign out first.')); ?>
	</div>
<?php endif; ?>
