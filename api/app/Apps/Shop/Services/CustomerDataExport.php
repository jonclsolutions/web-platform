<?php
/**
 * @file CustomerDataExport.php
 * @path app/Apps/Shop/Services/CustomerDataExport.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Everything the e-shop holds about a customer, for his request (GDPR Art. 15 and 20): his record, orders with their goods and
 *   payments, withdrawals from the contract. Internal notes are included - they are data about him too. Secrets of the gateway
 *   and names of the admins are not.
 * @dependencies ShopCustomer, ShopOrder
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopCartReminder;
use App\Apps\Shop\Models\ShopComplaint;
use App\Apps\Shop\Models\ShopCustomer;
use App\Apps\Shop\Models\ShopInvoice;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopOrderItem;
use App\Apps\Shop\Models\ShopPayment;
use App\Apps\Shop\Models\ShopReview;
use App\Apps\Shop\Models\ShopShipment;
use App\Apps\Shop\Models\ShopWithdrawal;
use App\Support\Time\AppTime;

final class CustomerDataExport
{
    private const CUSTOMER = ['email', 'first_name', 'last_name', 'phone', 'company', 'ico', 'dic', 'address', 'city', 'postal_code', 'country', 'notes'];

    private const ORDER = [
        'order_number', 'status', 'payment_status', 'currency', 'final_amount', 'shipping_amount', 'payment_fee', 'rounding_amount', 'discount_amount', 'tax_amount',
        'customer_first_name', 'customer_last_name', 'customer_email', 'customer_phone', 'customer_company', 'customer_ico', 'customer_dic',
        'shipping_address', 'shipping_city', 'shipping_postal_code', 'shipping_country',
        'billing_address', 'billing_city', 'billing_postal_code', 'billing_country', 'pickup_point', 'tracking_number',
        'customer_note', 'notes', 'cancel_reason', 'lang', 'terms_version',
    ];

    /**
     * @description The export as an array for JSON.
     * @param ShopCustomer $customer The customer (from the trash too).
     * @return array{exported_at: ?string, customer: array<string, mixed>, cart_reminder: ?array<string, mixed>, orders: array<int, array<string, mixed>>}
     */
    public static function of(ShopCustomer $customer): array
    {
        return [
            'exported_at' => AppTime::api(now()),
            'customer'    => $customer->only(self::CUSTOMER) + ['other_emails' => $customer->emails()->pluck('email')->all()] + ['created_at' => AppTime::api($customer->created_at), 'updated_at' => AppTime::api($customer->updated_at)],
            'cart_reminder' => ($reminder = ShopCartReminder::where('email', mb_strtolower((string) $customer->email))->first()) ? ['items' => $reminder->items, 'consent_at' => AppTime::api($reminder->consent_at), 'confirmed_at' => AppTime::api($reminder->confirmed_at), 'sent_at' => AppTime::api($reminder->sent_at)] : null,
            'orders'      => $customer->orders()->withTrashed()->with(['items', 'payments', 'withdrawals', 'complaints', 'shipments', 'invoices', 'paymentMethod', 'shippingMethod'])->orderBy('id')->get()
                ->map(fn (ShopOrder $order) => self::order($order))->all(),
        ];
    }

    /**
     * @description One order.
     * @param ShopOrder $order The order with its relations.
     * @return array<string, mixed>
     */
    private static function order(ShopOrder $order): array
    {
        $dates = [];
        foreach (['created_at', 'terms_accepted_at', 'payment_reminder_sent_at', 'payment_method_changed_at', 'canceled_by_buyer_at', 'paid_at', 'shipped_at', 'delivered_at'] as $date) {
            $dates[$date] = AppTime::api($order->{$date});
        }

        return $order->only(self::ORDER) + $dates + [
            'payment_method'  => $order->paymentMethod?->name,
            'shipping_method' => $order->shippingMethod?->name,
            'items'           => $order->items->map(fn (ShopOrderItem $item) => $item->only(['product_name', 'variant_name', 'quantity', 'unit_price', 'total_price', 'vat_rate']))->all(),
            'payments'        => $order->payments->map(fn (ShopPayment $payment) => $payment->only(['gateway_provider', 'gateway_transaction_id', 'amount', 'currency', 'status', 'refunded_amount'])
                + ['created_at' => AppTime::api($payment->created_at), 'paid_at' => AppTime::api($payment->paid_at)])->all(),
            'invoices'        => $order->invoices->map(fn (ShopInvoice $invoice) => ['number' => $invoice->number, 'kind' => $invoice->kind, 'issued_on' => $invoice->issued_on->toDateString(), 'total' => (float) $invoice->total, 'customer' => $invoice->data['buyer']])->all(),
            'reviews'         => ShopReview::where('order_id', $order->id)->with('product')->get()->map(fn (ShopReview $review) => ['product' => $review->product?->name] + $review->only(['rating', 'author', 'content']) + ['created_at' => AppTime::api($review->created_at)])->all(),
            'parcels'         => $order->shipments->map(fn (ShopShipment $parcel) => ['sent_at' => AppTime::api($parcel->created_at), 'tracking_number' => $parcel->tracking_number])->all(),
            'withdrawals'     => $order->withdrawals->map(fn (ShopWithdrawal $withdrawal) => $withdrawal->only(['name', 'email', 'scope', 'status', 'note'])
                + ['created_at' => AppTime::api($withdrawal->created_at), 'resolved_at' => AppTime::api($withdrawal->resolved_at)])->all(),
            'complaints'      => $order->complaints->map(fn (ShopComplaint $complaint) => $complaint->only(['number', 'product_name', 'quantity', 'name', 'email', 'phone', 'description', 'demand', 'status', 'resolution', 'statement', 'repair_days', 'note'])
                + ['received_on' => $complaint->received_on->toDateString(), 'due_on' => $complaint->due_on->toDateString(), 'resolved_at' => AppTime::api($complaint->resolved_at)])->all(),
        ];
    }
}
