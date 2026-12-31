<?php

/**
 * @file RegisterEntryMigrationTest.php
 * @path api/tests/Integration/RegisterEntryMigrationTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Migrations of the commercial register entry: existing profiles get the field switched off, and only
 *   the profile with the company ID of jonclsolutions.com gets its public data and the new wording of its draft.
 * @dependencies TestCase (SQLite), the migrations 2026_12_30_000000 and 2026_12_30_000001.
 */

namespace Tests\Integration;

use App\Models\Legal\DocumentSection;
use App\Models\Legal\DocumentType;
use App\Models\Legal\SiteSetting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * @description register_entry of legal_site_settings.
 */
class RegisterEntryMigrationTest extends TestCase
{
    /** @description Runs up() / down() of a migration. */
    private function migrateFile(string $name, string $direction = 'up'): void
    {
        (require database_path("migrations/{$name}.php"))->{$direction}();
    }

    /**
     * @description A stored company profile.
     * @param array<string, mixed> $data
     * @return SiteSetting
     */
    private function profile(array $data): SiteSetting
    {
        SiteSetting::query()->delete();

        return SiteSetting::create($data + ['company_name' => 'Acme', 'contact_email' => 'a@b.cz', 'hidden_fields' => ['register_entry']]);
    }

    /**
     * @description The column is added switched off and removed again without a trace.
     * @input a profile with hidden_fields [dic] and no column; up, up again, down.
     * @output hidden_fields [dic, register_entry]; the same; no column and [dic].
     */
    public function test_new_field_is_switched_off(): void
    {
        SiteSetting::query()->delete();
        SiteSetting::create(['company_name' => 'Acme', 'contact_email' => 'a@b.cz', 'hidden_fields' => ['dic']]);
        Schema::table('legal_site_settings', fn (Blueprint $t) => $t->dropColumn('register_entry'));

        $name = '2026_12_30_000000_add_register_entry_to_legal_site_settings';
        $this->migrateFile($name);
        $this->migrateFile($name);
        $this->assertSame(['dic', 'register_entry'], SiteSetting::first()->hidden_fields);
        $this->assertNull(SiteSetting::first()->register_entry);

        $this->migrateFile($name, 'down');
        $this->assertFalse(Schema::hasColumn('legal_site_settings', 'register_entry'));
        $this->assertSame(['dic'], SiteSetting::first()->hidden_fields);
        $this->migrateFile($name);
    }

    /**
     * @description Data of one company go only to its profile and never over what is written there.
     * @input ICO "251 33 161" with the street only and a draft with the old wording; the same ICO with an entry and a
     *   whole address; another ICO.
     * @output entry, address with the postal code, field on, new wording; the own values kept; nothing changed.
     */
    public function test_data_go_only_to_their_company(): void
    {
        $name = '2026_12_30_000001_fill_register_entry_of_regiopartner';
        $type = DocumentType::firstOrCreate(['slug' => 'gdpr'], ['title' => 'GDPR']);
        $old = 'v rejstříku vedeném Městským soudem v Praze, [Commercial register entry].';
        $section = DocumentSection::create(['document_type_id' => $type->id, 'position' => 90, 'heading' => 'H', 'content' => $old, 'lang' => 'cz']);

        $this->profile(['ico' => '12345678', 'address' => 'Kytlická 862/6']);
        $this->migrateFile($name);
        $this->assertSame([null, 'Kytlická 862/6', $old], [SiteSetting::first()->register_entry, SiteSetting::first()->address, $section->fresh()->content]);

        $this->profile(['ico' => '251 33 161', 'register_entry' => 'vlastní', 'address' => 'Jiná 1, 100 00 Praha']);
        $this->migrateFile($name);
        $this->assertSame(['vlastní', 'Jiná 1, 100 00 Praha'], [SiteSetting::first()->register_entry, SiteSetting::first()->address]);

        $section->update(['content' => $old]);
        $this->profile(['ico' => '251 33 161', 'address' => 'Kytlická 862/6']);
        $this->migrateFile($name);
        $row = SiteSetting::first();
        $this->assertSame(['C 52450, Městský soud v Praze', 'Kytlická 862/6, Prosek, 190 00 Praha 9', []], [$row->register_entry, $row->address, $row->hidden_fields]);
        $this->assertSame('v rejstříku pod značkou [Commercial register entry].', $section->fresh()->content);
    }
}
