<!--
  @file system_status.md
  @path docs/deploy/system_status.md
  @project JS web-platform
  @author JS
  @created 2026
  @description System status of one installation (in Czech): the checks every 10 minutes, e-mails, adding a
    check and troubleshooting.
  @dependencies api/config/system_status.php, api/app/Support/SystemStatus, api/routes/console.php
-->

# Stav systému (Core → Stav systému)

Kontroly jedné instalace, vestavěné do každé instalace platformy. Plánovač každých 10 minut
zkontroluje, že instalace na svém serveru funguje, a výsledky drží 7 dní. Sysadmin je vidí na
stránce **Core → Stav systému** a může si nechat posílat e-mail, když kontrola selže.

> **Jen sysadmin, bez výjimek.** Stránka, její API (`/api/core/system-status/*`), oranžová tečka
> u Core, e-maily, stránka manuálu, volba e-mailů i jejich stopy v Core → Logy (řádky modulu
> `CoreSystemStatus` a stažení zpráv – `CoreLogController::scope()`) jsou jen pro roli
> `sysadmin` – stejně tak jeho záznamy v Core → Verze (changelog `"audience": "sysadmin"`).
> Žádný klíč oprávnění je neotevře (i účet se všemi oprávněními dostane 403, v logu
> je nevidí a detail takového řádku je 404). Každé odmítnutí stránky / API je bezpečnostní
> událost `permission_denied` s `required_permission: sysadmin`.

## 1. Co se kontroluje

| Kontrola (`key`) | V pořádku | Varování | Chyba |
|---|---|---|---|
| Databáze (`database`) | `select 1` odpoví | pomaleji než 200 ms | nedostupná |
| Migrace (`migrations`) | proběhly všechny migrace jádra i aplikací | – | neproběhlá migrace, chybí tabulka migrací |
| Cache (`cache`) | zápis + čtení + smazání náhodného klíče | pomaleji než 100 ms | nedostupná, vrátí jinou hodnotu |
| Fronta úloh (`queue_worker`) | signál mladší než 5 min | 5–15 min | starší než 15 min, nikdy se neohlásil |
| Selhané úlohy (`failed_jobs`) | žádná za 24 h | 1–20 | víc než 20 |
| Okamžité aktualizace (`realtime`) | server realtime odpovídá uvnitř sítě a přijímá podpis API, žádný ztracený signál za hodinu | neodpovídá (stránky jedou na pollingu), odmítá podpis API (laravel/reverb starší než 1.8.1 nebo jiný `APP_KEY`), obsazeno ≥ 80 % spojení, ztracené signály | – (vypnuto `REALTIME_ENABLED=false` = netýká se) |
| Plánovač (`scheduler`) | signál mladší než 5 min | 5–15 min | starší než 15 min, nikdy neběžel |
| Místo na disku (`disk_space`) | volno 15 % a víc | méně než 15 % | méně než 5 % |
| Úložiště souborů (`storage`) | zkušební soubor na discích `local` a `public`; zapisovatelné `storage/logs` a `storage/framework/views` | – | cokoli nejde zapsat |
| Zálohy (`backups`) | nejnovější úplná záloha (s `SHA256SUMS`) mladší než 26 h; kopie mimo server čerstvá, nenastavená nebo zatím žádná | kopie mimo server (`BACKUP_REMOTE`) selhala nebo je starší než 26 h | žádná záloha, nejnovější starší než 26 h |
| Kontejnery (`containers`) | všechny služby `running` | služba se spouští (`starting`), Docker neodpověděl | služba neběží (`exited`, `restarting`…), `unhealthy` |
| Aktualizace systému (`system_updates`) | žádná bezpečnostní aktualizace, nebo čekají nejvýš 7 dní | čekají déle než 7 dní, server potřebuje restart, nejde zjistit | – |
| Stav serveru (`host_status`) | `status/host.json` zapsaný před méně než 30 min | chybí (i lokálně), nejde přečíst, starší než 30 min | – |
| HTTPS certifikát (`certificate`) | 21 dní a víc | méně než 21 dní, nejde ověřit, adresa bez HTTPS | méně než 7 dní, vypršel |
| Prostředí (`environment`) | `production`, klíč nastaven, ladění vypnuté | jiné prostředí | ladění zapnuté v produkci, chybí `APP_KEY` |
| Odesílání e-mailů (`mail`) | skutečný mailer, upozornění doručena, za 24 h žádný neodeslaný e-mail | mailer `log` / `array` (všude), nedoručená upozornění Stavu systému, neodeslaný e-mail za 24 h | – |
| Verze (`version`) | verze vydání (`APP_VERSION`) | `dev` (všude) | – |
| Hlášení na centrálu (`report`) | poslední hlášení doručené před méně než 30 min | nastavení neplatné, nic zatím nedoručeno, poslední doručené starší než 30 min | – |

Kontrola, která se instalace netýká (fronta `sync` / `null` bez workeru, hlášení na centrálu bez
nastavení `STATUS_REPORT_*`, zálohy / kontejnery / aktualizace bez `host.json`), je `skip` – šedá, „Netýká se“. Nic jiného se podle prostředí nemění: co by v produkci bylo varování, je varováním i
lokálně.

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
| HTTPS certifikát – Varování | adresa není HTTPS, nebo se na ni z kontejneru nejde připojit |
| Prostředí – Varování | `APP_ENV=local` |
| Odesílání e-mailů – Varování | jen s mailerem `log`; `./dev.sh` posílá do Mailpitu, takže je v pořádku |
| Verze – Varování | `dev` (lokální kopie není sestavená jako vydání) |
| Stav serveru – Varování | `host.json` píše jen `deploy.sh` na serveru; zálohy, kontejnery a aktualizace jsou proto „Netýká se“ |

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
- Dva běhy najednou (tlačítko a plánovač, plánovač a worker) kontrolují souběžně, ale výsledek
  ukládají a e-maily posílají jeden po druhém (zámek `system-status:run` v cache) – druhý
  navazuje na stav upozornění prvního, takže se žádný e-mail neztratí. Když zámek nejde (cache
  stojí, druhý běh čeká déle než 60 s), běh se uloží i tak – spíš e-mail dvakrát než vůbec.
- **Záloha plánovače:** kontroly i e-maily spouští plánovač, sám by svůj výpadek nenahlásil. Proto
  worker fronty se svým signálem (nejvýš jednou za minutu) ověří, že nejnovější běh není starší než
  30 minut (`stale_after_minutes`); když je, spustí kontroly sám (`trigger` = `watchdog`, na
  stránce „záložně (plánovač stojí)“) – kontrola plánovače selže a e-mail odejde. **Bez falešného
  poplachu po výpadku serveru:** po restartu může worker naběhnout dřív než plánovač a oba
  signály jsou staré; worker si proto stáří běhů nejdřív jen poznamená (klíč v cache) a kontroly
  spustí, až jsou běhy staré i o 5 minut později (`GRACE_SECONDS`) – plánovač mezitím naběhl a
  jeho kontrola projde. Zastavený plánovač se tak nahlásí nejpozději za 35 minut. Najednou jen
  jeden worker (zámek v cache; když cache nejde, běží i tak, bez lhůty). Výpadek workeru hlásí
  naopak plánovač. Stojí-li oba, instalace nenahlásí nic (kapitola 7).
- **Hodiny historie:** mřížka i `GET /runs?hour=` pracují s hodinami v UTC a databáze drží také
  UTC (issue #86, `config/app.php` `timezone` = `UTC`) – hodina se nepřevádí a podzimní změna času
  už žádné hodiny neslévá. Prohlížeč ukáže hodiny ve svém pásmu.

Na serveru:

```bash
cd /srv/app
docker compose exec app php artisan system:check
```

### Hlášení na centrálu (JS Servery)

Je-li v `.env` vyplněné `STATUS_REPORT_URL`, `STATUS_REPORT_ID` a `STATUS_REPORT_KEY` (všechny tři
dá centrála jonclsolutions.com při přidání serveru – ukáže je jen jednou, postup:
`docs/deploy/js_servers.md`), pošle instalace po
každém běhu (plánovač, tlačítko, záloha workerem) souhrn na centrálu
(`App\Support\SystemStatus\StatusReporter`):

- `POST STATUS_REPORT_URL`, JSON formátu 1: verze a prostředí instalace, stav, spouštěč, čas a
  délka běhu a jeho kontroly – jen stav, kód a bezpečné hodnoty (`CheckResult::values()`), žádná
  adresa, cesta, e-mail ani tajemství;
- hlavičky `X-Report-Id`, `X-Report-Timestamp` (unixové sekundy), `X-Report-Nonce` (náhodných 32
  hex znaků – každé hlášení jen jednou) a `X-Report-Signature: sha256=<HMAC-SHA256 klíčem přes
  "<timestamp>\n<nonce>\n<tělo>">`;
- jen HTTPS s ověřeným certifikátem (obyčejné HTTP jen na `localhost`, 127.0.0.1, ::1 nebo název
  kontejneru bez tečky – lokální vývoj), bez přesměrování, nejvýš `STATUS_REPORT_TIMEOUT` (5) s;
- neplatné nastavení nepošle nic; nedoručené hlášení jde jen do logu serveru (HTTP stav nebo třída
  chyby) a běh nikdy nezastaví – další běh pošle čerstvé.

Kontrola `report` ukazuje, kdy bylo naposledy doručeno; po odeslání hlášení se vyhodnotí znovu,
takže uložený běh říká, jestli jeho vlastní hlášení prošlo. Do hlášení samotného se neposílá
(ukazovala by jen předchozí doručení – na centrále je důkazem to, že hlášení přišlo). Vypnutí:
prázdné `STATUS_REPORT_URL`. Připojení serveru: `deploy.sh report-to` (`docs/deploy/js_servers.md`).

### Stav hostitele (zálohy, kontejnery, aktualizace)

Kontejnery API hostitele nevidí (žádný Docker socket, žádné SSH). Stav serveru jim proto zapisuje
`deploy.sh host-status` – cron uživatele `deploy` každých 10 minut (`deploy.sh install-cron`,
spouští ho každé vydání) – do `/srv/app/status/host.json`; `compose.prod.yaml` soubor připojí jen
pro čtení jako `/var/www/host-status/host.json` (`system_status.host_status_file`). Formát 1, časy v
unixových sekundách, `null` = nezjištěno:

```json
{"format":1,"written_at":1764676800,"release":"2026.12.2",
 "backups":{"latest_at":1764643200,"count":8,"remote":"ok","remote_at":1764643500},
 "containers":[{"service":"app","state":"running","health":"healthy"}],
 "updates":{"security":0,"security_since":null,"reboot_required":false,"reboot_since":null}}
```

Bez tajemství, cest a osobních údajů. `App\Support\SystemStatus\HostStatus` vezme jen soubor
formátu 1 a zkontroluje typ každé hodnoty – poškozený soubor je výsledek `invalid`, nikdy výjimka.
Při vydání, návratu a záloze se zápis vynechá (kontejnery můžou stát schválně), další běh zapíše.
Limity: `backup_fail_hours` (26), `updates_warn_days` (7), `host_status_warn_minutes` (30).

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
  funguje. Kontrola, která pořád přeskakuje, otevře problém nejvýš jednou za
  `alert_cooldown_minutes` (60).
- Jak: hned (`Mail::send`), ne přes frontu – varování o zastaveném workeru nesmí čekat právě v
  té frontě. Předmět obsahuje název firmy a doménu instalace.
- **Žádný e-mail se neztratí.** Každý běh ukládá stav upozornění (`open_alerts`): u každého
  otevřeného problému účty, kterým byl e-mail o něm **doručen**, u vyřešeného účty, kterým e-mail
  „vyřešeno“ ještě doručit zbývá, a počet nedoručených (`undelivered`). Každý běh pak pošle, co
  chybí:
  - nedoručený e-mail se neoznačí jako odeslaný – zkusí se znovu při dalším běhu (10 min), dokud
    neprojde nebo účet nepřestane být příjemcem; počet čekajících hlásí kontrola `mail`
    (`alerts_undelivered`, varování) – po odeslání běhu se kontrola `mail` vyhodnotí znovu, takže
    uložený běh ukazuje stav po jeho e-mailech, ne o běh zpožděně,
  - sysadmin, který si e-maily zapne během chyby, dostane e-mail o ní při dalším běhu (a později
    „vyřešeno“); kdo si je během chyby vypne, „vyřešeno“ už nedostane,
  - kontrola, která znovu selže dřív, než se doručilo „vyřešeno“, se podrží – účet ji zná jako
    problém, nic se neposílá, „vyřešeno“ odejde, až zase funguje,
  - nový běh začíná se stavem předchozího – ani pád odesílání stav neztratí (spíš e-mail dvakrát
    než vůbec).
- Poštovní server dostane nejvýš `MAIL_TIMEOUT` sekund (výchozí 15, `config/mail.php`). Když
  neodpovídá (chyba přenosu), běh přestane odesílat a ostatní e-maily počkají na další běh – ruční
  kontrola tak nikdy nevisí kvůli každému příjemci zvlášť. Každé selhání jde do logu serveru (jen
  třída chyby).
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
| Zálohy – žádná / stará | `./deploy.sh status`, `tail -n 50 logs/backup.log`; ruční záloha `./deploy.sh backup manual` |
| Zálohy – kopie mimo server | `tail -n 50 logs/backup.log` (`rsync` / `BACKUP_REMOTE`) |
| Kontejnery – služba stojí | `docker compose ps -a`, `docker compose logs --tail 100 <služba>`, `docker compose up -d` |
| Aktualizace systému | jako root: `systemctl status unattended-upgrades`, `apt list --upgradable`; restart v klidné chvíli `reboot` |
| Stav serveru chybí / je starý | `./deploy.sh install-cron`, `./deploy.sh check`, `systemctl status cron` |

Po opravě stiskněte **Zkontrolovat teď** (nebo spusťte `system:check`) – potvrdí to i e-mail
„vyřešeno“.

## 7. Další fáze (plán)

- ✅ Stav hostitele (zálohy, kontejnery, bezpečnostní aktualizace) z `deploy.sh host-status`
  (cron uživatele `deploy`), připojený do aplikace jen pro čtení – kapitola 2.
- ✅ Aplikace **JS Servery** (`js-servers`, jen sysadmin) na centrální instalaci: ostatní instalace
  posílají podepsaný souhrn, centrála ukazuje přehled a posílá e-maily – zapnutí, přidání serveru
  a řešení potíží: `docs/deploy/js_servers.md`.
- Volitelné bezpečné akce a externí ping (hlídá i výpadek samotné centrály).
