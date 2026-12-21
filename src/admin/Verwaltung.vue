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
					<h3>
						{{ kn.name }}
						<span v-if="kn.art === 'cra'" class="ms-art">{{ t('meldestelle', 'Vulnerabilities') }}</span>
						<span class="ms-leise">· {{ statusName(kn.status) }} · {{ profilName(kn.profil) }}</span>
					</h3>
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

					<details v-if="kn.art === 'cra'" class="ms-details">
						<summary>{{ t('meldestelle', 'Products, disclosure and security.txt') }}</summary>
						<KanalCra :kanal="kn" :cra="stand.cra" @gespeichert="laden" />
					</details>
					<details class="ms-details">
						<summary>{{ t('meldestelle', 'Settings of this channel') }}</summary>
						<KanalEinstellungen :kanal="kn"
							:profile="stand.profile"
							:sprachen="stand.sprachen"
							@gespeichert="laden" />
					</details>
				</div>

				<h3>{{ t('meldestelle', 'New channel') }}</h3>
				<div class="ms-neukanal">
					<NcSelect v-model="neuArt"
						:options="artOptionen"
						:input-label="t('meldestelle', 'Type of channel')"
						:clearable="false"
						label="label" />
					<NcTextField v-model="neuName"
						:label="t('meldestelle', 'Channel name (internal)')"
						:helper-text="t('meldestelle', 'Only your team sees this name.')" />
					<NcTextField v-if="neuArt.id === 'hinweis'"
						v-model="neuOrganisation"
						data-test="neu-organisation"
						:label="t('meldestelle', 'Organisation (shown to reporters)')"
						:placeholder="stand.instanzname"
						:helper-text="t('meldestelle', 'This name stands on the public reporting page.')"
						@update:model-value="organisationGeaendert = true" />
					<NcSelect v-if="neuArt.id === 'hinweis'"
						v-model="neuProfil"
						:options="profilOptionen"
						:input-label="t('meldestelle', 'Country profile')"
						:clearable="false"
						label="label" />
					<NcButton variant="primary" :disabled="neuName.trim() === ''" @click="kanalAnlegen">
						{{ t('meldestelle', 'Create channel') }}
					</NcButton>
				</div>
				<NcNoteCard v-if="neuArt.id === 'hinweis'" type="info" data-test="neu-vorschau">
					<template v-if="neuOrganisation.trim() !== ''">
						{{ t('meldestelle', 'Reporters will read: “…serious misconduct in {organisation}”.', { organisation: neuOrganisation.trim() }) }}
					</template>
					<template v-else>
						{{ t('meldestelle', 'No organisation entered. The public page then names this Nextcloud instance: “…serious misconduct in {organisation}”. Enter your organisation above to change that.', { organisation: stand.instanzname }) }}
					</template>
				</NcNoteCard>
				<p v-if="neuArt.id === 'cra'" class="ms-leise">
					{{ t('meldestelle', 'A vulnerability channel receives reports about security vulnerabilities in your products (Cyber Resilience Act). It is separate from whistleblowing reports: own address, own persons in charge, own keys.') }}
				</p>
			</template>
		</NcSettingsSection>

		<NcSettingsSection v-if="stand && (craKanaele > 0 || stand.cra.plus)"
			:name="t('meldestelle', 'Vulnerability module (CRA)')"
			:description="t('meldestelle', 'Deadline clock for actively exploited vulnerabilities and severe incidents under Art. 14 of Regulation (EU) 2024/2847.')">
			<NcNoteCard type="warning" :text="t('meldestelle', 'The app does not report anything to ENISA or a CSIRT. It prepares the fields; you submit them yourself on the single reporting platform and record the time in the case.')" />
			<p>
				{{ t('meldestelle', 'Deadline profile as of {stand} (version {version}): early warning {fw} h, notification {mel} h, final report {ab} days after a corrective measure is available.', {
					stand: datum(stand.cra.profil.stand), version: stand.cra.profil.version,
					fw: stand.cra.profil.schwachstelle.fruehwarnung_stunden, mel: stand.cra.profil.schwachstelle.meldung_stunden, ab: stand.cra.profil.schwachstelle.abschluss_tage }) }}
			</p>
			<p class="ms-leise">
				{{ stand.cra.profil.quelle === 'signiert'
					? t('meldestelle', 'Source: signed deadline profile from the licence server.')
					: t('meldestelle', 'Source: profile shipped with the app. Check it against the current law.') }}
			</p>
			<PlusHinweis funktion="cra" :text="t('meldestelle', 'More than one product, a maintained signed deadline profile and timestamp anchors come with the CRA add-on to Plus.')" />
			<NcCheckboxRadioSwitch v-if="stand.cra.plus"
				:model-value="stand.einstellungen.cra_server"
				type="switch"
				@update:model-value="(an: boolean) => einstellung('cra_server', an)">
				{{ t('meldestelle', 'Anchor deadline events at the licence server (timestamp anchors)') }}
			</NcCheckboxRadioSwitch>
			<p v-if="stand.cra.plus" class="ms-leise">
				{{ t('meldestelle', 'Off by default. Once a day, timestamp anchors send a single hash value over the deadline events of that day and your licence key to the licence server; no case content and no names. The server signs the time of receipt, so you can later prove when you recorded a deadline event. It does see on which days there were deadline events.') }}
			</p>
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

		<NcSettingsSection v-if="stand"
			:name="t('meldestelle', 'Proof of the processing log')"
			:description="t('meldestelle', 'Every night the app seals the processing log of the previous day with a hash chain. With Plus, each seal also gets a signed timestamp from Nexthosting. Only a hash value is sent, no content.')">
			<p v-if="stand.nachweis.tage.length">
				{{ t('meldestelle', 'Last sealed day: {tag}', { tag: stand.nachweis.tage[0].tag }) }}
				·
				{{ n('meldestelle', '%n of the last days has a timestamp', '%n of the last days have a timestamp', stand.nachweis.tage.filter(x => x.verankert).length) }}
			</p>
			<p v-else class="ms-leise">
				{{ t('meldestelle', 'No day sealed yet. The first seal follows tonight.') }}
			</p>
			<NcNoteCard v-if="stand.nachweis.anker && stand.einstellungen.nachweis_anker && stand.nachweis.fehler" type="warning" :text="t('meldestelle', 'The last timestamp could not be fetched. The app tries again automatically for up to seven days.')" />
			<NcCheckboxRadioSwitch v-if="stand.nachweis.anker"
				:model-value="stand.einstellungen.nachweis_anker"
				type="switch"
				@update:model-value="(an: boolean) => einstellung('nachweis_anker', an)">
				{{ t('meldestelle', 'Fetch signed timestamps from Nexthosting (sends the day, a running number and a hash value)') }}
			</NcCheckboxRadioSwitch>
			<PlusHinweis v-if="!stand.nachweis.anker" funktion="anker" :text="t('meldestelle', 'Signed timestamps for the daily seal come with Plus.')" />
			<div class="ms-zeile">
				<NcButton @click="nachweisPruefen">
					{{ t('meldestelle', 'Check now') }}
				</NcButton>
				<span v-if="nachweisErgebnis" aria-live="polite" :class="nachweisErgebnis.ok ? '' : 'ms-fehlertext'">{{ nachweisErgebnis.text }}</span>
			</div>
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
import { translatePlural as n, translate as t } from '@nextcloud/l10n'
import { confirmPassword } from '@nextcloud/password-confirmation'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, onMounted, reactive, ref, watch } from 'vue'
import KanalCra from './KanalCra.vue'
import KanalEinstellungen from './KanalEinstellungen.vue'
import { beiPlusWechsel } from '../lizenz/plusWechsel.ts'
import { profilName as profilAnzeigeName } from './profilTexte.ts'
import { fehlerText, holen, senden } from '../bearbeiter/api.ts'
import PlusHinweis from '../bearbeiter/PlusHinweis.vue'
import { gebietsschema, rolleText } from '../bearbeiter/texte.ts'
import type { AdminStand } from './typen.ts'

const stand = ref<AdminStand | null>(null)
const neuName = ref('')
const neuOrganisation = ref('')
const organisationGeaendert = ref(false)
const neuProfil = ref<{ id: string, label: string } | null>(null)
const artOptionen = [
	{ id: 'hinweis', label: t('meldestelle', 'Whistleblowing') },
	{ id: 'cra', label: t('meldestelle', 'Security vulnerabilities (CRA)') },
]
const neuArt = ref(artOptionen[0]!)
const loeschText = ref('')
const nutzerTreffer = ref<{ user_id: string, name: string }[]>([])
const neueRolle = reactive<Record<number, { nutzer: { user_id: string, name: string } | null, rolle: { id: string, label: string } }>>({})

const rollenOptionen = ['bearbeiter', 'vertretung', 'pruefer', 'ausweich'].map((r) => ({ id: r, label: rolleText(r) }))
const alleProfile = computed(() => (stand.value?.profile ?? []).map((p) => ({ id: String(p.land), label: profilAnzeigeName(String(p.land), String(p.name)) })))
const profilOptionen = computed(() => (stand.value?.profile ?? []).filter((p) => p.land !== 'cra').map((p) => ({ id: String(p.land), label: profilAnzeigeName(String(p.land), String(p.name)) })))
// Nur Hinweisgeber-Kanäle zählen gegen die Kanal-Grenze; CRA-Kanäle haben ihre eigene Grenze
const aktive = computed(() => stand.value?.kanaele.filter((k) => k.status !== 'archiv' && k.art !== 'cra').length ?? 0)
const craKanaele = computed(() => stand.value?.kanaele.filter((k) => k.art === 'cra').length ?? 0)

function profilName(land: string): string {
	return alleProfile.value.find((p) => p.id === land)?.label ?? land
}

function datum(stand: string): string {
	const d = /^\d{4}-\d{2}-\d{2}$/.test(stand) ? new Date(stand + 'T12:00:00') : null
	return d ? new Intl.DateTimeFormat(gebietsschema(), { dateStyle: 'medium' }).format(d) : stand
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

interface NachweisPruefung { tage: number, verankert: number, ohne_beleg: number, geloescht: string[], abweichung: string[], nicht_pruefbar: string[], hinweise: string[], kette_ok: boolean, belegt_bis: string | null }

const nachweisErgebnis = ref<{ ok: boolean, text: string } | null>(null)

async function nachweisPruefen() {
	try {
		const p = await senden<NachweisPruefung>('post', '/api/admin/nachweis')
		const ok = p.kette_ok && p.abweichung.length === 0
		let text = ok
			? n('meldestelle', 'In order: %n sealed day checked.', 'In order: %n sealed days checked.', p.tage)
			: (p.abweichung.length > 0
				? t('meldestelle', 'Deviation found on: {tage}', { tage: p.abweichung.join(', ') })
				: t('meldestelle', 'Deviation found: the chain was shortened or its record cannot be read.'))
		if (p.nicht_pruefbar.length > 0) {
			text += ' ' + t('meldestelle', 'Some timestamps use a key this version does not know. Update the app.')
		}
		if (ok && p.belegt_bis) {
			text += ' ' + n('meldestelle', '%n day has a valid timestamp, the last one {tag}.', '%n days have a valid timestamp, the last one {tag}.', p.verankert, { tag: p.belegt_bis })
		} else if (ok && p.tage > 0) {
			text += ' ' + t('meldestelle', 'Without timestamps the chain is only checked arithmetically.')
		}
		if (ok && p.belegt_bis && p.ohne_beleg > 0) {
			text += ' ' + n('meldestelle', '%n day has no timestamp (before Plus or while the server could not be reached).', '%n days have no timestamp (before Plus or while the server could not be reached).', p.ohne_beleg)
		}
		if (ok && p.geloescht.length > 0) {
			text += ' ' + n('meldestelle', 'On %n day, entries were deleted after the retention period.', 'On %n days, entries were deleted after the retention period.', p.geloescht.length)
		}
		nachweisErgebnis.value = { ok, text }
		await laden()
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

// Solange niemand das Feld anfasst, folgt die öffentliche Organisation dem Kanalnamen (der Admin sieht es in der Vorschau)
watch(neuName, (v) => {
	if (!organisationGeaendert.value) {
		neuOrganisation.value = v
	}
})

function kanalAnlegen() {
	aktion(async () => {
		await senden('post', '/api/admin/kanal', neuArt.value.id === 'cra'
			? { name: neuName.value.trim(), art: 'cra' }
			: { name: neuName.value.trim(), profil: neuProfil.value?.id ?? 'eu', art: 'hinweis', organisation: neuOrganisation.value.trim() })
		organisationGeaendert.value = false
		neuName.value = ''
		neuOrganisation.value = ''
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

.ms-fehlertext {
	color: var(--color-error-text);
}

.ms-zeile {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	align-items: flex-end;
	margin: 8px 0;
}

.ms-neukanal {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 12px;
	max-width: 520px;
	margin: 8px 0;
}

.ms-neukanal > :not(button) {
	width: 100%;
}

.ms-zeile > * {
	min-width: 200px;
}

.ms-leise {
	color: var(--color-text-maxcontrast);
}

.ms-art {
	display: inline-block;
	font-size: 0.8em;
	font-weight: normal;
	padding: 1px 8px;
	border-radius: var(--border-radius-pill);
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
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
	border-color: var(--color-element-success, var(--color-success)) !important;
}

.ms-check--warnung {
	border-color: var(--color-element-error, var(--color-error)) !important;
}

.ms-check--offen,
.ms-check--hinweis {
	border-color: var(--color-element-warning, var(--color-warning)) !important;
}
</style>
