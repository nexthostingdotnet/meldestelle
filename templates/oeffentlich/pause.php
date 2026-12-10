<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/** @var array<string, mixed> $_ */
/** @var \OCP\IL10N $l */
$l = $_['l'];
/** @var \OCA\Meldestelle\Db\Kanal $kanal */
$kanal = $_['kanal'];
print_unescaped($this->inc('oeffentlich/_kopf'));
?>
<h1><?php p($l->t('Reports are currently not accepted')); ?></h1>
<p><?php p($l->t('This reporting channel is paused. You can still check an earlier report, or use an external reporting channel.')); ?></p>
<?php print_unescaped($this->inc('oeffentlich/_fuss')); ?>
