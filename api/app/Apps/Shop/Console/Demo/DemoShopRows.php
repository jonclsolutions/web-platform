<?php

/**
 * @file DemoShopRows.php
 * @path app/Apps/Shop/Console/Demo/DemoShopRows.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Writing and removing the demo rows of the e-shop: rows are inserted directly, so no e-mail, notification or realtime signal is sent.
 */

namespace App\Apps\Shop\Console\Demo;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * @description Used by DemoShopCatalogue and DemoShopOrders.
 */
trait DemoShopRows
{
    /** @var array<string, array<int, string>> Columns of the tables. */
    private array $columns = [];

    /**
     * @description Inserts a row; arrays are stored as JSON, the times and the author are filled in when the table has them.
     * @param string $table Table.
     * @param array<string, mixed> $data Values.
     * @param Carbon $at Moment of the row.
     * @return int Its id (0 = a table without one).
     */
    private function row(string $table, array $data, Carbon $at): int
    {
        $columns = $this->columns[$table] ??= Schema::getColumnListing($table);
        $time = $at->copy()->utc();
        $common = ['created_at' => $time, 'updated_at' => $time, 'updated_by_at' => $time, 'created_by_type' => 'system', 'created_by_label' => 'system', 'updated_by_type' => 'system', 'updated_by_label' => 'system'];
        $data += array_intersect_key($common, array_flip($columns));
        $data = array_map(fn ($value) => is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $value, $data);

        return in_array('id', $columns, true) ? (int) DB::table($table)->insertGetId($data) : (int) !DB::table($table)->insert($data);
    }

    /**
     * @description The row with a mark: the one that stayed because other records use it, or a new one.
     * @param string $table Table.
     * @param array<string, mixed> $mark Column and value it is known by.
     * @param array<string, mixed> $data Other values.
     * @param Carbon $at Moment of the row.
     * @return int Its id.
     */
    private function keep(string $table, array $mark, array $data, Carbon $at): int
    {
        return (int) (DB::table($table)->where($mark)->value('id') ?? $this->row($table, $mark + $data, $at));
    }

    /**
     * @description Deletes marked rows, except the ones other (not demo) records use.
     * @param string $table Table.
     * @param array<int, int> $ids Marked rows.
     * @param array<int, array{0: string, 1: string}> $users Tables and columns that point to them.
     * @return array<int, int> Deleted ids.
     */
    private function drop(string $table, array $ids, array $users = []): array
    {
        foreach ($users as [$user, $column]) {
            $ids = array_values(array_diff($ids, DB::table($user)->whereIn($column, $ids)->distinct()->pluck($column)->map(fn ($id) => (int) $id)->all()));
        }
        DB::table($table)->whereIn('id', $ids)->delete();

        return $ids;
    }

    /**
     * @description Ids of the rows with a mark at the start or the end of a column.
     * @param string $table Table.
     * @param string $column Column.
     * @param string $like Pattern.
     * @return array<int, int>
     */
    private function marked(string $table, string $column, string $like): array
    {
        return DB::table($table)->where($column, 'like', $like)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
