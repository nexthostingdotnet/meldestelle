// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Schlüssel der Bearbeiter im Browser. Kein Schlüssel wird gespeichert: Ein Neuladen der Seite sperrt wieder (im
 * localStorage stehen nur bestätigte Prüfwerte öffentlicher Schlüssel, Prüfung 3 Nr. 80). Server-Modus: Kanalschlüssel kommt vom Server. Ende-zu-Ende: Kanalschlüssel liegt in einer Hülle
 * für den eigenen öffentlichen Schlüssel; den privaten öffnet das eigene Passwort (Argon2id).
 *
 * Abgleich (PLAN-A 5.4, 6.1 Nr. 3): Jeder private Schlüssel, den der Browser öffnet oder vom Server bekommt, muss zum
 * öffentlichen Schlüssel passen, den der Server dazu ausliefert. Sonst hat jemand Schlüssel in der Datenbank getauscht
 * (neue Meldungen oder Freischaltungen gingen an ihn): abbrechen, warnen, Abweichung melden.
 */
import { ref } from 'vue'
import * as k from '../krypto/krypto.ts'
import { holen, senden } from './api.ts'
import type { Fall, Kanal } from './typen.ts'

interface MeinSchluessel { pk: string, sk_verschl: string, salz: string, kdf: string, sk_wiederherst: string }

const eigenerSk = ref<Uint8Array | null>(null)
const kanalCache = new Map<string, Uint8Array>()
/** Öffentliche Schlüssel aus /api/start („kanal-id/zweck“) – dieselben, an die die Meldeseite versiegelt. */
const startSchluessel = new Map<string, { pk: string | null, gen: number }>()
const gemeldet = new Set<string>()

export const entsperrt = ref(false)

/** Öffentliche Kanalschlüssel aus /api/start merken (Abgleich beim Öffnen des Kanalschlüssels). */
export function kanaeleMerken(kanaele: Kanal[]): void {
	startSchluessel.clear()
	for (const kn of kanaele) {
		startSchluessel.set(`${kn.id}/kanal`, { pk: kn.pk, gen: kn.gen })
		startSchluessel.set(`${kn.id}/ausweich`, { pk: kn.pk_aw, gen: kn.gen_aw })
	}
}

/** Passt der private Schlüssel zum öffentlichen (Base64)? */
export async function passtZu(sk: Uint8Array, pkB64: string | null | undefined): Promise<boolean> {
	const s = await k.sodium()
	if (!pkB64 || sk.length !== s.crypto_box_SECRETKEYBYTES) {
		return false
	}
	let pk: Uint8Array
	try {
		pk = k.unb64(s, pkB64)
	} catch {
		return false
	}
	return pk.length === s.crypto_box_PUBLICKEYBYTES && s.memcmp(s.crypto_scalarmult_base(sk), pk)
}

/** Prüfwert eines öffentlichen Schlüssels, im Browser berechnet (nie den Wert des Servers anzeigen). */
export async function pruefwertVon(pkB64: string | null | undefined): Promise<string | null> {
	if (!pkB64) {
		return null
	}
	const s = await k.sodium()
	try {
		const pk = k.unb64(s, pkB64)
		return pk.length === s.crypto_box_PUBLICKEYBYTES ? k.pruefwert(s, pk) : null
	} catch {
		return null
	}
}

/** Server über eine Abweichung informieren (Protokoll + Benachrichtigung). Je Kanal und Zweck einmal je Seite. */
async function abweichungMelden(kanalId: number, zweck: 'kanal' | 'ausweich'): Promise<void> {
	const schl = `${kanalId}/${zweck}`
	if (gemeldet.has(schl)) {
		return
	}
	gemeldet.add(schl)
	try {
		await senden('post', `/api/kanal/${kanalId}/abweichung`, { zweck })
	} catch {
		// Die Warnung im Browser steht trotzdem.
	}
}

export function sperren(): void {
	eigenerSk.value?.fill(0)
	eigenerSk.value = null
	for (const s of kanalCache.values()) {
		s.fill(0)
	}
	kanalCache.clear()
	entsperrt.value = false
}

export async function meiner(): Promise<MeinSchluessel | null> {
	return (await holen<MeinSchluessel | null>('/api/schluessel')) ?? null
}

/** Eigenes Schlüsselpaar anlegen. Gibt den Wiederherstellungscode zurück (einmal anzeigen!). */
export async function anlegen(passwort: string): Promise<string> {
	const s = await k.sodium()
	const paar = k.schluesselpaar(s)
	const salz = k.neuesSalz(s)
	const pw = k.passwortSchluessel(s, passwort, salz, k.KDF_STANDARD)
	const code = k.neuerWiederherstellungscode(s)
	const wh = k.wiederherstellungsSchluessel(s, code)
	await senden('post', '/api/schluessel', {
		pk: k.b64(s, paar.pk),
		sk_verschl: k.verschluesseln(s, paar.sk, pw),
		salz,
		kdf: k.KDF_STANDARD,
		sk_wiederherst: k.verschluesseln(s, paar.sk, wh),
	})
	eigenerSk.value = paar.sk
	entsperrt.value = true
	return code
}

/**
 * Entsperren. Wirft Error('abweichung_eigen'), wenn der gespeicherte öffentliche Schlüssel nicht zum eigenen privaten
 * passt (jemand hat ihn in der Datenbank getauscht – Freischaltungen gingen sonst an ihn).
 */
export async function entsperren(passwort: string): Promise<boolean> {
	const m = await meiner()
	if (m === null) {
		return false
	}
	const s = await k.sodium()
	let sk: Uint8Array
	try {
		sk = k.entschluesselnRoh(s, m.sk_verschl, k.passwortSchluessel(s, passwort, m.salz, m.kdf))
	} catch {
		return false
	}
	await eigenenPruefen(sk, m.pk)
	eigenerSk.value = sk
	entsperrt.value = true
	return true
}

async function eigenenPruefen(sk: Uint8Array, pk: string): Promise<void> {
	if (await passtZu(sk, pk)) {
		return
	}
	sk.fill(0)
	for (const [schl, wert] of startSchluessel) {
		const [id, zweck] = schl.split('/')
		if (wert.pk !== null) {
			await abweichungMelden(Number(id), zweck === 'ausweich' ? 'ausweich' : 'kanal')
		}
	}
	throw new Error('abweichung_eigen')
}

/** Mit dem Wiederherstellungscode entsperren und gleich ein neues Passwort setzen. */
export async function wiederherstellen(code: string, neuesPasswort: string): Promise<boolean> {
	const m = await meiner()
	if (m === null) {
		return false
	}
	const s = await k.sodium()
	let sk: Uint8Array
	try {
		sk = k.entschluesselnRoh(s, m.sk_wiederherst, k.wiederherstellungsSchluessel(s, code))
	} catch {
		return false
	}
	await eigenenPruefen(sk, m.pk)
	const salz = k.neuesSalz(s)
	await senden('put', '/api/schluessel', { sk_verschl: k.verschluesseln(s, sk, k.passwortSchluessel(s, neuesPasswort, salz, k.KDF_STANDARD)), salz, kdf: k.KDF_STANDARD })
	eigenerSk.value = sk
	entsperrt.value = true
	return true
}

function eigener(): Uint8Array {
	if (eigenerSk.value === null) {
		throw new Error('gesperrt')
	}
	return eigenerSk.value
}

export function eigenerOffen(): Uint8Array {
	return eigener()
}

/** Eigener öffentlicher Schlüssel, aus dem entsperrten privaten berechnet (nicht der Wert des Servers). */
export async function eigenerPk(): Promise<Uint8Array> {
	const s = await k.sodium()
	return s.crypto_scalarmult_base(eigener())
}

/** Prüfwert des eigenen Schlüssels aus dem entsperrten privaten Schlüssel; gesperrt: null. */
export async function eigenerPruefwert(): Promise<string | null> {
	if (eigenerSk.value === null) {
		return null
	}
	const s = await k.sodium()
	return k.pruefwert(s, s.crypto_scalarmult_base(eigenerSk.value))
}

/**
 * Privater Kanalschlüssel (Kanal oder Ausweichstelle). Der öffentliche Schlüssel wird daraus nachgerechnet und mit
 * dem verglichen, den der Server ausliefert (und den /api/start für dieselbe Generation geliefert hat). Abweichung:
 * Error('abweichung'), Meldung an den Server.
 */
export async function kanalSk(kanalId: number, zweck: 'kanal' | 'ausweich'): Promise<Uint8Array> {
	const r = await holen<{ ort: string, gen: number, pk: string | null, sk?: string, huelle?: string | null }>(`/api/kanal/${kanalId}/schluessel`, { zweck })
	const schl = `${kanalId}/${zweck}/${r.gen}`
	const da = kanalCache.get(schl)
	if (da) {
		return da
	}
	const s = await k.sodium()
	let sk: Uint8Array
	if (r.ort === 'server' && r.sk) {
		sk = k.unb64(s, r.sk)
	} else if (r.huelle) {
		sk = k.oeffnen(s, r.huelle, eigener())
	} else {
		throw new Error('keine_huelle')
	}
	const start = startSchluessel.get(`${kanalId}/${zweck}`)
	const startPasst = start === undefined || start.gen !== r.gen || start.pk === r.pk
	if (!startPasst || !await passtZu(sk, r.pk)) {
		sk.fill(0)
		await abweichungMelden(kanalId, zweck)
		throw new Error('abweichung')
	}
	kanalCache.set(schl, sk)
	return sk
}

/**
 * Vor dem Versiegeln einer von Hand erfassten Meldung (Prüfung 3 Nr. 83): Der Kanalschlüssel, an den versiegelt wird,
 * muss zum privaten Kanalschlüssel passen, den diese Person öffnen kann. Ist der eigene Schlüssel nicht offen oder hat
 * sie keinen für diesen Zweck (etwa die Ausweichstelle), wird der im Browser berechnete Prüfwert zum Vergleich gezeigt
 * (`bestaetigen`). Abweichung: Error('abweichung'). Rückgabe: ob versiegelt werden darf.
 */
export async function kanalPkPruefen(
	kanalId: number,
	zweck: 'kanal' | 'ausweich',
	pkB64: string,
	bestaetigen: (pruefwert: string) => Promise<boolean>,
): Promise<boolean> {
	try {
		const sk = await kanalSk(kanalId, zweck)
		if (!await passtZu(sk, pkB64)) {
			await abweichungMelden(kanalId, zweck)
			throw new Error('abweichung')
		}
		return true
	} catch (e) {
		if (!(e instanceof Error) || !['gesperrt', 'keine_huelle'].includes(e.message)) {
			throw e
		}
	}
	const pw = await pruefwertVon(pkB64)
	if (pw === null) {
		throw new Error('empfaenger')
	}
	return bestaetigen(pw)
}

/**
 * Empfänger mit dem im Browser berechneten Prüfwert genau des Schlüssels, an den danach versiegelt wird.
 * `neu`: für diese Person wurde in diesem Browser noch kein Prüfwert bestätigt; `geaendert`: ein anderer als zuletzt.
 */
export interface GeprueftEmpfaenger { user_id: string, pk: Uint8Array, pw: string, eigen: boolean, neu: boolean, geaendert: boolean }

/**
 * Bestätigte Prüfwerte je Person (Prüfung 3 Nr. 80), im localStorage dieses Browsers und je Konto. Es sind nur
 * Fingerabdrücke öffentlicher Schlüssel, nichts Geheimes – aber der Server kann sie nicht ändern. So fällt ein
 * getauschter Schlüssel beim nächsten Wechsel als „geändert“ auf, auch wenn niemand die Werte vergleicht.
 */
function pruefwertSpeicher(): string {
	return 'meldestelle-pruefwerte:' + (document.head?.dataset.user ?? '')
}

export function bestaetigtePruefwerte(): Record<string, string> {
	try {
		const roh: unknown = JSON.parse(localStorage.getItem(pruefwertSpeicher()) ?? '{}')
		const aus: Record<string, string> = {}
		if (roh !== null && typeof roh === 'object') {
			for (const [u, w] of Object.entries(roh as Record<string, unknown>)) {
				if (typeof w === 'string') {
					aus[u] = w
				}
			}
		}
		return aus
	} catch {
		return {}
	}
}

function pruefwerteMerken(liste: GeprueftEmpfaenger[]): void {
	try {
		const alle = bestaetigtePruefwerte()
		for (const e of liste) {
			alle[e.user_id] = e.pw
		}
		localStorage.setItem(pruefwertSpeicher(), JSON.stringify(alle))
	} catch {
		// ohne localStorage (privater Modus): nur keine Markierung beim nächsten Mal
	}
}

/**
 * Empfänger prüfen, bevor ein Kanal- oder Fallschlüssel an sie versiegelt wird (Prüfung 2 Nr. 11 und 12).
 * Die öffentlichen Schlüssel kommen vom Server und könnten dort getauscht sein. Darum: Prüfwerte hier berechnen und
 * der Person zeigen (`bestaetigen`); nur nach ihrem Ja wird versiegelt – an genau diese Schlüssel. Mit `eigenesNoetig`
 * (Kanalschlüssel-Wechsel) muss der eigene Schlüssel – nachgerechnet aus dem entsperrten privaten – genau einmal dabei
 * sein, sonst Error('abweichung_eigen'). Abgebrochen: null.
 */
export async function empfaengerPruefen(
	roh: { user_id: string, pk: string }[],
	eigenesNoetig: boolean,
	bestaetigen: (liste: GeprueftEmpfaenger[]) => Promise<boolean>,
): Promise<GeprueftEmpfaenger[] | null> {
	const s = await k.sodium()
	const meinPk = eigenesNoetig ? await eigenerPk() : null
	const frueher = bestaetigtePruefwerte()
	const liste: GeprueftEmpfaenger[] = []
	for (const e of roh) {
		// dieselbe Person zweimal (echter und untergeschobener Schlüssel): ablehnen statt „der letzte gewinnt“
		if (liste.some((x) => x.user_id === e.user_id)) {
			throw new Error('doppelt')
		}
		let pk: Uint8Array
		try {
			pk = k.unb64(s, e.pk)
		} catch {
			throw new Error('empfaenger')
		}
		if (pk.length !== s.crypto_box_PUBLICKEYBYTES) {
			throw new Error('empfaenger')
		}
		const pw = k.pruefwert(s, pk)
		const alt = frueher[e.user_id]
		liste.push({ user_id: e.user_id, pk, pw, eigen: meinPk !== null && s.memcmp(pk, meinPk), neu: alt === undefined, geaendert: alt !== undefined && alt !== pw })
	}
	if (meinPk !== null && liste.filter((e) => e.eigen).length !== 1) {
		throw new Error('abweichung_eigen')
	}
	if (!(await bestaetigen(liste))) {
		return null
	}
	pruefwerteMerken(liste)
	return liste
}

/**
 * Erster Schlüssel der Ausweichstelle in einem Ende-zu-Ende-Kanal: Schlüsselpaar im Browser erzeugen, privaten
 * Schlüssel für den eigenen (nachgerechneten) öffentlichen Schlüssel und für einen Notfallschlüssel versiegeln.
 * Der Server sieht den privaten Schlüssel nie. Gibt die Notfall-Teile zurück (einmal anzeigen!).
 */
export async function ausweichEinrichten(kanalId: number): Promise<{ a: string, b: string }> {
	const s = await k.sodium()
	const eigen = await eigenerPk()
	const paar = k.schluesselpaar(s)
	const nf = k.schluesselpaar(s)
	const teile = k.notfallTeilen(s, nf.sk)
	try {
		await senden('post', `/api/kanal/${kanalId}/ausweich-schluessel`, {
			pk: k.b64(s, paar.pk),
			huelle: k.versiegeln(s, paar.sk, eigen),
			notfall_pk: k.b64(s, nf.pk),
			notfall_huelle: k.versiegeln(s, paar.sk, nf.pk),
		})
	} finally {
		paar.sk.fill(0)
		nf.sk.fill(0)
	}
	return teile
}

/**
 * Fall-Hüllen beim Schlüsselwechsel: mit dem alten Kanalschlüssel öffnen, für den neuen versiegeln. Lässt sich eine
 * Hülle nicht öffnen, bleibt sie, wie sie ist – lesbar war sie auch vorher nicht. Sonst verhinderte eine einzige
 * kaputte Hülle jeden Wechsel, und die kann jeder ohne Konto über die Meldeseite einreichen (der Server sieht nur die
 * Länge). Dass `alt` der richtige Schlüssel ist, hat kanalSk() vorher am öffentlichen Schlüssel geprüft.
 */
export async function huellenUmversiegeln(huellen: { id: number, huelle: string }[], alt: Uint8Array, neuPk: Uint8Array): Promise<Record<string, string>> {
	const s = await k.sodium()
	const aus: Record<string, string> = {}
	for (const h of huellen) {
		try {
			aus[String(h.id)] = k.versiegeln(s, k.oeffnen(s, h.huelle, alt), neuPk)
		} catch {
			aus[String(h.id)] = h.huelle
		}
	}
	return aus
}

/** Fall- oder Dialogschlüssel eines Falls öffnen. */
export async function fallSchluessel(f: Fall, art: 'fall' | 'dialog'): Promise<Uint8Array> {
	const s = await k.sodium()
	const h = f.huellen.find((x) => x.art === art)
	if (!h) {
		throw new Error('keine_huelle')
	}
	if (h.empf_typ === 'klar') {
		return k.unb64(s, h.huelle)
	}
	if (h.empf_typ === 'nutzer') {
		return k.oeffnen(s, h.huelle, eigener())
	}
	return k.oeffnen(s, h.huelle, await kanalSk(f.kanal_id, f.ausweich ? 'ausweich' : 'kanal'))
}

/** Braucht dieser Fall das eigene Passwort? */
export function brauchtEntsperren(f: Fall, kanaele: Kanal[]): boolean {
	if (f.huellen.some((h) => h.empf_typ === 'klar')) {
		return false
	}
	if (f.huellen.some((h) => h.empf_typ === 'nutzer')) {
		return true
	}
	const kn = kanaele.find((x) => x.id === f.kanal_id)
	return (f.ausweich ? kn?.ort_aw : kn?.ort) === 'bearbeiter'
}
