<!--
  @file development.md
  @path docs/development.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Daily local development (in Czech): dev.sh, logs, URLs, tools in the dev container, the queue and the scheduler, troubleshooting.
  @dependencies dev.sh, dev/compose.yaml
-->

# Každodenní práce

Vše se spouští a zastavuje jedním příkazem z kořene repozitáře:

```bash
./dev.sh                       # start everything, follow logs; Ctrl+C stops everything
./dev.sh up -d                 # start in the background – keeps running after the terminal is closed
./dev.sh stop                  # stop the containers (data kept)
./dev.sh status                # what is running + URLs
./dev.sh logs [service]        # follow dev/logs/<service>.log (api, queue, realtime, erp, db, mailpit, laravel, …)
./dev.sh up --with-scheduler   # also run the Laravel scheduler (without it a leftover scheduler is stopped)
```

Každá služba píše vlastní log **`dev/logs/<služba>.log`** (api, queue, realtime, erp, db,
mailpit, phpmyadmin, scheduler – prostý text s časy, vyprázdněný při každém startu, ignorovaný gitem);
konzole `./dev.sh` ukazuje všechny dohromady. `./dev.sh up -d` počká, až API a ERP odpoví,
a vypíše konec logu služby, která selhala.

**`dev/logs/laravel.log`** je aplikační log Laravelu (výjimky se stack trace, `Log::…`) – relativní
**odkaz** na `api/storage/logs/laravel.log`, vytvořený `init-workspace.sh` a obnovený každým
`./dev.sh up` / `./dev.sh logs`. Na rozdíl od logů služeb se při startu **nevyprazdňuje**. Je to
jeden soubor: úprava nebo vyprázdnění v `dev/logs/` změní i log v `api/`
(`: > dev/logs/laravel.log` ho vyprázdní); smazání `dev/logs/laravel.log` odstraní jen odkaz.
Samotný ho sleduj přes `./dev.sh logs laravel`.

| Služba | URL |
|---|---|
| ERP (Angular, SSL) | https://localhost:4200 |
| API | http://127.0.0.1:8000 |
| Mailpit (zachycené e-maily) | http://127.0.0.1:8025 |
| phpMyAdmin | http://127.0.0.1:8080 (`root` + `DB_ROOT_PASSWORD` z `dev/.env`) |
| Databáze z hostitele (DBeaver, …) | `127.0.0.1:3307` (uvnitř Dockeru: `db:3306`) |

Nástroje projektu běží ve vývojovém kontejneru – na hostiteli není potřeba PHP / Node.js:

```bash
./dev.sh artisan migrate          # php artisan … (tinker, queue:failed, …)
./dev.sh composer require x/y     # composer … in api/
./dev.sh npm install x            # npm … in erp/      (./dev.sh npx ng generate …)
./dev.sh test                     # all unit tests (erp + api) – tests/unit_tests/run_all.sh
./dev.sh deps-audit               # known vulnerabilities of the production npm / Composer packages (also weekly in CI: dependencies.yml)
./dev.sh deps-fix                 # update only the vulnerable packages within the allowed versions + all tests (no commit)
./dev.sh shell                    # bash in the dev container   (./dev.sh shell api – in the running API)
./dev.sh rebuild                  # rebuild the image after changing PHP_VERSION / NODE_VERSION in dev/.env
./dev.sh help                     # everything else
```

Repozitář je do kontejnerů připojený, takže změny v editoru platí hned (`ng serve` překompiluje,
API odpoví novým kódem). Soubory, které kontejnery vytvoří (`vendor/`, `node_modules/`, `build/`,
logy), patří tvému uživateli. Testy popisuje [docs/testing/unit-tests.md](testing/unit-tests.md).

## Úlohy na pozadí (fronta, plánovač, okamžité aktualizace)

| | Lokální vývoj | Produkce |
|---|---|---|
| Fronta | kontejner `queue` (`queue:listen`), běží s `./dev.sh` | kontejner `queue` (`queue:work`) |
| Plánovač | ve výchozím stavu vypnutý, `./dev.sh up --with-scheduler` nebo `./dev.sh artisan schedule:test` | kontejner `scheduler` (`schedule:work`) |
| Okamžité aktualizace | kontejner `realtime` (Laravel Reverb), běží s `./dev.sh`; prohlížeč se připojuje přes `ng serve` na `/realtime` | kontejner `realtime` ([deploy_workflow.md](deploy/deploy_workflow.md), kapitola 18) |

Worker fronty (a volitelně plánovač) běží jen, dokud běží prostředí. `dev.sh` ani
`init-workspace.sh` nikdy nepřidávají ani neodebírají úlohy cronu; na serveru je v cronu jen noční
záloha a stav hostitele (`deploy.sh install-cron`). Plánovač drží noční úklidy
GDPR, kontroly systému každých 10 minut a vlastní známku života každou minutu (viz
`api/routes/console.php` a [docs/deploy/system_status.md](deploy/system_status.md)). Stav
systému je nástroj pro produkci a lokální kopii kontroluje stejně – lokálně plánovač (vypnutý),
certifikát a prostředí neprojdou, což je očekávané.

## Řešení problémů

| Problém | Řešení |
|---|---|
| Terminál pořád vypisuje *„You have new mail“* | Selhává úloha cronu a cron posílá její výstup e-mailem. Zkontroluj `crontab -l` a `tail -50 /var/mail/$USER` – obvykle úloha, jejíž složka už neexistuje; oprav nebo odeber ten záznam, nebo do crontabu přidej `MAILTO=""`. |
| *port is already allocated* / *address already in use* | Port používá něco jiného (jiná aplikace web-platform, starý XAMPP / `php artisan serve`): `ss -ltnp \| grep 8000`, zastav to, nebo změň port v `dev/.env`. |
| E-maily nedorazí do Mailpitu | Uvnitř Dockeru jde pošta na `mailpit:1025` (nastavuje `dev/compose.yaml`); zkontroluj `./dev.sh logs queue` a http://127.0.0.1:8025. |
| Úlohy ve frontě se nezpracují | `QUEUE_CONNECTION` nesmí být pro úlohy ve frontě `sync`; zkontroluj `./dev.sh status` a `./dev.sh artisan queue:failed`. |
| *permission denied … docker.sock* | Tvůj uživatel ještě není ve skupině `docker`: `sudo usermod -aG docker $USER`, odhlas se a přihlas (`./init-workspace.sh` to nabídne). |
| Soubory v repozitáři patří rootovi / jinému uživateli | `HOST_UID` / `HOST_GID` v `dev/.env` neodpovídají `id -u` / `id -g` – spusť `./init-workspace.sh` (opraví je), pak `./dev.sh rebuild`; existující soubory oprav přes `sudo chown -R $USER: .` |
| *the input device is not a TTY* | Spusť příkaz v terminálu (ne ze skriptu / roury) nebo použij `docker compose run -T …`. |
