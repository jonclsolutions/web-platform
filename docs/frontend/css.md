<!--
  @file css.md
  @path docs/frontend/css.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Guide (in Czech) of the CSS of the Angular app: where styles live, how a component
  gets them, the tokens, the rules for where a new style goes, and what to avoid.
  @dependencies erp/src/styles.css, erp/src/app/shared/styles/*, erp/src/app/admin/shared-styles/*
-->

# Průvodce CSS

Toto je mapa stylů aplikace. Přečti si ji před přidáním nebo přesunutím CSS. Globální vstupní bod
je [`erp/src/styles.css`](../../erp/src/styles.css); vše ostatní je CSS komponent plus sdílené
soubory popsané zde.

---

## 1. Myšlenka v jednom odstavci

Každá komponenta má vlastní `*.component.css`. Co několik komponent používá **stejně**, leží ve
složce `shared-styles/` na nejnižší úrovni, kterou mají všechny společnou, a komponenta si to
načte přes `styleUrls`. Barvy pocházejí z **tokenů**: surové hodnoty palety v jednom globálním
souboru a význam barvy (akcent, text, okraj …) v jednom `theme.css` na každý vzhled. Moduly na sobě
nikdy nezávisí do strany – web nikdy nenačítá soubory e-shopu, administrace a veřejná část se
potkávají jen v `app/shared/styles/`.

---

## 2. Kde styly leží

```
erp/src/
├── styles.css                              globální: html/body, scrollbar, importuje tokens.css
└── app/
    ├── shared/styles/                      ADMINISTRACE + VEŘEJNÁ ČÁST
    │   ├── tokens.css                      globální barevné primitivy (:root, --color-*)
    │   ├── base.css                        reset box-modelu pro komponentu (*, ::before, ::after)
    │   └── auth-form.css                   tmavý přihlašovací vzhled (barvy webu): tokeny + prvky karty (login, aktivace,
    │                                       obnova hesla, přihlášení portálu) – s <app-auth-shell>
    ├── shared/components/maintenance-shell/maintenance-shell.component.css   JEDINÁ stránka údržby
    │                                       každého modulu (web, e-shop, projektový portál, rezervace, dotazníky) – <app-maintenance-shell>
    │
    ├── admin/
    │   ├── shared-styles/                  celá administrace (core + každá aplikace, přihlášení, layout, intranet)
    │   │   ├── theme.css                   tokeny vzhledu administrace (--accent, --text, --border …)
    │   │   ├── page.css                    standardní stránka se seznamem: rozložení, chybový / informační
    │   │   │                               pruh, panel filtrů vedle tabulky (≥ 1024 px); lištu a její
    │   │   │                               tlačítka styluje sám ButtonBuilderComponent
    │   │   ├── dashboard.css               akce v hlavičce nástěnky      (<app-module-dashboard>)
    │   │   ├── settings-page.css           nastavení / editor překladů   (nastavení core, editor překladů)
    │   │   ├── modal.css                   obsah sdílený vyskakovacími okny: tlačítka patičky (.am-btn …)
    │   │   ├── badge.css                   barevné štítky stavu (tóny badge-tones.ts) v tabulkách a oknech
    │   │   ├── status.css                  stránky stavu (.ss-*): Core → Stav systému a detail serveru JS Serverů
    │   │   └── welcome-links.css           mřížka karet s odkazy         (uvítací stránky e-shopu a webu)
    │   ├── components/admin-modal/admin-modal.component.css   JEDINÝ rám každého okna administrace
    │   │                                   (pozadí, karta, hlavička, posuvné tělo, patička) – <app-admin-modal>
    │   ├── components/page-header/page-header.component.css   JEDINÁ hlavička každé stránky administrace
    │   │                                   (nadpis, podtitulek, akce, nápověda) – <app-page-header>
    │   ├── components/builders/row-button-builder/row-button-builder.component.css   JEDINÁ řada tlačítek
    │   │                                   (záložky stránky, filtry, přepínač zobrazení, záložky jazyků) – <app-row-button-builder>
    │   ├── components/dashboard/*.component.css   nástěnka modulu a její části: rozložení, pozornost, uzly
    │   │                                   s grafem, poslední akce, seznam záznamů (všechny nástěnky) – viz frontend/dashboards.md
    │   ├── components/app-status/app-status-control.component.css   stav aplikace + přepínač údržby
    │   ├── components/translation-editor/translation-editor-view.component.css   záložky jazyků
    │   └── components/builders/table-style.css  (buildery tabulek)
    │
    ├── public/
    │   └── legal/legal-page/legal-page.component.css   stránka GDPR / obchodních podmínek / cookies (web + e-shop)
    │
    └── apps/                               každá aplikace má své sdílené soubory
        ├── web/public/shared-styles/
        │   ├── theme.css                   tokeny vzhledu veřejného webu (tmavý grafit, limetkový akcent)
        │   ├── content-page.css            rám .content-page / .content-page-hero
        │   ├── cta.css                     řada výzvy k akci
        │   ├── faq-list.css                akordeon stránky FAQ; ze Služeb se z něj bere jen blok výzvy (.cta-block)
        │   ├── form-fields.css             stavy polí formuláře (kontakt + žádost o práci)
        │   └── animations.css              keyframes fadeUp
        ├── js-creator/admin/shared-styles/
        │   └── workspace.css               pracovní stránky JS Creatoru (výstupy, knihovna, nastavení)
        ├── shop/admin/shared-styles/
        │   └── list-page.css               doplňky objednávek a produktů k page.css core (řada nadpisu, okno formuláře)
        ├── shop/public/shared-styles/
        │   ├── theme.css                   tokeny vzhledu e-shopu
        │   └── quantity.css                výběr množství + tlačítka nákupu (košík + detail produktu)
```

Aplikace nikdy nepoužívá soubor jiné aplikace (runnery erp to kontrolují) – co sdílí dvě aplikace,
patří do `admin/shared-styles`, `public/shared-styles` nebo `shared/styles`.

Hlavička každého sdíleného souboru říká, co obsahuje a kdo ho používá (`@description`,
`@dependencies`, `@module`, `@usage`). Design veřejného webu popisuje
[docs/apps/web/design.md](../apps/web/design.md).

---

## 3. Jak komponenta dostane své styly

Komponenta vyjmenuje své soubory ve `styleUrls`, **od nejobecnějšího po vlastní soubor**:

```ts
// admin/components/translation-editor/translation-editor-view.component.ts
styleUrls: [
  '../../shared-styles/theme.css',                     // 1. look tokens
  '../../../shared/styles/base.css',                   // 2. shared base
  '../../shared-styles/settings-page.css',             // 3. shared layout
  './translation-editor-view.component.css',           // 4. own rules - always last
],
```

Proč na pořadí záleží: o pravidlech se stejnou specificitou rozhoduje pořadí, takže vlastní soubor
komponenty musí být poslední – může přepsat cokoli sdíleného. Při přidání souboru toto pořadí drž.

Proč `styleUrls`, a ne globální `styles.css`: Angular omezí každý soubor uvedený ve `styleUrls` na
komponentu (emulované zapouzdření). Sdílený soubor se proto chová přesně jako kopie uvnitř
komponenty – stejná specificita, žádné prosakování do jiných komponent. Pravidla komponenty ve
`styles.css` by byla globální a mohla by změnit stránky, na které jsi nesáhl.

Důsledek omezení: CSS komponenty styluje jen prvky **své šablony**. Nikdy nedosáhne do podřízené
komponenty, obsahu vloženého přes `[innerHTML]` ani do overlaye CDK. Styluj je v komponentě, která
je vykresluje.

---

## 4. Tokeny

### 4.1 Barevné primitivy – `app/shared/styles/tokens.css`

Surové hodnoty palety na `:root`, dostupné všude (jednou je importuje `styles.css`):

```css
color: var(--color-zinc-900);
background: var(--color-emerald-50);
```

- Názvy: `--color-<paleta>-<odstín>` (50 nejsvětlejší … 900 nejtmavší), plus `--color-white` /
  `--color-black`. Prefix `--color-` je povinný – několik komponent si definuje vlastní `--white`,
  `--accent` …, a globální token se stejným názvem by je potichu přepsal nebo byl přepsán.
- Žádný význam. O tom, co je „akcent“ nebo „text“, rozhoduje vzhled (theme).
- Barva použitá jen v jednom vzhledu (např. limetková `#c6f24e` veřejného webu) patří do `theme.css`
  toho vzhledu, ne sem.

### 4.2 Vzhledy (themes) – `theme.css`

Aplikace má čtyři vzhledy, které používají **stejné názvy tokenů s jinými hodnotami**:

| Vzhled | Soubor | Používají ho |
|---|---|---|
| administrace (světlý, zinc) | `admin/shared-styles/theme.css` | layout administrace, edit-roles, knowledge base, editor překladů (texty webu / e-shopu), **veřejný projektový portál** (kromě objednávkového formuláře) |
| veřejný web (tmavý grafit, limetkový akcent) | `apps/web/public/shared-styles/theme.css` | úvod, o nás, FAQ, reference, služby, pozice, detail pozice, patička; objednávkový formulář projektového portálu opakuje hodnoty ve vlastním `:host` (aplikace nikdy nenačítá soubory jiné aplikace) |
| veřejný e-shop (světlý, černý) | `apps/shop/public/shared-styles/theme.css` | košík, katalog, pokladna, detail produktu, hlavička, patička, buildery |
| přihlášení (tmavý, barvy webu) | `shared/styles/auth-form.css` | přihlášení do administrace, aktivace účtu, obnova hesla, přihlášení projektového portálu (`<app-auth-shell>`) |

Vzhled je blok `:host { --accent: …; }`, takže je omezený jako každý soubor komponenty a vzhledy
se nikdy nestřetnou.

- **Jen tokeny, které definuje každý uživatel vzhledu**, jsou v něm. Komponenta, která používá
  token, jenž vzhled nemá, si ho definuje sama.
- **Komentáře „local value“**: když komponenta potřebuje pro token vzhledu jinou hodnotu, ponechá si
  vlastní deklaraci za vzhledem, označenou takto:
  ```css
  --border-mid: #e4e4e7; /* local value – admin theme.css: #e0e0dd */
  ```
  Změna hodnoty ve vzhledu takové komponenty **nezmění**. U každé zvaž, zda vlastní hodnotu odebrat.
- **Dědičnost**: vlastní vlastnosti (custom properties) dědí podřízené komponenty. Stránky
  administrace vykreslené uvnitř layoutu administrace dostanou tokeny layoutu bez načtení vzhledu.
  Nepřidávej komponentě `theme.css` jen proto, že používá `var(--accent)` – pokud už dědí správnou
  hodnotu, přidání vzhledu může změnit, co dědí její potomci.
- **Projektový portál** je veřejná stránka ve vzhledu administrace; načítá `theme.css`
  administrace. Je to jediné místo, kde veřejný kód používá sdílený soubor administrace (výslovné
  rozhodnutí projektu). Jeho veřejný objednávkový formulář (`/projects/order/:token`) místo toho
  používá tmavý vzhled veřejného webu; přepínač jazyka portálu má pro něj tmavou variantu
  (`class="pp-lang--dark"`).
- Stránky údržby (`public/*/…-maintenance`) si schválně drží vlastní paletu.

---

## 5. Kam patří nový styl?

```
Používá ho JEDNA komponenta?                     → *.component.css té komponenty
Používá ho STEJNĚ několik komponent …
   … jednoho modulu (např. jen admin e-shopu)    → shared-styles/ toho modulu
   … několika modulů administrace (core/shop/web) → admin/shared-styles/
   … několika veřejných modulů (web/shop)         → public/shared-styles/
   … administrace I veřejné části                 → app/shared/styles/
Je to hodnota barvy použitá v administraci I veřejně? → tokens.css (--color-*)
Je to význam barvy v jednom vzhledu?               → theme.css toho vzhledu
```

Pravidla sdílených souborů:

1. **Vše ve sdíleném souboru musí platit pro každou komponentu, která ho načítá.** Když jedna
   stránka potřebuje variantu, nech ji ve vlastním souboru stránky (je poslední a vyhraje), nebo
   vytvoř druhý sdílený soubor pro menší skupinu. Nikdy nepřidávej pravidlo do sdíleného souboru
   „kvůli jedné stránce“.
2. **Závislosti jen nahoru**: stránka → `shared-styles/` vlastního modulu → `admin/` nebo
   `public/shared-styles` → `app/shared/styles/`. Nikdy do strany (web ↛ shop) a nikdy
   administrace ↔ veřejná část (kromě portálu, §4.2).
3. **Stejný selektor, stejný význam.** Když stránky sdílí blok pod různými názvy tříd, dej prvkům
   sdílenou třídu vedle vlastní (`class="faq-hero content-page-hero"`), místo aby sdílený soubor
   vyjmenovával třídy stránek.
4. **Soubory pojmenovávej podle obsahu** (`dashboard.css`), ne podle toho, kdo je používá.
5. Každý nový soubor a blok dokumentuj šablonou CSS
   (`docs/code_documentation/doc_CSS_comment_block.json`).

---

## 6. Recepty

**Nová stránka administrace se seznamem** (tabulka + lišta, jako logy nebo kupóny)
```ts
styleUrls: ['../../../../admin/shared-styles/page.css', './my-page.component.css'],   // from apps/<app>/admin/<page>/
```
Vynech `./my-page.component.css`, pokud stránka nemá vlastní pravidla – prázdné CSS soubory
nenechávej.

**Prostor kolem stránky administrace** – nastavuje ho jen oblast stránky (`main.admin-content`
v `admin-layout.component.css`: 12 px nahoře, 16 px vlevo / vpravo, 16 px dole; telefon
8 / 8 / 12 px; hlavička stránky drží 12 px od obsahu, telefon 10 px). Kořenový prvek stránky
**nemá vnější padding ani margin** (`max-width` pro úzké formuláře je v pořádku), takže každý
nadpis a tabulka začíná na stejném místě. Stránka na plnou výšku od své výšky odečte
`var(--content-pad-top)` a `var(--content-pad-bottom)`.

**Nová veřejná obsahová stránka** (jako o nás nebo FAQ)
```html
<section class="my-page content-page">
  <header class="my-hero content-page-hero"> … </header>
```
```ts
styleUrls: ['../shared-styles/theme.css', '../shared-styles/content-page.css', './my-page.component.css'],
```
**Nadpis** hero sdílený není – stránky používají různé velikosti nadpisu, styluj ho ve stránce.

**Nová barva**: použitá v administraci i veřejně → přidej `--color-…` do `tokens.css`; použitá
v jednom vzhledu → přidej token do jeho `theme.css`; použitá jednou → literál v komponentě je
v pořádku.

**Řada tlačítek** (záložky stránky, filtr, přepínač zobrazení, záložky jazyků) – nikdy vlastní styl:
```html
<app-row-button-builder kind="tabs" [items]="tabItems" [active]="activeTab" (selected)="switchTab($event)" />
```
```ts
private readonly tabButtons = new RowButtonItems();
get tabItems(): RowButton[] {
  return this.tabButtons.update([{ value: 'company', label: this.strings.tab_company, icon: 'building' }, …]);
}
```
`kind` tabs / filter / nav (odkazy), `size="sm"` uvnitř karet a pro jazyky
(`languageRowButtons(languages)`), `[stretch]="true"` pro záložky stránky (na mobilu přes celou
šířku). Obalová třída na prvku ho jen umístí (margin), vzhled zůstává v builderu.

**Přihlašovací stránka** (login, aktivace, obnova, přihlášení aplikace) – nikdy vlastní rozložení:
```html
<app-auth-shell [tagline]="…">                       <!-- admin pages: <app-admin-auth-shell> -->
  <app-auth-language-switcher authLang [languages]="…" [current]="…" (selected)="…" />
  <form class="auth-form"> … .field-group, .field-input, .submit-btn … </form>
  <div class="auth-card-footer"> <a class="back-link">…</a> </div>
</app-auth-shell>
```
```ts
styleUrls: ['…/shared/styles/base.css', '…/shared/styles/auth-form.css', './my-page.component.css'],
```

**Stránka údržby** modulu – nikdy vlastní styl: předej texty a data modulu do
`<app-maintenance-shell [heading] [text] [note] [actionLabel] [actionLink] [languages] [email] [phone] …>`
(vzhled: `shared/components/maintenance-shell/maintenance-shell.component.css`).

**Vyskakovací okno (modal)** – nikdy vlastní pozadí, kartu, hlavičku ani patičku: obsah vlož do
sdíleného rámu (hlavička a patička zůstanou na místě, tělo se posouvá; Escape, pozadí a tlačítko
zavřít žádají o zavření; zámek posouvání stránky, fokus a sémantika pro čtečky jsou součástí):
```html
@if (open) {
  <app-admin-modal [heading]="…" [subheading]="…" size="md" [closeDisabled]="saving" (dismissed)="close()">
    … content (an element with data-autofocus gets the focus) …
    <ng-container modal-footer>
      <button type="button" class="am-btn am-btn--secondary" (click)="close()">…</button>
      <button type="button" class="am-btn am-btn--primary" (click)="save()">…</button>
    </ng-container>
  </app-admin-modal>
}
```
```ts
styleUrls: ['…/admin/shared-styles/modal.css', './my-popup.component.css'],   // the footer buttons are in YOUR template
```
`size` sm 440 / md 620 / lg 900 / xl 1100 px / full (celá obrazovka – pracovní okno jako přehledy);
`level="prompt"` pro otázku, která se otevře nad jiným oknem. Tlačítka v hlavičce (před tlačítkem
zavřít): `<ng-container modal-header-actions>`. Okno s vlastním rozložením a posouváním (boční
panel + obsah) nastaví `[flush]="true"` – tělo nemá padding a neposouvá se, obsah ho vyplní. Obsah
od okraje k okraji (sekce s pruhy nadpisů přes celou šířku) nastaví `[padded]="false"` – žádný
padding, tělo se posouvá dál. Tlačítka smazání jsou `am-btn am-btn--danger`. Stránka nikdy sama
nezamyká posouvání (žádná třída `modal-open` na body, žádná volání ScrollLockService) – dělá to rám.
Formulář s tlačítkem odeslání v patičce ho propojí přes id: `<form [id]="formId">` +
`<button type="submit" [attr.form]="formId">`. Co rám ještě nemá (např. tlačítka v hlavičce), se do
rámu přidá jako nový slot – nikdy se nekopíruje do okna.

**Dialogy** – nikdy vlastní okno pro otázku, hlášku nebo heslo:
`ConfirmDialogService.open(title, message)`, `AlertDialogService.open(title, message, type)` a
`PasswordDialogService.open({ title, message?, highlight?, warning?, label?, confirmLabel?, submit })`
(`submit(password)` vrací `null` = hotovo, text = chyba pod polem).

**Změna akcentu administrace**: uprav `admin/shared-styles/theme.css`, pak vyhledej
`local value – admin theme.css`, abys viděl, které komponenty si drží vlastní hodnotu.

---

## 7. Nedělej

- Nedávej pravidla komponent do `erp/src/styles.css` (stanou se globálními).
- Nedávej názvy vzhledu (`--accent`, `--text`, `--border` …) na `:root`.
- Nepoužívej `::ng-deep` – podřízenou komponentu styluj v ní.
- Nestav vlastní overlay / kartu / hlavičku okna – použij `<app-admin-modal>` (§6).
- Nekopíruj blok z jiné stránky – přesuň ho do správného souboru `shared-styles/` a načti ho.
- Nenechávej nepoužívané třídy, když ze šablony odebereš značky.
- Nedávej stránce administrace vlastní vnější padding / margin (a nepoužívej staré třídy ve stylu
  Tailwindu `container mx-auto p-4` – Tailwind tu není, nic nedělají).

---

## 8. Historie – úklid 2026-10

Strukturu výše zavedl úklid, který zachoval vykreslený výsledek **stejný**:

| | Před | Po |
|---|---|---|
| CSS soubory | 97 | 96 (26 sdílených souborů, 23 mrtvých souborů odstraněno) |
| Řádky | 29 634 | 25 300 |
| Deklarace | 19 393 | 16 004 |
| Šestimístné hex literály v CSS komponent | 2 523 | 397 |

Co se změnilo: tokeny vzhledu zkopírované do 25 komponent se přesunuly do tří `theme.css`; 2 033
barevných literálů teď používá primitivy `--color-*`; 390 pravidel, která byla stejná v několika
souborech, se přesunulo do sdílených souborů; 251 pravidel, jejichž třídy žádná šablona
nepoužívá, bylo smazáno (např. `*-hero-eyebrow`, starý `file-drop-area`, přepínač údržby v layoutu
administrace); 99 deklarací přepsaných pozdějším pravidlem se stejným selektorem ve stejném souboru
bylo zahozeno; 20 nepoužívaných a 3 vyprázdněné CSS soubory smazány.

Jak se ověřila „stejnost“: pro každou z 89 komponent (plus globální soubor) se styl, který sestaví
Angular – `styleUrls` v pořadí, vložené `@import`, zploštělé vnořování a `@media`, vyhodnocené
tokeny – porovnal s původním commitem: každý selektor drží stejnou výslednou hodnotu každé
vlastnosti a pravidla, která se mohou potkat na jednom prvku se stejnou specificitou, drží své
pořadí. U odstraněných pravidel se ověřilo, že žádná šablona nemá odpovídající prvek. Plus
`ng build` (development i production).

Schválně ponecháno (žádná vizuální změna nebyla dovolena):
- nadpisy hero, `.cta-btn`, `.cta-block` – mezi stránkami podobné, ale ne stejné;
- barevná pravidla typů událostí (`.ev-*`) v nástěnkách – jejich pořadí vůči dynamicky přidávaným
  třídám se nesmí změnit;
- drobné rozdíly uvnitř vzhledu administrace – `--border-mid` (označený „local value“) a `--ease`
  (0.16s / 0.18s), `--radius-lg`, `--radius-md`, které některé komponenty definují s jinými
  hodnotami, a proto zůstávají v nich; sjednoť je záměrně, pokud to design dovolí.
