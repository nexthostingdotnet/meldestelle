// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
import type { CraUhr } from '../typen.ts'

import { describe, expect, it } from 'vitest'
import { kennung, securityTxt } from '../../admin/securityTxt.ts'
import { csafBauen, csafDateiname, csafPruefen } from '../cra/csaf.ts'
import { aufrunden, basiswert31, istVektor40, schwere, vektorLesen31, vektorText31 } from '../cra/cvss.ts'
import { ausfuellhilfe, ausfuellhilfeText } from '../cra/enisa.ts'
import { leereTriage, triageLesen } from '../cra/triage.ts'

describe('CVSS 3.1', () => {
	// Werte aus dem Rechner von FIRST
	it.each([
		['CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H', 9.8],
		['CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:C/C:H/I:H/A:H', 10],
		['CVSS:3.1/AV:N/AC:L/PR:N/UI:R/S:C/C:L/I:L/A:N', 6.1],
		['CVSS:3.1/AV:L/AC:L/PR:L/UI:N/S:U/C:H/I:H/A:H', 7.8],
		['CVSS:3.1/AV:N/AC:H/PR:N/UI:N/S:U/C:H/I:N/A:N', 5.9],
		['CVSS:3.1/AV:P/AC:H/PR:H/UI:R/S:U/C:L/I:N/A:N', 1.6],
		['CVSS:3.1/AV:N/AC:L/PR:L/UI:N/S:C/C:L/I:L/A:N', 6.4],
		['CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:N/I:N/A:N', 0],
	])('%s → %s', (v, wert) => {
		const vk = vektorLesen31(v)
		expect(vk).not.toBeNull()
		expect(basiswert31(vk!)).toBe(wert)
		expect(vektorText31(vk!)).toBe(v)
	})

	it('rundet wie die Spezifikation', () => {
		expect(aufrunden(4.02)).toBe(4.1)
		expect(aufrunden(4.0)).toBe(4)
		expect(aufrunden(4.000001)).toBe(4)
	})

	it('lehnt kaputte Vektoren ab', () => {
		expect(vektorLesen31('CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H')).toBeNull()
		expect(vektorLesen31('CVSS:3.1/AV:X/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H')).toBeNull()
		expect(vektorLesen31('CVSS:3.1/AV:N/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H')).toBeNull()
		expect(vektorLesen31('CVSS:2.0/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H')).toBeNull()
		expect(vektorLesen31('')).toBeNull()
	})

	it('Schwere', () => {
		expect([0, 0.1, 3.9, 4, 6.9, 7, 8.9, 9, 10].map(schwere)).toEqual(['NONE', 'LOW', 'LOW', 'MEDIUM', 'MEDIUM', 'HIGH', 'HIGH', 'CRITICAL', 'CRITICAL'])
	})

	it('CVSS 4.0 nur der Form nach', () => {
		expect(istVektor40('CVSS:4.0/AV:N/AC:L/AT:N/PR:N/UI:N/VC:H/VI:H/VA:H/SC:N/SI:N/SA:N')).toBe(true)
		expect(istVektor40('CVSS:4.0/AV:N/AC:L/AT:N/PR:N/UI:N/VC:H/VI:H/VA:H/SC:N/SI:N/SA:N/E:A')).toBe(true)
		expect(istVektor40('CVSS:4.0/AV:N/AC:L')).toBe(false)
	})
})

describe('Triage lesen', () => {
	it('nimmt nur bekannte Felder mit passendem Typ', () => {
		const t = triageLesen({ titel: 'X', staaten: ['DE', 'US', 3], cvss_wert: 11, ausgenutzt: 'vielleicht', status: 'kaputt', fremd: 'y', cvss_version: '9' })
		expect(t.titel).toBe('X')
		expect(t.staaten).toEqual(['DE'])
		expect(t.cvss_wert).toBeNull()
		expect(t.ausgenutzt).toBe('unbekannt')
		expect(t.status).toBe('draft')
		expect(t.cvss_version).toBe('3.1')
		expect('fremd' in t).toBe(false)
	})
})

const produkt = { id: 'router', name: 'Router X', versionen: '2.x', cpe: 'cpe:2.3:h:muster:router_x:*:*:*:*:*:*:*:*' }

function triage() {
	return {
		...leereTriage(),
		titel: 'Umgehung der Anmeldung',
		zusammenfassung: 'Die Weboberfläche prüft das Sitzungstoken nicht.',
		produkt: 'router',
		betroffen: '< 2.4.1',
		behoben: '2.4.1',
		cve: 'CVE-2026-12345',
		cwe: 'CWE-287',
		cwe_name: 'Improper Authentication',
		cvss_vektor: 'CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H',
		ausgenutzt: 'ja' as const,
		update: 'Update auf 2.4.1',
		massnahmen_nutzer: 'Weboberfläche aus dem Internet nehmen',
		kennung: 'MUSTER-2026-001',
		dank: 'A. Forscherin',
	}
}

describe('CSAF', () => {
	it('baut ein vollständiges Advisory', () => {
		const d = { triage: triage(), produkt, hersteller: 'Muster GmbH', namensraum: 'https://muster.example', datum: '2026-12-11T10:00:00Z', appVersion: '0.11.0' }
		expect(csafPruefen(d)).toEqual([])
		const c = csafBauen(d) as { document: Record<string, unknown>, product_tree: unknown, vulnerabilities: Record<string, unknown>[] }
		expect(c.document.category).toBe('csaf_security_advisory')
		expect(c.document.csaf_version).toBe('2.0')
		expect((c.document.tracking as Record<string, unknown>).version).toBe('0.1.0')
		expect((c.document.publisher as Record<string, unknown>).namespace).toBe('https://muster.example')
		const v = c.vulnerabilities[0]!
		expect(v.cve).toBe('CVE-2026-12345')
		expect(v.cwe).toEqual({ id: 'CWE-287', name: 'Improper Authentication' })
		expect(v.product_status).toEqual({ known_affected: ['CSAFPID-0001'], fixed: ['CSAFPID-0002'] })
		expect((v.scores as { cvss_v3: Record<string, unknown> }[])[0]!.cvss_v3).toEqual({
			version: '3.1', vectorString: 'CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H', baseScore: 9.8, baseSeverity: 'CRITICAL',
		})
		expect((v.threats as unknown[]).length).toBe(1)
		expect(JSON.stringify(c.product_tree)).toContain('cpe:2.3:h:muster:router_x')
	})

	it('meldet fehlende Pflichtangaben', () => {
		const d = { triage: leereTriage(), produkt: null, hersteller: '', namensraum: 'http://unsicher', appVersion: '' }
		expect(csafPruefen(d).map((f) => f.feld)).toEqual(['titel', 'zusammenfassung', 'hersteller', 'namensraum', 'produkt', 'betroffen', 'kennung'])
	})

	it('CVSS 4.0 landet als Notiz, CWE ohne Name entfällt', () => {
		const t = { ...triage(), cvss_version: '4.0' as const, cvss_vektor: 'CVSS:4.0/AV:N/AC:L/AT:N/PR:N/UI:N/VC:H/VI:H/VA:H/SC:N/SI:N/SA:N', cvss_wert: 9.3, cwe_name: '', status: 'final' as const }
		const c = csafBauen({ triage: t, produkt, hersteller: 'M', namensraum: 'https://m.example', appVersion: '' }) as { vulnerabilities: Record<string, unknown>[], document: { tracking: { version: string } } }
		expect(c.vulnerabilities[0]!.scores).toBeUndefined()
		expect(c.vulnerabilities[0]!.cwe).toBeUndefined()
		expect(JSON.stringify(c.vulnerabilities[0]!.notes)).toContain('base score 9.3')
		expect(c.document.tracking.version).toBe('1')
	})

	it('Dateiname nach CSAF-Regel', () => {
		expect(csafDateiname('MUSTER-2026/001 x')).toBe('muster-2026_001_x.json')
		expect(csafDateiname('')).toBe('advisory.json')
	})
})

describe('Ausfüllhilfe', () => {
	const uhr: CraUhr = {
		art: 'schwachstelle',
		beginn: 1797000000,
		profil: { quelle: 'app', stand: '2026-12-11', version: '1.0' },
		stufen: [
			{ stufe: 'fruehwarnung', bis: 1797086400, erledigt: 1797010000, zustand: 'erledigt' },
			{ stufe: 'meldung', bis: 1797259200, erledigt: null, zustand: 'offen' },
			{ stufe: 'abschluss', bis: null, erledigt: null, zustand: 'wartet' },
		],
	}

	it('ordnet die Triage den drei Stufen zu und sagt, dass nichts gesendet wurde', () => {
		const a = ausfuellhilfe(triage(), uhr, 'schwachstelle', { hersteller: 'Muster GmbH', koordinator: 'CERT-Bund', produkt, beginn: 1797000000 }, 'NICHTS GESENDET')
		expect(a.stufen.map((s) => s.stufe)).toEqual(['fruehwarnung', 'meldung', 'abschluss'])
		expect(a.stufen[0]!.uebermittelt).toBe(new Date(1797010000 * 1000).toISOString())
		expect(a.stufen[0]!.felder.find((f) => f.feld === 'produkt')!.wert).toContain('Router X')
		expect(a.stufen[1]!.felder.find((f) => f.feld === 'cvss')!.wert).toContain('CVSS:3.1')
		const text = ausfuellhilfeText(a, (x) => x.toUpperCase())
		expect(text.startsWith('NICHTS GESENDET')).toBe(true)
		expect(text).toContain('== FRUEHWARNUNG ==')
	})

	it('Vorfall fragt nach böswilliger Handlung und Ursache', () => {
		const a = ausfuellhilfe(triage(), null, 'vorfall', { hersteller: '', koordinator: '', produkt: null, beginn: null }, '')
		expect(a.stufen[0]!.felder.map((f) => f.feld)).toContain('boeswillig')
		expect(a.stufen[2]!.felder.map((f) => f.feld)).toContain('ursache')
		expect(a.stufen[0]!.bis).toBeNull()
	})
})

describe('security.txt', () => {
	it('schreibt RFC-9116-Felder und lässt eingeschmuggelte Zeilen nicht durch', () => {
		const s = securityTxt({
			adresse: 'https://cloud.example/apps/meldestelle/m/abc',
			kontakt: 'security@muster.example',
			ablauf: '2027-12-01',
			sprachen: ['en', 'de', 'x y'],
			richtlinie: 'https://muster.example/cvd\nContact: https://boese.example',
			kanonisch: 'https://muster.example/.well-known/security.txt',
			csaf: '',
			danksagung: 'javascript:alert(1)',
		})
		expect(s).toContain('Contact: https://cloud.example/apps/meldestelle/m/abc\n')
		expect(s).toContain('Contact: mailto:security@muster.example\n')
		expect(s).toContain('Expires: 2027-12-01T23:59:59Z\n')
		expect(s).toContain('Preferred-Languages: en, de\n')
		expect(s).toContain('Canonical: https://muster.example/.well-known/security.txt')
		expect(s).not.toContain('boese.example')
		expect(s).not.toContain('Acknowledgments')
		expect(s).not.toContain('javascript')
	})

	it('Kurzkennung aus Produktnamen', () => {
		expect(kennung('Router X 2000', [])).toBe('router-x-2000')
		expect(kennung('Über-Gerät', ['uber-gerat'])).toBe('uber-gerat-2')
		expect(kennung('!!!', [])).toBe('produkt')
	})
})
