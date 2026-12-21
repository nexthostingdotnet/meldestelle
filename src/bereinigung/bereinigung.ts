// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Metadaten aus Anhängen entfernen – im Browser, bevor verschlüsselt wird (gleiche Regeln wie
 * lib/Service/Bereinigung.php, dazu PDF mit pdf-lib). Status ehrlich: bereinigt | teilweise | nicht_bereinigt | nicht_noetig.
 * Bildprofile (ICC) fallen überall weg: Sie nennen oft den Bildschirm oder das Gerät.
 */
import { strFromU8, strToU8, unzipSync, zipSync, type Unzipped } from 'fflate'

export type Status = 'bereinigt' | 'teilweise' | 'nicht_bereinigt' | 'nicht_noetig'
export interface Ergebnis { daten: Uint8Array, status: Status, typ: string, endung: string }

function beginntMit(d: Uint8Array, kopf: number[], ab = 0): boolean {
	return kopf.every((b, i) => d[ab + i] === b)
}
function ascii(d: Uint8Array, ab: number, n: number): string {
	return String.fromCharCode(...d.subarray(ab, ab + n))
}

export function typ(d: Uint8Array): string {
	if (beginntMit(d, [0xFF, 0xD8, 0xFF])) return 'jpeg'
	if (beginntMit(d, [0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A])) return 'png'
	if (ascii(d, 0, 4) === 'RIFF' && ascii(d, 8, 4) === 'WEBP') return 'webp'
	if (ascii(d, 0, 5) === '%PDF-') return 'pdf'
	if (beginntMit(d, [0x50, 0x4B, 0x03, 0x04])) {
		if (ascii(d, 0, 200).includes('mimetypeapplication/vnd.oasis.opendocument')) return 'odf'
		// andere ZIP-Archive (z. B. gepackte Fotos) sind kein Office-Dokument und bleiben, wie sie sind
		return new TextDecoder('latin1').decode(d).includes('[Content_Types].xml') ? 'ooxml' : 'zip'
	}
	try {
		const t = new TextDecoder('utf-8', { fatal: true }).decode(d.subarray(0, 65536))
		// eslint-disable-next-line no-control-regex
		if (t.length > 0 && !/[\x00-\x08\x0E-\x1F]/.test(t)) return 'text'
	} catch {
		// kein Text
	}
	return 'unbekannt'
}

/** Ende der Bilddaten ab `o`: nächster echter Marker (nicht 0x00, RST0–7, Füllbyte). */
function scanEnde(d: Uint8Array, o: number): number {
	for (let i = o; i + 1 < d.length; i++) {
		if (d[i] === 0xFF) {
			const m = d[i + 1]!
			if (m !== 0x00 && m !== 0xFF && (m < 0xD0 || m > 0xD7)) return i
		}
	}
	return d.length
}

/**
 * JPEG: alle APPn-Segmente (EXIF, XMP, IPTC, Kamera) und COM entfernen; Ausrichtung bleibt als Mini-EXIF erhalten.
 * Nach dem Bildende (EOI) wird abgeschnitten: Handys hängen dort weitere Bilder mit eigenem EXIF (MPF: Vorschau,
 * HDR-Karte) oder Aufnahmedaten an.
 */
export function jpeg(d: Uint8Array): Uint8Array {
	const teile: Uint8Array[] = [d.subarray(0, 2)]
	let o = 2
	let ausrichtung: number | null = null
	let scan = false
	while (o + 4 <= d.length) {
		if (d[o] !== 0xFF) throw new Error('jpeg')
		const m = d[o + 1]!
		if (m === 0xD9) break // Bildende
		if (m === 0xFF) { // Füllbyte
			o++
			continue
		}
		const n = (d[o + 2]! << 8) | d[o + 3]!
		if (m === 0xDA) { // Start of Scan: Kopf und Bilddaten bis zum nächsten Marker
			const ende = scanEnde(d, o + 2 + n)
			teile.push(d.subarray(o, ende))
			scan = true
			o = ende
			continue
		}
		const seg = d.subarray(o, o + 2 + n)
		if (m === 0xE1 && ascii(seg, 4, 4) === 'Exif') {
			ausrichtung = exifAusrichtung(seg.subarray(10)) ?? ausrichtung
		}
		const weg = (m >= 0xE1 && m <= 0xEF && m !== 0xEE) || m === 0xFE
		if (!weg) teile.push(seg)
		o += 2 + n
	}
	if (!scan) throw new Error('jpeg')
	teile.push(new Uint8Array([0xFF, 0xD9]))
	if (ausrichtung !== null && ausrichtung !== 1) {
		// nach SOI (und ggf. APP0/JFIF) einfügen
		const einfuegen = teile.length > 1 && teile[1]![1] === 0xE0 ? 2 : 1
		teile.splice(einfuegen, 0, minimalesExif(ausrichtung))
	}
	const aus = new Uint8Array(teile.reduce((a, t) => a + t.length, 0))
	let p = 0
	for (const t of teile) { aus.set(t, p); p += t.length }
	return aus
}

function exifAusrichtung(t: Uint8Array): number | null {
	if (t.length < 8) return null
	const le = t[0] === 0x49
	const v = new DataView(t.buffer, t.byteOffset, t.byteLength)
	const u16 = (o: number) => v.getUint16(o, le)
	const ifd = v.getUint32(4, le)
	if (ifd + 2 > t.length) return null
	const n = u16(ifd)
	for (let i = 0; i < n; i++) {
		const e = ifd + 2 + i * 12
		if (e + 12 > t.length) return null
		if (u16(e) === 0x0112) return u16(e + 8)
	}
	return null
}

function minimalesExif(a: number): Uint8Array {
	const tiff = [0x4D, 0x4D, 0x00, 0x2A, 0, 0, 0, 8, 0, 1, 0x01, 0x12, 0, 3, 0, 0, 0, 1, 0, a, 0, 0, 0, 0, 0, 0, 0, 0]
	const inhalt = [0x45, 0x78, 0x69, 0x66, 0, 0, ...tiff]
	const n = inhalt.length + 2
	return new Uint8Array([0xFF, 0xE1, n >> 8, n & 0xFF, ...inhalt])
}

/** PNG: nur Bild-Chunks behalten (Text, Zeit, EXIF fallen weg). */
export function png(d: Uint8Array): Uint8Array {
	const behalten = new Set(['IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS', 'gAMA', 'cHRM', 'sRGB', 'cICP', 'sBIT', 'bKGD', 'pHYs', 'acTL', 'fcTL', 'fdAT'])
	const teile: Uint8Array[] = [d.subarray(0, 8)]
	let o = 8
	const v = new DataView(d.buffer, d.byteOffset, d.byteLength)
	while (o + 12 <= d.length) {
		const n = v.getUint32(o)
		const art = ascii(d, o + 4, 4)
		if (behalten.has(art)) teile.push(d.subarray(o, o + 12 + n))
		o += 12 + n
		if (art === 'IEND') break
	}
	const aus = new Uint8Array(teile.reduce((a, t) => a + t.length, 0))
	let p = 0
	for (const t of teile) { aus.set(t, p); p += t.length }
	return aus
}

/** WebP: nur Bild-Chunks behalten (EXIF, XMP, ICC und unbekannte fallen weg), Flags im VP8X anpassen. */
export function webp(d: Uint8Array): Uint8Array {
	const behalten = new Set(['VP8 ', 'VP8L', 'VP8X', 'ALPH', 'ANIM', 'ANMF'])
	const teile: Uint8Array[] = []
	let o = 12
	const v = new DataView(d.buffer, d.byteOffset, d.byteLength)
	while (o + 8 <= d.length) {
		const art = ascii(d, o, 4)
		const n = v.getUint32(o + 4, true)
		const ende = o + 8 + n + (n % 2)
		if (behalten.has(art)) {
			const t = d.slice(o, ende)
			if (art === 'VP8X') t[8] = t[8]! & ~0x2C
			teile.push(t)
		}
		o = ende
	}
	const laenge = 4 + teile.reduce((a, t) => a + t.length, 0)
	const aus = new Uint8Array(8 + laenge)
	aus.set(d.subarray(0, 4), 0)
	new DataView(aus.buffer).setUint32(4, laenge, true)
	aus.set(d.subarray(8, 12), 8)
	let p = 12
	for (const t of teile) { aus.set(t, p); p += t.length }
	return aus
}

const LEER: Record<string, string> = {
	'docProps/core.xml': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"/>',
	'docProps/app.xml': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"/>',
	'docProps/custom.xml': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/custom-properties"/>',
}

/** Feste Zeit für alle Einträge: Das ZIP hielte sonst fest, wann die Person das Dokument gespeichert oder gemeldet hat. */
const ZIP_ZEIT = new Date(1980, 0, 1, 12)

/**
 * Ein Teil eines Office-Dokuments (OOXML oder ODF) ohne Personendaten, null = unverändert. Eingebettete Fotos verlieren
 * ihr EXIF (Word behält es, samt Standort), Namen und Konten in Kommentaren, Änderungen und Personenlisten werden
 * ersetzt, dazu der Speicherort (oft mit dem Benutzernamen) und der Druckername.
 */
function bueroTeil(name: string, d: Uint8Array): Uint8Array | null {
	const art = typ(d)
	if (art === 'jpeg' || art === 'png' || art === 'webp') {
		try {
			return art === 'jpeg' ? jpeg(d) : art === 'png' ? png(d) : webp(d)
		} catch {
			return null
		}
	}
	if (!/\.(xml|rels)$/.test(name) || !/^(word|xl|ppt)\/|^(content|styles|settings)\.xml$/.test(name)) {
		return null
	}
	const x = strFromU8(d)
	let neu = x
		.replace(/\b(w:author|author|w:initials|initials)="[^"]*"/g, '$1="Author"')
		.replace(/\buserId="[^"]*"/g, 'userId="Author"')
		.replace(/\bproviderId="[^"]*"/g, 'providerId="None"')
		.replace(/<author>[^<]*<\/author>/g, '<author>Author</author>')
		.replace(/<(dc:creator|meta:creator-initials|loext:sender-initials)>[^<]*<\/\1>/g, '<$1>Author</$1>')
		.replace(/(<x15ac:absPath\b[^>]*\burl=")[^"]*/g, '$1')
		.replace(/(<config:config-item\b[^>]*config:name="(?:PrinterName|PrinterSetup)"[^>]*>)[^<]*/g, '$1')
	if (/^(xl\/persons\/|ppt\/commentAuthors\.xml$|ppt\/authors\.xml$)/.test(name)) {
		neu = neu.replace(/\b(displayName|name)="[^"]*"/g, '$1="Author"')
	}
	if (name.endsWith('.rels')) {
		// Pfad der Dokumentvorlage, z. B. file:///C:/Users/<name>/…
		neu = neu.replace(/<Relationship\b[^>]*\/attachedTemplate"[^>]*>/g, (r) => r.replace(/\bTarget="[^"]*"/, 'Target="Normal.dotm"'))
	}
	return neu === x ? null : strToU8(neu)
}

export function buero(d: Uint8Array, art: 'ooxml' | 'odf'): Ergebnis {
	const z: Unzipped = unzipSync(d)
	let typ = 'application/zip'
	let endung = 'zip'
	if (art === 'odf') {
		const mime = z.mimetype ? strFromU8(z.mimetype) : ''
		typ = mime
		endung = mime.includes('spreadsheet') ? 'ods' : mime.includes('presentation') ? 'odp' : 'odt'
		if (z['meta.xml']) {
			z['meta.xml'] = strToU8('<?xml version="1.0" encoding="UTF-8"?><office:document-meta xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" office:version="1.2"><office:meta/></office:document-meta>')
		}
	} else {
		if (z['xl/workbook.xml']) {
			typ = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'; endung = 'xlsx'
		} else if (z['ppt/presentation.xml']) {
			typ = 'application/vnd.openxmlformats-officedocument.presentationml.presentation'; endung = 'pptx'
		} else {
			typ = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'; endung = 'docx'
		}
		for (const [name, inhalt] of Object.entries(LEER)) {
			if (z[name]) z[name] = strToU8(inhalt)
		}
	}
	for (const name of Object.keys(z)) {
		const neu = bueroTeil(name, z[name]!)
		if (neu !== null) z[name] = neu as Unzipped[string]
	}
	// ODF verlangt „mimetype“ unkomprimiert an erster Stelle
	const sortiert: Unzipped = {}
	if (z.mimetype) sortiert.mimetype = z.mimetype
	for (const [n, v] of Object.entries(z)) if (n !== 'mimetype') sortiert[n] = v
	const daten = zipSync(Object.fromEntries(Object.entries(sortiert).map(([n, v]) => [n, n === 'mimetype' ? [v, { level: 0 }] : v])) as never, { mtime: ZIP_ZEIT })
	return { daten, status: 'teilweise', typ, endung }
}

/** PDF: Info-Wörterbuch leeren und XMP-Metadaten entfernen (pdf-lib, nur im Browser). */
export async function pdf(d: Uint8Array): Promise<Ergebnis> {
	const { PDFDocument, PDFName } = await import('pdf-lib')
	const doc = await PDFDocument.load(d, { updateMetadata: false, ignoreEncryption: false })
	doc.setTitle('')
	doc.setAuthor('')
	doc.setSubject('')
	doc.setKeywords([])
	doc.setCreator('')
	doc.setProducer('')
	doc.setCreationDate(new Date(0))
	doc.setModificationDate(new Date(0))
	doc.catalog.delete(PDFName.of('Metadata'))
	const daten = await doc.save({ useObjectStreams: true, updateFieldAppearances: false })
	return { daten, status: 'teilweise', typ: 'application/pdf', endung: 'pdf' }
}

const ENDUNGEN: Record<string, string[]> = {
	jpeg: ['jpg'],
	png: ['png'],
	webp: ['webp'],
	pdf: ['pdf'],
	text: ['txt'],
	ooxml: ['docx', 'xlsx', 'pptx', 'zip'],
	odf: ['odt', 'ods', 'odp'],
	zip: ['zip'],
}

/**
 * Dateiname für das Speichern eines Anhangs. Name und Typ in den Metadaten stammen vom Absender und sind nicht
 * vertrauenswürdig (z. B. „rechnung.pdf.exe“): Die Endung folgt allein dem Inhalt, der Name behält nur harmlose
 * Zeichen. Unbekannter Inhalt wird „.bin“.
 */
export function sichererName(d: Uint8Array, name: string, ersatz: string): string {
	const erlaubt = ENDUNGEN[typ(d)] ?? ['bin']
	const teile = name.split('.')
	const angegeben = teile.length > 1 ? (teile.pop() ?? '').toLowerCase() : ''
	const endung = erlaubt.includes(angegeben) ? angegeben : erlaubt[0]!
	const basis = teile.join('_').replace(/[^\p{L}\p{N} _-]+/gu, '_').replace(/^[\s_.-]+|[\s_.-]+$/g, '').slice(0, 80)
	return `${basis === '' ? ersatz : basis}.${endung}`
}

export async function bereinigen(d: Uint8Array): Promise<Ergebnis> {
	const t = typ(d)
	try {
		switch (t) {
		case 'jpeg': return { daten: jpeg(d), status: 'bereinigt', typ: 'image/jpeg', endung: 'jpg' }
		case 'png': return { daten: png(d), status: 'bereinigt', typ: 'image/png', endung: 'png' }
		case 'webp': return { daten: webp(d), status: 'bereinigt', typ: 'image/webp', endung: 'webp' }
		case 'ooxml':
		case 'odf': return buero(d, t)
		case 'pdf': return await pdf(d)
		case 'text': return { daten: d, status: 'nicht_noetig', typ: 'text/plain', endung: 'txt' }
		}
	} catch {
		// kaputte oder verschlüsselte Datei: unverändert, ehrlich markiert
	}
	return { daten: d, status: 'nicht_bereinigt', typ: 'application/octet-stream', endung: 'bin' }
}
