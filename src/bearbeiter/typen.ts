// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

export interface Werte {
	bestaetigung_tage: number
	rueckmeldung_monate: number
	verlaengerbar_monate: number
	gespraech_tage: number | null
	loesch_regel: string
	loesch_jahre: number
	anonym_pflicht: boolean
	[schl: string]: unknown
}

export interface CraProdukt { id: string, name: string, versionen: string, cpe: string }

/** CRA-Angaben eines Schwachstellen-Kanals (nur dort gesetzt) */
export interface KanalCra {
	produkte: CraProdukt[]
	hersteller: string
	kontakt: string
	csaf_ns: string
	koordinator: string
	offenlegung_tage: number
}

export interface Kanal {
	id: number
	name: string
	art?: 'hinweis' | 'cra'
	cra?: KanalCra | null
	profil: string
	status: string
	adresse: string
	ort: 'server' | 'bearbeiter'
	ort_aw: 'server' | 'bearbeiter' | null
	pk: string
	pk_aw: string | null
	gen: number
	gen_aw: number
	pruefwert: string
	notfall: boolean
	notfall_aw: boolean
	/** Schlüsselwechsel empfohlen (Prüfung 2 Nr. 39) */
	wechsel?: boolean
	wechsel_aw?: boolean
	rollen: { rolle: string, status: string, von: string | null, bis: string | null, gilt: boolean }[]
	werte: Werte
	kategorien: { wert: string, text: string }[]
	bearbeiter: { user_id: string, name: string, rolle: string, status: string }[]
	sprachen: string[]
}

export interface Start {
	kanaele: Kanal[]
	schluessel: { pk: string, pruefwert: string } | null
	freigaben: boolean
	heute: string
}

export interface Huelle { art: 'fall' | 'dialog', empf_typ: string, gen: number, huelle: string }

export interface Ampel { ampel: 'aus' | 'gruen' | 'gelb' | 'rot', art: string | null, faellig: string | null, tage: number | null }

export type CraStufe = 'fruehwarnung' | 'meldung' | 'abschluss'

export interface CraUhr {
	art: 'schwachstelle' | 'vorfall'
	beginn: number
	profil: { quelle: 'app' | 'signiert', stand: string, version: string }
	stufen: { stufe: CraStufe, bis: number | null, erledigt: number | null, zustand: 'erledigt' | 'wartet' | 'ueberfaellig' | 'offen' }[]
}

export interface CraAnker { ereignis: string, zeit: number, hash: string, server_zeit: number | null, salz: string, tag: string | null, seq: number | null, beleg: string | null }

/** CRA-Daten eines Falls; triage ist mit dem Fallschlüssel verschlüsselt */
export interface CraFall {
	triage: string | null
	art: 'schwachstelle' | 'vorfall' | null
	beginn: number | null
	massnahme: number | null
	fw: number | null
	mel: number | null
	ab: number | null
	uhr: CraUhr | null
	anker: CraAnker[]
	server: boolean
}

/** Angaben der meldenden Person auf dem Schwachstellen-Formular */
export interface Fall {
	id: number
	kanal_id: number
	nummer: string
	status: 'neu' | 'pruefung' | 'bearbeitung' | 'rueckfrage' | 'abgeschlossen'
	quelle: string
	modus: string
	ausweich: boolean
	eingang: string
	bestaetigt: string | null
	bestaetigung_faellig: string
	rueckm_faellig: string | null
	rueckm_tag: string | null
	verlaengert_bis: string | null
	gespraech_faellig: string | null
	untersuchung: string | null
	abschluss: string | null
	loeschen_ab: string | null
	loesch_sperre_bis: string | null
	zustaendig: string | null
	ungelesen: boolean
	kopf: string
	huellen: Huelle[]
	ampel: Ampel | null
	/** Fristuhr bei Fällen in Schwachstellen-Kanälen */
	cra_uhr?: CraUhr | null
	rechte: string[]
	nur_freigabe: boolean
}

export interface Eintrag { id: number, typ: string, autor: string | null, schl_art: 'fall' | 'dialog', gen: number, inhalt: string, tag: string, zeit: number }
export interface Anhang { id: number, eintrag_id: number | null, schl_art: 'fall' | 'dialog', groesse: number, meta: string }

export interface FallDetail extends Fall {
	eintraege: Eintrag[]
	anhaenge: Anhang[]
	/** von: wer ausgeschlossen hat; antrag: wer das Aufheben beantragt hat (wartet auf eine zweite Person) */
	ausschluesse: { user_id: string, grund_art: string, von?: string, antrag?: string | null }[]
	freigaben: { user_id: string, bis: string }[]
	melder_zugang: boolean
	mail_hinweis: boolean
	verlaengerung_max: string | null
	cra?: CraFall | null
}

export interface CraMeldung { produkt: string, version: string, schritte: string, auswirkung: string, ausgenutzt: 'ja' | 'nein' | 'unbekannt', cvss: string, nennung: boolean }

export interface Kopf { v: number, kategorie: string, titel: string, anonym: boolean }
export interface Meldung { v: number, beschreibung: string, wann_wo: string, beteiligte: string, name: string, kontakt: string, gespraech: boolean, art?: 'cra', cra?: CraMeldung }
export interface AnhangMeta { v: number, name: string, typ: string, status: string }
