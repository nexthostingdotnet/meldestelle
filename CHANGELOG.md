# Changelog

## 0.12.2 – 2026-12-21

- Fixed: reports with an attachment could not be sent (with and without JavaScript), and a reply in the mailbox was stored without its attachment. Please update.
- Fixed: a report written in a form that was opened before the channel key was changed (or before switching to end-to-end encryption) could never be read. The page now fetches the new key and encrypts the report again; the server refuses reports sealed for an old key.
- Fixed: a single damaged report made it impossible to change the channel key or to switch to end-to-end encryption, and could not be opened or deleted. Anyone could cause this through the reporting page.
- Reporting page: hidden data is removed as soon as a file is chosen and the result is shown per file, so reporters see before sending when a file (for example a video or HEIC photo) could not be cleaned. Attachments of mailbox replies are cleaned in the browser, too.
- Hidden data: images appended to phone photos (with their own location data), photos inside office documents, account names, storage paths, printer names and file times in office documents are now removed as well. Colour profiles are dropped. An ordinary ZIP archive is no longer shown as partly cleaned.
- Reporting page: files larger than the PHP limits of the server are reported instead of being dropped silently, and the form states the real limit. "0 MB per attachment" really switches attachments off. After an error without JavaScript the entries stay in the form. Dates follow the language of the page. Mailbox errors name the actual reason.
- Mailbox: many wrong codes no longer lock out reporters with the right code.
- Anonymity check: warns when the debug mode of Nextcloud is on, because it logs requests of the reporting page with IP address.
- Notices triggered by a reporter show only the full hour. If the responsible person no longer has access to a case or the account is disabled, all case handlers are notified instead.
- Cases: the deadline colours are visible in the light theme, overdue cases say "overdue" instead of a negative number of days, unread cases are bold, a long status no longer hides the case number in the list, and the list refreshes when you return to the tab. Opening a case no longer overwrites a change made at the same moment. Dates before the receipt are not accepted.

## 0.12.1 – 2026-12-20

- Cases: after "Status saved" the side navigation now shows the new status at once, like the case header.
- New channel: the internal channel name and the organisation shown to reporters are two separate fields. A preview shows the exact public wording before saving, and says so when the page falls back to the name of the Nextcloud instance.
- Administration: the reporting channels now come first, the Plus status is a short line at the top with a link to the Plus section below.
- Cases without Plus: the reply area is reduced to a short note, no more typing a message that cannot be sent. There is one single Plus hint per case instead of one at every locked place. The internal note stays available.
- The meeting deadline button now fits on narrow screens.

## 0.12.0 – 2026-12-19

- Start page (administrators only): after a few days of real use the app may show one quiet card offering the free 30-day trial of Plus, and later one asking for an honest rating in the Nextcloud App Store. At most one card per page view, each with "Later" and "Don't show again". No notification, no pop-up. They can be switched off on the Plus page ("Hints in this app (trial, rating)").
- Plus hints at locked functions: administrators get a link straight to the trial button of the Plus page; other users are asked to contact their administrator.
- Plus page: a line "In the trial: …" says what the trial includes, and a link "What has changed?" leads to the list of maintained content changes (CHANGELOG-INHALTE.md).
- README and App Store description: store link, website, licence and supported Nextcloud versions at the top.

## 0.11.2 – 2026-12-18

- Plus page: the result of an action (for example starting the trial) appears right below the status, no longer at the bottom of the page.
- Plus page: a free trial can be paused at most 5 times. The dialog for removing the key says so, and after the 5th time the page explains why the trial cannot be continued again.
- Plus page: the maintained CRA deadline profile shows a readable name instead of "cra_fristen".

## 0.11.1 – 2026-12-18

- Plus page: if you remove the key of a running free trial, you can continue the trial on the same Nextcloud until its original end date (button "Continue free trial"). The confirmation dialog says so.
- Plus page: when the free trial has already been used, the page says so and shows "Buy Plus" instead of the trial button.
- Plus page: the links "Buy Plus" and "Prices and plans" open the right shop page. The message after too many attempts no longer says "wait a minute".

## 0.11.0 – 2026-12-11

- New: channels for security vulnerabilities (EU Cyber Resilience Act, Regulation 2024/2847), separate from whistleblowing channels. Public form with product, version, steps to reproduce, impact and "is it being exploited", same encryption and anonymous return channel. Finders choose whether they may be named.
- New: vulnerability assessment per case (title, CVE, CWE, CVSS 3.1 calculator or CVSS 4.0 score, affected and fixed versions, measures), encrypted in the browser with the case key.
- New: deadline clock for actively exploited vulnerabilities and severe incidents (early warning 24 hours, notification 72 hours, final report 14 days after a fix or one month after the notification) with reminders to everyone in charge and a countdown in the navigation. Free, without Plus.
- New: fill-in aid for the single reporting platform (copy or download), CSAF 2.0 advisory download and a security.txt template (RFC 9116). Nothing is submitted to ENISA or a CSIRT by the app.
- CRA add-on (paid): more than one product, maintained deadline profile, timestamp anchors for deadline events (only a hash is sent, can be switched off).
- Plus: country profiles are kept up to date by Nexthosting. With Plus the app fetches signed, checked profiles (deadlines, deletion rules, external reporting offices, sources) once a day; the channel settings show when an updated profile is used. Without Plus or without a connection the built-in profiles apply, nothing changes for existing channels.
- New: daily proof of the processing log. Every night the app seals the log of the previous day with a hash chain (free); with Plus each seal also gets a signed timestamp from Nexthosting (only a hash value, the day and a running number are sent). Check it under Administration settings or with `occ meldestelle:nachweis`. Entries deleted after the retention period are shown as such, changed or inserted entries as a deviation. If the server cannot be reached, the app retries for up to seven days.
- The proof keeps a hash of every log entry, so a changed, inserted or back-dated entry is found even on a day where other entries were deleted. Entries may only be missing after the shortest retention period (one year). A timestamp only counts if it was issued on its day or shortly after; timestamps with an unknown key and removed timestamps are reported as a deviation (the app remembers outside the database which days were anchored). Timestamps can be switched off under Administration settings.
- Updated country profiles never shorten deletion periods or change the deletion rule; shorter periods can only be set by an administrator in the channel settings.
- The Plus page lists the maintained content packages with their state and has an "Update now" button; the box "What this app sends to us" names the extra values sent for content packages and timestamps.

## 0.10.0 – 2026-12-11

- New: diagnostic report under Administration settings → Whistleblowing Channel → Plus. It collects versions, settings and counts for support, never content of reports, names or keys, and is only shown to you. Nothing is sent automatically.
- New: anonymous usage statistics, off by default. When an administrator switches them on, the app sends version numbers and rounded counts once a week (no reports, no names, no IP address stored). Example data can be viewed before switching on; switching off deletes the local identifier.
- Country profiles, deletion log and change details now show readable names instead of internal keys. Dates follow the user's language, also in notifications and templates. English texts use English quotation marks.

## 0.9.3 – 2026-12-11

- Security review 6: disabling or removing the app never deletes data any more (the switch "delete all reports when the app is removed" is gone; use the "Delete all data" button or `occ meldestelle:daten-loeschen`). No lock per case after wrong mailbox codes (the channel limit stays, admins are notified when it applies). Deletion and protocol periods have a minimum of 1, changes need password confirmation, are logged with old and new value and announced to everyone in charge. Closing a case as outside the scope needs the deletion right and password confirmation and is announced. Hidden cases stay invisible in the annual report, register and notices. Reporters who are signed in to Nextcloud are warned that they are not anonymous.

## 0.9.2 – 2026-12-10

- Security review 5: requests to lift an exclusion are only accepted from persons who were handlers before the exclusion (also the person who excluded), request handling is locked against parallel changes, the activity log names the affected person for removed or changed roles and for shares.

## 0.9.1 – 2026-12-10

- Security review 4: excluded persons get no notices about their case, four-eyes lifting of exclusions checks the requester again and only accepts handlers who joined before the exclusion, requests can be withdrawn, new roles are announced to all handlers and admins, the activity log names the affected person.

## 0.9.0 – 2026-12-10

- Whistleblowing channel (EU directive 2019/1937): anonymous report page with and without JavaScript, encrypted in the browser, attachments cleaned of metadata, receipt confirmation, status check for reporters.
- Case list for one handler, legal profiles DE, AT, EU (further countries as unadapted profiles), templates.
- Plus: deadline monitor, anonymous two-way channel, roles (handler, deputy, reviewer, fallback), end-to-end encryption of cases, automatic deletion, register and reports, several channels.
- `occ meldestelle:check` checks the instance for anonymity risks. Settings can be delegated; "delete all data" stays with full administrators.
- License: daily check, 14 days grace without server contact, data stays readable after Plus ends.

## 0.1.0 – 2026-12-10

- Skeleton: admin section, settings page, build and test setup.
