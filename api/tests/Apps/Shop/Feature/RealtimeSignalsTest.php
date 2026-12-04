<?php
/**
 * @file RealtimeSignalsTest.php
 * @path api/tests/Apps/Shop/Feature/RealtimeSignalsTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Signals of the e-shop (backlog B-02): a new order / a product change tells the
 *   admins of the shop tab to reload the numbers of the menu; the maintenance switch tells them
 *   the state of the application changed. Admins without the tab get nothing.
 * @dependencies ShopApp::notificationModels() / availabilityModels(), RealtimeServiceProvider
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopSiteSetting;
use App\Models\RefreshToken;
use App\Models\User;
use App\Support\Realtime\RealtimeChannels;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

class RealtimeSignalsTest extends TestCase
{
    use ShopFixtures;

    /**
     * @description A live session of an account.
     * @param User $user Account.
     * @param string $family Family.
     * @return string Its channel.
     */
    private function liveSession(User $user, string $family): string
    {
        RefreshToken::create(['user_id' => $user->id, 'token' => hash('sha256', $family), 'family' => $family, 'expires_at' => now()->addDay()]);

        return RealtimeChannels::forSession('admin', $family);
    }

    /**
     * @description New records of the kinds of the menu and the maintenance switch reach the
     *   admins of the shop tab only.
     * @input Admin with view-eshop (session shop), admin without (session web); a new order; the
     *   shop switched to maintenance.
     * @output core.notifications.changed to "shop" only (no ids); core.apps.changed to "shop" only.
     */
    public function test_menu_numbers_and_maintenance_reach_the_shop_admins(): void
    {
        $shop = $this->liveSession($this->userWith(['view-eshop']), 'shop');
        $this->liveSession($this->userWith(['view-web']), 'web');

        $this->order($this->customer());
        $this->realtime->assertSent('core.notifications.changed', fn (array $s) => $s['ids'] === [] && $s['channels'] === [$shop]);

        $this->realtime->reset();
        ShopSiteSetting::create(['is_shop_active' => false, 'maintenance_message' => 'Inventory']);
        $this->realtime->assertSent('core.apps.changed', fn (array $s) => $s['channels'] === [$shop]);
        $this->assertSame([], $this->realtime->sentTo(RealtimeChannels::forSession('admin', 'web')));
    }
}
