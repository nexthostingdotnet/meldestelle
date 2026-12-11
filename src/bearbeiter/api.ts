// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
import axios, { isAxiosError } from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

export function url(pfad: string): string {
	return generateUrl('/apps/meldestelle' + pfad)
}

export async function holen<T>(pfad: string, params?: Record<string, unknown>): Promise<T> {
	return (await axios.get<T>(url(pfad), { params })).data
}

export async function senden<T = { ok: boolean }>(verb: 'post' | 'put' | 'delete', pfad: string, daten?: unknown): Promise<T> {
	if (verb === 'delete') {
		return (await axios.delete<T>(url(pfad), { data: daten })).data
	}
	return (await axios[verb]<T>(url(pfad), daten)).data
}

export async function binaer(pfad: string): Promise<Uint8Array> {
	return new Uint8Array((await axios.get<ArrayBuffer>(url(pfad), { responseType: 'arraybuffer' })).data)
}

/** Fehler aus der API in einen Satz für die Anzeige übersetzen. */
export function fehlerText(e: unknown): string {
	if (isAxiosError(e)) {
		const d = e.response?.data as { fehler?: string, funktion?: string } | undefined
		if (d?.fehler === 'plus_noetig') {
			return t('meldestelle', 'This needs Plus.')
		}
		if (e.response?.status === 403) {
			return t('meldestelle', 'You are not allowed to do this.')
		}
		if (e.response?.status === 404) {
			return t('meldestelle', 'Not found.')
		}
		if (e.response?.status === 429) {
			return t('meldestelle', 'Too many requests. Please wait a moment.')
		}
		const bekannt: Record<string, string> = {
			beweis: t('meldestelle', 'The report, messages of the reporter and their attachments are evidence and cannot be deleted one by one. Delete the whole case when it is no longer needed.'),
			protokoll_vorhanden: t('meldestelle', 'This channel has a protocol and cannot be deleted. Archive it instead – the protocol is kept until its retention period has ended.'),
			empfaenger_fehlen: t('meldestelle', 'Every active case handler of this channel must get the new key. Reload the page and try again.'),
			zweite_person_neu: t('meldestelle', 'Only persons who were already handlers before the exclusion can request or confirm lifting it.'),
			beschaeftigt: t('meldestelle', 'Someone else is changing this right now. Please try again in a moment.'),
			zweite_person: t('meldestelle', 'You have already requested lifting this exclusion. Another person with access to the case must confirm it.'),
			notfall_fehlt: t('meldestelle', 'The emergency key must be renewed together with the channel key. Reload the page and try again.'),
			frist_zu_kurz: t('meldestelle', 'The deletion period for reports without investigation and the retention period of the protocol must be at least 1.'),
		}
		if (d?.fehler && bekannt[d.fehler]) {
			return bekannt[d.fehler]!
		}
		if (d?.fehler) {
			return t('meldestelle', 'The input was not accepted ({code}).', { code: d.fehler })
		}
	}
	if (e instanceof Error && e.message === 'abweichung') {
		return t('meldestelle', 'Warning: the channel key does not match the public key used by the report page. Someone may have changed keys on the server. The case handlers have been informed. Do not use this channel until this is clarified.')
	}
	if (e instanceof Error && e.message === 'abweichung_eigen') {
		return t('meldestelle', 'Warning: the public key stored for you does not match your private key. Someone may have changed it on the server. Do not approve anyone and inform the other case handlers.')
	}
	if (e instanceof Error && e.message === 'empfaenger') {
		return t('meldestelle', 'Warning: the server delivered an invalid key for a recipient. Nothing was sealed. Inform the other case handlers.')
	}
	if (e instanceof Error && e.message === 'doppelt') {
		return t('meldestelle', 'Warning: the server delivered the same person twice with different keys. Nothing was sealed. Inform the other case handlers.')
	}
	if (e instanceof Error && e.message === 'gesperrt') {
		return t('meldestelle', 'Unlock your key first.')
	}
	return t('meldestelle', 'Something went wrong. Please try again.')
}

export function istPlusFehler(e: unknown): boolean {
	return isAxiosError(e) && (e.response?.data as { fehler?: string } | undefined)?.fehler === 'plus_noetig'
}
