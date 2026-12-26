<?php

/**
 * @file app/Apps/Shop/Database/Migrations/2026_12_26_000002_shop_customer_emails.php
 * @path Other e-mails of a customer - of the records merged into him. An order with one of them belongs to him.
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description shop_customers
 */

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
        Schema::create('shop_customer_emails', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('customer_id');
            $table->string('email', 150)->unique();
            $table->timestamps();
            $table->foreign('customer_id')->references('id')->on('shop_customers')->cascadeOnDelete();
        });
    }

    /**
     * @description Drops the table.
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('shop_customer_emails');
    }
};
