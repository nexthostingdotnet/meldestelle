// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Öffentliche Meldeseite (ohne Vue, ohne Nextcloud-Kern-JS). Mit JavaScript wird die Meldung samt Anhängen im
 * Browser bereinigt und verschlüsselt; der Server sieht nur Chiffrat. Ohne JavaScript funktioniert das Formular
 * weiter (Server verschlüsselt sofort im Arbeitsspeicher).
 */
import './melder.css'
import { bereinigen } from '../bereinigung/bereinigung.ts'
import * as k from '../krypto/krypto.ts'

document.documentElement.classList.add('ms-js')

const formular = document.querySelector<HTMLFormElement>('#ms-formular')
if (formular !== null) {
	einrichten(formular)
}

function text(name: string): string {
	return document.querySelector<HTMLElement>('#ms-texte')?.dataset[name] ?? ''
}

function feld(f: HTMLFormElement, name: string): string {
	const e = f.elements.namedItem(name)
	if (e instanceof RadioNodeList) {
		return e.value
	}
	if (e instanceof HTMLInputElement && e.type === 'checkbox') {
		return e.checked ? (e.value || '1') : ''
	}
	return e instanceof HTMLInputElement || e instanceof HTMLTextAreaElement || e instanceof HTMLSelectElement ? e.value : ''
}

function einrichten(f: HTMLFormElement): void {
	const nameBlock = document.querySelector<HTMLElement>('#ms-name')
	const anonymUmschalten = () => {
		if (nameBlock !== null) {
			nameBlock.hidden = feld(f, 'anonym') !== '0'
		}
	}
	f.querySelectorAll<HTMLInputElement>('input[name="anonym"]').forEach((r) => r.addEventListener('change', anonymUmschalten))
	anonymUmschalten()

	const eingabe = f.querySelector<HTMLInputElement>('#ms-anhang')
	const liste = document.querySelector<HTMLUListElement>('#ms-anhang-liste')
	let dateien: File[] = []
	const maxMb = Number(f.dataset.maxMb ?? '10')
	const anzahl = Number(f.dataset.anzahl ?? '5')
	const summeMb = Number(f.dataset.summeMb ?? '100')
	const status = document.querySelector<HTMLElement>('#ms-status')
	const melden = (t: string, fehler = false) => {
		if (status !== null) {
			status.textContent = t
			status.classList.toggle('ms-status--fehler', fehler)
		}
	}
	const zeichnen = () => {
		if (liste === null) {
			return
		}
		liste.replaceChildren(...dateien.map((d, i) => {
			const li = document.createElement('li')
			li.textContent = `${d.name} (${Math.ceil(d.size / 1024)} KB) `
			const b = document.createElement('button')
			b.type = 'button'
			b.className = 'ms-knopf ms-knopf--klein'
			b.textContent = text('entfernen')
			b.setAttribute('aria-label', `${text('entfernen')}: ${d.name}`)
			b.addEventListener('click', () => {
				dateien.splice(i, 1)
				zeichnen()
				eingabe?.focus()
			})
			li.append(b)
			return li
		}))
	}
	eingabe?.addEventListener('change', () => {
		const neu = Array.from(eingabe.files ?? [])
		dateien = dateien.concat(neu)
		eingabe.value = ''
		if (dateien.length > anzahl) {
			dateien = dateien.slice(0, anzahl)
			melden(text('zuViele'), true)
		} else if (dateien.some((d) => d.size > maxMb * 1048576)) {
			dateien = dateien.filter((d) => d.size <= maxMb * 1048576)
			melden(text('zuGross'), true)
		} else if (dateien.reduce((s, d) => s + d.size, 0) > summeMb * 1048576) {
			// Summe je Meldung (Server prüft ebenso): neu gewählte Dateien wieder herausnehmen
			dateien = dateien.slice(0, dateien.length - neu.length)
			melden(text('zuGross'), true)
		} else {
			melden('')
		}
		zeichnen()
	})

	f.addEventListener('submit', async (e) => {
		e.preventDefault()
		if (!f.reportValidity()) {
			return
		}
		const knopf = f.querySelector<HTMLButtonElement>('#ms-senden')
		if (knopf !== null) {
			knopf.disabled = true
		}
		try {
			await senden(f, dateien, melden)
		} catch (err) {
			const grund = err instanceof Error ? err.message : ''
			melden(grund === 'drossel' ? text('drossel') : grund === 'marke' ? text('marke') : grund === 'anhang_tag' ? text('anhangTag') : text('fehler'), true)
			if (knopf !== null) {
				knopf.disabled = false
			}
		}
	})
}

async function senden(f: HTMLFormElement, dateien: File[], melden: (t: string, fehler?: boolean) => void): Promise<void> {
	melden(text('verschluesseln'))
	const s = await k.sodium()
	const ausweich = feld(f, 'ausweich') === '1'
	const pkText = ausweich ? (f.dataset.pkAw ?? '') : (f.dataset.pk ?? '')
	const pk = k.unb64(s, pkText)
	const anonym = feld(f, 'anonym') !== '0'

	const fallSchl = k.neuerSchluessel(s)
	const dialogSchl = k.neuerSchluessel(s)
	const code = k.neuerCode(s)
	const melder = k.ausCode(s, code)

	const daten = new FormData()
	daten.append('marke', feld(f, 'marke'))
	daten.append('website', feld(f, 'website'))
	// CRA-Kanal (Sicherheitslücke): gleiche Felder wie der Server ohne JavaScript (MeldungDienst::craFelder)
	const cra = f.dataset.art === 'cra'
		? {
			produkt: feld(f, 'produkt'),
			version: feld(f, 'version').trim(),
			schritte: feld(f, 'schritte').trim(),
			auswirkung: feld(f, 'auswirkung').trim(),
			ausgenutzt: ['ja', 'nein'].includes(feld(f, 'ausgenutzt')) ? feld(f, 'ausgenutzt') : 'unbekannt',
			cvss: feld(f, 'cvss').trim(),
			nennung: !anonym && feld(f, 'nennung') === '1',
		}
		: null
	daten.append('kopf', k.jsonVerschluesseln(s, { v: 1, kategorie: cra === null ? feld(f, 'kategorie') : '', titel: '', anonym, ...(cra === null ? {} : { art: 'cra' }) }, fallSchl))
	daten.append('meldung', k.jsonVerschluesseln(s, {
		v: 1,
		beschreibung: feld(f, 'beschreibung').trim(),
		wann_wo: cra === null ? feld(f, 'wann_wo').trim() : '',
		beteiligte: cra === null ? feld(f, 'beteiligte').trim() : '',
		name: anonym ? '' : feld(f, 'name').trim(),
		kontakt: anonym ? '' : feld(f, 'kontakt').trim(),
		gespraech: cra === null && feld(f, 'gespraech') === '1',
		...(cra === null ? {} : { art: 'cra', cra }),
	}, fallSchl))
	daten.append('h_fall', k.versiegeln(s, fallSchl, pk))
	daten.append('h_dialog', k.versiegeln(s, dialogSchl, pk))
	daten.append('h_melder', k.versiegeln(s, dialogSchl, melder.pk))
	daten.append('melder_pk', k.b64(s, melder.pk))
	daten.append('melder_auth', melder.authHash)
	daten.append('ausweich', ausweich ? '1' : '0')
	daten.append('gespraech', feld(f, 'gespraech') === '1' ? '1' : '0')
	daten.append('mail', feld(f, 'mail'))

	for (const [i, d] of dateien.entries()) {
		melden(text('bereinigen').replace('%s', d.name))
		const b = await bereinigen(new Uint8Array(await d.arrayBuffer()))
		const c = k.dateiVerschluesseln(s, b.daten, fallSchl)
		daten.append('anhang[]', new Blob([c as BlobPart], { type: 'application/octet-stream' }), `a${i}.bin`)
		daten.append('anhang_meta[]', k.jsonVerschluesseln(s, { v: 1, name: `Anhang-${i + 1}.${b.endung}`, typ: b.typ, status: b.status }, fallSchl))
	}
	s.memzero(fallSchl)
	s.memzero(dialogSchl)
	s.memzero(melder.sk)

	melden(text('senden'))
	const antwort = await fetch(f.dataset.senden ?? '', {
		method: 'POST',
		body: daten,
		credentials: 'omit',
		headers: { Accept: 'application/json' },
		referrerPolicy: 'no-referrer',
	})
	const json = await antwort.json().catch(() => ({})) as { nummer?: string, eingang?: string, rueckmeldung?: string, fehler?: string }
	if (!antwort.ok || typeof json.nummer !== 'string') {
		throw new Error(json.fehler ?? 'fehler')
	}
	danke(json.nummer, k.gruppiert(code), json.eingang ?? '', json.rueckmeldung ?? '')
}

function danke(nummer: string, code: string, eingang: string, rueckmeldung: string): void {
	const vorlage = document.querySelector<HTMLTemplateElement>('#ms-danke')
	const inhalt = document.querySelector<HTMLElement>('#inhalt')
	if (vorlage === null || inhalt === null) {
		return
	}
	const kopie = vorlage.content.cloneNode(true) as DocumentFragment
	const setzen = (name: string, wert: string) => kopie.querySelectorAll<HTMLElement>(`[data-feld="${name}"]`).forEach((e) => { e.textContent = wert })
	setzen('nummer', nummer)
	setzen('code', code)
	setzen('eingang', eingang)
	setzen('rueckmeldung', rueckmeldung)
	inhalt.replaceChildren(kopie)
	const inhaltText = `${nummer}\n${code}\n`
	inhalt.querySelector('[data-aktion="kopieren"]')?.addEventListener('click', () => {
		navigator.clipboard?.writeText(inhaltText)
	})
	inhalt.querySelector('[data-aktion="speichern"]')?.addEventListener('click', () => {
		const a = document.createElement('a')
		a.href = URL.createObjectURL(new Blob([inhaltText], { type: 'text/plain' }))
		a.download = `${nummer}.txt`
		a.click()
		setTimeout(() => URL.revokeObjectURL(a.href), 1000)
	})
	inhalt.querySelector<HTMLElement>('#ms-danke-titel')?.focus()
	window.scrollTo(0, 0)
}
