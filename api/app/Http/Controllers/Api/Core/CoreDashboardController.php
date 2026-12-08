<?php

/**
 * @file CoreDashboardController.php
 * @path app/Http/Controllers/Api/Core/CoreDashboardController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Shared data of the module dashboards (admin: the dashboard of the core and of
 * every application) - read only:
 *   - trends: the metrics over time of one module for the period (`1m` by day, `3m` / `6m` by
 *     week - TrendRange), each with the counts of the current and the previous period, a metric
 *     with a filter also its narrowed series for the chosen value (`filter_<key>` parameters,
 *     plain codes only);
 *   - attention: the matters of one module that need attention now (counts with a link).
 * The data come from the source of the module: the core (CoreDashboardSource) or the
 * application (AppManifest::dashboardSources()) - the core names no application. Every metric /
 * item is returned only to a user with the view permission of its page AND the tab permission of
 * the module (DashboardContext; the sysadmin role sees all); an application answers nothing to an
 * account without the permission of its dashboard page (AppManifest::dashboardPermission()) and a
 * sysadmin-only application nothing to another account. Counts and sums only - never a record or
 * a personal detail.
 * @note A module without a source (an application not yet moved to the shared dashboard) answers
 *   empty lists, an unknown module 422.
 * @dependencies DashboardContext, DashboardSource, CoreDashboardSource, TrendRange, AppRegistry.
 */

namespace App\Http\Controllers\Api\Core;

use App\Http\Controllers\Controller;
use App\Services\Dashboard\CoreDashboardSource;
use App\Services\Dashboard\DashboardContext;
use App\Services\Dashboard\DashboardSource;
use App\Services\Dashboard\TrendRange;
use App\Support\Apps\AppRegistry;
use App\Support\Time\AppTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CoreDashboardController extends Controller
{
    /** @description Tab permission of the core module (frontend CORE_TAB_PERMISSION). */
    private const CORE_TAB_PERMISSION = 'view-core';

    /** @description Prefix of the query parameters of the filters (`filter_log_module=Auth`). */
    public const FILTER_PREFIX = 'filter_';

    /** @description Most filters of one request. */
    private const MAX_FILTERS = 5;

    /**
     * @description Form of a filter key and of its value: short plain codes (areas of a log such
     *   as `Auth`, `ShopOrder (Checkout)`, `Translation:web`) - never free text.
     */
    private const FILTER_KEY = '/^[a-z][a-z0-9_]{0,31}$/';
    private const FILTER_VALUE = '/^[A-Za-z0-9][A-Za-z0-9 _:().\-]{0,99}$/';

    /**
     * @description Metrics over time of a module.
     * @param Request $request module ('core' or an application id), range (1m | 3m | 6m | all; default 3m),
     *   filter_<key> (chosen values of the filters of the module, e.g. filter_log_module=Auth).
     * @return JsonResponse { data: { module, today, range, days, bucket: day|week|month, compare
     *   (false for `all` - no previous period), from, to, previous_from, previous_to (null for
     *   `all`), labels: [first day of each bucket], metrics: [{ key, group,
     *   tone, unit: count|money, currency, current: [count / sum by bucket], previous: […],
     *   current_sum, previous_sum, total,
     *   kept_days, ratio, filter: { key, options, value } | null, filtered: { current, previous,
     *   current_sum, previous_sum } | null }] } }
     */
    public function trends(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'module' => $this->moduleRule(),
            'range'  => ['sometimes', 'string', Rule::in(TrendRange::keys())],
        ]);
        $range = TrendRange::of($validated['range'] ?? TrendRange::DEFAULT);
        [$context, $source] = $this->resolve($request, $validated['module'], $range, $this->filters($request));
        // `all` starts at the first month with a record of any metric - known only after them all
        $metrics = $range->trim($source && $context ? array_values(array_filter($source->trends($context))) : []);

        return $this->respond([
            'module'  => $validated['module'],
            'today'   => AppTime::today(),
            ...$range->describe(),
            'metrics' => $metrics,
        ]);
    }

    /**
     * @description Matters of a module that need attention now.
     * @param Request $request module ('core' or an application id).
     * @return JsonResponse { data: { module, items: [{ key, count, link, severity }] } }
     */
    public function attention(Request $request): JsonResponse
    {
        $validated = $request->validate(['module' => $this->moduleRule()]);
        [$context, $source] = $this->resolve($request, $validated['module'], TrendRange::of(TrendRange::DEFAULT));

        return $this->respond([
            'module' => $validated['module'],
            'items'  => $source && $context ? array_values(array_filter($source->attention($context))) : [],
        ]);
    }

    /**
     * @description Chosen values of the filters: every `filter_<key>` parameter, a key and a
     *   value of the allowed form (FILTER_KEY / FILTER_VALUE), at most MAX_FILTERS.
     * @param Request $request
     * @return array<string, string> key => value
     * @throws ValidationException A filter of another form (422).
     */
    private function filters(Request $request): array
    {
        $filters = [];
        foreach ($request->query() as $name => $value) {
            if (!is_string($name) || !str_starts_with($name, self::FILTER_PREFIX)) {
                continue;
            }
            $key = substr($name, strlen(self::FILTER_PREFIX));
            if (!preg_match(self::FILTER_KEY, $key) || !is_string($value) || !preg_match(self::FILTER_VALUE, $value) || count($filters) >= self::MAX_FILTERS) {
                throw ValidationException::withMessages([$name => ['The filter is not valid.']]);
            }
            $filters[$key] = $value;
        }

        return $filters;
    }

    /**
     * @description Rule of the module: the core or a registered application.
     * @return array<int, mixed>
     */
    private function moduleRule(): array
    {
        return ['required', 'string', Rule::in(['core', ...array_keys(AppRegistry::apps())])];
    }

    /**
     * @description Context and source of a module for the signed-in user.
     * @param Request $request
     * @param string $module 'core' or an application id (validated).
     * @param TrendRange $range Period of the metrics.
     * @param array<string, string> $filters Chosen values of the filters.
     * @return array{0: DashboardContext|null, 1: DashboardSource|null} Nulls when the user may not
     *   open the application or its dashboard page, or it has no source.
     */
    private function resolve(Request $request, string $module, TrendRange $range, array $filters = []): array
    {
        $user = $request->user();
        $permissions = $user->roles()->where('role_name', 'sysadmin')->exists() ? null : ($user->permissions ?? []);

        if ($module === 'core') {
            return [new DashboardContext('core', self::CORE_TAB_PERMISSION, $permissions, $user, $range, $filters), app(CoreDashboardSource::class)];
        }

        $app = AppRegistry::app($module);
        if ($app === null || !$app->openTo($permissions)) {
            return [null, null];
        }
        // the dashboard page of the application needs its own permission (like the admin route)
        $page = $app->dashboardPermission();
        if ($page !== null && $permissions !== null && !in_array($page, $permissions, true)) {
            return [null, null];
        }

        return [new DashboardContext($module, $app->tabPermission(), $permissions, $user, $range, $filters), AppRegistry::dashboardSource($module)];
    }
}
