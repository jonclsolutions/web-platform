<!--
  @file admin-i18n.md
  @path docs/frontend/admin-i18n.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Guide (in Czech) of the static i18n of the admin UI (AdminLocalizationService):
    files, structure, patterns of components, interpolation, common mistakes, a new language and
    the checklist of a new component.
  @dependencies erp/src/app/core/services/admin-localization.service.ts,
    erp/src/assets/i18n/admin/*, erp/src/app/apps/*/admin/i18n/*
-->

# Vícejazyčná administrace (Admin i18n)

Tento dokument popisuje **statický systém i18n administrace** – překlad samotné administrace
(tlačítka, popisky, hlášky), **ne** obsahu veřejného webu.

## 1. Dva nezávislé systémy i18n – nemíchej je

Projekt má **dva úplně oddělené** systémy překladů:

| | `LocalizationService` | `AdminLocalizationService` |
|---|---|---|
| Co překládá | Obsah **veřejného webu** (texty stránek a e-shopu) | UI **administrace** (tlačítka, popisky, hlášky) |
| Zdroj | Soubory překladů API (modul = aplikace), upravované na stránce textů aplikace (editor překladů) | Statické JSON soubory přibalené k frontendu |
| Kdo text upravuje | Administrátor v UI | Vývojář, přímo v JSON souboru |
| Obvyklý počet jazyků | 1–2 (na web) | Může vyrůst na 10+ |

**Nikdy je nemíchej.** Text tlačítka administrace je vždy `AdminLocalizationService`.
Veřejné texty popisuje [docs/api/public-translations.md](../api/public-translations.md).

## 2. Jak to funguje

### Zdroj dat
Každý jazyk má vlastní JSON soubor:
```
erp/src/assets/i18n/admin/cz/cz.json
erp/src/assets/i18n/admin/en/en.json
```
s vlajkou vedle (`cz.png`, `en.png`).

Každá aplikace s vlastní administrací (`adminI18n` v manifestu, `src/app/apps/apps.registry.ts`)
má své texty vedle svého kódu:
```
erp/src/app/apps/<app>/admin/i18n/cz.json
erp/src/app/apps/<app>/admin/i18n/en.json
```
(`angular.json` je kopíruje do `assets/i18n/apps/<app>/admin/i18n/`). Obsahují sekce jejích
stránek (`sales-orders`, `shop-products`, `projects` …) a její klíče sdílených sekcí: názvy jejích
položek a sekcí menu a její název / popis (`admin-layout`), její záznamy kalendáře (`calendar`),
popisy jejích oprávnění (`permission-descriptions`), její druhy retence (`retention-settings`),
její skupinu manuálu (`knowledge-base`) a editoru rolí (`edit-roles`). `AdminLocalizationService`
načte soubor core se soubory všech aplikací a sloučí je po sekcích, takže odebraná aplikace si své
texty vezme s sebou. Nový jazyk proto potřebuje svůj soubor v core I v každé aplikaci.

### Struktura JSON
Plochá mapa **sekce → klíče**:
```json
{
  "shared": { "confirm": "Potvrdit", "cancel": "Zrušit" },
  "user-request": { "table_header": "Webový formulář", "btn_edit": "Upravit" }
}
```
- `shared` – texty společné celé administraci (Uložit / Zrušit / Chyba …). Automaticky se
  slučují do KAŽDÉ sekce.
- Každý další klíč nejvyšší úrovně = jedna stránka / komponenta (`user-request`, `edit-roles`,
  `settings` …).
- `permission-descriptions` – popisy klíčů oprávnění v editoru rolí, podle `permission_key`
  (klíč bez překladu ukáže anglický popis uložený v databázi).
- Sekce sdílených stránek administrace core – aplikace je nekopíruje, sekce její stránky obsahuje
  jen to, co je její vlastní:
  - `audit-log` – sloupce, filtry a lišta každé stránky logu (AuditLogPageComponent); sekce stránky
    (`core-logs`, `web-logs`, `shop-logs`, `project-portal-logs` …) obsahuje jen `table_header`,
    `event_<typ>` a `module_<modul>`;
  - `dashboard` – texty každé nástěnky modulu (sdílené části `admin/components/dashboard`)
    a texty, které má každá aplikace (metriky logu, `group_operation`, `attention_errors_recent`);
    sekce nástěnky (`core-dashboard`, `web-dashboard` …) obsahuje `header_title`, `trend_<key>`,
    `group_<key>` a `attention_<key>` (viz [dashboards.md](dashboards.md));
  - `translation-editor` – editor textů / názvů stránek (TranslationEditorViewComponent); sekce
    stránky (`edit-website`, `edit-eshop`) obsahuje nadpis stránky, své další záložky a názvy svých
    stránek (`pt_page_*`) a má přednost před sdíleným textem;
  - `media-slots` – záložka Média a panel médií vizuálního editoru (MediaSlotsEditorComponent,
    MediaSlotCardComponent); sekce stránky obsahuje `tab_media`, skupiny stránek
    (`media_page_<stránka>`) a názvy svých slotů (`media_slot_<klíč s _>`);
  - `login` – přihlašovací stránka (vnořené skupiny `labels`, `errors`, `otp`, `forgot` …).

### Chybějící překlad nikdy nepředstírá jiný jazyk
Když chybí klíč nebo celá sekce, `AdminLocalizationService.getValue()` vrátí doslovný text
`Cannot load text` – **nikdy** potichu nepoužije jiný jazyk. Chybějící překlad musí být vidět
a snadno k nalezení (v UI hledej `Cannot load text`). Text, který chybět smí, se čte přes
`findValue()` (5.5).

### Jak se jazyk vybírá a ukládá
- Volba se ukládá **jen v `localStorage` prohlížeče** – žádný sloupec v databázi, žádný endpoint
  API. Je to předvolba prohlížeče.
- Výběr jazyka je v hlavičce `AdminLayoutComponent`.

### Datum a čas
`AdminLocalizationService.getDateLocale()` mapuje interní kód jazyka (`cz`, `en`) na locale
BCP-47 (`cs-CZ`, `en-US`) pro `DatePipe`. Nový jazyk potřebuje i registraci dat locale
v `app.config.ts` (`registerLocaleData(...)`), jinak `DatePipe` na neznámém locale selže.

Globální provider `LOCALE_ID` v `AdminLayoutComponent` zůstává `cs-CZ` – ovlivňuje jiné věci
(např. `CurrencyPipe`), ne data v administraci.

## 3. Přidání textu do existující komponenty

**Vzor A – komponenta dědí z `BaseDataComponent`:**

```typescript
export class MyComponent extends BaseDataComponent<...> {
  protected override translationSection: string = 'my-page';

  // REQUIRED override, see 5.1 - always add it:
  public override t(key: string): string {
    return this.i18n.getValue(`my-page.${key}`);
  }
}
```
V šabloně: `{{ strings.some_key }}` (přes `getMergedSection`) nebo `{{ t('some_key') }}`;
v `.ts` `this.t('some_key')` pro imperativní texty (dialogy apod.).

**Vzor B – komponenta nedědí z `BaseDataComponent`** (sdílené buildery jako
`TableBuilderComponent`, `FormBuilderComponent`, `GraphBuilderComponent`, nebo samostatné stránky
jako `PersonalInfoComponent`, `WelcomePageComponent`):

```typescript
public readonly i18n = inject(AdminLocalizationService);
public get strings(): any { return this.i18n.getMergedSection('my-section'); }
public t(key: string): string { return this.i18n.getValue(`my-section.${key}`); }
```

Komponenta s `ChangeDetectionStrategy.OnPush` potřebuje v konstruktoru i:
```typescript
this.i18n.translations$.subscribe(() => this.cd.markForCheck());
```
jinak se po přepnutí jazyka nepřekreslí.

## 4. Texty s proměnnou (interpolace)

**Žádný šablonovací engine.** JSON obsahuje šablonu s `{zástupcem}`, který se v kódu nahradí přes
`.replace()`:

```json
"save_success": "Sekce byla uložena pro {name}."
```
```typescript
this.t('save_success').replace('{name}', role.role_name)
```

Tučný text uprostřed věty (např. `<strong>bez hesla</strong>`) se **rozdělí na klíče
prefix / tučně / suffix**, nikdy `[innerHTML]` – žádné riziko XSS kvůli tučnému písmu:
```json
"info_banner_prefix": "Účet se vytvoří ",
"info_banner_bold": "bez hesla",
"info_banner_suffix": ". Uživatel dostane e-mail..."
```
```html
{{ strings.info_banner_prefix }}<strong>{{ strings.info_banner_bold }}</strong>{{ strings.info_banner_suffix }}
```

Tvary množného čísla: klíče `_one`, `_few`, `_other` (čeština potřebuje `few` pro 2–4).

## 5. Časté chyby (a jak se jim vyhnout)

### 5.1 Chybějící přepsání `t()` → všude „Cannot load text“
Zděděné `BaseDataComponent.t(path)` čeká **celou cestu včetně sekce** (`'user-request.btn_edit'`),
ne krátký klíč. Volání `this.t('btn_edit')` bez vlastního přepsání nechá `getValue()` hledat
`btn_edit` na **nejvyšší úrovni JSON**, kde neexistuje → `Cannot load text`.

**Oprava:** každá komponenta s vlastní `translationSection` má přepsání ze vzoru A.

### 5.2 Nekonečná smyčka / NG0956 (tabulka se rozpadá)
Když konfigurace tabulky (sloupce, tlačítka) pochází z **tovární funkce** volané v **getteru**
(`get buttons() { return createButtons(this.i18n); }`), každé čtení vrátí nové pole nových
objektů. `@for` s `track button` (identita) pak v každém průchodu detekce změn vidí „jinou
kolekci“ → Angular celou tabulku zboří a postaví znovu → což spustí další průchod → nekonečná
smyčka.

**Oprava, dvě části:**
1. V šablonách `@for` vždy sleduje **stabilní klíč**, nikdy identitu: `track col.key`,
   `track button.action` – nikdy `track col` / `track button`.
2. Tovární konfigurace **nepočítej v getteru**. Ulož je do obyčejného pole plněného v konstruktoru
   přes odběr:
   ```typescript
   buttons: Core.TableButtons[] = [];

   constructor(...) {
     super(...);
     this.i18n.translations$.subscribe(() => {
       this.buttons = createButtons(this.i18n);
       this.cd.markForCheck();
     });
   }
   ```
   `translations$` je `BehaviorSubject` – odběr dostane hodnotu hned a znovu při každém načtení /
   přepnutí jazyka, takže texty se objeví, jakmile JSON dorazí.

### 5.3 Sdílené komponenty si nesmí injektovat službu i18n
`MultiFileUploadComponent` se používá na veřejném webu (`LocalizationService`) i v administraci
(`AdminLocalizationService`). Injektování jedné z nich by ji v druhém kontextu rozbilo.

**Oprava:** taková komponenta zůstane čistě prezentační – texty si nikdy nehledá sama, dostává je
přes `@Input() textOverrides` s neutrálními anglickými náhradami. Konzument (administrace nebo
veřejná část) vezme texty ze své vrstvy i18n a předá je jako prostá data.

### 5.4 Hodnoty uložené v databázi ≠ zobrazený text
Pole jako `status` / `priority` mají hodnotu, která se posílá do API a ukládá do databáze,
a popisek, který vidí uživatel. **Hodnota se nikdy nepřekládá** – je to kanonický anglický slug,
podle kterého backend validuje a filtruje. Překládá se jen popisek – viz
[builders-enums-i18n.md](builders-enums-i18n.md):

```typescript
options: mapLabeledOptions(SECTION, ['new', 'in_progress', 'done'], STATUS_LABEL_KEYS, i18n)
```

### 5.5 Text, který nemusí existovat – `findValue()`
Popisek složený z dat (`media_slot_<klíč>`, `kind_<druh>`) nebo volitelné přepsání sdíleného textu
může chybět. Čti ho přes `findValue(cesta)`, který vrátí `null`, a použij náhradu:
`this.i18n.findValue(path) || slot.key`. **Nikdy** neporovnávej výsledek `getValue()` s klíčem –
`getValue()` u chybějícího klíče vrací `Cannot load text`, ne klíč, takže taková náhrada nikdy
nezabere. Ve specech vrací stub `findValue` ve výchozím stavu `null`.

## 6. Přidání nového jazyka

1. Vytvoř `erp/src/assets/i18n/admin/{kód}/{kód}.json` (zkopíruj strukturu `en.json`, přelož
   hodnoty) a `{kód}.png` (vlajka) a `erp/src/app/apps/<app>/admin/i18n/{kód}.json` každé aplikace.
2. Přidej záznam do `ADMIN_AVAILABLE_LANGUAGES` v `admin-localization.service.ts`.
3. Přidej mapování locale do `DATE_LOCALE_MAP` ve stejném souboru (např. `de: 'de-DE'`).
4. Zaregistruj data locale pro `DatePipe` v `app.config.ts`:
   ```typescript
   import localeDe from '@angular/common/locales/de';
   registerLocaleData(localeDe, 'de-DE');
   ```

Žádná další změna kódu není potřeba – každá komponenta čte aktuální jazyk dynamicky.

## 7. Checklist nové komponenty

- [ ] Najdi každý natvrdo napsaný text v `.html` a `.ts` (i chybové hlášky, `aria-label`,
      `title`, placeholdery).
- [ ] Přidej klíče do **obou** JSON souborů (`cz.json`, `en.json`) do stejné sekce – core, nebo
      aplikace, ke které stránka patří (`erp/src/app/apps/<app>/admin/i18n/`).
- [ ] Nastav `translationSection` (vzor A) nebo injektuj službu (vzor B).
- [ ] Když dědí z `BaseDataComponent`, přidej přepsání `t()` (5.1).
- [ ] S `OnPush` a bez `BaseDataComponent` přidej `translations$.subscribe(markForCheck)`.
- [ ] Když má stránka vlastní `*.config.ts` (sloupce / tlačítka tabulky), použij tovární funkce
      plněné v konstruktoru (ne getter – viz 5.2).
- [ ] Zkontroluj `@for` v šabloně – `track` musí používat stabilní klíč, nikdy identitu objektu.
- [ ] Text, který může chybět, čti přes `findValue()` (5.5).
- [ ] `console.error` / `console.warn` (logy pro vývojáře) se **nepřekládají** – koncový uživatel
      je nikdy nevidí.
- [ ] Technické konstanty (klíče oprávnění, CSS třídy, cesty API) se **nepřekládají**.
- [ ] Po změně otestuj v obou jazycích a hledej `Cannot load text`.
