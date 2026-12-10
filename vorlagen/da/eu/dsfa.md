# Konsekvensanalyse vedrørende databeskyttelse (skabelon, art. 35 GDPR): intern indberetningsordning

Generel version efter EU-direktiv 2019/1937 – ikke tilpasset national ret.

{{organisation}} · Dato: {{datum}} · Retsorden: {{rechtsordnung}}

Denne skabelon skal gennemgås og udfyldes af organisationen og afstemmes med databeskyttelsesrådgiveren. Den erstatter ikke en egen vurdering.

## 1. Beskrivelse af behandlingen
- Formål: modtagelse og behandling af indberetninger efter direktiv (EU) 2019/1937 via {{kanal_adresse}}.
- Registrerede: whistleblowere, nævnte personer, sagsbehandlere.
- Oplysninger: indberetningens indhold, bilag, frivillige kontaktoplysninger, sagsnummer; eventuelt særlige kategorier efter art. 9 GDPR.
- Ansvarlig funktion: {{stelle}}. Sletteregel: {{loeschfrist}}

## 2. Teknisk beskrivelse (forududfyldt)
- Appen kører i {{organisation}}s eksisterende Nextcloud-installation.
- Indberetninger og bilag gemmes krypteret.
- Nøgler: opbevaringssted {{schluessel_ort}}. En nødnøgle opbevares separat.
- Appen gemmer ikke IP-adresser. Webserverens log skal konfigureres, så der ikke registreres IP-adresser [bekræft konfigurationen].
- Anonym adgang: whistlebloweren får et sagsnummer og en kode. Med dem bruger vedkommende postkassen uden konto.
- Roller: sagsbehandler (adgang til tildelte sager), stedfortræder, administrator (teknik, ingen adgang til indhold).
- Automatisk sletning, når fristen udløber.
- Adgang til sager logges.

## 3. Nødvendighed og proportionalitet
- Retsgrundlag: art. 6, stk. 1, litra c) GDPR sammenholdt med de nationale gennemførelsesbestemmelser [angiv lov].
- Dataminimering: obligatoriske felter begrænset til det nødvendige, identifikation frivillig.
- Opbevaringsbegrænsning: se sletteregel.
- Registreredes rettigheder: oplysninger efter art. 13 og 14 GDPR, begrænsninger dokumenteret.

## 4. Risici
| Risiko | Mulig følge | Sandsynlighed / alvor | Foranstaltning | Restrisiko |
|---|---|---|---|---|
| Uautoriseret adgang | Whistleblowerens identitet afsløret | [ ] | Kryptering, rollekoncept | [ ] |
| Genidentifikation via logs | Tab af anonymitet | [ ] | Webserverlog uden IP | [ ] |
| Tab af nøglen | Datatab | [ ] | Nødnøgle, sikkerhedskopi | [ ] |
| Falsk anklage | Skade på omdømme | [ ] | Vurdering, fortrolighed | [ ] |
| For lang opbevaring | Overtrædelse af opbevaringsbegrænsning | [ ] | Automatisk sletning | [ ] |

## 5. Resultat
[Samlet vurdering, restrisiko, om nødvendigt høring af tilsynsmyndigheden (art. 36 GDPR)]

Gennemgang af analysen: [angiv dato / interval]. Involverede: [databeskyttelsesrådgiver, medarbejderrepræsentation, it].
