<?php
/**
 * @file ShopRetentionSource.php
 * @path app/Apps/Shop/Services/ShopRetentionSource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Retention of the e-shop module: settled withdrawals from the contract, canceled orders nobody paid, orders with
 * their accounting period over, customers whose orders are all erased, and the audit log (by the core `audit_logs`
 * retention). An order is never deleted: only its personal data are erased, the number, the goods and the amounts stay.
 * Registered in ShopApp::retentionSources().
 * @dependencies ShopOrder, ShopCustomer, ShopLog, ShopWithdrawal.
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\ShopApp;
use App\Apps\Shop\Models\ShopCartReminder;
use App\Apps\Shop\Models\ShopCustomer;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopComplaint;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopWithdrawal;
use App\Services\Retention\RetentionSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

final class ShopRetentionSource implements RetentionSource
{
    /** @description Data key of the withdrawals from the contract. */
    public const WITHDRAWALS = 'shop_withdrawals';

    /** @description Data key of the complaints. */
    public const COMPLAINTS = 'shop_complaints';

    /** @description Default period after settling: 3 years, the general limitation period (§ 629 of the Czech Civil Code). */
    public const DEFAULT_DAYS = 1095;

    /** @description Data key of the canceled orders nobody paid (no accounting document), by their last change. */
    public const UNPAID_ORDERS = 'shop_unpaid_orders';

    /** @description Data key of all the other orders, by the end of the year they are from. */
    public const ORDERS = 'shop_orders';

    /** @description Data key of the reminders of unfinished purchases, by their last change (sending). */
    public const CART_REMINDERS = 'shop_cart_reminders';

    /** @description Data key of the customers without an order with personal data, by their last change. */
    public const CUSTOMERS = 'shop_customers';

    /**
     * @description See RetentionSource::defaults(). Orders: 10 years after the end of the year - tax documents (§ 35 of the
     *   Czech VAT Act); an accounting document alone needs 5 (§ 31 of the Czech Accounting Act).
     */
    public function defaults(): array
    {
        return [self::WITHDRAWALS => self::DEFAULT_DAYS, self::COMPLAINTS => self::DEFAULT_DAYS, self::UNPAID_ORDERS => 180, self::ORDERS => 3650, self::CUSTOMERS => 365, self::CART_REMINDERS => 30];
    }

    /**
     * @description See RetentionSource::purge() - deletes the settled withdrawals and complaints (an open one stays, the shop still has
     *   to act on it), erases the personal data of the orders, deletes / erases the customers.
     */
    public function purge(string $key, Carbon $cutoff): int
    {
        return match ($key) {
            self::WITHDRAWALS   => ShopWithdrawal::where('status', ShopWithdrawal::STATUS_RESOLVED)->where('resolved_at', '<', $cutoff)->delete(),
            self::COMPLAINTS    => ShopComplaint::where('status', ShopComplaint::RESOLVED)->where('resolved_at', '<', $cutoff)->delete(),
            self::UNPAID_ORDERS => $this->eraseOrders(ShopOrder::erasable()->neverPaid()->where('updated_at', '<', $cutoff)),
            // The periods of the law run from the end of the year; 3 days for the leap years in ten years of 365 days.
            self::ORDERS        => $this->eraseOrders(ShopOrder::erasable()->where('created_at', '<', ($year = $cutoff->copy()->subDays(3)->setTimezone(config('app.display_timezone'))->startOfYear())->copy()->utc())
                // A document issued in a later year is kept from that year.
                ->whereDoesntHave('invoices', fn ($invoices) => $invoices->where('issued_on', '>=', $year->toDateString()))),
            self::CUSTOMERS     => $this->eraseCustomers($cutoff),
            self::CART_REMINDERS => ShopCartReminder::where('updated_at', '<', $cutoff)->delete(),
            default             => throw new InvalidArgumentException("Unknown e-shop retention key: {$key}"),
        };
    }

    /**
     * @description Erases the personal data of the orders of a query.
     * @param Builder $orders Query.
     * @return int Number of erased orders.
     */
    private function eraseOrders(Builder $orders): int
    {
        $count = 0;
        $orders->chunkById(200, function ($chunk) use (&$count): void {
            foreach ($chunk as $order) {
                $order->anonymize();
                $count++;
            }
        });

        return $count;
    }

    /**
     * @description Customers nobody needs any more: no order with personal data and no user account. One without orders is
     *   deleted, one with (erased) orders is anonymised.
     * @param Carbon $cutoff Last change before this moment.
     * @return int Number of customers.
     */
    private function eraseCustomers(Carbon $cutoff): int
    {
        $count = 0;
        ShopCustomer::withTrashed()->whereNull('user_id')->where('updated_at', '<', $cutoff)
            ->where('email', 'not like', '%@' . ShopCustomer::ANONYMIZED_EMAIL_DOMAIN)
            ->whereDoesntHave('orders', fn ($orders) => $orders->withTrashed()->whereNull('anonymized_at'))
            ->chunkById(200, function ($customers) use (&$count): void {
                foreach ($customers as $customer) {
                    $customer->hasRetainedOrders() ? $customer->anonymize() : $customer->forceDelete();
                    $count++;
                }
            });

        return $count;
    }

    /** @description See RetentionSource::auditLogModels(). */
    public function auditLogModels(): array
    {
        return [ShopLog::class];
    }

    /** @description See RetentionSource::cleanUp() - orders of erased customers that were finished meanwhile. */
    public function cleanUp(): array
    {
        return ['shop_order_contacts' => ShopOrder::dropExtraContact(), 'shop_complaint_contacts' => ShopComplaint::dropExtraContact()];
    }
}
