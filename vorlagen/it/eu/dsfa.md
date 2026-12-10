# Valutazione d'impatto sulla protezione dei dati (schema, art. 35 GDPR): ufficio interno di segnalazione

Versione generale ai sensi della direttiva (UE) 2019/1937 – non adattata al diritto nazionale.

{{organisation}} · Data: {{datum}} · Ordinamento giuridico: {{rechtsordnung}}

Questo schema deve essere verificato e completato dall'organizzazione e concordato con il responsabile della protezione dei dati. Non sostituisce una valutazione propria.

## 1. Descrizione del trattamento
- Finalità: ricezione e gestione delle segnalazioni ai sensi della direttiva (UE) 2019/1937 tramite {{kanal_adresse}}.
- Interessati: segnalanti, persone citate, gestori dei casi.
- Dati: contenuto della segnalazione, allegati, recapiti volontari, numero del caso; eventualmente categorie particolari ai sensi dell'art. 9 GDPR.
- Funzione responsabile: {{stelle}}. Regola di cancellazione: {{loeschfrist}}

## 2. Descrizione tecnica (precompilata)
- L'app funziona nell'installazione Nextcloud esistente di {{organisation}}.
- Segnalazioni e allegati sono conservati in forma cifrata.
- Chiavi: luogo di conservazione {{schluessel_ort}}. Una chiave di emergenza è conservata separatamente.
- L'app non memorizza indirizzi IP. Il registro del server web deve essere configurato in modo da non registrare indirizzi IP [confermare la configurazione].
- Accesso anonimo: il segnalante riceve un numero del caso e un codice. Con questi usa la casella senza account.
- Ruoli: gestore del caso (accesso ai casi assegnati), sostituto, amministratore (tecnica, senza accesso ai contenuti).
- Cancellazione automatica alla scadenza del termine.
- Gli accessi ai casi sono registrati.

## 3. Necessità e proporzionalità
- Base giuridica: art. 6, par. 1, lett. c) GDPR in combinazione con le disposizioni nazionali di recepimento [indicare la legge].
- Minimizzazione dei dati: campi obbligatori limitati al necessario, identificazione facoltativa.
- Limitazione della conservazione: vedere la regola di cancellazione.
- Diritti degli interessati: informazioni ai sensi degli artt. 13 e 14 GDPR, limitazioni documentate.

## 4. Rischi
| Rischio | Possibile conseguenza | Probabilità / gravità | Misura | Rischio residuo |
|---|---|---|---|---|
| Accesso non autorizzato | Identità del segnalante rivelata | [ ] | Cifratura, concetto di ruoli | [ ] |
| Reidentificazione tramite registri | Perdita dell'anonimato | [ ] | Registro del server web senza IP | [ ] |
| Perdita della chiave | Perdita di dati | [ ] | Chiave di emergenza, backup | [ ] |
| Falsa accusa | Danno reputazionale | [ ] | Valutazione, riservatezza | [ ] |
| Conservazione troppo lunga | Violazione della limitazione della conservazione | [ ] | Cancellazione automatica | [ ] |

## 5. Risultato
[Valutazione complessiva, rischio residuo, se necessario consultazione dell'autorità di controllo (art. 36 GDPR)]

Riesame della valutazione: [indicare data / intervallo]. Coinvolti: [responsabile della protezione dei dati, rappresentanza dei lavoratori, IT].
