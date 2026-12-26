<?php

/**
 * @file ShopComplaintController.php
 * @path app/Apps/Shop/Http/Controllers/ShopComplaintController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Complaints about the goods (E-shop → Complaints): list, detail, entering, settling with the confirmations for the customer.
 * @dependencies ShopComplaint, ShopComplaintMail, NumberSeries, Stock, ListFilter, LogsActivity
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Apps\Shop\Http\Requests\ShopComplaint\SaveShopComplaintRequest;
use App\Apps\Shop\Http\Resources\ShopComplaintResource;
use App\Apps\Shop\Mail\ShopComplaintMail;
use App\Apps\Shop\Models\ShopComplaint;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopOrderItem;
use App\Apps\Shop\Models\ShopStockMovement;
use App\Apps\Shop\Support\InsufficientStockException;
use App\Apps\Shop\Support\NumberSeries;
use App\Apps\Shop\Support\Refusal;
use App\Apps\Shop\Support\Stock;
use App\Http\Controllers\Controller;
use App\Support\Database\Like;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;
use App\Support\Http\PerPage;
use App\Support\Http\RequestText;
use App\Support\Time\AppTime;
use App\Traits\AppliesSafeSorting;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * @description /api/shop/complaints.
 */
class ShopComplaintController extends Controller
{
    use LogsActivity, AppliesSafeSorting;

    /** @description Prefix of the numbers. */
    private const PREFIX = 'REK';

    /**
     * @description Fields of the filter builder.
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        return [
            'number'       => ListField::text('number'),
            'order_number' => ListField::text('order_number'),
            'name'         => ListField::text('name'),
            'email'        => ListField::text('email'),
            'product_name' => ListField::text('product_name'),
            'status'       => ListField::choice('status', ShopComplaint::STATUSES),
            'resolution'   => ListField::choice('resolution', ShopComplaint::RESOLUTIONS),
            'received_on'  => ListField::date('received_on'),
            'due_on'       => ListField::date('due_on'),
        ];
    }

    /**
     * @description List of the complaints, the newest first; presets `open` = to settle, `due` = the period ends.
     * @param Request $request search, conditions, sorting, paging, no_pagination (export).
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $query = ShopComplaint::query();
        if ($search = RequestText::of($request, 'search')) {
            $query->where(fn ($q) => collect(['number', 'order_number', 'name', 'email', 'product_name'])
                ->each(fn ($column) => $q->orWhereRaw(Like::sql($column), [Like::pattern($search)])));
        }
        ListFilter::apply($query, $request, $this->filterFields());
        match ($request->input('preset')) {
            'open'  => $query->open(),
            'due'   => $query->due(),
            default => null,
        };
        $this->applySorting($query, $request, 'id', 'desc');

        return $request->boolean('no_pagination')
            ? $this->respond(ShopComplaintResource::collection($query->get()))
            : $this->respondPaginated($query->paginate(PerPage::of($request)), ShopComplaintResource::class);
    }

    /**
     * @description One complaint.
     * @param int|string $id Id.
     * @return JsonResponse 200 | 404.
     */
    public function show($id): JsonResponse
    {
        return $this->respond(new ShopComplaintResource(ShopComplaint::findOrFail($id)));
    }

    /**
     * @description The order a complaint is about, by its number: the customer and the goods.
     * @param Request $request {number}.
     * @return JsonResponse 200, data null = no such order in the e-shop (the goods are typed by hand then).
     */
    public function order(Request $request): JsonResponse
    {
        $number = preg_replace('/[\s#]+/', '', $request->validate(['number' => 'required|string|max:50'])['number']);
        $order = ShopOrder::with(['items', 'customer'])->where('order_number', $number)->whereNull('anonymized_at')->first();
        if (!$order) {
            return $this->respond(null);
        }
        $contact = $order->contact();

        return $this->respond([
            'id' => $order->id, 'order_number' => $order->order_number, 'name' => $contact['full_name'], 'email' => $contact['email'], 'phone' => $contact['phone'],
            'delivered_at' => AppTime::api($order->delivered_at),
            'items' => $order->items->map(fn (ShopOrderItem $item) => ['id' => $item->id, 'name' => self::goodsOf($item), 'quantity' => (int) $item->quantity]),
        ]);
    }

    /**
     * @description Enters a complaint; the customer gets the confirmation of the receipt when asked for.
     * @param SaveShopComplaintRequest $request Values.
     * @return JsonResponse 201 (meta.notified) | 422.
     */
    public function store(SaveShopComplaintRequest $request): JsonResponse
    {
        $data = $request->validated();
        $goods = ['product_name' => $data['product_name'] ?? ''];
        if (!empty($data['order_id'])) {
            $order = ShopOrder::findOrFail($data['order_id']);
            $item = $order->items()->whereKey($data['order_item_id'])->first();
            if (!$item) {
                throw Refusal::because('SHOP_GOODS_NOT_ORDERED', 'order_item_id', 'The goods are not in the order.');
            }
            $this->checkPieces((int) $data['quantity'], $item);
            $goods = ['order_id' => $order->id, 'order_number' => $order->order_number, 'lang' => $order->lang, 'product_id' => $item->product_id, 'variant_id' => $item->product_variant_id, 'product_name' => self::goodsOf($item)];
        }
        $complaint = DB::transaction(fn () => ShopComplaint::create($goods + $this->values($data) + ['number' => NumberSeries::yearly(self::PREFIX, AppTime::display(now(), 'Y'))]));
        $this->log($request, 'create', "Complaint {$complaint->number} received" . ($complaint->order_number ? " for order {$complaint->order_number}." : '.'), $complaint);
        $notified = $this->notify($request, $complaint, false);

        return $this->respond(new ShopComplaintResource($complaint->fresh()), 201, ['notified' => $notified]);
    }

    /**
     * @description Changes an open complaint; of a settled one only the internal note.
     * @param SaveShopComplaintRequest $request Values.
     * @param int|string $id Id.
     * @return JsonResponse 200 | 404 | 422.
     */
    public function update(SaveShopComplaintRequest $request, $id): JsonResponse
    {
        $complaint = ShopComplaint::findOrFail($id);
        $values = $this->values($request->validated());
        if ($complaint->status === ShopComplaint::OPEN && $complaint->order_id && $values['quantity'] > $complaint->quantity) {
            $this->checkPieces((int) $values['quantity'], $complaint->orderedLine());
        }
        $complaint->update($complaint->status === ShopComplaint::OPEN ? $values : Arr::only($values, ['note']));
        $this->log($request, 'update', "Complaint {$complaint->number} changed.", $complaint);

        return $this->show($id);
    }

    /**
     * @description Settles a complaint - for good. Goods given instead of the defective ones may be written off the stock.
     * @param Request $request {resolution, statement (the reasons of a rejection), repair_days (of a repair), take_stock?, notify?}.
     * @param int|string $id Id.
     * @return JsonResponse 200 (meta.notified) | 404 | 422 settled already, SHOP_OUT_OF_STOCK.
     */
    public function resolve(Request $request, $id): JsonResponse
    {
        $data = $request->validate([
            'resolution'  => ['required', Rule::in(ShopComplaint::RESOLUTIONS)],
            'statement'   => ['nullable', 'string', 'max:2000', 'required_if:resolution,' . ShopComplaint::REJECTED],
            'repair_days' => ['nullable', 'integer', 'between:0,1000', 'required_if:resolution,' . ShopComplaint::REPAIR],
            'take_stock'  => 'sometimes|boolean',
            'notify'      => 'sometimes|boolean',
        ]);
        try {
            $complaint = DB::transaction(function () use ($data, $id) {
                $complaint = ShopComplaint::whereKey($id)->lockForUpdate()->firstOrFail();
                if ($complaint->status !== ShopComplaint::OPEN) {
                    throw Refusal::because('SHOP_COMPLAINT_SETTLED', 'status', 'The complaint is settled already.');
                }
                if ($data['resolution'] === ShopComplaint::REPLACEMENT && !empty($data['take_stock']) && $complaint->product_id) {
                    Stock::change($complaint->product_id, $complaint->variant_id, -$complaint->quantity, ShopStockMovement::DAMAGE,
                        ['order_id' => $complaint->order_id, 'document' => $complaint->number, 'note' => $complaint->number]);
                }
                $complaint->update([
                    'status' => ShopComplaint::RESOLVED, 'resolved_at' => now(), 'resolution' => $data['resolution'], 'statement' => $data['statement'] ?? null,
                    'repair_days' => $data['resolution'] === ShopComplaint::REPAIR ? $data['repair_days'] : null,
                ]);

                return $complaint;
            });
        } catch (InsufficientStockException $e) {
            return $e->toResponse();
        }
        $this->log($request, 'update', "Complaint {$complaint->number} settled: {$complaint->resolution}.", $complaint);
        $notified = $this->notify($request, $complaint, true);

        return $this->respond(new ShopComplaintResource($complaint->fresh()), 200, ['notified' => $notified]);
    }

    /**
     * @description Nobody can complain about more pieces than he bought.
     * @param int $pieces Pieces of the complaint.
     * @param ShopOrderItem|null $item Line of the order, null = it is not there any more.
     * @return void
     * @throws ValidationException
     */
    private function checkPieces(int $pieces, ?ShopOrderItem $item): void
    {
        if ($item && $pieces > $item->quantity) {
            throw Refusal::because('SHOP_COMPLAINT_PIECES', 'quantity', "Only {$item->quantity} pcs were ordered.", ['pieces' => $item->quantity]);
        }
    }

    /**
     * @description Columns of the sent values; without a day the legal period is used.
     * @param array<string, mixed> $data Validated values.
     * @return array<string, mixed>
     */
    private function values(array $data): array
    {
        return ['due_on' => $data['due_on'] ?? Carbon::parse($data['received_on'])->addDays(ShopComplaint::DAYS)->toDateString()]
            + Arr::only($data, ['quantity', 'name', 'email', 'phone', 'description', 'demand', 'received_on', 'note']);
    }

    /**
     * @description Name of the goods with the variant.
     * @param ShopOrderItem $item Line of an order.
     * @return string
     */
    private static function goodsOf(ShopOrderItem $item): string
    {
        return mb_substr($item->product_name . ($item->variant_name ? " – {$item->variant_name}" : ''), 0, 255);
    }

    /**
     * @description Sends the confirmation when the administrator asked for it. A failed e-mail never takes the complaint back, it is logged.
     * @param Request $request The request (notify).
     * @param ShopComplaint $complaint The complaint.
     * @param bool $resolved Its settlement / its receipt.
     * @return bool Whether the e-mail goes out.
     */
    private function notify(Request $request, ShopComplaint $complaint, bool $resolved): bool
    {
        if (!$request->boolean('notify') || !$complaint->email) {
            return false;
        }
        try {
            Mail::to($complaint->email)->queue(new ShopComplaintMail($complaint, $resolved));

            return true;
        } catch (\Throwable $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->log($request, 'error', "Failed to send the confirmation of complaint {$complaint->number}: " . $e->getMessage(), $complaint);

            return false;
        }
    }

    /**
     * @description Row of the e-shop log; the personal data are masked.
     * @param Request $request Request.
     * @param string $event Event.
     * @param string $text Text.
     * @param ShopComplaint $complaint The complaint.
     * @return void
     */
    private function log(Request $request, string $event, string $text, ShopComplaint $complaint): void
    {
        $this->logAction($request, ShopLog::class, $event, 'ShopComplaint', $text, $complaint->id, 'ShopComplaint', ShopComplaint::AUDIT_MASKED);
    }
}
