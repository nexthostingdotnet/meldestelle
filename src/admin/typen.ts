// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

export interface AdminKanal {
	id: number
	name: string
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
	einstellungen: { daten_bei_entfernen: boolean, menue_link: boolean, ip_schutz: boolean }
	check: { punkt: string, stufe: string, wert?: string, bestaetigt?: number | null }[]
	sprachen: string[]
	typen: string[]
}
