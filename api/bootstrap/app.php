<?php

/**
 * @file app.php
 * @path bootstrap/app.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Application bootstrap configuration including routing, middleware, and exception handling.
 */

use App\Support\Http\FailedRules;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\PostTooLargeException;
use App\Services\Security\RequestInspector;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use App\Models\Core\CoreSecurityEvent;

/**
 * @description Configures the Laravel application lifecycle, routing, global middleware aliases, and custom exception rendering.
 */
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // `/`, `/robots.txt`, `/sitemap.xml` for search engines - no middleware group (no session cookie).
        then: function (): void {
            \Illuminate\Support\Facades\Route::group([], __DIR__.'/../routes/seo.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        /**
         * Append global middleware for Cross-Origin Resource Sharing.
         */
        $middleware->append(HandleCors::class);

        /**
         * Security headers (CSP, nosniff, frame protection, HSTS on HTTPS) on every API answer.
         */
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        // Data exports are logged by the server (`?export=<format>` on the data GET) - the browser
        // never writes the audit log.
        // Query parameters are plain values (audit 2026-11-30, R-01) - an array is a 422, not a 500.
        $middleware->prependToGroup('api', \App\Http\Middleware\RejectArrayQuery::class);
        // Scanning tools, malformed requests and attack patterns are recorded before anything
        // else of the group (security monitoring "who tries what", issue #84) - only recorded.
        $middleware->prependToGroup('api', \App\Http\Middleware\DetectProbing::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\LogDataExport::class);

        /**
         * Middleware aliases of the core (the applications add theirs - AppManifest::middlewareAliases()).
         */
        $middleware->alias([
            'permission'   => \App\Http\Middleware\CheckPermission::class,
            'public.form'  => \App\Http\Middleware\PublicFormGuard::class,
            // The 'sysadmin' role only - no permission grants it (Core → Stav systému, JS Servery).
            'sysadmin'     => \App\Http\Middleware\EnsureSysadmin::class,
            // The endpoints of an optional core page (config/core_pages.php): 404 when switched off.
            'core.page'    => \App\Http\Middleware\EnsureCorePage::class,
            // The endpoints of an admin page switched off in the settings of its application: 404.
            'app.page'     => \App\Http\Middleware\EnsureAppPage::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        /**
         * @description Customize the rendering of AuthenticationException. Ensures API
         * requests receive a JSON response with a 401 status code instead of a redirect,
         * and records a security event - the most common place of a "missing / expired token
         * on a protected route", because `auth:sanctum` throws it before `CheckPermission`.
         *
         * @param AuthenticationException $e
         * @param Request $request
         */
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->expectsJson()) {
                CoreSecurityEvent::record(
                    'unauthenticated_access_attempt',
                    'info',
                    $request->ip(),
                    CoreSecurityEvent::contextFromRequest($request)
                );

                return response()->json(['message' => 'Unauthenticated.'], 401);
            }
        });

        /**
         * @description Records a security event for a throttle limit hit on any route BEFORE the
         * standard 429 answer - ONLY for requests without a logged-in user (public / foreign
         * traffic); throttling a LOGGED-IN user on admin routes is capacity protection, not an
         * incident. The `Retry-After` header of the original exception is passed on in BOTH cases,
         * so the API behaves like the default Laravel throttle handling.
         * @param ThrottleRequestsException $e
         * @param Request $request
         */
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            // Also a signed-in account hitting a limit (a script with a stolen session, a bug
            // looping in the admin) - the context carries its user_id.
            CoreSecurityEvent::record(
                'throttle_exceeded',
                'warning',
                $request->ip(),
                CoreSecurityEvent::contextFromRequest($request)
            );

            if ($request->expectsJson()) {
                $headers = $e->getHeaders();

                return response()->json([
                    'message' => 'Too many requests. Please try again later.',
                ], 429, $headers);
            }
        });

        // A signed URL (attachment, avatar, activation link) that was changed or has expired.
        $exceptions->render(function (InvalidSignatureException $e, Request $request) {
            CoreSecurityEvent::record(
                'invalid_signed_url',
                'warning',
                $request->ip(),
                CoreSecurityEvent::contextFromRequest($request)
            );

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Invalid or expired link.'], 403);
            }
        });

        // A missing record / a refused one (a policy) on an API route: many of them from one IP and
        // account in 5 minutes = trying other people's IDs (resource_enumeration, issue #84).
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($e->getPrevious() instanceof ModelNotFoundException) {
                RequestInspector::countMiss($request, 'not_found');
                // Without the name of the class; the administration has a text for the code.
                if ($request->expectsJson()) {
                    return response()->json(['message' => 'The record was not found.', 'error_code' => 'RECORD_NOT_FOUND'], 404);
                }
            }
        });
        $exceptions->render(function (AccessDeniedHttpException $e, Request $request) {
            RequestInspector::countMiss($request, 'forbidden');
        });

        // A refused form: beside the English messages also the rule every field broke, so a client can tell it in its language.
        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->expectsJson() && $e->response === null && ($failed = FailedRules::of($e)) !== []) {
                return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors(), 'failed' => $failed], $e->status);
            }
        });

        // A body over the size limit of PHP - recorded, the standard 413 stays.
        $exceptions->render(function (PostTooLargeException $e, Request $request) {
            RequestInspector::tooLarge($request);
        });

        // An existing API path called with a wrong method - typical of probing (unknown paths
        // are `scan_probe`, routes/api.php fallback).
        $exceptions->render(function (MethodNotAllowedHttpException $e, Request $request) {
            CoreSecurityEvent::record(
                'method_not_allowed',
                'info',
                $request->ip(),
                CoreSecurityEvent::contextFromRequest($request)
            );
        });
    })->create();
