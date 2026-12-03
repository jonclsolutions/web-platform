<?php

/**
 * @file ChangelogNextCommand.php
 * @path app/Console/Commands/ChangelogNextCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description `php artisan changelog:next [--date=YYYY-MM-DD]` - prints the version of the next
 *   release (vYYYY.MM.N: the next N of the month of the date, from the releases of the changelog).
 *   deploy/release.sh without a tag and deploy/vps/provision.sh (first release) use it, so the tag
 *   always equals what changelog:release accepts.
 * @dependencies Changelog::nextVersion().
 */

namespace App\Console\Commands;

use App\Support\Changelog\Changelog;
use App\Support\Time\AppTime;
use Illuminate\Console\Command;
use RuntimeException;

class ChangelogNextCommand extends Command
{
    /** @var string */
    protected $signature = 'changelog:next {--date= : Date of the release (default today, app timezone)}';

    /** @var string */
    protected $description = 'Prints the version of the next release (vYYYY.MM.N).';

    /**
     * @description Prints the next version as the last line.
     * @param Changelog $changelog
     * @return int
     */
    public function handle(Changelog $changelog): int
    {
        $date = (string) ($this->option('date') ?: now(AppTime::displayZone())->toDateString());
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $this->error("Date {$date} must be YYYY-MM-DD.");

            return self::FAILURE;
        }
        try {
            $this->line($changelog->nextVersion($date));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
