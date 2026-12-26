<?php

/**
 * @file app/Apps/Shop/Services/CustomerMerge.php
 * @path One person with more records (each order with another e-mail made one): finds the records that look like the same person and merges one into another. The orders keep the contact they were placed with.
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description ShopCustomer, ShopCustomerEmail, ShopOrder
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopCustomer;
use App\Apps\Shop\Models\ShopCustomerEmail;
use App\Apps\Shop\Models\ShopOrder;
use App\Support\Database\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class CustomerMerge
{
    /** @description Data the kept record takes over when it has none. */
    private const FILLED = ['user_id', 'phone', 'company', 'ico', 'dic', 'address', 'city', 'postal_code', 'country'];

    /** @description Longest internal note (the same as in the form). */
    private const NOTE_LENGTH = 1000;

    /** @description Most offered records. */
    private const LIMIT = 10;

    /**
     * @description Records that may be the same person: with the same phone, company ID or name; or the ones found by a text.
     * @param ShopCustomer $customer The kept record.
     * @param string $search Name, e-mail or phone; '' = the similar ones.
     * @return Collection<int, array{customer: ShopCustomer, reasons: list<string>}>
     */
    public static function candidates(ShopCustomer $customer, string $search = ''): Collection
    {
        $query = ShopCustomer::whereKeyNot($customer->id)->where('email', 'not like', '%@' . ShopCustomer::ANONYMIZED_EMAIL_DOMAIN)->withCount('orders');
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                foreach (['email', 'first_name', 'last_name', 'phone'] as $field) {
                    $q->orWhereRaw(Like::sql($field), [Like::pattern($search)]);
                }
            });
        } else {
            $query->where(fn (Builder $q) => $q->whereRaw('1 = 0')
                ->when($customer->phone, fn ($w) => $w->orWhere('phone', $customer->phone))
                ->when($customer->ico, fn ($w) => $w->orWhere('ico', $customer->ico))
                ->orWhere(fn ($w) => $w->whereRaw('LOWER(first_name) = ? AND LOWER(last_name) = ?', [mb_strtolower((string) $customer->first_name), mb_strtolower((string) $customer->last_name)])));
        }
        $name = fn (ShopCustomer $row) => mb_strtolower($row->getFullName());

        return $query->orderBy('id')->limit(self::LIMIT)->get()->map(fn (ShopCustomer $row) => ['customer' => $row, 'reasons' => array_keys(array_filter([
            'phone' => $row->phone && $row->phone === $customer->phone,
            'ico'   => $row->ico && $row->ico === $customer->ico,
            'name'  => $name($row) === $name($customer),
        ]))]);
    }

    /**
     * @description Merges a record into another one: its orders move, the kept record gets what it has not (never changes what it has), the
     *   e-mails and the note; the other record is deleted for good. An order with any of the e-mails then finds the kept record.
     * @param int $keptId Record that stays.
     * @param int $otherId Record that disappears.
     * @return ShopCustomer The kept record.
     */
    public static function merge(int $keptId, int $otherId): ShopCustomer
    {
        return DB::transaction(function () use ($keptId, $otherId): ShopCustomer {
            // Always in the same order - two merges at once cannot block each other.
            $rows = ShopCustomer::whereKey([$keptId, $otherId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            /** @var ShopCustomer $kept */
            $kept = $rows[$keptId];
            /** @var ShopCustomer $other */
            $other = $rows[$otherId];

            ShopOrder::withTrashed()->where('customer_id', $other->id)->toBase()->update(['customer_id' => $kept->id]);
            ShopCustomerEmail::where('customer_id', $other->id)->update(['customer_id' => $kept->id]);

            $missing = array_filter($other->only(self::FILLED), fn ($value, $field) => $value !== null && $value !== '' && ($kept->{$field} === null || $kept->{$field} === ''), ARRAY_FILTER_USE_BOTH);
            $notes = trim(implode("\n", array_filter([$kept->notes, $other->notes])));
            // The e-mail and the user account are unique: the other record goes first.
            $other->forceDelete();
            $kept->update($missing + ['notes' => $notes === '' ? null : mb_substr($notes, 0, self::NOTE_LENGTH)]);
            ShopCustomerEmail::create(['customer_id' => $kept->id, 'email' => $other->email]);
            $kept->recalculateTotalSpent();

            return $kept->fresh(['emails']);
        });
    }
}
