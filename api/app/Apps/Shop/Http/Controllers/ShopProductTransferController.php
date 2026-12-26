<?php

/**
 * @file ShopProductTransferController.php
 * @path app/Apps/Shop/Http/Controllers/ShopProductTransferController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Export and import of the goods in a table. The import has two steps: the check says what would change, only then it is done.
 * @dependencies ProductTransfer, ProductTable, HandlesImportBatches
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Services\ProductTransfer;
use App\Apps\Shop\Support\ProductTable;
use App\Apps\Shop\Support\PurchasePrices;
use App\Apps\Shop\Support\WarehouseAccess;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Auth\AccountAuthority;
use App\Support\Time\AppTime;
use App\Traits\HandlesImportBatches;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * @description /api/shop/products/export and /api/shop/products/import.
 */
class ShopProductTransferController extends Controller
{
    use HandlesImportBatches, LogsActivity;

    /** @var int Changed and wrong rows the check shows; the counts are of all. */
    private const SHOWN = 100;

    /** @description The transfer with the rights of the account. */
    private function transfer(Request $request): ProductTransfer
    {
        $user = $request->user();
        $mayCreate = $user instanceof User && (AccountAuthority::isSysadmin($user) || in_array('shop-products-create', $user->permissions ?? [], true));

        return new ProductTransfer(PurchasePrices::visibleTo($request), $mayCreate, WarehouseAccess::home($request));
    }

    /**
     * @description The catalogue as a table.
     * @param Request $request lang? = language of the headings (cz | en).
     * @return Response 200 CSV.
     */
    public function export(Request $request): Response
    {
        $lang = $request->validate(['lang' => 'sometimes|in:cz,en'])['lang'] ?? 'cz';
        $this->logAction($request, ShopLog::class, 'export', 'ShopProduct', 'Exported the products.', null, 'ShopProduct');

        return response($this->transfer($request)->export($lang), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="produkty-' . AppTime::display(now(), 'Y-m-d') . '.csv"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @description Checks a table and keeps it for commit(); nothing is changed.
     * @param Request $request {file}.
     * @return JsonResponse 200 {import_token, total, counts: {create, update, same, error}, changed: [{row, name, action, changes}], wrong: [{row, name, problems}], ignored} | 422.
     */
    public function check(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:5120']]);
        $transfer = $this->transfer($request);
        $table = ProductTable::read($request->file('file'), $transfer->columns());
        $plan = collect($transfer->plan($table['rows']));
        $counts = $plan->countBy('action')->all() + [ProductTransfer::CREATE => 0, ProductTransfer::UPDATE => 0, ProductTransfer::SAME => 0, ProductTransfer::ERROR => 0];
        $batch = $this->startImportBatch($request, 'shop/products', 'csv', $plan->count(), $plan->count() - $counts[ProductTransfer::ERROR], $counts[ProductTransfer::ERROR], []);

        return $this->respond([
            'import_token' => $batch->id,
            'total'   => $plan->count(),
            'counts'  => $counts,
            'changed' => $plan->whereIn('action', [ProductTransfer::CREATE, ProductTransfer::UPDATE])->take(self::SHOWN)->map(fn (array $row) => [
                'row' => $row['row'], 'name' => $row['name'], 'action' => $row['action'],
                'changes' => collect($row['changes'])->map(fn (array $change, string $field) => ['field' => $field, 'from' => self::short($change[0]), 'to' => self::short($change[1])])->values(),
            ])->values(),
            'wrong'   => $plan->where('action', ProductTransfer::ERROR)->take(self::SHOWN)->map(fn (array $row) => [
                'row' => $row['row'], 'name' => $row['name'], 'problems' => collect($row['problems'])->map(fn (string $code, string $field) => ['field' => $field, 'code' => $code])->values(),
            ])->values(),
            'ignored' => $table['ignored'],
        ]);
    }

    /**
     * @description Does what check() said, with the present state of the goods.
     * @param Request $request {import_token}.
     * @return JsonResponse 200 {created, updated, skipped} | 404 unknown or used token | 410 the file is gone.
     */
    public function commit(Request $request): JsonResponse
    {
        $batch = $this->findPendingImportBatch($request, (int) $request->validate(['import_token' => 'required|integer'])['import_token']);
        if ($batch === null || $batch->resource !== 'shop/products') {
            return response()->json(['message' => 'Import not found or already processed.'], 404);
        }
        // A large table takes longer than an ordinary request.
        set_time_limit(300);
        $done = [];
        try {
            $this->runImportCommit($batch, function ($file) use ($request, $batch, &$done): array {
                $transfer = $this->transfer($request);
                $done = $transfer->run($transfer->plan(ProductTable::read($file, $transfer->columns())['rows']), (string) $batch->original_filename);

                return ['imported_count' => $done['created'] + $done['updated'], 'skipped_count' => $done['skipped']];
            });
        } catch (\RuntimeException $e) {
            return $e->getCode() === 410 ? response()->json(['message' => $e->getMessage()], 410) : throw $e;
        }
        $this->logAction($request, ShopLog::class, 'import', 'ShopProduct', "Imported products: {$done['created']} created, {$done['updated']} changed, {$done['skipped']} skipped (file '{$batch->original_filename}').", null, 'ShopProduct');

        return $this->respond($done);
    }

    /** @description A long text shortened for the overview. */
    private static function short(mixed $value): mixed
    {
        return is_string($value) && mb_strlen($value) > 80 ? mb_substr($value, 0, 80) . '…' : $value;
    }
}
