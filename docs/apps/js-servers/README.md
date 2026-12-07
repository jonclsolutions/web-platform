<!--
  @file README.md
  @path docs/apps/js-servers/README.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Overview (in Czech) of the application JS Servery: what it does, where its code
    lives, its pages, API, tables, hooks into the core, scheduled jobs and tests; the operation
    guide is docs/deploy/js_servers.md.
  @dependencies api/app/Apps/JsServers, erp/src/app/apps/js-servers, api/tests/Apps/JsServers
-->

# JS Servery

Servery klientů na jednom místě. Každá instalace platformy posílá podepsané hlášení svého stavu
systému na centrálu jonclsolutions.com; centrála ukazuje stav všech serverů, jejich historii
7 dní a posílá e-maily, když server začne mít problém nebo zmlkne.

- **Jen centrální instalace:** aplikace existuje jen se `JS_SERVERS_ENABLED=true` (`enabled`
  v `api/config/apps.php`); jinde nemá routy, záložku ani plánované úlohy.
- **Jen sysadmin:** `sysadminOnly()` – žádné oprávnění ji neotevře, routy používají middleware
  `sysadmin`.

## Kde je kód

| Část | Cesta |
|---|---|
| API | `api/app/Apps/JsServers` (manifest `JsServersApp.php`, `routes.php`, `config.php`) |
| Frontend | `erp/src/app/apps/js-servers/admin` (manifest `js-servers.app.ts`) |
| Testy | `api/tests/Apps/JsServers`, specy vedle kódu v `erp/src/app/apps/js-servers` |
| Manuál administrace | `api/app/Apps/JsServers/Resources/knowledge-base` |

## Stránky, API, data

- Administrace (`/admin/js-servers/…`): `servers`, `servers/:id`, `settings`, `logs`. Výsledky
  kontrol a mřížka 7 dní jsou sdílené komponenty core (`StatusChecksComponent`,
  `StatusHistoryGridComponent`).
- API: `js-servers/…` (administrace), `POST /api/js-servers/report` (hlášení klientů, HMAC).
- Tabulky `js_servers_*`: servery (klíč šifrovaný v klidu), hlášení (7 dní), upozornění,
  příjemci e-mailů, log.
- Plánované úlohy: `js-servers:alerts` (každých 5 minut – nová selhávající kontrola nebo server
  bez hlášení 30 minut), `js-servers:prune` (úklid starých hlášení).
- Napojení na core (`JsServersApp`): retence, upozornění, historie záznamů, příkazy a plánovač.

## Další dokumenty

- [docs/deploy/js_servers.md](../../deploy/js_servers.md) – provoz: zapnutí na centrále, přidání
  serveru klienta, protokol hlášení, bezpečnost, řešení potíží
- [docs/deploy/system_status.md](../../deploy/system_status.md) – stav systému, který hlášení posílá
