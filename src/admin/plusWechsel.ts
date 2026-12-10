// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

import { watch } from 'vue'
import { usePlus } from '../lizenz/usePlus.ts'

/**
 * Ruft `fn` auf, sobald sich der Plus-Stand in derselben Seite ändert (Test gestartet, Schlüssel eingegeben, Plan
 * gewechselt). Der Plus-Abschnitt meldet das über plusAktualisieren(); die Verwaltung lädt dann ihren Stand neu, damit
 * etwa „Aktive Kanäle: 0 von 3“ ohne Neuladen der Seite stimmt (vorher blieb „0 von 1“ stehen).
 */
export function beiPlusWechsel(fn: () => void): void {
	const { stand } = usePlus()
	watch(() => [stand.value.zustand, stand.value.stufe, stand.value.plaetze, stand.value.funktionen.join(',')].join('|'), () => fn())
}
