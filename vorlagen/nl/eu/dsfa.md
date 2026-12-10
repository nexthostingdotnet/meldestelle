# Gegevensbeschermingseffectbeoordeling (kader, art. 35 AVG): intern meldpunt

Algemene versie volgens Richtlijn (EU) 2019/1937 – niet aangepast aan nationaal recht.

{{organisation}} · Datum: {{datum}} · Rechtsorde: {{rechtsordnung}}

Dit kader moet door de organisatie worden gecontroleerd en aangevuld en met de functionaris voor gegevensbescherming worden afgestemd. Het vervangt geen eigen beoordeling.

## 1. Beschrijving van de verwerking
- Doel: ontvangst en behandeling van meldingen op grond van Richtlijn (EU) 2019/1937 via {{kanal_adresse}}.
- Betrokkenen: melders, genoemde personen, behandelaars.
- Gegevens: inhoud van de melding, bijlagen, vrijwillige contactgegevens, dossiernummer; mogelijk bijzondere categorieën volgens art. 9 AVG.
- Verantwoordelijke functie: {{stelle}}. Verwijderregel: {{loeschfrist}}

## 2. Technische beschrijving (vooraf ingevuld)
- De app draait in de bestaande Nextcloud-installatie van {{organisation}}.
- Meldingen en bijlagen worden versleuteld opgeslagen.
- Sleutels: bewaarlocatie {{schluessel_ort}}. Een noodsleutel wordt apart bewaard.
- De app slaat geen IP-adressen op. Het logboek van de webserver moet zo worden ingesteld dat geen IP-adressen worden vastgelegd [configuratie bevestigen].
- Anonieme toegang: de melder ontvangt een dossiernummer en een code. Daarmee gebruikt hij of zij de mailbox zonder account.
- Rollen: behandelaar (toegang tot toegewezen dossiers), vervanger, beheerder (techniek, geen toegang tot inhoud).
- Automatische verwijdering na afloop van de termijn.
- Toegang tot dossiers wordt gelogd.

## 3. Noodzaak en evenredigheid
- Rechtsgrond: art. 6, lid 1, onder c) AVG in samenhang met de nationale uitvoeringsbepalingen [wet invullen].
- Gegevensminimalisatie: verplichte velden beperkt tot het noodzakelijke, identificatie vrijwillig.
- Opslagbeperking: zie verwijderregel.
- Rechten van betrokkenen: informatie volgens art. 13 en 14 AVG, beperkingen gedocumenteerd.

## 4. Risico's
| Risico | Mogelijk gevolg | Kans / ernst | Maatregel | Restrisico |
|---|---|---|---|---|
| Onbevoegde toegang | Identiteit van melder bekend | [ ] | Versleuteling, rollenconcept | [ ] |
| Heridentificatie via logboeken | Verlies van anonimiteit | [ ] | Webserverlogboek zonder IP | [ ] |
| Verlies van de sleutel | Gegevensverlies | [ ] | Noodsleutel, back-up | [ ] |
| Valse beschuldiging | Reputatieschade | [ ] | Beoordeling, vertrouwelijkheid | [ ] |
| Te lange bewaring | Schending van opslagbeperking | [ ] | Automatische verwijdering | [ ] |

## 5. Resultaat
[Algemene beoordeling, restrisico, zo nodig raadpleging van de toezichthoudende autoriteit (art. 36 AVG)]

Herziening van de beoordeling: [datum / interval invullen]. Betrokken: [functionaris voor gegevensbescherming, ondernemingsraad, IT].
