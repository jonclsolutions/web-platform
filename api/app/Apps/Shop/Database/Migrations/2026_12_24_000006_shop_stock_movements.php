<?php

/**
 * @file 2026_12_24_000006_shop_stock_movements.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_24_000006_shop_stock_movements.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Book of the stock movements with the present stock of every product / variant as its opening
 *   movement, and the own warning level of a variant (null = warn when it is sold out).
 * @note No foreign keys: the book stays also when a product or an order is deleted for good.
 * @dependencies Authorship, shop_products, shop_product_variants
 */

use App\Support\Audit\Actor;
use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Creates the book and writes the opening movements.
     * @return void
     */
    public function up(): void
    {
        if (Schema::hasTable('shop_stock_movements')) {
            return;
        }
        Schema::create('shop_stock_movements', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('product_id');
            $table->unsignedInteger('variant_id')->nullable();
            $table->string('product_name');
            $table->string('variant_name')->nullable();
            $table->string('sku', 100)->nullable();
            $table->integer('pieces')->comment('Added (+) or taken (-) pieces');
            $table->integer('stock_after');
            $table->string('reason', 20)->index();
            $table->unsignedInteger('order_id')->nullable()->index();
            $table->decimal('unit_cost', 12, 4)->nullable()->comment('Purchase price of a piece without VAT, EUR');
            $table->string('document', 100)->nullable();
            $table->string('note', 500)->nullable();
            Authorship::columns($table);
            $table->timestamps();
            $table->index(['product_id', 'variant_id', 'id']);
            $table->index('created_at');
        });
        Schema::table('shop_product_variants', fn (Blueprint $table) => $table->integer('stock_warning_level')->nullable()->comment('NULL = warn when sold out'));

        $this->open(DB::table('shop_product_variants as v')->join('shop_products as p', 'p.id', '=', 'v.product_id')
            ->where('v.stock_quantity', '!=', 0)->select('v.id as row_id', 'p.id as product_id', 'v.id as variant_id', 'p.name as product_name', 'v.variant_name', DB::raw('COALESCE(v.sku_variant, p.sku) as sku'), 'v.stock_quantity as stock')->orderBy('v.id'), 'v.id');
        $this->open(DB::table('shop_products as p')->where('p.stock_quantity', '!=', 0)
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('shop_product_variants as v')->whereColumn('v.product_id', 'p.id')->whereNull('v.deleted_at'))
            ->select('p.id as row_id', 'p.id as product_id', DB::raw('NULL as variant_id'), 'p.name as product_name', DB::raw('NULL as variant_name'), 'p.sku', 'p.stock_quantity as stock')->orderBy('p.id'), 'p.id');
    }

    /**
     * @description Writes the opening movements of the rows of a query.
     * @param \Illuminate\Database\Query\Builder $items Items with their stock.
     * @param string $key Column of the id.
     * @return void
     */
    private function open($items, string $key): void
    {
        $now = now();
        $author = ['created_by_type' => Actor::SYSTEM, 'created_by_label' => Actor::SYSTEM, 'updated_by_type' => Actor::SYSTEM, 'updated_by_label' => Actor::SYSTEM, 'updated_by_at' => $now, 'created_at' => $now, 'updated_at' => $now];
        $items->chunkById(500, fn ($rows) => DB::table('shop_stock_movements')->insert($rows->map(fn ($row) => [
            'product_id' => $row->product_id, 'variant_id' => $row->variant_id, 'product_name' => (string) $row->product_name, 'variant_name' => $row->variant_name, 'sku' => $row->sku,
            'pieces' => $row->stock, 'stock_after' => $row->stock, 'reason' => 'opening',
        ] + $author)->all()), $key, 'row_id');
    }

    /**
     * @description Drops the book and the column.
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('shop_stock_movements');
        if (Schema::hasColumn('shop_product_variants', 'stock_warning_level')) {
            Schema::table('shop_product_variants', fn (Blueprint $table) => $table->dropColumn('stock_warning_level'));
        }
    }
};
