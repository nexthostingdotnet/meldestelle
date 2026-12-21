<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ms-cra">
		<section class="ms-block" :aria-label="t('meldestelle', 'Deadline clock')">
			<h3>{{ t('meldestelle', 'Deadline clock (CRA Art. 14)') }}</h3>
			<NcNoteCard type="info" :text="t('meldestelle', 'Start the clock when you become aware of an actively exploited vulnerability or a severe incident. Whether you must report is your decision. The app sends nothing to authorities; record each submission here.')" />
			<ul v-if="cra.uhr" class="ms-uhr">
				<li v-for="s in cra.uhr.stufen" :key="s.stufe" :class="'ms-uhr--' + s.zustand">
					<strong>{{ stufeText(s.stufe) }}</strong>
					<span v-if="s.zustand === 'erledigt'">✓ {{ t('meldestelle', 'submitted {zeit}', { zeit: zeit(s.erledigt!) }) }}</span>
					<span v-else-if="s.zustand === 'wartet'" class="ms-leise">{{ t('meldestelle', 'starts when a corrective or mitigating measure is available') }}</span>
					<span v-else>
						{{ t('meldestelle', 'due {zeit}', { zeit: zeit(s.bis!) }) }} ·
						<template v-if="s.zustand === 'ueberfaellig'">{{ t('meldestelle', 'overdue') }}</template>
						<template v-else>{{ rest(s.bis!) }}</template>
					</span>
				</li>
			</ul>
			<p v-if="cra.uhr" class="ms-leise">
				{{ cra.uhr.profil.quelle === 'signiert'
					? t('meldestelle', 'Signed deadline profile as of {stand}', { stand: standText(cra.uhr.profil.stand) })
					: t('meldestelle', 'Deadline profile of the app as of {stand}', { stand: standText(cra.uhr.profil.stand) }) }}
			</p>
			<p v-else class="ms-leise">
				{{ t('meldestelle', 'The clock is not running.') }}
			</p>

			<template v-if="darfBearbeiten">
				<div class="ms-zeile">
					<NcSelect v-model="uhrArt"
						class="ms-breit"
						:options="artOptionen"
						:input-label="t('meldestelle', 'Kind')"
						:clearable="false"
						label="label" />
				</div>
				<div v-for="z in zeitFelder" :key="z.id" class="ms-zeile">
					<NcDateTimePickerNative v-model="zeiten[z.id]" type="datetime-local" :label="z.label" />
					<NcButton variant="tertiary" @click="zeiten[z.id] = new Date()">
						{{ t('meldestelle', 'Now') }}
					</NcButton>
					<NcButton v-if="zeiten[z.id]" variant="tertiary" @click="zeiten[z.id] = null">
						{{ t('meldestelle', 'Clear') }}
					</NcButton>
				</div>
				<div class="ms-zeile">
					<NcButton variant="primary" @click="uhrSpeichern">
						{{ t('meldestelle', 'Save deadline clock') }}
					</NcButton>
				</div>
			</template>

			<template v-if="cra.anker.length">
				<h4>{{ t('meldestelle', 'Timestamp anchors') }}</h4>
				<ul class="ms-liste">
					<li v-for="(a, i) in cra.anker" :key="i">
						{{ zeitText(a.ereignis) }}: {{ zeit(a.zeit) }} ·
						<template v-if="a.server_zeit">
							✓ {{ t('meldestelle', 'anchored at {zeit}', { zeit: zeit(a.server_zeit) }) }}
							<NcButton v-if="a.beleg" variant="tertiary" @click="ankerNachweis(a)">
								{{ t('meldestelle', 'Download proof') }}
							</NcButton>
						</template>
						<span v-else-if="cra.server" class="ms-leise">{{ t('meldestelle', 'waiting for the licence server') }}</span>
						<span v-else class="ms-leise">{{ t('meldestelle', 'only recorded here (timestamp anchors are off)') }}</span>
					</li>
				</ul>
			</template>
			<PlusHinweis funktion="cra" :text="t('meldestelle', 'Timestamp anchors and the maintained signed deadline profile come with the CRA add-on to Plus. Reminders work without it.')" />
		</section>

		<section class="ms-block" :aria-label="t('meldestelle', 'Assessment')">
			<h3>{{ t('meldestelle', 'Assessment') }}</h3>
			<NcNoteCard v-if="!fallSchl" type="warning" :text="t('meldestelle', 'Unlock your key to read and edit the assessment.')" />
			<form v-else class="ms-formular" @submit.prevent="triageSpeichern">
				<NcTextField v-model="tr.titel" :label="t('meldestelle', 'Title')" :disabled="!darfBearbeiten" />
				<NcTextArea v-model="tr.zusammenfassung"
					:label="t('meldestelle', 'General nature of the vulnerability or incident')"
					rows="3"
					:disabled="!darfBearbeiten" />
				<div class="ms-zeile">
					<NcSelect v-model="produktWahl"
						:options="produktOptionen"
						:input-label="t('meldestelle', 'Product')"
						:disabled="!darfBearbeiten"
						label="label" />
					<NcTextField v-model="tr.betroffen" :label="t('meldestelle', 'Affected versions')" :disabled="!darfBearbeiten" />
					<NcTextField v-model="tr.behoben" :label="t('meldestelle', 'Fixed in version')" :disabled="!darfBearbeiten" />
				</div>
				<div class="ms-zeile">
					<NcTextField v-model="tr.cve"
						:label="t('meldestelle', 'CVE (e.g. CVE-2026-12345)')"
						:disabled="!darfBearbeiten"
						:error="tr.cve !== '' && !CVE.test(tr.cve)" />
					<NcTextField v-model="tr.cwe"
						:label="t('meldestelle', 'CWE (e.g. CWE-79)')"
						:disabled="!darfBearbeiten"
						:error="tr.cwe !== '' && !CWE.test(tr.cwe)" />
					<NcTextField v-model="tr.cwe_name" :label="t('meldestelle', 'CWE name')" :disabled="!darfBearbeiten" />
				</div>

				<h4>{{ t('meldestelle', 'Severity (CVSS)') }}</h4>
				<div class="ms-zeile">
					<NcSelect v-model="cvssVersion"
						:options="['3.1', '4.0']"
						:input-label="t('meldestelle', 'CVSS version')"
						:clearable="false"
						:disabled="!darfBearbeiten" />
					<NcTextField v-model="tr.cvss_vektor"
						:label="t('meldestelle', 'Vector')"
						:disabled="!darfBearbeiten"
						:error="vektorFehler" />
					<NcTextField v-if="tr.cvss_version === '4.0'"
						v-model="wert40"
						type="number"
						min="0"
						max="10"
						step="0.1"
						:label="t('meldestelle', 'Base score')"
						:disabled="!darfBearbeiten" />
				</div>
				<div v-if="tr.cvss_version === '3.1'" class="ms-cvss">
					<label v-for="m in metriken" :key="m.id">
						<span>{{ m.label }}</span>
						<select :value="vektor31[m.id]" :disabled="!darfBearbeiten" @change="metrikSetzen(m.id, ($event.target as HTMLSelectElement).value)">
							<option v-for="w in m.werte" :key="w" :value="w">{{ w }}</option>
						</select>
					</label>
				</div>
				<p>
					<strong>{{ t('meldestelle', 'Base score: {wert} ({schwere})', { wert: cvssWert === null ? '–' : cvssWert.toFixed(1), schwere: cvssWert === null ? '–' : schwereText(schwere(cvssWert)) }) }}</strong>
					<span v-if="tr.cvss_version === '4.0'" class="ms-leise"> · {{ t('meldestelle', 'Calculate CVSS 4.0 with the FIRST calculator and enter the score.') }}</span>
				</p>

				<h4>{{ t('meldestelle', 'Exploitation and impact') }}</h4>
				<div class="ms-zeile">
					<NcSelect v-model="ausgenutztWahl"
						:options="jaNeinOptionen"
						:input-label="t('meldestelle', 'Actively exploited')"
						:clearable="false"
						:disabled="!darfBearbeiten"
						label="label" />
					<NcSelect v-if="uhrArt.id === 'vorfall'"
						v-model="boeswilligWahl"
						:options="jaNeinOptionen"
						:input-label="t('meldestelle', 'Suspected unlawful or malicious act')"
						:clearable="false"
						:disabled="!darfBearbeiten"
						label="label" />
				</div>
				<NcTextArea v-model="tr.auswirkung"
					:label="t('meldestelle', 'Severity and impact')"
					rows="3"
					:disabled="!darfBearbeiten" />
				<NcTextArea v-model="tr.akteur"
					:label="t('meldestelle', 'Information on malicious actors (if known)')"
					rows="2"
					:disabled="!darfBearbeiten" />
				<NcTextArea v-if="uhrArt.id === 'vorfall'"
					v-model="tr.ursache"
					:label="t('meldestelle', 'Type of threat or root cause')"
					rows="2"
					:disabled="!darfBearbeiten" />
				<NcTextArea v-model="tr.massnahmen"
					:label="t('meldestelle', 'Corrective or mitigating measures taken')"
					rows="2"
					:disabled="!darfBearbeiten" />
				<NcTextArea v-model="tr.massnahmen_nutzer"
					:label="t('meldestelle', 'Measures users can take')"
					rows="2"
					:disabled="!darfBearbeiten" />
				<NcTextArea v-model="tr.update"
					:label="t('meldestelle', 'Security update or other corrective measure')"
					rows="2"
					:disabled="!darfBearbeiten" />
				<NcSelect v-model="tr.staaten"
					:options="[...STAATEN]"
					:multiple="true"
					:input-label="t('meldestelle', 'Member States where the product is known to be made available')"
					:disabled="!darfBearbeiten" />
				<NcTextField v-model="tr.sensibel" :label="t('meldestelle', 'How sensitive is this information?')" :disabled="!darfBearbeiten" />

				<h4>{{ t('meldestelle', 'Advisory') }}</h4>
				<div class="ms-zeile">
					<NcTextField v-model="tr.kennung" :label="t('meldestelle', 'Advisory ID')" :disabled="!darfBearbeiten" />
					<NcSelect v-model="statusWahl"
						:options="statusOptionen"
						:input-label="t('meldestelle', 'Advisory status')"
						:clearable="false"
						:disabled="!darfBearbeiten"
						label="label" />
					<NcSelect v-model="tr.sprache"
						:options="sprachen"
						:input-label="t('meldestelle', 'Language of the advisory')"
						:clearable="false"
						:disabled="!darfBearbeiten" />
				</div>
				<NcTextField v-model="tr.dank" :label="t('meldestelle', 'Credit (only if the reporter asked for it)')" :disabled="!darfBearbeiten" />
				<div v-if="darfBearbeiten" class="ms-zeile">
					<NcButton type="submit" variant="primary">
						{{ t('meldestelle', 'Save assessment') }}
					</NcButton>
				</div>
			</form>
		</section>

		<section v-if="fallSchl" class="ms-block" :aria-label="t('meldestelle', 'Exports')">
			<h3>{{ t('meldestelle', 'Fill-in helper and advisory') }}</h3>
			<NcNoteCard type="warning" :text="t('meldestelle', 'Nothing is submitted. The fill-in helper lists the information for the early warning, the notification and the final report. Enter it yourself on the single reporting platform and record the time of submission in the deadline clock.')" />
			<div class="ms-zeile">
				<NcButton @click="hilfeKopieren">
					{{ t('meldestelle', 'Copy fill-in helper') }}
				</NcButton>
				<NcButton @click="hilfeLaden">
					{{ t('meldestelle', 'Download fill-in helper (JSON)') }}
				</NcButton>
				<NcButton :disabled="csafFehler.length > 0" @click="csafLaden">
					{{ t('meldestelle', 'Download CSAF advisory') }}
				</NcButton>
			</div>
			<p v-if="csafFehler.length" class="ms-leise">
				{{ t('meldestelle', 'For the CSAF advisory, fill in: {felder}', { felder: csafFehler.map((f) => csafFeldText(f.feld)).join(', ') }) }}
			</p>
			<p class="ms-leise">
				{{ t('meldestelle', 'The CSAF file is a draft. Check it and publish it yourself, for example on your website.') }}
			</p>
		</section>
	</div>
</template>

<script setup lang="ts">
import type { CraAnker, CraMeldung, CraStufe, FallDetail, Kanal } from './typen.ts'
import type { Metrik31, Schwere, Vektor31 } from './cra/cvss.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { confirmPassword } from '@nextcloud/password-confirmation'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import PlusHinweis from './PlusHinweis.vue'
import * as k from '../krypto/krypto.ts'
import { fehlerText, senden } from './api.ts'
import { csafBauen, csafDateiname, csafPruefen } from './cra/csaf.ts'
import { basiswert31, istVektor40, METRIKEN_31, schwere, vektorLesen31, vektorText31 } from './cra/cvss.ts'
import { ausfuellhilfe, ausfuellhilfeText } from './cra/enisa.ts'
import { CVE, CWE, STAATEN, triageLesen } from './cra/triage.ts'
import { datum, zeit } from './texte.ts'

const props = defineProps<{ fall: FallDetail, kanal: Kanal | undefined, fallSchl: Uint8Array | null, meldung: CraMeldung | null }>()
const emit = defineEmits<{ geaendert: [] }>()

// v-if im Elternteil sorgt dafür, dass cra gesetzt ist
const cra = computed(() => props.fall.cra!)
const darfBearbeiten = computed(() => props.fall.rechte.includes('bearbeiten'))
const produkte = computed(() => props.kanal?.cra?.produkte ?? [])
const sprachen = ['en', 'de', 'fr', 'it', 'es', 'nl', 'pl', 'da']

const artOptionen = [
	{ id: 'schwachstelle', label: t('meldestelle', 'Actively exploited vulnerability') },
	{ id: 'vorfall', label: t('meldestelle', 'Severe incident') },
] as const
const jaNeinOptionen = [
	{ id: 'unbekannt', label: t('meldestelle', 'unknown') },
	{ id: 'nein', label: t('meldestelle', 'no') },
	{ id: 'ja', label: t('meldestelle', 'yes') },
] as const
const statusOptionen = [
	{ id: 'draft', label: t('meldestelle', 'Draft') },
	{ id: 'interim', label: t('meldestelle', 'Interim') },
	{ id: 'final', label: t('meldestelle', 'Final') },
] as const

type ZeitFeld = 'beginn' | 'massnahme' | 'fw' | 'mel' | 'ab'
const zeitFelder: { id: ZeitFeld, label: string }[] = [
	{ id: 'beginn', label: t('meldestelle', 'Became aware of exploitation or incident') },
	{ id: 'massnahme', label: t('meldestelle', 'Corrective or mitigating measure available') },
	{ id: 'fw', label: t('meldestelle', 'Early warning submitted') },
	{ id: 'mel', label: t('meldestelle', 'Notification submitted') },
	{ id: 'ab', label: t('meldestelle', 'Final report submitted') },
]

function datumVon(s: number | null): Date | null {
	return s === null ? null : new Date(s * 1000)
}

const uhrArt = ref<(typeof artOptionen)[number]>(artOptionen.find((a) => a.id === cra.value.art) ?? artOptionen[0])
const zeiten = reactive<Record<ZeitFeld, Date | null>>({
	beginn: datumVon(cra.value.beginn),
	massnahme: datumVon(cra.value.massnahme),
	fw: datumVon(cra.value.fw),
	mel: datumVon(cra.value.mel),
	ab: datumVon(cra.value.ab),
})

// Countdown: jede halbe Minute neu
const jetzt = ref(Date.now())
const takt = setInterval(() => {
	jetzt.value = Date.now()
}, 30000)
onBeforeUnmount(() => clearInterval(takt))

/** Stand des Fristprofils: Datum in der Schreibweise der Person, anderer Text unverändert */
function standText(stand: string): string {
	return /^\d{4}-\d{2}-\d{2}$/.test(stand) ? datum(stand) : stand
}

function rest(bis: number): string {
	const min = Math.max(0, Math.floor((bis * 1000 - jetzt.value) / 60000))
	if (min < 120) {
		return n('meldestelle', '%n minute left', '%n minutes left', min)
	}
	const std = Math.floor(min / 60)
	return std < 72 ? n('meldestelle', '%n hour left', '%n hours left', std) : n('meldestelle', '%n day left', '%n days left', Math.floor(std / 24))
}

function stufeText(s: CraStufe | string): string {
	return ({
		fruehwarnung: t('meldestelle', 'Early warning'),
		meldung: uhrArt.value.id === 'vorfall' ? t('meldestelle', 'Incident notification') : t('meldestelle', 'Vulnerability notification'),
		abschluss: t('meldestelle', 'Final report'),
	} as Record<string, string>)[s] ?? s
}

function zeitText(ereignis: string): string {
	return zeitFelder.find((z) => z.id === ereignis)?.label ?? ereignis
}

async function uhrSpeichern() {
	const sek = (d: Date | null) => (d === null ? null : Math.floor(d.getTime() / 1000))
	// Prüfung CRA-1: nur Geändertes senden, damit eine ältere Ansicht keine Einträge anderer zurücksetzt
	const daten: Record<string, string | number | null> = {}
	if (uhrArt.value.id !== cra.value.art) {
		daten.art = uhrArt.value.id
	}
	for (const f of ['beginn', 'massnahme', 'fw', 'mel', 'ab'] as const) {
		if (sek(zeiten[f]) !== cra.value[f]) {
			daten[f] = sek(zeiten[f])
		}
	}
	if (Object.keys(daten).length === 0) {
		showSuccess(t('meldestelle', 'Saved'))
		return
	}
	try {
		// Die Uhr zu stellen braucht die Passwortbestätigung (Prüfung CRA-1)
		await confirmPassword()
		await senden('post', `/api/faelle/${props.fall.id}/cra/uhr`, daten)
		showSuccess(t('meldestelle', 'Saved'))
		emit('geaendert')
	} catch (e) {
		showError(fehlerText(e))
	}
}

// Triage: entschlüsseln, mit den Angaben der Meldung vorbelegen
const tr = reactive(triageLesen(null))
async function triageOeffnen() {
	if (!props.fallSchl) {
		return
	}
	let roh: Record<string, unknown> | null = null
	if (cra.value.triage) {
		try {
			roh = k.jsonEntschluesseln<Record<string, unknown>>(await k.sodium(), cra.value.triage, props.fallSchl)
		} catch {
			showError(t('meldestelle', 'The assessment could not be decrypted.'))
		}
	}
	let neu = triageLesen(roh)
	if (!roh && props.meldung) {
		// Prüfung CRA-6: Die Meldung kommt aus dem Browser des Melders und ist ungeprüft – nur Zeichenketten mit den
		// Längen des Formulars übernehmen und durch dieselbe Prüfung wie eine gespeicherte Bewertung schicken.
		const m = props.meldung as unknown as Record<string, unknown>
		const text = (v: unknown, max: number) => (typeof v === 'string' ? v.slice(0, max) : '')
		const produkt = text(m.produkt, 40)
		const cvss = text(m.cvss, 200).trim()
		neu = triageLesen({
			produkt: produkt === 'andere' ? '' : produkt,
			betroffen: text(m.version, 200),
			ausgenutzt: text(m.ausgenutzt, 20),
			auswirkung: text(m.auswirkung, 2000),
		})
		if (vektorLesen31(cvss)) {
			neu.cvss_vektor = cvss
		} else if (istVektor40(cvss)) {
			neu.cvss_version = '4.0'
			neu.cvss_vektor = cvss
		}
	}
	if (neu.kennung === '') {
		neu.kennung = props.fall.nummer
	}
	Object.assign(tr, neu)
}
watch(() => [props.fallSchl, cra.value.triage], triageOeffnen, { immediate: true })

const produktOptionen = computed(() => produkte.value.map((p) => ({ id: p.id, label: p.name })))
const produktWahl = computed({
	get: () => produktOptionen.value.find((p) => p.id === tr.produkt) ?? null,
	set: (v: { id: string } | null) => {
		tr.produkt = v?.id ?? ''
	},
})
const ausgenutztWahl = computed({
	get: () => jaNeinOptionen.find((o) => o.id === tr.ausgenutzt) ?? jaNeinOptionen[0],
	set: (v) => {
		tr.ausgenutzt = v.id
	},
})
const boeswilligWahl = computed({
	get: () => jaNeinOptionen.find((o) => o.id === tr.boeswillig) ?? jaNeinOptionen[0],
	set: (v) => {
		tr.boeswillig = v.id
	},
})
const statusWahl = computed({
	get: () => statusOptionen.find((o) => o.id === tr.status) ?? statusOptionen[0],
	set: (v) => {
		tr.status = v.id
	},
})
const cvssVersion = computed({
	get: () => tr.cvss_version,
	set: (v: '3.1' | '4.0') => {
		tr.cvss_version = v
		tr.cvss_vektor = ''
		tr.cvss_wert = null
	},
})

// CVSS 3.1: Auswahl je Metrik; der Vektor bleibt das, was gespeichert wird
const STANDARD31: Vektor31 = { AV: 'N', AC: 'L', PR: 'N', UI: 'N', S: 'U', C: 'N', I: 'N', A: 'N' }
const vektor31 = computed((): Vektor31 => vektorLesen31(tr.cvss_vektor) ?? STANDARD31)
const metriken: { id: Metrik31, label: string, werte: readonly string[] }[] = [
	{ id: 'AV', label: t('meldestelle', 'Attack vector'), werte: METRIKEN_31.AV },
	{ id: 'AC', label: t('meldestelle', 'Attack complexity'), werte: METRIKEN_31.AC },
	{ id: 'PR', label: t('meldestelle', 'Privileges required'), werte: METRIKEN_31.PR },
	{ id: 'UI', label: t('meldestelle', 'User interaction'), werte: METRIKEN_31.UI },
	{ id: 'S', label: t('meldestelle', 'Scope'), werte: METRIKEN_31.S },
	{ id: 'C', label: t('meldestelle', 'Confidentiality'), werte: METRIKEN_31.C },
	{ id: 'I', label: t('meldestelle', 'Integrity'), werte: METRIKEN_31.I },
	{ id: 'A', label: t('meldestelle', 'Availability'), werte: METRIKEN_31.A },
]
function metrikSetzen(m: Metrik31, w: string) {
	tr.cvss_vektor = vektorText31({ ...vektor31.value, [m]: w } as Vektor31)
}
const vektorFehler = computed(() => tr.cvss_vektor !== '' && (tr.cvss_version === '3.1' ? !vektorLesen31(tr.cvss_vektor) : !istVektor40(tr.cvss_vektor)))
const wert40 = computed({
	get: () => (tr.cvss_wert === null ? '' : String(tr.cvss_wert)),
	set: (v: string) => {
		const z = Number(v)
		tr.cvss_wert = v === '' || !Number.isFinite(z) ? null : Math.min(10, Math.max(0, Math.round(z * 10) / 10))
	},
})
const cvssWert = computed((): number | null => {
	if (tr.cvss_version === '4.0') {
		return tr.cvss_wert
	}
	const v = vektorLesen31(tr.cvss_vektor)
	return v ? basiswert31(v) : null
})

function schwereText(s: Schwere): string {
	return ({
		NONE: t('meldestelle', 'none'),
		LOW: t('meldestelle', 'low'),
		MEDIUM: t('meldestelle', 'medium'),
		HIGH: t('meldestelle', 'high'),
		CRITICAL: t('meldestelle', 'critical'),
	} as Record<Schwere, string>)[s]
}

async function triageSpeichern() {
	if (!props.fallSchl) {
		return
	}
	try {
		if (tr.cvss_version === '3.1') {
			tr.cvss_wert = cvssWert.value
		}
		const chiffrat = k.jsonVerschluesseln(await k.sodium(), { ...tr }, props.fallSchl)
		await senden('post', `/api/faelle/${props.fall.id}/cra/triage`, { triage: chiffrat })
		showSuccess(t('meldestelle', 'Saved'))
		emit('geaendert')
	} catch (e) {
		showError(fehlerText(e))
	}
}

// Ausfüllhilfe und CSAF
const gewaehltesProdukt = computed(() => produkte.value.find((p) => p.id === tr.produkt) ?? null)
const kanalCra = computed(() => props.kanal?.cra ?? { hersteller: '', koordinator: '', csaf_ns: '' })
const hinweis = t('meldestelle', 'Fill-in helper only. Nothing has been submitted to ENISA or a CSIRT. Submit on the single reporting platform yourself.')

function hilfe() {
	return ausfuellhilfe({ ...tr, cvss_wert: cvssWert.value }, cra.value.uhr, uhrArt.value.id, {
		hersteller: kanalCra.value.hersteller,
		koordinator: kanalCra.value.koordinator,
		produkt: gewaehltesProdukt.value,
		beginn: cra.value.beginn,
	}, hinweis)
}

function beschriftung(x: string): string {
	return ({
		bis: t('meldestelle', 'Due'),
		uebermittelt: t('meldestelle', 'Submitted'),
		hersteller: t('meldestelle', 'Manufacturer'),
		koordinator: t('meldestelle', 'CSIRT designated as coordinator'),
		produkt: t('meldestelle', 'Product'),
		version: t('meldestelle', 'Affected versions'),
		beginn: t('meldestelle', 'Became aware'),
		ausgenutzt: t('meldestelle', 'Actively exploited'),
		boeswillig: t('meldestelle', 'Suspected unlawful or malicious act'),
		staaten: t('meldestelle', 'Member States where the product is made available'),
		zusammenfassung: t('meldestelle', 'General nature'),
		cvss: 'CVSS',
		massnahmen: t('meldestelle', 'Corrective or mitigating measures taken'),
		massnahmen_nutzer: t('meldestelle', 'Measures users can take'),
		sensibel: t('meldestelle', 'Sensitivity of the information'),
		auswirkung: t('meldestelle', 'Severity and impact'),
		akteur: t('meldestelle', 'Malicious actors'),
		ursache: t('meldestelle', 'Type of threat or root cause'),
		update: t('meldestelle', 'Security update or other corrective measure'),
		cve: 'CVE',
		cwe: 'CWE',
	} as Record<string, string>)[x] ?? stufeText(x)
}

/**
 * Nachweis eines Ankers (Prüfung CRA-8): alles, was ein Dritter zum Nachrechnen braucht. Ereignis-Hash = SHA-256 über
 * "meldestelle-cra-v1", Salz, Fallnummer, Ereignis und Zeitpunkt; Tageskopf = SHA-256 über "meldestelle-cra-kopf-v1",
 * Tag und alle Ereignis-Hashes des Tages (jeweils durch einen Zeilenumbruch getrennt). Die Quittung gilt für den Kopf
 * (Kette cra, Nummer 0) und ist mit dem öffentlichen Anker-Schlüssel des Lizenzservers prüfbar.
 */
function ankerNachweis(a: CraAnker) {
	let beleg: { umschlag?: unknown, hashes?: unknown } = {}
	try {
		beleg = a.beleg ? JSON.parse(a.beleg) : {}
	} catch {
		// leer lassen
	}
	const daten = {
		v: 2,
		fall: props.fall.nummer,
		ereignis: a.ereignis,
		zeitpunkt: a.zeit,
		salz: a.salz,
		hash: a.hash,
		hash_eingabe: 'sha256("meldestelle-cra-v1\\n" + salz + "\\n" + fall + "\\n" + ereignis + "\\n" + zeitpunkt)',
		kette: 'cra',
		tag: a.tag,
		nummer: 0,
		stelle_im_kopf: a.seq,
		kopf_hashes: beleg.hashes ?? null,
		kopf_eingabe: 'sha256("meldestelle-cra-kopf-v1\\n" + tag + "\\n" + kopf_hashes.join("\\n"))',
		quittung: beleg.umschlag ?? null,
	}
	laden(JSON.stringify(daten, null, 2), props.fall.nummer + '-' + a.ereignis + '-' + a.zeit + '.json', 'application/json')
}

function laden(inhalt: string, name: string, typ: string) {
	const url = URL.createObjectURL(new Blob([inhalt], { type: typ }))
	const a = document.createElement('a')
	a.href = url
	a.download = name
	a.click()
	setTimeout(() => URL.revokeObjectURL(url), 1000)
}

async function hilfeKopieren() {
	try {
		await navigator.clipboard.writeText(ausfuellhilfeText(hilfe(), beschriftung))
		showSuccess(t('meldestelle', 'Copied'))
	} catch {
		showError(t('meldestelle', 'Copying failed. Use the download instead.'))
	}
}

function hilfeLaden() {
	laden(JSON.stringify(hilfe(), null, 2), `ausfuellhilfe-${props.fall.nummer.replace(/[^A-Za-z0-9-]+/g, '_')}.json`, 'application/json')
}

const csafDaten = computed(() => ({
	triage: { ...tr, cvss_wert: cvssWert.value },
	produkt: gewaehltesProdukt.value,
	hersteller: kanalCra.value.hersteller,
	namensraum: kanalCra.value.csaf_ns,
	appVersion: '',
}))
const csafFehler = computed(() => csafPruefen(csafDaten.value))

function csafFeldText(feld: string): string {
	return ({
		titel: t('meldestelle', 'Title'),
		zusammenfassung: t('meldestelle', 'General nature'),
		hersteller: t('meldestelle', 'Manufacturer (channel settings)'),
		namensraum: t('meldestelle', 'Publisher namespace (channel settings)'),
		produkt: t('meldestelle', 'Product'),
		betroffen: t('meldestelle', 'Affected versions'),
		kennung: t('meldestelle', 'Advisory ID'),
	} as Record<string, string>)[feld] ?? feld
}

function csafLaden() {
	laden(JSON.stringify(csafBauen(csafDaten.value), null, 2), csafDateiname(tr.kennung), 'application/json')
}
</script>

<style scoped>
.ms-zeile > .ms-breit {
	width: min(100%, 420px);
}

.ms-cra {
	display: flex;
	flex-direction: column;
	gap: 16px;
}

.ms-formular {
	display: flex;
	flex-direction: column;
	gap: 8px;
	max-width: 860px;
}

.ms-zeile {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	align-items: flex-end;
}

.ms-zeile > * {
	min-width: 180px;
}

.ms-uhr {
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.ms-uhr li {
	padding: 6px 10px;
	border-inline-start: 4px solid var(--color-border-maxcontrast);
	border-radius: var(--border-radius);
}

/* Vue entfernt den Zeilenumbruch zwischen Stufe und Frist – Abstand über CSS */
.ms-uhr li strong {
	margin-inline-end: 0.5em;
}

.ms-uhr--offen {
	border-color: var(--color-element-warning, var(--color-warning)) !important;
}

.ms-uhr--ueberfaellig {
	border-color: var(--color-element-error, var(--color-error)) !important;
	background: var(--color-error-hover, transparent);
}

.ms-uhr--erledigt {
	border-color: var(--color-element-success, var(--color-success)) !important;
}

.ms-cvss {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(170px, 1fr));
	gap: 6px;
}

.ms-cvss label {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.ms-leise {
	color: var(--color-text-maxcontrast);
}

.ms-liste {
	list-style: disc;
	padding-inline-start: 22px;
}
</style>
