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
