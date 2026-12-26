<?php

/**
 * @file InvoiceSettings.php
 * @path app/Apps/Shop/Support/InvoiceSettings.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description How the e-shop issues its invoices (shop_site_settings.invoicing): by itself or by hand, when, how they are numbered and what is printed on them.
 *   Everything has a default, so an e-shop only fills in its register entry and switches the invoices on.
 * @dependencies ShopSiteSetting, SiteSetting (the company), NumberSeries
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopInvoice;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Services\Accounting\Accounting;
use App\Models\Legal\SiteSetting;
use Illuminate\Support\Facades\DB;

final class InvoiceSettings
{
    /** @var string One invoice as soon as the order is paid; an order paid at the handover gets it when it is sent. */
    public const ON_PAYMENT = 'payment';
    /** @var string One invoice when the goods leave (are handed over in the store). */
    public const ON_DELIVERY = 'delivery';
    /** @var string A document about the received payment and the invoice when the goods leave - what the Czech VAT Act asks of a VAT payer. */
    public const WITH_PAYMENT_DOCUMENTS = 'payment_documents';

    /** @var array<int, string> */
    public const TIMINGS = [self::ON_PAYMENT, self::ON_DELIVERY, self::WITH_PAYMENT_DOCUMENTS];

    /** @var array<string, mixed> timing null = by the VAT registration of the seller. */
    public const DEFAULTS = [
        'auto'      => false,
        'timing'    => null,
        'send'      => true,
        'prefixes'  => [ShopInvoice::INVOICE => 'FV', ShopInvoice::PAYMENT => 'DP', ShopInvoice::CREDIT => 'OD'],
        'digits'    => 4,
        'due_days'  => 14,
        'register'  => null,
        'issued_by' => null,
        'note'      => null,
        'show_logo' => true,
        // Accounting program the documents go to (Services/Accounting), null = none.
        'accounting' => null,
    ];

    /** @var array<string, mixed> */
    private readonly array $values;

    public readonly bool $vatPayer;

    /**
     * @param ShopSiteSetting|null $row The settings of the e-shop.
     */
    public function __construct(private readonly ?ShopSiteSetting $row)
    {
        $stored = array_intersect_key($row?->invoicing ?? [], self::DEFAULTS);
        // A program that is not connected any more.
        if (!in_array($stored['accounting'] ?? null, Accounting::keys(), true)) {
            unset($stored['accounting']);
        }
        $this->values = ['prefixes' => ($stored['prefixes'] ?? []) + self::DEFAULTS['prefixes']] + $stored + self::DEFAULTS;
        $this->vatPayer = (bool) ($row->is_vat_payer ?? true);
    }

    /** @description The present settings. */
    public static function current(): self
    {
        return new self(ShopSiteSetting::first());
    }

    /** @description A value of DEFAULTS. */
    public function get(string $key): mixed
    {
        return $this->values[$key];
    }

    /** @description Whether the documents are issued by themselves. */
    public function isAutomatic(): bool
    {
        return $this->values['auto'] && ShopFeatures::on(ShopFeatures::INVOICES) && $this->missing() === [];
    }

    /** @description A VAT payer sells in another currency and the rate of today is not known. */
    private function waitsForRates(): bool
    {
        return $this->vatPayer && collect(ExchangeRates::foreign())->contains(fn (string $currency) => ExchangeRates::for($currency, now()) === null);
    }

    /** @description Switched on, but something the law requires is missing, so nothing is issued. */
    public function isBlocked(): bool
    {
        return $this->values['auto'] && ShopFeatures::on(ShopFeatures::INVOICES) && ($this->missing() !== [] || $this->waitsForRates());
    }

    /** @description Whether the documents go to the customers by e-mail. */
    public function sends(): bool
    {
        return (bool) $this->values['send'];
    }

    /** @description Documents from this moment are sent by themselves; the older ones were issued while the sending was off. Null = no limit. */
    public function sendsFrom(): ?\Illuminate\Support\Carbon
    {
        $from = $this->row?->invoicing['send_from'] ?? null;

        return $from ? \Illuminate\Support\Carbon::parse($from) : null;
    }

    /**
     * @description When the documents of an order are issued.
     * @param bool $vat Whether the order is with Czech VAT - only then the payment has a document of its own.
     * @return string One of TIMINGS.
     */
    public function timing(bool $vat): string
    {
        $timing = $this->values['timing'] ?? ($this->vatPayer ? self::WITH_PAYMENT_DOCUMENTS : self::ON_PAYMENT);

        return $timing === self::WITH_PAYMENT_DOCUMENTS && !$vat ? self::ON_PAYMENT : $timing;
    }

    /**
     * @description What the seller has to fill in before anything can be issued.
     * @return array<int, string> company_name, address, ico, dic (in the company profile), register (here).
     */
    public function missing(): array
    {
        $company = SiteSetting::first();
        $values = ['company_name' => $company?->company_name, 'address' => $company?->address, 'ico' => $company?->ico, 'register' => $this->values['register']]
            + ($this->vatPayer ? ['dic' => $company?->dic] : []);

        return array_keys(array_filter($values, fn ($value) => trim((string) $value) === ''));
    }

    /**
     * @description Number of the next document; it is used up only with the transaction around.
     * @param string $kind Kind of ShopInvoice.
     * @param string $year Year of the document.
     * @return string "FV20260001".
     */
    public function nextNumber(string $kind, string $year): string
    {
        return $this->numberOf($kind, $year, NumberSeries::next(self::series($kind, $year)));
    }

    /**
     * @description The number as it will be printed.
     * @param string $kind Kind of ShopInvoice.
     * @param string $year Year.
     * @param int $value Order in the series.
     * @return string
     */
    public function numberOf(string $kind, string $year, int $value): string
    {
        return $this->values['prefixes'][$kind] . $year . str_pad((string) $value, (int) $this->values['digits'], '0', STR_PAD_LEFT);
    }

    /**
     * @description Order in the series the next document gets.
     * @param string $year Year.
     * @return array<string, int> Kind => number.
     */
    public static function next(string $year): array
    {
        $used = DB::table('shop_number_series')->whereIn('name', array_map(fn (string $kind) => self::series($kind, $year), ShopInvoice::KINDS))->pluck('value', 'name');

        return collect(ShopInvoice::KINDS)->mapWithKeys(fn (string $kind) => [$kind => (int) ($used[self::series($kind, $year)] ?? 0) + 1])->all();
    }

    /**
     * @description Moves a series forward: the shop goes on after the invoices of another program. A series never goes back, a number would repeat.
     * @param array<string, int> $next Kind => number of the next document.
     * @param string $year Year.
     * @return void
     */
    public static function continueFrom(array $next, string $year): void
    {
        foreach (array_intersect_key($next, array_flip(ShopInvoice::KINDS)) as $kind => $value) {
            if ($value > (self::next($year)[$kind])) {
                DB::table('shop_number_series')->upsert([['name' => self::series($kind, $year), 'value' => $value - 1]], ['name'], ['value']);
            }
        }
    }

    /** @description Name of the series of a kind and a year. */
    private static function series(string $kind, string $year): string
    {
        return "invoice:{$kind}:{$year}";
    }

    /** @description The settings for the administration. @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->values;
    }

    /** @description Orders from this moment get their documents by themselves. */
    public function from(): ?\Illuminate\Support\Carbon
    {
        return $this->row?->invoicing_from;
    }
}
