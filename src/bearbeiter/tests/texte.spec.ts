// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
import { describe, expect, it, vi } from 'vitest'
import { profilName } from '../../admin/profilTexte.ts'
import { aktionText, detailsText, kanalWertText, loeschArtText, loeschRegelText } from '../texte.ts'

vi.mock('@nextcloud/l10n', () => ({
	translate: (_app: string, text: string) => text,
}))

// Prüfung 6 Nr. 129: geänderte Lösch- und Protokollregeln stehen mit Alt- und Neuwert im Protokoll
describe('detailsText', () => {
	it('zeigt alten und neuen Wert je Schlüssel', () => {
		expect(detailsText('{"protokoll_jahre":[10,3],"loesch_regel":["frei","nach_abschluss"]}'))
			.toBe('Protocol retention (years): 10 → 3, Deletion rule: as soon as no longer needed → after the case is closed')
	})

	it('zeigt leere Werte als Strich', () => {
		expect(detailsText('{"protokoll_jahre":[null,5]}')).toBe('Protocol retention (years): – → 5')
		expect(detailsText('{"neuer_schluessel":["a","b"]}')).toBe('neuer_schluessel: a → b')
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

describe('Kanalwerte im Protokoll in Worten', () => {
	it('übersetzt Regeln, Tagesarten und Ja/Nein, lässt Zahlen und Unbekanntes stehen', () => {
		expect(kanalWertText('loesch_regel', 'nach_abschluss')).toBe('after the case is closed')
		expect(kanalWertText('bestaetigung_art', 'werktage')).toBe('working days')
		expect(kanalWertText('anonym_pflicht', true)).toBe('yes')
		expect(kanalWertText('loesch_jahre', 3)).toBe('3')
		expect(kanalWertText('loesch_regel', 'neue_regel')).toBe('neue_regel')
	})

	it('zeigt in der Löschtabelle nie den internen Wert', () => {
		for (const r of ['frei', 'nach_abschluss', 'nach_jahresende_abschluss', 'nach_letzter_verarbeitung', 'nach_ergebnismitteilung', 'ohne_untersuchung', 'unbekannt']) {
			expect(loeschRegelText(r)).not.toBe(r)
		}
		for (const a of ['auto', 'hand', 'ausserhalb']) {
			expect(loeschArtText(a)).not.toBe(a)
		}
	})
})

describe('profilName', () => {
	it('liefert den Namen des Länderprofils; Unbekanntes bleibt der gespeicherte Name', () => {
		expect(profilName('de', 'Deutschland (HinSchG)')).toBe('Germany (HinSchG)')
		expect(profilName('eu', 'EU-Standard (Richtlinie 2019/1937)')).toBe('EU standard (Directive 2019/1937)')
		expect(profilName('xx', 'Irgendwo')).toBe('Irgendwo')
	})
})
