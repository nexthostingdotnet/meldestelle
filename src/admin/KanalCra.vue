<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<form class="ms-formular" @submit.prevent="speichern">
		<h4>{{ t('meldestelle', 'Products') }}</h4>
		<p class="ms-leise">
			{{ cra.grenze === 0
				? t('meldestelle', 'Products in all vulnerability channels: {anzahl} (no limit)', { anzahl: cra.genutzt })
				: t('meldestelle', 'Products in all vulnerability channels: {anzahl} of {grenze}', { anzahl: cra.genutzt, grenze: cra.grenze }) }}
		</p>
		<PlusHinweis funktion="cra" :text="t('meldestelle', 'More than one product, a maintained signed deadline profile and timestamp anchors come with the CRA add-on to Plus.')" />
		<div v-for="(p, i) in produkte" :key="i" class="ms-produkt">
			<NcTextField v-model="p.name" :label="t('meldestelle', 'Product name')" @update:model-value="kennungVorschlagen(p)" />
			<NcTextField v-model="p.id" :label="t('meldestelle', 'Short ID (a–z, 0–9, -)')" @update:model-value="p.eigeneId = true" />
			<NcTextField v-model="p.versionen" :label="t('meldestelle', 'Supported versions (e.g. 2.x, 3.0–3.4)')" />
			<NcTextField v-model="p.cpe" :label="t('meldestelle', 'CPE 2.3 (optional)')" />
			<NcButton variant="tertiary" :aria-label="t('meldestelle', 'Remove product {name}', { name: p.name })" @click="produkte.splice(i, 1)">
				{{ t('meldestelle', 'Remove') }}
			</NcButton>
		</div>
		<div>
			<NcButton @click="produktHinzu">
				{{ t('meldestelle', 'Add product') }}
			</NcButton>
		</div>

		<h4>{{ t('meldestelle', 'Manufacturer and disclosure') }}</h4>
		<NcTextField v-model="hersteller" :label="t('meldestelle', 'Manufacturer (name in advisories)')" />
		<NcTextField v-model="kontakt" :label="t('meldestelle', 'Further contact for security.txt (email or https address, optional)')" />
		<NcTextField v-model="richtlinie" :label="t('meldestelle', 'Address of your vulnerability disclosure policy (https)')" />
		<NcTextField v-model="csafNs" :label="t('meldestelle', 'Publisher namespace for CSAF advisories (https, e.g. your website)')" />
		<NcTextField v-model="koordinator" :label="t('meldestelle', 'CSIRT designated as coordinator (for the fill-in helper)')" />
		<div class="ms-zeile">
			<NcTextField v-model="offenlegung"
				type="number"
				min="0"
				max="365"
				:label="t('meldestelle', 'Planned disclosure after days (0 = no fixed period)')" />
		</div>
		<NcCheckboxRadioSwitch v-model="dank">
			{{ t('meldestelle', 'Reporters may ask to be credited by name in the advisory') }}
		</NcCheckboxRadioSwitch>
		<div class="ms-zeile">
			<NcButton type="submit" variant="primary">
				{{ t('meldestelle', 'Save') }}
			</NcButton>
		</div>

		<h4>{{ t('meldestelle', 'security.txt') }}</h4>
		<p class="ms-leise">
			{{ t('meldestelle', 'Publish this file as /.well-known/security.txt on your website (RFC 9116). Renew it before it expires. Signing it is optional and happens outside this app.') }}
		</p>
		<div class="ms-zeile">
			<NcDateTimePickerNative v-model="ablaufDatum" type="date" :label="t('meldestelle', 'Expires on')" />
			<NcTextField v-model="kanonisch" :label="t('meldestelle', 'Address where the file will be published (https, optional)')" />
		</div>
		<div class="ms-zeile">
			<NcTextField v-model="csafMeta" :label="t('meldestelle', 'Address of your CSAF provider-metadata.json (https, optional)')" />
			<NcTextField v-model="danksagung" :label="t('meldestelle', 'Address of your acknowledgments page (https, optional)')" />
		</div>
		<pre class="ms-sectxt" data-test="security-txt">{{ securityTxt }}</pre>
		<div class="ms-zeile">
			<NcButton @click="kopieren">
				{{ t('meldestelle', 'Copy') }}
			</NcButton>
			<NcButton @click="herunterladen">
				{{ t('meldestelle', 'Download') }}
			</NcButton>
		</div>
	</form>
</template>

<script setup lang="ts">
import type { AdminKanal, CraStand } from './typen.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, reactive, ref } from 'vue'
import { fehlerText, senden } from '../bearbeiter/api.ts'
import PlusHinweis from '../bearbeiter/PlusHinweis.vue'
import { securityTxt as securityTxtBauen, kennung } from './securityTxt.ts'

const props = defineProps<{ kanal: AdminKanal, cra: CraStand }>()
const emit = defineEmits<{ gespeichert: [] }>()

interface ProduktZeile { id: string, name: string, versionen: string, cpe: string, eigeneId: boolean }

const e = props.kanal.einstellungen as Record<string, unknown>
const str = (v: unknown): string => (typeof v === 'string' ? v : '')
const roheProdukte = Array.isArray(e.cra_produkte) ? e.cra_produkte as Record<string, unknown>[] : []
const produkte = reactive<ProduktZeile[]>(roheProdukte.map((p) => ({ id: str(p.id), name: str(p.name), versionen: str(p.versionen), cpe: str(p.cpe), eigeneId: true })))
const hersteller = ref(str(e.cra_hersteller))
const kontakt = ref(str(e.cra_kontakt))
const richtlinie = ref(str(e.cra_richtlinie))
const csafNs = ref(str(e.cra_csaf_ns))
const koordinator = ref(str(e.cra_koordinator))
const offenlegung = ref(String(typeof e.cra_offenlegung_tage === 'number' ? e.cra_offenlegung_tage : 90))
const dank = ref(e.cra_dank !== false)
const sprachen = Array.isArray(e.sprachen) ? (e.sprachen as unknown[]).filter((s): s is string => typeof s === 'string') : ['en']

// Vorschlag: knapp ein Jahr (RFC 9116 empfiehlt weniger als ein Jahr)
const inEinemJahr = new Date(Date.now() + 360 * 86400000)
const ablaufDatum = ref<Date | null>(inEinemJahr)
// security.txt braucht den Tag als JJJJ-MM-TT; der Wähler liefert Mitternacht Ortszeit, daher den Ortstag nehmen
const ablauf = computed(() => {
	const d = ablaufDatum.value ?? inEinemJahr
	return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0')
})
const kanonisch = ref('')
const csafMeta = ref('')
const danksagung = ref('')

function kennungVorschlagen(p: ProduktZeile) {
	if (!p.eigeneId) {
		p.id = kennung(p.name, produkte.filter((x) => x !== p).map((x) => x.id))
	}
}

function produktHinzu() {
	produkte.push({ id: '', name: '', versionen: '', cpe: '', eigeneId: false })
}

const securityTxt = computed(() => securityTxtBauen({
	adresse: props.kanal.adresse,
	kontakt: kontakt.value,
	ablauf: ablauf.value,
	sprachen,
	richtlinie: richtlinie.value,
	kanonisch: kanonisch.value,
	csaf: csafMeta.value,
	danksagung: danksagung.value,
}))

async function speichern() {
	try {
		await senden('put', `/api/admin/kanal/${props.kanal.id}`, {
			einstellungen: {
				cra_produkte: produkte.filter((p) => p.name.trim() !== '').map((p) => ({ id: p.id.trim(), name: p.name.trim(), versionen: p.versionen.trim(), cpe: p.cpe.trim() })),
				cra_hersteller: hersteller.value.trim(),
				cra_kontakt: kontakt.value.trim(),
				cra_richtlinie: richtlinie.value.trim(),
				cra_csaf_ns: csafNs.value.trim(),
				cra_koordinator: koordinator.value.trim(),
				cra_offenlegung_tage: Math.max(0, Math.min(365, Math.round(Number(offenlegung.value) || 0))),
				cra_dank: dank.value,
			},
		})
		showSuccess(t('meldestelle', 'Saved'))
		emit('gespeichert')
	} catch (err) {
		showError(fehlerText(err))
	}
}

async function kopieren() {
	try {
		await navigator.clipboard.writeText(securityTxt.value)
		showSuccess(t('meldestelle', 'Copied'))
	} catch {
		showError(t('meldestelle', 'Copying failed. Select the text and copy it yourself.'))
	}
}

function herunterladen() {
	const url = URL.createObjectURL(new Blob([securityTxt.value], { type: 'text/plain;charset=utf-8' }))
	const a = document.createElement('a')
	a.href = url
	a.download = 'security.txt'
	a.click()
	setTimeout(() => URL.revokeObjectURL(url), 1000)
}
</script>

<style scoped>
.ms-formular {
	display: flex;
	flex-direction: column;
	gap: 10px;
	max-width: 760px;
}

.ms-zeile, .ms-produkt {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	align-items: flex-end;
}

.ms-zeile > *, .ms-produkt > * {
	min-width: 160px;
}

.ms-produkt {
	padding-block-end: 8px;
	border-block-end: 1px solid var(--color-border);
}

.ms-leise {
	color: var(--color-text-maxcontrast);
}

.ms-sectxt {
	white-space: pre-wrap;
	word-break: break-all;
	background: var(--color-background-dark);
	border-radius: var(--border-radius-large);
	padding: 10px;
	font-family: monospace;
}
</style>
