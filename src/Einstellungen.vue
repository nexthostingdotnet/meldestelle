<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="meldestelle-einstellungen">
		<!-- Plus-Abschnitt aus dem Lizenzpaket (src/lizenz, Kopie – nicht hier ändern). -->
		<PlusSeite />
		<Verwaltung />
	</div>
</template>

<script setup lang="ts">
import Verwaltung from './admin/Verwaltung.vue'
import PlusSeite from './lizenz/PlusSeite.vue'
</script>
