<?php
/**
 * @file RespondsWithReport.php
 * @path app/Traits/RespondsWithReport.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Data of the admin "charts and reports" window (frontend GraphBuilderComponent):
 *   a list request with `export=report` answers ONLY what the report counts - the chosen chart
 *   columns of the page and its date field - for the chosen period, never whole records with
 *   personal data (GDPR data minimisation, 2026-11-27). Without a period every record is
 *   counted; there is no row limit (the user asked for the whole data set).
 *   Query: `export=report` · `fields=a,b` (subset of the controller's report fields; empty /
 *   unknown = all of them) · `date_from` / `date_to` (YYYY-MM-DD, both days included).
 *   Answer: `{ data: [ { <date field>, <field>… }, … ] }` - booleans as 1 / 0 (the same values
 *   as the filters of the admin), other values as the API Resource gives them.
 * @note The request still goes through the export audit of the route (LogDataExport middleware).
 * @dependencies
 * - RespondsWithData::respond(): the API envelope.
 * - The API Resource of the controller: computed fields (names of relations) are taken from it.
 */

namespace App\Traits;

use App\Support\Time\AppTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

trait RespondsWithReport
{
    /**
     * @description Whether a list request asks for the report data.
     * @param Request $request List request.
     * @return bool True for `export=report`.
     */
    protected function isReportRequest(Request $request): bool
    {
        return $request->input('export') === 'report';
    }

    /**
     * @description Answers the report data (see the file header).
     * @param Request $request List request (`fields`, `date_from`, `date_to`).
     * @param Builder $query Query of the list with its filters and sorting.
     * @param class-string<\Illuminate\Http\Resources\Json\JsonResource> $resourceClass API Resource of a record.
     * @param array<int|string, string> $fields Report fields the controller allows: `'status'`
     *   (the same key of the Resource) or `'category_name' => 'category.name'` (a value nested in
     *   the Resource, e.g. the name of a relation).
     * @param string $dateField Column of the period (also sent with every row).
     * @return JsonResponse `{ data: [ … ] }`; 422 for an invalid period.
     */
    protected function respondReport(Request $request, Builder $query, string $resourceClass, array $fields, string $dateField = 'created_at'): JsonResponse
    {
        $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to'   => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'fields'    => ['nullable', 'string', 'max:500'],
        ]);

        // the days of the person (X-Timezone) as UTC ranges - the database keeps UTC (issue #86)
        if ($request->filled('date_from')) {
            $query->where($dateField, '>=', AppTime::dayRange((string) $request->input('date_from'))[0]);
        }
        if ($request->filled('date_to')) {
            $query->where($dateField, '<', AppTime::dayRange((string) $request->input('date_to'))[1]);
        }

        // field => path in the resolved Resource
        $paths = [];
        foreach ($fields as $key => $path) {
            $paths[is_int($key) ? $path : $key] = $path;
        }
        $requested = array_intersect_key($paths, array_flip(array_map('trim', explode(',', (string) $request->input('fields', '')))));
        $selected = [$dateField => $dateField] + ($requested ?: $paths);

        $rows = collect($resourceClass::collection($query->get())->resolve($request))
            ->map(function (array $row) use ($selected) {
                $out = [];
                foreach ($selected as $field => $path) {
                    $value = data_get($row, $path);
                    $out[$field] = is_bool($value) ? (int) $value : $value;
                }
                return $out;
            })
            ->values()
            ->all();

        return $this->respond($rows);
    }
}
