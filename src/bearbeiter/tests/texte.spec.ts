// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
import { describe, expect, it, vi } from 'vitest'
import { aktionText, detailsText } from '../texte.ts'

vi.mock('@nextcloud/l10n', () => ({
	translate: (_app: string, text: string) => text,
}))

// Prüfung 6 Nr. 129: geänderte Lösch- und Protokollregeln stehen mit Alt- und Neuwert im Protokoll
describe('detailsText', () => {
	it('zeigt alten und neuen Wert je Schlüssel', () => {
		expect(detailsText('{"protokoll_jahre":[10,3],"loesch_regel":["frei","nach_abschluss"]}'))
			.toBe('protokoll_jahre: 10 → 3, loesch_regel: frei → nach_abschluss')
	})

	it('zeigt leere Werte als Strich', () => {
		expect(detailsText('{"protokoll_jahre":[null,5]}')).toBe('protokoll_jahre: – → 5')
	})

	it('ignoriert Fehlendes und Unlesbares', () => {
		expect(detailsText(null)).toBe('')
		expect(detailsText(undefined)).toBe('')
		expect(detailsText('kein json')).toBe('')
		expect(detailsText('[1,2]')).toBe('')
		expect(detailsText('{"x":"nur ein Wert","y":[1]}')).toBe('')
	})
})

describe('aktionText', () => {
	it('kennt den Abschluss außerhalb des Anwendungsbereichs (Nr. 130)', () => {
		expect(aktionText('ausserhalb')).toBe('Closed as outside the scope (short deletion period)')
	})
})
