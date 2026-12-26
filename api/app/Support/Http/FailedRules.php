<?php

/**
 * @file FailedRules.php
 * @path app/Support/Http/FailedRules.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Which rule each field of a refused form broke, for a client that speaks another language than the API. Only the name of
 *   the rule and its limit leave the server, never a table or a column.
 * @dependencies none
 */

namespace App\Support\Http;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class FailedRules
{
    /** @var string[] Rules whose first parameter is a limit worth telling. */
    private const LIMITS = ['max', 'min', 'gt', 'gte', 'lt', 'lte'];

    /**
     * @description The first broken rule of every field.
     * @param ValidationException $refusal The refusal.
     * @return array<string, array{rule: string, limit?: string}> Fields refused by a rule of their own (a closure) are left out.
     */
    public static function of(ValidationException $refusal): array
    {
        $found = [];
        foreach ($refusal->validator->failed() as $field => $rules) {
            $name = (string) array_key_first($rules);
            if ($name === '' || str_contains($name, '\\')) {
                continue;
            }
            $rule = Str::snake($name);
            if (in_array($rule, ['max', 'min'], true)) {
                $rule .= self::measured($refusal->validator->getRules()[$field] ?? []);
            }
            $limit = $rules[$name][0] ?? null;
            $found[$field] = ['rule' => $rule] + (preg_match('/^(' . implode('|', self::LIMITS) . ')(_|$)/', $rule) && is_numeric($limit) ? ['limit' => (string) $limit] : []);
        }

        return $found;
    }

    /**
     * @description What a limit counts: the value itself (''), characters, items or the size of a file.
     * @param array<int, mixed> $rules Rules of the field.
     */
    private static function measured(array $rules): string
    {
        $names = array_map(fn ($rule) => is_string($rule) ? strtolower(explode(':', $rule)[0]) : '', $rules);

        return match (true) {
            array_intersect(['numeric', 'integer', 'decimal'], $names) !== [] => '',
            in_array('array', $names, true) => '_items',
            array_intersect(['file', 'image', 'mimes'], $names) !== [] => '_file',
            default => '_length',
        };
    }
}
