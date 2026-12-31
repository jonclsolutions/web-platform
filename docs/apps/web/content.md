<!--
  @file content.md
  @path docs/apps/web/content.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Content of the public website (in Czech): FAQ and open positions edited in the admin, their languages and the one-time migration from the translation files.
  @dependencies WebFaqCategory, WebJob, migration 2026_11_11_000000_create_web_faq_and_jobs
-->

# Obsah veřejného webu (FAQ, volné pozice)

- FAQ a volné pozice (Kariéra) jsou obsah v databázi, upravovaný v administraci:
  **Web → Texty webu**, záložky **FAQ** a **Pracovní pozice** (oprávnění `web-edit-website-view`
  / `-update`; API `web/faq`, `web/jobs`, veřejně `public/web/faq`, `public/web/jobs`).
  - FAQ: kategorie (záložky stránky) s otázkami a odpověďmi; pozice: URL (`/jobs/{slug}`),
    zobrazená / skrytá, náhled v seznamu (název, krátký popis), typ, místo a bloky detailu
    (volitelný nadpis + text).
  - Každý text po jazycích modulu webu; editor počítá chybějící překlady po jazycích a označí
    prázdná pole – web na jejich místě ukáže `Cannot load text`. Volitelné pole (typ, místo,
    nadpis) prázdné ve všech jazycích se neukáže vůbec.
  - Texty jsou prostý text (značky odstraní API), web zachová jejich konce řádků – žádné HTML.
  - Ukládají se jen jazyky modulu webu (texty jiných / smazaných jazyků se při uložení zahodí).
    Smazání jazyka webu (nebo jeho vynechání ze seznamu jazyků) smaže i jeho texty FAQ a pozic –
    na serveru nezůstane nic z jazyka, který už neexistuje.
  - Vše v záložce se ukládá najednou; vynechané položky se smažou.
- Migrace `2026_11_11_000000_create_web_faq_and_jobs` přesune bývalý obsah souborů překladů
  (`storage/app/public/translations/web/{lang}.json`: `faq.categories`, `faq.items`,
  `jobs.job_N_*`, `jobs.{slug}`, `jobs.item_meta_*`) každého jazyka do tabulek a ty klíče ze
  souborů odebere (HTML detailu pozice se stane bloky). Bez takového obsahu vyplní bývalé české
  texty. Před vydáním zazálohuj `storage/app/public/translations/`. (Od 2026-11 jsou základní texty
  repozitáře v `api/resources/translations`; `storage/app/public/translations` jsou runtime data,
  ne v gitu – plní je `translations:sync`, viz [docs/api/public-translations.md](../../api/public-translations.md).)
- **České znění z 12/2026:** migrace `2026_12_22_100000_web_czech_texts_rewrite` přepíše výchozí
  české texty FAQ, pozic, referencí, veřejné znalostní báze a potvrzovacího e-mailu poptávky (staré → nové
  znění v `api/app/Apps/Web/Resources/text-updates/2026_12_22.json`) a přidá do FAQ čtyři otázky.
  Změní jen text, který je pořád přesně ve starém výchozím znění; text upravený v administraci,
  ostatní jazyky, obrázky a pořadí zůstanou (`WebTextUpdate`). Texty stránek mění `translations:sync`.
  Ceny, podmínky a podporu doplňuje `2026_12_22_200000_web_prices_and_support_texts`
  (`text-updates/2026_12_22_prices.json`).
  Další otázky FAQ a jednu cenu s DPH v odpovědích doplňuje `2026_12_24_000000_web_faq_topics`
  (`text-updates/2026_12_24.json`). Odpověď „Jak nahlásím chybu?“ odkazuje na `/helpdesk` – stránka musí
  běžet dřív, než se web spustí. Cenu monitoringu (300 Kč měsíčně s DPH) v odpovědích mění
  `2026_12_27_000000_web_monitoring_price` (`text-updates/2026_12_27.json`);
  `2026_12_27_000001_web_monitoring_price_everywhere` ji vymění i v textech upravených v administraci (`WebMonitoringPrice`).
- **Ceny v textech** se uvádějí orientačně a vždy s DPH (web oslovuje i spotřebitele); na stránce Služby a ve FAQ jen s DPH
  (částku bez DPH ze Služeb odebrala i z upravených textů migrace `2026_12_27_000002_web_services_prices_with_vat`), s pevnou
  mezerou v čísle a před „Kč“. Jsou v `home.faq.a2`, `home.faq.a3`, `services.pricing.subheader`,
  `home.offer.*.price`, `services.more.prices.pay_note`, `services.offer.main.*.facts`, `services.offer.next.audit.facts`, `services.more.care.price`, `services.consultation.audit_text` a ve FAQ (kategorie Vývoj, Ceny a Podpora) – při změně ceny nebo sazby DPH
  uprav všechna místa.
- **Popis pro vyhledávače** je text `seo.description` (Texty webu → Popis pro vyhledávače); když
  chybí, použije se slogan z údajů firmy (`SeoService`).
- **Police služeb** (Služby → Co pro vás vyvineme): čtyři služby s 3D modelem mají texty v
  `services.offer.main.<služba>` (`web-presentation`, `web-app`, `eshop`, `monitoring`): `name` (název pod
  modelem), `title`, `text` (dva krátké odstavce: co to je a jak spolupráce nebo provoz vypadá, bez opakování bodů), `includes` (8 hlavních funkcí, které systém
  opravdu má – nic samozřejmého jako „košík“ nebo „automatické e-maily“), `facts` (cena a doba: `label`, `value`, nepovinně `note`; u ceny patří „s DPH“ do
  `note`, protože částka je velká) a
  `button`. Když je jazyk nemá, web a webová aplikace použijí název, popis a řádky tabulky rozsahu
  (`services.pricing`); e-shop a monitoring se vynechají.
  Blok pod policí je `services.offer.next`: `title` (nadpis), karty `desktop`, `mobile` a `audit` (`text`,
  `includes` – ideálně 4 body, `facts`, `button`). Název aplikací je společný s tabulkou rozsahu, název auditu s kartou
  Poraďte se s námi (`services.consultation.audit_header`). Zmínka, že penetrační testy děláme jen s písemným
  souhlasem, musí v textech zůstat. Kratší text karty Poraďte se s námi je
  `services.consultation.audit_text`. Odstavce se oddělují prázdným řádkem. Monitoring nabízíme jen pro systémy, které
  stavíme (JS Servery hlídají instalace této platformy).
- **Tabulka rozsahu** (`services.pricing.features`): nový řádek přidej do všech jazyků. Buňka je `true` (ano),
  `false` (ne), nebo krátký text. `translations:sync` porovnává seznam jako celek: když je v administraci
  upravená jediná buňka nebo popisek tabulky, zůstane celá tabulka ve znění serveru a nové řádky se nepřidají.

## Právní dokumenty jonclsolutions.com (GDPR, cookies, obchodní podmínky)

Připravená znění jsou v `api/resources/legal/jonclsolutions/` (`gdpr`, `cookies`, `tos`, česky a anglicky). Do konceptu je vloží
příkaz, který se pouští ručně (vydání ho samo nespustí, protože text je jen pro tuto firmu, ne pro weby klientů):

```bash
docker compose exec app php artisan legal:load-draft gdpr            # na serveru v /srv/app
php artisan legal:load-draft gdpr                                    # lokálně ve složce api
```

- Jazyk, který už koncept má, zůstane beze změny a příkaz to ohlásí. Nahradí ho až s `--replace` – původní koncept
  tím zmizí, vydané verze zůstanou.
- Potom v Core → Právní dokumenty zkontrolujte náhled a vydejte češtinu i angličtinu. Závorky se doplní z firemního profilu
  včetně zápisu v obchodním rejstříku; co chybí, panel vypíše s odkazem na správné pole.
- Když se změní lhůty mazání, příjemci údajů nebo se zapne Google Analytics, upravte koncept v administraci a vydejte
  novou verzi. Zásady cookies musí říkat totéž (příkaz `legal:load-draft cookies`).
- **Obchodní podmínky** (`legal:load-draft tos`) popisují vývoj na zakázku, Monitoring a údržbu, hosting a audity. Opakují
  sliby webu (pevná cena, platba po dokončení, opravy zdarma) – měňte obojí zároveň. Smlouva musí určit, co je na míru
  a co je společné jádro. Pro e-shop nejsou, ten potřebuje vlastní podmínky.
- **PDF** se tvoří z vydané verze (`LegalDocumentPdf`), koncept ho nemá. V administraci jde stáhnout každá verze, na webu jen
  obchodní podmínky (`GET public/legal/tos/pdf`, 10 stažení za minutu z jedné adresy).
- **Lišta cookies** se ukazuje jen se zapnutým Google Analytics (Firemní profil). Bez něj web ukládá jen nezbytné věci a
  souhlas nepotřebuje (§ 89 odst. 3 zákona č. 127/2005 Sb.). Postup zapnutí: doplnit Google Analytics do obou zásad,
  vydat je a teprve potom vyplnit ID.
- Nová cookie nebo klíč v úložišti prohlížeče na veřejné stránce patří do Zásad cookies dřív, než se vydá. Totéž platí,
  když na tomto webu poběží e-shop (`shop_cart`, `shop_currency`, `shop_favorites`, `shop_checkout_form`,
  `shop_cart_reminder`) nebo dotazníky (rozepsané odpovědi).
