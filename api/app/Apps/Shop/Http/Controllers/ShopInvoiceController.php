<?php

/**
 * @file ShopInvoiceController.php
 * @path app/Apps/Shop/Http/Controllers/ShopInvoiceController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Invoices of the e-shop: the list, the PDF, sending again, issuing by hand, the export for the accountant and the settings. A document is never changed or deleted.
 * @dependencies Invoicing, InvoiceDelivery, InvoicePdf, InvoiceExport, InvoiceSettings, ExchangeRates, Accounting
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Apps\Shop\Http\Resources\ShopInvoiceResource;
use App\Apps\Shop\Models\ShopInvoice;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Services\Accounting\Accounting;
use App\Apps\Shop\Services\InvoiceDelivery;
use App\Apps\Shop\Services\InvoiceExport;
use App\Apps\Shop\Services\Invoicing;
use App\Apps\Shop\Support\ExchangeRates;
use App\Apps\Shop\Support\InvoicePdf;
use App\Apps\Shop\Support\InvoiceSample;
use App\Apps\Shop\Support\InvoiceSettings;
use App\Apps\Shop\Support\Refusal;
use App\Apps\Shop\Support\WarehouseAccess;
use App\Http\Controllers\Controller;
use App\Support\Database\Like;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;
use App\Support\Http\PerPage;
use App\Support\Http\RequestText;
use App\Support\Time\AppTime;
use App\Traits\AppliesSafeSorting;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * @description /api/shop/invoices and /api/shop/orders/{id}/invoices.
 */
class ShopInvoiceController extends Controller
{
    use AppliesSafeSorting;
    use LogsActivity;

    /** @description Fields of the filter builder. @return array<string, ListField> */
    private function filterFields(): array
    {
        return [
            'id'           => ListField::number('id'),
            'number'       => ListField::text('number'),
            'kind'         => ListField::choice('kind', ShopInvoice::KINDS),
            'order_number' => ListField::text('order_number'),
            'customer'     => ListField::text('customer'),
            'issued_on'    => ListField::installationDay('issued_on'),
            'total'        => ListField::number('total'),
            'currency'     => ListField::text('currency'),
            'created_at'   => ListField::date('created_at'),
        ];
    }

    /**
     * @description The documents the account may see: one limited to some warehouses only those of its orders.
     * @param Request $request Request.
     * @return Builder
     */
    private function visible(Request $request): Builder
    {
        $places = WarehouseAccess::references($request);

        return ShopInvoice::query()->when($places !== null, fn (Builder $query) => $query->whereIn('order_id', ShopOrder::withTrashed()->inWarehouses($places)->select('shop_orders.id')));
    }

    /**
     * @description List of the documents, newest first.
     * @param Request $request search, filters, sorting, paging, no_pagination (export).
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $query = $this->visible($request);
        if ($search = RequestText::of($request, 'search')) {
            $query->where(fn ($q) => collect(['number', 'order_number', 'customer'])
                ->each(fn ($column) => $q->orWhereRaw(Like::sql($column), [Like::pattern($search)])));
        }
        ListFilter::apply($query, $request, $this->filterFields());
        $this->applySorting($query, $request, 'id', 'desc');

        return $request->boolean('no_pagination')
            ? $this->respond(ShopInvoiceResource::collection($query->get()))
            : $this->respondPaginated($query->paginate(PerPage::of($request)), ShopInvoiceResource::class);
    }

    /**
     * @description A document.
     * @param Request $request Request.
     * @param int $id Id.
     * @return JsonResponse 200 | 404.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        return $this->respond(new ShopInvoiceResource($this->visible($request)->findOrFail($id)));
    }

    /**
     * @description The PDF of a document.
     * @param Request $request Request.
     * @param int $id Id.
     * @return Response 200 application/pdf | 404.
     */
    public function pdf(Request $request, int $id): Response
    {
        $invoice = $this->visible($request)->findOrFail($id);

        return self::file(InvoicePdf::render($invoice), $invoice->fileName());
    }

    /**
     * @description Sends a document to the customer (again).
     * @param Request $request Request.
     * @param int $id Id.
     * @return JsonResponse 200 | 404 | 422 the order has no e-mail address.
     */
    public function send(Request $request, int $id): JsonResponse
    {
        $invoice = $this->visible($request)->with('order')->findOrFail($id);
        if ($invoice->order->anonymized_at || !InvoiceDelivery::send($invoice->order, [$invoice->id])) {
            throw Refusal::because('SHOP_INVOICE_NO_EMAIL', 'email', 'The order has no e-mail address.');
        }
        $this->logAction($request, ShopLog::class, 'update', 'ShopInvoice', "Sent {$invoice->number} to the customer.", $invoice->id, 'ShopInvoice');

        return $this->respond(new ShopInvoiceResource($invoice->fresh()));
    }

    /**
     * @description Issues what is missing for an order, or cancels its documents and issues new ones with the present data.
     * @param Request $request {again?: true}.
     * @param int $id Order id.
     * @return JsonResponse 201 issued documents | 404 | 422 SHOP_INVOICE_INCOMPLETE {missing}, SHOP_INVOICE_NO_RATE, SHOP_INVOICE_NOTHING.
     */
    public function issue(Request $request, int $id): JsonResponse
    {
        $request->validate(['again' => 'sometimes|boolean']);
        ShopOrder::withTrashed()->findOrFail($id);

        return $this->respond(ShopInvoiceResource::collection(Invoicing::byHand($id, $request->boolean('again'))), 201);
    }

    /**
     * @description Settings of the invoices, what the company still has to fill in and the numbers that come next.
     * @return JsonResponse 200 {settings, vat_payer, missing, next, year, automatic_from, rates: [{currency, rate, published}]}.
     */
    public function settings(): JsonResponse
    {
        $settings = InvoiceSettings::current();
        $year = AppTime::display(now(), 'Y');

        return $this->respond([
            'settings'  => $settings->toArray(),
            'vat_payer' => $settings->vatPayer,
            'missing'   => $settings->missing(),
            'next'      => InvoiceSettings::next($year),
            'year'      => $year,
            'automatic_from' => $settings->get('auto') ? AppTime::api($settings->from()) : null,
            // Currencies the shop sells in, with the rate a document of today gets.
            'rates'     => array_map(fn (string $currency) => ['currency' => $currency] + (ExchangeRates::for($currency, now()) ?? ['rate' => null, 'published' => null]), ExchangeRates::foreign()),
        ]);
    }

    /**
     * @description Saves the settings. Documents already issued do not change.
     * @param Request $request InvoiceSettings::DEFAULTS, next? {kind: number the series goes on with}.
     * @return JsonResponse 200 settings() | 422 SHOP_INVOICE_INCOMPLETE = it cannot be switched on yet.
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $year = AppTime::display(now(), 'Y');
        $data = $request->validate([
            'auto'       => 'required|boolean',
            'timing'     => ['present', 'nullable', Rule::in(InvoiceSettings::TIMINGS)],
            'send'       => 'required|boolean',
            'prefixes'   => 'required|array:' . implode(',', ShopInvoice::KINDS),
            // Different prefixes: the numbers of two kinds must never be the same.
            'prefixes.*' => ['required', 'string', 'distinct:ignore_case', 'regex:/^[A-Za-z][A-Za-z0-9\/-]{0,9}$/'],
            'digits'     => 'required|integer|between:3,8',
            'due_days'   => 'required|integer|between:0,365',
            'register'   => 'present|nullable|string|max:300',
            'issued_by'  => 'present|nullable|string|max:100',
            'note'       => 'present|nullable|string|max:1000',
            'show_logo'  => 'required|boolean',
            'accounting' => ['sometimes', 'nullable', Rule::in(Accounting::keys())],
            'next'       => 'sometimes|array:' . implode(',', ShopInvoice::KINDS),
            'next.*'     => 'integer|between:1,99999999',
        ]);
        $next = $data['next'] ?? [];
        unset($data['next']);
        DB::transaction(function () use ($data, $next, $year): void {
            $row = ShopSiteSetting::lockForUpdate()->first() ?? new ShopSiteSetting(['is_shop_active' => true]);
            $started = !($row->invoicing['auto'] ?? false) && $data['auto'];
            // The same with the e-mails: customers must not get documents issued long ago while the sending was off.
            $isSendingAgain = $data['send'] && !($row->invoicing['send'] ?? InvoiceSettings::DEFAULTS['send']);
            $data['send_from'] = $isSendingAgain ? now()->toIso8601String() : ($row->invoicing['send_from'] ?? null);
            // Only orders from now on: the older ones may have an invoice from elsewhere.
            // The same with the accounting: what is older is in an export.
            $isHandedOver = ($data['accounting'] ?? null) && ($row->invoicing['accounting'] ?? null) !== $data['accounting'];
            $row->fill(['invoicing' => $data] + ($started ? ['invoicing_from' => now()] : []) + ($isHandedOver ? ['accounting_from' => now()] : []))->save();
            if ($data['auto'] && $missing = InvoiceSettings::current()->missing()) {
                throw Refusal::because('SHOP_INVOICE_INCOMPLETE', 'auto', 'The data of the company are not complete.', ['missing' => $missing]);
            }
            InvoiceSettings::continueFrom(array_map('intval', $next), $year);
        });
        ExchangeRates::refresh();
        $this->logAction($request, ShopLog::class, 'update', 'ShopInvoice', 'Updated the settings of the invoices: ' . ($data['auto'] ? 'issued automatically' : 'issued by hand') . '.', null, 'ShopSiteSetting');

        return $this->settings();
    }

    /**
     * @description A sample invoice with the saved settings; nothing is issued.
     * @return Response 200 application/pdf.
     */
    public function sample(): Response
    {
        return self::file(InvoicePdf::render(InvoiceSample::make(InvoiceSettings::current()), true), 'vzor.pdf');
    }

    /**
     * @description Documents issued in a period for the accountant.
     * @param Request $request from, to (days of the issue), content = csv | isdoc (with the table) | all (PDFs too).
     * @return Response|BinaryFileResponse 200 CSV or ZIP | 422 SHOP_INVOICE_EXPORT_EMPTY, SHOP_INVOICE_EXPORT_LIMIT {count, limit}.
     */
    public function export(Request $request): Response|BinaryFileResponse
    {
        $data = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from', 'content' => ['required', Rule::in(array_keys(InvoiceExport::LIMITS))]]);
        $query = $this->visible($request)->whereBetween('issued_on', [$data['from'], $data['to']]);
        $count = $query->count();
        $limit = InvoiceExport::LIMITS[$data['content']];
        if ($count === 0) {
            throw Refusal::because('SHOP_INVOICE_EXPORT_EMPTY', 'from', 'There are no documents in the period.');
        }
        if ($count > $limit) {
            throw Refusal::because('SHOP_INVOICE_EXPORT_LIMIT', 'to', "There are {$count} documents, {$limit} is the most.", ['count' => $count, 'limit' => $limit]);
        }
        $this->logAction($request, ShopLog::class, 'personal_data_export', 'ShopInvoice', "Exported {$count} documents issued from {$data['from']} to {$data['to']} ({$data['content']}).", null, 'ShopInvoice');
        $invoices = $query->orderBy('id')->get();
        $name = "faktury-{$data['from']}-{$data['to']}";
        if ($data['content'] === InvoiceExport::TABLE) {
            return self::file(InvoiceExport::table($invoices), "{$name}.csv", 'text/csv; charset=UTF-8');
        }

        return response()->download(InvoiceExport::package($invoices, $data['content'] === InvoiceExport::ALL), "{$name}.zip", ['Content-Type' => 'application/zip', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'])->deleteFileAfterSend();
    }

    /**
     * @description Answer with a file nobody on the way stores.
     * @param string $content Content.
     * @param string $name File name.
     * @param string $type Type of the content.
     * @return Response
     */
    public static function file(string $content, string $name, string $type = 'application/pdf'): Response
    {
        return response($content, 200, [
            'Content-Type' => $type, 'Content-Disposition' => "attachment; filename=\"{$name}\"", 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
