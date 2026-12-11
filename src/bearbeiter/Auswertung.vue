<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ms-seite">
		<h2>{{ titel }}</h2>
		<NcSelect v-if="kanalOptionen.length > 1"
			v-model="kanalWahl"
			:options="kanalOptionen"
			:input-label="t('meldestelle', 'Channel')"
			:clearable="false"
			label="label" />
		<NcNoteCard v-if="fehler" type="error" :text="fehler" />

		<template v-if="art === 'bericht'">
			<PlusHinweis funktion="berichte" :text="t('meldestelle', 'Annual report and register of reports come with Plus.')" />
			<div class="ms-zeile">
				<NcTextField v-model="jahr" type="number" :label="t('meldestelle', 'Year')" />
				<NcButton @click="berichtLaden">
					{{ t('meldestelle', 'Show report') }}
				</NcButton>
				<NcButton @click="registerLaden">
					{{ t('meldestelle', 'Show register') }}
				</NcButton>
			</div>
			<table v-if="bericht" class="ms-tabelle">
				<caption>{{ t('meldestelle', 'Annual report {jahr} – {kanal}', { jahr: bericht.jahr, kanal: bericht.kanal }) }}</caption>
				<tbody>
					<tr v-for="(wert, schl) in zahlenOhneListen" :key="schl">
						<th scope="row">
							{{ zahlText(String(schl)) }}
						</th>
						<td>{{ wert }}</td>
					</tr>
					<tr v-for="(wert, schl) in bericht.zahlen.kategorien" :key="'k' + schl">
						<th scope="row">
							{{ t('meldestelle', 'Category: {name}', { name: String(schl) }) }}
						</th>
						<td>{{ wert }}</td>
					</tr>
					<tr v-for="(wert, schl) in bericht.zahlen.ergebnisse" :key="'e' + schl">
						<th scope="row">
							{{ t('meldestelle', 'Result: {name}', { name: String(schl) }) }}
						</th>
						<td>{{ wert }}</td>
					</tr>
				</tbody>
			</table>
			<table v-if="register" class="ms-tabelle">
				<caption>{{ t('meldestelle', 'Register of reports') }}</caption>
				<thead>
					<tr>
						<th>{{ t('meldestelle', 'Case number') }}</th>
						<th>{{ t('meldestelle', 'Received') }}</th>
						<th>{{ t('meldestelle', 'Confirmed') }}</th>
						<th>{{ t('meldestelle', 'Feedback') }}</th>
						<th>{{ t('meldestelle', 'Closed') }}</th>
						<th>{{ t('meldestelle', 'Status') }}</th>
						<th>{{ t('meldestelle', 'Deletion') }}</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="z in register" :key="z.nummer">
						<td>{{ z.nummer }}</td>
						<td>{{ datum(z.eingang) }}</td>
						<td>{{ datum(z.bestaetigt) }}</td>
						<td>{{ datum(z.rueckmeldung) }}</td>
						<td>{{ datum(z.abschluss) }}</td>
						<td>{{ statusText(z.status) }}</td>
						<td>{{ datum(z.loeschen_ab) }}</td>
					</tr>
				</tbody>
			</table>
			<NcButton v-if="register" @click="registerCsv">
				{{ t('meldestelle', 'Download register as CSV') }}
			</NcButton>
		</template>

		<template v-else-if="art === 'loeschung'">
			<p class="ms-leise">
				{{ t('meldestelle', 'Cases that will be deleted within the next 60 days. Set a deletion hold in the case if you still need it.') }}
			</p>
			<PlusHinweis funktion="loeschung" :text="t('meldestelle', 'Automatic deletion deadlines come with Plus. Without Plus, delete closed cases yourself.')" />
			<ul v-if="loeschung.length" class="ms-liste">
				<li v-for="f in loeschung" :key="f.id">
					<NcButton variant="tertiary" @click="emit('fall', f.id)">
						{{ f.nummer }}
					</NcButton>
					{{ f.sperre ? t('meldestelle', 'On hold until {datum}', { datum: datum(f.sperre) }) : t('meldestelle', 'From {datum}', { datum: datum(f.loeschen_ab) }) }}
				</li>
			</ul>
			<p v-else>
				{{ t('meldestelle', 'No cases due for deletion.') }}
			</p>
		</template>

		<template v-else-if="art === 'protokoll'">
			<p class="ms-leise">
				{{ t('meldestelle', 'Who did what and when – without content and without IP addresses.') }}
			</p>
			<table class="ms-tabelle">
				<thead>
					<tr>
						<th>{{ t('meldestelle', 'Time') }}</th>
						<th>{{ t('meldestelle', 'Case number') }}</th>
						<th>{{ t('meldestelle', 'Person') }}</th>
						<th>{{ t('meldestelle', 'Action') }}</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="(p, i) in protokoll" :key="i">
						<td>{{ zeit(p.zeit) }}</td>
						<td>{{ p.fall_nummer ?? '–' }}</td>
						<td>{{ p.user_id ?? t('meldestelle', 'System') }}</td>
						<td>
							{{ p.betrifft ? t('meldestelle', '{aktion} – concerns {person}', { aktion: aktionText(p.aktion), person: p.betrifft }) : aktionText(p.aktion) }}
							<span v-if="detailsText(p.details)" class="ms-leise">({{ detailsText(p.details) }})</span>
						</td>
					</tr>
				</tbody>
			</table>
			<template v-if="loeschprotokoll.length">
				<h3>{{ t('meldestelle', 'Deletion record') }}</h3>
				<table class="ms-tabelle">
					<thead>
						<tr>
							<th>{{ t('meldestelle', 'Case number') }}</th>
							<th>{{ t('meldestelle', 'Received') }}</th>
							<th>{{ t('meldestelle', 'Closed') }}</th>
							<th>{{ t('meldestelle', 'Deleted on') }}</th>
							<th>{{ t('meldestelle', 'Rule') }}</th>
							<th>{{ t('meldestelle', 'Person') }}</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="l in loeschprotokoll" :key="l.fall_nummer">
							<td>{{ l.fall_nummer }}</td>
							<td>{{ datum(l.eingang_tag) }}</td>
							<td>{{ datum(l.abschluss_tag) }}</td>
							<td>{{ datum(l.geloescht_am) }}</td>
							<td>{{ loeschRegelText(l.regel) }} ({{ loeschArtText(l.art) }})</td>
							<!-- bei Art „ausserhalb“: wer die kurze Frist gesetzt hat (Prüfung 6 Nr. 130) -->
							<td>{{ l.user_id ?? t('meldestelle', 'System') }}</td>
						</tr>
					</tbody>
				</table>
			</template>
		</template>
	</div>
</template>

<script setup lang="ts">
import type { Kanal } from './typen.ts'

import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, ref, watch } from 'vue'
import PlusHinweis from './PlusHinweis.vue'
import { fehlerText, holen } from './api.ts'
import { aktionText, datum, detailsText, loeschArtText, loeschRegelText, statusText, zeit } from './texte.ts'

const props = defineProps<{ art: 'bericht' | 'loeschung' | 'protokoll', kanaele: Kanal[] }>()
const emit = defineEmits<{ fall: [id: number] }>()

interface Bericht { kanal: string, jahr: number, zahlen: Record<string, number | Record<string, number>> & { kategorien: Record<string, number>, ergebnisse: Record<string, number> } }
interface RegisterZeile { nummer: string, eingang: string, bestaetigt: string | null, rueckmeldung: string | null, abschluss: string | null, status: string, loeschen_ab: string | null }
/** betrifft: Person, die die Aktion betrifft (Ausschluss, Antrag, neue Rolle) */
interface Protokoll { fall_nummer: string | null, user_id: string | null, aktion: string, zeit: number, betrifft?: string | null, details?: string | null }
interface Loeschung { fall_nummer: string, eingang_tag: string, abschluss_tag: string | null, geloescht_am: string, regel: string, art: string, user_id: string | null }

const titel = computed(() => ({
	bericht: t('meldestelle', 'Reports and register'),
	loeschung: t('meldestelle', 'Upcoming deletions'),
	protokoll: t('meldestelle', 'Activity log'),
})[props.art])

const kanalOptionen = computed(() => props.kanaele.map((x) => ({ id: x.id, label: x.name })))
const kanalWahl = ref(kanalOptionen.value[0] ?? null)
const jahr = ref(String(new Date().getFullYear()))
const fehler = ref('')
const bericht = ref<Bericht | null>(null)
const register = ref<RegisterZeile[] | null>(null)
const loeschung = ref<{ id: number, nummer: string, loeschen_ab: string | null, sperre: string | null }[]>([])
const protokoll = ref<Protokoll[]>([])
const loeschprotokoll = ref<Loeschung[]>([])

const zahlenOhneListen = computed(() => Object.fromEntries(Object.entries(bericht.value?.zahlen ?? {}).filter(([, v]) => typeof v === 'number')))

function zahlText(schl: string): string {
	return ({
		eingang: t('meldestelle', 'Reports received'),
		abgeschlossen: t('meldestelle', 'Cases closed'),
		offen: t('meldestelle', 'Cases open at year end'),
		ausweich: t('meldestelle', 'Reports to the alternative contact'),
		von_hand: t('meldestelle', 'Recorded manually'),
		bestaetigung_rechtzeitig: t('meldestelle', 'Receipt confirmed in time'),
		bestaetigung_spaet: t('meldestelle', 'Receipt confirmed late'),
		rueckmeldung_rechtzeitig: t('meldestelle', 'Feedback given in time'),
		rueckmeldung_spaet: t('meldestelle', 'Feedback given late'),
		geloescht: t('meldestelle', 'Cases deleted'),
	} as Record<string, string>)[schl] ?? schl
}

async function versuch(fn: () => Promise<void>) {
	fehler.value = ''
	try {
		await fn()
	} catch (e) {
		fehler.value = fehlerText(e)
	}
}

function berichtLaden() {
	versuch(async () => {
		register.value = null
		bericht.value = await holen<Bericht>(`/api/kanal/${kanalWahl.value?.id}/bericht`, { jahr: Number(jahr.value) })
	})
}

function registerLaden() {
	versuch(async () => {
		bericht.value = null
		register.value = await holen<RegisterZeile[]>(`/api/kanal/${kanalWahl.value?.id}/register`)
	})
}

function registerCsv() {
	const zeilen = [['nummer', 'eingang', 'bestaetigt', 'rueckmeldung', 'abschluss', 'status', 'loeschen_ab']]
	for (const z of register.value ?? []) {
		zeilen.push([z.nummer, z.eingang, z.bestaetigt ?? '', z.rueckmeldung ?? '', z.abschluss ?? '', z.status, z.loeschen_ab ?? ''])
	}
	const a = document.createElement('a')
	a.href = URL.createObjectURL(new Blob([zeilen.map((z) => z.join(';')).join('\n')], { type: 'text/csv' }))
	a.download = 'register.csv'
	a.click()
	setTimeout(() => URL.revokeObjectURL(a.href), 2000)
}

async function laden() {
	if (!kanalWahl.value) {
		return
	}
	if (props.art === 'loeschung') {
		await versuch(async () => {
			loeschung.value = (await holen<{ faelle: typeof loeschung.value }>(`/api/kanal/${kanalWahl.value?.id}/loeschung`)).faelle
		})
	} else if (props.art === 'protokoll') {
		await versuch(async () => {
			const r = await holen<{ eintraege: Protokoll[], loeschungen: Loeschung[] }>(`/api/kanal/${kanalWahl.value?.id}/protokoll`)
			protokoll.value = r.eintraege
			loeschprotokoll.value = r.loeschungen
		})
	}
}

watch([() => props.art, kanalWahl], () => {
	bericht.value = null
	register.value = null
	laden()
}, { immediate: true })
</script>

<style scoped>
.ms-seite {
	padding: 8px 24px 48px;
	max-width: 1000px;
}

.ms-zeile {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	align-items: flex-end;
	margin: 8px 0;
}

.ms-leise {
	color: var(--color-text-maxcontrast);
}

.ms-tabelle {
	border-collapse: collapse;
	margin: 12px 0;
	width: 100%;
}

.ms-tabelle caption {
	text-align: start;
	font-weight: bold;
	padding: 4px 0;
}

.ms-tabelle th,
.ms-tabelle td {
	border-bottom: 1px solid var(--color-border);
	padding: 4px 8px;
	text-align: start;
}
</style>
