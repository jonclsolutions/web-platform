<?php

/**
 * @file DemoCoreDataCommand.php
 * @path app/Console/Commands/DemoCoreDataCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Demo data of the core for a visual check of the administration on a LOCAL
 * installation (`php artisan demo:core`): fills the system log, the security events (with their
 * requests), the cookie consents and the personal calendar of the local test account over the
 * last days, so the system dashboard, the log, the security monitoring and the calendar show
 * realistic lines - working days busier than weekends, a slowly growing use, a week with a wave
 * of failed sign-ins, now and then an error, a refused action or an export.
 * @note Creates no account, role, permission, setting, legal document or anything else that
 *   changes how the installation works: sign-ins and changes are written for the accounts that
 *   already exist. Every demo row is marked and `--remove` deletes exactly them (a run first
 *   removes the rows of the previous one, so it can be repeated):
 *   - log rows: the description starts with "[demo] ";
 *   - security events: `"demo": true` in their context (their requests go with them - cascade);
 *   - cookie consents: the consent id starts with "de300000-";
 *   - calendar events: the title starts with "[demo] ".
 *   The addresses are from the ranges reserved for documentation (198.51.100.0/24,
 *   203.0.113.0/24), never real ones.
 * @security Refuses to run outside APP_ENV=local - never in production or on a test server.
 * @usage php artisan demo:core [--days=180] [--remove]
 * @dependencies CoreLog, CoreSecurityEvent, CoreSecurityEventHit table, CookieConsent,
 *   CoreCalendarEvent table, User, DevelopmentSeeder::TEST_EMAIL.
 */

namespace App\Console\Commands;

use App\Models\Core\CoreLog;
use App\Models\Core\CoreSecurityEvent;
use App\Models\Legal\CookieConsent;
use App\Models\User;
use Database\Seeders\DevelopmentSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DemoCoreDataCommand extends Command
{
    /** @var string */
    protected $signature = 'demo:core
        {--days=180 : How many days back the data reach (7-365)}
        {--remove : Only delete the demo data, write nothing}';

    /** @var string */
    protected $description = 'Fill the core with demo data for a visual check (local installation only)';

    /** @description Start of the description of a demo log row and of the title of a demo calendar event. */
    public const MARK = '[demo] ';

    /** @description Start of the id of a demo cookie consent. */
    public const CONSENT_PREFIX = 'de300000-';

    /** @description Rows of one insert. */
    private const CHUNK = 500;

    /** @description Areas of the log the changes are written to (labelled on the log page). */
    private const CHANGE_MODULES = ['CoreRole', 'User', 'Legal', 'Core', 'CoreLanguage', 'CoreExternalLink', 'CoreCalendarEvent'];

    /** @description Security events: type => severity (types the security monitoring knows). */
    private const SECURITY_TYPES = [
        'login_failed'                => 'warning',
        'scan_probe'                  => 'warning',
        'throttle_exceeded'           => 'warning',
        'permission_denied'           => 'warning',
        'invalid_signed_url'          => 'warning',
        'login_brute_force_suspected' => 'critical',
        'path_traversal_attempt'      => 'critical',
        'form_honeypot'               => 'info',
    ];

    /** @description Paths of the requests of the security events. */
    private const PROBE_PATHS = ['/wp-login.php', '/.env', '/api/login', '/admin/config.php', '/api/core/users', '/phpmyadmin/', '/api/public/contact'];

    /**
     * @description Writes (or with --remove only deletes) the demo data.
     * @return int Command::SUCCESS, Command::FAILURE outside APP_ENV=local or with a bad --days.
     */
    public function handle(): int
    {
        if (!app()->environment('local')) {
            $this->error('demo:core runs only on a local installation (APP_ENV=local).');

            return self::FAILURE;
        }
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 7, 'max_range' => 365]]);
        if ($days === false) {
            $this->error('--days must be a whole number from 7 to 365.');

            return self::FAILURE;
        }

        $removed = $this->remove();
        $this->info("Removed demo rows: {$removed}.");
        if ($this->option('remove')) {
            return self::SUCCESS;
        }

        mt_srand(20261207);
        $users = User::query()->orderBy('id')->get(['id', 'user_email'])->map(fn (User $u) => ['id' => $u->id, 'email' => $u->user_email])->all();
        $logs = $this->logRows($days, $users);
        foreach (array_chunk($logs, self::CHUNK) as $chunk) {
            CoreLog::query()->insert($chunk);
        }
        $events = $this->securityEvents($days);
        $consents = $this->cookieConsents($days);
        $calendar = $this->calendarEvents();

        $this->info(sprintf('Written: %d log rows, %d security events, %d cookie consents, %d calendar events.', count($logs), $events, $consents, $calendar));

        return self::SUCCESS;
    }

    /**
     * @description Deletes every demo row (by its mark).
     * @return int Number of deleted rows.
     */
    private function remove(): int
    {
        $events = CoreSecurityEvent::query()->where('context_data', 'like', '%"demo":true%')->pluck('id');
        // the requests of an event go with it (cascade) - deleted first anyway, whatever the engine
        DB::table('core_security_event_hits')->whereIn('event_id', $events)->delete();

        return CoreLog::query()->where('description', 'like', '[demo] %')->delete()
            + CoreSecurityEvent::query()->whereIn('id', $events)->delete()
            + CookieConsent::query()->where('consent_id', 'like', self::CONSENT_PREFIX . '%')->delete()
            + DB::table('core_calendar_events')->where('title', 'like', '[demo] %')->delete();
    }

    /**
     * @description Rows of the system log, day by day: sign-ins (with sign-outs and 2FA codes) of
     *   the existing accounts, failed sign-ins (a wave two weeks ago), changes of data, now and
     *   then a refused action, an export and an error.
     * @param int $days Days back.
     * @param array<int, array{id: int, email: string}> $users Existing accounts.
     * @return array<int, array<string, mixed>>
     */
    private function logRows(int $days, array $users): array
    {
        $rows = [];
        for ($d = $days; $d >= 0; $d--) {
            $day = now()->subDays($d)->startOfDay();
            $weekend = $day->isWeekend();
            $growth = 1 + ($days - $d) / max(1, $days);
            $at = fn (int $from = 420, int $to = 1140): Carbon => $day->copy()->addMinutes(mt_rand($from, $to));
            $user = fn () => $users === [] ? null : $users[mt_rand(0, count($users) - 1)];

            for ($i = 0, $n = (int) round(($weekend ? 1.5 : 6) * $growth) + mt_rand(0, 3); $i < $n; $i++) {
                $who = $user();
                $time = $at();
                $rows[] = $this->row('Auth', 'login_2fa_challenge_sent', '2FA code sent' . ($who ? ": {$who['email']}" : ''), $time->copy()->subMinute(), $who);
                $rows[] = $this->row('Auth', 'login_success', 'User logged in' . ($who ? ": {$who['email']}" : ''), $time, $who, entity: $who);
                if (mt_rand(0, 1)) {
                    $rows[] = $this->row('Auth', 'logout', 'User logged out' . ($who ? ": {$who['email']}" : ''), $time->copy()->addMinutes(mt_rand(10, 240)), $who);
                }
            }
            $wave = $d >= 12 && $d <= 16 ? mt_rand(6, 14) : 0;
            for ($i = 0, $n = mt_rand(0, 2) + $wave; $i < $n; $i++) {
                $type = ['login_failed', 'login_failed', 'login_failed', 'login_captcha_failed', 'login_blocked'][mt_rand(0, 4)];
                $rows[] = $this->row('Auth', $type, 'Failed login attempt for: a***@example.com', $at(0, 1439), null, '203.0.113.' . mt_rand(2, 250));
            }
            for ($i = 0, $n = $weekend ? mt_rand(0, 2) : mt_rand(3, 12); $i < $n; $i++) {
                $type = ['create', 'update', 'update', 'update', 'soft_delete', 'restore', 'sync_permissions'][mt_rand(0, 6)];
                $module = self::CHANGE_MODULES[mt_rand(0, count(self::CHANGE_MODULES) - 1)];
                $rows[] = $this->row($module, $type, "{$module} #" . mt_rand(1, 60) . " {$type}", $at(480, 1080), $user());
            }
            if (mt_rand(0, 4) === 0) {
                $rows[] = $this->row('CoreRole', ['update_denied', 'delete_denied', 'create_denied'][mt_rand(0, 2)], 'Action refused: missing permission', $at(), $user());
            }
            if (!$weekend && mt_rand(0, 3) === 0) {
                $format = ['csv', 'xlsx', 'json'][mt_rand(0, 2)];
                $rows[] = $this->row('Export', "export_{$format}", 'Exported ' . mt_rand(10, 400) . ' records (' . strtoupper($format) . ') from api/core/logs', $at(), $user());
            }
            if (mt_rand(0, 9) === 0) {
                $rows[] = $this->row('Application', ['error', 'log_error', 'log_warning'][mt_rand(0, 2)], 'Mail delivery failed (timeout)', $at(0, 1439), null, 'system');
            }
        }

        return $rows;
    }

    /**
     * @description One row of the system log.
     * @param string $module Area of the log.
     * @param string $type Event type.
     * @param string $text Description (the mark is added).
     * @param Carbon $at Moment (local, stored in UTC).
     * @param array{id: int, email: string}|null $actor Account that did it.
     * @param string|null $origin Address (default: a documentation address).
     * @param array{id: int, email: string}|null $entity Account the row is about (a sign-in).
     * @return array<string, mixed>
     */
    private function row(string $module, string $type, string $text, Carbon $at, ?array $actor, ?string $origin = null, ?array $entity = null): array
    {
        return [
            'origin'               => $origin ?? '198.51.100.' . mt_rand(2, 250),
            'event_type'           => $type,
            'module'               => $module,
            'description'          => self::MARK . $text,
            'affected_entity_type' => $entity ? 'User' : null,
            'affected_entity_id'   => $entity['id'] ?? null,
            'user_id'              => $type === 'login_success' ? null : ($actor['id'] ?? null),
            'user_plain'           => $actor['email'] ?? 'system',
            'created_at'           => $this->past($at)->utc(),
        ];
    }

    /**
     * @description A generated moment of today that is still ahead becomes a moment of the last
     *   hour - demo data never lie in the future.
     * @param Carbon $at The moment.
     * @return Carbon A copy, not after now.
     */
    private function past(Carbon $at): Carbon
    {
        return $at->greaterThan(now()) ? now()->subMinutes(mt_rand(1, 59)) : $at->copy();
    }

    /**
     * @description Security events of the period: a few a week (more in the wave of failed
     *   sign-ins), the newest waiting for a triage, the older ones reviewed; each with one request.
     * @param int $days Days back.
     * @return int Number of the events.
     */
    private function securityEvents(int $days): int
    {
        $types = array_keys(self::SECURITY_TYPES);
        $count = 0;
        for ($d = $days; $d >= 0; $d--) {
            $n = mt_rand(0, 100) < 45 ? 1 : 0;
            $n += $d >= 12 && $d <= 16 ? mt_rand(2, 4) : 0;
            for ($i = 0; $i < $n; $i++, $count++) {
                $type = $d >= 12 && $d <= 16 && $i > 0 ? 'login_brute_force_suspected' : $types[mt_rand(0, count($types) - 1)];
                $first = $this->past(now()->subDays($d)->startOfDay()->addMinutes(mt_rand(0, 1439)));
                $last = $this->past($first->copy()->addMinutes(mt_rand(0, 180)));
                $path = self::PROBE_PATHS[mt_rand(0, count(self::PROBE_PATHS) - 1)];
                $status = $d <= 6 ? (mt_rand(0, 2) ? 'new' : 'reviewed') : ['reviewed', 'reviewed', 'false_positive', 'confirmed_attack'][mt_rand(0, 3)];
                $id = DB::table('core_security_events')->insertGetId([
                    'fingerprint'   => hash('sha256', "demo|{$d}|{$i}|" . mt_rand()),
                    'event_type'    => $type,
                    'severity'      => self::SECURITY_TYPES[$type],
                    'ip_address'    => '203.0.113.' . mt_rand(2, 250),
                    'user_agent'    => 'Mozilla/5.0 (demo)',
                    'route'         => $path,
                    'method'        => $path === '/api/login' ? 'POST' : 'GET',
                    'occurrences'   => mt_rand(1, 25),
                    'first_seen_at' => $first->copy()->utc(),
                    'last_seen_at'  => $last->copy()->utc(),
                    'status'        => $status,
                    'context_data'  => json_encode(['demo' => true]),
                    'created_at'    => $first->copy()->utc(),
                    'updated_at'    => $last->copy()->utc(),
                ]);
                DB::table('core_security_event_hits')->insert([
                    'event_id' => $id, 'hit_key' => hash('sha256', "demo|{$id}"), 'method' => $path === '/api/login' ? 'POST' : 'GET',
                    'path' => $path, 'query_keys' => null, 'note' => 'demo', 'hits' => mt_rand(1, 25),
                    'first_at' => $first->copy()->utc(), 'last_at' => $last->copy()->utc(),
                ]);
            }
        }

        return $count;
    }

    /**
     * @description Cookie consents of the visitors (anonymous): more on working days, about 60 %
     *   allow analytics, about a third marketing.
     * @param int $days Days back.
     * @return int Number of the consents.
     */
    private function cookieConsents(int $days): int
    {
        $rows = [];
        for ($d = $days; $d >= 0; $d--) {
            $day = now()->subDays($d)->startOfDay();
            for ($i = 0, $n = $day->isWeekend() ? mt_rand(0, 3) : mt_rand(1, 7); $i < $n; $i++) {
                $rows[] = [
                    'consent_id' => self::CONSENT_PREFIX . sprintf('0000-4000-8000-%012d', count($rows) + 1),
                    'version'    => 1,
                    'functional' => true,
                    'analytics'  => mt_rand(0, 99) < 60,
                    'marketing'  => mt_rand(0, 99) < 35,
                    'created_at' => $this->past($day->copy()->addMinutes(mt_rand(360, 1380)))->utc(),
                ];
            }
        }
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            CookieConsent::query()->insert($chunk);
        }

        return count($rows);
    }

    /**
     * @description A few personal calendar events of the local test account this month (one
     *   open in the past = overdue); nothing without the account.
     * @return int Number of the events.
     */
    private function calendarEvents(): int
    {
        $owner = User::query()->where('user_email', DevelopmentSeeder::TEST_EMAIL)->value('id');
        if ($owner === null) {
            return 0;
        }
        $events = [
            [-3, '09:00', 'Zkontrolovat zálohy', false],
            [-1, null, 'Poslat podklady účetní', true],
            [0, '14:30', 'Schůzka k redesignu nástěnky', false],
            [2, '10:00', 'Revize oprávnění rolí', false],
            [6, null, 'Obnovit certifikát', false],
            [12, '08:30', 'Kontrola bezpečnostních událostí', false],
        ];
        foreach ($events as [$offset, $time, $title, $done]) {
            DB::table('core_calendar_events')->insert([
                'user_id' => $owner, 'date' => now()->addDays($offset)->toDateString(), 'time' => $time,
                'title' => self::MARK . $title, 'note' => null, 'is_done' => $done,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return count($events);
    }
}
