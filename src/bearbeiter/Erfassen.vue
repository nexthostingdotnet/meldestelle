<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ms-seite">
		<h2>{{ t('meldestelle', 'Record a report') }}</h2>
		<p class="ms-leise">
			{{ t('meldestelle', 'For reports by telephone, in person or by letter. The report is encrypted in your browser before it is saved.') }}
		</p>

		<div v-if="ergebnis" class="ms-ergebnis">
			<NcNoteCard type="success" :text="t('meldestelle', 'Report {nummer} has been recorded.', { nummer: ergebnis.nummer })" />
			<template v-if="ergebnis.code">
				<p><strong>{{ t('meldestelle', 'Give the reporter these details (only now visible):') }}</strong></p>
				<dl class="ms-daten">
					<dt>{{ t('meldestelle', 'Case number') }}</dt><dd class="ms-code">
						{{ ergebnis.nummer }}
					</dd>
					<dt>{{ t('meldestelle', 'Access code') }}</dt><dd class="ms-code">
						{{ ergebnis.code }}
					</dd>
					<dt>{{ t('meldestelle', 'Mailbox') }}</dt><dd>{{ ergebnis.adresse }}</dd>
				</dl>
			</template>
			<NcButton @click="neu">
				{{ t('meldestelle', 'Record another report') }}
			</NcButton>
		</div>

		<form v-else class="ms-formular" @submit.prevent="speichern">
			<NcSelect v-model="kanalWahl"
				:options="kanalOptionen"
				:input-label="t('meldestelle', 'Channel')"
				:clearable="false"
				label="label" />
			<NcSelect v-model="weg"
				:options="wegOptionen"
				:input-label="t('meldestelle', 'How was the report made?')"
				:clearable="false"
				label="label" />
			<NcDateTimePickerNative v-model="eingang" type="date" :label="t('meldestelle', 'Received on')" />
			<NcSelect v-if="kategorien.length"
				v-model="kategorie"
				:options="kategorien"
				:input-label="t('meldestelle', 'Category')"
				label="text" />
			<NcTextArea v-model="beschreibung"
				:label="t('meldestelle', 'Content of the report')"
				rows="8"
				required />
			<NcTextField v-model="wannWo" :label="t('meldestelle', 'When and where')" />
			<NcTextField v-model="beteiligte" :label="t('meldestelle', 'Persons involved')" />
			<NcTextField v-model="melderName" :label="t('meldestelle', 'Name of the reporter (leave empty if anonymous)')" />
			<NcTextField v-model="kontakt" :label="t('meldestelle', 'Contact details of the reporter')" />
			<NcCheckboxRadioSwitch v-if="hatAusweich" v-model="ausweich">
				{{ t('meldestelle', 'For the alternative contact') }}
			</NcCheckboxRadioSwitch>
			<NcCheckboxRadioSwitch v-model="mitZugang" :disabled="!hat('rueckkanal')">
				{{ t('meldestelle', 'Give the reporter access to the mailbox (case number and code)') }}
			</NcCheckboxRadioSwitch>
			<PlusHinweis funktion="rueckkanal" :text="t('meldestelle', 'Mailbox access for manually recorded reports comes with Plus.')" />
			<NcTextArea v-if="mitZugang"
				v-model="protokoll"
				:label="t('meldestelle', 'Record of the conversation (the reporter can read and confirm it in the mailbox)')"
				rows="5" />
			<NcNoteCard v-if="fehler" type="error" :text="fehler" />
			<NcButton type="submit" variant="primary" :disabled="!kanalWahl || beschreibung.trim() === '' || laeuft">
				{{ t('meldestelle', 'Save report') }}
			</NcButton>
		</form>
	</div>
</template>

<script setup lang="ts">
import type { Kanal, Start } from './typen.ts'

import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, ref } from 'vue'
import PlusHinweis from './PlusHinweis.vue'
import * as k from '../krypto/krypto.ts'
import { usePlus } from '../lizenz/usePlus.ts'
import { fehlerText, holen, senden } from './api.ts'
import { rueckfrage } from './rueckfrage.ts'
import * as schl from './schluessel.ts'
import { wegText } from './texte.ts'

const props = defineProps<{ kanaele: Kanal[] }>()
const emit = defineEmits<{ erfasst: [id: number] }>()
const { hat } = usePlus()

const kanalOptionen = computed(() => props.kanaele
	.filter((x) => x.rollen.some((r) => r.gilt && ['bearbeiter', 'vertretung', 'ausweich'].includes(r.rolle)))
	.map((x) => ({ id: x.id, label: x.name })))
const wegOptionen = ['telefon', 'gespraech', 'brief', 'sonstiges'].map((w) => ({ id: w, label: wegText(w) }))

const kanalWahl = ref(kanalOptionen.value[0] ?? null)
const weg = ref(wegOptionen[0]!)
const eingang = ref<Date>(new Date())
const kategorie = ref<{ wert: string, text: string } | null>(null)
const beschreibung = ref('')
const wannWo = ref('')
const beteiligte = ref('')
const melderName = ref('')
const kontakt = ref('')
const ausweich = ref(false)
const mitZugang = ref(false)
const protokoll = ref('')
const fehler = ref('')
const laeuft = ref(false)
const ergebnis = ref<{ id: number, nummer: string, code: string | null, adresse: string } | null>(null)

const kanal = computed(() => props.kanaele.find((x) => x.id === kanalWahl.value?.id))
const kategorien = computed(() => kanal.value?.kategorien ?? [])
const hatAusweich = computed(() => kanal.value?.rollen.some((r) => r.gilt && r.rolle === 'ausweich') ?? false)

function tag(d: Date): string {
	return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

async function speichern() {
	const alt = kanal.value
	if (!alt) {
		return
	}
	laeuft.value = true
	fehler.value = ''
	try {
		const s = await k.sodium()
		// Die Seite kann seit Stunden offen sein: Hat inzwischen jemand den Kanalschlüssel gewechselt, wäre die Meldung
		// unlesbar (und der Abgleich unten schlüge falschen Alarm). Darum den aktuellen Stand holen.
		const start = await holen<Start>('/api/start')
		schl.kanaeleMerken(start.kanaele)
		const kn = start.kanaele.find((x) => x.id === alt.id) ?? alt
		const pkText = ausweich.value ? kn.pk_aw : kn.pk
		if (!pkText) {
			throw new Error('pk')
		}
		// nur an einen geprüften Kanalschlüssel versiegeln (Prüfung 3 Nr. 83)
		const ok = await schl.kanalPkPruefen(kn.id, ausweich.value ? 'ausweich' : 'kanal', pkText, (pw) => rueckfrage(
			t('meldestelle', 'Your key is not unlocked here, so the channel key cannot be checked automatically. Its check value is {wert}. Compare it with the check value on the report page before saving. If it does not match, cancel – someone may have changed keys on the server.', { wert: pw }),
			t('meldestelle', 'Save report'),
		))
		if (!ok) {
			return
		}
		const pk = k.unb64(s, pkText)
		const fallSchl = k.neuerSchluessel(s)
		const dialogSchl = k.neuerSchluessel(s)
		const anonym = melderName.value.trim() === '' && kontakt.value.trim() === ''
		const daten: Record<string, unknown> = {
			kanal_id: kn.id,
			weg: weg.value.id,
			eingang: tag(eingang.value),
			ausweich: ausweich.value,
			pk: pkText,
			kopf: k.jsonVerschluesseln(s, { v: 1, kategorie: kategorie.value?.wert ?? '', titel: '', anonym }, fallSchl),
			meldung: k.jsonVerschluesseln(s, {
				v: 1,
				beschreibung: beschreibung.value.trim(),
				wann_wo: wannWo.value.trim(),
				beteiligte: beteiligte.value.trim(),
				name: melderName.value.trim(),
				kontakt: kontakt.value.trim(),
				gespraech: weg.value.id === 'gespraech',
			}, fallSchl),
			h_fall: k.versiegeln(s, fallSchl, pk),
			h_dialog: k.versiegeln(s, dialogSchl, pk),
		}
		let code: string | null = null
		if (mitZugang.value) {
			code = k.neuerCode(s)
			const m = k.ausCode(s, code)
			daten.melder_pk = k.b64(s, m.pk)
			daten.melder_auth = m.authHash
			daten.h_melder = k.versiegeln(s, dialogSchl, m.pk)
			if (protokoll.value.trim() !== '') {
				daten.protokoll = k.jsonVerschluesseln(s, { v: 1, text: protokoll.value.trim() }, dialogSchl)
			}
		}
		const r = await senden<{ id: number, nummer: string }>('post', '/api/faelle', daten)
		ergebnis.value = { ...r, code: code === null ? null : k.gruppiert(code), adresse: kn.adresse }
		emit('erfasst', r.id)
	} catch (e) {
		fehler.value = fehlerText(e)
	} finally {
		laeuft.value = false
	}
}

function neu() {
	ergebnis.value = null
	beschreibung.value = ''
	wannWo.value = ''
	beteiligte.value = ''
	melderName.value = ''
	kontakt.value = ''
	protokoll.value = ''
	mitZugang.value = false
}
</script>

<style scoped>
.ms-seite {
	padding: 8px 24px 48px;
	max-width: 760px;
}

.ms-formular {
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.ms-leise {
	color: var(--color-text-maxcontrast);
}

.ms-daten {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 4px 16px;
}

.ms-daten dd {
	margin: 0;
}

.ms-code {
	font-family: var(--font-face-monospace, monospace);
	font-size: 1.2em;
}
</style>
