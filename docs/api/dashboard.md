<!--
  @file dashboard.md
  @path docs/api/dashboard.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Developer guide (in Czech) to the shared data of the module dashboards: the
  endpoints core/dashboard/trends and core/dashboard/attention, the periods and their buckets in
  the zone of the person, the source of a module (DashboardSource + DashboardContext), money
  metrics and derived metrics, the shared log metrics of the applications (AppLogMetrics), the
  permissions, what the dashboards of the core and of the applications show and the demo data.
  @dependencies CoreDashboardController, DashboardSource, DashboardContext, TrendRange,
  AppLogMetrics, CoreDashboardSource, WebDashboardSource, ProjectPortalDashboardSource,
  BookingDashboardSource, ShopDashboardSource, AppManifest::dashboardSources() / dashboardPermission(),
  DemoDataCommand
-->

# Data nástěnek modulů

Nástěnka každého modulu (core i aplikace) ukazuje nahoře, co **vyžaduje pozornost**, a pod tím
**uzly s metrikami**. Klik na uzel přepne graf vývoje za 1, 3 nebo 6 měsíců nebo za celé období. Obě části čtou dva
sdílené endpointy core. Frontend popisuje [frontend/dashboards.md](../frontend/dashboards.md).

| Endpoint | Parametry | Odpověď (`data`) |
|---|---|---|
| `GET core/dashboard/trends` | `module` (`core` nebo id aplikace), `range` (`1m`, `3m`, `6m`, `all`; výchozí `3m`), `filter_<klíč>` (zvolená hodnota filtru, např. `filter_log_module=Auth`) | `module`, `today`, `range`, `days`, `bucket` (`day`/`week`/`month`), `compare` (`false` u `all`), `from`, `to`, `previous_from`, `previous_to` (`null` u `all`), `labels` (první den každého úseku), `metrics` |
| `GET core/dashboard/attention` | `module` | `module`, `items` (`key`, `count`, `link`, `severity`, `countable` – `false` = stav bez počtu) |

Jedna metrika obsahuje:

- `key` a `group` (skupina uzlů, např. `access`, jinak `null`);
- `tone` (`neutral`, `up_good`, `up_bad`, tedy jak obarvit změnu);
- `unit` (`count`, nebo `money` – částky) a `currency` (kód ISO 4217 u peněz, např. `EUR`, jinak `null`);
- `current` a `previous` (počty, součty nebo průměry po úsecích), `current_sum` a `previous_sum`
  (hodnota celého období);
- `total` (celkový stav, např. všech účtů; jinak `null`);
- `kept_days` (retence kratší než rok, jinak `null`);
- `ratio` (podíl v procentech vedle počtu, jinak `null`);
- `filter` (filtr grafu metriky: `key`, `options`, `value`; jinak `null`);
- `filtered` (řada zúžená zvolenou hodnotou filtru: `current`, `previous`, `current_sum`,
  `previous_sum`; jinak `null`).

U metriky s `distinct` (různí lidé) jsou úseky počty různých hodnot v úseku a součty počty
různých hodnot za celé období, takže jeden člověk přihlášený pět dní je 1.

U metriky se `sum` (např. částky objednávek, osoby rezervací) jsou úseky součty sloupce
(`TrendRange::sumSeries()`, zaokrouhleno na 2 desetinná místa). Odvozenou metriku (např. průměrná
objednávka = tržby / počet objednávek) zdroj sestaví sám: `DashboardContext::average($sums, $counts)`
a `$dashboard->derived('avg_order', $series, 'up_good', 'sales', 'EUR')`. Hodnota období je pak
celý součet / celý počet, ne průměr úseků.

Filtr patří k metrice, ne k celé nástěnce. `options` jsou hodnoty záznamů té metriky v obou
obdobích (jen kódy, nejvýš 100), takže žádná volba nedá prázdný graf jen proto, že kombinace
nedává smysl. `value` je zvolená hodnota, nebo `null`, když ji metrika v nabídce nemá. Filtr zúží
jen graf (`filtered`), uzel drží celé počty. Parametr `filter_<klíč>`
smí obsahovat jen krátký kód (písmena, číslice, mezera, `_ : ( ) . -`, max. 100 znaků). Jiný tvar,
pole nebo víc než 5 filtrů vrátí 422.

Obě routy mají vlastní pojmenovaný limit 60 požadavků za minutu (`core-dashboard-trends`,
`core-dashboard-attention`). Neznámý modul nebo období vrátí 422. Aplikace, kterou uživatel nesmí
otevřít, aplikace bez oprávnění její stránky nástěnky (`AppManifest::dashboardPermission()`, např.
`shop-view-dashboard`) nebo aplikace bez zdroje vrátí prázdné seznamy.

## Období a úseky

| `range` | Dnů | Úsek | Úseků |
|---|---|---|---|
| `1m` | 30 | den | 30 |
| `3m` | 91 | týden | 13 |
| `6m` | 182 | týden | 26 |
| `all` | od prvního měsíce se záznamem | kalendářní měsíc | nejvýš 120 |

**Celé období (`all`)** nemá předchozí období (`compare: false`, řady `previous` jsou nuly). Počítá
se po kalendářních měsících zóny osoby nejvýš `TrendRange::ALL_MAX_MONTHS` (120) měsíců zpět;
databáze seskupí okamžiky posunuté o současný posun zóny po měsících (záznam v hodině kolem půlnoci
posledního dne měsíce v druhé polovině roku – letní / zimní čas – může spadnout do vedlejšího
měsíce). Až když jsou spočítané všechny metriky, `TrendRange::trim()` odřízne měsíce před prvním
měsícem se záznamem kterékoli metriky (i zvoleného filtru), takže graf začíná prvním výskytem; bez
záznamu zůstane jen aktuální měsíc.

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
- Nástěnka aplikace navíc odpoví jen účtu s oprávněním její stránky nástěnky
  (`AppManifest::dashboardPermission()` – stejné jako route admina).
- Logové metriky core jsou zúžené stejně jako seznam logu (`CoreLogController::restrictForViewer()`):
  řádky stavu systému vidí jen sysadmin.
- Odpověď obsahuje jen počty, součty a odkazy, žádné osobní údaje.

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

## Nástěnky aplikací

Společné metriky logu aplikace dává `AppLogMetrics` (skupina `operation`, texty ve sdílené sekci
`dashboard` admina): `changes` (`changeEvents()` modelu logu – sdílené `AuditLog::CHANGE_EVENTS`
a vlastní typy aplikace, viz níže), `log_entries` (všechny řádky) a
`errors` (`AuditLog::ERROR_EVENTS`, up_bad), všechny s filtrem `log_module`; a položku pozornosti
`errors_recent` (chyby logu za posledních 24 h, odkaz `…/logs?preset=errors`, danger). Vše jen
s oprávněním logu aplikace.

| Aplikace | Skupina | Metriky | Oprávnění |
|---|---|---|---|
| web | `inbox` | `inquiries` (poptávky), `job_applications` (přihlášky) – up_good | `web-user-requests-view`, `web-job-applications-view` |
| web | `operation` | `changes`, `log_entries`, `errors` | `web-view-web-logs` |
| project-portal | `sales` | `leads`, `orders` – up_good | `project-portal-sales-leads-view`, `…-sales-orders-view` |
| project-portal | `projects` | `projects` (+ `total`), `checkpoints_done` (kroky `done` podle `status_changed_at`) | `project-portal-projects-view` |
| project-portal | `clients` | `client_messages` (zprávy klientů, ne interní), `portal_logins` (řádky `portal_login`) | projekty / `project-portal-view-logs` |
| project-portal | `operation` | `changes`, `log_entries`, `errors` | `project-portal-view-logs` |
| booking | `reservations` | `reservations` (vytvoření, filtr `source`), `visits` (probíhající podle `starts_at`), `persons` (`sum: persons`), `cancellations` (`cancelled_at`, up_bad), `no_shows` (up_bad) | `booking-reservations-view` |
| booking | `operation` | `changes`, `log_entries`, `errors` | `booking-view-logs` |
| shop | `sales` | `revenue` (přijaté peníze zaplacených, nezrušených a nevrácených objednávek po odečtení vrácených částek, ve výchozí měně e-shopu), `revenue_<měna>` (totéž pro každou další měnu, ve které se prodalo – měny se nesčítají), `orders` (filtr `order_status`), `avg_order` (výchozí měna, odvozená), `lost_orders` (zrušené a vrácené, up_bad) | `shop-orders-view` |
| shop | `customers` | `customers` (+ `total`) | `shop-customers-view` |
| shop | `operation` | `changes`, `log_entries`, `errors` | `shop-view-logs` |

| Aplikace | Pozornost |
|---|---|
| web | `inquiries_new`, `job_applications_new` (předvolby `new`), `texts_missing` (chybějící texty, titulky a obsah webu; `web-edit-website-update`, info), `errors_recent` |
| project-portal | `waiting` (danger), `approvals_pending`, `checkpoints_overdue`, `projects_overdue`, `leads_follow_up`, `orders_without_project` (info), `errors_recent` (PP-18) |
| booking | `unresolved` (předvolba `unresolved`), `paused` (globální pauza, `countable: false`; `booking-settings-view`), `errors_recent` |
| shop | `orders_open` (předvolba `open`), `orders_held_unpaid` (předvolba `held_unpaid`), `orders_sent_unpaid` (předvolba `sent_unpaid`), `orders_to_settle` (předvolba `to_settle`), `low_stock` (předvolba `low_stock`), `texts_missing` (`shop-edit-eshop-update`, info), `errors_recent` |

**Změny dat aplikace.** Log, který zapisuje vlastní typy akcí, přepíše `static changeEvents()`
(výchozí `AuditLog::CHANGE_EVENTS`) a přidá je ke sdíleným: rezervace `BookingLog::BOOKING_CHANGE_EVENTS`
(`reservation_*`, `event_*`, pauza příjmu, texty e-mailů, patička), portál
`ProjectPortalLog::PORTAL_CHANGE_EVENTS` (šablony, vlákna, kroky, schválení, novinky, účty klientů
a rozhodnutí klientů), e-shop `ShopLog::SHOP_CHANGE_EVENTS` (`payment`, `auto_cancel`, `anonymize`).
Přihlášení, odkazy, tokeny, předvolby e-mailů ani chyby změnou nejsou (`LogChangeEventsTest`).

**Vlastní seznamy nástěnky** (jen sloupce, které nástěnka ukazuje – GDPR, minimalizace údajů):

| Endpoint | Oprávnění, limit | Odpověď (`data`) |
|---|---|---|
| `GET booking/dashboard/today` | `booking-reservations-view`, `throttle:60,1,booking-dashboard-today` | `items` (nejvýš 12 dnešních konaných rezervací v zóně uživatele od nejdřívější: `id`, `starts_at`, `ends_at`, `name`, `persons`, `status`, `event` {`id`, `name`, `capacity_unit`}), `total` (všechny dnešní) |
| `GET shop/dashboard/recent-orders` | `shop-orders-view`, `throttle:60,1,shop-dashboard-orders` | 8 nejnovějších objednávek: `id`, `order_number`, `buyer` (jméno kupujícího, jinak `null`), `status`, `payment_status`, `final_amount`, `created_at` – bez e-mailu, telefonu a adresy |

## Metriky nové aplikace

1. Napiš třídu, která implementuje `App\Services\Dashboard\DashboardSource`, a zaregistruj ji
   v manifestu: `dashboardSources(): [MyAppDashboardSource::class]` a
   `dashboardPermission(): '<id>-view-dashboard'`. Použije se první platný zdroj.
2. `trends()` vrací metriky přes `$dashboard->trend('orders', Order::query(), 'created_at', 'up_good', group: 'sales')`.
   Každou metriku obal `if ($dashboard->can('<id>-orders-view'))`. Dotaz musí obsahovat stejná
   zúžení jako seznam stránky. Různé hodnoty místo záznamů počítá `distinct: '<sloupec>'`,
   součet sloupce `sum: '<sloupec>'`, peníze `currency: 'EUR'`, podíl vedle počtu `ratio:`.
   Metriky logu přidej `...AppLogMetrics::trends($dashboard, MyLog::class, '<id>-view-logs')`.
3. Filtr grafu metriky: `trend(…, filterBy: ['key' => '<klíč>', 'column' => '<sloupec>'])`.
   Nabídku i zúženou řadu spočítá `DashboardContext`; dej ho jen metrice, jejíž záznamy mají
   v tom sloupci víc hodnot, a jen sloupci s kódy (hodnota musí projít tvarem `filter_<klíč>`).
4. `attention()` vrací položky přes `$dashboard->attention('orders_new', $count, '/admin/<id>/orders?preset=new', 'warning')`.
   Položka s počtem 0 se neukáže. Stav bez počtu (něco neběží) se předá s `countable: false`.
   Chyby logu: `AppLogMetrics::recentErrors($dashboard, MyLog::class, '<id>-view-logs', '/admin/<id>/logs')`.
5. Texty `trend_<key>`, `group_<key>`, `filter_<key>`, `filter_<key>_<hodnota>` (a
   `trend_<key>_ratio`) a `attention_<key>` dej do sekce překladů nástěnky aplikace; sdílené
   (logové metriky, `group_operation`, `attention_errors_recent`, `attention_texts_missing`) jsou
   v sekci `dashboard`.
6. Core aplikaci nikdy nejmenuje. Stačí registrace v manifestu, endpoint ji najde přes
   `AppRegistry::dashboardSource()`.

## Ukázková data

Pro vizuální kontrolu na **lokální** instalaci (`APP_ENV=local`, jinde příkaz odmítne běžet):

| Příkaz | Co zapíše | Značka (pro `--remove`) |
|---|---|---|
| `php artisan demo:core` | log core, bezpečnostní události, souhlasy s cookies, kalendář | `[demo] `, `"demo": true`, `de300000-` |
| `php artisan demo:web` | poptávky, přihlášky, log webu | předmět / pozice / popis `[demo] ` |
| `php artisan demo:project-portal` | leady, objednávky, soukromé projekty s kroky a vlákny, log portálu | `[demo] ` v předmětu, klientovi, názvu projektu, popisu |
| `php artisan demo:booking` | 2 archivované události jen na odkaz, rezervace (minulé, dnešní, příští týden), log | název události / popis `[demo] ` |
| `php artisan demo:shop` | všechny tabulky e-shopu ([setup.md](../setup.md#ukázková-data)); zboží je v prodeji, `--parts` zapne všechny části | `DEMO…` kód a číslo, `(demo)` v názvu, `demo-zakaznik-` e-mail, `[demo] ` |
| `php artisan demo:surveys` | 3 dotazníky jen na odkaz (zveřejněný, uzavřený, koncept), odpovědi, log | český název dotazníku / popis `[demo] ` |
| `php artisan demo:helpdesk` | 4 projekty s kontakty (jeden s klíčem, jeden uzavřený), hlášení ve všech stavech s odpověďmi, log | název projektu / obecný dotaz / popis `[demo] ` |

Všechny mají `--days=180` (7–365) a `--remove`; nový běh nejdřív smaže data předchozího.
Všechny příkazy dědí `App\Console\Commands\Demo\DemoDataCommand` (prostředí, `--days`, odstranění,
`dayLoop`, `past`, `insertRows`); aplikační registruje manifest (`commands()`). Nevytvoří účet, roli, oprávnění ani nastavení a kromě e-shopu nic na veřejných stránkách, řádky
vkládají přímo (žádný e-mail ani notifikace), e-maily jen `@example.com`.

## Předvolby seznamu logu

Seznam každého logu (`AuditLogController`) má předvolby `preset=errors` (chyby), `preset=auth`
(přihlášení, odhlášení, hesla, `AuditLog::AUTH_EVENTS`) a `preset=changes` (změny dat,
`changeEvents()` modelu logu – stejné typy jako metrika `changes`). Nástěnka jimi filtruje
poslední akce.

## Testy

`api/tests/Feature/Core/DashboardTest.php` (core) a `tests/Apps/<App>/Feature/<App>DashboardTest.php`
(metriky, oprávnění a pozornost každé aplikace, peníze a průměr e-shopu, filtr původu rezervací)
ověřují:

- dny podle zóny uživatele, včetně zóny s půlhodinovým posunem;
- skupiny metrik, různé lidi, podíl souhlasů a filtr oblasti logu;
- týdenní období a výchozí `3m`;
- filtrování metrik podle oprávnění a skrytí řádků stavu systému;
- validaci vstupu;
- přihlášení (401) a vlastní limit každého endpointu (61. požadavek 429, druhý endpoint dál běží);
- položky pozornosti;
- předvolby logu.

Testy aplikací ověřují i vlastní seznamy nástěnky (`booking/dashboard/today`: zóna, limit, počet,
jen zobrazené sloupce; `shop/dashboard/recent-orders`: pořadí, smazané, žádný kontakt) a změny dat
podle vlastních typů logu.

Pojmenované limity hlídá `RouteThrottleTest`. Ukázková data testují `DemoCoreDataCommandTest` a
`Demo<App>DataCommandTest` (jen lokálně, značky, bez zdvojení, `--remove` smaže jen ukázková data).
