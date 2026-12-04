<?php
/**
 * @file RealtimeServiceProvider.php
 * @path app/Providers/RealtimeServiceProvider.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Wires the instant updates (backlog B-02): one RealtimeHub per process, its signals
 *   sent when the request ended (`terminating` - after the answer) and after every queued job;
 *   and the numbers of the admin menu: a saved / deleted record of a model that feeds a
 *   notification kind tells the admins to load the numbers again (core.notifications.changed) -
 *   models of the core here, of the applications from AppManifest::notificationModels(); the
 *   maintenance switch of an application (AppManifest::availabilityModels()) tells the admins of
 *   its tab that its state changed (core.apps.changed).
 * @dependencies RealtimeHub, Realtime, AdminAudience, AppRegistry, CoreSystemCheck
 */

namespace App\Providers;

use App\Models\Core\CoreSystemCheck;
use App\Support\Apps\AppRegistry;
use App\Support\Realtime\AdminAudience;
use App\Support\Realtime\Audience;
use App\Support\Realtime\Realtime;
use App\Support\Realtime\RealtimeHub;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class RealtimeServiceProvider extends ServiceProvider
{
    /** @description See ServiceProvider::register(). */
    public function register(): void
    {
        $this->app->singleton(RealtimeHub::class);
    }

    /** @description See ServiceProvider::boot(). */
    public function boot(): void
    {
        $this->app->terminating(fn () => $this->app->make(RealtimeHub::class)->flush());
        Event::listen([JobProcessed::class, JobFailed::class], fn () => $this->app->make(RealtimeHub::class)->flush());

        // numbers of the menu of the core: the system status (sysadmin); the security events tell
        // it themselves (CoreSecurityEvent::record() writes without the model)
        self::watch(CoreSystemCheck::class, 'core', fn () => AdminAudience::sysadmins());
        foreach (AppRegistry::apps() as $app) {
            $id = $app->id();
            foreach ($app->notificationModels() as $model) {
                self::watch($model, $id, fn () => AdminAudience::app($id));
            }
            // the maintenance switch of the application: its state for the admins of its tab
            foreach ($app->availabilityModels() as $model) {
                self::watch($model, $id, fn () => AdminAudience::app($id), 'core.apps.changed');
            }
        }
    }

    /**
     * @description A saved / deleted record of the model tells its admins (by default: to reload
     *   the numbers of the menu) - one deferred signal per request and part, however many records
     *   were saved (the audience is resolved once at the end - audit R-01).
     * @param class-string<\Illuminate\Database\Eloquent\Model> $model Model.
     * @param string $part Id of the application ('core' for the core) - identity of the signal.
     * @param \Closure(): Audience $audience Receivers (resolved when the request is over).
     * @param string $type Signal type.
     * @return void
     */
    private static function watch(string $model, string $part, \Closure $audience, string $type = 'core.notifications.changed'): void
    {
        if (!class_exists($model)) {
            return;
        }
        $notify = fn () => Realtime::signalDeferred("watch:{$type}:{$part}", $type, [], $audience);
        $model::saved($notify);
        $model::deleted($notify);
    }
}
