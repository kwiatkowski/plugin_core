# MK Core

Rdzeń projektów WordPress (must-use plugin). Zbiera wspólne funkcje w moduły; kolejne funkcje dokładają
dodatki (`mk-core-*`), bez zmian w samym rdzeniu.

## Wymagania

- PHP 8.1+, WordPress 6.5+
- Instalacja w `wp-content/mu-plugins/mk-core/` (w Bedrocku `web/app/mu-plugins/mk-core/`, ładuje go
  `bedrock-autoloader`; w zwykłym WordPressie potrzebny jest plik ładujący w `mu-plugins/`)

## Budowa

```
mk-core/
├── mk-core.php                 nagłówek pluginu, stałe CORE_*, start na plugins_loaded
├── src/
│   ├── autoload.php            autoloader PSR-4 dla przestrzeni nazw MKCore\
│   ├── Plugin.php              jądro: rejestr modułów, boot, ścieżki i URL-e
│   ├── Contracts/Module.php    interfejs modułu (id(), boot())
│   ├── Support/Package.php     dane motywu/pluginu z nagłówka pliku
│   ├── Support/DevErrorReporting.php  lokalnie (WP_ENV=development) bez ostrzeżeń „Deprecated”
│   └── Modules/
│       ├── Dashboard/          widget „Informacje o serwisie” w kokpicie
│       ├── Login/              logowanie pod własnym adresem zamiast wp-login.php
│       ├── Report/             raport strony do listy projektów (wp-plugin-projects)
│       └── Users/              ostatnia aktywność użytkowników (online)
├── views/                      szablony HTML modułów
└── assets/css/                 style panelu
```

## Moduły rdzenia

| Id | Co robi |
| --- | --- |
| `dashboard` | Widget w kokpicie: domena strony, sekcja Moduły (moduły z zakładką, kropka stanu, link do ustawień), motyw, plugin projektu, MK Core, środowisko (`WP_ENV`), status aktualizacji WordPressa i wtyczek, użytkownicy, wersja PHP |
| `general` | Druga zakładka „Ustawienia ogólne” (po Przeglądzie) – globalne ustawienia: włączanie funkcji działających w tle (`dashboard`, `env-switcher`, `scroll-top`, `forms-slack`, `hardening`, `update` – wyłączone nie startują; wyłączony `general` wyłącza je wszystkie) i pliki SVG (tylko administratorzy, każdy plik czyszczony ze skryptów przy wgrywaniu, podgląd w bibliotece mediów) |
| `settings` | Ustawienia → MK Core w zakładkach – Przegląd: opis wtyczki, moduły ze stanem (działa / wyłączony i dlaczego) i wszystkie ustawienia w zablokowanych polach – wartość i skąd pochodzi (`.env`, stała, filtr, wykryte, domyślnie); sekrety częściowo. Tylko podgląd (poza przełącznikami modułów na górze); link w stopce widgetu. Menu „Synchronizacja” obok zakładek: kod do skopiowania i wklejenia (inne środowisko, inny projekt; `MKCORE1-` + base64url z gzip JSON-a) całości albo jednej zakładki – zakres wybiera się na górze menu (Całość / bieżąca zakładka, gdy ma ustawienia – domyślnie ona); przy imporcie z zakresem Całość zakres wyznacza wklejony kod, wysyłka na inne środowiska (jedno albo wszystkie) i pobranie z nich – `admin-ajax.php` (akcja `mk_core_sync`, przechodzi przez Basic Auth stage) z podpisem HMAC wspólnego `CORE_SYNC_KEY` z `.env`, ważnym 5 minut; z serwera nie da się wysłać na development. Przenoszone jest tylko to, co zapisano w panelu. Zakładki przełączają się bez przeładowania (treść wszystkich jest na stronie, wskaźnik przejeżdża, adres i Wstecz działają – `assets/js/tabs.js`). Formularze zakładek zapisują się bez przeładowania (AJAX `mk_core_save_module`), komunikaty to dymek po prawej (`assets/js/notice.js`). Przegląd → Moduły: cztery moduły – Ustawienia ogólne, Logowanie, Użytkownicy, Raport – każdy z przełącznikiem, opisem, stanem, „Otwórz” do zakładki, „Szczegóły” z ustawieniami. Moduł z zakładką ma ją z ikoną – wyszarzoną i nieklikalną, gdy jest wyłączony; przełącznik zapisuje się od razu (AJAX `mk_core_addons`, `assets/js/addons.js`) i odblokowuje / blokuje zakładkę bez przeładowania. Wyłączone `general` / `report`: opcja `mk_core_off` – są zarejestrowane, ale nie startują. Filtr `mk_core/settings/capability` |
| `report` | Zakładka Raport (ostatnia): stan wysyłki, „Wyślij teraz” na produkcji, raport w kartach i surowy JSON. Raport strony do listy projektów ([wp-plugin-projects](https://github.com/kwiatkowski/wp-plugin-projects)) – niżej |
| `env-switcher` | Przełącznik środowisk w pasku administratora: kolorowa plakietka (PRODUCTION czerwona, STAGING pomarańczowa, DEVELOPMENT zielona – nazwy jak `WP_ENV`), menu w stałej kolejności production → staging → development z tym samym adresem na innym środowisku i przejściem strona ↔ panel; `[STAGING]`/`[DEVELOPMENT]` w tytule karty i kropka na faviconie; Alt+1/2/3, Alt+0. Widzą go tylko administratorzy z `ENV_SWITCHER_USERS` – oni nie dostają już komunikatu Bedrocka o wyłączonym indeksowaniu (filtr `roots/bedrock/disallow_indexing_admin_notice`); wyłączony bez `ENV_URLS` |
| `scroll-top` | „Przewiń do góry” na stronie: okrągły przycisk w prawym dolnym rogu (po 200 px) – podczas przewijania pierścień postępu i procenty, chwilę po zatrzymaniu strzałka; kliknięcie płynnie do góry. Włączany w Ustawieniach ogólnych (Funkcje), tam też kolor (pusto – kolor linków motywu). Nie w panelu i nie na zaślepce Trybu strony; motyw może ustawić `--mk-scroll-top-color`, `--mk-scroll-top-bg`, `--mk-scroll-top-offset`; filtr `mk_core/scroll_top/show` |
| `users` | Rejestrowany przez dodatek Użytkownicy (`accounts`): zapisuje ostatnią aktywność zalogowanych (`mk_core_last_seen`, najwyżej raz na minutę) – liczba online w widgecie i raporcie |

## Moduły z katalogu addons/

Część modułów leży w `addons/{id}/addon.php` – ich kod wczytuje się tylko wtedy, gdy są włączone: Ustawienia →
MK Core → Przegląd → Moduły albo `CORE_ADDONS=login,…` w `.env` (blokuje wybór w panelu). Dopóki niczego nie wybrano, włączone
są te, których hook z nagłówka `Auto:` jest używany.

```php
<?php
/**
 * Addon Name: Logowanie
 * Description: …
 * Icon: lock                  (dashicon zakładki, bez „dashicons-”; domyślnie admin-plugins)
 * Auto: mk_core/login/slug
 */

add_action('mk_core/register', static function (\MKCore\Plugin $core): void {
    $core->register(new \MKCore\Addons\Login\Login());
});
```

Klasy `MKCore\Addons\{Nazwa}\…` wczytują się z `addons/{nazwa}/src/…`. Moduł z ustawieniami implementuje
`Contracts\Configurable` (`fields()` – opis pól: `text`, `slug`, `url`, `image`, `color`, `checkbox`, `textarea`;
opcjonalnie `env` – wartość z `.env` wygrywa i blokuje pole, `section` – pola z tą samą sekcją są w jednej karcie z tym tytułem; `sections()` – opis każdej karty, wtedy zakładka nie pokazuje listy z `about()`); wartości:
`Settings::get($this, 'klucz')` (kolejność: `.env`, stała, zapis z panelu – opcja `mk_core_{id}`, domyślna).
`Contracts\Describes` – nazwa, opis i stan do przeglądu; `renderTab()` – własna część zakładki nad polami. Każdy dodatek ma zakładkę (z ikoną z nagłówka `Icon:`), aktywną, gdy jest włączony i ma pola albo `renderTab()`.

| Moduł | Co robi |
| --- | --- |
| `login` | Ochrona logowania: jeden wspólny komunikat błędu (filtr `login_errors`, nie zdradza, czy login istnieje); własny adres logowania (`/panel/`) zamiast `wp-login.php` – tylko pole w panelu (nie `.env`), do pierwszego zapisu z filtra `mk_core/login/slug`; wygląd strony logowania (logo, kolory, nowoczesny wygląd formularza zamiast WordPressa (pola, przycisk, checkbox, karta), dodatkowe style z edytorem kodu (nadpisują wszystko)); pokazywanie / ukrywanie elementów pod formularzem (przypominanie hasła, link powrotu do strony, link do polityki prywatności, wybór języka); język strony logowania: przy ukrytej liście języków – z przeglądarki (`Accept-Language`, spośród zainstalowanych), a gdy go tam nie ma – język strony; przy pokazanej wybiera odwiedzający; sesja: dni z „Zapamiętaj mnie” i bez, przedłużanie sesji przy każdym odświeżeniu (najwyżej raz na minutę, bez AJAX) dla wybranych ról (domyślnie administrator) z maksymalnym czasem od zalogowania |
| `accounts` | Użytkownicy: lista kont (administratorzy na górze) z rolą, datą rejestracji, ostatnią aktywnością (moduł `users`, rejestrowany razem z tym dodatkiem), przełącznik „Ochrona kont” (moduł `account-guard`, też rejestrowany przez ten dodatek), liczbą aktywnych sesji i 2FA (Wordfence, Two Factor); przycisk „Wyloguj wszystkich” (wszyscy poza bieżącą sesją klikającego); id inne niż `users`, bo to moduł rdzenia |

## Hooki

| Hook | Typ | Do czego |
| --- | --- | --- |
| `mk_core/register` | akcja `(Plugin $core)` | rejestracja modułów |
| `mk_core/modules` | filtr `(Module[] $modules)` | wyłączenie lub podmiana modułów przed startem |
| `mk_core/booted` | akcja `(Plugin $core)` | wszystkie moduły wystartowały |
| `mk_core/dashboard/packages` | filtr `(Package[] $packages)` | karty w widgecie – dodatek może dołożyć swoją |
| `mk_core/dashboard/capability` | filtr `(string)` | kto widzi widget (domyślnie `manage_options`) |
| `mk_core/login/slug` | filtr `(string)` | adres logowania modułu `login`, dopóki nie zapisano go w panelu (np. `fn () => 'panel'` w pluginie projektu) |
| `mk_core/report/enabled` | filtr `(bool)` | czy strona wysyła raport do listy projektów (domyślnie tylko produkcja) |
| `mk_core/report/base` | filtr `(string)` | strona listy, do której idzie ścieżka z `PROJECTS_REPORT_URL` (domyślnie `https://kwiatkowski.co`) |
| `mk_core/env/urls` | filtr `(array)` | środowiska `[env => adres]` modułu `env-switcher` (z `ENV_URLS`) |
| `mk_core/env/current` | filtr `(string)` | środowisko tej strony: `production`, `staging`, `development` (z adresu, inaczej z `WP_ENV`) |
| `mk_core/env/users` | filtr `(string[])` | loginy, które widzą przełącznik (z `ENV_SWITCHER_USERS`) |
| `mk_core/users/online_window` | filtr `(int)` | ile sekund od ostatniej aktywności liczy się jako online (domyślnie `300`) |
| `mk_core/dashboard/project_plugin_prefix` | filtr `(string)` | zapasowe wykrywanie pluginu projektu po początku nazwy (domyślnie `_THEME`) |

## Raport strony (moduł `report`)

Wysyła `POST https://kwiatkowski.co/wp-json/projects/v1/report` z nagłówkiem `Authorization: Bearer {token}` (i `X-Projects-Token`, gdy hosting
obcina `Authorization`): PHP, wersję WordPressa, motyw (i rodzica), Bedrock, Wordfence, ACF, MI Modal, multisite,
użytkowników (liczba, role, online – z modułu `users`) i wszystkie wtyczki (aktywna czy nie, must-use, wersja czekająca
na aktualizację – z testu aktualizacji WordPressa), z liczbą wtyczek do aktualizacji.

Konfiguracja – stała albo zmienna środowiska (w Bedrocku `.env`), bez tokenu moduł nic nie robi:

```
PROJECTS_REPORT_URL=/wp-json/projects/v1/report   # opcjonalnie – ścieżka na stronie listy albo pełny adres
PROJECTS_REPORT_TOKEN=…                          # w liście projektów: projekt → Raport → token
```

Ścieżka trafia na stronę listy – `https://kwiatkowski.co` (filtr `mk_core/report/base`); pełny adres (`https://…`)
idzie bez zmian.

Raportuje tylko produkcja (`WP_ENV=production`; filtr `mk_core/report/enabled`): raz dziennie przez WP-Cron, minutę po
aktualizacji WordPressa, wtyczek i zmianie motywu, i przy każdym `wp projects-report` (`--dry-run` – tylko pokaż,
`--force` – także poza produkcją). Komenda wypisuje tabelę projektów: zielony ✓ – ten, który raport
zaktualizował (z tym, co zmienił – pola projektu, wersje wtyczek, nowe i usunięte wtyczki, liczba użytkowników),
czerwony ✗ – pozostałe, z czasem ich ostatniego raportu. Częściej – z crona
systemowego, np. co 5 minut (`--quiet` – bez wypisywania):

```
*/5 * * * * cd /ścieżka/do/projektu && wp projects-report --quiet
```

## Skan Wordfence z raportu

Raport (moduł `report`, na produkcji) uruchamia skan Wordfence, gdy ostatni mówi niewiele: nie było skanu, ostatni jest
starszy niż 3 dni albo skan znalazł problemy, a od tamtej pory zmieniła się wersja WordPressa, wtyczki lub motywu – porównywana przy każdym raporcie, więc także po Composerze (nowy skan
zamyka to, co zmiana naprawiła). Najwyżej raz na dobę, nigdy podczas trwającego skanu i nigdy na projekcie zawieszonym na liście (lista mówi to w odpowiedzi na raport – opcja `mk_core_project_suspended`). Raport tylko dodaje skan do
WP-Cron (`mk_core/wordfence/scan`) – Wordfence startuje go zapytaniem strony do samej siebie, osobno
(`Modules\Report\WordfenceScan`, podpięty w module `hardening`).

## Plugin projektu

Struktura konkretnego serwisu (typy treści, taksonomie, ustawienia, pola ACF) trzymana poza motywem,
żeby zmiana motywu jej nie ruszała. MK Core pokazuje go w widgecie, gdy ma w nagłówku:

```php
/*
 * Plugin Name: kwiatkowski.co – Serwis
 * Core Role: project
 */
```

Konwencja nazw: katalog i plik `{projekt}-site/{projekt}-site.php`.

## Dodatek – przykład

Osobny plugin, np. `mu-plugins/mk-core-forms/mk-core-forms.php`:

```php
<?php
/*
 * Plugin Name: MK Core – Forms
 * Version: 2026.10.19
 * Author: Marcin Kwiatkowski
 */

namespace MKCoreForms;

use MKCore\Contracts\Module;
use MKCore\Plugin;
use MKCore\Support\Package;

final class Forms implements Module
{
    public function id(): string
    {
        return 'forms';
    }

    public function boot(): void
    {
        // add_action(...), add_filter(...)
    }
}

add_action('mk_core/register', function (Plugin $core) {
    $core->register(new Forms());
});

// własna karta w widgecie kokpitu
add_filter('mk_core/dashboard/packages', function (array $packages) {
    $packages[] = Package::fromPluginFile(__FILE__, 'Dodatek');

    return array_filter($packages);
});
```

## Wersjonowanie

Wersja w formacie daty `RRRR.MM.DD` – w nagłówku `mk-core.php` i w stałej `CORE_VERSION`.

## Powiadomienia z formularzy na Slacka

Moduł `forms-slack`: każde wysłanie formularza Contact Form 7 (wysłany, błąd; spam – tylko z filtrem
`mk_core/slack/notify_spam`) trafia na kanał strony: ikona i nazwa strony, adres formularza, „Formularz: nazwa” ze statusem (zielony ptaszek / czerwony krzyżyk), pola jako „Etykieta: wartość” z polskimi nazwami, wiadomość jako cytat, zgody w jednej linii. Akcja `mk_core/form_submitted` dostaje `url`, `title`, `fields`, `message`.
Webhook w `.env` (osobny dla każdego środowiska):

```
SLACK_HOOK='https://hooks.slack.com/services/…'
# opcjonalnie: SLACK_RECIPIENT (ID osoby oznaczanej przy błędzie)
```

Test: `wp mk-core slack-test`.

## Przełącznik środowisk (moduł `env-switcher`)

W `.env` każdej instalacji (lokalnie, na stage i na produkcji ta sama linia), kolejność dowolna:

```
ENV_URLS='production=https://example.com,staging=https://stage.example.com,development=https://example.local'
ENV_SWITCHER_USERS='login1,login2'
```

Nazwy środowisk to wartości `WP_ENV`; starsze skróty `prod`, `stage`, `local` nadal działają.

Przełącznik (plakietka, menu, `[STAGING]`/`[DEVELOPMENT]` w tytule karty) widzą tylko administratorzy, których login jest
w `ENV_SWITCHER_USERS` – bez tej linii nikt.

Środowisko bieżące moduł rozpoznaje po adresie strony (inaczej po `WP_ENV`). Menu ma zawsze kolejność production,
staging, development; pozycja prowadzi do tego samego adresu (strona, ekran panelu, edycja wpisu – ID są takie same po synchronizacji
bazy). Przy każdym adresie jest ikona kopiowania (kopiuje adres środowiska, menu zostaje otwarte). Widoczny tylko dla
zalogowanych z paskiem administratora.

Kolory: production `#d63638`, staging `#e08a1e`, development `#3c8b3c` – te same w plakietce widgetu w kokpicie.
