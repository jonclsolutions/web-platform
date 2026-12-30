<!--
  @file design.md
  @path docs/apps/web/design.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Design pravidla veřejného webu odvozená z redesignu homepage (2026-11). Rozměry,
  rozložení, barvy, typografie, komponenty, pohyb, přístupnost a výkon. Každá další veřejná
  stránka (služby, reference, kariéra, FAQ, kontakt …) se staví podle tohoto dokumentu, aby web
  vypadal jednotně.
  @dependencies apps/web/public/shared-styles/theme.css (tokeny), CSS guide
  (docs/frontend/css.md), apps/web/public/motion/ (Motion 12, motion.dev, MIT), Zdog 1.1 (zzz.dog, MIT –
  jen 3D modely na Službách)
-->

# Design veřejného webu – pravidla podle homepage (2026-11)

**Zdroj pravdy:** homepage (`apps/web/public/home`) a tokeny v `shared-styles/theme.css`.
Hodnoty níže jsou přečtené z vykreslené stránky (vypočtené styly v Chrome), ne odhadnuté.

**Zásady v jedné větě:** tmavé grafitové pozadí s jemnou mřížkou, jedna akcentní barva,
obsah ve sloupci 1200 px, nadpisy Poppins / text Source Sans Pro, málo záře, málo hoverů,
pohyb jen přes `transform` a `opacity` a vždy s variantou pro omezený pohyb.

---

## 1. Rozměry a rozložení

### 1.1 Cílová obrazovka
- Návrh je dělaný pro **desktop 1920 × 1080**, funguje od 1280 px. Telefony a tablety
  (≤ 905 px) mají připnutý hero s vlastní geometrií: náhled aplikace (šířka 100vw − 32 px, max.
  600 px) startuje u spodního okraje hned pod statistikami (aspoň na 74 % výšky, vždy vykoukne
  ≥ 56 px), vyjede do horní části pod header (35 % volné výšky nad ním) a narovná se (28° → 0);
  panel s obsahem pak začíná 28 px pod ním (okraj panelu se dopočítá). Scéna má výšku `100dvh`
  (adresní řádek), rozměry se měří z layoutu při startu, po načtení písem a při změně velikosti.
  Bez ikony myši (`max-width: 905px` nebo `hover: none`). Jeden sloupec dlaždic a stávající
  breakpointy komponent. Statický hero jen s omezeným pohybem.
- Nižší desktopové obrazovky (výška ≤ 860 px – notebooky, zvětšení písma ve Windows): text hera
  začíná 140 px od vrchu a náhled startuje na 68 % výšky, **nebo níž**, pokud text sahá dál –
  vždy 36 px pod statistikami a aspoň 90 px náhledu vidět. Horizont planety leží 300 px nad
  spodním okrajem, nebo těsně nad náhledem; přes statistiky nikdy nejde. Bez ikony myši.

### 1.2 Šířky obsahu
| Použití | Šířka | Token / pravidlo |
|---|---|---|
| Hlavní sloupec (sekce, mřížky, footer) | **1200 px** + 2 × 24 px okraj | `--max-w: 1200px`, `--gutter: 24px` |
| Úzký sloupec – texty, FAQ | **720 px** | `max-width: calc(720px + var(--gutter) * 2)` |
| Řádek CTA | 860 px | `.home-cta-row` |
| Hero obsah | 1100 px, text centrovaný | `.hero-content` |
| Úvodní odstavec pod nadpisem (lead) | 480–620 px | podle délky textu, vždy centrovaný |
| Velká ukázka (video, náhled) | 720 px, poměr 16 : 9 | `.sys-demo-video` |

Nic neroztahujte na celou šířku 1920 px kromě: pozadí, pásu technologií (marquee) a dekorací.

### 1.3 Vertikální rytmus
| Mezera | Hodnota | Token |
|---|---|---|
| Sekce nahoře / dole | **48 px** (polovina `--section-y`) | `calc(var(--section-y) / 2)` |
| Poslední sekce před footerem dole | 96 px | `var(--section-y)` |
| Hlavička sekce → obsah (první viditelný prvek, ne prázdná plocha kolem kresby) | **48 px**, telefon 32 px | `--head-gap` |
| Nadpis → lead | **16 px**, telefon 12 px | `--title-gap` |
| Mezi dvěma řádky typu „text + obrázek“ | 72 px | `.about-story-row + .about-story-row` |
| Mezi položkami seznamu karet (FAQ) | 8 px | `gap: 8px` |
| Mezi řádky pásu technologií | 24 px | `--tech-card-space` |

Mezi hlavními sekcemi je **oddělovač** (`.gradient-seep-wrp > .gradient-line-separator`):
1 px čára, gradient do průhledna na obou koncích, `rgba(198,242,78,0.35)` uprostřed,
s okrajem 24 px nahoře a dole. Při scrollu se vykreslí od středu.

### 1.4 Skladba stránky
```
[ fixní header – pill nahoře uprostřed, logo vlevo, Projekty/FAQ vpravo ]
[ hero / úvod stránky ]
[ obsahový panel (sheet) – sekce oddělené čarou ]
    hlavička sekce: nadpis (H2) + lead, centrované
    obsah sekce
[ CTA řádek (dva bloky + svislý dělič) ]
[ footer – dole lišta: přepínač jazyka · copyright | právní odkazy · přihlášení ]
```
- Header a footer se **nemění** (1:1 komponenty `public-header`, `public-footer`), s jednou
  výjimkou (2026-11): **přepínač jazyka je ve footeru**, ne v headeru – používá se zřídka (jako na
  GitHubu). Sdílená komponenta `app-footer-language-switcher` (web i e-shop): pill s vlajkou a
  jménem jazyka, menu se otevírá **nahoru** ve stylu bývalého dropdownu z headeru (tmavý panel,
  radius 12 px, kulaté vlajky, zaškrtnutí aktivního jazyka); jazyky svým jménem („Čeština“,
  „English“) s atributem `lang`; chybějící / nenačtená vlajka → glóbus. Ovládání klávesnicí
  (šipky, Home / End, Enter, Escape), zavření klikem mimo. S jediným jazykem se nezobrazí. Barvy
  přes `--fls-*` z footeru (e-shop: světlé, hranaté).
- Jazyk první návštěvy: první jazyk prohlížeče, který web má, jinak **angličtina**, jinak první
  aktivní jazyk. Uloží se jen ruční volba ve footeru (funkční nastavení, bez souhlasu).
- **Jazyk je v adrese** (`/cs/services`, `/en/shop/cart`, `/cs/projects/…`; admin a `/auth`
  bez něj). Odkazy, routy a stráže se píšou **bez jazyka** (`routerLink="/faq"`) – prefix doplní
  `LanguageUrlSerializer`. Kód, který porovnává `Router.url` / `urlAfterRedirects` s cestou,
  použije `stripLanguagePrefix()`. Přepínač jazyka volá `LanguageRoutingService.switchTo()`
  (uloží volbu a přejde na stejnou stránku v jiném jazyce). V URL je čeština `cs`, v překladech
  `cz`. Odkaz v jiném jazyce, než má prohlížeč, ukáže jednorázovou nabídku jazyka pod headerem
  (`app-language-suggestion`, texty `language_suggestion.*` v nabízeném jazyce).
- **Vyhledávače (server, 2026-11):** holá doména `/` přesměruje (302, `Vary: Accept-Language`)
  na jazyk prohlížeče → angličtinu → první jazyk; staré adresy bez jazyka vedou trvale (301) na
  `/cs/…`. `/sitemap.xml` a `/robots.txt` generuje API (`PublicSeoController`) – **nová veřejná
  stránka** = cesta v `sitemapPaths()` manifestu aplikace (`WebApp`, `ShopApp`). Jazykové verze
  stránky (`hreflang` + `x-default`) a canonical doplňuje `SeoService` sám. Stránka, která do
  výsledků hledání nepatří (404, údržba), má v routě `data: { [SEO_NOINDEX_DATA]: true }`;
  veřejné stránky aplikace v údržbě navíc odpovídají **503** (Caddyfile, `MaintenanceFlags`), aby je vyhledávač nevyřadil;
  soukromé odkazy s tajemstvím v adrese navíc v `robotsDisallowed()` manifestu (`BookingApp`).
  Odkaz na stránku musí být skutečné `<a routerLink>` (ne `div` / `button`), aby ho vyhledávač
  prošel.
- Fixní header zabírá nahoře ~92 px (top 20 + výška 52 + rezerva). První obsah stránky
  musí začínat níž – na homepage má hero `padding-top: 196px`, obsahové stránky
  mají rezervu aspoň 140 px.
- Hlavička sekce je vždy **centrovaná**: nadpis, pod ním lead. Obsah pod ní může být
  zarovnaný vlevo (odstavce, mřížky).
- Řádek „text + obrázek“: text `flex: 1.1`, obrázek `flex: 0.6`, mezera 48 px; strany se
  střídají (text vlevo → text vpravo).

---

## 2. Pozadí

| Vrstva | Hodnota |
|---|---|
| Barva stránky | `#0b0b0c` (`--bg`) |
| Mřížka | čtverce **60 px**, čáry 1 px `rgba(198,242,78,0.03)`, **stojí na místě** (obsah jede přes ni) – stejná jako `.main-content::before` v repozitáři |
| Tečkovaný vzor (volitelně pod nadpisem sekce) | tečky 1 px, rozestup 26 px, `rgba(198,242,78,0.14)`, vybledlé do elipsy 700 × 400 px |
| Footer | `#080809` + vlastní mřížka 0.025 (beze změny) |

- Mřížka se nesmí „hýbat“ ani blednout k okrajům (bez masky, bez animace).
- Na homepage je obsah v panelu se zaoblením **56 px nahoře** a horním okrajem
  `1px rgba(198,242,78,0.22)`, který najede přes hero. Na ostatních stránkách panel ani
  připnutý hero nepoužívejte (viz kap. 7.4).

---

## 3. Barvy

Všechny barvy jsou v `apps/web/public/shared-styles/theme.css`. **Nový hex kód do komponenty
nepatří** – použijte token, nebo token přidejte do theme (pravidla v CSS guide §5).

### 3.1 Tokeny
| Token | Hodnota | Použití |
|---|---|---|
| `--bg` | `#0b0b0c` | pozadí stránky, pozadí dlaždic v mřížce |
| `--surface` | `#141416` | karty (FAQ), panely |
| `--surface-2` | `#1d1d20` | zvýrazněný povrch (hover FAQ ≈ `#141416`) |
| `--accent` | `#c6f24e` | aktivní položka menu, čísla a šipky ve FAQ, odkazy, nadpisy sloupců ve footeru, focus |
| `--accent-dark` | `#c6f24e` | pozadí hlavního tlačítka (hover `#d4f76a`) |
| `--on-accent` | `#0b0b0c` | text a ikony na limetkové ploše (tlačítka, aktuální chip) – kontrast 15,2 : 1; **bílý text na limetce nepoužívat** (1,2 : 1) |
| `--accent-dim` | `rgba(198,242,78,0.07)` | jemné podbarvení (hover tlačítka, otevřená otázka) |
| `--border` | `rgba(255,255,255,0.08)` | okraje karet a panelů (otázky FAQ na úvodu a Službách `rgba(198,242,78,0.1)`) |
| `--border-mid` | `rgba(255,255,255,0.18)` | výraznější linky; okraj tlačítek `.home-cta-btn` je `rgba(198,242,78,0.22)` |
| vnitřní dělicí linky | `rgba(198,242,78,0.07)` | mezi dlaždicemi v mřížce |

### 3.2 Barvy textu (hierarchie)
| Úroveň | Barva | Kontrast na `#0b0b0c` |
|---|---|---|
| Nadpisy | `#fafafa` | 18,8 : 1 |
| Hlavní text | `#e4e4e7` | 15,5 : 1 |
| Delší odstavce | `#b4b4b5` (`--text-soft`) | 9,5 : 1 |
| Lead v heru | `#b4b4b5` (`--text-hero-lead`) | 9,5 : 1 |
| Vedlejší text, lead sekce, popisky, malý text | `#909091` (`--text-lead`) | 6,2 : 1 (na `#141416` 5,8 : 1) |

> **Pro nové stránky:** malý text (pod 18 px) nejméně `#909091` (token `--text-lead`). Popisky
> dlaždic na homepage už ho používají.

### 3.3 Akcent a záře – střídmě
- Akcent `#c6f24e` je **jediná výrazná barva**. Žádné další barevné odstíny (modrá, fialová …)
  mimo stavové barvy formulářů.
- **Záře (glow) nejvýše jedna na stránku** a jen v hero/úvodu. Na homepage je to horizont
  planety. Karty, tlačítka, oddělovače, videa a CTA **bez záře a bez barevných stínů**.
- Gradientový text jen v hlavním nadpisu hera (bílá → `#f0fcd2` → `#d5f680`), jinde ne.

---

## 4. Typografie

Písma jsou **self-hosted** (@fontsource, `src/fonts.css`), nic z Google Fonts (GDPR).

| Písmo | Řezy | Kde |
|---|---|---|
| **Poppins** | 600, 700 | všechny nadpisy `h1–h6` |
| **Source Sans Pro** | 400, 600, 700 | text, `p`, `li`, `span`, tlačítka `.home-cta-btn` |
| **Inter** | 500, 600 | `button`, `.nav-link`, drobné UI prvky |

### 4.1 Velikosti (rem při základu 16 px)
| Role | Velikost | Řez | Řádkování | Barva |
|---|---|---|---|---|
| H1 – hero homepage | **4.4rem** (70 px), `letter-spacing: -0.02em` | 600 | 1.08 | gradient |
| H1 – nadpis obsahové stránky | `--fs-h1-page` = `clamp(2.3rem, 4.6vw, 3.6rem)`, kontakt 3rem | 600 | 1.15 | `--heading` |
| **H2 – nadpis sekce (výchozí)** | **2rem** (32 px) | 600 | normal | `#fafafa` |
| H3 – podnadpis v řádku text + obrázek | 1.7rem (27 px) | 600 | normal | `#fafafa` |
| H3 – nadpis karty / kroku | 1.15rem (kroky na Službách 1.35rem) | 600 | 1.3 | `#fafafa` |
| Lead v heru | 1.22rem (19,5 px) | 400 | 1.65 | `#b4b4b5` |
| Lead pod H1 obsahové stránky | 1.15rem | 400 | 1.65 | `#b4b4b5` |
| Odstavec (delší text) | 1.05rem (16,8 px) | 400 | 1.65 | `#b4b4b5` |
| Lead sekce | 1rem | 400 | 1.6 | `#909091` |
| Text karty / FAQ otázka | 0.95rem | 600 | 1.4 | `#e4e4e7` |
| Popis v kartě (pod H3 karty) | 0.95rem | 400 | 1.6 | `#909091` |
| Odpověď FAQ | 0.91rem | 400 | 1.75 | `#909091` |
| Tlačítko | 0.92rem | 600 | – | `#e4e4e7`, hlavní `#0b0b0c` |
| Malý text, meta | 0.8rem | 400 | 1.5 | ≥ `#909091` |
| Štítek / číslo (FAQ 01) | 0.7rem, `letter-spacing: 0.08em` | 700 | – | `#c6f24e` |

> **Jedna škála pro všechny stránky (2026-12):** tokeny v `shared-styles/theme.css` –
> `--ff-heading` (Poppins), `--ff-text` (Source Sans Pro), `--fs-h2`, `--fs-h3`, `--fs-h3-card`,
> `--fs-h1-page`, `--fs-page-lead`, `--fs-text`, `--fs-card-text`, `--text-hero-lead`. Nadpisy obsahových stránek,
> sekcí i karet jsou v Poppins 600, ne v Source Sans tučně; nic menšího než 0.95rem pro popis v kartě.
> Všechny H2 mají 2rem.

Odstavce delší než dva řádky: `text-align: justify` jen v řádcích text + obrázek, jinak vlevo.
Dlouhé řádky max. ~75 znaků (proto úzký sloupec 720 px pro čistý text).

---

## 5. Komponenty

### 5.1 Zaoblení
| Prvek | Radius |
|---|---|
| Tlačítka, štítky, menu, přepínač jazyka ve footeru | `999px` (pill; v e-shopu `0`) |
| Karty FAQ, malé karty | `12px` |
| Panely, mřížka dlaždic | `16px` |
| Obrázky v sekcích, karty technologií | `18px` |
| Rámeček náhledu aplikace (hero) | `22px` vnější / `12px` obrazovka |
| Obsahový panel přes hero | `56px` nahoře |

### 5.2 Tlačítka (`.home-cta-btn`)
- Pill, `padding: 12px 24px`, okraj `1px rgba(198,242,78,0.22)`, text 0.92rem / 600.
- **Hlavní** (`--accent`): pozadí `#c6f24e`, okraj `#c6f24e`, tmavý text `--on-accent`; hover `#d4f76a`.
- **Vedlejší**: průhledné; hover pozadí `--accent-dim`, okraj `#c6f24e`, posun −2 px.
- V jednom bloku nejvýš **jedno hlavní** tlačítko. Dvojice = hlavní vlevo, vedlejší vpravo,
  mezera 16 px.

### 5.3 Karty a panely
- Pozadí `--surface` (`#141416`) nebo `--bg`, okraj `1px var(--border)`, bez stínu.
- Mřížka dlaždic: 2 sloupce, vnitřní linky `rgba(198,242,78,0.07)`, vnější rámeček
  `--border`, radius 16 px, padding dlaždice `22px 24px`.
- Ilustrační obrázek v sekci: poměr 3 : 4, max. 260 px, lehký náklon (`rotateY ∓12°`,
  `rotateX 5°`, `rotate ∓2°`) podle strany, neutrální stín.

### 5.4 Opakované bloky
- **Hlavička sekce** – nadpis H2 + lead, centrované, mezera 16 px, pod ní 48 px.
- **FAQ** (úvod, Služby, stránka FAQ) – sloupec 720 px, číslo 01, 02 … akcentem, šipka se otočí
  o 180°, otevření 0,38 s `ease`; na úvodu jen v CSS (checkbox), jinde tlačítko s `aria-expanded`.
- **CTA řádek** – dva bloky se svislým dělicím pruhem (1 × 120 px), text 0.95rem max. 240 px,
  pod ním tlačítko.
- **Pás technologií** – dvě řady proti sobě, karty 260 × 150 px, loga šedá s 70 % krytím,
  **bez hoveru**, bez tlačítka pro pozastavení (rozhodnutí vlastníka, viz kap. 8).

### 5.5 Hover – jen tam, kde se dá kliknout
Povolené hover efekty (a žádné jiné):
- tlačítka `.home-cta-btn` (viz 5.2),
- otázka FAQ (pozadí `#141416`),
- odkaz „Zobrazit všechny otázky“ (mezera šipky 8 → 12 px),
- tlačítko přehrání videa (zvětšení 1.05),
- odkazy v headeru a footeru (beze změny).

Dekorace, karty bez odkazu, loga a obrázky **na myš nereagují**. Přechody 0,15–0,25 s `ease`.

---

## 6. Ikony a obrázky
- Ikony v řádku textu 15–16 px, `stroke-width: 1.8–2`, barva `currentColor` nebo akcent.
- Snímky aplikace (screenshoty) vždy v **rámečku** (náhled prohlížeče nebo karta), nikdy
  volně na pozadí. WebP, max. ~1600 px šířky, `decoding="async"`, rozměry v atributech.
- Dekorativní obrázky `alt=""` + `aria-hidden="true"`.
- **Ilustrace (2026-12, styl A):** vlastní ploché SVG kresby – předměty na „poličce“ (linka
  `--border-mid`, stín elipsou), jen paleta webu (`--surface`, `--surface-2`, `#2a2f1a`, `#3a4a14`,
  `--accent-dark`, `--accent`, `#e8fbb8`), bez lidí a bez textu. Jemné smyčky uvnitř SVG (kurzor,
  vznášení, otáčení, běh dat), při omezeném pohybu stojí. Dnes: 5 kroků spolupráce a 8 kroků vývoje na Službách
  (`assets/images/services/cooperation/step-1–5.svg`, `…/steps/step-1–8.svg`, 320 : 280, výchozí
  obrázky media slotů `services.cooperation_1–5` a `services.step_1–8` – admin je může nahradit). Každá ilustrace má druhý tón pro hloubku, stín
  na podlaze a drobné detaily.
- **Dlaždice s ikonami v heru homepage** (`home/hero-tiles.config.ts`): vlastní 24px ikony
  (`stroke-width` 1.8) v dlaždicích `--surface` / `--surface-2` / `--accent-dark`, zaoblení 28 %,
  jen neutrální tmavý stín. Jen na širokých obrazovkách.

---

## 7. Pohyb (motion)

Knihovna **Motion 12** (`motion` z npm, MIT) ve složce `apps/web/public/motion/`. Pravidla
vycházejí z `claude-motion` (motion-design), `iart-ai/web-animation-skills` (60fps-animation,
accessible-animation, gsap-web), `xiaopu-ai/web-design` (výkonnostní červené čáry, homepage jako
jediné „wow“) a `ConardLi/garden-skills` web-design-engineer (redesign v režimu *Preserve* –
rozložení, routy, formuláře a texty ostatních stránek zůstávají).

| Soubor | Co dělá |
|---|---|
| `motion-presets.ts` | křivky, pružiny, `band()`, `lerp()`, `clamp01()` |
| `web-motion.service.ts` | omezený pohyb (živě), jeden sdílený IntersectionObserver, `linkScroll()` (scroll přes pružinu), `promote()` (will-change jen při pohybu); vše mimo Angular zónu |
| `reveal.directive.ts` | `appReveal` (blok) a `appReveal="group"` (děti postupně), `[revealDelay]` |
| `reveal-text.directive.ts` | `[appRevealText]="text"` – maska slov (`mask`, `load`), rozsvícení slov (`words`), `[revealTextBreaks]` pro `<br>` |
| `scroll-effect.directive.ts` | `appScrollEffect`: `draw-x`, `draw-y`, `zoom`, `tilt`, `slide`, `cascade` |

### 7.1 Předvolby
| Název | Hodnota | Kdy |
|---|---|---|
| `EASE_OUT_POINTS`, `--ease-out` | `cubic-bezier(0.16, 1, 0.3, 1)` | vše, co přichází (vstupy, odkrytí) |
| `--ease-in-out` | `cubic-bezier(0.65, 0, 0.35, 1)` | přechod mezi dvěma stavy (hero, akordeon) |
| `tileEase` | `cubic-bezier(0.33, 1, 0.68, 1)` | příjezd dlaždic při scrollu (pomalejší začátek) |
| `SPRING_UI` | damping 14 / stiffness 140 / mass 0.8 | prvky UI, karty, bloky |
| `SPRING_HEAVY` | damping 18 / stiffness 180 / mass 0.8 | velké panely (náhled v heru) |
| `SCROLL_SMOOTH` | stiffness 500 / damping 24 / mass 0.25 | vyhlazení scrollu (~30 ms, bez setrvačnosti) |
| `linear` | – | jen nepřetržitý pohyb (marquee) |

### 7.2 Vzory (a kde je použít)
| Vzor | Parametry | Použití |
|---|---|---|
| **Maska slov** u nadpisu (`[appRevealText]`) | slovo vyjede zpod ořezu `y 118 % → 0`, `rotate 5° → 0`, 0,8 s, odstup slov 0,09 s, spustí se při 60 % viditelnosti, jednou | nadpis stránky (`load`), každý H2 / H3 sekce |
| **Vynoření** (`appReveal`) | `opacity 0 → 1`, `y 28 → 0`, `SPRING_UI`, zpoždění 0,15 s, při 40 % viditelnosti | lead, samostatné bloky |
| **Skupina postupně** (`appReveal="group"`) | `y 36 → 0`, odstup 0,07 s | FAQ, seznamy, karty |
| **Rozsvícení slov** (`revealTextMode="words"`) | krytí slov 0,36 → 1 podle scrollu, rozsah `start 0.95` → `end 0.7` (celý rozsvícený, když spodní okraj odstavce dojede na 70 % výšky obrazovky); **na telefonu a tabletu (≤ 905 px) vypnuté** – odstavec je celý vidět hned | delší odstavec v řádku text + obrázek |
| **Natočený obrázek** (`appScrollEffect="tilt"`) | obal obrázku: navíc `rotateY ±38° → 0`, posun ±120 px → 0, `scale 0.82 → 1`; obrázek si drží svůj klidový náklon | obrázek v řádku text + obrázek |
| **Dlaždice po řádcích** (`appScrollEffect="cascade"`; od 2026-12 bez použití – „Co obsahují naše systémy“ je mapa systému) | levé zleva, pravé zprava, posun 300 px, náklon ∓2,2°, řádek o 0,16 později, okno 0,42; **jeden sloupec (telefon):** každá dlaždice podle své pozice (`start 1` → `start 0.78`), strany se střídají, posun 120 px, rámeček hned | mřížka 2 sloupce (kap. 5.3) |
| **Přiblížení** (`appScrollEffect="zoom"`) | `scale 0.78 → 1` | jedna velká ukázka (video) |
| **Řady proti sobě** (`appScrollEffect="slide"`) | ±320 px → 0 | pás technologií / log |
| **Kresba čáry** (`appScrollEffect="draw-x" / "draw-y"`) | `scaleX 0 → 1` od středu | oddělovače sekcí, svislý dělič CTA |
| **Napočítání čísla** (`[appCountUp]`) | číslo v textu běží 0 → hodnota, 1,4 s `--ease-out`, při 60 % viditelnosti, jednou; zbytek textu („10+“, „3 roky“) zůstává; v DOM je nejdřív konečný text, omezený pohyb a text bez čísla se nepočítají | čísla firmy (O nás); prvek `aria-hidden` + celý text pro čtečky |
| **Cesta kroků** (Služby, `ScrollStepsComponent`) | čára přes středy ilustrací (S-křivky; telefon rovně), kreslí se podle scrollu (`stroke-dashoffset`, rozsah `start 0.62` → `end 0.62`), tečka na jejím konci; krok se ukáže jednou, když k němu čára dojde (ilustrace `scale 0.5 → 1`, text `y 18 → 0`); bez pohybu je čára celá a kroky vidět | Služby: průběh spolupráce (5 kroků) a pod ním vývoj (8 kroků) – jedna sdílená komponenta `services/scroll-steps`; nadpis kapitoly je „stanice“ na čáře (pill s číslem 01 / 02 + podtitul), první cesta končí stanicí „Začíná vývoj ↓“ a čára plynule pokračuje do druhé (varianta A); čára vede za ilustracemi (prosvítá jejich prázdnými místy), mezeru má jen kolem textů na ní; nadpis, kroky i stanice se objevují v pořadí, jak k nim dojede špička, tečka je jen na právě kreslené cestě |
| **Propojené bento** (O nás – Pro koho pracujeme, `AudienceBentoComponent`) | 3 sloupce, karty úzká / široká / široká / úzká, mezi kartami 40 px, vnitřní okraj 36 px; v každé nadpis, číslo, text a krátké schéma z čipů (bez ikonové dlaždice); jedna čárkovaná cesta vede za čipy všech karet (mezi řadami mezerou, zaoblené rohy 14 px), kreslí se podle scrollu (maska, rozsah `start 0.75` → `end 0.6`), tečka na špičce; karta se rozsvítí, když k ní cesta dojde (krytí 0,5 → 1, bez horní linky), prošlé čipy svítí a aktuální je vyplněný; **pod 1000 px** jeden sloupec a čára svisle vlevo od karet (čipy jen svítí, žádný aktuální); bez pohybu vše svítí a čára je celá | jen O nás |
| **Růstová křivka** (O nás – Naše cesta, `GrowthPathComponent`) | křivka stoupá zleva přes milníky (body nad středy sloupců popisků), kreslí se podle scrollu (`stroke-dashoffset`, rozsah `start 0.85` → `end 0.55`), tečka na špičce; z bodů vedou tečkované svislice k popiskům pod grafem; bod se vyplní (`scale 0.3 → 1`) a popisek rozsvítí (krytí 0,4 → 1, `y 10 → 0`), když k nim křivka dojde; „Dnes“ je nejvýš, plný, s tichým prstencem (žádná záře); **telefon:** graf 200 px, popisky pod sebou, bez svislic | jen O nás |
| **Kontaktní síť** (Kontakt, `ContactNetworkComponent`) | čip firmy (název z nastavení webu, jinak „Náš tým“) vlevo, vpravo čipy e-mail, telefon a „Napsat zprávu“ bez šipky a bez akce – jen popisek, kam vede, ukazuje větev (adresa se tu neuvádí, je v patičce), mezi nimi čárkované větve; při zobrazení se větve jednou nakreslí (maska `stroke-dashoffset` 0,6 s), větev formuláře o 0,5 s později (0,9 s) pokračuje přes předěl do karty formuláře, nahoru podél jejího levého okraje až k nadpisu „Napište nám“, jede po ní tečka (`offset-path`); rámeček karty se nemění; **dlouhý e-mail:** zůstává vedle čipu firmy a zalomí se uvnitř svého čipu (čip sahá nejvýš 16 px před předěl panelu a 24 px před kartu formuláře; levý panel je 460 px a jeho obsah zasahuje do volného okraje stránky až o 120 px – `--panel-shift`); teprve když by na čipy zbylo méně než 160 px, rozložení jako na telefonu (`.net--stack`); **telefon (≤ 768 px):** čipy pod čipem firmy, větve jako strom vlevo, bez větve přes předěl; bez pohybu nakresleno hned; kroky spolupráce se tu záměrně neukazují (nenásledují hned po odeslání) | jen Kontakt |
| **Mapa systému** (Úvod – „Co obsahují naše systémy“, `SystemMapComponent`) | limetkový čip „Váš systém“ s poznámkou „Vše v základu“ uprostřed, 4 karty vlevo (autentizace, ochrana, logování, administrace) a 4 vpravo (API, responzivita, dokumentace, podpora) s ikonou v rámečku; každá karta má čárkovanou větev k čipu. Větve se nakreslí jednou, když se mapa objeví (maska `stroke-dashoffset`, 0,6 s, řádek po řádku po 0,12 s, obě strany zároveň), karta a tečka na konci větve se pak rozsvítí (limetkový okraj). **Pod 1024 px:** čip nahoře, poznámka vedle něj, karty pod ním a větve jako strom vlevo. Bez pohybu vše hned nakreslené. |
| **Hero Služeb** (varianta C, 2026-12) | vlevo nadpis, podtitul a dvě akce (Nezávazná poptávka → kontakt, Jak pracujeme → plynulý posun ke krokům spolupráce `#svc-cooperation`; texty `services.hero_cta` / `hero_more`), vpravo karta s kódem (dekorace, nepřekládá se, `aria-hidden`), která se při načtení jednou „dopíše“ po řádcích (kurzor 3× blikne a zůstane), a přes ni výřez administrace s limetkovým okrajem – media slot `services.hero` (výchozí: tmavý Přehled e-shopu z demo dat, `assets/images/services/services-hero-shop-1600.webp`); bez záře; bez pohybu je kód hned celý; pod 1024 px obrázek pod textem | Služby – hero |
| **Obrázek „Proč jsme vznikli“** (O nás, 2026-12) | dočasně silueta týmu (4 postavy, jedna s limetkovým obrysem, za nimi obrazovka s rostoucím grafem; `assets/images/about/about-story.svg`) do doby, než se ve slotu `about.story` nahraje skutečná fotka – ideálně tým nebo detail práce, tmavé tóny, 4 : 3, bez fotobank a AI lidí; rámeček bez záře, podklad `#141416` | O nás – příběh |
| **Obrázky „Co nás baví“** (O nás, 2026-12) | výchozí obrázky slotů `about.service_1–3` jsou ilustrace ve stylu kroků na Službách (plné limetkové tvary na grafitu `#141416`, hvězdičky, 1200 × 900): 1 okno aplikace + telefon + databáze propojené čárkovanou linkou, 2 kód se zvýrazněným červeným a žlutým řádkem a lupa s výstrahou, 3 tachometr na rychlé straně + rostoucí sloupce se šipkou + ozubené kolečko (`assets/images/about/about-service-1–3.svg`); v administraci je jde vyměnit; rámeček obrázku bez záře a bez žlutého podkladu (podklad `#141416` jako ilustrace) | O nás – Co nás baví |
| **Obvod „Co nás baví“** (O nás, `about-us/service-circuit`, varianta B 2026-12) | tenká šedá linka spojuje obrázky řádků jako plošný spoj – ze středu spodní hrany obrázku dolů, napříč se zaoblenými rohy (18 px) a dolů do středu horní hrany dalšího; na koncích čtvercové „pájecí body“ s limetkovým okrajem; měří se z layoutu (náklon obrázků ji nehýbe). Když se ukáže, linka se nakreslí (0,9 s, segmenty po sobě), pak po každém segmentu jednou za 6 s proběhne krátký limetkový pulz. Bez pohybu hned celá a bez pulzu; v jednom sloupci (do 860 px) se nezobrazuje | O nás – Co nás baví |
| **Realizace a případové studie** (2026-12, varianta B) | **Přehled `/references`:** jeden velký řádek na projekt, obrázek střídavě vlevo a vpravo (náklon `tilt` jako O nás), u textu číslo, kategorie a rok jako čipy, název (odkaz), zadavatel, popis zkrácený na 3 řádky, výsledek s limetkovou linkou a „Přečíst případovou studii →“; bez obrázku tmavý panel s limetkovým počátečním písmenem; pod 860 px obrázek nad textem. **Detail `/references/{slug}`:** zpět na přehled, čipy, název (H1), zadavatel, popis jako perex, velký obrázek, vlevo příběh (Výzva, Řešení, Výsledek, Klíčové funkce – každý blok jen s textem), vpravo lepící karta faktů (klient, rok, naše role, technologie), výzva Služby / Kontakt (bez odkazů předchozí / další projekt); název projektu před titulkem záložky; neznámá adresa = „Projekt jsme nenašli“. Adresa `slug` se v administraci vyplní nebo vznikne z názvu; starý odkaz `?project=<id>` přesměruje na studii; studie jsou v sitemapě | Realizace |
| **Police služeb** (Služby – „Co pro vás vyvineme“, `ServicesShelfComponent`, varianta A 2026-12, pod obrázkem zařízení) | čtyři 3D modely (okno webu, aplikace s menu a grafem, nákupní taška s balíčkem, server s kartou tepu) stojí na jedné šedé lince, pod každým jeho název jako tlačítko. Vybraný model je větší (0,74 → 1 za 0,55 s), složí se z dílů na `SPRING_UI` (díl po 0,06 s), název je limetkový a čárkovaná větev (0,4 s) vede do panelu: vlevo nadpis, text a pod ním 8 funkcí ve dvou sloupcích, vpravo sloupec 300 px (`--surface-2`) s velkou cenou, dobou a tlačítkem na kontakt. Výchozí je **Webová prezentace**. Při prvním zobrazení přiletí modely po 0,08 s a **zároveň** se vynoří panel s větví (nečeká, až na něj návštěvník dojede – jinak sekce při scrollu působí useknutě). Model se sám hýbe nejvýš 5 s (WCAG 2.2.2), pak už jen sleduje myš. Plocha modelů je vysoká jen jako nejvyšší vybraný model (220 px, pod 1024 px 176 px, pod 640 px 136 px). Panely mají na počítači stejnou výšku, přepnutí tedy neposune stránku. Další služby jsou níže v bloku Další vývoj. **Pod 1024 px** panel v jednom sloupci: text, lišta s cenou a tlačítkem, funkce; **pod 640 px** dva modely v řadě a bez větve, funkce v jednom sloupci a tlačítko přes celou šířku. Bez pohybu jsou modely hned složené a nehýbou se. **Kreslení:** Zdog (MIT, npm, plátno `canvas` 300 × 340, `aria-hidden`) se stáhne až při zobrazení sekce (vlastní chunk); když se nestáhne, zůstanou názvy i texty. Tvary a barvy: `services/models/service-models.ts` (odstíny grafitu a limetkové, plátno nečte CSS tokeny), smyčku snímků a načtení knihovny řídí `services/models/model-stage.ts`. |
| **Další vývoj** (Služby, pod policí, `ServicesBranchesComponent`, 2026-12) | nadpis bez rámečku leží přímo na čárkované lince: krajní větve vycházejí z jeho stran (mezera 30 px, rohy 14 px, tečka na konci) a zahnou dolů do krajních karet, prostřední jde dolů zpod nadpisu; karty: desktopová aplikace, mobilní aplikace, audit. Karta: 3D model na tečkovaném podkladu, název, text, 4 body, doba nebo cena a odkaz na kontakt; patičky karet jsou ve stejné výšce. Jakmile se ukáže nadpis, objeví se **najednou celý blok**: nadpis, větve (0,5 s po 0,07 s), karty (po 0,07 s) i modely – karty nečekají, až na ně návštěvník dojede (`playRise()` v `motion/play-rise.ts`). Sám se hýbe nejvýš 5 s, po najetí myší se natáčí za ní. Větve se měří z layoutu. **Pod 1024 px** nadpis vlevo, karty pod sebou (model vlevo, text vpravo) a větve jako strom vlevo, **pod 640 px** model nad textem. Bez pohybu vše hned nakreslené. |
| **Co pro vás postavíme** (Úvod, hned po úvodní scéně, `HomeOfferComponent`, `home.offer`) | tři odkazy na Služby dělené tenkou linkou: obrázek (snímky 3D modelů Služeb, `assets/images/home/offer/`), název, věta, cena od s DPH; na telefonu řádky s obrázkem vlevo; položka bez názvu nebo ceny se vynechá |
| **Proč pracovat s námi** (O nás, `AboutWhyComponent`, `about_us.why`) | vlevo karta s limetkovým okrajem: hlavní důvod a tři vrstvy systému jako schody, vpravo čtyři důvody s ikonou dělené linkou |
| **Poděkování po odeslání** (Kontakt, Kariéra) | nahradí formulář: nadpis jako formulář, věta a tlačítko, zarovnané vlevo, **bez fajfky**; na Kontaktu stojí nahoře vedle nadpisu stránky a k jeho nadpisu vede čára ze sítě |
| **Detail pozice** (Kariéra) | jeden sloupec: popis, kontakt, pod nimi formulář (640 px) |
| **Kontakt – co napsat a konzultace** (`contact.brief`, `contact.call`) | v levém panelu pod sítí seznam s fajfkami; pod formulářem karta konzultace zdarma, její tlačítko vybere Nový projekt, připraví zprávu (napsanou nepřepíše) a dá do ní kurzor; `/contact?type=<téma>` vybere téma |
| **Kariéra – jak spolupráce vypadá** (`jobs.how`, `jobs.list_cta_*`) | dva sloupce (co čekat / očíslované kroky), pod nimi karta „Nenašli jste svou pozici?“ s tlačítkem na kontakt s tématem Kariéra |
| **Doplňkové bloky Služeb** (`ServicesMoreComponent`, `block`) | nadpis + karty (bez eyebrow): **Ukázky** (jen reference se zaškrtnutým **Zvýraznit na stránce Služby** v administraci – nejvýš 3, při méně kartách jsou vystředěné; karta vede na `/references?project=<id>` – Realizace ten projekt rozbalí, posunou se k němu a dají mu fokus; bez zvýrazněné reference se karty neukážou + citace), **Jak se platí** (ceny a doby jen na polici služeb nahoře, tady se neopakují; karta plateb `prices.pay_*`: velký nadpis, kroky na čárkované čáře, nad každým částka – 0 Kč, u posledního limetkově celá cena; na telefonu čára svisle), **Projektový portál** (`portal`, mezi oběma cestami kroků: tři očíslované body vlevo, vpravo snímek skutečného portálu v rámečku okna se stejnými čísly; na telefonu telefonní snímek bez čísel; bez spodní mezery – čára předchozích kroků končí u horního okraje snímku a čára dalších začíná u spodního (od 1260 px vedle sebe, užší pod sebou); `assets/images/services/portal/` – tmavý vzhled, popisky i ukázková data anglicky pro všechny jazyky webu, vymyšlený klient a projekt), **Monitoring a údržba** (jedna nabídka – aplikace připojená k JS Serverům; body, cena, tlačítko na kontakt), **Časté otázky** (stejný seznam jako na úvodu: 720 px, číslo, otázka, šipka se otočí, odpověď se rozbalí výškou řádku mřížky), **Tým a technologie** (pás přes celou šířku okna s o odstín světlejším grafitem a linkami nahoře a dole; v pozadí velká loga stacku z našich SVG jako masky, 5 %, natočená a oříznutá okrajem, na telefonu jen 2; obsah v šířce stránky: vlevo nadpis, věta, spočítaná čísla „N technologií · N vrstev“ – nikdy psaná v textech, čeština bere tvar pro 5 a víc – a odkaz O nás, vpravo technologie po vrstvách jako řádky tabulky rozsahu – Rozhraní / Backend a API / Data / Provoz a platformy / Monitoring, `services.more.team.layers.*`; v Monitoringu náš produkt JS Servers s limetkovým okrajem a štítkem „vlastní řešení“; vrstva bez popisku se vynechá; loga v čipech jen značka v barvě `--accent`, nápisové logo (iOS) se nezobrazí). Pak vrácená výzva na konci (Realizace / Kontakt). **Nic vymyšleného:** citace, ceny, platby, cena monitoringu a otázky s odpověďmi se ukážou, až budou vyplněné v překladech (`services.more.*`) – prázdné hodnoty se do překladů nedávají (projekt je bere jako chybějící text). **Jedna osa:** obsah všech sekcí Služeb je široký jako stránka (1200 px; `.more` má max-width včetně okrajů, konzultace bez vlastního zúžení, vnitřek pásu technologií také 1200 px), takže tabulka, ukázky, monitoring, konzultace i pás mají stejné levé a pravé okraje; karty konzultace mají stejný vzhled jako ostatní karty stránky (`--surface`, okraj `--border`, radius 16 px, tlačítko podle obsahu). **Rozestupy:** každá sekce stránky má jen spodní mezeru `--section-y` (96 px, na telefonu 64 px), nikdy horní + spodní; dekorativní kouř pod tabulkou rozsahu má v toku nulovou výšku. |
| **Dlaždice v heru** (homepage, `renderTiles`) | klid: vstup `scale 0.3 → 1` postupně (0,07 s), vznášení ±7 px / 6 s, posun za myší až o `depth` px (jen myš; s odletem dlaždice plynule slábne); scroll: dlaždice postupně (p 0,06–0,8) letí do lišty náhledu, zmenší se na čip, narovnají a na konci se prolnou s čipem | jen hero homepage |

### 7.3 Pevná pravidla
1. **Animovat jen `transform` a `opacity`.** Ne `width/height/top/left/margin`, ne
   `box-shadow`, ne `filter: blur`. Stín nebo záře se mění přes `opacity` samostatné vrstvy.
2. **Pohyb vázaný na scroll vždy přes pružinu** (`springValue`, `SCROLL_SMOOTH`), nikdy
   přímo – jinak skáče s kolečkem myši.
3. **`will-change` jen během pohybu** (`WebMotionService.promote()`), v klidu `auto`. Trvale jen
   na náhledu v heru, na marquee a na naklápěných obrázcích (`appScrollEffect="tilt"`) od začátku
   náklonu – jejich odebrání vrstvy v klidu obrázek přerastrovalo a o zlomek pixelu „cuklo“.
4. Nepsat každý snímek CSS proměnné na rodiče sekcí (přepočítává to styly celého podstromu).
   Styly se zapisují přímo na animovaný prvek.
5. Odkrytí se spouští **jednou** (žádné opakování při scrollu zpět), kromě scrubovaných scén.
6. Všechna odkrytí sdílí **jeden observer** (`WebMotionService.whenVisible()`), ne jeden na prvek.
7. Výstup (zmizení) je kratší než vstup.
8. Skrytí před odkrytím nastavují direktivy až v prohlížeči s IntersectionObserverem; bez něj je
   obsah vidět hned. Text rozdělený na slova zůstává celý v DOM (čtečky, vyhledávače).
9. Vše běží mimo Angular zónu (`WebMotionService.outside()`) – snímek scrollu ani animace
   nespouští detekci změn.
10. Dekorativní vrstvy (`aria-hidden`), které leží nad obsahem nebo jsou absolutně přes sekci
   (náhled aplikace v heru, záře, nápověda scrollu), mají `pointer-events: none`. Průhledný box
   jinak zachytí kliknutí a tlačítka pod ním nereagují.

### 7.4 Kolik pohybu na stránku
- **Jeden hlavní moment na stránku.** Na homepage je to připnutý hero, kde se náhled
  aplikace narovná, dlaždice s ikonami do něj přistanou a horizont planety se ztratí do barvy
  stránky (bez barevných klínů vedle náhledu). **Připnutou scénu (pin) má jen homepage.**
- Obsahové stránky (O nás, služby, reference, kariéra, FAQ, znalostní báze, kontakt): maska slov
  u nadpisu stránky (`load`) a nadpisů sekcí, vynoření, skupiny postupně, kresba oddělovačů.
  Volitelně jeden scrollovaný efekt na stránku (dlaždice po řádcích, natočený obrázek, přiblížení).
- **Bez pohybu:** právní stránky (GDPR, obchodní podmínky, cookies), 404, přihlášení (login,
  aktivace účtu, reset hesla) a veřejný formulář objednávky – jen barvy a písma webu.

---

## 8. Přístupnost

- **Omezený pohyb po stupních** (`prefers-reduced-motion: reduce`; pro test emulace v DevTools →
  Rendering → *Emulate CSS media feature prefers-reduced-motion*):
  - *odstranit:* připnutý hero, posuny, náklony, zoomy, masky slov, marquee;
  - *zjemnit:* vše, co by najíždělo, se jen objeví (opacity, 150 ms);
  - *ponechat:* barevné přechody, focus, rozbalení FAQ.
  - Změna nastavení v systému se projeví bez obnovení stránky (`WebMotionService`, posluchač
    `change`): běžící scény hned skočí do konečné pózy, čekající odkrytí se jen rozsvítí.
- **WCAG 2.2.2:** cokoli se samo pohybuje déle než 5 s (marquee, karusel) by mělo mít tlačítko
  pozastavit / spustit. Pás technologií ho na přání vlastníka nemá – zastaví ho jen omezený pohyb.
- Focus: `outline: 2px solid #c6f24e`, `outline-offset: 2px` (u karet `-2px`).
- Kontrast textu min. 4,5 : 1 (kap. 3.2). Dekorace `aria-hidden="true"`.
- Text v DOM zůstává celý i po rozdělení na slova (čtečky ho čtou normálně).

---

## 9. Výkon
- Ověření: v DevTools → Performance při scrollu nesmí být každý snímek fialové „Layout“
  ani zelené „Paint“ (jen „Composite Layers“).
- Velké rozmazání (`filter: blur`) jen na statických vrstvách, nikdy animované.
- `backdrop-filter` jen v headeru (pill, logo, odkazy vpravo) – jinde ne.
- Obrázky WebP, lazy pod zlomem, rozměry v atributech (bez skoku layoutu).

---

## 10. Právní minimum (EU / ČR)
- Žádné načítání z cizích serverů bez souhlasu: písma self-hosted, knihovny přes npm build.
- Budoucí Google recenze stahovat **na serveru** (Laravel, Places API), ne widgetem Googlu
  v prohlížeči; u recenzí uvést, jak se ověřuje jejich původ (pravidla ochrany spotřebitele).
- Footer: firma, sídlo, IČO, **zápis v obchodním rejstříku (oddíl, vložka, soud)** –
  § 435 občanského zákoníku. Spisová značka v nastavení firmy zatím chybí.

---

## 11. Kontrolní seznam pro novou stránku
- [ ] Obsah v `--max-w` 1200 px (text 720 px), okraje `--gutter`.
- [ ] Sekce: 48 px nahoře / dole, hlavička centrovaná, 48 px pod hlavičkou, oddělovač mezi sekcemi.
- [ ] Pozadí `#0b0b0c` + fixní mřížka 60 px / 0.03.
- [ ] Jen tokeny z `theme.css`, žádný nový hex v komponentě.
- [ ] Nadpisy Poppins (H2 2rem / 600), text Source Sans Pro, velikosti podle tabulky 4.1.
- [ ] Malý text ≥ `#909091`.
- [ ] Žádná záře mimo úvod stránky, žádné barevné stíny.
- [ ] Hover jen na klikatelných prvcích ze seznamu 5.5.
- [ ] Dekorace nad obsahem mají `pointer-events: none` – všechna tlačítka a odkazy jdou kliknout.
- [ ] Pohyb podle 7.2 / 7.4, jen `transform` + `opacity`, bez pinu.
- [ ] Funguje s emulací `prefers-reduced-motion: reduce`.
- [ ] Nic se nenačítá z cizích domén.
- [ ] Texty z překladů (`t.*`), komentáře podle šablon v `docs/code_documentation`.
- [ ] Nadpis přes `[appRevealText]`, ne `{{ }}` – host direktivy nesmí mít jiný obsah.
- [ ] Odkazy bez jazyka (`routerLink="/…"`); porovnání adres přes `stripLanguagePrefix()`.
- [ ] Nová veřejná stránka je v `sitemapPaths()` manifestu; 404 / údržba mají `SEO_NOINDEX_DATA`.

---

## 12. Kde co je
| Co | Kde |
|---|---|
| Tokeny barev, `--max-w`, `--gutter`, `--section-y`, `--head-gap`, `--title-gap`, `--heading`, `--text-soft`, `--text-lead`, `--ease-out`, `--ease-in-out` | `apps/web/public/shared-styles/theme.css` |
| Rámec obsahové stránky (hero, mřížka pozadí) | `shared-styles/content-page.css` + `::before` mřížka v každé stránce |
| Pohyb | `apps/web/public/motion/` (kap. 7) |
| Homepage (připnutý hero – desktop i telefon, panel přes hero, kaskáda dlaždic) | `apps/web/public/home/` |
| Screenshoty administrace vložené do SVG (hero, služby) | skripty `erp/tools/images/embed_*.py`, obrázky v `assets/images/{home,services}`; zařízení na Službách (2026-12, varianta C – stejná aplikace ve třech velikostech: telefon, tablet na výšku a monitor vedle sebe, nahoře spojené čárkovanou linkou s tečkami; štítky Mobil / Tablet / Desktop jsou přeložený text pod obrázkem `services.devices.*`, u obrázku nahraného v administraci se skryjí; obrázek staví `erp/tools/images/build_services_devices.py`): tmavá administrace s demo daty jako skeleton (text pod 17 px nahrazený zaoblenými bloky, nadpisy, velká čísla a grafy zůstávají – při zobrazené velikosti by drobný text byl jen pixely) – monitor Přehled systému, notebook Přehled webu, telefon Přehled projektového portálu (`screen-*.webp`), vloží se do `services-main_green.svg` a výsledek `…-final.svg` se zkopíruje přes `services-main.svg` |
| Formulář objednávky portálu (tmavý vzhled webu, vlastní kopie hodnot) | `apps/project-portal/public/order-form/` |
| Přihlášení (tokeny vzhledu webu) | `shared/styles/auth-form.css` |
| Právní stránky, 404 (tmavá varianta webu) | `public/legal/legal-page/`, `public/not-found/` |
