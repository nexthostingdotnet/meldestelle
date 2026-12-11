/**
 * SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Ausfüllhilfe für die Meldungen nach Art. 14 der Verordnung (EU) 2024/2847. Ordnet die Triage den Angaben zu, die
 * Frühwarnung, Meldung und Abschlussbericht enthalten sollen. Die App übermittelt nichts: Die Person trägt die Werte
 * selbst auf der zentralen Meldeplattform ein.
 */

import type { CraProdukt, CraStufe, CraUhr } from '../typen.ts'
import type { Triage } from './triage.ts'

export type Feld = 'hersteller' | 'koordinator' | 'produkt' | 'version' | 'beginn' | 'ausgenutzt' | 'boeswillig' | 'staaten'
	| 'zusammenfassung' | 'cvss' | 'massnahmen' | 'massnahmen_nutzer' | 'sensibel' | 'auswirkung' | 'akteur' | 'ursache'
	| 'update' | 'cve' | 'cwe'

/** Welche Angaben in welche Stufe gehören (Art. 14 Abs. 2 und 4) */
export const FELDER: Record<'schwachstelle' | 'vorfall', Record<CraStufe, Feld[]>> = {
	schwachstelle: {
		fruehwarnung: ['hersteller', 'koordinator', 'produkt', 'version', 'beginn', 'ausgenutzt', 'staaten'],
		meldung: ['zusammenfassung', 'cvss', 'massnahmen', 'massnahmen_nutzer', 'sensibel'],
		abschluss: ['auswirkung', 'akteur', 'update', 'cve', 'cwe'],
	},
	vorfall: {
		fruehwarnung: ['hersteller', 'koordinator', 'produkt', 'version', 'beginn', 'boeswillig', 'staaten'],
		meldung: ['zusammenfassung', 'massnahmen', 'massnahmen_nutzer', 'sensibel'],
		abschluss: ['auswirkung', 'ursache', 'massnahmen'],
	},
}

export interface Ausfuellhilfe {
	hinweis: string
	art: 'schwachstelle' | 'vorfall'
	koordinator: string
	stufen: { stufe: CraStufe, bis: string | null, uebermittelt: string | null, felder: { feld: Feld, wert: string }[] }[]
}

function iso(s: number | null | undefined): string | null {
	return typeof s === 'number' ? new Date(s * 1000).toISOString() : null
}

export function feldWert(feld: Feld, t: Triage, d: { hersteller: string, koordinator: string, produkt: CraProdukt | null, beginn: number | null }): string {
	switch (feld) {
	case 'hersteller': return d.hersteller
	case 'koordinator': return d.koordinator
	case 'produkt': return d.produkt ? d.produkt.name + (d.produkt.cpe ? ` (${d.produkt.cpe})` : '') : ''
	case 'version': return t.betroffen
	case 'beginn': return iso(d.beginn) ?? ''
	case 'ausgenutzt': return t.ausgenutzt
	case 'boeswillig': return t.boeswillig
	case 'staaten': return t.staaten.join(', ')
	case 'cvss': return t.cvss_vektor ? `${t.cvss_vektor}${t.cvss_wert !== null ? ` (${t.cvss_wert.toFixed(1)})` : ''}` : ''
	case 'cve': return t.cve
	case 'cwe': return t.cwe + (t.cwe_name ? ` ${t.cwe_name}` : '')
	default: return t[feld]
	}
}

/**
 * Felder aller drei Stufen mit Frist und Übermittlungszeit. Jede Stufe enthält nur ihre zusätzlichen Angaben;
 * frühere Angaben gelten weiter („soweit nicht bereits übermittelt“).
 */
export function ausfuellhilfe(t: Triage, uhr: CraUhr | null, art: 'schwachstelle' | 'vorfall', d: { hersteller: string, koordinator: string, produkt: CraProdukt | null, beginn: number | null }, hinweis: string): Ausfuellhilfe {
	const stufen = (['fruehwarnung', 'meldung', 'abschluss'] as const).map((stufe) => {
		const s = uhr?.stufen.find((x) => x.stufe === stufe)
		return {
			stufe,
			bis: iso(s?.bis),
			uebermittelt: iso(s?.erledigt),
			felder: FELDER[art][stufe].map((feld) => ({ feld, wert: feldWert(feld, t, d) })),
		}
	})
	return { hinweis, art, koordinator: d.koordinator, stufen }
}

/** Klartext für die Zwischenablage oder als .txt; beschriftung liefert die Feldnamen in der Sprache der Person. */
export function ausfuellhilfeText(a: Ausfuellhilfe, beschriftung: (x: string) => string): string {
	const z: string[] = [a.hinweis, '']
	for (const s of a.stufen) {
		z.push('== ' + beschriftung(s.stufe) + ' ==')
		if (s.bis) {
			z.push(beschriftung('bis') + ': ' + s.bis)
		}
		if (s.uebermittelt) {
			z.push(beschriftung('uebermittelt') + ': ' + s.uebermittelt)
		}
		for (const f of s.felder) {
			z.push(beschriftung(f.feld) + ': ' + (f.wert.trim() === '' ? '–' : f.wert))
		}
		z.push('')
	}
	return z.join('\n')
}
