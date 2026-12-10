<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<form class="ms-entsperren" @submit.prevent="los">
		<h3>{{ t('meldestelle', 'Unlock your key') }}</h3>
		<p>{{ t('meldestelle', 'Reports in this channel are end-to-end encrypted. Enter the password of your report key (not your login password).') }}</p>
		<NcPasswordField v-model="passwort" :label="t('meldestelle', 'Key password')" autocomplete="current-password" />
		<NcNoteCard v-if="fehler" type="error" :text="fehler" />
		<NcButton type="submit" variant="primary" :disabled="passwort === '' || laeuft">
			{{ laeuft ? t('meldestelle', 'Unlocking …') : t('meldestelle', 'Unlock') }}
		</NcButton>
	</form>
</template>

<script setup lang="ts">
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import { ref } from 'vue'
import { fehlerText } from './api.ts'
import { entsperren } from './schluessel.ts'

// Kein Ereignis „fertig“: Eltern blenden diese Komponente per v-if aus, sobald `entsperrt` wahr ist, und Vue verwirft
// Ereignisse ausgehängter Komponenten. Eltern beobachten deshalb `entsperrt` aus schluessel.ts.
const passwort = ref('')
const fehler = ref('')
const laeuft = ref(false)

async function los() {
	laeuft.value = true
	fehler.value = ''
	try {
		if (await entsperren(passwort.value)) {
			passwort.value = ''
		} else {
			fehler.value = t('meldestelle', 'Wrong password, or you have not set up a key yet.')
		}
	} catch (e) {
		// z. B. gespeicherter öffentlicher Schlüssel passt nicht zum privaten (Abweichung)
		passwort.value = ''
		fehler.value = fehlerText(e)
	} finally {
		laeuft.value = false
	}
}
</script>

<style scoped>
.ms-entsperren {
	max-width: 480px;
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 16px 0;
}
</style>
