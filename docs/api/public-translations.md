<!--
  @file public-translations.md
  @path docs/api/public-translations.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Developer guide (in Czech) to the texts of the public website, the e-shop and the
  public reservation pages: the base texts of the repository (api/resources/translations, the
  seed) and the runtime texts of an installation, the primary language, how a release brings new
  texts to a client without overwriting the client's own edits (translations:sync), the orange
  "missing texts" number of the admin and what that means for adding, changing, renaming and
  removing keys.
  @dependencies api/resources/translations/*.json, SyncTranslationsCommand, TranslationSeedMerger,
  MissingTranslations
-->

# Texty veřejných stránek (web, e-shop, rezervace, dotazníky)

Texty, které návštěvníci vidí na veřejných stránkách aplikací (tlačítka, nadpisy, hlášky pokladny …),
nejsou zkompilované do frontendu. Jsou to JSON soubory načítané za běhu, které klient upravuje
v administraci (**Web → Texty webu**, **E-shop → Texty e-shopu**, **JS Rezervace → Texty rezervací**,
**JS Dotazníky → Texty dotazníků**).

```
api/resources/translations/
├── languages.json      centrální jazyky (kód, název, vlajka) + které z nich každý modul nabízí / má zapnuté
├── web/                texty veřejného webu – cz.json (primární), en.json (kompletní), de, fr, pl
├── shop/               texty e-shopu – cz.json (primární) a en.json (kompletní; e-shop nabízí jen
│                       češtinu, angličtinu si klient přidá a zapne)
├── surveys/            texty veřejných dotazníků – cz.json a en.json
└── booking/            texty veřejných stránek rezervací – cz.json a en.json
                        (nový modul nabízí češtinu a angličtinu – obě se dodávají kompletní)
```

Texty administrace (`erp/src/assets/i18n/admin`, `erp/src/app/apps/*/admin/i18n`) jsou jiná věc:
jsou součástí buildu frontendu a mění se jen s releasem.

## Základní texty a runtime texty

| | Základní texty (seed) | Runtime texty |
|---|---|---|
| Kde | `api/resources/translations`, v gitu, součást kódu | `api/storage/app/public/translations` každé instalace (lokálně nebo volume serveru) – **ne v gitu** |
| Kdo upravuje | ty, ručně v repozitáři (commit / patch) | editor administrace instalace (lokálně ty, na serveru klient) |
| Role | **výchozí texty** každé instalace a každého releasu | texty, které vidí návštěvníci |

`php artisan translations:sync` přenese seed do runtime textů:

- **server:** na začátku každého releasu ho spustí kontejner `app`
  (`deploy/docker/api-entrypoint.sh`); image má seed jako kód (jen pro čtení).
- **lokálně:** spouští ho `init-workspace.sh` a každé `./dev.sh up` před migracemi – nový klíč
  z patche se lokálně objeví při dalším startu, tvoje lokální úpravy zůstanou.

Texty, které změníš v **lokální administraci**, jsou runtime data: nejsou v `git diff` a nikdy
se nestřetnou s patchem. Text určený pro všechny instalace patří do `api/resources/translations`.

## Primární jazyk

Každý modul má jeden **primární jazyk: češtinu (`cz`)**. Je vestavěný (v administraci nejde
smazat), jeho soubor je ten v `api/resources/translations` a je referencí pro každý další jazyk:

- editor ukazuje klíče `cz.json` pro každý jazyk; klíč, který v jiném jazyce chybí nebo je
  prázdný, je oranžově označený jako chybějící (počítadlo „Chybí“);
- angličtina (`en.json`) se dodává kompletní u každého modulu; hlídá to `TranslationSyncTest`;
- jazyky, které v repozitáři nejsou (např. `sk.json`), vytváří klient v administraci a existují
  jen na serveru.

## Co udělá release (translations:sync)

`api/app/Console/Commands/SyncTranslationsCommand.php`, pravidla slučování v
`api/app/Support/I18n/TranslationSeedMerger.php`.

**Jazyky z repozitáře (`cz.json`, `en.json`, …)** – třícestné sloučení textů serveru, nového seedu a seedu, který
použil předchozí release (uložený na serveru v `storage/app/private/translation-seed/`, nikdy
veřejný):

| Klíč | Výsledek na serveru |
|---|---|
| nový v releasu | přidaný s tvým výchozím textem |
| změněný v releasu, klientem nikdy neupravený | aktualizovaný na tvůj nový text |
| upravený klientem v administraci | **text klienta zůstane** (i když ho později změníš) |
| odebraný v releasu, klientem nikdy neupravený | odebraný |
| odebraný v releasu, upravený klientem | zůstane |

„Upravený klientem“ = hodnota na serveru se liší od seedu předchozího releasu. Text klienta
shodný s výchozím se počítá jako neupravený a sleduje další releasy.

**Jazyky klienta, které v repozitáři nejsou (`sk.json`, …)**

- jejich překlady se nikdy nemění;
- klíče, které primární jazyk už nemá, se odeberou (aplikace je nepoužívá);
- **nové klíče se nepřidávají** – editor je už ukazuje jako chybějící (oranžově), protože
  porovnává s češtinou; veřejná stránka ukazuje svou náhradu / „Cannot load text“, dokud je
  klient nevyplní. Prázdná hodnota by byla horší: stránka by ukázala prázdné tlačítko.

**Ostatní soubory** (`languages.json`) se kopírují jen tehdy, když je server nemá (nová
instalace); jazyky patří klientovi.

**První synchronizace na serveru** (ještě bez uloženého seedu – instalace z doby před tímto
mechanismem): jen se přidají chybějící klíče, nic se neaktualizuje ani neodebere (úpravu nejde
odlišit od starého textu). Od dalšího releasu platí všechna pravidla výše.

Soubor na serveru, který není platný JSON, se nechá, jak je (varování v logu); poškozený soubor
seedu shodí příkaz, ale kontejner přesto nastartuje s texty, které má.

## Chybějící texty v administraci (oranžové číslo)

Po releasu si klient musí všimnout, co přeložit. Menu administrace ukazuje **oranžové číslo**
u **Texty webu** / **Texty e-shopu** (a v přepínači modulů) – počet textů chybějících
v **aktivních** jazycích modulu podle stejného pravidla jako počítadlo „Chybí“ v editoru: každý
klíč `cz.json` potřebuje neprázdnou hodnotu v každém aktivním jazyce (počítá se i prázdná hodnota
samotné češtiny). Neaktivní jazyky se nepočítají (návštěvníci se na ně přepnout nemůžou).

- Počítá `api/app/Support/I18n/MissingTranslations.php`, vrací ho `WebNotificationSource` /
  `ShopNotificationSource` jako druh *attention* (`NotificationContext::attention()`) – jen
  administrátorům, kteří smí texty upravovat (`web-edit-website-update`, `shop-edit-eshop-update`).
- Na rozdíl od červených čísel nepřečtených záznamů je to aktuální stav: otevření stránky ho
  nevynuluje, klesne, když se texty vyplní. Když vzroste (release), vyskočí upozornění; červené
  číslo nepřečtených má ve společném odznaku přednost (modul, sekce menu).
- Frontend: `AdminNotificationsService` (druhy `attention`, `NavBadge`), odznaky v `admin-layout`
  (`.nav-badge--attention`, `.unread-dot--attention`).

## Práce s klíči

- **Přidat text:** přidej klíč do `cz.json` a `en.json` modulu v `api/resources/translations`
  (ručně – lokální editor zapisuje do runtime textů, ne sem), v šabloně ho použij s náhradou
  (`t?.checkout?.alerts?.email_limit ?? …`), commitni. Release ho přidá na každý server; klienti
  ho uvidí jako chybějící ve svých vlastních jazycích (oranžové číslo v menu).
- **Změnit výchozí text:** změň ho v `cz.json`. Klienti, kteří ho nikdy neupravili, dostanou nový
  text; vlastní znění klienta zůstane.
- **Přejmenovat klíč** = odebrat starý + přidat nový. Nový klíč dostane tvůj výchozí text; úprava
  starého klíče klientem se **nepřenese** (pokud byl upravený, zůstane jako nepoužívaný klíč).
  Nepřejmenovávej klíče, které klienti nejspíš upravili, nebo jim to řekni.
- **Odebrat klíč:** smaž ho z `cz.json` (a ze šablon). Zmizí z každého serveru, pokud ho klient
  neupravil, a z dalších jazyků klienta.
- `cz.json` drž jako JSON objekt skupin a řetězců (seznamy jsou povolené a porovnávají se celé).
  Bez potřeby nepřesouvej text do skupiny stejného názvu ani naopak – vyhraje struktura releasu
  a text klienta na tom místě se zahodí.
- **Nahrání JSON v administraci** („Nahrát JSON“) musí mít přesně klíče `cz.json` na serveru
  (API `save_translations` s `upload: true`, `TranslationController::uploadMismatch()`) – soubor
  s chybějícími / navíc klíči se odmítne i se seznamy, nic se nezapíše; v jiném jazyce se prázdné
  texty vynechají (= chybějící). „Stáhnout JSON“ dá kompletní soubor k překladu.

## Nedělej

- **Nenahrávej JSON soubor do administrace klienta** („Nahrát JSON“), abys dodal nové texty –
  nahradí celý jazyk včetně úprav klienta. Release to udělá bezpečně.
- Do `api/resources/translations` nedávej nic jiného než texty: každý `*.json` této složky se
  dodává na všechny servery a je veřejný (`/storage/translations/...`). Soubory, které nejsou
  JSON, se nesynchronizují.

## Kontrola

- Na serveru po releasu:
  `cd /srv/app && docker compose logs app | grep translations`
  (např. `translations shop/cz.json: 3 added, 0 updated, 0 removed, 1 kept as edited in the admin`,
  nebo `translations: up to date`).
- Náhled beze změn:
  `cd /srv/app && docker compose exec app php artisan translations:sync --dry-run`
- Testy: `api/tests/Unit/Core/TranslationSyncTest.php` (pravidla slučování, první synchronizace,
  jazyky klienta, poškozené soubory, texty repozitáře se čistě sloučí). Checkout bez runtime textů
  (CI, nový klon) dostane `api/resources/translations` zkopírované přes `tests/TestCase.php`.
- Provozní manuál: [docs/deploy/deploy_workflow.md](../deploy/deploy_workflow.md), kapitola 11
  (Texty veřejných stránek).
