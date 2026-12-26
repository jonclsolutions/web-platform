<?php

/**
 * @file ShopPaymentRefund.php
 * @path app/Apps/Shop/Models/ShopPaymentRefund.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Money returned from an online payment. A row without the id of the gateway was asked for and not answered yet.
 * @note Author of the record: HasAuthorship - who returned the money (the system for a refund made at the gateway).
 * @dependencies ShopPayment
 */

namespace App\Apps\Shop\Models;

use App\Models\Concerns\HasAuthorship;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $payment_id
 * @property string|null $gateway_refund_id
 * @property string $amount
 * @property string $status One of the constants.
 * @property string|null $note Internal reason.
 */
class ShopPaymentRefund extends Model
{
    use HasAuthorship;

    /** @description Asked for, the bank has not finished it. */
    public const PENDING = 'pending';
    /** @description The money is on its way to the card. */
    public const SUCCEEDED = 'succeeded';
    /** @description The gateway or the bank refused it - the money stays in the shop. */
    public const FAILED = 'failed';

    /** @var string */
    protected $table = 'shop_payment_refunds';

    /** @var array<int, string> */
    protected $fillable = ['payment_id', 'gateway_refund_id', 'amount', 'status', 'note'];

    /** @var array<string, string> */
    protected $casts = ['amount' => 'decimal:2'];

    /** @description The payment. */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(ShopPayment::class, 'payment_id');
    }
}
