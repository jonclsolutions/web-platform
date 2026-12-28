<!--
  @file production.md
  @path docs/deploy/production.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Production on a VPS with Docker (in Czech): the stack, the guides of the deployment, the changelog, a release, verify.sh, the system status and the check of the production .env.
  @dependencies deploy/compose.prod.yaml, deploy/release.sh, deploy/vps/*.sh, .github/workflows/release.yml, api/resources/changelog/changelog.json
-->

# Produkce (VPS s Dockerem)

Každá instalace běží na vlastním VPS (jeden klient = jeden repozitář = jeden VPS) jako stack
Dockeru z `deploy/compose.prod.yaml`: Caddy (HTTPS s Let's Encrypt, Angular, `/api`), PHP-FPM +
Laravel, fronta, plánovač, okamžité aktualizace (`realtime`, Laravel Reverb), MariaDB a **Redis** (cache Laravelu – limity požadavků, zámky
přihlášení, prodlevy e-mailů, zámky; jen v paměti, interní síť, `REDIS_PASSWORD`; od veřejného
auditu 2026-11, viz [release-history.md](release-history.md)). Lokální vývoj si drží souborovou / databázovou cache – Redis není
potřeba. Image se sestaví jednou za vydání v GitHub Actions a slouží všem klientům – nastavení
instalace včetně klíče Turnstile pochází za běhu z `/srv/app/.env` na jejím serveru.

| Návod | Co pokrývá |
|---|---|
| [docs/deploy/setup_hosting.md](setup_hosting.md) | FORPSI: doména, e-mail (noreply@ / info@ / sysadmin@), SPF / DKIM / DMARC, VPS, SSH klíč, `bootstrap.sh`, `/srv/app/.env`, Turnstile, DNS |
| [docs/deploy/deploy_workflow.md](deploy_workflow.md) | GitHub Actions: deploy klíč, prostředí `production`, první vydání, sysadmin, zálohy, vydání, rollback, přenos existujícího webu, nový klient (fork) |
| [docs/deploy/system_status.md](system_status.md) | Core → Stav systému (jen sysadmin): kontroly každých 10 minut, limity, e-maily, co smí API obsahovat, přidání kontroly, řešení problémů |
| [docs/deploy/js_servers.md](js_servers.md) | JS Servery (centrální instalace, jen sysadmin): zapnutí, přidání serveru klienta, nový klíč / blokace / smazání, stavy a e-maily, protokol hlášení, bezpečnost, řešení problémů |
| [docs/deploy/security_monitoring.md](security_monitoring.md) | Bezpečnostní monitoring – kdo co zkouší: zaznamenané pokusy (i ručně), zkoušené požadavky, síť IP adresy (DB-IP Lite, první stažení), vzorky požadavků (sysadmin, 30 dní), e-maily, GDPR, řešení problémů |

**Changelog** – jeden soubor, `api/resources/changelog/changelog.json`: každá změna, na které
záleží administrátorovi, přidá záznam do `unreleased` **ve stejném commitu** (anglicky, krátce,
pro administrátora – ne commit message):

```json
{ "type": "fixed", "area": "web", "part": "public", "text": "Inquiry form: sending works when the name contains an apostrophe.", "ref": "#57" }
```

`type` security / added / changed / fixed / removed; `area` `core` nebo id aplikace; `part`
admin / public; `ref` volitelný tiket; `audience` volitelně `sysadmin` – změna funkce jen pro
sysadmina (např. stav systému), ukázaná v Core → Verze jen roli sysadmin (jen část administrace).
`php artisan changelog:check` ho validuje (i unit test) a odmítne text, který vypadá česky.
Administrace ho ukazuje v Core → Verze (běžící verze je v hlavičce stránky; po aktualizaci se
upozornění objeví jen v modulu, jehož část se změnila). Veřejná část aplikace neukazuje nic, pokud
to její manifest API nezapne přes `publicChangelog()` (`GET /api/public/releases/{app}`).

**Vydání** (po [ruční regresi](../testing/regression-tests.md) z `tests/regression_tests/`):

```bash
./dev.sh release                     # = deploy/release.sh: CI green → changelog → commit → tag → push
./dev.sh release v2026.11.2          # the same with the tag given (it must be the next one)
```

Tag je `vYYYY.MM.N` – N-té vydání v měsíci od 1; bez něj další podle changelogu
(`php artisan changelog:next`). Skript nejdřív přes GitHub CLI ověří, že CI přesně tohoto commitu
na `main` doběhlo zeleně (červený build nikdy nedostane tag), pak přesune `unreleased` pod tag
(odmítne prázdný, český text, přeskočené nebo opakované N), ukáže poznámky, commitne, otaguje
a pushne. Tag bez své sekce v changelogu (např. vytvořený na webu GitHubu) workflow odmítne.
GitHub Actions (`.github/workflows/release.yml`) pak zkontroluje poznámky, spustí všechny unit
testy, sestaví a pushne image `ghcr.io/<owner>/<repo>-api|web:<tag>` a na VPS spustí
`/srv/app/deploy.sh release <tag>`: kontrola `.env`, záloha (databáze + `storage/app`), zastavení
API, `migrate --force` + `db:seed --force`, start, smoke test (`/api/version` = tag, stránka,
`/.env` = 404). Selhání automaticky vrátí předchozí vydání – i s jeho databází. Výpadek API:
desítky sekund. Po úspěšném nasazení vznikne GitHub Release tagu se stejnými poznámkami.
Rollback / stav: Actions → Release → Run workflow, nebo na serveru
`/srv/app/deploy.sh rollback | status`.

`./dev.sh verify` (`deploy/vps/verify.sh`, patch 0336) zkontroluje běžící instalaci jen pro čtení
z tvého počítače – jako `deploy` (kontejnery, Redis, zálohy, disk), jako návštěvník (certifikát,
přesměrování, hlavičky, noindex portálu, skryté soubory, verze) a jako root (firewall, limit
spojení, fail2ban, SSH) – jeden řádek PASS / WARN / FAIL na kontrolu, návratový kód 1 při FAIL
([docs/deploy/deploy_workflow.md](deploy_workflow.md), kapitola 17).

**Core → Stav systému** (jen sysadmin, každá instalace) spouští kontroly instalace samotné každých
10 minut – databáze, migrace, cache, worker fronty, selhané úlohy, plánovač, disk, storage,
certifikát, prostředí, doručování e-mailů, verze – drží 7 dní historie a posílá e-mail
sysadminům, kteří si to zapnuli, když kontrola selže a když je opravená
([docs/deploy/system_status.md](system_status.md)). Každá instalace ho může posílat
i na centrální instalaci jonclsolutions.com, jejíž aplikace **JS Servery** ukazuje všechny servery
klientů na jednom místě a posílá e-mail, když některý selže nebo zmlkne
([docs/deploy/js_servers.md](js_servers.md)).

**Helpdesk** (hlášení klientů) běží také jen na centrální instalaci – `HELPDESK_ENABLED=true`
v `/srv/app/.env`, zapíše ho `provision.sh`. Ruční zapnutí a ověření:
[docs/apps/helpdesk/README.md](../apps/helpdesk/README.md), tlačítko u klienta:
[button.md](../apps/helpdesk/button.md).

`/srv/app/deploy.sh check` odmítne produkční `.env`, které by produkci rozbilo nebo otevřelo díru
(zapnutý debug, http URL, chybějící / neplatný `APP_KEY`, mailer `log`, testovací klíče Turnstile,
simulace platby, databázový uživatel `root`, čitelný `.env` …).
