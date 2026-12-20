# IG API — Instagram Story Publisher

Narzędzie CLI w PHP, które codziennie generuje zestaw Story (1080×1920 px) z danych z publicznych API i publikuje je na Instagramie przez Meta Graph API. Wyniki trafiają też na stronę [swagnar.dev](https://swagnar.dev).

| Slajd | Co pokazuje |
|---|---|
| **GAZA** | Dzienny raport ofiar z Tech for Palestine |
| **ŚWIAT** | Losowe pluginy: Bitcoin, populacja, trzęsienia ziemi, ceny prądu, klimat, kursy walut i inne |
| **KOSMOS** | Asteroidy z wczoraj + losowo: Curiosity, starty rakiet, ISS, Voyagery, planety |
| **POLSKA** | Mapa pogody + losowo: polskie gry na Steamie, loty nad Polską, grzyby, pociągi |
| **Y2Q** | Tylko w niedziele: CVE i prognoza złamania szyfrowania przez komputer kwantowy |

Kolejność i harmonogram slajdów ustala `stories.json`, a ich wygląd pliki JSON w `slides/` i `plugins/`.

## Wymagania

- PHP 8.1+ (`gd`, `curl`, `mbstring`) i Composer
- Konto Instagram Business z aplikacją Meta
- Klucz [NASA API](https://api.nasa.gov/)

## Uruchomienie

```bash
composer install
cp .env.example .env      # uzupełnij IG_ID, PAGE_ACCESS_TOKEN, NASA_API_KEY
php run.php               # bez DEBUG=false w .env nic nie jest publikowane
```

- `php token.php 'KRÓTKI_TOKEN'` — generuje niewygasający token strony Meta i zapisuje go w `.env`
- `composer admin` — lokalny edytor slajdów z podglądem na http://127.0.0.1:8080
- **Wdróż** w edytorze albo `./deploy.sh` — wdrożenie na serwer (adres przez zmienną `SSH_HOST`). Kod idzie zawsze, a ustawienia (`stories.json`, `slides/`, `plugins/`) łączą się pole po polu: Twoje zmiany idą na produkcję, zmiany z panelu na produkcji zostają i trafiają do lokalnej kopii. Pyta tylko, gdy to samo pole zmieniono w obu miejscach.
- **⇣ Z produkcji** w edytorze albo `./deploy.sh --pull` — pobiera zmiany z panelu na produkcji. Edytor robi to sam przy starcie.

## Struktura

```
run.php        # punkt wejścia
slides/        # slajdy opisane w JSON
plugins/       # wygląd pluginów w JSON
src/           # moduły, pluginy (dane), komponenty layoutu, publikacja
admin/         # lokalny edytor
web/           # strona swagnar.dev
```
