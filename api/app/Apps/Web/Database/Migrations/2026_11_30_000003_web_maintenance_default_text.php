<?php
/**
 * @file 2026_11_30_000003_web_maintenance_default_text.php
 * @path api/app/Apps/Web/Database/Migrations/2026_11_30_000003_web_maintenance_default_text.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The maintenance page of the website shows the text written by the admin when switching
 *   it off, and its own translated text (in the language of the visitor) when none is written.
 *   The default texts saved so far by the seed, by the first read of the settings and by the
 *   switch of the admin (one sentence in one language) are cleared to null, so visitors keep
 *   seeing the translated text; a text written by the admin stays.
 * @note down() does nothing - the cleared default texts are not needed (null = translated text).
 * @dependencies none
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Default texts saved so far (seed, first read, switch of the admin in cz / en). */
    private const DEFAULT_TEXTS = [
        'Omlouváme se, web je momentálně v údržbě.',
        'We apologize, the website is currently undergoing maintenance.',
        'We apologize, but the website is currently undergoing maintenance.',
        'Omlouváme se, probíhá údržba. Zkuste to prosím později.',
        'We apologize, maintenance is in progress. Please try again later.',
    ];

    /**
     * @description Clears the default texts.
     * @return void
     */
    public function up(): void
    {
        if (!Schema::hasTable('web_site_settings') || !Schema::hasColumn('web_site_settings', 'web_maintenance_message')) {
            return;
        }
        DB::table('web_site_settings')->whereIn('web_maintenance_message', self::DEFAULT_TEXTS)->update(['web_maintenance_message' => null]);
    }

    /**
     * @description Nothing to restore.
     * @return void
     */
    public function down(): void
    {
    }
};
