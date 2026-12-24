<?php

/**
 * @file 2026_12_22_200000_web_prices_and_support_texts.php
 * @path app/Apps/Web/Database/Migrations/2026_12_22_200000_web_prices_and_support_texts.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description FAQ and help center after the owner settled the terms: price of the server and of the
 *   service Monitoring a údržba, a share of the price for finished work when the cooperation ends
 *   early, free fixes of our own code without a time limit.
 * @note Texts edited in the administration and all other languages stay (rules in WebTextUpdate).
 * @note down() does nothing: the former wording is not restored (a backup is taken before every
 *   release).
 * @dependencies WebTextUpdate, Resources/text-updates/2026_12_22_prices.json
 */

use App\Apps\Web\Support\WebTextUpdate;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** @description Replaces the former default texts. */
    public function up(): void
    {
        WebTextUpdate::run('2026_12_22_prices');
    }

    /** @description Nothing to undo (see the header). */
    public function down(): void
    {
    }
};
