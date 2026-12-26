<?php

/**
 * @file ProductExtras.php
 * @path app/Apps/Shop/Services/ProductExtras.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description What a product has besides its form: related goods, parameters and files for the customers. Each is a part of the e-shop of its own; what is switched off is neither shown nor changed.
 * @dependencies ShopProductParameter, ShopProductFile, shop_product_related, ShopFeatures
 * @security Files are on the private disk, handed out only as a download and only of goods on sale; the type is checked by the content and by the name.
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductFile;
use App\Apps\Shop\Models\ShopProductParameter;
use App\Apps\Shop\Support\ShopFeatures;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ProductExtras
{
    /** @var array<int, string> Parts of the e-shop this is about. */
    public const PARTS = [ShopFeatures::RELATED, ShopFeatures::PARAMETERS, ShopFeatures::DOWNLOADS];

    /** @var array<string, int> The most of them at a product. */
    public const LIMITS = [ShopFeatures::RELATED => 12, ShopFeatures::PARAMETERS => 50, ShopFeatures::DOWNLOADS => 10];

    /** @var array<int, string> Files that may be offered; none of them can run in the page of the e-shop. */
    public const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'zip'];

    /** @var int The biggest file in kilobytes. */
    public const MAX_KB = 20480;

    private const TABLE = 'shop_product_related';
    private const DISK = 'local';
    private const FOLDER = 'shop/product_files';

    /**
     * @description Everything for the window of the administration.
     * @param ShopProduct $product Product.
     * @return array{related: array<int, array<string, mixed>>, parameters: array<int, array<string, mixed>>, downloads: array<int, array<string, mixed>>}
     */
    public static function of(ShopProduct $product): array
    {
        return [
            'related'    => self::relatedQuery($product->id)->get(['shop_products.id', 'name', 'sku', 'is_active'])->map(fn (ShopProduct $one) => $one->only(['id', 'name', 'sku', 'is_active']))->all(),
            'parameters' => self::parameters($product->id)->map(fn (ShopProductParameter $row) => $row->only(['id', 'name', 'value', 'translations']))->all(),
            'downloads'  => self::files($product->id)->map(fn (ShopProductFile $row) => $row->only(['id', 'name', 'translations', 'size']) + ['type' => self::extension($row)])->all(),
        ];
    }

    /**
     * @description Fingerprint of the stored state, so that two people do not overwrite each other.
     * @param ShopProduct $product Product.
     * @return string
     */
    public static function version(ShopProduct $product): string
    {
        return sha1((string) json_encode(self::of($product)));
    }

    /**
     * @description What the page of the goods shows besides the related goods.
     * @param ShopProduct $product Goods on sale.
     * @param string $lang Language of the page.
     * @return array<string, array<int, array<string, mixed>>> Only the parts that are used and have something.
     */
    public static function shown(ShopProduct $product, string $lang): array
    {
        return array_filter([
            'parameters' => ShopFeatures::on(ShopFeatures::PARAMETERS)
                ? self::parameters($product->id)->map(fn (ShopProductParameter $row) => ['name' => $row->textIn('name', $lang), 'value' => $row->textIn('value', $lang)])->all() : [],
            'downloads'  => ShopFeatures::on(ShopFeatures::DOWNLOADS)
                ? self::files($product->id)->map(fn (ShopProductFile $row) => ['id' => $row->id, 'name' => $row->textIn('name', $lang), 'type' => self::extension($row), 'size' => $row->size])->all() : [],
        ]);
    }

    /**
     * @description Saves the parts that are used: what is not sent any more is removed, the order is the sent one.
     * @param ShopProduct $product Product.
     * @param array<string, mixed> $data Validated {related?, parameters?, downloads?}.
     * @return void
     */
    public static function save(ShopProduct $product, array $data): void
    {
        $new = $gone = [];
        try {
            DB::transaction(function () use ($product, $data, &$new, &$gone): void {
                if (ShopFeatures::on(ShopFeatures::RELATED)) {
                    $ids = array_values(array_diff(array_unique(array_map('intval', $data['related'] ?? [])), [$product->id]));
                    self::link($product->id, $ids);
                }
                if (ShopFeatures::on(ShopFeatures::PARAMETERS)) {
                    self::keep(ShopProductParameter::class, $product->id, $data['parameters'] ?? [], fn (array $row) => ['value' => $row['value']]);
                }
                if (ShopFeatures::on(ShopFeatures::DOWNLOADS)) {
                    $gone = self::keep(ShopProductFile::class, $product->id, $data['downloads'] ?? [], function (array $row) use (&$new): array {
                        if (!($row['file'] ?? null) instanceof UploadedFile) {
                            return [];
                        }
                        // The name of the customer's computer is never a part of the path.
                        $path = $new[] = (string) $row['file']->storeAs(self::FOLDER, Str::random(40) . '.' . strtolower($row['file']->getClientOriginalExtension()), self::DISK);

                        return ['file_path' => $path, 'size' => $row['file']->getSize()];
                    })->pluck('file_path')->all();
                }
            });
        } catch (\Throwable $e) {
            Storage::disk(self::DISK)->delete($new);
            throw $e;
        }
        Storage::disk(self::DISK)->delete($gone);
    }

    /**
     * @description Related goods and parameters for a copy of the product. The files stay with the original - instructions belong to one kind of goods.
     * @param int $from Original.
     * @param int $to Copy.
     * @return void
     */
    public static function copy(int $from, int $to): void
    {
        self::link($to, DB::table(self::TABLE)->where('product_id', $from)->orderBy('sort_order')->pluck('related_id')->all());
        self::parameters($from)->each(fn (ShopProductParameter $row) => ShopProductParameter::create(['product_id' => $to] + $row->only(['name', 'value', 'sort_order', 'translations'])));
    }

    /**
     * @description Paths of the files of a product that is being deleted for good.
     * @param int $productId Product.
     * @return array<int, string>
     */
    public static function paths(int $productId): array
    {
        return self::files($productId)->pluck('file_path')->all();
    }

    /**
     * @description Removes files from the disk.
     * @param array<int, string> $paths Their paths.
     * @return void
     */
    public static function deleteFiles(array $paths): void
    {
        Storage::disk(self::DISK)->delete($paths);
    }

    /**
     * @description A file as a download, never shown in the page.
     * @param ShopProduct $product Product.
     * @param int $fileId Its file.
     * @param string $lang Language of the name.
     * @return StreamedResponse 404 = it has no such file.
     */
    public static function download(ShopProduct $product, int $fileId, string $lang): StreamedResponse
    {
        $file = ShopProductFile::where('product_id', $product->id)->findOrFail($fileId);
        abort_unless(Storage::disk(self::DISK)->exists($file->file_path), 404);
        $name = trim((string) preg_replace('~[\s/\\\\%"\x00-\x1f]+~u', ' ', (string) $file->textIn('name', $lang))) ?: 'file';

        return Storage::disk(self::DISK)->download($file->file_path, $name . '.' . self::extension($file), ['X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"]);
    }

    /**
     * @description Related goods in their order, without the deleted ones.
     * @param int $productId Product.
     * @return \Illuminate\Database\Eloquent\Builder<ShopProduct>
     */
    private static function relatedQuery(int $productId)
    {
        return ShopProduct::query()->join(self::TABLE . ' as r', 'r.related_id', '=', 'shop_products.id')->where('r.product_id', $productId)->orderBy('r.sort_order');
    }

    /**
     * @description Ids of the related goods in their order.
     * @param int $productId Product.
     * @return array<int, int>
     */
    public static function relatedIds(int $productId): array
    {
        return ShopFeatures::on(ShopFeatures::RELATED) ? self::relatedQuery($productId)->pluck('shop_products.id')->all() : [];
    }

    /** @description Writes the related goods anew. */
    private static function link(int $productId, array $ids): void
    {
        DB::table(self::TABLE)->where('product_id', $productId)->delete();
        DB::table(self::TABLE)->insert(array_map(fn (int $id, int $place) => ['product_id' => $productId, 'related_id' => $id, 'sort_order' => $place], $ids, array_keys($ids)));
    }

    /**
     * @description Stores rows with a name: the known ones are changed, the new ones added and the ones that were not sent removed.
     * @param class-string<ShopProductParameter|ShopProductFile> $model Model.
     * @param int $productId Product.
     * @param array<int, array<string, mixed>> $rows Sent rows in their order.
     * @param callable $more The other columns of a row.
     * @return Collection<int, ShopProductParameter|ShopProductFile> Removed rows.
     */
    private static function keep(string $model, int $productId, array $rows, callable $more): Collection
    {
        $stored = $model::where('product_id', $productId)->get()->keyBy('id');
        foreach (array_values($rows) as $place => $row) {
            // An id of other goods is no known row (IDOR), it would be a new one.
            $known = $stored->pull((int) ($row['id'] ?? 0));
            $values = ['name' => $row['name'], 'translations' => $row['translations'] ?? null, 'sort_order' => $place] + $more($row);
            $known ? $known->update($values) : $model::create(['product_id' => $productId] + $values);
        }

        return $stored->each->delete()->values();
    }

    /** @description Parameters in their order. @return Collection<int, ShopProductParameter> */
    private static function parameters(int $productId): Collection
    {
        return ShopProductParameter::where('product_id', $productId)->orderBy('sort_order')->orderBy('id')->get();
    }

    /** @description Files in their order. @return Collection<int, ShopProductFile> */
    private static function files(int $productId): Collection
    {
        return ShopProductFile::where('product_id', $productId)->orderBy('sort_order')->orderBy('id')->get();
    }

    /** @description Type of a file by its extension, e.g. "pdf". */
    private static function extension(ShopProductFile $file): string
    {
        return pathinfo($file->file_path, PATHINFO_EXTENSION);
    }
}
