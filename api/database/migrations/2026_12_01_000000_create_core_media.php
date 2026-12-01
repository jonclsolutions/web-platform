<?php
/**
 * @file 2026_12_01_000000_create_core_media.php
 * @path api/database/migrations/2026_12_01_000000_create_core_media.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description `core_media` - media of the public pages changed in the admin (Texts of the website
 *   → Media, the visual editor): one row per place ("slot") an application declares in its manifest
 *   (AppManifest::mediaSlots(), e.g. `web` / `home.hero`). No row = the default file of the page.
 *   Images are stored re-encoded as WebP in several widths (`variants`), a video as uploaded with
 *   its poster image. The files are on the public disk (`media/{module}/…`).
 * @note down() drops the table (the uploaded files stay on the disk - remove `storage/app/public/media`).
 * @dependencies Schema (users for `updated_by`)
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('core_media')) {
            return;
        }
        Schema::create('core_media', function (Blueprint $table) {
            $table->id();
            $table->string('module', 40);
            $table->string('slot_key', 80);
            $table->string('type', 10);
            $table->string('path', 255);
            $table->json('variants')->nullable();
            $table->string('poster_path', 255)->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->unsignedInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['module', 'slot_key']);
            $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_media');
    }
};
