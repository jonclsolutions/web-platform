<?php
/**
 * @file 2026_12_25_000002_shop_manufacturers.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_25_000002_shop_manufacturers.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Safety data of the goods (Regulation (EU) 2023/988, Article 19): the manufacturers with the
 *   responsible person in the EU; the manufacturer, the type and the warnings of a product.
 */

use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Creates the manufacturers and adds the safety data to the products.
     * @return void
     */
    public function up(): void
    {
        Schema::create('shop_manufacturers', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 200);
            $table->string('address', 255)->comment('Whole postal address');
            $table->string('contact', 200)->comment('Electronic address: an e-mail or a web page');
            $table->boolean('outside_eu')->default(false)->comment('Not established in the EU - a responsible person is needed');
            $table->string('eu_person_name', 200)->nullable();
            $table->string('eu_person_address', 255)->nullable();
            $table->string('eu_person_contact', 200)->nullable();
            $table->string('notes', 1000)->nullable()->comment('Internal');
            Authorship::columns($table);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::table('shop_products', function (Blueprint $table) {
            $table->unsignedInteger('manufacturer_id')->nullable()->after('supplier_id');
            $table->string('model_type', 150)->nullable()->after('sku')->comment('Type / model by which the goods can be identified');
            $table->text('safety_info')->nullable()->after('model_type')->comment('Warnings and safety information');
            $table->boolean('gpsr_exempt')->default(false)->after('safety_info')->comment('The regulation does not apply (food, antiques...)');
            $table->foreign('manufacturer_id')->references('id')->on('shop_manufacturers')->nullOnDelete();
        });
    }

    /**
     * @description Removes the safety data and the manufacturers.
     * @return void
     */
    public function down(): void
    {
        Schema::table('shop_products', function (Blueprint $table) {
            $table->dropForeign(['manufacturer_id']);
            $table->dropColumn(['manufacturer_id', 'model_type', 'safety_info', 'gpsr_exempt']);
        });
        Schema::dropIfExists('shop_manufacturers');
    }
};
