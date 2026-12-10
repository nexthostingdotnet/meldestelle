// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Einstieg für die Hauptseite der App. Das Skelett hat noch keine Navigation und keine Seite;
// die App-Pläne bauen hier ihre Oberfläche auf.
import { createApp } from 'vue'
import App from './App.vue'

const ziel = document.getElementById('meldestelle')
if (ziel) {
	createApp(App).mount(ziel)
}
