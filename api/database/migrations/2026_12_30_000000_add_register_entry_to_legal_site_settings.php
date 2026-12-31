<?php
/**
 * @file 2026_12_30_000000_add_register_entry_to_legal_site_settings.php
 * @path api/database/migrations/2026_12_30_000000_add_register_entry_to_legal_site_settings.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Company details get `register_entry` - the entry in the commercial (or trade) register, e.g.
 *   "C 52450, Městský soud v Praze". A company must state it on its website (Section 435 of the Civil Code);
 *   it fills [Commercial register entry] of the legal documents and is shown in the public footers.
 * @note Existing rows get the field switched off, so the profile can be saved without it and nothing changes on
 *   the website until the admin fills it in. Non-destructive; down() drops the column and the switch.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the nullable column after `dic` and switches the field off in the existing rows.
     * @return void
     */
    public function up(): void
    {
        if (Schema::hasColumn('legal_site_settings', 'register_entry')) {
            return;
        }
        Schema::table('legal_site_settings', function (Blueprint $table) {
            $table->string('register_entry', 255)->nullable()->after('dic');
        });
        $this->setHidden(fn (array $hidden) => array_values(array_unique([...$hidden, 'register_entry'])));
    }

    /**
     * @description Drops the column and the switch.
     * @return void
     */
    public function down(): void
    {
        if (!Schema::hasColumn('legal_site_settings', 'register_entry')) {
            return;
        }
        $this->setHidden(fn (array $hidden) => array_values(array_diff($hidden, ['register_entry'])));
        Schema::table('legal_site_settings', function (Blueprint $table) {
            $table->dropColumn('register_entry');
        });
    }

    /**
     * @description Changes the switched-off fields of every row.
     * @param callable(array<int, string>): array<int, string> $change
     * @return void
     */
    private function setHidden(callable $change): void
    {
        foreach (DB::table('legal_site_settings')->get(['id', 'hidden_fields']) as $row) {
            $hidden = json_decode((string) $row->hidden_fields, true);
            DB::table('legal_site_settings')->where('id', $row->id)
                ->update(['hidden_fields' => json_encode($change(is_array($hidden) ? $hidden : []))]);
        }
    }
};
