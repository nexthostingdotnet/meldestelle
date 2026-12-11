<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<form class="ms-formular" @submit.prevent="speichern">
		<NcTextField v-model="name" :label="t('meldestelle', 'Name')" />
		<div class="ms-zeile">
			<NcSelect v-if="!istCra"
				v-model="profil"
				:options="profilOptionen"
				:input-label="t('meldestelle', 'Country profile')"
				:clearable="false"
				label="label" />
			<NcSelect v-model="status"
				:options="statusOptionen"
				:input-label="t('meldestelle', 'Status')"
				:clearable="false"
				label="label" />
		</div>
		<div class="ms-profil">
			<p v-if="profilStand" class="ms-profil__stand">
				{{ istCra
					? t('meldestelle', 'Deadline profile as of {stand}: suggestions with sources, not legal advice.', { stand: profilStand })
					: t('meldestelle', 'Country profile as of {stand}: suggestions with sources, not legal advice.', { stand: profilStand }) }}
				<template v-if="gewaehltesProfil.herkunft === 'plus'">
					{{ t('meldestelle', 'Updated through Plus (version {version}).', { version: str(gewaehltesProfil.version) }) }}
				</template>
			</p>
			<NcNoteCard v-for="h in profilHinweise"
				:key="h.schl"
				:type="h.warnung ? 'warning' : 'info'"
				:text="h.text" />
			<details v-if="profilCheckliste.length" class="ms-profil__liste">
				<summary>{{ istCra ? t('meldestelle', 'Introduction checklist for vulnerability handling') : t('meldestelle', 'Introduction checklist of the country profile') }}</summary>
				<ul>
					<li v-for="c in profilCheckliste" :key="c.schl">
						{{ c.text }}
					</li>
				</ul>
			</details>
		</div>
		<NcTextField v-model="organisation" :label="t('meldestelle', 'Organisation (shown on the reporting page)')" />
		<NcTextField v-model="stelle" :label="t('meldestelle', 'Function of the person in charge (e.g. compliance officer)')" />

		<h4>{{ t('meldestelle', 'Reporting page') }}</h4>
		<NcCheckboxRadioSwitch v-model="anonym" :disabled="anonymPflicht">
			{{ t('meldestelle', 'Allow anonymous reports') }}
		</NcCheckboxRadioSwitch>
		<NcCheckboxRadioSwitch v-model="ohneJs">
			{{ t('meldestelle', 'Allow reports without JavaScript (the server encrypts them immediately)') }}
		</NcCheckboxRadioSwitch>
		<NcCheckboxRadioSwitch v-model="verzoegerung">
			{{ t('meldestelle', 'Delay notifications randomly (hides the exact time of a report)') }}
		</NcCheckboxRadioSwitch>
		<div class="ms-zeile">
			<NcTextField v-model="anhangMb" type="number" :label="t('meldestelle', 'Max. MB per attachment (0 = no attachments)')" />
			<NcTextField v-model="anhangAnzahl" type="number" :label="t('meldestelle', 'Max. attachments')" />
			<NcTextField v-model="jeStunde" type="number" :label="t('meldestelle', 'Max. reports per hour')" />
			<NcTextField v-model="mbJeTag" type="number" :label="t('meldestelle', 'Max. MB of attachments per day')" />
		</div>
		<NcSelect v-model="sprachenAuswahl"
			:options="sprachOptionen"
			:multiple="true"
			:input-label="t('meldestelle', 'Languages of the reporting page')" />
		<NcTextArea v-if="!istCra"
			v-model="kategorien"
			:label="t('meldestelle', 'Own categories (one per line; empty = categories of the country profile)')"
			rows="4" />

		<h4>{{ t('meldestelle', 'Texts on the reporting page') }}</h4>
		<NcSelect v-model="textSpracheAuswahl"
			:options="sprachenWahl.length ? sprachenAuswahl : sprachOptionen"
			:input-label="t('meldestelle', 'Language')"
			:clearable="false" />
		<NcTextArea v-for="tx in textNamen"
			:key="tx.id"
			v-model="texte[tx.id]![textSprache]"
			:label="tx.label"
			rows="3" />

		<h4>{{ t('meldestelle', 'Own deadlines') }}</h4>
		<PlusHinweis funktion="fristen" :text="t('meldestelle', 'Deadlines that differ from the country profile come with Plus.')" />
		<div class="ms-zeile">
			<NcTextField v-model="fristBestaetigung" type="number" :label="t('meldestelle', 'Confirm receipt within days ({wert} by profile)', { wert: String(kanal.werte.bestaetigung_tage) })" />
			<NcTextField v-model="fristRueckmeldung" type="number" :label="t('meldestelle', 'Feedback within months ({wert} by profile)', { wert: String(kanal.werte.rueckmeldung_monate) })" />
			<NcTextField v-model="fristLoeschung" type="number" :label="t('meldestelle', 'Delete after years ({wert} by profile)', { wert: String(kanal.werte.loesch_jahre) })" />
			<!-- Prüfung 6 Nr. 129: Untergrenze 1, der Server lehnt kleinere Werte ab -->
			<NcTextField v-if="kanal.werte.loesch_regel === 'ohne_untersuchung'"
				v-model="fristOhneUntersuchung"
				type="number"
				min="1"
				:label="t('meldestelle', 'Delete reports without investigation after months ({wert} by profile, at least 1)', { wert: String(kanal.werte.ohne_untersuchung_monate) })" />
			<NcTextField v-model="fristProtokoll"
				type="number"
				min="1"
				:label="t('meldestelle', 'Keep the protocol for years ({wert} by profile, at least 1)', { wert: String(kanal.werte.protokoll_jahre ?? 10) })" />
		</div>
		<p class="ms-profil__stand">
			{{ t('meldestelle', 'Changes to deletion periods and protocol retention are recorded in the protocol with old and new value, and all persons in charge of the channel are notified.') }}
		</p>

		<div class="ms-zeile">
			<NcButton type="submit" variant="primary">
				{{ t('meldestelle', 'Save') }}
			</NcButton>
			<NcButton v-if="kanal.zaehler.offen + kanal.zaehler.abgeschlossen === 0" variant="error" @click="loeschen">
				{{ t('meldestelle', 'Delete channel') }}
			</NcButton>
		</div>
	</form>
</template>

<script setup lang="ts">
import type { AdminKanal } from './typen.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { getLanguage, translate as t } from '@nextcloud/l10n'
import { confirmPassword } from '@nextcloud/password-confirmation'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, reactive, ref } from 'vue'
import { fehlerText, senden } from '../bearbeiter/api.ts'
import PlusHinweis from '../bearbeiter/PlusHinweis.vue'
import { checklistenText, hinweisText, profilName } from './profilTexte.ts'
import { rueckfrage } from '../bearbeiter/rueckfrage.ts'
import { gebietsschema } from '../bearbeiter/texte.ts'

const props = defineProps<{ kanal: AdminKanal, profile: Record<string, unknown>[], sprachen: string[] }>()
const emit = defineEmits<{ gespeichert: [] }>()

const e = props.kanal.einstellungen
const str = (v: unknown, std = '') => (typeof v === 'string' ? v : std)
const zahl = (v: unknown, std: number) => String(typeof v === 'number' ? v : std)
const bool = (v: unknown, std: boolean) => (typeof v === 'boolean' ? v : std)

const istCra = props.kanal.art === 'cra'
// CRA-Kanäle haben das feste Profil „cra“; Hinweisgeber-Kanäle wählen nur Länderprofile
const profilOptionen = props.profile.filter((p) => p.land !== 'cra').map((p) => ({ id: String(p.land), label: profilName(String(p.land), String(p.name)) }))
const statusOptionen = [
	{ id: 'aktiv', label: t('meldestelle', 'active') },
	{ id: 'pause', label: t('meldestelle', 'paused') },
	{ id: 'archiv', label: t('meldestelle', 'archived') },
]
const textNamen = [
	{ id: 'begruessung', label: t('meldestelle', 'Welcome text') },
	{ id: 'datenschutz', label: t('meldestelle', 'Privacy notice') },
	{ id: 'externe', label: t('meldestelle', 'Note on external reporting channels') },
	{ id: 'abschluss', label: t('meldestelle', 'Text after sending') },
]

const name = ref(props.kanal.name)
const profil = ref(istCra ? { id: 'cra', label: profilName('cra', 'CRA') } : (profilOptionen.find((p) => p.id === props.kanal.profil) ?? profilOptionen[0]!))
const status = ref(statusOptionen.find((s) => s.id === props.kanal.status) ?? statusOptionen[0]!)
const organisation = ref(str(e.organisation))
const stelle = ref(str(e.stelle))
const anonymPflicht = props.kanal.werte.anonym_pflicht === true
const anonym = ref(bool(e.anonym, true))
const ohneJs = ref(bool(e.ohne_js, true))
const verzoegerung = ref(bool(e.verzoegerung, true))
const anhangMb = ref(zahl(e.anhang_max_mb, 10))
const anhangAnzahl = ref(zahl(e.anhang_anzahl, 5))
const jeStunde = ref(zahl(e.meldungen_je_stunde, 30))
const mbJeTag = ref(zahl(e.anhang_mb_je_tag, 1024))
const sprachenWahl = ref<string[]>(Array.isArray(e.sprachen) ? e.sprachen as string[] : ['de', 'en'])
const kategorien = ref(Array.isArray(e.kategorien) ? (e.kategorien as string[]).join('\n') : '')
const textSprache = ref(sprachenWahl.value[0] ?? 'de')

// Sprachen mit Namen statt Kürzel anzeigen (de → Deutsch)
interface SprachOption { id: string, label: string }
const sprachNamen = (() => {
	try {
		return new Intl.DisplayNames([getLanguage()], { type: 'language' })
	} catch {
		return null
	}
})()
function sprachOption(id: string): SprachOption {
	const name = sprachNamen?.of(id) ?? id
	return { id, label: name.charAt(0).toLocaleUpperCase() + name.slice(1) }
}
const sprachOptionen = computed(() => props.sprachen.map(sprachOption))
const sprachenAuswahl = computed({
	get: () => sprachenWahl.value.map(sprachOption),
	set: (v: SprachOption[]) => {
		sprachenWahl.value = v.map((o) => o.id)
	},
})
const textSpracheAuswahl = computed({
	get: () => sprachOption(textSprache.value),
	set: (v: SprachOption | null) => {
		if (v) {
			textSprache.value = v.id
		}
	},
})
const roheTexte = (e.texte ?? {}) as Record<string, Record<string, string>>
const texte = reactive<Record<string, Record<string, string>>>(Object.fromEntries(textNamen.map((x) => [x.id, { ...(roheTexte[x.id] ?? {}) }])))
// Hinweise und Checkliste des gewählten (noch nicht gespeicherten) Länderprofils
const liste = (v: unknown): string[] => (Array.isArray(v) ? v.filter((x): x is string => typeof x === 'string') : [])
const gewaehltesProfil = computed((): Record<string, unknown> => props.profile.find((p) => String(p.land) === profil.value.id) ?? {})
const externeGesetzt = computed(() => Object.values(texte.externe ?? {}).some((v) => v.trim() !== ''))
const profilHinweise = computed(() => liste(gewaehltesProfil.value.hinweise)
	// Warnung nur, solange der Kanal keinen eigenen Text zu externen Meldestellen hat
	.filter((s) => s !== 'eu_enter_national_authority' || !externeGesetzt.value)
	.map((s) => ({ schl: s, text: hinweisText(s), warnung: s === 'eu_enter_national_authority' })))
const profilCheckliste = computed(() => liste(gewaehltesProfil.value.checkliste).map((s) => ({ schl: s, text: checklistenText(s) })))
const profilStand = computed(() => {
	const stand = str(gewaehltesProfil.value.stand)
	const d = /^\d{4}-\d{2}-\d{2}$/.test(stand) ? new Date(stand + 'T12:00:00') : null
	return d ? new Intl.DateTimeFormat(gebietsschema(), { dateStyle: 'medium' }).format(d) : stand
})
const fristBestaetigung = ref(props.kanal.fristen.bestaetigung_tage == null ? '' : String(props.kanal.fristen.bestaetigung_tage))
const fristRueckmeldung = ref(props.kanal.fristen.rueckmeldung_monate == null ? '' : String(props.kanal.fristen.rueckmeldung_monate))
const fristLoeschung = ref(props.kanal.fristen.loesch_jahre == null ? '' : String(props.kanal.fristen.loesch_jahre))
const fristOhneUntersuchung = ref(props.kanal.fristen.ohne_untersuchung_monate == null ? '' : String(props.kanal.fristen.ohne_untersuchung_monate))
const fristProtokoll = ref(props.kanal.fristen.protokoll_jahre == null ? '' : String(props.kanal.fristen.protokoll_jahre))

function fristen(): Record<string, number> {
	const aus: Record<string, number> = {}
	for (const [schl, wert] of [['bestaetigung_tage', fristBestaetigung.value], ['rueckmeldung_monate', fristRueckmeldung.value], ['loesch_jahre', fristLoeschung.value],
		['ohne_untersuchung_monate', fristOhneUntersuchung.value], ['protokoll_jahre', fristProtokoll.value]] as const) {
		if (String(wert).trim() !== '') {
			aus[schl] = Number(wert)
		}
	}
	return aus
}

async function speichern() {
	try {
		// Prüfung 6 Nr. 129: Fristen und Löschregeln nur mit Passwortbestätigung
		await confirmPassword()
		await senden('put', `/api/admin/kanal/${props.kanal.id}`, {
			name: name.value.trim(),
			...(istCra ? {} : { profil: profil.value.id }),
			status: status.value.id,
			einstellungen: {
				organisation: organisation.value,
				stelle: stelle.value,
				anonym: anonym.value,
				ohne_js: ohneJs.value,
				verzoegerung: verzoegerung.value,
				anhang_max_mb: Number(anhangMb.value),
				anhang_anzahl: Number(anhangAnzahl.value),
				meldungen_je_stunde: Number(jeStunde.value),
				anhang_mb_je_tag: Number(mbJeTag.value),
				sprachen: sprachenWahl.value,
				kategorien: kategorien.value.split('\n').map((z) => z.trim()).filter((z) => z !== ''),
				texte: Object.fromEntries(Object.entries(texte).map(([n, j]) => [n, Object.fromEntries(Object.entries(j).filter(([, v]) => v.trim() !== ''))])),
			},
			fristen: fristen(),
		})
		showSuccess(t('meldestelle', 'Saved'))
		emit('gespeichert')
	} catch (err) {
		showError(fehlerText(err))
	}
}

async function loeschen() {
	if (!(await rueckfrage(t('meldestelle', 'Delete channel {name}? Its address stops working.', { name: props.kanal.name }), t('meldestelle', 'Delete')))) {
		return
	}
	try {
		await confirmPassword()
		await senden('delete', `/api/admin/kanal/${props.kanal.id}`)
		emit('gespeichert')
	} catch (err) {
		showError(fehlerText(err))
	}
}
</script>

<style scoped>
.ms-formular {
	display: flex;
	flex-direction: column;
	gap: 10px;
	max-width: 760px;
}

.ms-zeile {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	align-items: flex-end;
}

.ms-zeile > * {
	min-width: 200px;
}

.ms-profil {
	display: flex;
	flex-direction: column;
	gap: 6px;
}

.ms-profil__stand {
	color: var(--color-text-maxcontrast);
}

.ms-profil__liste ul {
	list-style: disc;
	padding-inline-start: 22px;
}

.ms-profil__liste summary {
	cursor: pointer;
	font-weight: bold;
}
</style>
