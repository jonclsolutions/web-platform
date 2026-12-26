<?php
/**
 * @file CompanyIdsTest.php
 * @path tests/Apps/Shop/Unit/CompanyIdsTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Check digit of a Czech and a Slovak IČO (CompanyIds).
 */

namespace Tests\Apps\Shop\Unit;

use App\Apps\Shop\Support\CompanyIds;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * @description CompanyIds::isIco() and icoRules() by the country.
 */
class CompanyIdsTest extends TestCase
{
    /**
     * @description A typo in a Czech or Slovak IČO is found, other countries have other numbers; a stored one may stay.
     * @input Right numbers (also with the check digits 0 and 1), wrong ones; '12345678' for CZ, DE, no country and as the stored one.
     * @output true; false; refused, taken ×3.
     */
    public function test_check_digit(): void
    {
        foreach (['12345679', '25596641', '00006947', '69663963', '27074358'] as $ico) {
            $this->assertTrue(CompanyIds::isIco($ico), $ico);
        }
        foreach (['12345678', '1234567', '123456789', 'ABCDEFGH', ''] as $ico) {
            $this->assertFalse(CompanyIds::isIco($ico), $ico);
        }
        $passes = fn (?string $country, ?string $stored = null) => Validator::make(['ico' => '12345678'], ['ico' => CompanyIds::icoRules($country, $stored)])->passes();
        $this->assertSame([false, true, true, true], [$passes('CZ'), $passes('DE'), $passes(null), $passes('SK', '12345678')]);
    }
}
