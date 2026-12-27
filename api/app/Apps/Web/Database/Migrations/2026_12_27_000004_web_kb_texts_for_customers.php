<?php

/**
 * @file 2026_12_27_000004_web_kb_texts_for_customers.php
 * @path app/Apps/Web/Database/Migrations/2026_12_27_000004_web_kb_texts_for_customers.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The public knowledge base without the technical background (WebKbSystemContent) also
 *   on installations that already have the texts of 2026_12_27_000003. Content edited in the
 *   administration since then stays; replace it on purpose with `php artisan web:kb-platform-content`.
 * @note down() does nothing: the former texts are not kept (a backup is taken before every release).
 * @dependencies WebKbSystemContent
 */

use App\Apps\Web\Support\WebKbSystemContent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Replaces an untouched knowledge base with the shipped content. */
    public function up(): void
    {
        if (!Schema::hasTable('web_kb_sections') || !Schema::hasTable('web_kb_items')) {
            return;
        }
        if (!WebKbSystemContent::untouched()) {
            echo "  Knowledge base edited in the administration - kept. Replace it with: php artisan web:kb-platform-content\n";
            return;
        }
        WebKbSystemContent::install();
    }

    /** @description Nothing to undo (see the header). */
    public function down(): void
    {
    }
};
