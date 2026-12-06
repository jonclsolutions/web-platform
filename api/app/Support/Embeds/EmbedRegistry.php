<?php
/**
 * @file EmbedRegistry.php
 * @path app/Support/Embeds/EmbedRegistry.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Embedded parts of the public pages: what the applications offer to embed
 *   (AppManifest::embeds() - e.g. the reservation form of an event), the pages that may host them
 *   (AppManifest::embedPages() - e.g. the pages of the website) and where an administrator placed
 *   them (core_embed_placements). Neither side knows the other: a removed / switched-off
 *   application simply offers or hosts nothing, its placements are skipped.
 * @note Only the same site for now - a part is shown in an iframe of its own address (the
 *   frame-ancestors 'self' of the web server); the path is checked to stay on the site.
 * @dependencies AppRegistry, CoreEmbedPlacement
 */

namespace App\Support\Embeds;

use App\Models\Core\CoreEmbedPlacement;
use App\Support\Apps\AppRegistry;
use Illuminate\Support\Facades\Log;
use Throwable;

final class EmbedRegistry
{
    /** @description Shape of a key of an offered part (`booking.event.12`). */
    public const KEY_PATTERN = '/^[a-z][a-z0-9-]{0,39}(\.[a-z0-9_-]{1,60}){1,3}$/';

    /** @description Shape of a path of the site (no scheme, host, `..`, query or fragment). */
    public const PATH_PATTERN = '#^/[a-z0-9][a-z0-9/_-]{0,199}$#';

    /** @description Most parts on one page. */
    public const MAX_PER_PAGE = 10;

    /**
     * @description Everything the switched-on applications offer now: key => item (+ `app`).
     *   An application failing to list its parts is skipped (logged), so one fault never hides
     *   the parts of the others; an item of a wrong shape is skipped.
     * @return array<string, array{key: string, app: string, label_i18n: array<string, string>, path: string}>
     */
    public static function items(): array
    {
        $items = [];
        foreach (AppRegistry::apps() as $id => $app) {
            try {
                $offered = $app->embeds();
            } catch (Throwable $e) {
                Log::warning("Embeds of {$id} could not be listed: " . $e::class);
                continue;
            }
            foreach ($offered as $item) {
                if (!self::valid($item, (string) $id)) {
                    continue;
                }
                $items[$item['key']] = [
                    'key' => $item['key'],
                    'app' => (string) $id,
                    'label_i18n' => array_filter((array) $item['label_i18n'], fn ($text) => is_string($text) && $text !== ''),
                    'path' => $item['path'],
                ];
            }
        }

        return $items;
    }

    /**
     * @description Pages of a switched-on application that may host parts ([] = none).
     * @param string $module Application id.
     * @return array<string, array<string, string>>
     */
    public static function pages(string $module): array
    {
        return AppRegistry::app($module)?->embedPages() ?? [];
    }

    /**
     * @description The stored placements of a host application in their order, only on its pages
     *   (not the parts that are gone - see resolved()).
     * @param string $module Host application id.
     * @return array<int, array{page: string, embed: string}>
     */
    public static function placements(string $module): array
    {
        $pages = self::pages($module);

        return CoreEmbedPlacement::query()->where('module', $module)->orderBy('page_key')->orderBy('sort_order')->orderBy('id')
            ->get(['page_key', 'embed_key'])
            ->filter(fn (CoreEmbedPlacement $row) => isset($pages[$row->page_key]))
            ->map(fn (CoreEmbedPlacement $row) => ['page' => $row->page_key, 'embed' => $row->embed_key])
            ->values()->all();
    }

    /**
     * @description What the public pages of a host application show: its placements whose part is
     *   offered now, with the path and the title of the frame.
     * @param string $module Host application id.
     * @return array<int, array{page: string, key: string, path: string, label_i18n: array<string, string>}>
     */
    public static function resolved(string $module): array
    {
        $items = self::items();
        $out = [];
        foreach (self::placements($module) as $placement) {
            $item = $items[$placement['embed']] ?? null;
            if ($item === null || $item['app'] === $module) {
                continue;
            }
            $out[] = ['page' => $placement['page'], 'key' => $item['key'], 'path' => $item['path'], 'label_i18n' => $item['label_i18n']];
        }

        return $out;
    }

    /**
     * @description An offered item is usable: its key belongs to the application, the path stays
     *   on the site.
     * @param mixed $item Item of AppManifest::embeds().
     * @param string $app Application id.
     * @return bool
     */
    private static function valid(mixed $item, string $app): bool
    {
        return is_array($item)
            && is_string($item['key'] ?? null) && preg_match(self::KEY_PATTERN, $item['key']) === 1
            && str_starts_with($item['key'], $app . '.')
            && is_string($item['path'] ?? null) && preg_match(self::PATH_PATTERN, $item['path']) === 1
            && !str_contains($item['path'], '//') && !str_contains($item['path'], '..')
            && is_array($item['label_i18n'] ?? null);
    }
}
