<?php

/**
 * @file ShopWarehouseResource.php
 * @path app/Apps/Shop/Http/Resources/ShopWarehouseResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A warehouse or a store for the administration.
 * @dependencies ShopWarehouse, WithAuthorship
 */

namespace App\Apps\Shop\Http\Resources;

use App\Apps\Shop\Support\WarehouseAccess;
use App\Http\Resources\Concerns\WithAuthorship;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @description One warehouse.
 */
class ShopWarehouseResource extends JsonResource
{
    use WithAuthorship;

    /**
     * @description Fields of the warehouse; pieces and goods_count = what lies there for sale (in the list).
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'            => $this->id,
            // The form sends it back, a change made meanwhile is not overwritten (RefusesStaleEdit).
            'edit_version'  => $this->resource->editVersion(),
            'name'          => $this->name,
            'type'          => $this->type,
            'is_main'       => (bool) $this->is_main,
            'address'       => $this->address,
            'opening_hours' => $this->opening_hours,
            'phone'         => $this->phone,
            'pickup'        => (bool) $this->pickup,
            'sort_order'    => (int) $this->sort_order,
            'notes'         => $this->notes,
            // Accounts limited to the place, for whoever may change them.
            $this->mergeWhen($this->relationLoaded('users') && in_array('shop-warehouses-update', $request->user()?->permissions ?? [], true), fn () => [
                'user_ids'   => $this->users->modelKeys(),
                'users_text' => $this->users->pluck('full_name')->implode(', ') ?: null,
            ]),
            // Whether the signed-in account may work with it.
            'mine'          => WarehouseAccess::allows($request, $this->resource->reference()),
            'pieces'        => $this->whenHas('pieces', fn () => (int) $this->pieces),
            'created_at'    => AppTime::api($this->created_at),
            'updated_at'    => AppTime::api($this->updated_at),
            'deleted_at'    => AppTime::api($this->deleted_at),
        ] + $this->authorshipFields($request);
    }
}
