<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ms-seite">
		<h2>{{ t('meldestelle', 'Keys') }}</h2>

		<section class="ms-block">
			<h3>{{ t('meldestelle', 'My report key') }}</h3>
			<p class="ms-leise">
				{{ t('meldestelle', 'Needed for end-to-end encrypted channels. The key password is separate from your login password and never leaves your browser.') }}
			</p>

			<template v-if="wiederherstellungscode">
				<NcNoteCard type="warning">
					<p><strong>{{ t('meldestelle', 'Your recovery code – write it down now and keep it safe. It is shown only once.') }}</strong></p>
					<p class="ms-code">
						{{ wiederherstellungscode }}
					</p>
				</NcNoteCard>
				<NcButton @click="wiederherstellungscode = ''">
					{{ t('meldestelle', 'I have stored the code') }}
				</NcButton>
			</template>

			<form v-else-if="!mein" class="ms-formular" @submit.prevent="anlegen">
				<NcPasswordField v-model="pw1" :label="t('meldestelle', 'New key password (at least 12 characters)')" autocomplete="new-password" />
				<NcPasswordField v-model="pw2" :label="t('meldestelle', 'Repeat key password')" autocomplete="new-password" />
				<NcButton type="submit" variant="primary" :disabled="pw1.length < 12 || pw1 !== pw2 || laeuft">
					{{ t('meldestelle', 'Create key') }}
				</NcButton>
			</form>

			<template v-else>
				<p v-if="entsperrt && eigenerPw">
					{{ t('meldestelle', 'Check value of your key: {wert}', { wert: eigenerPw }) }}
				</p>
				<p v-else class="ms-leise">
					{{ t('meldestelle', 'Unlock your key to see its check value.') }}
				</p>
				<template v-if="!entsperrt">
					<Entsperren />
					<details>
						<summary>{{ t('meldestelle', 'Forgot the key password?') }}</summary>
						<form class="ms-formular" @submit.prevent="wiederherstellen">
							<NcTextField v-model="code" :label="t('meldestelle', 'Recovery code')" />
							<NcPasswordField v-model="pw1" :label="t('meldestelle', 'New key password (at least 12 characters)')" autocomplete="new-password" />
							<NcButton type="submit" :disabled="code === '' || pw1.length < 12">
								{{ t('meldestelle', 'Recover') }}
							</NcButton>
						</form>
					</details>
				</template>
				<template v-else>
					<p>{{ t('meldestelle', 'Your key is unlocked in this browser tab until you lock it or reload the page.') }}</p>
					<NcButton @click="sperren">
						{{ t('meldestelle', 'Lock') }}
					</NcButton>
				</template>
			</template>
			<NcNoteCard v-if="fehler" type="error" :text="fehler" />
		</section>

		<section v-for="z in zwecke" :key="z.kanal.id + z.zweck" class="ms-block">
			<h3>{{ z.zweck === 'ausweich' ? t('meldestelle', '{kanal} – alternative contact', { kanal: z.kanal.name }) : z.kanal.name }}</h3>
			<template v-if="z.einrichten">
				<p>
					{{ t('meldestelle', 'This channel is end-to-end encrypted. The key of the alternative contact is created in your browser, so that nobody else – not even administrators – can read reports sent to the alternative contact.') }}
				</p>
				<NcButton variant="primary" :disabled="!entsperrt || laeuft" @click="ausweichEinrichten(z)">
					{{ t('meldestelle', 'Create key for the alternative contact') }}
				</NcButton>
				<p v-if="!entsperrt" class="ms-leise">
					{{ t('meldestelle', 'Create and unlock your key first.') }}
				</p>
			</template>
			<p v-else>
				{{ z.ort === 'bearbeiter' ? t('meldestelle', 'End-to-end encrypted: only case handlers can read stored reports. Reports without JavaScript and mailbox messages pass the server unencrypted for a moment.') : t('meldestelle', 'Server mode: reports are encrypted, the server holds the channel key.') }}
			</p>
			<p v-if="z.wartet" class="ms-leise">
				{{ t('meldestelle', 'Your access is waiting for approval by another case handler.') }}
			</p>

			<template v-if="z.ort === 'server'">
				<PlusHinweis funktion="e2e" :text="t('meldestelle', 'Switching to end-to-end encryption comes with Plus.')" />
				<NcButton v-if="hat('e2e')" :disabled="!entsperrt || laeuft" @click="wechseln(z)">
					{{ t('meldestelle', 'Switch to end-to-end encryption') }}
				</NcButton>
				<p v-if="hat('e2e') && !entsperrt" class="ms-leise">
					{{ t('meldestelle', 'Create and unlock your key first.') }}
				</p>
			</template>

			<template v-if="z.ort === 'bearbeiter' && z.verwalten && !z.einrichten">
				<NcNoteCard v-if="z.wechsel" type="warning" :text="t('meldestelle', 'A person was removed from this channel and may still know the channel key. Change the key so that they cannot read new reports.')" />
				<NcButton :variant="z.wechsel ? 'primary' : 'secondary'" :disabled="!entsperrt || laeuft" @click="wechseln(z)">
					{{ t('meldestelle', 'Change channel key') }}
				</NcButton>
			</template>

			<div v-if="pruefung && pruefung.schl === z.kanal.id + z.zweck"
				class="ms-pruefung"
				role="group"
				:aria-label="t('meldestelle', 'Check the recipients')">
				<NcNoteCard type="warning">
					<p><strong>{{ t('meldestelle', 'The new key will be sealed for these persons. Compare each check value with the person (e.g. by phone). If one does not match, cancel – someone may have changed keys on the server.') }}</strong></p>
					<p>{{ n('meldestelle', '%n person receives the key.', '%n persons receive the key.', pruefung.liste.length) }}</p>
					<ul class="ms-liste">
						<li v-for="e in pruefung.liste" :key="e.user_id">
							{{ e.user_id }} · <span class="ms-code">{{ e.pw }}</span>
							<span v-if="e.eigen" class="ms-leise">({{ t('meldestelle', 'you') }})</span>
							<strong v-else-if="e.geaendert" class="ms-warnung">{{ t('meldestelle', 'Changed since you last confirmed it!') }}</strong>
							<strong v-else-if="e.neu">{{ t('meldestelle', 'New – not yet confirmed in this browser') }}</strong>
						</li>
					</ul>
				</NcNoteCard>
				<div class="ms-zeile">
					<NcButton variant="primary" @click="pruefung.antwort(true)">
						{{ t('meldestelle', 'All check values match') }}
					</NcButton>
					<NcButton @click="pruefung.antwort(false)">
						{{ t('meldestelle', 'Cancel') }}
					</NcButton>
				</div>
			</div>

			<NcNoteCard v-if="notfallTeile && notfallTeile.schl === z.kanal.id + z.zweck" type="warning">
				<p><strong>{{ t('meldestelle', 'Emergency key – print both parts and give them to two different people (e.g. management and data protection officer). Shown only once.') }}</strong></p>
				<p>{{ t('meldestelle', 'Part A') }}: <span class="ms-code">{{ notfallTeile.a }}</span></p>
				<p>{{ t('meldestelle', 'Part B') }}: <span class="ms-code">{{ notfallTeile.b }}</span></p>
				<NcButton @click="notfallTeile = null">
					{{ t('meldestelle', 'Both parts are stored') }}
				</NcButton>
			</NcNoteCard>

			<template v-if="z.ort === 'bearbeiter' && z.wartende.length">
				<h4>{{ t('meldestelle', 'Waiting for approval') }}</h4>
				<p class="ms-leise">
					{{ t('meldestelle', 'Compare the check value with the person (e.g. by phone) before you approve.') }}
				</p>
				<ul class="ms-liste">
					<li v-for="w in z.wartende" :key="w.user_id">
						{{ w.user_id }} · {{ w.pw ?? t('meldestelle', 'no key yet') }}
						<NcButton v-if="w.pk && w.pw" :disabled="!entsperrt" @click="freischalten(z, w)">
							{{ t('meldestelle', 'Approve') }}
						</NcButton>
					</li>
				</ul>
			</template>

			<details v-if="z.ort === 'bearbeiter' && z.notfall">
				<summary>{{ t('meldestelle', 'Use the emergency key') }}</summary>
				<form class="ms-formular" @submit.prevent="notfall(z)">
					<p class="ms-leise">
						{{ t('meldestelle', 'If nobody can open the channel any more: enter both parts. Your key then gets access, and all administrators are informed.') }}
					</p>
					<NcTextField v-model="teilA" :label="t('meldestelle', 'Part A')" />
					<NcTextField v-model="teilB" :label="t('meldestelle', 'Part B')" />
					<NcButton type="submit" :disabled="!mein || !entsperrt || teilA === '' || teilB === ''">
						{{ t('meldestelle', 'Restore access') }}
					</NcButton>
				</form>
			</details>
		</section>
	</div>
</template>

<script setup lang="ts">
import type { Kanal } from './typen.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { confirmPassword } from '@nextcloud/password-confirmation'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { onMounted, ref, watch } from 'vue'
import Entsperren from './Entsperren.vue'
import PlusHinweis from './PlusHinweis.vue'
import * as k from '../krypto/krypto.ts'
import { usePlus } from '../lizenz/usePlus.ts'
import { fehlerText, holen, senden } from './api.ts'
import * as schl from './schluessel.ts'
import { rueckfrage } from './rueckfrage.ts'

const props = defineProps<{ kanaele: Kanal[] }>()
const emit = defineEmits<{ geaendert: [] }>()
const { hat } = usePlus()
const entsperrt = schl.entsperrt

/** Wartende Person; Prüfwert `pw` im Browser aus genau dem `pk` berechnet, an den beim Freischalten versiegelt wird. */
interface Wartend { user_id: string, pk: string | null, pw: string | null }

interface Zweck {
	kanal: Kanal
	zweck: 'kanal' | 'ausweich'
	ort: 'server' | 'bearbeiter'
	notfall: boolean
	wartet: boolean
	verwalten: boolean
	wartende: Wartend[]
	/** Ende-zu-Ende-Kanal ohne Schlüssel der Ausweichstelle: im Browser einrichten */
	einrichten: boolean
	/** Schlüsselwechsel empfohlen (jemand wurde entfernt, Prüfung 2 Nr. 39) */
	wechsel: boolean
}

const mein = ref<{ pk: string } | null>(null)
const eigenerPw = ref<string | null>(null)
const pw1 = ref('')
const pw2 = ref('')
const code = ref('')
const teilA = ref('')
const teilB = ref('')
const laeuft = ref(false)
const fehler = ref('')
const wiederherstellungscode = ref('')
const notfallTeile = ref<{ schl: string, a: string, b: string } | null>(null)
const zwecke = ref<Zweck[]>([])
/** Offene Prüfliste vor dem Versiegeln (Prüfung 2 Nr. 11) */
const pruefung = ref<{ schl: string, liste: schl.GeprueftEmpfaenger[], antwort: (ja: boolean) => void } | null>(null)

async function geladen() {
	mein.value = await schl.meiner()
	eigenerPw.value = await schl.eigenerPruefwert()
	const aus: Zweck[] = []
	for (const kn of props.kanaele) {
		for (const zweck of ['kanal', 'ausweich'] as const) {
			const rollen = kn.rollen.filter((r) => (zweck === 'ausweich') === (r.rolle === 'ausweich'))
			if (!rollen.length) {
				continue
			}
			if (zweck === 'ausweich' && !kn.pk_aw) {
				// Ende-zu-Ende-Kanal: die erste Ausweichstelle erzeugt den Schlüssel selbst (nie auf dem Server)
				if (kn.ort === 'bearbeiter') {
					aus.push({ kanal: kn, zweck, ort: 'bearbeiter', notfall: false, wartet: false, verwalten: false, wartende: [], einrichten: true, wechsel: false })
				}
				continue
			}
			const ort = (zweck === 'ausweich' ? kn.ort_aw : kn.ort) ?? 'server'
			const verwalten = rollen.some((r) => ['bearbeiter', 'ausweich'].includes(r.rolle) && r.status === 'aktiv')
			let wartende: Wartend[] = []
			if (ort === 'bearbeiter' && verwalten) {
				try {
					const roh = await holen<{ user_id: string, pk: string | null }[]>(`/api/kanal/${kn.id}/wartende`, { zweck })
					for (const w of roh) {
						wartende.push({ user_id: w.user_id, pk: w.pk, pw: await schl.pruefwertVon(w.pk) })
					}
				} catch {
					wartende = []
				}
			}
			aus.push({ kanal: kn, zweck, ort, notfall: zweck === 'ausweich' ? kn.notfall_aw : kn.notfall, wartet: rollen.every((r) => r.status === 'wartet'), verwalten, wartende, einrichten: false, wechsel: (zweck === 'ausweich' ? kn.wechsel_aw : kn.wechsel) === true })
		}
	}
	zwecke.value = aus
}

async function versuch(fn: () => Promise<void>) {
	laeuft.value = true
	fehler.value = ''
	try {
		await fn()
	} catch (e) {
		fehler.value = fehlerText(e)
		showError(fehler.value)
	} finally {
		laeuft.value = false
	}
}

function anlegen() {
	versuch(async () => {
		wiederherstellungscode.value = await schl.anlegen(pw1.value)
		pw1.value = ''
		pw2.value = ''
		await geladen()
	})
}

function wiederherstellen() {
	versuch(async () => {
		if (!await schl.wiederherstellen(code.value, pw1.value)) {
			fehler.value = t('meldestelle', 'The recovery code is not correct.')
			return
		}
		code.value = ''
		pw1.value = ''
		await geladen()
	})
}

function sperren() {
	schl.sperren()
}

/** Beweis, dass man den (alten) Kanalschlüssel besitzt: Server-Hülle öffnen. */
async function beweis(kanalId: number, zweck: string, sk: Uint8Array) {
	const s = await k.sodium()
	const b = await senden<{ huelle: string, marke: string, ablauf: number }>('post', `/api/kanal/${kanalId}/beweis`, { zweck })
	return { wert: k.b64(s, k.oeffnen(s, b.huelle, sk)), marke: b.marke, ablauf: b.ablauf }
}

/** Prüfliste zeigen und auf die Antwort warten (Knöpfe „stimmen“ / „Abbrechen“). */
function pruefenLassen(z: Zweck, liste: schl.GeprueftEmpfaenger[]): Promise<boolean> {
	return new Promise((resolve) => {
		pruefung.value = {
			schl: z.kanal.id + z.zweck,
			liste,
			antwort: (ja) => {
				pruefung.value = null
				resolve(ja)
			},
		}
	})
}

/**
 * Umstellung auf Ende-zu-Ende oder Schlüsselwechsel im Ende-zu-Ende-Kanal: neues Schlüsselpaar im Browser, Hüllen für
 * alle Empfänger – erst nachdem die Person deren Prüfwerte (hier berechnet) bestätigt hat (Prüfung 2 Nr. 11).
 */
async function wechseln(z: Zweck) {
	const umstellung = z.ort === 'server'
	const frage = umstellung
		? t('meldestelle', 'After the switch, only case handlers with an approved key can read reports of this channel. Nobody – not even administrators – can recover them without a key or the emergency key. Continue?')
		: t('meldestelle', 'A new channel key and a new emergency key are created. Persons removed from the channel can no longer read new reports. The old emergency key parts stop working. Continue?')
	if (!(await rueckfrage(frage, umstellung ? t('meldestelle', 'Switch') : t('meldestelle', 'Change key')))) {
		return
	}
	versuch(async () => {
		const s = await k.sodium()
		const alt = await schl.kanalSk(z.kanal.id, z.zweck)
		const roh = await holen<{ user_id: string, pk: string }[]>(`/api/kanal/${z.kanal.id}/empfaenger`, { zweck: z.zweck })
		const empfaenger = await schl.empfaengerPruefen(roh, true, (liste) => pruefenLassen(z, liste))
		if (empfaenger === null) {
			return
		}
		const neu = k.schluesselpaar(s)
		const nutzerHuellen: Record<string, string> = {}
		for (const e of empfaenger) {
			nutzerHuellen[e.user_id] = k.versiegeln(s, neu.sk, e.pk)
		}
		const fallHuellen: Record<string, string> = {}
		for (const h of await holen<{ id: number, huelle: string }[]>(`/api/kanal/${z.kanal.id}/fall-huellen`, { zweck: z.zweck })) {
			fallHuellen[String(h.id)] = k.versiegeln(s, k.oeffnen(s, h.huelle, alt), neu.pk)
		}
		const nf = k.schluesselpaar(s)
		const teile = k.notfallTeilen(s, nf.sk)
		await confirmPassword()
		await senden('post', `/api/kanal/${z.kanal.id}/neuer-schluessel`, {
			zweck: z.zweck,
			beweis: await beweis(z.kanal.id, z.zweck, alt),
			pk: k.b64(s, neu.pk),
			nutzer_huellen: nutzerHuellen,
			fall_huellen: fallHuellen,
			notfall_pk: k.b64(s, nf.pk),
			notfall_huelle: k.versiegeln(s, neu.sk, nf.pk),
		})
		notfallTeile.value = { schl: z.kanal.id + z.zweck, ...teile }
		showSuccess(umstellung ? t('meldestelle', 'The channel is now end-to-end encrypted.') : t('meldestelle', 'The channel key has been changed.'))
		emit('geaendert')
	})
}

function freischalten(z: Zweck, w: Wartend) {
	// versiegelt wird an genau den pk, aus dem der angezeigte Prüfwert berechnet wurde
	const pk = w.pk
	if (pk === null || w.pw === null) {
		return
	}
	versuch(async () => {
		const s = await k.sodium()
		const sk = await schl.kanalSk(z.kanal.id, z.zweck)
		await senden('post', `/api/kanal/${z.kanal.id}/freischalten`, { zweck: z.zweck, ziel: w.user_id, huelle: k.versiegeln(s, sk, k.unb64(s, pk)) })
		showSuccess(t('meldestelle', 'Access approved'))
		await geladen()
	})
}

function ausweichEinrichten(z: Zweck) {
	versuch(async () => {
		await confirmPassword()
		const teile = await schl.ausweichEinrichten(z.kanal.id)
		notfallTeile.value = { schl: z.kanal.id + z.zweck, ...teile }
		showSuccess(t('meldestelle', 'The key of the alternative contact has been created.'))
		emit('geaendert')
	})
}

function notfall(z: Zweck) {
	versuch(async () => {
		const s = await k.sodium()
		const r = await holen<{ huelle: string | null }>(`/api/kanal/${z.kanal.id}/notfall`, { zweck: z.zweck })
		if (!r.huelle) {
			throw new Error('keine_huelle')
		}
		const sk = k.oeffnen(s, r.huelle, k.notfallZusammen(teilA.value, teilB.value))
		// eigener öffentlicher Schlüssel aus dem entsperrten privaten (nicht der Wert des Servers)
		const eigen = await schl.eigenerPk()
		await senden('post', `/api/kanal/${z.kanal.id}/notfall`, {
			zweck: z.zweck,
			beweis: await beweis(z.kanal.id, z.zweck, sk),
			huelle: k.versiegeln(s, sk, eigen),
		})
		teilA.value = ''
		teilB.value = ''
		showSuccess(t('meldestelle', 'Access restored. All administrators have been informed.'))
		emit('geaendert')
	})
}

onMounted(() => { geladen() })
// nach Umstellung oder Einrichtung lädt App.vue die Kanäle neu
watch(() => props.kanaele, () => { geladen() })
// Entsperren verschwindet per v-if, sobald entsperrt ist – sein „fertig“ kann dabei verloren gehen; darum hier direkt
watch(entsperrt, () => { geladen() })
</script>

<style scoped>
.ms-seite {
	padding: 8px 24px 48px;
	max-width: 760px;
}

.ms-block {
	border-top: 1px solid var(--color-border);
	padding-top: 8px;
	margin-top: 16px;
}

.ms-formular {
	display: flex;
	flex-direction: column;
	gap: 12px;
	max-width: 480px;
	margin: 8px 0;
}

.ms-leise {
	color: var(--color-text-maxcontrast);
}

.ms-code {
	font-family: var(--font-face-monospace, monospace);
	font-size: 1.1em;
	overflow-wrap: anywhere;
}

.ms-warnung {
	color: var(--color-error-text, var(--color-error));
}
</style>
