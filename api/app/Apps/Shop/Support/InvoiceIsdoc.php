<?php

/**
 * @file InvoiceIsdoc.php
 * @path app/Apps/Shop/Support/InvoiceIsdoc.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description An issued document in ISDOC 6.0.2, the Czech format of electronic invoices that accounting programs load.
 * @note Amounts are in CZK; a document in another currency has them in both (elements …Curr). A correction has negative prices and refers to the
 *   documents it corrects.
 * @dependencies ShopInvoice, InvoiceTexts, InvoiceMoney; schema isdoc-invoice-6.0.2.xsd (tests/Apps/Shop/fixtures)
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopInvoice;
use App\Apps\Shop\Models\ShopPaymentMethod;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Collection;
use Ramsey\Uuid\Uuid;

final class InvoiceIsdoc
{
    /** @var string */
    private const NS = 'http://isdoc.cz/namespace/2013';

    /** @var int The VAT is counted from the price with it. */
    private const VAT_FROM_GROSS = 1;

    private readonly DOMDocument $xml;
    /** @var array<string, mixed> */
    private readonly array $d;
    /** @var array<string, string> */
    private readonly array $l;
    private readonly bool $isForeign;
    /** @var Collection<int, ShopInvoice> Documents before it. */
    private readonly Collection $before;

    private function __construct(private readonly ShopInvoice $invoice)
    {
        $this->d = $invoice->data;
        $this->l = InvoiceTexts::in('cz');
        $this->isForeign = $invoice->currency !== ExchangeRates::HOME;
        $this->before = $this->d['before'] ? ShopInvoice::where('order_id', $invoice->order_id)->whereIn('number', array_column($this->d['before'], 'number'))->orderBy('id')->get() : collect();
        $this->xml = new DOMDocument('1.0', 'UTF-8');
        $this->xml->formatOutput = true;
    }

    /**
     * @description The document as ISDOC.
     * @param ShopInvoice $invoice Stored document.
     * @return string|null XML; null = it is in another currency and its rate is not known.
     */
    public static function render(ShopInvoice $invoice): ?string
    {
        return $invoice->currency !== ExchangeRates::HOME && empty($invoice->data['czk']) ? null : (new self($invoice))->build();
    }

    /** @description File name of the document. */
    public static function fileName(ShopInvoice $invoice): string
    {
        return preg_replace('/\.pdf$/', '.isdoc', $invoice->fileName());
    }

    /** @description The whole document in the order of the schema. */
    private function build(): string
    {
        $vat = !$this->d['without_vat'];
        $isInvoice = $this->invoice->kind === ShopInvoice::INVOICE;
        $root = $this->xml->appendChild($this->xml->createElementNS(self::NS, 'Invoice'));
        $root->setAttribute('version', '6.0.2');
        $this->fill($root, [
            'DocumentType' => $this->type(),
            'ID'           => $this->invoice->number,
            'UUID'         => self::uuid($this->invoice),
            'IssueDate'    => $this->invoice->issued_on->toDateString(),
            'TaxPointDate' => $vat ? $this->invoice->supplied_on->toDateString() : null,
            'VATApplicable' => $vat ? 'true' : 'false',
            // The customer agreed by placing the order.
            'ElectronicPossibilityAgreementReference' => "{$this->l['order']} {$this->d['order_number']}",
            'Note'         => trim(implode(' ', array_filter([
                $this->d['reason'] ? "{$this->l['reason']}: {$this->l['reason_' . $this->d['reason']]}." : null,
                $this->d['oss_country'] ? str_replace('{country}', $this->d['oss_country'], $this->l['oss']) : null, $this->d['note'],
            ]))) ?: null,
            'LocalCurrencyCode'   => ExchangeRates::HOME,
            'ForeignCurrencyCode' => $this->isForeign ? $this->invoice->currency : null,
            'CurrRate'    => $this->isForeign ? (string) $this->d['czk']['rate'] : 1,
            'RefCurrRate' => 1,
            'AccountingSupplierParty' => ['Party' => $this->seller()],
            'AccountingCustomerParty' => ['Party' => $this->buyer()],
            'OrderReferences' => ['OrderReference' => ['SalesOrderID' => $this->d['order_number']]],
        ]);
        if ($this->invoice->kind === ShopInvoice::CREDIT) {
            $this->fill($root, ['OriginalDocumentReferences' => array_map(fn (ShopInvoice $document) => ['OriginalDocumentReference' => [
                'ID' => $document->number, 'IssueDate' => $document->issued_on->toDateString(), 'UUID' => self::uuid($document),
            ]], $this->before->all())]);
        }
        $this->fill($root, ['InvoiceLines' => $this->lines()]);
        if ($isInvoice && $deposits = $this->deposits()) {
            $this->fill($root, ['TaxedDeposits' => $deposits]);
        }
        $this->fill($root, ['TaxTotal' => $this->taxTotal(), 'LegalMonetaryTotal' => $this->total(), 'PaymentMeans' => $this->payment()]);

        return $this->xml->saveXML();
    }

    /** @description Type of the document in the list of ISDOC. */
    private function type(): int
    {
        return match (true) {
            $this->invoice->kind === ShopInvoice::INVOICE => 1,
            $this->invoice->kind === ShopInvoice::PAYMENT => 5,
            (float) $this->invoice->total > 0 => 3,
            $this->before->contains('kind', ShopInvoice::INVOICE) => 2,
            default => 6,
        };
    }

    /** @description The seller. @return array<string, mixed> */
    private function seller(): array
    {
        $seller = $this->d['seller'];
        $lines = preg_split('/\R|,\s*/', trim((string) $seller['address']));
        // "110 00 Praha" anywhere but in the first line; an address written another way stays whole in the street.
        $city = collect($lines)->slice(1)->first(fn (string $line) => preg_match('/^\d{3} ?\d{2}\s+\S/', $line));

        return $this->party([
            'address' => $city ? $lines[0] : implode(', ', $lines), 'postal_code' => $city ? substr(preg_replace('/^(\d{3}) ?(\d{2}).*/s', '$1$2', $city), 0, 5) : '',
            'city' => $city ? preg_replace('/^\d{3} ?\d{2}\s+/', '', $city) : '', 'country' => 'CZ',
        ] + $seller, $seller['register']);
    }

    /** @description The customer. @return array<string, mixed> */
    private function buyer(): array
    {
        return $this->party($this->d['buyer']);
    }

    /**
     * @description A company or a person.
     * @param array<string, ?string> $who name, ico, dic, address, city, postal_code, country, email, phone, person.
     * @param string|null $register Entry in the register.
     * @return array<string, mixed>
     */
    private function party(array $who, ?string $register = null): array
    {
        // "Dlouhá 5/12a": the number is the last word that starts with a digit.
        preg_match('/^(.*?)[\s,]+(\d\S*)$/su', trim((string) ($who['address'] ?? '')), $street);
        $country = $who['country'] ?? 'CZ' ?: 'CZ';
        $contact = array_filter(['Name' => $who['person'] ?? null, 'Telephone' => $who['phone'] ?? null, 'ElectronicMail' => $who['email'] ?? null]);

        return [
            'PartyIdentification' => ['ID' => (string) ($who['ico'] ?? '')],
            'PartyName' => ['Name' => (string) ($who['name'] ?? '')],
            'PostalAddress' => [
                'StreetName' => $street[1] ?? (string) ($who['address'] ?? ''), 'BuildingNumber' => $street[2] ?? '', 'CityName' => (string) ($who['city'] ?? ''), 'PostalZone' => (string) ($who['postal_code'] ?? ''),
                'Country' => ['IdentificationCode' => $country, 'Name' => DeliveryCountries::name($country, 'cz')],
            ],
            'PartyTaxScheme' => ($who['dic'] ?? null) ? ['CompanyID' => $who['dic'], 'TaxScheme' => 'VAT'] : null,
            'RegisterIdentification' => $register ? ['Preformatted' => $register] : null,
            'Contact' => $contact ?: null,
        ];
    }

    /** @description Lines: the goods of an invoice, one line for a VAT rate of the others. The rounding belongs to the total. @return array<int, array<string, mixed>> */
    private function lines(): array
    {
        $rows = [];
        if ($this->invoice->kind === ShopInvoice::INVOICE) {
            foreach ($this->d['rows'] as $row) {
                if ($row['rate'] !== null) {
                    $rows[] = $row + ['text' => InvoiceTexts::line($row, $this->l)];
                }
            }
        } else {
            $text = $this->invoice->kind === ShopInvoice::PAYMENT ? str_replace('{order}', $this->d['order_number'], $this->l['received'])
                : $this->l['reason_' . $this->d['reason']] . ' (' . implode(', ', array_column($this->d['before'], 'number')) . ')';
            foreach ($this->d['vat'] ?: [['rate' => 0.0, 'base' => 0.0, 'gross' => 0.0]] as $row) {
                $rows[] = ['text' => $text, 'quantity' => 1, 'rate' => $row['rate'], 'net' => $row['base'], 'total' => $row['gross'], 'unit_net' => $row['base'], 'unit' => $row['gross']];
            }
        }

        return array_map(fn (array $row, int $i) => ['InvoiceLine' => ['ID' => $i + 1, 'InvoicedQuantity' => $row['quantity']]
            + $this->amount('LineExtensionAmount', $row['net'])
            + $this->amount('LineExtensionAmountTaxInclusive', $row['total'])
            + ['LineExtensionTaxAmount' => self::number($this->local($row['total']) - $this->local($row['net'])),
                'UnitPrice' => self::number($this->local($row['unit_net'])), 'UnitPriceTaxInclusive' => self::number($this->local($row['unit'])),
                'ClassifiedTaxCategory' => $this->category($row['rate']), 'Item' => ['Description' => $row['text']]]], $rows, array_keys($rows));
    }

    /** @description Documents about received payments the invoice takes off. @return array<int, array<string, mixed>> */
    private function deposits(): array
    {
        $rows = [];
        foreach ($this->before as $document) {
            $local = $this->localRows($document);
            foreach ($document->data['vat'] as $i => $row) {
                $rows[] = ['TaxedDeposit' => ['ID' => $document->number, 'VariableSymbol' => substr(preg_replace('/\D/', '', $this->d['order_number']), -10)]
                    + $this->amount('TaxableDepositAmount', $row['base'], $local[$i]['base']) + $this->amount('TaxInclusiveDepositAmount', $row['gross'], $local[$i]['gross'])
                    + ['ClassifiedTaxCategory' => $this->category($row['rate'])]];
            }
        }

        return $rows;
    }

    /** @description VAT by rate: the whole price, what the documents before have, and the rest. @return array<int, array<string, mixed>> */
    private function taxTotal(): array
    {
        $rows = [];
        foreach ($this->sums() as $rate => $sum) {
            $row = [];
            foreach (['' => ['done', 'rest'], 'AlreadyClaimed' => ['done'], 'Difference' => ['rest']] as $prefix => $parts) {
                foreach (['TaxableAmount' => 'base', 'TaxAmount' => 'vat', 'TaxInclusiveAmount' => 'gross'] as $name => $part) {
                    $row += $this->amount($prefix . $name, array_sum(array_map(fn (string $p) => $sum[$p][$part], $parts)), array_sum(array_map(fn (string $p) => $sum[$p . '_czk'][$part], $parts)));
                }
            }
            $rows[] = ['TaxSubTotal' => $row + ['TaxCategory' => ['Percent' => self::number((float) $rate), 'VATApplicable' => $this->d['without_vat'] ? 'false' : 'true']]];
        }
        $rest = $this->sum('rest', 'vat');

        return [...$rows, $this->amount('TaxAmount', $rest, $this->sum('rest_czk', 'vat'))];
    }

    /** @description Totals of the document. @return array<string, mixed> */
    private function total(): array
    {
        $row = [];
        foreach (['' => ['done', 'rest'], 'AlreadyClaimed' => ['done'], 'Difference' => ['rest']] as $prefix => $parts) {
            foreach (['TaxExclusiveAmount' => 'base', 'TaxInclusiveAmount' => 'gross'] as $name => $part) {
                $row += $this->amount($prefix . $name, array_sum(array_map(fn (string $p) => $this->sum($p, $part), $parts)), array_sum(array_map(fn (string $p) => $this->sum($p . '_czk', $part), $parts)), true);
            }
        }
        $rounding = (float) $this->d['rounding'];
        $row += $this->amount('PayableRoundingAmount', $rounding, null, true) + $this->amount('PaidDepositsAmount', 0.0, null, true);

        return $row + $this->amount('PayableAmount', (float) $this->invoice->total, $this->sum('rest_czk', 'gross') + $this->local($rounding), true);
    }

    /** @description How it is paid. @return array<string, mixed> */
    private function payment(): array
    {
        $code = $this->d['payment_code'] ?? null;
        $bank = $this->d['bank'];
        [$account, $bankCode] = explode('/', ($bank['label_account'] ?? '') . '/');

        return ['Payment' => [
            'PaidAmount' => self::number($this->sum('rest_czk', 'gross') + $this->local((float) $this->d['rounding'])),
            'PaymentMeansCode' => match (true) {
                $code === ShopPaymentMethod::CASH_ON_DELIVERY => 50,
                $code === ShopPaymentMethod::CASH => 10,
                in_array($code, ShopPaymentMethod::ONLINE_CODES, true) => 48,
                default => 42,
            },
            'Details' => $bank && $this->invoice->due_on ? [
                'PaymentDueDate' => $this->invoice->due_on->toDateString(), 'ID' => $account, 'BankCode' => $bankCode, 'Name' => '', 'IBAN' => str_replace(' ', '', $bank['label_iban'] ?? ''), 'BIC' => $bank['label_swift'] ?? '',
                'VariableSymbol' => $bank['label_variable_symbol'] ?? null,
            ] : null,
        ]];
    }

    /**
     * @description Amounts by VAT rate: what the documents before an invoice have (done) and what this one adds (rest), in the currency and in CZK.
     * @return array<string, array<string, array{base: float, vat: float, gross: float}>>
     */
    private function sums(): array
    {
        $zero = ['base' => 0.0, 'vat' => 0.0, 'gross' => 0.0];
        $sums = [];
        $documents = [[$this->invoice, 'rest'], ...($this->invoice->kind === ShopInvoice::INVOICE ? $this->before->map(fn (ShopInvoice $document) => [$document, 'done'])->all() : [])];
        foreach ($documents as [$document, $side]) {
            $local = $this->localRows($document);
            foreach ($document->data['vat'] as $i => $row) {
                $rate = (string) $row['rate'];
                $sums[$rate] ??= ['done' => $zero, 'rest' => $zero, 'done_czk' => $zero, 'rest_czk' => $zero];
                foreach (array_keys($zero) as $part) {
                    $sums[$rate][$side][$part] += $row[$part];
                    $sums[$rate][$side . '_czk'][$part] += $local[$i][$part];
                }
            }
        }

        return $sums ?: ['0' => ['done' => $zero, 'rest' => $zero, 'done_czk' => $zero, 'rest_czk' => $zero]];
    }

    /** @description One amount of sums() for all rates together. */
    private function sum(string $side, string $part): float
    {
        return array_sum(array_map(fn (array $sum) => $sum[$side][$part], $this->sums()));
    }

    /** @description VAT rows of a document in CZK. @return array<int, array{base: float, vat: float, gross: float}> */
    private function localRows(ShopInvoice $document): array
    {
        return $this->isForeign ? ($document->data['czk']['vat'] ?? array_map(fn (array $row) => InvoiceMoney::inCzk($row, (float) $this->d['czk']['rate']), $document->data['vat'])) : $document->data['vat'];
    }

    /** @description An amount in CZK. */
    private function local(float $amount): float
    {
        return $this->isForeign ? round($amount * (float) $this->d['czk']['rate'], 2) : round($amount, 2);
    }

    /**
     * @description An amount; a document in another currency must have it in both.
     * @param string $name Element.
     * @param float $amount In the currency of the document.
     * @param float|null $local In CZK, null = by the rate.
     * @param bool $localFirst Totals have CZK first, the others the other way round.
     * @return array<string, string>
     */
    private function amount(string $name, float $amount, ?float $local = null, bool $localFirst = false): array
    {
        $home = [$name => self::number($this->isForeign ? $local ?? $this->local($amount) : $amount)];
        $foreign = $this->isForeign ? [$name . 'Curr' => self::number($amount)] : [];

        return $localFirst ? $home + $foreign : $foreign + $home;
    }

    /** @description VAT of a line. @return array<string, mixed> */
    private function category(float $rate): array
    {
        return ['Percent' => self::number($rate), 'VATCalculationMethod' => self::VAT_FROM_GROSS, 'VATApplicable' => $this->d['without_vat'] ? 'false' : 'true'];
    }

    /** @description "12.50"; never "-0.00". */
    private static function number(float $value): string
    {
        return number_format(round($value, 2) + 0.0, 2, '.', '');
    }

    /** @description The same id of a document whenever it is written. */
    private static function uuid(ShopInvoice $invoice): string
    {
        return strtoupper(Uuid::uuid5(Uuid::NAMESPACE_URL, config('app.url') . '/shop/invoices/' . $invoice->id)->toString());
    }

    /**
     * @description Writes elements: name => value or children; a list of such arrays repeats them; null is left out.
     * @param DOMElement $parent Element.
     * @param array<array-key, mixed> $children Content.
     * @return void
     */
    private function fill(DOMElement $parent, array $children): void
    {
        foreach ($children as $name => $value) {
            if (is_int($name)) {
                $this->fill($parent, $value);
            } elseif ($value !== null) {
                $element = $parent->appendChild($this->xml->createElementNS(self::NS, $name));
                // Characters XML does not know (of a name typed by a customer) would make the file unreadable.
                is_array($value) ? $this->fill($element, $value) : $element->appendChild($this->xml->createTextNode(preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) $value)));
            }
        }
    }
}
