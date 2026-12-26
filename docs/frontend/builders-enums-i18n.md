<!--
  @file builders-enums-i18n.md
  @path docs/frontend/builders-enums-i18n.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Guide (in Czech): how values stored in the database (status / priority / boolean
    columns) become translated text in the shared builders (table, form, filter, details).
  @dependencies erp/src/app/admin/components/builders/*, labeled-options.ts, docs/frontend/admin-i18n.md
-->

# Hodnoty výčtů a booleany ve sdílených builderech

Tento dokument navazuje na [admin-i18n.md](admin-i18n.md) a popisuje, jak se **hodnoty uložené
v databázi** (sloupce status / priority / thema / boolean) stanou přeloženým textem v
`TableBuilderComponent`, `FormBuilderComponent` a `FilterFormBuilderComponent` – sdílených
builderech, které si `AdminLocalizationService` **samy neinjektují** (viz 5.3 předchozího
dokumentu), a přesto musí ukázat přeložený text.

## 1. Princip – builder text nikdy nezná, jen ho předá dál

Žádný ze tří builderů nerozhoduje, **jak** se hodnota přeloží. Jen vyhledá existující dvojici
`{value, label}`, kterou mu **stránka** (přes svůj `*.config.ts`) předala v
`InputDefinition.options` / `FilterColumns.options`. Builder je tak nezávislý na jazyce i na tom,
kolik jazyků administrace podporuje – to je úkol stránky, která si `AdminLocalizationService`
injektuje.

```
*.config.ts (zná i18n)
   │  vytvoří {value: 'in_progress', label: 'Rozpracováno'}
   ▼
InputDefinition.options / FilterColumns.options
   │  (prostá data, uvnitř žádný odkaz na i18n)
   ▼
FormBuilderComponent / FilterFormBuilderComponent / TableBuilderComponent
   │  jen vyhledají: options.find(o => o.value === rawValue)?.label
   ▼
Zobrazený text
```

## 2. Kanonická hodnota vs. popisek – jeden zdroj pravdy

Sloupce jako `status` / `priority` / `thema` mají dvě různé role:

- **`value`** – řetězec, který se posílá do API a ukládá do databáze. **Nikdy se nepřekládá.**
  Validace backendu (`in:new,in_progress,done,cancelled`) i filtrování v databázi
  (`WHERE status = ?`) pracují jen s touto hodnotou.
- **`label`** – text, který vidí uživatel. Přeložený, závislý na jazyce.

Postup (referenční implementace `user-request.config.ts`):

```typescript
import { mapLabeledOptions } from '../../components/builders/labeled-options';

const SECTION = 'user-request';

// 1) Canonical VALUES - English slugs, never translated
export const USER_REQUEST_STATUS_VALUES: string[] = ['new', 'in_progress', 'done', 'cancelled'];

// 2) slug -> i18n key (NOT slug -> text)
const STATUS_LABEL_KEYS: Record<string, string> = {
  new: 'status_new',
  in_progress: 'status_in_progress',
  done: 'status_done',
  cancelled: 'status_cancelled',
};

// 3) The shared helper returns the {value, label} pairs
options: mapLabeledOptions(SECTION, USER_REQUEST_STATUS_VALUES, STATUS_LABEL_KEYS, i18n)
```

Tato trojice (`_VALUES` + `_LABEL_KEYS` + `mapLabeledOptions()` z `labeled-options.ts`) je jediné
místo, odkud čte formulář, filtr i (nepřímo) tabulka – nikde jinde v komponentě žádná duplicitní
definice hodnot.

## 3. Jak to čte `FormBuilderComponent`

Pole formuláře typu `select` dostane své `options` přímo v `InputDefinition`:

```typescript
{
  column_name: 'status',
  type: 'select',
  options: mapLabeledOptions(SECTION, USER_REQUEST_STATUS_VALUES, STATUS_LABEL_KEYS, i18n),
  ...
}
```

`FormBuilderComponent` dvojice jen vykreslí jako
`<option [value]="opt.value">{{ opt.label }}</option>` – uvnitř žádná logika i18n. Když se
formulář otevře k úpravě, `normalizeSelectValues()` porovnává uloženou hodnotu z databáze
s hodnotami `options`, ne s popisky – proto `value` v `options` musí odpovídat databázi
**přesně** (slug, ne text).

## 4. Jak to čte `FilterFormBuilderComponent`

Šablona filtru (`filter-form-builder.component.html`) podporuje dvojici `{value, label}` i prostý
řetězec:

```html
@for (option of $any(column.options); track option) {
  <option [value]="option?.value !== undefined ? option.value : option">
    {{ option?.label !== undefined ? option.label : option }}
  </option>
}
```

S `option.value` se použije dvojice (přeložený text, anglický slug jako hodnota); bez něj je
prostý řetězec hodnotou i textem. Filtr dostane přeložené volby bez jakékoli změny builderu –
`*.config.ts` jen předá `mapLabeledOptions(...)` místo prostého seznamu hodnot.

## 5. Jak to čte `TableBuilderComponent`

`getCellValue()` ve větvi `default` (vše, co není `currency` / `date` / `boolean` / `image`)
vyhledá stejnou dvojici – ne ve vlastní konfiguraci, ale v `InputDefinitions`, které stránka
předává tak jako tak pro formulář (`[inputDefinitions]="formFields"`):

```typescript
default:
  const fieldDef = this.inputDefinitions.find(i => i.column_name === column.key);
  if (fieldDef?.options) {
    const option = fieldDef.options.find(opt => String(opt.value) === String(value));
    return option ? option.label : value;
  }
  return value;
```

**Důsledek:** když pole definice formuláře nemá `options` (typicky `type: 'text'` bez pevného
seznamu), tabulka ukáže surovou hodnotu z databáze (slug) – žádná chyba, ale ani překlad. Textovému
poli, jehož hodnoty pocházejí z pevného seznamu (např. `thema` v `user-request`, volný textový
vstup veřejného formuláře), přidej `options: mapLabeledOptions(...)` i u `text`: formulář `options`
textového pole ignoruje, tabulka je čte.

`String(opt.value) === String(value)` porovnává řetězce, takže číselné i textové slugy fungují
stejně.

**Volné texty se nerozbijí:** hodnota mimo pevný seznam způsobí, že `options.find()` vrátí
`undefined`, a metoda vrátí surovou hodnotu – ukáže se beze změny, ne jako prázdná buňka nebo chyba.

## 6. Postup převodu dalšího sloupce / tabulky

Postup je v celém projektu stejný (Core / Web / Shop), mění se jen tabulka a `*.config.ts`:

1. **Najdi všechny DISTINCT hodnoty** v produkčních datech (`SELECT DISTINCT status FROM ...`),
   ne jen ve vzorových datech.
2. **Migrace** – `UPDATE ... SET status = 'slug' WHERE status = 'starý text'` pro každou hodnotu
   + nová výchozí hodnota.
3. **Validace backendu** (`Store*Request` / `Update*Request`) – změň `in:Starý text,Jiný text`
   na `in:slug_one,slug_two`.
4. **`*.config.ts`** – slugy v poli `..._VALUES`, `..._LABEL_KEYS` podle nových slugů (klíče i18n
   a texty v JSON obvykle zůstanou stejné).
5. **Pole formuláře a filtru** – obojí přes `mapLabeledOptions()`.
6. Ověř, že **žádné** pole se stejným seznamem hodnot (typicky volné pole `text`, viz `thema` výše)
   nezůstalo bez `options` – jinak tabulka ukáže slug místo popisku, i když filtr a formulář fungují.

Kroky 2–3 se musí vydat **spolu** s krokem 4, nikdy zvlášť (stará data by neprošla novou validací
nebo by select nenašel volbu odpovídající staré hodnotě).

## 7. Booleany – `shared.yes` / `shared.no`

Sloupce typu boolean (`type: 'boolean'`) nejsou dvojice `options`, ale pevná dvojice klíčů sekce
JSON `shared`, společná celé administraci:

```typescript
// TableBuilderComponent.getCellValue() / DetailsBuilderComponent
case 'boolean':
  return (value == true || value === 'true' || value == 1)
    ? this.i18n.getValue('shared.yes')
    : this.i18n.getValue('shared.no');
```

Tabulka i detail používají **stejné** klíče – ukazují stejnou hodnotu z databáze (`is_active`,
`is_featured` …) v jiném kontextu a v celé administraci se musí shodnout na „Ano“. Žádná změna
`*.config.ts` není potřeba.

## 8. Co builder NIKDY nedělá

- **Nezjišťuje aktuální jazyk.** Vždy dostane hotový přeložený `label` zvenku –
  `AdminLocalizationService` se injektuje jen ve stránce / `*.config.ts`, ne v builderu.
- **Nerozhoduje o kanonické hodnotě.** `value` v `options` musí přesně odpovídat databázi –
  builder jen porovnává, nikdy nenormalizuje ani nehádá.
- **Neřeší chybějící `options`.** Bez voleb builder vrátí surovou hodnotu – to je chybějící
  konfigurace stránky, ne chyba builderu (viz kapitoly 5–6).

## Odmítnutý formulář a neuložené změny

- Stránka uzavírá formulář operátorem `closesFormWhenSaved()` (`BaseDataComponent`). Po chybě zůstane otevřený se vším, co je vyplněné:
  `FormRefusalService` odemkne tlačítko a vypíše důvody u polí. `finalize` formulář nikdy nezavírá.
- Formulář se před zavřením ptá, když se v něm něco změnilo. Okno s vlastním formulářem to má přes `asksUnsaved` na `<app-admin-modal>`
  (`admin/shared-forms/asks-unsaved.directive.ts`); tlačítko Zrušit volá `frame.requestClose()`. Velké formuláře porovnávají stav
  (`admin/shared-forms/unsaved.ts`).
