// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
import { getCanonicalLocale, translate as t } from '@nextcloud/l10n'
import { profilName } from '../admin/profilTexte.ts'

/** Gebietsschema des Nutzers in Nextcloud (nicht das des Browsers), z. B. „de-DE“; Unbekanntes fällt auf Englisch zurück. */
export function gebietsschema(): string {
	try {
		const l = getCanonicalLocale()
		return Intl.DateTimeFormat.supportedLocalesOf([l]).length > 0 ? l : 'en'
	} catch {
		return 'en'
	}
}

export function statusText(s: string): string {
	return ({
		neu: t('meldestelle', 'New'),
		pruefung: t('meldestelle', 'Under review'),
		bearbeitung: t('meldestelle', 'In progress'),
		rueckfrage: t('meldestelle', 'Question to reporter'),
		abgeschlossen: t('meldestelle', 'Closed'),
		geloescht: t('meldestelle', 'Deleted'),
	} as Record<string, string>)[s] ?? s
}

export function eintragText(typ: string): string {
	return ({
		meldung: t('meldestelle', 'Report'),
		notiz: t('meldestelle', 'Note'),
		massnahme: t('meldestelle', 'Follow-up action'),
		an_melder: t('meldestelle', 'Message to reporter'),
		von_melder: t('meldestelle', 'Message from reporter'),
		bestaetigung: t('meldestelle', 'Confirmation of receipt'),
		protokoll: t('meldestelle', 'Record of conversation'),
		frist: t('meldestelle', 'Deadline extended'),
		sperre: t('meldestelle', 'Deletion hold'),
	} as Record<string, string>)[typ] ?? typ
}

export function rolleText(r: string): string {
	return ({
		bearbeiter: t('meldestelle', 'Case handler'),
		vertretung: t('meldestelle', 'Deputy'),
		pruefer: t('meldestelle', 'Auditor'),
		ausweich: t('meldestelle', 'Alternative contact'),
	} as Record<string, string>)[r] ?? r
}

export function fristText(art: string | null): string {
	return ({
		bestaetigung: t('meldestelle', 'Confirmation of receipt'),
		rueckmeldung: t('meldestelle', 'Feedback to reporter'),
		gespraech: t('meldestelle', 'Meeting'),
	} as Record<string, string>)[art ?? ''] ?? ''
}

export function wegText(w: string): string {
	return ({
		telefon: t('meldestelle', 'Telephone'),
		gespraech: t('meldestelle', 'In person'),
		brief: t('meldestelle', 'Letter'),
		sonstiges: t('meldestelle', 'Other'),
	} as Record<string, string>)[w] ?? w
}

export function aktionText(a: string): string {
	return ({
		eingang: t('meldestelle', 'Report received'),
		geoeffnet: t('meldestelle', 'Case opened'),
		status: t('meldestelle', 'Status changed'),
		ausserhalb: t('meldestelle', 'Closed as outside the scope (short deletion period)'),
		notiz: t('meldestelle', 'Note added'),
		nachricht: t('meldestelle', 'Message sent'),
		frist: t('meldestelle', 'Date set'),
		export: t('meldestelle', 'Case exported'),
		loeschung: t('meldestelle', 'Case deleted'),
		erfasst: t('meldestelle', 'Report recorded manually'),
		schluessel: t('meldestelle', 'Key set up'),
		freischaltung: t('meldestelle', 'Access approved'),
		umstellung: t('meldestelle', 'Switched to end-to-end encryption'),
		schluesselwechsel: t('meldestelle', 'Channel key replaced'),
		notfall: t('meldestelle', 'Emergency key used'),
		kanal: t('meldestelle', 'Channel changed'),
		rolle: t('meldestelle', 'Roles changed'),
		zustaendig: t('meldestelle', 'Responsibility changed'),
		ausschluss: t('meldestelle', 'Person excluded'),
		ausschluss_aufgehoben: t('meldestelle', 'Exclusion lifted'),
		ausschluss_antrag: t('meldestelle', 'Lifting of an exclusion requested'),
		ausschluss_antrag_zurueck: t('meldestelle', 'Request to lift an exclusion withdrawn'),
		freigabe: t('meldestelle', 'Case shared'),
		anhang: t('meldestelle', 'Attachment changed'),
		sperre: t('meldestelle', 'Deletion hold changed'),
		verlaengert: t('meldestelle', 'Deadline extended'),
		geaendert: t('meldestelle', 'Case changed'),
		schluessel_abweichung: t('meldestelle', 'Key mismatch reported'),
		ausweich: t('meldestelle', 'Alternative contact added'),
		ausweich_schluessel: t('meldestelle', 'Key of the alternative contact created'),
		cra_triage: t('meldestelle', 'Vulnerability assessment saved'),
		cra_uhr: t('meldestelle', 'Deadline clock changed'),
		cra_server: t('meldestelle', 'Timestamp anchors switched on or off'),
	} as Record<string, string>)[a] ?? a
}

/**
 * Geänderte Kanalwerte aus dem Protokoll (Prüfung 6 Nr. 129): JSON {schlüssel: [alt, neu]} → „schlüssel: alt → neu, …“.
 * Unlesbares ergibt einen leeren Text.
 */
export function detailsText(details: string | null | undefined): string {
	if (!details) {
		return ''
	}
	let d: unknown
	try {
		d = JSON.parse(details)
	} catch {
		return ''
	}
	if (typeof d !== 'object' || d === null || Array.isArray(d)) {
		return ''
	}
	const wert = (schl: string, v: unknown) => (v === null || v === undefined || v === '' ? '–' : kanalWertText(schl, v))
	return Object.entries(d as Record<string, unknown>)
		.filter((e): e is [string, unknown[]] => Array.isArray(e[1]) && e[1].length === 2)
		.map(([schl, [alt, neu]]) => `${kanalSchluesselText(schl)}: ${wert(schl, alt)} → ${wert(schl, neu)}`)
		.join(', ')
}

/** Name eines Kanalwerts (Schlüssel im Protokoll „kanal“) in Worten; Unbekanntes bleibt der Schlüssel. */
export function kanalSchluesselText(schl: string): string {
	return ({
		profil: t('meldestelle', 'Country profile'),
		bestaetigung_tage: t('meldestelle', 'Confirmation of receipt (days)'),
		bestaetigung_art: t('meldestelle', 'Confirmation of receipt (type of days)'),
		rueckmeldung_monate: t('meldestelle', 'Feedback to reporter (months)'),
		rueckmeldung_ab: t('meldestelle', 'Feedback period starts'),
		verlaengerbar_monate: t('meldestelle', 'Feedback extendable by (months)'),
		gespraech_tage: t('meldestelle', 'Meeting (days)'),
		gespraech_art: t('meldestelle', 'Meeting (type of days)'),
		loesch_regel: t('meldestelle', 'Deletion rule'),
		loesch_jahre: t('meldestelle', 'Deletion period (years)'),
		ohne_untersuchung_monate: t('meldestelle', 'Deletion without investigation (months)'),
		ausserhalb_monate: t('meldestelle', 'Deletion outside the scope (months)'),
		protokoll_jahre: t('meldestelle', 'Protocol retention (years)'),
		protokoll_ab: t('meldestelle', 'Protocol retention starts'),
		anonym_pflicht: t('meldestelle', 'Anonymous reports mandatory'),
		// CRA: Fristuhr und öffentliche Angaben des Kanals
		art: t('meldestelle', 'Kind'),
		beginn: t('meldestelle', 'Became aware'),
		massnahme: t('meldestelle', 'Fix or mitigation available'),
		fw: t('meldestelle', 'Early warning submitted'),
		mel: t('meldestelle', 'Notification submitted'),
		ab: t('meldestelle', 'Final report submitted'),
		cra_server: t('meldestelle', 'Timestamp anchors'),
		cra_produkte: t('meldestelle', 'Products'),
		cra_hersteller: t('meldestelle', 'Manufacturer'),
		cra_kontakt: t('meldestelle', 'Security contact'),
		cra_richtlinie: t('meldestelle', 'Disclosure policy'),
		cra_csaf_ns: t('meldestelle', 'CSAF namespace'),
		cra_koordinator: t('meldestelle', 'Coordinator (CSIRT)'),
	} as Record<string, string>)[schl] ?? schl
}

/** Wert eines Kanalwerts in Worten (Regeln, Tagesarten, Ja/Nein); Zahlen und Unbekanntes bleiben, wie sie sind. */
export function kanalWertText(schl: string, v: unknown): string {
	if (typeof v === 'boolean') {
		return v ? t('meldestelle', 'yes') : t('meldestelle', 'no')
	}
	if (typeof v === 'number' && ['beginn', 'massnahme', 'fw', 'mel', 'ab'].includes(schl)) {
		return zeit(v)
	}
	const s = String(v)
	switch (schl) {
	case 'art': return ({ schwachstelle: t('meldestelle', 'Actively exploited vulnerability'), vorfall: t('meldestelle', 'Severe incident') } as Record<string, string>)[s] ?? s
	case 'profil': return profilName(s, s)
	case 'loesch_regel': return loeschRegelText(s)
	case 'bestaetigung_art':
	case 'gespraech_art':
		return ({ kalender: t('meldestelle', 'calendar days'), werktage: t('meldestelle', 'working days') } as Record<string, string>)[s] ?? s
	case 'rueckmeldung_ab':
		return ({ bestaetigung: t('meldestelle', 'confirmation of receipt'), eingang: t('meldestelle', 'receipt of the report') } as Record<string, string>)[s] ?? s
	case 'protokoll_ab':
		return ({ eintrag: t('meldestelle', 'each entry'), fall_loeschung: t('meldestelle', 'deletion of the case') } as Record<string, string>)[s] ?? s
	default: return s
	}
}

/** Löschregel eines Kanals in Worten. */
export function loeschRegelText(regel: string): string {
	return ({
		frei: t('meldestelle', 'as soon as no longer needed'),
		nach_abschluss: t('meldestelle', 'after the case is closed'),
		nach_jahresende_abschluss: t('meldestelle', 'after the end of the calendar year of closing'),
		nach_letzter_verarbeitung: t('meldestelle', 'after the last processing'),
		nach_ergebnismitteilung: t('meldestelle', 'after the outcome was communicated'),
		ohne_untersuchung: t('meldestelle', 'without investigation: after a short period'),
		unbekannt: t('meldestelle', 'unknown'),
	} as Record<string, string>)[regel] ?? regel
}

/** Art einer Löschung im Löschprotokoll. */
export function loeschArtText(art: string): string {
	return ({
		auto: t('meldestelle', 'automatic'),
		hand: t('meldestelle', 'by hand'),
		ausserhalb: t('meldestelle', 'outside the scope'),
	} as Record<string, string>)[art] ?? art
}

export function datum(tag: string | null): string {
	if (!tag) {
		return '–'
	}
	const [j, m, d] = tag.split('-')
	return new Intl.DateTimeFormat(gebietsschema(), { dateStyle: 'medium' }).format(new Date(Number(j), Number(m) - 1, Number(d)))
}

export function zeit(sekunden: number): string {
	return new Intl.DateTimeFormat(gebietsschema(), { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(sekunden * 1000))
}

/** Zeit eines Eintrags: Einträge der hinweisgebenden Person sind absichtlich auf die Stunde gerundet – dort nur der Tag. */
export function eintragZeit(e: { typ: string, tag: string, zeit: number }): string {
	return e.typ === 'meldung' || e.typ === 'von_melder' ? datum(e.tag) : zeit(e.zeit)
}

export function groesse(bytes: number): string {
	return bytes < 1048576 ? `${Math.ceil(bytes / 1024)} KB` : `${(bytes / 1048576).toFixed(1)} MB`
}
