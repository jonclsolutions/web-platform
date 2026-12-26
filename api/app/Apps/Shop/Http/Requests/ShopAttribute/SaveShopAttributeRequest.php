<?php

/**
 * @file SaveShopAttributeRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopAttribute/SaveShopAttributeRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description An attribute with all its values in their order. One name once, whatever its letter case and accents.
 * @dependencies ShopAttribute, ShopAttributeValue
 */

namespace App\Apps\Shop\Http\Requests\ShopAttribute;

use App\Apps\Shop\Models\ShopAttribute;
use App\Apps\Shop\Models\ShopAttributeValue;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

class SaveShopAttributeRequest extends FormRequest
{
    /** @return bool The route checks the permission. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name'            => ['required', 'string', 'max:50'],
            ...ShopAttribute::translationRules(),
            'values'          => ['present', 'array', 'max:500'],
            'values.*.id'     => ['nullable', 'integer', 'distinct'],
            'values.*.name'   => ['required', 'string', 'max:100'],
            ...ShopAttributeValue::translationRules('values.*.translations'),
        ];
    }

    /**
     * @description Names that differ only by the letter case, accents or spaces are one name.
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $others = ShopAttribute::query()->when($this->route('id'), fn ($q, $id) => $q->whereKeyNot($id))->pluck('name');
            if ($others->contains(fn (string $name) => self::key($name) === self::key($this->input('name')))) {
                $validator->errors()->add('name', 'There is already an attribute with this name.');
            }
            $names = array_map(fn (array $value) => self::key($value['name']), $this->input('values'));
            if (count($names) !== count(array_unique($names))) {
                $validator->errors()->add('values', 'A value is there twice.');
            }
        }];
    }

    /** @description A name for the comparison. */
    private static function key(string $name): string
    {
        $name = Str::squish($name);

        return mb_strtolower(Str::ascii($name)) ?: mb_strtolower($name);
    }
}
