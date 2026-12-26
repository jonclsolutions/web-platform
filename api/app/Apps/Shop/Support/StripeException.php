<?php

/**
 * @file StripeException.php
 * @path app/Apps/Shop/Support/StripeException.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The gateway refused a request or did not answer.
 * @dependencies none
 */

namespace App\Apps\Shop\Support;

final class StripeException extends \RuntimeException
{
    /**
     * @param int $status HTTP status, 0 = no answer.
     * @param string $reason Code of the refusal (never the whole answer - it may repeat what was sent).
     */
    public function __construct(public readonly int $status, public readonly string $reason)
    {
        parent::__construct($status === 0 ? 'The payment gateway did not answer.' : "The payment gateway refused the request ({$status}, {$reason}).");
    }

    /** @description Whether the key is wrong or may not do what the shop needs. */
    public function isAboutTheKey(): bool
    {
        return in_array($this->status, [401, 403], true);
    }
}
