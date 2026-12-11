<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Notification;

use OCA\Meldestelle\AppInfo\Application;
use OCA\Meldestelle\Db\FallRepo;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Benachrichtigungen der Meldestelle. Neutraler Text, höchstens Fallnummer und Kanalname – nie Inhalte.
 *
 * @psalm-api
 */
class Hinweise implements INotifier {
	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $url,
		private FallRepo $faelle,
		private IDateTimeFormatter $datumFormat,
	) {
	}

	#[\Override]
	public function getID(): string {
		return Application::APP_ID;
	}

	#[\Override]
	public function getName(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('Whistleblowing Channel');
	}

	#[\Override]
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID || !in_array($notification->getObjectType(), ['kanal', 'fall'], true)) {
			throw new UnknownNotificationException();
		}
		// Fall gelöscht: Hinweis verwerfen (die Notifications-App löscht unbekannte Hinweise), sonst bliebe die
		// Fallnummer eines gelöschten Falls in der Glocke stehen. Objekt-ID ist „<id>“ oder „<id>:<art>“.
		if ($notification->getObjectType() === 'fall') {
			$id = (int)explode(':', $notification->getObjectId(), 2)[0];
			if ($id <= 0 || $this->faelle->finde($id) === null) {
				throw new UnknownNotificationException();
			}
		}
		// Prüfung 4 Nr. 97: Hinweise zu einem Fall, von dem die Person inzwischen ausgeschlossen ist, verwerfen – auch
		// ältere aus der Zeit vor dem Ausschluss. Kanal-Hinweise mit Fallbezug: „<kanal>:ausschluss:<fall>:<zeit>“.
		$fallId = self::fallBezug($notification->getObjectType(), $notification->getObjectId());
		if ($fallId !== null && $this->faelle->ausgeschlossen($fallId, $notification->getUser())) {
			throw new UnknownNotificationException();
		}
		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		$p = $notification->getSubjectParameters();
		$kanal = self::text($p, 'kanal');
		$nummer = self::text($p, 'nummer');
		switch ($notification->getSubject()) {
			case 'neue_meldung':
				$notification->setParsedSubject($l->t('New report in channel "%s"', [$kanal]));
				break;
			case 'nachricht':
				$notification->setParsedSubject($l->t('New message from the reporter in case %s', [$nummer]));
				break;
			case 'frist':
				$tage = self::zahl($p, 'tage');
				$art = ($p['art'] ?? '') === 'bestaetigung' ? $l->t('confirmation of receipt') : (($p['art'] ?? '') === 'gespraech' ? $l->t('meeting') : $l->t('feedback to the reporter'));
				$notification->setParsedSubject($tage < 0
					? $l->t('Case %1$s: deadline for %2$s has passed', [$nummer, $art])
					: $l->n('Case %1$s: deadline for %2$s in %n day', 'Case %1$s: deadline for %2$s in %n days', $tage, [$nummer, $art]));
				break;
			case 'cra_frist':
				$minuten = self::zahl($p, 'minuten');
				$stufe = match ($p['stufe'] ?? '') {
					'fruehwarnung' => $l->t('early warning'),
					'meldung' => $l->t('vulnerability or incident notification'),
					default => $l->t('final report'),
				};
				$notification->setParsedSubject($minuten < 0
					? $l->t('Case %1$s: the deadline for the %2$s has passed', [$nummer, $stufe])
					: $l->n('Case %1$s: %2$s due in %n hour', 'Case %1$s: %2$s due in %n hours', max(1, intdiv($minuten + 59, 60)), [$nummer, $stufe]));
				$notification->setParsedMessage($l->t('Submit it yourself on the reporting platform and then record the time in the case. The app does not send anything to authorities.'));
				break;
			case 'loeschung_bald':
				$anzahl = self::zahl($p, 'anzahl');
				$notification->setParsedSubject($l->n('%n case will be deleted within 30 days', '%n cases will be deleted within 30 days', $anzahl));
				$notification->setParsedMessage($l->t('Set a deletion hold if a case must be kept longer.'));
				break;
			case 'notfall':
				$notification->setParsedSubject($l->t('Emergency access was used in channel "%s"', [$kanal]));
				$notification->setParsedMessage($l->t('Check the protocol. If this was not agreed, change the channel key.'));
				break;
			case 'drossel':
				$notification->setParsedSubject($l->t('Unusually many reports in channel "%s" – new reports are paused for up to one hour', [$kanal]));
				break;
			case 'schluessel_abweichung':
				$notification->setParsedSubject($l->t('Key warning in channel "%s": the stored key does not match', [$kanal]));
				$notification->setParsedMessage($l->t('Someone may have changed keys on the server. Do not use the channel until this is clarified.'));
				break;
			case 'rolle_neu':
				$rolle = match ($p['rolle'] ?? '') {
					'vertretung' => $l->t('deputy'),
					'pruefer' => $l->t('reviewer'),
					default => $l->t('case handler'),
				};
				$notification->setParsedSubject($l->t('%1$s added %2$s as %3$s in channel "%4$s"', [self::text($p, 'von'), self::text($p, 'wer'), $rolle, $kanal]));
				$notification->setParsedMessage($l->t('Check the protocol if this was not agreed. New persons cannot confirm the lifting of exclusions that existed before they joined.'));
				break;
			case 'ausweich_neu':
				$notification->setParsedSubject($l->t('New alternative contact in channel "%s"', [$kanal]));
				$notification->setParsedMessage($l->t('Reports about the persons in charge of this channel can now go to this alternative contact. Check the protocol if this was not agreed.'));
				break;
			case 'ausweich_schluessel':
				$notification->setParsedSubject($l->t('The alternative contact in channel "%s" has created its key', [$kanal]));
				$notification->setParsedMessage($l->t('From now on, reports about the persons in charge of this channel are sent to the alternative contact. Check the protocol if this was not agreed.'));
				break;
			case 'postfach_drossel':
				$notification->setParsedSubject($l->t('Many wrong mailbox logins in channel "%s" – mailbox logins are paused for up to one hour', [$kanal]));
				$notification->setParsedMessage($l->t('Reporters cannot open their mailbox during this time. If this happens again, someone may be blocking the mailbox on purpose. The extra login protection in the settings can help.'));
				break;
			case 'regeln_geaendert':
				$notification->setParsedSubject($l->t('%1$s changed the deletion or protocol rules of channel "%2$s"', [self::text($p, 'von'), $kanal]));
				$notification->setParsedMessage($l->t('The protocol shows the old and new values. Check it if this was not agreed.'));
				break;
			case 'cra_uhr':
				$notification->setParsedSubject($l->t('%1$s changed the deadline clock of case %2$s in channel "%3$s"', [self::text($p, 'von'), $nummer, $kanal]));
				$notification->setParsedMessage($l->t('A deadline was ended, moved or marked as submitted. Check the change in the case and in the activity log.'));
				break;
			case 'ausserhalb':
				$notification->setParsedSubject($l->t('%1$s closed case %2$s in channel "%3$s" as outside the scope', [self::text($p, 'von'), $nummer, $kanal]));
				$notification->setParsedMessage($l->t('The case will be deleted from %s. Set a deletion hold if this was not agreed.', [$this->tag(self::text($p, 'datum'), $l)]));
				break;
			case 'anhang_grenze':
				$notification->setParsedSubject($l->t('Channel "%s" has reached its daily limit for attachments', [$kanal]));
				$notification->setParsedMessage($l->t('Reports with attachments are refused until tomorrow. Raise the limit in the channel settings if this is expected.'));
				break;
			case 'ausschluss':
				$notification->setParsedSubject($l->t('%1$s excluded a person from case %2$s in channel "%3$s"', [self::text($p, 'von'), $nummer, $kanal]));
				$notification->setParsedMessage($l->t('Check the case and its protocol. If this was not agreed, two other case handlers together can lift the exclusion.'));
				break;
			case 'ausschluss_antrag':
				$notification->setParsedSubject($l->t('%1$s requests lifting an exclusion from case %2$s in channel "%3$s"', [self::text($p, 'von'), $nummer, $kanal]));
				$notification->setParsedMessage($l->t('A second person with access to the case must confirm it. Do not confirm if the excluded person may be involved in the report.'));
				break;
			case 'fall_geloescht':
				$notification->setParsedSubject($l->t('%1$s deleted case %2$s in channel "%3$s"', [self::text($p, 'von'), $nummer, $kanal]));
				$notification->setParsedMessage($l->t('The deletion is recorded in the deletion protocol. Check it if this was not agreed.'));
				break;
			case 'melder_fehler':
				$notification->setParsedSubject($l->t('An error occurred on a report page (%s)', [self::text($p, 'art')]));
				$notification->setParsedMessage($l->t('Report pages write nothing to the log, to protect reporters. Try the report page yourself and check the server.'));
				break;
			case 'ausschluss_aufgehoben':
				$notification->setParsedSubject($l->t('%1$s lifted an exclusion from case %2$s in channel "%3$s"', [self::text($p, 'von'), $nummer, $kanal]));
				break;
			case 'schluesselwechsel':
				$notification->setParsedSubject($l->t('%1$s changed the key of channel "%2$s"', [self::text($p, 'von'), $kanal]));
				$notification->setParsedMessage($l->t('If your access is now waiting for approval, ask another case handler to approve it. Check the protocol if this was not agreed.'));
				break;
			case 'wechsel_empfohlen':
				$notification->setParsedSubject($l->t('A person was removed from channel "%s": change the channel key', [$kanal]));
				$notification->setParsedMessage($l->t('The removed person may still know the current channel key. After a key change, they cannot read new reports.'));
				break;
			default:
				throw new UnknownNotificationException();
		}
		$notification->setLink($this->url->linkToRouteAbsolute(Application::APP_ID . '.seite.index'));
		$notification->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app-dark.svg')));
		return $notification;
	}

	/** Fall-ID, auf die sich ein Hinweis bezieht, oder null (reine Kanal-Hinweise). */
	public static function fallBezug(string $typ, string $objektId): ?int {
		$teile = explode(':', $objektId);
		if ($typ === 'fall') {
			$id = (int)$teile[0];
		} elseif (in_array($teile[1] ?? '', ['ausschluss', 'ausserhalb', 'cra_uhr'], true) && isset($teile[2])) {
			$id = (int)$teile[2];
		} else {
			return null;
		}
		return $id > 0 ? $id : null;
	}

	/** Tag „JJJJ-MM-TT“ in der Schreibweise der Sprache der Benachrichtigung; Unlesbares bleibt, wie es ist. */
	private function tag(string $tag, IL10N $l): string {
		if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $tag, $m) !== 1 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
			return $tag;
		}
		return $this->datumFormat->formatDate(gmmktime(12, 0, 0, (int)$m[2], (int)$m[3], (int)$m[1]), 'long', new \DateTimeZone('UTC'), $l);
	}

	private static function text(array $p, string $k): string {
		/** @var mixed $v */
		$v = $p[$k] ?? null;
		return is_string($v) ? $v : '';
	}

	private static function zahl(array $p, string $k): int {
		/** @var mixed $v */
		$v = $p[$k] ?? null;
		return is_int($v) ? $v : 0;
	}
}
