<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/** @var array<string, mixed> $_ */
/** @var \OCP\IL10N $l */
$l = $_['l'];
?>
<!DOCTYPE html>
<html lang="<?php p($_['sprache']); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<meta name="referrer" content="no-referrer">
	<meta name="color-scheme" content="light dark">
	<title><?php p($l->t('Page not available')); ?></title>
	<link rel="stylesheet" href="<?php p($_['css']); ?>">
</head>
<body>
<main id="inhalt" class="ms-inhalt">
	<h1><?php p($l->t('Page not available')); ?></h1>
	<p><?php p($l->t('This page does not exist or cannot be shown right now. Please check the address or try again later.')); ?></p>
</main>
</body>
</html>
