/**
 * SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Sicherheitshinweis als CSAF 2.0 (Profil csaf_security_advisory) aus der Triage. Rein im Browser; die App
 * veröffentlicht nichts. Das Ergebnis ist ein Entwurf, den die Person vor der Veröffentlichung prüft.
 */

import type { CraProdukt } from '../typen.ts'
import type { Triage } from './triage.ts'

import { basiswert31, schwere, vektorLesen31 } from './cvss.ts'
import { CVE, CWE } from './triage.ts'

export interface CsafDaten {
	triage: Triage
	produkt: CraProdukt | null
	hersteller: string
	/** https-Namensraum des Herausgebers */
	namensraum: string
	/** Datum der ersten Veröffentlichung (ISO), Standard: jetzt */
	datum?: string
	appVersion: string
}

export interface CsafFehler { feld: string }

const AFFECTED = 'CSAFPID-0001'
const FIXED = 'CSAFPID-0002'

function istHttps(v: string): boolean {
	return /^https:\/\/[^\s<>"\\]+$/.test(v)
}

/** Fehlende Pflichtangaben für ein gültiges CSAF-Dokument. */
export function csafPruefen(d: CsafDaten): CsafFehler[] {
	const f: CsafFehler[] = []
	if (d.triage.titel.trim() === '') {
		f.push({ feld: 'titel' })
	}
	if (d.triage.zusammenfassung.trim() === '') {
		f.push({ feld: 'zusammenfassung' })
	}
	if (d.hersteller.trim() === '') {
		f.push({ feld: 'hersteller' })
	}
	if (!istHttps(d.namensraum.trim())) {
		f.push({ feld: 'namensraum' })
	}
	if (!d.produkt) {
		f.push({ feld: 'produkt' })
	}
	if (d.triage.betroffen.trim() === '') {
		f.push({ feld: 'betroffen' })
	}
	if (!/^[\S](.*[\S])?$/.test(d.triage.kennung.trim())) {
		f.push({ feld: 'kennung' })
	}
	return f
}

/** CSAF-Dokument; vorher csafPruefen() aufrufen, sonst fehlen Pflichtfelder. */
export function csafBauen(d: CsafDaten): Record<string, unknown> {
	const t = d.triage
	const jetzt = d.datum ?? new Date().toISOString().replace(/\.\d{3}Z$/, 'Z')
	const produktName = d.produkt?.name ?? ''
	const betroffenName = `${produktName} ${t.betroffen.trim()}`.trim()
	const helfer = d.produkt?.cpe ? { product_identification_helper: { cpe: d.produkt.cpe } } : {}
	const versionen: Record<string, unknown>[] = [{
		category: 'product_version_range',
		name: t.betroffen.trim(),
		product: { name: betroffenName, product_id: AFFECTED, ...helfer },
	}]
	const behoben = t.behoben.trim()
	if (behoben !== '') {
		versionen.push({
			category: 'product_version',
			name: behoben,
			product: { name: `${produktName} ${behoben}`.trim(), product_id: FIXED },
		})
	}

	const notizen: Record<string, unknown>[] = [{ category: 'description', title: 'Description', text: t.zusammenfassung.trim() }]
	if (t.auswirkung.trim() !== '') {
		notizen.push({ category: 'details', title: 'Impact', text: t.auswirkung.trim() })
	}
	const schwachstelle: Record<string, unknown> = {
		title: t.titel.trim(),
		notes: notizen,
		product_status: behoben !== '' ? { known_affected: [AFFECTED], fixed: [FIXED] } : { known_affected: [AFFECTED] },
	}
	if (CVE.test(t.cve.trim())) {
		schwachstelle.cve = t.cve.trim()
	}
	if (CWE.test(t.cwe.trim()) && t.cwe_name.trim() !== '') {
		schwachstelle.cwe = { id: t.cwe.trim(), name: t.cwe_name.trim() }
	}
	const v31 = t.cvss_version === '3.1' ? vektorLesen31(t.cvss_vektor) : null
	if (v31) {
		const wert = basiswert31(v31)
		schwachstelle.scores = [{
			products: [AFFECTED],
			cvss_v3: {
				version: '3.1',
				vectorString: t.cvss_vektor.trim().replace(/^CVSS:3\.0/, 'CVSS:3.1'),
				baseScore: wert,
				baseSeverity: schwere(wert),
			},
		}]
	} else if (t.cvss_version === '4.0' && t.cvss_vektor.trim() !== '') {
		// CSAF 2.0 kennt kein cvss_v4: Vektor und Wert als Notiz
		notizen.push({ category: 'other', title: 'CVSS v4.0', text: `${t.cvss_vektor.trim()}${t.cvss_wert !== null ? ` (base score ${t.cvss_wert.toFixed(1)})` : ''}` })
	}
	const abhilfe: Record<string, unknown>[] = []
	if (t.update.trim() !== '') {
		abhilfe.push({ category: 'vendor_fix', details: t.update.trim(), product_ids: [AFFECTED] })
	}
	if (t.massnahmen_nutzer.trim() !== '') {
		abhilfe.push({ category: 'mitigation', details: t.massnahmen_nutzer.trim(), product_ids: [AFFECTED] })
	}
	if (abhilfe.length) {
		schwachstelle.remediations = abhilfe
	}
	if (t.ausgenutzt === 'ja') {
		schwachstelle.threats = [{ category: 'exploit_status', details: 'Active exploitation of this vulnerability is known.', product_ids: [AFFECTED] }]
	}

	const dokument: Record<string, unknown> = {
		category: 'csaf_security_advisory',
		csaf_version: '2.0',
		lang: /^[a-z]{2}$/.test(t.sprache) ? t.sprache : 'en',
		title: t.titel.trim(),
		publisher: { category: 'vendor', name: d.hersteller.trim(), namespace: d.namensraum.trim() },
		notes: [{ category: 'summary', title: 'Summary', text: t.zusammenfassung.trim() }],
		tracking: {
			id: t.kennung.trim(),
			status: t.status,
			version: t.status === 'draft' ? '0.1.0' : '1',
			initial_release_date: jetzt,
			current_release_date: jetzt,
			revision_history: [{ date: jetzt, number: t.status === 'draft' ? '0.1.0' : '1', summary: 'Initial version' }],
			generator: { date: jetzt, engine: d.appVersion ? { name: 'Meldestelle', version: d.appVersion } : { name: 'Meldestelle' } },
		},
	}
	if (t.dank.trim() !== '') {
		dokument.acknowledgments = [{ names: [t.dank.trim()], summary: 'reporting this vulnerability' }]
	}
	return {
		document: dokument,
		product_tree: {
			branches: [{
				category: 'vendor',
				name: d.hersteller.trim(),
				branches: [{ category: 'product_name', name: produktName, branches: versionen }],
			}],
		},
		vulnerabilities: [schwachstelle],
	}
}

/** Dateiname nach CSAF-Konvention: Kennung klein, andere Zeichen als a–z, 0–9, + und - werden zu _. */
export function csafDateiname(kennung: string): string {
	return (kennung.trim().toLowerCase().replace(/[^+\-a-z0-9]+/g, '_') || 'advisory') + '.json'
}
