<?php

/**
 * @file 2026_12_27_000001_web_monitoring_price_everywhere.php
 * @path app/Apps/Web/Database/Migrations/2026_12_27_000001_web_monitoring_price_everywhere.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The price of the monitoring (CZK 300 per month incl. VAT) also in the texts edited in
 *   the administration, in all languages: translations of the web and its content in the database.
 * @note During the unit tests nothing is read or changed (the translations are real files).
 * @note down() does nothing: the former price is not restored (a backup is taken before every
 *   release).
 * @dependencies WebMonitoringPrice
 */

use App\Apps\Web\Support\WebMonitoringPrice;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** @description Replaces the former price. */
    public function up(): void
    {
        if (!app()->runningUnitTests()) {
            WebMonitoringPrice::run();
        }
    }

    /** @description Nothing to undo (see the header). */
    public function down(): void
    {
    }
};
