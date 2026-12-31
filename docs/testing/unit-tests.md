<!--
  @file unit-tests.md
  @path docs/testing/unit-tests.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Guide (in Czech) of the unit test runners in tests/unit_tests: the scripts, running
    them, the report, code coverage, the test database and how tests are written.
  @dependencies tests/unit_tests/**, api/phpunit.xml, erp/karma.conf.js
-->

# Unit testy

Spouštěcí skripty automatických unit testů Angular aplikace (`erp/`) a Laravel API (`api/`).
Samotné testy leží vedle kódu (`*.spec.ts` v `erp/src/...`, `*Test.php` v `api/tests/...`).
Složka `tests/unit_tests` je jen spouští a píše report.

```
tests/unit_tests/
├── run_all.sh           VŠECHNO: erp/run_all_erp.sh + api/run_all_api.sh, jeden společný report
├── report/              společný report run_all.sh (ignorovaný gitem)
├── lib/
│   ├── report.js        sdílený zapisovač reportu (report.html + report.xml)
│   └── run_all.js       společný runner, který používá run_all.sh
├── erp/
│   ├── run_all_erp.sh   všechny *.spec.ts v erp/src
│   ├── run_admin_core.sh  admin/ (stránky core, sdílené komponenty administrace, přihlášení, intranet, navigace) + apps.registry
│   ├── run_web_admin.sh   apps/web/admin
│   ├── run_web_public.sh  apps/web/public + public/not-found
│   ├── run_shop_admin.sh  apps/shop/admin
│   ├── run_shop_public.sh apps/shop/public
│   ├── run_project_portal_admin.sh   apps/project-portal/admin
│   ├── run_project_portal_public.sh  apps/project-portal/public
│   ├── run_js_creator_admin.sh       apps/js-creator/admin
│   ├── run_js_servers_admin.sh       apps/js-servers/admin
│   ├── lib/             runner (run.js) a konfigurace Karmy
│   └── report/          výsledek posledního běhu (ignorovaný gitem)
└── api/
    ├── run_all_api.sh   všechny sady PHPUnitu
    ├── run_core.sh      sada Core  (api/tests/{Unit,Feature}/Core) – administrace core + přihlášení
    ├── run_web.sh       sada Web   (api/tests/Apps/Web)
    ├── run_shop.sh      sada Shop  (api/tests/Apps/Shop)
    ├── run_project_portal.sh  sada ProjectPortal (api/tests/Apps/ProjectPortal)
    ├── run_js_creator.sh      sada JsCreator (api/tests/Apps/JsCreator)
    ├── run_js_servers.sh      sada JsServers (api/tests/Apps/JsServers)
    ├── run_other.sh     sada Other (api/tests/{Unit,Feature}/Other) – vše ostatní (právní dokumenty, import, …)
    ├── run_integration.sh  sada Integration (api/tests/Integration) – core se všemi nainstalovanými aplikacemi
    ├── lib/             runner (run.js) a mapování sekce → zdrojové soubory (sections.js)
    └── report/          výsledek posledního běhu (ignorovaný gitem)
```

Specy `core/` a `shared/` běží jen s `erp/run_all_erp.sh` (a `run_all.sh`). Sady bez vlastního
skriptu (např. `Booking`, `Surveys`) pustíš přes `cd api && php artisan test --testsuite Booking`.

Každý runner erp kontroluje i **hranice aplikací** (sada reportu „Application boundaries“): žádný
soubor `erp/src/app/apps/<app>/` neimportuje soubor jiné aplikace (aplikace se ptá registru,
`hasApp()`) a žádný soubor core (`erp/src/app` mimo `apps/`) neimportuje aplikaci – core na ně
dosáhne jen přes `apps/apps.registry.ts`. API kontroluje totéž v
`api/tests/Unit/Core/ApplicationBoundariesTest.php` (sada Core).

Spec core, který ho ověřuje **spolu s konkrétními aplikacemi** (jejich skutečné routy, menu nebo
texty), začíná `requiresApps('shop', …)` (`erp/src/testing/requires-apps.ts`): bez nich se test
přeskočí (pending), místo aby selhal. `tests/module_removal/check.sh <id>|all` spustí všechny
testy (sady API Core, Other a zbývající aplikace; všechny specy erp) v kopii repozitáře bez
aplikace – viz [docs/architecture.md](../architecture.md).

**Obrázky v testech:** Chrome kóduje `canvas.toBlob` až ve chvíli, kdy je stránka v klidu – na vytíženém serveru čeká
sekundu i déle na každý obrázek a test nestihne limit 5 s. Proto `erp/src/testing/canvas-setup.ts` (načítá se sám před
všemi specy) kóduje hned. Aplikace samotná se nemění.

## Spouštění

**V Dockeru (běžný způsob):** vývojový image má vše (PHP 8.5 + pcov, Node.js, Chromium) –
skripty spouštěj přes `./dev.sh`:

```bash
./dev.sh test                                         # = tests/unit_tests/run_all.sh v kontejneru
./dev.sh test --no-coverage
./dev.sh shell                                        # pak jakýkoli skript níže uvnitř kontejneru
```

Uvnitř vývojového kontejneru (nebo na hostiteli s nástroji), z libovolné složky, například:

```bash
tests/unit_tests/run_all.sh                           # všechny testy erp + api, společný report
tests/unit_tests/run_all.sh --no-coverage             # totéž bez pokrytí kódu (rychlejší)
tests/unit_tests/erp/run_admin_core.sh                # jedna sekce erp
tests/unit_tests/erp/run_web_admin.sh --no-coverage
tests/unit_tests/api/run_all_api.sh                   # jen všechny testy api
tests/unit_tests/api/run_core.sh --no-coverage        # jedna sekce api bez pokrytí
```

Požadavky (vše ve vývojovém image): Node.js, `npm ci` v `erp/`, Chrome nebo Chromium (najde se přes
`CHROME_BIN` nebo v PATH), PHP 8.4+ (api/composer.lock) s `pdo_sqlite` a `composer install` v `api/`.
Pro pokrytí kódu api ovladač pokrytí PHP: **pcov** (ve vývojovém image nainstalovaný, je-li pro
jeho verzi PHP k dispozici) nebo Xdebug. Bez ovladače testy api běží dál a report napíše
„coverage not available“.

Návratový kód: `0` vše prošlo, `1` aspoň jeden test selhal, `2` problém s přípravou (chybí
`node_modules` / `vendor`).

## Report

Každý běh přepíše složku reportu spuštěného skriptu (jen poslední běh):

| Skript | Složka reportu |
|---|---|
| `run_all.sh` | `tests/unit_tests/report/` – erp + api dohromady |
| `erp/run_*.sh` | `tests/unit_tests/erp/report/` |
| `api/run_*.sh` | `tests/unit_tests/api/report/` |

`run_all.sh` nejdřív spustí `erp/run_all_erp.sh`, pak `api/run_all_api.sh` a obojí sloučí do
jednoho reportu: názvy testů začínají svou částí (`erp › …`, `api › …`), souhrn ukazuje součty
a jeden řádek na část, pokrytí obou částí (souhrn + tabulka na část) a řádek po řádku
`coverage/erp/index.html` + `coverage/api/index.html`. `erp/report/` ani `api/report/` nemění.
Část, která nejde spustit (chybí `node_modules` / `vendor`), je ve společném reportu selhaná
položka `setup` a návratový kód je `2`. Chybějící Chrome/Chromium se hlásí jako selhaná položka
`Karma › test run` se zprávou, jak to opravit.

Každá složka reportu obsahuje:

- **report.html**: souhrn (co běželo, kdy, jak dlouho, celkem / prošlo / selhalo / přeskočeno,
  počet selhání podle typu) a číslovanou tabulku: název testu a PASS / FAIL / SKIP.
- **report.xml**: kompatibilní s JUnit. Každý selhaný test má typ, zprávu, očekávanou a skutečnou
  hodnotu (když je nástroj hlásí) a soubor s řádkem.
- **coverage/index.html**: pokrytí kódu řádek po řádku pro testované složky (erp) / sekci (api).

### Pokrytí kódu (erp)

Runnery erp měří pokrytí kódu ve výchozím stavu (`--no-coverage` ho vypne). Souhrn v report.html
ukazuje **příkazy, větve, funkce a řádky** zdrojových souborů testovaných složek, pak tabulku po
souborech s čísly nepokrytých řádků; report.xml má stejné hodnoty jako vlastnosti `coverage.*`.

- Počítá se každý soubor `*.ts` testovaných složek kromě speců, `*.d.ts` a souborů bez běhového
  kódu (jen rozhraní / typy, `index.ts`, který jen reexportuje).
- Zdrojový soubor, který žádný spec neimportuje, je uvedený jako **not loaded by any test – 0 %**,
  takže netestované soubory jsou vidět.
- Soubory mimo testované složky (např. `admin/components` při běhu `run_web_admin.sh`) se
  vykonají, ale nepočítají.

### Pokrytí kódu (api)

Runnery api měří pokrytí kódu přes pcov nebo Xdebug ve výchozím stavu (`--no-coverage` ho vypne).
Pokrytí PHP je po řádcích: report ukazuje **řádky** (vykonatelné řádky) a **metody** (metoda se
počítá, když proběhly všechny její řádky) po souborech, s čísly nepokrytých řádků.

- Každá sekce měří své soubory – vyjmenovává je `api/lib/sections.js`: **Core** (administrace
  core + přihlášení: login, 2FA, obnova hesla, aktivace, uživatelé, role, oprávnění, bezpečnostní
  monitoring, politika e-mailového přístupu, externí odkazy, auditní log), **Web**
  (`api/app/Apps/Web`: veřejné formuláře, nastavení webu, FAQ / pozice / reference, poptávky,
  žádosti o práci, importy, log webu), **Shop** (`api/app/Apps/Shop`: výloha, pokladna, simulace
  platby, katalog, objednávky, zákazníci, kupóny, způsoby dopravy / platby, import od dodavatele,
  log e-shopu, údržba), **ProjectPortal** (`api/app/Apps/ProjectPortal`: obchodní příležitosti,
  objednávky a objednávkový formulář, zákaznické projekty, klientský portál, šablony, nastavení,
  log portálu) a **Other** = každý soubor `api/app`, který není v žádné z nich (i JS Creator, JS Servery,
  Rezervace a Dotazníky – jejich pokrytí ukáže celý běh `run_all_api.sh`).
  `run_integration.sh` a `run_all_api.sh` měří celé `api/app`.
- PHPUnit si při měření drží řádky všech testů v paměti (celý běh asi 2 GB), runner mu proto dá
  `memory_limit=4G` bez ohledu na nastavení PHP. S měřením trvá celý běh api asi čtvrt hodiny.
- Runner zapíše dočasnou kopii `api/phpunit.xml`, jejíž `<source>` obsahuje jen soubory sekce,
  takže `coverage/index.html` ukazuje přesně měřené soubory.
- Soubor, jehož kód žádný test nevykonal, je uvedený jako **not loaded by any test – 0 %**; soubory
  bez vykonatelného kódu (rozhraní, prázdné základní třídy) se vynechávají.

### Testovací databáze (api)

Testy api běží na **SQLite v paměti** – čerstvá databáze pro každý test, nic se nedotkne vývojové
databáze MariaDB (`api/tests/TestCase.php` jinde odmítne běžet, `phpunit.xml` vynucuje
`DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`). Schéma pochází z `api/tests/Support/TestSchema.php`,
ne z migrací: schéma aplikace je SQL pro MariaDB `api/database/schema/baseline.sql` (načte ho
baseline migrace) plus pozdější Laravel migrace, které SQLite takto spustit neumí. Když migrace
mění testovanou tabulku, změň stejně `TestSchema.php` (tabulky aplikace v
`api/tests/Apps/<App>/Support/<App>Schema.php`). Helpery testů:
`api/tests/Support/InteractsWithAccounts.php` (oprávnění, role, účty, `signIn()`,
`assertSecurityEvent()`, `assertCoreLog()`) a `TestCase::failOn($table, 'INSERT|UPDATE|DELETE')`
pro vynucení chyby databáze.

### Současný stav

Celý běh 27. 12. 2026 (`./dev.sh test`), všechny testy prošly. Cíl pokrytí je **100 %**.

| | Řádky | Ostatní | Soubory, které žádný test nespustil |
|---|---|---|---|
| erp | 95,61 % | příkazy 93,7 %, větve 84,4 %, funkce 93,65 % | 7 |
| api | 90,95 % | metody 89,61 % | 82 |

| Část | Testů |
|---|---|
| **erp** – `erp/run_all_erp.sh` | **2862** |
| **api** – `api/run_all_api.sh` | **1688** |
| api, sada Core | 585 |
| api, sada Web | 120 |
| api, sada Shop | 410 |
| api, sada ProjectPortal | 135 |
| api, sada JsCreator | 113 |
| api, sada JsServers | 55 |
| api, sada Booking | 85 |
| api, sada Surveys | 28 |
| api, sada Other | 38 |
| api, sada Integration | 119 |

Kód, který nikdy nemůže proběhnout (např. větev pro tlačítko, které stránka nemá), se odstraní,
místo aby se vyjímal z pokrytí.

Typy selhání:

| Typ | Význam |
|---|---|
| syntax error | kód nejde rozparsovat (TypeScript TS1xxx, PHP ParseError) |
| parameter mismatch | špatný typ nebo počet argumentů; *expected* je typ nebo počet parametrů, *actual* to, co se předalo |
| type mismatch | přiřazená hodnota špatného typu |
| missing member or import | vlastnost, metoda nebo import, který neexistuje (např. spec testující odstraněný kód) |
| compile error / build error | jiné problémy kompilátoru nebo buildu |
| assertion failed | `expect(...)` / `assert...` neplatí; *expected* vs. *actual* |
| runtime error | výjimka vyhozená během testu (TypeError, …), i testy, které vůbec neproběhly, protože prohlížeč spadl |
| angular error | běhová chyba Angularu (NG0xxx) |
| timeout | asynchronní test nedoběhl včas |

Spec, který nejde zkompilovat, se Karmě neposílá. Každá jeho chyba kompilátoru je v reportu
uvedená jako selhání a všechny ostatní specy běží dál.

## Psaní testů

Každý test má hlavičkový komentář s **@description**, **@input** a **@output** (očekávaný
výsledek). Hlavička souboru odpovídá šabloně JSDoc / PHPDoc projektu (komentáře anglicky).
Příklady:

```ts
/**
 * @description Applying filters resets the page to 1 and reloads the table.
 * @input  applyFilters({ name: 'abc' }) while currentPage = 3
 * @output filters contain name 'abc', currentPage = 1, refreshData() called once
 */
it('applyFilters() merges the filters, resets the page and reloads', () => { … });
```

```php
/**
 * @description A blocked account is refused before the password is checked.
 * @input Blocked account, POST /api/login with the correct password.
 * @output 403; login_blocked_account event, login_blocked core log; no tokens.
 */
public function test_blocked_account_cannot_log_in(): void { … }
```

Testy api: `api/tests/Feature/<Sekce>/…` pro HTTP endpointy (požadavky přes celý stack),
`api/tests/Unit/<Sekce>/…` pro modely, middleware, služby, maily a příkazy; testy aplikace
v `api/tests/Apps/<App>/{Feature,Unit}`. Další pravidla testování: [docs/CODE_STANDARDS.md](../CODE_STANDARDS.md), kapitola 9.
