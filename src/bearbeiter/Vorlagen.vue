<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ms-seite">
		<h2>{{ t('meldestelle', 'Templates') }}</h2>
		<p class="ms-leise">
			{{ t('meldestelle', 'Samples for your internal policy, notices and letters, filled with the data of the channel. Sample without warranty – not legal advice.') }}
		</p>
		<PlusHinweis funktion="vorlagen" :text="t('meldestelle', 'Templates come with Plus.')" />
		<div class="ms-zeile">
			<NcSelect v-model="kanalWahl"
				:options="kanalOptionen"
				:input-label="t('meldestelle', 'Channel')"
				:clearable="false"
				label="label" />
			<NcSelect v-model="sprache"
				:options="sprachen"
				:input-label="t('meldestelle', 'Language')"
				:clearable="false" />
			<NcButton @click="liste">
				{{ t('meldestelle', 'Show templates') }}
			</NcButton>
		</div>
		<NcNoteCard v-if="fehler" type="error" :text="fehler" />
		<ul v-if="vorlagen.length" class="ms-liste">
			<li v-for="v in vorlagen" :key="v.name">
				<NcButton variant="tertiary" @click="oeffnen(v.name)">
					{{ v.titel }}
				</NcButton>
			</li>
		</ul>
		<template v-if="offen">
			<div class="ms-zeile">
				<NcButton @click="kopieren">
					{{ t('meldestelle', 'Copy text') }}
				</NcButton>
				<NcButton @click="speichern">
					{{ t('meldestelle', 'Download (Markdown)') }}
				</NcButton>
				<NcButton @click="qr">
					{{ t('meldestelle', 'Download QR code of the channel address') }}
				</NcButton>
			</div>
			<pre class="ms-vorlage">{{ offen.text }}</pre>
		</template>
	</div>
</template>

<script setup lang="ts">
import type { Kanal } from './typen.ts'

import { showSuccess } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import QRCode from 'qrcode'
import { computed, ref } from 'vue'
import PlusHinweis from './PlusHinweis.vue'
import { fehlerText, holen } from './api.ts'

const props = defineProps<{ kanaele: Kanal[] }>()

const kanalOptionen = computed(() => props.kanaele.map((x) => ({ id: x.id, label: x.name })))
const kanalWahl = ref(kanalOptionen.value[0] ?? null)
const sprachen = ['de', 'en', 'pl', 'fr', 'it', 'es', 'nl', 'da']
const sprache = ref(sprachen.includes(document.documentElement.lang.slice(0, 2)) ? document.documentElement.lang.slice(0, 2) : 'en')
const vorlagen = ref<{ name: string, titel: string }[]>([])
const offen = ref<{ name: string, text: string, adresse: string } | null>(null)
const fehler = ref('')

async function liste() {
	fehler.value = ''
	offen.value = null
	try {
		vorlagen.value = (await holen<{ liste: { name: string, titel: string }[] }>(`/api/kanal/${kanalWahl.value?.id}/vorlagen`, { sprache: sprache.value })).liste
	} catch (e) {
		fehler.value = fehlerText(e)
	}
}

async function oeffnen(name: string) {
	fehler.value = ''
	try {
		offen.value = await holen(`/api/kanal/${kanalWahl.value?.id}/vorlagen/${name}`, { sprache: sprache.value })
	} catch (e) {
		fehler.value = fehlerText(e)
	}
}

function laden(inhalt: Blob, name: string) {
	const a = document.createElement('a')
	a.href = URL.createObjectURL(inhalt)
	a.download = name
	a.click()
	setTimeout(() => URL.revokeObjectURL(a.href), 2000)
}

async function kopieren() {
	await navigator.clipboard?.writeText(offen.value?.text ?? '')
	showSuccess(t('meldestelle', 'Copied'))
}

function speichern() {
	laden(new Blob([offen.value?.text ?? ''], { type: 'text/markdown' }), `${offen.value?.name ?? 'vorlage'}.md`)
}

async function qr() {
	const flaeche = document.createElement('canvas')
	await QRCode.toCanvas(flaeche, offen.value?.adresse ?? '', { width: 512, margin: 2 })
	flaeche.toBlob((b) => {
		if (b) {
			laden(b, 'meldestelle-qr.png')
		}
	}, 'image/png')
}
</script>

<style scoped>
.ms-seite {
	padding: 8px 24px 48px;
	max-width: 960px;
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

.ms-vorlage {
	white-space: pre-wrap;
	background: var(--color-background-hover);
	padding: 12px;
	border-radius: var(--border-radius-large);
	font-family: inherit;
}
</style>
