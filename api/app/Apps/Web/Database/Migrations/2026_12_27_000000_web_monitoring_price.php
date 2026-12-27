<?php

/**
 * @file 2026_12_27_000000_web_monitoring_price.php
 * @path app/Apps/Web/Database/Migrations/2026_12_27_000000_web_monitoring_price.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description New price of the monitoring and maintenance in the answers of the FAQ: CZK 300 per
 *   month incl. VAT (the price on the pages of the website is changed by `translations:sync`).
 * @note Texts edited in the administration and all other languages stay (rules in WebTextUpdate).
 * @note down() does nothing: the former price is not restored (a backup is taken before every
 *   release).
 * @dependencies WebTextUpdate, Resources/text-updates/2026_12_27.json
 */

use App\Apps\Web\Support\WebTextUpdate;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** @description Replaces the former price in the default answers. */
    public function up(): void
    {
        WebTextUpdate::run('2026_12_27');
    }

    /** @description Nothing to undo (see the header). */
    public function down(): void
    {
    }
};
