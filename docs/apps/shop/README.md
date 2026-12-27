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
| Zkušební data | `php artisan demo:shop --parts` naplní lokálně všechny tabulky, `--remove` je smaže ([setup.md](../../setup.md#ukázková-data)) |
| Testy | `api/tests/Apps/Shop`, specy vedle kódu v `erp/src/app/apps/shop` |
| Manuál administrace | `api/app/Apps/Shop/Resources/knowledge-base` (stránka ke každé stránce administrace a průvodce `shop-start`, `shop-work`, `shop-buyer`; nové upozornění, krok objednávky nebo e-mail doplňte i tam, hlídá `ManualTest`) |

## Stránky

| Administrace (`/admin/shop/…`) | Veřejně |
|---|---|
| `dashboard`, `kind` (typ e-shopu: zapnuté části, plátce DPH), `welcome-page`, `products`, `categories`, `attributes` (vlastnosti variant), `stock` (stav skladu, příjem, opravy), `stock-movements`, `purchase-orders` (objednávky u dodavatelů), `stocktakes` (inventury), `warehouses` (sklady a prodejny), `orders`, `invoices` (faktury), `withdrawals`, `complaints` (reklamace), `customers`, `suppliers`, `shipping-methods`, `payment-methods`, `sales-settings` (měny, DPH podle země), `coupons`, `edit-eshop` (texty), `logs` | `/shop`, `/shop/catalog`, `/shop/products/:slugOrId`, `/shop/cart`, `/shop/checkout`, `/shop/order/:number` (stránka objednávky pro zákazníka, i při údržbě), `/shop/withdrawal` (odstoupení od smlouvy, i při údržbě), `/shop/maintenance` (s jazykem v adrese) |

## API, data, oprávnění

- API: `shop/…` (administrace), `shop/public/…` a `shop/checkout/…` (výloha, pokladna, kupóny).
- Tabulky `shop_*`: produkty (ceny, varianty, obrázky, kategorie), objednávky a položky,
  platby a jejich log, zákazníci, kupóny, dodavatelé, doprava, platební metody, odstoupení od smlouvy, reklamace, skladové pohyby, objednávky u dodavatelů, inventury, faktury, nastavení, log.
- Oprávnění: `view-eshop` (záložka), `shop-view-dashboard`, `shop-view-reports`,
  `shop-view-logs`, `shop-set-maintenance-mode`, `shop-<stránka>-view|create|update|delete`
  (produkty, kategorie, zákazníci, objednávky, dodavatelé, doprava, kupóny), platební metody
  a sklad (`shop-stock-…`) a objednávky u dodavatelů (`shop-purchases-…`) `-view` / `-update`, `shop-edit-eshop-view` / `-update`, `shop-welcome-page-view`.
- Trvalé smazání, vysypání koše, anonymizace a sloučení zákazníků: navíc `shop-delete-permanently` a potvrzení heslem
  (middleware `shop.permanent` na celé administraci, `GuardPermanentDeletion`). Nákupní ceny: `shop-costs-view` (`PurchasePrices`);
  objednávky u dodavatelů je ukazují svým oprávněním. Obě nová oprávnění má jen sysadmin, ostatním rolím se přidají ručně.
- Veřejné API vrací jen pole, která e-shop zobrazuje (`publicFields()` v resources), pokladna `PlacedOrderResource` – nikdy ne záznam
  zákazníka, ke kterému se objednávka přiřadila podle e-mailu.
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
- **Sklad**: `stock_quantity` jsou kusy k prodeji (objednávka je odečte hned), kusy ve skladu = k prodeji
  + objednávky, které ještě neodešly (`Services/StockOverview`). Mění je jen `Support/Stock` – vždy o rozdíl,
  nikdy pod nulu a se zápisem do `shop_stock_movements` (pohyb se nikdy nemění ani nemaže). Kde kusy leží, drží `Support/StockPlaces`; přesun i oprava v jednom skladu se poměřuje s jeho kusy, ne s celkem.
  Kusy se vracejí i zboží v koši. Smazání varianty je odepíše (`removed`), obnovení vrátí (`restored`); variantu proto mažte jen přes
  `Stock::deleteVariant()`. Příjem většího počtu, než byl objednán, chce `over_confirmed` (409 `SHOP_PURCHASE_OVER`).
- **EAN** (`Support/Ean`, sloupec `ean` u produktu a varianty): kontrolní číslice a jeden kód = jedno zboží mimo koš. Čtečka: `admin/shared/scan.ts` (i česká klávesnice)
  a pole `app-scan-field` v příjmu, inventuře a při odeslání.
- **Peníze objednávky** (`ShopOrder::countMoney()`, `countRefund()`): `paid_amount` = přijato, `refunded_amount` = vráceno, `amount_due` = rozdíl po
  změně ceny zaplacené objednávky (kladný doplácí zákazník, záporný vrací e-shop). Vyrovná ho krok `settle`, u platby online vrácení přes bránu.
  Tržby nástěnky = přijato − vráceno. Uložení nové ceny API odmítne 409 `SHOP_ORDER_UNUSUAL` (`paid_amount`, `amount_due`), dokud ji správce nepotvrdí.
  Peníze vrácené před snížením ceny se do rozdílu započítají (`refundsBeyondPrice()`, vypne `count_refund: false`). Zrušená nebo vrácená
  zaplacená objednávka čeká v `toSettle()`, dokud se peníze nevrátí nebo krok `close_money` nenastaví `money_settled_at`. Ukončená objednávka
  má místo čekající platby `unpaid`, znovu otevřená zase `pending`.
- **Odmítnutí s kódem:** pravidla e-shopu vyhazuje `Support/Refusal::because()` (422 + `error_code`), text má administrace v `data-handler.codes`.
- **První varianty** převezmou kusy i řádky objednávek, nákupů a inventur bez varianty (`Stock::giveLinesToVariant()`, `orders_variant`); nerozdělené
  kusy chtějí `split_confirmed` (409 `SHOP_STOCK_SPLIT`). Kusy u smazané varianty hlásí `shop_stock_stranded`.
- Smazání zaplacené nebo odeslané objednávky chce `confirmed` (409 `SHOP_ORDER_DELETE_KEPT`), vyřízení odstoupení bez vrácených peněz
  `money_confirmed` (409 `SHOP_WITHDRAWAL_MONEY`).
- Objednávku, od které zákazník odstoupil, krok `ship` odešle jen s `withdrawn_confirmed`; hromadný krok ji vynechá (`refused[].reason`).
- **Potvrzené nezaplacené objednávky** (převod i platba online, `ShopOrder::scopeHeldUnpaid()`) systém neruší, jen hlásí (menu, nástěnka,
  `?preset=held_unpaid`). Stejně hlásí odeslané bez peněz (`scopeSentUnpaid()`, `?preset=sent_unpaid`, dny `sent_unpaid_days_cod` = 14
  a `sent_unpaid_days` = 7, 0 = vypnuto). Lhůty běží od `COALESCE(payment_method_changed_at, created_at)` (`UnpaidOrders::SINCE`).
- **Kolik se má zaplatit** říká jen `ShopOrder::amountToPay()`: celá cena nezaplacené, nebo doplatek zaplacené objednávky. Drží se ho stránka
  objednávky, QR kód, platební stránka i e-mail. Upravenou objednávku posílá `ShopOrderConfirmation(updated: true)`: po změně platby zákazníkem
  vždy, po úpravě správcem s `send_confirmation`.
- Odstoupení bez objednávky přiřadí správce polem `linked_order` (422 `SHOP_WITHDRAWAL_ORDER`), číslo od zákazníka zůstává. Anonymizace zákazníka
  s nedokončenou objednávkou chce `confirmed` (409 `SHOP_CUSTOMER_OPEN_ORDERS`).
- Dopravu použitou v objednávce nejde trvale smazat (`SHOP_SHIPPING_USED`); objednávka si ji čte i z koše.
- **Oprava stavu ve formuláři** (`OrderProgress::unusual()`): neobvyklou změnu API odmítne 409 `SHOP_ORDER_UNUSUAL` s výčtem `changes`, dokud nepřijde
  `unusual_confirmed`. Potvrzené změny jsou v logu e-shopu.
- **Vychystání** (`Services/OrderPacking`, `POST shop/orders/packing {ids}`): čekající kusy s kódy a stav `ready / unpaid / withdrawn / nothing`. Seznam a balicí
  listy skládá `orders/packing.models.ts`, popisky listu jsou z e-mailů v jazyce objednávky. Kontrola čtečkou je v `order-step-modal`.
- **Kusy objednávek** (`Services/OrderStock`): řádek objednávky si pamatuje, kolik kusů se vrátilo (`restocked_quantity`)
  a kolik se odepsalo (`discarded_quantity`); zbytek objednávka drží. Zrušení nebo smazání objednávky, která
  neodešla, kusy uvolní; odeslané zboží se vrací jen příjmem vratky (`POST shop/orders/{id}/return`).
- **Průběh objednávky** (`Services/OrderProgress`): kroky a co je teď možné určuje API (`steps`, `POST shop/orders/{id}/advance`), e-mail
  zákazníkovi (`Mail/ShopOrderProgress`) jen podle volby u kroku. Víc objednávek najednou: `POST shop/orders/advance` (`OrderProgress::BULK`, nejvýš 100,
  každá zvlášť; nemožné vrátí v `refused`). Data `paid_at`, `shipped_at`, `delivered_at` doplňuje model podle stavu.
  Formulář posílá `opened_at` – mezitím změněná objednávka se neuloží (409). Zaplacená nebo odeslaná objednávka se nedá trvale smazat.
  **Odeslání po částech** (`Services/OrderParcels`, `shop_shipments`, `shop_shipment_items`): krok `ship` s `items` [{id, quantity}] založí zásilku a objednávka zůstane
  `processing` (`partly_sent`), poslední zásilka ji odešle. Objednávka odeslaná najednou zásilku nemá, číslo je v `tracking_number`. Číslo zásilky mění
  `PUT shop/orders/{id}/shipments/{shipment}`, omyl ruší `DELETE`. Kusy v zásilce se nepočítají do skladu, zrušení vrátí jen neodeslané (`OrderStock`).
  `customer_note` = vzkaz z pokladny, `notes` = interní poznámka (veřejné odpovědi ji nevrací).
- **Stránka objednávky** (`/shop/order/<číslo>#<klíč>`, `POST shop/public/orders/{number}`): klíč je HMAC z `APP_KEY` (`ShopOrder::accessKey()`),
  neukládá se a do logů serverů se nedostane (část adresy za `#`, v dotazu tělo). Platí 24 měsíců; výměna `APP_KEY` odkazy zneplatní.
- **QR platba** (`Support/PaymentQr`, knihovna `bacon/bacon-qr-code`): CZK na český účet = SPD 1.0 (ČBA), EUR = EPC069-12 verze 002,
  jiné měny nic. Na stránce objednávky jako `payment_qr` (data URI), v e-mailech jako vložený obrázek. `Support/BankAccount` hlídá IBAN
  a české číslo účtu (modulo 11). Způsob platby, kterým nejde zaplatit, se nezapne ani nenabídne (`ShopPaymentMethod::problem()`, `offered()`).
- **Číslo objednávky** (`ShopOrder::generateOrderNumber()`): řada `shop_number_series` po měsících, řádek zůstává zamčený do konce transakce.
  **Dvojí odeslání** pokladny: `checkout_key` (UUID z prohlížeče, unikátní) – druhý požadavek dostane objednávku prvního (200).
- **Platba kartou** (`Services/OnlinePayments`, `Support/StripeClient`, tabulky `shop_payments`, `shop_payment_logs`): stránka Stripe Checkout.
  `POST shop/public/orders/{number}/pay` ji otevře, zákazník se vrátí na stránku objednávky s tokenem platby (`?payment=`, platí 25 hodin, v databázi jen
  otisk). Zaplaceno zapíše jen odpověď Stripe (`sync()`): po zprávě `POST shop/webhooks/stripe` (podpis HMAC, 5 minut), po návratu zákazníka
  a z úlohy `shop:sync-payments` (každých 10 minut). Zrušení, zaplacení jinak nebo změna ceny otevřenou stránku zavře (`Jobs/CloseOnlinePayments`).
  **Vrácení peněz** (`Services/OnlineRefunds`, `shop_payment_refunds`, `POST shop/orders/{id}/payments/{payment}/refund`): právo
  `shop-payments-refund` a potvrzení heslem. Vrácení se nejdřív zapíše a posílá se s vlastním klíčem, takže se po ztracené odpovědi
  peníze nevrátí dvakrát. Vrácení a spory ze Stripe přijdou zprávou.
  Klíče jsou zašifrované v `shop_payment_methods.config` a API je nevrací; vyplňují se v administraci. Místní zkouška zpráv:
  `stripe listen --forward-to https://localhost:<port>/api/shop/webhooks/stripe --skip-verify`. `SHOP_STRIPE_URL` jen pro testy s náhradou.
- **Dokumenty objednávky** (`Support/OrderDocuments`): bez zveřejněných podmínek a zásad ochrany údajů API objednávku odmítne
  (`SHOP_DOCUMENTS_MISSING`, `orders_open` v `checkout/quote`). Potvrzení (`emails/partials/contract`) nese celé odsouhlasené znění podmínek
  (podle `terms_hash`) a u spotřebitele vzorový formulář pro odstoupení (nařízení vlády č. 29/2023 Sb.).
- **Bezpečnost výrobků** (GPSR, nařízení EU 2023/988 čl. 19): výrobci `shop_manufacturers` (`ShopManufacturerController`, práva `shop-products-*`)
  s odpovědnou osobou v EU, u produktu `manufacturer_id`, `model_type`, `safety_info`, `gpsr_exempt`. Aktivní zboží bez výrobce hlásí
  upozornění `shop_safety_missing` (`ShopProduct::withoutSafetyData()`), prodej se neblokuje.
- **Oznámení o zákonné záruce** (prováděcí nařízení (EU) 2025/1960): oficiální obrázek nahraje admin do slotu `product.legal_guarantee`
  (Texty e-shopu → Média), ukazuje ho `app-legal-guarantee` u zboží a v pokladně. Neořezává se a ukládá se bezeztrátově.
- **Přístupnost** (WCAG 2.1 AA): pole mají popisky a propojené chyby (`aria-describedby`), po chybě se kurzor přesune do prvního špatného pole.
- **Překlady zboží:** český text je ve svém sloupci, ostatní jazyky ve sloupci `translations` (pole → jazyk → text, `HasTranslations`; produkty,
  varianty, kategorie, doprava, platby). Veřejné API bere jazyk z `lang` (`Support/ShopLanguage`), co chybí, vrátí česky. Řádek objednávky má české
  názvy a `buyer_*_name` v jazyce objednávky. Texty e-shopu samotné se dodávají česky a anglicky: `resources/translations/shop/{cz,en}.json`,
  názvy stránek (`page_titles.php`) a e-maily objednávek (`ShopOrderEmailTemplate::DEFAULTS`, `ENGLISH`). Nový text se píše do obou jazyků (hlídají testy). Chybějící překlady nebrání zapnutí jazyka, jen je hlásí `shop_products_untranslated`.
- **Výloha:** nabízí se jen `ShopProduct::onSale()` (aktivní, s cenou, v kategorii, která je i se všemi nadřazenými zapnutá) – stejně v katalogu,
  detailu, pokladně i sitemapě. Cena v katalogu, filtr i řazení používají jeden výraz `Support/ListPrice` (nejnižší cena variant skladem).
  Výběr v katalogu je v adrese (`?search=&category=&sort=&page=`). Údaje produktu pro vyhledávače: `SeoService.describePage()`.
- Obrázky produktu, varianty a kategorie: soubor nad limit API (5 MB) nabídne administrace zmenšit v prohlížeči (`core/services/image-files.service.ts`,
  `shared/utils/shrink-image.ts`: do 2400 px, bez metadat, originál do 50 MB). Bez souhlasu se nic nevloží; limit API se nemění.
- Úprava produktu: jeden formulář se záložkami (základní údaje, varianty, obrázky) a jedním uložením. Slug bez hodnoty tvoří API
  (`ShopProduct::uniqueSlug()`), cenu bez DPH dopočítá `filterPriceData()`. Soubory obrázků se mažou až po potvrzení transakce; smazaná
  varianta si je nechá a vrátí ji `POST shop/products/{id}/variants/{variantId}/restore`. Produkt z objednávky nejde trvale smazat
  (`SHOP_PRODUCT_SOLD`), vysypání koše ho přeskočí.
- Souběžná úprava produktu: detail vrací `edit_version` (`ShopProduct::editVersion()`, otisk upravovaných hodnot bez skladu), uložení se starším
  otiskem API odmítne 409 `SHOP_PRODUCT_CHANGED`. Rozepsaný formulář produktu a objednávky chrání `admin/shared/unsaved.ts`,
  okna s formulářem direktiva `asksUnsaved`. Kupóny, dopravu, platby, kategorie, zákazníky, dodavatele a výrobce hlídá stejně obecné
  `HasEditVersion` + `RefusesStaleEdit` (409 `RECORD_CHANGED`).
- Varianta s jinou cenou v eurech než produkt a bez ceny v zobrazené měně se v ní prodá za cenu produktu. Formulář se před uložením zeptá,
  zboží vypíše předvolba `variant_price_missing` a upozornění `shop_variant_price_missing` (`ShopProduct::variantPriceMissing()`).
- Fotky zboží ukládá jen `Services/ProductImages` (`Support/ShopImage`: WebP do 1600 px, bez EXIF, soubor `p-<uuid>.webp`). Starší fotky převádí
  noční úloha `shop:convert-images`; ručně ji spustíte `php artisan shop:convert-images --limit=1000`.
- E-mail o nové objednávce (`Mail/ShopNewOrder`, `shop_site_settings.new_order_email`) je vypnutý, dokud ho správce nevyplní v Nastavení prodeje.
  Neobsahuje údaje zákazníka, jen číslo, částku a odkaz do administrace.
- Lhůta pro vrácení peněz po odstoupení: `ShopWithdrawal::scopeDue()` (4 dny před koncem), upozornění `shop_withdrawals_due`, událost `withdrawal_refund`.
- Moduly a akce v logu: nový modul nebo akci doplňte do `shop-logs.config.ts` a textů, hlídá to `ShopLogTest`.
- Zákazník na stránce objednávky (`Services/BuyerOrder`): `POST shop/public/orders/{number}/cancel` (stav `pending`/`confirmed`, bez zásilky) vrátí
  zboží, kupón a online platbu; co se nevrátí samo, je v `ShopOrder::scopeToSettle()`. `POST …/payment-method` změní platbu nezaplacené přijaté
  objednávky, lhůta online platby běží od `payment_method_changed_at` (`UnpaidOrders::payOnlineBy()`).
- Košík při otevření načte ceny a sklad (`CartService.refresh()`) a vypíše změny; zboží, které nejde objednat, zablokuje pokračování.
- Veřejné hledání: každé slovo zvlášť, tvary slov dělá `WordSearch::beginnings()` (bez slovníku, jen konce slov). Kategorie jsou samostatné stránky pro
  vyhledávače (`/shop/catalog?category=…`, kanonická adresa přes `PageSeo.query`) a jsou v mapě webu.
- Zaokrouhlení hotovosti: `ShopPaymentMethod::rounds()` (jen CZK, sloupec `rounds_cash`), rozdíl je `shop_orders.rounding_amount` a do základu DPH se
  nepočítá (`OrderTotals::of()`).
- Měrná cena: `shop_products.unit_code` + `unit_quantity` (varianta může mít vlastní obsah), jednotky `Support/UnitPrice`; cenu počítá e-shop
  (`public/components/unit-price.ts`).
- Dřívější adresy produktů a kategorií (`HasOldSlugs`) jsou v `shop_product_old_slugs` a `shop_category_old_slugs`; stránka se přesune na současnou.
  Seznam zboží vrací `meta.category` = současná adresa kategorie, `null` = taková v nabídce není (hláška, noindex). Stránka za koncem seznamu
  přejde na poslední.
- Hledání: `sort_by=match` řadí podle shody (název a kód, varianty, popis; `sortByMatch()`), spojky a předložky vynechá `WordSearch::words()`.
- Zboží, které teď nejde objednat ani po jednom kusu, má v pokladně řádek za 0 a nepočítá se do dopravy zdarma ani do kupónu (`OrderPricing`).
- Kopie produktu: `POST shop/products/{id}/copy` (`Services/ProductCopy`, právo `shop-products-create`).
- Kategorie: adresa (`slug`) je jedinečná v celém e-shopu, tvoří ji API (`HasUniqueSlug`) a katalog se jí otevírá (`/shop?category=hrnky`,
  starší odkazy s ID fungují dál). Pořadí na úrovni mění `after_id` při uložení (`ShopCategory::placeAfter()`). Kolik zboží zmizí s vypnutou
  kategorií říká `GET shop/categories/{id}/goods-only-here`. Obrázek: `POST` / `DELETE shop/categories/{id}/image` (`CategoryImage`: WebP do 480 px bez
  metadat, veřejný disk `categories/`); dlaždice v katalogu se ukážou, když má obrázek aspoň jedna kategorie úrovně. `PATCH shop/products/{id}/category` bez `category_id` hlavní kategorii nemění.
- **Vlastnosti variant** (`shop_attributes`, `shop_attribute_values`, `GET/POST/PUT/DELETE shop/attributes`, práva produktů): varianta má nejvýš tři hodnoty
  (`attribute_value_1_id` až `_3_id`), každou z jiné vlastnosti; ve formuláři produktu `attribute_value_ids` (chybí = beze změny, prázdné = žádné), v odpovědi
  `options`. Použitou hodnotu nejde smazat (`SHOP_ATTRIBUTE_USED`). Filtr v katalogu: `GET shop/public/attributes` a `values=3,7` u zboží – hodnoty jedné
  vlastnosti platí jako „nebo“, různé vlastnosti musí mít jedna a tatáž varianta.
- Pokladna: osobní odběr (`shipping_type = store`) nechce ani neukládá adresu, výjimkou je firma (`ShopShippingMethod::needsAddress()`).
  Telefon má jeden tvar s předvolbou (`Support/Phone`, v prohlížeči `shared/phone.ts`); starší číslo zůstane, dokud ho někdo nezmění.
  Rozepsaný formulář je v `sessionStorage` (`shop_checkout_form`, jen v dané záložce, bez souhlasu, po objednávce se smaže).
- Fakturační adresa (`billing_*`) je vyplněná, jen když je jiná než doručovací. Obě vrací `ShopOrder::addresses()`; u osobního odběru
  je adresa firmy fakturační. DPH se dál řídí zemí doručení.
- Prohlášení o přístupnosti: typ právního dokumentu `accessibility` (Core → Právní dokumenty), stránka `/shop/accessibility`. Odkaz v patičce
  a v mapě stránek je jen po vydání (`shop/public/status.accessibility_statement`). Dokument je nepovinný (`LegalDocumentsMissing::OPTIONAL`).
- Slevy (§ 12a zákona o ochraně spotřebitele): `sale_*` u ceny produktu a varianty, platnost v UTC (`sale_to` = první okamžik bez slevy). Cenu pro
  zákazníka vrací `ShopProductPrice::withVatIn()`, v katalogu totéž počítá SQL v `ListPrice`. Každá nabízená cena je v `shop_price_log`
  (`Services/SalePrices`), nejnižší cena za 30 dní se počítá při uložení do `sale_reference`. U postupně rostoucí slevy platí 30 dní před prvním krokem.
- Košík: `localStorage` (`shop_cart`) sdílejí záložky přes událost `storage`. Strop kusů jedné položky je `shop_site_settings.max_per_item`
  (problém řádku `over_limit`), řádek ceny vrací `available` = kolik kusů jde teď objednat.
- Kupón: `max_usage_per_customer` počítá objednávky stejného e-mailu bez zrušených (`ShopCoupon::isUsedUpBy()`), ověřuje se až při odeslání
  objednávky (náhled ceny e-mail nezná a neprozradí, že někdo kupón použil); odmítnutí je `SHOP_COUPON_REFUSED` s `reason`.
- Hmotnost: `weight` (kg) u produktu a varianty (NULL = produkt), `OrderPricing::weight()` × `ShopShippingMethod::carries()`.
- IČO: české a slovenské má kontrolní číslici (`CompanyIds::icoRules()`, v prohlížeči `shared/company-ids.ts`), uložené se znovu neodmítá.
  Sloupec `shop_shipping_methods.logo_path` se nepoužívá.
- Formulář objednávky v administraci bere způsoby dopravy, platby a kupóny z `GET shop/orders/form-options` (stačí `shop-orders-view`), zboží
  hledá přes `GET shop/orders/goods?search=` (20 produktů). Celý katalog se do oken nenačítá: pole `admin/shared/goods-picker` hledá přes API i v
  příjmu zboží (`shop/stock?search=`), čtečka se ptá na přesný kód (`shop/stock?code=`). Hledání po slovech dělá `Support/WordSearch`.
- Jazyk ruční objednávky (`lang`) je zvolený, jinak podle poslední objednávky zákazníka (`ShopOrder::languageOf()`); změna přepíše názvy zboží pro
  kupujícího.
- Použití kupónu bere pokladna
  i administrace přes `ShopCoupon::claimUse()`; e-maily se ukládají malými písmeny. Potvrzení ruční objednávky se posílá jen s `send_confirmation`.
- **Reklamace** (`ShopComplaintController`, tabulka `shop_complaints`): lhůta 30 dnů od uplatnění (`ShopComplaint::DAYS`), delší jen po dohodě; potvrzení
  o přijetí a vyřízení `Mail/ShopComplaintMail` (§ 19 zákona o ochraně spotřebitele). Upozornění 7 dnů před koncem, poslední den v kalendáři. Výmaz
  zákazníka: vyřízené přijdou o telefon a poznámku, otevřená drží údaje objednávky.
- **Objednávky u dodavatelů** (`Services/Purchasing`, tabulky `shop_purchase_orders`, `shop_purchase_order_items`): návrh = zboží dodavatele, kde
  prodejné kusy + kusy na cestě ≤ limit upozornění, do dvojnásobku limitu a nejméně `supplier_min_quantity`. Zboží jde měnit jen v konceptu;
  příjem je pohyb `receipt` s číslem objednávky. Kusy na cestě počítá `StockOverview` (`on_the_way`). Čísla dokladů: `Support/NumberSeries`.
- **Inventura** (`Services/Stocktaking`, tabulky `shop_stocktakes`, `shop_stocktake_items`): očekávaný stav se bere v okamžiku zápisu
  počtu, takže se může dál prodávat; rozdíly se zapíšou až uzavřením jako pohyb `inventory`. Otevřená smí být jen jedna.
- Nezaplacené objednávky (`shop:unpaid-orders`): převod ve dnech, platba online v hodinách, dobírka a hotovost nikdy.
- Napojení na core (`ShopApp`): údržba, retence, kalendář, upozornění, historie záznamů,
  texty po jazycích, sitemap, plánované úlohy `shop:unpaid-orders` (nezaplacené objednávky) `shop:sync-payments` (nedokončené platby kartou), `shop:invoices` (doklady, každých 5 minut), `shop:low-stock` (e-mail o docházejícím zboží, 7:00), `shop:cart-reminders` (připomínky nedokončených nákupů, každých 30 minut), `shop:convert-images` (převod starších fotek zboží).
- **Osobní údaje** (`ShopRetentionSource`): objednávka se nikdy nemaže, `ShopOrder::anonymize()` z ní odstraní osobní údaje – zrušené nezaplacené
  (`shop_unpaid_orders`, 180 dní), ostatní (`shop_orders`, 10 let od konce roku). Zákazník bez objednávky s osobními údaji se smaže nebo
  anonymizuje (`shop_customers`, 365 dní), vyřízená odstoupení a reklamace se mažou (`shop_withdrawals`, `shop_complaints`, 3 roky). Po výmazu zákazníka přijdou vyřízené
  objednávky o telefon a poznámky (`ShopOrder::dropExtraContact()`, i denně). Export pro zákazníka: `POST shop/customers/{id}/export-data`.
- Sloučení zákazníků (`CustomerMerge`): `GET shop/customers/{id}/merge-candidates`, `POST shop/customers/{id}/merge` `{customer_id}`. Druhý záznam se smaže,
  jeho e-mail zůstane v `shop_customer_emails`. Zákazníka podle e-mailu hledá všude `ShopCustomer::ofEmail()`, nikdy přímý dotaz na `email`.
- Simulace platby jen se
  `SHOP_PAYMENT_SIMULATION=true` (nikdy v produkci).

### Typ e-shopu a zapnuté části

- Stránka `kind`, API `GET / PUT shop/settings/kind` (oprávnění `shop-sales-settings-view|update`), pravidla v `Support/ShopFeatures.php`:
  části (`PAGES` = jejich stránky administrace) a připravené typy (`PRESETS`). V `shop_site_settings.switched_off` jsou vypnuté části,
  prázdné = zapnuté je vše.
- Vypnutá část: manifest vrátí její stránky (`ShopApp::switchedOffPages()`), jádro je vynechá z menu, vyhledávání, dlaždic i manuálu a
  adresa stránky vede na začátek e-shopu. Endpointy odpovídají 404 (middleware `app.page:shop,<stránka>`). Formuláře se ptají
  `ShopFeaturesService.on('<stránka>')`. Data zůstávají.
- Část, na které něco závisí (`ShopFeatures::uses()`), vypnout nejde: 422 `SHOP_FEATURE_USED`. Kupóny vypnout jde vždy.
- Bez části `manufacturers` je výrobcem obchod sám: `ShopManufacturer::own()` (`is_own`), jméno, adresa a kontakt se vždy čtou z firemního profilu.
- Neplátce DPH (`is_vat_payer = false`): `CountryVat` vrací sazbu 0, výloha neposílá cenu bez DPH, objednávka si pamatuje `without_vat`
  a zůstane tak i po registraci k DPH. Texty pro neplátce mají klíč s koncovkou `_no_vat`, e-mail `label_total_no_vat`.
- Nová část: konstanta a stránky v `ShopFeatures`, `app.page` u rout, `ShopFeaturesService`, texty `shop-kind.feature_*`, `adminPage` v manuálu.

- **Nové části jsou po instalaci i po aktualizaci vypnuté:** `ShopFeatures::OFF_AT_FIRST` a migrace, která je přidá do uložené volby `switched_off`.

### Import a export produktů

- Část `transfers`. `GET shop/products/export?lang`, `POST shop/products/import` (kontrola, nic neuloží) a `POST shop/products/import/commit` (`import_token`), dočasný soubor
  hlídá `HandlesImportBatches`. Tabulku čte a píše `Support/ProductTable` (UTF-8 i Windows-1250, středník, čárka, tabulátor), pravidla a zápis má `Services/ProductTransfer`.
- Prázdná buňka ani chybějící sloupec nic nemění. Kusy se mění o rozdíl proti sloupci Kusy při exportu, vždy přes `Stock` (pohyb `correction`). Každý řádek je vlastní transakce.
- Nová vlastnost produktu: sloupec v `ProductTransfer::columns()`, `valuesOf()`, zápis v `create()` / `update()`, nadpis v `ProductTable::HEADINGS`, text `shop-transfer.field_*`.

### Oblíbené zboží a připomínka nedokončeného nákupu

- Část `favorites`: `FavoritesService` drží ids v `localStorage` (`shop_favorites`, nejvýš 50), stránka `/shop/favorites` je načte přes `shop/public/products?ids=`. Server o nich neví.
- Část `cart-reminders`: políčko `checkout-reminder` (nikdy předem zaškrtnuté) pošle adresu a košík na `shop/public/cart-reminders`, tabulka `shop_cart_reminders` má jeden řádek na adresu a z tajemství odkazu jen SHA-256.
- Přání platí až po potvrzení z e-mailu (`ShopCartReminderConfirmMail`, odkaz `/shop/cart#confirm=`, `cart-reminders/confirm`, `confirmed_at`). Tajemství potvrzení je jen v e-mailu, stránka ho nezná.
  Změna košíku ze stejné stránky potvrzení nechá, jiná stránka nebo adresa chce nové. Nejvýš 3 žádosti denně na adresu a 10 za hodinu z jedné IP adresy.
- `shop:cart-reminders` (každých 30 minut, `Services/CartReminders`) pošle po 24 hodinách jeden `ShopCartReminderMail`; košík starší než 72 hodin smaže bez odeslání. Objednávka, odškrtnutí a výmaz zákazníka řádek smažou hned,
  odeslaný smaže retence `shop_cart_reminders` (30 dní). Před odesláním se ověří, že na adresu od souhlasu nevznikla objednávka.
- Tajemství přání drží záložka prohlížeče v `sessionStorage` (`shop_cart_reminder`), po obnovení stránky je políčko zaškrtnuté a jde odškrtnout. Pokladna ho s objednávkou smaže.
- Odkazy vedou na `/shop/cart#reminder=` a `#forget=`; tajemství za `#` se neposílá serveru ani do logů.
- Podmínky § 7 zákona č. 480/2004 Sb.: předchozí souhlas, označení obchodního sdělení, odesílatel a snadné odmítnutí.

### Hodnocení a recenze

- Část `reviews`, tabulka `shop_reviews`, pravidla má `Services/Reviews`. Píše se jen na stránce doručené objednávky (`POST shop/public/orders/{number}/review`, bez `rating` se hodnocení stáhne),
  jedno na objednávku a produkt. Napsané hodnocení jde měnit a mazat i po vrácení zboží. Řádek bez `order_id` se nikdy nezobrazí.
- Katalog a detail dostanou `reviews: {average, count}`, texty stránkuje `shop/public/products/{id}/reviews`. Administrace umí jen zobrazit a smazat.
- Věta o ověřování (`reviews.verified`) je povinná podle § 5a odst. 5 zákona č. 634/1992 Sb.
- Anonymizace zákazníka i objednávky hodnocení maže, export osobních údajů je obsahuje.

### Parametry, soubory a související zboží

- Tři části `parameters`, `downloads`, `related` (bez vlastních stránek), jedno okno `product-extras-modal`. `GET|PUT shop/products/{id}/extras` (formulář se soubory, uloží se celé okno;
  co nepřijde, se odstraní, vypnutá část zůstane beze změny; `edit_version` z načtení chrání před přepsáním cizí změny, 409 `SHOP_PRODUCT_CHANGED`), pravidla a zápis má `Services/ProductExtras`.
- Tabulky `shop_product_parameters`, `shop_product_files` (překlady jako ostatní texty zboží, historie u produktu) a `shop_product_related`.
- Soubory leží na soukromém disku ve složce `shop/product_files`, typ se kontroluje podle obsahu i přípony. Vydává je jen API jako stažení (`shop/public/products/{id}/files/{file}`), a to pro zboží v prodeji a zapnutou část.
- Veřejný detail zboží je vrací v `meta` (`parameters`, `downloads`, `related` = karty katalogu).

### Přehledy zboží a e-mail o docházejícím zboží

- Část `reports`, `Services/GoodsReport`: `GET shop/reports/best?from&to` (zaplacené objednávky mimo `LOST_STATES`, bez vrácených kusů, měny zvlášť), `idle?days` a `value`
  (jen s `shop-costs-view`; počítá dnešní nákupní a běžnou cenu, u položky objednávky se nákupní cena neukládá).
- `shop:low-stock` (denně v 7:00, `Services/LowStockWatch`) pošle `Mail/ShopLowStock` na `shop_site_settings.low_stock_email`, prázdné = vypnuto. `low_stock_told` drží zboží, o kterém už e-mail odešel;
  po doplnění z něj vypadne a při dalším poklesu se ohlásí znovu. Nákupní cena 0 se v přehledech bere jako nevyplněná (formulář ukládá prázdnou cenu jako nulu).

### Sklady a prodejny

- Část `warehouses` (`ShopFeatures`), bez vlastní volby je vypnutá a potřebuje část `stock`. Tabulka `shop_warehouses`; hlavní sklad (`is_main`)
  existuje vždy.
- **`warehouse_id` NULL znamená všude hlavní sklad** (pohyby, zásilky, inventury, objednávky u dodavatelů). `stock_quantity` u produktu a varianty zůstává
  součet k prodeji. `shop_warehouse_stock` drží jen kusy mimo hlavní sklad, ten má zbytek (`Support/StockPlaces`). E-shop s jedním skladem proto
  nemá v nových tabulkách nic a součet vždy sedí.
- Sklad mění jen `Support/Stock`: `change()` s `warehouse_id` v detailech, bez něj přidává do hlavního a ubírá popořadě ze všech; `transfer()` přesouvá.
- Odkud se bere objednávka: `Services/OrderSources` (`propose()` = první místo, které má vše, jinak co nejméně zásilek). `shop_order_item_sources` drží kusy
  řádku čekající mimo hlavní sklad; mizí odesláním v zásilce, uvolněním a vrácením. `OrderParcels` píše zásilku zvlášť za každé místo.
- Přesuny: ze svého skladu s `shop-stock-update`, mezi všemi s `shop-stock-transfers` (`WarehouseAccess::movesAnywhere()`). Výběr zboží posílá `purpose=receipt|transfer`: příjem nabízí celý katalog,
  přesun jen zboží z místa, odkud se bere.
- `StockOverview::query($warehouse)`: `false` = všechno, `null` = hlavní sklad, číslo = jiný.
- Osobní odběr: prodejny s `pickup` nabízí `Services/PickupStores` (pokladna `pickup_stores` v nabídce ceny, detail zboží v `meta`; jen je / není, bez počtu kusů).
  Objednávka má `pickup_warehouse_id` a v `pickup_point` jméno s adresou tak, jak byly. Zboží se bere nejdřív z prodejny; krok Připraveno k vyzvednutí
  znamená, že je tam všechno (`OrderSources::gather()`).
- Jiný sklad ručně: `POST shop/orders/{id}/sources` (`OrderSources::change()`).
- Zaměstnanci jen svých skladů: `shop_warehouse_users`, `Support/WarehouseAccess`; objednávky, inventury a objednávky u dodavatelů hlídá middleware
  `LimitToWarehouses` (404), seznamy `ShopOrder::scopeInWarehouses()` a `WarehouseChoice::narrow()`. Účet bez skladu a sysadmin vidí vše.
- Ve formulářích `app-warehouse-select` a `ShopWarehousesService` (sloupec a filtr seznamů); s jedním skladem se neukážou.

### Faktury a daňové doklady

- Část `invoices` (`ShopFeatures`), po instalaci zapnutá stránka, ale vypnuté vystavování. Oprávnění `shop-invoices-view|update`. Nastavení
  `shop_site_settings.invoicing` (`Support/InvoiceSettings::DEFAULTS`), `invoicing_from` = od kdy se vystavuje samo.
- **`shop_invoices` se nikdy nemění ani nemaže** (hlídá `ShopInvoice::booted()`). V `data` je kopie všeho, co je na dokladu vytištěné, PDF se kreslí až
  při stažení nebo odeslání. Druhy: `invoice`, `payment` (doklad k přijaté platbě), `credit` (opravný doklad).
- Každý doklad říká, co **přidává** k předchozím, takže jejich součet je vždy to, co má zákazník opravdu zaplatit. `Services/Invoicing::follow($orderId)`
  porovná doklady s objednávkou a vystaví rozdíl; jde ho volat kdykoliv a kolikrát chcete. Volá ho uložení objednávky (`Invoicing::WATCHED`) po dokončení transakce
  a `shop:invoices`. Ručně `byHand()`, s `again` zruší dosavadní doklady a vystaví nové.
- Obsah skládá `InvoiceContent` (zboží s cenou před slevou `shop_order_items.regular_price`, kupón, doprava, poplatek, zaokrouhlení, DPH podle sazeb jako v objednávce),
  texty `Support/InvoiceTexts` (cz, ostatní jazyky en), vzhled `Resources/views/pdf/invoice.blade.php`.
- PDF: `Support/InvoicePdf` (dompdf) bez vzdálených souborů, JavaScriptu a PHP v šabloně; písma si ukládá do `storage/framework/cache/pdf`.
- Posílání: `InvoiceDelivery::with()` přiloží neodeslané doklady k e-mailu o průběhu objednávky, zbytek pošle `shop:invoices` po 5 minutách (`ShopInvoiceMail`).
- Číslo = předpona + rok + pořadí, řada `invoice:{druh}:{rok}` v `NumberSeries`. Bez povinných údajů firmy (`InvoiceSettings::missing()`) se nevystaví nic:
  422 `SHOP_INVOICE_INCOMPLETE`, u automatického vystavování upozornění `shop_invoices_blocked`.
- **Kurzy** (`Support/ExchangeRates`, tabulka `shop_exchange_rates`): řádek = kurz použitý pro daný den. Dnešní drží připravený `shop:invoices` z veřejného seznamu
  ČNB (server potřebuje přístup na `www.cnb.cz`, neposílá se nic než datum), po vyhlášení ho jednou přepíše. Uložení objednávky banku nikdy nevolá: chybí-li kurz,
  doklad počká (`RateMissing`) a vystaví ho plánovaná úloha. Částky v Kč jsou v `data.czk`; opravný doklad je bere kurzem opravovaných (`InvoiceMoney::ofCorrection()`).
- **ISDOC 6.0.2** (`Support/InvoiceIsdoc`): každý druh dokladu test ověřuje proti schématu Ministerstva vnitra (`tests/Apps/Shop/fixtures`).
- Export: `GET shop/invoices/export?from&to&content=csv|isdoc|all` (`Services/InvoiceExport`, limity `LIMITS`).
- **Napojení na účetní program** (`Services/Accounting`) je jen připravené, žádný program napojený není a nic se nikam neposílá. Nový program = třída s rozhraním
  `AccountingConnector`, řádek v `Accounting::CONNECTORS` a volba `accounting` v okně nastavení. `shop:invoices` pak předává doklady od zapnutí
  (`accounting_from`) popořadě, po chybě skončí a zkusí to znovu; hotové mají `accounted_at`. Klíče k cizímu API nepatří do `invoicing` (jde do prohlížeče),
  ale do šifrovaného sloupce.
- Uchování: objednávka s dokladem se anonymizuje až 10 let od konce roku posledního dokladu (`ShopInvoice::anonymizeOf()`).

## Další dokumenty

- [docs/api/public-translations.md](../../api/public-translations.md) – texty veřejných stránek
- [docs/security.md](../../security.md) – bezpečnost a GDPR platformy
