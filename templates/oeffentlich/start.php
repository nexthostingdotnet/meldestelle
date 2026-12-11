<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/** @var array<string, mixed> $_ */
/** @var \OCP\IL10N $l */
$l = $_['l'];
/** @var \OCA\Meldestelle\Db\Kanal $kanal */
$kanal = $_['kanal'];
$begruessung = $kanal->text('begruessung', $_['sprache']);
print_unescaped($this->inc('oeffentlich/_kopf'));
?>
<?php if ($kanal->istCra()): ?>
<h1><?php p($l->t('Report a security vulnerability')); ?></h1>
<?php else: ?>
<h1><?php p($l->t('Report a concern')); ?></h1>
<?php endif; ?>
<?php if ($begruessung !== ''): ?>
	<p class="ms-vor ms-einleitung"><?php p($begruessung); ?></p>
<?php elseif ($kanal->istCra()): ?>
	<p class="ms-einleitung"><?php p($l->t('Here you can report security vulnerabilities in products of %s – encrypted and, if you wish, anonymously. You receive a case number and a code to follow up on your report.', [$_['organisation']])); ?></p>
	<?php if ($_['richtlinie'] !== ''): ?>
		<p><a href="<?php p($_['richtlinie']); ?>" rel="noopener noreferrer" target="_blank"><?php p($l->t('Read our vulnerability disclosure policy')); ?></a></p>
	<?php endif; ?>
<?php else: ?>
	<?php if ($kanal->einstellungBool('anonym', true)): ?>
		<p class="ms-einleitung"><?php p($l->t('Here you can report violations of the law or serious misconduct in %s – confidentially and, if you wish, anonymously.', [$_['organisation']])); ?></p>
	<?php else: ?>
		<p class="ms-einleitung"><?php p($l->t('Here you can report violations of the law or serious misconduct in %s – confidentially.', [$_['organisation']])); ?></p>
	<?php endif; ?>
<?php endif; ?>
<div class="ms-wahl">
	<a class="ms-karte" href="<?php p($_['formular']); ?>?sprache=<?php p($_['sprache']); ?>">
		<span class="ms-karte__titel"><?php p($l->t('Submit a new report')); ?></span>
		<span class="ms-karte__text"><?php p($l->t('You will receive a case number and a personal code. With them you can check for answers later.')); ?></span>
	</a>
	<a class="ms-karte" href="<?php p($_['postfach']); ?>?sprache=<?php p($_['sprache']); ?>">
		<span class="ms-karte__titel"><?php p($l->t('I already submitted a report')); ?></span>
		<span class="ms-karte__text"><?php p($l->t('Read answers and reply with your case number and code.')); ?></span>
	</a>
</div>
<p class="ms-klein"><?php p($l->t('Check value of this channel: %s', [$_['pruefwert']])); ?></p>
<?php print_unescaped($this->inc('oeffentlich/_fuss')); ?>
