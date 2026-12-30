<?php
/**
 * @file console.php
 * @path routes/console.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Artisan commands and the scheduled jobs of the application (Laravel 11+ keeps the
 * scheduler here, not in `app/Console/Kernel.php`).
 * @note Needs a system cron calling `php artisan schedule:run` every minute on the server -
 * without it the scheduler runs nothing.
 */

use App\Console\Commands\PurgeSecurityEventsCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Console\Commands\PurgeImportBatchesCommand;
use App\Console\Commands\PurgePersonalDataCommand;
use App\Console\Commands\PruneAuthDataCommand;
use App\Console\Commands\PruneOrphanFilesCommand;
use App\Console\Commands\PruneRecordHistoryCommand;
use App\Console\Commands\RunSystemChecksCommand;
use App\Console\Commands\UpdateIpDatabaseCommand;
use App\Services\Security\IpNetwork;
use App\Support\Apps\AppRegistry;
use App\Support\Seo\MaintenanceFlags;
use App\Support\SystemStatus\SystemHeartbeat;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/**
 * @description Daily GDPR clean-up of the security monitoring (PurgeSecurityEventsCommand) - early
 * in the morning, outside the usual traffic.
 */
Schedule::command(PurgeSecurityEventsCommand::class)
    ->dailyAt('03:15')
    ->withoutOverlapping()
    ->runInBackground();

/**
 * @description The DB-IP Lite databases of the security monitoring (network of an IP address,
 * UpdateIpDatabaseCommand): every night while one is missing (a new installation), otherwise on the
 * 6th of the month - DB-IP publishes a new edition at the start of every month.
 */
Schedule::command(UpdateIpDatabaseCommand::class)
    ->dailyAt('04:20')
    ->when(fn () => config('services.dbip.enabled') && (now()->day === 6 || !IpNetwork::available()))
    ->withoutOverlapping()
    ->runInBackground();

/**
 * @description Daily clean-up of abandoned import batches (dry run without commit, or failed) and
 * their temporary files (PurgeImportBatchesCommand).
 */
Schedule::command(PurgeImportBatchesCommand::class)
    ->dailyAt('03:30')
    ->withoutOverlapping()
    ->runInBackground();
/**
 * @description Daily GDPR retention clean-up of the personal data (PurgePersonalDataCommand):
 * applications, inquiries, leads, tickets, web orders, projects, cookie consents and audit logs
 * older than their period, with their files, and the expired portal sessions.
 */
Schedule::command(PurgePersonalDataCommand::class)
    ->dailyAt('03:45')
    ->withoutOverlapping()
    ->runInBackground();

/**
 * @description Daily clean-up of expired / used authentication rows (2FA codes, reset and
 * activation tokens, refresh tokens) and expired database cache rows (PruneAuthDataCommand).
 */
Schedule::command(PruneAuthDataCommand::class)
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->runInBackground();

/**
 * @description Daily clean-up of the history of records (issue #82, PruneRecordHistoryCommand):
 * entries of records deleted without model events (a trash emptied in one query, a cascade).
 */
Schedule::command(PruneRecordHistoryCommand::class)
    ->dailyAt('03:50')
    ->withoutOverlapping()
    ->runInBackground();

/**
 * @description Daily clean-up of the expired Sanctum access tokens (60 min each, one per login and
 * refresh) - Laravel's own command; rows expired for more than 24 hours.
 */
Schedule::command('sanctum:prune-expired', ['--hours' => 24])
    ->dailyAt('04:05')
    ->withoutOverlapping()
    ->runInBackground();

/**
 * @description Failed queue jobs (their payload may hold e-mail data) are kept 30 days for
 * diagnosis, then deleted - Laravel's own command.
 */
Schedule::command('queue:prune-failed', ['--hours' => 720])
    ->dailyAt('04:10')
    ->withoutOverlapping()
    ->runInBackground();

/**
 * @description Daily deletion of uploaded files without a core_attachments row
 * (PruneOrphanFilesCommand).
 */
Schedule::command(PruneOrphanFilesCommand::class)
    ->dailyAt('04:15')
    ->withoutOverlapping()
    ->runInBackground();

/**
 * @description Sign of life of the scheduler every minute (SystemHeartbeat, read by the system
 * check `scheduler`) - a stopped scheduler shows up in Core → Stav systému.
 */
Schedule::call(fn () => SystemHeartbeat::touch(SystemHeartbeat::SCHEDULER))
    ->everyMinute()
    ->name('system-status-heartbeat');

/**
 * @description Applications in maintenance for the web server (MaintenanceFlags) every minute: their
 * public pages answer 503, so search engines take it as a temporary outage.
 */
Schedule::call(fn () => MaintenanceFlags::sync())
    ->everyMinute()
    ->name('maintenance-flags');

/**
 * @description System checks of the installation (RunSystemChecksCommand) every 10 minutes
 * (config system_status.interval_minutes). No withoutOverlapping(): its lock lives in the cache,
 * and a cache outage is one of the things the checks must still report; a run takes seconds.
 */
Schedule::command(RunSystemChecksCommand::class)
    ->cron('*/' . max(1, (int) config('system_status.interval_minutes', 10)) . ' * * * *')
    ->runInBackground();

/**
 * @description Scheduled jobs of the registered applications (AppManifest::schedule()) - the core
 * never names them.
 */
foreach (AppRegistry::apps() as $application) {
    $application->schedule(Schedule::getFacadeRoot());
}
