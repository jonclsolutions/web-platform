<!--
  @file README.md
  @path docs/apps/shop/README.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Overview (in Czech) of the application E-shop: what it does, where its code lives,
    its pages, API, tables, permissions, hooks into the core, scheduled jobs and tests.
  @dependencies api/app/Apps/Shop, erp/src/app/apps/shop, api/tests/Apps/Shop
-->

# E-shop

Veřejný e-shop (katalog, detail produktu, košík, pokladna) a jeho správa: produkty a kategorie,
objednávky, zákazníci, dodavatelé (import), způsoby dopravy a platby, kupóny, texty e-shopu,
přehledy a log.

## Kde je kód

| Část | Cesta |
|---|---|
| API | `api/app/Apps/Shop` (manifest `ShopApp.php`, `routes.php`, `config.php`) |
| Frontend | `erp/src/app/apps/shop` (manifest `shop.app.ts`, `admin/`, `public/`, `shared/`) |
| Testy | `api/tests/Apps/Shop`, specy vedle kódu v `erp/src/app/apps/shop` |
| Manuál administrace | `api/app/Apps/Shop/Resources/knowledge-base` |

## Stránky

| Administrace (`/admin/shop/…`) | Veřejně |
|---|---|
| `dashboard`, `welcome-page`, `products`, `categories`, `orders`, `withdrawals`, `customers`, `suppliers`, `shipping-methods`, `payment-methods`, `sales-settings` (měny, DPH podle země), `coupons`, `edit-eshop` (texty), `logs` | `/shop`, `/shop/catalog`, `/shop/products/:slugOrId`, `/shop/cart`, `/shop/checkout`, `/shop/withdrawal` (odstoupení od smlouvy, i při údržbě), `/shop/maintenance` (s jazykem v adrese) |

## API, data, oprávnění

- API: `shop/…` (administrace), `shop/public/…` a `shop/checkout/…` (výloha, pokladna, kupóny).
- Tabulky `shop_*`: produkty (ceny, varianty, obrázky, kategorie), objednávky a položky,
  platby a jejich log, zákazníci, kupóny, dodavatelé, doprava, platební metody, odstoupení od smlouvy, nastavení, log.
- Oprávnění: `view-eshop` (záložka), `shop-view-dashboard`, `shop-view-reports`,
  `shop-view-logs`, `shop-set-maintenance-mode`, `shop-<stránka>-view|create|update|delete`
  (produkty, kategorie, zákazníci, objednávky, dodavatelé, doprava, kupóny), platební metody
  `-view` / `-update`, `shop-edit-eshop-view` / `-update`, `shop-welcome-page-view`.
- Klíče platebních bran (`shop_payment_methods.config`) jsou v databázi zašifrované klíčem `APP_KEY`
  (cast `encrypted:array`): API vrací jen `config_set`, log a historie jen to, že se změnily. Po
  výměně `APP_KEY` je nutné je zadat znovu.
- Cenu objednávky počítá jen API: `Services/OrderPricing` (košík) a `Support/OrderTotals` (částky a DPH
  podle sazeb; doprava a poplatek se dělí podle ceny zboží). Pokladna i formulář objednávky ji jen
  zobrazují – `POST shop/checkout/quote` a `POST shop/orders/quote` nic neukládají.
- Co jde s čím kombinovat, určuje `ShopShippingMethod::allowsPayment()`, poplatek
  `ShopPaymentMethod::feeWith()` (jen dobírka a hotovost), zboží kupónu `Support/CouponScope`.
- **Měny** (`Support/Currencies`): základní je EUR (sloupce `*_eur_*`, `base_price`, `price`, `discount_value`),
  ceny v ostatních měnách se vyplňují ručně do `currency_prices` - žádný kurz. Zapnuté měny a výchozí měna jsou
  v `shop_site_settings`; výloha posílá `currency`, API vrací a počítá jen v ní. Co v měně cenu nemá, se
  nenabízí; varianta bez ceny má cenu produktu. Objednávka má měnu uloženou, tržby a útrata se nesčítají přes měny.
- **DPH podle země** (`Support/CountryVat`, režim OSS): vypnuté = česká sazba zboží. Zapnuté = sazba země
  doručení (`shop_site_settings.vat_rates`, jinak základní sazby z `CountryVat::STANDARD`, stav 12/2026); cena
  s DPH se nemění. Objednávka si pamatuje `vat_country`; sazby změní jen úprava země nebo dopravy. Osobní odběr
  = česká DPH. Prodej firmám s DIČ jiné země (přenesení daně) se neřeší. Prodeje do EU proti limitu
  10 000 EUR počítá `Services/SalesAbroad`. Doručuje se jen do EU (`Support/DeliveryCountries::EU`).
- Kusy na skladě mění jen `Support/Stock` – vždy o rozdíl a nikdy pod nulu.
- Napojení na core (`ShopApp`): údržba, retence, kalendář, upozornění, historie záznamů,
  texty po jazycích, sitemap, plánovaná úloha `shop:unpaid-orders` (nezaplacené objednávky).
- Objednávky a zákazníci se retencí nemažou (účetnictví), vyřízená odstoupení od smlouvy ano
  (`shop_withdrawals`, výchozí 3 roky); simulace platby jen se
  `SHOP_PAYMENT_SIMULATION=true` (nikdy v produkci).

## Další dokumenty

- [docs/api/public-translations.md](../../api/public-translations.md) – texty veřejných stránek
- [docs/security.md](../../security.md) – bezpečnost a GDPR platformy
