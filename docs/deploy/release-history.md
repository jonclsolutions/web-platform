<!--
  @file release-history.md
  @path docs/deploy/release-history.md
  @project JS web-platform
  @author JS
  @created 2026
  @description History of the one-time release steps (in Czech): the public audit 2026-11, the modular refactor (patches 0101-0107), patches 0108-0117 and the fixes of October 2026. Needed only when an older installation is brought up to date.
  @dependencies docs/deploy/production.md, docs/deploy/deploy_workflow.md
-->

# Historie jednorázových kroků vydání

Kroky, které bylo potřeba udělat jednou při konkrétních vydáních. Běžné vydání je popsané v
[production.md](production.md); tyto poznámky jsou potřeba jen při převodu starší instalace.

## Poznámky k vydání veřejného auditu 2026-11 (patche 0333–0335)

0333 (API) a 0334 (UI) aplikuj spolu – veřejné formuláře mění svůj kontrakt: poptávka a žádost
o práci posílají `privacy_consent` (povinné), žádost o práci posílá slug `job` místo názvu pozice,
pole honeypotu je `jsw_hp` (API pořád odmítne vyplněné staré `website`), objednávka potřebuje token
své příležitosti. Migrace a synchronizace překladů proběhnou s vydáním samy. **Před prvním vydáním
na běžícím serveru** (vše v [docs/deploy/deploy_workflow.md](deploy_workflow.md),
kapitola 16):

- přidej `REDIS_PASSWORD` do `/srv/app/.env` (jeden příkaz, vygenerovaný na serveru; nebo znovu
  spusť `deploy/vps/provision.sh`) – bez něj Redis běží bez hesla a `deploy.sh check` varuje.
  `compose.yaml` si `CACHE_STORE=redis` nastaví sám; image API dostane phpredis. Výpadek Redisu =
  API odpovídá 500 (každý požadavek používá limiter) – kapitola má kontroly a nouzové přepnutí
  zpět na databázovou cache;
- `redis:8-alpine` je v `deploy/compose.prod.yaml` připnutý digestem (od v2026.11.7);
- Caddyfile ověř příkazem `docker run … caddy validate` z kapitoly – nové timeouty serveru
  (hlavičky 10 s, tělo 5 min, nečinnost 2 min), těla API do 256 KB přečtená před php-fpm,
  `X-Robots-Tag: noindex` pro klientský portál a objednávkový formulář; php-fpm ukončí požadavek
  po 300 s;
- znovu spusť `deploy/vps/bootstrap.sh` jako root, aby se omezila souběžná spojení jedné IP na
  80 / 443 (`CONN_LIMIT`, výchozí 100) – **`CONN_LIMIT=0`, když je před serverem Cloudflare nebo
  jiná proxy**;
- volitelně `TURNSTILE_HOSTNAMES` (výchozí: doména z `APP_URL`; prázdná hodnota se bere jako
  nenastavená).

Lokální instalace: `php artisan migrate` a `php artisan translations:sync` (`./dev.sh up` udělá
obojí). První synchronizace instalace jen přidá nové klíče; změněné texty dřívějších patchů
následují, jakmile si server pamatuje předchozí seed.

## Jednorázové kroky modulárního refaktoru z listopadu 2026 (patche 0101–0107)

Historické poznámky k vydáním na bývalém hostingu (migrace a seedy teď běží automaticky s každým
vydáním). API a frontend vydání nasaď spolu; předtím nech frontu doběhnout – e-maily starého vydání
ve frontě nesou názvy tříd, které už neexistují. Pak:

- `php artisan migrate --force` přejmenuje `web_attachments` → `core_attachments`
  a `web_cookie_consents` → `legal_cookie_consents`, přesune oprávnění záložek `view-web`,
  `view-eshop`, `view-project-portal` do modulu jejich aplikace a vytvoří log projektového portálu
  (řádky projektů se tam přesunou z `web_logs`);
- `php artisan db:seed --force` přidá nové klíče oprávnění (`view-project-portal`,
  `project-portal-view-logs`);
- administrace projektového portálu se přesunula na `/admin/project-portal/projects` – odkazy na
  `/admin/web/projects` v dříve poslaných e-mailech už neplatí; log webu je `/admin/web/logs`,
  nastavení core `/admin/core/settings`;
- přihlašovací stránka čte své texty z překladů administrace (sekce `login`); sekce `login`
  překladů webu (`storage/app/public/translations/web/*.json`) se už nepoužívá;
- (0105) obchodní příležitosti a objednávky patří projektovému portálu: `php artisan migrate --force`
  přejmenuje `web_sales_leads` / `web_sales_orders` → `project_portal_sales_leads` /
  `project_portal_sales_orders`, přesune šablonu e-mailu objednávky do `project_portal_settings`,
  přejmenuje oprávnění `web-sales-*` → `project-portal-sales-*` (role si je ponechají) a přesune
  jejich řádky logu a titulky prohlížeče objednávkového formuláře a portálu;
  `php artisan db:seed --force` přidá `project-portal-settings-view` / `-update`. Stránky
  administrace: `/admin/project-portal/sales-leads`, `/admin/project-portal/sales-orders`,
  `/admin/project-portal/settings`. Objednávkový formulář je stránka portálu
  (`/projects/order/<token>`, dříve poslané odkazy `/order_form/<token>` přesměrují); jeho texty
  jsou v překladech portálu, sekce `order_form` překladů webu se už nepoužívá.
- (0106) tabulky a oprávnění projektů nesou prefix portálu: `php artisan migrate --force`
  přejmenuje `web_project*` → `project_portal_project*` (např. `web_projects` →
  `project_portal_projects`) a oprávnění `web-projects-*` → `project-portal-projects-*` (stejná id –
  role a účty si je ponechají); nic k seedování. Databázové přehledy nebo skripty, které čtou staré
  názvy tabulek, musí používat nové.
- (0107) projektový portál dostal přepínač údržby a nástěnku: `php artisan migrate --force` přidá
  `project_portal_settings.is_portal_active` / `portal_maintenance_message` a oprávnění
  `project-portal-set-maintenance-mode` (držitelům `project-portal-settings-update`)
  a `project-portal-view-dashboard` (držitelům `view-project-portal`); `php artisan db:seed --force`
  přidá titulek prohlížeče stránky údržby portálu (`project-portal.maintenance`).

## Poznámky k vydání patchů 0108–0109 (VPS s Dockerem)

- (0108) `GET /api/version` (vydání běžícího kódu, `APP_VERSION` image, jinak `dev`);
  `MAIL_REPLY_TO_ADDRESS` / `MAIL_REPLY_TO_NAME` = Reply-To každého e-mailu bez vlastního (např.
  `info@` při odesílání z `noreply@`); Angular aplikace před svým bundlem načte `/runtime-config.js`
  (klíč Turnstile instalace).
- (0109) klasický hosting (FTP balíček `deploy/build.sh`, `deploy/server/` s `.htaccess`
  a `configure-server.sh`, `HOW_TO_DEPLOY.md`, `production.env.example`, skript fronty pro cron) je
  pryč – vydání jdou jen přes GitHub Actions na VPS. Přenos existujícího webu:
  [docs/deploy/deploy_workflow.md](deploy_workflow.md), kapitola „Přenos stávajícího
  webu“. Lokální `deploy/production.env` smaž, jakmile jsou jeho hodnoty v Bitwardenu /
  `/srv/app/.env`.
- (0114) hesla účtů administrace můžou mít až **64** znaků (dřív 16; OWASP ASVS / NIST) – jedna
  politika v `App\Support\Auth\PasswordPolicy` a `erp/.../password-policy.ts`;
  `deploy/vps/provision.sh <IP> <doména>` připraví novou instalaci jedním během
  ([docs/deploy/setup_hosting.md](setup_hosting.md), „Rychlá cesta“).
- (0116) changelog `api/resources/changelog/changelog.json` (záznam s každou změnou), stránka
  Core → Verze s běžící verzí v menu a upozornění po aktualizaci modulu, ve kterém uživatel je;
  vydání jen přes `./dev.sh release <tag>` (workflow odmítne tag bez poznámek a vytvoří GitHub Release).
- (0117) tabulka `cache_locks` databázové cache (chyběla v baseline schématu): bez ní každá
  plánovaná úloha (withoutOverlapping) selhala ještě před spuštěním – noční retence GDPR,
  bezpečnostní události, úklid přihlášení a souborů. Vytvoří ji migrace při dalším vydání.

## Jednorázové kroky oprav z října 2026 (findings-fixes 1–4)

Spusť jednou při prvním vydání, které je obsahuje (nejdřív zazálohuj databázi):

1. ~~**SQL migrace** (`database/migrations/*.sql`)~~ – **hotovo na serveru**; skripty byly
   odstraněny s kořenovou složkou `database/` 31. 10. 2026. Pozdější změny schématu jsou migrace
   Laravelu, které spouští `php artisan migrate --force` (každé vydání).
2. ~~**Staré přílohy na soukromý disk**~~ – **hotovo na serveru**; jednorázový příkaz
   `attachments:migrate-legacy` byl potom odstraněn.
3. **Vyčisti cache**: `php artisan optimize:clear`, pak `php artisan optimize` (kontejnery to
   dělají při každém startu)
4. **Runtime překlady** – texty veřejného webu / e-shopu žijí na serveru v
   `laravel/storage/app/public/translations/{web,shop}/<lang>.json` a **nejsou** součástí balíčku
   (upravují se v administraci; základní texty repozitáře jsou v `api/resources/translations`,
   vydání v Dockeru je slučuje přes `translations:sync`). Nové klíče přidej do každého jazykového
   souboru tam (administrace → překlady, nebo hodnoty zkopíruj z `cz.json` repozitáře); chybějící
   klíč ukáže prázdný text:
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
     `not_found.{header, text, button}` (stránka 404 e-shopu, 27. 10. 2026)
5. **API + frontend spolu** – findings-fixes-4 změnil formát odpovědí API (jedna obálka
   `{data, meta?}`, viz [Formát odpovědí API](../api/response-format.md)); Laravel API a build Angularu
   stejného vydání nasaď najednou, nikdy jedno bez druhého.
6. **Deploy SSH klíč** – klíč, který byl commitnutý v `docs/scripts/`, je nutné brát jako uniklý:
   vygeneruj nový (`bash docs/scripts/generate-ssh.sh`, zapisuje do `~/.ssh`), nový veřejný klíč
   dej do `~/.ssh/authorized_keys` serveru a **starý tam odeber**.
7. **Kontrola `APP_KEY`** (otevřený nález #67) – `api/.env.example` obsahoval do 31. 10. 2026
   skutečný `APP_KEY`. Ověř, že produkční `laravel/.env` ten klíč **nepoužívá**
   (`git log -p -- api/.env.example` ho ukáže); pokud ano, vygeneruj nový v plánovaném okně
   (`php artisan key:generate --force` – všichni se odhlásí, data šifrovaná starým klíčem už nepůjde
   přečíst).
