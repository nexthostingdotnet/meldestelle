# Changelog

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
