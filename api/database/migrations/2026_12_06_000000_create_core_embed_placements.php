<?php
/**
 * @file 2026_12_06_000000_create_core_embed_placements.php
 * @path api/database/migrations/2026_12_06_000000_create_core_embed_placements.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description `core_embed_placements` - parts of the public pages of one application placed at the
 *   end of the pages of another (EmbedRegistry: what is offered - AppManifest::embeds(), where -
 *   AppManifest::embedPages()). A part placed once per page.
 * @dependencies none
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Creates the table (once).
     * @return void
     */
    public function up(): void
    {
        if (Schema::hasTable('core_embed_placements')) {
            return;
        }
        Schema::create('core_embed_placements', function (Blueprint $table) {
            $table->id();
            $table->string('module', 40);
            $table->string('page_key', 60);
            $table->string('embed_key', 150);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['module', 'page_key', 'embed_key']);
            $table->index(['module', 'page_key', 'sort_order']);
        });
    }

    /**
     * @description Drops the table.
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('core_embed_placements');
    }
};
