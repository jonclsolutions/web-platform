<?php

/**
 * @file 2026_12_27_000003_web_kb_what_the_system_includes.php
 * @path app/Apps/Web/Database/Migrations/2026_12_27_000003_web_kb_what_the_system_includes.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The public knowledge base gets the rewritten content (WebKbSystemContent: own
 *   administration, devices and languages, access, history, attacks, GDPR, server, monitoring and
 *   backups, updates, handover and support) in place of the current one - on purpose ALSO when it
 *   was edited in the administration (decided by the owner). Written to the web log.
 * @note The images added to the former blocks are removed with them.
 * @note down() does nothing: the former texts are not kept (a backup is taken before every release).
 * @dependencies KbPlatformContentCommand
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Replaces the whole knowledge base with the shipped content. */
    public function up(): void
    {
        if (!Schema::hasTable('web_kb_sections') || !Schema::hasTable('web_kb_items')) {
            return;
        }
        Artisan::call('web:kb-platform-content', ['--force' => true]);
    }

    /** @description Nothing to undo (see the header). */
    public function down(): void
    {
    }
};
