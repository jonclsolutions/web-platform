<?php

/**
 * @file AppServiceProvider.php
 * @path app/Providers/AppServiceProvider.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Bootstraps the application services; defines the named rate limiters: the login
 * (keyed by IP and by e-mail separately), the 2FA code resend and the public web forms; in
 * production forces the safe values of the settings whose mistake would leak data (VT-09); wires
 * the registered applications in (register(): their configuration; bootApplications(): morph
 * aliases, migrations, views, middleware aliases, commands); adds the default Reply-To to the
 * e-mails (DefaultReplyTo); the queue worker reports its sign of life (SystemHeartbeat); keeps
 * who is changing data (Actor, issue #82) for each request and queued job - the actor and the
 * request id of a dispatch travel in the job payload.
 * @note Every limit is keyed per client IP, per e-mail or per account - never one counter shared
 * by everybody - so many people using the application at the same time never block each other;
 * only one client (or one account) repeating itself is stopped. The client IP is correct behind a
 * proxy only with TRUSTED_PROXIES (config/trustedproxy.php).
 */

namespace App\Providers;

use App\Support\Apps\AppRegistry;
use App\Support\Audit\Actor;
use App\Support\Audit\ModelChanges;
use App\Support\Http\RequestText;
use App\Support\Mail\DefaultReplyTo;
use App\Support\SystemStatus\SystemHeartbeat;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobPopping;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Queue;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * @description Production can never run with the debug page (it shows the configuration and
     * stack traces to anybody) or with a session cookie sent over plain HTTP, whatever a
     * forgotten or copied .env says (VT-09). deploy/vps/deploy.sh refuses such a .env before a
     * release already; this covers a .env edited on the server afterwards.
     * @return void
     */
    private function enforceProductionSafety(): void
    {
        if ($this->app->isProduction()) {
            config(['app.debug' => false, 'session.secure' => true]);
        }
    }

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One collector of data changes per request / job (see LogsActivity: `changes` of a log row).
        $this->app->scoped(ModelChanges::class);
        // Who is changing data right now (issue #82: author of a record, its history).
        $this->app->scoped(Actor::class);

        // Configuration of every registered application (`<app>/config.php` → `config('<id>.…')`).
        foreach (AppRegistry::apps() as $app) {
            if ($file = $app->configFile()) {
                $this->mergeConfigFrom($file, $app->id());
            }
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->enforceProductionSafety();
        $this->bootApplications();

        // ── Audit detail: every model created / updated / deleted / restored is noted with its
        // changed attributes; the next audit log row of the request carries them (`changes`).
        // Changes made before the request reached its route (none in production; test fixtures)
        // are not part of its log rows.
        Event::listen(RouteMatched::class, fn () => $this->app->make(ModelChanges::class)->start());
        foreach (['created', 'updated', 'deleted', 'restored'] as $event) {
            Event::listen("eloquent.{$event}: *", function (string $name, array $payload) use ($event) {
                if (($payload[0] ?? null) instanceof Model) {
                    $this->app->make(ModelChanges::class)->record($event, $payload[0]);
                }
            });
        }
        // Personal attributes of the models a request loads / saves / deletes (also when the save
        // then fails) - masked in the request copy of its audit log rows (LogsActivity, SA-04).
        foreach (['retrieved', 'saving', 'deleting'] as $event) {
            Event::listen("eloquent.{$event}: *", function (string $name, array $payload) {
                if (($payload[0] ?? null) instanceof Model) {
                    $this->app->make(ModelChanges::class)->notePersonal($payload[0]);
                }
            });
        }

        // ── Author of the changes (issue #82, Actor): the user of the request from its route on,
        // "system" after it; a queued job carries the actor that dispatched it (an import started
        // by an admin is that admin), its own run starts and ends with it.
        Event::listen(RouteMatched::class, fn (RouteMatched $event) => $this->app->make(Actor::class)->startRequest($event->request));
        Event::listen(RequestHandled::class, fn () => $this->app->make(Actor::class)->endRequest());
        Queue::createPayloadUsing(fn () => [
            Actor::JOB_PAYLOAD_KEY => $this->app->make(Actor::class)->current(),
            Actor::JOB_REQUEST_KEY => $this->app->make(Actor::class)->requestId(),
        ]);
        Event::listen(JobProcessing::class, fn (JobProcessing $event) => $this->app->make(Actor::class)->fromJob(
            $event->job->payload()[Actor::JOB_PAYLOAD_KEY] ?? null,
            $event->job->payload()[Actor::JOB_REQUEST_KEY] ?? null,
        ));
        foreach ([JobProcessed::class, JobExceptionOccurred::class] as $jobEnd) {
            Event::listen($jobEnd, fn () => $this->app->make(Actor::class)->endJob());
        }

        // ── Default Reply-To (info@ of the domain) of every e-mail without its own one.
        Event::listen(MessageSending::class, DefaultReplyTo::class);

        // ── Sign of life of the queue worker each time it asks for a job (at most once a minute per
        // worker process; `queue:work` and `queue:listen` alike), read by the system check
        // `queue_worker` (Core → Stav systému).
        Event::listen(JobPopping::class, fn () => SystemHeartbeat::queuePoll());

        // ── Login rate limiter: 5 attempts / minute, keyed by the IP and by the e-mail separately ──────
        // Per e-mail (= per account): 5 / minute - one account tried again and again is stopped
        // (and from the 3rd failure the captcha is required, AuthController). Per IP: 20 / minute -
        // against one client trying many accounts, but enough for an office whose staff signs in
        // from one shared (NAT) address at the start of the day.
        RateLimiter::for('login', function ($request) {
            // RequestText: the limiter runs before the validation - `email[]=` must not end in a 500 (VP-28).
            $email = mb_strtolower(trim(RequestText::of($request, 'email')));

            return [
                Limit::perMinute(20)->by('login-ip:' . $request->ip()),
                Limit::perMinute(5)->by('login-email:' . $email),
            ];
        });

        // ── 2FA code resend: a separate, stricter limiter against mail bombing ─────────
        RateLimiter::for('login-2fa-resend', function ($request) {
            return [
                Limit::perMinute(5)->by('2fa-resend-ip:' . $request->ip()),
            ];
        });

        // ── Public web forms (contact / inquiry, order form, job application) - per IP and form ─
        // 5 / minute and 50 / day per client IP: a person sends one form (maybe corrects it a few
        // times), a script is stopped. Separate counters per form (the route path is part of the
        // key) and per IP, so visitors sending at the same time do not share a limit. The quota
        // per recipient e-mail and the captcha are checked by PublicFormGuard. The admin creates
        // records through the authenticated routes, which this limiter does not cover.
        RateLimiter::for('public-form', function ($request) {
            $key = 'public-form:' . $request->path() . ':' . $request->ip();

            return [
                Limit::perMinute(5)->by($key . ':minute'),
                Limit::perDay(50)->by($key . ':day'),
            ];
        });
    }

    /**
     * @description Wires the registered applications (config/apps.php) into the framework: morph
     *   aliases of their models, migrations, views (`<id>::…`), route middleware aliases and
     *   Artisan commands. Their routes are loaded by routes/api.php.
     * @return void
     */
    private function bootApplications(): void
    {
        Relation::morphMap(AppRegistry::morphMap());
        // migrations of every installed application, also a switched-off one (AppRegistry)
        foreach (AppRegistry::installed() as $app) {
            if ($path = $app->migrationsPath()) {
                $this->loadMigrationsFrom($path);
            }
        }
        foreach (AppRegistry::apps() as $app) {
            if ($path = $app->viewsPath()) {
                $this->loadViewsFrom($path, $app->id());
            }
            foreach ($app->middlewareAliases() as $alias => $class) {
                $this->app['router']->aliasMiddleware($alias, $class);
            }
            if ($app->commands() !== [] && $this->app->runningInConsole()) {
                $this->commands($app->commands());
            }
        }
    }
}
