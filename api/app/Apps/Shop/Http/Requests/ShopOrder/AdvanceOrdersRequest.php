<?php
/**
 * @file AdvanceOrdersRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopOrder/AdvanceOrdersRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A step for more orders at once (POST shop/orders/advance).
 * @dependencies OrderProgress::BULK
 */

namespace App\Apps\Shop\Http\Requests\ShopOrder;

use App\Apps\Shop\Services\OrderProgress;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @description Orders, the step and its choices.
 */
class AdvanceOrdersRequest extends FormRequest
{
    /** @description Most orders of one request. */
    public const MAX = 100;

    /** @description The permission is checked by the route. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'ids'    => ['required', 'array', 'min:1', 'max:' . self::MAX],
            'ids.*'  => ['integer', 'distinct'],
            'step'   => ['required', Rule::in(OrderProgress::BULK)],
            // Buyers who pay when taking the goods over paid.
            'paid'   => ['sometimes', 'boolean'],
            'notify' => ['sometimes', 'boolean'],
        ];
    }
}
