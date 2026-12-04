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
 * @dependencies Signal, Audience, PusherPublisher, config/realtime.php, DB, Cache, Log
 */

namespace App\Support\Realtime;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class RealtimeHub
{
    /** @description Event name of every message (the browser listens to this one). */
    public const EVENT = 'signal';

    /** @description Cache key prefix of the hourly counters of failed sends. */
    public const ERRORS_KEY = 'realtime:send_errors:';

    /** @var array<string, array{0: Signal, 1: array<string, true>}> Queued signals by identity. */
    protected array $pending = [];

    /** @param PusherPublisher $publisher Sender of the HTTP API. */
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
        if (!config('realtime.enabled')) {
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
     * @description Sends the queued signals (end of the request / job).
     * @return void
     */
    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        $size = max(1, (int) config('realtime.max_channels_per_request'));
        foreach ($pending as [$signal, $channels]) {
            foreach (array_chunk(array_keys($channels), $size) as $chunk) {
                try {
                    $this->publisher->publish($chunk, self::EVENT, $signal->payload());
                } catch (Throwable $e) {
                    self::recordError();
                    Log::warning('realtime: send failed', ['type' => $signal->type, 'error' => $e::class]);
                }
            }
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
