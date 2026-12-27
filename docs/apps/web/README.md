<!--
  @file README.md
  @path docs/apps/web/README.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Overview (in Czech) of the application Web: what it does, where its code lives, its
    pages, API, tables, permissions, hooks into the core, tests and further documents.
  @dependencies api/app/Apps/Web, erp/src/app/apps/web, api/tests/Apps/Web
-->

# Web

Veřejný web firmy a jeho správa: úvod, služby, reference, o nás, kontakt, FAQ, kariéra a veřejná
znalostní báze; poptávky z kontaktního formuláře, žádosti o práci, texty a obsah webu, média
a vložené prvky ostatních aplikací. Web obsluhuje kořen domény (`servesSiteRoot()`).

## Kde je kód

| Část | Cesta |
|---|---|
| API | `api/app/Apps/Web` (manifest `WebApp.php`, `routes.php`) |
| Frontend | `erp/src/app/apps/web` (manifest `web.app.ts`, `admin/`, `public/`) |
| Testy | `api/tests/Apps/Web`, specy vedle kódu v `erp/src/app/apps/web` |
| Manuál administrace | `api/app/Apps/Web/Resources/knowledge-base` |
| Obsah veřejné znalostní báze – co je součástí systému (texty 5 jazyků) | `api/app/Apps/Web/Resources/kb-content` |
| Přepis výchozích českých textů v databázi (12/2026, staré → nové znění) | `api/app/Apps/Web/Resources/text-updates` |

## Stránky

| Administrace (`/admin/web/…`) | Veřejně |
|---|---|
| `dashboard`, `welcome-page`, `user-request` (poptávky), `job-applications` (žádosti o práci), `edit-website` (texty, FAQ, pozice, reference, média, vložené prvky) + `edit-website/editor` (vizuální editor), `logs` | `/home`, `/services`, `/references`, `/about-us`, `/contact`, `/faq`, `/jobs`, `/jobs/:id`, `/knowledge-base`, `/maintenance`, `/404` (vše s jazykem v adrese, `/cs/…`) |

Navigace veřejného webu: hlavička Domů · Služby · O nás · Kontakt, vedle ní Projekty · FAQ;
mobilní menu navíc Znalostní báze, patička navíc Kariéra a Znalostní báze. Web neodkazuje na
jiné aplikace – e-shop běží dál na `/shop`, jen na něj hlavička ani patička nevedou.

## API, data, oprávnění

- API: `web/…` (administrace); veřejně `web/public/status` (údržba), `public/web/…` (FAQ,
  pozice, reference, znalostní báze) a formuláře `POST raw_request_commissions` (poptávka)
  a `POST job_applications` (žádost o práci) – limit `public-form` + `PublicFormGuard`.
- Tabulky `web_*`: nastavení webu, log, žádosti o práci, poptávky, FAQ, pozice, reference,
  veřejná znalostní báze.
- Oprávnění: `view-web` (záložka), `web-view-dashboard`, `web-view-web-logs`,
  `web-set-maintenance-mode`, `web-user-requests-*`, `web-job-applications-*`,
  `web-edit-website-view` / `-update`, `web-welcome-page-view`.
- Napojení na core (`WebApp`): údržba (`availability()`), retence, kalendář, upozornění, historie
  záznamů, uploady, texty po jazycích (`translationPermission()`, `languageDeleted()`,
  `contentMissing()`), média (`mediaSlots()`), stránky pro vložené prvky (`embedPages()`), sitemap.
- **Snímek administrace na homepage** (`home.hero`) se ukládá **bezztrátově** (`'lossless' => true`:
  WebP lossless na serveru, PNG při zmenšení v prohlížeči) v šířkách 800 / 1600 / 2720 px (2720 =
  rámeček 1360 px na 2× displeji). Ztrátové WebP rozmazávalo drobný text snímků; fotky zůstávají
  ztrátové (mnohem menší soubory). Nahrávej snímek aspoň 2720 px široký.
- **O nás – čísla** (`/about-us`, varianta B 2026-12): viditelný nadpis `about_us.stats.heading`,
  velká obrysová čísla (Poppins, `-webkit-text-stroke`, bez gradientu) na středu pod krátkou akcentovou linkou,
  popisek pod nimi, tři sloupce i na telefonu; u spodního okraje tenké SVG vlny přes celou šířku
  (dekorace `aria-hidden`, cesty počítá `AboutUsComponent.waves()`). Bez pásu s pozadím.
- **Reference** (`/references`, 2026-12): detail projektu v pořadí popis → **výsledek** (hned pod
  popisem, akcentová linka) → klíčové funkce s obrázkem → jeden blok „Naše role“ a technologie jako
  štítky (hodnoty vrstev stacku rozdělené čárkou, každá jednou, bez názvů vrstev). Oblast a rozsah se
  už nezobrazují (opakují název a popis); klient a rok jsou v řádku seznamu, na telefonu nahoře v
  detailu. Zrušené texty `projects.label_facts|category|scope|duration|client`.
- **FAQ** (`/faq`, 2026-12): jeden sloupec 720 px uprostřed (bez levého panelu s kontakty – ty jsou
  ve footeru), pod hrdinou štítky kategorií, pod otázkami jen blok „Nenašli jste odpověď?“
  (`faq.sidebar_title`) s hlavním tlačítkem na Kontakt (`faq.sidebar_cta`). Podtitulek `faq.hero_sub`
  kontakt neopakuje; texty `sidebar_text` a `section_label` zrušené.
- **Kontaktní formulář** (`/contact`, varianta A z 2026-12): celý formulář je jedna karta s nadpisem
  (`contact.card_title`), téma se vybírá štítky (radio, názvy témat `contact.options.*`), popisky jsou uvnitř polí, nahrávání příloh se otevře odkazem
  „Přidat přílohu“ (`contact.attachment_add`; uploader zůstává v DOM, soubory se neztratí). Poděkování po odeslání je ve stejné kartě. Vzhled podle `design.md` (panel
  `--surface`, okraj, radius 16 px, bez stínu a záře; štítky a tlačítko jako `.home-cta-btn`). Než
  `translations:sync` doplní nové texty, nadpis a odkaz použijí `contact.form_title` / `labels.attachment`.
- **Ukázkové video na homepage** (`home.demo_video`): při přehrávání má vpravo nahoře tlačítko
  „Zvětšit“ (na hover, na dotykových zařízeních stále) – video se otevře v lightboxu na 80 % šířky
  obrazovky (telefony 96 %, nikdy vyšší než obrazovka), vpravo nahoře křížek, zavírá i Esc a klik
  vedle videa. Stejný `<video>` se přesune do lightboxu a zpět, takže hraje dál; stránka se mezitím
  neposouvá. Texty `sys_features.demo_video_expand` / `demo_video_close` (5 jazyků).
- **Veřejná znalostní báze – co je součástí systému** (`WebKbSystemContent`, 2026-12):
  vlastní administrace, mobil / jazyky / napojení, přístup, záznam změn, ochrana před útoky, GDPR,
  server, dohled a zálohy, aktualizace, předání a podpora – 10 bloků se 4 až 6 podbloky, bez obrázků
  (obrázky nahrazených bloků se smažou). Co zajišťuje placený Monitoring a údržba, píše úvod bloku.
  Toto znění nahraje migrace `2026_12_27_000003_web_kb_what_the_system_includes` **i do upravené
  znalostní báze** (rozhodnutí majitele, zapíše se do logu webu);
  `2026_12_27_000004_web_kb_texts_for_customers` ho obnoví jen v neupravené. Texty jsou pro zákazníky:
  piš, co z funkce mají, ne jak je udělaná (žádné názvy technologií, časy úloh ani počty kontrol). Starší migrace
  `2026_12_08_000001_web_kb_platform_content` ho nahraje jen do znalostní báze, kterou nikdo neupravil v administraci (žádný řádek uložený po vytvoření,
  žádný obrázek); upravenou nechá a vypíše, jak ji nahradit:
  `docker compose exec app php artisan web:kb-platform-content` (zeptá se, `--force` bez otázky;
  zapíše se do logu webu). Texty se uloží jen v jazycích webu. Když se změní provoz (např. čas
  uchování záloh, cena Monitoringu), uprav `content.json` i texty na webu.
- Obrázky referencí a bloků znalostní báze: soubor nad limit API (5 MB) nabídne administrace zmenšit v prohlížeči
  (`core/services/image-files.service.ts`, společné s e-shopem).

## Další dokumenty

- [content.md](content.md) – obsah webu (FAQ, pozice) v administraci
- [design.md](design.md) – design veřejného webu (rozměry, barvy, typografie, pohyb)
- [docs/api/public-translations.md](../../api/public-translations.md) – texty veřejných stránek
