<?php
/**
 * @file StorageCheck.php
 * @path app/Support/SystemStatus/Checks/StorageCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `storage`: the server can write where it must - a small probe file is
 *   written, read back and deleted on the disks `local` (attachments, imports) and `public`
 *   (uploads of the pages), and the folders of the logs and of the compiled e-mail views are
 *   writable. Anything not writable = fail (uploads, e-mails or the log stop working).
 * @note Values: `target` (local / public / logs / views) of the first failure - never a path.
 *   The probe file is named with a random suffix at the root of the disk and exists for a few
 *   milliseconds.
 * @dependencies Storage
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\SystemCheck;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class StorageCheck implements SystemCheck
{
    /** @description Disks that must accept a write. */
    public const DISKS = ['local', 'public'];

    /** @description See SystemCheck::key(). */
    public function key(): string
    {
        return 'storage';
    }

    /** @description See SystemCheck::run(). */
    public function run(): CheckResult
    {
        foreach (self::DISKS as $disk) {
            if (!$this->probe($disk)) {
                return CheckResult::fail('not_writable', ['target' => $disk]);
            }
        }
        foreach ($this->directories() as $target => $directory) {
            if (!is_dir($directory) || !is_writable($directory)) {
                return CheckResult::fail('not_writable', ['target' => $target]);
            }
        }

        return CheckResult::ok();
    }

    /**
     * @description Writes, reads back and deletes a probe file on a disk.
     * @param string $disk Disk name.
     * @return bool True when all three worked.
     */
    private function probe(string $disk): bool
    {
        $name = '.system-status-probe-' . Str::random(12);
        try {
            $filesystem = Storage::disk($disk);
            $filesystem->put($name, 'ok');
            $read = $filesystem->get($name);
            $filesystem->delete($name);

            return $read === 'ok';
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @description Folders that must be writable (target => path).
     * @return array<string, string>
     */
    protected function directories(): array
    {
        return ['logs' => storage_path('logs'), 'views' => storage_path('framework/views')];
    }
}
