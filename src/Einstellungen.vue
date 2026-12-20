<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="meldestelle-einstellungen">
		<!-- Erst die fachliche Einrichtung, Plus danach. Kurzstatus mit Link zum Plus-Abschnitt (#plus) steht oben. -->
		<PlusKurzstatus />
		<Verwaltung />
		<!-- Plus-Abschnitt aus dem Lizenzpaket (src/lizenz, Kopie – nicht hier ändern). -->
		<PlusSeite />
	</div>
</template>

<script setup lang="ts">
import Verwaltung from './admin/Verwaltung.vue'
import PlusKurzstatus from './lizenz/PlusKurzstatus.vue'
import PlusSeite from './lizenz/PlusSeite.vue'
</script>
