<?php

/**
 * @file ChecksListFilters.php
 * @path api/tests/Support/ChecksListFilters.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Test helpers for the conditions of the filter builder (App\Support\Http\ListFilter):
 *   building the `conditions` parameter and checking that EVERY field a list declares works with
 *   EVERY operator of its type (answer 200, no SQL error) - so a field the admin offers is never
 *   ignored or broken (filter audit 2026-11-30, A-01).
 * @dependencies App\Support\Http\{ListFilter, ListField}; the list controller's filterFields().
 */

namespace Tests\Support;

use App\Support\Http\ListField;
use App\Support\Http\ListFilter;
use ReflectionMethod;

/**
 * @description Mixed into the feature tests of the lists.
 */
trait ChecksListFilters
{
    /**
     * @description URL of a list with the given conditions.
     * @param string $url List endpoint (may have its own query).
     * @param array<int, array{0: string, 1: string, 2: string|int|float}> $conditions [field, operator, value].
     * @return string
     */
    protected function withConditions(string $url, array $conditions): string
    {
        $json = json_encode(array_map(fn ($c) => ['f' => $c[0], 'o' => $c[1], 'v' => $c[2]], $conditions));

        return $url . (str_contains($url, '?') ? '&' : '?') . ListFilter::PARAM . '=' . rawurlencode($json);
    }

    /**
     * @description Fields a list controller declares for the filter builder.
     * @param class-string $controller Controller with filterFields().
     * @return array<string, ListField>
     */
    protected function declaredListFields(string $controller): array
    {
        $method = new ReflectionMethod($controller, 'filterFields');

        return $method->invoke(app($controller));
    }

    /**
     * @description Asks the list once for every declared field with every operator of its type
     *   (a sample value of the type) and expects 200 each time.
     * @param string $url List endpoint.
     * @param class-string $controller Controller of the list.
     * @param string[] $expected Field keys the admin page offers - each must be declared.
     * @return void
     */
    protected function assertEveryListCondition(string $url, string $controller, array $expected): void
    {
        // Dozens of requests in a row - the per-account API limit is not what is tested here.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $fields = $this->declaredListFields($controller);
        foreach ($expected as $key) {
            $this->assertArrayHasKey($key, $fields, "{$controller} does not declare the filter field {$key}");
        }

        foreach ($fields as $key => $field) {
            $sample = match ($field->type) {
                'number' => '1',
                'date'   => '2026-11-01',
                'choice' => $field->values[0] ?? '1',
                default  => 'a_b',
            };
            foreach (ListFilter::OPERATORS[$field->type] as $op) {
                $this->getJson($this->withConditions($url, [[$key, $op, $sample]]))
                    ->assertOk();
            }
            // Two values of one field with "=" - any of them.
            if (in_array('eq', ListFilter::OPERATORS[$field->type], true)) {
                $this->getJson($this->withConditions($url, [[$key, 'eq', $sample], [$key, 'eq', $sample]]))->assertOk();
            }
        }
    }
}
