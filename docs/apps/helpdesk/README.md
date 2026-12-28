<!--
  @file README.md
  @path docs/apps/helpdesk/README.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Overview (in Czech) of the application Helpdesk: what it does, where its code lives,
    its pages, API, tables, permissions, hooks into the core and tests.
  @dependencies api/app/Apps/Helpdesk, erp/src/app/apps/helpdesk, api/tests/Apps/Helpdesk
-->

# Helpdesk

Hlášení klientů na jednom místě: chyby, dotazy a nápady k jejich projektům. Projekt je web,
administrace, mobilní nebo desktopová aplikace – nemusí mít monitorovaný server (na JS Serverech
nezávisí) a hlásit může i klient s vlastním kódem.

> Jen na centrální instalaci (jonclsolutions.com) – `HELPDESK_ENABLED=true` v `.env`. Jinde
> neexistuje: žádná záložka, API 404, žádná data.

## Zapnutí

- Nový server: `deploy/vps/provision.sh <IP> jonclsolutions.com` zapíše proměnnou sám.
- Běžící centrála: stejný příkaz znovu, nebo ručně `HELPDESK_ENABLED=true` do `/srv/app/.env` –
  **před vydáním**, které Helpdesk přináší. Vydání doplní i oprávnění a názvy stránek.
- Zapnutí až po vydání (na serveru, v `/srv/app`):

  ```bash
  nano .env                                                # HELPDESK_ENABLED=true
  docker compose up -d                                     # změna .env potřebuje nové kontejnery
  docker compose exec app php artisan db:seed --force      # oprávnění a názvy stránek
  ```

  Bez `db:seed` se záložka neukáže ani sysadminovi – vypnutá aplikace základní data nedostává.
  Příkaz jen přidává, co chybí. Tabulky vytvoří migrace vydání i při vypnuté aplikaci.
- Lokálně: `init-workspace.sh` ji zapne v novém `api/.env`. Do existujícího ji doplňte, restartujte
  `./dev.sh` a spusťte `./dev.sh artisan db:seed`.
- ✔ Ověření: sysadmin vidí záložku **Helpdesk**, web má v patičce „Nahlásit chybu“ a `/helpdesk` se otevře.

Na serverech klientů zůstává `false`; tlačítko se tam zapíná klíčem v administraci ([button.md](button.md)).

Kde helpdesk běží, má veřejný web v patičce odkaz „Nahlásit chybu“ (`HelpdeskApp::supportLinks()` →
`web/public/status`), jinde odkaz není.

Vypínač údržby stránka schválně nemá: klient sem hlásí chyby, i když je web v údržbě. Na stránce Aplikace
proto svítí „Zapnuto“ bez tlačítka údržby.

Ukázková data (jen lokálně): `php artisan demo:helpdesk [--days] [--remove]`.

## Kde je kód

| Část | Cesta |
|---|---|
| API | `api/app/Apps/Helpdesk` (manifest `HelpdeskApp.php`, `routes.php`, `config.php`) |
| Frontend | `erp/src/app/apps/helpdesk` (manifest `helpdesk.app.ts`, `admin/`) |
| Testy | `api/tests/Apps/Helpdesk`, specy vedle kódu v `erp/src/app/apps/helpdesk` |
| Manuál administrace | `api/app/Apps/Helpdesk/Resources/knowledge-base` |

## Stránky

Administrace (`/admin/helpdesk/…`): `tickets` (hlášení), `tickets/:id` (detail s odpověďmi),
`projects` (seznam), `projects/:id` (detail), `logs`.

Veřejná stránka `/helpdesk` (tmavý vzhled, čeština a angličtina, bez cookies lišty a měření, mimo
vyhledávače): vstup → formulář hlášení → číslo hlášení (`HD-2026-0001`). Kde aplikace není zapnutá,
API odpoví na `helpdesk/public/status` 404 a adresa je běžná nenalezená stránka
(`helpdeskInstalledGuard`).

## Život hlášení

| Stav | Kdy | Co dostane klient |
|---|---|---|
| Nové | po odeslání | e-mail s číslem a odkazem |
| Řeší se | první odpovědí týmu, ručně, nebo odpovědí klienta | e-mail s každou odpovědí |
| Čeká na klienta | ručně nebo spolu s odpovědí | jen odpověď |
| Vyřešené | ručně nebo spolu s odpovědí | e-mail; jeho odpověď hlášení znovu otevře |

- Dopad volí klient, prioritu tým (klient ji nevidí). Interní poznámku klient nikdy nevidí ani
  nedostane; pod odpovědí vidí jen „Podpora“, ne jméno.
- Kontakt vidí hlášení svých otevřených projektů a své obecné dotazy. Kdo hlásil s kódem, vidí jen své
  hlášení přes odkaz z e-mailu (`#HD-RRRR-NNNN.<HMAC>`; nic se neukládá, po změně `APP_KEY` přestane platit).
- E-maily týmu (nové hlášení, odpověď klienta) jsou volitelné a na začátku vypnuté – každý si je
  zapne obálkou v seznamu hlášení. Text ani jméno klienta v nich nejsou.
- Vyřešené hlášení se smaže se zprávami a přílohami po 730 dnech od vyřešení (Core → Uchovávání dat,
  `helpdesk_tickets`). Nevyřešené se nemaže.

## Vstup na veřejnou stránku

| Vstup | Co smí hlásit | Kdy končí |
|---|---|---|
| Kód podpory + e-mail pro odpověď | projekt kódu, označené jako neověřená osoba | 8 hodin, nový kód, uzavřený projekt |
| Tlačítko „Nahlásit chybu“ v administraci klienta (odkaz platí 5 minut, jednou) | projekt klíče, vidí všechna jeho hlášení | 8 hodin, nový nebo odebraný klíč, uzavřený projekt |
| Odkaz na e-mail kontaktu (platí 15 minut, jednou) | své otevřené projekty nebo obecný dotaz | 8 hodin, odebraný kontakt, uzavřené projekty |

Relace je HttpOnly cookie `jsw_helpdesk_session` jen pro `/api/helpdesk/public`, v databázi je jen
otisk. Žádost o odkaz odpoví vždy stejně – neprozradí, zda adresu známe. Token odkazu je za `#`, takže
ho otevřením stránky nedostane žádný server ani ho nespotřebuje kontrola pošty.

Texty stránky jsou v `api/resources/translations/helpdesk/{cz,en}.json` (v administraci se neupravují).

## Jak se pozná klient

| Způsob | Co to je | Změna |
|---|---|---|
| Číslo projektu | `hdp_…`, k němu patří hlášení | nikdy |
| Kód podpory | `JS-XXXX-XXXX`, klient ho píše ručně (i když mu nejede web) | kdykoli, starý přestane platit |
| Klíč tlačítka | `<číslo projektu>_<64 hex>`, uložený v administraci klienta; ukáže se jednou | kdykoli, výměna a odebrání s heslem |
| E-mail kontaktu | člověk ze seznamu „Kdo smí hlásit“ | v úpravě projektu |

Kód i klíč jsou v databázi šifrované (`APP_KEY`), kód se hledá podle HMAC otisku. Po změně `APP_KEY`
je potřeba vytvořit nové kódy a klíče. V logu, historii ani v seznamu nejsou.

Uzavřený projekt nepřijme nic nového ani odpověď klienta (409 `PROJECT_CLOSED`), jeho historie zůstane. Kontakty
se nemažou samy – po konci spolupráce je z projektu odeberte (GDPR).

## API, data, oprávnění

- API administrace: `helpdesk/projects` (seznam, detail, uložení s kontakty, `code`, `key`, `closed`,
  smazání – projekt s hlášeními smazat nejde, 409 `PROJECT_HAS_TICKETS`), `helpdesk/tickets` (seznam, detail, stav a priorita,
  `messages`, smazání s heslem), `helpdesk/my-mail`, `helpdesk/logs`.
- Veřejné API `helpdesk/public`: `status`, `code`, `link` (obojí s ochranou proti robotům), `open`,
  `session`, `tickets`, `tickets/{číslo}`, `tickets/{číslo}/messages` (nejvýš 5 příloh po 10 MB – obrázky a PDF).
- `helpdesk/button` – podepsaný požadavek tlačítka (HMAC, bez přihlášení), viz [button.md](button.md).
- Tabulky: `helpdesk_projects`, `helpdesk_contacts`, `helpdesk_sessions` (prošlé maže denní úklid),
  `helpdesk_tickets`, `helpdesk_messages`, `helpdesk_recipients`, `helpdesk_logs`. Přílohy jsou neveřejné (`storage/app/private/helpdesk/tickets`).
  IP adresa se k hlášení neukládá.
- Oprávnění: `view-helpdesk` (záložka), `helpdesk-tickets-view`, `helpdesk-tickets-manage`,
  `helpdesk-tickets-delete`, `helpdesk-projects-view`, `helpdesk-projects-manage`,
  `helpdesk-view-logs`.
- Napojení na core (`HelpdeskApp`): auditní log, historie projektu, retence hlášení, logu a prošlých vstupů, profil nahrávání, přílohy, robots.txt, citlivá
  oprávnění.

## Další dokumenty

- [button.md](button.md) – zapnutí tlačítka „Nahlásit chybu“ a návod pro klienta s vlastním systémem.
- [privacy.md](privacy.md) – návrh textu do zásad ochrany osobních údajů a co má zkontrolovat právník.
