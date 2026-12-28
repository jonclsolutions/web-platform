<?php

/**
 * @file KnowledgeBaseTest.php
 * @path api/tests/Feature/Core/KnowledgeBaseTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the internal manual (Knowledge Base): the JSON files are
 *   consistent (every page in every language, known permission keys, valid blocks) and every
 *   user gets only the pages / sections of the permissions they hold; languages and fallback;
 *   every admin page links its own page of the manual (help button "?" of the page).
 * @dependencies
 * - Tests\TestCase (InteractsWithAccounts); resources/knowledge-base/*.json + the knowledge-base
 *   files of the registered applications (the real content);
 *   ../erp/src/app/admin/admin-routing.module.ts + the admin route file of every application
 *   (erp/src/app/apps/<app>/admin/<app>-admin.routes.ts)
 *   (the admin routes, `data.help`).
 */

namespace Tests\Feature\Core;

use App\Support\Apps\AppRegistry;
use App\Support\KnowledgeBase\KnowledgeBase;
use Tests\TestCase;

/**
 * @description /api/knowledge-base, /api/knowledge-base/pages/{id}.
 */
class KnowledgeBaseTest extends TestCase
{
    /** @var string[] Block types the frontend renders (KbArticleComponent). */
    private const BLOCK_TYPES = ['text', 'lead', 'alert', 'image', 'link', 'list', 'grid', 'flow', 'note'];

    /**
     * @var array<string, list<string>> Application id => its manual pages the core or another
     *   application links to. When that application is not installed (removed), a link to them or
     *   to its admin pages is shown as plain text (KbLinkResolver) - not a broken link. When it is
     *   installed, the pages must be its own (checked).
     */
    private const LINKED_APP_PAGES = ['web' => ['edit-website'], 'shop' => []];

    /**
     * @description Decodes one file of the manual - the core file with the files of the
     *   registered applications (as KnowledgeBase merges them).
     * @param string $name File name without .json.
     * @return array<string, mixed>
     */
    private function file(string $name): array
    {
        $merged = KnowledgeBase::decode(resource_path(KnowledgeBase::DIRECTORY . "/{$name}.json"));
        foreach (AppRegistry::apps() as $app) {
            $extra = ($dir = $app->knowledgeBasePath()) ? KnowledgeBase::decode("{$dir}/{$name}.json") : null;
            if ($extra !== null) {
                $merged['pages'] = $name === 'structure' ? [...$merged['pages'], ...$extra['pages']] : $merged['pages'] + $extra['pages'];
            }
        }

        return $merged;
    }

    /**
     * @description The files fit together: unique page ids, every page with texts in every language,
     *   the section keys of structure.json exist in every language, permissions are seeded keys (or
     *   'sysadmin'), every text is a plain string and every block type is known.
     * @input structure.json, cz.json, en.json, BaseDataSeeder::permissions() (core + module data files).
     * @output No inconsistency.
     */
    public function test_content_files_are_consistent(): void
    {
        $structure = $this->file('structure')['pages'];
        $ids = array_column($structure, 'id');
        $this->assertSame($ids, array_unique($ids));
        $known = array_column(\Database\Seeders\BaseDataSeeder::permissions(), 'permission_key');

        $permissions = array_filter(array_merge(
            array_column($structure, 'permission'),
            ...array_map(fn ($p) => array_values($p['sections'] ?? []), $structure)
        ));
        foreach ($permissions as $expression) {
            foreach (explode('|', $expression) as $key) {
                $this->assertTrue($key === 'sysadmin' || in_array($key, $known, true), "Unknown permission '{$key}'.");
            }
        }

        foreach (['cz', 'en'] as $lang) {
            $pages = $this->file($lang)['pages'];
            $this->assertEqualsCanonicalizing($ids, array_keys($pages), "{$lang}.json pages");
            foreach ($structure as $page) {
                $texts = $pages[$page['id']];
                $this->assertIsString($texts['navLabel']);
                $this->assertIsString($texts['header']);
                $keys = array_column($texts['sections'], 'key');
                foreach (array_keys($page['sections'] ?? []) as $key) {
                    $this->assertContains($key, $keys, "{$lang}.json {$page['id']} section {$key}");
                }
                foreach ($texts['sections'] as $section) {
                    foreach ($section['blocks'] as $block) {
                        $this->assertContains($block['type'], self::BLOCK_TYPES);
                    }
                    array_walk_recursive($section, fn ($value) => $this->assertTrue(is_string($value) || is_bool($value), "{$lang}.json {$page['id']}: non-text value"));
                }
            }
        }
    }

    /**
     * @description Access follows the permissions: without any only the general pages; the page of
     *   an admin section with its view permission, its editing chapters only with the matching
     *   action; sysadmin-only chapters / pages for the sysadmin; the developer note is never sent;
     *   a hidden page answers like a missing one.
     * @input Guest; account without permissions; with core-administrators-view; + -update; sysadmin.
     * @output 401; menu = pages without permission; administrators 404; then visible without the
     *   create / update / delete / sysadmin chapters; -update adds chapter 06 and 09 only; sysadmin
     *   every section and edit-roles; no devNote anywhere.
     */
    public function test_pages_follow_the_permissions(): void
    {
        $this->getJson('/api/knowledge-base')->assertStatus(401);
        $structure = collect($this->file('structure')['pages']);
        $sectionKeys = fn ($response) => array_column($response->json('data.sections'), 'key');

        $this->signIn($this->userWith([]));
        $menu = $this->getJson('/api/knowledge-base')->assertOk()->json('data');
        $this->assertSame($structure->whereNull('permission')->pluck('id')->values()->all(), array_column($menu, 'id'));
        $this->getJson('/api/knowledge-base/pages/administrators')->assertNotFound();
        $this->getJson('/api/knowledge-base/pages/introductions')->assertOk()->assertJsonMissingPath('data.devNote');

        $this->signIn($this->userWith(['core-administrators-view']));
        $this->assertContains('administrators', array_column($this->getJson('/api/knowledge-base')->json('data'), 'id'));
        $this->assertNotContains('security-events', array_column($this->getJson('/api/knowledge-base')->json('data'), 'id'));
        $keys = $sectionKeys($this->getJson('/api/knowledge-base/pages/administrators')->assertOk());
        $this->assertContains('chapter-01', $keys);
        foreach (['chapter-04', 'chapter-06', 'chapter-09', 'chapter-10', 'chapter-15', 'chapter-16'] as $hidden) {
            $this->assertNotContains($hidden, $keys);
        }

        $this->signIn($this->userWith(['core-administrators-view', 'core-administrators-update']));
        $keys = $sectionKeys($this->getJson('/api/knowledge-base/pages/administrators'));
        $this->assertContains('chapter-06', $keys);
        $this->assertContains('chapter-09', $keys);
        $this->assertNotContains('chapter-10', $keys);
        $this->assertNotContains('chapter-04', $keys);
        $this->getJson('/api/knowledge-base/pages/edit-roles')->assertNotFound();

        $this->signIn($this->sysadmin());
        // Without the pages whose admin page an application has switched off (AppManifest::switchedOffPages()).
        $off = AppRegistry::switchedOffPages();
        $shown = $structure->reject(fn ($page) => in_array($page['adminPage'] ?? null, $off[$page['group']] ?? [], true));
        $this->assertCount($shown->count(), $this->getJson('/api/knowledge-base')->json('data'));
        $this->assertCount(count($this->file('cz')['pages']['administrators']['sections']), $this->getJson('/api/knowledge-base/pages/administrators')->json('data.sections'));
        $this->getJson('/api/knowledge-base/pages/edit-roles')->assertOk();
        $this->assertStringNotContainsString('devNote', $this->getJson('/api/knowledge-base/pages/administrators')->getContent());
    }

    /**
     * @description The menu lists the chapters of every page: exactly the visible sections with a
     *   heading, each with the index of the section in the page answer (the admin jump target);
     *   chapters the user may not see are not listed.
     * @input Account with core-administrators-view; then sysadmin.
     * @output administrators chapters = headed sections of the page with their indexes; the view
     *   account gets fewer chapters than the sysadmin; every page of the sysadmin menu matches.
     */
    public function test_menu_lists_the_chapters_of_the_pages(): void
    {
        $chaptersOf = function (array $page): array {
            $out = [];
            foreach ($page['sections'] as $i => $section) {
                if (($section['heading'] ?? '') !== '') {
                    $out[] = ['anchor' => $i, 'heading' => $section['heading']];
                }
            }
            return $out;
        };

        $this->signIn($this->userWith(['core-administrators-view']));
        $limited = collect($this->getJson('/api/knowledge-base')->json('data'))->firstWhere('id', 'administrators')['sections'];
        $this->assertSame($chaptersOf($this->getJson('/api/knowledge-base/pages/administrators')->json('data')), $limited);

        $this->signIn($this->sysadmin());
        $menu = collect($this->getJson('/api/knowledge-base')->json('data'));
        $this->assertGreaterThan(count($limited), count($menu->firstWhere('id', 'administrators')['sections']));
        foreach ($menu as $item) {
            $page = $this->getJson('/api/knowledge-base/pages/' . $item['id'])->json('data');
            $this->assertSame($chaptersOf($page), $item['sections'], $item['id']);
        }
    }

    /**
     * @description Languages: the requested one; an unknown one falls back to English; an invalid
     *   code is Czech; an unknown or malformed page id is 404.
     * @input sysadmin; lang en / xx / '../x'; page 'nope' and 'Bad_Id'.
     * @output en header 'User Account Management'; xx the same; invalid code the Czech header;
     *   404, 404.
     */
    public function test_languages_and_unknown_pages(): void
    {
        $this->signIn($this->sysadmin());
        $en = $this->file('en')['pages']['administrators']['header'];
        $cz = $this->file('cz')['pages']['administrators']['header'];

        $this->getJson('/api/knowledge-base/pages/administrators?lang=en')->assertJsonPath('data.header', $en);
        $this->getJson('/api/knowledge-base/pages/administrators?lang=xx')->assertJsonPath('data.header', $en);
        $this->getJson('/api/knowledge-base/pages/administrators?lang=../x')->assertJsonPath('data.header', $cz);
        $this->assertSame($this->file('en')['pages']['introductions']['navLabel'],
            collect($this->getJson('/api/knowledge-base?lang=en')->json('data'))->firstWhere('id', 'introductions')['label']);
        $this->getJson('/api/knowledge-base/pages/nope')->assertNotFound();
        $this->getJson('/api/knowledge-base/pages/Bad_Id')->assertNotFound();
    }

    /**
     * @description Every admin page (the core in admin-routing.module.ts, every application in
     *   apps/<app>/admin/*-admin.routes.ts) has its help topic (`data.help`) and it is a page of the
     *   manual for the same readers: the same permission as the route, null for a page without one,
     *   'sysadmin' for a sysadminGuard page.
     * @input The real admin routes of the core and the applications, the merged structure.json.
     * @output The 15 pages of the core and at least one page of every application whose admin
     *   route file exists, each with an existing manual page of its permission; no manual page
     *   used twice.
     */
    public function test_every_admin_page_links_its_manual_page(): void
    {
        $routing = base_path('../erp/src/app/admin/admin-routing.module.ts');
        if (!is_file($routing)) {
            $this->markTestSkipped('The admin frontend (erp) is not next to the API.');
        }

        $pages = collect($this->file('structure')['pages'])->keyBy('id');
        $checked = [];
        $check = function (string $module, string $line) use ($pages, &$checked): void {
            if (!preg_match("/\\{ path: '([a-z-]+)', (?:component: \\w+|loadComponent: )/", $line, $match)) {
                return;
            }
            $route = "{$module}/{$match[1]}";
            $this->assertMatchesRegularExpression("/help: '[a-z0-9-]+'/", $line, "{$route}: missing data.help");
            preg_match("/help: '([a-z0-9-]+)'/", $line, $help);
            preg_match("/permission: '([^']+)'/", $line, $permission);
            $expected = $permission[1] ?? (str_contains($line, 'sysadminGuard') ? 'sysadmin' : null);

            $this->assertTrue($pages->has($help[1]), "{$route}: no manual page '{$help[1]}'");
            $this->assertSame($expected, $pages[$help[1]]['permission'], "{$route}: other readers than the manual page '{$help[1]}'");
            $checked[$route] = $help[1];
        };

        $inCore = false;
        foreach (file($routing) as $line) {
            if (preg_match("/^\\s*path: '(\\w+)',/", $line, $match)) {
                $inCore = $match[1] === 'core';
                continue;
            }
            // The error pages (forbidden, 404) after the modules are no admin pages.
            if ($inCore && !str_contains($line, 'AdminErrorPageComponent')) {
                $check('core', $line);
            }
        }
        foreach (glob(base_path('../erp/src/app/apps/*/admin/*-admin.routes.ts')) as $file) {
            $app = basename(dirname($file, 2));
            foreach (file($file) as $line) {
                $check($app, $line);
            }
        }

        $perModule = array_count_values(array_map(fn (string $route) => strtok($route, '/'), array_keys($checked)));
        $this->assertSame(16, $perModule['core'] ?? 0, 'core pages');
        foreach (glob(base_path('../erp/src/app/apps/*/admin/*-admin.routes.ts')) as $file) {
            $app = basename(dirname($file, 2));
            $this->assertGreaterThan(0, $perModule[$app] ?? 0, "{$app} pages");
        }
        $this->assertSame(count($checked), count(array_unique($checked)));
    }

    /**
     * @description Search: only the pages and sections the user may see, every word (at least 2
     *   characters), case and diacritics ignored, a match in a heading first; each result has the
     *   section index (kb-s-N), a snippet without the link markup and the highlights of the words;
     *   a too short query finds nothing, a too long one is refused; guests get 401.
     * @input guest; account with no permission: "spravovat účty" (administrators needs a permission);
     *   with core-administrators-view: "AKTIVACNI odkaz"; "a"; 501 characters.
     * @output 401; no administrators result; then results of administrators with the words
     *   highlighted (case / diacritics ignored), anchors of sections, no "](" in a snippet; [];
     *   422.
     */
    public function test_search_follows_the_permissions(): void
    {
        $this->getJson('/api/knowledge-base/search?q=jazyk')->assertStatus(401);

        $this->signIn($this->userWith([]));
        $pages = array_column($this->getJson('/api/knowledge-base/search?q=' . urlencode('spravovat účty'))->assertOk()->json('data'), 'page');
        $this->assertNotContains('administrators', $pages);

        $this->signIn($this->userWith(['core-administrators-view']));
        $results = $this->getJson('/api/knowledge-base/search?q=' . urlencode('AKTIVACNI odkaz'))->assertOk()->json('data');
        $this->assertNotEmpty($results);
        $this->assertContains('administrators', array_column($results, 'page'));
        $page = $this->getJson('/api/knowledge-base/pages/administrators')->json('data');
        foreach ($results as $result) {
            $this->assertStringNotContainsString('](', $result['snippet']);
            $this->assertNotEmpty($result['highlights']);
            foreach ($result['highlights'] as [$at, $length]) {
                $word = KnowledgeBase::normalize(mb_substr($result['snippet'], $at, $length));
                $this->assertTrue(str_starts_with($word, 'aktivacni') || str_starts_with($word, 'odkaz'), $word);
            }
            if ($result['page'] === 'administrators' && $result['anchor'] !== null) {
                $this->assertSame($page['sections'][$result['anchor']]['heading'] ?? '', $result['heading']);
            }
        }
        $this->assertNotContains('chapter-10', array_column(array_filter($results, fn ($r) => $r['page'] === 'administrators'), 'heading'));

        $this->assertSame([], $this->getJson('/api/knowledge-base/search?q=a')->json('data'));
        $this->getJson('/api/knowledge-base/search?q=' . str_repeat('x', 501))->assertStatus(422);
        $this->assertSame(['jazyku', 'kod'], KnowledgeBase::queryWords('  Jazyků, KÓD! a  '));
        $this->assertSame(['jazyk', 'kod'], KnowledgeBase::queryStems('  Jazyků, KÓD! a  '));
        $this->assertSame(mb_strlen('Čeština Ů'), mb_strlen(KnowledgeBase::normalize('Čeština Ů')));
    }

    /**
     * @description Word forms: the endings of Czech (and the English plural) are left out, a word
     *   must begin with the stem ("log" is not found in "catalog"), the page about the words comes
     *   first, at most 3 sections of one page.
     * @input stems of typical words; hasWordStart; sysadmin searching 'jazyků', 'zákazníci',
     *   'roli', 'Logy', 'objednávek', 'smazat jazyk'.
     * @output jazyky / jazyků / jazykem → jazyk, zákazníci → zakazni, orders → order, role → rol;
     *   'catalog' without 'log'; first results languages, shop-customers, edit-roles, a log page,
     *   an order page, languages (a page of a removed application is not expected); no page more
     *   than 3 times.
     */
    public function test_search_finds_the_forms_of_the_words(): void
    {
        foreach (['jazyky' => 'jazyk', 'jazyku' => 'jazyk', 'jazykem' => 'jazyk', 'zakaznici' => 'zakazni', 'orders' => 'order', 'role' => 'rol', 'kod' => 'kod'] as $word => $stem) {
            $this->assertSame($stem, KnowledgeBase::stem($word), $word);
        }
        $this->assertFalse(KnowledgeBase::hasWordStart('catalog', 'log'));
        $this->assertTrue(KnowledgeBase::hasWordStart('catalog, logy', 'log'));

        $this->signIn($this->sysadmin());
        $first = fn (string $query) => $this->getJson('/api/knowledge-base/search?q=' . urlencode($query))->assertOk()->json('data');
        $installedPages = array_column($this->file('structure')['pages'], 'id');
        foreach (['jazyků' => ['languages'], 'zákazníci' => ['shop-customers'], 'roli' => ['edit-roles'],
            'Logy' => ['core-logs', 'web-logs', 'shop-logs', 'project-portal-logs'], 'objednávek' => ['shop-orders', 'sales-orders'],
            'smazat jazyk' => ['languages']] as $query => $pages) {
            // the pages of a removed application are not expected (the core pages always are)
            $pages = array_values(array_intersect($pages, $installedPages));
            if ($pages === []) {
                continue;
            }
            $results = $first($query);
            $this->assertNotEmpty($results, $query);
            $this->assertContains($results[0]['page'], $pages, $query);
            $this->assertLessThanOrEqual(3, max(array_count_values(array_column($results, 'page'))), $query);
        }
    }

    /**
     * @description Every link of the manual's texts (`[text](target)`) leads somewhere: `#key` to a
     *   section of the same page, `kb:page` / `kb:page#key` to an existing page (and its section),
     *   `/admin/…` to a page of the admin routes (core or an application), `https://` / `mailto:` /
     *   `tel:` outside; nothing else. A link to a page of an application that is not installed
     *   (LINKED_APP_PAGES) stays plain text - allowed, so an application may be removed.
     * @input Every page of every language file (core + installed applications), the admin route
     *   files.
     * @output No broken link (the message names the page and the target); the listed pages of an
     *   installed application are its own.
     */
    public function test_links_of_the_texts_lead_somewhere(): void
    {
        $structure = collect($this->file('structure')['pages'])->pluck('id')->all();
        $adminPaths = [];
        $routing = (string) file_get_contents(base_path('../erp/src/app/admin/admin-routing.module.ts'));
        $core = substr($routing, (int) strpos($routing, "path: 'core'"));
        preg_match_all("/\\{ path: '([a-z0-9-]+)', component:/", $core, $m);
        foreach ($m[1] as $path) {
            $adminPaths[] = "/admin/core/{$path}";
        }
        foreach (glob(base_path('../erp/src/app/apps/*/admin/*-admin.routes.ts')) as $file) {
            $app = basename(dirname($file, 2));
            preg_match_all("/path: '([a-z0-9-]+)'/", (string) file_get_contents($file), $m);
            foreach ($m[1] as $path) {
                $adminPaths[] = "/admin/{$app}/{$path}";
            }
        }
        $this->assertContains('/admin/core/languages', $adminPaths);

        $installed = AppRegistry::apps();
        $absentPages = [];
        foreach (self::LINKED_APP_PAGES as $appId => $pageIds) {
            $app = $installed[$appId] ?? null;
            if ($app === null) {
                $absentPages = [...$absentPages, ...$pageIds];
                continue;
            }
            $own = array_column(KnowledgeBase::decode("{$app->knowledgeBasePath()}/structure.json")['pages'] ?? [], 'id');
            $this->assertSame([], array_values(array_diff($pageIds, $own)), "Manual pages of {$appId}");
        }
        $absentModule = fn (string $target) => ($module = explode('/', $target)[2] ?? '') !== 'core'
            && array_key_exists($module, self::LINKED_APP_PAGES) && !isset($installed[$module]);

        $broken = [];
        $count = 0;
        foreach (['cz', 'en'] as $lang) {
            $pages = $this->file($lang)['pages'];
            $keysOf = fn (string $id) => array_values(array_filter(array_column($pages[$id]['sections'] ?? [], 'key')));
            foreach ($pages as $id => $page) {
                preg_match_all('/\[([^\]\n]+)\]\(([^)\s]+)\)/u', json_encode($page, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $links, PREG_SET_ORDER);
                foreach ($links as [, , $target]) {
                    $count++;
                    $ok = match (true) {
                        str_starts_with($target, '#') => in_array(substr($target, 1), $keysOf($id), true),
                        str_starts_with($target, 'kb:') => (function () use ($target, $structure, $keysOf, $absentPages) {
                            [$pageId, $key] = array_pad(explode('#', substr($target, 3), 2), 2, null);
                            return in_array($pageId, $absentPages, true)
                                || (in_array($pageId, $structure, true) && ($key === null || in_array($key, $keysOf($pageId), true)));
                        })(),
                        str_starts_with($target, '/admin/') => $absentModule($target)
                            || in_array(strtok($target, '?#'), $adminPaths, true)
                            || in_array(implode('/', array_slice(explode('/', strtok($target, '?#')), 0, 4)), $adminPaths, true),
                        default => preg_match('#^(https://|mailto:|tel:)#', $target) === 1,
                    };
                    if (!$ok) {
                        $broken[] = "{$lang}/{$id}: {$target}";
                    }
                }
            }
        }
        $this->assertGreaterThan(50, $count);
        $this->assertSame([], $broken);
    }
}
