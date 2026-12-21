// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// @vitest-environment node
import type { Kanal } from '../typen.ts'

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as k from '../../krypto/krypto.ts'
import * as schl from '../schluessel.ts'

// vi.hoisted/vi.mock laufen vor den Imports: schluessel.ts bekommt die Attrappe
const api = vi.hoisted(() => ({
	holen: vi.fn(),
	senden: vi.fn(),
}))
vi.mock('../api.ts', () => api)

const KDF_TEST = 'argon2id13:1:1048576'

function kanal(id: number, pk: string, gen = 1, pkAw: string | null = null): Kanal {
	return { id, pk, gen, pk_aw: pkAw, gen_aw: 1, ort: 'bearbeiter', ort_aw: null } as unknown as Kanal
}

/** Eigenes Schlüsselpaar wie /api/schluessel es liefert (mit leichter KDF für den Test). */
async function meinSchluessel(passwort: string, pkUeberschreiben?: Uint8Array) {
	const s = await k.sodium()
	const paar = k.schluesselpaar(s)
	const salz = k.neuesSalz(s)
	return {
		paar,
		antwort: {
			pk: k.b64(s, pkUeberschreiben ?? paar.pk),
			sk_verschl: k.verschluesseln(s, paar.sk, k.passwortSchluessel(s, passwort, salz, KDF_TEST)),
			salz,
			kdf: KDF_TEST,
			sk_wiederherst: k.verschluesseln(s, paar.sk, k.wiederherstellungsSchluessel(s, 'AAAA')),
		},
	}
}

describe('Schlüssel im Browser – Abgleich mit den öffentlichen Schlüsseln (H1/H2)', () => {
	beforeEach(() => {
		schl.sperren()
		schl.kanaeleMerken([])
		api.holen.mockReset()
		api.senden.mockReset()
		api.senden.mockResolvedValue({ ok: true })
	})

	it('Prüfwert wird im Browser aus dem pk berechnet, nicht vom Server übernommen', async () => {
		const s = await k.sodium()
		const p = k.schluesselpaar(s)
		expect(await schl.pruefwertVon(k.b64(s, p.pk))).toBe(k.pruefwert(s, p.pk))
		expect(await schl.pruefwertVon(null)).toBeNull()
		expect(await schl.pruefwertVon('kaputt!')).toBeNull()
		expect(await schl.pruefwertVon(k.b64(s, new Uint8Array(16)))).toBeNull()
	})

	it('Entsperren: eigener Prüfwert kommt aus dem privaten Schlüssel', async () => {
		const s = await k.sodium()
		const m = await meinSchluessel('geheimes-passwort')
		api.holen.mockResolvedValue(m.antwort)
		expect(await schl.eigenerPruefwert()).toBeNull()
		expect(await schl.entsperren('geheimes-passwort')).toBe(true)
		expect(await schl.eigenerPruefwert()).toBe(k.pruefwert(s, m.paar.pk))
		expect(await schl.eigenerPk()).toEqual(m.paar.pk)
	})

	it('Entsperren bricht ab, wenn der gespeicherte pk nicht zum privaten Schlüssel passt, und meldet es', async () => {
		const s = await k.sodium()
		const fremd = k.schluesselpaar(s)
		const m = await meinSchluessel('geheimes-passwort', fremd.pk)
		schl.kanaeleMerken([kanal(4, k.b64(s, k.schluesselpaar(s).pk))])
		api.holen.mockResolvedValue(m.antwort)
		await expect(schl.entsperren('geheimes-passwort')).rejects.toThrow('abweichung_eigen')
		expect(schl.entsperrt.value).toBe(false)
		expect(api.senden).toHaveBeenCalledWith('post', '/api/kanal/4/abweichung', { zweck: 'kanal' })
	})

	it('falsches Passwort: false, keine Meldung', async () => {
		const m = await meinSchluessel('geheimes-passwort')
		api.holen.mockResolvedValue(m.antwort)
		expect(await schl.entsperren('falsch')).toBe(false)
		expect(api.senden).not.toHaveBeenCalled()
	})

	it('Kanalschlüssel (Server-Modus) wird angenommen, wenn er zum pk passt', async () => {
		const s = await k.sodium()
		const kn = k.schluesselpaar(s)
		schl.kanaeleMerken([kanal(1, k.b64(s, kn.pk))])
		api.holen.mockResolvedValue({ ort: 'server', gen: 1, pk: k.b64(s, kn.pk), sk: k.b64(s, kn.sk) })
		expect(await schl.kanalSk(1, 'kanal')).toEqual(kn.sk)
		expect(api.senden).not.toHaveBeenCalled()
	})

	it('Ende-zu-Ende: getauschter pk_kanal (DB) fällt beim Öffnen auf → Abbruch, Meldung an den Server', async () => {
		const s = await k.sodium()
		const m = await meinSchluessel('geheimes-passwort')
		api.holen.mockResolvedValueOnce(m.antwort)
		await schl.entsperren('geheimes-passwort')
		const echt = k.schluesselpaar(s)
		const angreifer = k.schluesselpaar(s)
		// der Admin hat in ms_kanal.pk_kanal seinen Schlüssel eingetragen; die Hülle enthält weiter den echten
		schl.kanaeleMerken([kanal(2, k.b64(s, angreifer.pk))])
		api.holen.mockResolvedValue({ ort: 'bearbeiter', gen: 1, pk: k.b64(s, angreifer.pk), huelle: k.versiegeln(s, echt.sk, m.paar.pk) })
		await expect(schl.kanalSk(2, 'kanal')).rejects.toThrow('abweichung')
		expect(api.senden).toHaveBeenCalledWith('post', '/api/kanal/2/abweichung', { zweck: 'kanal' })
		// nur einmal je Seite melden
		await expect(schl.kanalSk(2, 'kanal')).rejects.toThrow('abweichung')
		expect(api.senden).toHaveBeenCalledTimes(1)
	})

	it('Server-Modus: mitgeliefertes sk passt nicht zum pk → Abbruch', async () => {
		const s = await k.sodium()
		const kn = k.schluesselpaar(s)
		const anderes = k.schluesselpaar(s)
		api.holen.mockResolvedValue({ ort: 'server', gen: 3, pk: k.b64(s, kn.pk), sk: k.b64(s, anderes.sk) })
		await expect(schl.kanalSk(9, 'ausweich')).rejects.toThrow('abweichung')
		expect(api.senden).toHaveBeenCalledWith('post', '/api/kanal/9/abweichung', { zweck: 'ausweich' })
	})

	it('pk der Schlüssel-Antwort weicht von /api/start (gleiche Generation) ab → Abbruch', async () => {
		const s = await k.sodium()
		const kn = k.schluesselpaar(s)
		schl.kanaeleMerken([kanal(5, k.b64(s, k.schluesselpaar(s).pk), 2)])
		api.holen.mockResolvedValue({ ort: 'server', gen: 2, pk: k.b64(s, kn.pk), sk: k.b64(s, kn.sk) })
		await expect(schl.kanalSk(5, 'kanal')).rejects.toThrow('abweichung')
	})

	it('neue Generation seit /api/start (Schlüsselwechsel eines anderen): kein Fehlalarm', async () => {
		const s = await k.sodium()
		const kn = k.schluesselpaar(s)
		schl.kanaeleMerken([kanal(6, k.b64(s, k.schluesselpaar(s).pk), 1)])
		api.holen.mockResolvedValue({ ort: 'server', gen: 2, pk: k.b64(s, kn.pk), sk: k.b64(s, kn.sk) })
		expect(await schl.kanalSk(6, 'kanal')).toEqual(kn.sk)
		expect(api.senden).not.toHaveBeenCalled()
	})

	it('Ausweichstelle einrichten: Schlüssel entsteht im Browser, Hülle für den eigenen (nachgerechneten) pk', async () => {
		const s = await k.sodium()
		const m = await meinSchluessel('geheimes-passwort')
		api.holen.mockResolvedValueOnce(m.antwort)
		await schl.entsperren('geheimes-passwort')
		const teile = await schl.ausweichEinrichten(3)
		expect(api.senden).toHaveBeenCalledTimes(1)
		const [verb, pfad, daten] = api.senden.mock.calls[0] as [string, string, { pk: string, huelle: string, notfall_pk: string, notfall_huelle: string }]
		expect(verb).toBe('post')
		expect(pfad).toBe('/api/kanal/3/ausweich-schluessel')
		expect(Object.keys(daten).sort()).toEqual(['huelle', 'notfall_huelle', 'notfall_pk', 'pk'])
		// eigener Schlüssel öffnet die Hülle, der private Ausweich-Schlüssel passt zum gesendeten pk
		const sk = k.oeffnen(s, daten.huelle, m.paar.sk)
		expect(await schl.passtZu(sk, daten.pk)).toBe(true)
		// Notfall-Teile öffnen die Notfall-Hülle
		expect(k.oeffnen(s, daten.notfall_huelle, k.notfallZusammen(teile.a, teile.b))).toEqual(sk)
	})

	it('Ausweichstelle einrichten ohne entsperrten Schlüssel: gesperrt', async () => {
		await expect(schl.ausweichEinrichten(3)).rejects.toThrow('gesperrt')
		expect(api.senden).not.toHaveBeenCalled()
	})
})

describe('Prüfung 2 Nr. 11 und 12: Versiegeln nur an im Browser geprüfte Schlüssel', () => {
	beforeEach(() => {
		schl.sperren()
		schl.kanaeleMerken([])
		api.holen.mockReset()
		api.senden.mockReset()
	})

	it('Nr. 11: getauschter Kollegen-Schlüssel zeigt den Prüfwert des Angreifers; Abbrechen versiegelt nichts', async () => {
		const s = await k.sodium()
		const m = await meinSchluessel('geheimes-passwort')
		api.holen.mockResolvedValue(m.antwort)
		await schl.entsperren('geheimes-passwort')
		const bert = k.schluesselpaar(s)
		const angreifer = k.schluesselpaar(s)
		let gezeigt: schl.GeprueftEmpfaenger[] = []
		const erg = await schl.empfaengerPruefen(
			[{ user_id: 'anna', pk: k.b64(s, m.paar.pk) }, { user_id: 'bert', pk: k.b64(s, angreifer.pk) }],
			true,
			async (liste) => {
				gezeigt = liste
				return false
			},
		)
		expect(erg).toBeNull()
		const b = gezeigt.find((e) => e.user_id === 'bert')!
		expect(b.pw).toBe(k.pruefwert(s, angreifer.pk))
		expect(b.pw).not.toBe(k.pruefwert(s, bert.pk))
		expect(gezeigt.find((e) => e.user_id === 'anna')?.eigen).toBe(true)
	})

	it('Nr. 11: nach dem Ja wird genau an die gezeigten Schlüssel versiegelt', async () => {
		const s = await k.sodium()
		const m = await meinSchluessel('geheimes-passwort')
		api.holen.mockResolvedValue(m.antwort)
		await schl.entsperren('geheimes-passwort')
		const bert = k.schluesselpaar(s)
		const erg = await schl.empfaengerPruefen([{ user_id: 'anna', pk: k.b64(s, m.paar.pk) }, { user_id: 'bert', pk: k.b64(s, bert.pk) }], true, async () => true)
		expect(erg?.map((e) => e.user_id)).toEqual(['anna', 'bert'])
		const geheim = s.randombytes_buf(32)
		const huelle = k.versiegeln(s, geheim, erg![1]!.pk)
		expect(k.oeffnen(s, huelle, bert.sk)).toEqual(geheim)
	})

	it('Nr. 11: eigener Eintrag mit fremdem Schlüssel → abweichung_eigen, ohne Rückfrage', async () => {
		const s = await k.sodium()
		const m = await meinSchluessel('geheimes-passwort')
		api.holen.mockResolvedValue(m.antwort)
		await schl.entsperren('geheimes-passwort')
		const frage = vi.fn(async () => true)
		await expect(schl.empfaengerPruefen([{ user_id: 'anna', pk: k.b64(s, k.schluesselpaar(s).pk) }], true, frage)).rejects.toThrow('abweichung_eigen')
		expect(frage).not.toHaveBeenCalled()
	})

	it('Nr. 12: Freigabe zeigt den Prüfwert des gelieferten Schlüssels; kaputter Schlüssel wird abgelehnt', async () => {
		const s = await k.sodium()
		const dritter = k.schluesselpaar(s)
		const frage = vi.fn(async (liste: schl.GeprueftEmpfaenger[]) => liste[0]!.pw === k.pruefwert(s, dritter.pk))
		const erg = await schl.empfaengerPruefen([{ user_id: 'dora', pk: k.b64(s, dritter.pk) }], false, frage)
		expect(erg?.[0]?.pk).toEqual(dritter.pk)
		const nein = await schl.empfaengerPruefen([{ user_id: 'dora', pk: k.b64(s, k.schluesselpaar(s).pk) }], false, frage)
		expect(nein).toBeNull()
		await expect(schl.empfaengerPruefen([{ user_id: 'dora', pk: k.b64(s, new Uint8Array(16)) }], false, frage)).rejects.toThrow('empfaenger')
	})
})

describe('Prüfung 3 Nr. 80 und 83: Prüfwerte merken, doppelte Personen, Von-Hand-Erfassung', () => {
	const speicher = new Map<string, string>()
	beforeEach(() => {
		schl.sperren()
		schl.kanaeleMerken([])
		api.holen.mockReset()
		api.senden.mockReset()
		api.senden.mockResolvedValue({ ok: true })
		speicher.clear()
		vi.stubGlobal('document', { head: { dataset: { user: 'anna' } } })
		vi.stubGlobal('localStorage', {
			getItem: (s: string) => speicher.get(s) ?? null,
			setItem: (s: string, v: string) => speicher.set(s, v),
		})
	})
	afterEach(() => {
		vi.unstubAllGlobals()
	})

	it('Nr. 80: Server liefert dieselbe Person zweimal (echter und eigener Schlüssel) → nichts wird versiegelt', async () => {
		const s = await k.sodium()
		const echt = k.schluesselpaar(s)
		const angreifer = k.schluesselpaar(s)
		const frage = vi.fn(async () => true)
		await expect(schl.empfaengerPruefen(
			[{ user_id: 'bert', pk: k.b64(s, echt.pk) }, { user_id: 'bert', pk: k.b64(s, angreifer.pk) }],
			false,
			frage,
		)).rejects.toThrow('doppelt')
		expect(frage).not.toHaveBeenCalled()
	})

	it('Nr. 80: einmal bestätigt, fällt ein später getauschter Schlüssel als „geändert“ auf', async () => {
		const s = await k.sodium()
		const bert = k.schluesselpaar(s)
		let gezeigt: schl.GeprueftEmpfaenger[] = []
		const frage = async (liste: schl.GeprueftEmpfaenger[]) => {
			gezeigt = liste
			return true
		}
		await schl.empfaengerPruefen([{ user_id: 'bert', pk: k.b64(s, bert.pk) }], false, frage)
		expect(gezeigt[0]).toMatchObject({ neu: true, geaendert: false })
		expect(schl.bestaetigtePruefwerte()).toEqual({ bert: k.pruefwert(s, bert.pk) })

		await schl.empfaengerPruefen([{ user_id: 'bert', pk: k.b64(s, bert.pk) }], false, frage)
		expect(gezeigt[0]).toMatchObject({ neu: false, geaendert: false })

		const angreifer = k.schluesselpaar(s)
		await schl.empfaengerPruefen([{ user_id: 'bert', pk: k.b64(s, angreifer.pk) }], false, async (liste) => {
			gezeigt = liste
			return false
		})
		expect(gezeigt[0]).toMatchObject({ neu: false, geaendert: true })
		expect(schl.bestaetigtePruefwerte().bert).toBe(k.pruefwert(s, bert.pk))
	})

	it('Nr. 80: nur Bestätigtes wird gemerkt, je Konto getrennt', async () => {
		const s = await k.sodium()
		const bert = k.schluesselpaar(s)
		await schl.empfaengerPruefen([{ user_id: 'bert', pk: k.b64(s, bert.pk) }], false, async () => false)
		expect(schl.bestaetigtePruefwerte()).toEqual({})
		await schl.empfaengerPruefen([{ user_id: 'bert', pk: k.b64(s, bert.pk) }], false, async () => true)
		vi.stubGlobal('document', { head: { dataset: { user: 'carl' } } })
		expect(schl.bestaetigtePruefwerte()).toEqual({})
	})

	it('Schlüsselwechsel: eine kaputte Hülle von der Meldeseite blockiert ihn nicht', async () => {
		const s = await k.sodium()
		const alt = k.schluesselpaar(s)
		const neu = k.schluesselpaar(s)
		const fremd = k.schluesselpaar(s)
		const fallSchl = k.neuerSchluessel(s)
		const kaputt = k.versiegeln(s, k.neuerSchluessel(s), fremd.pk)
		const h = await schl.huellenUmversiegeln([{ id: 1, huelle: k.versiegeln(s, fallSchl, alt.pk) }, { id: 2, huelle: kaputt }], alt.sk, neu.pk)
		expect(k.oeffnen(s, h['1']!, neu.sk)).toEqual(fallSchl)
		expect(h['2']).toBe(kaputt)
	})

	it('Nr. 83: Von-Hand-Erfassung mit getauschtem Kanalschlüssel wird abgelehnt und gemeldet', async () => {
		const s = await k.sodium()
		const kanalPaar = k.schluesselpaar(s)
		const angreifer = k.schluesselpaar(s)
		api.holen.mockResolvedValue({ ort: 'server', gen: 1, pk: k.b64(s, kanalPaar.pk), sk: k.b64(s, kanalPaar.sk) })
		const frage = vi.fn(async () => true)
		await expect(schl.kanalPkPruefen(7, 'kanal', k.b64(s, angreifer.pk), frage)).rejects.toThrow('abweichung')
		expect(frage).not.toHaveBeenCalled()
		expect(api.senden).toHaveBeenCalled()
		await expect(schl.kanalPkPruefen(7, 'kanal', k.b64(s, kanalPaar.pk), frage)).resolves.toBe(true)
	})

	it('Nr. 83: ohne eigenen Zugriff auf den Kanalschlüssel wird der Prüfwert gezeigt; Nein versiegelt nicht', async () => {
		const s = await k.sodium()
		const kanalPaar = k.schluesselpaar(s)
		api.holen.mockResolvedValue({ ort: 'bearbeiter', gen: 1, pk: k.b64(s, kanalPaar.pk), huelle: null })
		const frage = vi.fn(async (pw: string) => pw === 'nie')
		await expect(schl.kanalPkPruefen(7, 'ausweich', k.b64(s, kanalPaar.pk), frage)).resolves.toBe(false)
		expect(frage).toHaveBeenCalledWith(k.pruefwert(s, kanalPaar.pk))
	})
})
