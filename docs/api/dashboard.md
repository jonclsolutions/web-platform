<!--
  @file dashboard.md
  @path docs/api/dashboard.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Developer guide (in Czech) to the shared data of the module dashboards: the
  endpoints core/dashboard/trends and core/dashboard/attention, the periods and their buckets in
  the zone of the person, the source of a module (DashboardSource + DashboardContext), the
  permissions, what the core dashboard shows and how an application adds its own metrics.
  @dependencies CoreDashboardController, DashboardSource, DashboardContext, TrendRange,
  CoreDashboardSource, AppManifest::dashboardSources()
-->

# Data nástěnek modulů

Nástěnka každého modulu (core i aplikace) ukazuje nahoře, co **vyžaduje pozornost**, a pod tím
**uzly s metrikami**. Klik na uzel přepne graf vývoje za 1, 3 nebo 6 měsíců. Obě části čtou dva
sdílené endpointy core. Frontend popisuje [frontend/dashboards.md](../frontend/dashboards.md).

| Endpoint | Parametry | Odpověď (`data`) |
|---|---|---|
| `GET core/dashboard/trends` | `module` (`core` nebo id aplikace), `range` (`1m`, `3m`, `6m`; výchozí `3m`), `filter_<klíč>` (zvolená hodnota filtru, např. `filter_log_module=Auth`) | `module`, `today`, `range`, `days`, `bucket` (`day`/`week`), `from`, `to`, `previous_from`, `previous_to`, `labels` (první den každého úseku), `metrics` |
| `GET core/dashboard/attention` | `module` | `module`, `items` (`key`, `count`, `link`, `severity`, `countable` – `false` = stav bez počtu) |

Jedna metrika obsahuje:

- `key` a `group` (skupina uzlů, např. `access`, jinak `null`);
- `tone` (`neutral`, `up_good`, `up_bad`, tedy jak obarvit změnu);
- `current` a `previous` (počty po úsecích), `current_sum` a `previous_sum`;
- `total` (celkový stav, např. všech účtů; jinak `null`);
- `kept_days` (retence kratší než rok, jinak `null`);
- `ratio` (podíl v procentech vedle počtu, jinak `null`);
- `filter` (filtr grafu metriky: `key`, `options`, `value`; jinak `null`);
- `filtered` (řada zúžená zvolenou hodnotou filtru: `current`, `previous`, `current_sum`,
  `previous_sum`; jinak `null`).

U metriky s `distinct` (různí lidé) jsou úseky počty různých hodnot v úseku a součty počty
různých hodnot za celé období, takže jeden člověk přihlášený pět dní je 1.

Filtr patří k metrice, ne k celé nástěnce. `options` jsou hodnoty záznamů té metriky v obou
obdobích (jen kódy, nejvýš 100), takže žádná volba nedá prázdný graf jen proto, že kombinace
nedává smysl. `value` je zvolená hodnota, nebo `null`, když ji metrika v nabídce nemá. Filtr zúží
jen graf (`filtered`), uzel drží celé počty. Parametr `filter_<klíč>`
smí obsahovat jen krátký kód (písmena, číslice, mezera, `_ : ( ) . -`, max. 100 znaků). Jiný tvar,
pole nebo víc než 5 filtrů vrátí 422.

Obě routy mají vlastní pojmenovaný limit 60 požadavků za minutu (`core-dashboard-trends`,
`core-dashboard-attention`). Neznámý modul nebo období vrátí 422. Aplikace, kterou uživatel nesmí
otevřít, nebo aplikace bez zdroje vrátí prázdné seznamy.

## Období a úseky

| `range` | Dnů | Úsek | Úseků |
|---|---|---|---|
| `1m` | 30 | den | 30 |
| `3m` | 91 | týden | 13 |
| `6m` | 182 | týden | 26 |

- Období končí **dnes** (včetně). Minulé období je stejně dlouhé a leží těsně před ním. Úseky jsou
  klouzavé (poslední končí dnes), takže se obě období dají porovnat úsek po úseku.
- **Dny jsou dny uživatele** (`X-Timezone`, issue #86). Databáze seskupí okamžiky (UTC) po hodinách,
  v zóně s půlhodinovým posunem po čtvrthodinách (`TrendRange`). Každá skupina pak dostane svůj
  místní den, takže přihlášení ve 23:30 UTC patří v Praze k dalšímu dni.
- Z databáze se vrací jen počty po skupinách, nikdy záznamy. U jedné metriky je to nejvýš
  2 × 182 × 24 řádků. Sloupce logů mají index na datum a typ události.

## Oprávnění a GDPR

- Metrika nebo položka se vrátí jen uživateli s oprávněním k její stránce **a** s oprávněním
  k záložce modulu. Sysadmin vidí vše (`DashboardContext::can()`, stejné pravidlo jako kalendář).
- Logové metriky core jsou zúžené stejně jako seznam logu (`CoreLogController::restrictForViewer()`):
  řádky stavu systému vidí jen sysadmin.
- Odpověď obsahuje jen počty a odkazy, žádné osobní údaje.

## Nástěnka core (`CoreDashboardSource`)

| Skupina | Metrika | Data | Oprávnění | Tón |
|---|---|---|---|---|
| `access` | `logins` | log core, `login_success` | `core-logs-view` | neutral |
| `access` | `active_users` | různí přihlášení (`affected_entity_id` řádků `login_success`, účet je záznamem řádku) | `core-logs-view` | neutral |
| `access` | `failed_logins` | log core, `AuditLog::LOGIN_FAILED_EVENTS` | `core-logs-view` | up_bad |
| `data` | `changes` | log core, `AuditLog::CHANGE_EVENTS` | `core-logs-view` | neutral |
| `data` | `log_entries` | všechny řádky logu core | `core-logs-view` | neutral |
| `data` | `exports` | řádky modulu `Export` (exporty a reporty, `LogDataExport`) | `core-logs-view` | neutral |
| `security` | `security_events` | nové bezpečnostní události (bez informativních) podle `first_seen_at`, `kept_days` = retence monitoringu | `core-security-view` | up_bad |
| `security` | `denied` | odmítnuté akce (`…_denied`) | `core-logs-view` | up_bad |
| `security` | `errors` | `AuditLog::ERROR_EVENTS` v logu core | `core-logs-view` | up_bad |
| `people` | `accounts` | nové účty (`users.created_at`), `total` = všechny účty | `core-administrators-view` | neutral |
| `people` | `cookie_consents` | nové souhlasy s cookies (anonymní záznamy), `ratio` = podíl s povolenou analytikou | `core-legal-config-view` | neutral |

Filtr `log_module` (oblast logu) mají jen `changes`, `log_entries`, `denied` a `errors`, tedy
metriky, jejichž řádky jsou z více oblastí. Přihlášení jsou vždy oblast `Auth` a exporty vždy
`Export`, proto filtr nemají.

| Pozornost | Kdy | Kdo |
|---|---|---|
| `security_events_new` | události čekající na posouzení (odkaz `?preset=new`) | `core-security-view` |
| `activations_expiring` | aktivační odkazy neaktivovaných účtů, které vyprší do 3 dnů | `core-administrators-view` |
| `system_status` | kontroly posledního běhu stavu systému ve stavu `fail` / `warn` | sysadmin |
| `system_status_stale` | žádný běh kontrol, nebo poslední starší než `system_status.stale_after_minutes` (zastavený plánovač); bez počtu (`countable: false`) | sysadmin |
| `apps_errors` | aplikace s chybou v logu za poslední hodinu | aplikace, které uživatel smí otevřít |
| `apps_maintenance` | aplikace v údržbě | aplikace, které uživatel smí otevřít |

Role, právní dokumenty a externí odkazy nejsou metriky. Skoro se nemění, graf by byl rovná čára,
a jejich stránky jsou v levém menu.

## Metriky aplikace

1. Napiš třídu, která implementuje `App\Services\Dashboard\DashboardSource`, a zaregistruj ji
   v manifestu: `dashboardSources(): [MyAppDashboardSource::class]`. Použije se první platná.
2. `trends()` vrací metriky přes `$dashboard->trend('orders', Order::query(), 'created_at', 'up_good', group: 'sales')`.
   Každou metriku obal `if ($dashboard->can('<id>-orders-view'))`. Dotaz musí obsahovat stejná
   zúžení jako seznam stránky. Různé hodnoty místo záznamů počítá `distinct: '<sloupec>'`,
   podíl vedle počtu ukáže `ratio:`.
3. Filtr grafu metriky: `trend(…, filterBy: ['key' => '<klíč>', 'column' => '<sloupec>'])`.
   Nabídku i zúženou řadu spočítá `DashboardContext`; dej ho jen metrice, jejíž záznamy mají
   v tom sloupci víc hodnot.
4. `attention()` vrací položky přes `$dashboard->attention('orders_new', $count, '/admin/<id>/orders?preset=new', 'warning')`.
   Položka s počtem 0 se neukáže. Stav bez počtu (něco neběží) se předá s `countable: false`.
5. Texty `trend_<key>`, `group_<key>`, `filter_<key>` (a `trend_<key>_ratio`) a `attention_<key>`
   dej do sekce překladů nástěnky aplikace.
6. Core aplikaci nikdy nejmenuje. Stačí registrace v manifestu, endpoint ji najde přes
   `AppRegistry::dashboardSource()`.

## Předvolby seznamu logu

Seznam každého logu (`AuditLogController`) má předvolby `preset=errors` (chyby), `preset=auth`
(přihlášení, odhlášení, hesla, `AuditLog::AUTH_EVENTS`) a `preset=changes` (změny dat,
`AuditLog::CHANGE_EVENTS`). Nástěnka jimi filtruje poslední akce.

## Testy

`api/tests/Feature/Core/DashboardTest.php` ověřuje:

- dny podle zóny uživatele, včetně zóny s půlhodinovým posunem;
- skupiny metrik, různé lidi, podíl souhlasů a filtr oblasti logu;
- týdenní období a výchozí `3m`;
- filtrování metrik podle oprávnění a skrytí řádků stavu systému;
- validaci vstupu;
- položky pozornosti;
- předvolby logu.

Pojmenované limity hlídá `RouteThrottleTest`.
