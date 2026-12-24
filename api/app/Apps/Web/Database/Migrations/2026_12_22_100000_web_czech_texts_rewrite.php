<?php

/**
 * @file 2026_12_22_100000_web_czech_texts_rewrite.php
 * @path app/Apps/Web/Database/Migrations/2026_12_22_100000_web_czech_texts_rewrite.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description New Czech wording of the website content stored in the database: FAQ, open
 *   positions, references, help center (public knowledge base) and the confirmation e-mail of an
 *   inquiry, plus 4 new questions of the FAQ. The texts of the pages themselves come with
 *   `translations:sync`.
 * @note Texts edited in the administration and all other languages stay (rules in WebTextUpdate).
 * @note down() does nothing: the former wording is not restored (a backup is taken before every
 *   release).
 * @dependencies WebTextUpdate, Resources/text-updates/2026_12_22.json
 */

use App\Apps\Web\Support\WebTextUpdate;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** @description Replaces the former default texts. */
    public function up(): void
    {
        WebTextUpdate::run('2026_12_22');
    }

    /** @description Nothing to undo (see the header). */
    public function down(): void
    {
    }
};
