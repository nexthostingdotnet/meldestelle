<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<p v-if="!hat(funktion)" class="ms-plus">
		<span class="ms-plus__marke">Plus</span>
		<span>{{ text }}</span>
		<PlusTestZeile />
	</p>
</template>

<script setup lang="ts">
import PlusTestZeile from '../lizenz/PlusTestZeile.vue'
import { usePlus } from '../lizenz/usePlus.ts'

defineProps<{ funktion: string, text: string }>()
const { hat } = usePlus()
</script>

<style scoped>
.ms-plus {
	display: flex;
	gap: 8px;
	align-items: baseline;
	color: var(--color-text-maxcontrast);
	margin: 4px 0;
}

.ms-plus__marke {
	flex: none;
	padding: 0 6px;
	border-radius: var(--border-radius-pill);
	border: 1px solid var(--color-primary-element);
	color: var(--color-primary-element);
	font-size: 0.8em;
	font-weight: bold;
}
</style>
