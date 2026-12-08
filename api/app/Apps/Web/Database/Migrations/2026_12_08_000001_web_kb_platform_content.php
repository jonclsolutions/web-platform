<?php
/**
 * @file 2026_12_08_000001_web_kb_platform_content.php
 * @path app/Apps/Web/Database/Migrations/2026_12_08_000001_web_kb_platform_content.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The public knowledge base gets the content about how our platform is run
 *   (WebKbSystemContent: monitoring, updates, vulnerabilities, backups, security monitoring,
 *   access, audit, GDPR, server, without images) in place of the former general texts -
 *   ONLY when the current knowledge base was never changed in the administration. Edited content
 *   stays as it is; the owner can replace it on purpose with `php artisan web:kb-platform-content`.
 * @note down() does nothing: the former texts are not kept (they are general, the new content
 *   replaces them; a backup is taken before every release).
 * @dependencies WebKbSystemContent
 */

use App\Apps\Web\Support\WebKbSystemContent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Replaces an untouched knowledge base with the platform content. */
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
