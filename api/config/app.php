<?php

use Illuminate\Support\Facades\Facade;
use Illuminate\Support\ServiceProvider;

return [

    'name' => env('APP_NAME', 'Laravel'),

    // Release of the running code (`v2026.11.1`), set by the production image (build arg
    // APP_VERSION of deploy/docker/api.Dockerfile); `dev` outside an image. GET /api/version.
    'version' => env('APP_VERSION', 'dev'),


    'env' => env('APP_ENV', 'production'),


    'debug' => (bool) env('APP_DEBUG', false),


    'url' => env('APP_URL', 'http://localhost'),


    // Time zone of the installation (APP_TIMEZONE, an IANA name such as Europe/Madrid): the times
    // the database keeps, the e-mails, exports and the filters by day. The admin shows times in the
    // zone of the browser. Chosen once - changing it on a running installation shifts the stored
    // times (deploy/production.docker.env.example).
    'timezone' => env('APP_TIMEZONE', 'Europe/Prague'),


    'locale' => env('APP_LOCALE', 'en'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    'frontend_url' => env('FRONTEND_URL', 'http://localhost:4200'),

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    'providers' => ServiceProvider::defaultProviders()->merge([
        /*
         * Package Service Providers...
         */

        /*
         * Application Service Providers...
         */
        App\Providers\AppServiceProvider::class,
    ])->toArray(),


    'aliases' => Facade::defaultAliases()->merge([
        // 'Example' => App\Facades\Example::class,
    ])->toArray(),

];