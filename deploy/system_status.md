# Stav systému (Core → Stav systému)

Kontroly jedné instalace, vestavěné do každé instalace platformy. Plánovač každých 10 minut
zkontroluje, že instalace na svém serveru funguje, a výsledky drží 7 dní. Sysadmin je vidí na
stránce **Core → Stav systému** a může si nechat posílat e-mail, když kontrola selže.

> **Jen sysadmin, bez výjimek.** Stránka, její API (`/api/core/system-status/*`), oranžová tečka
> u Core, e-maily, stránka manuálu i volba e-mailů jsou jen pro roli `sysadmin`. Žádný klíč
> oprávnění je neotevře (i účet se všemi oprávněními dostane 403). Každé odmítnutí je
> bezpečnostní událost `permission_denied` s `required_permission: sysadmin`.

## 1. Co se kontroluje

| Kontrola (`key`) | V pořádku | Varování | Chyba |
|---|---|---|---|
| Databáze (`database`) | `select 1` odpoví | pomaleji než 200 ms | nedostupná |
| Migrace (`migrations`) | proběhly všechny migrace jádra i aplikací | – | neproběhlá migrace, chybí tabulka migrací |
| Cache (`cache`) | zápis + čtení + smazání náhodného klíče | pomaleji než 100 ms | nedostupná, vrátí jinou hodnotu |
| Fronta úloh (`queue_worker`) | signál mladší než 5 min | 5–15 min | starší než 15 min, nikdy se neohlásil |
| Selhané úlohy (`failed_jobs`) | žádná za 24 h | 1–20 | víc než 20 |
| Plánovač (`scheduler`) | signál mladší než 5 min | 5–15 min | starší než 15 min, nikdy neběžel |
| Místo na disku (`disk_space`) | volno 15 % a víc | méně než 15 % | méně než 5 % |
| Úložiště souborů (`storage`) | zkušební soubor na discích `local` a `public`; zapisovatelné `storage/logs` a `storage/framework/views` | – | cokoli nejde zapsat |
| HTTPS certifikát (`certificate`) | 21 dní a víc | méně než 21 dní, nejde ověřit | méně než 7 dní, vypršel |
| Prostředí (`environment`) | `production`, klíč nastaven, ladění vypnuté | jiné prostředí | ladění zapnuté v produkci, chybí `APP_KEY` |
| Odesílání e-mailů (`mail`) | skutečný mailer, za 24 h žádný neodeslaný e-mail | mailer `log` / `array` v produkci, neodeslaný e-mail za 24 h | – |
| Verze (`version`) | verze vydání (`APP_VERSION`) | `dev` v produkci | – |

Kontrola, která se instalace netýká (fronta `sync` bez workeru, lokální kopie bez HTTPS, mailer,
který mimo produkci neodesílá), je `skip` – šedá, „Netýká se“.

Limity jsou v `api/config/system_status.php` (`thresholds`); stránka je ukazuje pod každou
kontrolou.

**Signály procesů** (`core_system_heartbeats`): worker fronty zapisuje `queue`, kdykoli si říká
o další úlohu (událost `JobPopping` – `queue:work` v produkci i `queue:listen` lokálně, nejvýš
jednou za minutu na proces workeru); plánovač zapisuje `scheduler` každou minutu
(`routes/console.php`). Jsou v databázi – výpadek ani vyčištění cache nikdy nevypadá jako
zastavený worker.

**Nástroj je pro produkci.** Kontroly jsou všude stejné – lokálně se nic nezmírňuje ani
neskrývá, a proto tam některé neprojdou:

| Lokálně | Proč |
|---|---|
| Plánovač – Chyba | lokálně je ve výchozím stavu vypnutý; zapne ho `./dev.sh up --with-scheduler` |
| HTTPS certifikát – Varování / Netýká se | z kontejneru se na lokální adresu nejde připojit (nebo adresa není HTTPS) |
| Prostředí – Varování | `APP_ENV=local` |
| Odesílání e-mailů – Netýká se | mailer `log` |

Prostředí lokálního vývoje ověřují jiné skripty (`./dev.sh`); Stav systému ukazuje skutečné
podmínky produkčního serveru.

## 2. Jak to běží

- `php artisan system:check` – spustí všechny kontroly, uloží běh, pošle e-maily, vypíše řádek za
  každou kontrolu; při chybě skončí kódem 1. Plánovač ho spouští každých 10 minut
  (`system_status.interval_minutes`) na pozadí, bez `withoutOverlapping()` (jeho zámek je v cache,
  a ta je jednou z kontrolovaných služeb).
- Tlačítko **Zkontrolovat teď** (`POST /api/core/system-status/check`) – jednou za minutu pro
  všechny účty (`manual_cooldown_seconds`, čte se z databáze, ne z cache); jinak 429
  `CHECK_TOO_SOON` s `retry_after`. Zapíše se do logu systému (`system_check_run`).
- Každá kontrola běží samostatně: výjimka je výsledek `fail` / `crashed` jen té kontroly. Log
  serveru dostane jen třídu chyby – nikdy Core → Logy (čtou je i účty bez role sysadmin) a nikdy
  text chyby (může obsahovat heslo nebo adresu serveru).
- Běh starší než 7 dní (`retention_days`) smaže další běh.

Na serveru:

```bash
cd /srv/app
docker compose exec app php artisan system:check
```

## 3. Co smí API a soubory obsahovat

Jen stav, krátký kód a pár hodnot každé kontroly: celá a desetinná čísla, ano/ne a krátké
identifikátory jako `mysql`, `redis`, `smtp`, `production`, `2026.12.1`
(`App\Support\SystemStatus\CheckResult::values()` zahodí všechno ostatní – cesty, texty s
mezerami, dlouhé řetězce). Žádná hesla, klíče, adresy interních služeb, cesty k souborům ani texty
chyb – v odpovědích API, v uložených bězích, ve stažených zprávách (TXT / JSON sestaví prohlížeč
z běhu; stažení zapíše server díky `?export=`) ani v e-mailech.
`api/tests/Feature/Core/SystemStatusAccessTest.php` to ověřuje se skutečnými tajemstvími v
konfiguraci.

## 4. E-maily

- Komu: sysadminům, kteří si je zapnuli (Můj účet → Předvolby → „Posílat mi e-mail při chybě
  stavu systému“, `users.notify_system_status`, výchozí vypnuto), mají aktivní účet, nejsou
  blokovaní a dovolí je politika e-mailových domén. Volba se čte a ukládá jen přes
  `GET|PUT /api/core/system-status/notifications` (vlastní účet) – v žádné jiné odpovědi není a
  API účtů ji nastavit neumí.
- Kdy: jen při chybě (`fail`). Jeden e-mail, když kontrola začne selhávat, jeden, když zase
  funguje (`open_alerts` běhu). Kontrola, která pořád přeskakuje, pošle nejvýš jeden e-mail o
  problému za `alert_cooldown_minutes` (60).
- Jak: hned (`Mail::send`), ne přes frontu – varování o zastaveném workeru nesmí čekat právě v
  té frontě. Předmět obsahuje název firmy a doménu instalace.
- Výpadek celé databáze nebo serveru instalace sama neuloží ani neodešle – stránka se pak
  nenačte, nebo (stojí-li plánovač) ukáže „Kontroly neběží“ (nejnovější běh starší než 30
  minut). To pokryje sledování z jiného serveru (kapitola 7).

## 5. Přidání kontroly

1. Třída v `api/app/Support/SystemStatus/Checks/` implementující
   `App\Support\SystemStatus\SystemCheck` (`key()`, `run(): CheckResult`). Nesmí měnit data, musí
   skončit do pár sekund a chyby, které čeká, musí převést na výsledek
   (`CheckResult::fail('unreachable', [...])`), ne je pustit ven.
2. Přidat ji do `checks` v `api/config/system_status.php` (pořadí stránky a e-mailu); limity do
   `thresholds`.
3. Texty: admin i18n `system-status.check_<key>`, `system-status.result_<key>_<code>` (cz + en),
   s limity i `system-status.limit_<key>` + `CHECK_LIMITS` v
   `erp/…/system-status/system-status.models.ts`; anglické texty e-mailu v
   `App\Support\SystemStatus\SystemStatusTexts`.
4. Testy: každý výsledek kontroly v `api/tests/Unit/Core/SystemChecksTest.php`.
5. Stránka manuálu `system-status` (`api/resources/knowledge-base`) a tento soubor.

## 6. Řešení problémů

| Stránka hlásí | Na serveru (`cd /srv/app`) |
|---|---|
| Fronta úloh / plánovač stojí | `docker compose ps`, `docker compose restart queue scheduler`, `docker compose logs --tail 100 queue` |
| Databáze nedostupná | `docker compose ps db`, `docker compose logs --tail 100 db` |
| Neproběhlé migrace | běžně je spouští `./deploy.sh release`; ručně `docker compose exec app php artisan migrate --force` |
| Málo místa na disku | `df -h`, staré zálohy v `backups/`, staré logy |
| Certifikát vyprší | `docker compose logs --tail 100 proxy` (Caddy píše, proč obnova selhala) |
| Certifikát nejde ověřit | server se nedostane na vlastní doménu (DNS, firewall, NAT); zvenku ho ověří `./dev.sh verify` z vašeho počítače |
| Selhané úlohy / e-maily | Core → Logy, `docker compose exec app php artisan queue:failed` |
| Kontroly neběží | kontejner plánovače: `docker compose ps scheduler` |

Po opravě stiskněte **Zkontrolovat teď** (nebo spusťte `system:check`) – potvrdí to i e-mail
„vyřešeno“.

## 7. Další fáze (plán)

- Stav hostitele (zálohy, kontejnery, bezpečnostní aktualizace) z `deploy.sh check --json`
  systemd časovače, připojený do aplikace jen pro čtení.
- Aplikace **JS Servery** (`js-servers`, jen sysadmin) na centrální instalaci: ostatní instalace
  posílají podepsaný souhrn; přidání serveru bude popsané tady.
- Volitelné bezpečné akce a externí ping.
