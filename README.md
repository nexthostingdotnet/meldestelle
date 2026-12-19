<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Whistleblowing Channel

Secure internal reporting channel for whistleblowers (EU Directive 2019/1937)

[![Licence: AGPL-3.0-or-later](https://img.shields.io/badge/licence-AGPL--3.0--or--later-blue)](LICENSE)
[![GitHub release](https://img.shields.io/github/v/release/nexthostingdotnet/meldestelle)](https://github.com/nexthostingdotnet/meldestelle/releases)
[![Nextcloud 34–35](https://img.shields.io/badge/Nextcloud-34%E2%80%9335-0082c9)](https://apps.nextcloud.com/apps/meldestelle)

- App Store: https://apps.nextcloud.com/apps/meldestelle
- Website: https://nexthosting.net/en/apps/whistleblowing
- Licence: AGPL-3.0-or-later
- Nextcloud: 34–35
- The free version sends nothing to us ([what the licence check sends](#what-the-licence-check-sends)).

App for Nextcloud by Nexthosting (nexthosting.net).

## Free and Plus

The free features work without any connection to Nexthosting. Plus is a paid subscription and is unlocked
with a key (Administration settings → Whistleblowing Channel → Plus). A 30-day trial can be started there as well.

### What the licence check sends

Without a key and without a trial this app sends nothing to us. With a key or trial it checks once a day with
lizenz.nexthosting.net (server in Germany) and sends only the key, a non-reversible identifier of this Nextcloud,
the address of this Nextcloud (host and path, in plain text, shown in your customer account), the app and Nextcloud
versions and a random number. The web server log keeps the IP address shortened for at most 7 days; the licence
database stores only a checksum of the shortened network (at most 30 days, for trials 12 months). When the trial starts it additionally sends a hash of the
address only. The licence check never sends: content, files, user names, email addresses, user counts. If our server cannot be reached,
Plus keeps working for 14 days. If Plus ends, all data stays readable and exportable.

### Maintained content and timestamps (Plus)

With Plus the app fetches **country profiles** (deadlines, deletion rules, external reporting offices, sources) from lizenz.nexthosting.net once a day. The requests use the same fields as the licence check plus the package name and the version the app already has. Each package is signed by Nexthosting; the app checks the signature, that the package is meant for this app, this Nextcloud and this key, and its form before it uses it, and keeps the last good package. If our server cannot be reached the stored package keeps working; if Plus ends the app goes back to its built-in content. Nothing you created (channels, classes, findings) is changed or removed.

The app seals the processing log every night (free, local hash chain). With Plus each daily seal also gets a **signed timestamp** from Nexthosting (can be switched off in the same section). For timestamps the app sends only the day, a running number and a hash value (SHA-256) of the log chain — never content, names or addresses — and stores the signed receipt next to the chain. If the server cannot be reached, the app retries for up to seven days. Check the proof under Administration settings → Whistleblowing Channel or with `occ meldestelle:nachweis`; `occ meldestelle:lizenz:inhalte` shows the state of the packages.

### Diagnostic report and anonymous usage statistics

Both are in the administration settings of the app (Nextcloud administrators only).

- **Diagnostic report:** a text report for support with versions, settings, background jobs and recent errors of this
  app. Names, email and web addresses, paths, contents, passwords and keys are removed. It is only shown in the
  browser to copy or download; nothing is sent automatically.
- **Anonymous usage statistics:** off by default; nothing is sent unless an administrator switches it on. "Show
  example" shows the exact data. When on, at most once a week: a random identifier created only for this (not
  derived from this Nextcloud, its address or a key; renewable), app and version, main versions of Nextcloud and PHP,
  database type, default language, Plus yes/no, the number of users and of objects of the app only as a rough range
  (for example 11-50) and which functions are set up (yes/no). Our server does not store the IP address and deletes
  the data after 13 months. Switching off stops the sending at once and deletes the identifier.

## Disabling and removing the app

Disabling or removing the app keeps all data: channels, reports, attachments, keys and logs (reports can be subject to
retention duties, and Nextcloud also disables apps during upgrades). To delete everything, use **Delete all data** in
the administration settings (administrators only) or run

```
occ meldestelle:daten-loeschen --ja-alles-loeschen
```

before removing the app.

## Development

```
npm ci && npm run build        # frontend
composer install               # PHP tools (psalm, php-cs-fixer, phpunit in vendor-bin/)
composer test:unit && composer psalm && composer cs:check
npm run lint && npm run typecheck && npm test
```

Support: support@nexthosting.net
