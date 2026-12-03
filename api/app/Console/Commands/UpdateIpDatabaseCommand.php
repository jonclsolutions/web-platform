<?php
/**
 * @file UpdateIpDatabaseCommand.php
 * @path app/Console/Commands/UpdateIpDatabaseCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Downloads the free DB-IP Lite databases (ASN and country, MMDB, CC BY 4.0) used by
 *   IpNetwork in the security monitoring (issue #84). Scheduled every night while a database is
 *   missing and on the 6th of every month (DB-IP publishes a new edition at the start of the
 *   month); also run by hand after the first deployment.
 * @note Safe replacement: the file is downloaded and unpacked next to the old one, opened and
 *   tried as a database of the right kind, and only then renamed over it (atomic) - a failed or
 *   damaged download keeps the previous edition. This month's edition first, the last month's
 *   when it is not out yet. Over MAX_BYTES unpacked = refused.
 * @note Only a file is fetched - no IP address or other data is sent to DB-IP.
 * @dependencies IpNetwork (paths, reset), config services.dbip, Http (download), MaxMind\Db\Reader.
 */

namespace App\Console\Commands;

use App\Services\Security\IpNetwork;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use MaxMind\Db\Reader;

class UpdateIpDatabaseCommand extends Command
{
    protected $signature = 'security:update-ip-database';

    protected $description = 'Downloads the DB-IP Lite databases (network and country of an IP address) for the security monitoring.';

    /** @description Largest unpacked database accepted (bytes). */
    private const MAX_BYTES = 200 * 1024 * 1024;

    /** @description Longest download (seconds). */
    private const TIMEOUT_SECONDS = 300;

    /**
     * @description Downloads both databases.
     * @return int 0 = both are current, 1 = switched off or a download failed (the old file stays).
     */
    public function handle(): int
    {
        if (!config('services.dbip.enabled')) {
            $this->warn('The IP database is switched off (IP_DATABASE_ENABLED=false).');

            return self::FAILURE;
        }
        File::ensureDirectoryExists((string) config('services.dbip.path'));

        $ok = true;
        foreach (array_keys(IpNetwork::FILES) as $kind) {
            $ok = $this->download($kind) && $ok;
        }
        IpNetwork::reset();

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @description Downloads one database - this month's edition, else the last month's.
     * @param string $kind 'asn' or 'country'.
     * @return bool Whether a new file is in place.
     */
    private function download(string $kind): bool
    {
        $target = IpNetwork::path($kind);
        foreach ([now(), now()->subMonthNoOverflow()] as $month) {
            $url = sprintf((string) config('services.dbip.url'), $kind, $month->format('Y-m'));
            $gz = $target . '.download.gz';
            $tmp = $target . '.download';
            try {
                $response = Http::timeout(self::TIMEOUT_SECONDS)->withOptions(['sink' => $gz])->get($url);
                if (!$response->successful()) {
                    continue;
                }
                if (!$this->gunzip($gz, $tmp) || !$this->isDatabase($tmp, $kind)) {
                    $this->error("The {$kind} database of {$month->format('Y-m')} is damaged - the previous one stays.");

                    return false;
                }
                rename($tmp, $target);
                $this->info("The {$kind} database of {$month->format('Y-m')} is in place.");

                return true;
            } catch (\Throwable $e) {
                report($e);
                $this->error("The {$kind} database could not be downloaded - the previous one stays.");

                return false;
            } finally {
                File::delete([$gz, $tmp]);
            }
        }
        $this->error("No {$kind} database of this or the last month is available - the previous one stays.");

        return false;
    }

    /**
     * @description Unpacks a gzip file, refusing one bigger than MAX_BYTES.
     * @param string $source .gz file.
     * @param string $target Unpacked file.
     * @return bool
     */
    private function gunzip(string $source, string $target): bool
    {
        $in = @gzopen($source, 'rb');
        $out = @fopen($target, 'wb');
        if ($in === false || $out === false) {
            return false;
        }
        $bytes = 0;
        $ok = true;
        while (!gzeof($in)) {
            $chunk = gzread($in, 1024 * 1024);
            if ($chunk === false) {
                $ok = false;
                break;
            }
            $bytes += strlen($chunk);
            if ($bytes > self::MAX_BYTES) {
                $ok = false;
                break;
            }
            fwrite($out, $chunk);
        }
        gzclose($in);
        fclose($out);

        return $ok && $bytes > 0;
    }

    /**
     * @description Whether the file opens as a DB-IP database of the kind and answers a lookup.
     * @param string $path Unpacked file.
     * @param string $kind 'asn' or 'country'.
     * @return bool
     */
    private function isDatabase(string $path, string $kind): bool
    {
        try {
            $reader = new Reader($path);
            $type = strtolower((string) $reader->metadata()->databaseType);
            $reader->get('1.1.1.1');
            $reader->close();

            return str_contains($type, $kind);
        } catch (\Throwable) {
            return false;
        }
    }
}
