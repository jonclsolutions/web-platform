<!--
  @file CODE_STANDARDS.md
  @path docs/CODE_STANDARDS.md
  @project JS web-platform
  @author JS
  @created 2026
  @description The binding code standards of the repository (in Czech): principles, file headers
    and comments, naming, module boundaries, the shared building blocks to use instead of new code,
    the rules of the API and of the frontend, security and GDPR, testing, documentation and
    delivery. Written from the code as it is (12/2026); the detailed guides it links are part of it.
  @dependencies docs/code_documentation/*.json (DOCS templates), docs/README.md and
    the guides in docs/ it links
-->

# Standardy kódu – JS web-platform

Tato pravidla platí pro **každou změnu** v repozitáři – nový kód, opravy, testy, skripty
i dokumentaci – pro lidi i pro AI asistenty. Změna, která pravidlo porušuje, není hotová.
Když se kód a tento dokument rozcházejí, oprav jedno z nich ve stejné změně; rozdíl nikdy
nenechávej potichu.

Obsah:
[1 Zásady](#1-zásady) ·
[2 Hlavičky souborů a komentáře](#2-hlavičky-souborů-a-komentáře) ·
[3 Pojmenování](#3-pojmenování) ·
[4 Architektura a hranice modulů](#4-architektura-a-hranice-modulů) ·
[5 Sdílené stavební bloky](#5-sdílené-stavební-bloky--používej-nekopíruj) ·
[6 API (Laravel)](#6-api-laravel) ·
[7 Frontend (Angular)](#7-frontend-angular) ·
[8 Bezpečnost a GDPR](#8-bezpečnost-a-gdpr) ·
[9 Testování](#9-testování) ·
[10 Texty, manuál, changelog](#10-texty-manuál-changelog) ·
[11 Git a odevzdání](#11-git-a-odevzdání) ·
[12 Definition of done](#12-definition-of-done) ·
[Příloha A – automaticky hlídaná pravidla](#příloha-a--automaticky-hlídaná-pravidla) ·
[Příloha B – známé odchylky](#příloha-b--známé-odchylky)

Podrobné průvodce, které jsou součástí těchto standardů:

| Téma | Průvodce |
|---|---|
| CSS, tokeny, vzhledy, kam patří styl | [docs/frontend/css.md](frontend/css.md) |
| Texty administrace (i18n admin UI) | [docs/frontend/admin-i18n.md](frontend/admin-i18n.md) |
| Hodnoty výčtů a texty v builderech | [docs/frontend/builders-enums-i18n.md](frontend/builders-enums-i18n.md) |
| Texty veřejných stránek (runtime překlady) | [docs/api/public-translations.md](api/public-translations.md) |
| Manuál administrace (knowledge base) | [docs/api/knowledge-base.md](api/knowledge-base.md) |
| Nová aplikace | [docs/new-app.md](new-app.md) |
| Spouštění testů | [docs/testing/unit-tests.md](testing/unit-tests.md) |
| Ruční regrese před vydáním | [docs/testing/regression-tests.md](testing/regression-tests.md) |
| Formát odpovědí API | [docs/api/response-format.md](api/response-format.md) |
| Nástěnky modulů (data API a sdílené části) | [docs/api/dashboard.md](api/dashboard.md), [docs/frontend/dashboards.md](frontend/dashboards.md) |
| Bezpečnostní a GDPR pravidla platformy | [docs/security.md](security.md) |
| Architektura, core a aplikace | [docs/architecture.md](architecture.md) |
| Design veřejného webu | [docs/apps/web/design.md](apps/web/design.md) |
| Provoz, nasazení, servery | [docs/deploy/](deploy/) – rozcestník [docs/README.md](README.md) |

---

## 1. Zásady

1. **Produkční kvalita od prvního řádku.** Každá změna se píše, jako by zítra šla k platícímu
   klientovi: validovaný vstup, kontrola oprávnění, limity, ošetření chyb, testy, texty ve všech
   jazycích, dokumentace. Žádné „dočasné“ zkratky, žádná ponechaná TODO.
2. **Bezpečně a podle práva ve výchozím stavu.** Nejmenší nutná oprávnění, minimalizace dat a právo
   EU (GDPR, ePrivacy) jsou požadavky, ne volby (§8). Vše, co posílá e-maily zaměstnancům, sleduje
   nebo sdílí data, je **opt-in a ve výchozím stavu vypnuté**.
3. **Nejdřív přemýšlej, pak piš.** Pojmenuj předpoklady; když jde zadání číst dvojím způsobem,
   řekni, které čtení jsi zvolil. Jednodušší řešení má přednost – když ho vidíš, řekni to.
4. **Jednoduchost.** Minimum kódu, který problém řeší: žádné spekulativní volby, žádná abstrakce
   pro jediné použití, žádné ošetření nemožných případů.
5. **Chirurgické změny.** Sahej jen na to, co úloha potřebuje; drž styl okolního kódu; uklízej
   jen to, co tvoje změna udělala nepoužívaným. Nesouvisející problémy, kterých si všimneš,
   nahlas (a oprav v samostatné změně), neopravuj je mimochodem.
6. **Nejdřív použij, pak piš.** Před napsáním komponenty, helperu nebo stylu se podívej do §5.
   Když sdílené části něco chybí, rozšiř ji (s testem) – nikdy ji nekopíruj.
7. **Ověřitelné cíle.** Každá úloha končí kontrolami, které ji dokazují (testy, build, screenshoty,
   spuštěné migrace) – „mělo by to fungovat“ není hotovo.

---

## 2. Hlavičky souborů a komentáře

Šablony DOCS jsou v [`docs/code_documentation/`](code_documentation/) (PHPDoc, JSDoc, CSS, HTML).
**Každý soubor s kódem, který projekt vlastní, začíná hlavičkou** – PHP, TypeScript, šablony,
styly, specy, migrace, seedery a skripty. Dokumentace v Markdownu leží jen v `docs/` (česky)
a má stejnou hlavičku jako HTML komentář. Komentáře v kódu jsou **jen anglicky** (citace textu
rozhraní v uvozovkách, např. „Texty rezervací“, smí být česky).

### 2.1 Hlavička

Pole: `@file` (název souboru), `@path`, `@project JS web-platform`, `@author JS`, `@created 2026`
(jen rok), `@description` (k čemu soubor je a jak funguje), `@dependencies` (co používá – třídy,
služby, jiné soubory; povinné v TS, HTML, CSS a skriptech, v PHP doporučené – šablona PHPDoc ho
nevyžaduje); volitelně `@note` (hraniční případy, rozhodnutí) a `@usage`.

`@path` se píše stejně jako u sousedních souborů složky:

| Složka | `@path` začíná | Příklad |
|---|---|---|
| `api/app`, `api/bootstrap`, `api/config`, `api/resources`, `api/routes` | složkou uvnitř `api/` | `app/Apps/Booking/Models/BookingReservation.php` |
| `api/database`, `api/tests` | `api/` | `api/tests/Apps/Web/Feature/WebMediaTest.php` |
| `erp/src`, `erp/public` | `src/`, `public/` (HTML a CSS často s úvodním `/` – obojí platí) | `src/app/apps/booking/admin/reservations/reservations.component.ts` |
| vše ostatní | kořenem repozitáře | `docs/CODE_STANDARDS.md`, `tests/module_removal/check.sh` |

**PHP** (před `namespace`):

```php
<?php

/**
 * @file BookingEventController.php
 * @path app/Apps/Booking/Http/Controllers/BookingEventController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reservation events of the administration (booking/events): the list, the detail,
 *   create and save as one whole, a new link token, delete (refused while the event has an
 *   upcoming reservation).
 * @note Every change is one log row of the reservations (no contact of a visitor).
 * @dependencies BookingEvent, SaveBookingEventRequest, BookingEventResource, LogsActivity.
 */

namespace App\Apps\Booking\Http\Controllers;
```

**TypeScript** (před importy) – stejná pole v bloku `/** … */`.

**HTML a CSS** – stejná pole s dvojtečkou (`@file:`), v `<!-- … -->` / `/* … */`:

```html
<!--
    @file: reservations.component.html
    @path: src/app/apps/booking/admin/reservations/reservations.component.html
    @project: JS web-platform
    @author: JS
    @created: 2026
    @description: Page Reservations: header with the actions, the tabs of the views, the filter
        panel, the list and the popups of a new reservation and of cancelling.
-->
```

JSON soubory komentáře mít nemůžou: dokumentuje je soubor, který je čte, průvodce v `docs/`
nebo `devNote` stránky manuálu. Soubory frameworku ponechané tak, jak je vygeneroval Laravel / Angular
(`api/config/app.php`, `bootstrap/providers.php`, `api/resources/{css,js}`, `api/vite.config.js`,
`karma.conf.js` …), a generované helpery (`_ide_helper.php`, `.phpstorm.meta.php`) jsou výjimkou.

### 2.2 Třídy, funkce, vlastnosti, styly

| Kde | Blok | Povinné |
|---|---|---|
| PHP / TS třída, Angular komponenta (před dekorátorem) | `/** … */` | `@description` (odpovědnost a místo v architektuře), `@usage` u sdílených částí, `@note` u hraničních případů |
| Každá netriviální funkce / metoda | `/** … */` | `@description` (**proč** a **jak**, ne **co**), `@param`, `@return(s)`, `@throws` (PHP) |
| Getter s náhradní hodnotou | `/** … */` | pravidlo náhrady („vlastní text, jinak sdílený klíč, jinak …“) |
| Konstanty, vlastnosti | `/** @description … */` (PHP modely: řádky `@property` pro každý sloupec, s jednotkou / zónou) | co hodnota znamená a její jednotka |
| CSS blok | `/* @module … @description … @usage … @note? */` | jeden na každý větší blok pravidel |
| HTML blok komponenty | `<!-- @component … @description … @usage … -->` | doporučeno před větším blokem, který vkládá podřízenou komponentu s nezřejmými vstupy / událostmi |

Pravidla komentářů:

- Popisuj **současný** stav. Odkaz na rozhodnutí, které za tím stojí, je vítaný
  (`(audit 2026-12-06, C5)`, `(issue #82)`); příběh, jak kód vypadal dřív, ne
  („moved from…“, „formerly…“, „new in this version“).
- V commitu žádný zakomentovaný kód, žádné `TODO` / `FIXME`, žádné `console.log` / `dd()` / `dump()`.
- Soubor, který měníš, dostane hlavičku, pokud chybí.

### 2.3 Testy

Každé `it(…)` a každý `test_…()` má blok s `@description` (chování a proč na něm záleží),
`@input` (stav a požadavek) a `@output` (co musí vyjít):

```php
/**
 * @description A language deleted from the website removes its texts from the FAQ and from the
 *   inquiry e-mail; the other languages stay.
 * @input FAQ category and e-mail subject with cz + de; WebApp::languageDeleted('de').
 * @output Both only cz.
 */
public function test_deleting_a_language_removes_its_texts(): void
```

---

## 3. Pojmenování

Všechny identifikátory jsou **anglicky**. Id aplikace je malými písmeny s pomlčkami
(`project-portal`), její PHP namespace PascalCase (`App\Apps\ProjectPortal`), prefix v databázi
snake_case (`project_portal_`).

### 3.1 API (PHP, Laravel)

| Druh | Pravidlo | Příklady |
|---|---|---|
| Model | `<Modul><Entita>`, jednotné číslo (core: `Core…`, právní: v `Models/Legal`) | `BookingReservation`, `WebFaqCategory`, `CoreRole` |
| Model logu | `<Modul>Log`, dědí z `AuditLog` | `BookingLog`, `CoreLog` |
| Controller | `<Modul><Entita>Controller` (core: `Core…Controller` v `Controllers/Api/Core`) | `BookingEventController`, `CoreMediaController` |
| Akce controlleru | `index`, `show`, `store`, `update`, `destroy`; ostatní slovesnou frází | `bulkDestroy`, `regenerateToken`, `publicStatus` |
| Form request | `Save…Request` (vytvoření + úprava) nebo `Store…Request` / `Update…Request` | `SaveBookingEventRequest` |
| API resource | `<Model>Resource` | `BookingReservationResource` |
| Support / služba | podstatné jméno toho, co je nebo dělá | `Availability`, `ReservationBooker`, `BookingRetentionSource` |
| Trait | schopnost: `…s…` / `Has…` / `With…` | `LogsActivity`, `RespondsWithData`, `HasHistory`, `WithAuthorship` |
| Metoda, proměnná | camelCase, sloveso pro akce, podstatné jméno pro hodnoty | `freeSlug()`, `withUpcomingCount()`, `$perPage` |
| Konstanta | UPPER_SNAKE; sada hodnot jako konstanty `X_…` + seznam | `STATUS_CONFIRMED`, `STATUSES`, `AUDIT_MASKED` |
| Tabulka | `<modul>_<entity>` snake_case v množném čísle (`core_`, `legal_`, `web_`, `shop_`, `project_portal_`, `js_creator_`, `js_servers_`, `booking_`, `surveys_` / `survey_`, `helpdesk_`) | `booking_reservations`, `core_record_history` |
| Sloupec | snake_case; cizí klíč `<entita>_id`; čas `…_at` (UTC); text po jazycích `…_i18n` (JSON); příznak `is_…` / `show_…` / `has_…`; otisk `…_hash` | `starts_at`, `name_i18n`, `show_footer_copyright`, `cancel_token_hash` |
| Migrace | `YYYY_MM_DD_NNNNNN_<sloveso>_<co>.php` | `2026_12_06_000006_add_show_footer_copyright_to_booking_settings.php` |
| Routa (administrace) | `<modul>/<zdroje>[/{id}[/<akce>]]`, kebab-case, množné číslo | `booking/events/{id}/link`, `booking/events/bulk-delete` |
| Routa (veřejná) | `<modul>/public/…`; core `public/…` | `booking/public/events/{ref}/availability` |
| Oprávnění | `<modul>-<stránka>-<akce>` – `view`, `create`, `update`, `delete`, `manage`; zvláštní `<modul>-view-dashboard`, `<modul>-view-logs`, `<modul>-set-maintenance-mode` | `booking-reservations-view`, `web-edit-website-update` |
| Typ události logu | snake_case, co se stalo | `event_created`, `reservation_cancelled`, `update_denied` |
| Signál okamžitých aktualizací | `<modul>.<věci>.<co_se_stalo>` | `booking.reservations.changed` |
| Pojmenovaný limit požadavků | `<modul>-<co>` | `throttle:60,1,booking-availability` |
| Konfigurace | `<App>/config.php` → `config('<id aplikace>.<klíč>')` | `config('booking.max_events')` |
| Test | `<Předmět>Test.php`, metody `test_<chování_slovy>` | `test_footer_copyright_switch` |

### 3.2 Frontend (TypeScript, Angular)

| Druh | Pravidlo | Příklady |
|---|---|---|
| Soubor | kebab-case + typ: `.component.{ts,html,css,spec.ts}`, `.service.ts`, `.config.ts` (sloupce, filtry, formulář stránky), `.models.ts` (typy + čisté helpery), `.routes.ts`, `.guard.ts`, `.directive.ts`, `<id>.app.ts` (manifest) | `reservations.component.ts`, `reservations.config.ts`, `booking.models.ts` |
| Složka | kebab-case, jedna stránka nebo komponenta na složku | `apps/booking/admin/event-detail/` |
| Třída | PascalCase + přípona typu | `ReservationsComponent`, `MyBookingMailService` |
| Selektor komponenty | `app-<modul>-<název>` (core a sdílené: `app-<název>`) | `app-booking-reservations`, `app-page-header` |
| Selektor direktivy | `[app<Název>]` | `[appHasPermission]`, `[appStickyBar]` |
| Metoda, vlastnost | camelCase; booleany `is…` / `has…` / `can…`; `Observable` končí `$` | `canSubmit`, `siteSettings$` |
| Exportovaná konstanta | UPPER_SNAKE | `RESERVATIONS_SIGNAL`, `EMBED_TOP_MARGIN` |
| Sekce textů administrace | kebab-case `<modul>-<stránka>` (core: stránka) | `booking-reservations`, `audit-log` |
| Klíč textu | snake_case; tvary množného čísla `_one`, `_few`, `_other`; klíč odvozený z id (oprávnění, modul, kód chyby) drží tvar id | `close_button`, `kind_generic`, `capacity_reservations_few`, `permission-descriptions.core-roles-view` |
| Spec | `describe('<NázevTřídy>')`, `it('<chování obyčejnými slovy>')` (anglicky) | `it('builds the page and loads the events')` |

---

## 4. Architektura a hranice modulů

Platforma je **core** s **aplikacemi** (`web`, `shop`, `project-portal`, `js-creator`,
`js-servers`, `booking`, `surveys`, `helpdesk`) – viz [docs/architecture.md](architecture.md).

```
api/app/…                      core (účty, role, nastavení, právní dokumenty, logy, média, KB, …)
api/app/Apps/<App>/            jedna aplikace: <App>App.php (manifest), routes.php, config.php,
                               Http/{Controllers,Requests,Resources,Middleware}, Models, Support,
                               Services, Mail, Database/{Migrations,Seeders}, Resources/{views,knowledge-base}
api/tests/{Unit,Feature}/Core  testy core               api/tests/Apps/<App>/  testy aplikace
erp/src/app/{admin,core,public,shared}   core frontendu
erp/src/app/apps/<id>/{admin,public}     jedna aplikace (+ manifest <id>.app.ts)
```

**Pravidla (1–4 hlídají testy – příloha A):**

1. **Aplikace smí používat core. Core nikdy nepoužívá aplikaci** – dosáhne na ně jen přes
   registry: `AppRegistry` / `AppManifest` (API, `api/config/apps.php`) a `apps.registry.ts` /
   `AppManifest` (frontend). Hook, který core potřebuje, dostane metodu manifestu
   (`retentionSources()`, `mediaSlots()`, `languageDeleted()` …) s prázdnou výchozí hodnotou.
2. **Aplikace nikdy nepoužívá jinou aplikaci.** Když nabízí něco z jiné, zeptá se registru
   (`hasApp('shop')`, `AppRegistry::app('web')`) a funguje i bez ní.
3. **Testy core nejmenují žádnou aplikaci.** Používají testovací aplikace definované v testu
   (podtřída `AppManifest` registrovaná přes `config(['apps.apps' => [...]])`, např.
   `tests/Support/Media/MediaGalleryApp.php`) nebo kteroukoli nainstalovanou aplikaci. Spec core na
   frontendu, který potřebuje skutečné aplikace, začíná `requiresApps('…')`. Aplikace smí jmenovat
   jen sada `Integration`.
4. **Každou aplikaci jde odebrat:** `bash tests/module_removal/check.sh <id>|all` musí projít
   (seznam rout, testy API, produkční build a testy frontendu bez ní).
5. Nová aplikace vzniká jen ze šablony: `bash templates/app/new-app.sh <id> "<Název>"`.

**Kam patří nový kód?**

| Je to … | Patří do |
|---|---|
| používané jednou stránkou / komponentou | složky té stránky |
| používané více stránkami jedné aplikace | aplikace (`apps/<id>/admin/…`, `App\Apps\<App>\Support`) |
| potřebné ve dvou aplikacích | core, jako obecná část (nikdy jedna aplikace neimportuje druhou) |
| hook core do aplikací | metoda `AppManifest` (API a / nebo frontend) |
| čistá logika bez Angularu / HTTP | funkce v `<modul>.models.ts` nebo `shared/utils`, třída v `Support` |
| styl | rozhodovací tabulka CSS průvodce |

---

## 5. Sdílené stavební bloky – používej, nekopíruj

### 5.1 API

| Potřebuju | Použij |
|---|---|
| Odpovědět daty | `$this->respond($resource, 201)`, `$this->respondPaginated($page, XResource::class)` (`RespondsWithData`) – nikdy holý model ani ručně stavěné `['data' => …]` |
| Záznam v odpovědi | API Resource s výslovným seznamem polí; autorství přes `WithAuthorship` |
| Validovat vstup | FormRequest; texty po jazycích `I18nText::rules()` + `I18nText::clean()` |
| Přečíst hodnotu před validací | `RequestText::of($request, 'x')` (nikdy `(string) $request->input()`) |
| Velikost stránky, řazení, hledání, filtry seznamu | `PerPage::of()`, `AppliesSafeSorting`, `Like::contains()`, `ListFilter::apply()` + `ListField` |
| Grafy / přehledy seznamu | `RespondsWithReport` (jen počty – žádné osobní údaje) |
| Import / přílohy | `HandlesImportBatches`, `HandlesAttachments`, `AttachmentPolicy`, pravidlo `AttachmentsTotalSize` |
| Časy | `AppTime::api()` (odpovědi), `AppTime::parse()` (vstup), `AppTime::display()` (e-maily), `AppTime::whereDay()` |
| Auditní log | `LogsActivity::logAction()` do modelu logu modulu; sloupce nové tabulky logu `AuditLogSchema::columns()` |
| Kdo záznam vytvořil / změnil, jeho historie | `HasAuthorship` + `Authorship::columns()` v migraci; `HasHistory` + `AppManifest::historyModels()` |
| Retence osobních údajů | `RetentionSource` registrovaný přes `retentionSources()` |
| Kalendář, upozornění, okamžité aktualizace | `AgendaSource`, `NotificationSource`, `Realtime::signal($type, $ids, AdminAudience::…)` |
| Metriky a pozornost nástěnky | `DashboardSource` (`trend()`, `derived()`, `attention()` z `DashboardContext`; logové metriky `AppLogMetrics`) |
| E-mail s texty po jazycích | podtřída `I18nEmailTemplate` |
| Média veřejných stránek, vložené prvky | `MediaStore` (+ `mediaSlots()`), `EmbedRegistry` (+ `embeds()`) |
| Jazyky, překlady, chybějící texty | `LanguageCatalog`, `LanguageRemoval`, `MissingTranslations` |
| Právní dokumenty, doklad souhlasu | `LegalDocuments` |
| Potvrzení hesla před citlivou operací | `RequiresPasswordConfirmation` |
| Základní data (oprávnění, řádky nastavení) | `ModuleBaseDataSeeder` – přidá jen to, co chybí |
| Ochrana veřejného formuláře | middleware `throttle:public-form` + `public.form:<modul>,<pole e-mailu>` (`PublicFormGuard`: captcha, honeypot, kvóta) |

### 5.2 Frontend

| Potřebuju | Použij |
|---|---|
| Volat API (administrace) | `DataHandler` – `get`, `getCollection`, `getPaginatedCollection`, `getWithMeta`, `post`, `put`, `delete`; `…Quietly`, když chybu vysvětluje komponenta sama (409, 422); `getInBackground` pro načtení na pozadí (pravidelné obnovení, nástěnky, stav v hlavičce) – bez dialogu chyby i bez celostránkového překryvu načítání |
| Volat API (veřejně) | `PublicDataService` |
| Jednotlivá CRUD volání stránky detailu | `EntityCrudService` |
| Stránku se seznamem (tabulka, filtry, stránkování, export, okno záznamu, koš) | děď z `BaseDataComponent` + `<stránka>.config.ts`; šablona ze `SHARED_UI_BUILDERS` |
| Tabulku / formulář / detail / filtr / tlačítka | `app-table-builder`, `app-form-builder`, `app-details-builder`, `app-filter-form-builder`, `app-action-menu-builder` (akce stránky), `app-row-button-builder` (záložky, filtry, přepínač zobrazení, jazyky), `app-pagination-buttons-builder`, `app-trash-table-builder`, buildery exportu / importu, `app-graph-builder` |
| Nadpis stránky, podtitulek, tlačítko nápovědy | `<app-page-header>` (sloty `[phBefore]`, `[phMeta]`, `[phSub]`; `[compact]` na telefonu) |
| Vyskakovací okno | `<app-admin-modal>` + tlačítka patičky z `modal.css` |
| Otázku / hlášku / heslo | `ConfirmDialogService.open()`, `AlertDialogService.open()`, `PasswordDialogService.open()` |
| Plovoucí ukládací lištu | `StickyBarDirective` (`appStickyBar`) |
| Zobrazit jen s oprávněním | `*appHasPermission="'perm'"`, `PermissionService.hasPermission()` |
| Nástěnku | `<app-module-dashboard>` (pozornost, trendy, poslední akce; vlastní části `<app-dashboard-list>` ve slotech) ([frontend/dashboards.md](frontend/dashboards.md)) |
| Stránku auditního logu modulu | routa na `AuditLogPageComponent` s `data.auditLog` |
| Editor textů, vizuální editor, texty e-mailů, názvy stránek, média, vložené prvky, copyright v patičce | `translation-editor`, `visual-text-editor`, `email-template-editor`, `page-titles-editor`, `media-slots`, `embed-placements`, `footer-copyright-option` |
| Historii záznamu, jeho akce | `record-history`, `record-actions` |
| Stav aplikace + přepínač údržby | `AppStatusControlComponent` (`[compact]` – stav je sám přepínačem) |
| Okamžité aktualizace | `AdminRealtimeService.on('<signál>')` (dávky signálů přes debounce) |
| Veřejnou stránku | děď z `BasePublicComponent`; chybějící text → `MISSING_TEXT` |
| Přihlašovací stránku, stránku údržby, captchu, právní text, rámeček vložení, nahrávání | `app-auth-shell`, `app-maintenance-shell`, `app-captcha`, `app-legal-text`, `app-embed-frame`, `app-multi-file-upload` |
| Ikony | `app-icon` (názvy v `shared/components/icon/icon.component.ts`), menu `app-admin-icon` |
| Telefonní čísla, politiku hesel, pravidla nahrávání | `shared/utils/phone-number.ts`, konstanty + direktiva `password-policy`, `UploadRulesService` |

Když sdílená část neumí, co potřebuješ, přidej jí volbu (vstup, slot, parametr s výchozí
hodnotou), pokryj ji testem a použij ji – kopie se nikdy nepřijímá.

---

## 6. API (Laravel)

**Routy a přístup**

- Každá routa administrace: `auth:sanctum` + `permission:<klíč>` (zápis potřebuje oprávnění
  `update` / `manage` / `delete`, ne `view`); funkce jen pro sysadmina `sysadmin` (aplikace
  `sysadminOnly()` ji má na všech routách). Oprávnění je v routě **doslovný řetězec** (čte ho test
  manuálu). Bez `permission:` smí být jen routa, která autorizuje sama a má u sebe komentář proč:
  vlastní data účtu (profil, preference, notifikace, osobní kalendář), obsah filtrovaný podle
  oprávnění uvnitř (manuál, agenda, stav aplikací, release notes), oprávnění dané manifestem (média,
  vložené prvky, historie záznamu) nebo kontrola sysadmina v controlleru – vždy s testem 403 / 404.
- Každá routa má limit požadavků – i veřejné čtení a podepsané soubory. Jediný limit bez názvu je
  společný strop administrace `throttle:300,1`. Každý další limit má název (`throttle:N,1,<název>`):
  limit bez názvu má stejný klíč (účet, nebo IP u nepřihlášeného) jako strop, sdílel by s ním
  počítadlo a požadavek by se počítal dvakrát. Záměrně sdílené pojmenované koše: `public-read`
  (veřejná čtení – stavy, jazyky, překlady, právní dokumenty), `signed-files` (podepsané soubory).
  Zápisy mají vlastní, přísnější limit. Hlídá to `RouteThrottleTest`.
- Kontroluj vlastnictví i oprávnění (žádné IDOR): záznam jiného účtu, projektu nebo tokenu je 404 / 403.
- Parametry z `->defaults()` dostane controller podle pořadí – čti je přes `$request->route('název')`.

**Controllery, validace, odpovědi**

- Validace ve FormRequestu s výslovnými limity (`max:` u každého řetězce a pole, `min` / `max`
  u čísel, `regex` pro slugy a kódy). Neznámý vstup se ignoruje, nikdy neukládá.
- Globální `TrimStrings` / `ConvertEmptyStringsToNull` mění i vnořený JSON: dokument, který se
  musí uložit přesně, se čte ze surového těla (`json_decode($request->getContent(), true, 64)`).
- Odpovědi podle [docs/api/response-format.md](api/response-format.md); chyby jsou `{ message, errors?, error_code? }`
  se správným stavem (401, 403, 404, 409, 422, 429, 503) – nikdy 500 kvůli špatnému vstupu.
- Více zápisů, které patří k sobě, běží v `DB::transaction()`; kapacita nebo počítadla se
  kontrolují pod `lockForUpdate()`.
- Logika použitá na více místech patří do `Support` / `Services`, ne do druhého controlleru.
- `catch`, který chybu spolkne, volá `report($e)`. Vědomě tichý `catch` (nejlepší snaha – zámek,
  cache, heartbeat, zápis logu, kde by `report()` zacyklil) má komentář, proč chyba nikomu nechybí.

**Databáze**

- Schéma se mění jen **novou migrací** (nikdy needituj vydanou migraci ani
  `api/database/schema/baseline.sql`): core v `api/database/migrations`, aplikace v
  `app/Apps/<App>/Database/Migrations`.
- Migrace jsou opakovatelné a vratné: `up()` kontroluje `Schema::hasTable` / `hasColumn`, `down()`
  vrací přesně to, co udělalo `up()`. Datová migrace mění jen řádky, které mají ještě starou
  výchozí hodnotu; datová migrace, kterou vrátit nejde (oprava výchozích textů), má prázdné
  `down()` s komentářem proč.
- Každou migraci zrcadli v testovacím schématu (`tests/Support/TestSchema.php`, aplikace v
  `tests/Apps/<App>/Support/<App>Schema.php`, které může migrace aplikace rovnou spouštět – jako
  `BookingSchema`) a spusť ji na MariaDB (nahoru / zpět / nahoru).
- Časy se ukládají v UTC; texty po jazycích ve sloupcích JSON `…_i18n`; osobní atributy uvedené
  v `AUDIT_MASKED` modelu.

**Logování**

- Loguj **rozhodnutí a změny** (vytvoření, stav starý → nový, smazání, nastavení, odmítnutý pokus
  `update_denied`) přes `logAction()` do logu modulu – ne běžný obsah.
- V popisu nikdy osobní údaje; klíče požadavku, které se nesmí kopírovat, patří do
  `LOG_PRIVATE_KEYS` / 8. parametru `logAction()`. Dokaž to testem.
- Bezpečnostní incidenty (zkoušení adres, překročené limity, špatné podpisy) patří do
  bezpečnostních událostí.

**Konfigurace a tajemství**

- `env()` jen v konfiguračních souborech; kód čte `config()`. Každá nová proměnná patří do
  souborů `.env.example` s bezpečnou výchozí hodnotou a komentářem. Tajemství nikdy v kódu,
  logu ani odpovědi.

---

## 7. Frontend (Angular)

**Komponenty**

- Standalone komponenty s `ChangeDetectionStrategy.OnPush`; po změně z callbacku
  `cd.markForCheck()`.
- `inject()` pro závislosti, řízení toku `@if` / `@for`, `takeUntilDestroyed()` pro odběry.
- Striktní TypeScript a striktní šablony zůstávají zapnuté. Typy API patří do `<modul>.models.ts`;
  `any` jen na okraji konfigurace builderu, nikdy v novém modelu.
- Routy administrace jsou líné (`loadComponent`) s `data: { permission, help }` (help = stránka
  manuálu); cesty bez úvodního `/`; stránka s neuloženými úpravami má `canDeactivate`.
- Čistá logika (formátování, výpočty) patří do exportovaných funkcí `<modul>.models.ts` nebo
  `shared/utils` – testovatelná bez komponenty.

**Texty (administrace)**

- Žádný text v šabloně ani v komponentě – každý text pochází z i18n souborů, **česky a anglicky
  zároveň** (core `assets/i18n/admin/{cz,en}`, aplikace `apps/<id>/admin/i18n`).
- Texty čti přes `t()` / `strings` stránky, `AdminLocalizationService.getValue()`.
- Text, který nemusí existovat (popisek složený z dat, volitelné přepsání), čti přes
  **`findValue(cesta)`** (`null`, když chybí) – nikdy porovnáním `getValue()` s klíčem:
  `getValue()` u chybějícího klíče vrací *Cannot load text*.
- Každý použitý klíč, i složený (`'type_' + hodnota`), musí existovat – ověř to skriptem nebo
  specem, který JSON importuje.

**Texty (veřejné stránky)**

- Veřejné texty jsou runtime překlady: nové klíče přidej do
  `api/resources/translations/<modul>/cz.json` (a do dalších dodávaných jazyků), čti je s náhradou
  (`t?.sekce?.klíč`), u chybějícího ukaž `MISSING_TEXT` – nikdy text jiného jazyka.

**Vzhled a chování**

- Styly podle CSS průvodce: sdílené soubory ve `styleUrls` od obecných po vlastní, jen
  existující tokeny, žádné `::ng-deep`, žádný okraj stránky.
- Každou změnu UI zkontroluj na **1440 px a 390 px**. Na telefonu se pravidlo s `:hover`
  vyprázdní – stav, který tam musí fungovat, potřebuje vlastní pravidlo.
- Přístupnost: akce jsou `<button>`, odkazy `<a>`; tlačítka jen s ikonou mají `aria-label`;
  fokus je vidět a po kroku se přesune na nový obsah; kontrast textu aspoň 4,5 : 1.
- Bezpečnost: žádná tajemství ani jednorázová hesla v `localStorage` / `sessionStorage`; text
  uživatele nikdy přes `[innerHTML]` bez sanitizace; odkaz do nové karty má `rel="noopener"`
  (vnější i `noreferrer`) – výjimkou je odkaz administrace, který v nové kartě potřebuje účet této
  karty (`rel="opener"` s komentářem, např. historie záznamu → log).

---

## 8. Bezpečnost a GDPR

Zkontroluj před každým odevzdáním:

| Oblast | Pravidlo |
|---|---|
| Autorizace | každý endpoint kontroluje oprávnění **i** vlastnictví; skryté tlačítko na frontendu není ochrana |
| Vstup | validovaný s limity; pole, velikosti a počty omezené; soubory kontrolované podle obsahu, překódované (obrázky, média) a uložené s náhodnými názvy |
| Soubory | soukromé soubory jen přes podepsané URL; žádná veřejná cesta k soukromému souboru |
| Zneužití | pojmenované limity požadavků; veřejné formuláře s `PublicFormGuard`; stejná odpověď pro „nenalezeno“ a „nepovoleno“, kde je existence tajná |
| Tajemství | nikdy v repozitáři, patchi, logu, výstupu testu ani odpovědi (`.env` se nikdy necommituje); tokeny uložené jen jako otisky |
| Osobní údaje | minimální (jen co funkce potřebuje); maskované v logu (`AUDIT_MASKED`); lhůta retence (`RetentionSource`); smazané se záznamem; ne v historii záznamu |
| Souhlas | k záznamu se ukládá verze zásad ochrany OÚ, kterou návštěvník viděl; sledování až po souhlasu |
| E-maily | návštěvníkům jen to, co akce vyžaduje; zaměstnancům opt-in, ve výchozím stavu vypnuto |
| Zpracovatelé | nová externí služba (captcha, mapy, analytika) je uvedená v zásadách ochrany OÚ před vydáním |
| Chyby | klientovi žádné stack trace ani SQL; produkce s vypnutým `APP_DEBUG` |

Bezpečnostní nález HIGH / CRITICAL se hlásí hned a opravuje se před jakoukoli jinou prací.

---

## 9. Testování

**Co musí být otestované**

- Každé nové chování a každá opravená chyba (test bez opravy selže).
- API: úspěšná cesta **a** 401 (nepřihlášený), 403 (chybí oprávnění, + log `update_denied`, kde
  ho modul zapisuje), 404, 422 (každý limit validace, na kterém záleží), 429, kde je limit
  součástí funkce; co se loguje a co **ne** (žádné osobní údaje).
- Frontend: **100 % změněných řádků** pokrytých (`ng test --code-coverage`); použité texty,
  oprávnění tlačítek, volání API, ošetření chyb.
- Migrace: nahoru / zpět / nahoru na MariaDB.

**Kde a jak**

| | API (PHPUnit, SQLite v paměti) | Frontend (Karma, Jasmine) |
|---|---|---|
| Místo | `tests/{Unit,Feature}/Core`, `…/Other`, `tests/Apps/<App>/{Unit,Feature}`, `tests/Integration` | `*.spec.ts` vedle souboru |
| Helpery | `TestCase`, `InteractsWithAccounts` (`userWith()`, `signIn()`, `sysadmin()`, `assertCoreLog()`), `CommonFixtures`, `<App>Fixtures`, `TestSchema` | `createAdminTestContext()`, `createPublicPageContext()`, `areaRoute()`, `requiresApps()`, `createRealtimeStub()`, `provideUploadRulesStub()` |
| Náhrady | `Storage::fake()`, `Mail::fake()`, `Realtime::fake()`, `$this->travelTo()` / `Carbon::setTestNow()` | i18n stub vrací klíč (`getValue`) a `null` (`findValue`); `jasmine.clock()` pro data |
| Core vs aplikace | testovací aplikace, nikdy skutečná (§4 pravidlo 3) | `requiresApps()` |

- Testy jsou nezávislé: žádné pořadí, žádný sdílený stav, žádná síť, žádné skutečné hodiny.
- Test nezapisuje do `api/storage` aplikace (jsou tam texty a jazyky vývojáře) a nespoléhá na ně:
  vlastní složku dá `$this->app->useStoragePath()`, jazyky e-shopu `ShopFixtures::shopLanguages()`.
- Pomocná metoda testu se nesmí jmenovat jako finální metoda `TestCase` PHPUnitu.
- OnPush ve specech: změny vyvolávej přes DOM nebo metodu, která komponentu označí ke kontrole.

**Běhy před odevzdáním**

```bash
cd api && php artisan test                                   # celé API
cd erp && npx ng test --no-watch --code-coverage             # celý frontend (+ pokrytí změněných řádků)
cd erp && npx ng build --configuration production            # šablony, AOT
bash tests/module_removal/check.sh all                       # při změně hranic modulů nebo testů core
```

Změny UI se navíc kontrolují v prohlížeči (screenshoty desktop a telefon).

---

## 10. Texty, manuál, changelog

- **Manuál (KB):** změna toho, co stránka dělá, aktualizuje její stránku manuálu česky i anglicky
  (`api/resources/knowledge-base/…` nebo `app/Apps/<App>/Resources/knowledge-base/…`); `data.help`
  routy ji jmenuje; technické poznámky patří do `devNote`.
- **Changelog:** každá změna, které si uživatel všimne, dostane jeden záznam v
  `api/resources/changelog/changelog.json` (`unreleased`): `type` added / changed / fixed /
  removed / security, `area` core nebo id aplikace, `part` admin / public, `text` max. 300 znaků
  psaný pro uživatele, `audience: sysadmin` u funkcí jen pro sysadmina. Kontrola:
  `php artisan changelog:check`.
- **Provoz:** nové proměnné prostředí, příkazy, plánované úlohy nebo jednorázové kroky releasu se
  popíšou v dokumentech `docs/` (provoz v `docs/deploy/`) ve stejné změně. Nová dokumentace patří do `docs/`
  (dokumentace aplikace do `docs/apps/<id>/`, přehled v jejím `README.md`) a píše se česky.

---

## 11. Git a odevzdání

- Commit message anglicky, ve stylu conventional commits: `feat(booking): …`, `fix(core): …`,
  `test(…)`, `docs(…)`, `refactor(…)`.
- Jedna změna = jedno téma. Generované výstupy se nikdy necommitují (`dist/`, `coverage/`,
  `.angular/cache`, reporty, dumpy).
- Nikdy necommituj soubory `.env`, klíče, dumpy databáze ani skutečné osobní údaje; před každým
  commitem zkontroluj `git status`.
- Smazání celého souboru se nejdřív odsouhlasí.

---

## 12. Definition of done

- [ ] Kód odpovídá §2–§8; hlavičky a komentáře jsou; žádný ladicí výstup.
- [ ] Sdílené části použité (§5); nic zkopírovaného.
- [ ] Texty česky a anglicky; manuál aktualizovaný, když se změnilo chování; záznam v changelogu.
- [ ] Migrace + zrcadlo v testovacím schématu, spuštěná na MariaDB nahoru / zpět / nahoru.
- [ ] Nové testy pro změnu; celé běhy API i frontendu zelené; změněné řádky frontendu 100 % pokryté.
- [ ] Produkční build projde; `check.sh all` při změně hranic modulů nebo testů core.
- [ ] UI zkontrolované na šířce desktopu i telefonu.
- [ ] Prošlá tabulka bezpečnosti a GDPR (§8).

---

## Příloha A – automaticky hlídaná pravidla

| Pravidlo | Kontrola |
|---|---|
| Core nejmenuje aplikaci; aplikace nejmenují jedna druhou; testy core nejmenují aplikaci | `api/tests/Unit/Core/ApplicationBoundariesTest.php`, runner erp (sada *Application boundaries*) |
| Aplikaci jde odebrat | `tests/module_removal/check.sh` |
| Každá routa má limit požadavků; bez názvu jen strop administrace `throttle:300,1` | `api/tests/Feature/Core/RouteThrottleTest.php` |
| Tvary odpovědí (žádné ručně stavěné `data`, žádné příznaky `success`) | `api/tests/Unit/Other/ResponseEnvelopeTest.php` |
| Žádné duplicitní klíče v JSON souborech | `api/tests/Unit/Core/JsonDuplicateKeysTest.php` |
| Manuál: stránky, oprávnění rout, odkazy | `api/tests/Feature/Core/KnowledgeBaseTest.php` |
| Formát changelogu | `ChangelogTest`, `php artisan changelog:check` |
| Menu administrace: oprávnění, nápověda, cesty | `admin-navigation.config.spec.ts` |
| Chyby TypeScriptu / šablon | `strict` + `strictTemplates`, produkční build (CI job `build` – oba produkční image při každém PR) |
| Známé zranitelnosti produkčních závislostí (kritické / vysoké shodí běh) | `.github/workflows/dependencies.yml` (týdně + změna lock souboru), `./dev.sh deps-audit` |
| Základy formátování (odsazení, nový řádek na konci, mezery na konci řádků) | `.editorconfig` v `api/` a `erp/` |

## Příloha B – známé odchylky

Stav repozitáře po auditu standardů 2026-12-07, počty přepočítané 2026-12-27 (dokumentace metod je z auditu).
Soubor dej do pořádku, až ho budeš měnit; kvůli těmto bodům samostatné změny neotvírej.

| Odchylka | Kde |
|---|---|
| Hlavička bez `@dependencies` (povinné v TS / HTML / CSS) | ~360 souborů v `erp/src` |
| Dokumentace metod | ~360 netriviálních metod TS (hlavně `products`, `orders` e-shopu, `table-builder`, `graph-builder`, `administrators`) a ~90 PHP bez bloku `@description` |
| Komponenty bez `ChangeDetectionStrategy.OnPush` | 32 (veřejný e-shop a web, buildery formuláře / filtru / detailu, přihlášení, role) – přepnout jen s testy vykreslení |
| Injekce v konstruktoru místo `inject()` | 85 souborů |
| Stránky core v `admin-routing.module.ts` přes `component:` místo `loadComponent` | 20 rout |
| Validace `$request->validate()` v controlleru místo FormRequestu | 135 míst v 72 souborech |
| Migrace bez `hasTable` / `hasColumn` (vydané migrace se nemění) | 61 × `Schema::create`, 43 migrací přidávajících sloupec |
| URI API se snake_case | 85 rout (`sales_leads`, `sales_orders`, `job_applications`, `raw_request_commissions`, `shipping_methods`, `payment_methods`, `external_links`, `security_events`, `retention_settings`, `security_settings`, `save_translations`) |
| Modely a controllery bez prefixu aplikace | JS Creator (`Creator…` modely, controllery bez prefixu), projektový portál (`Project…`, `Sales…`), controllery JS Serverů |
| Selektor komponenty aplikace bez id aplikace | 140 (e-shop 50, web 32, JS Creator 23 `app-jc-…`, portál 22, dotazníky 10, JS Servery 3) |
| `any` | ~720 výskytů ve 150 souborech (hlavně buildery a e-shop) |
| Třídy ve stylu Tailwindu `container mx-auto p-4` (nic nedělají – Tailwind tu není) | 19 šablon administrace |
| Zároveň dekorátory `@Input()` i signály `input()` | drž styl komponenty, kterou měníš |
