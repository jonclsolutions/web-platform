<?php

/**
 * @file app/Apps/Shop/Http/Middleware/GuardPermanentDeletion.php
 * @path What cannot be taken back in the administration of the e-shop - deleting a record for good, emptying a trash, erasing the personal data of a customer, merging two customers - needs its own permission and the password. It guards the whole administration, so no new page can forget it.
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description CheckPermission, RequiresPasswordConfirmation
 */

namespace App\Apps\Shop\Http\Middleware;

use App\Http\Middleware\CheckPermission;
use App\Traits\RequiresPasswordConfirmation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class GuardPermanentDeletion
{
    use RequiresPasswordConfirmation;

    /** @description Permission to delete for good; the permission of the record (…-delete) is needed as well. */
    public const PERMISSION = 'shop-delete-permanently';

    /**
     * @description Lets through everything that can be taken back; the rest only with the permission and a confirmed password.
     * @param Request $request Request of the administration.
     * @param Closure $next Next step.
     * @return Response 403 without the permission, or PASSWORD_CONFIRMATION_REQUIRED.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! self::isPermanent($request)) {
            return $next($request);
        }

        return app(CheckPermission::class)->handle($request, fn (Request $request) => $this->requirePasswordConfirmation($request, self::scope($request->path())) ?? $next($request), self::PERMISSION);
    }

    /**
     * @description Scope of the password: one request, one confirmation (e.g. `shop-permanent:orders-5`).
     * @param string $path Path of the request (api/shop/…).
     * @return string
     */
    public static function scope(string $path): string
    {
        return 'shop-permanent:' . strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', trim(preg_replace('#^/?api/shop/#', '', $path), '/')));
    }

    /**
     * @description Whether the request deletes something for good.
     * @param Request $request Request.
     * @return bool
     */
    private static function isPermanent(Request $request): bool
    {
        return $request->is('api/shop/*/force-delete-all')
            || ($request->isMethod('POST') && $request->is('api/shop/customers/*/anonymize', 'api/shop/customers/*/merge'))
            || (($request->isMethod('DELETE') || $request->is('api/shop/*/bulk-delete')) && $request->boolean('force_delete'));
    }
}
