<!--
  @file dashboards.md
  @path docs/frontend/dashboards.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Developer guide (in Czech) to the shared parts of the module dashboards in the
  admin: DashboardAttentionComponent, DashboardTrendsComponent and DashboardActivityComponent -
  what each shows, their inputs, the address of the selected metric and period, the texts, the
  accessibility rules, the reload every minute, the core dashboard built from them and how to move
  the dashboard of an application to them.
  @dependencies erp/src/app/admin/components/dashboard/*, CoreDashboardComponent, API
  core/dashboard/trends + attention (docs/api/dashboard.md)
-->

# Nástěnky modulů – sdílené části

Nástěnka má dávat nejdůležitější informace hned. Proto má tři části nad sebou, každá přes celou
šířku:

1. **Vyžaduje pozornost:** co je teď potřeba vyřešit, s odkazem přímo na ty záznamy.
2. **Vývoj v čase:** uzly s metrikami a pod nimi široký graf vybraného uzlu za 1, 3 nebo 6 měsíců.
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
| `<app-dashboard-attention>` | `module`, `section`, `reload` | `GET core/dashboard/attention`. Odkazy seřazené podle závažnosti (danger, warning, info) s počtem a textem `<section>.attention_<key>`. Bez položek ukáže zelený řádek „Vše v pořádku“. |
| `<app-dashboard-trends>` | `module`, `section`, `log` (popisky oblastí logu), `reload`; výstup `(loaded)` | `GET core/dashboard/trends`. Uzly ve skupinách (jeden tablist) a pod nimi spojnicový graf Chart.js (toto období plná čára s plochou, předchozí přerušovaná). Filtry jsou na jednom místě v hlavičce grafu: přepínač 1/3/6 měsíců (mění uzly i graf) a filtr metriky, jen když ho vybraná metrika má. Texty `<section>.trend_<key>`, `group_<key>`, `filter_<key>`. |
| `<app-dashboard-activity>` | `log` (`AuditLogPageConfig`), `logsRoute`, `reload` | Posledních 15 řádků logu po dnech (Dnes, Včera, datum), filtry Vše / Přihlášení / Změny / Chyby (`preset` API), odkaz na detail `?record=ID`. Popisky bere ze stránky logu (`auditLogLabel`). |

Společné typy a čisté funkce jsou v `dashboard.models.ts`:

- `trendDelta()`: změna a její význam podle tónu;
- `groupMetrics()`: metriky ve skupinách v pořadí API;
- `sparklinePoints()`: malá čára v uzlu;
- `linkParts()`: rozdělení odkazu na cestu a query;
- `activityKind()`: druh řádku logu (odmítnutá akce červeně, chyba oranžově).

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
- **Kompaktní horní část:** nástěnka nemá podtitulek. „Vyžaduje pozornost“ je jeden řádek
  (nadpis vedle položek). Uzly jsou nízké a mezery mezi částmi malé, takže přehled s uzly je
  vidět bez posouvání.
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
- **Načítání:** všechny části čtou přes `getQuietly`, takže chyba neotevře dialog a už zobrazená
  data zůstanou. Nástěnka zvýší `reload` každou minutu, když je záložka vidět, a hned po
  „Aktualizovat“. Takové načtení je tiché: graf se neztlumí a změní se bez animace
  (`update('none')`). Ztlumení je jen po změně období nebo filtru. Načítá jen změna `reload`
  nebo modulu, jiné vstupy ne. Chart.js se načte až s prvním grafem (vlastní chunk).
- **Chyby:** nepovedené obnovení nechá data a ukáže „Data se nepodařilo obnovit – údaje mohou být
  starší.“ (trendy, pozornost, poslední akce). Nepovedené první načtení pozornosti ukáže
  „Položky pozornosti se nepodařilo načíst.“ Výstup `(loaded)` trendů nese `true` / `false`,
  takže tlačítko „Aktualizovat“ se uvolní i po chybě a čas aktualizace se posune jen po úspěchu.
- **Pozornost bez počtu:** položka s `countable: false` (např. „Stav systému se nekontroluje“)
  ukáže jen text.

## Texty

Sdílené texty jsou v sekci `dashboard`:

- `attention_*`, `trends_*`, `range_*`, `delta_*`, `chart_*`, `activity_*`;
- `day_today` / `day_yesterday`;
- `filter_all`, `filter_summary`;
- `delta_unavailable`, `chart_summary_single`, `data_stale`, `attention_error`;
- `kept_days_note`.

Sekce nástěnky modulu (např. `core-dashboard`) má `header_title`, `header_subtitle`,
`trend_<key>` (a `trend_<key>_ratio` s `{pct}`), `group_<key>`, `filter_<key>`
a `attention_<key>`. Popisky akcí jsou ze sekce stránky logu (`core-logs.event_*`,
`audit-log.event_*`), takže nový typ události potřebuje text jen jednou.

## Nástěnka core

Lokálně ji naplníš ukázkovými daty příkazem `php artisan demo:core` ([setup.md](../setup.md#ukázková-data-core)).

`CoreDashboardComponent` (`admin/core-pages/dashboard`) skládá tři části pro modul `core`
a sekci `core-dashboard`. Poslední akce zobrazí jen s `core-logs-view`. Co přesně ukazuje, popisuje
[api/dashboard.md](../api/dashboard.md#nástěnka-core-coredashboardsource) a manuál (KB
`core-dashboard`).

## Převod nástěnky aplikace

Nástěnky aplikací zatím používají `BaseDashboardComponent` + `<app-dashboard-view>`. Převod jedné
aplikace:

1. API: `DashboardSource` aplikace v manifestu (`dashboardSources()`), viz
   [api/dashboard.md](../api/dashboard.md#metriky-aplikace).
2. Komponenta nástěnky: hlavička (`<app-page-header>` s „Aktualizovat“), pak
   `<app-dashboard-attention module="<id>" section="<id>-dashboard">`,
   `<app-dashboard-trends … [log]="<ID>_AUDIT_LOG">`
   a `<app-dashboard-activity [log]="<ID>_AUDIT_LOG" logsRoute="/admin/<id>/logs">`. Vlastní
   sekce aplikace (např. dnešní rezervace) přidej mezi ně.
3. Texty `trend_<key>` a `attention_<key>` do sekce `<id>-dashboard` (cz + en). Nepoužívané
   texty dlaždic a zkratek smaž.
4. Testy podle `admin/core-pages/dashboard/dashboard.component.spec.ts` a článek KB nástěnky.
