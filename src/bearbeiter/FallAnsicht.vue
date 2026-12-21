<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ms-fall">
		<NcLoadingIcon v-if="laden" :size="32" />
		<NcNoteCard v-else-if="fehler"
			class="ms-fall__fehler"
			type="error"
			:text="fehler" />
		<Entsperren v-else-if="mussEntsperren" />
		<template v-else-if="fall">
			<header class="ms-fall__kopf">
				<div>
					<h2>{{ fall.nummer }} <span class="ms-status" :class="'ms-status--' + fall.status">{{ statusText(fall.status) }}</span></h2>
					<p class="ms-leise">
						{{ kanalName }} · {{ t('meldestelle', 'Received {datum}', { datum: datum(fall.eingang) }) }}
						<template v-if="fall.ausweich">
							· {{ t('meldestelle', 'Alternative contact') }}
						</template>
						<template v-if="fall.quelle.startsWith('hand:')">
							· {{ t('meldestelle', 'Recorded manually') }}
						</template>
						<template v-if="kopf?.kategorie">
							· {{ kategorieText(kopf.kategorie) }}
						</template>
					</p>
				</div>
				<div class="ms-fall__knoepfe">
					<NcButton variant="secondary" @click="exportieren">
						{{ t('meldestelle', 'Export') }}
					</NcButton>
					<NcButton v-if="darf('loeschen')" variant="error" @click="loeschen">
						{{ t('meldestelle', 'Delete case') }}
					</NcButton>
				</div>
			</header>

			<NcNoteCard v-if="meldungText" :type="meldungArt" :text="meldungText" />

			<!-- Ein einziger Plus-Hinweis je Fall (statt eines Testangebots an jeder gesperrten Stelle) -->
			<PlusHinweis v-if="plusFehlt"
				id="ms-plus-hinweis"
				:funktion="plusFehlt"
				:text="t('meldestelle', 'Plus adds replies to the reporter, deadline reminders, extended deadlines, deletion holds and sharing single cases.')" />

			<section class="ms-fristen" :aria-label="t('meldestelle', 'Deadlines')">
				<div v-if="fall.ampel && fall.ampel.ampel !== 'aus'" class="ms-ampel" :class="'ms-ampel--' + fall.ampel.ampel">
					<template v-if="fall.ampel.art">
						{{ fristText(fall.ampel.art) }}: {{ datum(fall.ampel.faellig) }}
						({{ (fall.ampel.tage ?? 0) < 0 ? t('meldestelle', 'overdue') : n('meldestelle', '%n day left', '%n days left', fall.ampel.tage ?? 0) }})
					</template>
					<template v-else>
						{{ t('meldestelle', 'All deadlines met') }}
					</template>
				</div>
				<dl class="ms-daten">
					<dt>{{ t('meldestelle', 'Confirm receipt by') }}</dt>
					<dd>
						{{ datum(fall.bestaetigung_faellig) }}
						<span v-if="fall.bestaetigt">✓ {{ datum(fall.bestaetigt) }}</span>
						<NcButton v-else-if="darf('bearbeiten')" variant="tertiary" @click="datumSetzen('bestaetigt')">
							{{ t('meldestelle', 'Confirmed today') }}
						</NcButton>
					</dd>
					<dt>{{ t('meldestelle', 'Feedback by') }}</dt>
					<dd>
						{{ datum(fall.verlaengert_bis ?? fall.rueckm_faellig) }}
						<span v-if="fall.rueckm_tag">✓ {{ datum(fall.rueckm_tag) }}</span>
						<NcButton v-else-if="darf('bearbeiten')" variant="tertiary" @click="datumSetzen('rueckmeldung')">
							{{ t('meldestelle', 'Feedback given today') }}
						</NcButton>
					</dd>
					<template v-if="fall.gespraech_faellig">
						<dt>{{ t('meldestelle', 'Meeting by') }}</dt>
						<dd>{{ datum(fall.gespraech_faellig) }}</dd>
					</template>
					<dt>{{ t('meldestelle', 'Deletion') }}</dt>
					<dd>
						<template v-if="fall.loesch_sperre_bis">
							{{ t('meldestelle', 'On hold until {datum}', { datum: datum(fall.loesch_sperre_bis) }) }}
						</template>
						<template v-else-if="fall.loeschen_ab">
							{{ t('meldestelle', 'From {datum}', { datum: datum(fall.loeschen_ab) }) }}
						</template>
						<template v-else>
							{{ hat('loeschung') ? t('meldestelle', 'Not yet set') : t('meldestelle', 'Manual (automatic deletion comes with Plus)') }}
						</template>
					</dd>
				</dl>
			</section>

			<CraTriage v-if="fall.cra"
				:fall="fall"
				:kanal="kanal"
				:fall-schl="fallSchl"
				:meldung="craMeldung"
				@geaendert="craGeaendert" />

			<section v-if="darf('bearbeiten')" class="ms-block">
				<h3>{{ t('meldestelle', 'Status') }}</h3>
				<div class="ms-zeile">
					<NcSelect v-model="neuerStatus"
						:options="statusOptionen"
						:input-label="t('meldestelle', 'Status')"
						:clearable="false"
						label="label" />
					<NcSelect v-if="neuerStatus?.id === 'abgeschlossen'"
						v-model="ergebnis"
						:options="ergebnisOptionen"
						:input-label="t('meldestelle', 'Result (for the anonymous annual statistics)')"
						label="label" />
					<!-- Prüfung 6 Nr. 130: setzt die kurze Löschfrist, darum nur mit dem Recht zu löschen (und Passwort) -->
					<NcCheckboxRadioSwitch v-if="neuerStatus?.id === 'abgeschlossen' && fall.status !== 'abgeschlossen' && darf('loeschen')" v-model="ausserhalb">
						{{ t('meldestelle', 'Report was outside the scope of the law') }}
					</NcCheckboxRadioSwitch>
					<p v-if="ausserhalb && neuerStatus?.id === 'abgeschlossen'" class="ms-leise">
						{{ t('meldestelle', 'The case is then deleted after the short period of the country profile (in some countries right away). All persons in charge are notified.') }}
					</p>
					<NcButton :disabled="neuerStatus?.id === fall.status" @click="statusSetzen">
						{{ t('meldestelle', 'Save status') }}
					</NcButton>
				</div>
				<div class="ms-zeile">
					<NcSelect v-model="zustaendig"
						:options="personen"
						:input-label="t('meldestelle', 'Responsible')"
						label="label" />
					<NcButton @click="zustaendigSetzen">
						{{ t('meldestelle', 'Assign') }}
					</NcButton>
				</div>
			</section>

			<section class="ms-block">
				<h3>{{ t('meldestelle', 'History') }}</h3>
				<ol class="ms-verlauf">
					<li v-for="e in eintraege"
						:key="e.id"
						class="ms-eintrag"
						:class="'ms-eintrag--' + e.typ">
						<p class="ms-leise">
							<strong>{{ eintragText(e.typ) }}</strong> · {{ eintragZeit(e) }}<template v-if="e.autor">
								· {{ name(e.autor) }}
							</template>
						</p>
						<template v-if="e.meldung">
							<p class="ms-text">
								{{ e.meldung.beschreibung }}
							</p>
							<dl class="ms-daten">
								<template v-if="e.meldung.art === 'cra' && e.meldung.cra">
									<dt>{{ t('meldestelle', 'Product') }}</dt><dd>{{ produktName(e.meldung.cra.produkt) }}</dd>
									<template v-if="e.meldung.cra.version">
										<dt>{{ t('meldestelle', 'Version') }}</dt><dd>{{ e.meldung.cra.version }}</dd>
									</template>
									<template v-if="e.meldung.cra.schritte">
										<dt>{{ t('meldestelle', 'Steps to reproduce') }}</dt><dd class="ms-text">
											{{ e.meldung.cra.schritte }}
										</dd>
									</template>
									<template v-if="e.meldung.cra.auswirkung">
										<dt>{{ t('meldestelle', 'Impact') }}</dt><dd>{{ e.meldung.cra.auswirkung }}</dd>
									</template>
									<dt>{{ t('meldestelle', 'Actively exploited') }}</dt><dd>{{ jaNein(e.meldung.cra.ausgenutzt) }}</dd>
									<template v-if="e.meldung.cra.cvss">
										<dt>CVSS</dt><dd>{{ e.meldung.cra.cvss }}</dd>
									</template>
									<template v-if="e.meldung.cra.nennung">
										<dt>{{ t('meldestelle', 'Credit') }}</dt><dd>{{ t('meldestelle', 'Reporter wants to be credited by name') }}</dd>
									</template>
								</template>
								<template v-if="e.meldung.wann_wo">
									<dt>{{ t('meldestelle', 'When and where') }}</dt><dd>{{ e.meldung.wann_wo }}</dd>
								</template>
								<template v-if="e.meldung.beteiligte">
									<dt>{{ t('meldestelle', 'Persons involved') }}</dt><dd>{{ e.meldung.beteiligte }}</dd>
								</template>
								<dt>{{ t('meldestelle', 'Reporter') }}</dt>
								<dd>
									{{ e.meldung.name || t('meldestelle', 'anonymous') }}<template v-if="e.meldung.kontakt">
										· {{ e.meldung.kontakt }}
									</template>
								</dd>
								<template v-if="e.meldung.gespraech">
									<dt>{{ t('meldestelle', 'Meeting') }}</dt><dd>{{ t('meldestelle', 'Reporter asks for a personal meeting') }}</dd>
								</template>
							</dl>
						</template>
						<p v-else-if="e.text !== null" class="ms-text">
							{{ e.text }}
						</p>
						<p v-else class="ms-leise">
							{{ t('meldestelle', 'You cannot read this entry.') }}
						</p>
						<ul v-if="anhaengeZu(e.id).length" class="ms-anhaenge">
							<li v-for="a in anhaengeZu(e.id)" :key="a.id">
								<NcButton variant="tertiary" @click="herunterladen(a)">
									{{ a.name }}
								</NcButton>
								<span class="ms-leise">{{ groesse(a.groesse) }} · {{ bereinigtText(a.status) }}</span>
							</li>
						</ul>
						<NcButton v-if="darf('loeschen') && ['notiz', 'massnahme'].includes(e.typ)" variant="tertiary" @click="eintragLoeschen(e.id)">
							{{ t('meldestelle', 'Delete entry') }}
						</NcButton>
					</li>
				</ol>
				<template v-if="anhaengeZu(null).length">
					<h4>{{ t('meldestelle', 'Further attachments') }}</h4>
					<ul class="ms-anhaenge">
						<li v-for="a in anhaengeZu(null)" :key="a.id">
							<NcButton variant="tertiary" @click="herunterladen(a)">
								{{ a.name }}
							</NcButton>
							<span class="ms-leise">{{ groesse(a.groesse) }} · {{ bereinigtText(a.status) }}</span>
							<NcButton v-if="darf('loeschen')" variant="tertiary" @click="anhangLoeschen(a.id)">
								{{ t('meldestelle', 'Delete') }}
							</NcButton>
						</li>
					</ul>
				</template>
			</section>

			<section v-if="darf('melder')" class="ms-block">
				<h3>{{ t('meldestelle', 'Reply to the reporter') }}</h3>
				<p v-if="!hat('rueckkanal')" class="ms-leise" data-test="antwort-gesperrt">
					{{ t('meldestelle', 'Replies through the mailbox need Plus. Until then, give feedback by the means the reporter chose.') }}
					<a href="#ms-plus-hinweis">{{ t('meldestelle', 'How to get Plus') }}</a>
				</p>
				<template v-else-if="fall.melder_zugang">
					<NcTextArea v-model="antwort" :label="t('meldestelle', 'Message to the reporter')" rows="5" />
					<NcCheckboxRadioSwitch v-model="istRueckmeldung">
						{{ t('meldestelle', 'This message is the feedback on follow-up actions (counts for the 3-month deadline)') }}
					</NcCheckboxRadioSwitch>
					<p v-if="fall.mail_hinweis" class="ms-leise">
						{{ t('meldestelle', 'The reporter left an e-mail address and gets a short notice without content.') }}
					</p>
					<NcButton variant="primary" :disabled="antwort.trim() === '' || !dialogSchl" @click="antworten">
						{{ t('meldestelle', 'Send reply') }}
					</NcButton>
				</template>
				<p v-else class="ms-leise">
					{{ t('meldestelle', 'This reporter has no mailbox access.') }}
				</p>
			</section>

			<section v-if="darf('bearbeiten')" class="ms-block">
				<h3>{{ t('meldestelle', 'Internal note') }}</h3>
				<p class="ms-leise">
					{{ t('meldestelle', 'Only people with access to this case can read notes. The reporter never sees them.') }}
				</p>
				<NcTextArea v-model="notiz" :label="t('meldestelle', 'Note')" rows="4" />
				<div class="ms-zeile">
					<NcCheckboxRadioSwitch v-model="istMassnahme">
						{{ t('meldestelle', 'This is a follow-up action') }}
					</NcCheckboxRadioSwitch>
					<NcButton :disabled="notiz.trim() === ''" @click="notizSpeichern">
						{{ t('meldestelle', 'Save note') }}
					</NcButton>
				</div>
				<label class="ms-datei">
					{{ t('meldestelle', 'Add attachment (hidden data is removed before encryption)') }}
					<input type="file" @change="anhangHinzu">
				</label>
			</section>

			<section v-if="darf('bearbeiten')" class="ms-block">
				<h3>{{ t('meldestelle', 'Deadlines and meeting') }}</h3>
				<div class="ms-zeile">
					<NcDateTimePickerNative v-model="verlaengerBis" type="date" :label="t('meldestelle', 'Extend feedback deadline to')" />
					<NcTextField v-model="verlaengerGrund" :label="t('meldestelle', 'Reason')" />
					<NcButton :disabled="!verlaengerBis || verlaengerGrund.trim() === ''" @click="verlaengern">
						{{ t('meldestelle', 'Extend') }}
					</NcButton>
				</div>
				<p v-if="fall.verlaengerung_max" class="ms-leise">
					{{ t('meldestelle', 'Possible until {datum} at the latest.', { datum: datum(fall.verlaengerung_max) }) }}
				</p>
				<div class="ms-zeile">
					<NcDateTimePickerNative v-model="gespraechWunsch" type="date" :label="t('meldestelle', 'Reporter asked for a meeting on')" />
					<NcButton class="ms-umbruch" :disabled="!gespraechWunsch" @click="gespraech">
						{{ t('meldestelle', 'Set meeting deadline') }}
					</NcButton>
				</div>
			</section>

			<section v-if="darf('loeschen')" class="ms-block">
				<h3>{{ t('meldestelle', 'Deletion hold') }}</h3>
				<div class="ms-zeile">
					<NcDateTimePickerNative v-model="sperreBis" type="date" :label="t('meldestelle', 'Keep until (e.g. ongoing proceedings)')" />
					<NcTextField v-model="sperreGrund" :label="t('meldestelle', 'Reason')" />
					<NcButton :disabled="!sperreBis || sperreGrund.trim() === ''" @click="sperre">
						{{ t('meldestelle', 'Set hold') }}
					</NcButton>
					<NcButton v-if="fall.loesch_sperre_bis" variant="tertiary" @click="sperreAufheben">
						{{ t('meldestelle', 'Lift hold') }}
					</NcButton>
				</div>
			</section>

			<section v-if="darf('teilen')" class="ms-block">
				<h3>{{ t('meldestelle', 'Access to this case') }}</h3>
				<ul v-if="fall.ausschluesse.length" class="ms-liste">
					<li v-for="a in fall.ausschluesse" :key="a.user_id">
						{{ a.grund_art === 'selbst' ? t('meldestelle', '{name} – excluded themselves', { name: name(a.user_id) }) : t('meldestelle', '{name} – excluded by others', { name: name(a.user_id) }) }}
						<template v-if="a.grund_art !== 'selbst'">
							<span v-if="a.antrag" class="ms-leise">
								· {{ t('meldestelle', 'lifting requested by {name}', { name: name(a.antrag) }) }}
							</span>
							<NcButton v-if="!a.antrag || a.antrag !== ich"
								variant="tertiary"
								@click="ausschlussAufheben(a)">
								{{ a.von === ich ? t('meldestelle', 'Lift') : (a.antrag ? t('meldestelle', 'Confirm lifting') : t('meldestelle', 'Request lifting')) }}
							</NcButton>
							<NcButton v-else variant="tertiary" @click="antragZurueckziehen(a.user_id)">
								{{ t('meldestelle', 'Withdraw request') }}
							</NcButton>
						</template>
					</li>
				</ul>
				<div class="ms-zeile">
					<NcSelect v-model="ausschlussZiel"
						:options="personen"
						:input-label="t('meldestelle', 'Exclude person (e.g. conflict of interest)')"
						label="label" />
					<NcButton :disabled="!ausschlussZiel" @click="ausschliessen">
						{{ t('meldestelle', 'Exclude') }}
					</NcButton>
				</div>
				<ul v-if="fall.freigaben.length" class="ms-liste">
					<li v-for="fg in fall.freigaben" :key="fg.user_id">
						{{ t('meldestelle', '{name} until {datum}', { name: name(fg.user_id), datum: datum(fg.bis) }) }}
						<NcButton variant="tertiary" @click="freigabeEntfernen(fg.user_id)">
							{{ t('meldestelle', 'Remove') }}
						</NcButton>
					</li>
				</ul>
				<div class="ms-zeile">
					<NcTextField v-model="freigabeZiel" :label="t('meldestelle', 'Share with account (user ID)')" />
					<NcDateTimePickerNative v-model="freigabeBis" type="date" :label="t('meldestelle', 'Until')" />
					<NcButton :disabled="freigabeZiel.trim() === '' || !freigabeBis" @click="freigeben">
						{{ t('meldestelle', 'Share') }}
					</NcButton>
				</div>
			</section>
		</template>
	</div>
</template>

<script setup lang="ts">
import type { AnhangMeta, Eintrag, FallDetail, Kanal, Kopf, Meldung } from './typen.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { confirmPassword } from '@nextcloud/password-confirmation'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import axios, { isAxiosError } from '@nextcloud/axios'
import { strToU8, zipSync } from 'fflate'
import { computed, ref, watch } from 'vue'
import CraTriage from './CraTriage.vue'
import Entsperren from './Entsperren.vue'
import PlusHinweis from './PlusHinweis.vue'
import { bereinigen, sichererName } from '../bereinigung/bereinigung.ts'
import * as k from '../krypto/krypto.ts'
import { usePlus } from '../lizenz/usePlus.ts'
import { binaer, fehlerText, holen, senden, url } from './api.ts'
import { brauchtEntsperren, empfaengerPruefen, entsperrt, fallSchluessel } from './schluessel.ts'
import { datum, eintragText, eintragZeit, fristText, groesse, statusText } from './texte.ts'
import { rueckfrage } from './rueckfrage.ts'

const props = defineProps<{ id: number, kanaele: Kanal[], heute: string }>()
const emit = defineEmits<{ geaendert: [], geloescht: [] }>()
const { hat } = usePlus()
/** erste gesperrte Plus-Funktion dieses Falls (null: alles freigeschaltet) */
const plusFehlt = computed(() => ['rueckkanal', 'fristen', 'loeschung', 'rollen'].find((f) => !hat(f)) ?? null)

interface Zeile extends Eintrag { text: string | null, meldung: Meldung | null }
interface AnhangOffen { id: number, eintrag_id: number | null, schl_art: 'fall' | 'dialog', groesse: number, name: string, typ: string, status: string }

const laden = ref(true)
const fehler = ref('')
const fall = ref<FallDetail | null>(null)
const kopf = ref<Kopf | null>(null)
const eintraege = ref<Zeile[]>([])
const anhaenge = ref<AnhangOffen[]>([])
const fallSchl = ref<Uint8Array | null>(null)
const dialogSchl = ref<Uint8Array | null>(null)

const antwort = ref('')
const istRueckmeldung = ref(false)
const notiz = ref('')
const istMassnahme = ref(false)
const verlaengerBis = ref<Date | null>(null)
const verlaengerGrund = ref('')
const gespraechWunsch = ref<Date | null>(null)
const sperreBis = ref<Date | null>(null)
const sperreGrund = ref('')
const ausschlussZiel = ref<{ id: string, label: string } | null>(null)
/** eigenes Konto (Nextcloud setzt data-user im Kopf der Seite) */
const ich = document.head?.dataset.user ?? ''
const freigabeZiel = ref('')
const freigabeBis = ref<Date | null>(null)
const ausserhalb = ref(false)

const kanal = computed(() => props.kanaele.find((x) => x.id === fall.value?.kanal_id))
const kanalName = computed(() => kanal.value?.name ?? '')
const mussEntsperren = computed(() => fall.value !== null && !entsperrt.value && brauchtEntsperren(fall.value, props.kanaele))
const personen = computed(() => (kanal.value?.bearbeiter ?? [])
	.filter((b, i, alle) => alle.findIndex((x) => x.user_id === b.user_id) === i)
	.map((b) => ({ id: b.user_id, label: b.name })))

const statusOptionen = ['neu', 'pruefung', 'bearbeitung', 'rueckfrage', 'abgeschlossen'].map((s) => ({ id: s, label: statusText(s) }))
const ergebnisOptionen = [
	{ id: 'stichhaltig', label: t('meldestelle', 'Substantiated') },
	{ id: 'nicht_stichhaltig', label: t('meldestelle', 'Not substantiated') },
	{ id: 'ausserhalb', label: t('meldestelle', 'Outside the scope') },
	{ id: 'abgegeben', label: t('meldestelle', 'Handed over to another authority') },
]
const neuerStatus = ref<{ id: string, label: string } | null>(null)
const ergebnis = ref<{ id: string, label: string } | null>(null)
const zustaendig = ref<{ id: string, label: string } | null>(null)

const meldungText = ref('')
const meldungArt = ref<'success' | 'error'>('success')

function darf(recht: string): boolean {
	return fall.value?.rechte.includes(recht) ?? false
}

function name(uid: string): string {
	return kanal.value?.bearbeiter.find((b) => b.user_id === uid)?.name ?? uid
}

function kategorieText(wert: string): string {
	return kanal.value?.kategorien.find((x) => x.wert === wert)?.text ?? wert
}

function produktName(id: string): string {
	return id === 'andere' ? t('meldestelle', 'Other product') : (kanal.value?.cra?.produkte.find((p) => p.id === id)?.name ?? id)
}

function jaNein(w: string): string {
	return ({ ja: t('meldestelle', 'yes'), nein: t('meldestelle', 'no'), unbekannt: t('meldestelle', 'unknown') } as Record<string, string>)[w] ?? w
}

/** Angaben der ersten Meldung (Vorbelegung der Triage) */
const craMeldung = computed(() => eintraege.value.find((e) => e.meldung?.art === 'cra')?.meldung?.cra ?? null)

/** Nach Änderungen an Uhr oder Triage nur die CRA-Daten neu holen (ohne Ladeanzeige, ungesicherte Eingaben bleiben) */
async function craGeaendert() {
	emit('geaendert')
	try {
		const neu = await holen<FallDetail>(`/api/faelle/${props.id}`)
		if (fall.value && neu.id === fall.value.id) {
			fall.value = { ...fall.value, cra: neu.cra, ampel: neu.ampel }
		}
	} catch (e) {
		showError(fehlerText(e))
	}
}

function bereinigtText(s: string): string {
	return ({
		bereinigt: t('meldestelle', 'hidden data removed'),
		teilweise: t('meldestelle', 'hidden data partly removed'),
		nicht_bereinigt: t('meldestelle', 'not cleaned – check before passing on'),
		nicht_noetig: t('meldestelle', 'plain text'),
	} as Record<string, string>)[s] ?? s
}

function anhaengeZu(eintrag: number | null): AnhangOffen[] {
	return anhaenge.value.filter((a) => a.eintrag_id === eintrag)
}

function tag(d: Date | null): string | null {
	if (!d) {
		return null
	}
	return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

async function laden1() {
	laden.value = true
	fehler.value = ''
	try {
		fall.value = await holen<FallDetail>(`/api/faelle/${props.id}`)
		neuerStatus.value = statusOptionen.find((s) => s.id === fall.value?.status) ?? null
		zustaendig.value = personen.value.find((p) => p.id === fall.value?.zustaendig) ?? null
		if (!mussEntsperren.value) {
			await aufmachen()
		}
	} catch (e) {
		fehler.value = fehlerText(e)
	} finally {
		laden.value = false
	}
}

/** Angaben zu Anhängen stammen vom Absender: nur echten Text übernehmen. */
function textOder(v: unknown, ersatz: string): string {
	return typeof v === 'string' && v !== '' ? v : ersatz
}

async function aufmachen() {
	const f = fall.value
	if (!f) {
		return
	}
	const s = await k.sodium()
	try {
		fallSchl.value = await fallSchluessel(f, 'fall')
	} catch (e) {
		// Hülle passt nicht zum Kanalschlüssel (Meldung aus einem Formular von vor dem Schlüsselwechsel, bis 0.12.1):
		// Fall trotzdem zeigen, sonst ließe er sich nicht einmal löschen. Netz-, Sperr- und Warnfälle bleiben Fehler.
		if (isAxiosError(e) || (e instanceof Error && ['gesperrt', 'keine_huelle', 'abweichung', 'abweichung_eigen'].includes(e.message))) {
			fehler.value = fehlerText(e)
			return
		}
		fallSchl.value = null
	}
	try {
		dialogSchl.value = await fallSchluessel(f, 'dialog')
	} catch {
		dialogSchl.value = null
	}
	const offen = (c: string, art: 'fall' | 'dialog') => {
		const schl = art === 'fall' ? fallSchl.value : dialogSchl.value
		if (!schl) {
			return null
		}
		try {
			return k.jsonEntschluesseln<Record<string, unknown>>(s, c, schl)
		} catch {
			return null
		}
	}
	kopf.value = offen(f.kopf, 'fall') as Kopf | null
	eintraege.value = f.eintraege.map((e) => {
		const d = offen(e.inhalt, e.schl_art)
		return {
			...e,
			meldung: e.typ === 'meldung' && d ? d as unknown as Meldung : null,
			text: d && typeof d.text === 'string' ? d.text : (d && e.typ !== 'meldung' ? JSON.stringify(d) : null),
		}
	})
	anhaenge.value = f.anhaenge.map((a) => {
		const m = offen(a.meta, a.schl_art) as AnhangMeta | null
		return { id: a.id, eintrag_id: a.eintrag_id, schl_art: a.schl_art, groesse: a.groesse, name: textOder(m?.name, `Anhang-${a.id}`), typ: textOder(m?.typ, 'application/octet-stream'), status: textOder(m?.status, 'nicht_bereinigt') }
	})
}

async function aktion(fn: () => Promise<unknown>, erfolg?: string) {
	meldungText.value = ''
	try {
		await fn()
		if (erfolg) {
			showSuccess(erfolg)
		}
		emit('geaendert')
		await laden1()
	} catch (e) {
		if (e instanceof Error && e.message === 'abgebrochen') {
			return
		}
		showError(fehlerText(e))
	}
}

async function chiffrat(text: string, art: 'fall' | 'dialog'): Promise<string> {
	const schl = art === 'fall' ? fallSchl.value : dialogSchl.value
	if (!schl) {
		throw new Error('keine_huelle')
	}
	return k.jsonVerschluesseln(await k.sodium(), { v: 1, text }, schl)
}

function statusSetzen() {
	const st = neuerStatus.value?.id
	if (!st) {
		return
	}
	const rest = st === 'abgeschlossen' ? JSON.stringify({ kategorie: kopf.value?.kategorie ?? '', ergebnis: ergebnis.value?.id ?? '' }) : null
	if (st === 'abgeschlossen' && ausserhalb.value && darf('loeschen')) {
		// Prüfung 6 Nr. 130: eigene Route mit Passwortbestätigung
		aktion(async () => {
			await confirmPassword()
			await senden('post', `/api/faelle/${props.id}/ausserhalb`, { rest })
			ausserhalb.value = false
		}, t('meldestelle', 'Status saved'))
		return
	}
	aktion(() => senden('post', `/api/faelle/${props.id}/status`, { status: st, rest }), t('meldestelle', 'Status saved'))
}

function zustaendigSetzen() {
	aktion(() => senden('post', `/api/faelle/${props.id}/zustaendig`, { ziel: zustaendig.value?.id ?? '' }), t('meldestelle', 'Saved'))
}

function datumSetzen(art: 'bestaetigt' | 'rueckmeldung') {
	aktion(() => senden('post', `/api/faelle/${props.id}/datum`, { art, tag: props.heute }), t('meldestelle', 'Saved'))
}

function antworten() {
	aktion(async () => {
		await senden('post', `/api/faelle/${props.id}/nachricht`, { inhalt: await chiffrat(antwort.value.trim(), 'dialog'), rueckmeldung: istRueckmeldung.value })
		antwort.value = ''
		istRueckmeldung.value = false
	}, t('meldestelle', 'Reply sent'))
}

function notizSpeichern() {
	aktion(async () => {
		await senden('post', `/api/faelle/${props.id}/eintrag`, { typ: istMassnahme.value ? 'massnahme' : 'notiz', inhalt: await chiffrat(notiz.value.trim(), 'fall') })
		notiz.value = ''
	}, t('meldestelle', 'Note saved'))
}

async function eintragLoeschen(id: number) {
	if (!(await rueckfrage(t('meldestelle', 'Delete this entry for good?'), t('meldestelle', 'Delete')))) {
		return
	}
	aktion(async () => {
		await confirmPassword()
		await senden('delete', `/api/faelle/${props.id}/eintrag/${id}`)
	})
}

async function anhangLoeschen(id: number) {
	if (!(await rueckfrage(t('meldestelle', 'Delete this attachment for good?'), t('meldestelle', 'Delete')))) {
		return
	}
	aktion(async () => {
		await confirmPassword()
		await senden('delete', `/api/faelle/${props.id}/anhang/${id}`)
	})
}

function verlaengern() {
	aktion(async () => {
		await senden('post', `/api/faelle/${props.id}/verlaengern`, { bis: tag(verlaengerBis.value), begruendung: await chiffrat(verlaengerGrund.value.trim(), 'fall') })
		verlaengerGrund.value = ''
	}, t('meldestelle', 'Deadline extended'))
}

function gespraech() {
	aktion(() => senden('post', `/api/faelle/${props.id}/gespraech`, { wunsch: tag(gespraechWunsch.value) }), t('meldestelle', 'Saved'))
}

function sperre() {
	aktion(async () => {
		await senden('post', `/api/faelle/${props.id}/sperre`, { bis: tag(sperreBis.value), begruendung: await chiffrat(sperreGrund.value.trim(), 'fall') })
		sperreGrund.value = ''
	}, t('meldestelle', 'Deletion hold set'))
}

function sperreAufheben() {
	aktion(() => senden('post', `/api/faelle/${props.id}/sperre`, { bis: null }), t('meldestelle', 'Deletion hold lifted'))
}

async function ausschliessen() {
	const ziel = ausschlussZiel.value?.id
	if (!ziel || !(await rueckfrage(t('meldestelle', '{name} will no longer see this case. Continue?', { name: ausschlussZiel.value?.label ?? ziel }), t('meldestelle', 'Exclude')))) {
		return
	}
	aktion(async () => {
		await confirmPassword()
		await senden('post', `/api/faelle/${props.id}/ausschluss`, { ziel })
	}, t('meldestelle', 'Person excluded'))
}

/** Eigenen Antrag auf Aufhebung zurückziehen (Prüfung 4 Nr. 98). */
function antragZurueckziehen(ziel: string) {
	aktion(() => senden('delete', `/api/faelle/${props.id}/ausschluss/${encodeURIComponent(ziel)}/antrag`), t('meldestelle', 'Request withdrawn'))
}

/**
 * Ausschluss durch andere aufheben (Prüfung 2 Nr. 15). Wer nicht selbst ausgeschlossen hat, beantragt nur; eine
 * zweite Person bestätigt (Prüfung 3 Nr. 81). Immer mit Passwort.
 */
async function ausschlussAufheben(a: { user_id: string, von?: string, antrag?: string | null }) {
	const ziel = a.user_id
	const allein = a.von === ich || !!a.antrag
	const frage = allein
		? t('meldestelle', '{name} will see this case again. Continue?', { name: name(ziel) })
		: t('meldestelle', 'Lifting the exclusion of {name} needs a second person. Your request is sent to the others with access to this case. Continue?', { name: name(ziel) })
	if (!(await rueckfrage(frage, allein ? t('meldestelle', 'Lift') : t('meldestelle', 'Request lifting')))) {
		return
	}
	aktion(async () => {
		await confirmPassword()
		await senden('delete', `/api/faelle/${props.id}/ausschluss/${encodeURIComponent(ziel)}`)
	}, allein ? t('meldestelle', 'Exclusion lifted') : t('meldestelle', 'Lifting requested'))
}

function freigeben() {
	aktion(async () => {
		const ziel = freigabeZiel.value.trim()
		let huelle: string | null = null
		const r = await holen<{ pk: string | null }>(`/api/nutzer/${encodeURIComponent(ziel)}/pk`)
		if (r.pk && fallSchl.value) {
			// Prüfwert hier berechnen und bestätigen lassen, dann an genau diesen Schlüssel versiegeln (Prüfung 2 Nr. 12)
			const geprueft = await empfaengerPruefen([{ user_id: ziel, pk: r.pk }], false, (liste) => rueckfrage(
				(liste[0]?.geaendert ? t('meldestelle', 'Warning: this check value differs from the one you confirmed earlier for this person.') + ' ' : '')
				+ t('meldestelle', 'Check value of the key of {name}: {wert}. Compare it with the person (e.g. by phone) before you share. If it does not match, cancel – someone may have changed keys on the server.', { name: ziel, wert: liste[0]?.pw ?? '' }),
				t('meldestelle', 'Share'),
			))
			if (geprueft === null || geprueft[0] === undefined) {
				throw new Error('abgebrochen')
			}
			const s = await k.sodium()
			huelle = k.versiegeln(s, fallSchl.value, geprueft[0].pk)
		}
		await senden('post', `/api/faelle/${props.id}/freigabe`, { ziel, bis: tag(freigabeBis.value), huelle })
		freigabeZiel.value = ''
	}, t('meldestelle', 'Case shared'))
}

function freigabeEntfernen(ziel: string) {
	aktion(() => senden('delete', `/api/faelle/${props.id}/freigabe/${encodeURIComponent(ziel)}`))
}

async function anhangHinzu(ev: Event) {
	const eingabe = ev.target as HTMLInputElement
	const datei = eingabe.files?.[0]
	eingabe.value = ''
	if (!datei || !fallSchl.value) {
		return
	}
	await aktion(async () => {
		const s = await k.sodium()
		const b = await bereinigen(new Uint8Array(await datei.arrayBuffer()))
		const daten = new FormData()
		daten.append('datei', new Blob([k.dateiVerschluesseln(s, b.daten, fallSchl.value!) as BlobPart]), 'a.bin')
		daten.append('meta', k.jsonVerschluesseln(s, { v: 1, name: datei.name.replace(/\.[^.]*$/, '') + '.' + b.endung, typ: b.typ, status: b.status }, fallSchl.value!))
		daten.append('schl_art', 'fall')
		await axios.post(url(`/api/faelle/${props.id}/anhang`), daten)
	}, t('meldestelle', 'Attachment added'))
}

async function anhangInhalt(a: AnhangOffen): Promise<Uint8Array> {
	const schl = a.schl_art === 'fall' ? fallSchl.value : dialogSchl.value
	if (!schl) {
		throw new Error('keine_huelle')
	}
	return k.dateiEntschluesseln(await k.sodium(), await binaer(`/api/faelle/${props.id}/anhang/${a.id}`), schl)
}

/** Immer als Download (octet-stream), nie im Browser geöffnet; Name nur aus geprüften Teilen (Fund N7). */
function speichern(daten: Uint8Array, dateiname: string) {
	const a = document.createElement('a')
	a.href = URL.createObjectURL(new Blob([daten as BlobPart], { type: 'application/octet-stream' }))
	a.download = dateiname
	a.click()
	setTimeout(() => URL.revokeObjectURL(a.href), 2000)
}

async function herunterladen(a: AnhangOffen) {
	try {
		const d = await anhangInhalt(a)
		speichern(d, sichererName(d, a.name, `Anhang-${a.id}`))
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function exportieren() {
	const f = fall.value
	if (!f) {
		return
	}
	try {
		const akte = {
			nummer: f.nummer,
			kanal: kanalName.value,
			status: statusText(f.status),
			eingang: f.eingang,
			bestaetigt: f.bestaetigt,
			rueckmeldung: f.rueckm_tag,
			abschluss: f.abschluss,
			loeschen_ab: f.loeschen_ab,
			kopf: kopf.value,
			verlauf: eintraege.value.map((e) => ({ art: eintragText(e.typ), zeit: eintragZeit(e), von: e.autor ? name(e.autor) : null, meldung: e.meldung, text: e.text })),
		}
		const dateien: Record<string, Uint8Array> = {}
		const nichtLesbar: string[] = []
		for (const a of anhaenge.value) {
			try {
				const d = await anhangInhalt(a)
				dateien[`anhaenge/${a.id}-${sichererName(d, a.name, 'Anhang')}`] = d
			} catch (e) {
				// Ein beschädigter Anhang (kann jeder einreichen) soll nicht den ganzen Export verhindern: in der Akte nennen
				if (isAxiosError(e)) {
					throw e
				}
				nichtLesbar.push(`${a.id}-${a.name}`)
			}
		}
		dateien['akte.json'] = strToU8(JSON.stringify(nichtLesbar.length ? { ...akte, anhaenge_nicht_lesbar: nichtLesbar } : akte, null, 2))
		speichern(zipSync(dateien), `${f.nummer}.zip`)
		await senden('post', `/api/faelle/${props.id}/export`)
		meldungArt.value = 'success'
		meldungText.value = t('meldestelle', 'Export created. The file is not encrypted – store it safely and delete it when no longer needed.')
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function loeschen() {
	if (!(await rueckfrage(t('meldestelle', 'Delete case {nummer} with all entries and attachments for good? Only the deletion record remains.', { nummer: fall.value?.nummer ?? '' }), t('meldestelle', 'Delete')))) {
		return
	}
	try {
		await confirmPassword()
		await senden('delete', `/api/faelle/${props.id}`)
		showSuccess(t('meldestelle', 'Case deleted'))
		emit('geloescht')
	} catch (e) {
		showError(fehlerText(e))
	}
}

// Nach dem Entsperren den Fall öffnen. Nicht über „fertig“ von Entsperren: die Komponente verschwindet per v-if,
// sobald entsperrt ist, und Vue verwirft Ereignisse ausgehängter Komponenten – der Fall bliebe dann leer.
watch(entsperrt, (ja) => {
	if (ja && fall.value && !laden.value) {
		aufmachen()
	}
})

watch(() => props.id, () => {
	kopf.value = null
	eintraege.value = []
	anhaenge.value = []
	laden1()
}, { immediate: true })
</script>

<style scoped>
.ms-fall {
	padding: 8px 24px 48px;
	max-width: 960px;
}

/* Auf schmalen Bildschirmen liegt oben links der Knopf für die Navigation – die Fehlerkarte darf ihn nicht verdecken */
@media (max-width: 1024px) {
	.ms-fall .ms-fall__fehler {
		margin-top: calc(var(--default-clickable-area) + 4px);
	}
}

.ms-fall__kopf {
	display: flex;
	flex-wrap: wrap;
	justify-content: space-between;
	gap: 12px;
	align-items: flex-start;
}

.ms-fall__knoepfe,
.ms-zeile {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	align-items: flex-end;
	margin: 8px 0;
}

.ms-leise a {
	text-decoration: underline;
}

.ms-umbruch :deep(.button-vue__text) {
	white-space: normal;
}

.ms-zeile > * {
	min-width: 200px;
}

.ms-leise {
	color: var(--color-text-maxcontrast);
}

.ms-status {
	font-size: 0.7em;
	padding: 2px 8px;
	border-radius: var(--border-radius-pill);
	background: var(--color-background-dark);
	vertical-align: middle;
}

.ms-status--neu {
	background: var(--color-primary-element-light);
}

.ms-block {
	border-top: 1px solid var(--color-border);
	padding-top: 8px;
	margin-top: 16px;
}

.ms-ampel {
	padding: 6px 12px;
	border-radius: var(--border-radius-large);
	font-weight: bold;
	margin: 8px 0;
	border-inline-start: 6px solid;
}

.ms-ampel--gruen {
	border-color: var(--color-element-success, var(--color-success));
}

.ms-ampel--gelb {
	border-color: var(--color-element-warning, var(--color-warning));
}

.ms-ampel--rot {
	border-color: var(--color-element-error, var(--color-error));
}

.ms-verlauf {
	list-style: none;
	padding: 0;
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.ms-eintrag {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	padding: 8px 12px;
}

.ms-eintrag--an_melder {
	border-inline-start: 4px solid var(--color-primary-element);
}

.ms-eintrag--von_melder {
	border-inline-start: 4px solid var(--color-element-warning, var(--color-warning));
}

.ms-eintrag--notiz,
.ms-eintrag--massnahme {
	background: var(--color-background-hover);
}

.ms-text {
	white-space: pre-wrap;
	overflow-wrap: anywhere;
}

.ms-anhaenge {
	list-style: none;
	padding: 0;
}

.ms-datei {
	display: flex;
	flex-direction: column;
	gap: 4px;
	margin-top: 8px;
}

.ms-datei input {
	max-width: 100%;
	height: auto;
	overflow: hidden;
}
</style>
