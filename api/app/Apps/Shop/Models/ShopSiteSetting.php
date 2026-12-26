<?php
/**
 * @file ShopSiteSetting.php
 * @path app/Apps/Shop/Models/ShopSiteSetting.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Model for shop-specific global configuration - currently limited to
 * e-shop maintenance mode (active flag + customer-facing message).
 */

namespace App\Apps\Shop\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @description Stores the e-shop's global availability state (maintenance mode), the
 * message shown to customers while it is disabled and the texts of the order confirmation
 * e-mail (per language, ShopOrderEmailTemplate).
 *
 * @property bool $is_shop_active Whether the e-shop storefront/checkout is enabled.
 * @property string|null $maintenance_message Message displayed to customers when disabled.
 * @property array|null $order_email_subject_i18n Subject per language.
 * @property array|null $order_email_title_i18n Title per language.
 * @property array|null $order_email_intro_i18n Intro per language.
 * @property array|null $order_email_outro_i18n Closing text per language.
 * @property array|null $order_email_labels_i18n Labels per language: { lang: { key: text } }.
 */
class ShopSiteSetting extends Model
{
    /**
     * @var string The table associated with the model.
     */
    protected $table = 'shop_site_settings';

    /**
     * @var array<int, string> The attributes that are mass assignable.
     */
    protected $fillable = [
        'is_shop_active',
        // Footer of the public pages: the copyright line shown (migration 2026_11_30_000000).
        'show_footer_copyright',
        'maintenance_message',
        // Currencies the customers may choose and the one they see first (Currencies).
        'currencies',
        'default_currency',
        // Parts of the e-shop that are not used (ShopFeatures) and whether the seller is a VAT payer.
        'switched_off',
        'is_vat_payer',
        // Invoices (InvoiceSettings) and since when they are issued by themselves.
        'invoicing',
        'invoicing_from',
        'accounting_from',
        // VAT of the country of the customer and its rates (CountryVat).
        'oss_enabled',
        'vat_rates',
        // Pieces of one item in an order of the e-shop (null = no limit).
        'max_per_item',
        // Where the shop is told about a new order (null = nowhere).
        'new_order_email',
        'low_stock_email',
        'low_stock_told',
        // Unpaid bank-transfer orders (UnpaidOrders, audit B-04): days after the order, 0 = off.
        'unpaid_reminder_days',
        'unpaid_cancel_days',
        'unpaid_orders_from',
        'unpaid_online_hours',
        'sent_unpaid_days_cod',
        'sent_unpaid_days',
        'unpaid_online_from',
        // Confirmation e-mail of an order, texts per language (ShopOrderEmailTemplate).
        'order_email_subject_i18n',
        'order_email_title_i18n',
        'order_email_intro_i18n',
        'order_email_outro_i18n',
        'order_email_labels_i18n',
    ];

    /**
     * @var array<string, string> The attributes that should be cast.
     */
    protected $casts = [
        'is_shop_active' => 'boolean',
        'show_footer_copyright' => 'boolean',
        'currencies' => 'array',
        'switched_off' => 'array',
        'is_vat_payer' => 'boolean',
        'invoicing' => 'array',
        'low_stock_told' => 'array',
        'invoicing_from' => 'datetime',
        'accounting_from' => 'datetime',
        'oss_enabled' => 'boolean',
        'vat_rates' => 'array',
        'max_per_item' => 'integer',
        'unpaid_reminder_days' => 'integer',
        'unpaid_cancel_days' => 'integer',
        'unpaid_orders_from' => 'datetime',
        'unpaid_online_hours' => 'integer',
        'sent_unpaid_days_cod' => 'integer',
        'sent_unpaid_days' => 'integer',
        'unpaid_online_from' => 'datetime',
        'order_email_subject_i18n' => 'array',
        'order_email_title_i18n' => 'array',
        'order_email_intro_i18n' => 'array',
        'order_email_outro_i18n' => 'array',
        'order_email_labels_i18n' => 'array',
    ];
}
