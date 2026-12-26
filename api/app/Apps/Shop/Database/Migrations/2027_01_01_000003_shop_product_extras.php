<?php

/**
 * @file 2027_01_01_000003_shop_product_extras.php
 * @path app/Apps/Shop/Database/Migrations/2027_01_01_000003_shop_product_extras.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Related goods, parameters and files of the products. Three new parts of the e-shop, off at first.
 * @dependencies shop_products, shop_site_settings
 */

use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<int, string> */
    private const PARTS = ['related', 'parameters', 'downloads'];

    /**
     * @description Creates the tables; an e-shop that already chose its parts gets the new ones switched off.
     * @return void
     */
    public function up(): void
    {
        Schema::create('shop_product_related', function (Blueprint $table) {
            $table->unsignedInteger('product_id');
            $table->unsignedInteger('related_id');
            $table->unsignedInteger('sort_order')->default(0);
            $table->primary(['product_id', 'related_id']);
            $table->foreign('product_id')->references('id')->on('shop_products')->cascadeOnDelete();
            $table->foreign('related_id')->references('id')->on('shop_products')->cascadeOnDelete();
        });
        Schema::create('shop_product_parameters', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('product_id');
            $table->string('name', 100);
            $table->string('value', 500);
            $table->json('translations')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            Authorship::columns($table);
            $table->foreign('product_id')->references('id')->on('shop_products')->cascadeOnDelete();
        });
        Schema::create('shop_product_files', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('product_id');
            $table->string('name', 150);
            $table->json('translations')->nullable();
            $table->string('file_path', 150)->comment('Private disk');
            $table->unsignedInteger('size');
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            Authorship::columns($table);
            $table->foreign('product_id')->references('id')->on('shop_products')->cascadeOnDelete();
        });
        $this->rewrite(fn (array $off) => array_values(array_unique([...$off, ...self::PARTS])));
    }

    /**
     * @description Removes them.
     * @return void
     */
    public function down(): void
    {
        $this->rewrite(fn (array $off) => array_values(array_diff($off, self::PARTS)));
        Schema::dropIfExists('shop_product_files');
        Schema::dropIfExists('shop_product_parameters');
        Schema::dropIfExists('shop_product_related');
    }

    /** @description Rewrites the stored choice. */
    private function rewrite(callable $change): void
    {
        foreach (DB::table('shop_site_settings')->whereNotNull('switched_off')->get(['id', 'switched_off']) as $row) {
            DB::table('shop_site_settings')->where('id', $row->id)->update(['switched_off' => json_encode($change((array) json_decode($row->switched_off, true)))]);
        }
    }
};
