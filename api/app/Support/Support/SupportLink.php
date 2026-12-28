<?php
/**
 * @file SupportLink.php
 * @path app/Support/Support/SupportLink.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The connection to the support of the supplier: a one-time link that opens its page with
 *   the project, the person and the page already filled in, and a test of the key. Called only by a
 *   click of a signed-in account - nothing is sent in the background.
 * @security The request is signed with the key (HMAC-SHA256 over "<timestamp>\n<nonce>\n<body>", the same
 *   form as the report of the system status); the key itself never leaves the server. Only HTTPS (HTTP
 *   to a local host), no redirect followed. A returned address outside the page of the support is
 *   refused, so the browser is never sent anywhere else.
 * @note Whatever fails, the plain page of the support opens - reporting must work also when the
 *   connection does not. Only the HTTP status or the class of the error goes to the server log.
 * @dependencies CoreSupportSetting, StatusReporter::sign(), Http facade, config support.
 */

namespace App\Support\Support;

use App\Models\Core\CoreSupportSetting;
use App\Support\SystemStatus\StatusReporter;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

final class SupportLink
{
    /** @description Version of the format of the request. */
    public const FORMAT = 1;

    /** @description A key: the id of the project and the secret in one line. */
    public const KEY_PATTERN = '/^([a-z]{2,8}_[0-9a-f]{24})_([0-9a-f]{64})$/';

    /** @description Results of a request. */
    public const OK = 'ok';
    public const REFUSED = 'refused';
    public const UNREACHABLE = 'unreachable';
    public const NO_KEY = 'no_key';

    /**
     * @description Whether a key is stored.
     * @return bool
     */
    public static function configured(): bool
    {
        return CoreSupportSetting::current()->secret_changed_at !== null;
    }

    /**
     * @description Address for the click: the one-time link, or the plain page.
     * @param array<string, string|null> $values email, name, page, lang.
     * @return array{url: string, is_direct: bool} is_direct = the project is filled in.
     */
    public static function open(array $values): array
    {
        [$result, $data] = self::ask($values);
        $url = is_string($data['url'] ?? null) ? $data['url'] : '';
        if ($result === self::OK && self::isOurs($url)) {
            return ['url' => $url, 'is_direct' => true];
        }

        return ['url' => (string) config('support.page_url'), 'is_direct' => false];
    }

    /**
     * @description Tries the stored key.
     * @return array{result: string, project: string} Result code and the name of the project.
     */
    public static function test(): array
    {
        [$result, $data] = self::ask(['test' => true]);

        return ['result' => $result, 'project' => is_string($data['project'] ?? null) ? mb_substr($data['project'], 0, 160) : ''];
    }

    /**
     * @description Sends a signed request; never throws.
     * @param array<string, mixed> $values Values of the body.
     * @return array{0: string, 1: array<string, mixed>} Result code and `data` of the answer.
     */
    private static function ask(array $values): array
    {
        $key = (string) CoreSupportSetting::current()->secret;
        if (preg_match(self::KEY_PATTERN, $key, $parts) !== 1) {
            return [self::NO_KEY, []];
        }
        $target = (string) config('support.link_url');
        if (!self::isSafe($target)) {
            Log::warning('Support link not asked for - the address is not HTTPS.');

            return [self::UNREACHABLE, []];
        }
        try {
            $body = json_encode(['format' => self::FORMAT, 'version' => (string) config('app.version')] + $values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $timestamp = (string) now()->getTimestamp();
            $nonce = bin2hex(random_bytes(16));
            $response = Http::timeout((int) config('support.timeout_seconds'))->connectTimeout(3)->withoutRedirecting()->withHeaders([
                'Accept' => 'application/json',
                'X-Support-Id' => $parts[1],
                'X-Support-Timestamp' => $timestamp,
                'X-Support-Nonce' => $nonce,
                'X-Support-Signature' => 'sha256=' . StatusReporter::sign($parts[2], $timestamp, $nonce, $body),
            ])->withBody($body, 'application/json')->post($target);
        } catch (\Throwable $e) {
            Log::warning('Support link not delivered (' . get_class($e) . ').');

            return [self::UNREACHABLE, []];
        }
        if (!$response->successful()) {
            Log::warning("Support link not accepted (HTTP {$response->status()}).");

            return [in_array($response->status(), [401, 403], true) ? self::REFUSED : self::UNREACHABLE, []];
        }
        $data = $response->json('data');

        return [self::OK, is_array($data) ? $data : []];
    }

    /**
     * @description Whether an address is on the page of the support (host of config support.page_url).
     * @param string $url Address of the answer.
     * @return bool
     */
    private static function isOurs(string $url): bool
    {
        $page = parse_url((string) config('support.page_url'));
        $parts = parse_url($url);
        $same = fn (string $part) => ($parts[$part] ?? null) === ($page[$part] ?? null);

        return is_array($page) && is_array($parts) && self::isSafe($url) && $same('scheme') && $same('host') && $same('port');
    }

    /**
     * @description HTTPS, or HTTP to a local host (a check on the own computer).
     * @param string $url Address.
     * @return bool
     */
    private static function isSafe(string $url): bool
    {
        $parts = parse_url($url);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return ($parts['scheme'] ?? '') === 'https' || (($parts['scheme'] ?? '') === 'http' && in_array($host, ['localhost', '127.0.0.1'], true));
    }
}
