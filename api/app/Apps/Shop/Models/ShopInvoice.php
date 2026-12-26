<?php

/**
 * @file ShopInvoice.php
 * @path app/Apps/Shop/Models/ShopInvoice.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description An issued document of an order: an invoice, a document about a received payment, or a correction. It holds a copy of everything printed on it,
 *   so later changes of the order, the shop or the customer do not change it.
 * @note An issued document is never changed or deleted; a mistake is put right by another document (Invoicing).
 * @dependencies ShopOrder
 */

namespace App\Apps\Shop\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * @property int $id
 * @property int $order_id
 * @property string $kind
 * @property string $number
 * @property \Illuminate\Support\Carbon $issued_on
 * @property \Illuminate\Support\Carbon $supplied_on
 * @property \Illuminate\Support\Carbon|null $due_on
 * @property string $currency
 * @property string $total
 * @property array<string, mixed> $data
 * @property \Illuminate\Support\Carbon|null $sent_at
 * @property \Illuminate\Support\Carbon|null $accounted_at
 */
class ShopInvoice extends Model
{
    /** @var string The invoice of the order. */
    public const INVOICE = 'invoice';
    /** @var string Money received before the goods were sent (a VAT payer only). */
    public const PAYMENT = 'payment';
    /** @var string Correction of the documents before it. */
    public const CREDIT = 'credit';

    /** @var array<int, string> */
    public const KINDS = [self::INVOICE, self::PAYMENT, self::CREDIT];

    /** @var array<int, string> What may change on an issued document: where it was sent, not what it says. */
    private const CHANGEABLE = ['sent_at', 'accounted_at', 'updated_at'];

    protected $table = 'shop_invoices';

    protected $fillable = ['order_id', 'kind', 'number', 'order_number', 'customer', 'issued_on', 'supplied_on', 'due_on', 'currency', 'total', 'data', 'sent_at', 'accounted_at'];

    protected $casts = [
        'issued_on' => 'date', 'supplied_on' => 'date', 'due_on' => 'date', 'total' => 'decimal:2', 'data' => 'array', 'sent_at' => 'datetime', 'accounted_at' => 'datetime',
    ];

    /**
     * @description Keeps the issued documents as they are.
     * @return void
     */
    protected static function booted(): void
    {
        static::updating(function (self $invoice): void {
            if (array_diff(array_keys($invoice->getDirty()), self::CHANGEABLE)) {
                throw new LogicException('An issued document cannot be changed.');
            }
        });
        static::deleting(fn () => throw new LogicException('An issued document cannot be deleted.'));
    }

    /** @description The order, also one in the trash. */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id')->withTrashed();
    }

    /** @description Documents the customer has not got yet. */
    public function scopeUnsent(Builder $query): Builder
    {
        return $query->whereNull('sent_at');
    }

    /** @description File name of the PDF. */
    public function fileName(): string
    {
        return preg_replace('/[^A-Za-z0-9_-]+/', '-', $this->number) . '.pdf';
    }

    /**
     * @description Erases who the customer was, once the document does not have to be kept any more (the retention).
     * @param int $orderId Order.
     * @return void
     */
    public static function anonymizeOf(int $orderId): void
    {
        foreach (self::where('order_id', $orderId)->get() as $invoice) {
            $data = ['buyer' => ['name' => 'Anonymized customer'], 'delivery' => null] + $invoice->data;
            DB::table('shop_invoices')->where('id', $invoice->id)->update(['customer' => null, 'data' => json_encode($data, JSON_UNESCAPED_UNICODE)]);
        }
    }
}
