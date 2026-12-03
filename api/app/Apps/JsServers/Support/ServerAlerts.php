<?php
/**
 * @file ServerAlerts.php
 * @path app/Apps/JsServers/Support/ServerAlerts.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mails of JS Servery: one e-mail when a server gets a problem and one when the
 *   problem is gone - to the sysadmins who switched them on (JS Servery → Nastavení,
 *   js_servers_recipients). A problem of a server is
 *   - the server is silent: its last report is older than `js-servers.silent_after_minutes` (30)
 *     - key SILENT;
 *   - a check of its last report fails (`fail`) - one problem per check (its key).
 *   Warnings and servers that never reported are not e-mailed (the page and the badge show them).
 * @note Delivery - the same rules as the e-mails of the system status (SystemStatusAlerts), so no
 *   e-mail is lost: the state of every server with a problem is stored (js_servers_alerts) - for
 *   every open problem the accounts its problem e-mail was DELIVERED to, for every fixed one the
 *   accounts whose resolved e-mail is still to be delivered. Every run (every 5 minutes) sends what
 *   is missing - one problem e-mail and one resolved e-mail per account at most, each naming every
 *   server it is about:
 *   - a new problem opens at most once per `js-servers.alert_cooldown_minutes` (a cache key - a
 *     server that keeps switching does not flood the inbox; without the cache it opens);
 *   - every recipient not told about an open problem yet is told - also a sysadmin who switched the
 *     e-mails on during the problem;
 *   - a problem that is gone moves to "resolved"; the accounts told about it get the resolved
 *     e-mail; a problem back before that is held and its e-mail goes out when it is gone again;
 *   - an e-mail that was not delivered is NOT marked as sent - the next run tries again, until it
 *     is delivered or the account stops being a recipient (pending()).
 * @note A blocked or deleted server has no problems: its open ones are closed and the accounts told
 *   about them get the resolved e-mail saying why (the row keeps the name and the domain of a
 *   deleted server until then).
 * @note No false alarm after an outage of the central installation: while it was down, the
 *   reports of every server were lost, so right after it every server looks silent. A server is
 *   reported silent only when this evaluation has run without a pause (longer than GAP_MINUTES) for
 *   `silent_after_minutes` - until then a silent problem neither opens nor closes (watchingSince();
 *   without the cache the silent problems wait - the cache check of the central installation fails
 *   meanwhile and its own system status e-mails).
 * @note The e-mails are sent at once, not through the queue. When the mail server does not answer
 *   the run stops sending (the others wait for the next run). Every failure goes to the server log
 *   (the class of the error only, SystemStatus::log()) and never stops the run. One run at a time
 *   (cache lock; without the cache it runs without it - better twice than never).
 * @note Recipients: the account has the sysadmin role, switched the e-mails on, is activated, not
 *   blocked, not deleted and allowed by the e-mail access policy. No other account ever gets them.
 * @dependencies JsServersServer, JsServersReport, JsServersAlert, JsServersRecipient,
 *   ServerAlertMail, SystemStatus (log), SystemStatusTexts, CheckResult, CoreEmailAccessRule,
 *   AccountAuthority
 */

namespace App\Apps\JsServers\Support;

use App\Apps\JsServers\Mail\ServerAlertMail;
use App\Apps\JsServers\Models\JsServersAlert;
use App\Apps\JsServers\Models\JsServersRecipient;
use App\Apps\JsServers\Models\JsServersReport;
use App\Apps\JsServers\Models\JsServersServer;
use App\Models\Core\CoreEmailAccessRule;
use App\Models\User;
use App\Support\Auth\AccountAuthority;
use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\SystemStatus;
use App\Support\SystemStatus\SystemStatusTexts;
use App\Support\Time\AppTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

final class ServerAlerts
{
    /** @description Key of the problem "the server is silent" (never the key of a check - CheckResult::CODE_PATTERN). */
    public const SILENT = '_silent';

    /** @description How often the scheduler runs the evaluation (minutes, JsServersApp::schedule()). */
    public const INTERVAL_MINUTES = 5;

    /** @description A longer pause between two runs = the central installation was down (see the class note). */
    public const GAP_MINUTES = 15;

    /** @description Cache lock of a run. */
    public const LOCK = 'js-servers:alerts';

    /** @description Seconds the lock is held at most. */
    public const LOCK_SECONDS = 300;

    /** @description Cache key prefix of the cooldown of a problem (prefix + server id + ':' + key). */
    public const COOLDOWN_PREFIX = 'js-servers:alert:';

    /** @description Cache key of the time of the last run (unix seconds). */
    public const LAST_RUN_KEY = 'js-servers:alerts:last-run';

    /** @description Cache key of the time since the runs go without a pause (unix seconds). */
    public const WATCHING_KEY = 'js-servers:alerts:watching';

    /** @var bool The mail server did not answer in this run - the other e-mails wait. */
    private bool $transportDown = false;

    /**
     * @description One evaluation (see the class description), one at a time.
     * @return int|null E-mails not delivered (sent again by the next run); null = another run is in progress.
     */
    public function run(): ?int
    {
        $lock = null;
        try {
            $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
            if (!$lock->get()) {
                return null;
            }
        } catch (\Throwable) {
            $lock = null;
        }

        try {
            return $this->process(now());
        } finally {
            try {
                $lock?->release();
            } catch (\Throwable) {
                // the lock expires by itself
            }
        }
    }

    /**
     * @description Compares the servers with the stored state, sends the missing e-mails and stores
     *   the new state.
     * @param Carbon $now Time of the run.
     * @return int E-mails not delivered.
     */
    private function process(Carbon $now): int
    {
        $silentMayOpen = self::watchingSince($now)->lte($now->copy()->subMinutes((int) config('js-servers.silent_after_minutes', 30)));
        $servers = JsServersServer::query()->get()->keyBy('id');
        $alerts = JsServersAlert::query()->get()->keyBy('server_id');
        $checks = self::latestChecks($servers);

        $states = [];
        $failing = [];
        foreach ($servers->keys()->merge($alerts->keys())->unique()->sort()->values() as $id) {
            $state = self::state($alerts->get($id));
            $failing[$id] = self::failing($servers->get($id), $state, $checks[$id] ?? [], $silentMayOpen);

            // open problems that are gone: the accounts told about them wait for the resolved e-mail
            foreach ($state['open'] as $key => $ids) {
                if (!in_array($key, $failing[$id], true)) {
                    $state['resolved'][$key] = self::ids(array_merge($state['resolved'][$key] ?? [], $ids));
                    unset($state['open'][$key]);
                }
            }
            // new problems (the accounts still waiting for a resolved e-mail of it know it already)
            foreach ($failing[$id] as $key) {
                if (!array_key_exists($key, $state['open']) && $this->claim($id, $key)) {
                    $state['open'][$key] = $state['resolved'][$key] ?? [];
                    unset($state['resolved'][$key]);
                }
            }
            $states[$id] = $state;
        }

        $this->transportDown = false;
        $undelivered = $this->deliver($states, $failing, $servers, $alerts, $checks);

        foreach ($states as $id => $state) {
            $alert = $alerts->get($id);
            if ($state['open'] === [] && $state['resolved'] === []) {
                $alert?->delete();
                continue;
            }
            $alert ??= new JsServersAlert(['server_id' => $id]);
            $server = $servers->get($id);
            if ($server !== null) {
                $alert->name = $server->name;
                $alert->domain = $server->domain;
            }
            $alert->open = $state['open'];
            $alert->resolved = $state['resolved'];
            $alert->save();
        }

        return $undelivered;
    }

    /**
     * @description The problems of a server now (see the class description).
     * @param JsServersServer|null $server The server (null = deleted).
     * @param array{open: array<string, array<int, int>>, resolved: array<string, array<int, int>>} $state Its stored state.
     * @param array<int, array<string, mixed>> $checks Checks of its last report.
     * @param bool $silentMayOpen The evaluation ran long enough to tell a new silent server.
     * @return array<int, string> Keys of the problems.
     */
    private static function failing(?JsServersServer $server, array $state, array $checks, bool $silentMayOpen): array
    {
        $current = $server?->state();
        if ($current === null || $current === JsServersServer::STATE_BLOCKED || $current === JsServersServer::STATE_NEVER) {
            return [];
        }
        $keys = array_values(array_column(array_filter(
            $checks,
            fn (array $check) => ($check['status'] ?? null) === CheckResult::FAIL && is_string($check['key'] ?? null)
        ), 'key'));
        if ($current === JsServersServer::STATE_SILENT) {
            // nothing new is known: the open problems stay (also when the last report is gone already)
            $keys = array_merge($keys, array_keys($state['open']));
            // right after an outage of the central installation a silent problem does not open
            if ($silentMayOpen || array_key_exists(self::SILENT, $state['open'])) {
                $keys[] = self::SILENT;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * @description The checks of the last report of every server whose last report failed
     *   (not blocked) - one query.
     * @param Collection<int, JsServersServer> $servers The servers by id.
     * @return array<int, array<int, array<string, mixed>>> Server id => checks.
     */
    private static function latestChecks(Collection $servers): array
    {
        $ids = $servers->filter(fn (JsServersServer $server) => !$server->is_blocked && $server->last_failed > 0)->keys()->all();
        if ($ids === []) {
            return [];
        }
        $newest = JsServersReport::query()->selectRaw('MAX(id)')->whereIn('server_id', $ids)->groupBy('server_id');

        return JsServersReport::query()->whereIn('id', $newest)->get(['server_id', 'checks'])
            ->mapWithKeys(fn (JsServersReport $report) => [(int) $report->server_id => is_array($report->checks) ? array_values(array_filter($report->checks, 'is_array')) : []])
            ->all();
    }

    /**
     * @description Sends every missing e-mail and records the delivered ones in the states.
     * @param array<int, array{open: array<string, array<int, int>>, resolved: array<string, array<int, int>>}> $states States by server id (changed).
     * @param array<int, array<int, string>> $failing Problems of every server now.
     * @param Collection<int, JsServersServer> $servers The servers by id.
     * @param Collection<int, JsServersAlert> $alerts The stored rows by server id (names of deleted servers).
     * @param array<int, array<int, array<string, mixed>>> $checks Checks of the last reports.
     * @return int E-mails not delivered.
     */
    private function deliver(array &$states, array $failing, Collection $servers, Collection $alerts, array $checks): int
    {
        if ($states === []) {
            return 0;
        }
        try {
            $recipients = self::recipients();
        } catch (\Throwable $e) {
            SystemStatus::log('JS Servery e-mail: the recipients cannot be read (' . get_class($e) . ').');

            // nothing is marked as sent - the next run tries again
            return 1;
        }

        // an account that stopped being a recipient does not get the resolved e-mail any more
        $ids = $recipients->map(fn (User $user) => (int) $user->id)->all();
        foreach ($states as $id => $state) {
            foreach ($state['resolved'] as $key => $waiting) {
                $states[$id]['resolved'][$key] = array_values(array_intersect($waiting, $ids));
                if ($states[$id]['resolved'][$key] === []) {
                    unset($states[$id]['resolved'][$key]);
                }
            }
        }

        $undelivered = 0;
        foreach ($recipients as $user) {
            $account = (int) $user->id;

            $problems = [];
            foreach ($states as $id => $state) {
                $keys = array_keys(array_filter($state['open'], fn (array $told) => !in_array($account, $told, true)));
                if ($keys !== []) {
                    $problems[$id] = $keys;
                }
            }
            if ($problems !== []) {
                if ($this->send($user, new ServerAlertMail(ServerAlertMail::PROBLEM, self::entries(ServerAlertMail::PROBLEM, $problems, $servers, $alerts, $checks)))) {
                    foreach ($problems as $id => $keys) {
                        foreach ($keys as $key) {
                            $states[$id]['open'][$key] = self::ids(array_merge($states[$id]['open'][$key], [$account]));
                        }
                    }
                } else {
                    $undelivered++;
                }
            }

            // a problem back again is held (see the class description)
            $resolved = [];
            foreach ($states as $id => $state) {
                $keys = array_keys(array_filter(
                    $state['resolved'],
                    fn (array $waiting, string $key) => in_array($account, $waiting, true) && !in_array($key, $failing[$id], true),
                    ARRAY_FILTER_USE_BOTH
                ));
                if ($keys !== []) {
                    $resolved[$id] = $keys;
                }
            }
            if ($resolved !== []) {
                if ($this->send($user, new ServerAlertMail(ServerAlertMail::RESOLVED, self::entries(ServerAlertMail::RESOLVED, $resolved, $servers, $alerts, $checks)))) {
                    foreach ($resolved as $id => $keys) {
                        foreach ($keys as $key) {
                            $states[$id]['resolved'][$key] = array_values(array_diff($states[$id]['resolved'][$key], [$account]));
                            if ($states[$id]['resolved'][$key] === []) {
                                unset($states[$id]['resolved'][$key]);
                            }
                        }
                    }
                } else {
                    $undelivered++;
                }
            }
        }

        return $undelivered;
    }

    /**
     * @description The servers of one e-mail with the lines of their problems.
     * @param string $kind ServerAlertMail::PROBLEM or RESOLVED.
     * @param array<int, array<int, string>> $problems Server id => keys of the problems.
     * @param Collection<int, JsServersServer> $servers The servers by id.
     * @param Collection<int, JsServersAlert> $alerts The stored rows by server id.
     * @param array<int, array<int, array<string, mixed>>> $checks Checks of the last reports.
     * @return array<int, array{id: int, name: string, domain: string, removed: bool, note: string|null, items: array<int, array{key: string, label: string, text: string}>}>
     */
    private static function entries(string $kind, array $problems, Collection $servers, Collection $alerts, array $checks): array
    {
        $entries = [];
        foreach ($problems as $id => $keys) {
            $server = $servers->get($id);
            $note = match (true) {
                $kind === ServerAlertMail::PROBLEM => null,
                $server === null => 'The server was removed from JS Servery - it is not watched any more.',
                (bool) $server->is_blocked => 'The server was blocked - its reports are refused, it is not watched.',
                default => null,
            };
            $items = [];
            foreach ($keys as $key) {
                $items[] = [
                    'key'   => $key,
                    'label' => $key === self::SILENT ? 'Silent' : SystemStatusTexts::label($key),
                    'text'  => match (true) {
                        $note !== null => '',
                        $kind === ServerAlertMail::RESOLVED => $key === self::SILENT ? 'Reports again.' : 'Works again.',
                        $key === self::SILENT => self::silentText($server),
                        default => self::checkText($key, $checks[$id] ?? []),
                    },
                ];
            }
            $entries[] = [
                'id'      => (int) $id,
                'name'    => (string) ($server?->name ?? $alerts->get($id)?->name ?? ''),
                'domain'  => (string) ($server?->domain ?? $alerts->get($id)?->domain ?? ''),
                'removed' => $server === null,
                'note'    => $note,
                'items'   => $items,
            ];
        }

        return $entries;
    }

    /**
     * @description "No report for 47 minutes - the last one at 01.12.2026 19:42."
     * @param JsServersServer|null $server The silent server.
     * @return string
     */
    private static function silentText(?JsServersServer $server): string
    {
        $last = $server?->last_report_at;
        if ($last === null) {
            return 'No report.';
        }

        return 'No report for ' . (int) floor($last->diffInMinutes(now(), true)) . ' minutes - the last one at ' . AppTime::display($last, 'd.m.Y H:i T') . '.';
    }

    /**
     * @description The sentence of a failing check of the last report.
     * @param string $key Key of the check.
     * @param array<int, array<string, mixed>> $checks Checks of the last report.
     * @return string
     */
    private static function checkText(string $key, array $checks): string
    {
        foreach ($checks as $check) {
            if (($check['key'] ?? null) === $key && is_string($check['code'] ?? null)) {
                return SystemStatusTexts::describe($check);
            }
        }

        return 'Fails in the last report.';
    }

    /**
     * @description Since when the evaluation runs without a pause; remembers this run (see the
     *   class note).
     * @param Carbon $now Time of the run.
     * @return Carbon Now when the cache is down or the last run is older than GAP_MINUTES.
     */
    public static function watchingSince(Carbon $now): Carbon
    {
        try {
            $last = self::timestamp(Cache::get(self::LAST_RUN_KEY));
            $since = self::timestamp(Cache::get(self::WATCHING_KEY));
            if ($last === null || $since === null || $last < $now->getTimestamp() - self::GAP_MINUTES * 60 || $since > $now->getTimestamp()) {
                $since = $now->getTimestamp();
            }
            Cache::put(self::WATCHING_KEY, $since, now()->addDay());
            Cache::put(self::LAST_RUN_KEY, $now->getTimestamp(), now()->addDay());

            return Carbon::createFromTimestamp($since, (string) config('app.timezone'));
        } catch (\Throwable) {
            return $now->copy();
        }
    }

    /**
     * @description Time of the last run (the settings page), null when unknown.
     * @return Carbon|null
     */
    public static function lastRun(): ?Carbon
    {
        try {
            $last = self::timestamp(Cache::get(self::LAST_RUN_KEY));
        } catch (\Throwable) {
            return null;
        }

        return $last !== null ? Carbon::createFromTimestamp($last, (string) config('app.timezone')) : null;
    }

    /**
     * @description A stored time (unix seconds) - the Redis store gives numbers back as strings.
     * @param mixed $value Stored value.
     * @return int|null Null when it is not a whole number above 0.
     */
    private static function timestamp(mixed $value): ?int
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return (int) $value > 0 ? (int) $value : null;
        }

        return null;
    }

    /**
     * @description The alert state stored in a row, read defensively.
     * @param JsServersAlert|null $alert The row (null = nothing stored).
     * @return array{open: array<string, array<int, int>>, resolved: array<string, array<int, int>>}
     */
    public static function state(?JsServersAlert $alert): array
    {
        $group = function (mixed $items): array {
            $result = [];
            foreach (is_array($items) ? $items : [] as $key => $ids) {
                if (is_string($key) && ($key === self::SILENT || preg_match(CheckResult::CODE_PATTERN, $key))) {
                    $result[$key] = self::ids(is_array($ids) ? $ids : []);
                }
            }

            return $result;
        };

        return ['open' => $group($alert?->open), 'resolved' => $group($alert?->resolved)];
    }

    /**
     * @description Accounts that get the e-mails (see the class description).
     * @return Collection<int, User>
     */
    public static function recipients(): Collection
    {
        $allowed = CoreEmailAccessRule::policyChecker();

        return User::query()
            ->whereIn('id', JsServersRecipient::query()->select('user_id'))
            ->where('is_blocked', false)
            ->whereNotNull('activated_at')
            ->whereHas('roles', fn ($query) => $query->where('role_name', AccountAuthority::SYSADMIN_ROLE_NAME))
            ->orderBy('id')
            ->get()
            ->filter(fn (User $user) => $allowed((string) $user->user_email))
            ->values();
    }

    /**
     * @description E-mails waiting for the next run: for every recipient one problem e-mail when
     *   it was not told about an open problem yet, one resolved e-mail when one waits for it.
     * @return int
     */
    public static function pending(): int
    {
        $states = JsServersAlert::query()->get()->map(fn (JsServersAlert $alert) => self::state($alert));
        $pending = 0;
        foreach (self::recipients() as $user) {
            $id = (int) $user->id;
            $pending += (int) $states->contains(fn (array $state) => array_filter($state['open'], fn (array $told) => !in_array($id, $told, true)) !== []);
            $pending += (int) $states->contains(fn (array $state) => array_filter($state['resolved'], fn (array $waiting) => in_array($id, $waiting, true)) !== []);
        }

        return $pending;
    }

    /**
     * @description Takes the cooldown of a problem of a server.
     * @param int $id Id of the server.
     * @param string $key Key of the problem.
     * @return bool True = the problem may open now.
     */
    private function claim(int $id, string $key): bool
    {
        try {
            return Cache::add(self::COOLDOWN_PREFIX . "{$id}:{$key}", true, now()->addMinutes((int) config('js-servers.alert_cooldown_minutes', 60)));
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * @description Sends one e-mail to one account (at once, see the class description).
     * @param User $user Recipient.
     * @param ServerAlertMail $mail The e-mail.
     * @return bool True = delivered to the mail server.
     */
    private function send(User $user, ServerAlertMail $mail): bool
    {
        if ($this->transportDown) {
            return false;
        }
        try {
            Mail::to($user->user_email)->send($mail);

            return true;
        } catch (TransportExceptionInterface $e) {
            $this->transportDown = true;
            SystemStatus::log('JS Servery e-mails were not sent - the mail server does not answer (' . get_class($e) . '); the next run tries again.');
        } catch (\Throwable $e) {
            SystemStatus::log('JS Servery e-mail was not sent (' . get_class($e) . '); the next run tries again.');
        }

        return false;
    }

    /**
     * @description Account ids: whole numbers above 0, each once, sorted.
     * @param array<int, mixed> $ids Values.
     * @return array<int, int>
     */
    private static function ids(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            fn ($id) => is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : 0,
            $ids
        ), fn (int $id) => $id > 0)));
        sort($ids);

        return $ids;
    }
}
