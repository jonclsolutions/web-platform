<?php

/**
 * @file 2026_12_24_000013_shop_online_payments.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_24_000013_shop_online_payments.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Online payments by the gateway: what the prepared tables `shop_payments` and `shop_payment_logs` (never used before)
 *   need for real payments, and when the gateway spoke to the shop the last time.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the columns.
     * @return void
     */
    public function up(): void
    {
        Schema::table('shop_payments', function (Blueprint $table) {
            $table->string('intent_id')->nullable()->index()->comment('PaymentIntent - the payment itself');
            $table->char('return_hash', 64)->nullable()->unique()->comment('SHA-256 of the token in the address the buyer comes back to');
            $table->boolean('is_test')->default(false)->comment('Paid in the test mode of the gateway, no real money');
            $table->decimal('refunded_amount', 10, 2)->default(0);
            $table->string('problem', 20)->nullable()->comment('canceled / duplicate / amount: money that belongs back to the buyer');
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->unique('gateway_transaction_id');
            $table->index('status');
        });
        Schema::table('shop_payment_methods', function (Blueprint $table) {
            $table->dateTime('webhook_ok_at')->nullable()->comment('Last message of the gateway with a right signature');
            $table->dateTime('webhook_failed_at')->nullable()->comment('Last message with a wrong signature');
        });
    }

    /**
     * @description Removes the columns.
     * @return void
     */
    public function down(): void
    {
        Schema::table('shop_payment_methods', fn (Blueprint $table) => $table->dropColumn(['webhook_ok_at', 'webhook_failed_at']));
        Schema::table('shop_payments', function (Blueprint $table) {
            $table->dropUnique(['gateway_transaction_id']);
            $table->dropUnique(['return_hash']);
            $table->dropIndex(['status']);
            $table->dropIndex(['intent_id']);
        });
        Schema::table('shop_payments', fn (Blueprint $table) => $table->dropColumn(['intent_id', 'return_hash', 'is_test', 'refunded_amount', 'problem', 'expires_at', 'paid_at']));
    }
};
