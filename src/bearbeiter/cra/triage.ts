/**
 * SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Triage einer Schwachstellen-Meldung. Liegt nur verschlüsselt (Fallschlüssel) auf dem Server.
 */

export interface Triage {
	v: 1
	titel: string
	/** allgemeine Art der Schwachstelle bzw. des Vorfalls */
	zusammenfassung: string
	/** Produkt-ID aus der Kanalliste */
	produkt: string
	betroffen: string
	behoben: string
	cve: string
	cwe: string
	cwe_name: string
	cvss_version: '3.1' | '4.0'
	cvss_vektor: string
	/** bei 3.1 berechnet, bei 4.0 von Hand */
	cvss_wert: number | null
	ausgenutzt: 'ja' | 'nein' | 'unbekannt'
	/** Vorfall: Verdacht auf rechtswidrige oder böswillige Handlung */
	boeswillig: 'ja' | 'nein' | 'unbekannt'
	/** Schwere und Auswirkungen */
	auswirkung: string
	/** Angaben zu Akteuren, die die Schwachstelle ausnutzen (falls bekannt) */
	akteur: string
	/** Vorfall: Art der Bedrohung oder Ursache */
	ursache: string
	/** ergriffene Abhilfe- oder Minderungsmaßnahmen */
	massnahmen: string
	/** Maßnahmen, die Nutzer ergreifen können */
	massnahmen_nutzer: string
	/** Sicherheitsupdate oder andere Abhilfe (Abschlussbericht, Advisory) */
	update: string
	/** Mitgliedstaaten, in denen das Produkt bekanntermaßen bereitgestellt ist (ISO-3166-Kürzel) */
	staaten: string[]
	/** wie sensibel die Angaben sind */
	sensibel: string
	/** Namensnennung im Advisory (nur auf Wunsch der meldenden Person) */
	dank: string
	/** Advisory */
	kennung: string
	sprache: string
	status: 'draft' | 'interim' | 'final'
}

export const STAATEN = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK'] as const

export function leereTriage(): Triage {
	return {
		v: 1,
		titel: '',
		zusammenfassung: '',
		produkt: '',
		betroffen: '',
		behoben: '',
		cve: '',
		cwe: '',
		cwe_name: '',
		cvss_version: '3.1',
		cvss_vektor: '',
		cvss_wert: null,
		ausgenutzt: 'unbekannt',
		boeswillig: 'unbekannt',
		auswirkung: '',
		akteur: '',
		ursache: '',
		massnahmen: '',
		massnahmen_nutzer: '',
		update: '',
		staaten: [],
		sensibel: '',
		dank: '',
		kennung: '',
		sprache: 'en',
		status: 'draft',
	}
}

/** Entschlüsselte Daten auf die bekannte Form bringen (fehlende oder fremde Felder → Standard). */
export function triageLesen(roh: Record<string, unknown> | null): Triage {
	const t = leereTriage()
	if (!roh) {
		return t
	}
	const aus = t as unknown as Record<string, unknown>
	for (const schl of Object.keys(t) as (keyof Triage)[]) {
		const v = roh[schl]
		if (schl === 'staaten') {
			t.staaten = Array.isArray(v) ? v.filter((s): s is string => typeof s === 'string' && (STAATEN as readonly string[]).includes(s)) : []
		} else if (schl === 'cvss_wert') {
			t.cvss_wert = typeof v === 'number' && v >= 0 && v <= 10 ? Math.round(v * 10) / 10 : null
		} else if (schl !== 'v' && typeof v === 'string' && typeof aus[schl] === 'string') {
			aus[schl] = v
		}
	}
	if (!['3.1', '4.0'].includes(t.cvss_version)) {
		t.cvss_version = '3.1'
	}
	for (const [schl, erlaubt] of [['ausgenutzt', ['ja', 'nein', 'unbekannt']], ['boeswillig', ['ja', 'nein', 'unbekannt']], ['status', ['draft', 'interim', 'final']]] as const) {
		if (!(erlaubt as readonly string[]).includes(t[schl])) {
			aus[schl] = erlaubt[erlaubt.length === 3 && schl === 'status' ? 0 : 2]
		}
	}
	return t
}

export const CVE = /^CVE-\d{4}-\d{4,}$/
export const CWE = /^CWE-\d{1,5}$/
