<?php

/**
 * @file ShopWithdrawalController.php
 * @path app/Apps/Shop/Http/Controllers/ShopWithdrawalController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Withdrawals from the contract: the public form (store - saves it, confirms it by
 *   e-mail with its text, date and time) and the administration (list, detail, settled / open again).
 * @note The public route works also while the e-shop is in maintenance: the law wants the function
 *   available for the whole period of withdrawal. The answer is the same whether the order exists
 *   or not - an unknown one is only marked for the administrator.
 * @dependencies ShopWithdrawal, StoreShopWithdrawalRequest, ShopWithdrawalReceived, ListFilter,
 *   LogsActivity, TranslationController (languages of the e-shop).
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Apps\Shop\Support\Refusal;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Http\Requests\ShopWithdrawal\StoreShopWithdrawalRequest;
use App\Apps\Shop\Http\Resources\ShopWithdrawalResource;
use App\Apps\Shop\Mail\ShopWithdrawalReceived;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopWithdrawal;
use App\Http\Controllers\Api\TranslationController;
use App\Http\Controllers\Controller;
use App\Support\Database\Like;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;
use App\Support\Http\PerPage;
use App\Support\Http\RequestText;
use App\Support\Time\AppTime;
use App\Traits\AppliesSafeSorting;
use App\Traits\LogsActivity;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

/**
 * @description /api/shop/public/withdrawals and /api/shop/withdrawals.
 */
class ShopWithdrawalController extends Controller
{
    use LogsActivity, AppliesSafeSorting;

    /** @description Module of the log rows. */
    private const LOG_MODULE = 'ShopWithdrawal';

    /**
     * @description Accepts a withdrawal: stores it, links the order when the number and the e-mail
     *   match, and sends the confirmation to the consumer without delay. A failed e-mail never
     *   refuses the withdrawal (it is valid by sending) - it is logged for the administrator.
     * @param StoreShopWithdrawalRequest $request Form data.
     * @return JsonResponse 201 {submitted_at, order_number}.
     */
    public function store(StoreShopWithdrawalRequest $request): JsonResponse
    {
        $data = $request->validated();
        $lang = strtolower(trim((string) ($data['lang'] ?? '')));
        $order = ShopWithdrawal::matchOrder($data['order_number'], $data['email']);

        $withdrawal = ShopWithdrawal::create([
            'order_id' => $order?->id,
            'lang'     => in_array($lang, TranslationController::languageCodes('shop'), true) ? $lang : 'cz',
        ] + $data);
        // The number of an unmatched order is only what the visitor typed - it stays out of the log.
        $this->logAction($request, ShopLog::class, 'create', self::LOG_MODULE,
            $order ? "Withdrawal from the contract received for order {$order->order_number}." : 'Withdrawal from the contract received, its order was not found.',
            $withdrawal->id, 'ShopWithdrawal', [...ShopWithdrawal::AUDIT_MASKED, 'order_number']);

        try {
            Mail::to($withdrawal->email)->queue(new ShopWithdrawalReceived($withdrawal));
        } catch (\Throwable $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', self::LOG_MODULE, 'Failed to send the confirmation of a withdrawal: ' . $e->getMessage(),
                $withdrawal->id, 'ShopWithdrawal', [...ShopWithdrawal::AUDIT_MASKED, 'order_number']);
        }

        return $this->respond([
            'submitted_at' => AppTime::api($withdrawal->created_at),
            'order_number' => $withdrawal->order_number,
        ], 201);
    }

    /**
     * @description Fields of the filter builder.
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        return [
            'id'           => ListField::number('id'),
            'order_number' => ListField::text('order_number'),
            'name'         => ListField::text('name'),
            'email'        => ListField::text('email'),
            'status'       => ListField::choice('status', ShopWithdrawal::STATUSES),
            'created_at'   => ListField::date('created_at'),
        ];
    }

    /**
     * @description List of the withdrawals, newest first; presets `open` = the ones to settle, `due` = the period for the refund ends.
     * @param Request $request search, filters, sorting, paging, no_pagination (export).
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $query = ShopWithdrawal::with('order');
        if ($search = RequestText::of($request, 'search')) {
            $query->where(fn ($q) => collect(['order_number', 'name', 'email'])
                ->each(fn ($column) => $q->orWhereRaw(Like::sql($column), [Like::pattern($search)])));
        }
        ListFilter::apply($query, $request, $this->filterFields());
        match ($request->input('preset')) {
            'open'  => $query->open(),
            'due'   => $query->due(),
            default => null,
        };
        $this->applySorting($query, $request, 'created_at', 'desc');

        return $request->boolean('no_pagination')
            ? $this->respond(ShopWithdrawalResource::collection($query->get()))
            : $this->respondPaginated($query->paginate(PerPage::of($request)), ShopWithdrawalResource::class);
    }

    /**
     * @description One withdrawal.
     * @param int|string $id Id.
     * @return JsonResponse 200 | 404.
     */
    public function show($id): JsonResponse
    {
        return $this->respond((new ShopWithdrawalResource(ShopWithdrawal::with('order')->findOrFail($id)))->withSuggestions());
    }

    /**
     * @description Marks a withdrawal as settled / opens it again and saves the internal note. What
     *   the consumer sent cannot be changed.
     * @param Request $request {status, note?}.
     * @param int|string $id Id.
     * @return JsonResponse 200 | 404 | 422.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $withdrawal = ShopWithdrawal::findOrFail($id);
        $data = $request->validate([
            'status' => ['required', Rule::in(ShopWithdrawal::STATUSES)],
            'note'   => ['nullable', 'string', 'max:2000'],
            'linked_order' => ['sometimes', 'nullable', 'string', 'max:50'],
        ]);
        if (array_key_exists('linked_order', $data)) {
            $data['order_id'] = $this->linkedOrder($data['linked_order']);
            unset($data['linked_order']);
        }

        $resolved = $data['status'] === ShopWithdrawal::STATUS_RESOLVED;
        // Settled = the money went back too; without it the shop has to say so.
        $withdrawal->fill(array_intersect_key($data, ['order_id' => 0]))->unsetRelation('order');
        if ($resolved && $withdrawal->status !== ShopWithdrawal::STATUS_RESOLVED && $withdrawal->isMoneyKept() && !$request->boolean('money_confirmed')) {
            return response()->json(['message' => 'No money has been returned to the buyer.', 'error_code' => 'SHOP_WITHDRAWAL_MONEY'], 409);
        }
        $withdrawal->update($data + ['resolved_at' => $resolved ? ($withdrawal->resolved_at ?? now()) : null]);
        $this->logAction($request, ShopLog::class, 'update', self::LOG_MODULE,
            "Withdrawal ID {$withdrawal->id}: " . ($resolved ? 'settled' : 'open') . ($withdrawal->wasChanged('order_id') ? ', assigned to ' . ($withdrawal->order_id ? "order ID {$withdrawal->order_id}." : 'no order.') : '.'), $withdrawal->id, 'ShopWithdrawal', ShopWithdrawal::AUDIT_MASKED);

        return $this->respond(new ShopWithdrawalResource($withdrawal->load('order')));
    }

    /**
     * @description The order the shop assigns to a withdrawal: the buyer mistyped the number or wrote it from another e-mail.
     * @param string|null $number Number of the order, empty = none.
     * @return int|null
     * @throws ValidationException 422 SHOP_WITHDRAWAL_ORDER - no such order.
     */
    private function linkedOrder(?string $number): ?int
    {
        $number = ShopWithdrawal::cleanNumber((string) $number);

        return $number === '' ? null : (ShopOrder::where('order_number', $number)->value('id') ?? throw Refusal::because('SHOP_WITHDRAWAL_ORDER', 'linked_order', 'There is no order with this number.'));
    }
}
