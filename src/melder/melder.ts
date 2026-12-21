// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Öffentliche Meldeseite (ohne Vue, ohne Nextcloud-Kern-JS). Mit JavaScript wird die Meldung samt Anhängen im
 * Browser bereinigt und verschlüsselt; der Server sieht nur Chiffrat. Ohne JavaScript funktioniert das Formular
 * weiter (Server verschlüsselt sofort im Arbeitsspeicher).
 */
import './melder.css'
import { bereinigen, type Ergebnis } from '../bereinigung/bereinigung.ts'
import * as k from '../krypto/krypto.ts'

document.documentElement.classList.add('ms-js')

const formular = document.querySelector<HTMLFormElement>('#ms-formular')
if (formular !== null) {
	einrichten(formular)
}
const antwort = document.querySelector<HTMLFormElement>('#ms-antwort')
if (antwort !== null) {
	antwortEinrichten(antwort)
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

type Melden = (t: string, fehler?: boolean) => void
/** Ausgewählter Anhang: wird sofort bereinigt, damit die Person das Ergebnis sieht, bevor sie sendet. */
interface Anhang { name: string, groesse: number, ergebnis: Ergebnis | null }

/** Statuszeile unter dem Formular */
function meldenAn(): Melden {
	const status = document.querySelector<HTMLElement>('#ms-status')
	return (t, fehler = false) => {
		if (status !== null) {
			status.textContent = t
			status.classList.toggle('ms-status--fehler', fehler)
		}
	}
}

/** Was aus dem Anhang entfernt wurde. „Nicht bereinigt“ (z. B. HEIC, Video) muss die Person vor dem Senden sehen. */
function bereinigtText(e: Ergebnis): string {
	return ({ bereinigt: text('bereinigt'), teilweise: text('teilweise'), nicht_bereinigt: text('nichtBereinigt'), nicht_noetig: text('text') })[e.status]
}

/**
 * Dateiauswahl mit Liste: mehrfach auswählen, entfernen, Grenzen, versteckte Daten im Browser entfernen.
 * Rückgabe wartet, bis alle Dateien bereinigt sind.
 */
function anhaengeVerwalten(f: HTMLFormElement, melden: Melden): () => Promise<Ergebnis[]> {
	const eingabe = f.querySelector<HTMLInputElement>('#ms-anhang')
	const liste = document.querySelector<HTMLUListElement>('#ms-anhang-liste')
	const maxMb = Number(f.dataset.maxMb ?? '10')
	const anzahl = Number(f.dataset.anzahl ?? '5')
	const summeMb = Number(f.dataset.summeMb ?? '100')
	let dateien: Anhang[] = []
	let laeuft: Promise<void> = Promise.resolve()

	const zeichnen = () => {
		liste?.replaceChildren(...dateien.map((d) => {
			const li = document.createElement('li')
			li.append(`${d.name} (${Math.ceil(d.groesse / 1024)} KB) `)
			if (d.ergebnis !== null) {
				const st = document.createElement('span')
				st.className = d.ergebnis.status === 'nicht_bereinigt' ? 'ms-anhang__warnung' : 'ms-klein'
				st.textContent = `– ${bereinigtText(d.ergebnis)} `
				li.append(st)
			}
			const b = document.createElement('button')
			b.type = 'button'
			b.className = 'ms-knopf ms-knopf--klein'
			b.textContent = text('entfernen')
			b.setAttribute('aria-label', `${text('entfernen')}: ${d.name}`)
			b.addEventListener('click', () => {
				dateien = dateien.filter((x) => x !== d)
				melden('')
				zeichnen()
				eingabe?.focus()
			})
			li.append(b)
			return li
		}))
	}

	eingabe?.addEventListener('change', () => {
		const neu = Array.from(eingabe.files ?? [])
		eingabe.value = ''
		const vorher = dateien.reduce((s, d) => s + d.groesse, 0)
		let fehler = ''
		let passt = neu.filter((d) => d.size <= maxMb * 1048576)
		if (passt.length < neu.length) {
			fehler = text('zuGross')
		}
		if (dateien.length + passt.length > anzahl) {
			passt = passt.slice(0, Math.max(0, anzahl - dateien.length))
			fehler = text('zuViele')
		}
		// Summe je Meldung (Server prüft ebenso): neu gewählte Dateien wieder herausnehmen
		if (vorher + passt.reduce((s, d) => s + d.size, 0) > summeMb * 1048576) {
			passt = []
			fehler = text('summe')
		}
		melden(fehler, fehler !== '')
		const eintraege = passt.map((d): [File, Anhang] => [d, { name: d.name, groesse: d.size, ergebnis: null }])
		dateien = dateien.concat(eintraege.map(([, a]) => a))
		zeichnen()
		laeuft = laeuft.then(async () => {
			for (const [datei, a] of eintraege) {
				if (!dateien.includes(a)) {
					continue
				}
				try {
					a.ergebnis = await bereinigen(new Uint8Array(await datei.arrayBuffer()))
				} catch {
					// Datei nicht (mehr) lesbar: lieber sichtbar weglassen als ohne den Beleg senden
					dateien = dateien.filter((x) => x !== a)
					melden(text('anhang') || text('fehler'), true)
				}
				zeichnen()
			}
		})
	})

	return async () => {
		await laeuft
		return dateien.flatMap((d) => d.ergebnis === null ? [] : [d.ergebnis])
	}
}

/**
 * Antwort im Postfach: normales Formular, der Server verschlüsselt. Mit JavaScript werden die Anhänge vorher im
 * Browser bereinigt – der Server kann das bei PDF nicht. Dateinamen gehen dabei verloren (sie verraten oft den Namen).
 */
function antwortEinrichten(f: HTMLFormElement): void {
	const melden = meldenAn()
	const anhaenge = anhaengeVerwalten(f, melden)
	const eingabe = f.querySelector<HTMLInputElement>('#ms-anhang')
	let fertig = false
	f.addEventListener('submit', async (e) => {
		if (fertig || eingabe === null) {
			return
		}
		e.preventDefault()
		const knopf = f.querySelector<HTMLButtonElement>('button[type="submit"]')
		if (knopf !== null) {
			knopf.disabled = true
		}
		const dt = new DataTransfer()
		for (const [i, b] of (await anhaenge()).entries()) {
			dt.items.add(new File([b.daten as BlobPart], `Anhang-${i + 1}.${b.endung}`, { type: 'application/octet-stream' }))
		}
		eingabe.files = dt.files
		fertig = true
		f.submit()
	})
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

	const melden = meldenAn()
	const anhaenge = anhaengeVerwalten(f, melden)

	f.addEventListener('submit', async (e) => {
		e.preventDefault()
		if (!f.reportValidity()) {
			return
		}
		// nur Leerzeichen: Der Server sieht den verschlüsselten Text nicht und könnte es nicht ablehnen
		if (feld(f, 'beschreibung').trim() === '') {
			melden(text('beschreibung'), true)
			f.querySelector<HTMLElement>('#ms-beschreibung')?.focus()
			return
		}
		const knopf = f.querySelector<HTMLButtonElement>('#ms-senden')
		if (knopf !== null) {
			knopf.disabled = true
		}
		try {
			const dateien = await anhaenge()
			try {
				await senden(f, dateien, melden)
			} catch (err) {
				// Die Stelle hat inzwischen den Schlüssel gewechselt: neue Schlüssel stehen am Formular, einmal neu versiegeln
				if (!(err instanceof Error) || err.message !== 'schluessel') {
					throw err
				}
				await senden(f, dateien, melden)
			}
		} catch (err) {
			const grund = err instanceof Error ? err.message : ''
			const bekannt: Record<string, string> = {
				drossel: text('drossel'),
				marke: text('marke'),
				anhang_tag: text('anhangTag'),
				anhang_groesse: text('zuGross'),
				anhang_summe: text('summe'),
				anhang_anzahl: text('zuViele'),
				mail: text('mail'),
			}
			melden(bekannt[grund] || text('fehler'), true)
			if (knopf !== null) {
				knopf.disabled = false
			}
		}
	})
}

async function senden(f: HTMLFormElement, dateien: Ergebnis[], melden: Melden): Promise<void> {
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

	daten.append('pk', pkText)

	for (const [i, b] of dateien.entries()) {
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
	const json = await antwort.json().catch(() => ({})) as { nummer?: string, eingang?: string, rueckmeldung?: string, fehler?: string, pk?: string, pk_ausweich?: string }
	if (json.fehler === 'schluessel' && typeof json.pk === 'string') {
		f.dataset.pk = json.pk
		f.dataset.pkAw = json.pk_ausweich ?? ''
	}
	if (!antwort.ok || typeof json.nummer !== 'string') {
		throw new Error(json.fehler ?? 'fehler')
	}
	danke(json.nummer, k.gruppiert(code), json.eingang ?? '', json.rueckmeldung ?? '', dateien.some((d) => d.status === 'nicht_bereinigt'))
}

function danke(nummer: string, code: string, eingang: string, rueckmeldung: string, nichtBereinigt: boolean): void {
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
	const warnung = kopie.querySelector<HTMLElement>('#ms-danke-nicht-bereinigt')
	if (warnung !== null) {
		warnung.hidden = !nichtBereinigt
	}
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
