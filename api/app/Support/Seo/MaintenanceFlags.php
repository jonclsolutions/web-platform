<?php

/**
 * @file MaintenanceFlags.php
 * @path api/app/Support/Seo/MaintenanceFlags.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Tells the web server which applications are in maintenance: an empty file
 *   `maintenance/<application id>` on the public disk per application that is switched off. The
 *   proxy (deploy/docker/Caddyfile) then answers its public pages 503 with Retry-After, so search
 *   engines see a temporary outage and keep the pages; without the file they get the usual 200.
 * @note Written by the scheduler every minute (routes/console.php), so a change shows within a
 *   minute; a restored backup corrects itself the same way. The file has no content and tells
 *   nothing the page does not.
 * @dependencies AppRegistry (availability of the applications), disk `public`
 */

namespace App\Support\Seo;

use App\Support\Apps\AppRegistry;
use Illuminate\Support\Facades\Storage;

final class MaintenanceFlags
{
    /** @description Folder of the files on the public disk (Caddyfile: /srv/storage/maintenance). */
    public const FOLDER = 'maintenance';

    /**
     * @description Makes the files match the state of the applications. Only what differs is
     *   written; an application whose state cannot be read keeps its file.
     * @return void
     */
    public static function sync(): void
    {
        $disk = Storage::disk('public');
        $stored = array_map('basename', $disk->files(self::FOLDER));
        $keep = [];
        foreach (AppRegistry::apps() as $app) {
            try {
                $off = $app->availability()?->active === false;
            } catch (\Throwable $e) {
                report($e);
                $keep[] = $app->id();
                continue;
            }
            if (!$off) {
                continue;
            }
            $keep[] = $app->id();
            if (!in_array($app->id(), $stored, true)) {
                $disk->put(self::FOLDER . '/' . $app->id(), '');
            }
        }
        foreach (array_diff($stored, $keep) as $old) {
            $disk->delete(self::FOLDER . '/' . $old);
        }
    }
}
