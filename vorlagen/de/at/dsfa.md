# Datenschutz-Folgenabschätzung (Gerüst, Art. 35 DSGVO): Interne Meldestelle

{{organisation}} · Stand: {{datum}} · Rechtsordnung: {{rechtsordnung}}

Hinweis: Für die Verarbeitungen nach § 8 Abs. 1 bis 12 HSchG entfällt die Pflicht zur Datenschutz-Folgenabschätzung (§ 8 Abs. 13 HSchG). Dieses Gerüst dient einer freiwilligen Bewertung, etwa wenn das System über das HSchG hinausgeht.

Dieses Gerüst ist vom Betrieb zu prüfen, zu ergänzen und mit dem Datenschutzbeauftragten abzustimmen. Es ersetzt keine eigene Bewertung.

## 1. Beschreibung der Verarbeitung
- Zweck: Entgegennahme und Bearbeitung von Hinweisen nach dem HSchG über {{kanal_adresse}}.
- Betroffene: Hinweisgeber, genannte Personen, Bearbeiter.
- Daten: Meldungsinhalt, Anhänge, freiwillige Kontaktdaten, Fallnummer; möglicherweise besondere Kategorien nach Art. 9 DSGVO.
- Zuständige Stelle: {{stelle}}. Löschregel: {{loeschfrist}}

## 2. Technikbeschreibung (vorausgefüllt)
- Die App läuft in der vorhandenen Nextcloud-Installation von {{organisation}}.
- Meldungen und Anhänge werden verschlüsselt gespeichert.
- Schlüssel: Ablageort {{schluessel_ort}}. Ein Notfallschlüssel ist getrennt hinterlegt.
- Die App speichert keine IP-Adressen. Das Protokoll des Webservers ist so zu konfigurieren, dass keine IP-Adressen anfallen [Konfiguration bestätigen].
- Anonymer Zugang: Der Hinweisgeber erhält Fallnummer und Code. Damit nutzt er das Postfach, ohne Konto.
- Rollen: Bearbeiter (Zugriff auf zugewiesene Fälle), Vertretung, Administrator (Technik, kein Zugriff auf Inhalte).
- Automatische Löschung nach Ablauf der Frist.
- Zugriffe auf Fälle werden protokolliert.

## 3. Notwendigkeit und Verhältnismäßigkeit
- Rechtsgrundlage: Art. 6 Abs. 1 lit. c DSGVO i. V. m. § 8 HSchG.
- Datenminimierung: Pflichtangaben auf das Nötige beschränkt, Identifizierung freiwillig.
- Speicherbegrenzung: siehe Löschregel.
- Betroffenenrechte: Informationen nach Art. 13 und 14 DSGVO, Einschränkungen dokumentiert.

## 4. Risiken
| Risiko | Mögliche Folge | Eintritt / Schwere | Maßnahme | Restrisiko |
|---|---|---|---|---|
| Unbefugter Zugriff | Identität des Hinweisgebers offen | [ ] | Verschlüsselung, Rollenkonzept | [ ] |
| Re-Identifizierung über Protokolle | Wegfall der Anonymität | [ ] | Webserver-Log ohne IP | [ ] |
| Verlust des Schlüssels | Datenverlust | [ ] | Notfallschlüssel, Sicherung | [ ] |
| Falsche Verdächtigung | Rufschaden | [ ] | Prüfung, Vertraulichkeit | [ ] |
| Zu lange Speicherung | Verstoß gegen Speicherbegrenzung | [ ] | automatische Löschung | [ ] |

## 5. Ergebnis
[Gesamtbewertung, Restrisiko, ggf. Konsultation der Aufsichtsbehörde (Art. 36 DSGVO)]

Überprüfung der DSFA: [Datum / Turnus eintragen]. Beteiligt: [Datenschutzbeauftragte(r), Betriebsrat, IT].
