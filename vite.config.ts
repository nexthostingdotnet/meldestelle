// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
import { createAppConfig } from '@nextcloud/vite-config'
import { join, resolve } from 'path'

export default createAppConfig(
	{
		main: resolve(join('src', 'main.ts')),
		einstellungen: resolve(join('src', 'einstellungen.ts')),
		melder: resolve(join('src', 'melder', 'melder.ts')),
	},
	{
		createEmptyCSSEntryPoints: true,
		// CSS als Datei: die öffentliche Meldeseite erlaubt keine Inline-Styles (CSP) und läuft auch ohne JavaScript
		inlineCSS: false,
		extractLicenseInformation: true,
		thirdPartyLicense: false,
	},
)
