<!--
  @file README.md
  @path README.md (repository root)
  @project JS web-platform
  @author JS
  @created 2026
  @description Short introduction (in Czech) of the web-platform monorepo: what it is, its parts and
  applications, the quick start and the links to the detailed documentation in docs/.
-->

# RPSW Web – web-platform

Komerční webová platforma: **veřejný web**, **e-shop** a další aplikace s jednou společnou
**administrací**, nad zabezpečeným **Laravel API**. Vyvíjí se a provozuje v souladu s právem EU
(GDPR, ePrivacy).

| Část | Technologie | Složka |
|---|---|---|
| Frontend – veřejné stránky a administrace | Angular 21 (Node.js 24) | `erp/` |
| Backend – REST API, fronta, plánovač | Laravel 12 (PHP 8.5) | `api/` |
| Databáze | MariaDB | `api/database/` |
| Lokální prostředí | Docker | `dev/` |
| Produkce | Docker na VPS, vydání přes GitHub Actions | `deploy/` |
| Dokumentace | Markdown, česky | `docs/` |

## Aplikace

Platforma je **core** (účty, role, nastavení, právní dokumenty, logy, bezpečnost, stav systému,
manuál …) a do něj zapojené **aplikace**, které jde přidat i odebrat, aniž by se sáhlo na core:

| Aplikace | Co dělá |
|---|---|
| [Web](docs/apps/web/README.md) | veřejný web, poptávky, žádosti o práci, texty a obsah webu |
| [E-shop](docs/apps/shop/README.md) | katalog, košík a pokladna, objednávky, sklad, faktury, reklamace, zákazníci, kupóny |
| [Projektový portál](docs/apps/project-portal/README.md) | obchodní příležitosti, objednávky, zákaznické projekty a klientský portál |
| [JS Creator](docs/apps/js-creator/README.md) | grafika příspěvků na sociální sítě z vlastních šablon |
| [JS Servery](docs/apps/js-servers/README.md) | servery klientů na jednom místě (jen centrální instalace, jen sysadmin) |
| [JS Rezervace](docs/apps/booking/README.md) | rezervační události, veřejné stránky rezervací, rezervace v administraci |
| [JS Dotazníky](docs/apps/surveys/README.md) | dotazníky s vlastním odkazem, anonymní odpovědi a jejich výsledky |
| [Helpdesk](docs/apps/helpdesk/README.md) | hlášení klientů k jejich projektům – jen na centrální instalaci |

Jak core a aplikace spolupracují: [docs/architecture.md](docs/architecture.md).

## Rychlý start

Potřebuješ jen **Docker** a **git** (vše ostatní běží v kontejnerech):

```bash
git clone git@github.com:jonclsolutions/web-platform.git
cd web-platform
./init-workspace.sh        # Windows: init-workspace.cmd
./dev.sh                   # Windows: dev.cmd
```

Pak běží aplikace (veřejné stránky i administrace `/admin`) na https://localhost:4200, API na http://127.0.0.1:8000 a zachycené e-maily
na http://127.0.0.1:8025. Lokální testovací přihlášení, Windows a další podrobnosti:
[docs/setup.md](docs/setup.md).

## Dokumentace

Rozcestník celé dokumentace je **[docs/README.md](docs/README.md)**. Nejčastěji potřebuješ:

| Potřebuju | Dokument |
|---|---|
| Pravidla psaní kódu (závazná) | [docs/CODE_STANDARDS.md](docs/CODE_STANDARDS.md) |
| Rozjet projekt poprvé | [docs/setup.md](docs/setup.md) |
| Každodenní práci, příkazy `dev.sh`, řešení problémů | [docs/development.md](docs/development.md) |
| Pochopit core a aplikace | [docs/architecture.md](docs/architecture.md) |
| Bezpečnost a GDPR | [docs/security.md](docs/security.md) |
| Spouštět testy | [docs/testing/unit-tests.md](docs/testing/unit-tests.md) |
| Nasadit a vydat novou verzi | [docs/deploy/production.md](docs/deploy/production.md) |
