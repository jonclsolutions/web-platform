<!--
  @file new-app.md
  @path docs/new-app.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Guide (in Czech) of the template of a new application: what new-app.sh creates, the
    rules of an application and how to check and remove one.
  @dependencies templates/app/new-app.sh, templates/app/*
-->

# Šablona nové aplikace

`new-app.sh` vytvoří novou **aplikaci** (modul) web-platformy – část s vlastními stránkami
administrace (a volitelně veřejnými stránkami), která se do core zapojí stejně jako `web`, `shop`
a `project-portal` a kterou jde zase odebrat, aniž by se sáhlo na core.

```bash
bash templates/app/new-app.sh my-crm "Moje CRM"
./dev.sh artisan migrate && ./dev.sh artisan db:seed --class=BaseDataSeeder
```

Skript potřebuje `python3` (spouští se na počítači, ne v kontejneru). Nejdřív ověří registry, do
kterých zapisuje; když jim nerozumí, skončí a nevytvoří nic (hlídá `NewAppTemplateTest`).

Nová aplikace má jednu stránku administrace – svůj **auditní log** – a vše kolem: oprávnění
záložky, položku v menu, texty administrace (cz / en), stránku manuálu, testy a spouštěče unit
testů. Skutečné stránky se staví na tomto základu.

## Co vznikne

| Část | Soubory | Registrováno v |
|---|---|---|
| Manifest API | `api/app/Apps/<App>/<App>App.php` | `api/config/apps.php` |
| Routy API | `api/app/Apps/<App>/routes.php` (pod `/api/<id>/…`) | načtené přes manifest |
| Auditní log | `Models/<App>Log.php` (dědí z `AuditLog`), `Http/Controllers/<App>LogController.php`, migrace `Database/Migrations/…_create_<app>_logs.php` (`AuditLogSchema`) | manifest `logModel()` |
| Oprávnění | `Database/Seeders/<App>BaseDataSeeder.php` + `data/permissions.php` (`view-<id>`, `<id>-view-logs`, modul `<id>`) | manifest `baseDataSeeders()` |
| Stránky, které si správce může vypnout (nepovinné) | nastavení aplikace, middleware `app.page:<id>,<stránka>` u rout, `adminPage` stránky manuálu | manifest `switchedOffPages()`; menu, vyhledávání, guard a manuál je vynechají samy (`AuthService.isPageOn()`) |
| Manuál (KB) | `Resources/knowledge-base/{structure,cz,en}.json` | slučuje `KnowledgeBase` |
| Testy API | `api/tests/Apps/<App>/` (`Support/<App>Schema.php`, `Feature/<App>LogTest.php`) | `api/phpunit.xml`, sada `<App>` |
| Manifest frontendu | `erp/src/app/apps/<id>/<id>.app.ts` | `apps.registry.ts`, `AppId` v `app-manifest.ts` |
| Stránky administrace | `admin/<id>-admin.routes.ts`, `admin/<id>-logs.config.ts` (core `AuditLogPageComponent`) | manifest `adminRoutes` (dynamický import: `() => import('./admin/<id>-admin.routes').then(m => m.<ID>_ADMIN_ROUTES)`, návštěvník webu je nestahuje), `nav` |
| Texty administrace | `admin/i18n/{cz,en}.json` (název, popis, menu, editor rolí, kalendář, skupina manuálu, popisy oprávnění, popisky logu) | manifest `adminI18n` |
| Spouštěče testů | `tests/unit_tests/api/run_<app>.sh`, `tests/unit_tests/erp/run_<app>_admin.sh` | – |
| Dokumentace | `docs/apps/<id>/README.md` (přehled aplikace – doplň ho) | řádek v `docs/README.md` přidáš ručně |

## Pravidla aplikace

- **Závislosti vedou jedním směrem – aplikace používá core, nikdy naopak.** Core se o aplikacích
  dozví jen z registrů (`api/config/apps.php`, `erp/src/app/apps/apps.registry.ts`) a manifestů.
  Hlídá to `api/tests/Unit/Core/ApplicationBoundariesTest.php` a runner unit testů erp
  („Application boundaries“).
- **Aplikace nikdy neimportuje jinou aplikaci.** Když nabízí něco z jiné aplikace (odkaz,
  tlačítko), nejdřív se zeptá registru: `hasApp('shop')` (frontend), `AppRegistry::app('shop')` (API).
- **Sdílené věci jsou z core:** auditní log (`AuditLog`, `AuditLogPageComponent`), nástěnka
  (`<app-module-dashboard>` se sdílenými částmi – [frontend/dashboards.md](frontend/dashboards.md)),
  editor překladů
  (`BaseTranslationEditorComponent` + `<app-translation-editor-view>`), názvy stránek, právní
  stránky, 404 (`publicNotFoundRoute()`), přílohy, kalendář (`agendaSources()`), data nástěnky
  (`dashboardSources()` + `dashboardPermission()`, metriky logu `AppLogMetrics`,
  [api/dashboard.md](api/dashboard.md)), ukázková data (`commands()` s potomkem
  `DemoDataCommand`), retence
  (`retentionSources()`), autor a historie záznamů (`HasAuthorship` + migrace s
  `Authorship::addTo()`, `HasHistory` + `historyModels()`). Nekopíruj je do aplikace.
- **Názvy:** oprávnění `<id>-…` s modulem `<id>`, tabulky `<app_snake>_…`, URL administrace
  `/admin/<id>/…`, API `/api/<id>/…`, sekce překladů s prefixem `<id>-`.
- **Veřejná část** (volitelná): routa layoutu s `data: { publicArea: … }` (`public/public-area.ts`),
  stejné `publicArea` v manifestu, `publicRoutes` (+ `publicFallbackRoutes` pro zachycení všeho
  ostatního), runtime překlady modulu `<id>` (`translations/<id>/<lang>`). Přepínač údržby:
  `availability()` v manifestu API, `maintenance` (endpoint, oprávnění, názvy polí) v manifestu
  frontendu, middleware, které na veřejných routách odpoví 503, a guard → stránka údržby (viz
  projektový portál); core pak ukáže její stav na stránce Aplikace a v hlavičce její nástěnky
  (`appId` nástěnky).
- **Okamžité aktualizace** (volitelné, backlog B-02): typy signálů zaregistruj v
  `realtimeSignals()` manifestu API (`<prefix>.<věc>.<změna>`, např. `myapp.ticket.created`; prefix
  je `realtimePrefix()` – ve výchozím stavu id s `_` místo `-`, nikdy `core` / `auth` / prefix jiné
  aplikace, hlídá RealtimeTypesTest) a posílej je přes
  `Realtime::signal($type, ['ticket' => $ticket->id], AdminAudience::permission('<id>-tickets-view', '<id>'))`
  (jen id – nikdy data). Signál, který opakuje mnoho uložených záznamů (hromadná změna), jde přes
  `Realtime::signalDeferred($key, …, fn () => $audience)` – jeden za požadavek, publikum se
  vyhodnotí jednou. Vlastní okruh klientů implementuje `Audience` a jeho controller používá trait
  `AuthorizesRealtimeChannel` (autorizace spojení + kanálu). Stránka administrace poslouchá přes
  `inject(AdminRealtimeService).on('<prefix>.ticket.*')`, data načte přes své API a své
  dotazování nechá (vzácnější, dokud je `state$` `connected`, hned při `resync$` – ten přijde
  i tehdy, když se skrytá karta znovu ukáže). Nové / změněné záznamy druhů z menu:
  `notificationModels()`; přepínač údržby: `availabilityModels()` – core pak signalizuje samo.
  Testy: `$this->realtime` (RealtimeFake) v API, `ctx.realtime` (RealtimeStub) v testech erp.
- Každá stránka administrace má položku v menu, `data.permission` a `data.help` (stránka manuálu
  se stejným oprávněním) – hlídá to `admin-navigation.config.spec.ts` a `KnowledgeBaseTest`.
- **Dokumentace** aplikace patří do `docs/apps/<id>/`: povinně `README.md` s přehledem (co dělá,
  kde je kód, stránky, API, tabulky, oprávnění, napojení na core – vzor jsou přehledy ostatních
  aplikací) a řádek v rozcestníku `docs/README.md`.

## Kontrola a odebrání

```bash
tests/unit_tests/api/run_<app>.sh            # testy API aplikace
tests/unit_tests/erp/run_<app>_admin.sh      # její specy administrace
tests/module_removal/check.sh <id>           # zbytek funguje bez ní
```

Odebrání aplikace = smazat `api/app/Apps/<App>`, `api/tests/Apps/<App>`, `erp/src/app/apps/<id>`,
`docs/apps/<id>`, její řádky v `api/config/apps.php`, `api/phpunit.xml`, `apps.registry.ts`
(a `AppId`), její spouštěče – přesně to, co simuluje `tests/module_removal/check.sh`. Její tabulky
zůstanou v databázi, dokud je ručně neodstraníš (její migrace odešly s ní).
