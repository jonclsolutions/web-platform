<!--
  @file README.md
  @path README.md (repository root)
  @project JS web-platform
  @author JS
  @created 2026
  @description Developer guide for the web-platform monorepo: structure, first-time
  setup, daily local workflow, background jobs, production build and deployment.
-->

# RPSW Web – web-platform

Commercial web application: **public website**, **e-shop** and one **administration**
split into a web section and a shop section, backed by a secured **Laravel API**.
The solution is developed and operated in line with EU law (GDPR, ePrivacy).

| Part | Technology | Directory |
|---|---|---|
| Frontend – public web, e-shop, admin | Angular 21 (Node.js 24) | `erp/` |
| Backend – REST API, queue, scheduler | Laravel 12 (PHP 8.5) | `api/` |
| Database | MariaDB (locally a Docker container) | `api/database/` (schema, migrations, seeders) |
| Local environment | Docker – PHP 8.5, Node.js 24, MariaDB, Mailpit, phpMyAdmin | `dev/` |

---

## Repository structure

```
web-platform/
├── api/                 Laravel API (core in app/, applications in app/Apps/<App>)
├── erp/                 Angular application (core in src/app, applications in src/app/apps/<id>)
├── dev/                 everything of the LOCAL environment (used by the scripts below):
│   ├── compose.yaml       services api, queue, scheduler, erp, db, mailpit, phpmyadmin
│   ├── docker/Dockerfile  development image (PHP 8.5, Composer, Node.js, Chromium)
│   ├── .env.example       settings of the Docker environment (→ dev/.env, git-ignored)
│   ├── windows/           init-workspace.ps1, dev.ps1 – behind the .cmd launchers
│   └── logs/, pids/       (git-ignored) one log file per service, PIDs of the log writers
├── deploy/
│   ├── docker/          PRODUCTION images: api.Dockerfile (PHP-FPM), web.Dockerfile (Angular + Caddy), Caddyfile
│   ├── compose.prod.yaml  production stack of a VPS (proxy, app, queue, scheduler, db) → /srv/app/compose.yaml
│   ├── production.docker.env.example  template of /srv/app/.env on the VPS
│   ├── vps/bootstrap.sh one-time preparation of a fresh Ubuntu VPS (Docker, user deploy, SSH, firewall)
│   ├── vps/deploy.sh    releases, rollback, backups, host status (cron), JS Servery connection on the VPS (/srv/app/deploy.sh)
│   ├── vps/provision.sh one run from your computer: new server + .env + GitHub environment + first release
│   ├── release.sh       a release: changelog → commit → tag → push (./dev.sh release <tag>)
│   ├── dependencies.sh  known vulnerabilities of the production packages (./dev.sh deps-audit / deps-fix)
│   ├── system_status.md Core → Stav systému: checks, e-mails, troubleshooting (Czech)
│   ├── js_servers.md    JS Servery on the central installation: adding a server, protocol, troubleshooting (Czech)
│   ├── setup_hosting.md FORPSI step by step: domain, e-mail, VPS, DNS (Czech)
│   └── deploy_workflow.md GitHub Actions + VPS: automated releases step by step (Czech)
├── .github/workflows/   ci.yml (unit tests of every push / PR), release.yml (tag v* → images → VPS)
├── docs/                project documentation, DOCS templates
├── templates/app/       template + script of a new application (see its README)
├── tests/
│   ├── module_removal/  check.sh – proves that an application can be removed
│   ├── regression_tests/ manual regression tests (scripts + checklists)
│   └── unit_tests/      runners for the erp (Karma) and api (PHPUnit) unit tests, see its README
├── init-workspace.sh    prepares a freshly cloned app for local development (repeatable)
├── init-workspace.cmd   Windows: WSL 2 + Docker Desktop + project in WSL, then init-workspace.sh
├── dev.cmd              Windows: runs dev.sh inside WSL
├── .gitattributes       fixed line endings (*.sh LF, *.cmd / *.ps1 CRLF)
├── dev.sh               starts / stops the local environment, runs artisan / composer / npm / tests in Docker
├── temp/                (git-ignored) local scratch files – not backed up
```

---

## Applications (modules)

The platform is a **core** with **applications** plugged into it:

| Part | API | Frontend | What |
|---|---|---|---|
| Core | `api/app` (outside `Apps/`) | `erp/src/app/{admin,core,public,shared}` | accounts, roles and permissions, settings and company details, legal documents and cookie consent, calendar, audit log, security monitoring, system status, data retention, manual (KB), attachments, the shared admin pages (audit log, dashboard, translation editor, page titles) and public pages (legal, 404) |
| Web | `api/app/Apps/Web` | `erp/src/app/apps/web` | public website, inquiries, job applications, texts and content of the website |
| E-shop | `api/app/Apps/Shop` | `erp/src/app/apps/shop` | catalogue, cart and checkout, orders, customers, coupons, shipping and payment |
| Project portal | `api/app/Apps/ProjectPortal` | `erp/src/app/apps/project-portal` | sales leads, orders with the public order form, customer projects and their client portal |
| JS Creator | `api/app/Apps/JsCreator` | `erp/src/app/apps/js-creator` | graphics of social network posts from own templates (no AI, admin only); a private workspace per account – templates with their editor (Canvas 2D renderer `admin/shared/render`, document validated by `TemplateDocument`), blocks reused in templates and sets of templates in several sizes, generating in the browser (photos never uploaded, the PNG converted by `OutputImage`), outputs in folders (detail, ZIP, trash), library (images, own fonts, the font and icon sets of `admin/assets`), quotas |
| JS Servery | `api/app/Apps/JsServers` | `erp/src/app/apps/js-servers` | the servers of the clients in one place – **only on the central installation** (`JS_SERVERS_ENABLED=true`) and **sysadmin only** (no permissions); registered servers with their own id and key (shown once, encrypted at rest); the signed reports of their system status (`POST /api/js-servers/report`, HMAC, kept 7 days); the overview (problems first) and the detail of a server (last report, checks, 7-day grid, SSH commands) - the results and the grid are the shared core components `StatusChecksComponent` / `StatusHistoryGridComponent`; e-mails to the sysadmins who switch them on (JS Servery → Nastavení): a new failing check or a server silent for 30 minutes, one e-mail per problem and one when it is gone, never lost (`js-servers:alerts` every 5 minutes); an orange dot for the servers with a problem |
| JS Rezervace | `api/app/Apps/Booking` | `erp/src/app/apps/booking` | reservation events with their own link and settings (fixed slots or a free start with a length of stay, capacity in reservations or persons, window of booking, exceptions on dates, form fields), the public reservation pages next to the web (`/booking`, own maintenance and a global or per-event pause, captcha and limits per e-mail and IP), confirmation e-mail with an `.ics` and a cancel link, the reservations in the admin (create even over the capacity, cancel, attendance, internal note), retention in Legal → Data retention |

- **The core never depends on an application** – it reads them only from the registries
  `api/config/apps.php` (manifests `AppManifest`: routes, migrations, views, permissions, logs,
  retention, calendar, uploads, public availability `availability()`, configuration
  `<App>/config.php` → `config('<id>.…')`) and `erp/src/app/apps/apps.registry.ts` (manifests
  `AppManifest`: admin and public routes, sidebar, tab, texts, public area, maintenance switch
  `maintenance`). **An application never depends on another one** – it asks the registry
  (`hasApp('shop')`). Both rules are tested (`ApplicationBoundariesTest`, the erp runner).
- In the admin, the header has the **Core** tab and the **application switcher** (always naming
  the current application); Core → *Applications* lists the applications the user may open, one
  below the other, with the state of the public part (green online / amber problem / red
  maintenance), a light diagnosis (`GET core/apps/status`: data response, log entries and errors in
  24 h) and the switch. The same state and switch is in the header of every application dashboard
  (`AppStatusControlComponent`); switching an application off shows the visitors its maintenance
  page (web, e-shop and project portal - the API of its public part answers 503).
- **Switched on per installation:** an application listed in `enabled` of `api/config/apps.php`
  (e.g. `'js-servers' => env('JS_SERVERS_ENABLED', false)`) exists only where its variable is on -
  elsewhere it has no routes, tab, scheduled jobs, notifications, calendar, manual or release
  notes (`AppRegistry::apps()`); only its tables are created (`AppRegistry::installed()`), so
  switching on is the variable + a restart. The admin learns the switched-on applications from the
  session (`apps`) and sends `/admin/<id>` of another one back to the start (`appAccessGuard`).
  For applications without a public part.
- **Sysadmin-only application:** `AppManifest::sysadminOnly()` (API) / `sysadminOnly: true`
  (admin manifest) – its tab, data, calendar entries, notifications, release notes and card are
  for the sysadmin role only, no permission opens them (`AppManifest::openTo()`, the admin
  `AdminModulesService` and `appAccessGuard`); its routes use the middleware `sysadmin`.
- **New application:** `templates/app/new-app.sh <id> "<Name>"` – see
  [templates/app/README.md](templates/app/README.md).
- **Removing an application:** delete its folders (`api/app/Apps/<App>`, `api/tests/Apps/<App>`,
  `erp/src/app/apps/<id>`), its lines in `api/config/apps.php`, `api/phpunit.xml` and
  `apps.registry.ts` and its changes (`"area": "<id>"`) in the changelog. `tests/module_removal/check.sh <id>` (or `all`) does it in a temporary copy
  and runs `route:list`, the API tests, the production build and the erp unit tests without it.
  The tables of a removed application stay in the database until dropped by hand.

---

## First-time setup

**Everything runs in Docker** – the computer needs only **Docker** (Engine + Compose + buildx
plugins) and **git**. PHP 8.5 (the same version as the FORPSI hosting), Composer, Node.js 24,
Chromium (unit tests), MariaDB, Mailpit and phpMyAdmin are containers, so the application is the
same on every computer and never conflicts with packages of the system. On every platform it is
**clone → init → dev**:

| | Linux (any distribution) | macOS | Windows 10 / 11 |
|---|---|---|---|
| 1. clone | `git clone <repo>` | `git clone <repo>` | `git clone <repo>` (Git for Windows) |
| 2. set up | `./init-workspace.sh` | `./init-workspace.sh` | `init-workspace.cmd` (double-click or `.\init-workspace.cmd`) |
| 3. work | `./dev.sh` | `./dev.sh` | `dev.cmd` (or `./dev.sh` in the WSL terminal) |
| Docker | installed by the script with the package manager (Arch, Debian / Ubuntu, Fedora, openSUSE – asked), other distributions: [docs.docker.com](https://docs.docker.com/engine/install/) | Docker Desktop – installed by the script with Homebrew (asked) | WSL 2 + Docker Desktop – installed by `init-workspace.cmd` (`wsl --install`, `winget` – asked) |
| notes | Docker starts on demand (`docker.socket`) | needs [Homebrew](https://brew.sh) and `brew install bash` (macOS ships bash 3.2; the scripts switch to the newer one themselves) | the project is cloned **into WSL** (`~/<folder>`) – Docker is very slow on `C:\` and `ng serve` does not see changes there; edit it with VS Code + the WSL extension (the script offers to open it) |

```bash
git clone git@github.com:jonclsolutions/web-platform.git
cd web-platform
./init-workspace.sh        # Windows: init-workspace.cmd
./dev.sh                   # Windows: dev.cmd
```

**Windows in detail:** `init-workspace.cmd` checks WSL 2 (offers `wsl --install -d Ubuntu`, then a
restart and one start of Ubuntu to create the Linux user), Docker Desktop (offers
`winget install Docker.DockerDesktop`, then logging out and in), starts Docker Desktop and checks
its WSL integration, clones the project into the Linux home (`\\wsl.localhost\Ubuntu\home\<you>\<folder>`
– only committed work is copied) and runs `./init-workspace.sh` there. `dev.cmd` in the Windows
folder then starts that WSL copy (path stored in the git-ignored `dev/wsl-workspace`); the Windows
folder itself is only the launcher – work in the WSL copy. Line endings are fixed by
`.gitattributes` (`*.sh` always LF), so a checkout with `core.autocrlf=true` does not break the
scripts.

No SSH key on GitHub yet (`Permission denied (publickey)`)? Clone over HTTPS
(`git clone https://github.com/jonclsolutions/web-platform.git`) – the first step of the script
connects this computer to GitHub over SSH and then offers to switch the remote to SSH.

The script is universal – the same unchanged file works for web-platform and every app cloned
from it (the app name is the directory name). It is safe to run again any time; steps that are
already done are skipped and nothing existing is overwritten.

| Step | What happens |
|---|---|
| GitHub (SSH) | checks `ssh -T git@github.com`; when not connected it asks whether to connect: uses the existing default key or creates one with `ssh-keygen` (asks for a passphrase), shows the **public** key with the GitHub page to add it and checks again – can be skipped. github.com is trusted only with the host key GitHub publishes. Offers to switch an HTTPS `origin` to SSH |
| Temp folder | the git-ignored `temp/` folder for local scratch files (media, notes, … – see `temp/temp.txt`): not backed up, may be deleted any time, keep nothing important there |
| Docker | checks Docker, Compose and buildx; when missing offers to install them – Linux with the package manager (Arch, Debian / Ubuntu, Fedora, openSUSE), macOS Docker Desktop with Homebrew, inside WSL it needs Docker Desktop (prepared by `init-workspace.cmd`). Linux: sets Docker **on demand** (`docker.socket` – the daemon starts on the first use, not with the computer; an enabled `docker.service` is offered the switch); offers to add you to the `docker` group (log out and in afterwards) – all asked first |
| Docker settings | `dev/.env` (git-ignored) from `dev/.env.example`: project name = app directory, your UID / GID (files written by the containers belong to you), a random local database password |
| Images | builds the dev image `dev/docker/Dockerfile` and pulls MariaDB, Mailpit, phpMyAdmin |
| Laravel | `api/.env` from `api/.env.example` with local defaults (only if missing), `composer install`, `APP_KEY` (only if empty), storage folders, relative `public/storage` symlink |
| Database | starts the MariaDB container, **creates the database** (`DB_DATABASE`, `utf8mb4_unicode_ci`), runs the migrations and the seeders – base data plus, with `APP_ENV=local`, the test account and test roles (see [Local test login](#local-test-login)); an existing database is never dropped or overwritten |
| Angular | `npm ci`, local SSL certificate `erp/ssl/localhost.{crt,key}` for `ng serve` (browser-trusted if `mkcert` is installed on the host; per developer, git-ignored) |
| Repository | required `.gitignore` rules, executable scripts, warns if a new app still pushes to web-platform |
| Shell aliases | `<app>` (cd), `<app>-dev`, `<app>-build` in `~/.zshrc` / `~/.bashrc` – one block per app |

Every PHP / Composer / Node.js command of the script runs in a container – nothing is installed
on the host except Docker (asked first). It never touches the user crontab; everything it writes
belongs to the checkout (`dev/.env`, `api/.env`, `vendor/`, `node_modules/`, `erp/ssl/`, `temp/`)
or carries the app's name (Docker containers / volumes / network `<app>_*`, the alias block),
so any number of cloned apps can live on one machine. Options: `--no-aliases`, `--help`.

The script ends with one of:

- **`WORKSPACE SETUP COMPLETE`** – review `api/.env` (below), then start with `./dev.sh`.
- **`WORKSPACE SETUP INCOMPLETE`** – fix the listed warnings and run the script again.

**Coming from XAMPP?** The old local database is not moved automatically:
`/opt/lampp/bin/mysqldump -uroot <database> > temp/xampp.sql`, then
`./dev.sh db-import temp/xampp.sql && ./dev.sh artisan migrate`. Afterwards XAMPP, Mailpit in
`~/.local/bin`, `/etc/php/conf.d/20-laravel-dev.ini` and the PHP / Node.js packages installed for
this app are no longer needed (keep them if other projects use them).

### Docker settings – `dev/.env`

| Keys | Meaning |
|---|---|
| `COMPOSE_PROJECT_NAME` | prefix of this app's containers and volumes (= directory name) |
| `HOST_UID`, `HOST_GID` | your user – kept current by `init-workspace.sh` |
| `PHP_VERSION`, `NODE_VERSION`, `MARIADB_VERSION` | keep PHP and MariaDB **equal to the hosting** (FORPSI: PHP up to 8.5; the database version is shown by phpMyAdmin on the hosting); after a change: `./dev.sh rebuild` |
| `API_PORT`, `ERP_PORT`, `DB_PORT`, `MAILPIT_PORT`, `PMA_PORT`, `BIND_IP` | ports on your computer, published on 127.0.0.1 only (the Angular app calls the API at `http://127.0.0.1:8000` – change both together) |
| `DB_ROOT_PASSWORD` | random root password of the **local** database container (phpMyAdmin login: `root` + this password) |

### Manual step – review `api/.env`

A new `api/.env` is created from `api/.env.example` with local defaults; an existing one is never
changed. Either way, check it before the first start:

| Keys | What to check |
|---|---|
| `APP_NAME`, `APP_URL`, `FRONTEND_URL` | name and local URLs of this app (`http://127.0.0.1:8000`, `https://localhost:4200`) |
| `DB_DATABASE` | the database the script creates – after a change run `./init-workspace.sh` again. Host, port, user and password of the database and of Mailpit are set by `dev/compose.yaml` inside Docker (`db:3306`, `mailpit:1025`) and win over `api/.env` |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | sender of e-mails – locally all mail is caught by Mailpit |
| `TURNSTILE_SECRET_KEY` | captcha – Cloudflare's public **test** key is preset for local use |
| other keys of the app | API keys, payment gateway, … – see `api/.env.example` |

`api/.env` and `dev/.env` are git-ignored – never commit them.

### Database – created by Laravel

The script creates and fills the database itself (step *Database*); no phpMyAdmin import is
needed. The same commands work by hand (in the container):

```bash
./dev.sh artisan db:create-if-missing   # CREATE DATABASE (utf8mb4_unicode_ci) only when it does not exist
./dev.sh artisan migrate                # empty database: the whole schema; filled database: only new migrations
./dev.sh artisan db:seed                # base data; with APP_ENV=local also the test account + test roles
./dev.sh db-dump                        # backup to temp/<db>-<date>.sql (personal data – never commit)
./dev.sh db-import <file.sql>           # import a dump (asks first)
```

`./dev.sh` / `./dev.sh up` brings an existing database up to date on every start: new migrations
(`migrate --force`) and missing base data (`db:seed --class=BaseDataSeeder`, e.g. new permission
keys) – the same as every production release (deploy/vps/deploy.sh). Nothing is dropped or overwritten, and the
test account is not re-created. After pulling a change while the environment runs, use
`./dev.sh artisan migrate`.

**Nothing runs in the background after a restart:** the containers have no restart policy, so
they run only between `./dev.sh` and Ctrl+C / `./dev.sh stop`, and Docker itself starts on demand
(`docker.socket`) – with many projects the computer starts with none of them running.

The data live in the Docker volume `<app>_db-data` – `./dev.sh stop` / `down` keep them; only
`docker compose -f dev/compose.yaml down -v` deletes them (Docker by hand always with `-f dev/compose.yaml`).

- **Schema:** `api/database/migrations/0000_00_00_000000_create_baseline_schema.php` creates the
  whole schema (`api/database/schema/baseline.sql`, structure as of 2026-10-29) on an **empty**
  database and does nothing on a database that already has the tables. Every later change of the
  schema is a new Laravel migration – never edit `baseline.sql` for it.
- **Base data** (`BaseDataSeeder`, every installation): permissions, the protected `sysadmin`
  role with all permissions, page titles, legal document types, default web / e-shop settings,
  **placeholder company details** ("Company name Ltd.", info@example.com – the footer, contact
  page and FAQ need them) with a neutral default logo, **English templates of the legal documents**
  (privacy policy, terms of service, cookie policy – placeholders like `[Company name]`,
  `[Contact e-mail]`), the **e-shop payment methods** (8 fixed methods – the admin edits them
  but cannot add or delete any; only "Cash on store pickup" is active, the others need bank
  details / gateway keys first), the **default shipping method "Osobní odběr na prodejně"**
  (store pickup, free) and the default files they refer to (logo, flag of the built-in language,
  neutral payment icons – `storage/` is not in git). It runs on every `./dev.sh up` and every
  release (`db:seed --force`) and only adds what is missing (by code – a shipping method deleted
  in the admin stays deleted). **Before going live:** fill in the company details and replace the
  placeholders of the legal texts in the admin (and have the texts reviewed); fill in the bank
  details / gateway keys of the payment methods you want to offer and switch them on.
- **Development data** (`DevelopmentSeeder`, only `APP_ENV=local`): see below.
- All seeders only **add what is missing** – edited texts, changed passwords and edited roles stay.
- Do not run `php artisan migrate:fresh` / `db:wipe` on a database with data you need.
- The former root folder `database/` (the SQL dump `db.sql` and the manual SQL scripts) was removed
  on 2026-10-31: the setup does not use it and every script had been run on the server. The
  schema lives in `api/database/schema/baseline.sql` + the Laravel migrations.

### Local test login

With `APP_ENV=local` the seeders create:

| | |
|---|---|
| e-mail | `sysadmin@sysadmin.sysadmin` (the domain `sysadmin.sysadmin` is allowed in the e-mail access policy) |
| password | `123456Ab.` |
| 2FA | always required for the sysadmin role – the code arrives in Mailpit, http://127.0.0.1:8025 |
| test roles | `read-only-core` and `read-only-<application>` (viewing only), `full-<application>-core` (every permission of the application and of Core), `all-permissions` (every permission – an ordinary user, not the protected sysadmin) – for the core and every application of `config/apps.php` |

The account and roles exist **only locally** – production never gets an account with a known
password (see [Production](#production-vps-with-docker)).

### Creating a new application from web-platform

web-platform is the base for other applications. A new app starts as a clone and keeps
web-platform as `upstream`, so fixes in the base can be pulled in later:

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

Later, to take over changes from the base: `git fetch upstream && git merge upstream/main`.

Each app has its own containers, network and database volume (Docker project = directory name).
By default all apps use the same ports (API 8000, ERP 4200, …), so **one runs at a time** – stop
one (`./dev.sh stop`) before starting another. To run two at once, give the second other ports in
its `dev/.env` and its `erp/src/environments/environment.ts`.

### Without Docker (not supported)

The project is set up and tested only with Docker. Running it directly on the host needs PHP 8.5+
(api/composer.lock) with the extensions of `dev/docker/Dockerfile`, Composer, Node.js 24,
MariaDB, Mailpit and Chromium – the old host-based scripts are in the git history
(before 2026-10-31).

---

## Daily workflow

Everything is started and stopped with one command from the repository root:

```bash
./dev.sh                       # start everything, follow logs; Ctrl+C stops everything
./dev.sh up -d                 # start in the background – keeps running after the terminal is closed
./dev.sh stop                  # stop the containers (data kept)
./dev.sh status                # what is running + URLs
./dev.sh logs [service]        # follow dev/logs/<service>.log (api, queue, erp, db, mailpit, laravel, …)
./dev.sh up --with-scheduler   # also run the Laravel scheduler (without it a leftover scheduler is stopped)
```

Every service writes its own log file **`dev/logs/<service>.log`** (api, queue, erp, db, mailpit,
phpmyadmin, scheduler – plain text with timestamps, emptied on every start, git-ignored); the
console of `./dev.sh` shows all of them together. `./dev.sh up -d` waits until the API and the ERP
answer and prints the end of the log of a service that failed.

**`dev/logs/laravel.log`** is the application log of Laravel (exceptions with stack traces,
`Log::…`) – a relative **link** to `api/storage/logs/laravel.log`, created by `init-workspace.sh` and
renewed by every `./dev.sh up` / `./dev.sh logs`. Unlike the service logs it is **not** emptied on
start. It is one file: editing or emptying it in `dev/logs/` changes the log in `api/` too
(`: > dev/logs/laravel.log` empties it); deleting `dev/logs/laravel.log` removes only the link.
Follow it alone with `./dev.sh logs laravel`.

| Service | URL |
|---|---|
| ERP (Angular, SSL) | https://localhost:4200 |
| API | http://127.0.0.1:8000 |
| Mailpit (caught e-mails) | http://127.0.0.1:8025 |
| phpMyAdmin | http://127.0.0.1:8080 (`root` + `DB_ROOT_PASSWORD` from `dev/.env`) |
| Database from the host (DBeaver, …) | `127.0.0.1:3307` (inside Docker: `db:3306`) |

Project tools run in the dev container – no PHP / Node.js needed on the host:

```bash
./dev.sh artisan migrate          # php artisan … (tinker, queue:failed, …)
./dev.sh composer require x/y     # composer … in api/
./dev.sh npm install x            # npm … in erp/      (./dev.sh npx ng generate …)
./dev.sh test                     # all unit tests (erp + api) – tests/unit_tests/run_all.sh
./dev.sh deps-audit               # known vulnerabilities of the production npm / Composer packages
./dev.sh deps-fix                 # update only the vulnerable packages within the allowed versions + all tests (no commit)
./dev.sh shell                    # bash in the dev container   (./dev.sh shell api – in the running API)
./dev.sh rebuild                  # rebuild the image after changing PHP_VERSION / NODE_VERSION in .env
./dev.sh help                     # everything else
```

The repository is mounted into the containers, so changes in the editor apply at once
(`ng serve` recompiles, the API answers with the new code). Files the containers create
(`vendor/`, `node_modules/`, `build/`, logs) belong to your user.

### Background jobs (queue and scheduler)

| | Local development | Production |
|---|---|---|
| Queue | container `queue` (`queue:listen`), runs with `./dev.sh` | `queue:work` under Supervisor / systemd |
| Scheduler | off by default, `./dev.sh up --with-scheduler` or `./dev.sh artisan schedule:test` | system cron: `* * * * * php artisan schedule:run` |

The queue worker (and optionally the scheduler) run only while the environment runs. Neither
`dev.sh` nor `init-workspace.sh` ever adds or removes cron jobs.
The scheduler holds the nightly GDPR clean-up jobs, the system checks every 10 minutes and its
own sign of life every minute (see `api/routes/console.php` and
[deploy/system_status.md](deploy/system_status.md)). The system status is a tool for production
and checks a local copy the same way - locally the scheduler (off), the certificate and the
environment do not pass, which is expected.

---

### Content of the public website (FAQ, open positions)

- The FAQ and the open positions (Careers) are content in the database, edited in the admin:
  **Web → Texty webu**, tabs **FAQ** and **Pracovní pozice** (permissions `web-edit-website-view`
  / `-update`; API `web/faq`, `web/jobs`, public `public/web/faq`, `public/web/jobs`).
  - FAQ: categories (the tabs of the page) with questions and answers; jobs: URL (`/jobs/{slug}`),
    shown / hidden, preview of the list (title, short description), type, place and blocks of the
    detail (optional heading + text).
  - Every text per language of the web module; the editor counts the missing translations per
    language and marks the empty fields - the website shows `Cannot load text` in their place.
    An optional field (type, place, heading) empty in every language is not shown at all.
  - Texts are plain text (tags removed by the API), the website keeps their line breaks - no HTML.
  - Only the languages of the web module are stored (texts of other / deleted languages are dropped
    on saving). Deleting a web language (or leaving it out of the language list) deletes its FAQ
    and job texts too - nothing of a language that no longer exists stays on the server.
  - Everything of a tab is saved at once; entries left out are deleted.
- The migration `2026_11_11_000000_create_web_faq_and_jobs` moves the former content of the
  translation files (`storage/app/public/translations/web/{lang}.json`: `faq.categories`,
  `faq.items`, `jobs.job_N_*`, `jobs.{slug}`, `jobs.item_meta_*`) of every language into the
  tables and removes those keys from the files (the HTML of a job detail becomes blocks). Without
  that content it fills in the former Czech texts. Back up `storage/app/public/translations/`
  before the release. (Since 2026-11 the base texts of the repository are in
  `api/resources/translations`; `storage/app/public/translations` is runtime data, not in git -
  `translations:sync` fills it.)

## Production (VPS with Docker)

Every installation runs on its own VPS (one client = one repository = one VPS) as the Docker
stack of `deploy/compose.prod.yaml`: Caddy (HTTPS with Let's Encrypt, Angular, `/api`), PHP-FPM +
Laravel, queue, scheduler, MariaDB and **Redis** (the Laravel cache - rate limits, sign-in locks,
e-mail cooldowns, locks; memory only, internal network, `REDIS_PASSWORD`; since the public audit
2026-11, see below). Local development keeps the file / database cache - no Redis needed. The images are built once per release by GitHub Actions
and serve every client - the settings of an installation, including the Turnstile site key, come
from `/srv/app/.env` on its server at run time.

| Guide | What it covers |
|---|---|
| [deploy/setup_hosting.md](deploy/setup_hosting.md) | FORPSI: domain, e-mail (noreply@ / info@ / sysadmin@), SPF / DKIM / DMARC, VPS, SSH key, `bootstrap.sh`, `/srv/app/.env`, Turnstile, DNS |
| [deploy/deploy_workflow.md](deploy/deploy_workflow.md) | GitHub Actions: deploy key, environment `production`, first release, sysadmin, backups, releases, rollback, moving an existing site, a new client (fork) |
| [deploy/system_status.md](deploy/system_status.md) | Core → Stav systému (sysadmin only): the checks every 10 minutes, limits, e-mails, what the API may contain, adding a check, troubleshooting |
| [deploy/js_servers.md](deploy/js_servers.md) | JS Servery (central installation, sysadmin only): switching it on, adding a server of a client, new key / block / delete, states and e-mails, the report protocol, security, troubleshooting |
| [deploy/security_monitoring.md](deploy/security_monitoring.md) | Security monitoring – who tries what: recorded probes (also by hand), tried requests, the network of an IP (DB-IP Lite, first download), samples of requests (sysadmin, 30 days), e-mails, GDPR, troubleshooting |

**Changelog** – one file, `api/resources/changelog/changelog.json`: every change that matters to
an administrator adds an entry to `unreleased` **in the same commit** (English, short, for the
admin - not a commit message):

```json
{ "type": "fixed", "area": "web", "part": "public", "text": "Inquiry form: sending works when the name contains an apostrophe.", "ref": "#57" }
```

`type` security / added / changed / fixed / removed; `area` `core` or an application id; `part`
admin / public; `ref` optional ticket; `audience` optional `sysadmin` - a change of a
sysadmin-only feature (e.g. the system status), shown on Core → Releases to the sysadmin role
only (admin part only). `php artisan changelog:check` validates it (also a unit
test) and refuses a text that reads as Czech. The admin shows it on Core → Releases (the running
version is in the header of that page; after an update a notice appears only in the module whose part changed). The public part
of an application shows nothing unless its API manifest enables `publicChangelog()`
(`GET /api/public/releases/{app}`).

**A release** (after the manual regression of `tests/regression_tests/`):

```bash
./dev.sh release                     # = deploy/release.sh: CI green → changelog → commit → tag → push
./dev.sh release v2026.11.2          # the same with the tag given (it must be the next one)
```

The tag is `vYYYY.MM.N` - the N-th release of the month from 1; without it the next one of the
changelog (`php artisan changelog:next`). The script first checks with the GitHub CLI that the CI
of exactly this commit on `main` finished green (a red build never gets a tag), then moves
`unreleased` under the tag (refuses an empty one, a Czech text, a skipped or repeated N), shows
the notes, commits, tags and pushes. A tag without its section in the changelog (e.g. created on the GitHub web) is refused by
the workflow. GitHub Actions (`.github/workflows/release.yml`) then checks the notes, runs all unit tests, builds and pushes the
images `ghcr.io/<owner>/<repo>-api|web:<tag>` and runs `/srv/app/deploy.sh release <tag>` on the
VPS: check of `.env`, backup (database + `storage/app`), stop of the API, `migrate --force` +
`db:seed --force`, start, smoke test (`/api/version` = the tag, the page, `/.env` = 404). A failure
puts the previous release - and its database - back automatically. Downtime of the API: tens of
seconds. After a successful deploy the GitHub Release of the tag is created with the same notes.
Rollback / status: Actions → Release → Run workflow, or on the server
`/srv/app/deploy.sh rollback | status`.

`./dev.sh verify` (`deploy/vps/verify.sh`, patch 0336) checks a running installation read-only
from your computer - as `deploy` (containers, Redis, backups, disk), as a visitor (certificate,
redirects, headers, noindex of the portal, hidden files, version) and as root (firewall, connection
limit, fail2ban, SSH) - one line PASS / WARN / FAIL per check, exit code 1 on a FAIL
([deploy/deploy_workflow.md](deploy/deploy_workflow.md), chapter 17).

**Core → Stav systému** (sysadmin only, every installation) runs the checks of the installation
itself every 10 minutes - database, migrations, cache, queue worker, failed jobs, scheduler, disk,
storage, certificate, environment, e-mail delivery, version - keeps 7 days of history and e-mails
the sysadmins who switched it on when a check fails and when it is fixed
([deploy/system_status.md](deploy/system_status.md)). Every installation can also send it to the central installation
jonclsolutions.com, whose application **JS Servery** shows all the servers of the clients in one place
and e-mails when one fails or goes silent ([deploy/js_servers.md](deploy/js_servers.md)).

`/srv/app/deploy.sh check` refuses a production `.env` that would break production or open a hole
(debug on, http URLs, missing / invalid `APP_KEY`, `log` mailer, test Turnstile keys, payment
simulation, `root` database user, readable `.env` …).

### Release notes of the public audit 2026-11 (patches 0333–0335)

Apply 0333 (API) and 0334 (UI) together - the public forms change their contract: the inquiry
and the job application send `privacy_consent` (required), the job application sends the slug
`job` instead of the position name, the honeypot field is `jsw_hp` (the API still refuses a
filled legacy `website`), an order needs the token of its lead. Migrations and the translation
sync run with the release by themselves. **Before the first release on a running server** (all
in [deploy/deploy_workflow.md](deploy/deploy_workflow.md), chapter 16):

- add `REDIS_PASSWORD` to `/srv/app/.env` (one command, generated on the server; or run
  `deploy/vps/provision.sh` again) - without it Redis runs without a password and
  `deploy.sh check` warns. `compose.yaml` sets `CACHE_STORE=redis` itself; the API image gets
  phpredis. Redis down = API answers 500 (every request uses the rate limiter) - the chapter
  has the checks and an emergency switch back to the database cache;
- `redis:8-alpine` is pinned by digest in `deploy/compose.prod.yaml` (since v2026.11.7);
- validate the Caddyfile with the `docker run … caddy validate` command of the chapter - new
  server timeouts (headers 10 s, body 5 min, idle 2 min), API bodies up to 256 KB read before
  php-fpm, `X-Robots-Tag: noindex` for the client portal and the order form; php-fpm ends a
  request after 300 s;
- run `deploy/vps/bootstrap.sh` again as root to limit simultaneous connections of one IP to
  80 / 443 (`CONN_LIMIT`, default 100) - **`CONN_LIMIT=0` when Cloudflare or another proxy is
  in front of the server**;
- optional `TURNSTILE_HOSTNAMES` (default: the domain of `APP_URL`; an empty value counts as not set).

Local installation: `php artisan migrate` and `php artisan translations:sync` (`./dev.sh up`
does both). The first sync of an installation only adds the new keys; changed texts of earlier
patches follow once the server remembers the previous seed.

### One-time steps of the November 2026 modular refactor (patches 0101–0107)

Historical notes of the releases on the former hosting (the migrations and seeds run automatically
with every release now). Deploy the API and the frontend of the release together; before it, let
the queue finish - queued mails of the old release carry class names that no longer exist. Then:

- `php artisan migrate --force` renames `web_attachments` → `core_attachments` and
  `web_cookie_consents` → `legal_cookie_consents`, moves the tab permissions `view-web`,
  `view-eshop`, `view-project-portal` to the module of their application and creates the log of
  the project portal (the rows of the projects move there from `web_logs`);
- `php artisan db:seed --force` adds the new permission keys (`view-project-portal`,
  `project-portal-view-logs`);
- the admin of the project portal moved to `/admin/project-portal/projects` - links to
  `/admin/web/projects` in e-mails sent before are no longer valid; the web log is
  `/admin/web/logs`, the core settings `/admin/core/settings`;
- the sign-in page reads its texts from the admin translations (section `login`); the section
  `login` of the web translations (`storage/app/public/translations/web/*.json`) is no longer used;
- (0105) sales leads and orders belong to the project portal: `php artisan migrate --force` renames
  `web_sales_leads` / `web_sales_orders` → `project_portal_sales_leads` / `project_portal_sales_orders`,
  moves the order e-mail template into `project_portal_settings`, renames the permissions
  `web-sales-*` → `project-portal-sales-*` (roles keep them) and moves their log rows and the
  browser titles of the order form and of the portal; `php artisan db:seed --force` adds
  `project-portal-settings-view` / `-update`. Admin pages: `/admin/project-portal/sales-leads`,
  `/admin/project-portal/sales-orders`, `/admin/project-portal/settings`. The order form is a page
  of the portal (`/projects/order/<token>`, links `/order_form/<token>` sent before redirect);
  its texts are in the portal translations, the section `order_form` of the web translations is
  no longer used.
- (0106) the project tables and permissions carry the portal prefix: `php artisan migrate --force`
  renames `web_project*` → `project_portal_project*` (e.g. `web_projects` → `project_portal_projects`)
  and the permissions `web-projects-*` → `project-portal-projects-*` (same ids - roles and accounts
  keep them); nothing to seed. Database reports or scripts that read the old table names must
  use the new ones.
- (0107) the project portal gets a maintenance switch and a dashboard: `php artisan migrate --force`
  adds `project_portal_settings.is_portal_active` / `portal_maintenance_message` and the
  permissions `project-portal-set-maintenance-mode` (to holders of `project-portal-settings-update`)
  and `project-portal-view-dashboard` (to holders of `view-project-portal`); `php artisan db:seed
  --force` adds the browser title of the portal maintenance page (`project-portal.maintenance`).

### Release notes of patches 0108–0109 (VPS with Docker)

- (0108) `GET /api/version` (release of the running code, `APP_VERSION` of the image, `dev`
  otherwise); `MAIL_REPLY_TO_ADDRESS` / `MAIL_REPLY_TO_NAME` = Reply-To of every e-mail without its
  own (e.g. `info@` while sending from `noreply@`); the Angular app loads `/runtime-config.js`
  (Turnstile site key of the installation) before its bundle.
- (0109) the classic hosting (FTP package of `deploy/build.sh`, `deploy/server/` with `.htaccess`
  and `configure-server.sh`, `HOW_TO_DEPLOY.md`, `production.env.example`, the queue cron script)
  is gone - releases go only through GitHub Actions to the VPS. Moving the existing site:
  [deploy/deploy_workflow.md](deploy/deploy_workflow.md), chapter "Přenos stávajícího webu".
  Delete the local `deploy/production.env` once its values are in Bitwarden / `/srv/app/.env`.
- (0114) passwords of the admin accounts may have up to **64** characters (was 16; OWASP ASVS /
  NIST) - one policy in `App\Support\Auth\PasswordPolicy` and `erp/.../password-policy.ts`;
  `deploy/vps/provision.sh <IP> <domain>` prepares a new installation in one run
  ([setup_hosting.md](deploy/setup_hosting.md), "Rychlá cesta").
- (0116) changelog `api/resources/changelog/changelog.json` (an entry with every change), page
  Core → Releases with the running version in the sidebar and a notice after an update of the
  module the user is in; releases only through `./dev.sh release <tag>` (the workflow refuses a
  tag without notes and creates the GitHub Release).
- (0117) the table `cache_locks` of the database cache store (missing in the baseline schema):
  without it every scheduled job (withoutOverlapping) failed before it ran - nightly GDPR
  retention, security events, auth and file clean-ups. Created by a migration on the next release.

### One-time steps of the October 2026 fixes (findings-fixes 1–4)

Run once on the first release that contains them (back up the database first):

1. ~~**SQL migrations** (`database/migrations/*.sql`)~~ – **done on the server**; the scripts were
   removed with the root `database/` folder on 2026-10-31. Later schema changes are Laravel
   migrations, run by `php artisan migrate --force` (every release).
2. ~~**Legacy attachments to the private disk**~~ – **done on the server**; the one-time command
   `attachments:migrate-legacy` was removed afterwards.
3. **Clear caches**: `php artisan optimize:clear`, then `php artisan optimize` (the containers do
   it at every start)
4. **Runtime translations** – the public web / shop texts live in
   `laravel/storage/app/public/translations/{web,shop}/<lang>.json` on the server and are **not**
   part of the package (they are edited in the admin; the base texts of the repository are in
   `api/resources/translations`, the Docker release merges them with `translations:sync`). Add the new keys to every language file
   there (admin → translations, or copy the values from the repo `cz.json`); a missing key shows
   an empty text:
   - web: `login.errors.{too_many_attempts, login_failed, verification_failed, request_failed}`,
     `tos` / `privacy_policy` / `cookies_policy.effective_from_text`,
     `contact.errors.{submit_error_title, too_many_requests}`, `faq.empty_state_text`,
     `jobs.{form_first_name_pattern_error, form_last_name_pattern_error, form_phone_pattern_error,
     form_cv_size_error, form_too_many_requests}`, `order_form.errors.too_many_requests`,
     `order_form.link_states.{loading, invalid_title, invalid_text, used_title, used_text}`,
     `projects.label_{category, client, duration, facts, features, result, role, scope, stack}`,
     `services.cards.{admin, auth, custom, hosting, integrations, security, seo, support}_tags`
   - shop: `cart.{confirm_remove_confirm, confirm_remove_cancel}`,
     `checkout.alerts.{price_invalid_message, stock_message, order_rejected_message, too_many_requests}`,
     `checkout.errors.invalid_value`, `checkout.coupon_too_many`,
     `product_detail.errors.alert_title`, `api_errors.too_many_requests`,
     `not_found.{header, text, button}` (404 page of the e-shop, 2026-10-27)
5. **API + frontend together** – findings-fixes-4 changed the response format of the API
   (one envelope `{data, meta?}`, see [API response format](#api-response-format)); deploy the
   Laravel API and the Angular build of the same release at once, never one without the other.
6. **Deploy SSH key** – the key that was committed in `docs/scripts/` must be treated as leaked:
   generate a new one (`bash docs/scripts/generate-ssh.sh`, writes to `~/.ssh`), put the new
   public key into the server's `~/.ssh/authorized_keys` and **remove the old one** there.
7. **`APP_KEY` check** (open finding #67) – `api/.env.example` contained a real `APP_KEY` until
   2026-10-31. Make sure the production `laravel/.env` does **not** use that key
   (`git log -p -- api/.env.example` shows it); if it does, generate a new one in a planned window
   (`php artisan key:generate --force` – everyone is logged out, data encrypted with the old key
   can no longer be read).

---

## Security and GDPR rules

- **Never commit secrets**: `.env`, passwords, API keys, SSH/TLS private keys. Keys belong in `~/.ssh`.
- **No real personal data in the repository**: `api/database/` contains the schema, migrations
  and seeders only (placeholder data); database dumps (`./dev.sh db-dump` → `temp/`) stay outside git.
- User uploads (`storage/app/private`) are personal data – never copied into builds or shared.
- Retention of personal data is enforced by scheduled clean-up jobs – the container `scheduler` of
  production runs them:
  - `security:purge-events` (security events, period in Security events; samples of requests
    after 30 days), `imports:purge-stale`;
  - `security:update-ip-database` (04:20 while missing, else the 6th of the month) – the local
    DB-IP Lite databases of the network of an IP address; no IP address leaves the server
    ([deploy/security_monitoring.md](deploy/security_monitoring.md));
  - `retention:purge` (03:45) – job applications (default 6 months), inquiries and sales leads
    (2 years), orders and projects (10 years), cookie consent records (3 years): records not
    changed for longer than their period are deleted for good with their attachments and files,
    also from the trash; expired portal sessions always. Periods (or "off") and an immediate run:
    admin → Core → Settings → Data retention. E-shop orders / customers are not deleted (accounting).
- The order form link of a lead is valid 30 days (`SalesLead::PUBLIC_TOKEN_TTL_DAYS`); every
  "generate link" in the admin starts the validity again, an expired link gets a new token.
- Cookie consent decisions are recorded on the server as the proof of consent
  (`legal_cookie_consents`: random consent id, version, categories, time – no IP address).
- Production always runs with `APP_DEBUG` off and an HTTPS-only session cookie, whatever the
  `.env` says (`AppServiceProvider::enforceProductionSafety`); `deploy.sh check` refuses such a
  `.env` before every release.
- The shop payment simulation is off unless `SHOP_PAYMENT_SIMULATION=true` (never in production)
  and needs the `payment_token` that create-order returns to the buyer.
- One-time project portal passwords are shown only in the open admin modal – never stored in
  the browser; a lost password can only be regenerated.
- `dev/.env`, `dev/logs/`, `dev/pids/` are git-ignored; check with `git status` before every commit.
- **E-mail access policy** (admin → Account management → E-mail domains) applies to every role,
  sysadmin included: an account outside the allowed domains / exceptions cannot log in, and its
  open sessions end as soon as the policy excludes it. The editor refuses a change that would
  lock out the sysadmin making it. Emergency access when nobody can log in (shell on the server):
  `php artisan security:email-policy-allow admin@example.com`.
- **Password confirmation of sysadmin operations** (step-up re-authentication, OWASP ASVS):
  creating / promoting / demoting / editing / deleting / restoring a sysadmin account, emptying a
  trash that contains one and changing the e-mail access policy need the own password
  (`POST /api/confirm-password`). The confirmation is single-use, bound to the user, the login
  token and the operation, and valid 10 minutes; 5 wrong passwords lock it for 15 minutes. A stolen
  session alone therefore cannot add another sysadmin or remove the others - it does not protect
  against a known password (sysadmin 2FA stays forced).
- **Admin login session** (`AuthController`, `AuthCookies`): the access token lives 60 minutes in
  memory only, the refresh token only in an HttpOnly cookie per account (`jsw_refresh_{slot}`,
  path `/api/refresh`; the slot is an HMAC of the account id).
  - Several accounts can be signed in in one browser at the same time. Each tab works with one
    account (its slot in sessionStorage, sent as the `X-Session-Slot` header on every refresh - the
    API refuses the slot of another account). A login, a switch or a logout in one tab never
    changes the account of another tab.
  - The login page is never skipped: it offers the account of this tab and the accounts remembered
    in this browser ("Continue as ...", one click, `POST /api/refresh/accounts`) next to the form
    for another account. A reload keeps the account of its tab.
  - An admin address opened in a tab without its own account (a new tab, a pasted link) opens with
    the remembered account used last (or the only one); otherwise - nothing remembered, or several
    and none used last - the login page is shown. A tab whose account was logged out or expired
    always shows the login page.
  - "Remember me": the account is offered on the login page of every tab and window, also after a
    browser restart (persistent cookie, 7 days without activity, `REFRESH_TTL_DAYS`).
  - "Remember me" off (default): only the tab of the login keeps the account (also after its
    reload); it is never offered to other tabs. Browser-session cookie (no `expires`) and 12 hours
    without activity on the server (`SESSION_IDLE_HOURS`).
  - always at most 30 days from the login (`SESSION_MAX_DAYS`), then a new login with 2FA;
  - a logout ends that account on the server and deletes its cookie only - its other tabs open the
    login page, other accounts stay signed in. A tab whose session ended (logout, expiry, own
    password / e-mail changed in another tab) never signs in with another remembered account on
    its own, not even for an admin address - only a NEW tab does.
  - The single `jsw_refresh` cookie of older versions keeps working and is moved to its slot cookie
    on the first refresh.
  - Browsers that restore the previous session ("Continue where you left off" in Chrome / Brave /
    Edge, "Restore previous session" in Firefox, reopened windows in Safari) or keep running in
    the background also restore the browser-session cookie - no website can prevent that; the
    server-side idle limit ends such a session anyway.
- **Admin accounts - who may do what** (`UserController`, `CheckPermission`; the sysadmin may do
  everything):

  | Action | Own account | Another account |
  |---|---|---|
  | View the detail | everyone (personal info) | `core-administrators-view` |
  | Name | `core-administrators-update` (also on the personal info page) | `core-administrators-update` |
  | Login e-mail | `core-administrators-update` + own password (step-up; also on the personal info page) | sysadmin only |
  | Password | everyone, with the current password | sysadmin only (with the own password) |
  | 2FA | everyone (unless forced by the role / a sysadmin) | `core-administrators-update`; forcing it: sysadmin |
  | Role, permissions | nobody | `core-administrators-update`, only within the own permissions |
  | Block / unblock | nobody | sysadmin only (never a sysadmin account) |

  - An account without `core-administrators-update` changes only its 2FA, photo and password;
    everything else is refused (403) - the personal info page tells it to contact an administrator.
  - A changed login e-mail or password ends sessions (`UserSessions`): the own change keeps only the
    tab it was made in - other browsers / devices are signed out by the API, the other tabs of the
    same browser (they share its refresh cookie) are told through the session channel
    (`AuthService.endOtherTabs`) and open the login page; a change by an administrator ends all
    sessions of the account - it signs in again (2FA codes go to the new address). A changed e-mail is announced to the previous and the new address
    (`EmailChangedNotification`), a changed password to the account (`PasswordChangedNotification`).
    The own new e-mail is shown in the header at once.
  - Access tokens are named `access-token:{family}` (the refresh family of their login) - that is
    how the API knows the current session.
- **Profile photos of admin accounts** (`UserAvatarController`, `UserAvatar`): JPG / PNG / WebP up
  to 2 MB and 8000 px are re-encoded on the server to a 256×256 WebP (centre crop) - EXIF / GPS
  metadata and anything else in the file are dropped. Stored on the private disk (`avatars/`),
  shown only through a signed URL; changed by the account itself (personal info) or with
  `core-administrators-update`, the photo of a sysadmin only by a sysadmin. Deleted with the
  account (force delete / emptied trash); a file without its account is removed by
  `storage:prune-orphans`.
- **Media of the public pages** (`CoreMediaController`, `MediaStore`; Website texts → Media, the
  visual editor): the admin takes images up to 64 MB / 64 Mpx (e.g. 8K wallpapers) and scales
  them down in the browser to the widest width of the slot before the upload. The API takes JPG /
  PNG / WebP up to 10 MB, 12000 px per side and 40 Mpx - checked before decoding (`MediaImage`,
  against the free PHP memory; for a large image the limit of that request is raised to 512 MB,
  `config('media.process_memory_mb')`), animated images and SVG refused,
  phone photos turned upright, re-encoded to WebP without metadata. Videos MP4 / WebM up to 20 MB:
  GPS, device, title and recording times are blanked in place (`MediaVideo`, no ffmpeg needed);
  a file that cannot be walked is refused. Public disk (`media/`), random names; a failed store
  deletes its files and `storage:prune-orphans` removes files without a `core_media` row.
  Refusals are 422 with an `error_code` (`MEDIA_*`) translated by the admin.
- **Audit logs never contain secrets**: `LogsActivity` drops every key matching
  `password|token|secret` (also nested) from `context_data`.
- **Bot protection of the public forms** (contact, order form, job application) – invisible to
  visitors, nothing to click (`PublicFormGuard`, `CaptchaComponent`):
  - Cloudflare Turnstile in the `interaction-only` mode – checked in the background, the widget
    appears only for suspicious traffic; the server verifies the token of every submission
    (fail closed). Local development uses Cloudflare's test keys, which accept any token.
  - Honeypot field `website` – a filled one is a bot: dropped silently (204), nothing stored.
  - Limits, never shared between visitors: 5 / minute and 50 / day per IP and form; 3 / hour and
    10 / day successful submissions per recipient e-mail (the forms send a confirmation to it).
  - The admin creates the same records through the signed-in routes – no captcha, no form limits.
  - Security events: `form_captcha_failed`, `form_captcha_service_error`, `form_honeypot`,
    `throttle_exceeded`. Reset the limits locally: `./dev.sh artisan cache:clear`.
  - Behind a proxy / CDN set `TRUSTED_PROXIES` (see deploy/production.docker.env.example), otherwise every
    per-IP limit (login, forms) is shared by all visitors.
  - Cloudflare Turnstile must be named as a processor in the privacy policy (GDPR).

---

## API response format

Every successful answer of the Laravel API that carries a payload has ONE shape
(`App\Traits\RespondsWithData`, used by every controller through the base `Controller`):

| Answer | Shape | Controller |
|---|---|---|
| record / result | `{ "data": { … } }` (201 for a created record) | `$this->respond($resource, 201)` |
| list | `{ "data": [ … ] }` | `$this->respond(XResource::collection($rows))` |
| page | `{ "data": [ … ], "meta": { "total", "per_page", "current_page", "last_page" } }` | `$this->respondPaginated($page, XResource::class)` |
| extra information | `"meta": { … }` beside `data` (e.g. `activation_email_sent`, `has_more_older_messages`) | `respond($data, 200, ['key' => …])` |
| no payload | `204` without a body, or `{ "message" }` | `response()->json(null, 204)` |
| error | `{ "message", "errors"? }` (+ `error_code`, `retry_after`) – never wrapped | `response()->json(['message' => …], 4xx)` |

Rules: records always go through an API Resource (explicit field list, never a bare model);
no hand-built `['data' => …]`, no `success` / `status` flags. `tests/Unit/Other/ResponseEnvelopeTest`
fails on a success shape built by hand. On the frontend `DataHandler` / `PublicDataService` return
the `data`; `getPaginatedCollection()`, `getWithMeta()` and `postWithMeta()` return the envelope
(`ApiEnvelope` / `ApiPage` in `erp/src/app/shared/interfaces/api-envelope.ts`).

---

## Styles (CSS)

The CSS is organised in layers: component CSS, `shared-styles/` per module, admin / public shared
styles, and `erp/src/app/shared/styles/` for both. Colours come from global primitives
(`--color-*`) and one `theme.css` per look (admin, public web, e-shop).
Read **[erp/src/app/shared/styles/README.md](erp/src/app/shared/styles/README.md)** before adding or
moving styles – it describes the structure, the tokens and where a new rule goes.

---

## Documentation standards

All code must be documented using the DOCS templates in `docs/`:
`doc_PHPDoc_template.json`, `doc_JSDoc_template.json`, `doc_CSS_comment_block.json`,
`doc_HTML_comment_clock.json`. Code comments are written in English.

---

## Troubleshooting

| Problem | Solution |
|---|---|
| Terminal keeps printing *"You have new mail"* | A cron job is failing and cron mails its output. Check `crontab -l` and `tail -50 /var/mail/$USER` – usually a job whose directory no longer exists; fix or remove that entry, or add `MAILTO=""` to the crontab. |
| *port is already allocated* / *address already in use* | Something else uses the port (another app of web-platform, an old XAMPP / `php artisan serve`): `ss -ltnp \| grep 8000`, stop it, or change the port in `dev/.env`. |
| E-mails do not arrive in Mailpit | Inside Docker the mail goes to `mailpit:1025` (set by `dev/compose.yaml`); check `./dev.sh logs queue` and http://127.0.0.1:8025. |
| Queued jobs are not processed | `QUEUE_CONNECTION` must not be `sync` for queued jobs; check `./dev.sh status` and `./dev.sh artisan queue:failed`. |
| *permission denied … docker.sock* | Your user is not in the `docker` group yet: `sudo usermod -aG docker $USER`, log out and in (`./init-workspace.sh` offers it). |
| Files in the repository owned by root / another user | `HOST_UID` / `HOST_GID` in `dev/.env` do not match `id -u` / `id -g` – run `./init-workspace.sh` (fixes them), then `./dev.sh rebuild`; fix existing files with `sudo chown -R $USER: .` |
| *the input device is not a TTY* | Run the command in a terminal (not from a script / pipe) or use `docker compose run -T …`. |
