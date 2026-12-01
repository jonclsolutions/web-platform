# JS Servery (centrála – servery klientů)

Přehled serverů klientů na jednom místě. Každá instalace platformy po každém běhu **Stavu
systému** (každých 10 minut, `deploy/system_status.md`) pošle podepsané hlášení na centrálu
**jonclsolutions.com**; centrála ukáže stav všech serverů, jejich historii 7 dní a pošle e-mail,
když server začne mít problém.

> **Jen sysadmin, jen centrála.** Aplikace `js-servers` je zapnutá jen tam, kde je v `.env`
> `JS_SERVERS_ENABLED=true` (jen jonclsolutions.com). Jinde neexistuje: žádná záložka, API 404,
> nic nepřijímá, nic neplánuje. Na centrále ji vidí jen role `sysadmin` – záložka, API, nápověda,
> e-maily, logy i záznamy v Core → Verze (`"audience": "sysadmin"`); žádný klíč oprávnění ji
> neotevře. **Centrála se na servery klientů nikdy nepřipojuje a nic na nich nespouští** – jen
> přijímá hlášení.

Obsah:

1. [Zapnutí na centrále](#1-zapnutí-na-centrále)
2. [Přidání serveru klienta](#2-přidání-serveru-klienta)
3. [Nový klíč, zablokování, smazání](#3-nový-klíč-zablokování-smazání)
4. [Stavy a e-maily](#4-stavy-a-e-maily)
5. [Protokol hlášení](#5-protokol-hlášení)
6. [Bezpečnost a GDPR](#6-bezpečnost-a-gdpr)
7. [Řešení potíží](#7-řešení-potíží)
8. [Vývoj lokálně](#8-vývoj-lokálně)

---

## 1. Zapnutí na centrále

**Automaticky:** `deploy/vps/provision.sh <IP> jonclsolutions.com` zapíše `JS_SERVERS_ENABLED=true`
(doména = `--central`, výchozí jonclsolutions.com) – do nového `.env` i do ponechaného; každý
jiný server dostane `false` ze šablony. Projeví se dalším vydáním.

Ručně (jen jednou, jen na jonclsolutions.com):

```bash
ssh deploy@jonclsolutions.com
cd /srv/app
export TERM=xterm-256color   # terminál kitty a jiné, které server nezná
nano .env                    # JS_SERVERS_ENABLED=true
docker compose up -d         # změna .env potřebuje restart kontejnerů
```

- Tabulky aplikace (`js_servers_*`) vytvoří migrace na **každé** instalaci (prázdné) – zapnutí
  žádnou migraci nepotřebuje.
- Plánovač pak spouští `js-servers:alerts` (e-maily, každých 5 minut) a `js-servers:prune`
  (hlášení starší než 7 dní, každou hodinu).
- ✔ Ověření: sysadmin vidí záložku **JS Servery** (Servery, Nastavení, Logy);
  `docker compose exec app php artisan js-servers:alerts` vypíše `Undelivered e-mails: 0`.

**Centrála hlídá i sama sebe:** přidej ji jako běžný server (krok 2 – doména
`jonclsolutions.com`) a tři řádky vlož do jejího vlastního `.env`. Její úplný výpadek z ní samotné
vidět není (nemá kdo poslat e-mail) – to pokryje externí kontrola dostupnosti (plán, fáze 4).

**E-maily:** každý sysadmin si je zapne sám v **JS Servery → Nastavení** (výchozí vypnuto).
E-maily Stavu systému samotné centrály se zapínají zvlášť (Můj účet → Předvolby).

## 2. Přidání serveru klienta

| Krok | Kde | Co |
|---|---|---|
| 1 | centrála, JS Servery → Servery | **Přidat server**: název klienta a doména instalace (jen `firma.cz` – bez `https://`, portu a cesty) |
| 2 | okno „Klíč serveru“ | tři řádky `STATUS_REPORT_URL`, `STATUS_REPORT_ID`, `STATUS_REPORT_KEY` – **ukážou se jen teď**, zkopíruj je |
| 3 | server klienta | vlož je do `/srv/app/.env` (staré `STATUS_REPORT_*` nahraď) |
| 4 | server klienta | `docker compose up -d` |
| 5 | centrála | do 10 minut přijde první hlášení – stav „Zatím nehlásí“ se změní |

Na serveru klienta – nejjednodušeji (zapíše řádky do `.env`, klíč nevypíše, restartuje API a
pošle první hlášení):

```bash
ssh -t deploy@firma.cz /srv/app/deploy.sh report-to   # vlož tři řádky, Enter, Ctrl+D
# nebo rovnou ze schránky (klíč se nikde nezobrazí):
kitten clipboard --get-clipboard | ssh deploy@firma.cz /srv/app/deploy.sh report-to   # kitty
wl-paste | ssh deploy@firma.cz /srv/app/deploy.sh report-to                            # Wayland
```

Hodnoty se vezmou bez ohledu na to, čím je terminál při vložení oddělí (konce řádků, `\r`,
`ESC E` terminálu kitty).

Nový server to udělá rovnou `deploy/vps/provision.sh` (krok 8 – přidáš server tady a tři řádky
vložíš do skriptu, skrytě). Ručně:

```bash
ssh deploy@firma.cz
cd /srv/app
nano .env          # vložit tři řádky STATUS_REPORT_* (v nano Ctrl+Shift+V)
docker compose up -d
docker compose exec app php artisan system:check   # pošle hlášení hned, nemusíš čekat 10 minut
```

✔ Ověření: na serveru klienta Core → Stav systému → kontrola **Hlášení na centrálu** je
v pořádku; na centrále má server stav podle svých kontrol.

> Klíč nikdy neposílej e-mailem ani chatem a nikam ho neukládej mimo `/srv/app/.env` serveru
> klienta (a jeho zálohu v Bitwardenu, stejně jako zbytek `.env`). Ztracený klíč se znovu ukázat
> nedá – vytvoř **Nový klíč** (kapitola 3).

## 3. Nový klíč, zablokování, smazání

V detailu serveru, menu **⋯**:

| Akce | Co se stane | Potvrzení |
|---|---|---|
| Stáhnout zprávu | zobrazené hlášení jako TXT nebo JSON (stažení se zapíše do JS Servery → Logy) | – |
| Upravit | název, doména | – |
| Nový klíč | starý klíč hned přestane platit; nový se ukáže jednou – vlož ho do `.env` klienta a restartuj kontejnery | heslo |
| Zablokovat | hlášení serveru se odmítají (401); jeho otevřené problémy se uzavřou e-mailem „vyřešeno – zablokován“ | dotaz |
| Odblokovat | hlášení se zase přijímají | dotaz |
| Smazat | server i jeho historie se smažou, další hlášení se odmítnou; otevřené problémy se uzavřou e-mailem „vyřešeno – odebrán“ | heslo |

Každá akce se zapíše do JS Servery → Logy (nikdy klíč).

**Kdy dát nový klíč:** únik `.env` klienta, odchod člověka, který ho znal, podezření z logu
(odmítnutá hlášení s ID serveru z cizí adresy – kapitola 7).

**Ukončení spolupráce s klientem:** na jeho serveru vyprázdni `STATUS_REPORT_URL` (nebo smaž tři
řádky) a restartuj kontejnery; na centrále server smaž.

## 4. Stavy a e-maily

| Stav | Kdy | E-mail |
|---|---|---|
| Chyba | poslední hlášení má chybu | ano – jeden za každou novou chybu |
| Neozval se | poslední hlášení je starší než 30 minut | ano |
| Varování | poslední hlášení má varování | ne (jen tečka) |
| Zatím nehlásí | server je přidaný, nic nepřišlo | ne (jen tečka) |
| V pořádku | poslední hlášení bez problému | – |
| Zablokován | hlášení se odmítají | – |

Oranžová tečka u Serverů a u záložky = počet serverů ve stavu Chyba, Neozval se, Varování nebo
Zatím nehlásí.

E-maily (`App\Apps\JsServers\Support\ServerAlerts`, `js-servers:alerts` každých 5 minut) mají
stejná pravidla doručení jako e-maily Stavu systému:

- jeden e-mail o problému a jeden „vyřešeno“; jeden e-mail vyjmenuje všechny servery, kterých
  se týká;
- nedoručený e-mail se neoznačí jako odeslaný – zkusí se znovu při dalším vyhodnocení, dokud
  neodejde; když poštovní server neodpovídá, vyhodnocení přestane odesílat a zkusí to za 5 minut;
- stejný problém se znovu otevře nejvýš jednou za `alert_cooldown_minutes` (60) – e-mail počká,
  nezahodí se;
- **po výpadku centrály žádný falešný poplach:** hlášení serverů se během výpadku ztratila, takže
  by všechny vypadaly, že mlčí. „Neozval se“ se proto ohlásí až po 30 minutách nepřetržitého
  vyhodnocování (pauza delší než 15 minut = výpadek);
- stav upozornění každého serveru je v `js_servers_alerts` (komu byl e-mail doručen, komu
  „vyřešeno“ zbývá); řádek smazaného serveru zůstane jen do doručení „vyřešeno“.

JS Servery → Nastavení ukazuje, kolik sysadminů e-maily dostává, kolik jich čeká na odeslání a
kdy proběhlo poslední vyhodnocení – starší než 15 minut = červené varování (stojí plánovač
centrály).

## 5. Protokol hlášení

Odesílá jádro každé instalace (`App\Support\SystemStatus\StatusReporter`, podrobně
`deploy/system_status.md`), přijímá aplikace na centrále (`ReportController`, `ReportReceiver`).

```
POST https://jonclsolutions.com/api/js-servers/report
Content-Type: application/json
X-Report-Id: srv_<24 hex>
X-Report-Timestamp: <unixové sekundy>
X-Report-Nonce: <32 hex>
X-Report-Signature: sha256=<HMAC-SHA256(klíč, "<timestamp>\n<nonce>\n<tělo>")>

{"format":1,"report_id":"srv_…","sent_at":"…","installation":{"version":"2026.12.1","environment":"production"},
 "run":{"id":42,"status":"warn","trigger":"schedule","created_at":"…","duration_ms":380,
        "checks":[{"key":"disk_space","status":"warn","code":"low","values":{"free_percent":11.3}}]}}
```

Centrála kontroluje v tomto pořadí:

| # | Kontrola | Odpověď |
|---|---|---|
| 1 | tělo nejvýš 64 KB (i ohlášené v `Content-Length` – odmítne se dřív, než se čte) | 413 |
| 2 | hlavičky ve správném tvaru | 401 |
| 3 | časová značka ±5 minut od hodin centrály | 401 |
| 4 | známé ID, server není zablokovaný | 401 |
| 5 | podpis klíčem serveru (porovnání v konstantním čase; i u neznámého ID se počítá) | 401 |
| 6 | tělo formátu 1: stejné ID, známé stavy, nejvýš 50 kontrol, jen bezpečné hodnoty | 422 |
| 7 | nonce poprvé (unikátní index v databázi – funguje i bez cache) | 409 |
| – | přijato | 202 |
| – | víc než 60 požadavků za minutu z jedné adresy / víc než 20 **přijatých** hlášení za minutu od jednoho serveru | 429 |

Odpovědi 2–5 jsou stejné (nikdo nezjistí, která ID existují) a nenesou důvod – ten je jen
v logu serveru centrály. Podvržená hlášení s cizím ID se do limitu serveru nepočítají, takže jím
server „umlčet“ nejde.

## 6. Bezpečnost a GDPR

- Každý server má vlastní klíč (32 náhodných bajtů). Centrála ho drží šifrovaně (`APP_KEY`),
  ukáže ho jen jednou a nikdy ho nezapíše do logu ani do odpovědi API.
- HTTPS s ověřeným certifikátem, bez přesměrování, timeout 5 s; časová značka, nonce a podpis
  brání podvržení i zopakování hlášení.
- Kompromitace centrály neohrozí servery klientů: klíč umí jen podepsat hlášení, centrála nemá
  k serverům žádný přístup.
- Obsah hlášení je jen technický (stav, kódy a čísla kontrol, verze, prostředí) – žádné osobní
  údaje, e-maily, IP návštěvníků, cesty ani obsah `.env`. Hlášení se drží 7 dní.
- E-maily dostávají jen sysadmini, kteří si je zapnou (`js_servers_recipients`, smaže se s
  účtem). E-maily obsahují jen název a doménu serveru a názvy a výsledky kontrol.
- Odmítnutá hlášení (adresa odesílatele, ID, důvod) jdou jen do logu serveru centrály – ne do
  bezpečnostního monitoringu ani Core → Logy, které můžou číst i jiné účty.

## 7. Řešení potíží

Log serveru centrály (odmítnutá hlášení, nedoručené e-maily):

```bash
ssh deploy@jonclsolutions.com
cd /srv/app
docker compose exec app sh -c 'grep "JS Servery" storage/logs/laravel-$(date +%F).log | tail -n 50'
```

| Vidíš | Příčina / co udělat |
|---|---|
| Server pořád „Zatím nehlásí“ | Na serveru klienta: jsou v `.env` všechny tři `STATUS_REPORT_*`? Restartoval jsi kontejnery? Core → Stav systému → kontrola **Hlášení na centrálu** řekne proč (HTTP stav). Spusť `php artisan system:check` |
| V logu centrály `report refused (signature)` | Klíč v `.env` klienta neodpovídá – vytvoř Nový klíč a vlož ho znovu |
| `report refused (unknown id)` | Server byl smazaný nebo má v `.env` cizí ID. Z neznámé adresy = někdo zkouší; nic nedělej, odmítá se |
| `report refused (blocked)` | Server je zablokovaný – odblokuj ho, nebo u klienta vyprázdni `STATUS_REPORT_URL` |
| `report refused (time)` | Hodiny serveru klienta (nebo centrály) se rozcházejí o víc než 5 minut – `timedatectl` (NTP musí být zapnuté) |
| `report refused (replay)` | Stejné hlášení přišlo dvakrát (síť ho zopakovala) – neškodí. Opakuje-li se z cizí adresy, vytvoř Nový klíč |
| `report refused (body)` | Klient má jinou verzi formátu – aktualizuj ho (`./deploy.sh release`) |
| `report refused (too large)` | Neobvyklé – zkontroluj verzi klienta |
| Server „Neozval se“ | Na serveru klienta `./deploy.sh status`, `docker compose ps` (běží `scheduler`?), dostupnost centrály ze serveru: `curl -sI https://jonclsolutions.com` (na serveru, mimo kontejner) |
| Všechny servery „Neozval se“ najednou | Spíš problém centrály (příjem, síť, DNS, certifikát) – Core → Stav systému na centrále. E-mail o tom nepřijde, dokud vyhodnocení neběží 30 minut bez pauzy |
| Nastavení: „E-maily se teď nevyhodnocují“ | Stojí plánovač centrály: `docker compose ps scheduler`, `docker compose restart scheduler` |
| Nastavení: „Čeká na odeslání“ | Poštovní server nebere poštu – Core → Stav systému → Odesílání e-mailů, log `JS Servery e-mails were not sent` |
| E-maily nechodí vůbec | Máš je zapnuté (JS Servery → Nastavení)? Účet aktivní, neblokovaný, doména povolená politikou e-mailů? |

Po opravě na serveru klienta: `docker compose exec app php artisan system:check` – hlášení
odejde hned a do 5 minut přijde e-mail „vyřešeno“.

## 8. Vývoj lokálně

`./init-workspace.sh` zapne JS Servery v nově vytvořeném `api/.env` jen v repozitáři centrály
(`jonclsolutions/web-platform`); v repozitáři klienta (fork) je nechá vypnuté – stejně jako na
jeho serveru. Existující `api/.env` nemění. Pro odeslání hlášení na lokální centrálu:

```bash
# api/.env
JS_SERVERS_ENABLED=true
STATUS_REPORT_URL=http://localhost:8000/api/js-servers/report   # HTTP jen pro localhost
STATUS_REPORT_ID=…                                              # z okna „Klíč serveru“
STATUS_REPORT_KEY=…
```

1. `php artisan migrate`, přihlas se jako sysadmin, JS Servery → Přidat server (`localhost.test`
   nebo jakákoli doména), tři řádky do `api/.env`, restart `php artisan serve`.
2. `php artisan system:check` pošle hlášení; `php artisan js-servers:alerts` vyhodnotí e-maily
   (lokálně `MAIL_MAILER=log` – e-mail je v `storage/logs`).
3. Testy: `php artisan test --testsuite=JsServers` (phpunit má `JS_SERVERS_ENABLED=true`),
   admin `npx ng test --include='src/app/apps/js-servers/**/*.spec.ts'`.
