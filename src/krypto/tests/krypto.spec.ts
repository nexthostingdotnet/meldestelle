// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// @vitest-environment node
import { describe, expect, it } from 'vitest'
import * as k from '../krypto.ts'
import v from './vektoren-php.json'

describe('Krypto – gleiche Ergebnisse wie PHP (lib/Service/Krypto.php)', () => {
	it('leitet aus dem Melder-Code dieselben Werte ab', async () => {
		const s = await k.sodium()
		expect(k.normalisieren(v.code)).toBe(v.code_norm)
		const c = k.ausCode(s, v.code)
		expect(c.authHash).toBe(v.auth_hash)
		expect(k.b64(s, c.pk)).toBe(v.melder_pk)
		// Kleinbuchstaben, O statt 0, Leerzeichen: gleiches Ergebnis
		expect(k.ausCode(s, v.code.toLowerCase().replace(/-/g, ' ')).authHash).toBe(v.auth_hash)
	})

	it('Base32 und Prüfwert', async () => {
		const s = await k.sodium()
		expect(k.base32(new Uint8Array([0xff, 0x00, 0x10, 0x20, 0x30]))).toBe(v.base32_ff)
		expect(k.pruefwert(s, k.unb64(s, v.pk))).toBe(v.pruefwert)
		expect(k.unbase32(v.base32_ff, 5)).toEqual(new Uint8Array([0xff, 0x00, 0x10, 0x20, 0x30]))
	})

	it('öffnet PHP-Text, PHP-Hülle und PHP-Datei', async () => {
		const s = await k.sodium()
		const schl = k.unb64(s, v.schluessel)
		expect(k.entschluesseln(s, v.text_chiffrat, schl)).toBe(v.text_klar)
		expect(k.oeffnen(s, v.huelle, k.unb64(s, v.sk))).toEqual(schl)
		const klar = k.dateiEntschluesseln(s, k.unb64(s, v.datei_chiffrat), schl)
		const hash = await crypto.subtle.digest('SHA-256', new Uint8Array(klar))
		expect(s.to_hex(new Uint8Array(hash))).toBe(v.datei_sha256)
	})

	it('Hülle für 32 Byte hat 81 Byte (wie Krypto::istHuelle)', async () => {
		const s = await k.sodium()
		const p = k.schluesselpaar(s)
		expect(k.unb64(s, k.versiegeln(s, k.neuerSchluessel(s), p.pk)).length).toBe(81)
	})

	it('Datei über mehrere Teile hin und zurück, Manipulation fällt auf', async () => {
		const s = await k.sodium()
		const schl = k.neuerSchluessel(s)
		const klar = s.randombytes_buf(k.TEIL * 2 + 123)
		const c = k.dateiVerschluesseln(s, klar, schl)
		expect(k.dateiEntschluesseln(s, c, schl)).toEqual(klar)
		const kaputt = c.slice()
		kaputt[100] = kaputt[100]! ^ 1
		expect(() => k.dateiEntschluesseln(s, kaputt, schl)).toThrow()
		// abgeschnitten (letzter Teil fehlt)
		expect(() => k.dateiEntschluesseln(s, c.subarray(0, c.length - 50), schl)).toThrow()
	}, 30000) // mehrere MB verschlüsseln: unter Last (parallele Prüfläufe) über 5 s

	it('Notfallschlüssel: Teil A + B ergeben den Schlüssel, einer allein nicht', async () => {
		const s = await k.sodium()
		const p = k.schluesselpaar(s)
		const t = k.notfallTeilen(s, p.sk)
		expect(k.notfallZusammen(t.a, t.b)).toEqual(p.sk)
		expect(k.notfallZusammen(t.a, t.a)).not.toEqual(p.sk)
	})

	it('Code-Format: 24 Zeichen, Prüfung erkennt Tippfehler-Varianten', async () => {
		const s = await k.sodium()
		const c = k.neuerCode(s)
		expect(c).toMatch(/^[0-9A-HJKMNP-TV-Z]{24}$/)
		expect(k.istCode(k.gruppiert(c).toLowerCase())).toBe(true)
		expect(k.istCode('zu-kurz')).toBe(false)
	})
})
