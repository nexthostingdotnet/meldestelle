# Data Protection Impact Assessment (Framework, Art. 35 GDPR): Internal Reporting Office

General version under EU Directive 2019/1937 – not adapted to national law.

{{organisation}} · Date: {{datum}} · Legal framework: {{rechtsordnung}}

This framework must be reviewed and completed by the organisation and agreed with the data protection officer. It does not replace an assessment of your own.

## 1. Description of the processing
- Purpose: receiving and handling reports under Directive (EU) 2019/1937 through {{kanal_adresse}}.
- Data subjects: whistleblowers, named persons, case handlers.
- Data: report content, attachments, voluntary contact details, case number; possibly special categories under Art. 9 GDPR.
- Responsible function: {{stelle}}. Deletion rule: {{loeschfrist}}

## 2. Technical description (pre-filled)
- The app runs in the existing Nextcloud installation of {{organisation}}.
- Reports and attachments are stored encrypted.
- Keys: storage location {{schluessel_ort}}. An emergency key is stored separately.
- The app does not store IP addresses. The web server log must be configured so that no IP addresses are recorded [confirm configuration].
- Anonymous access: the whistleblower receives a case number and a code. With them they use the mailbox without an account.
- Roles: case handler (access to assigned cases), deputy, administrator (technology, no access to content).
- Automatic deletion after the period expires.
- Access to cases is logged.

## 3. Necessity and proportionality
- Legal basis: Art. 6(1)(c) GDPR in conjunction with the national provisions implementing the Directive [enter law].
- Data minimisation: mandatory fields limited to what is necessary, identification voluntary.
- Storage limitation: see deletion rule.
- Data subject rights: information under Art. 13 and 14 GDPR, restrictions documented.

## 4. Risks
| Risk | Possible consequence | Likelihood / severity | Measure | Residual risk |
|---|---|---|---|---|
| Unauthorised access | Whistleblower identity disclosed | [ ] | Encryption, role concept | [ ] |
| Re-identification via logs | Loss of anonymity | [ ] | Web server log without IP | [ ] |
| Loss of key | Data loss | [ ] | Emergency key, backup | [ ] |
| False accusation | Reputational damage | [ ] | Assessment, confidentiality | [ ] |
| Storage too long | Breach of storage limitation | [ ] | Automatic deletion | [ ] |

## 5. Result
[Overall assessment, residual risk, consultation of the supervisory authority if needed (Art. 36 GDPR)]

Review of the DPIA: [enter date / interval]. Involved: [data protection officer, works council, IT].
