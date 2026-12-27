<!--
  @file dashboards.md
  @path docs/frontend/dashboards.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Developer guide (in Czech) to the module dashboards in the admin: the whole
  dashboard ModuleDashboardComponent and its parts DashboardAttentionComponent,
  DashboardTrendsComponent, DashboardActivityComponent and DashboardListComponent - what each
  shows, their inputs, money metrics, the address of the selected metric and period, the texts,
  the accessibility rules, the reload every minute, the dashboards of the core and of the
  applications built from them and how a new application gets its dashboard.
  @dependencies erp/src/app/admin/components/dashboard/*, CoreDashboardComponent, the dashboards
  of web / project-portal / booking / shop, API core/dashboard/trends + attention (docs/api/dashboard.md)
-->

# Nástěnky modulů – sdílené části

Nástěnka má dávat nejdůležitější informace hned. Všechny nástěnky (core, web, projektový portál,
rezervace, e-shop) jsou stejná komponenta `<app-module-dashboard>` se třemi částmi nad sebou, každá
přes celou šířku:

1. **Vyžaduje pozornost:** co je teď potřeba vyřešit, s odkazem přímo na ty záznamy.
2. **Vývoj v čase:** uzly s metrikami a pod nimi široký graf vybraného uzlu za 1, 3 nebo 6 měsíců nebo za celé období (po měsících od prvního výskytu, bez srovnání – uzly nemají změnu, graf jen jednu čáru, období s roky).
3. **Poslední akce:** nejnovější řádky logu modulu po dnech, s filtry.

Vzor je převzatý z dashboardů UI knihoven (shadcn/ui „Interactive Bar Chart“, „Metric Tabs Chart
Card“ ve stylu Stripe): řada metrik s hodnotou a změnou, které zároveň přepínají graf.

Rychlé odkazy (to dělá levé menu), rozložení podle modulů (velikosti nesrovnatelných věcí,
např. logy vs. objednávky) a rozpad událostí bez popisu na nástěnku nepatří.

Data dodává API ([api/dashboard.md](../api/dashboard.md)). Komponenty nic nefiltrují: API vrátí
jen to, co uživatel smí vidět.

## Komponenty (`admin/components/dashboard/`)

| Komponenta | Vstupy | Co dělá |
|---|---|---|
| `<app-module-dashboard>` | `module`, `section`, `appId` (stav aplikace vedle nadpisu – sám je přepínačem údržby; core bez), `log`, `logsRoute`, `logsPermission`, `activityFilters`; výstup `(reloaded)`; metoda `reload()` | Celá nástěnka: hlavička (`<app-page-header [compact]="true">` – na telefonu zůstanou akce vedle názvu; `<section>.header_title`, čas aktualizace, „Aktualizovat“ – načte i stav aplikace, také na pozadí, nápověda; stav aplikace je `<app-status-control [compact]="true">` ve slotu `[phMeta]` vedle nadpisu – klik na něj otevře dialog údržby), trendy s tlačítkem pozornosti vpravo na řádku „Vývoj v čase“ (slot `[dtrAside]` trendů), poslední akce (jen s `logsPermission`). Nástěnka zabírá celou šířku obsahu. Načítá vše znovu každou minutu (viditelná záložka), po „Aktualizovat“ a po `reload()`; `(reloaded)` řekne modulu, ať načte i své části. Vlastní části modulu se vkládají do slotů `[dashboardTop]` (hned pod hlavičku) a `[dashboardBottom]` (za trendy). |
| `<app-dashboard-list>` | `title`, `rows` (`DashboardListRow[]`, `null` = načítání), `emptyText`, `failed`, `errorText`, `allLabel` / `allLink` / `allQuery` | Karta s krátkým seznamem záznamů ve vzhledu posledních akcí: vlevo `lead` (čas), název, text, meta, štítek stavu (`neutral` / `good` / `warn` / `bad`), vpravo `aside` (částka); řádek je odkaz na záznam. Dnešní rezervace, poslední objednávky. |
| `<app-dashboard-attention>` | `module`, `section`, `reload` | `GET core/dashboard/attention`. Tlačítko „Vyžaduje pozornost“ s počtem položek v barvě nejvážnější z nich (na telefonu jen ikona a počet); otevře popup (`<app-admin-modal>`) s odkazy seřazenými podle závažnosti (danger, warning, info) s počtem a textem `<section>.attention_<key>` – klik otevře seznam a popup zavře. Bez položek je místo tlačítka zelené „Vše v pořádku“ (`attention_all_clear_short`). |
| `<app-dashboard-trends>` | `module`, `section`, `log` (popisky oblastí logu), `reload`; výstup `(loaded)` | `GET core/dashboard/trends`. Uzly ve skupinách (jeden tablist) a pod nimi spojnicový graf Chart.js (toto období plná čára s plochou, předchozí přerušovaná). Filtry jsou na jednom místě v hlavičce grafu: přepínač 1/3/6 měsíců (mění uzly i graf) a filtr metriky, jen když ho vybraná metrika má. Texty `<section>.trend_<key>`, `group_<key>`, `filter_<key>`. |
| `<app-dashboard-activity>` | `log` (`AuditLogPageConfig`), `logsRoute`, `filters`, `reload` | Posledních 15 řádků logu po dnech (Dnes, Včera, datum), filtry (`preset` API): core Vše / Přihlášení / Změny / Chyby (`ACTIVITY_FILTERS`), aplikace Vše / Změny / Chyby (`APP_ACTIVITY_FILTERS`; Změny podle `changeEvents()` logu aplikace, i vlastní typy akcí rezervací, portálu a e-shopu). Odkaz na detail `?record=ID`. Popisky bere ze stránky logu (`auditLogLabel`). |

Společné typy a čisté funkce jsou v `dashboard.models.ts`:

- `trendDelta()`: změna a její význam podle tónu;
- `groupMetrics()`: metriky ve skupinách v pořadí API;
- `sparklinePoints()`: malá čára v uzlu;
- `linkParts()`: rozdělení odkazu na cestu a query;
- `formatMetricValue()`: hodnota metriky – částka měny (`unit: 'money'`, celé jednotky, „1 284 €“),
  jinak číslo;
- `activityKind()`: druh řádku logu (odmítnutá akce červeně, chyba oranžově); vlastní typy aplikací
  podle konce (`reservation_created` = vytvoření, `…_updated`, `…_cancelled` / `…_deleted`),
  `portal_login` = přihlášení.

## Chování

- **Barva změny** (↑ 12 %) nese význam jen u metrik s tónem `up_bad` / `up_good`. Více přihlášení
  není dobře ani špatně, zůstane šedé. Změna má vždy i šipku a znaménko, takže barva není jediná
  informace.
- **Bez srovnání:** když je retence metriky (`kept_days`) kratší než obě období, předchozí období
  je neúplné. Uzel místo procent ukáže „bez srovnání“ (šedě), graf jen toto období (bez čáry
  a legendy předchozího) a pod grafem je vysvětlení. Typicky jde o bezpečnostní události (90 dní)
  za 3 a 6 měsíců.
- **Graf:** spojnicový. Toto období je plná čára se světlou plochou, předchozí období přerušovaná
  čára. Úseky jsou rovné (`tension: 0`), protože křivka by vymýšlela hodnoty mezi dny. Body jsou
  vidět jen u týdnů (13 a 26 bodů), měsíc po dnech je čistá čára.
- **Filtry:** jsou na jednom místě, nejvýš dva (období + filtr metriky). Filtr metriky
  (`metric.filter`) se ukáže jen u metriky, která ho má. Nabízí jen hodnoty jejích záznamů
  a zúží jen graf (`metric.filtered`). Hlavička grafu ukáže část proti celku („Role: 45 z 337“),
  uzly zůstanou celé. „Vše“ filtr zruší. Hodnoty oblasti logu mají popisky ze stránky logu
  (`auditLogLabel`).
- **Adresa:** vybraný uzel, období a filtry jsou v query
  (`?metric=failed_logins&range=6m&filter_log_module=Auth`, `replaceUrl`), takže je zachová
  obnovení stránky i poslaný odkaz.
- **Přístupnost:**
  - uzly jsou `role="tablist"`: šipky a Home / End mezi nimi přepínají a přesouvají fokus;
  - graf má textové shrnutí v `aria-label` a v `aria-live`;
  - tlačítka období mají `aria-pressed`;
  - klikací plochy mají aspoň 32–44 px;
  - `prefers-reduced-motion` vypne animace.
- **Kompaktní horní část:** nástěnka nemá podtitulek. Hlavička je jeden řádek: nadpis se stavem
  aplikace (stav je sám přepínačem údržby, žádné samostatné tlačítko) a vpravo čas, Aktualizovat
  a nápověda. „Vyžaduje pozornost“ je jedno tlačítko s počtem vpravo na řádku „Vývoj v čase“,
  položky jsou až v popupu. Uzly jsou nízké a mezery mezi částmi malé, takže přehled s uzly je
  vidět bez posouvání.
- **Celá šířka:** nástěnka nemá maximální šířku. Skupiny uzlů jsou vedle sebe, když se vejdou
  (aspoň 320 px nebo 168 px na uzel), a zbytek řádku si dělí podle počtu uzlů (`--dtr-n`), takže
  řádek nikdy nekončí prázdným místem; skupina se 4 a více uzly má celý řádek.
- **Mobil:**
  - tlačítko Aktualizovat je jen ikona (text zůstává pro čtečky) a čas aktualizace je skrytý,
    takže nadpis, tlačítko a nápověda jsou v jednom řádku;
  - položky pozornosti jsou řádky přes celou šířku;
  - každá skupina uzlů je jeden řádek s tolika sloupci, kolik má uzlů (2 nebo 3);
  - graf má výšku 220 px;
  - řádky akcí mají popis zalomený na dva řádky.
- **Tmavý režim:** CSS používá tokeny. Graf čte barvy z týchž tokenů v obou režimech
  (`--color-zinc-900` je ve světlém téměř černá, v tmavém téměř bílá, takže žádné vlastní tmavé
  barvy) a po přepnutí režimu se vykreslí znovu (`UiThemeService.theme('admin')`).
- **Načítání:** všechny části (i vlastní seznamy aplikací a stav aplikace v hlavičce) čtou přes
  `DataHandler.getInBackground()`: chyba neotevře dialog, už zobrazená data zůstanou a požadavek
  nese `BACKGROUND_REQUEST` (`core/interceptors/background-request.ts`), takže `LoadingInterceptor`
  neukáže celostránkový překryv ani u pomalé odpovědi (stránka „neblikne“ při minutovém obnovení
  ani při přepnutí uzlu či filtru). Nástěnka zvýší `reload` každou minutu, když je záložka vidět, a hned po
  „Aktualizovat“. Takové načtení je tiché: graf se neztlumí a změní se bez animace
  (`update('none')`). Ztlumení je jen po změně období nebo filtru. Načítá jen změna `reload`
  nebo modulu, jiné vstupy ne. Chart.js se načte až s prvním grafem (vlastní chunk).
- **Chyby:** nepovedené obnovení nechá data a ukáže „Data se nepodařilo obnovit – údaje mohou být
  starší.“ (trendy, pozornost, poslední akce). Nepovedené první načtení pozornosti ukáže
  „Položky pozornosti se nepodařilo načíst.“ Výstup `(loaded)` trendů nese `true` / `false`,
  takže tlačítko „Aktualizovat“ se uvolní i po chybě a čas aktualizace se posune jen po úspěchu.
- **Pozornost bez počtu:** položka s `countable: false` (např. „Stav systému se nekontroluje“)
  ukáže jen text.
- **Peníze:** metrika s `unit: 'money'` (tržby, průměrná objednávka e-shopu) ukáže hodnoty jako
  částky své měny v uzlu, v části proti celku, v textovém shrnutí, na ose i v tooltipu grafu.

## Texty

Sdílené texty jsou v sekci `dashboard`:

- `attention_*`, `trends_*`, `range_*`, `delta_*`, `chart_*`, `activity_*`;
- `day_today` / `day_yesterday`;
- `filter_all`, `filter_summary`;
- `delta_unavailable`, `chart_summary_single`, `data_stale`, `attention_error`;
- `kept_days_note`.

Ve sdílené sekci jsou i texty, které má každá aplikace: `trend_changes`, `trend_log_entries`,
`trend_errors`, `group_operation`, `filter_log_module`, `attention_errors_recent` a
`attention_texts_missing`. Část je najde, když je sekce nástěnky nemá.

Sekce nástěnky modulu (např. `core-dashboard`, `shop-dashboard`) má `header_title`,
`trend_<key>` (a `trend_<key>_ratio` s `{pct}`), `group_<key>`, `filter_<key>`,
`filter_<key>_<hodnota>` a `attention_<key>` (a texty vlastních částí, např. `today_*`, `orders_*`). Popisky akcí jsou ze sekce stránky logu (`core-logs.event_*`,
`audit-log.event_*`), takže nový typ události potřebuje text jen jednou.

## Nástěnky

Lokálně je naplníš ukázkovými daty: `php artisan demo:core`, `demo:web`, `demo:project-portal`,
`demo:booking`, `demo:shop` ([setup.md](../setup.md#ukázková-data)).

| Nástěnka | Komponenta | Vlastní části |
|---|---|---|
| core | `CoreDashboardComponent` (`admin/core-pages/dashboard`) – `module="core"`, všechny filtry akcí | – |
| web | `apps/web/admin/dashboard` – `appId="web"` | – |
| projektový portál | `apps/project-portal/admin/dashboard` – `appId="project-portal"` | – |
| rezervace | `apps/booking/admin/dashboard` – `appId="booking"` | `[dashboardTop]` dnešní rezervace (`<app-dashboard-list>`, `booking/dashboard/today` – jen zobrazené sloupce a počet všech; předchozí požadavek se zruší); signál `booking.reservations.changed` → `reload()` |
| e-shop | `apps/shop/admin/dashboard` – `appId="shop"` | `[dashboardBottom]` poslední objednávky (`shop/dashboard/recent-orders` – bez kontaktu kupujícího, částky v měně objednávky) |

Co přesně ukazují, popisuje [api/dashboard.md](../api/dashboard.md) a manuál (KB `*-dashboard`).

## Nástěnka nové aplikace

1. API: `DashboardSource` aplikace a `dashboardPermission()` v manifestu, viz
   [api/dashboard.md](../api/dashboard.md#metriky-nové-aplikace).
2. Komponenta: `<app-module-dashboard module="<id>" section="<id>-dashboard" appId="<id>"
   [log]="<ID>_AUDIT_LOG" logsRoute="/admin/<id>/logs" logsPermission="<id>-view-logs"
   [activityFilters]="APP_ACTIVITY_FILTERS">`. Vlastní části vlož se `dashboardTop` /
   `dashboardBottom` a načítej je znovu na `(reloaded)`.
3. Texty `header_title`, `trend_<key>`, `group_<key>` a `attention_<key>` do sekce
   `<id>-dashboard` (cz + en).
4. Testy podle `apps/web/admin/dashboard/dashboard.component.spec.ts` a článek KB nástěnky.
