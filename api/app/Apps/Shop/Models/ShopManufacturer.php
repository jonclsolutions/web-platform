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

use App\Apps\Shop\Support\Refusal;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasEditVersion;
use App\Models\Concerns\HasHistory;
use App\Models\Legal\SiteSetting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @description One manufacturer.
 * @property string $name
 * @property string $address Whole postal address.
 * @property string $contact E-mail or web page.
 * @property bool $outside_eu Not established in the EU.
 * @property bool $is_own The shop itself - the name, the address and the contact are always the ones of the company profile.
 */
class ShopManufacturer extends Model
{
    use SoftDeletes, HasAuthorship, HasHistory, HasEditVersion;

    /** @var array<int, string> */
    protected $fillable = ['name', 'address', 'contact', 'outside_eu', 'eu_person_name', 'eu_person_address', 'eu_person_contact', 'notes'];

    /** @var array<string, string> */
    protected $casts = ['outside_eu' => 'boolean', 'is_own' => 'boolean'];

    /** @description A manufacturer in the EU needs no responsible person - its old data are not kept. */
    protected static function booted(): void
    {
        static::retrieved(function (ShopManufacturer $manufacturer): void {
            if ($manufacturer->is_own && $company = self::company()) {
                $manufacturer->setRawAttributes($company + $manufacturer->getAttributes(), true);
            }
        });
        static::saving(function (ShopManufacturer $manufacturer): void {
            if (! $manufacturer->outside_eu) {
                $manufacturer->fill(['eu_person_name' => null, 'eu_person_address' => null, 'eu_person_contact' => null]);
            }
        });
    }

    /**
     * @description The shop as the manufacturer of what it makes, created on the first use.
     * @return self
     * @throws \Illuminate\Validation\ValidationException The company profile has no name, address or e-mail - the customer has to see them.
     */
    public static function own(): self
    {
        $company = self::company() ?? throw Refusal::because('SHOP_COMPANY_INCOMPLETE', 'switched_off', 'Fill in the name, the address and the e-mail of the company profile first.');

        $own = self::withTrashed()->where('is_own', true)->first() ?? self::forceCreate($company + ['is_own' => true]);
        if ($own->trashed()) {
            $own->restore();
        }

        return $own;
    }

    /**
     * @description The company profile as the data of a manufacturer.
     * @return array{name: string, address: string, contact: string}|null Null = something is missing.
     */
    private static function company(): ?array
    {
        $profile = SiteSetting::first();
        $data = ['name' => trim((string) $profile?->company_name), 'address' => trim((string) $profile?->address), 'contact' => trim((string) $profile?->contact_email)];

        return in_array('', $data, true) ? null : $data;
    }

    /** @description Its products, those in the trash too (they can come back). */
    public function products(): HasMany
    {
        return $this->hasMany(ShopProduct::class, 'manufacturer_id')->withTrashed();
    }
}
