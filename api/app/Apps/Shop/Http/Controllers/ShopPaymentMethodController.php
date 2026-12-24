<?php
/**
 * @file ShopPaymentMethodController.php
 * @path app/Apps/Shop/Http/Controllers/ShopPaymentMethodController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manages configuration and status of shop payment methods, with strict protections against deletion or unauthorized modification of system-critical payment logic.
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Http\Resources\ShopPaymentMethodResource;
use App\Apps\Shop\Http\Requests\ShopPaymentMethod\UpdateShopPaymentMethodRequest;
use App\Traits\LogsActivity;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use App\Traits\AppliesSafeSorting;
use App\Support\Http\PerPage;
use App\Support\Database\Like;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;

/**
 * @description Controller for managing payment method configurations.
 * @note Prevents destruction and structural changes to ensure consistency with hardcoded gateway providers.
 */
class ShopPaymentMethodController extends Controller
{
    use LogsActivity, AppliesSafeSorting;

    /**
     * @description Fields the payment methods may be filtered by with the conditions of the filter builder
     *   (ListFilter) - the ID and the name too, which the old filter of the admin sent but the API
     *   ignored (filter audit A-01).
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        return [
            'id'          => ListField::number('id'),
            'name'        => ListField::text('name'),
            'code'        => ListField::text('code'),
            'provider'    => ListField::choice('provider'),
            'price'       => ListField::number('price'),
            'is_active'   => ListField::choice('is_active', ['1', '0']),
            'is_external' => ListField::choice('is_external', ['1', '0']),
        ];
    }

    /**
     * Retrieves a paginated list of payment methods with optional filtering by status or provider.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = PerPage::of($request);
        $onlyTrashed = filter_var($request->input('only_trashed', false), FILTER_VALIDATE_BOOLEAN);

        $query = ShopPaymentMethod::query();
        $onlyTrashed ? $query->onlyTrashed() : $query->withoutTrashed();

        if ($s = $request->input('search')) {
            $query->where(fn($q) => $q->whereRaw(Like::sql('name'), [Like::pattern((string) $s)])
                ->orWhereRaw(Like::sql('code'), [Like::pattern((string) $s)])
                ->orWhereRaw(Like::sql('provider'), [Like::pattern((string) $s)]));
        }

        foreach (['provider', 'is_active', 'is_external'] as $f) {
            if ($request->filled($f)) $query->where($f, $request->input($f));
        }

        // Conditions of the filter builder (field · operator · value, ListFilter).
        ListFilter::apply($query, $request, $this->filterFields());

        $this->applySorting($query, $request, 'sort_order', 'asc');

        // admin charts and reports: only the chart columns and the date of the chosen period
        if ($this->isReportRequest($request)) {
            return $this->respondReport($request, $query, ShopPaymentMethodResource::class, ['provider', 'variable_symbol_type', 'is_active']);
        }

        $data = filter_var($request->input('no_pagination', false), FILTER_VALIDATE_BOOLEAN)
            ? $query->get()
            : $query->paginate($perPage);

        return $data instanceof \Illuminate\Support\Collection
            ? $this->respond(ShopPaymentMethodResource::collection($data))
            : $this->respondPaginated($data, ShopPaymentMethodResource::class);
    }

    /**
     * Retrieves details for a specific payment method.
     */
    public function show($id): JsonResponse
    {
        $method = ShopPaymentMethod::withTrashed()->findOrFail($id);
        return $this->respond(new ShopPaymentMethodResource($method));
    }

    /**
     * Updates an existing payment method while protecting core fields.
     */
    public function update(UpdateShopPaymentMethodRequest $request, $id): JsonResponse
    {
        $method = ShopPaymentMethod::withTrashed()->findOrFail($id);

        try {
            $validated = $request->validated();

            unset($validated['code']);
            unset($validated['provider']);
            // The answers never contain the settings of the gateway, so a form cannot send them back:
            // without them the stored ones stay.
            if (($validated['config'] ?? null) === null) {
                unset($validated['config']);
            }

            $method->update($validated);

            $this->logAction($request, ShopLog::class, 'update', 'ShopPaymentMethod', "Updated payment method: {$method->name}", $method->id, 'ShopPaymentMethod');

            return $this->respond(new ShopPaymentMethodResource($method));

        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopPaymentMethod', "Update failed for ID {$id}: " . $e->getMessage(), (int) $id, 'ShopPaymentMethod');
            return response()->json(['message' => 'Update failed.'], 500);
        }
    }
}
