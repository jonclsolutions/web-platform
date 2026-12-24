<?php

/**
 * @file Secrets.php
 * @path app/Support/Audit/Secrets.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The one rule of what a secret is by its name (password, token, API / private /
 *   merchant key …) - for the audit logs (LogsActivity, ModelChanges) and the history of records
 *   (RecordHistory). Also inside structured values: a settings array of an integration keeps its
 *   keys one level deeper than the name of its column (shop audit 2026-12-24, S-01).
 * @dependencies LogsActivity, ModelChanges, RecordHistory
 */

namespace App\Support\Audit;

/**
 * @description Recognises and masks secret values.
 */
final class Secrets
{
    /** @description Names whose value is never stored in a log or a history. */
    private const NAME_PATTERN = '/password|passwd|token|secret|two_factor|remember|credential|(api|private|merchant|access|license|signing|encryption)[_-]?key/i';

    /**
     * @description Whether the name says its value is a secret.
     * @param string $name Attribute or key.
     * @return bool
     */
    public static function isName(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1;
    }

    /**
     * @description Whether an attribute cast keeps the value unreadable in the database (encrypted, hashed).
     * @param string $cast Cast of the attribute.
     * @return bool
     */
    public static function isCast(string $cast): bool
    {
        return str_starts_with($cast, 'encrypted') || $cast === 'hashed' || str_contains($cast, '\\AsEncrypted');
    }

    /**
     * @description The array with the values of secret keys masked, on every level.
     * @param array<int|string, mixed> $data Structured value.
     * @return array<int|string, mixed>
     */
    public static function mask(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isName($key) && $value !== null && $value !== '') {
                $data[$key] = ModelChanges::MASK;
            } elseif (is_array($value)) {
                $data[$key] = self::mask($value);
            }
        }

        return $data;
    }

    /**
     * @description A raw attribute value with nested secrets masked: JSON of an object / array is
     *   decoded, masked and encoded again, every other text stays exactly as it is.
     * @param mixed $value Raw value.
     * @return mixed
     */
    public static function maskJson(mixed $value): mixed
    {
        if (!is_string($value) || !in_array($value[0] ?? '', ['{', '['], true)) {
            return $value;
        }
        $data = json_decode($value, true);
        if (!is_array($data)) {
            return $value;
        }
        $masked = self::mask($data);

        return $masked === $data ? $value : (string) json_encode($masked, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
