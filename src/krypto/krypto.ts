// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Verschlüsselung im Browser – byte-gleich zu lib/Service/Krypto.php (Format: docs/krypto.md).
 *  Text:   b64( 0x01 | nonce24 | secretbox )
 *  Hülle:  b64( 0x01 | crypto_box_seal )   (für 32 Byte Geheimnis: 81 Byte)
 *  Datei:  0x01 | header24 | { len4BE | secretstream-Teil } …  (Teile à 1 MiB, letzter mit TAG_FINAL)
 *  Code:   15 Zufallsbytes → 24 Zeichen Crockford-Base32; daraus auth + Schlüsselpaar (KDF)
 */
import sodiumModul, { ready as sodiumBereit } from 'libsodium-wrappers-sumo'

export type Sodium = typeof sodiumModul

export const VERSION = 1
export const TEIL = 1048576
const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ'

let bereit: Promise<Sodium> | null = null

/** libsodium laden (WebAssembly). Einmal je Seite. */
export function sodium(): Promise<Sodium> {
	if (bereit === null) {
		bereit = sodiumBereit.then(() => sodiumModul)
	}
	return bereit
}

const enc = new TextEncoder()
const dec = new TextDecoder()

export function b64(s: Sodium, bin: Uint8Array): string {
	return s.to_base64(bin, s.base64_variants.ORIGINAL)
}

export function unb64(s: Sodium, text: string): Uint8Array {
	return s.from_base64(text, s.base64_variants.ORIGINAL)
}

function verbinden(...teile: Uint8Array[]): Uint8Array {
	const n = teile.reduce((a, t) => a + t.length, 0)
	const aus = new Uint8Array(n)
	let o = 0
	for (const t of teile) {
		aus.set(t, o)
		o += t.length
	}
	return aus
}

export function neuerSchluessel(s: Sodium): Uint8Array {
	return s.crypto_secretbox_keygen()
}

export function schluesselpaar(s: Sodium): { pk: Uint8Array, sk: Uint8Array } {
	const p = s.crypto_box_keypair()
	return { pk: p.publicKey, sk: p.privateKey }
}

export function verschluesseln(s: Sodium, klar: Uint8Array | string, schluessel: Uint8Array): string {
	const nonce = s.randombytes_buf(s.crypto_secretbox_NONCEBYTES)
	const daten = typeof klar === 'string' ? enc.encode(klar) : klar
	return b64(s, verbinden(new Uint8Array([VERSION]), nonce, s.crypto_secretbox_easy(daten, nonce, schluessel)))
}

export function entschluesselnRoh(s: Sodium, chiffrat: string, schluessel: Uint8Array): Uint8Array {
	const roh = unb64(s, chiffrat)
	if (roh.length < 1 + s.crypto_secretbox_NONCEBYTES + s.crypto_secretbox_MACBYTES || roh[0] !== VERSION) {
		throw new Error('format')
	}
	const nonce = roh.subarray(1, 1 + s.crypto_secretbox_NONCEBYTES)
	return s.crypto_secretbox_open_easy(roh.subarray(1 + s.crypto_secretbox_NONCEBYTES), nonce, schluessel)
}

export function entschluesseln(s: Sodium, chiffrat: string, schluessel: Uint8Array): string {
	return dec.decode(entschluesselnRoh(s, chiffrat, schluessel))
}

export function jsonVerschluesseln(s: Sodium, daten: Record<string, unknown>, schluessel: Uint8Array): string {
	return verschluesseln(s, JSON.stringify(daten), schluessel)
}

export function jsonEntschluesseln<T = Record<string, unknown>>(s: Sodium, chiffrat: string, schluessel: Uint8Array): T {
	return JSON.parse(entschluesseln(s, chiffrat, schluessel)) as T
}

export function versiegeln(s: Sodium, geheimnis: Uint8Array, pk: Uint8Array): string {
	if (pk.length !== s.crypto_box_PUBLICKEYBYTES) {
		throw new Error('pk')
	}
	return b64(s, verbinden(new Uint8Array([VERSION]), s.crypto_box_seal(geheimnis, pk)))
}

export function oeffnen(s: Sodium, huelle: string, sk: Uint8Array): Uint8Array {
	const roh = unb64(s, huelle)
	if (roh[0] !== VERSION) {
		throw new Error('format')
	}
	const pk = s.crypto_scalarmult_base(sk)
	return s.crypto_box_seal_open(roh.subarray(1), pk, sk)
}

/** Datei verschlüsseln (ganzer Inhalt im Speicher; Grenze setzt der Aufrufer). */
export function dateiVerschluesseln(s: Sodium, klar: Uint8Array, schluessel: Uint8Array): Uint8Array {
	const { state, header } = s.crypto_secretstream_xchacha20poly1305_init_push(schluessel)
	const teile: Uint8Array[] = [new Uint8Array([VERSION]), header]
	let o = 0
	do {
		const stueck = klar.subarray(o, o + TEIL)
		o += TEIL
		const letzter = o >= klar.length
		const c = s.crypto_secretstream_xchacha20poly1305_push(state, stueck, null,
			letzter ? s.crypto_secretstream_xchacha20poly1305_TAG_FINAL : s.crypto_secretstream_xchacha20poly1305_TAG_MESSAGE)
		const laenge = new Uint8Array(4)
		new DataView(laenge.buffer).setUint32(0, c.length, false)
		teile.push(laenge, c)
		if (letzter) {
			break
		}
	} while (true)
	return verbinden(...teile)
}

export function dateiEntschluesseln(s: Sodium, c: Uint8Array, schluessel: Uint8Array): Uint8Array {
	if (c[0] !== VERSION) {
		throw new Error('format')
	}
	const kopf = c.subarray(1, 25)
	const state = s.crypto_secretstream_xchacha20poly1305_init_pull(kopf, schluessel)
	const teile: Uint8Array[] = []
	let o = 25
	const ansicht = new DataView(c.buffer, c.byteOffset, c.byteLength)
	while (o + 4 <= c.length) {
		const n = ansicht.getUint32(o, false)
		o += 4
		const r = s.crypto_secretstream_xchacha20poly1305_pull(state, c.subarray(o, o + n), null)
		o += n
		if (!r) {
			throw new Error('mac')
		}
		teile.push(r.message)
		if (r.tag === s.crypto_secretstream_xchacha20poly1305_TAG_FINAL) {
			return verbinden(...teile)
		}
	}
	throw new Error('abgeschnitten')
}

export function base32(bin: Uint8Array): string {
	let bits = ''
	for (const b of bin) {
		bits += b.toString(2).padStart(8, '0')
	}
	let aus = ''
	for (let i = 0; i < bits.length; i += 5) {
		aus += ALPHABET[parseInt(bits.slice(i, i + 5).padEnd(5, '0'), 2)]
	}
	return aus
}

export function normalisieren(code: string): string {
	return code.replace(/[\s\-_.]/g, '').toUpperCase().replace(/O/g, '0').replace(/[IL]/g, '1')
}

export function gruppiert(text: string, laenge = 4): string {
	return (text.match(new RegExp(`.{1,${laenge}}`, 'g')) ?? []).join('-')
}

export function neuerCode(s: Sodium): string {
	return base32(s.randombytes_buf(15))
}

export function istCode(code: string): boolean {
	return /^[0-9A-HJKMNP-TV-Z]{24}$/.test(normalisieren(code))
}

/** Aus dem Melder-Code: auth (Postfach-Anmeldung) und Schlüsselpaar (Dialogschlüssel). */
export function ausCode(s: Sodium, code: string): { authHash: string, pk: Uint8Array, sk: Uint8Array } {
	const ikm = s.crypto_generichash(32, enc.encode('meldestelle/code/v1|' + normalisieren(code)), null)
	const auth = s.crypto_kdf_derive_from_key(32, 1, 'msauth01', ikm)
	const seed = s.crypto_kdf_derive_from_key(32, 2, 'msbox001', ikm)
	const paar = s.crypto_box_seed_keypair(seed)
	return { authHash: s.to_hex(s.crypto_generichash(32, auth, null)), pk: paar.publicKey, sk: paar.privateKey }
}

/** Prüfwert eines öffentlichen Schlüssels: 24 Hex-Zeichen in 6 Vierergruppen. */
export function pruefwert(s: Sodium, pk: Uint8Array): string {
	const h = s.to_hex(s.crypto_generichash(32, pk, null).subarray(0, 12)).toUpperCase()
	return (h.match(/.{4}/g) ?? []).join(' ')
}

/** Passwort-Ableitung für den privaten Schlüssel der Bearbeiter (Argon2id). Format „argon2id13:ops:memBytes“. */
export const KDF_STANDARD = 'argon2id13:3:134217728'

export function passwortSchluessel(s: Sodium, passwort: string, salzB64: string, kdf: string): Uint8Array {
	const m = /^argon2id13:(\d{1,2}):(\d{6,10})$/.exec(kdf)
	if (m === null) {
		throw new Error('kdf')
	}
	return s.crypto_pwhash(32, passwort, unb64(s, salzB64), Number(m[1]), Number(m[2]), s.crypto_pwhash_ALG_ARGON2ID13)
}

export function neuesSalz(s: Sodium): string {
	return b64(s, s.randombytes_buf(s.crypto_pwhash_SALTBYTES))
}

/** Wiederherstellungscode: 20 Bytes Base32, in Vierergruppen. */
export function neuerWiederherstellungscode(s: Sodium): string {
	return gruppiert(base32(s.randombytes_buf(20)))
}

export function wiederherstellungsSchluessel(s: Sodium, code: string): Uint8Array {
	return s.crypto_generichash(32, enc.encode('meldestelle/wiederherstellung/v1|' + normalisieren(code)), null)
}

/** Notfallschlüssel: privater Schlüssel XOR-geteilt in Teil A und B (je 32 Byte, Base32 in Gruppen). */
export function notfallTeilen(s: Sodium, sk: Uint8Array): { a: string, b: string } {
	const a = s.randombytes_buf(32)
	const b = new Uint8Array(32)
	for (let i = 0; i < 32; i++) {
		b[i] = sk[i]! ^ a[i]!
	}
	return { a: gruppiert(base32(a)), b: gruppiert(base32(b)) }
}

export function notfallZusammen(a: string, b: string): Uint8Array {
	const ra = unbase32(normalisieren(a), 32)
	const rb = unbase32(normalisieren(b), 32)
	const sk = new Uint8Array(32)
	for (let i = 0; i < 32; i++) {
		sk[i] = ra[i]! ^ rb[i]!
	}
	return sk
}

export function unbase32(text: string, bytes: number): Uint8Array {
	let bits = ''
	for (const z of text) {
		const i = ALPHABET.indexOf(z)
		if (i < 0) {
			throw new Error('base32')
		}
		bits += i.toString(2).padStart(5, '0')
	}
	const aus = new Uint8Array(bytes)
	for (let i = 0; i < bytes; i++) {
		aus[i] = parseInt(bits.slice(i * 8, i * 8 + 8).padEnd(8, '0'), 2)
	}
	return aus
}

export function textBytes(t: string): Uint8Array {
	return enc.encode(t)
}
