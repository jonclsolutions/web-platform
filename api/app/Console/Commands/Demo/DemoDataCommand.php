<?php

/**
 * @file DemoDataCommand.php
 * @path app/Console/Commands/Demo/DemoDataCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Base of the demo data commands of the applications (`php artisan demo:<app>`) -
 *   data for a visual check of the administration (the dashboards, the lists, the logs) on a
 *   LOCAL installation: the run checks the environment and `--days`, removes the demo data of the
 *   previous run (so it can be repeated) and writes new ones over the last days - working days
 *   busier than weekends, a slowly growing use (dayLoop()). `--remove` only deletes them.
 *   An application writes its own records (writeDemo()) and deletes exactly them (removeDemo()) -
 *   each demo record carries a mark (DEMO_MARK at the start of a text column, a demo e-mail
 *   address …), so nothing else is ever touched.
 * @note The rules every demo command keeps: no account, role, permission or setting is created
 *   or changed; nothing appears on the public pages (a demo event of the reservations is
 *   archived and reachable only by its link; the e-shop is the exception, its goods are offered
 *   so a purchase can be tried, and its --parts switches the parts of the e-shop on); the rows are
 *   inserted directly (no e-mail, notification or realtime signal is sent); personal details are
 *   invented - e-mail addresses only of the domain example.com (RFC 2606), addresses of the
 *   requests only of the documentation ranges (198.51.100.0/24, 203.0.113.0/24).
 * @security Refuses to run outside APP_ENV=local - never in production or on a test server.
 * @usage `class DemoShopDataCommand extends DemoDataCommand` with the signature
 *   `demo:shop {--days=180 : …} {--remove : …}`, removeDemo() and writeDemo().
 * @dependencies User (the authors of the log rows - the existing accounts).
 */

namespace App\Console\Commands\Demo;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

abstract class DemoDataCommand extends Command
{
    /** @description Start of a text of a demo record (the description of a log row, a name …). */
    public const DEMO_MARK = '[demo] ';

    /** @description Domain of the invented e-mail addresses (reserved for examples - RFC 2606). */
    public const DEMO_DOMAIN = 'example.com';

    /** @description Rows of one insert. */
    protected const CHUNK = 500;

    /** @description Seed of the random numbers - the same data on every run. */
    protected const SEED = 20261208;

    /**
     * @description Deletes every demo record of the application (by its mark).
     * @return int Number of the deleted records.
     */
    abstract protected function removeDemo(): int;

    /**
     * @description Writes the demo records of the application over the period.
     * @param int $days How many days back.
     * @return string A line of what was written (e.g. "120 orders, 30 customers").
     */
    abstract protected function writeDemo(int $days): string;

    /**
     * @description Writes (or with --remove only deletes) the demo data.
     * @return int Command::SUCCESS, Command::FAILURE outside APP_ENV=local or with a bad --days.
     */
    final public function handle(): int
    {
        if (!app()->environment('local')) {
            $this->error("{$this->getName()} runs only on a local installation (APP_ENV=local).");

            return self::FAILURE;
        }
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 7, 'max_range' => 365]]);
        if ($days === false) {
            $this->error('--days must be a whole number from 7 to 365.');

            return self::FAILURE;
        }

        $this->info('Removed demo records: ' . $this->removeDemo() . '.');
        if ($this->option('remove')) {
            return self::SUCCESS;
        }

        mt_srand(static::SEED);
        $this->info('Written: ' . $this->writeDemo($days) . '.');

        return self::SUCCESS;
    }

    /**
     * @description Calls the writer for every day of the period, the oldest first.
     * @param int $days How many days back (today included).
     * @param callable(Carbon, bool, float, int): void $write Gets the start of the day (local),
     *   whether it is a weekend, the growth of the use (1 at the start of the period, 2 today) and
     *   the number of days back.
     * @return void
     */
    protected function dayLoop(int $days, callable $write): void
    {
        for ($d = $days; $d >= 0; $d--) {
            $day = now()->subDays($d)->startOfDay();
            $write($day, $day->isWeekend(), 1 + ($days - $d) / max(1, $days), $d);
        }
    }

    /**
     * @description A random moment of a day between two minutes of it - never in the future (a
     *   moment of today still ahead becomes one of the last hour).
     * @param Carbon $day Start of the day.
     * @param int $from First minute (0-1439).
     * @param int $to Last minute.
     * @return Carbon
     */
    protected function moment(Carbon $day, int $from = 480, int $to = 1080): Carbon
    {
        return $this->past($day->copy()->addMinutes(mt_rand($from, $to)));
    }

    /**
     * @description A moment that is still ahead becomes a moment of the last hour - demo data
     *   never lie in the future.
     * @param Carbon $at The moment.
     * @return Carbon A copy, not after now.
     */
    protected function past(Carbon $at): Carbon
    {
        return $at->greaterThan(now()) ? now()->subMinutes(mt_rand(1, 59)) : $at->copy();
    }

    /**
     * @description A random item of a list.
     * @template T
     * @param array<int, T> $values The list (not empty).
     * @return T
     */
    protected function pick(array $values): mixed
    {
        return $values[mt_rand(0, count($values) - 1)];
    }

    /**
     * @description E-mail addresses of the existing accounts - the authors of the demo log rows
     *   (no account is created).
     * @return array<int, string>
     */
    protected function authors(): array
    {
        return User::query()->orderBy('id')->limit(10)->pluck('user_email')->all();
    }

    /**
     * @description One row of the log of an application (the description gets the mark).
     * @param string $module Area of the log.
     * @param string $type Event type.
     * @param string $text Description.
     * @param Carbon $at Moment (stored in UTC).
     * @param string $author E-mail of the author or 'system'.
     * @return array<string, mixed>
     */
    protected function logRow(string $module, string $type, string $text, Carbon $at, string $author = 'system'): array
    {
        return [
            'origin'      => $author === 'system' ? 'system' : '198.51.100.' . mt_rand(2, 250),
            'event_type'  => $type,
            'module'      => $module,
            'description' => self::DEMO_MARK . $text,
            'user_plain'  => $author,
            'created_at'  => $at->copy()->utc(),
        ];
    }

    /**
     * @description Inserts the rows in chunks.
     * @param class-string<\Illuminate\Database\Eloquent\Model> $model Model of the table.
     * @param array<int, array<string, mixed>> $rows Rows.
     * @return int Number of the rows.
     */
    protected function insertRows(string $model, array $rows): int
    {
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $model::query()->insert($chunk);
        }

        return count($rows);
    }
}
