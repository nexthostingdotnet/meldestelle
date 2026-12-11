// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
import { translate as t } from '@nextcloud/l10n'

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
	const wert = (v: unknown) => (v === null || v === undefined || v === '' ? '–' : String(v))
	return Object.entries(d as Record<string, unknown>)
		.filter((e): e is [string, unknown[]] => Array.isArray(e[1]) && e[1].length === 2)
		.map(([schl, [alt, neu]]) => `${schl}: ${wert(alt)} → ${wert(neu)}`)
		.join(', ')
}

export function datum(tag: string | null): string {
	if (!tag) {
		return '–'
	}
	const [j, m, d] = tag.split('-')
	return new Date(Number(j), Number(m) - 1, Number(d)).toLocaleDateString()
}

export function zeit(sekunden: number): string {
	return new Date(sekunden * 1000).toLocaleString()
}

/** Zeit eines Eintrags: Einträge der hinweisgebenden Person sind absichtlich auf die Stunde gerundet – dort nur der Tag. */
export function eintragZeit(e: { typ: string, tag: string, zeit: number }): string {
	return e.typ === 'meldung' || e.typ === 'von_melder' ? datum(e.tag) : zeit(e.zeit)
}

export function groesse(bytes: number): string {
	return bytes < 1048576 ? `${Math.ceil(bytes / 1024)} KB` : `${(bytes / 1048576).toFixed(1)} MB`
}
