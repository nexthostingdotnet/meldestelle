/**
 * SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { showConfirmation } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'

/**
 * Rückfrage im Nextcloud-Dialog statt window.confirm: tastaturbedienbar, übersetzt, im Design von Nextcloud.
 * Schließen ohne Wahl (Escape, X) zählt als Nein.
 *
 * @param text Frage
 * @param bestaetigen Beschriftung des Ja-Knopfs (sagt, was passiert, z. B. „Delete“)
 */
export async function rueckfrage(text: string, bestaetigen: string): Promise<boolean> {
	try {
		return await showConfirmation({
			name: t('meldestelle', 'Please confirm'),
			text,
			labelConfirm: bestaetigen,
			labelReject: t('meldestelle', 'Cancel'),
		})
	} catch {
		return false
	}
}
