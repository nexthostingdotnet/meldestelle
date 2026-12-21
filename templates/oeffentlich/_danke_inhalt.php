<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

use OCA\Meldestelle\Service\MelderSeite;

/** @var array<string, mixed> $_ */
/** @var \OCP\IL10N $l */
$l = $_['l'];
/** Satz übersetzen, HTML-sicher machen und den Wert als <span data-feld> einsetzen (JS füllt ihn nach dem Senden). */
$mitFeld = static function (string $satz, string $feld, string $wert): string {
	return str_replace('{{W}}', '<span data-feld="' . $feld . '">' . htmlspecialchars($wert, ENT_QUOTES) . '</span>', htmlspecialchars($satz, ENT_QUOTES));
};
?>
<section class="ms-danke" aria-labelledby="ms-danke-titel">
	<h1 id="ms-danke-titel" tabindex="-1"><?php p($l->t('Thank you – your report has been received')); ?></h1>
	<p><?php print_unescaped($mitFeld($l->t('Received on %s. This page is your confirmation of receipt.', ['{{W}}']), 'eingang', MelderSeite::datumText($l, (string)$_['eingang']))); ?></p>
	<div class="ms-zugang">
		<p class="ms-zugang__wichtig"><?php p($l->t('Write down your case number and code now. They are shown only once and cannot be restored.')); ?></p>
		<dl>
			<dt><?php p($l->t('Case number')); ?></dt>
			<dd class="ms-code" data-feld="nummer"><?php p((string)$_['nummer']); ?></dd>
			<dt><?php p($l->t('Your code')); ?></dt>
			<dd class="ms-code" data-feld="code"><?php p((string)$_['code']); ?></dd>
		</dl>
		<p class="ms-aktionen ms-nur-mit-js">
			<button type="button" class="ms-knopf" data-aktion="kopieren"><?php p($l->t('Copy')); ?></button>
			<button type="button" class="ms-knopf" data-aktion="speichern"><?php p($l->t('Save as text file')); ?></button>
		</p>
	</div>
	<p><?php print_unescaped($mitFeld($l->t('Check for answers with your case number and code. You should receive feedback by %s at the latest.', ['{{W}}']), 'rueckmeldung', MelderSeite::datumText($l, (string)$_['rueckmeldung']))); ?></p>
	<?php if (!empty($_['nicht_bereinigt']) || !empty($_['vorlage'])): ?>
		<p class="ms-meldung ms-meldung--warnung" id="ms-danke-nicht-bereinigt"<?php if (!empty($_['vorlage'])): ?> hidden<?php endif; ?>><?php p($l->t('Hidden data could not be removed from at least one attachment (for example PDF).')); ?></p>
	<?php endif; ?>
	<p><a class="ms-knopf ms-knopf--haupt" href="<?php p($_['postfach']); ?>?sprache=<?php p($_['sprache']); ?>"><?php p($l->t('Go to my mailbox')); ?></a></p>
	<p class="ms-klein"><?php p($l->t('Tip: close this browser tab when you are done.')); ?></p>
</section>
