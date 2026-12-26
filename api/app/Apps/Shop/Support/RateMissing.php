<?php

/**
 * @file RateMissing.php
 * @path app/Apps/Shop/Support/RateMissing.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The rate a document needs is not known yet; the document waits for it.
 * @dependencies none
 */

namespace App\Apps\Shop\Support;

use Illuminate\Support\Carbon;
use RuntimeException;

final class RateMissing extends RuntimeException
{
    /**
     * @param Carbon $day Day the rate is needed for.
     */
    public function __construct(public readonly Carbon $day)
    {
        parent::__construct('The exchange rate of the day is not known.');
    }
}
