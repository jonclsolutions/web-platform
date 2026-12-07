<?php

/**
 * @file RouteThrottleTest.php
 * @path api/tests/Feature/Core/RouteThrottleTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Rate limits of every route (docs/CODE_STANDARDS.md §6): each route has one, and the
 *   only limit without a name is the shared ceiling of the administration `throttle:300,1`. A
 *   limit without a name is keyed by the account (or the IP) alone, so a stricter unnamed limit
 *   shares - and doubles - the counter of every other unnamed limit (code standards audit
 *   2026-12-07, CS-01: the notifications answered 429 after 60 ordinary admin requests).
 * @dependencies Tests\TestCase (InteractsWithAccounts), the route table of the application.
 */

namespace Tests\Feature\Core;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RouteThrottleTest extends TestCase
{
    /** @description Routes registered by the framework itself (health check, local file serving, Sanctum). */
    private const FRAMEWORK_URIS = ['up', 'login', 'sanctum/csrf-cookie', 'storage/{path}'];

    /** @description The one shared unnamed limit - the ceiling of the signed-in administration. */
    private const SHARED_CEILING = 'throttle:300,1';

    /**
     * @description Throttle middleware of a route as declared (`throttle:…`).
     * @param RoutingRoute $route A registered route.
     * @return array<int, string> Its throttle entries.
     */
    private function throttles(RoutingRoute $route): array
    {
        return array_values(array_filter(
            $route->gatherMiddleware(),
            fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'throttle:'),
        ));
    }

    /**
     * @description Every route of the application has a rate limit - a route without one lets a
     *   single address load the database or the disk without bound.
     * @input The route table without the routes of the framework.
     * @output No route without a `throttle:` middleware.
     */
    public function test_every_route_has_a_rate_limit(): void
    {
        $missing = [];
        foreach (Route::getRoutes() as $route) {
            if (in_array($route->uri(), self::FRAMEWORK_URIS, true)) {
                continue;
            }
            if ($this->throttles($route) === []) {
                $missing[] = implode('|', $route->methods()) . ' ' . $route->uri();
            }
        }

        $this->assertSame([], $missing, 'Routes without a rate limit.');
    }

    /**
     * @description A limit has a name (`throttle:N,M,<name>` or a named limiter) unless it is the
     *   shared ceiling of the administration - an unnamed stricter limit would share its counter.
     * @input Every throttle entry of every route.
     * @output Only `throttle:300,1` is without a name.
     */
    public function test_only_the_shared_ceiling_is_unnamed(): void
    {
        $unnamed = [];
        foreach (Route::getRoutes() as $route) {
            foreach ($this->throttles($route) as $throttle) {
                $parameters = explode(',', substr($throttle, strlen('throttle:')));
                $isNamedLimiter = !ctype_digit($parameters[0]);
                if (!$isNamedLimiter && count($parameters) < 3 && $throttle !== self::SHARED_CEILING) {
                    $unnamed[] = $route->uri() . ' ' . $throttle;
                }
            }
        }

        $this->assertSame([], $unnamed, 'Stricter limits without a name share the counter of the account.');
    }

    /**
     * @description Ordinary work in the administration does not use up the limit of the
     *   notifications, which the side menu asks every minute.
     * @input A signed-in account; 65 requests to /api/user (shared ceiling 300 / minute), then
     *   the notifications.
     * @output The notifications answer 200, not 429.
     */
    public function test_ordinary_requests_do_not_use_up_a_named_limit(): void
    {
        $this->signIn($this->userWith([]));
        for ($i = 0; $i < 65; $i++) {
            $this->getJson('/api/user')->assertOk();
        }

        $this->getJson('/api/core/notifications')->assertOk();
    }
}
