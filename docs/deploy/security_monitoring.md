<!--
  @file security_monitoring.md
  @path docs/deploy/security_monitoring.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Security monitoring (in Czech): which attempts are recorded (sign-ins, forms, limits, server
    probing), the IP network database, request samples and GDPR.
  @dependencies api/app/Services/Security, api/routes/seo.php, docs/scripts/attack_security_monitoring.sh
-->

# Bezpečnostní monitoring – kdo co zkouší (Core → Bezpečnostní monitoring)

Monitoring zapisuje podezřelou aktivitu: neúspěšná přihlášení, roboty na formulářích, limity a
také **průzkum serveru** – automatické boty i člověka, který server zkoumá ručně (issue #84). Tenhle
dokument popisuje provozní stránku průzkumu: co se zapisuje, odkud se bere síť IP adresy, ukázky
požadavků, e-maily a GDPR. Ovládání stránky popisuje manuál (Nápověda → Bezpečnostní monitoring,
kapitoly 10 a 11).

1. [Co se zapisuje](#1-co-se-zapisuje)
2. [Zkoušené požadavky a metadata](#2-zkoušené-požadavky-a-metadata)
3. [Síť IP adresy (DB-IP Lite)](#3-síť-ip-adresy-db-ip-lite)
4. [Ukázka požadavku](#4-ukázka-požadavku)
5. [E-maily](#5-e-maily)
6. [GDPR a bezpečnost](#6-gdpr-a-bezpečnost)
7. [Řešení potíží](#7-řešení-potíží)

## 1. Co se zapisuje

| Typ (`event_type`) | Kdy | Kde v kódu |
|---|---|---|
| `scan_probe` | neznámá adresa `/api/…` nebo adresa typická pro jiné systémy (`*.php`, `/wp-*`, `/.env`, `/.git`, `/phpmyadmin`, `/cgi-bin` …) | fallback `routes/api.php`, probe fallback `routes/seo.php`, matcher `@probe` v `deploy/docker/Caddyfile` |
| `method_not_allowed` | existující adresa API s nepovolenou metodou | `bootstrap/app.php` |
| `tool_signature` | User-Agent známého nástroje (sqlmap, nikto, nuclei, ffuf, wpscan, Burp …) | `RequestInspector` |
| `injection_attempt` | vzor útoku v adrese, query, hlavičkách (User-Agent, Referer, X-Forwarded-*, Origin) nebo těle: SQL / NoSQL injection, XSS, šablony, příkazy, path traversal, JNDI, XXE, stream wrappery, prototype pollution, out-of-band domény | `RequestInspector` |
| `malformed_request` | nečitelné JSON, typ těla, který API nebere (XML, serializované objekty …), neplatné UTF-8 v adrese, tělo přes limit | `RequestInspector`, `bootstrap/app.php` |
| `resource_enumeration` | jedna IP (a účet) dostane za 5 min 10 a víc odpovědí 404 „záznam neexistuje“ / 403 „nepatří vám“ | `bootstrap/app.php` → `RequestInspector::countMiss()` |

- `RequestInspector` běží jako middleware `DetectProbing` na začátku skupiny `api` – jen zapisuje,
  nikdy požadavek neodmítne ani nezmění.
- Tělo požadavku přihlášeného admina (platný token) se na vzory **nekontroluje**: admin upravuje
  stránky, texty a šablony, kde je kód běžný obsah. Adresa, query a hlavičky ano.
- Klíče, které můžou nést heslo nebo token (`password`, `token`, `secret`, `captcha`, `code` …),
  se nekontrolují vůbec.
- Události se slučují po IP a 5 minutách (`CoreSecurityEvent::record()`), útok tisíců požadavků
  tedy vytvoří jen pár řádků. Typy průzkumu se slučují přes všechny adresy jedné IP.

**Caddy (`@probe`).** Adresy návnad se posílají do Laravelu ještě před pravidlem skrytých souborů
(`/.env`, `/.git` …) a před přesměrováním starých adres. Laravel je zapíše a odpoví prostým 404 –
nic z toho na serveru neexistuje. Limit `throttle:30,1,scan-probe` chrání, aby se z toho nestal zdroj zátěže.

Hlídá se to automaticky:
- **CI** (`.github/workflows/ci.yml`, job `caddyfile`): `caddy validate` v tom samém obrazu Caddy
  jako proxy – rozbitá konfigurace neprojde už v pull requestu.
- **Smoke test vydání** (`deploy.sh`): `/wp-login.php` přes interní dveře `127.0.0.1:8080` musí
  vrátit 404 s tělem „Not Found.“ z Laravelu – jinak se vydání vrátí na předchozí verzi.
  Požadavek z interních dveří se do monitoringu nezapisuje (zvenku nedostupné).

## 2. Zkoušené požadavky a metadata

- `core_security_event_hits`: každý **různý** požadavek události (metoda, cesta, **názvy**
  parametrů query, co se našlo – `note`) s počtem opakování. Nejvýš 50 na událost, další se jen
  počítají do `occurrences`. Maže se s událostí.
- `core_security_events.request_meta`: metadata prvního požadavku – `Host`, `Referer` bez query,
  typ a délka těla, jazyk prohlížeče, protokol, názvy parametrů. Žádné hodnoty, žádné cookies.

## 3. Síť IP adresy (DB-IP Lite)

Poskytovatel (ASN), země a odhad „datacentrum / cloud“ pocházejí z bezplatných databází
**DB-IP Lite** (ASN + country, formát MMDB, licence **CC BY 4.0**). Hledá se **lokálně** – žádná IP
adresa neopouští server.

| Co | Jak |
|---|---|
| Stažení | `php artisan security:update-ip-database` (plánovač: každou noc ve 04:20, dokud databáze chybí, jinak 6. den v měsíci) |
| Kam | `storage/app/ip-database/dbip-asn-lite.mmdb`, `dbip-country-lite.mmdb` (svazek `storage`) |
| Výměna | stáhne se vedle staré, ověří se a teprve pak ji atomicky nahradí – poškozené stažení nechá starou |
| Vypnutí | `IP_DATABASE_ENABLED=false` v `/srv/app/.env` → nestahuje se, síť se neukazuje |
| Uvedení zdroje | odkaz „IP Geolocation by DB-IP“ (https://db-ip.com) je všude, kde se síť ukazuje – podmínka licence, neodstraňovat |

**Po prvním nasazení** stáhni databázi hned (jinak až v noci):

```bash
ssh deploy@firma.cz
cd /srv/app && docker compose exec app php artisan security:update-ip-database
```

„Datacentrum / cloud“ je odhad podle názvu poskytovatele (Amazon, Google, Hetzner, OVH, „hosting“,
„cloud“, „server“ …) – vodítko, ne verdikt. Stejně tak odhad **bot / člověk** u aktéra.

## 4. Ukázka požadavku

U typů `scan_probe`, `method_not_allowed`, `path_traversal_attempt`, `injection_attempt` a
`malformed_request` se uloží ukázka **prvního** požadavku okna (`payload_sample`): metoda, adresa
i s hodnotami query a nejvýš 2 KB těla; k tomu SHA-256 celé query + těla (`payload_hash`) a velikost
těla (`payload_size`).

| Pravidlo | Proč |
|---|---|
| Hodnoty klíčů `pass`, `pwd`, `secret`, `token`, `auth`, `key`, `card`, `iban`, `cvv`, `otp`, `code`, `signature`, `captcha`, `session`, `cookie` → `[hidden]` (JSON, formulář i XML / text) | minimalizace údajů |
| Nikdy u přihlášení, hesel, aktivace, přihlášení do portálu (`login`, `refresh`, `forgot-password`, `reset-password`, `confirm-password`, `account-activation` …) | boti zkoušejí uniklá skutečná hesla |
| Nikdy u veřejného formuláře (middleware `public.form` – kontakt, poptávky, objednávky, pokladna) | údaje skutečných lidí |
| Nikdy u požadavku s tokenem nebo cookie | přihlášený člověk (admin, klient, návštěvník) |
| Soubory multipart se nečtou – jen názvy polí | – |
| Řídicí znaky odstraněny, zobrazení jen jako prostý text (`<pre>`, Angular) | obsah píše útočník |
| Čte jen sysadmin: `GET /api/core/security_events/{id}/payload` (middleware `sysadmin`), v detailu tlačítko **Zobrazit ukázku požadavku** | citlivé |
| Každé zobrazení = záznam `security_event_payload_viewed` v Core → Logy | dohledatelnost |
| Maže se po `SECURITY_PAYLOAD_RETENTION_DAYS` (výchozí **30**) dnech od prvního požadavku – noční `security:purge-events` i ruční „Vyčistit staré záznamy“; potvrzený / uzavřený útok si ji nechá jako důkaz | omezení uložení |

## 5. E-maily

| E-mail | Kdy | Volba (Můj účet → Předvolby) |
|---|---|---|
| Kritická bezpečnostní událost | `critical` (brute-force, ukradená relace, path traversal …) – nejvýš 1 za typ a hodinu | `notify_security_alerts` |
| **Opakovaný pokus o vložení útočného kódu** | jedna IP zkusí `injection_attempt` alespoň **3×** v jednom 5minutovém okně – nejvýš 1 za IP a hodinu | `notify_security_probing` |

Obě volby jsou **vlastní volba účtu** (nikdo jiný je nezapne), ve výchozím stavu **vypnuté** a
nabízí se jen účtům, které vidí monitoring (sysadmin, `core-security-view`). E-mail nedostane
zablokovaný, neaktivovaný účet ani e-mail mimo povolené domény (`SecurityAlerts::recipients()`).

## 6. GDPR a bezpečnost

- Právní základ: oprávněný zájem – zabezpečení sítě a informací (čl. 6 odst. 1 písm. f, recitál 49
  GDPR), v nutném rozsahu (čl. 5 odst. 1 písm. c).
- IP adresy, User-Agenty a ukázky jsou osobní údaje: události se mažou po retenci z Přehledu
  (7–365 dní), ukázky po 30 dnech, zkoušené požadavky s událostí.
- Do **zásad ochrany osobních údajů** (Právní dokumenty) patří věta o bezpečnostních záznamech,
  např.: *„Pro ochranu webu zaznamenáváme podezřelé požadavky (IP adresa, prohlížeč, adresa
  požadavku, u zjevných útoků i ukázka požadavku bez hesel). Záznamy mažeme nejpozději po 90 dnech,
  ukázky po 30 dnech; déle jen jako důkaz potvrzeného útoku. Síť IP adresy určujeme z databáze
  uložené na našem serveru – adresy nikomu nepředáváme.“*
- Na stránku monitoringu potřebuje účet `core-security-view`; ukázky jen sysadmin.

## 7. Řešení potíží

| Vidíš | Co s tím |
|---|---|
| U IP adres není síť, v Přehledu „Databáze sítí zatím není stažená“ | spusť `security:update-ip-database` (kapitola 3); v logu aplikace je důvod selhání |
| `security:update-ip-database` končí chybou | server nemá přístup na `download.db-ip.com`, nebo edice měsíce ještě nevyšla (zkusí se i minulý měsíc); stará databáze zůstává |
| Moc událostí `injection_attempt` od běžných návštěvníků | detail → zkoušené požadavky ukážou pole a vzor; jde-li o planý poplach (kód vložený do zprávy), označ ho tak |
| Ukázka chybí | požadavek měl token / cookie, šlo o přihlášení nebo veřejný formulář, nebo už uplynulo 30 dní – záměr (kapitola 4) |
| `/.env` vrací 404 bez záznamu | proxy běží se starým Caddyfile – vydej aktuální verzi (smoke test vydání to hlídá) |
