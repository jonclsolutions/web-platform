<?php
/**
 * @file DiskSpaceCheck.php
 * @path app/Support/SystemStatus/Checks/DiskSpaceCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `disk_space`: free space of the disk holding the storage (uploads,
 *   logs, the database volume usually shares it). Less than `thresholds.disk_warn_percent` =
 *   warn, less than `disk_fail_percent` = fail; a disk whose size cannot be read = warn.
 * @note Values: `free_percent`, `free_gb` - never the path.
 * @dependencies config system_status.thresholds
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\SystemCheck;

class DiskSpaceCheck implements SystemCheck
{
    /** @description See SystemCheck::key(). */
    public function key(): string
    {
        return 'disk_space';
    }

    /** @description See SystemCheck::run(). */
    public function run(): CheckResult
    {
        [$free, $total] = $this->measure();
        if ($free === null || $total === null || $total <= 0) {
            return CheckResult::warn('unreadable');
        }

        $percent = $free / $total * 100;
        $values = ['free_percent' => (float) $percent, 'free_gb' => (float) ($free / 1024 ** 3)];
        if ($percent < (float) config('system_status.thresholds.disk_fail_percent')) {
            return CheckResult::fail('critical', $values);
        }

        return $percent < (float) config('system_status.thresholds.disk_warn_percent')
            ? CheckResult::warn('low', $values)
            : CheckResult::ok('ok', $values);
    }

    /**
     * @description Free and total bytes of the disk of the storage.
     * @return array{0: float|null, 1: float|null} Null when the system does not tell.
     */
    protected function measure(): array
    {
        $free = @disk_free_space(storage_path());
        $total = @disk_total_space(storage_path());

        return [$free === false ? null : (float) $free, $total === false ? null : (float) $total];
    }
}
