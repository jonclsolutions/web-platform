<?php

/**
 * @file InsufficientStockException.php
 * @path app/Apps/Shop/Support/InsufficientStockException.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Pieces that cannot be taken out of the stock because there are not enough of them.
 *   Thrown by Stock::change(); the controllers answer it as 422 with the error_code
 *   SHOP_OUT_OF_STOCK (render()), never as a server error.
 * @dependencies Stock.
 */

namespace App\Apps\Shop\Support;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * @description Says which product is short and how many pieces are available.
 */
final class InsufficientStockException extends RuntimeException
{
    /** @description Code of the refusal - the administration shows its own translated text for it. */
    public const ERROR_CODE = 'SHOP_OUT_OF_STOCK';

    /**
     * @param string $itemName Product (and variant) name.
     * @param int $available Pieces in stock now.
     */
    public function __construct(public readonly string $itemName, public readonly int $available)
    {
        parent::__construct("Not enough pieces of '{$itemName}' in stock. Available quantity: {$available} pcs.");
    }

    /**
     * @description The refusal as an API answer.
     * @return JsonResponse 422 {message, error_code, item, available}.
     */
    public function toResponse(): JsonResponse
    {
        return response()->json([
            'message'    => $this->getMessage(),
            'error_code' => self::ERROR_CODE,
            'item'       => $this->itemName,
            'available'  => $this->available,
        ], 422);
    }
}
