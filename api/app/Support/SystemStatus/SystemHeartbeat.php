<?php
/**
 * @file SystemHeartbeat.php
 * @path app/Support/SystemStatus/SystemHeartbeat.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Last sign of life of the background processes (table core_system_heartbeats):
 *   - `queue` - written by the queue worker each time it asks the queue for a job (event
 *     JobPopping, registered in AppServiceProvider - fired by `queue:work` in production and by
 *     every run of `queue:listen` locally alike), at most once a minute per worker process;
 *   - `scheduler` - written by the scheduler every minute (routes/console.php).
 *   QueueWorkerCheck and SchedulerCheck read their age. Stored in the database, not in the cache,
 *   so a cache outage or a cache clear does not look like a stopped worker.
 * @note A failed write is ignored (the database may be down - DatabaseCheck reports that); the
 *   check then sees the older beat.
 * @dependencies table core_system_heartbeats
 */

namespace App\Support\SystemStatus;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class SystemHeartbeat
{
    public const QUEUE = 'queue';
    public const SCHEDULER = 'scheduler';

    /** @description The worker writes its beat at most once per this many seconds. */
    public const QUEUE_WRITE_SECONDS = 60;

    /** @var int|null Time of the last write of the queue beat in this process. */
    private static ?int $queueWrittenAt = null;

    /**
     * @description Stores "now" as the last sign of life of a process.
     * @param string $name QUEUE or SCHEDULER.
     * @return void
     */
    public static function touch(string $name): void
    {
        try {
            DB::table('core_system_heartbeats')->upsert([['name' => $name, 'beat_at' => now()]], ['name'], ['beat_at']);
        } catch (\Throwable) {
            // the database is down - DatabaseCheck reports it; nothing else to do here
        }
    }

    /**
     * @description Listener of the queue worker asking for its next job
     *   (Illuminate\Queue\Events\JobPopping): stores the queue beat at most once per
     *   QUEUE_WRITE_SECONDS in this process. JobPopping, not Looping: Looping is fired only by the
     *   daemon of `queue:work`, never by `queue:work --once` that `queue:listen` runs - the worker
     *   of the local environment would never report.
     * @return void
     */
    public static function queuePoll(): void
    {
        $now = now()->getTimestamp();
        if (self::$queueWrittenAt !== null && $now - self::$queueWrittenAt < self::QUEUE_WRITE_SECONDS) {
            return;
        }
        self::$queueWrittenAt = $now;
        self::touch(self::QUEUE);
        // the scheduler runs the checks - when it stopped, the worker runs them (and their e-mails)
        SystemStatusWatchdog::check();
    }

    /**
     * @description Forgets the time of the last queue write of this process (tests).
     * @return void
     */
    public static function resetThrottle(): void
    {
        self::$queueWrittenAt = null;
    }

    /**
     * @description Age of the last sign of life in whole minutes.
     * @param string $name QUEUE or SCHEDULER.
     * @return int|null Minutes (0 = within the last minute); null = never seen.
     */
    public static function ageMinutes(string $name): ?int
    {
        $beat = DB::table('core_system_heartbeats')->where('name', $name)->value('beat_at');
        if ($beat === null) {
            return null;
        }

        return max(0, (int) floor(Carbon::parse($beat)->diffInSeconds(now(), false) / 60));
    }
}
