/**
 * SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * security.txt nach RFC 9116 aus den CRA-Einstellungen eines Kanals. Rein im Browser; die App veröffentlicht nichts.
 */

export interface SecurityTxtDaten {
	/** öffentliche Adresse des Meldekanals (erster Contact) */
	adresse: string
	/** weitere Kontaktmöglichkeit: E-Mail oder https */
	kontakt: string
	/** Ablaufdatum JJJJ-MM-TT */
	ablauf: string
	sprachen: string[]
	richtlinie: string
	kanonisch: string
	csaf: string
	danksagung: string
}

/** Nur eine Zeile, ohne Steuerzeichen (eine eingeschmuggelte Zeile könnte sonst ein eigenes Feld setzen). */
function zeile(v: string): string {
	// eslint-disable-next-line no-control-regex
	return v.replace(/[\u0000-\u001f\u007f]/g, '').trim()
}

function istHttps(v: string): boolean {
	return /^https:\/\/[^\s<>"\\]+$/.test(v)
}

function istMail(v: string): boolean {
	return /^[^\s@<>"]+@[^\s@<>"]+\.[^\s@<>"]+$/.test(v)
}

export function securityTxt(d: SecurityTxtDaten): string {
	const z: string[] = [
		'# security.txt (RFC 9116)',
		'# Reports are received through an encrypted reporting channel.',
	]
	const adresse = zeile(d.adresse)
	if (istHttps(adresse) || /^http:\/\/localhost[:/]/.test(adresse)) {
		z.push('Contact: ' + adresse)
	}
	const kontakt = zeile(d.kontakt)
	if (istMail(kontakt)) {
		z.push('Contact: mailto:' + kontakt)
	} else if (istHttps(kontakt)) {
		z.push('Contact: ' + kontakt)
	}
	const ablauf = /^\d{4}-\d{2}-\d{2}$/.test(d.ablauf) ? d.ablauf : new Date(Date.now() + 360 * 86400000).toISOString().slice(0, 10)
	z.push('Expires: ' + ablauf + 'T23:59:59Z')
	const sprachen = d.sprachen.map(zeile).filter((s) => /^[a-z]{2,3}(-[A-Za-z0-9]{2,8})*$/.test(s))
	if (sprachen.length) {
		z.push('Preferred-Languages: ' + sprachen.join(', '))
	}
	for (const [feld, wert] of [['Policy', d.richtlinie], ['Acknowledgments', d.danksagung], ['CSAF', d.csaf], ['Canonical', d.kanonisch]] as const) {
		const w = zeile(wert)
		if (istHttps(w)) {
			z.push(feld + ': ' + w)
		}
	}
	return z.join('\n') + '\n'
}

/** Kurzkennung aus einem Produktnamen: a–z, 0–9 und Bindestrich, eindeutig gegenüber den vorhandenen. */
export function kennung(name: string, vorhanden: string[]): string {
	const basis = name.normalize('NFKD').replace(/[\u0300-\u036f]/g, '').toLowerCase()
		.replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 36) || 'produkt'
	let id = basis
	for (let n = 2; vorhanden.includes(id); n++) {
		id = basis + '-' + n
	}
	return id
}
