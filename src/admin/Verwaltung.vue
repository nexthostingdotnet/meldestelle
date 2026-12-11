<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<NcSettingsSection :name="t('meldestelle', 'Reporting channels')"
			:description="t('meldestelle', 'Each channel has its own public address, its own persons in charge and its own country profile for deadlines and deletion.')">
			<NcLoadingIcon v-if="!stand" :size="32" />
			<template v-else>
				<p class="ms-leise">
					{{ stand.grenze === 0
						? t('meldestelle', 'Active channels: {anzahl} (no limit)', { anzahl: aktive })
						: t('meldestelle', 'Active channels: {anzahl} of {grenze}', { anzahl: aktive, grenze: stand.grenze }) }}
				</p>
				<PlusHinweis funktion="kanaele" :text="t('meldestelle', 'More than one channel (e.g. per subsidiary) comes with Plus.')" />

				<div v-for="kn in stand.kanaele" :key="kn.id" class="ms-kanal">
					<h3>{{ kn.name }} <span class="ms-leise">· {{ statusName(kn.status) }} · {{ profilName(kn.profil) }}</span></h3>
					<p><a :href="kn.adresse" target="_blank" rel="noopener noreferrer">{{ kn.adresse }}</a></p>
					<p class="ms-leise">
						{{ t('meldestelle', 'Open: {offen} · closed: {zu}', { offen: kn.zaehler.offen, zu: kn.zaehler.abgeschlossen }) }} ·
						{{ kn.ort === 'bearbeiter' ? t('meldestelle', 'end-to-end encrypted') : t('meldestelle', 'server mode') }} ·
						{{ t('meldestelle', 'check value {wert}', { wert: kn.pruefwert }) }}
					</p>

					<NcNoteCard v-if="kn.wechsel" type="warning" :text="t('meldestelle', 'A person was removed from this end-to-end encrypted channel. A case handler should change the channel key under “Keys”, so that the removed person cannot read new reports.')" />
					<h4>{{ t('meldestelle', 'Persons in charge') }}</h4>
					<ul class="ms-liste">
						<li v-for="r in kn.rollen" :key="r.id">
							{{ r.name }} – {{ rolleText(r.rolle) }}
							<span v-if="r.status === 'wartet'" class="ms-leise">({{ t('meldestelle', 'waiting for key approval') }})</span>
							<span v-if="r.von || r.bis" class="ms-leise">({{ r.von ?? '…' }} – {{ r.bis ?? '…' }})</span>
							<NcButton variant="tertiary" @click="rolleEntfernen(kn.id, r.id)">
								{{ t('meldestelle', 'Remove') }}
							</NcButton>
						</li>
						<li v-if="!kn.rollen.length" class="ms-leise">
							{{ t('meldestelle', 'Nobody yet – add at least one case handler.') }}
						</li>
					</ul>
					<div class="ms-zeile">
						<NcSelect v-model="neueRolle[kn.id]!.nutzer"
							:options="nutzerTreffer"
							:input-label="t('meldestelle', 'Account')"
							label="name"
							:filterable="false"
							@search="nutzerSuchen" />
						<NcSelect v-model="neueRolle[kn.id]!.rolle"
							:options="rollenOptionen"
							:input-label="t('meldestelle', 'Role')"
							:clearable="false"
							label="label" />
						<NcButton :disabled="!neueRolle[kn.id]!.nutzer" @click="rolleHinzu(kn.id)">
							{{ t('meldestelle', 'Add') }}
						</NcButton>
					</div>
					<PlusHinweis funktion="rollen" :text="t('meldestelle', 'Deputies, auditors, the alternative contact and a second case handler come with Plus.')" />

					<details class="ms-details">
						<summary>{{ t('meldestelle', 'Settings of this channel') }}</summary>
						<KanalEinstellungen :kanal="kn"
							:profile="stand.profile"
							:sprachen="stand.sprachen"
							@gespeichert="laden" />
					</details>
				</div>

				<h3>{{ t('meldestelle', 'New channel') }}</h3>
				<div class="ms-zeile">
					<NcTextField v-model="neuName" :label="t('meldestelle', 'Name (e.g. company name)')" />
					<NcSelect v-model="neuProfil"
						:options="profilOptionen"
						:input-label="t('meldestelle', 'Country profile')"
						:clearable="false"
						label="label" />
					<NcButton variant="primary" :disabled="neuName.trim() === ''" @click="kanalAnlegen">
						{{ t('meldestelle', 'Create channel') }}
					</NcButton>
				</div>
			</template>
		</NcSettingsSection>

		<NcSettingsSection v-if="stand"
			:name="t('meldestelle', 'Anonymity check')"
			:description="t('meldestelle', 'Nextcloud and your web server can store data that reveals reporters. Check these points and confirm what you have verified.')">
			<ul class="ms-check">
				<li v-for="c in stand.check" :key="c.punkt" :class="'ms-check--' + c.stufe">
					<strong>{{ checkTitel(c.punkt) }}</strong>
					<span class="ms-leise"> – {{ checkText(c.punkt) }}<template v-if="c.wert"> ({{ c.wert }})</template></span>
					<NcCheckboxRadioSwitch v-if="'bestaetigt' in c" :model-value="!!c.bestaetigt" @update:model-value="(an: boolean) => bestaetigen(c.punkt, an)">
						{{ t('meldestelle', 'Checked') }}
					</NcCheckboxRadioSwitch>
				</li>
			</ul>
		</NcSettingsSection>

		<NcSettingsSection v-if="stand" :name="t('meldestelle', 'General')">
			<NcCheckboxRadioSwitch :model-value="stand.einstellungen.menue_link" type="switch" @update:model-value="(an: boolean) => einstellung('menue_link', an)">
				{{ t('meldestelle', 'Show “Report a concern” in the app menu for all users') }}
			</NcCheckboxRadioSwitch>
			<!-- Prüfung 6 Nr. 132: Wer über den Menü-Link kommt, ist angemeldet und damit nicht anonym -->
			<NcNoteCard :type="stand.einstellungen.menue_link ? 'warning' : 'info'" :text="t('meldestelle', 'Users who open the reporting page while signed in to Nextcloud are not anonymous: Nextcloud records when their account is active. The reporting page warns them and recommends a private browser window or signing out first.')" />
			<NcCheckboxRadioSwitch :model-value="stand.einstellungen.ip_schutz" type="switch" @update:model-value="(an: boolean) => einstellung('ip_schutz', an)">
				{{ t('meldestelle', 'Extra protection against mass login attempts on the mailbox (uses Nextcloud rate limiting with IP addresses for 15 minutes; shown to reporters)') }}
			</NcCheckboxRadioSwitch>

			<h3>{{ t('meldestelle', 'Delete all data') }}</h3>
			<p class="ms-leise">
				{{ t('meldestelle', 'Deletes all channels, reports, attachments and logs of this app. This cannot be undone.') }}
			</p>
			<!-- Prüfung 6 Nr. 125: Deaktivieren und Deinstallieren lassen alle Daten stehen -->
			<p class="ms-leise">
				{{ t('meldestelle', 'Disabling or removing the app keeps all data. To delete it, use this button or the command {befehl}.', { befehl: 'occ meldestelle:daten-loeschen --ja-alles-loeschen' }) }}
			</p>
			<div class="ms-zeile">
				<NcTextField v-model="loeschText" :label="t('meldestelle', 'Type ALLES LOESCHEN to confirm')" />
				<NcButton variant="error" :disabled="loeschText !== 'ALLES LOESCHEN'" @click="allesLoeschen">
					{{ t('meldestelle', 'Delete all data') }}
				</NcButton>
			</div>
		</NcSettingsSection>
	</div>
</template>

<script setup lang="ts">
import { showError, showSuccess } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { confirmPassword } from '@nextcloud/password-confirmation'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, onMounted, reactive, ref } from 'vue'
import KanalEinstellungen from './KanalEinstellungen.vue'
import { beiPlusWechsel } from './plusWechsel.ts'
import { profilName as profilAnzeigeName } from './profilTexte.ts'
import { fehlerText, holen, senden } from '../bearbeiter/api.ts'
import PlusHinweis from '../bearbeiter/PlusHinweis.vue'
import { rolleText } from '../bearbeiter/texte.ts'
import type { AdminStand } from './typen.ts'

const stand = ref<AdminStand | null>(null)
const neuName = ref('')
const neuProfil = ref<{ id: string, label: string } | null>(null)
const loeschText = ref('')
const nutzerTreffer = ref<{ user_id: string, name: string }[]>([])
const neueRolle = reactive<Record<number, { nutzer: { user_id: string, name: string } | null, rolle: { id: string, label: string } }>>({})

const rollenOptionen = ['bearbeiter', 'vertretung', 'pruefer', 'ausweich'].map((r) => ({ id: r, label: rolleText(r) }))
const profilOptionen = computed(() => (stand.value?.profile ?? []).map((p) => ({ id: String(p.land), label: profilAnzeigeName(String(p.land), String(p.name)) })))
const aktive = computed(() => stand.value?.kanaele.filter((k) => k.status !== 'archiv').length ?? 0)

function profilName(land: string): string {
	return profilOptionen.value.find((p) => p.id === land)?.label ?? land
}

function statusName(s: string): string {
	return ({ aktiv: t('meldestelle', 'active'), pause: t('meldestelle', 'paused'), archiv: t('meldestelle', 'archived') } as Record<string, string>)[s] ?? s
}

function checkTitel(p: string): string {
	return ({
		loglevel: t('meldestelle', 'Log level'),
		log_condition: t('meldestelle', 'Conditional logging'),
		apps: t('meldestelle', 'Apps that record access'),
		ip_schutz: t('meldestelle', 'Extra login protection'),
		pdf_ohne_js: t('meldestelle', 'PDF without JavaScript'),
		angemeldet: t('meldestelle', 'Reporters signed in to Nextcloud'),
		webserver_log: t('meldestelle', 'Web server access log'),
		proxy: t('meldestelle', 'Proxy and load balancer'),
		php_upload: t('meldestelle', 'PHP upload directory'),
		sicherungen: t('meldestelle', 'Backups'),
		internet: t('meldestelle', 'Reachable from the internet'),
	} as Record<string, string>)[p] ?? p
}

function checkText(p: string): string {
	return ({
		loglevel: t('meldestelle', 'Debug logging can record request details. At level 0 the mailer also logs the recipient of every mail, including the email address a reporter gave for message notices. Use level 2 or higher.'),
		log_condition: t('meldestelle', 'Conditional logging may log requests of single users or addresses.'),
		apps: t('meldestelle', 'These apps can record IP addresses or activity.'),
		ip_schutz: t('meldestelle', 'Switched on: IP addresses are kept for 15 minutes by Nextcloud.'),
		pdf_ohne_js: t('meldestelle', 'Reporters without JavaScript upload PDFs uncleaned. With JavaScript the browser cleans them.'),
		angemeldet: t('meldestelle', 'Employees who report while signed in to Nextcloud in the same browser are not anonymous: Nextcloud records when their account is active, and whoever can read the database can compare that with the time of a report. The reporting page warns signed-in users. Tell employees to use a private browser window or a private device. The menu link “Report a concern” (General) leads signed-in users straight to the form.'),
		webserver_log: t('meldestelle', 'Switch off IP logging for /apps/meldestelle/m/ or anonymise it. Times in the app are rounded to the full hour, but case and attachment numbers count up in order – together with a log that keeps the order of requests, they can still point to a request.'),
		proxy: t('meldestelle', 'Reverse proxies and CDNs often log IP addresses.'),
		php_upload: t('meldestelle', 'Uploaded files pass the PHP temp directory; it should be on encrypted storage.'),
		sicherungen: t('meldestelle', 'Backups keep deleted reports – define how long.'),
		internet: t('meldestelle', 'Reporters must be able to reach the channel from outside your network.'),
	} as Record<string, string>)[p] ?? ''
}

async function laden() {
	try {
		stand.value = await holen<AdminStand>('/api/admin')
		for (const kn of stand.value.kanaele) {
			neueRolle[kn.id] ??= { nutzer: null, rolle: rollenOptionen[0]! }
		}
		neuProfil.value ??= profilOptionen.value[0] ?? null
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function aktion(fn: () => Promise<unknown>, erfolg: string) {
	try {
		await fn()
		showSuccess(erfolg)
		await laden()
	} catch (e) {
		showError(fehlerText(e))
	}
}

let suchUhr: ReturnType<typeof setTimeout> | undefined
function nutzerSuchen(suche: string) {
	clearTimeout(suchUhr)
	suchUhr = setTimeout(async () => {
		nutzerTreffer.value = suche.length < 1 ? [] : await holen('/api/admin/nutzer', { suche })
	}, 250)
}

function kanalAnlegen() {
	aktion(async () => {
		await senden('post', '/api/admin/kanal', { name: neuName.value.trim(), profil: neuProfil.value?.id ?? 'eu' })
		neuName.value = ''
	}, t('meldestelle', 'Channel created'))
}

function rolleHinzu(kanal: number) {
	const r = neueRolle[kanal]
	if (!r?.nutzer) {
		return
	}
	aktion(async () => {
		await confirmPassword()
		await senden('post', `/api/admin/kanal/${kanal}/rolle`, { user_id: r.nutzer!.user_id, rolle: r.rolle.id })
		r.nutzer = null
	}, t('meldestelle', 'Role added'))
}

function rolleEntfernen(kanal: number, rolle: number) {
	aktion(() => senden('delete', `/api/admin/kanal/${kanal}/rolle/${rolle}`), t('meldestelle', 'Role removed'))
}

function bestaetigen(punkt: string, an: boolean) {
	aktion(() => senden('post', '/api/admin/check', { punkt, an }), t('meldestelle', 'Saved'))
}

function einstellung(name: string, an: boolean) {
	aktion(async () => {
		await confirmPassword()
		await senden('post', '/api/admin/einstellungen', { [name]: an })
	}, t('meldestelle', 'Saved'))
}

function allesLoeschen() {
	aktion(async () => {
		await confirmPassword()
		await senden('post', '/api/admin/daten-loeschen', { bestaetigung: loeschText.value })
		loeschText.value = ''
	}, t('meldestelle', 'All data deleted'))
}

onMounted(() => { laden() })
// Plan gewechselt oder Test gestartet: Kanalgrenze neu laden (Gesamtprüfung)
beiPlusWechsel(() => { laden() })
</script>

<style scoped>
.ms-kanal {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	padding: 8px 16px;
	margin: 12px 0;
	/* lange Kanaladressen auf schmalen Bildschirmen umbrechen */
	overflow-wrap: anywhere;
}

.ms-zeile {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	align-items: flex-end;
	margin: 8px 0;
}

.ms-zeile > * {
	min-width: 200px;
}

.ms-leise {
	color: var(--color-text-maxcontrast);
}

.ms-details summary {
	cursor: pointer;
	font-weight: bold;
	padding: 8px 0;
}

.ms-check {
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.ms-check li {
	border-inline-start: 4px solid var(--color-border-dark);
	padding-inline-start: 8px;
}

.ms-check--ok {
	border-color: var(--color-success) !important;
}

.ms-check--warnung {
	border-color: var(--color-error) !important;
}

.ms-check--offen,
.ms-check--hinweis {
	border-color: var(--color-warning) !important;
}
</style>
