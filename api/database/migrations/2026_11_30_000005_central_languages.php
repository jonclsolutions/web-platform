<?php
/**
 * @file 2026_11_30_000005_central_languages.php
 * @path api/database/migrations/2026_11_30_000005_central_languages.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The languages become central (Core → Jazyky, LanguageCatalog):
 *   - languages.json (runtime data, storage/app/public/translations) is rewritten from the former
 *     flat list (one entry per application and language) to the catalog + the languages each
 *     application offers: the first entry of a code gives its name, the first icon its icon;
 *     what each application offered and switched on stays exactly as it was;
 *   - the permissions `core-languages-view|create|update|delete` are added; every role and account
 *     that could add languages until now (the translation permission of the web or the e-shop)
 *     gets view / create / update, so nobody loses the ability to add a language by the release.
 *     Deleting a language from the whole installation (`-delete`) is new and stays with the
 *     sysadmin until granted.
 * @note An installation without the file keeps none (the seed is copied by translations:sync, already
 *   in the new shape). The reader understands both shapes, so the order of sync and migrate does
 *   not matter.
 * @note down() writes the flat list back (name / icon of the catalog for every entry) and removes
 *   the permissions (their assignments by cascade).
 * @dependencies LanguageCatalog (normalize)
 */

use App\Support\I18n\LanguageCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

return new class extends Migration
{
    /** @description New permissions => description. */
    private const PERMISSIONS = [
        'core-languages-view'   => 'View the central languages of the installation and where they are offered',
        'core-languages-create' => 'Add a central language (the applications then offer it)',
        'core-languages-update' => 'Rename a central language and change its icon',
        'core-languages-delete' => 'Delete a central language with all its texts and content in every application',
    ];

    /** @description Holders of these keys get view / create / update (they managed languages until now). */
    private const FROM_KEYS = ['web-edit-website-update', 'shop-edit-eshop-update'];

    /** @description Keys granted to them. */
    private const GRANTED = ['core-languages-view', 'core-languages-create', 'core-languages-update'];

    /**
     * @description Rewrites languages.json and adds / grants the permissions.
     * @return void
     */
    public function up(): void
    {
        $path = LanguageCatalog::path();
        if (File::exists($path)) {
            $raw = json_decode((string) File::get($path), true);
            if (is_array($raw) && array_is_list($raw) && $raw !== []) {
                $state = LanguageCatalog::normalize($raw);
                File::put($path, json_encode([
                    'languages' => $state['languages'],
                    'modules'   => (object) $state['modules'],
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            }
        }

        $ids = [];
        foreach (self::PERMISSIONS as $key => $description) {
            $ids[$key] = DB::table('core_permissions')->where('permission_key', $key)->value('id')
                ?? DB::table('core_permissions')->insertGetId(['permission_key' => $key, 'description' => $description, 'module' => 'core']);
        }

        $fromIds = DB::table('core_permissions')->whereIn('permission_key', self::FROM_KEYS)->pluck('id');
        if ($fromIds->isEmpty()) {
            return;
        }
        $roles = DB::table('core_role_permissions')->whereIn('permission_id', $fromIds)->distinct()->pluck('role_id');
        $users = DB::table('user_permissions')->whereIn('permission_id', $fromIds)->distinct()->pluck('user_id');
        foreach (self::GRANTED as $key) {
            foreach ($roles as $roleId) {
                DB::table('core_role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $ids[$key]]);
            }
            foreach ($users as $userId) {
                DB::table('user_permissions')->insertOrIgnore(['user_id' => $userId, 'permission_id' => $ids[$key]]);
            }
        }
    }

    /**
     * @description Writes the flat list back and removes the permissions.
     * @return void
     */
    public function down(): void
    {
        $path = LanguageCatalog::path();
        if (File::exists($path)) {
            $raw = json_decode((string) File::get($path), true);
            if (is_array($raw) && !array_is_list($raw)) {
                $state = LanguageCatalog::normalize($raw);
                $catalog = array_column($state['languages'], null, 'code');
                $flat = [];
                foreach ($state['modules'] as $module => $entries) {
                    foreach ($entries as $entry) {
                        $lang = $catalog[$entry['code']];
                        $flat[] = ['code' => $lang['code'], 'module' => $module, 'name' => $lang['name'], 'active' => $entry['active'],
                            'isBuiltIn' => $lang['isBuiltIn'], 'icon_path' => $lang['icon_path']];
                    }
                }
                File::put($path, json_encode($flat, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            }
        }

        DB::table('core_permissions')->whereIn('permission_key', array_keys(self::PERMISSIONS))->delete();
    }
};
