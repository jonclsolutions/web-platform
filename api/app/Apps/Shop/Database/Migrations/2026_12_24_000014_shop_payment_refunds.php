<?php

/**
 * @file 2026_12_24_000014_shop_payment_refunds.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_24_000014_shop_payment_refunds.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Money returned from the online payments: every refund, also a partial one and one made in the administration of the gateway.
 */

use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Creates the table.
     * @return void
     */
    public function up(): void
    {
        Schema::create('shop_payment_refunds', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('payment_id');
            $table->string('gateway_refund_id')->nullable()->unique()->comment('null = the gateway has not answered yet');
            $table->decimal('amount', 10, 2);
            $table->string('status', 20)->default('pending')->comment('pending / succeeded / failed');
            $table->string('note', 500)->nullable()->comment('Internal reason');
            Authorship::columns($table);
            $table->timestamps();
            $table->foreign('payment_id')->references('id')->on('shop_payments')->cascadeOnDelete();
            $table->index('status');
        });
    }

    /**
     * @description Removes the table.
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('shop_payment_refunds');
    }
};
