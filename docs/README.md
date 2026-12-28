<!--
  @file README.md
  @path docs/README.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Index (in Czech) of the documentation of the repository: every guide in docs/ with
    what it covers. The documentation of the project lives only here (and in the root README.md).
-->

# Dokumentace web-platform

Veškerá dokumentace projektu je v této složce a je česky. Kořenový [README.md](../README.md) je
jen krátký úvod s rychlým startem a odkazy sem.

| Dokument | Obsah |
|---|---|
| [CODE_STANDARDS.md](CODE_STANDARDS.md) | **Závazné standardy kódu** – hlavičky, pojmenování, hranice modulů, sdílené části, API, frontend, bezpečnost a GDPR, testování, definition of done |
| [setup.md](setup.md) | první nastavení: `init-workspace` (Linux, macOS, Windows), `dev/.env`, `api/.env`, databáze, lokální testovací přihlášení, nová aplikace z web-platform |
| [development.md](development.md) | každodenní práce: `dev.sh`, logy, adresy služeb, nástroje v kontejneru, fronta a plánovač, řešení problémů |
| [architecture.md](architecture.md) | struktura repozitáře, core a aplikace, pravidla mezi nimi, zapnutí podle instalace, volitelné stránky core, aplikace jen pro sysadmina, odebrání aplikace |
| [security.md](security.md) | bezpečnost a GDPR: tajemství, osobní údaje a retence, relace přihlášení, oprávnění účtů, fotky, média, ochrana formulářů |
| [code_documentation/](code_documentation/) | šablony DOCS (PHPDoc, JSDoc, CSS, HTML) pro komentáře v kódu |
| [new-app.md](new-app.md) | šablona nové aplikace (`templates/app/new-app.sh`), pravidla aplikace, kontrola a odebrání |

## Frontend

| Dokument | Obsah |
|---|---|
| [frontend/css.md](frontend/css.md) | uspořádání CSS, tokeny a vzhledy, kam patří nový styl, recepty (okna, dialogy, řady tlačítek) |
| [frontend/admin-i18n.md](frontend/admin-i18n.md) | texty administrace (`AdminLocalizationService`), vzory komponent, časté chyby, nový jazyk |
| [frontend/dashboards.md](frontend/dashboards.md) | nástěnky modulů – `<app-module-dashboard>`, pozornost, uzly s grafem 1/3/6 měsíců (i částky), poslední akce, seznam záznamů; nástěnky core a aplikací, nástěnka nové aplikace |
| [frontend/builders-enums-i18n.md](frontend/builders-enums-i18n.md) | hodnoty výčtů a booleany ve sdílených builderech (tabulka, formulář, filtr) |

## API

| Dokument | Obsah |
|---|---|
| [api/response-format.md](api/response-format.md) | jeden formát odpovědí API (`data`, `meta`, chyby) a jak ho čte frontend |
| [api/public-translations.md](api/public-translations.md) | texty veřejného webu, e-shopu, rezervací a dotazníků – seed v `api/resources/translations`, runtime texty, `translations:sync` |
| [api/dashboard.md](api/dashboard.md) | data nástěnek modulů – `core/dashboard/trends` a `attention`, období a úseky v zóně uživatele, `DashboardSource` aplikace, peníze, `AppLogMetrics`, ukázková data `demo:*` |
| [api/knowledge-base.md](api/knowledge-base.md) | manuál administrace (knowledge base) – soubory, oprávnění, odkazy, hledání, tlačítko nápovědy |

## Testování

| Dokument | Obsah |
|---|---|
| [testing/unit-tests.md](testing/unit-tests.md) | runnery unit testů (`tests/unit_tests`), report, pokrytí kódu, testovací databáze, psaní testů |
| [testing/regression-tests.md](testing/regression-tests.md) | ruční regrese před vydáním: checklist scénářů, bezpečnostní skripty 401 / 403 |

## Provoz a nasazení

| Dokument | Obsah |
|---|---|
| [deploy/production.md](deploy/production.md) | produkce na VPS s Dockerem: stack, changelog, vydání, `verify`, stav systému, kontrola `.env` |
| [deploy/release-history.md](deploy/release-history.md) | historie jednorázových kroků vydání (jen pro převod starší instalace) |
| [deploy/setup_hosting.md](deploy/setup_hosting.md) | FORPSI: doména, e-mail, SPF / DKIM / DMARC, VPS, SSH, `bootstrap.sh`, `/srv/app/.env`, Turnstile, DNS |
| [deploy/deploy_workflow.md](deploy/deploy_workflow.md) | GitHub Actions → VPS: deploy klíč, první vydání, zálohy, vydání, rollback, nový klient, Redis, `verify.sh`, okamžité aktualizace |
| [deploy/system_status.md](deploy/system_status.md) | Core → Stav systému: kontroly, e-maily, přidání kontroly, řešení problémů |
| [deploy/js_servers.md](deploy/js_servers.md) | JS Servery na centrální instalaci: přidání serveru, protokol hlášení, bezpečnost |
| [deploy/security_monitoring.md](deploy/security_monitoring.md) | bezpečnostní monitoring: zaznamenané pokusy, síť IP adresy, vzorky požadavků, GDPR |

## Aplikace

Každá aplikace má v `apps/<id>/README.md` přehled (co dělá, kde je kód, stránky, API, tabulky,
oprávnění, napojení na core) a vedle něj své další dokumenty. Při odebrání aplikace se složka maže
s ní.

| Dokument | Obsah |
|---|---|
| [apps/web/README.md](apps/web/README.md) | **Web** – veřejný web, poptávky, žádosti o práci, texty a média |
| [apps/shop/README.md](apps/shop/README.md) | **E-shop** – katalog, košík a pokladna, objednávky, sklad, faktury, reklamace, zákazníci, kupóny |
| [apps/project-portal/README.md](apps/project-portal/README.md) | **Projektový portál** – příležitosti, objednávky, projekty, klientský portál |
| [apps/js-creator/README.md](apps/js-creator/README.md) | **JS Creator** – grafika příspěvků z vlastních šablon |
| [apps/js-servers/README.md](apps/js-servers/README.md) | **JS Servery** – servery klientů na centrální instalaci (jen sysadmin) |
| [apps/booking/README.md](apps/booking/README.md) | **JS Rezervace** – rezervační události, veřejné stránky, rezervace |
| [apps/surveys/README.md](apps/surveys/README.md) | **JS Dotazníky** – dotazníky, veřejné stránky, anonymní odpovědi a výsledky |
| [apps/helpdesk/README.md](apps/helpdesk/README.md) | **Helpdesk** – projekty klientů, kód podpory a klíč tlačítka; jen na centrální instalaci |
| [apps/web/content.md](apps/web/content.md) | obsah veřejného webu – FAQ a volné pozice v administraci |
| [apps/web/design.md](apps/web/design.md) | design veřejného webu – rozměry, barvy, typografie, komponenty, pohyb, přístupnost |
| [apps/js-creator/assets.md](apps/js-creator/assets.md) | JS Creator – sada písem a ikon, licence, přidání písma |

## Ostatní

| Soubor | Obsah |
|---|---|
| [scripts/](scripts/) | pomocné skripty (`generate-ssh.sh`, `attack_security_monitoring.sh`) |
| [delete_all_db_tables.txt](delete_all_db_tables.txt) | SQL pro smazání všech tabulek lokální databáze |
