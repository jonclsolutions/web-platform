<?php
/**
 * @file 2026_12_30_000001_fill_register_entry_of_regiopartner.php
 * @path api/database/migrations/2026_12_30_000001_fill_register_entry_of_regiopartner.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Data of jonclsolutions.com only: where the company profile holds the company ID 25133161
 *   (RegioPartner, s.r.o.), fills in
 *   - the entry in the commercial register (only when empty) and switches it on;
 *   - the postal code and city of the registered office (only when the address is just the street);
 *   and lets the entry be taken from the profile in the loaded drafts of the privacy policy.
 *   The data are public (commercial register, 2026-12-30). Every other installation stays as it is.
 * @note down() does nothing: the values can be changed in the company profile.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @description Company ID the data belong to. */
    private const COMPANY_ID = '25133161';

    /** @description Wording of the drafts loaded before => the wording with the whole entry from the profile. */
    private const DRAFT_TEXTS = [
        'vedeném Městským soudem v Praze, [Commercial register entry]' => 'pod značkou [Commercial register entry]',
        'kept by the Municipal Court in Prague, [Commercial register entry]' => 'under file number [Commercial register entry]',
    ];

    /**
     * @description Fills the data in (see the header).
     * @return void
     */
    public function up(): void
    {
        $row = DB::table('legal_site_settings')->first();
        if (!$row || preg_replace('/\s+/', '', (string) $row->ico) !== self::COMPANY_ID) {
            return;
        }

        $data = [];
        if (trim((string) $row->register_entry) === '') {
            $hidden = json_decode((string) $row->hidden_fields, true);
            $data['register_entry'] = 'C 52450, Městský soud v Praze';
            $data['hidden_fields'] = json_encode(array_values(array_diff(is_array($hidden) ? $hidden : [], ['register_entry'])));
        }
        if (trim((string) $row->address) === 'Kytlická 862/6') {
            $data['address'] = 'Kytlická 862/6, Prosek, 190 00 Praha 9';
        }
        if ($data) {
            DB::table('legal_site_settings')->where('id', $row->id)->update($data);
        }

        foreach (self::DRAFT_TEXTS as $from => $to) {
            foreach (DB::table('document_sections')->where('content', 'like', "%{$from}%")->get(['id', 'content']) as $section) {
                DB::table('document_sections')->where('id', $section->id)
                    ->update(['content' => str_replace($from, $to, $section->content)]);
            }
        }
    }

    /** @description Nothing to undo (see the header). */
    public function down(): void
    {
    }
};
