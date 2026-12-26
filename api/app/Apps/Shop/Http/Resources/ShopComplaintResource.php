<?php

/**
 * @file ShopComplaintResource.php
 * @path app/Apps/Shop/Http/Resources/ShopComplaintResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description JSON of a complaint.
 * @dependencies ShopComplaint, AppTime, WithAuthorship
 */

namespace App\Apps\Shop\Http\Resources;

use App\Apps\Shop\Models\ShopComplaint;
use App\Http\Resources\Concerns\WithAuthorship;
use App\Models\Legal\SiteSetting;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * @mixin \App\Apps\Shop\Models\ShopComplaint
 */
class ShopComplaintResource extends JsonResource
{
    use WithAuthorship;

    /**
     * @param Request $request Request.
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->only(['id', 'number', 'order_id', 'order_number', 'product_id', 'variant_id', 'product_name', 'quantity', 'name', 'email', 'phone',
            'description', 'demand', 'status', 'resolution', 'statement', 'repair_days', 'note']) + [
            'received_on' => $this->received_on->toDateString(),
            'due_on'      => $this->due_on->toDateString(),
            // Days to the end of the period, minus = over; null = settled.
            'days_left'   => $this->status === ShopComplaint::OPEN ? (int) Carbon::parse(AppTime::display(now(), 'Y-m-d'))->diffInDays(Carbon::parse($this->due_on->toDateString())) : null,
            'resolved_at' => AppTime::api($this->resolved_at),
            'created_at'  => AppTime::api($this->created_at),
            // Money of the order (only the detail): whether a promised refund has really been sent.
            'order_money' => $this->when($request->route('id') !== null && $this->order_id !== null, fn () => $this->order ? [
                'currency' => $this->order->currency, 'paid' => (float) $this->order->paid_amount, 'refunded' => (float) $this->order->refunded_amount,
            ] : null),
            // For the printed confirmation.
            'seller'      => $this->when($request->route('id') !== null, fn () => SiteSetting::first()?->only(['company_name', 'address', 'ico', 'contact_email', 'contact_phone'])),
        ] + $this->authorshipFields($request);
    }
}
