# Changelog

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
