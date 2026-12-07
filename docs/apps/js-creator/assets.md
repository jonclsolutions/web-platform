<!--
  @file assets.md
  @path docs/apps/js-creator/assets.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Guide (in Czech) of the static files of JS Creator in
  erp/src/app/apps/js-creator/admin/assets/: the curated font set and the icon set. They are
  copied to `assets/apps/js-creator/admin/assets/` by the glob `*/admin/assets/**` of
  angular.json, so they leave together with the application.
-->

# JS Creator – písma a ikony

Soubory leží v `erp/src/app/apps/js-creator/admin/assets/` a všechny se servírují z domény
instalace. Nic se nenačítá z CDN (Google Fonts z jejich serverů by posílaly IP adresu každého
uživatele do USA – GDPR).

## `fonts/` – vybraná sada písem

| Co | Hodnota |
|---|---|
| Rodiny | 25, seznam v `fonts/fonts.json` (rodina, kategorie, řezy, soubory, zdrojový balíček) |
| Řezy | váhy 400 a 700 (normální); Bebas Neue a Anton jen 400 |
| Soubory | WOFF2 podmnožin `latin` + `latin-ext` s jejich `unicode-range` – prohlížeč načte jen tu podmnožinu, kterou text potřebuje |
| Zdroj | npm balíčky `@fontsource/<rodina>` (verze v `fonts.json`) – soubory Google Fonts, hostované u nás |
| Licence | SIL Open Font License 1.1 – `fonts/<rodina>/OFL.txt` musí zůstat vedle souborů |
| Čeština | u každého řezu je ověřené, že obsahuje `ěščřžýáíéůúňťď` (velká i malá) – Lato neprošlo a nahradil ho Fira Sans |

Přidání rodiny: z `@fontsource/<rodina>` vezmi woff2 soubory `latin` a `latin-ext` potřebných vah,
jeho `LICENSE` zkopíruj jako `OFL.txt` (jen písma s licencí OFL / Apache 2.0), ověř české znaky
(např. fontTools) a rodinu přidej do `fonts.json` s `unicode-range` obou podmnožin (`unicode.json`
balíčku).

## `icons/` – sada ikon

`icons/icons.json` obsahuje 182 ikon [Lucide](https://lucide.dev) (`lucide-static`, verze
v souboru) jako seznamy prvků (`path`, `circle`, `line`, `polyline`, `polygon`, `rect` s jejich
atributy, viewBox 0 0 24 24, obrysové ikony). Licence ISC – `icons/LICENSE.txt` musí zůstat vedle
souboru. Žádná loga značek (sociální sítě jsou ochranné známky): uživatel, který nějaké smí
použít, ho nahraje do knihovny jako obrázek.
