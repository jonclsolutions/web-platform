<?php

/**
 * @file 2026_12_25_000008_shop_complaints.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_25_000008_shop_complaints.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Complaints about defects of the goods: what the customer claims and wants, until when it must be settled and how it was.
 *   The Czech texts of the e-mails get the confirmations of a complaint.
 * @dependencies Authorship, shop_orders, ShopOrderEmailTemplate
 */

use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Creates the table and completes the Czech texts of the e-mails.
     * @return void
     */
    public function up(): void
    {
        Schema::create('shop_complaints', function (Blueprint $table) {
            $table->increments('id');
            $table->string('number', 30)->unique();
            $table->unsignedInteger('order_id')->nullable();
            $table->string('order_number', 50)->nullable();
            $table->unsignedInteger('product_id')->nullable();
            $table->unsignedInteger('variant_id')->nullable();
            $table->string('product_name')->comment('Goods with the variant');
            $table->unsignedInteger('quantity')->default(1);
            $table->string('name', 200);
            $table->string('email', 150)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('lang', 10)->nullable();
            $table->string('description', 2000)->comment('What the customer claims');
            $table->string('demand', 20)->comment('repair / replacement / discount / refund');
            $table->date('received_on')->comment('Day the customer made the complaint');
            $table->date('due_on')->index()->comment('Last day to settle it');
            $table->string('status', 20)->default('open')->index()->comment('open / resolved');
            $table->string('resolution', 20)->nullable()->comment('a demand / rejected');
            $table->string('statement', 2000)->nullable()->comment('Told to the customer; the reason of a rejection');
            $table->unsignedSmallInteger('repair_days')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->string('note', 2000)->nullable()->comment('Internal note');
            Authorship::columns($table);
            $table->timestamps();
            $table->foreign('order_id')->references('id')->on('shop_orders')->nullOnDelete();
        });
        $settings = ShopSiteSetting::query()->first();
        if ($settings && ShopOrderEmailTemplate::completeDefaults($settings)) {
            $settings->save();
        }
    }

    /**
     * @description Drops the table; the completed texts of the e-mails stay (harmless).
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('shop_complaints');
    }
};
