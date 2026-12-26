<!--
  @file response-format.md
  @path docs/api/response-format.md
  @project JS web-platform
  @author JS
  @created 2026
  @description The one response format of the Laravel API (in Czech): the envelope of records, lists, pages, meta and errors, and how the frontend reads it.
  @dependencies App\Traits\RespondsWithData, ResponseEnvelopeTest, erp/src/app/shared/interfaces/api-envelope.ts
-->

# Formát odpovědí API

Každá úspěšná odpověď Laravel API, která nese data, má JEDEN tvar (`App\Traits\RespondsWithData`,
používá ho každý controller přes základní `Controller`):

| Odpověď | Tvar | Controller |
|---|---|---|
| záznam / výsledek | `{ "data": { … } }` (201 pro vytvořený záznam) | `$this->respond($resource, 201)` |
| seznam | `{ "data": [ … ] }` | `$this->respond(XResource::collection($rows))` |
| stránka | `{ "data": [ … ], "meta": { "total", "per_page", "current_page", "last_page" } }` | `$this->respondPaginated($page, XResource::class)` |
| doplňující informace | `"meta": { … }` vedle `data` (např. `activation_email_sent`, `has_more_older_messages`) | `respond($data, 200, ['key' => …])` |
| bez dat | `204` bez těla, nebo `{ "message" }` | `response()->json(null, 204)` |
| chyba | `{ "message", "errors"? }` (+ `error_code`, `retry_after`, u 422 `failed` = porušené pravidlo každého pole pro překlad, viz `FailedRules`) – nikdy zabalená | `response()->json(['message' => …], 4xx)` |

Pravidla: záznamy vždy jdou přes API Resource (výslovný seznam polí, nikdy holý model); žádné ručně
stavěné `['data' => …]`, žádné příznaky `success` / `status`. `tests/Unit/Other/ResponseEnvelopeTest`
selže na tvaru úspěchu postaveném ručně. Na frontendu `DataHandler` / `PublicDataService` vracejí
`data`; `getPaginatedCollection()`, `getWithMeta()` a `postWithMeta()` vracejí obálku
(`ApiEnvelope` / `ApiPage` v `erp/src/app/shared/interfaces/api-envelope.ts`).

## Souběžná úprava a chybějící záznam

- Model s `HasEditVersion` vrací v detailu i seznamu `edit_version` (otisk upravovaných hodnot bez počítadel). Controller s `RefusesStaleEdit`
  odmítne uložení se starším otiskem: 409 `RECORD_CHANGED`. Kdo otisk nepošle, toho kontrola nebrzdí. Formulář ho posílá sám
  (`BaseDataComponent.updateData()`).
- Neexistující záznam je 404 `RECORD_NOT_FOUND` bez názvu třídy.
- Texty kódů a pravidel má administrace v `assets/i18n/admin/*` (`data-handler.codes`, `data-handler.rules`); pole bez známého pravidla ukáže
  hlášku API.
