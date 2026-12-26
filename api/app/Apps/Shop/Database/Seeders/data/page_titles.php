<?php
/**
 * @file page_titles.php
 * @path app/Apps/Shop/Database/Seeders/data/page_titles.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Browser tab titles of the e-shop pages (legal_page_titles): one row per page key of the
 *   Angular routes (`title: 'shop.page_key'`). Rows are never created from the admin - only
 *   here (ShopBaseDataSeeder).
 */

return [
    [
        'area' => 'shop',
        'page_key' => 'catalog',
        'route_path' => '/shop/catalog',
        'title_i18n' => ['cz' => 'E-shop | Company name', 'en' => 'Shop | Company name'],
        'sort_order' => 10,
    ],
    [
        'area' => 'shop',
        'page_key' => 'product-detail',
        'route_path' => '/shop/products/:slugOrId',
        'title_i18n' => ['cz' => 'Produkt | Company name', 'en' => 'Product | Company name'],
        'sort_order' => 20,
    ],
    [
        'area' => 'shop',
        'page_key' => 'cart',
        'route_path' => '/shop/cart',
        'title_i18n' => ['cz' => 'Košík | Company name', 'en' => 'Cart | Company name'],
        'sort_order' => 30,
    ],
    [
        'area' => 'shop',
        'page_key' => 'favorites',
        'route_path' => '/shop/favorites',
        'title_i18n' => ['cz' => 'Oblíbené zboží | Company name', 'en' => 'Favourite goods | Company name'],
        'sort_order' => 35,
    ],
    [
        'area' => 'shop',
        'page_key' => 'checkout',
        'route_path' => '/shop/checkout',
        'title_i18n' => ['cz' => 'Pokladna | Company name', 'en' => 'Checkout | Company name'],
        'sort_order' => 40,
    ],
    [
        'area' => 'shop',
        'page_key' => 'withdrawal',
        'route_path' => '/shop/withdrawal',
        'title_i18n' => ['cz' => 'Odstoupení od smlouvy | Company name', 'en' => 'Withdrawal from the contract | Company name'],
        'sort_order' => 45,
    ],
    [
        'area' => 'shop',
        'page_key' => 'order',
        'route_path' => '/shop/order',
        'title_i18n' => ['cz' => 'Vaše objednávka | Company name', 'en' => 'Your order | Company name'],
        'sort_order' => 46,
    ],
    [
        'area' => 'shop',
        'page_key' => 'shop-maintenance',
        'route_path' => '/shop/maintenance',
        'title_i18n' => ['cz' => 'E-shop – údržba | Company name', 'en' => 'Shop – maintenance | Company name'],
        'sort_order' => 50,
    ],
    [
        'area' => 'shop',
        'page_key' => 'tos',
        'route_path' => '/shop/tos',
        'title_i18n' => ['cz' => 'Obchodní podmínky | Company name', 'en' => 'Terms of service | Company name'],
        'sort_order' => 60,
    ],
    [
        'area' => 'shop',
        'page_key' => 'privacy-policy',
        'route_path' => '/shop/privacy-policy',
        'title_i18n' => ['cz' => 'Ochrana osobních údajů | Company name', 'en' => 'Privacy policy | Company name'],
        'sort_order' => 70,
    ],
    [
        // the e-shop measures with consent (Google Analytics, 2026-11) - its own cookies policy page
        'area' => 'shop',
        'page_key' => 'cookies-policy',
        'route_path' => '/shop/cookies-policy',
        'title_i18n' => ['cz' => 'Zásady cookies | Company name', 'en' => 'Cookies policy | Company name'],
        'sort_order' => 75,
    ],
    [
        'area' => 'shop',
        'page_key' => 'accessibility',
        'route_path' => '/shop/accessibility',
        'title_i18n' => ['cz' => 'Prohlášení o přístupnosti | Company name', 'en' => 'Accessibility statement | Company name'],
        'sort_order' => 78,
    ],
    [
        'area' => 'shop',
        'page_key' => 'not-found',
        'route_path' => '/shop/<unknown address>',
        'title_i18n' => ['cz' => 'Stránka nenalezena', 'en' => 'Page not found'],
        'sort_order' => 900,
    ],
];
