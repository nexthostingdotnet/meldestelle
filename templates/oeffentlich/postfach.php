<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/** @var array<string, mixed> $_ */
/** @var \OCP\IL10N $l */
$l = $_['l'];
$texte = [
	'falsch' => $l->t('Case number or code is not correct. After several wrong attempts the mailbox is locked for 15 minutes.'),
	'drossel' => $l->t('Too many attempts. Please try again later.'),
	'abgelaufen' => $l->t('Your session has expired. Please sign in again.'),
];
print_unescaped($this->inc('oeffentlich/_kopf', ['titel' => $l->t('My mailbox')]));
?>
<h1><?php p($l->t('My mailbox')); ?></h1>
<?php if (isset($_['fehler']) && is_string($_['fehler'])): ?>
	<div class="ms-meldung ms-meldung--fehler" role="alert"><?php p($texte[$_['fehler']] ?? $texte['falsch']); ?></div>
<?php endif; ?>
<?php if (($_['hinweis'] ?? null) === 'abgemeldet'): ?>
	<div class="ms-meldung" role="status"><?php p($l->t('You have been signed out.')); ?></div>
<?php endif; ?>
<p><?php p($l->t('Enter the case number and code you received when you submitted your report.')); ?></p>
<form class="ms-formular" method="post" action="<?php p($_['postfach']); ?>?sprache=<?php p($_['sprache']); ?>" autocomplete="off">
	<div class="ms-feld">
		<label for="ms-nummer"><?php p($l->t('Case number')); ?></label>
		<input id="ms-nummer" class="ms-code" type="text" name="nummer" required maxlength="20" placeholder="MS-XXXX-XXXX" autocapitalize="characters" spellcheck="false">
	</div>
	<div class="ms-feld">
		<label for="ms-code"><?php p($l->t('Code')); ?></label>
		<!-- kein type="password": Passwortmanager sollen Nummer und Code nicht speichern (Spuren auf dem Gerät); Maske per CSS -->
		<input id="ms-code" class="ms-code ms-code--maske" type="text" name="code" required maxlength="40" autocomplete="off" autocapitalize="characters" autocorrect="off" spellcheck="false" data-lpignore="true" data-1p-ignore data-bwignore>
		<!-- ohne name: wird nicht mitgeschickt; wirkt per CSS, also auch ohne JavaScript -->
		<label class="ms-wahlfeld"><input type="checkbox" id="ms-code-zeigen" aria-controls="ms-code"> <?php p($l->t('Show code')); ?></label>
	</div>
	<div class="ms-aktionen">
		<button type="submit" class="ms-knopf ms-knopf--haupt"><?php p($l->t('Open mailbox')); ?></button>
	</div>
</form>
<?php print_unescaped($this->inc('oeffentlich/_fuss')); ?>
