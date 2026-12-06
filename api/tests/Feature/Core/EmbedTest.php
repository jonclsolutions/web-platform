<?php
/**
 * @file EmbedTest.php
 * @path api/tests/Feature/Core/EmbedTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Tests of the embedded parts of the public pages (EmbedRegistry, CoreEmbedController)
 *   with two test applications only (the core depends on no real one): what is offered (a wrong
 *   key / path or a failing application skipped), the admin list and the permissions of the host,
 *   saving the whole list (order, unknown page / part, twice, too many, a stored part no longer
 *   offered kept), the public answer (only offered parts, 404 for an application hosting nothing).
 * @dependencies Tests\TestCase (InteractsWithAccounts), test manifests EmbedHostApp / EmbedOfferApp.
 */

namespace Tests\Feature\Core;

use App\Models\Core\CoreEmbedPlacement;
use App\Models\Core\CoreLog;
use App\Support\Apps\AppManifest;
use App\Support\Embeds\EmbedRegistry;
use RuntimeException;
use Tests\TestCase;

/**
 * @description Embedded parts of the public pages.
 */
class EmbedTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        EmbedOfferApp::$events = ['a' => 'Kurz A', 'b' => 'Kurz B'];
        EmbedOfferApp::$fail = false;
        config(['apps.apps' => [EmbedHostApp::class, EmbedOfferApp::class, EmbedFailingApp::class], 'apps.enabled' => []]);
    }

    /**
     * @description The offered parts: valid ones keyed, a wrong key (another application, bad
     *   shape), an external / climbing path and a non-array skipped; a failing application skipped;
     *   the pages of the host; nothing for an unknown application.
     * @input EmbedOfferApp (2 events + 4 wrong items), EmbedFailingApp (throws).
     * @output keys host.self, offer.list, offer.event.a, offer.event.b with their application and
     *   empty labels dropped; pages of host home / about; pages('nope') [].
     */
    public function test_offered_parts_and_pages(): void
    {
        $items = EmbedRegistry::items();
        $this->assertSame(['host.self', 'offer.list', 'offer.event.a', 'offer.event.b'], array_keys($items));
        $this->assertSame(['key' => 'offer.event.a', 'app' => 'offer', 'label_i18n' => ['cz' => 'Kurz A'], 'path' => '/offer/embed/a'], $items['offer.event.a']);
        $this->assertSame(['home', 'about'], array_keys(EmbedRegistry::pages('host')));
        $this->assertSame([], EmbedRegistry::pages('nope'));
    }

    /**
     * @description The admin of the host: a guest 401; without the permission 403; view sees the
     *   list (can_update false) and cannot save (403 + a denied log line); an application hosting
     *   nothing 404; update saves the list in its order per page.
     * @input guest; account without permissions; view-host; offer (hosts nothing); edit-host PUT.
     * @output as described; placements home: [offer.event.b, offer.list], about: [offer.event.a].
     */
    public function test_admin_list_and_permissions(): void
    {
        $this->getJson('/api/embeds/host')->assertUnauthorized();
        $this->signIn($this->userWith([]));
        $this->getJson('/api/embeds/host')->assertForbidden();

        $this->signIn($this->userWith(['view-host']));
        $this->getJson('/api/embeds/host')->assertOk()
            ->assertJsonPath('data.can_update', false)
            ->assertJsonPath('data.pages.0', ['key' => 'home', 'label_i18n' => ['cz' => 'Úvod', 'en' => 'Home']])
            ->assertJsonPath('data.items.1.key', 'offer.event.a')
            ->assertJsonPath('data.placements', []);
        $this->putJson('/api/embeds/host', ['placements' => []])->assertForbidden();
        $this->assertTrue(CoreLog::where('event_type', 'update_denied')->where('module', 'Embeds:host')->exists());
        $this->getJson('/api/embeds/offer')->assertNotFound();

        $this->signIn($this->userWith(['edit-host']));
        $this->putJson('/api/embeds/host', ['placements' => [
            ['page' => 'home', 'embed' => 'offer.event.b'],
            ['page' => 'about', 'embed' => 'offer.event.a'],
            ['page' => 'home', 'embed' => 'offer.list'],
        ]])->assertOk()->assertJsonPath('data.placements', [
            ['page' => 'about', 'embed' => 'offer.event.a'],
            ['page' => 'home', 'embed' => 'offer.event.b'],
            ['page' => 'home', 'embed' => 'offer.list'],
        ]);
        $this->assertSame([0, 1], CoreEmbedPlacement::query()->where('page_key', 'home')->orderBy('embed_key')->pluck('sort_order')->all());
        $this->assertSame('Embedded parts of the pages saved: 3', CoreLog::where('module', 'Embeds:host')->where('event_type', 'update')->value('description'));
    }

    /**
     * @description Wrong lists are refused: an unknown page, a part not offered, a part twice on a
     *   page, more than 10 on a page, a missing list, extra keys; a part stored before and no
     *   longer offered may stay.
     * @input PUTs as named (sysadmin); then event b gone and the list kept.
     * @output 422 each; the stored b kept (200).
     */
    public function test_wrong_lists_are_refused(): void
    {
        $this->signIn($this->sysadmin());
        $put = fn (array $placements) => $this->putJson('/api/embeds/host', ['placements' => $placements]);
        $put([['page' => 'shop', 'embed' => 'offer.list']])->assertStatus(422)->assertJsonValidationErrors('placements.0.page');
        $put([['page' => 'home', 'embed' => 'offer.event.z']])->assertStatus(422)->assertJsonValidationErrors('placements.0.embed');
        $put([['page' => 'home', 'embed' => 'offer.list'], ['page' => 'home', 'embed' => 'offer.list']])->assertStatus(422)->assertJsonValidationErrors('placements.1.embed');
        $this->putJson('/api/embeds/host', [])->assertStatus(422)->assertJsonValidationErrors('placements');
        $put([['page' => 'home', 'embed' => 'offer.list', 'src' => 'https://evil.test']])->assertStatus(422);

        EmbedOfferApp::$events = array_combine(range('a', 'k'), range('a', 'k'));
        $many = array_map(fn (string $id) => ['page' => 'home', 'embed' => "offer.event.{$id}"], range('a', 'k'));
        $put($many)->assertStatus(422)->assertJsonValidationErrors('placements.10.page');

        EmbedOfferApp::$events = ['a' => 'Kurz A', 'b' => 'Kurz B'];
        $put([['page' => 'home', 'embed' => 'offer.event.b']])->assertOk();
        EmbedOfferApp::$events = ['a' => 'Kurz A'];
        $put([['page' => 'home', 'embed' => 'offer.event.b'], ['page' => 'about', 'embed' => 'offer.event.a']])->assertOk();
    }

    /**
     * @description The public answer: only the parts offered now with their path and titles; an
     *   application hosting nothing 404; a placement on a page the host no longer has skipped.
     * @input placements home: b, list; about: a; a row on page 'gone'; then b no longer offered.
     * @output 3 parts in order (about first); then 2; offer 404.
     */
    public function test_public_answer(): void
    {
        foreach ([['home', 'offer.event.b', 0], ['home', 'offer.list', 1], ['about', 'offer.event.a', 0], ['gone', 'offer.list', 0]] as [$page, $embed, $sort]) {
            CoreEmbedPlacement::query()->create(['module' => 'host', 'page_key' => $page, 'embed_key' => $embed, 'sort_order' => $sort]);
        }
        $this->getJson('/api/public/embeds/host')->assertOk()->assertExactJson(['data' => [
            ['page' => 'about', 'key' => 'offer.event.a', 'path' => '/offer/embed/a', 'label_i18n' => ['cz' => 'Kurz A']],
            ['page' => 'home', 'key' => 'offer.event.b', 'path' => '/offer/embed/b', 'label_i18n' => ['cz' => 'Kurz B']],
            ['page' => 'home', 'key' => 'offer.list', 'path' => '/offer/embed', 'label_i18n' => ['cz' => 'Přehled', 'en' => 'Overview']],
        ]]);
        EmbedOfferApp::$events = ['a' => 'Kurz A'];
        $this->assertCount(2, $this->getJson('/api/public/embeds/host')->json('data'));
        $this->getJson('/api/public/embeds/offer')->assertNotFound();
    }
}

/**
 * @description Test host: two pages, its own permissions, the core log.
 */
final class EmbedHostApp extends AppManifest
{
    /** @description Test id. */
    public function id(): string
    {
        return 'host';
    }

    /** @description Test tab permission. */
    public function tabPermission(): string
    {
        return 'view-host';
    }

    /** @description The core log (any log model). */
    public function logModel(): string
    {
        return CoreLog::class;
    }

    /** @description Two pages. */
    public function embedPages(): array
    {
        return ['home' => ['cz' => 'Úvod', 'en' => 'Home'], 'about' => ['cz' => 'O nás']];
    }

    /** @description Its permissions. */
    public function embedPermissions(): ?array
    {
        return ['view' => 'view-host', 'update' => 'edit-host'];
    }

    /** @description It offers a part of its own (never offered to itself). */
    public function embeds(): array
    {
        return [['key' => 'host.self', 'label_i18n' => ['cz' => 'Sám'], 'path' => '/host/embed']];
    }
}

/**
 * @description Test offering application: an overview, its events and wrong items.
 */
final class EmbedOfferApp extends AppManifest
{
    /** @var array<string, string> Id => name of the offered events. */
    public static array $events = [];

    /** @var bool Throw while listing. */
    public static bool $fail = false;

    /** @description Test id. */
    public function id(): string
    {
        return 'offer';
    }

    /** @description Test tab permission. */
    public function tabPermission(): string
    {
        return 'view-offer';
    }

    /** @description The core log. */
    public function logModel(): string
    {
        return CoreLog::class;
    }

    /** @description An overview, the events and four wrong items. */
    public function embeds(): array
    {
        $items = [['key' => 'offer.list', 'label_i18n' => ['cz' => 'Přehled', 'en' => 'Overview', 'de' => ''], 'path' => '/offer/embed']];
        foreach (self::$events as $id => $name) {
            $items[] = ['key' => "offer.event.{$id}", 'label_i18n' => ['cz' => $name], 'path' => "/offer/embed/{$id}"];
        }

        return array_merge($items, [
            ['key' => 'host.steal', 'label_i18n' => [], 'path' => '/x'],
            ['key' => 'offer.bad', 'label_i18n' => [], 'path' => 'https://evil.test/x'],
            ['key' => 'offer.up', 'label_i18n' => [], 'path' => '/offer/../admin'],
            'not an item',
        ]);
    }
}

/**
 * @description Test application failing to list its parts.
 */
final class EmbedFailingApp extends AppManifest
{
    /** @description Test id. */
    public function id(): string
    {
        return 'failing';
    }

    /** @description Test tab permission. */
    public function tabPermission(): string
    {
        return 'view-failing';
    }

    /** @description The core log. */
    public function logModel(): string
    {
        return CoreLog::class;
    }

    /** @description Throws. */
    public function embeds(): array
    {
        throw new RuntimeException('Database gone');
    }
}
