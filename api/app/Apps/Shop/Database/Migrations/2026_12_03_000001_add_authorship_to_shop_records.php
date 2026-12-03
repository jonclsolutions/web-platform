<?php
/**
 * @file 2026_12_03_000001_add_authorship_to_shop_records.php
 * @path api/app/Apps/Shop/Database/Migrations/2026_12_03_000001_add_authorship_to_shop_records.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Author of a record (issue #82): the columns `created_by_type / _label / _id` and
 *   `updated_by_type / _label / _id` (Authorship) on the tables of the application Shop people work
 *   with. The existing rows are marked `unknown` (created before the authorship existed - decision
 *   of the owner); new and changed rows are filled by the model (HasAuthorship).
 * @note down() removes the columns again (the authors are lost, the records stay).
 * @dependencies Authorship
 */

use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** @description Tables of the application Shop with an author. */
    private const TABLES = [
        'shop_categories',
        'shop_coupons',
        'shop_customers',
        'shop_orders',
        'shop_order_items',
        'shop_payment_methods',
        'shop_products',
        'shop_product_images',
        'shop_product_prices',
        'shop_product_variants',
        'shop_shipping_methods',
        'shop_suppliers',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Authorship::addTo($table);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Authorship::dropFrom($table);
        }
    }
};
