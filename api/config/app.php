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


    // The application and the database work in UTC (issue #86): every stored time is UTC, the API
    // answers times with their offset. Never change it - the zone of people is display_timezone.
    'timezone' => 'UTC',

    // Time zone of the installation (APP_TIMEZONE, an IANA name such as Europe/Madrid) - only for
    // people: the times in e-mails, a date without a zone sent by a form, the nightly tasks
    // (schedule_timezone). The admin shows times and filters days in the zone of the browser
    // (header X-Timezone, App\Support\Time\AppTime). Can be changed any time - the stored times
    // stay (deploy/production.docker.env.example).
    'display_timezone' => env('APP_TIMEZONE', 'Europe/Prague'),

    // The scheduled tasks ("03:15") run by the clock of the installation, not of UTC.
    'schedule_timezone' => env('APP_TIMEZONE', 'Europe/Prague'),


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
