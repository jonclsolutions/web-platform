<?php

/**
 * @file ShopWarehouse.php
 * @path app/Apps/Shop/Models/ShopWarehouse.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A warehouse or a store of the e-shop: where goods lie and where customers pick orders up.
 * @dependencies ShopFeatures (without the part `warehouses` only the main one is used), HasAuthorship, HasHistory, HasEditVersion
 */

namespace App\Apps\Shop\Models;

use App\Apps\Shop\Support\ShopFeatures;
use App\Apps\Shop\Support\StockPlaces;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasEditVersion;
use App\Models\Concerns\HasHistory;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property string $name
 * @property string $type One of TYPES.
 * @property bool $is_main The one that always exists; everywhere else it is written as NULL.
 * @property string|null $address
 * @property string|null $opening_hours
 * @property string|null $phone
 * @property bool $pickup Customers pick orders up here.
 * @property int $sort_order Orders are taken from the first one that has the goods.
 */
class ShopWarehouse extends Model
{
    use SoftDeletes, HasAuthorship, HasHistory, HasEditVersion;

    public const WAREHOUSE = 'warehouse';
    public const STORE = 'store';
    /** @description All kinds. */
    public const TYPES = [self::WAREHOUSE, self::STORE];

    /** @var array<int, string> */
    protected $fillable = ['name', 'type', 'address', 'opening_hours', 'phone', 'pickup', 'sort_order', 'notes'];

    /** @var array<string, mixed> */
    protected $attributes = ['type' => self::WAREHOUSE, 'is_main' => false, 'pickup' => false, 'sort_order' => 0];

    /** @var array<string, string> */
    protected $casts = ['is_main' => 'boolean', 'pickup' => 'boolean', 'sort_order' => 'integer'];

    /**
     * @description The main warehouse, created when it is missing.
     * @return self
     */
    public static function main(): self
    {
        return self::withTrashed()->where('is_main', true)->first() ?? self::forceCreate(['name' => 'Hlavní sklad', 'is_main' => true]);
    }

    /**
     * @description Places goods can lie in, in the order they are used; only the main one when the e-shop has no more of them.
     * @return Collection<int, self>
     */
    public static function places(): Collection
    {
        $main = self::main();

        return ShopFeatures::on(ShopFeatures::WAREHOUSES) ? self::orderBy('sort_order')->orderByDesc('is_main')->orderBy('id')->get() : new Collection([$main]);
    }

    /**
     * @description Whether goods lie here, wait here for an order, are to come here or are being counted here. Such a place cannot be closed.
     * @return bool
     */
    public function isUsed(): bool
    {
        return DB::table(StockPlaces::TABLE)->where('warehouse_id', $this->id)->where('pieces', '<>', 0)->exists()
            || DB::table('shop_order_item_sources as s')->join('shop_order_items as i', 'i.id', '=', 's.order_item_id')->join('shop_orders as o', 'o.id', '=', 'i.order_id')
                ->where('s.warehouse_id', $this->id)->whereNull('o.deleted_at')->whereIn('o.status', ShopOrder::AWAITING_STATES)->exists()
            || ShopOrder::where('pickup_warehouse_id', $this->id)->whereIn('status', [...ShopOrder::AWAITING_STATES, 'shipped'])->exists()
            || ShopPurchaseOrder::where('warehouse_id', $this->id)->whereIn('status', [ShopPurchaseOrder::DRAFT, ...ShopPurchaseOrder::OPEN])->exists()
            || ShopStocktake::where('warehouse_id', $this->id)->where('status', ShopStocktake::OPEN)->exists();
    }

    /**
     * @description Whether the books name it - then it stays in the trash for good.
     * @return bool
     */
    public function hasHistory(): bool
    {
        return collect(['shop_stock_movements', 'shop_order_item_sources', 'shop_purchase_orders', 'shop_stocktakes', 'shop_shipments'])
            ->contains(fn (string $table) => DB::table($table)->where('warehouse_id', $this->id)->exists()) || ShopOrder::withTrashed()->where('pickup_warehouse_id', $this->id)->exists();
    }

    /**
     * @description Whether some account is limited to this place and to no other open one.
     * @return bool
     */
    public function isOnlyPlaceOfSomebody(): bool
    {
        return DB::table('shop_warehouse_users as u')->where('u.warehouse_id', $this->id)
            ->whereNotExists(fn ($other) => $other->selectRaw('1')->from('shop_warehouse_users as o')->join('shop_warehouses as w', 'w.id', '=', 'o.warehouse_id')
                ->whereColumn('o.user_id', 'u.user_id')->where('o.warehouse_id', '<>', $this->id)->whereNull('w.deleted_at'))->exists();
    }

    /** @description Accounts that take care only of the places they are in. */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'shop_warehouse_users', 'warehouse_id', 'user_id');
    }

    /**
     * @description Stores where customers may pick orders up; [] = the e-shop does not offer a choice.
     * @return Collection<int, self>
     */
    public static function pickupStores(): Collection
    {
        return ShopFeatures::on(ShopFeatures::WAREHOUSES)
            ? self::where('type', self::STORE)->where('pickup', true)->orderBy('sort_order')->orderBy('name')->orderBy('id')->get() : new Collection();
    }

    /** @description How the place is written in the documents: NULL = the main one. */
    public function reference(): ?int
    {
        return $this->is_main ? null : $this->id;
    }

    /**
     * @description The way a place sent by a form is written in the documents.
     * @param int|null $id Id of a warehouse (checked by the validation), null = not said.
     * @return int|null NULL = the main one.
     */
    public static function referenceOf(?int $id): ?int
    {
        return $id === null || $id === self::main()->id ? null : $id;
    }

    /**
     * @description Id and name of a place by the way it is written in the documents; the names are read once per request.
     * @param int|null $reference NULL = the main one.
     * @return array{id: int, name: string}
     */
    public static function named(?int $reference): array
    {
        $request = request();
        if (!$request->attributes->has('shop_warehouse_names')) {
            $request->attributes->set('shop_warehouse_names', self::withTrashed()->get(['id', 'name', 'is_main']));
        }
        $names = $request->attributes->get('shop_warehouse_names');
        $place = ($reference === null ? $names->firstWhere('is_main', true) : $names->find($reference)) ?? self::main();

        return ['id' => $place->id, 'name' => $place->name];
    }
}
