<?php
/**
 * @file ShopAgendaSource.php
 * @path app/Apps/Shop/Services/ShopAgendaSource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Calendar entries of the e-shop: start / end of active coupons (events), orders to
 * process and products at / below their stock warning level (reminders). Registered in
 * ShopApp::agendaSources().
 * @dependencies AgendaContext, AppTime, ShopCoupon, ShopOrder, ShopProduct
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\ShopApp;
use App\Apps\Shop\Models\ShopComplaint;
use App\Apps\Shop\Models\ShopCoupon;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopWithdrawal;
use App\Services\Agenda\AgendaContext;
use App\Services\Agenda\AgendaSource;
use App\Support\Time\AppTime;
use Illuminate\Support\Carbon;

final class ShopAgendaSource implements AgendaSource
{
    /** @description E-shop order states that still need work. */
    /** @deprecated Use ShopOrder::AWAITING_STATES (kept for callers of the constant). */
    public const ORDER_OPEN_STATES = ShopOrder::AWAITING_STATES;

    /** @description See AgendaSource::permissions(). */
    public function permissions(): array
    {
        return ['shop-coupons-view', 'shop-orders-view', 'shop-products-view'];
    }

    /** @description See AgendaSource::events(). */
    public function events(AgendaContext $agenda, Carbon $from, Carbon $to): array
    {
        $events = [];
        if ($agenda->can('shop-coupons-view')) {
            // The days of a coupon are days of the installation (audit 2026-12-03 U4): the same days
            // of the calendar, taken in that zone, so the calendar shows the day the list of coupons
            // shows, whatever the zone of the person (3rd round V5).
            $range = [
                AppTime::installationDay($from->toDateString()),
                AppTime::installationDay($to->toDateString(), true),
            ];
            $day = fn ($moment) => Carbon::parse((string) ShopCoupon::validityDay($moment));
            foreach (ShopCoupon::where('is_active', true)->whereBetween('valid_from', $range)->limit(AgendaContext::MAX_EVENTS_PER_SOURCE)->get(['id', 'code', 'valid_from']) as $coupon) {
                $events[] = $agenda->event('coupon_start', (string) $coupon->id, $day($coupon->valid_from), $coupon->code, '/admin/shop/coupons', 'info', 'tag', $coupon->id);
            }
            foreach (ShopCoupon::where('is_active', true)->whereBetween('valid_until', $range)->limit(AgendaContext::MAX_EVENTS_PER_SOURCE)->get(['id', 'code', 'valid_until']) as $coupon) {
                $events[] = $agenda->event('coupon_end', (string) $coupon->id, $day($coupon->valid_until), $coupon->code, '/admin/shop/coupons', 'warning', 'tag', $coupon->id);
            }
        }

        if ($agenda->can('shop-orders-view')) {
            $complaints = ShopComplaint::open()->whereDate('due_on', '>=', $from->toDateString())->whereDate('due_on', '<=', $to->toDateString());
            foreach ($complaints->limit(AgendaContext::MAX_EVENTS_PER_SOURCE)->get(['id', 'number', 'due_on']) as $complaint) {
                $events[] = $agenda->event('complaint_due', (string) $complaint->id, $complaint->due_on, $complaint->number, '/admin/shop/complaints?preset=open', 'warning', 'clock');
            }
            // The last day of the refund after a withdrawal, a day of the installation.
            $sent = [AppTime::installationDay($from->copy()->subDays(ShopWithdrawal::REFUND_DAYS)->toDateString()), AppTime::installationDay($to->copy()->subDays(ShopWithdrawal::REFUND_DAYS)->toDateString(), true)];
            foreach (ShopWithdrawal::open()->whereBetween('created_at', $sent)->limit(AgendaContext::MAX_EVENTS_PER_SOURCE)->get(['id', 'order_number', 'created_at']) as $withdrawal) {
                $events[] = $agenda->event('withdrawal_refund', (string) $withdrawal->id, Carbon::parse(AppTime::display($withdrawal->refundBy(), 'Y-m-d')), $withdrawal->order_number, '/admin/shop/withdrawals?preset=open', 'warning', 'clock');
            }
        }

        return $events;
    }

    /** @description See AgendaSource::reminders(). */
    public function reminders(AgendaContext $agenda): array
    {
        $reminders = [];
        if ($agenda->can('shop-orders-view')) {
            $reminders[] = $agenda->reminder('shop_orders_open', '/admin/shop/orders?preset=open', ShopOrder::awaitingProcessing());
            // the money must be back in 14 days (ShopWithdrawal::REFUND_DAYS)
            $reminders[] = $agenda->reminder('shop_withdrawals_open', '/admin/shop/withdrawals?preset=open', ShopWithdrawal::open());
            // settled within 30 days (ShopComplaint::DAYS)
            $reminders[] = $agenda->reminder('shop_complaints_open', '/admin/shop/complaints?preset=open', ShopComplaint::open());
        }
        if ($agenda->can('shop-products-view')) {
            $reminders[] = $agenda->reminder('products_low_stock', '/admin/shop/products?preset=low_stock', ShopProduct::where('is_active', true)->lowStock(), null);
        }

        return array_values(array_filter($reminders));
    }
}
