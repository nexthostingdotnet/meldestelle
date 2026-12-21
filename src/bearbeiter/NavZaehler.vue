<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<!-- Zählerbereich eines Falls in der Seitenleiste: CRA-Frist oder Status. Eigene Komponente mit Props, damit die Anzeige
     nach „Status gespeichert“ sofort dem neuen Stand folgt (der Slot der Navigationszeile wurde nicht neu gezeichnet). -->
<template>
	<span v-if="naechste"
		class="ms-cra-uhr"
		:class="{ 'ms-cra-uhr--rot': naechste.zustand === 'ueberfaellig' }"
		:title="t('meldestelle', 'CRA deadline')">
		{{ kurz(naechste) }}
	</span>
	<!-- überschrittene Frist auch als Wort, nicht nur als roter Punkt -->
	<span v-else-if="fall.ampel?.ampel === 'rot'" class="ms-cra-uhr ms-cra-uhr--rot" data-test="nav-status">{{ t('meldestelle', 'overdue') }}</span>
	<span v-else
		class="ms-leise ms-kurz"
		:title="statusText(fall.status)"
		data-test="nav-status">{{ statusText(fall.status) }}</span>
</template>

<script setup lang="ts">
import type { Fall } from './typen.ts'

import { translate as t } from '@nextcloud/l10n'
import { computed } from 'vue'
import { statusText } from './texte.ts'

const props = defineProps<{ fall: Fall }>()

/** nächste offene oder überfällige Stufe der CRA-Fristuhr */
const naechste = computed(() => props.fall.cra_uhr?.stufen.find((s) => s.zustand === 'ueberfaellig' || s.zustand === 'offen') ?? null)

function kurz(s: { bis: number | null, zustand: string }): string {
	if (s.zustand === 'ueberfaellig' || s.bis === null) {
		return t('meldestelle', 'overdue')
	}
	const std = Math.max(0, Math.floor((s.bis * 1000 - Date.now()) / 3600000))
	return std < 48 ? t('meldestelle', '{n} h', { n: std }) : t('meldestelle', '{n} d', { n: Math.floor(std / 24) })
}
</script>

<style scoped>
.ms-cra-uhr {
	font-weight: bold;
	color: var(--color-warning-text);
}

.ms-cra-uhr--rot {
	color: var(--color-error-text);
}

.ms-leise {
	color: var(--color-text-maxcontrast);
}

/* Langer Status („Frage an die hinweisgebende Person“) verdrängte sonst die Fallnummer aus der Zeile */
.ms-kurz {
	display: inline-block;
	max-width: 110px;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
	vertical-align: bottom;
}
</style>
