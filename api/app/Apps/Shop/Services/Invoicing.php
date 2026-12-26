<?php

/**
 * @file Invoicing.php
 * @path app/Apps/Shop/Services/Invoicing.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Issues the documents of an order. Every document says what it adds to the ones before it, so together they always equal the price the
 *   customer really pays: an invoice (less what the documents about received payments already have), a document about a received payment, and a correction after
 *   returned money, a cancellation or a changed price.
 * @note follow() may be called any time and any number of times: it issues only what is missing. Called after the commit of a change of an order
 *   (ShopOrder) and again by the scheduler (shop:invoices).
 * @note Law: Sections 4(8), 26-29, 42 and 45 of the Czech VAT Act (No. 235/2004 Coll.), Section 435 of the Civil Code.
 * @dependencies InvoiceSettings, InvoiceContent, InvoiceMoney, ExchangeRates, OrderTotals, ShopInvoice, ShopLog
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopInvoice;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Support\CountryVat;
use App\Apps\Shop\Support\ExchangeRates;
use App\Apps\Shop\Support\InvoiceMoney;
use App\Apps\Shop\Support\InvoiceSettings;
use App\Apps\Shop\Support\OrderTotals;
use App\Apps\Shop\Support\RateMissing;
use App\Apps\Shop\Support\Refusal;
use App\Support\Time\AppTime;
use App\Traits\LogsActivity;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Invoicing
{
    use LogsActivity;

    /** @var string Why a correction was issued. */
    public const CANCELED = 'canceled';
    public const RETURNED = 'returned';
    public const REFUNDED = 'refunded';
    public const PRICE = 'price';
    /** @var string The documents had wrong data of the customer; new ones follow. */
    public const DATA = 'data';

    /** @var array<int, string> Changes of an order that may ask for a document. */
    public const WATCHED = ['status', 'payment_status', 'final_amount', 'paid_amount', 'refunded_amount', 'amount_due', 'vat_country', 'tax_amount'];

    /**
     * @description Issues what is missing for an order, when the shop issues its documents automatically. Never throws: a document must not stop an order.
     * @param int $orderId Order.
     * @param bool $mayAsk Ask the bank for a rate that is not known (the scheduler; a customer must not wait for it).
     * @return void
     */
    public static function follow(int $orderId, bool $mayAsk = false): void
    {
        try {
            $settings = InvoiceSettings::current();
            if ($settings->isAutomatic()) {
                self::withRate(fn () => (new self())->issue($orderId, $settings, false), $mayAsk);
            }
        } catch (RateMissing) {
            // The document waits; the scheduler asks for the rate and the menu says so (InvoiceSettings::isBlocked()).
        } catch (\Throwable $e) {
            report($e);
            (new self())->logAction(request(), ShopLog::class, 'error', 'ShopInvoice', 'The document of an order could not be issued: ' . $e->getMessage(), $orderId, 'ShopOrder', ['key', 'payment', 'data', ...ShopOrder::AUDIT_MASKED]);
        }
    }

    /**
     * @description Issues what is missing for an order because somebody asks for it.
     * @param int $orderId Order.
     * @param bool $again Cancel the present documents and issue new ones - with the present data of the customer.
     * @return array<int, ShopInvoice> Issued documents.
     * @throws ValidationException The data of the company are not complete, the rate is not known, or there is nothing to issue.
     */
    public static function byHand(int $orderId, bool $again = false): array
    {
        $settings = InvoiceSettings::current();
        if ($missing = $settings->missing()) {
            throw Refusal::because('SHOP_INVOICE_INCOMPLETE', 'settings', 'The data of the company are not complete.', ['missing' => $missing]);
        }
        try {
            $issued = self::withRate(fn () => (new self())->issue($orderId, $settings, true, $again), true);
        } catch (RateMissing) {
            throw Refusal::because('SHOP_INVOICE_NO_RATE', 'rate', 'The exchange rate for the document is not known.');
        }

        return $issued ?: throw Refusal::because('SHOP_INVOICE_NOTHING', 'order', 'There is nothing to issue for this order.');
    }

    /**
     * @description Runs the issuing; when a rate is not known, asks the bank for it and tries once more.
     * @param Closure(): array<int, ShopInvoice> $issue Issuing (a transaction of its own).
     * @param bool $mayAsk Ask the bank.
     * @return array<int, ShopInvoice>
     * @throws RateMissing It is still not known.
     */
    private static function withRate(Closure $issue, bool $mayAsk): array
    {
        try {
            return $issue();
        } catch (RateMissing $missing) {
            return $mayAsk && ExchangeRates::load($missing->day) ? $issue() : throw $missing;
        }
    }

    /**
     * @description What issuing by hand would make now.
     * @param ShopOrder $order The order with its lines and documents.
     * @return string|null invoice | credit | null = nothing is missing.
     */
    public static function missingFor(ShopOrder $order): ?string
    {
        $documents = self::open($order);
        $target = self::target($order);
        $rest = self::difference($target, self::documented($documents));

        return match (true) {
            self::needsCorrection($documents, $rest) => ShopInvoice::CREDIT,
            !self::hasInvoice($documents) && $target['total'] > 0 => ShopInvoice::INVOICE,
            default => null,
        };
    }

    /**
     * @description Issues the missing documents of a locked order.
     * @param int $orderId Order.
     * @param InvoiceSettings $settings Settings.
     * @param bool $byHand Somebody asks for it: the time of the settings does not decide.
     * @param bool $again Start again with the present data.
     * @return array<int, ShopInvoice>
     */
    private function issue(int $orderId, InvoiceSettings $settings, bool $byHand, bool $again = false): array
    {
        return DB::transaction(function () use ($orderId, $settings, $byHand, $again) {
            $order = ShopOrder::withTrashed()->whereKey($orderId)->lockForUpdate()->first()?->load(['items', 'shippingMethod', 'paymentMethod', 'coupon', 'customer', 'invoices']);
            if (!$order || $order->anonymized_at) {
                return [];
            }
            $documents = self::open($order);
            if (!$byHand && $documents->isEmpty() && ($order->trashed() || !$settings->from() || $order->created_at->lt($settings->from()))) {
                return [];
            }
            if (!$byHand && !self::isComplete($order)) {
                return []; // still being stored; the scheduler comes back
            }
            $target = self::target($order);
            $issued = [];
            if ($again && $documents->isNotEmpty()) {
                $issued[] = $this->store($order, $settings, ShopInvoice::CREDIT, self::difference(['rates' => [], 'rounding' => 0.0, 'total' => 0.0], self::documented($documents)), $documents, self::DATA);
                $documents = collect();
            }
            $done = self::documented($documents);
            $rest = self::difference($target, $done);
            if (self::needsCorrection($documents, $rest)) {
                return [...$issued, $this->store($order, $settings, ShopInvoice::CREDIT, $rest, $documents, self::reason($order))];
            }
            if (self::hasInvoice($documents) || $target['total'] <= 0 || (!$byHand && self::hasEnded($order))) {
                return $issued;
            }
            $timing = $settings->timing(self::isTaxedAtHome($order));
            $paid = $order->payment_status === 'paid';
            $received = $paid ? round((float) $order->paid_amount - (float) $order->refunded_amount - $done['total'], 2) : 0.0;
            if ($byHand || self::suppliedAt($order) || ($timing === InvoiceSettings::ON_PAYMENT && $paid)) {
                $issued[] = $this->store($order, $settings, ShopInvoice::INVOICE, $rest, $documents);
            } elseif ($timing === InvoiceSettings::WITH_PAYMENT_DOCUMENTS && $received >= 0.005) {
                $issued[] = $this->store($order, $settings, ShopInvoice::PAYMENT, self::difference(self::scaled($order, round($done['total'] + $received, 2)), $done), $documents);
            }

            return $issued;
        });
    }

    /**
     * @description Stores a document with the copy of everything it says.
     * @param ShopOrder $order The locked order.
     * @param InvoiceSettings $settings Settings.
     * @param string $kind Kind of ShopInvoice.
     * @param array{rates: array<array-key, array{gross: float, base: float, vat: float}>, rounding: float, total: float} $amounts What it adds.
     * @param Collection<int, ShopInvoice> $before Documents it follows.
     * @param string|null $reason Reason of a correction.
     * @return ShopInvoice
     */
    private function store(ShopOrder $order, InvoiceSettings $settings, string $kind, array $amounts, Collection $before, ?string $reason = null): ShopInvoice
    {
        $today = AppTime::display(now(), 'Y-m-d');
        $about = self::dayOf($order, $kind, $before, $settings);
        $data = InvoiceContent::of($order, $settings, $kind, $amounts, $before, $reason, self::inCzk($order, $kind, $amounts['rates'], $before, $about));
        $invoice = ShopInvoice::create([
            'order_id'    => $order->id,
            'kind'        => $kind,
            'number'      => $settings->nextNumber($kind, substr($today, 0, 4)),
            'order_number' => $order->order_number,
            'customer'    => $data['buyer']['name'],
            'issued_on'   => $today,
            'supplied_on' => AppTime::display($about, 'Y-m-d'),
            'due_on'      => $kind === ShopInvoice::INVOICE && $data['to_pay'] > 0 ? Carbon::parse($today)->addDays((int) $settings->get('due_days'))->toDateString() : null,
            'currency'    => $order->currency,
            'total'       => $amounts['total'],
            'data'        => $data,
        ]);
        $this->logAction(request(), ShopLog::class, 'create', 'ShopInvoice', "Issued {$invoice->number} ({$kind}) for order {$order->order_number}: {$amounts['total']} {$order->currency}.", $invoice->id, 'ShopInvoice', ['key', 'payment', 'data', ...ShopOrder::AUDIT_MASKED]);

        return $invoice;
    }

    /**
     * @description The VAT of a document in another currency in CZK.
     * @param ShopOrder $order The order.
     * @param string $kind Kind of ShopInvoice.
     * @param array<array-key, array{gross: float, base: float, vat: float}> $rates What the document adds.
     * @param Collection<int, ShopInvoice> $before Documents it follows.
     * @param Carbon $day Day the document is about.
     * @return array<string, mixed>|null Null = in CZK, or not needed and not known.
     * @throws RateMissing The law asks for it (Czech VAT) and the rate is not known.
     */
    private static function inCzk(ShopOrder $order, string $kind, array $rates, Collection $before, Carbon $day): ?array
    {
        if ($order->currency === ExchangeRates::HOME) {
            return null;
        }
        if ($kind === ShopInvoice::CREDIT && $corrected = InvoiceMoney::ofCorrection($before, $rates)) {
            return $corrected;
        }
        // A correction uses the rate of the first document, also one issued before the rates were known.
        $day = $kind === ShopInvoice::CREDIT ? $before->first()->supplied_on : $day;
        $rate = ExchangeRates::for($order->currency, $day);
        if ($rate === null && self::isTaxedAtHome($order)) {
            throw new RateMissing($day);
        }

        return $rate ? InvoiceMoney::of($rate, $rates) : null;
    }

    /**
     * @description Documents of the order that hold; the ones before a correction to zero are closed.
     * @param ShopOrder $order The order.
     * @return Collection<int, ShopInvoice>
     */
    private static function open(ShopOrder $order): Collection
    {
        $open = collect();
        foreach ($order->invoices as $invoice) {
            $open->push($invoice);
            if ($invoice->kind === ShopInvoice::CREDIT && abs(round($open->sum(fn (ShopInvoice $document) => (float) $document->total), 2)) < 0.005) {
                $open = collect();
            }
        }

        return $open;
    }

    /** @description Whether the invoice itself is among the documents. */
    private static function hasInvoice(Collection $documents): bool
    {
        return $documents->contains('kind', ShopInvoice::INVOICE);
    }

    /**
     * @description Whether the issued documents say more than what is true (with the invoice among them also less).
     * @param Collection<int, ShopInvoice> $documents Documents that hold.
     * @param array{rates: array<array-key, array{gross: float, base: float, vat: float}>, rounding: float, total: float} $rest What is missing in them.
     * @return bool
     */
    private static function needsCorrection(Collection $documents, array $rest): bool
    {
        return self::hasInvoice($documents) ? $rest['rates'] || $rest['rounding'] != 0 : $documents->isNotEmpty() && $rest['total'] < 0;
    }

    /** @description Whether the lines of the order give its price. */
    private static function isComplete(ShopOrder $order): bool
    {
        return abs(array_sum(array_column(InvoiceContent::rows($order), 'total')) - (float) $order->final_amount) < 0.005;
    }

    /** @description Canceled or returned. */
    private static function hasEnded(ShopOrder $order): bool
    {
        return in_array($order->status, ShopOrder::STOCK_RELEASED_STATUSES, true);
    }

    /** @description With Czech VAT - only then a received payment has a document of its own. */
    private static function isTaxedAtHome(ShopOrder $order): bool
    {
        return !$order->without_vat && $order->vat_country === CountryVat::HOME;
    }

    /**
     * @description When the goods left for the customer (were handed over in the store).
     * @param ShopOrder $order The order with its shipping method.
     * @return Carbon|null Null = not yet.
     */
    private static function suppliedAt(ShopOrder $order): ?Carbon
    {
        return OrderProgress::isStorePickup($order) ? $order->delivered_at : $order->shipped_at;
    }

    /**
     * @description The day a document is about: of the payment, of the supply, or of the correction.
     * @param ShopOrder $order The order.
     * @param string $kind Kind of ShopInvoice.
     * @param Collection<int, ShopInvoice> $before Documents it follows.
     * @param InvoiceSettings $settings Settings.
     * @return Carbon
     */
    private static function dayOf(ShopOrder $order, string $kind, Collection $before, InvoiceSettings $settings): Carbon
    {
        $supplied = self::suppliedAt($order);
        $day = match (true) {
            $kind === ShopInvoice::CREDIT => null,
            $kind === ShopInvoice::PAYMENT => $before->isEmpty() ? $order->paid_at : null,
            // The payment has a document of its own, or the shop documents the delivery.
            $before->isNotEmpty(), $settings->timing(self::isTaxedAtHome($order)) === InvoiceSettings::ON_DELIVERY => $supplied ?? $order->paid_at,
            default => collect([$supplied, $order->paid_at])->filter()->min(),
        };

        return $day ?? now();
    }

    /** @description Reason of a correction, by what happened to the order. */
    private static function reason(ShopOrder $order): string
    {
        return match (true) {
            $order->status === 'canceled' => self::CANCELED,
            $order->status === 'returned' => self::RETURNED,
            (float) $order->refunded_amount > 0 => self::REFUNDED,
            default => self::PRICE,
        };
    }

    /**
     * @description What the documents of the order should say together now: its price less the money returned beyond it, of an order that ended only what the
     *   shop keeps.
     * @param ShopOrder $order The order with its lines.
     * @return array{rates: array<array-key, array{gross: float, base: float, vat: float}>, rounding: float, total: float}
     */
    private static function target(ShopOrder $order): array
    {
        $due = (float) $order->amount_due;
        $total = in_array($order->payment_status, ['paid', 'refunded'], true)
            ? (float) $order->paid_amount - (float) $order->refunded_amount + (self::hasEnded($order) ? min(0, $due) : $due)
            : (self::hasEnded($order) ? 0.0 : (float) $order->final_amount);

        return self::scaled($order, round(max(0.0, $total), 2));
    }

    /**
     * @description The price of the order by VAT rate, or a part of it split in the same way.
     * @param ShopOrder $order The order with its lines.
     * @param float $total Amount with VAT.
     * @return array{rates: array<array-key, array{gross: float, base: float, vat: float}>, rounding: float, total: float}
     */
    private static function scaled(ShopOrder $order, float $total): array
    {
        if ($total <= 0) {
            return ['rates' => [], 'rounding' => 0.0, 'total' => 0.0];
        }
        $gross = [];
        foreach (InvoiceContent::rows($order) as $row) {
            if ($row['rate'] !== null) {
                $gross[(string) $row['rate']] = round(($gross[(string) $row['rate']] ?? 0) + $row['total'], 2);
            }
        }
        krsort($gross, SORT_NUMERIC);
        $rounding = (float) $order->rounding_amount;
        // A part of the price, or an old order whose lines do not give its price.
        if (abs($total - $rounding - array_sum($gross)) >= 0.005) {
            $gross = OrderTotals::split($total - $rounding, $gross);
        }
        $rates = [];
        foreach ($gross as $rate => $price) {
            $rates[$rate] = ['gross' => $price] + OrderTotals::inside($price, (float) $rate);
        }

        return ['rates' => $rates, 'rounding' => $rounding, 'total' => $total];
    }

    /**
     * @description What the issued documents say together.
     * @param Collection<int, ShopInvoice> $documents Documents.
     * @return array{rates: array<array-key, array{gross: float, base: float, vat: float}>, rounding: float, total: float}
     */
    private static function documented(Collection $documents): array
    {
        $sum = ['rates' => [], 'rounding' => 0.0, 'total' => 0.0];
        foreach ($documents as $document) {
            foreach ($document->data['vat'] as $row) {
                foreach (['gross', 'base', 'vat'] as $part) {
                    $sum['rates'][(string) $row['rate']][$part] = round(($sum['rates'][(string) $row['rate']][$part] ?? 0) + $row[$part], 2);
                }
            }
            $sum['rounding'] = round($sum['rounding'] + $document->data['rounding'], 2);
            $sum['total'] = round($sum['total'] + (float) $document->total, 2);
        }

        return $sum;
    }

    /**
     * @description What has to be added to the second amounts to get the first ones.
     * @param array{rates: array<array-key, array{gross: float, base: float, vat: float}>, rounding: float, total: float} $target Wanted.
     * @param array{rates: array<array-key, array{gross: float, base: float, vat: float}>, rounding: float, total: float} $done Present.
     * @return array{rates: array<array-key, array{gross: float, base: float, vat: float}>, rounding: float, total: float} Rates without a change are left out.
     */
    private static function difference(array $target, array $done): array
    {
        $rates = [];
        foreach (array_unique([...array_keys($target['rates']), ...array_keys($done['rates'])]) as $rate) {
            foreach (['gross', 'base', 'vat'] as $part) {
                // + 0.0: never "-0".
                $rates[$rate][$part] = round(($target['rates'][$rate][$part] ?? 0) - ($done['rates'][$rate][$part] ?? 0), 2) + 0.0;
            }
        }

        return [
            'rates'    => array_filter($rates, fn (array $row) => $row['gross'] != 0 || $row['vat'] != 0),
            'rounding' => round($target['rounding'] - $done['rounding'], 2) + 0.0,
            'total'    => round($target['total'] - $done['total'], 2) + 0.0,
        ];
    }
}
