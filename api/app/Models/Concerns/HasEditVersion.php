<?php

/**
 * @file HasEditVersion.php
 * @path app/Models/Concerns/HasEditVersion.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Fingerprint of the edited values of a record. A form sends back the one it was opened with, so two people cannot
 *   overwrite each other (RefusesStaleEdit). Values the application changes by itself (`UNTRACKED_ATTRIBUTES`: counters, sums) and the ones
 *   listed in `EDIT_VERSION_IGNORES` do not count.
 * @dependencies the fillable attributes of the model
 */

namespace App\Models\Concerns;

use Illuminate\Support\Arr;

trait HasEditVersion
{
    /**
     * @description Fingerprint of the stored values.
     * @return string 32 characters.
     */
    public function editVersion(): string
    {
        $ignored = [...(defined(static::class . '::UNTRACKED_ATTRIBUTES') ? static::UNTRACKED_ATTRIBUTES : []), ...(defined(static::class . '::EDIT_VERSION_IGNORES') ? static::EDIT_VERSION_IGNORES : [])];
        // A number and a flag read the same whether they were just saved or read from the database.
        $values = array_map(fn ($value) => match (true) {
            is_bool($value) => (string) (int) $value,
            is_numeric($value) => (string) (float) $value,
            default => $value === null ? null : (string) $value,
        }, Arr::only($this->getRawOriginal() ?: $this->getAttributes(), array_diff($this->getFillable(), $ignored)));
        ksort($values);

        return md5((string) json_encode($values, JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
