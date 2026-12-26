<?php

/**
 * @file ManualTest.php
 * @path tests/Apps/Shop/Feature/ManualTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the e-shop part of the manual: the guides without an admin page of their own, the list of the notifications and the
 *   same structure in every language.
 * @dependencies KnowledgeBase, the files of app/Apps/Shop/Resources/knowledge-base, i18n of the e-shop administration
 */

namespace Tests\Apps\Shop\Feature;

use App\Support\KnowledgeBase\KnowledgeBase;
use Tests\TestCase;

/**
 * @description GET /api/knowledge-base for the e-shop and its content files.
 */
class ManualTest extends TestCase
{
    /** @description Guides that describe no single admin page - for everybody who may open the e-shop. */
    private const GUIDES = ['shop-start', 'shop-work', 'shop-buyer'];

    /**
     * @description Pages of the e-shop in one language.
     * @param string $lang Language code.
     * @return array<string, array>
     */
    private function pages(string $lang): array
    {
        return KnowledgeBase::decode(app_path("Apps/Shop/Resources/knowledge-base/{$lang}.json"))['pages'];
    }

    /**
     * @description Leaves only the shape of a text: keys, block types and the numbers of items.
     * @param mixed $value Part of a page.
     * @return mixed
     */
    private function shape(mixed $value): mixed
    {
        return is_array($value) ? array_map(fn ($part) => $this->shape($part), $value) : (is_string($value) ? '' : $value);
    }

    /**
     * @description The guides are the first pages of the e-shop for anybody with its tab, and for nobody else.
     * @input Account with view-eshop only; account without permissions.
     * @output Menu with the three guides, each opens; 404 without the permission.
     */
    public function test_guides_are_for_everybody_in_the_shop(): void
    {
        $this->signIn($this->userWith(['view-eshop']));
        $menu = array_filter($this->getJson('/api/knowledge-base')->assertOk()->json('data'), fn (array $page) => $page['group'] === 'shop');
        $this->assertSame(self::GUIDES, array_column($menu, 'id'));
        foreach (self::GUIDES as $page) {
            $this->getJson("/api/knowledge-base/pages/{$page}")->assertOk();
        }

        $this->signIn($this->userWith([]));
        $this->getJson('/api/knowledge-base/pages/shop-work')->assertNotFound();
    }

    /**
     * @description Whoever sees a notification finds it in the manual by the same name: every kind of the menu is a card of the last chapter.
     * @input `notifications` of the i18n of the administration, chapter `notifications` of the page shop-work, both languages.
     * @output The same names.
     */
    public function test_every_notification_is_explained(): void
    {
        foreach (['cz', 'en'] as $lang) {
            $file = base_path("../erp/src/app/apps/shop/admin/i18n/{$lang}.json");
            if (!is_file($file)) {
                $this->markTestSkipped('The admin frontend (erp) is not next to the API.');
            }
            $kinds = array_values(json_decode((string) file_get_contents($file), true)['notifications']);
            $chapter = collect($this->pages($lang)['shop-work']['sections'])->firstWhere('key', 'notifications');
            $explained = array_column(collect($chapter['blocks'])->firstWhere('type', 'grid')['cards'], 'title');
            $this->assertEqualsCanonicalizing($kinds, $explained, $lang);
        }
    }

    /**
     * @description A chapter, a step or an item added in one language is in the other one too.
     * @input All pages of the e-shop, Czech and English.
     * @output The same shape.
     */
    public function test_languages_have_the_same_structure(): void
    {
        $english = $this->pages('en');
        foreach ($this->pages('cz') as $id => $page) {
            $this->assertSame($this->shape($page), $this->shape($english[$id]), $id);
        }
    }
}
