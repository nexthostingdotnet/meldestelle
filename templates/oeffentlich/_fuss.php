<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/** @var array<string, mixed> $_ */
/** @var \OCP\IL10N $l */
$l = $_['l'];
/** @var \OCA\Meldestelle\Db\Kanal $kanal */
$kanal = $_['kanal'];
$datenschutz = $kanal->text('datenschutz', $_['sprache']);
?>
</main>
<footer class="ms-fuss">
	<div class="ms-fuss__innen">
		<details class="ms-details">
			<summary><?php p($l->t('Privacy notice')); ?></summary>
			<?php if ($datenschutz !== ''): ?>
				<p class="ms-vor"><?php p($datenschutz); ?></p>
			<?php else: ?>
				<?php if (($_['ort'] ?? '') === \OCA\Meldestelle\Db\Kanal::ORT_BEARBEITER): ?>
					<p><?php p($l->t('With JavaScript, your report and its attachments are encrypted in your browser before sending, so that only the persons in charge of this reporting channel can read them. Without JavaScript, and in the mailbox (your code, your replies and the messages to you), the server handles the content unencrypted for a moment and stores it encrypted. This app does not store your IP address, sets no tracking cookies and loads nothing from other servers.')); ?></p>
				<?php else: ?>
					<p><?php p($l->t('Your report is stored encrypted. In the app, only the persons in charge of this reporting channel have access. The key is kept on the server, so server administrators could technically access stored reports. This app does not store your IP address, sets no tracking cookies and loads nothing from other servers.')); ?></p>
				<?php endif; ?>
				<p><?php p($l->t('Reports are deleted when the retention period set for this reporting channel has ended.')); ?></p>
			<?php endif; ?>
		</details>
		<?php if ($kanal->istCra()): ?>
		<details class="ms-details">
			<summary><?php p($l->t('Other ways to report')); ?></summary>
			<p><?php p($l->t('You can also report a vulnerability voluntarily to a national CSIRT or to ENISA (Art. 15 of Regulation (EU) 2024/2847).')); ?></p>
		</details>
		<?php else: ?>
		<details class="ms-details">
			<summary><?php p($l->t('External reporting channels')); ?></summary>
			<?php if (is_string($_['externe'])): ?>
				<p class="ms-vor"><?php p($_['externe']); ?></p>
			<?php else: ?>
				<p><?php p($l->t('You can also report to an external reporting channel of the authorities:')); ?></p>
				<ul>
				<?php foreach ($_['externe'] as $e): ?>
					<li><a href="<?php p($e['url']); ?>" rel="noopener noreferrer" target="_blank"><?php p($e['name']); ?></a></li>
				<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</details>
		<?php endif; ?>
		<details class="ms-details">
			<summary><?php p($l->t('How anonymous is this?')); ?></summary>
			<ul>
				<li><?php p($l->t('This app does not store IP addresses.')); ?></li>
				<?php if ($_['webserver_ok']): ?>
					<li><?php p($l->t('The operator has confirmed that the web server does not log IP addresses for this page.')); ?></li>
				<?php else: ?>
					<li><?php p($l->t('The web server of this site may log IP addresses. For more protection, use a private device and a network outside your organisation, for example mobile data or Tor.')); ?></li>
				<?php endif; ?>
				<?php if ($_['ip_schutz']): ?>
					<li><?php p($l->t('Note: the operator has switched on IP-based protection against password guessing. IP addresses are kept briefly in memory for this.')); ?></li>
				<?php endif; ?>
				<li><?php p($l->t('Remove hidden data from photos and documents before uploading. The form does this automatically for common file types.')); ?></li>
			</ul>
		</details>
		<p class="ms-fuss__links">
			<a href="<?php p($_['formular']); ?>?sprache=<?php p($_['sprache']); ?>"><?php p($l->t('Submit a report')); ?></a>
			·
			<a href="<?php p($_['postfach']); ?>?sprache=<?php p($_['sprache']); ?>"><?php p($l->t('Check my report')); ?></a>
		</p>
	</div>
</footer>
<?php if (!empty($_['mit_js'])): ?>
<script type="module" src="<?php p($_['js']); ?>"></script>
<?php endif; ?>
</body>
</html>
