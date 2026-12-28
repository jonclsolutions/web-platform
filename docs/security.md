<!--
  @file security.md
  @path docs/security.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Security and GDPR rules of the platform (in Czech): secrets, personal data and retention, consent, production safety, e-mail access policy, step-up confirmation, admin sessions, account permissions, profile photos, media, audit logs and the bot protection of the public forms.
  @dependencies docs/CODE_STANDARDS.md (chapter 8), docs/deploy/security_monitoring.md
-->

# Bezpečnost a GDPR

- **Nikdy necommituj tajemství**: `.env`, hesla, klíče API, soukromé klíče SSH/TLS. Klíče patří do `~/.ssh`.
- **Žádné skutečné osobní údaje v repozitáři**: `api/database/` obsahuje jen schéma, migrace
  a seedery (zástupná data); dumpy databáze (`./dev.sh db-dump` → `temp/`) zůstávají mimo git.
- Nahrané soubory uživatelů (`storage/app/private`) jsou osobní údaje – nikdy se nekopírují do
  buildů ani nesdílí.
- Retenci osobních údajů vynucují plánované úklidové úlohy – v produkci je spouští kontejner
  `scheduler`:
  - `security:purge-events` (bezpečnostní události, lhůta v Bezpečnostních událostech; vzorky
    požadavků po 30 dnech), `imports:purge-stale`;
  - `security:update-ip-database` (04:20, dokud chybí, jinak 6. den v měsíci) – lokální databáze
    DB-IP Lite sítě IP adresy; žádná IP adresa neopustí server
    ([docs/deploy/security_monitoring.md](deploy/security_monitoring.md));
  - `retention:purge` (03:45) – žádosti o práci (výchozí 6 měsíců), poptávky a obchodní
    příležitosti (2 roky), objednávky a projekty (10 let), záznamy souhlasu s cookies (3 roky):
    záznamy nezměněné déle než jejich lhůta se definitivně smažou i s přílohami a soubory, i z koše;
    prošlé relace portálu vždy. Lhůty (nebo „vypnuto“) a okamžitý běh: administrace → Core →
    Nastavení → Retence dat. Objednávky e-shopu se nemažou, jen se z nich odstraní osobní údaje:
    zrušené nezaplacené po 180 dnech, ostatní 10 let od konce roku; zákazník bez takové objednávky po 365 dnech.
- Odkaz na objednávkový formulář příležitosti platí 30 dní (`SalesLead::PUBLIC_TOKEN_TTL_DAYS`);
  každé „vygenerovat odkaz“ v administraci spustí platnost znovu, prošlý odkaz dostane nový token.
- Rozhodnutí o souhlasu s cookies se ukládají na serveru jako doklad souhlasu
  (`legal_cookie_consents`: náhodné id souhlasu, verze, kategorie, čas – žádná IP adresa).
- Produkce vždy běží s vypnutým `APP_DEBUG` a session cookie jen přes HTTPS, ať `.env` říká cokoli
  (`AppServiceProvider::enforceProductionSafety`); `deploy.sh check` takový `.env` odmítne před
  každým vydáním.
- Platba kartou e-shopu: číslo karty zadává zákazník na stránce Stripe, k nám se nedostane. Zprávy Stripe bez platného podpisu
  se odmítnou a stav platby se vždy ptá přímo Stripe. Klíče jsou v databázi šifrované `APP_KEY`, do logů a historie se nezapisují.
- Simulace platby e-shopu je vypnutá, pokud není `SHOP_PAYMENT_SIMULATION=true` (nikdy v produkci),
  a potřebuje `payment_token`, který create-order vrátí kupujícímu.
- Jednorázová hesla projektového portálu se ukazují jen v otevřeném okně administrace – nikdy se
  neukládají v prohlížeči; ztracené heslo jde jen vygenerovat znovu.
- Tlačítko „Nahlásit chybu“ (`core/support`): klíč tlačítka je v databázi šifrovaný `APP_KEY`, znovu se neukáže a k prohlížeči
  se nedostane. Požadavek (jméno, e-mail, otevřená stránka bez parametrů, verze) odejde jen po kliknutí, podepsaný HMAC-SHA256
  a přes HTTPS; adresa mimo web podpory se odmítne. Viz [button.md](apps/helpdesk/button.md).
- `dev/.env`, `dev/logs/`, `dev/pids/` jsou ignorované gitem; před každým commitem zkontroluj `git status`.
- **Politika e-mailového přístupu** (administrace → Správa účtů → E-mailové domény) platí pro každou
  roli včetně sysadmina: účet mimo povolené domény / výjimky se nepřihlásí a jeho otevřené relace
  skončí, jakmile ho politika vyloučí. Editor odmítne změnu, která by zamkla sysadmina, který ji
  dělá. Nouzový přístup, když se nikdo nemůže přihlásit (shell na serveru):
  `php artisan security:email-policy-allow admin@example.com`.
- **Potvrzení hesla u operací sysadmina** (step-up re-autentizace, OWASP ASVS): vytvoření /
  povýšení / ponížení / úprava / smazání / obnova účtu sysadmina, vysypání koše, který ho obsahuje,
  a změna politiky e-mailového přístupu potřebují vlastní heslo (`POST /api/confirm-password`).
  Potvrzení je jednorázové, vázané na uživatele, přihlašovací token a operaci a platí 10 minut;
  5 špatných hesel ho zamkne na 15 minut. Samotná ukradená relace tak nemůže přidat dalšího
  sysadmina ani odebrat ostatní – před známým heslem nechrání (2FA sysadmina zůstává vynucené).
- **Relace přihlášení do administrace** (`AuthController`, `AuthCookies`): přístupový token žije
  60 minut jen v paměti, obnovovací token jen v HttpOnly cookie na účet (`jsw_refresh_{slot}`,
  cesta `/api/refresh`; slot je HMAC id účtu).
  - V jednom prohlížeči může být přihlášeno několik účtů zároveň. Každá karta pracuje s jedním
    účtem (jeho slot v sessionStorage, posílaný jako hlavička `X-Session-Slot` při každé obnově –
    API odmítne slot jiného účtu). Přihlášení, přepnutí nebo odhlášení v jedné kartě nikdy nezmění
    účet jiné karty.
  - Přihlašovací stránka se nikdy nepřeskakuje: vedle formuláře pro jiný účet nabízí účet této karty
    a účty zapamatované v tomto prohlížeči („Pokračovat jako ...“, jedno kliknutí,
    `POST /api/refresh/accounts`). Obnovení stránky zachová účet její karty.
  - Adresa administrace otevřená v kartě bez vlastního účtu (nová karta, vložený odkaz) se otevře se
    zapamatovaným účtem použitým naposledy (nebo jediným); jinak – nic zapamatovaného, nebo několik
    a žádný naposledy – se ukáže přihlašovací stránka. Karta, jejíž účet se odhlásil nebo vypršel,
    vždy ukáže přihlašovací stránku.
  - „Zapamatovat si mě“: účet se nabízí na přihlašovací stránce každé karty a okna, i po restartu
    prohlížeče (trvalá cookie, 7 dní bez aktivity, `REFRESH_TTL_DAYS`).
  - „Zapamatovat si mě“ vypnuto (výchozí): účet si drží jen karta přihlášení (i po jejím obnovení);
    jiným kartám se nikdy nenabízí. Cookie relace prohlížeče (bez `expires`) a 12 hodin bez
    aktivity na serveru (`SESSION_IDLE_HOURS`).
  - vždy nejvýš 30 dní od přihlášení (`SESSION_MAX_DAYS`), pak nové přihlášení s 2FA;
  - odhlášení ukončí ten účet na serveru a smaže jen jeho cookie – jeho ostatní karty otevřou
    přihlašovací stránku, ostatní účty zůstanou přihlášené. Karta, jejíž relace skončila (odhlášení,
    vypršení, vlastní heslo / e-mail změněný v jiné kartě), se nikdy sama nepřihlásí jiným
    zapamatovaným účtem, ani pro adresu administrace – jen NOVÁ karta.
  - Jediná cookie `jsw_refresh` starších verzí funguje dál a při první obnově se přesune do cookie
    svého slotu.
  - Prohlížeče, které obnovují předchozí relaci („Pokračovat tam, kde jste přestali“ v Chrome /
    Brave / Edge, „Obnovit předchozí relaci“ ve Firefoxu, znovu otevřená okna v Safari) nebo běží
    na pozadí, obnoví i cookie relace prohlížeče – tomu žádný web nezabrání; limit nečinnosti na
    serveru takovou relaci stejně ukončí.
- **Účty administrace – kdo smí co** (`UserController`, `CheckPermission`; sysadmin smí vše):

  | Akce | Vlastní účet | Jiný účet |
  |---|---|---|
  | Zobrazit detail | každý (osobní údaje) | `core-administrators-view` |
  | Jméno | `core-administrators-update` (i na stránce osobních údajů) | `core-administrators-update` |
  | Přihlašovací e-mail | `core-administrators-update` + vlastní heslo (step-up; i na stránce osobních údajů) | jen sysadmin |
  | Heslo | každý, se současným heslem | jen sysadmin (s vlastním heslem) |
  | 2FA | každý (pokud ho nevynucuje role / sysadmin) | `core-administrators-update`; vynucení: sysadmin |
  | Role, oprávnění | nikdo | `core-administrators-update`, jen v rámci vlastních oprávnění |
  | Blokovat / odblokovat | nikdo | jen sysadmin (nikdy účet sysadmina) |

  - Účet bez `core-administrators-update` mění jen své 2FA, fotku a heslo; vše ostatní se odmítne
    (403) – stránka osobních údajů mu řekne, ať kontaktuje administrátora.
  - Změněný přihlašovací e-mail nebo heslo ukončí relace (`UserSessions`): vlastní změna ponechá jen
    kartu, ve které vznikla – ostatní prohlížeče / zařízení odhlásí API, ostatní karty stejného
    prohlížeče (sdílí jeho obnovovací cookie) se to dozví kanálem relace
    (`AuthService.endOtherTabs`) a otevřou přihlašovací stránku; změna administrátorem ukončí
    všechny relace účtu – přihlásí se znovu (kódy 2FA jdou na novou adresu). Změněný e-mail se
    oznámí předchozí i nové adrese (`EmailChangedNotification`), změněné heslo účtu
    (`PasswordChangedNotification`). Vlastní nový e-mail se v hlavičce ukáže hned.
  - Přístupové tokeny se jmenují `access-token:{family}` (obnovovací rodina jejich přihlášení) –
    tak API pozná aktuální relaci.
- **Profilové fotky účtů administrace** (`UserAvatarController`, `UserAvatar`): JPG / PNG / WebP
  do 2 MB a 8000 px se na serveru překódují na WebP 256×256 (výřez ze středu) – metadata EXIF / GPS
  a cokoli dalšího v souboru se zahodí. Uložené na soukromém disku (`avatars/`), ukazují se jen přes
  podepsanou URL; mění je účet sám (osobní údaje) nebo s `core-administrators-update`, fotku
  sysadmina jen sysadmin. Smažou se s účtem (trvalé smazání / vysypaný koš); soubor bez účtu odstraní
  `storage:prune-orphans`.
- **Média veřejných stránek** (`CoreMediaController`, `MediaStore`; Texty webu → Média, vizuální
  editor): administrace přijme obrázky do 64 MB / 64 Mpx (např. tapety 8K) a před nahráním je
  v prohlížeči zmenší na největší šířku slotu. API přijme JPG / PNG / WebP do 10 MB, 12000 px na
  stranu a 40 Mpx – ověřené před dekódováním (`MediaImage`, proti volné paměti PHP; u velkého
  obrázku se limit toho požadavku zvedne na 512 MB, `config('media.process_memory_mb')`), animované
  obrázky a SVG se odmítnou, fotky z telefonu se natočí, překódují na WebP bez metadat. Videa MP4 /
  WebM do 100 MB: GPS, zařízení, název a časy nahrávání se přepíšou na místě (`MediaVideo`, bez
  ffmpeg); soubor, který nejde projít, se odmítne. Veřejný disk (`media/`), náhodné názvy; neúspěšné
  uložení smaže své soubory a `storage:prune-orphans` odstraní soubory bez řádku `core_media`.
  Odmítnutí jsou 422 s `error_code` (`MEDIA_*`), který přeloží administrace.
- **Auditní logy nikdy neobsahují tajemství**: `LogsActivity` z `context_data` zahodí každý klíč,
  který pojmenovává tajemství (`App\Support\Audit\Secrets` – hesla, tokeny, API a soukromé klíče; i vnořený).
- **Ochrana veřejných formulářů před boty** (kontakt, objednávkový formulář, žádost o práci,
  rezervace, dotazníky, pokladna a odstoupení od smlouvy) – pro návštěvníky neviditelná, nic se neklikne (`PublicFormGuard`, `CaptchaComponent`):
  - Cloudflare Turnstile v režimu `interaction-only` – kontroluje se na pozadí, widget se ukáže jen
    u podezřelého provozu; server ověří token každého odeslání (při chybě odmítne). Lokální vývoj
    používá testovací klíče Cloudflare, které přijmou jakýkoli token.
  - Pole honeypotu – vyplněné znamená bota: tiše se zahodí (204), nic se neuloží.
  - Limity, nikdy sdílené mezi návštěvníky: 5 / minutu a 50 / den na IP a formulář; 3 / hodinu
    a 10 / den úspěšných odeslání na e-mail příjemce (formuláře na něj posílají potvrzení; dotazník e-mail nemá).
  - Administrace vytváří stejné záznamy přes přihlášené routy – bez captchy, bez limitů formulářů.
  - Bezpečnostní události: `form_captcha_failed`, `form_captcha_service_error`, `form_honeypot`,
    `throttle_exceeded`. Lokální reset limitů: `./dev.sh artisan cache:clear`.
  - Za proxy / CDN nastav `TRUSTED_PROXIES` (viz deploy/production.docker.env.example), jinak každý
    limit na IP (přihlášení, formuláře) sdílí všichni návštěvníci.
  - Cloudflare Turnstile musí být v zásadách ochrany osobních údajů uvedený jako zpracovatel (GDPR).
