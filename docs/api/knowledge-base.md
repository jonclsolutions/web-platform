<!--
  @file knowledge-base.md
  @path docs/api/knowledge-base.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Guide (in Czech) of the manual of the administration (knowledge base): its files,
    permission values, adding a page, links, search, chapters of tabs and the help button.
  @dependencies api/resources/knowledge-base/*.json, App\Support\KnowledgeBase\KnowledgeBase,
    KnowledgeBaseTest
-->

# Knowledge base (interní manuál administrace)

Obsah manuálu, který se ukazuje na `/admin/intranet/knowledge-base`. Stránky core leží ve složce
`api/resources/knowledge-base/`; každá aplikace má stránky o sobě ve stejných třech souborech
v `app/Apps/<App>/Resources/knowledge-base/` (`AppManifest::knowledgeBasePath()`), které s nimi
slučuje `KnowledgeBase` – odebraná aplikace si své stránky vezme s sebou. Soubory leží mimo
veřejnou složku; číst je můžou jen přihlášení uživatelé přes `GET /api/knowledge-base`
a `GET /api/knowledge-base/pages/{id}`. Každý uživatel dostane jen stránky a sekce, které mu
povolují jeho oprávnění (`App\Support\KnowledgeBase\KnowledgeBase`).

## Soubory

- `structure.json` obsahuje část nezávislou na jazyce. Je to jediné místo, kde se nastavuje přístup.
  - `id`: slug routy (`/admin/intranet/knowledge-base/{id}`), kebab-case. Po zveřejnění ho nikdy
    neměň.
  - `group`: skupina menu, jedna z `general`, `roles`, `core` nebo id aplikace (`web`, `shop`,
    `project-portal`, `booking`, `surveys` …). Nadpis pochází z klíče administrace `knowledge-base.nav_group_{group}`.
  - `order`: pořadí v menu. Skupiny se řadí podle svého nejnižšího `order`.
  - `permission`: kdo stránku vidí. Obvykle je to oprávnění stránky administrace, kterou popisuje
    (stejná hodnota jako `data.permission` v `admin-routing.module.ts`).
  - `sections`: volitelná mapa `key` sekce → oprávnění. Použij ji pro sekce o akcích, které
    potřebují víc než zobrazení, např. vytvoření, úpravu nebo smazání.
  - `adminPage`: volitelná cesta stránky administrace pod `/admin/<group>/`, kterou stránka popisuje.
    Vypne-li ji nastavení aplikace (`AppManifest::switchedOffPages()`), zmizí i z manuálu.
  - `devNote`: poznámka pro vývojáře. Nikdy se neposílá do prohlížeče.
- `cz.json`, `en.json` a další jazykové soubory obsahují texty každé stránky: `navLabel`,
  `header` a `sections`. Sekce má volitelný `key`, volitelný `heading` a své `blocks`.

## Hodnoty oprávnění

- `null`: každý přihlášený uživatel.
- `"core-administrators-view"`: uživatelé s tímto oprávněním.
- `"a|b"`: uživatelé s kterýmkoli z uvedených oprávnění.
- `"sysadmin"`: jen role sysadmin.

Sysadmin vždy vidí všechno. Stránka nebo sekce, kterou uživatel vidět nesmí, se vynechá; skrytá
stránka odpoví 404 stejně jako neexistující.

## Přidání stránky

1. Přidej stránku do `structure.json` (`id`, `group`, `order`, `permission`) – stránku core do
   `api/resources/knowledge-base/`, stránku aplikace do její složky. Id musí být jedinečná přes
   core i všechny aplikace.
2. Přidej stránku se stejným `id` do každého jazykového souboru (téže složky).
3. Pro omezení sekce jí dej `key` v každém jazykovém souboru a ten klíč namapuj ve
   `structure.json` → `sections`.
4. Používej jen tyto typy bloků:
   - `text`, `lead`: `content`.
   - `alert`: `variant` (info, warning, success nebo danger) a `content`.
   - `note`: `highlight` a `content`.
   - `image`: `path` pod `erp/src/assets/kb/` (servírováno jako `/assets/kb/…`; složka zatím
     neexistuje – vytvoř ji s prvním obrázkem), `alt` a `caption`.
   - `link`: `label`, `url` a `external`.
   - `list`: `ordered` a `items`.
   - `grid`: `cards` s `title` a `text`.
   - `flow`: `steps` s `label`, `text` a `active`.
5. Spusť testy API. `KnowledgeBaseTest` ověří, že soubory k sobě sedí: každá stránka existuje
   v každém jazyce, klíče oprávnění jsou známé, typy bloků platné a každý odkaz v textech někam vede.

## Odkazy v textech

Libovolný text bloku může obsahovat odkazy zapsané jako `[text](cíl)` (administrace je vykreslí;
hledání ukazuje jen `text`). Cíle:

- `#key` – kapitola téže stránky: sekce s tímto `key` (dej sekci `key` ve všech jazycích;
  `chapter-NN` pro číslovanou kapitolu, `tab-<záložka>` pro kapitolu záložky).
- `kb:stránka` nebo `kb:stránka#key` – jiná stránka manuálu (a její kapitola).
- `/admin/<modul>/<stránka>` (volitelně `?dotaz`) – stránka administrace.
- `https://…`, `mailto:…`, `tel:…` – ven.

Odkaz, který čtenář otevřít nesmí (kapitola nebo stránka skrytá oprávněními, stránka
administrace bez oprávnění), se ukáže jako prostý text. Text v hranatých závorkách bez `(cíl)` –
např. zástupné texty `[Název firmy]` – zůstane textem. Odkaz na stránku aplikace, která není
nainstalovaná, je také jen text (test ho připouští, viz `LINKED_APP_PAGES` v `KnowledgeBaseTest`).

## Hledání

`GET /api/knowledge-base/search?q=&lang=` hledá ve stránkách a sekcích, které uživatel smí vidět:
každé slovo s aspoň 2 znaky musí začínat některé slovo sekce, na velikosti písmen a diakritice
nezáleží a koncovky se vynechávají (`KnowledgeBase::stem()`: „jazyků“ najde „jazyky“, „zákazníci“
najde „zákazník“). Nejvýš je stránka, jejíž popisek v menu obsahuje hledaná slova, pak její
nadpis, pak nadpis sekce; z jedné stránky nejvýš 3 sekce. Každý výsledek má stránku, index sekce
(`kb-s-N`), úryvek a pozice nalezených slov. Hledání v administraci (horní lišta) používá stejná
pravidla pro názvy a klíčová slova stránek.

## Kapitola záložky

Stránka administrace se záložkami předá svému `<app-page-header>` `[helpChapter]="'tab-' + activeTab"`;
tlačítko „?“ pak otevře manuál na sekci s klíčem `tab-<záložka>` (fragment `kb-k-<key>`). Záložka
bez takové sekce otevře začátek stránky.

## Tlačítko nápovědy na stránkách administrace

Každá stránka administrace má v manuálu vlastní stránku. Routa ji jmenuje v `data.help`, např.
`{ path: 'administrators', ..., data: { help: 'administrators', permission: 'core-administrators-view' } }`.
Tlačítko nápovědy („?“) vpravo nahoře na stránce pak otevře
`/admin/intranet/knowledge-base/administrators`. Tlačítko je `<app-page-help>`
(`erp/src/app/admin/components/page-help`), které vykresluje `<app-page-header>`. „Nápověda“
v hlavičce administrace vždy otevře úvod manuálu.

Nová stránka administrace proto potřebuje i stránku v manuálu (kroky výše, stejné `permission`
jako routa). Dokud není návod napsaný, obsahuje stránka krátký zástupný text. `KnowledgeBaseTest`
selže, když stránka administrace nemá `help`, stránka manuálu neexistuje nebo má jiné čtenáře
než routa.

Stránka, která v požadovaném jazyce chybí, se ukáže anglicky, jinak česky.
