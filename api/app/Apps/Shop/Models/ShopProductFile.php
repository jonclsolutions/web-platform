<?php

/**
 * @file ShopProductFile.php
 * @path app/Apps/Shop/Models/ShopProductFile.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A file of a product for the customers (instructions, a data sheet). It lies on the private disk and is handed out by the API.
 * @dependencies HasTranslations, HasHistory
 */

namespace App\Apps\Shop\Models;

use App\Apps\Shop\Models\Concerns\HasTranslations;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $product_id Product.
 * @property string $name Name in Czech.
 * @property string $file_path Path on the private disk.
 * @property int $size Bytes.
 * @property int $sort_order Place among the others.
 */
class ShopProductFile extends Model
{
    use HasAuthorship, HasHistory, HasTranslations;

    /** @description Texts in the other languages of the e-shop (field => characters). */
    public const TRANSLATED = ['name' => 150];
    public const MULTILINE = [];

    /** @var string */
    protected $table = 'shop_product_files';

    /** @var array<int, string> */
    protected $fillable = ['product_id', 'name', 'file_path', 'size', 'sort_order'];

    /** @var array<string, string> */
    protected $casts = ['product_id' => 'integer', 'size' => 'integer', 'sort_order' => 'integer'];

    /**
     * @description Changes are in the history of the product.
     * @return array{0: class-string, 1: int|null}
     */
    public function historyParent(): ?array
    {
        return [ShopProduct::class, $this->product_id];
    }
}
