<?php

/**
 * @file HasOldSlugs.php
 * @path app/Apps/Shop/Models/Concerns/HasOldSlugs.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Links to an address from before go on working: the model remembers its old addresses in a table of its own. The model names
 *   the table and its key in `OLD_SLUGS` ([table, key]) and has the column `slug`.
 * @dependencies HasUniqueSlug, a table (slug, key, created_at)
 */

namespace App\Apps\Shop\Models\Concerns;

use Illuminate\Support\Facades\DB;

trait HasOldSlugs
{
    /** @description An address in use belongs only to its record, the one before is remembered. @return void */
    public static function bootHasOldSlugs(): void
    {
        static::saved(fn (self $model) => $model->wasChanged('slug') || $model->wasRecentlyCreated ? $model->keepOldSlug() : null);
    }

    /**
     * @description Id of the record that had the address before.
     * @param string $slug Address.
     * @return int 0 = nobody.
     */
    public static function idByOldSlug(string $slug): int
    {
        [$table, $key] = static::OLD_SLUGS;

        return (int) DB::table($table)->where('slug', $slug)->value($key);
    }

    /** @description Remembers the address the record had before; its present one is no old address of anything any more. @return void */
    private function keepOldSlug(): void
    {
        [$table, $key] = static::OLD_SLUGS;
        DB::table($table)->where('slug', $this->slug)->delete();
        $old = $this->getOriginal('slug'); // null for a new record
        if ($old && $old !== $this->slug) {
            DB::table($table)->updateOrInsert(['slug' => $old], [$key => $this->id, 'created_at' => now()]);
        }
    }
}
