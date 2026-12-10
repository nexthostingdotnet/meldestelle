// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// @vitest-environment node
import { strFromU8, strToU8, unzipSync, zipSync } from 'fflate'
import { PDFDocument } from 'pdf-lib'
import { describe, expect, it } from 'vitest'
import { bereinigen, sichererName, typ } from '../bereinigung.ts'

const text = (d: Uint8Array) => Array.from(d, (b) => String.fromCharCode(b)).join('')
const bytes = (t: string) => Array.from(new TextEncoder().encode(t))

function jpegMitExif(ausrichtung: number): Uint8Array {
	const gps = 'GPS-Breite 51.05 Kamera Testmodell'
	const tiff = [0x4D, 0x4D, 0, 0x2A, 0, 0, 0, 8, 0, 1, 0x01, 0x12, 0, 3, 0, 0, 0, 1, 0, ausrichtung, 0, 0, 0, 0, 0, 0, 0, 0]
	const exif = [0x45, 0x78, 0x69, 0x66, 0, 0, ...tiff, ...bytes(gps)]
	const app1 = [0xFF, 0xE1, (exif.length + 2) >> 8, (exif.length + 2) & 0xFF, ...exif]
	const kommentar = [0xFF, 0xFE, 0, 9, ...bytes('geheim!')]
	const sos = [0xFF, 0xDA, 0, 2, 1, 2, 3, 0xFF, 0xD9]
	return new Uint8Array([0xFF, 0xD8, ...app1, ...kommentar, ...sos])
}

function pngChunk(art: string, daten: Uint8Array): number[] {
	const n = daten.length
	return [n >> 24, (n >> 16) & 255, (n >> 8) & 255, n & 255, ...bytes(art), ...daten, 0, 0, 0, 0]
}

describe('Bereinigung im Browser', () => {
	it('JPEG: EXIF (GPS, Kamera) und Kommentar weg, Ausrichtung bleibt', async () => {
		const e = await bereinigen(jpegMitExif(6))
		expect(e.status).toBe('bereinigt')
		expect(text(e.daten)).not.toContain('GPS-Breite')
		expect(text(e.daten)).not.toContain('geheim!')
		expect(text(e.daten)).toContain('Exif')
		expect(e.daten[e.daten.length - 1]).toBe(0xD9)
	})

	it('PNG: Text-Chunks weg, Bilddaten bleiben', async () => {
		const sig = [0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A]
		const d = new Uint8Array([...sig, ...pngChunk('IHDR', new Uint8Array(13)), ...pngChunk('tEXt', strToU8('Author\0Max Mustermann')),
			...pngChunk('IDAT', new Uint8Array([1, 2, 3])), ...pngChunk('IEND', new Uint8Array(0))])
		const e = await bereinigen(d)
		expect(typ(d)).toBe('png')
		expect(text(e.daten)).not.toContain('Mustermann')
		expect(text(e.daten)).toContain('IDAT')
	})

	it('DOCX: Autor und Firma aus docProps und Kommentaren entfernt', async () => {
		const d = zipSync({
			'[Content_Types].xml': strToU8('<Types/>'),
			'docProps/core.xml': strToU8('<cp:coreProperties><dc:creator>Max Mustermann</dc:creator></cp:coreProperties>'),
			'docProps/app.xml': strToU8('<Properties><Company>Geheim GmbH</Company></Properties>'),
			'word/document.xml': strToU8('<w:document/>'),
			'word/comments.xml': strToU8('<w:comment w:author="Max Mustermann" w:initials="MM"/>'),
		})
		const e = await bereinigen(d)
		expect(e.endung).toBe('docx')
		const z = unzipSync(e.daten)
		const alles = Object.values(z).map((v) => strFromU8(v)).join('')
		expect(alles).not.toContain('Mustermann')
		expect(alles).not.toContain('Geheim GmbH')
	})

	it('PDF: Autor, Titel und Programm entfernt', async () => {
		const doc = await PDFDocument.create()
		doc.addPage()
		doc.setAuthor('Max Mustermann')
		doc.setTitle('Interne Liste')
		const d = await doc.save({ useObjectStreams: false })
		const e = await bereinigen(d)
		expect(e.typ).toBe('application/pdf')
		const neu = await PDFDocument.load(e.daten, { updateMetadata: false })
		expect(neu.getAuthor() ?? '').toBe('')
		expect(neu.getTitle() ?? '').toBe('')
	})

	it('kaputte Datei bleibt unverändert und wird ehrlich markiert', async () => {
		const d = new Uint8Array([0xFF, 0xD8, 0xFF, 0x00, 0x01])
		const e = await bereinigen(d)
		expect(e.status).toBe('nicht_bereinigt')
	})
})

describe('Dateiname beim Herunterladen (Fund N7)', () => {
	const exe = new Uint8Array([0x4D, 0x5A, 0x90, 0x00, 0x03, 0x00])
	const pdfKopf = strToU8('%PDF-1.7\n')

	it('Endung folgt dem Inhalt, nicht der Angabe des Absenders', () => {
		expect(sichererName(exe, 'rechnung.pdf.exe', 'Anhang-1')).toBe('rechnung_pdf.bin')
		expect(sichererName(exe, 'rechnung.pdf', 'Anhang-1')).toBe('rechnung.bin')
		expect(sichererName(pdfKopf, 'rechnung.exe', 'Anhang-1')).toBe('rechnung.pdf')
		expect(sichererName(strToU8('<script>alert(1)</script>'), 'seite.html', 'Anhang-1')).toBe('seite.txt')
	})

	it('passende Endung bleibt, gefährliche Zeichen werden ersetzt', () => {
		expect(sichererName(pdfKopf, 'Bericht März.PDF', 'Anhang-1')).toBe('Bericht März.pdf')
		expect(sichererName(pdfKopf, '../../etc/passwd', 'Anhang-1')).toBe('Anhang-1.pdf')
		expect(sichererName(pdfKopf, 'a/b\\c:d.pdf', 'Anhang-1')).toBe('a_b_c_d.pdf')
		expect(sichererName(pdfKopf, '', 'Anhang-7')).toBe('Anhang-7.pdf')
	})
})
