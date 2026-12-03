<?php
/**
 * @file IpNetwork.php
 * @path app/Services/Security/IpNetwork.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Network of an IP address for the security monitoring (issue #84, patch 2): its
 *   provider (ASN number and organization), country and whether it is a data centre / cloud
 *   (a bot rents servers there, a person usually sits behind a home or mobile operator). Read
 *   from the local DB-IP Lite databases (config services.dbip, downloaded by
 *   UpdateIpDatabaseCommand) - no IP address is ever sent anywhere.
 * @note `hosting` is a heuristic from the name of the organization (known clouds and words like
 *   hosting, server, cloud, data center) - a hint for the triage, not a verdict.
 * @note Without the databases (not downloaded yet, IP_DATABASE_ENABLED=false) lookup() answers
 *   null and the admin shows no network. A broken file is only reported.
 * @dependencies maxmind-db/reader (MaxMind\Db\Reader - the MMDB format of DB-IP Lite).
 */

namespace App\Services\Security;

use MaxMind\Db\Reader;

final class IpNetwork
{
    /** @description Files of the databases in config('services.dbip.path'), by kind. */
    public const FILES = ['asn' => 'dbip-asn-lite.mmdb', 'country' => 'dbip-country-lite.mmdb'];

    /** @description Names of organizations of data centres and clouds (heuristic). */
    private const HOSTING = '/\b(?:amazon|aws|google|microsoft|azure|digitalocean|ovh|hetzner|linode|akamai|vultr|choopa|contabo|'
        . 'alibaba|tencent|oracle|scaleway|leaseweb|m247|colocrossing|hostinger|ionos|cloudflare|fastly|datacamp|'
        . 'hosting|host|hoster|server|servers|cloud|data ?cent(?:er|re)|datacenter|vps|colo)\b/i';

    /** @var array<string, Reader|false> Open readers by kind (false = not available). */
    private static array $readers = [];

    /**
     * @description Network of an address.
     * @param string|null $ip IPv4 or IPv6 address.
     * @return array{asn: int|null, org: string|null, country: string|null, hosting: bool}|null
     *   Null = no database, not an address, or an address the databases do not know (a private one).
     */
    public static function lookup(?string $ip): ?array
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $asn = self::find('asn', $ip);
        $country = self::find('country', $ip);
        if ($asn === null && $country === null) {
            return null;
        }
        $org = isset($asn['autonomous_system_organization']) ? (string) $asn['autonomous_system_organization'] : null;

        return [
            'asn'     => isset($asn['autonomous_system_number']) ? (int) $asn['autonomous_system_number'] : null,
            'org'     => $org,
            'country' => isset($country['country']['iso_code']) ? (string) $country['country']['iso_code'] : null,
            'hosting' => $org !== null && preg_match(self::HOSTING, $org) === 1,
        ];
    }

    /**
     * @description Whether both databases are there and readable.
     * @return bool
     */
    public static function available(): bool
    {
        return self::reader('asn') !== null && self::reader('country') !== null;
    }

    /**
     * @description Full path of the database file of a kind.
     * @param string $kind 'asn' or 'country'.
     * @return string
     */
    public static function path(string $kind): string
    {
        return rtrim((string) config('services.dbip.path'), '/') . '/' . self::FILES[$kind];
    }

    /**
     * @description Forgets the open readers (after a new download, in the tests).
     * @return void
     */
    public static function reset(): void
    {
        foreach (self::$readers as $reader) {
            if ($reader instanceof Reader) {
                $reader->close();
            }
        }
        self::$readers = [];
    }

    /**
     * @description Record of an address in one database.
     * @param string $kind 'asn' or 'country'.
     * @param string $ip Valid address.
     * @return array|null
     */
    private static function find(string $kind, string $ip): ?array
    {
        $reader = self::reader($kind);
        if ($reader === null) {
            return null;
        }
        try {
            $record = $reader->get($ip);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        return is_array($record) ? $record : null;
    }

    /**
     * @description Open reader of a database (opened once per process).
     * @param string $kind 'asn' or 'country'.
     * @return Reader|null Null = switched off, missing or broken.
     */
    private static function reader(string $kind): ?Reader
    {
        if (!array_key_exists($kind, self::$readers)) {
            self::$readers[$kind] = false;
            $path = self::path($kind);
            if (config('services.dbip.enabled') && is_file($path)) {
                try {
                    self::$readers[$kind] = new Reader($path);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        return self::$readers[$kind] ?: null;
    }
}
