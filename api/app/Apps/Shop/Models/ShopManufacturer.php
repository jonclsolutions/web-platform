<?php
/**
 * @file ShopManufacturer.php
 * @path app/Apps/Shop/Models/ShopManufacturer.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manufacturer of goods as Article 19 of the Regulation (EU) 2023/988 wants it on the page of a
 *   product: name, postal and electronic address, and the responsible person when it is outside the EU.
 * @note Author and history of the record: HasAuthorship, HasHistory.
 */

namespace App\Apps\Shop\Models;

use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasEditVersion;
use App\Models\Concerns\HasHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @description One manufacturer.
 * @property string $name
 * @property string $address Whole postal address.
 * @property string $contact E-mail or web page.
 * @property bool $outside_eu Not established in the EU.
 */
class ShopManufacturer extends Model
{
    use SoftDeletes, HasAuthorship, HasHistory, HasEditVersion;

    /** @var array<int, string> */
    protected $fillable = ['name', 'address', 'contact', 'outside_eu', 'eu_person_name', 'eu_person_address', 'eu_person_contact', 'notes'];

    /** @var array<string, string> */
    protected $casts = ['outside_eu' => 'boolean'];

    /** @description A manufacturer in the EU needs no responsible person - its old data are not kept. */
    protected static function booted(): void
    {
        static::saving(function (ShopManufacturer $manufacturer): void {
            if (! $manufacturer->outside_eu) {
                $manufacturer->fill(['eu_person_name' => null, 'eu_person_address' => null, 'eu_person_contact' => null]);
            }
        });
    }

    /** @description Its products, those in the trash too (they can come back). */
    public function products(): HasMany
    {
        return $this->hasMany(ShopProduct::class, 'manufacturer_id')->withTrashed();
    }
}
