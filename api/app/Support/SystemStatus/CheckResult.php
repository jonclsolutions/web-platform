<?php
/**
 * @file CheckResult.php
 * @path app/Support/SystemStatus/CheckResult.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Result of one system check (SystemCheck::run()): the state (ok / warn / fail /
 *   skip), a short code of what was found (e.g. `slow`, `unreachable`) and a few measured values
 *   (numbers, or a short name such as the cache driver). The page and the e-mail build their text
 *   from the key of the check, the code and the values - the server never stores a free text.
 * @note No secrets, paths, host names of internal services or error messages may get into the
 *   values: only integers, floats, booleans and short safe identifiers (sanitized by values():
 *   at most MAX_VALUES values, keys and strings matching SAFE_STRING).
 * @dependencies none
 */

namespace App\Support\SystemStatus;

final class CheckResult
{
    public const OK = 'ok';
    public const WARN = 'warn';
    public const FAIL = 'fail';
    public const SKIP = 'skip';

    /** @description Every state, from the best to the worst (`skip` = not applicable here). */
    public const STATES = [self::SKIP, self::OK, self::WARN, self::FAIL];

    /** @description Most values one result keeps. */
    public const MAX_VALUES = 6;

    /** @description A string value / key: a short identifier (driver, environment, version, disk). */
    public const SAFE_STRING = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,39}$/';

    /** @description A result code: lower snake case. */
    public const CODE_PATTERN = '/^[a-z][a-z0-9_]{0,39}$/';

    /**
     * @param string $status One of STATES.
     * @param string $code What was found (CODE_PATTERN).
     * @param array<string, int|float|bool|string> $values Measured values (sanitized).
     */
    private function __construct(
        public readonly string $status,
        public readonly string $code,
        public readonly array $values,
    ) {
    }

    /**
     * @description Everything is fine.
     * @param string $code Result code (default `ok`).
     * @param array<string, int|float|bool|string> $values Measured values.
     * @return self
     */
    public static function ok(string $code = 'ok', array $values = []): self
    {
        return self::make(self::OK, $code, $values);
    }

    /**
     * @description Works, but needs attention soon.
     * @param string $code Result code.
     * @param array<string, int|float|bool|string> $values Measured values.
     * @return self
     */
    public static function warn(string $code, array $values = []): self
    {
        return self::make(self::WARN, $code, $values);
    }

    /**
     * @description Broken - something does not work for the users.
     * @param string $code Result code.
     * @param array<string, int|float|bool|string> $values Measured values.
     * @return self
     */
    public static function fail(string $code, array $values = []): self
    {
        return self::make(self::FAIL, $code, $values);
    }

    /**
     * @description The check does not apply to this installation (e.g. no HTTPS on a local copy).
     * @param string $code Why.
     * @param array<string, int|float|bool|string> $values Measured values.
     * @return self
     */
    public static function skip(string $code, array $values = []): self
    {
        return self::make(self::SKIP, $code, $values);
    }

    /**
     * @description A result with a valid code and only safe values (see the class description).
     * @param string $status State.
     * @param string $code Result code - an invalid one becomes `invalid_code`.
     * @param array<string, mixed> $values Raw values.
     * @return self
     */
    private static function make(string $status, string $code, array $values): self
    {
        return new self($status, preg_match(self::CODE_PATTERN, $code) ? $code : 'invalid_code', self::values($values));
    }

    /**
     * @description Keeps at most MAX_VALUES values with a safe key: integers, booleans, finite
     *   floats (rounded to 1 decimal) and strings matching SAFE_STRING; anything else is dropped.
     * @param array<string, mixed> $values Raw values.
     * @return array<string, int|float|bool|string>
     */
    public static function values(array $values): array
    {
        $safe = [];
        foreach ($values as $key => $value) {
            if (count($safe) >= self::MAX_VALUES || !is_string($key) || !preg_match(self::CODE_PATTERN, $key)) {
                continue;
            }
            if (is_int($value) || is_bool($value)) {
                $safe[$key] = $value;
            } elseif (is_float($value) && is_finite($value)) {
                $safe[$key] = round($value, 1);
            } elseif (is_string($value) && preg_match(self::SAFE_STRING, $value)) {
                $safe[$key] = $value;
            }
        }

        return $safe;
    }

    /**
     * @description The worst state of several results; `skip` counts as ok, no result = ok.
     * @param array<int, string> $states States of the results.
     * @return string ok | warn | fail
     */
    public static function worst(array $states): string
    {
        if (in_array(self::FAIL, $states, true)) {
            return self::FAIL;
        }

        return in_array(self::WARN, $states, true) ? self::WARN : self::OK;
    }

    /**
     * @description Stored form of the result of one check.
     * @param string $key Key of the check.
     * @return array{key: string, status: string, code: string, values: array<string, int|float|bool|string>}
     */
    public function toArray(string $key): array
    {
        return ['key' => $key, 'status' => $this->status, 'code' => $this->code, 'values' => $this->values];
    }
}
