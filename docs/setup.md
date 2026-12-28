<!--
  @file setup.md
  @path docs/setup.md
  @project JS web-platform
  @author JS
  @created 2026
  @description First-time setup of a local workspace (in Czech): init-workspace (Linux, macOS, Windows), the Docker and Laravel settings, the database, the local test login, a new application cloned from web-platform.
  @dependencies init-workspace.sh, init-workspace.cmd, dev/.env.example, api/.env.example
-->

# První nastavení

**Vše běží v Dockeru** – počítač potřebuje jen **Docker** (Engine + pluginy Compose a buildx)
a **git**. PHP 8.5 (stejná verze jako produkční image), Composer, Node.js 24, Chromium (unit testy),
MariaDB, Mailpit a phpMyAdmin jsou kontejnery, takže aplikace je na každém počítači stejná a nikdy
se nestřetne s balíčky systému. Na každé platformě platí **clone → init → dev**:

| | Linux (libovolná distribuce) | macOS | Windows 10 / 11 |
|---|---|---|---|
| 1. klon | `git clone <repo>` | `git clone <repo>` | `git clone <repo>` (Git for Windows) |
| 2. příprava | `./init-workspace.sh` | `./init-workspace.sh` | `init-workspace.cmd` (dvojklik nebo `.\init-workspace.cmd`) |
| 3. práce | `./dev.sh` | `./dev.sh` | `dev.cmd` (nebo `./dev.sh` v terminálu WSL) |
| Docker | nainstaluje skript správcem balíčků (Arch, Debian / Ubuntu, Fedora, openSUSE – zeptá se), jiné distribuce: [docs.docker.com](https://docs.docker.com/engine/install/) | Docker Desktop – nainstaluje skript přes Homebrew (zeptá se) | WSL 2 + Docker Desktop – nainstaluje `init-workspace.cmd` (`wsl --install`, `winget` – zeptá se) |
| poznámky | Docker startuje na vyžádání (`docker.socket`) | potřebuje [Homebrew](https://brew.sh) a `brew install bash` (macOS má bash 3.2; skripty se na novější přepnou samy) | projekt se klonuje **do WSL** (`~/<složka>`) – Docker je na `C:\` velmi pomalý a `ng serve` tam nevidí změny; uprav ho ve VS Code s rozšířením WSL (skript nabídne otevření) |

```bash
git clone git@github.com:jonclsolutions/web-platform.git
cd web-platform
./init-workspace.sh        # Windows: init-workspace.cmd
./dev.sh                   # Windows: dev.cmd
```

**Windows podrobně:** `init-workspace.cmd` zkontroluje WSL 2 (nabídne `wsl --install -d Ubuntu`,
pak restart a jedno spuštění Ubuntu pro vytvoření linuxového uživatele), Docker Desktop (nabídne
`winget install Docker.DockerDesktop`, pak odhlášení a přihlášení), spustí Docker Desktop
a zkontroluje jeho integraci s WSL, naklonuje projekt do linuxového domova
(`\\wsl.localhost\Ubuntu\home\<ty>\<složka>` – zkopíruje se jen commitnutá práce) a spustí tam
`./init-workspace.sh`. `dev.cmd` ve složce Windows pak spouští tuto kopii ve WSL (cesta uložená
v gitem ignorovaném `dev/wsl-workspace`); samotná složka Windows je jen spouštěč – pracuj v kopii ve
WSL. Konce řádků určuje `.gitattributes` (`*.sh` vždy LF), takže checkout s `core.autocrlf=true`
skripty nerozbije.

Ještě nemáš SSH klíč na GitHubu (`Permission denied (publickey)`)? Klonuj přes HTTPS
(`git clone https://github.com/jonclsolutions/web-platform.git`) – první krok skriptu připojí tento
počítač ke GitHubu přes SSH a pak nabídne přepnutí remote na SSH.

Skript je univerzální – stejný nezměněný soubor funguje pro web-platform i každou aplikaci z něj
naklonovanou (název aplikace je název složky). Spustit ho znovu jde kdykoli bezpečně; hotové kroky
se přeskočí a nic existujícího se nepřepíše.

| Krok | Co se stane |
|---|---|
| GitHub (SSH) | zkontroluje `ssh -T git@github.com`; když není připojeno, zeptá se, zda připojit: použije existující výchozí klíč nebo vytvoří nový přes `ssh-keygen` (zeptá se na heslo), ukáže **veřejný** klíč se stránkou GitHubu pro jeho přidání a zkontroluje znovu – jde přeskočit. github.com se důvěřuje jen s klíčem hostitele, který GitHub zveřejňuje. Nabídne přepnutí HTTPS `origin` na SSH |
| Složka temp | gitem ignorovaná složka `temp/` na lokální pracovní soubory (média, poznámky, … – viz `temp/temp.txt`): nezálohuje se, smí se kdykoli smazat, nic důležitého tam nenechávej |
| Docker | zkontroluje Docker, Compose a buildx; když chybí, nabídne instalaci – Linux správcem balíčků (Arch, Debian / Ubuntu, Fedora, openSUSE), macOS Docker Desktop přes Homebrew, uvnitř WSL potřebuje Docker Desktop (připraví `init-workspace.cmd`). Linux: nastaví Docker **na vyžádání** (`docker.socket` – daemon startuje při prvním použití, ne s počítačem; zapnutému `docker.service` nabídne přepnutí); nabídne tvé přidání do skupiny `docker` (pak se odhlas a přihlas) – na vše se nejdřív zeptá |
| Nastavení Dockeru | `dev/.env` (ignorovaný gitem) z `dev/.env.example`: název projektu = složka aplikace, tvoje UID / GID (soubory zapsané kontejnery patří tobě), náhodné heslo lokální databáze |
| Image | sestaví vývojový image `dev/docker/Dockerfile` a stáhne MariaDB, Mailpit, phpMyAdmin |
| Laravel | `api/.env` z `api/.env.example` s lokálními výchozími hodnotami (jen když chybí), `composer install`, `APP_KEY` (jen když je prázdný), složky storage, relativní symlink `public/storage` |
| Databáze | spustí kontejner MariaDB, **vytvoří databázi** (`DB_DATABASE`, `utf8mb4_unicode_ci`), spustí migrace a seedery – základní data a s `APP_ENV=local` i testovací účet a testovací role (viz [Lokální testovací přihlášení](#lokální-testovací-přihlášení)); existující databázi nikdy nesmaže ani nepřepíše |
| Angular | `npm ci`, lokální SSL certifikát `erp/ssl/localhost.{crt,key}` pro `ng serve` (prohlížeč mu důvěřuje, je-li na hostiteli `mkcert`; pro každého vývojáře, ignorovaný gitem) |
| Repozitář | potřebná pravidla `.gitignore`, spustitelné skripty, varuje, když nová aplikace ještě pushuje do web-platform |
| Aliasy shellu | `<app>` (cd) a `<app>-dev` v `~/.zshrc` / `~/.bashrc` – jeden blok na aplikaci |

Každý příkaz PHP / Composeru / Node.js skriptu běží v kontejneru – na hostiteli se kromě Dockeru
nic neinstaluje (nejdřív se zeptá). Nikdy nesahá na uživatelský crontab; vše, co zapíše, patří
checkoutu (`dev/.env`, `api/.env`, `vendor/`, `node_modules/`, `erp/ssl/`, `temp/`) nebo nese název
aplikace (kontejnery / volume / síť Dockeru `<app>_*`, blok aliasů), takže na jednom stroji může
žít libovolně mnoho naklonovaných aplikací. Volby: `--no-aliases`, `--help`.

Skript skončí jedním z:

- **`WORKSPACE SETUP COMPLETE`** – zkontroluj `api/.env` (níže), pak spusť `./dev.sh`.
- **`WORKSPACE SETUP INCOMPLETE`** – oprav vypsaná varování a spusť skript znovu.

**Přecházíš z XAMPP?** Stará lokální databáze se nepřesune sama:
`/opt/lampp/bin/mysqldump -uroot <databáze> > temp/xampp.sql`, pak
`./dev.sh db-import temp/xampp.sql && ./dev.sh artisan migrate`. Potom už XAMPP, Mailpit v
`~/.local/bin`, `/etc/php/conf.d/20-laravel-dev.ini` ani balíčky PHP / Node.js nainstalované pro
tuto aplikaci nejsou potřeba (nech si je, pokud je používají jiné projekty).

## Nastavení Dockeru – `dev/.env`

| Klíče | Význam |
|---|---|
| `COMPOSE_PROJECT_NAME` | prefix kontejnerů a volume této aplikace (= název složky) |
| `HOST_UID`, `HOST_GID` | tvůj uživatel – aktuální je drží `init-workspace.sh` |
| `PHP_VERSION`, `NODE_VERSION`, `MARIADB_VERSION` | drž **stejné jako produkce** (PHP a Node.js `deploy/docker/*.Dockerfile`, MariaDB `deploy/compose.prod.yaml`); po změně: `./dev.sh rebuild` |
| `API_PORT`, `ERP_PORT`, `DB_PORT`, `MAILPIT_PORT`, `PMA_PORT`, `BIND_IP` | porty na tvém počítači, zveřejněné jen na 127.0.0.1 (Angular aplikace volá API na `http://127.0.0.1:8000` – měň obojí spolu) |
| `DB_ROOT_PASSWORD` | náhodné heslo roota kontejneru **lokální** databáze (přihlášení do phpMyAdmin: `root` + toto heslo) |

## Ruční krok – zkontroluj `api/.env`

Nový `api/.env` vznikne z `api/.env.example` s lokálními výchozími hodnotami; existující se nikdy
nemění. V obou případech ho před prvním startem zkontroluj:

| Klíče | Co zkontrolovat |
|---|---|
| `APP_NAME`, `APP_URL`, `FRONTEND_URL` | název a lokální URL této aplikace (`http://127.0.0.1:8000`, `https://localhost:4200`) |
| `DB_DATABASE` | databáze, kterou skript vytvoří – po změně spusť znovu `./init-workspace.sh`. Hostitele, port, uživatele a heslo databáze a Mailpitu nastavuje uvnitř Dockeru `dev/compose.yaml` (`db:3306`, `mailpit:1025`) a mají přednost před `api/.env` |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | odesílatel e-mailů – lokálně veškerou poštu zachytí Mailpit |
| `TURNSTILE_SECRET_KEY` | captcha – pro lokální použití je přednastavený veřejný **testovací** klíč Cloudflare |
| `SUPPORT_PAGE_URL`, `SUPPORT_LINK_URL` | jen v repozitáři centrály: tlačítko „Nahlásit chybu“ míří na místní Helpdesk ([button.md](apps/helpdesk/button.md)); jinde řádky zůstanou zakomentované |
| další klíče aplikace | klíče API, platební brána, … – viz `api/.env.example` |

`api/.env` a `dev/.env` jsou ignorované gitem – nikdy je necommituj.

## Databáze – vytváří ji Laravel

Skript databázi vytvoří a naplní sám (krok *Databáze*); žádný import přes phpMyAdmin není potřeba.
Stejné příkazy fungují i ručně (v kontejneru):

```bash
./dev.sh artisan db:create-if-missing   # CREATE DATABASE (utf8mb4_unicode_ci) only when it does not exist
./dev.sh artisan migrate                # empty database: the whole schema; filled database: only new migrations
./dev.sh artisan db:seed                # base data; with APP_ENV=local also the test account + test roles
./dev.sh db-dump                        # backup to temp/<db>-<date>.sql (personal data – never commit)
./dev.sh db-import <file.sql>           # import a dump (asks first)
```

`./dev.sh` / `./dev.sh up` při každém startu doplní existující databázi: nové migrace
(`migrate --force`) a chybějící základní data (`db:seed --class=BaseDataSeeder`, např. nové klíče
oprávnění) – stejně jako každé produkční vydání (deploy/vps/deploy.sh). Nic se nemaže ani
nepřepisuje a testovací účet se znovu nevytváří. Po stažení změny za běhu prostředí použij
`./dev.sh artisan migrate`.

**Po restartu nic neběží na pozadí:** kontejnery nemají restart policy, takže běží jen mezi
`./dev.sh` a Ctrl+C / `./dev.sh stop`, a samotný Docker startuje na vyžádání (`docker.socket`) –
s mnoha projekty počítač nastartuje, aniž by některý z nich běžel.

Data žijí ve volume Dockeru `<app>_db-data` – `./dev.sh stop` / `down` je zachová; smaže je jen
`docker compose -f dev/compose.yaml down -v` (Docker ručně vždy s `-f dev/compose.yaml`).

- **Schéma:** `api/database/migrations/0000_00_00_000000_create_baseline_schema.php` vytvoří na
  **prázdné** databázi celé schéma (`api/database/schema/baseline.sql`, struktura k 29. 10. 2026)
  a na databázi, která tabulky už má, nedělá nic. Každá pozdější změna schématu je nová migrace
  Laravelu – kvůli ní nikdy needituj `baseline.sql`.
- **Základní data** (`BaseDataSeeder`, každá instalace): oprávnění, chráněná role `sysadmin`
  se všemi oprávněními, názvy stránek, typy právních dokumentů, výchozí nastavení webu / e-shopu,
  **zástupné firemní údaje** („Company name Ltd.“, info@example.com – potřebuje je patička,
  kontaktní stránka a FAQ) s neutrálním výchozím logem, **anglické šablony právních dokumentů**
  (zásady ochrany osobních údajů, obchodní podmínky, zásady cookies – zástupné texty jako
  `[Company name]`, `[Contact e-mail]`), **platební metody e-shopu** (8 pevných metod – administrace
  je upravuje, ale nemůže žádnou přidat ani smazat; aktivní je jen „Hotovost při osobním odběru“,
  ostatní nejdřív potřebují bankovní údaje / klíče brány), **výchozí způsob dopravy „Osobní odběr na
  prodejně“** (zdarma) a výchozí soubory, na které odkazují (logo, vlajka vestavěného jazyka,
  neutrální ikony plateb – `storage/` není v gitu). Běží při každém `./dev.sh up` a každém vydání
  (`db:seed --force`) a jen přidává, co chybí (podle kódu – způsob dopravy smazaný v administraci
  zůstane smazaný). **Před spuštěním naostro:** vyplň v administraci firemní údaje a nahraď
  zástupné texty právních dokumentů (a nech texty zkontrolovat); vyplň bankovní údaje / klíče brány
  platebních metod, které chceš nabízet, a zapni je.
- **Vývojová data** (`DevelopmentSeeder`, jen `APP_ENV=local`): viz níže.
- Všechny seedery jen **přidávají, co chybí** – upravené texty, změněná hesla a upravené role zůstanou.
- Nespouštěj `php artisan migrate:fresh` / `db:wipe` na databázi s daty, která potřebuješ.
- Bývalá kořenová složka `database/` (SQL dump `db.sql` a ruční SQL skripty) byla 31. 10. 2026
  odstraněna: příprava ji nepoužívá a každý skript už na serveru proběhl. Schéma žije
  v `api/database/schema/baseline.sql` + migracích Laravelu.

## Lokální testovací přihlášení

S `APP_ENV=local` seedery vytvoří:

| | |
|---|---|
| e-mail | `sysadmin@sysadmin.sysadmin` (doména `sysadmin.sysadmin` je povolená v politice e-mailového přístupu) |
| heslo | `123456Ab.` |
| 2FA | pro roli sysadmin vždy povinné – kód přijde do Mailpitu, http://127.0.0.1:8025 |
| testovací role | `read-only-core` a `read-only-<aplikace>` (jen zobrazení), `full-<aplikace>-core` (všechna oprávnění aplikace a core), `all-permissions` (všechna oprávnění – obyčejný uživatel, ne chráněný sysadmin) – pro core a každou aplikaci z `config/apps.php` |

Účet a role existují **jen lokálně** – produkce nikdy nedostane účet se známým heslem (viz
[Produkce](deploy/production.md)).

### Ukázková data

Pro vizuální kontrolu administrace (nástěnka, logy, bezpečnostní monitoring, kalendář) naplní
core realistickými daty za posledních 180 dní:

```bash
./dev.sh artisan demo:core                # 180 days back (repeatable - replaces the previous demo data)
./dev.sh artisan demo:core --days=30      # a shorter period (7-365 days)
./dev.sh artisan demo:core --remove       # delete only the demo data
```

| Co zapíše | Jak je označené |
|---|---|
| řádky systémového logu: přihlášení existujících účtů, neúspěšná přihlášení (s vlnou před dvěma týdny), změny, odmítnuté akce, exporty, chyby | popis začíná `[demo] ` |
| bezpečnostní události s jejich požadavky (nejnovější čekají na posouzení) | `"demo": true` v kontextu |
| souhlasy s cookies (anonymní, ~60 % s analytikou) | id začíná `de300000-` |
| 6 osobních událostí kalendáře testovacího účtu | název začíná `[demo] ` |

Nezakládá žádné účty, role, oprávnění, nastavení ani právní dokumenty. Adresy jsou z rozsahů
vyhrazených pro dokumentaci (198.51.100.0/24, 203.0.113.0/24). Mimo `APP_ENV=local` se příkaz
odmítne spustit. Stav systému naplní skutečná kontrola `./dev.sh artisan system:check`.
Bezpečnostní události starší než nastavená retence (výchozí 90 dní) smaže denní úklid.

Stejně se naplní nástěnky, seznamy a logy aplikací (každý příkaz má `--days` a `--remove`):

```bash
./dev.sh artisan demo:web              # inquiries, job applications, web log
./dev.sh artisan demo:project-portal   # leads, orders, private projects with steps and threads, portal log
./dev.sh artisan demo:booking          # 2 archived link-only events, reservations (past, today, next week), log
./dev.sh artisan demo:shop --parts     # something in every table of the e-shop, offered goods too
./dev.sh artisan demo:surveys          # 3 link-only surveys (published, closed, draft), responses, log
./dev.sh artisan demo:helpdesk         # 4 projects with contacts, reports of every state with answers, log
```

| Příkaz | Jak je označené |
|---|---|
| `demo:web` | předmět poptávky, pozice přihlášky a popis řádku logu začínají `[demo] ` |
| `demo:project-portal` | předmět leadu, klient objednávky, název projektu (kroky a vlákna jdou s ním) a popis řádku logu začínají `[demo] ` |
| `demo:booking` | název události (rezervace jdou s ní) a popis řádku logu začínají `[demo] ` |
| `demo:shop` | SKU, kupón, číslo objednávky a dokladů `DEMO…`, adresa kategorie a kód dopravy `demo-…`, název číselníku a skladu končí `(demo)`, e-mail zákazníka `demo-zakaznik-…@example.com`, popis řádku logu `[demo] ` |
| `demo:surveys` | český název dotazníku (oddíly, otázky a odpovědi jdou s ním) a popis řádku logu začínají `[demo] ` |
| `demo:helpdesk` | název projektu (kontakty a hlášení jdou s ním, i ta zadaná ručně jeho kódem), text obecného dotazu a popis řádku logu začínají `[demo] ` |

Ani aplikační data nezakládají účty, role, oprávnění ani nastavení a kromě e-shopu na veřejných
stránkách nic nového neukážou: ukázkové události rezervací jsou archivované a jen na odkaz, ukázkové
dotazníky jen na tajný odkaz (nejsou v sitemapě; ve Vložených prvcích webu se nabídnou). Řádky se
vkládají přímo, takže neodejde žádný e-mail ani notifikace; e-maily jsou jen z domény `example.com`.

**E-shop (`demo:shop`)** naplní všechny své tabulky a zboží **je v e-shopu v prodeji**, aby šel vyzkoušet
celý nákup:

- 10 produktů (varianty, sleva, měrná cena, docházející, vyprodaný a vypnutý), kategorie, výrobci, dodavatel,
  prodejna, kupóny `DEMO10`, `DEMO5EUR`, `DEMOTRICKA` a prošlý `DEMOKONEC`, kurýr a výdejní místo;
- objednávky ve všech stavech s platbami, doklady, reklamacemi, odstoupeními a hodnocením. Zásoby odpovídají
  skladovým pohybům; objednávky starší než 14 dní jsou jen pro přehledy a pohyby nemají;
- vypnutá část e-shopu data nedostane. `--parts` nejdřív zapne všechny části (Typ e-shopu) a `--remove` je zpátky nevypne;
- čekající objednávky se platí při převzetí, takže je e-shop nepřipomíná ani neruší. Platby kartou jsou jen záznam,
  ve Stripe neexistují a vrátit je nejde;
- `--remove` nechá, co používá váš vlastní záznam, například zboží ve zkušební objednávce. Příští běh ho použije znovu;
- `shop_exchange_rates` obsahuje jen skutečné kurzy ČNB. Bez připojení k internetu zůstane prázdná a příkaz to napíše.

## Nová aplikace z web-platform

web-platform je základ dalších aplikací. Nová aplikace začne jako klon a web-platform si nechá
jako `upstream`, aby šlo opravy základu později převzít:

```bash
cd ~/Git
git clone git@github.com:jonclsolutions/web-platform.git app-two
cd app-two
git remote rename origin upstream                       # web-platform = base for this app
git remote add origin git@github.com:jonclsolutions/app-two.git
./init-workspace.sh       # Windows: init-workspace.cmd
# → WORKSPACE SETUP COMPLETE (the database is created and filled by the script)
./dev.sh                  # Windows: dev.cmd
```

Později, pro převzetí změn ze základu: `git fetch upstream && git merge upstream/main`.

Až bude nová aplikace na serveru, zapni v ní ručně tlačítko „Nahlásit chybu“
([deploy_workflow.md, kapitola 13](deploy/deploy_workflow.md#13-nový-klient-kopie-platformy), krok 5).

Každá aplikace má vlastní kontejnery, síť a volume databáze (projekt Dockeru = název složky).
Ve výchozím stavu všechny aplikace používají stejné porty (API 8000, ERP 4200, …), takže **běží
vždy jen jedna** – před spuštěním jiné jednu zastav (`./dev.sh stop`). Chceš-li dvě najednou, dej
druhé jiné porty v jejím `dev/.env` a v `erp/src/environments/environment.ts`.

## Bez Dockeru (nepodporováno)

Projekt je nastavený a otestovaný jen s Dockerem. Běh přímo na hostiteli potřebuje PHP 8.5+
(api/composer.lock) s rozšířeními z `dev/docker/Dockerfile`, Composer, Node.js 24, MariaDB,
Mailpit a Chromium – staré skripty pro hostitele jsou v historii gitu (před 31. 10. 2026).
