<?php

/**
 * @file DemoShopDataCommand.php
 * @path app/Apps/Shop/Console/DemoShopDataCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Demo data of the e-shop for a LOCAL installation (`php artisan demo:shop`) - something in every table, so everything can be tried:
 *   goods with variants, pictures and stock (DemoShopCatalogue), customers, orders over the last days with payments, documents, complaints …
 *   (DemoShopOrders) and the log. Unlike the other demo commands the goods ARE offered in the e-shop. A part of the e-shop that is switched off gets no data;
 *   --parts switches all of them on. The rules of DemoDataCommand otherwise apply: local only, invented details, no e-mail, no account, no other setting.
 *   The marks: codes and numbers start with "DEMO-", slugs with "demo-", names end with "(demo)", e-mails of the customers start with "demo-zakaznik-",
 *   the description of a log row with "[demo] ".
 * @usage php artisan demo:shop [--days=180] [--parts] [--remove]
 * @dependencies DemoDataCommand, DemoShopCatalogue, DemoShopOrders, ShopCustomer, ShopLog, ShopFeatures.
 */

namespace App\Apps\Shop\Console;

use App\Apps\Shop\Console\Demo\DemoShopCatalogue;
use App\Apps\Shop\Console\Demo\DemoShopOrders;
use App\Apps\Shop\Models\ShopCustomer;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\ExchangeRates;
use App\Apps\Shop\Support\ShopFeatures;
use App\Console\Commands\Demo\DemoDataCommand;
use App\Support\History\RecordHistory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DemoShopDataCommand extends DemoDataCommand
{
    /** @var string */
    protected $signature = 'demo:shop
        {--days=180 : How many days back the data reach (7-365)}
        {--parts : Switch on every part of the e-shop first (Kind of the e-shop)}
        {--remove : Only delete the demo data, write nothing}';

    /** @var string */
    protected $description = 'Fill every table of the e-shop with demo data (local installation only)';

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
        return RecordHistory::withoutRecording(fn () => DB::transaction(function (): int {
            // The orders first - goods and customers of an order cannot be deleted.
            $count = (new DemoShopOrders())->remove() + (new DemoShopCatalogue())->remove();
            $customers = ShopCustomer::withTrashed()->where('email', 'like', self::CUSTOMER_PREFIX . '%')->whereDoesntHave('orders', fn ($orders) => $orders->withTrashed())->pluck('id');

            return $count + DB::table('shop_customers')->whereIn('id', $customers)->delete() + ShopLog::query()->where('description', 'like', '[demo] %')->delete();
        }));
    }

    /** @description See DemoDataCommand::writeDemo(). */
    protected function writeDemo(int $days): string
    {
        if ($this->option('parts')) {
            ShopSiteSetting::query()->firstOrFail()->update(['switched_off' => []]);
        }
        $written = RecordHistory::withoutRecording(fn () => DB::transaction(fn () => $this->writeAll($days)));
        if ($off = ShopFeatures::off()) {
            $this->warn('Parts of the e-shop that are switched off have no data: ' . implode(', ', $off) . '. Run it with --parts to switch them on.');
        }
        // Only the real rates of the bank belong to the table.
        if (!DB::table('shop_exchange_rates')->exists() && !ExchangeRates::load(now()->subDay())) {
            $this->warn('The exchange rates of the Czech National Bank could not be downloaded, shop_exchange_rates stays empty.');
        }

        return $written;
    }

    /**
     * @description Writes everything over the period.
     * @param int $days How many days back.
     * @return string What was written.
     */
    private function writeAll(int $days): string
    {
        $authors = $this->authors() ?: ['system'];
        $catalogue = new DemoShopCatalogue();
        $shop = $catalogue->write(now()->subDays($days + 1)->startOfDay()->addHours(8));
        $orders = new DemoShopOrders($shop);
        $customers = $logs = [];
        $this->dayLoop($days, function (Carbon $day, bool $weekend, float $growth, int $back) use ($authors, $orders, &$customers, &$logs) {
            for ($i = 0, $n = mt_rand(0, $weekend ? 1 : 2) + ($customers === [] ? 1 : 0); $i < $n; $i++) {
                $customers[] = $this->customer($this->moment($day, 360, 1380), count($customers) + 1);
            }
            $moments = [];
            for ($i = 0, $n = (int) round(($weekend ? 1 : 3) * $growth) + mt_rand(0, 2); $i < $n; $i++) {
                $moments[] = $this->moment($day, 360, 1410);
            }
            // Numbered in the order they came in.
            usort($moments, fn (Carbon $a, Carbon $b) => $a <=> $b);
            foreach ($moments as $at) {
                $orders->write($at, $back, $this->pick($customers));
                $logs[] = $this->logRow('ShopOrder (Checkout)', 'create', 'New order from the storefront', $at);
            }
            for ($i = 0, $n = $weekend ? mt_rand(0, 1) : mt_rand(1, 6); $i < $n; $i++) {
                $module = $this->pick(['ShopOrder', 'ShopOrder', 'ShopProduct', 'ShopCategory', 'ShopCoupon']);
                $logs[] = $this->logRow($module, 'update', "{$module} #" . mt_rand(1, 80) . ' update', $this->moment($day), $this->pick($authors));
            }
            if ($back === 0 || mt_rand(0, 14) === 0) {
                $logs[] = $this->logRow('ShopOrder', 'error', 'Order confirmation e-mail failed (timeout)', $back === 0 ? $this->past(now()->subHours(1)) : $this->moment($day, 0, 1439));
            }
        });
        $written = $orders->finish($customers);
        $catalogue->finish();
        DB::table('shop_customer_emails')->insertOrIgnore(['customer_id' => $customers[0]['id'], 'email' => self::CUSTOMER_PREFIX . 'druhy@' . self::DEMO_DOMAIN, 'created_at' => now(), 'updated_at' => now()]);
        ShopCustomer::query()->whereIn('id', array_column($customers, 'id'))->get()->each(fn (ShopCustomer $customer) => $customer->recalculateTotalSpent());

        return sprintf('%d kinds of goods, %d customers, %s, %d log rows', count($shop['goods']), count($customers), $written, $this->insertRows(ShopLog::class, $logs));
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
        // One that stayed because of an order made during the test is used again.
        $id = ShopCustomer::withTrashed()->where('email', $email)->value('id') ?? ShopCustomer::query()->insertGetId([
            'email' => $email, 'first_name' => $first, 'last_name' => $last, 'is_active' => true, 'phone' => '+42060100' . str_pad((string) $index, 4, '0', STR_PAD_LEFT),
            'address' => 'Ukázková ' . ($index % 90 + 1), 'city' => 'Brno', 'postal_code' => '60200', 'country' => 'CZ',
            'created_at' => $at->copy()->utc(), 'updated_at' => $at->copy()->utc(),
        ]);

        return ['id' => $id, 'first' => $first, 'last' => $last, 'email' => $email];
    }
}
