<!--
  @file README.md
  @path docs/apps/project-portal/README.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Overview (in Czech) of the application Project portal: what it does, where its code
    lives, its pages, API, tables, permissions, hooks into the core and tests.
  @dependencies api/app/Apps/ProjectPortal, erp/src/app/apps/project-portal, api/tests/Apps/ProjectPortal
-->

# Projektový portál

Obchodní příležitosti s veřejným objednávkovým formulářem, objednávky, zákaznické projekty
(milníky, aktualizace, schvalování, vlákna se zprávami, soubory, šablony projektů) a jejich
**klientský portál** – zákazník se do svého projektu přihlásí jednorázovým heslem a kódem.

## Kde je kód

| Část | Cesta |
|---|---|
| API | `api/app/Apps/ProjectPortal` (manifest `ProjectPortalApp.php`, `routes.php`) |
| Frontend | `erp/src/app/apps/project-portal` (manifest `project-portal.app.ts`, `admin/`, `public/`) |
| Testy | `api/tests/Apps/ProjectPortal`, specy vedle kódu v `erp/src/app/apps/project-portal` |
| Manuál administrace | `api/app/Apps/ProjectPortal/Resources/knowledge-base` |

## Stránky

| Administrace (`/admin/project-portal/…`) | Veřejně |
|---|---|
| `dashboard`, `sales-leads`, `sales-orders`, `projects`, `projects/templates`, `projects/:id(/:section)`, `settings`, `logs` | `/projects/order/:token` (objednávkový formulář), `/projects/login/:token`, `/projects/:token` (portál), `/projects/maintenance`; staré `/order_form/:token` přesměruje |

## API, data, oprávnění

- API: `project-portal/…`, `projects/…`, `sales_leads/…`, `sales_orders/…` (administrace),
  `projects/public/…` a `project-portal/public/…` (portál, session tokenem v hlavičce,
  kontrola viditelnosti projektu při každém požadavku).
- Tabulky `project_portal_*`: projekty a jejich části (milníky, aktualizace, schvalování,
  vlákna, účty a kódy přihlášení portálu, šablony), příležitosti, objednávky, nastavení,
  předvolby, log.
- Oprávnění: `view-project-portal` (záložka), `project-portal-view-dashboard`,
  `project-portal-view-logs`, `project-portal-set-maintenance-mode`,
  `project-portal-settings-view` / `-update`, `project-portal-sales-leads-*`,
  `project-portal-sales-orders-view|update|delete`, `project-portal-projects-*`.
- Napojení na core (`ProjectPortalApp`): údržba, retence (projekty 10 let, prošlé relace portálu),
  kalendář, upozornění, okamžité aktualizace (vlastní prefix signálů, kanál portálu), historie
  záznamů, uploady a přílohy, texty po centrálních jazycích (`languageModule()`).
- Odkaz na objednávkový formulář platí 30 dní; jednorázová hesla se nikdy neukládají v prohlížeči.

## Další dokumenty

- [docs/security.md](../../security.md) – bezpečnost a GDPR platformy (portál, formuláře)
