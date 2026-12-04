<?php
/**
 * @file SystemStatusTexts.php
 * @path app/Support/SystemStatus/SystemStatusTexts.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description English texts of the system checks for the e-mails (SystemStatusAlertMail - the
 *   e-mails of the administration are English): the name of a check and the sentence of a result
 *   built from its code and values. The admin page has its own texts in the admin i18n
 *   (`system-status.check_<key>`, `system-status.result_<key>_<code>`) - keep both in step when a
 *   check or a code is added.
 * @note A key or code without a text falls back to the key / a generic sentence - an e-mail is
 *   never blocked by a missing text.
 * @dependencies none
 */

namespace App\Support\SystemStatus;

final class SystemStatusTexts
{
    /** @description Values that are an age (whole minutes / hours / days): 0 reads "<1" - "now". */
    public const DURATION_VALUES = ['minutes', 'hours', 'remote_hours', 'days'];

    /** @description Names of the checks. */
    public const LABELS = [
        'database'     => 'Database',
        'migrations'   => 'Database migrations',
        'cache'        => 'Cache',
        'queue_worker' => 'Queue worker',
        'failed_jobs'  => 'Failed background jobs',
        'realtime'     => 'Instant updates (WebSocket)',
        'scheduler'    => 'Scheduler',
        'disk_space'   => 'Disk space',
        'storage'      => 'File storage',
        'backups'      => 'Backups',
        'containers'   => 'Containers',
        'system_updates' => 'System updates',
        'host_status'  => 'Host status',
        'certificate'  => 'HTTPS certificate',
        'environment'  => 'Environment',
        'mail'         => 'E-mail delivery',
        'version'      => 'Version',
        'report'       => 'Report to the central server',
    ];

    /** @description Sentences of the results (`key.code`, placeholders `{value}`). */
    public const RESULTS = [
        'database.ok'               => 'Responds in {ms} ms.',
        'database.slow'             => 'Responds slowly: {ms} ms.',
        'database.unreachable'      => 'The database cannot be reached.',
        'migrations.ok'             => 'All migrations have run.',
        'migrations.pending'        => '{count} migration(s) have not run - run php artisan migrate.',
        'migrations.no_table'       => 'The table of the migrations is missing.',
        'migrations.unreadable'     => 'The migrations cannot be read.',
        'cache.ok'                  => 'Round trip in {ms} ms ({store}).',
        'cache.slow'                => 'Slow round trip: {ms} ms ({store}).',
        'cache.unreachable'         => 'The cache ({store}) cannot be reached.',
        'cache.unusable'            => 'The cache ({store}) does not return what was stored.',
        'queue_worker.ok'           => 'Running.',
        'queue_worker.late'         => 'No sign of life for {minutes} min.',
        'queue_worker.stopped'      => 'Stopped - no sign of life for {minutes} min; queued e-mails are not sent.',
        'queue_worker.no_heartbeat' => 'Has never reported - is the queue worker running?',
        'queue_worker.unreadable'   => 'The last sign of life cannot be read.',
        'queue_worker.no_worker'    => 'Jobs run at once ({driver}) - no worker needed.',
        'failed_jobs.ok'            => 'No failed job in 24 hours.',
        'failed_jobs.some'          => '{count} failed job(s) in 24 hours.',
        'failed_jobs.many'          => '{count} failed jobs in 24 hours.',
        'failed_jobs.unreadable'    => 'The failed jobs cannot be read.',
        'failed_jobs.not_stored'    => 'Failed jobs are not stored in the database.',
        'realtime.ok'               => 'Running.',
        'realtime.disabled'         => 'Switched off (REALTIME_ENABLED=false) - the pages use polling.',
        'realtime.unreachable'      => 'The realtime server does not answer - the pages fall back to polling.',
        'realtime.signature'        => 'The realtime server refuses the signature of the API - no signal arrives (laravel/reverb 1.8.1+ and one APP_KEY needed).',
        'realtime.busy'             => '{connections} of {max} connections taken - new browsers may not connect (they use polling).',
        'realtime.send_errors'      => '{count} signal(s) not delivered in the last hour.',
        'scheduler.ok'              => 'Running.',
        'scheduler.late'            => 'No run for {minutes} min.',
        'scheduler.stopped'         => 'Stopped - no run for {minutes} min; clean-ups and checks do not run.',
        'scheduler.no_heartbeat'    => 'Has never run - is the scheduler running?',
        'scheduler.unreadable'      => 'The last run cannot be read.',
        'disk_space.ok'             => '{free_percent} % free ({free_gb} GB).',
        'disk_space.low'            => 'Only {free_percent} % free ({free_gb} GB).',
        'disk_space.critical'       => 'Almost full: {free_percent} % free ({free_gb} GB).',
        'disk_space.unreadable'     => 'The size of the disk cannot be read.',
        'storage.ok'                => 'Writable.',
        'storage.not_writable'      => 'Cannot write to: {target}.',
        'backups.ok'                => 'Newest {hours} h ago ({count} kept), copied outside the server {remote_hours} h ago.',
        'backups.local_only'        => 'Newest {hours} h ago ({count} kept); no copy outside the server is set up (BACKUP_REMOTE).',
        'backups.remote_pending'    => 'Newest {hours} h ago ({count} kept); the first copy outside the server has not run yet.',
        'backups.remote_failed'     => 'Newest {hours} h ago ({count} kept), but the last copy outside the server failed.',
        'backups.remote_old'        => 'Newest {hours} h ago ({count} kept), but the copy outside the server is old.',
        'backups.old'               => 'The newest backup is {hours} h old - the nightly backup did not run.',
        'backups.none'              => 'There is no backup on the server.',
        'backups.no_host_status'    => 'Unknown - the host status is missing.',
        'containers.ok'             => 'All {total} running.',
        'containers.stopped'        => 'The service {service} is not running ({state}).',
        'containers.unhealthy'      => 'The service {service} fails its health check.',
        'containers.starting'       => 'The service {service} is starting.',
        'containers.unknown'        => 'Docker did not answer on the host.',
        'containers.no_host_status' => 'Unknown - the host status is missing.',
        'system_updates.ok'         => 'No security update waiting.',
        'system_updates.pending'    => 'Security updates waiting: {count} ({days} d) - installed automatically.',
        'system_updates.security_late' => 'Security updates waiting for {days} days ({count}) - do the automatic updates run?',
        'system_updates.reboot'     => 'The server needs a restart (for {days} d).',
        'system_updates.unknown'    => 'The updates of the host cannot be read.',
        'system_updates.no_host_status' => 'Unknown - the host status is missing.',
        'host_status.ok'            => 'Written {minutes} min ago.',
        'host_status.stale'         => 'Written {minutes} min ago - the cron of deploy.sh host-status stopped.',
        'host_status.missing'       => 'Missing - deploy.sh install-cron on the server (normal on a local copy).',
        'host_status.invalid'       => 'The file cannot be read.',
        'certificate.ok'            => 'Valid for {days} more days.',
        'certificate.expiring_soon' => 'Expires in {days} days - check the automatic renewal.',
        'certificate.expiring'      => 'Expires in {days} days!',
        'certificate.expired'       => 'Expired.',
        'certificate.unverifiable'  => 'Cannot be checked from the server.',
        'certificate.not_https'     => 'The address is not served over HTTPS.',
        'environment.ok'            => 'Production.',
        'environment.not_production' => 'Environment "{env}" (not production).',
        'environment.debug_on'      => 'The debug mode is on in production.',
        'environment.no_key'        => 'The application key is missing.',
        'mail.ok'                   => 'Sent through {mailer}.',
        'mail.not_sending'          => 'E-mails are not sent ({mailer}).',
        'mail.alerts_undelivered'   => '{count} alert e-mail(s) were not delivered - sent again with every run.',
        'mail.failed'               => '{count} e-mail(s) failed in 24 hours.',
        'mail.unreadable'           => 'The failed e-mails cannot be read.',
        'version.ok'                => 'Version {version}.',
        'version.unknown'           => 'Unknown version (not built as a release).',
        'report.ok'                 => 'Delivered {minutes} min ago.',
        'report.not_configured'     => 'Not set up.',
        'report.misconfigured'      => 'The setting is not valid ({problem}) - nothing is sent.',
        'report.never'              => 'No report delivered yet.',
        'report.not_delivered'      => 'Last delivered {minutes} min ago.',
        '*.crashed'                 => 'The check crashed - see the server log.',
    ];

    /**
     * @description Name of a check.
     * @param string $key Key of the check.
     * @return string
     */
    public static function label(string $key): string
    {
        return self::LABELS[$key] ?? ucfirst(str_replace('_', ' ', $key));
    }

    /**
     * @description Sentence of the result of a check, with its values filled in; an age of 0
     *   (DURATION_VALUES - "written 0 min ago") is shown as "<1".
     * @param array{key: string, code: string, values?: array<string, int|float|bool|string>} $check Stored result.
     * @return string
     */
    public static function describe(array $check): string
    {
        $template = self::RESULTS["{$check['key']}.{$check['code']}"]
            ?? self::RESULTS["*.{$check['code']}"]
            ?? 'Result: ' . $check['code'] . '.';
        $values = [];
        foreach ($check['values'] ?? [] as $name => $value) {
            $values['{' . $name . '}'] = match (true) {
                is_bool($value) => $value ? 'yes' : 'no',
                $value === 0 && in_array($name, self::DURATION_VALUES, true) => '<1',
                default => (string) $value,
            };
        }

        // a value the result does not have (an older run, another version) is shown as '?'
        return (string) preg_replace('/\{[a-z_]+\}/', '?', strtr($template, $values));
    }
}
