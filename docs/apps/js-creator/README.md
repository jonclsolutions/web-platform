<!--
  @file README.md
  @path docs/apps/js-creator/README.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Overview (in Czech) of the application JS Creator: what it does, where its code
    lives, its pages, API, tables, permissions, hooks into the core and tests.
  @dependencies api/app/Apps/JsCreator, erp/src/app/apps/js-creator, api/tests/Apps/JsCreator
-->

# JS Creator

Grafika příspěvků na sociální sítě z vlastních šablon – bez AI, jen v administraci. Každý účet
má soukromý pracovní prostor: šablony s editorem (renderer Canvas 2D), bloky použitelné
v šablonách, sady šablon v několika velikostech, generování v prohlížeči (fotky se nikdy
nenahrávají), výstupy ve složkách (detail, ZIP, koš), knihovna obrázků a písem, kvóty.

## Kde je kód

| Část | Cesta |
|---|---|
| API | `api/app/Apps/JsCreator` (manifest `JsCreatorApp.php`, `routes.php`) |
| Frontend | `erp/src/app/apps/js-creator/admin` (manifest `js-creator.app.ts`; renderer `admin/shared/render`, písma a ikony `admin/assets`) |
| Testy | `api/tests/Apps/JsCreator`, specy vedle kódu v `erp/src/app/apps/js-creator` |
| Manuál administrace | `api/app/Apps/JsCreator/Resources/knowledge-base` |

## Stránky

Jen administrace (`/admin/js-creator/…`): `image-templates` (+ `:id/edit`, `:id/generate`),
`image-sets` (+ `:id/generate`), `image-blocks` (+ `:id/edit`), `outputs`, `library`,
`settings`, `logs`. Veřejná část není.

## API, data, oprávnění

- API: `js-creator/…` (šablony, sady, bloky, výstupy a složky, knihovna, předvolby, nastavení,
  využití, log); dokument šablony validuje `TemplateDocument`, PNG z prohlížeče
  kontroluje a převádí do formátu šablony `OutputImage`.
- Tabulky `js_creator_*`: šablony, sady, bloky, výstupy a jejich soubory, složky, knihovna
  (obrázky, písma), uložená vyplnění formuláře, osobní nastavení (barvy značky, sady hashtagů),
  nastavení aplikace, kvóty a využití, log.
- Oprávnění: `view-js-creator` (záložka), `js-creator-images-view|create|update|delete`,
  `js-creator-settings-view` / `-update`, `js-creator-view-logs`.
- Napojení na core (`JsCreatorApp`): retence (pracovní prostor), profily uploadů, citlivá
  oprávnění.

## Další dokumenty

- [assets.md](assets.md) – sada písem a ikon, licence, přidání písma
