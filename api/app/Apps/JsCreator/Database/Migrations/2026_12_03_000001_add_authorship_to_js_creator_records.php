<?php
/**
 * @file 2026_12_03_000001_add_authorship_to_js_creator_records.php
 * @path api/app/Apps/JsCreator/Database/Migrations/2026_12_03_000001_add_authorship_to_js_creator_records.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Author of a record (issue #82): the columns `created_by_type / _label / _id` and
 *   `updated_by_type / _label / _id` (Authorship) on the tables of the application JsCreator people work
 *   with. The existing rows are marked `unknown` (created before the authorship existed - decision
 *   of the owner); new and changed rows are filled by the model (HasAuthorship).
 * @note down() removes the columns again (the authors are lost, the records stay).
 * @dependencies Authorship
 */

use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** @description Tables of the application JsCreator with an author. */
    private const TABLES = [
        'js_creator_assets',
        'js_creator_blocks',
        'js_creator_folders',
        'js_creator_fonts',
        'js_creator_outputs',
        'js_creator_presets',
        'js_creator_sets',
        'js_creator_templates',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Authorship::addTo($table);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Authorship::dropFrom($table);
        }
    }
};
