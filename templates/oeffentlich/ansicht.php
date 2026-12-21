<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

use OCA\Meldestelle\Service\MelderSeite;

/** @var array<string, mixed> $_ */
/** @var \OCP\IL10N $l */
$l = $_['l'];
$status = [
	'neu' => $l->t('Received'),
	'pruefung' => $l->t('Being checked'),
	'bearbeitung' => $l->t('In progress'),
	'rueckfrage' => $l->t('Question for you'),
	'abgeschlossen' => $l->t('Closed'),
];
$hinweise = [
	'gesendet' => $l->t('Your message has been sent.'),
	'text' => $l->t('Please enter a message.'),
	'drossel' => $l->t('Too many messages. Please try again later.'),
	'plus' => $l->t('Replies are currently not possible in this channel.'),
	'anhang_tag' => $l->t('This reporting channel cannot take more attachments today. Send your message without attachments or try again tomorrow.'),
	'anhang' => $l->t('An attachment could not be read.'),
	'anhang_typ' => $l->t('This file type is not accepted.'),
	'anhang_anzahl' => $l->t('Too many attachments.'),
	'anhang_groesse' => $l->t('An attachment is too large.'),
	'anhang_summe' => $l->t('The attachments are too large in total.'),
	'kein_dialog' => $l->t('Replies are currently not possible in this channel.'),
];
$protokollOffen = false;
foreach ($_['nachrichten'] as $n) {
	if ($n['typ'] === 'protokoll') {
		$protokollOffen = true;
	}
	if ($n['typ'] === 'bestaetigung') {
		$protokollOffen = false;
	}
}
$hinweis = $_['hinweis'] ?? null;
print_unescaped($this->inc('oeffentlich/_kopf', ['titel' => $l->t('My mailbox')]));
// Skript nur für die Anhänge der Antwort: versteckte Daten schon im Browser entfernen
$mitJs = $_['rueckkanal'] === true;
?>
<h1><?php p($l->t('My mailbox')); ?></h1>
<?php if (is_string($hinweis)): ?>
	<div class="ms-meldung<?php if ($hinweis !== 'gesendet'): ?> ms-meldung--fehler<?php endif; ?>" role="status"><?php p($hinweise[$hinweis] ?? $hinweise['text']); ?></div>
<?php endif; ?>
<?php if (!empty($_['nicht_bereinigt'])): ?>
	<div class="ms-meldung ms-meldung--warnung" role="status"><?php p($l->t('Hidden data could not be removed from at least one attachment (for example PDF).')); ?></div>
<?php endif; ?>
<dl class="ms-eckdaten">
	<dt><?php p($l->t('Case number')); ?></dt><dd class="ms-code"><?php p($_['nummer']); ?></dd>
	<dt><?php p($l->t('Status')); ?></dt><dd><?php p($status[$_['status']] ?? $_['status']); ?></dd>
	<dt><?php p($l->t('Received on')); ?></dt><dd><?php p(MelderSeite::datumText($l, (string)$_['eingang'])); ?></dd>
	<?php if ($_['rueckmeldung_am'] !== null): ?>
		<dt><?php p($l->t('Feedback given on')); ?></dt><dd><?php p(MelderSeite::datumText($l, (string)$_['rueckmeldung_am'])); ?></dd>
	<?php elseif ($_['rueckmeldung'] !== null): ?>
		<dt><?php p($l->t('Feedback due by')); ?></dt><dd><?php p(MelderSeite::datumText($l, (string)$_['rueckmeldung'])); ?></dd>
	<?php endif; ?>
</dl>

<h2><?php p($l->t('Messages')); ?></h2>
<?php if ($_['nachrichten'] === []): ?>
	<p><?php p($l->t('No messages yet.')); ?></p>
<?php else: ?>
	<ol class="ms-verlauf">
	<?php foreach ($_['nachrichten'] as $n): ?>
		<li class="ms-nachricht ms-nachricht--<?php p($n['von']); ?>">
			<p class="ms-nachricht__kopf">
				<?php if ($n['typ'] === 'protokoll'): ?><?php p($l->t('Record of your oral report')); ?>
				<?php elseif ($n['typ'] === 'bestaetigung'): ?><?php p($l->t('You confirmed the record')); ?>
				<?php elseif ($n['von'] === 'ich'): ?><?php p($l->t('You')); ?>
				<?php else: ?><?php p($l->t('Reporting office')); ?><?php endif; ?>
				· <?php p(MelderSeite::datumText($l, (string)$n['tag'])); ?>
			</p>
			<p class="ms-vor"><?php p($n['text']); ?></p>
		</li>
	<?php endforeach; ?>
	</ol>
<?php endif; ?>

<?php if ($_['anhaenge'] !== []): ?>
	<h2><?php p($l->t('Attachments')); ?></h2>
	<ul class="ms-liste">
	<?php foreach ($_['anhaenge'] as $i => $a): ?>
		<li>
			<form method="post" action="<?php p($_['postfach']); ?>/anhang">
				<input type="hidden" name="marke" value="<?php p($_['marke']); ?>">
				<input type="hidden" name="id" value="<?php p((string)$a['id']); ?>">
				<button type="submit" class="ms-knopf"><?php p($l->t('Download attachment %s', [(string)($i + 1)])); ?></button>
				<span class="ms-klein"><?php p(\OCP\Util::humanFileSize($a['groesse'])); ?></span>
			</form>
		</li>
	<?php endforeach; ?>
	</ul>
<?php endif; ?>

<?php if ($_['rueckkanal']): ?>
	<?php if ($protokollOffen): ?>
	<form class="ms-formular" method="post" action="<?php p($_['postfach']); ?>/antwort?sprache=<?php p($_['sprache']); ?>">
		<input type="hidden" name="marke" value="<?php p($_['marke']); ?>">
		<input type="hidden" name="bestaetigung" value="1">
		<div class="ms-feld">
			<label for="ms-bestaetigung"><?php p($l->t('Comment on the record (optional)')); ?></label>
			<textarea id="ms-bestaetigung" name="text" rows="3" maxlength="20000"><?php p($l->t('I confirm that the record is correct.')); ?></textarea>
		</div>
		<button type="submit" class="ms-knopf ms-knopf--haupt"><?php p($l->t('Confirm record')); ?></button>
	</form>
	<?php endif; ?>
	<h2><?php p($l->t('Reply')); ?></h2>
	<form id="ms-antwort" class="ms-formular" method="post" enctype="multipart/form-data"
		data-max-mb="<?php p((string)$_['anhang_max_mb']); ?>"
		data-anzahl="<?php p((string)$_['anhang_anzahl']); ?>"
		data-summe-mb="<?php p((string)$_['anhang_summe_mb']); ?>"
		action="<?php p($_['postfach']); ?>/antwort?sprache=<?php p($_['sprache']); ?>">
		<input type="hidden" name="marke" value="<?php p($_['marke']); ?>">
		<div class="ms-feld">
			<label for="ms-text"><?php p($l->t('Your message')); ?></label>
			<textarea id="ms-text" name="text" rows="6" maxlength="20000"><?php p((string)($_['entwurf'] ?? '')); ?></textarea>
		</div>
		<?php if ((int)$_['anhang_max_mb'] > 0 && (int)$_['anhang_anzahl'] > 0): ?>
		<div class="ms-feld">
			<label for="ms-anhang"><?php p($l->t('Attachments (optional)')); ?></label>
			<input id="ms-anhang" type="file" name="anhang[]" multiple aria-describedby="ms-anhang-hilfe">
			<p id="ms-anhang-hilfe" class="ms-hilfe"><?php p($l->n('At most %n file', 'At most %n files', (int)$_['anhang_anzahl'])); ?>, <?php p($l->t('each up to %s MB.', [(string)$_['anhang_max_mb']])); ?>
				<?php p($l->t('Hidden data (author, location, camera) is removed from photos and office documents.')); ?>
				<span class="ms-nur-ohne-js"><?php p($l->t('Without JavaScript, PDF files cannot be cleaned – please check them yourself.')); ?></span></p>
			<ul id="ms-anhang-liste" class="ms-liste" aria-live="polite"></ul>
		</div>
		<?php endif; ?>
		<button type="submit" class="ms-knopf ms-knopf--haupt"><?php p($l->t('Send message')); ?></button>
		<p id="ms-status" class="ms-status" role="status" aria-live="polite"></p>
	</form>
	<div hidden id="ms-texte"
		data-anhang="<?php p($l->t('An attachment could not be read.')); ?>"
		data-zu-viele="<?php p($l->t('Too many attachments.')); ?>"
		data-zu-gross="<?php p($l->t('An attachment is too large.')); ?>"
		data-summe="<?php p($l->t('The attachments are too large in total.')); ?>"
		data-bereinigt="<?php p($l->t('cleaned')); ?>"
		data-teilweise="<?php p($l->t('hidden data partly removed')); ?>"
		data-nicht-bereinigt="<?php p($l->t('could not be cleaned – check it yourself')); ?>"
		data-text="<?php p($l->t('plain text')); ?>"
		data-entfernen="<?php p($l->t('Remove')); ?>"></div>
<?php endif; ?>

<form class="ms-abmelden" method="post" action="<?php p($_['postfach']); ?>/abmelden?sprache=<?php p($_['sprache']); ?>">
	<input type="hidden" name="marke" value="<?php p($_['marke']); ?>">
	<button type="submit" class="ms-knopf"><?php p($l->t('Sign out')); ?></button>
	<span class="ms-klein"><?php p($l->t('You will be signed out automatically after 15 minutes without activity.')); ?></span>
</form>
<?php print_unescaped($this->inc('oeffentlich/_fuss', ['mit_js' => $mitJs])); ?>
