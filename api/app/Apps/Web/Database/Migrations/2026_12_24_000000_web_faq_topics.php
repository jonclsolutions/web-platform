<?php

/**
 * @file 2026_12_24_000000_web_faq_topics.php
 * @path app/Apps/Web/Database/Migrations/2026_12_24_000000_web_faq_topics.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description FAQ of the website: four new questions (editing the content, integrations, moving
 *   data, security and GDPR), one price incl. VAT in the answers, and answers about communication,
 *   the start of the cooperation and reporting a bug in line with the Services page.
 * @note The answer about reporting a bug names the helpdesk (/helpdesk) - the page must run before
 *   the website goes live.
 * @note Texts edited in the administration and all other languages stay (rules in WebTextUpdate).
 * @note down() does nothing: the former wording is not restored (a backup is taken before every
 *   release).
 * @dependencies WebTextUpdate, Resources/text-updates/2026_12_24.json
 */

use App\Apps\Web\Support\WebTextUpdate;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** @description Replaces the former default texts and adds the new questions. */
    public function up(): void
    {
        WebTextUpdate::run('2026_12_24');
    }

    /** @description Nothing to undo (see the header). */
    public function down(): void
    {
    }
};
