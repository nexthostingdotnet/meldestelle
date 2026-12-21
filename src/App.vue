<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcContent app-name="meldestelle">
		<NcAppNavigation :aria-label="t('meldestelle', 'Cases')">
			<template #search>
				<NcSelect v-if="start && start.kanaele.length > 1"
					v-model="filter"
					class="ms-filter"
					:options="filterOptionen"
					:input-label="t('meldestelle', 'Channel')"
					:clearable="false"
					label="label" />
			</template>
			<template #list>
				<NcAppNavigationItem v-if="darfErfassen"
					:name="t('meldestelle', 'Record a report')"
					:active="ansicht.art === 'erfassen'"
					@click="zeige({ art: 'erfassen' })" />
				<NcAppNavigationCaption :name="t('meldestelle', 'Cases')" />
				<NcAppNavigationItem v-for="f in sichtbare"
					:key="zeilenSchluessel(f)"
					:name="f.nummer"
					:active="ansicht.art === 'fall' && ansicht.id === f.id"
					:class="{ 'ms-ungelesen': f.ungelesen }"
					@click="zeige({ art: 'fall', id: f.id })">
					<template #icon>
						<span class="ms-punkt" :class="'ms-punkt--' + (f.ampel?.ampel ?? 'aus')" :title="ampelText(f)" />
					</template>
					<template #counter>
						<NavZaehler :fall="f" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem v-if="start && !sichtbare.length && !laden"
					:name="t('meldestelle', 'No cases yet')" />
			</template>
			<template #footer>
				<ul class="ms-fuss">
					<NcAppNavigationItem :name="t('meldestelle', 'Reports and register')" :active="ansicht.art === 'bericht'" @click="zeige({ art: 'bericht' })" />
					<NcAppNavigationItem :name="t('meldestelle', 'Upcoming deletions')" :active="ansicht.art === 'loeschung'" @click="zeige({ art: 'loeschung' })" />
					<NcAppNavigationItem :name="t('meldestelle', 'Activity log')" :active="ansicht.art === 'protokoll'" @click="zeige({ art: 'protokoll' })" />
					<NcAppNavigationItem :name="t('meldestelle', 'Templates')" :active="ansicht.art === 'vorlagen'" @click="zeige({ art: 'vorlagen' })" />
					<NcAppNavigationItem :name="t('meldestelle', 'Keys')" :active="ansicht.art === 'schluessel'" @click="zeige({ art: 'schluessel' })" />
				</ul>
			</template>
		</NcAppNavigation>
		<NcAppContent>
			<HinweisKarte />
			<NcLoadingIcon v-if="laden && !start" :size="40" class="ms-mitte" />
			<NcEmptyContent v-else-if="fehler" :name="fehler" />
			<template v-else-if="start">
				<FallAnsicht v-if="ansicht.art === 'fall'"
					:id="ansicht.id"
					:kanaele="start.kanaele"
					:heute="start.heute"
					@geaendert="liste"
					@geloescht="geloescht" />
				<Erfassen v-else-if="ansicht.art === 'erfassen'" :kanaele="start.kanaele" @erfasst="liste" />
				<Auswertung v-else-if="ansicht.art === 'bericht' || ansicht.art === 'loeschung' || ansicht.art === 'protokoll'"
					:art="ansicht.art"
					:kanaele="kanaeleMitRecht"
					@fall="(id) => zeige({ art: 'fall', id })" />
				<Vorlagen v-else-if="ansicht.art === 'vorlagen'" :kanaele="start.kanaele" />
				<Schluessel v-else-if="ansicht.art === 'schluessel'" :kanaele="start.kanaele" @geaendert="neuLaden" />
				<div v-else class="ms-start">
					<h2>{{ t('meldestelle', 'Whistleblowing') }}</h2>
					<p>{{ n('meldestelle', '%n open case', '%n open cases', offene) }}</p>
					<ul class="ms-kanaele">
						<li v-for="kn in start.kanaele" :key="kn.id">
							<strong>{{ kn.name }}</strong>
							<span class="ms-leise"> · {{ kn.status === 'aktiv' ? t('meldestelle', 'active') : kn.status === 'pause' ? t('meldestelle', 'paused') : t('meldestelle', 'archived') }}</span>
							<br>
							<a :href="kn.adresse" target="_blank" rel="noopener noreferrer">{{ kn.adresse }}</a>
							<br>
							<span class="ms-leise">{{ t('meldestelle', 'Your roles: {rollen}', { rollen: kn.rollen.map((r) => rolleText(r.rolle) + (r.status === 'wartet' ? ' (' + t('meldestelle', 'waiting for approval') + ')' : '')).join(', ') }) }}</span>
						</li>
					</ul>
					<NcNoteCard v-if="brauchtSchluessel" type="info" :text="t('meldestelle', 'One of your channels is end-to-end encrypted. Set up your report key under “Keys”.')" />
				</div>
			</template>
		</NcAppContent>
	</NcContent>
</template>

<script setup lang="ts">
import type { Fall, Start } from './bearbeiter/typen.ts'

import { emit } from '@nextcloud/event-bus'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationCaption from '@nextcloud/vue/components/NcAppNavigationCaption'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { useIsMobile } from '@nextcloud/vue/composables/useIsMobile'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { fehlerText, holen } from './bearbeiter/api.ts'
import Auswertung from './bearbeiter/Auswertung.vue'
import Erfassen from './bearbeiter/Erfassen.vue'
import FallAnsicht from './bearbeiter/FallAnsicht.vue'
import { kanaeleMerken } from './bearbeiter/schluessel.ts'
import Schluessel from './bearbeiter/Schluessel.vue'
import { datum, fristText, rolleText } from './bearbeiter/texte.ts'
import NavZaehler from './bearbeiter/NavZaehler.vue'
import Vorlagen from './bearbeiter/Vorlagen.vue'
import HinweisKarte from './lizenz/HinweisKarte.vue'

type Ansicht = { art: 'start' } | { art: 'fall', id: number } | { art: 'erfassen' | 'bericht' | 'loeschung' | 'protokoll' | 'vorlagen' | 'schluessel' }

const start = ref<Start | null>(null)
const faelle = ref<Fall[]>([])
const laden = ref(true)
const fehler = ref('')
const ansicht = ref<Ansicht>({ art: 'start' })
const istMobil = useIsMobile()
const filter = ref<{ id: number | null, label: string }>({ id: null, label: t('meldestelle', 'All channels') })

const filterOptionen = computed(() => [{ id: null, label: t('meldestelle', 'All channels') }, ...(start.value?.kanaele ?? []).map((x) => ({ id: x.id as number | null, label: x.name }))])
const sichtbare = computed(() => faelle.value.filter((f) => filter.value.id === null || f.kanal_id === filter.value.id))
const offene = computed(() => faelle.value.filter((f) => f.status !== 'abgeschlossen').length)
const darfErfassen = computed(() => start.value?.kanaele.some((x) => x.rollen.some((r) => r.gilt && ['bearbeiter', 'vertretung', 'ausweich'].includes(r.rolle))) ?? false)
const kanaeleMitRecht = computed(() => start.value?.kanaele.filter((x) => x.rollen.some((r) => r.gilt)) ?? [])
const brauchtSchluessel = computed(() => start.value !== null && start.value.schluessel === null && start.value.kanaele.some((x) => x.ort === 'bearbeiter' || x.ort_aw === 'bearbeiter'))

/** Alles, was die Zeile zeigt: Der Zählerbereich der Navigationszeile wird sonst nicht neu gezeichnet (auch nicht nach dem Start der Fristenuhr). */
function zeilenSchluessel(f: Fall): string {
	return [f.id, f.status, f.ampel?.ampel ?? '', ...(f.cra_uhr?.stufen ?? []).map((s) => `${s.zustand}${s.bis ?? ''}`)].join('-')
}

function ampelText(f: Fall): string {
	if (!f.ampel || f.ampel.ampel === 'aus') {
		return ''
	}
	return f.ampel.art ? `${fristText(f.ampel.art)}: ${datum(f.ampel.faellig)}` : t('meldestelle', 'All deadlines met')
}

function zeige(a: Ansicht) {
	ansicht.value = a
	if (a.art === 'fall') {
		// Der Server markiert beim Öffnen als gelesen (nur für Bearbeitende) – die Liste gleich mit
		faelle.value = faelle.value.map((f) => f.id === a.id && f.rechte.includes('bearbeiten') ? { ...f, ungelesen: false } : f)
	}
	// schmale Fenster: Navigation liegt über dem Inhalt, nach der Auswahl schließen
	if (istMobil.value) {
		emit('toggle-navigation', { open: false })
	}
}

async function liste() {
	try {
		faelle.value = await holen<Fall[]>('/api/faelle')
	} catch (e) {
		fehler.value = fehlerText(e)
	}
}

async function neuLaden() {
	laden.value = true
	try {
		start.value = await holen<Start>('/api/start')
		kanaeleMerken(start.value.kanaele)
		await liste()
	} catch (e) {
		fehler.value = fehlerText(e)
	} finally {
		laden.value = false
	}
}

function geloescht() {
	ansicht.value = { art: 'start' }
	liste()
}

/**
 * Zurück im Tab: Fallliste neu holen, sonst bleibt eine neue Meldung bis zum Neuladen unsichtbar – und Neuladen sperrt
 * den Ende-zu-Ende-Schlüssel. Fehler bleiben still, die Liste steht ja noch da.
 */
async function auffrischen() {
	if (document.visibilityState === 'visible' && start.value !== null) {
		try {
			faelle.value = await holen<Fall[]>('/api/faelle')
		} catch {
			// nächster Versuch beim nächsten Wechsel
		}
	}
}

onMounted(() => {
	neuLaden()
	document.addEventListener('visibilitychange', auffrischen)
})
onBeforeUnmount(() => { document.removeEventListener('visibilitychange', auffrischen) })
</script>

<style scoped>
.ms-filter.v-select.select {
	/* oben Platz für die Beschriftung, die auf dem Rahmen sitzt (NcSelect setzt sonst eigene Abstände) */
	margin: 12px 8px 4px;
}

.ms-punkt {
	display: inline-block;
	width: 12px;
	height: 12px;
	border-radius: 50%;
	background: var(--color-border-dark);
}

.ms-punkt--gruen {
	background: var(--color-element-success, var(--color-success));
}

.ms-punkt--gelb {
	background: var(--color-element-warning, var(--color-warning));
}

.ms-punkt--rot {
	background: var(--color-element-error, var(--color-error));
}

.ms-ungelesen :deep(.app-navigation-entry .app-navigation-entry-link .app-navigation-entry__name) {
	font-weight: bold;
}

.ms-leise {
	color: var(--color-text-maxcontrast);
}

.ms-fuss {
	padding: 4px 0;
}

.ms-start {
	padding: 8px 24px;
	max-width: 760px;
}

.ms-kanaele {
	display: flex;
	flex-direction: column;
	gap: 12px;
	margin: 12px 0;
	/* lange Kanaladressen auf schmalen Bildschirmen umbrechen statt seitlich zu überlaufen */
	overflow-wrap: anywhere;
}

.ms-mitte {
	margin-top: 20vh;
}
</style>

<style>
/* Gemeinsam für Fallansicht und Erfassen (Definitionslisten) */
.ms-daten {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 4px 16px;
	align-items: center;
}

/* Nextcloud gibt dt/dd feste Breite, nowrap und Innenabstand – hier nicht gewollt */
.ms-daten dt,
.ms-daten dd {
	width: auto;
	margin: 0;
	padding: 0;
	white-space: normal;
	text-align: start;
}

.ms-daten dt {
	color: var(--color-text-maxcontrast);
}

@media (width <= 600px) {
	.ms-daten {
		grid-template-columns: 1fr;
		gap: 0 16px;
	}

	.ms-daten dd {
		margin-block-end: 8px;
	}
}
</style>
