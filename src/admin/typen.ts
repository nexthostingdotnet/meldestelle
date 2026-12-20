// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

export interface CraFristProfil {
	quelle: 'app' | 'signiert'
	stand: string
	version: string
	gilt_ab: string
	schwachstelle: { fruehwarnung_stunden: number, meldung_stunden: number, abschluss_tage: number }
	vorfall: { fruehwarnung_stunden: number, meldung_stunden: number, abschluss_monate: number }
	erinnern_stunden: number[]
}

export interface CraStand {
	plus: boolean
	/** Höchstzahl Produkte über alle CRA-Kanäle, 0 = unbegrenzt */
	grenze: number
	genutzt: number
	profil: CraFristProfil
	server: boolean
}

export interface AdminKanal {
	id: number
	name: string
	art: 'hinweis' | 'cra'
	profil: string
	status: 'aktiv' | 'pause' | 'archiv'
	adresse: string
	ort: string
	ort_aw: string | null
	ausweich: boolean
	notfall: boolean
	pruefwert: string
	einstellungen: Record<string, unknown>
	fristen: Record<string, number | string | null>
	werte: Record<string, unknown>
	zaehler: { offen: number, abgeschlossen: number }
	rollen: { id: number, user_id: string, name: string, rolle: string, status: string, von: string | null, bis: string | null }[]
	/** Schlüsselwechsel empfohlen (Prüfung 2 Nr. 39) */
	wechsel?: boolean
}

export interface AdminStand {
	kanaele: AdminKanal[]
	profile: Record<string, unknown>[]
	grenze: number
	einstellungen: { menue_link: boolean, ip_schutz: boolean, cra_server: boolean, nachweis_anker: boolean }
	cra: CraStand
	check: { punkt: string, stufe: string, wert?: string, bestaetigt?: number | null }[]
	nachweis: { tage: { tag: string, anzahl: number, verankert: boolean }[], anker: boolean, fehler: string | null }
	sprachen: string[]
	/** Name dieser Nextcloud-Instanz (Rückfall für die öffentliche Organisation) */
	instanzname: string
	typen: string[]
}

/** Fristprofil der CRA-Uhr (CraProfil::profil) */
