<?php
/**
 * @file RealtimeHub.php
 * @path app/Support/Realtime/RealtimeHub.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Collects the signals of one request / job and sends them to the realtime server
 *   when it is over (plan 2.5): the audience is resolved at once (an ended session must be
 *   captured before it is deleted), the signal is queued only AFTER THE COMMIT of the database
 *   (a rolled back change sends nothing) and published when the answer was already sent
 *   (RealtimeServiceProvider: terminating, after every queued job) - never through the database
 *   queue, which sleeps up to 3 s.
 * @note A failure never breaks the request: an invalid signal or an unreachable server is logged
 *   with the type and the kind of error only (no ids, no data) and counted for Core → Stav systému
 *   (sendErrors()). In the unit tests an invalid signal throws - it is a programming error.
 * @note The same signal to the same channel goes once per request.
 * @note Deferred signals (signalDeferred() - the watchers of the models of the menu numbers):
 *   their audience is resolved ONCE when the request is over, however many records were saved
 *   (audit R-01: 30 saved variants cost 150 queries of audiences before).
 * @note A failed send pauses the sending for PAUSE_SECONDS (audit R-09): a server that hangs
 *   would otherwise hold every PHP worker for the timeouts; the skipped signals count as failed.
 * @note Nothing is sent from the console commands of the database (migrate, db:seed - audit
 *   R-16): a deploy runs them before the realtime server of the release starts.
 * @dependencies Signal, Audience, PusherPublisher, config/realtime.php, DB, Cache, Log
 */

namespace App\Support\Realtime;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class RealtimeHub
{
    /** @description Event name of every message (the browser listens to this one). */
    public const EVENT = 'signal';

    /** @description Cache key prefix of the hourly counters of failed sends. */
    public const ERRORS_KEY = 'realtime:send_errors:';

    /** @description Cache key of the pause after a failed send. */
    public const PAUSE_KEY = 'realtime:paused';

    /** @description Seconds without sending after a failed send. */
    public const PAUSE_SECONDS = 30;

    /** @description Console commands that never send (schema and base data of a deploy). */
    public const SILENT_COMMANDS = ['migrate', 'migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback', 'db:seed', 'db:wipe'];

    /** @var array<string, array{0: Signal, 1: array<string, true>}> Queued signals by identity. */
    protected array $pending = [];

    /** @var array<string, array{0: Signal, 1: \Closure(): Audience}> Deferred signals by key - audience resolved at flush(). */
    protected array $deferred = [];

    public function __construct(protected readonly PusherPublisher $publisher)
    {
    }

    /**
     * @description Queues a signal for the sessions of an audience (after the commit).
     * @param string $type Registered type.
     * @param array<string, int> $ids Ids of the changed records.
     * @param Audience $audience Receiving sessions.
     * @return void
     */
    public function signal(string $type, array $ids, Audience $audience): void
    {
        if (!$this->sends()) {
            return;
        }
        try {
            $signal = new Signal($type, $ids);
            $channels = $audience->channels();
        } catch (Throwable $e) {
            if (app()->runningUnitTests()) {
                throw $e;
            }
            Log::warning('realtime: signal dropped', ['type' => $type, 'error' => $e::class]);

            return;
        }
        if ($channels === []) {
            return;
        }
        DB::afterCommit(fn () => $this->queue($signal, $channels));
    }

    /**
     * @description Adds a committed signal to the ones of this request.
     * @param Signal $signal Signal.
     * @param array<int, string> $channels Channels.
     * @return void
     */
    protected function queue(Signal $signal, array $channels): void
    {
        $key = $signal->key();
        $this->pending[$key] ??= [$signal, []];
        foreach ($channels as $channel) {
            $this->pending[$key][1][$channel] = true;
        }
    }

    /**
     * @description Queues a signal whose audience is resolved only when the request / job is over,
     *   once per key - for signals that many saved records repeat (a product with its variants,
     *   a bulk change). The same key keeps the first signal and audience.
     * @param string $key Identity of the deferred signal (e.g. "watch:core.notifications.changed:shop").
     * @param string $type Registered type.
     * @param array<string, int> $ids Ids of the changed records.
     * @param \Closure(): Audience $audience Makes the receiving sessions (called at flush()).
     * @return void
     */
    public function signalDeferred(string $key, string $type, array $ids, \Closure $audience): void
    {
        if (!$this->sends()) {
            return;
        }
        try {
            $signal = new Signal($type, $ids);
        } catch (Throwable $e) {
            if (app()->runningUnitTests()) {
                throw $e;
            }
            Log::warning('realtime: signal dropped', ['type' => $type, 'error' => $e::class]);

            return;
        }
        DB::afterCommit(function () use ($key, $signal, $audience) {
            $this->deferred[$key] ??= [$signal, $audience];
        });
    }

    /**
     * @description Resolves the audiences of the deferred signals and queues them (start of flush()).
     * @return void
     */
    protected function resolveDeferred(): void
    {
        $deferred = $this->deferred;
        $this->deferred = [];
        foreach ($deferred as [$signal, $audience]) {
            try {
                $channels = $audience()->channels();
            } catch (Throwable $e) {
                if (app()->runningUnitTests()) {
                    throw $e;
                }
                Log::warning('realtime: signal dropped', ['type' => $signal->type, 'error' => $e::class]);
                continue;
            }
            if ($channels !== []) {
                $this->queue($signal, $channels);
            }
        }
    }

    /**
     * @description Whether signals are made at all: switched on, and not a console command of the
     *   database (migrate / db:seed of a deploy - audit R-16).
     * @return bool
     */
    protected function sends(): bool
    {
        return (bool) config('realtime.enabled')
            && !app()->runningConsoleCommand(...self::SILENT_COMMANDS);
    }

    /**
     * @description Sends the queued signals (end of the request / job).
     * @return void
     */
    public function flush(): void
    {
        $this->resolveDeferred();
        if ($this->pending === []) {
            // nothing to send - no look at the cache (every request and job ends here, audit A2-05)
            return;
        }
        $pending = $this->pending;
        $this->pending = [];
        $size = max(1, (int) config('realtime.max_channels_per_request'));
        $paused = self::paused();
        foreach ($pending as [$signal, $channels]) {
            foreach (array_chunk(array_keys($channels), $size) as $chunk) {
                if ($paused) {
                    // the server failed a moment ago - not waiting for its timeouts again
                    self::recordError();
                    continue;
                }
                try {
                    $this->publisher->publish($chunk, self::EVENT, $signal->payload());
                } catch (Throwable $e) {
                    self::recordError();
                    self::pause();
                    $paused = true;
                    // the answer of the server (PusherPublisher: "HTTP 401" = signature refused) -
                    // other exceptions only by class: their message may carry the signed URL
                    Log::warning('realtime: send failed', [
                        'type' => $signal->type,
                        'error' => $e::class === RuntimeException::class ? $e->getMessage() : $e::class,
                    ]);
                }
            }
        }
    }

    /**
     * @description Whether sending is paused after a recent failure.
     * @return bool
     */
    public static function paused(): bool
    {
        try {
            return Cache::has(self::PAUSE_KEY);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @description Pauses sending for PAUSE_SECONDS.
     * @return void
     */
    private static function pause(): void
    {
        try {
            Cache::put(self::PAUSE_KEY, 1, self::PAUSE_SECONDS);
        } catch (Throwable) {
            // the cache is down - every request tries again (the timeouts still bound it)
        }
    }

    /**
     * @description Counts one failed send (hourly counter, kept 2 hours).
     * @return void
     */
    public static function recordError(): void
    {
        try {
            $key = self::ERRORS_KEY . now()->format('YmdH');
            Cache::add($key, 0, 7200);
            Cache::increment($key);
        } catch (Throwable) {
            // the cache is down - the log line above is enough
        }
    }

    /**
     * @description Failed sends of this and the previous hour.
     * @return int
     */
    public static function sendErrors(): int
    {
        try {
            return (int) Cache::get(self::ERRORS_KEY . now()->format('YmdH'), 0)
                + (int) Cache::get(self::ERRORS_KEY . now()->subHour()->format('YmdH'), 0);
        } catch (Throwable) {
            return 0;
        }
    }
}
