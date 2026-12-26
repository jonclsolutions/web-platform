<?php

/**
 * @file 2026_12_24_000009_shop_order_progress.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_24_000009_shop_order_progress.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Course of an order: tracking number, the message of the buyer apart from the internal note, the Czech texts of the new
 *   e-mails.
 * @note Only an order nobody edited in the administration has the message of the buyer for sure; a text of an edited order may be
 *   internal, so it stays internal.
 */

use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the columns, moves the messages of the buyers and completes the texts.
     * @return void
     */
    public function up(): void
    {
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->string('tracking_number', 100)->nullable()->after('pickup_point');
            $table->string('customer_note', 1000)->nullable()->after('notes')->comment('Message of the buyer from the checkout');
            $table->string('cancel_reason', 500)->nullable()->after('customer_note')->comment('Reason told to the buyer');
        });
        DB::table('shop_orders')->whereNotNull('terms_accepted_at')->whereNotNull('notes')->whereIn('updated_by_type', ['public', 'system'])
            ->update(['customer_note' => DB::raw('notes'), 'notes' => null]);
        // "Unpaid" means a canceled order nobody paid; an order that waits for the money has one state.
        DB::table('shop_orders')->where('payment_status', 'unpaid')->where('status', '!=', 'canceled')->update(['payment_status' => 'pending']);

        $settings = ShopSiteSetting::query()->first();
        if ($settings && ShopOrderEmailTemplate::completeDefaults($settings)) {
            $settings->save();
        }
    }

    /**
     * @description Puts the messages back and removes the columns; the texts of the e-mails stay (harmless).
     * @return void
     */
    public function down(): void
    {
        DB::table('shop_orders')->whereNotNull('customer_note')->whereNull('notes')->update(['notes' => DB::raw('customer_note')]);
        Schema::table('shop_orders', fn (Blueprint $table) => $table->dropColumn(['tracking_number', 'customer_note', 'cancel_reason']));
    }
};
