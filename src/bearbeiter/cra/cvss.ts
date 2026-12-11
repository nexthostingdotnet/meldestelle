/**
 * SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * CVSS-Basiswert nach Spezifikation 3.1 (FIRST), rein im Browser. CVSS 4.0 wird nur auf die Form geprüft; den Wert
 * trägt die Person selbst ein (die 4.0-Berechnung braucht die große Makrovektor-Tabelle von FIRST).
 */

export type Schwere = 'NONE' | 'LOW' | 'MEDIUM' | 'HIGH' | 'CRITICAL'

export const METRIKEN_31 = {
	AV: ['N', 'A', 'L', 'P'],
	AC: ['L', 'H'],
	PR: ['N', 'L', 'H'],
	UI: ['N', 'R'],
	S: ['U', 'C'],
	C: ['H', 'L', 'N'],
	I: ['H', 'L', 'N'],
	A: ['H', 'L', 'N'],
} as const

export type Metrik31 = keyof typeof METRIKEN_31
export type Vektor31 = { [M in Metrik31]: (typeof METRIKEN_31)[M][number] }

const AV = { N: 0.85, A: 0.62, L: 0.55, P: 0.2 }
const AC = { L: 0.77, H: 0.44 }
const UI = { N: 0.85, R: 0.62 }
const CIA = { H: 0.56, L: 0.22, N: 0 }

/** Aufrunden auf eine Nachkommastelle wie in Anhang A der Spezifikation 3.1 (ohne Gleitkomma-Fehler). */
export function aufrunden(x: number): number {
	const ganz = Math.round(x * 100000)
	return ganz % 10000 === 0 ? ganz / 100000 : (Math.floor(ganz / 10000) + 1) / 10
}

export function schwere(wert: number): Schwere {
	if (wert <= 0) {
		return 'NONE'
	}
	if (wert < 4) {
		return 'LOW'
	}
	if (wert < 7) {
		return 'MEDIUM'
	}
	return wert < 9 ? 'HIGH' : 'CRITICAL'
}

export function basiswert31(v: Vektor31): number {
	const geaendert = v.S === 'C'
	const pr = v.PR === 'N' ? 0.85 : v.PR === 'L' ? (geaendert ? 0.68 : 0.62) : (geaendert ? 0.5 : 0.27)
	const iss = 1 - (1 - CIA[v.C]) * (1 - CIA[v.I]) * (1 - CIA[v.A])
	const auswirkung = geaendert ? 7.52 * (iss - 0.029) - 3.25 * Math.pow(iss - 0.02, 15) : 6.42 * iss
	const ausnutzbarkeit = 8.22 * AV[v.AV] * AC[v.AC] * pr * UI[v.UI]
	if (auswirkung <= 0) {
		return 0
	}
	return geaendert ? aufrunden(Math.min(1.08 * (auswirkung + ausnutzbarkeit), 10)) : aufrunden(Math.min(auswirkung + ausnutzbarkeit, 10))
}

export function vektorText31(v: Vektor31): string {
	return 'CVSS:3.1/' + (Object.keys(METRIKEN_31) as Metrik31[]).map((m) => `${m}:${v[m]}`).join('/')
}

/** CVSS:3.1- (oder 3.0-)Vektor lesen; nur Basismetriken, jede genau einmal. Sonst null. */
export function vektorLesen31(text: string): Vektor31 | null {
	const teile = text.trim().split('/')
	if (!/^CVSS:3\.[01]$/.test(teile.shift() ?? '')) {
		return null
	}
	const aus: Partial<Record<Metrik31, string>> = {}
	for (const t of teile) {
		const [m, w] = t.split(':')
		if (!m || !w || !(m in METRIKEN_31) || aus[m as Metrik31] !== undefined) {
			return null
		}
		if (!(METRIKEN_31[m as Metrik31] as readonly string[]).includes(w)) {
			return null
		}
		aus[m as Metrik31] = w
	}
	return (Object.keys(METRIKEN_31) as Metrik31[]).every((m) => aus[m] !== undefined) ? aus as Vektor31 : null
}

const V4 = /^CVSS:4\.0\/AV:[NALP]\/AC:[LH]\/AT:[NP]\/PR:[NLH]\/UI:[NPA]\/VC:[HLN]\/VI:[HLN]\/VA:[HLN]\/SC:[HLN]\/SI:[HLN]\/SA:[HLN](\/[A-Z]{1,3}:[A-Z]{1,2})*$/

/** Form eines CVSS-4.0-Vektors (Basismetriken in fester Reihenfolge, danach optionale weitere). */
export function istVektor40(text: string): boolean {
	return V4.test(text.trim())
}
