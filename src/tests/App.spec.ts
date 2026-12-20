// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Prüfung 20.12.2026 W04: Nach „Status gespeichert“ zeigten Fallkopf und Seitenleiste verschiedene Stände.
// Der Test öffnet einen Fall, speichert einen neuen Status und vergleicht beide Texte.
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import App from '../App.vue'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { plusZuruecksetzen } from '../lizenz/usePlus.ts'

const server = vi.hoisted(() => ({ status: 'neu' }))
const axiosMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), request: vi.fn(), delete: vi.fn() }))

vi.mock('@nextcloud/axios', () => ({
	default: axiosMock,
	isAxiosError: (e: unknown) => typeof e === 'object' && e !== null && 'isAxiosError' in e,
}))
vi.mock('@nextcloud/router', () => ({
	generateUrl: (p: string) => '/index.php' + p,
}))
vi.mock('@nextcloud/initial-state', () => ({
	loadState: (_a: string, _k: string, vorgabe: unknown) => vorgabe ?? {},
}))
vi.mock('@nextcloud/password-confirmation', () => ({ confirmPassword: vi.fn() }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('../krypto/krypto.ts', () => ({
	sodium: async () => ({}),
	jsonEntschluesseln: () => { throw new Error('leer') },
}))
vi.mock('../bearbeiter/schluessel.ts', async () => ({
	kanaeleMerken: vi.fn(),
	brauchtEntsperren: () => false,
	entsperrt: (await import('vue')).ref(true),
	empfaengerPruefen: vi.fn(),
	fallSchluessel: async () => new Uint8Array(32),
}))

const kanal = {
	id: 1,
	name: 'Musterbetrieb',
	art: 'hinweis',
	profil: 'eu',
	status: 'aktiv',
	adresse: 'http://x/m/t',
	ort: 'server',
	ort_aw: null,
	pk: '',
	pk_aw: null,
	gen: 1,
	gen_aw: 1,
	pruefwert: '',
	notfall: false,
	notfall_aw: false,
	rollen: [{ rolle: 'bearbeiter', status: 'aktiv', von: null, bis: null, gilt: true }],
	werte: {},
	kategorien: [],
	bearbeiter: [{ user_id: 'admin', name: 'Admin', rolle: 'bearbeiter', status: 'aktiv' }],
	sprachen: ['de'],
}

function fall() {
	return {
		id: 1,
		kanal_id: 1,
		nummer: 'MS-TEST-0001',
		status: server.status,
		quelle: 'melder',
		modus: 'server',
		ausweich: false,
		eingang: '2026-12-20',
		bestaetigt: null,
		bestaetigung_faellig: '2026-12-27',
		rueckm_faellig: '2027-03-20',
		rueckm_tag: null,
		verlaengert_bis: null,
		gespraech_faellig: null,
		untersuchung: null,
		abschluss: null,
		loeschen_ab: null,
		loesch_sperre_bis: null,
		zustaendig: null,
		ungelesen: false,
		kopf: '',
		huellen: [],
		ampel: null,
		rechte: ['lesen', 'bearbeiten'],
		nur_freigabe: false,
		eintraege: [],
		anhaenge: [],
		ausschluesse: [],
		freigaben: [],
		melder_zugang: false,
		mail_hinweis: false,
		verlaengerung_max: null,
	}
}

beforeEach(() => {
	server.status = 'neu'
	plusZuruecksetzen()
	axiosMock.get.mockImplementation(async (u: string) => {
		if (u.endsWith('/api/start')) {
			return { data: { kanaele: [kanal], schluessel: null, freigaben: false, heute: '2026-12-20' } }
		}
		if (u.endsWith('/api/faelle')) {
			return { data: [fall()] }
		}
		if (u.endsWith('/api/faelle/1')) {
			return { data: fall() }
		}
		return { data: {} }
	})
	axiosMock.post.mockImplementation(async (u: string, d: { status?: string }) => {
		if (u.endsWith('/status') && d.status) {
			server.status = d.status
		}
		return { data: { ok: true } }
	})
})

afterEach(() => {
	vi.clearAllMocks()
})

describe('Status in Fallkopf und Seitenleiste', () => {
	it('zeigt nach dem Speichern in beiden Stellen denselben neuen Status', async () => {
		const ziel = document.createElement('div')
		ziel.id = 'skip-actions'
		document.body.appendChild(ziel)
		const w = mount(App, { attachTo: document.body })
		await flushPromises()
		const eintrag = w.findAll('.app-navigation-entry').find((e) => e.text().includes('MS-TEST-0001'))!
		expect(eintrag.find('[data-test="nav-status"]').text()).toBe('New')

		await eintrag.find('a').trigger('click')
		await flushPromises()
		expect(w.find('.ms-status').text()).toBe('New')

		// neuen Status wählen und speichern (wie die Auswahl es tut)
		const auswahl = w.findAllComponents(NcSelect).find((c) => (c.props() as Record<string, unknown>).inputLabel === 'Status')!
		auswahl.vm.$emit('update:modelValue', { id: 'pruefung', label: 'Under review' })
		await flushPromises()
		const speichern = w.findAll('button').find((b) => b.text() === 'Save status')!
		await speichern.trigger('click')
		await flushPromises()

		const kopf = w.find('.ms-status').text()
		const nav = w.findAll('.app-navigation-entry').find((e) => e.text().includes('MS-TEST-0001'))!.find('[data-test="nav-status"]').text()
		expect(kopf).toBe('Under review')
		expect(nav).toBe(kopf)
		w.unmount()
		ziel.remove()
	})
})
