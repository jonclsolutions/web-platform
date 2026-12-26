<?php
/**
 * @file PhoneTest.php
 * @path tests/Apps/Shop/Unit/PhoneTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One shape of the phone numbers of the e-shop (Phone).
 */

namespace Tests\Apps\Shop\Unit;

use App\Apps\Shop\Support\Phone;
use PHPUnit\Framework\TestCase;

/**
 * @description Phone::format() with numbers typed at home and abroad.
 */
class PhoneTest extends TestCase
{
    /**
     * @description A number gets the code of the country when it has none; what is not a number is refused.
     * @input Czech, Slovak, German and Italian numbers with and without the code; short, long and other texts.
     * @output The number with the code; null.
     */
    public function test_format(): void
    {
        foreach ([
            ['777 111 222', null, '+420777111222'], ['00420 777-111-222', null, '+420777111222'], ['420777111222', 'CZ', '+420777111222'],
            ['0901/234 567', 'SK', '+421901234567'], ['+421 (901) 234 567', 'CZ', '+421901234567'], ['0151 23456789', 'DE', '+4915123456789'],
            ['06 1234 5678', 'IT', '+390612345678'], ['777111222', 'Czechia', '+420777111222'], ['777111222', 'US', '+420777111222'],
        ] as [$typed, $country, $number]) {
            $this->assertSame($number, Phone::format($typed, $country), $typed);
        }
        foreach (['', '777', '77711122', '+420 77711122', '+420 7771112223', 'call me', '+1234567890123456', '+0777111222'] as $wrong) {
            $this->assertNull(Phone::format($wrong), $wrong);
        }
    }
}
