<!--
  @file README.md
  @path docs/apps/__app__/README.md
  @project JS web-platform
  @author JS
  @created __YEAR__
  @description Overview (in Czech) of the application __NAME__: what it does, where its code lives,
    its pages, API, tables, permissions, hooks into the core and tests.
  @dependencies api/app/Apps/__APP__, erp/src/app/apps/__app__, api/tests/Apps/__APP__
-->

# __NAME__

Co aplikace dělá (2–3 věty pro člověka, který ji vidí poprvé).

## Kde je kód

| Část | Cesta |
|---|---|
| API | `api/app/Apps/__APP__` (manifest `__APP__App.php`, `routes.php`) |
| Frontend | `erp/src/app/apps/__app__` (manifest `__app__.app.ts`, `admin/`) |
| Testy | `api/tests/Apps/__APP__`, specy vedle kódu v `erp/src/app/apps/__app__` |
| Manuál administrace | `api/app/Apps/__APP__/Resources/knowledge-base` |

## Stránky

Administrace (`/admin/__app__/…`): `logs`.

## API, data, oprávnění

- API: `__app__/…` (administrace).
- Tabulky `__app_snake___*`: log.
- Oprávnění: `view-__app__` (záložka), `__app__-view-logs`.
- Napojení na core (`__APP__App`): auditní log.

## Další dokumenty

Další dokumenty aplikace patří do této složky (`docs/apps/__app__/`).
