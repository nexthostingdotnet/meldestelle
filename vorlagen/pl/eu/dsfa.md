# Ocena skutków dla ochrony danych (szkielet, art. 35 RODO): wewnętrzny punkt zgłoszeń

Wersja ogólna zgodna z dyrektywą UE 2019/1937 – nie dostosowana do prawa krajowego.

{{organisation}} · Data: {{datum}} · Porządek prawny: {{rechtsordnung}}

Ten szkielet musi zostać sprawdzony i uzupełniony przez organizację oraz uzgodniony z inspektorem ochrony danych. Nie zastępuje własnej oceny.

## 1. Opis przetwarzania
- Cel: przyjmowanie i rozpatrywanie zgłoszeń na podstawie dyrektywy (UE) 2019/1937 przez {{kanal_adresse}}.
- Osoby, których dane dotyczą: sygnaliści, osoby wymienione, osoby rozpatrujące zgłoszenia.
- Dane: treść zgłoszenia, załączniki, dobrowolne dane kontaktowe, numer sprawy; możliwe szczególne kategorie danych z art. 9 RODO.
- Odpowiedzialna funkcja: {{stelle}}. Zasada usuwania: {{loeschfrist}}

## 2. Opis techniczny (wstępnie wypełniony)
- Aplikacja działa w istniejącej instalacji Nextcloud organizacji {{organisation}}.
- Zgłoszenia i załączniki są przechowywane w formie zaszyfrowanej.
- Klucze: miejsce przechowywania {{schluessel_ort}}. Klucz awaryjny jest przechowywany oddzielnie.
- Aplikacja nie zapisuje adresów IP. Dziennik serwera WWW należy skonfigurować tak, aby nie rejestrował adresów IP [potwierdzić konfigurację].
- Dostęp anonimowy: sygnalista otrzymuje numer sprawy i kod. Za ich pomocą korzysta ze skrzynki bez konta.
- Role: osoba rozpatrująca (dostęp do przydzielonych spraw), zastępca, administrator (technika, bez dostępu do treści).
- Automatyczne usuwanie po upływie terminu.
- Dostęp do spraw jest rejestrowany.

## 3. Konieczność i proporcjonalność
- Podstawa prawna: art. 6 ust. 1 lit. c RODO w związku z przepisami krajowymi wdrażającymi dyrektywę [wpisać ustawę].
- Minimalizacja danych: pola obowiązkowe ograniczone do niezbędnych, identyfikacja dobrowolna.
- Ograniczenie przechowywania: zob. zasada usuwania.
- Prawa osób, których dane dotyczą: informacje z art. 13 i 14 RODO, ograniczenia udokumentowane.

## 4. Ryzyka
| Ryzyko | Możliwa konsekwencja | Prawdopodobieństwo / waga | Środek | Ryzyko szczątkowe |
|---|---|---|---|---|
| Nieuprawniony dostęp | Ujawnienie tożsamości sygnalisty | [ ] | Szyfrowanie, koncepcja ról | [ ] |
| Reidentyfikacja przez dzienniki | Utrata anonimowości | [ ] | Dziennik serwera WWW bez IP | [ ] |
| Utrata klucza | Utrata danych | [ ] | Klucz awaryjny, kopia zapasowa | [ ] |
| Fałszywe oskarżenie | Szkoda dla reputacji | [ ] | Ocena, poufność | [ ] |
| Zbyt długie przechowywanie | Naruszenie zasady ograniczenia przechowywania | [ ] | Automatyczne usuwanie | [ ] |

## 5. Wynik
[Ocena ogólna, ryzyko szczątkowe, w razie potrzeby konsultacja z organem nadzorczym (art. 36 RODO)]

Przegląd oceny: [wpisać datę / odstęp]. Uczestnicy: [inspektor ochrony danych, przedstawicielstwo pracowników, IT].
