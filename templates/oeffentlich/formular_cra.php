<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/** @var array<string, mixed> $_ */
/** @var \OCP\IL10N $l */
$l = $_['l'];
/** @var \OCA\Meldestelle\Db\Kanal $kanal */
$kanal = $_['kanal'];
$_['mit_js'] = true;
$fehlerTexte = [
	'marke' => $l->t('The form has expired or was sent too quickly. Please try again.'),
	'drossel' => $l->t('Too many reports are arriving right now. Please try again in an hour.'),
	'beschreibung' => $l->t('Please describe the vulnerability (at most 20,000 characters).'),
	'schritte' => $l->t('The steps to reproduce are too long (at most 20,000 characters).'),
	'produkt' => $l->t('Please choose a product.'),
	'anhang' => $l->t('An attachment could not be read.'),
	'anhang_typ' => $l->t('This file type is not accepted.'),
	'anhang_anzahl' => $l->t('Too many attachments.'),
	'anhang_groesse' => $l->t('An attachment is too large.'),
	'anhang_summe' => $l->t('The attachments are too large in total.'),
	'anhang_tag' => $l->t('This reporting channel cannot take more attachments today. Send your report without attachments or try again tomorrow.'),
	'mail' => $l->t('The email address is not valid.'),
];
$fehler = $_['fehler'] ?? null;
/** Nach einem Fehler ohne JavaScript: Eingaben wieder einsetzen (stehen nur in dieser Antwort) */
$eingabe = is_array($_['eingabe'] ?? null) ? $_['eingabe'] : [];
$alt = static fn (string $feld): string => is_string($eingabe[$feld] ?? null) ? $eingabe[$feld] : '';
$anonym = $_['anonym'] && $alt('anonym') !== '0';
print_unescaped($this->inc('oeffentlich/_kopf', ['mit_js' => true]));
?>
<h1><?php p($l->t('Report a security vulnerability')); ?></h1>
<?php if ($_['richtlinie'] !== ''): ?>
	<p class="ms-einleitung"><a href="<?php p($_['richtlinie']); ?>" rel="noopener noreferrer" target="_blank"><?php p($l->t('Read our vulnerability disclosure policy')); ?></a></p>
<?php endif; ?>
<?php if (is_string($fehler)): ?>
	<div class="ms-meldung ms-meldung--fehler" role="alert"><?php p($fehlerTexte[$fehler] ?? $l->t('The report could not be sent. Please check your entries.')); ?></div>
<?php endif; ?>
<?php if (!$_['ohne_js']): ?>
	<noscript><div class="ms-meldung ms-meldung--fehler"><?php p($l->t('This form needs JavaScript, because your report is encrypted in your browser before it is sent.')); ?></div></noscript>
<?php endif; ?>

<form id="ms-formular" class="ms-formular" method="post" enctype="multipart/form-data" action="<?php p($_['formular']); ?>?sprache=<?php p($_['sprache']); ?>"
	data-senden="<?php p($_['senden_js']); ?>?sprache=<?php p($_['sprache']); ?>"
	data-pk="<?php p($_['pk_kanal']); ?>"
	data-pk-aw="<?php p((string)$_['pk_ausweich']); ?>"
	data-max-mb="<?php p((string)$_['anhang_max_mb']); ?>"
	data-anzahl="<?php p((string)$_['anhang_anzahl']); ?>"
	data-summe-mb="<?php p((string)$_['anhang_summe_mb']); ?>"
	data-art="cra"
	data-nur-js="<?php p($_['ohne_js'] ? '0' : '1'); ?>">
	<input type="hidden" name="marke" value="<?php p($_['marke']); ?>">
	<div class="ms-falle" aria-hidden="true">
		<label for="ms-website">Website</label>
		<input id="ms-website" type="text" name="website" tabindex="-1" autocomplete="off">
	</div>

	<p class="ms-hinweis"><?php p($l->t('Fields marked with * are required. Your report is encrypted. Please do not test beyond what is needed to show the vulnerability, and do not access or change data of others.')); ?></p>

	<div class="ms-feld">
		<label for="ms-produkt"><?php p($l->t('Affected product')); ?> *</label>
		<select id="ms-produkt" name="produkt" required>
			<?php foreach ($_['produkte'] as $pr): ?>
				<option value="<?php p($pr['id']); ?>"<?php if ($alt('produkt') === $pr['id']): ?> selected<?php endif; ?>><?php p($pr['name']); ?></option>
			<?php endforeach; ?>
			<option value="andere"<?php if ($alt('produkt') === 'andere'): ?> selected<?php endif; ?>><?php p($l->t('Another product or not sure')); ?></option>
		</select>
	</div>

	<div class="ms-feld">
		<label for="ms-version"><?php p($l->t('Affected version(s)')); ?></label>
		<input id="ms-version" type="text" name="version" value="<?php p($alt('version')); ?>" maxlength="200" aria-describedby="ms-version-hilfe">
		<p id="ms-version-hilfe" class="ms-hilfe"><?php p($l->t('For example 2.4.1, or "all versions up to 2.4".')); ?></p>
	</div>

	<div class="ms-feld">
		<label for="ms-beschreibung"><?php p($l->t('Describe the vulnerability')); ?> *</label>
		<textarea id="ms-beschreibung" name="beschreibung" rows="8" maxlength="20000" required aria-describedby="ms-beschreibung-hilfe"><?php p($alt('beschreibung')); ?></textarea>
		<p id="ms-beschreibung-hilfe" class="ms-hilfe"><?php p($l->t('What is the weakness and which component does it affect?')); ?></p>
	</div>

	<div class="ms-feld">
		<label for="ms-schritte"><?php p($l->t('Steps to reproduce or proof of concept')); ?></label>
		<textarea id="ms-schritte" name="schritte" rows="6" maxlength="20000"><?php p($alt('schritte')); ?></textarea>
	</div>

	<div class="ms-feld">
		<label for="ms-auswirkung"><?php p($l->t('Impact')); ?></label>
		<input id="ms-auswirkung" type="text" name="auswirkung" value="<?php p($alt('auswirkung')); ?>" maxlength="2000" aria-describedby="ms-auswirkung-hilfe">
		<p id="ms-auswirkung-hilfe" class="ms-hilfe"><?php p($l->t('What can an attacker achieve, for example read data or run code?')); ?></p>
	</div>

	<fieldset class="ms-feld ms-gruppe">
		<legend><?php p($l->t('Do you know of attacks that already use this vulnerability?')); ?></legend>
		<label class="ms-wahlfeld"><input type="radio" name="ausgenutzt" value="unbekannt"<?php if (!in_array($alt('ausgenutzt'), ['ja', 'nein'], true)): ?> checked<?php endif; ?>> <?php p($l->t('I do not know')); ?></label>
		<label class="ms-wahlfeld"><input type="radio" name="ausgenutzt" value="nein"<?php if ($alt('ausgenutzt') === 'nein'): ?> checked<?php endif; ?>> <?php p($l->t('No')); ?></label>
		<label class="ms-wahlfeld"><input type="radio" name="ausgenutzt" value="ja"<?php if ($alt('ausgenutzt') === 'ja'): ?> checked<?php endif; ?>> <?php p($l->t('Yes, it is being exploited')); ?></label>
	</fieldset>

	<div class="ms-feld">
		<label for="ms-cvss"><?php p($l->t('CVSS vector (optional)')); ?></label>
		<input id="ms-cvss" type="text" name="cvss" value="<?php p($alt('cvss')); ?>" maxlength="200" autocomplete="off" spellcheck="false" aria-describedby="ms-cvss-hilfe">
		<p id="ms-cvss-hilfe" class="ms-hilfe"><?php p($l->t('For example CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H')); ?></p>
	</div>

	<fieldset class="ms-feld ms-gruppe">
		<legend><?php p($l->t('Do you want to stay anonymous?')); ?></legend>
		<?php if ($_['anonym']): ?>
			<label class="ms-wahlfeld"><input type="radio" name="anonym" value="1"<?php if ($anonym): ?> checked<?php endif; ?>> <?php p($l->t('Yes, anonymously')); ?></label>
		<?php endif; ?>
		<label class="ms-wahlfeld"><input type="radio" name="anonym" value="0"<?php if (!$anonym): ?> checked<?php endif; ?>> <?php p($l->t('No, I will give my name')); ?></label>
		<div class="ms-name" id="ms-name">
			<div class="ms-feld">
				<label for="ms-name-feld"><?php p($l->t('Name')); ?></label>
				<input id="ms-name-feld" type="text" name="name" value="<?php p($alt('name')); ?>" maxlength="2000" autocomplete="off">
			</div>
			<div class="ms-feld">
				<label for="ms-kontakt"><?php p($l->t('How can we reach you?')); ?></label>
				<input id="ms-kontakt" type="text" name="kontakt" value="<?php p($alt('kontakt')); ?>" maxlength="2000" autocomplete="off">
			</div>
			<?php if ($_['dank']): ?>
			<div class="ms-feld">
				<label class="ms-wahlfeld"><input type="checkbox" name="nennung" value="1"<?php if ($alt('nennung') === '1'): ?> checked<?php endif; ?>> <?php p($l->t('You may name me in the security advisory as the finder.')); ?></label>
			</div>
			<?php endif; ?>
			<p class="ms-hilfe"><?php p($l->t('Only used if you choose "No, I will give my name".')); ?></p>
		</div>
	</fieldset>

	<?php if ((int)$_['anhang_max_mb'] > 0 && (int)$_['anhang_anzahl'] > 0): ?>
	<div class="ms-feld">
		<label for="ms-anhang"><?php p($l->t('Attachments (optional)')); ?></label>
		<input id="ms-anhang" type="file" name="anhang[]" multiple aria-describedby="ms-anhang-hilfe">
		<p id="ms-anhang-hilfe" class="ms-hilfe"><?php p($l->n('At most %n file', 'At most %n files', (int)$_['anhang_anzahl'])); ?>, <?php p($l->t('each up to %s MB.', [(string)$_['anhang_max_mb']])); ?>
			<?php p($l->t('At most %s MB in total.', [(string)$_['anhang_summe_mb']])); ?>
			<?php p($l->t('Hidden data (author, location, camera) is removed from photos and office documents.')); ?>
			<span class="ms-nur-ohne-js"><?php p($l->t('Without JavaScript, PDF files cannot be cleaned – please check them yourself.')); ?></span></p>
		<ul id="ms-anhang-liste" class="ms-liste" aria-live="polite"></ul>
	</div>
	<?php endif; ?>

	<?php if ($_['pk_ausweich'] !== null): ?>
	<div class="ms-feld">
		<label class="ms-wahlfeld"><input type="checkbox" name="ausweich" value="1"<?php if ($alt('ausweich') === '1'): ?> checked<?php endif; ?> aria-describedby="ms-ausweich-hilfe"> <?php p($l->t('My report concerns the persons in charge of this channel – send it to the alternative contact instead.')); ?></label>
		<p id="ms-ausweich-hilfe" class="ms-hilfe"><?php if ($_['ort_aw'] === \OCA\Meldestelle\Db\Kanal::ORT_BEARBEITER): ?><?php p($l->t('Only the alternative contact can read it. With JavaScript, it is encrypted end-to-end in your browser.')); ?><?php else: ?><?php p($l->t('In the app, only the alternative contact has access. The key is kept on the server, so server administrators could technically access it.')); ?><?php endif; ?></p>
	</div>
	<?php endif; ?>

	<?php if ($_['rueckkanal']): ?>
	<div class="ms-feld">
		<label for="ms-mail"><?php p($l->t('Email for a notice about new messages (optional)')); ?></label>
		<input id="ms-mail" type="email" name="mail" value="<?php p($alt('mail')); ?>" maxlength="254" autocomplete="off" aria-describedby="ms-mail-hilfe">
		<p id="ms-mail-hilfe" class="ms-hilfe"><?php p($l->t('We only send "A new message is waiting for you" – without case number or content. The server keeps this address encrypted with its own key so that it can send the notice; whoever runs the server could read it. Do not use a work address if you want to stay anonymous.')); ?></p>
	</div>
	<?php endif; ?>

	<div class="ms-aktionen">
		<button type="submit" class="ms-knopf ms-knopf--haupt" id="ms-senden"><?php p($l->t('Send report')); ?></button>
		<p id="ms-status" class="ms-status" role="status" aria-live="polite"></p>
	</div>
</form>

<template id="ms-danke">
	<?php print_unescaped($this->inc('oeffentlich/_danke_inhalt', ['nummer' => '', 'code' => '', 'eingang' => '', 'rueckmeldung' => '', 'nicht_bereinigt' => 0, 'vorlage' => true])); ?>
</template>
<div hidden id="ms-texte"
	data-verschluesseln="<?php p($l->t('Encrypting your report …')); ?>"
	data-senden="<?php p($l->t('Sending …')); ?>"
	data-anhang="<?php p($fehlerTexte['anhang']); ?>"
	data-fehler="<?php p($l->t('The report could not be sent. Please try again.')); ?>"
	data-zu-viele="<?php p($l->t('Too many attachments.')); ?>"
	data-zu-gross="<?php p($l->t('An attachment is too large.')); ?>"
	data-summe="<?php p($fehlerTexte['anhang_summe']); ?>"
	data-mail="<?php p($fehlerTexte['mail']); ?>"
	data-beschreibung="<?php p($fehlerTexte['beschreibung']); ?>"
	data-teilweise="<?php p($l->t('hidden data partly removed')); ?>"
	data-text="<?php p($l->t('plain text')); ?>"
	data-drossel="<?php p($fehlerTexte['drossel']); ?>"
	data-anhang-tag="<?php p($fehlerTexte['anhang_tag']); ?>"
	data-marke="<?php p($fehlerTexte['marke']); ?>"
	data-bereinigt="<?php p($l->t('cleaned')); ?>"
	data-nicht-bereinigt="<?php p($l->t('could not be cleaned – check it yourself')); ?>"
	data-entfernen="<?php p($l->t('Remove')); ?>"></div>
<?php print_unescaped($this->inc('oeffentlich/_fuss', ['mit_js' => true])); ?>
