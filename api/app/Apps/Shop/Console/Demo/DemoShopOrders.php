<?php

/**
 * @file DemoShopOrders.php
 * @path app/Apps/Shop/Console/Demo/DemoShopOrders.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Demo orders of the e-shop with everything that follows them: lines, pieces set aside, parcels, payments and refunds, documents, complaints, withdrawals, reviews and purchase reminders.
 */

namespace App\Apps\Shop\Console\Demo;

use App\Apps\Shop\Models\ShopComplaint;
use App\Apps\Shop\Models\ShopInvoice;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopPayment;
use App\Apps\Shop\Models\ShopPaymentRefund;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Models\ShopWithdrawal;
use App\Apps\Shop\Services\InvoiceContent;
use App\Apps\Shop\Services\OrderParcels;
use App\Apps\Shop\Services\OrderSources;
use App\Apps\Shop\Services\OrderStock;
use App\Apps\Shop\Support\Currencies;
use App\Apps\Shop\Support\InvoiceSettings;
use App\Apps\Shop\Support\OrderTotals;
use App\Apps\Shop\Support\ShopFeatures;
use App\Support\Time\AppTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DemoShopOrders
{
    use DemoShopRows;

    /** @description Start of the number of a demo order, and of the documents, complaints … that belong to it. */
    public const PREFIX = 'DEMO-';

    /** @description Last days with orders that move the stock; the older ones are finished and only counted. */
    public const RECENT_DAYS = 14;

    /** @description Start of the e-mails of the demo reminders. */
    private const REMINDER = 'demo-pripominka-';

    /** @var array<string, int> Code of a payment method => id. */
    private array $payments;

    /** @var array<string, int> Kind of a document => how many were written. */
    private array $documents = [];

    /** @var array<string, array<int, int>> Orders with something to show: paid by card, delivered … */
    private array $found = [];

    private int $count = 0;
    private bool $payer;
    private bool $crowns;

    /**
     * @description Prepares the writing.
     * @param array{goods: array<int, array<string, mixed>>, store: int|null, shipping: array<string, int>, coupon: int|null} $shop What the catalogue made.
     */
    public function __construct(private readonly array $shop = ['goods' => [], 'store' => null, 'shipping' => [], 'coupon' => null])
    {
        $this->payments = DB::table('shop_payment_methods')->whereNull('deleted_at')->pluck('id', 'code')->map(fn ($id) => (int) $id)->all();
        $this->payer = (bool) (ShopSiteSetting::first()->is_vat_payer ?? true);
        $this->crowns = in_array('CZK', Currencies::shown(), true);
    }

    /**
     * @description Deletes the demo orders with everything that belongs to them. The pieces of goods that stay are not touched.
     * @return int Number of the deleted records.
     */
    public function remove(): int
    {
        $orders = $this->marked('shop_orders', 'order_number', self::PREFIX . '%');
        $of = fn (string $table) => DB::table($table)->where(fn ($query) => $query->whereIn('order_id', $orders)->orWhere('order_number', 'like', self::PREFIX . '%'))->delete();
        $count = $of('shop_withdrawals') + $of('shop_complaints') + DB::table('shop_invoices')->whereIn('order_id', $orders)->delete();
        DB::table('shop_cart_reminders')->where('email', 'like', self::REMINDER . '%')->delete();
        DB::table('shop_number_series')->where('name', rtrim(self::PREFIX, '-'))->delete();

        return $count + DB::table('shop_orders')->whereIn('id', $orders)->delete();
    }

    /**
     * @description One order.
     * @param Carbon $at Moment.
     * @param int $back Days back.
     * @param array{id: int, first: string, last: string, email: string} $buyer The customer.
     * @return void
     */
    public function write(Carbon $at, int $back, array $buyer): void
    {
        $recent = $back <= self::RECENT_DAYS;
        $status = $this->status($back);
        $pickup = isset($this->shop['shipping']['store']) && mt_rand(0, 99) < 15;
        $shipping = $pickup ? 'store' : $this->pick(['courier', 'courier', 'courier', 'point']);
        $waits = in_array($status, ['pending', 'confirmed'], true);
        // What waits for money is paid at the handover: the e-shop reminds and cancels only transfers and cards.
        $method = match (true) {
            $pickup                                      => 'cash',
            $waits && $shipping === 'courier'            => 'cash_on_delivery',
            default                                      => $this->pick(['stripe_card', 'stripe_card', 'bank_transfer_cz', $shipping === 'courier' ? 'cash_on_delivery' : 'stripe_card']),
        };
        $paid = match ($status) {
            'canceled'          => 'unpaid',
            'returned'          => 'refunded',
            'delivered'         => 'paid',
            default             => in_array($method, ['cash', 'cash_on_delivery'], true) ? 'pending' : 'paid',
        };
        // Money of a card confirms the order by itself.
        $status = $status === 'pending' && $paid === 'paid' ? 'confirmed' : $status;
        $currency = $this->crowns && mt_rand(0, 3) > 0 ? 'CZK' : 'EUR';
        $lines = $this->lines($currency, mt_rand(1, 3));
        $coupon = $this->shop['coupon'] && mt_rand(0, 9) === 0 ? $this->shop['coupon'] : null;
        $id = $this->order($at, $buyer, $lines, $status, $paid, $method, $shipping, $currency, $coupon);
        if ($recent) {
            $this->move($id, $at, $status);
        }
        if ($method === 'stripe_card' && in_array($paid, ['paid', 'refunded'], true)) {
            $this->card($id, $at, $paid === 'refunded');
        }
        $this->found["{$status}-{$paid}"][] = $id;
    }

    /**
     * @description Everything that is written once: an order sent in parts, a failed payment, documents, complaints, withdrawals, reviews, reminders.
     * @param array<int, array{id: int, first: string, last: string, email: string}> $buyers The customers.
     * @return string What was written.
     */
    public function finish(array $buyers): string
    {
        $at = now()->subDays(2);
        $parts = $this->order($at, $buyers[0], array_slice($this->lines('EUR', 2, 3), 0, 2), 'processing', 'paid', 'stripe_card', 'courier', 'EUR', null);
        $this->move($parts, $at, 'processing');
        $this->card($parts, $at, false);
        $order = ShopOrder::with('items')->findOrFail($parts);
        OrderParcels::send($order, [['id' => $order->items[0]->id, 'quantity' => 1]], 'DEMO100200300');
        $this->stamp($parts, $at->copy()->addDay());

        $failed = $this->order(now()->subDays(4), $buyers[0], $this->lines('EUR', 1), 'canceled', 'unpaid', 'stripe_card', 'courier', 'EUR', null);
        $this->payment($failed, now()->subDays(4), ShopPayment::EXPIRED, []);

        if ($this->shop['store'] && isset($this->shop['shipping']['store'])) {
            // Goods from two places: a part waits in the store, a part has to be brought.
            $pickup = $this->order(now()->subHours(6), $buyers[0], $this->lines('EUR', 2), 'processing', 'pending', 'cash', 'store', 'EUR', null);
            $this->move($pickup, now()->subHours(6), 'processing');
        }
        $documents = ShopFeatures::on(ShopFeatures::INVOICES) ? $this->documents() : 0;
        $cases = $this->complaints() + $this->withdrawals();
        $reviews = ShopFeatures::on(ShopFeatures::REVIEWS) ? $this->reviews() : 0;
        if (ShopFeatures::on(ShopFeatures::CART_REMINDERS)) {
            $this->reminders();
        }
        if ($this->shop['coupon']) {
            DB::table('shop_coupons')->where('id', $this->shop['coupon'])->update(['usage_count' => DB::table('shop_orders')->where('coupon_id', $this->shop['coupon'])->where('status', '!=', 'canceled')->count()]);
        }
        DB::table('shop_number_series')->updateOrInsert(['name' => rtrim(self::PREFIX, '-')], ['value' => $this->count]);

        return "{$this->count} orders, {$documents} documents, {$cases} complaints and withdrawals, {$reviews} reviews";
    }

    /** @description State of an order by its age: the newest wait, older ones are mostly delivered, some canceled or returned. */
    private function status(int $back): string
    {
        $roll = mt_rand(0, 99);

        return match (true) {
            $roll < 6  => 'canceled',
            $roll < 9  => $back > 4 ? 'returned' : 'pending',
            $back <= 1 => $this->pick(['pending', 'pending', 'confirmed']),
            $back <= 3 => $this->pick(['confirmed', 'processing', 'shipped']),
            $back <= 6 => $this->pick(['shipped', 'delivered']),
            default    => 'delivered',
        };
    }

    /**
     * @description Different items with their pieces and prices.
     * @param string $currency Currency.
     * @param int $count Number of the lines.
     * @param int $pieces Pieces of each, 0 = one or two.
     * @return array<int, array<string, mixed>>
     */
    private function lines(string $currency, int $count, int $pieces = 0): array
    {
        $lines = [];
        while (count($lines) < $count) {
            $item = $this->pick($this->shop['goods']);
            $lines[$item['sku']] ??= $item + ['quantity' => $pieces ?: $this->pick([1, 1, 1, 2]), 'price' => $item[$currency], 'rate' => $this->payer ? $item['vat'] : 0];
        }

        return array_values($lines);
    }

    /**
     * @description Writes an order with its lines.
     * @param Carbon $at Moment.
     * @param array{id: int, first: string, last: string, email: string} $buyer The customer.
     * @param array<int, array<string, mixed>> $lines Lines.
     * @param string $status State.
     * @param string $paid State of the payment.
     * @param string $method Code of the payment method.
     * @param string $shipping Key of the shipping method.
     * @param string $currency Currency.
     * @param int|null $coupon Coupon (10 %).
     * @return int Id.
     */
    private function order(Carbon $at, array $buyer, array $lines, string $status, string $paid, string $method, string $shipping, string $currency, ?int $coupon): int
    {
        $priced = array_map(fn (array $line) => ['total' => $line['quantity'] * $line['price'], 'vat_rate' => $line['rate']], $lines);
        $goods = array_sum(array_column($priced, 'total'));
        $discount = $coupon ? OrderTotals::discount($goods, 'percent', 10) : 0.0;
        $delivery = $currency === 'CZK' ? ['courier' => 119, 'point' => 69] : ['courier' => 4.9, 'point' => 2.9];
        $totals = OrderTotals::of($priced, $discount, $goods - $discount >= ($currency === 'CZK' ? 2000 : 80) ? 0 : $delivery[$shipping] ?? 0);
        $sent = in_array($status, ['shipped', 'delivered', 'returned'], true);
        $later = fn (int $from, int $to) => $this->past($at->copy()->addMinutes(mt_rand($from, $to)))->utc();
        $received = in_array($paid, ['paid', 'refunded'], true);
        $id = $this->row('shop_orders', $totals + [
            'customer_id' => $buyer['id'], 'customer_first_name' => $buyer['first'], 'customer_last_name' => $buyer['last'], 'customer_email' => $buyer['email'], 'customer_phone' => '+42060100' . str_pad((string) ($buyer['id'] % 10000), 4, '0', STR_PAD_LEFT),
            'order_number' => self::PREFIX . $at->format('Ymd') . '-' . str_pad((string) ++$this->count, 5, '0', STR_PAD_LEFT), 'status' => $status, 'payment_status' => $paid,
            'paid_amount' => $received ? $totals['final_amount'] : null, 'refunded_amount' => $paid === 'refunded' ? $totals['final_amount'] : 0, 'amount_due' => 0,
            'coupon_id' => $coupon, 'discount_type' => $coupon ? 'percent' : null, 'discount_value' => $coupon ? 10 : null, 'discount_scope' => $coupon ? ['applies_to' => 'all', 'ids' => []] : null,
            'payment_method_id' => $this->payments[$method] ?? null, 'shipping_method_id' => $this->shop['shipping'][$shipping] ?? null, 'pickup_point' => $shipping === 'point' ? 'Výdejna Vzor, Nádražní 1, Brno' : null,
            'pickup_warehouse_id' => $shipping === 'store' ? $this->shop['store'] : null,
            'shipping_address' => $shipping === 'store' ? null : 'Ukázková ' . ($buyer['id'] % 90 + 1), 'shipping_city' => $shipping === 'store' ? null : 'Brno', 'shipping_postal_code' => $shipping === 'store' ? null : '60200', 'shipping_country' => $shipping === 'store' ? null : 'CZ',
            'currency' => $currency, 'vat_country' => 'CZ', 'without_vat' => !$this->payer, 'lang' => 'cz', 'terms_accepted_at' => $at->copy()->utc(),
            'tracking_number' => $sent && $shipping !== 'store' ? 'DEMO' . str_pad((string) $this->count, 9, '0', STR_PAD_LEFT) : null, 'customer_note' => mt_rand(0, 12) === 0 ? 'Prosím zabalit jako dárek.' : null,
            'cancel_reason' => $status === 'canceled' ? 'Zákazník si nákup rozmyslel.' : null, 'paid_at' => $received ? $later(5, 600) : null, 'shipped_at' => $sent ? $later(1440, 2000) : null,
            'delivered_at' => in_array($status, ['delivered', 'returned'], true) ? $later(3000, 5000) : null, 'created_by_type' => 'public', 'created_by_label' => 'public',
        ], $at);
        $shares = OrderTotals::lineDiscounts($priced, $discount);
        $gone = in_array($status, ['canceled', 'returned'], true);
        foreach ($lines as $i => $line) {
            $this->row('shop_order_items', ['order_id' => $id, 'product_id' => $line['product'], 'product_variant_id' => $line['variant'], 'product_name' => $line['name'], 'variant_name' => $line['variant_name'], 'quantity' => $line['quantity'],
                // The recent ones give their pieces back through the stock (move()).
                'restocked_quantity' => $gone && $at->lt(now()->subDays(self::RECENT_DAYS)->startOfDay()) ? $line['quantity'] : 0,
                'unit_price' => $line['price'], 'total_price' => $line['quantity'] * $line['price'], 'vat_rate' => $line['rate'], 'discount_amount' => $shares[$i]], $at);
        }

        return $id;
    }

    /**
     * @description The pieces of an order: set aside, sent, or back in the stock.
     * @param int $id Order.
     * @param Carbon $at Moment of the order.
     * @param string $status State.
     * @return void
     */
    private function move(int $id, Carbon $at, string $status): void
    {
        $order = ShopOrder::with('items')->findOrFail($id);
        OrderSources::take($order, $order->items->map(fn ($item) => [$item, $item->quantity]));
        $this->stamp($id, $at);
        if (in_array($status, ['shipped', 'delivered', 'returned'], true)) {
            OrderSources::gather($order);
            // From two warehouses go two parcels, each with its own number.
            OrderParcels::send($order, null, null);
            foreach (DB::table('shop_shipments')->where('order_id', $id)->pluck('id') as $parcel) {
                DB::table('shop_shipments')->where('id', $parcel)->update(['tracking_number' => "DEMO-B{$parcel}"]);
            }
        }
        if ($status === 'canceled') {
            OrderStock::release($order);
        } elseif ($status === 'returned') {
            OrderStock::receiveReturn($order, $order->items->map(fn ($item) => ['id' => $item->id, 'restock' => $item->quantity, 'discard' => 0])->all(), 'Vráceno zákazníkem (demo)');
        }
        $this->stamp($id, $this->past($at->copy()->addDays($status === 'returned' ? 4 : 1)));
    }

    /**
     * @description Gives the moment to what the services of the stock have just written for an order.
     * @param int $id Order.
     * @param Carbon $at Moment.
     * @return void
     */
    private function stamp(int $id, Carbon $at): void
    {
        $time = ['created_at' => $at->copy()->utc(), 'updated_at' => $at->copy()->utc()];
        foreach (['shop_stock_movements', 'shop_shipments'] as $table) {
            DB::table($table)->where('order_id', $id)->where('created_at', '>=', now()->subMinute()->utc())->update($time);
        }
        DB::table('shop_order_items')->where('order_id', $id)->update(['updated_at' => $time['updated_at']]);
    }

    /**
     * @description A payment by card, returned when the order was.
     * @param int $id Order.
     * @param Carbon $at Moment.
     * @param bool $returned The money went back.
     * @return void
     */
    private function card(int $id, Carbon $at, bool $returned): void
    {
        $total = (float) DB::table('shop_orders')->where('id', $id)->value('final_amount');
        $payment = $this->payment($id, $at, ShopPayment::PAID, ['intent_id' => "pi_demo_{$id}", 'refunded_amount' => $returned ? $total : 0, 'paid_at' => $this->past($at->copy()->addMinutes(3))->utc()]);
        if ($returned) {
            $this->row('shop_payment_refunds', ['payment_id' => $payment, 'gateway_refund_id' => "re_demo_{$id}", 'amount' => $total, 'status' => ShopPaymentRefund::SUCCEEDED, 'note' => 'Vrácené zboží (demo)'], $this->past($at->copy()->addDays(4)));
        }
    }

    /**
     * @description A finished payment of the gateway with its log; it exists only here, so the gateway is never asked about it.
     * @param int $id Order.
     * @param Carbon $at Moment.
     * @param string $status State.
     * @param array<string, mixed> $more Other values.
     * @return int Id.
     */
    private function payment(int $id, Carbon $at, string $status, array $more): int
    {
        $order = DB::table('shop_orders')->where('id', $id)->first(['final_amount', 'currency']);
        $payment = $this->row('shop_payments', $more + ['order_id' => $id, 'gateway_transaction_id' => "cs_test_demo_{$id}", 'amount' => $order->final_amount, 'currency' => $order->currency, 'status' => $status, 'gateway_provider' => 'stripe', 'is_test' => true, 'expires_at' => $at->copy()->addDay()->utc()], $at);
        foreach ([[null, ShopPayment::OPEN], [ShopPayment::OPEN, $status]] as [$old, $new]) {
            $this->row('shop_payment_logs', ['payment_id' => $payment, 'old_status' => $old, 'new_status' => $new], $at);
        }

        return $payment;
    }

    /**
     * @description Documents of the recent orders: an invoice of what was sent, a document of a payment received before, a correction of a returned one. Their
     *   numbers have the mark and take nothing from the series of the e-shop; they count as sent.
     * @return int Number of the documents.
     */
    private function documents(): int
    {
        $settings = InvoiceSettings::current();
        $orders = ShopOrder::with(['items', 'shippingMethod', 'paymentMethod', 'coupon', 'customer'])->where('order_number', 'like', self::PREFIX . '%')->where('created_at', '>=', now()->subDays(self::RECENT_DAYS + 1)->startOfDay()->utc())->orderBy('id')->get();
        foreach ($orders as $order) {
            if (in_array($order->status, ['shipped', 'delivered', 'returned'], true)) {
                $invoice = $this->document($order, $settings, ShopInvoice::INVOICE, 1);
                if ($order->status === 'returned') {
                    $this->document($order, $settings, ShopInvoice::CREDIT, -1, $invoice);
                }
            } elseif ($order->payment_status === 'paid') {
                $this->document($order, $settings, $this->payer ? ShopInvoice::PAYMENT : ShopInvoice::INVOICE, 1);
            }
        }

        return array_sum($this->documents);
    }

    /**
     * @description One document about the whole price of an order.
     * @param ShopOrder $order Order.
     * @param InvoiceSettings $settings Settings.
     * @param string $kind Kind of the document.
     * @param int $sign -1 = a correction.
     * @param ShopInvoice|null $before The document it corrects.
     * @return ShopInvoice
     */
    private function document(ShopOrder $order, InvoiceSettings $settings, string $kind, int $sign, ?ShopInvoice $before = null): ShopInvoice
    {
        $gross = [];
        foreach (InvoiceContent::rows($order) as $row) {
            if ($row['rate'] !== null) {
                $gross[(string) $row['rate']] = round(($gross[(string) $row['rate']] ?? 0) + $sign * $row['total'], 2);
            }
        }
        $rates = [];
        foreach ($gross as $rate => $price) {
            $rates[$rate] = ['gross' => $price] + OrderTotals::inside($price, (float) $rate);
        }
        $total = $sign * (float) $order->final_amount;
        $at = $order->shipped_at ?? $order->paid_at ?? $order->created_at;
        $day = AppTime::display($at, 'Y-m-d');
        $data = InvoiceContent::of($order, $settings, $kind, ['rates' => $rates, 'rounding' => 0.0, 'total' => $total], collect($before ? [$before] : []), $before ? 'returned' : null);
        $this->documents[$kind] = ($this->documents[$kind] ?? 0) + 1;
        $id = $this->row('shop_invoices', ['order_id' => $order->id, 'kind' => $kind, 'number' => self::PREFIX . strtoupper($kind[0]) . '-' . str_pad((string) $this->documents[$kind], 4, '0', STR_PAD_LEFT), 'order_number' => $order->order_number, 'customer' => $data['buyer']['name'],
            'issued_on' => $day, 'supplied_on' => $day, 'due_on' => $data['to_pay'] > 0 ? Carbon::parse($day)->addDays((int) $settings->get('due_days'))->toDateString() : null, 'currency' => $order->currency, 'total' => $total, 'data' => $data, 'sent_at' => $at->copy()->utc()], $at);

        return ShopInvoice::findOrFail($id);
    }

    /** @description An open, an almost late and a settled complaint about delivered goods. */
    private function complaints(): int
    {
        $cases = [
            [5, ['description' => 'Na hrnku je prasklina.', 'demand' => ShopComplaint::REPLACEMENT]],
            [26, ['description' => 'Zip se zasekává.', 'demand' => ShopComplaint::REPAIR]],
            [40, ['description' => 'Šev se páře.', 'demand' => 'refund', 'status' => ShopComplaint::RESOLVED, 'resolution' => ShopComplaint::REPAIR, 'statement' => 'Šev jsme opravili.', 'repair_days' => 6, 'resolved_at' => now()->subDays(30)->utc()]],
        ];
        $orders = $this->some('delivered-paid', count($cases));
        foreach ($orders as $i => $order) {
            [$days, $about] = $cases[$i];
            $item = $order->items[0];
            $at = now()->subDays($days);
            $this->row('shop_complaints', $about + ['number' => self::PREFIX . 'R-' . ($i + 1), 'order_id' => $order->id, 'order_number' => $order->order_number, 'product_id' => $item->product_id, 'variant_id' => $item->product_variant_id, 'product_name' => $item->product_name, 'quantity' => 1,
                'name' => "{$order->customer_first_name} {$order->customer_last_name}", 'email' => $order->customer_email, 'phone' => $order->customer_phone, 'lang' => 'cz', 'received_on' => $at->toDateString(), 'due_on' => $at->copy()->addDays(ShopComplaint::DAYS)->toDateString()], $at);
        }

        return count($orders);
    }

    /** @description A new withdrawal from a delivered order and a settled one from a returned order. */
    private function withdrawals(): int
    {
        $count = 0;
        foreach ([['delivered-paid', [], 2], ['returned-refunded', ['status' => ShopWithdrawal::STATUS_RESOLVED, 'note' => 'Peníze vrácené (demo).', 'resolved_at' => now()->subDay()->utc()], 5]] as [$kind, $about, $days]) {
            foreach ($this->some($kind, 1) as $order) {
                $this->row('shop_withdrawals', $about + ['order_id' => $order->id, 'order_number' => $order->order_number, 'name' => "{$order->customer_first_name} {$order->customer_last_name}", 'email' => $order->customer_email, 'scope' => $about ? null : '1× ' . $order->items[0]->product_name, 'lang' => 'cz', 'status' => ShopWithdrawal::STATUS_NEW], now()->subDays($days));
                $count++;
            }
        }

        return $count;
    }

    /** @description Reviews of the delivered goods - of the demo goods only, by the demo buyers. */
    private function reviews(): int
    {
        $texts = [[5, 'Přesně podle popisu, doporučuji.'], [4, 'Pěkné, jen balení mohlo být menší.'], [5, null], [3, 'Čekala jsem lepší kvalitu.'], [5, 'Koupil jsem už podruhé.'], [2, 'Barva je jiná než na fotce.'], [4, null], [5, 'Rychlé doručení.']];
        $count = 0;
        // The oldest first: the list by the id is a list by the time as well.
        foreach (collect($this->some('delivered-paid', 24))->sortBy('created_at')->values() as $i => $order) {
            [$rating, $text] = $texts[$i % count($texts)];
            $this->row('shop_reviews', ['product_id' => $order->items[0]->product_id, 'order_id' => $order->id, 'rating' => $rating, 'author' => $i % 3 ? "{$order->customer_first_name} (demo)" : null, 'content' => $text, 'is_approved' => true], $this->past($order->created_at->copy()->addDays(6)));
            $count++;
        }

        return $count;
    }

    /** @description A reminder sent a week ago and one nobody has confirmed - neither will be e-mailed. */
    private function reminders(): void
    {
        $items = array_map(fn (array $item) => ['product_id' => $item['product'], 'product_variant_id' => $item['variant'], 'quantity' => 1], array_slice($this->shop['goods'], 0, 2));
        foreach ([[1, now()->subDays(8), ['confirm_hash' => null, 'confirmed_at' => now()->subDays(8)->utc(), 'sent_at' => now()->subDays(7)->utc()]], [2, now()->subHours(2), ['confirm_hash' => hash('sha256', Str::random(40))]]] as [$number, $at, $state]) {
            $this->row('shop_cart_reminders', $state + ['email' => self::REMINDER . $number . '@example.com', 'token_hash' => hash('sha256', Str::random(40)), 'items' => $items, 'lang' => 'cz', 'consent_at' => $at->copy()->utc()], $at);
        }
    }

    /**
     * @description The newest orders of a kind.
     * @param string $kind "state-payment".
     * @param int $count How many at most.
     * @return array<int, ShopOrder>
     */
    private function some(string $kind, int $count): array
    {
        return ShopOrder::with('items')->whereIn('id', array_slice(array_reverse($this->found[$kind] ?? []), 0, $count))->orderByDesc('id')->get()->all();
    }

    /** @description A random item of a list. */
    private function pick(array $values): mixed
    {
        return $values[mt_rand(0, count($values) - 1)];
    }

    /** @description A moment that is still ahead becomes one of the last hour. */
    private function past(Carbon $at): Carbon
    {
        return $at->greaterThan(now()) ? now()->subMinutes(mt_rand(1, 59)) : $at;
    }
}
