<!--
  @file README.md
  @path docs/apps/web/README.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Overview (in Czech) of the application Web: what it does, where its code lives, its
    pages, API, tables, permissions, hooks into the core, tests and further documents.
  @dependencies api/app/Apps/Web, erp/src/app/apps/web, api/tests/Apps/Web
-->

# Web

Veřejný web firmy a jeho správa: úvod, služby, reference, o nás, kontakt, FAQ, kariéra a veřejná
znalostní báze; poptávky z kontaktního formuláře, žádosti o práci, texty a obsah webu, média
a vložené prvky ostatních aplikací. Web obsluhuje kořen domény (`servesSiteRoot()`).

## Kde je kód

| Část | Cesta |
|---|---|
| API | `api/app/Apps/Web` (manifest `WebApp.php`, `routes.php`) |
| Frontend | `erp/src/app/apps/web` (manifest `web.app.ts`, `admin/`, `public/`) |
| Testy | `api/tests/Apps/Web`, specy vedle kódu v `erp/src/app/apps/web` |
| Manuál administrace | `api/app/Apps/Web/Resources/knowledge-base` |
| Obsah veřejné znalostní báze o provozu platformy (texty 5 jazyků) | `api/app/Apps/Web/Resources/kb-content` |

## Stránky

| Administrace (`/admin/web/…`) | Veřejně |
|---|---|
| `dashboard`, `welcome-page`, `user-request` (poptávky), `job-applications` (žádosti o práci), `edit-website` (texty, FAQ, pozice, reference, média, vložené prvky) + `edit-website/editor` (vizuální editor), `logs` | `/home`, `/services`, `/references`, `/about-us`, `/contact`, `/faq`, `/jobs`, `/jobs/:id`, `/knowledge-base`, `/maintenance`, `/404` (vše s jazykem v adrese, `/cs/…`) |

Navigace veřejného webu: hlavička Domů · Služby · O nás · Kontakt, vedle ní Projekty · FAQ;
mobilní menu navíc Znalostní báze, patička navíc Kariéra a Znalostní báze. Web neodkazuje na
jiné aplikace – e-shop běží dál na `/shop`, jen na něj hlavička ani patička nevedou.

## API, data, oprávnění

- API: `web/…` (administrace); veřejně `web/public/status` (údržba), `public/web/…` (FAQ,
  pozice, reference, znalostní báze) a formuláře `POST raw_request_commissions` (poptávka)
  a `POST job_applications` (žádost o práci) – limit `public-form` + `PublicFormGuard`.
- Tabulky `web_*`: nastavení webu, log, žádosti o práci, poptávky, FAQ, pozice, reference,
  veřejná znalostní báze.
- Oprávnění: `view-web` (záložka), `web-view-dashboard`, `web-view-web-logs`,
  `web-set-maintenance-mode`, `web-user-requests-*`, `web-job-applications-*`,
  `web-edit-website-view` / `-update`, `web-welcome-page-view`.
- Napojení na core (`WebApp`): údržba (`availability()`), retence, kalendář, upozornění, historie
  záznamů, uploady, texty po jazycích (`translationPermission()`, `languageDeleted()`,
  `contentMissing()`), média (`mediaSlots()`), stránky pro vložené prvky (`embedPages()`), sitemap.
- **Snímek administrace na homepage** (`home.hero`) se ukládá **bezztrátově** (`'lossless' => true`:
  WebP lossless na serveru, PNG při zmenšení v prohlížeči) v šířkách 800 / 1600 / 2720 px (2720 =
  rámeček 1360 px na 2× displeji). Ztrátové WebP rozmazávalo drobný text snímků; fotky zůstávají
  ztrátové (mnohem menší soubory). Nahrávej snímek aspoň 2720 px široký.
- **Veřejná znalostní báze – obsah o provozu platformy** (`WebKbSystemContent`, 2026-12):
  monitoring, aktualizace, kontroly zranitelností, zálohy, bezpečnostní monitoring, přístup,
  záznam změn, GDPR a server – 9 bloků se 4 podbloky, bez obrázků (obrázky nahrazených bloků
  se smažou). Migrace `2026_12_08_000001_web_kb_platform_content` ho nahraje jen
  do znalostní báze, kterou nikdo neupravil v administraci (žádný řádek uložený po vytvoření,
  žádný obrázek); upravenou nechá a vypíše, jak ji nahradit:
  `docker compose exec app php artisan web:kb-platform-content` (zeptá se, `--force` bez otázky;
  zapíše se do logu webu). Texty se uloží jen v jazycích webu. Když se změní provoz (např. čas
  noční zálohy), uprav `content.json` i texty na webu.

## Další dokumenty

- [content.md](content.md) – obsah webu (FAQ, pozice) v administraci
- [design.md](design.md) – design veřejného webu (rozměry, barvy, typografie, pohyb)
- [docs/api/public-translations.md](../../api/public-translations.md) – texty veřejných stránek
