<?php

/**
 * @file ShopAttributeResource.php
 * @path app/Apps/Shop/Http/Resources/ShopAttributeResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description An attribute with its values for the administration.
 * @dependencies ShopAttribute, WithAuthorship
 */

namespace App\Apps\Shop\Http\Resources;

use App\Apps\Shop\Models\ShopAttributeValue;
use App\Http\Resources\Concerns\WithAuthorship;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Apps\Shop\Models\ShopAttribute
 */
class ShopAttributeResource extends JsonResource
{
    use WithAuthorship;

    /**
     * @param Request $request Current request.
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'           => $this->id,
            'name'         => $this->name,
            'translations' => (object) ($this->translations ?? []),
            'values'       => $this->values->map(fn (ShopAttributeValue $value) => ['id' => $value->id, 'name' => $value->name, 'translations' => (object) ($value->translations ?? [])])->all(),
            'created_at'   => AppTime::api($this->created_at),
            'updated_at'   => AppTime::api($this->updated_at),
        ] + $this->authorshipFields($request);
    }
}
