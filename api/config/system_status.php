<?php
/**
 * @file system_status.php
 * @path config/system_status.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System status of the installation (Core → Stav systému, sysadmin only;
 *   App\Support\SystemStatus\SystemStatus): which checks run, in which order, and their limits.
 *   The scheduler runs them every `interval_minutes` (routes/console.php), the runs are kept
 *   `retention_days`, a sysadmin may run them by hand once per `manual_cooldown_seconds`.
 * @note A new check = a class implementing App\Support\SystemStatus\SystemCheck added to
 *   `checks` + its texts in the admin i18n (`system-status.check_<key>`,
 *   `system-status.result_<key>_<code>`) and in SystemStatusTexts (e-mail, English). Docs:
 *   docs/deploy/system_status.md.
 * @note The limits are part of the answer of GET core/system-status - the page shows them next
 *   to the measured values. They are not secrets.
 */

use App\Support\SystemStatus\Checks;

return [
    /** Minutes between two scheduled runs (the scheduler entry follows it). */
    'interval_minutes' => 10,

    /** Days a run is kept (older runs are deleted by every run). */
    'retention_days' => 7,

    /** A sysadmin may run the checks by hand once per this many seconds (over all accounts). */
    'manual_cooldown_seconds' => 60,

    /**
     * After a problem e-mail about a check, the same check is not e-mailed again for this many
     * minutes (a check that keeps switching between ok and failed sends at most one per window).
     */
    'alert_cooldown_minutes' => 60,

    /** The newest run older than this = the checks stopped running (the Core badge says so). */
    'stale_after_minutes' => 30,

    /** Checks in the order of the page, the report and the e-mail. */
    'checks' => [
        Checks\DatabaseCheck::class,
        Checks\MigrationsCheck::class,
        Checks\CacheCheck::class,
        Checks\QueueWorkerCheck::class,
        Checks\FailedJobsCheck::class,
        Checks\RealtimeCheck::class,
        Checks\SchedulerCheck::class,
        Checks\DiskSpaceCheck::class,
        Checks\StorageCheck::class,
        Checks\BackupsCheck::class,
        Checks\ContainersCheck::class,
        Checks\SystemUpdatesCheck::class,
        Checks\HostStatusCheck::class,
        Checks\CertificateCheck::class,
        Checks\EnvironmentCheck::class,
        Checks\MailCheck::class,
        Checks\VersionCheck::class,
        Checks\ReportCheck::class,
    ],

    /** Limits of the checks (warn = yellow, fail = red). */
    'thresholds' => [
        /** Response of the database (ms): slower = warning. */
        'database_warn_ms' => 200,
        /** Round trip of the cache (ms): slower = warning. */
        'cache_warn_ms' => 100,
        /** Last sign of life of the queue worker (minutes): older = warning / failure. */
        'queue_warn_minutes' => 5,
        'queue_fail_minutes' => 15,
        /** Failed background jobs in 24 hours: more than warn = warning, more than fail = failure. */
        'failed_jobs_warn' => 0,
        'failed_jobs_fail' => 20,
        /** Last run of the scheduler (minutes): older = warning / failure. */
        'scheduler_warn_minutes' => 5,
        'scheduler_fail_minutes' => 15,
        /** Free disk space of the storage (%): less = warning / failure. */
        'disk_warn_percent' => 15,
        'disk_fail_percent' => 5,
        /** Days until the HTTPS certificate expires: fewer = warning / failure. */
        'certificate_warn_days' => 21,
        'certificate_fail_days' => 7,
        /** Age of the newest backup on the host (hours): older = failure (the nightly one did not run). */
        'backup_fail_hours' => 26,
        /** Days security updates of the host may wait (or a restart): longer = warning. */
        'updates_warn_days' => 7,
        /** Age of the host status written by deploy.sh (minutes): older = warning (its cron stopped). */
        'host_status_warn_minutes' => 30,
    ],

    /**
     * The state of the host written by `deploy.sh host-status` (status/host.json of the server,
     * mounted read-only by compose.prod.yaml) - checks backups, containers, system_updates and
     * host_status (HostStatus).
     */
    'host_status_file' => '/var/www/host-status/host.json',

    /** Connection timeout of the certificate check (seconds). */
    'certificate_timeout_seconds' => 3,

    /**
     * Report of every run to the central installation (JS Servery on jonclsolutions.com,
     * StatusReporter): the address of its endpoint, the public id and the key of this server - all
     * three from the central installation when the server is added there (shown once). Empty = no
     * report (docs/deploy/js_servers.md).
     */
    'report' => [
        'url'             => env('STATUS_REPORT_URL', ''),
        'id'              => env('STATUS_REPORT_ID', ''),
        'key'             => env('STATUS_REPORT_KEY', ''),
        /** Longest wait for the central installation (seconds). */
        'timeout_seconds' => (int) env('STATUS_REPORT_TIMEOUT', 5),
    ],
];
