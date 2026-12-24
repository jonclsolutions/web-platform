<?php

/**
 * @file 2026_12_23_000000_web_history_text.php
 * @path app/Apps/Web/Database/Migrations/2026_12_23_000000_web_history_text.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description FAQ answer about how long we are in business: custom development since 2022, not a
 *   company founded in 2022 (the history of the page About us comes with `translations:sync`).
 * @note Texts edited in the administration and all other languages stay (rules in WebTextUpdate).
 * @note down() does nothing: the former wording is not restored (a backup is taken before every
 *   release).
 * @dependencies WebTextUpdate, Resources/text-updates/2026_12_23.json
 */

use App\Apps\Web\Support\WebTextUpdate;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** @description Replaces the former default texts. */
    public function up(): void
    {
        WebTextUpdate::run('2026_12_23');
    }

    /** @description Nothing to undo (see the header). */
    public function down(): void
    {
    }
};
