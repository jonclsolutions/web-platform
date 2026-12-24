<?php

/**
 * @file DemoShopDataCommand.php
 * @path app/Apps/Shop/Console/DemoShopDataCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Demo data of the e-shop for a visual check on a LOCAL installation
 *   (`php artisan demo:shop`): customers and their orders over the last days - more on working
 *   days and towards today, amounts from 15 to 400 EUR, the older orders mostly delivered and
 *   paid, some cancelled or returned, the newest ones still waiting for processing - and the shop
 *   log (orders from the checkout, changes of the team, now and then an error). The rules of
 *   DemoDataCommand apply (local only, invented details); no product, price, coupon or method is
 *   made, so the storefront offers nothing new, and the orders have no payment method, so the
 *   reminders of unpaid bank transfers never touch them. The marks: the number of a demo order
 *   starts with "DEMO-", the e-mail of a demo customer with "demo-zakaznik-", the description of
 *   a log row with "[demo] ".
 * @usage php artisan demo:shop [--days=180] [--remove]
 * @dependencies DemoDataCommand, ShopCustomer, ShopOrder, ShopLog.
 */

namespace App\Apps\Shop\Console;

use App\Apps\Shop\Models\ShopCustomer;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopOrder;
use App\Console\Commands\Demo\DemoDataCommand;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DemoShopDataCommand extends DemoDataCommand
{
    /** @var string */
    protected $signature = 'demo:shop
        {--days=180 : How many days back the data reach (7-365)}
        {--remove : Only delete the demo data, write nothing}';

    /** @var string */
    protected $description = 'Fill the e-shop with demo data for a visual check (local installation only)';

    /** @description Start of the number of a demo order. */
    public const ORDER_PREFIX = 'DEMO-';

    /** @description Start of the e-mail of a demo customer. */
    public const CUSTOMER_PREFIX = 'demo-zakaznik-';

    /** @description Invented people (first name, last name). */
    private const PEOPLE = [
        ['Eva', 'Nováková'], ['Jan', 'Dvořák'], ['Petra', 'Svobodová'], ['Tomáš', 'Černý'], ['Lucie', 'Procházková'],
        ['Martin', 'Kučera'], ['Klára', 'Veselá'], ['Ondřej', 'Horák'], ['Hana', 'Marková'], ['Pavel', 'Pokorný'],
    ];

    /** @description See DemoDataCommand::removeDemo(). */
    protected function removeDemo(): int
    {
        // the orders first - a customer with an order cannot be deleted (restrictOnDelete)
        return ShopOrder::withTrashed()->where('order_number', 'like', self::ORDER_PREFIX . '%')->forceDelete()
            + ShopCustomer::withTrashed()->where('email', 'like', self::CUSTOMER_PREFIX . '%')->forceDelete()
            + ShopLog::query()->where('description', 'like', '[demo] %')->delete();
    }

    /** @description See DemoDataCommand::writeDemo(). */
    protected function writeDemo(int $days): string
    {
        $authors = $this->authors() ?: ['system'];
        $customers = [];
        $orders = 0;
        $logs = [];
        $this->dayLoop($days, function (Carbon $day, bool $weekend, float $growth, int $back) use ($authors, &$customers, &$orders, &$logs) {
            for ($i = 0, $n = mt_rand(0, $weekend ? 1 : 2) + (mt_rand(0, 99) < 35 * ($growth - 1) ? 1 : 0); $i < $n; $i++) {
                $customers[] = $this->customer($this->moment($day, 360, 1380), count($customers) + 1);
            }
            if ($customers === []) {
                return;
            }
            $rows = [];
            $moments = [];
            for ($i = 0, $n = (int) round(($weekend ? 2 : 4) * $growth) + mt_rand(0, 3); $i < $n; $i++) {
                $moments[] = $this->moment($day, 360, 1410);
            }
            // numbered in the order they came in
            usort($moments, fn (Carbon $a, Carbon $b) => $a <=> $b);
            foreach ($moments as $at) {
                $buyer = $this->pick($customers);
                $rows[] = $this->order($at, $back, $buyer, ++$orders);
                $logs[] = $this->logRow('ShopOrder (Checkout)', 'create', 'New order from the storefront', $at);
            }
            ShopOrder::query()->insert($rows);
            for ($i = 0, $n = $weekend ? mt_rand(0, 1) : mt_rand(1, 6); $i < $n; $i++) {
                $module = $this->pick(['ShopOrder', 'ShopOrder', 'ShopProduct', 'ShopCategory', 'ShopCoupon']);
                $logs[] = $this->logRow($module, 'update', "{$module} #" . mt_rand(1, 80) . ' update', $this->moment($day), $this->pick($authors));
            }
            if ($back === 0 || mt_rand(0, 14) === 0) {
                $logs[] = $this->logRow('ShopOrder', 'error', 'Order confirmation e-mail failed (timeout)', $back === 0 ? $this->past(now()->subHours(1)) : $this->moment($day, 0, 1439));
            }
        });
        $this->spent();

        return sprintf('%d customers, %d orders, %d log rows', count($customers), $orders, $this->insertRows(ShopLog::class, $logs));
    }

    /**
     * @description A demo customer made at a moment.
     * @param Carbon $at Moment of the registration.
     * @param int $index Number of the customer.
     * @return array{id: int, first: string, last: string, email: string}
     */
    private function customer(Carbon $at, int $index): array
    {
        [$first, $last] = $this->pick(self::PEOPLE);
        $email = self::CUSTOMER_PREFIX . $index . '@' . self::DEMO_DOMAIN;
        $id = ShopCustomer::query()->insertGetId([
            'email' => $email, 'first_name' => $first, 'last_name' => $last, 'is_active' => true, 'country' => 'CZ',
            'created_at' => $at->copy()->utc(), 'updated_at' => $at->copy()->utc(),
        ]);

        return ['id' => $id, 'first' => $first, 'last' => $last, 'email' => $email];
    }

    /**
     * @description One demo order: the state by its age (the newest wait for processing, older
     *   ones mostly delivered and paid, some cancelled or returned), an amount of 15-400 EUR.
     * @param Carbon $at Moment of the order.
     * @param int $back Days back.
     * @param array{id: int, first: string, last: string, email: string} $buyer The customer.
     * @param int $index Number of the order.
     * @return array<string, mixed>
     */
    private function order(Carbon $at, int $back, array $buyer, int $index): array
    {
        $roll = mt_rand(0, 99);
        $status = match (true) {
            $roll < 6  => 'canceled',
            $roll < 9  => 'returned',
            $back <= 1 => $this->pick(['pending', 'pending', 'confirmed']),
            $back <= 3 => $this->pick(['confirmed', 'processing', 'shipped']),
            $back <= 6 => $this->pick(['shipped', 'delivered']),
            default    => 'delivered',
        };
        $paid = in_array($status, ['processing', 'shipped', 'delivered', 'returned'], true) || ($status === 'canceled' && mt_rand(0, 2) === 0)
            || ($status === 'confirmed' && mt_rand(0, 1) === 0);
        $amount = round(mt_rand(1500, 40000) / 100, 2);
        $shipping = $this->pick([0, 3.5, 4.9]);

        return [
            'customer_id' => $buyer['id'], 'customer_first_name' => $buyer['first'], 'customer_last_name' => $buyer['last'], 'customer_email' => $buyer['email'],
            'order_number' => self::ORDER_PREFIX . $at->format('Ymd') . '-' . str_pad((string) $index, 5, '0', STR_PAD_LEFT),
            'status' => $status, 'payment_status' => $paid ? 'paid' : 'pending',
            'total_amount' => $amount, 'shipping_amount' => $shipping, 'tax_amount' => round(($amount + $shipping) * 21 / 121, 2), 'discount_amount' => 0,
            'final_amount' => round($amount + $shipping, 2), 'shipping_country' => 'CZ', 'lang' => 'cz',
            'paid_at' => $paid ? $this->past($at->copy()->addMinutes(mt_rand(5, 600)))->utc() : null,
            'created_at' => $at->copy()->utc(), 'updated_at' => $at->copy()->utc(),
        ];
    }

    /**
     * @description The spent sum of every demo customer = the amounts of their paid orders that
     *   were not cancelled or returned.
     * @return void
     */
    private function spent(): void
    {
        $sums = ShopOrder::query()->where('order_number', 'like', self::ORDER_PREFIX . '%')->where('payment_status', 'paid')
            ->whereNotIn('status', ['canceled', 'returned'])->groupBy('customer_id')
            ->select('customer_id', DB::raw('SUM(final_amount) as spent'))->pluck('spent', 'customer_id');
        foreach ($sums as $customerId => $spent) {
            ShopCustomer::query()->whereKey($customerId)->update(['total_spent' => round((float) $spent, 2)]);
        }
    }
}
