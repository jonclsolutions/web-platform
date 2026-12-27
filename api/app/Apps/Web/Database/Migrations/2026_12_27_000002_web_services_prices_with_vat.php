<?php

/**
 * @file 2026_12_27_000002_web_services_prices_with_vat.php
 * @path app/Apps/Web/Database/Migrations/2026_12_27_000002_web_services_prices_with_vat.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The Services page shows prices only incl. VAT, also in the texts edited in the
 *   administration (the shipped texts are changed by `translations:sync`).
 * @note During the unit tests nothing is read or changed (the translations are real files).
 * @note down() does nothing: the amounts without VAT are not restored (a backup is taken before
 *   every release).
 * @dependencies WebNetPrices
 */

use App\Apps\Web\Support\WebNetPrices;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** @description Leaves the amounts without VAT out. */
    public function up(): void
    {
        if (!app()->runningUnitTests()) {
            WebNetPrices::run();
        }
    }

    /** @description Nothing to undo (see the header). */
    public function down(): void
    {
    }
};
