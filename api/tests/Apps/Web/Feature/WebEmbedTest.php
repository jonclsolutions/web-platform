<?php
/**
 * @file WebEmbedTest.php
 * @path api/tests/Apps/Web/Feature/WebEmbedTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Tests of the website as a host of embedded parts (WebApp::embedPages(),
 *   embedPermissions()): its pages, the permissions of the "Website texts" page, the public answer
 *   of a website with nothing placed.
 * @dependencies Tests\TestCase (InteractsWithAccounts), core EmbedRegistry / CoreEmbedController.
 */

namespace Tests\Apps\Web\Feature;

use App\Support\Embeds\EmbedRegistry;
use Tests\TestCase;

/**
 * @description The website hosting embedded parts.
 */
class WebEmbedTest extends TestCase
{
    /**
     * @description The pages of the website that take embedded parts, each named in cz and en.
     * @input EmbedRegistry::pages('web').
     * @output home, services, references, about-us, contact, faq, knowledge-base, jobs; labels cz + en.
     */
    public function test_pages_of_the_website(): void
    {
        $pages = EmbedRegistry::pages('web');
        $this->assertSame(['home', 'services', 'references', 'about-us', 'contact', 'faq', 'knowledge-base', 'jobs'], array_keys($pages));
        foreach ($pages as $labels) {
            $this->assertNotEmpty($labels['cz'] ?? null);
            $this->assertNotEmpty($labels['en'] ?? null);
        }
    }

    /**
     * @description The admin list follows the permissions of the "Website texts" page; the public
     *   answer of a website with nothing placed is an empty list.
     * @input web-edit-website-view; web-edit-website-update PUT []; guest GET public/embeds/web.
     * @output 200 can_update false + 403 on PUT; 200 can_update true + PUT 200; public 200 [].
     */
    public function test_permissions_and_public_answer(): void
    {
        $this->signIn($this->userWith(['web-edit-website-view']));
        $this->getJson('/api/embeds/web')->assertOk()->assertJsonPath('data.can_update', false)->assertJsonPath('data.pages.0.key', 'home');
        $this->putJson('/api/embeds/web', ['placements' => []])->assertForbidden();

        $this->signIn($this->userWith(['web-edit-website-view', 'web-edit-website-update']));
        $this->getJson('/api/embeds/web')->assertOk()->assertJsonPath('data.can_update', true);
        $this->putJson('/api/embeds/web', ['placements' => []])->assertOk();

        auth()->forgetGuards();
        $this->getJson('/api/public/embeds/web')->assertOk()->assertExactJson(['data' => []]);
    }
}
