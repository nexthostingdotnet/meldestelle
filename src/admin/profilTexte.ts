// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
import { translate as t } from '@nextcloud/l10n'

/** Hinweise der Länderprofile (lib/Profil/<land>.json, Feld „hinweise“). Unbekannte Schlüssel: der Schlüssel selbst. */
export function hinweisText(schl: string): string {
	return ({
		at_state_laws_differ: t('meldestelle', 'Austria: for public bodies of the federal states and municipalities, the whistleblower acts of the states apply instead of the HSchG (e.g. Vienna). Check which act applies to your organisation.'),
		de_shared_channel_50_249: t('meldestelle', 'Organisations with 50 to 249 employees may run a joint reporting office. Remedial action and feedback remain the duty of each organisation (Section 14(2) HinSchG).'),
		es_anonymous_mandatory: t('meldestelle', 'Spain: anonymous reports must be accepted (Art. 7(3) Ley 2/2023), so they cannot be switched off.'),
		eu_no_fixed_retention: t('meldestelle', 'The EU Directive sets no fixed retention period. Keep data only as long as necessary and proportionate (Art. 18 of the Directive) and check the suggested deletion rule.'),
		eu_enter_national_authority: t('meldestelle', 'Enter the competent authority of your country under “Note on external reporting channels”. The Directive requires information on external reporting procedures (Art. 9(1)(g)).'),
		fr_anonymise: t('meldestelle', 'France: after the retention period, delete the data or keep it only in anonymised form (CNIL guidance).'),
		nl_anonymous_pending: t('meldestelle', 'Netherlands: the duty to accept anonymous reports has been adopted but is not yet in force. Check the current status.'),
		cra_no_legal_advice: t('meldestelle', 'The vulnerability module helps you meet deadlines. Whether a vulnerability or incident must be reported is your decision; the app gives no legal advice.'),
		cra_submit_yourself: t('meldestelle', 'Reports to the coordinating CSIRT and ENISA are made by you on the single reporting platform. The app only prepares the fields and records when you submitted.'),
		cra_deadlines_suggestion: t('meldestelle', 'The deadline profile shows the deadlines of Art. 14 of Regulation (EU) 2024/2847 with its date. Check it against the current law and guidance.'),
		not_adapted_national: t('meldestelle', 'This country uses the general EU templates. They are not adapted to national law; check them before use.'),
	} as Record<string, string>)[schl] ?? schl
}

/** Punkte der Einführungs-Checkliste der Länderprofile (Feld „checkliste“). Unbekannte Schlüssel: der Schlüssel selbst. */
export function checklistenText(schl: string): string {
	return ({
		appoint: t('meldestelle', 'Appoint the persons in charge and a deputy'),
		oral_channel: t('meldestelle', 'Set up an oral reporting channel (telephone or voice message) and announce it, where national law requires it'),
		independence: t('meldestelle', 'Make sure the persons in charge are independent and impartial'),
		staff_participation: t('meldestelle', 'Involve the employee representatives where required'),
		inform_staff: t('meldestelle', 'Inform all employees about the reporting channel'),
		privacy_notice: t('meldestelle', 'Publish privacy notices for reporting persons and persons concerned'),
		records_of_processing: t('meldestelle', 'Add the reporting channel to the record of processing activities'),
		dpia: t('meldestelle', 'Carry out a data protection impact assessment'),
		confidentiality: t('meldestelle', 'Have case handlers and IT administrators sign a confidentiality undertaking'),
		emergency_key: t('meldestelle', 'Create the emergency key and store it separately'),
		webserver_log: t('meldestelle', 'Configure the web server log without IP addresses'),
		backups: t('meldestelle', 'Set up encrypted backups and test a restore'),
		external_channels: t('meldestelle', 'Inform about external reporting channels'),
		works_council: t('meldestelle', 'Inform the works council and check its co-determination rights'),
		register: t('meldestelle', 'Keep a register of reports'),
		cra_products: t('meldestelle', 'Enter the products with digital elements that this channel covers'),
		cra_contact: t('meldestelle', 'Publish a single point of contact for vulnerability reports (e.g. this channel and security.txt)'),
		cra_policy: t('meldestelle', 'Publish a coordinated vulnerability disclosure policy'),
		cra_security_txt: t('meldestelle', 'Publish security.txt under /.well-known/ on your website'),
		cra_srp_account: t('meldestelle', 'Set up access to the single reporting platform of ENISA in good time'),
		cra_coordinator: t('meldestelle', 'Determine the CSIRT designated as coordinator (usually where your main establishment is)'),
		cra_roles: t('meldestelle', 'Name who decides on reports and who submits them, also at weekends'),
		at_material_scope: t('meldestelle', 'Austria: check the material scope (Section 3 HSchG). Topics such as occupational safety, harassment, discrimination or general tax law are not covered; accept them only as own categories of the channel.'),
		dk_inform_staff: t('meldestelle', 'Denmark: give employees clear information on the internal and external reporting procedures'),
		es_responsable: t('meldestelle', 'Spain: have the governing body appoint the system manager (Responsable del Sistema, Art. 8 Ley 2/2023)'),
		es_authority_notice: t('meldestelle', 'Spain: notify the appointment or dismissal of the system manager to the Independent Whistleblower Protection Authority (A.A.I.) or the competent regional authority within 10 working days'),
		fr_cse: t('meldestelle', 'France: consult the social and economic committee (CSE)'),
		it_unions: t('meldestelle', 'Italy: hear the trade union representatives before setting up the channel (Art. 4(1) D.Lgs. 24/2023)'),
		it_dpia_mandatory: t('meldestelle', 'Italy: the data protection impact assessment is mandatory (Art. 13(6) D.Lgs. 24/2023)'),
		nl_or_consent: t('meldestelle', 'Netherlands: obtain the consent of the works council (ondernemingsraad); without a works council or staff representation, the consent of more than half of the employees (Art. 2(7) Wbk)'),
		pl_consultation: t('meldestelle', 'Poland: consult the internal procedure with the trade unions or employee representatives (5 to 10 days)'),
		pl_authorisation: t('meldestelle', 'Poland: give the persons handling reports a written authorisation'),
	} as Record<string, string>)[schl] ?? schl
}

/** Name eines Länderprofils (lib/Profil/<land>.json, Feld „name“) in der Sprache des Nutzers. Gesetzeskürzel bleiben unverändert. Unbekannt: der gespeicherte Name. */
export function profilName(land: string, name: string): string {
	return ({
		cra: t('meldestelle', 'Vulnerabilities (CRA, Regulation 2024/2847)'),
		de: t('meldestelle', 'Germany (HinSchG)'),
		at: t('meldestelle', 'Austria (HSchG)'),
		dk: t('meldestelle', 'Denmark (Whistleblowerloven)'),
		es: t('meldestelle', 'Spain (Ley 2/2023)'),
		eu: t('meldestelle', 'EU standard (Directive 2019/1937)'),
		fr: t('meldestelle', 'France (Loi 2022-401)'),
		it: t('meldestelle', 'Italy (D.Lgs. 24/2023)'),
		nl: t('meldestelle', 'Netherlands (Wet bescherming klokkenluiders)'),
		pl: t('meldestelle', 'Poland (Ustawa o ochronie sygnalistów)'),
	} as Record<string, string>)[land] ?? name
}
