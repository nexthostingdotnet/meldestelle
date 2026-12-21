// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.5.1 – erzeugt aus pakete/lizenz/ui/plusTexte.ts, nicht hier ändern (node ops/lizenz-kopieren.mjs)
//
// Ein Satz je Fehler- bzw. Ablehnungsgrund (Quelltexte Englisch, übersetzt über l10n-quelle). Gründe siehe
// docs/SCHNITTSTELLE.md (grund) und LizenzFehler im PHP-Teil.
import { getCanonicalLocale, t } from '@nextcloud/l10n'

/** Technischer oder lokaler Fehler einer Aktion bzw. letzter Fehler der Hintergrundprüfung. */
export function fehlerText(grund: string): string {
	switch (grund) {
	case 'format':
		return t('meldestelle', 'This does not look like a license key. Please copy it again from your customer area.')
	case 'pruefzeichen':
		return t('meldestelle', 'This key contains a typo. Please check it character by character or copy it again.')
	case 'falsche_app':
		return t('meldestelle', 'This key belongs to a different app.')
	case 'kein_schluessel':
		return t('meldestelle', 'No license key is stored.')
	case 'schluessel_vorhanden':
		return t('meldestelle', 'A license key is already stored. A trial is only possible without a key.')
	case 'gedrosselt':
	case 'server_429':
		return t('meldestelle', 'Too many attempts right now. Please try again later.')
	case 'sodium_fehlt':
		return t('meldestelle', 'The PHP extension sodium is missing on this server, so license answers cannot be verified.')
	case 'netz':
		return t('meldestelle', 'Our license server could not be reached.')
	case 'server_5xx':
		return t('meldestelle', 'Our license server reported an internal error.')
	case 'server_antwort':
	case 'antwort_ungueltig':
	case 'veraltet':
		return t('meldestelle', 'The answer of the license server could not be verified. Nothing was changed.')
	case 'test_ohne_schluessel':
		return t('meldestelle', 'The license server did not send a trial key. Nothing was changed.')
	default:
		return t('meldestelle', 'The action failed. Nothing was changed.')
	}
}

/** Signierte Ablehnung des Lizenzservers (gueltig=false). */
export function ablehnungText(grund: string): string {
	switch (grund) {
	case 'unbekannt':
		return t('meldestelle', 'Our license server does not know this key.')
	case 'abgelaufen':
		return t('meldestelle', 'This license has ended.')
	case 'gesperrt':
		return t('meldestelle', 'This license is blocked, usually because of an unpaid invoice.')
	case 'instanz_belegt':
		return t('meldestelle', 'This key is already in use on another Nextcloud. One key works on one Nextcloud.')
	case 'umzug_limit':
		return t('meldestelle', 'This key has been moved too often within one year. Please contact our support.')
	case 'falsche_app':
		return t('meldestelle', 'This key belongs to a different app.')
	case 'test_verbraucht':
		return t('meldestelle', 'The free trial has already been used for this Nextcloud.')
	case 'test_fortsetzen_max':
		// Lizenzserver: test_verbraucht mit Hinweis fortsetzen_max (nur für die eigene Nextcloud)
		return t('meldestelle', 'The free trial was paused and continued 5 times already, so it cannot be continued again. You can buy Plus in our shop.')
	default:
		return t('meldestelle', 'Our license server did not accept this key.')
	}
}

/** Hinweis aus Lizenz::hinweis(). */
export function hinweisText(hinweis: string): string {
	switch (hinweis) {
	case 'systemzeit':
		return t('meldestelle', 'The clock of this server is behind the time of the last license answer. Please check the system time.')
	case 'speicher_ungueltig':
		return t('meldestelle', 'The stored license answer could not be verified. Please check the license again.')
	case 'wird_geprueft':
		return t('meldestelle', 'The license is being checked. Plus starts again as soon as our license server has answered.')
	case 'instanz_geaendert':
		return t('meldestelle', 'The address or installation of this Nextcloud has changed. Plus is paused until the next license check.')
	case 'umzug_laeuft':
		return t('meldestelle', 'This license is moving to another Nextcloud. Plus stays on here only until the end of the transition period.')
	case 'instanz_wechselt':
		return t('meldestelle', 'This key switches back and forth between Nextcloud servers. We informed the buyer of the license.')
	case 'instanz_doppelt':
		return t('meldestelle', 'Two installations seem to share this key (for example a copy or a restored backup). We informed the buyer of the license.')
	case 'zahlung_offen':
		return t('meldestelle', 'An invoice for this license is open. Please pay it so that Plus is not paused.')
	case 'update_empfohlen':
		return t('meldestelle', 'Please update this app soon.')
	default:
		return ''
	}
}

/** Anzeigename eines Inhaltspakets; unbekannte Pakete mit ihrem Namen */
export function inhaltName(paket: string): string {
	switch (paket) {
	case 'laenderprofile': return t('meldestelle', 'Country profiles')
	case 'codelisten': return t('meldestelle', 'Code lists')
	case 'aufbewahrung': return t('meldestelle', 'Retention suggestions')
	case 'cra_fristen': return t('meldestelle', 'CRA reporting deadlines')
	case 'regelstand': return t('meldestelle', 'Rule status')
	case 'warnungen': return t('meldestelle', 'Security warnings')
	default: return paket
	}
}

/** Pakete ohne mitgelieferten Stand, auf den die App zurückfallen könnte (dort nicht von „mitgelieferten Inhalten“ sprechen) */
const OHNE_EINGEBAUTEN_STAND = ['warnungen', 'codelisten', 'it_sicherheit', 'phishing', 'datenschutz', 'nis2_leitung']

/** Zustand eines Inhaltspakets in einem Satz */
export function inhaltZustand(i: { paket?: string, zustand: string, version: number | null, stand: string | null }): string {
	if (OHNE_EINGEBAUTEN_STAND.includes(i.paket ?? '')) {
		switch (i.zustand) {
		case 'abgelaufen': return t('meldestelle', 'not renewed for too long')
		case 'ohne_plus': return t('meldestelle', 'not included')
		case 'aktuell':
		case 'veraltet':
		case 'ungueltig': break
		default: return t('meldestelle', 'not fetched yet')
		}
	}
	const werte = { version: String(i.version ?? ''), stand: datum(i.stand) }
	switch (i.zustand) {
	case 'aktuell': return t('meldestelle', 'up to date (version {version} of {stand})', werte)
	case 'veraltet': return t('meldestelle', 'in use (version {version} of {stand}), a newer check is due', werte)
	case 'abgelaufen': return t('meldestelle', 'not renewed for too long, the built-in content is used')
	case 'ohne_plus': return t('meldestelle', 'not included, the built-in content is used')
	case 'ungueltig': return t('meldestelle', 'stored copy failed the check, it will be fetched again')
	default: return t('meldestelle', 'not fetched yet, the built-in content is used')
	}
}

export function datum(iso: string | null): string {
	if (iso === null) {
		return ''
	}
	return new Date(iso).toLocaleDateString(getCanonicalLocale(), { day: 'numeric', month: 'long', year: 'numeric' })
}

export function datumZeit(iso: string | null): string {
	if (iso === null) {
		return ''
	}
	return new Date(iso).toLocaleString(getCanonicalLocale(), { day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' })
}

/** Ganze Tage von jetzt bis iso, aufgerundet (Test läuft „noch 1 Tag“ bis zur letzten Sekunde). */
export function tageBis(iso: string | null, jetzt: string): number {
	if (iso === null) {
		return 0
	}
	return Math.max(0, Math.ceil((Date.parse(iso) - Date.parse(jetzt)) / 86400000))
}

/** Store-Seite der App mit Anker auf die Bewertungen (am 19.12. geprüft; bewerten geht dort nur angemeldet). */
export const STORE_BEWERTUNG = 'https://apps.nextcloud.com/apps/meldestelle#comments'
/** Fehler melden: Issues im öffentlichen Repository der App */
export const GITHUB_ISSUES = 'https://github.com/nexthostingdotnet/meldestelle/issues'
/** Öffentliche Änderungsliste der gepflegten Inhalte (CHANGELOG-INHALTE.md im Repository der App) */
export const INHALTE_AENDERUNGEN = 'https://github.com/nexthostingdotnet/meldestelle/blob/HEAD/CHANGELOG-INHALTE.md'

type Werte = Record<string, number>

const zahl = (w: Werte, k: string): string => String(w[k] ?? 0)

/**
 * Satz „Im Test …“ je App (Beschluss Reichweite 19.12., 1.5). Die Zahlen kommen vom Server (Stufe „test“ aus dem
 * Lizenzkatalog der App), nie fest im Text. E-Rechnung: Prüfdienst nur mit Freigabe des Lizenzservers (J1).
 */
const IM_TEST: Record<string, (w: Werte) => string> = {
	meldestelle: (w) => t('meldestelle', 'In the trial: all Plus functions except the CRA add-on, up to {n} active reporting channels.', { n: zahl(w, 'n') }),
	// Prüfdienst nur, wenn der Lizenzserver ihn im Test freigibt (J1, Wert pruefungen nur dann gesetzt)
	erechnung: (w) => w.pruefungen
		? t('meldestelle', 'In the trial: filing, approval, export, EN 16931 check up to {n} a day.', { n: zahl(w, 'pruefungen') })
		: t('meldestelle', 'In the trial: filing, approval, export.'),
	mailarchiv: (w) => t('meldestelle', 'In the trial: up to {n} mailboxes and {gb} GB file archive.', { n: zahl(w, 'n'), gb: zahl(w, 'gb') }),
	nis2cockpit: (w) => t('meldestelle', 'In the trial: all content packages, up to {n} people with a role.', { n: zahl(w, 'n') }),
	unterweisung: (w) => t('meldestelle', 'In the trial: up to {n} employees and the content packages.', { n: zahl(w, 'n') }),
}

export function imTestTextFuer(app: string, werte: Werte | undefined): string {
	const f = IM_TEST[app]
	return f ? f(werte ?? {}) : ''
}

export function imTestText(werte: Werte | undefined): string {
	return imTestTextFuer('meldestelle', werte)
}

/** Name der App für die Bewertungskarte (wie im App Store) */
const APP_ID = 'meldestelle'

const APP_NAMEN: Record<string, () => string> = {
	meldestelle: () => t('meldestelle', 'Whistleblowing Channel'),
	erechnung: () => t('meldestelle', 'E-Invoice Inbox'),
	mailarchiv: () => t('meldestelle', 'Mail Archive'),
	nis2cockpit: () => t('meldestelle', 'NIS2 Cockpit'),
	unterweisung: () => t('meldestelle', 'Staff Briefings & Policies'),
}

export function appAnzeigename(): string {
	const f = APP_NAMEN[APP_ID]
	return f ? f() : 'meldestelle'
}
