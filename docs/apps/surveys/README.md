<!--
  @file README.md
  @path docs/apps/surveys/README.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Overview (in Czech) of the application JS Dotazníky (surveys): what it does, where
    its code lives, its pages, API, tables, permissions, hooks into the core, embedding and tests.
  @dependencies api/app/Apps/Surveys, erp/src/app/apps/surveys, api/tests/Apps/Surveys
-->

# JS Dotazníky (surveys)

Dotazníky po vzoru formulářového editoru: oddíly, otázky devíti typů (krátká a dlouhá odpověď,
jedna volba, více voleb, rozbalovací seznam, škála, číslo, datum, e-mail), volba „Jiné…“
s vlastním textem, skoky mezi oddíly podle odpovědi (jen dopředu nebo na konec), datum uzavření.
Odpovědi jsou anonymní (žádná IP, účet ani cookie – jen odpovědi, jazyk a doba vyplňování).
Rozepsané odpovědi drží jen `sessionStorage` okna respondenta (`jsw-survey:<slug|link|preview>:…`,
nezbytné pro vyplňovaný formulář) a po odeslání se smažou.
Zveřejněný dotazník už nejde měnit (odpovědi by ztratily smysl) – lze ho zkopírovat do konceptu.

## Kde je kód

| Část | Cesta |
|---|---|
| API | `api/app/Apps/Surveys` (manifest `SurveysApp.php`, `routes.php`, `config.php`) |
| Frontend | `erp/src/app/apps/surveys` (manifest `surveys.app.ts`, `admin/`, `public/`) |
| Testy | `api/tests/Apps/Surveys` (`php artisan test --testsuite Surveys`), specy vedle kódu |
| Manuál administrace | `api/app/Apps/Surveys/Resources/knowledge-base` |

## Stránky

| Administrace (`/admin/surveys/…`) | Veřejně |
|---|---|
| `surveys` (seznam), `surveys/:id` (editor, náhled „oko“), `surveys/:id/results` (Souhrn + Odpovědi), `texts` (Texty dotazníků), `logs` | `/survey` (otevřené veřejné), `/survey/:slug`, `/survey/link/:token` (tajný odkaz), `/survey/embed/…` (vložení do webu), `/survey/preview` (náhled editoru přes postMessage), `/survey/maintenance`, `/survey/privacy-policy` – s jazykem v adrese |

## API, data, oprávnění

- API: `surveys/…` (administrace, `auth:sanctum` + oprávnění), `surveys/public/…` (limity
  požadavků, údržba `surveys.active`, odpověď přes `public-form` + `PublicFormGuard` – honeypot
  a captcha; e-mail se neposílá).
- Tabulky `surveys`, `survey_sections`, `survey_questions`, `survey_options`, `survey_responses`,
  `survey_answers`, `surveys_settings`, `surveys_logs`.
- Stav: koncept → zveřejněný → uzavřený (i po datu uzavření); znovu otevřít jde. Formulář otevřený
  před datem uzavření API ještě přijme 30 minut po něm (`Survey::CLOSING_GRACE_MINUTES`,
  `acceptsResponses()`); ručně uzavřený nepřijme nic.
- Číslo a datum mohou mít rozsah (`range_min` / `range_max`, chyba odpovědi `out_of_range`).
- Kopie dostane další volné číslo názvu („(2)“, „(3)“ – číslo kopie se nahradí). Otevřený dotazník
  s odpověďmi nejde smazat (`409 SURVEY_OPEN_WITH_RESPONSES`, hromadné smazání ho přeskočí).
- Výsledky: klik na pruh = filtr `question` + `option` (souhrn, tabulka, CSV); texty seskupené
  s počtem; CSV `split=1` = volby zaškrtávací otázky ve sloupcích 1/0.
- Texty po jazycích: export textů jednoho jazyka do JSON (`surveys/{id}/texts?lang=cz`), přeložit,
  import do jiného jazyka (jen koncept; neznámé id celý import odmítne).
- Oprávnění: `view-surveys` (záložka), `surveys-manage`, `surveys-results-view`,
  `surveys-results-delete`, `surveys-settings-view` / `-update`, `surveys-set-maintenance-mode`,
  `surveys-view-logs`.
- Napojení na core (`SurveysApp`): údržba, retence odpovědí (`survey_responses`, výchozí 365 dní),
  chybějící texty v jazyce, smazání jazyka, sitemap (otevřené veřejné) a `robotsDisallowed()`
  (tajné odkazy, vkládání), vložení do webu (`embeds()` – `surveys.survey.{id}`).
- Adresy `link`, `embed`, `preview`, `maintenance`, `privacy-policy` jsou vyhrazené (dotazník je nedostane).
- Tajný odkaz otevřený v záložce si `SurveysPublicService` pamatuje jen v paměti stránky (nikam se neukládá): seznam
  `/survey` pak první ukáže jeho dotazník (`linkedSurvey()`), po odeslání, uzavření nebo obnovení stránky zmizí.
- Texty veřejných stránek: modul překladů `surveys` (`api/resources/translations/surveys`).
- Ukázková data: `php artisan demo:surveys [--days] [--remove]`.
- Bez upozornění administrátorům, bez limitu odpovědí a bez omezení na IP / prohlížeč (zadání).

## Bezpečnost a GDPR

- Odeslání: honeypot, captcha (Cloudflare Turnstile, ověřená na serveru, „fail closed“), limity
  požadavků (`throttle:public-form`, zobrazení 60/min). Odpovědi bez IP, účtu i cookie.
  Počet odpovědí od jednoho člověka omezený není (zadání).
- Tajný odkaz: 48 znaků (`Str::random`), nový odkaz starý zneplatní. Neindexuje se (robots,
  noindex). Do bezpečnostního logu jde jen jako `[token]` (`CoreSecurityEvent::maskTokens`).
  Do Google Analytics se nedostane: s načteným gtag.js se odkaz otevře jako nový dokument
  (`surveyLinkPrivacyGuard`). Vložení dotazníku jen s odkazem odkaz zveřejní.
- Rozepsané odpovědi drží `sessionStorage` záložky, e-mail nikdy. Po odeslání se smažou.
- Vkládání jen do vlastního webu (`frame-ancestors 'self'`). Náhled a výška rámu jen přes
  `postMessage` se stejným původem.
- CSV: BOM, buňky začínající `= + - @` (a tab, CR) s apostrofem. Export se zapisuje do logu.
- Žádost subjektu údajů: hledání ve Výsledcích → Odpovědi najde text v odpovědích (třeba e-mail).
  Odtud se odpovědi smažou.
- Zásady ochrany osobních údajů musí popsat dotazníky, Turnstile a dobu uchování (KB, seznam).

## Další dokumenty

- [docs/api/public-translations.md](../../api/public-translations.md) – texty veřejných stránek
- [docs/security.md](../../security.md) – bezpečnost a GDPR platformy
