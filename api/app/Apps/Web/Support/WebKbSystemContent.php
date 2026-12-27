<?php
/**
 * @file WebKbSystemContent.php
 * @path app/Apps/Web/Support/WebKbSystemContent.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The content of the public knowledge base about what a system includes (2026-12):
 *   own administration, devices and languages, access, history, attacks, GDPR, server, monitoring
 *   and backups, updates, handover and support - texts in cz / en / de / fr / pl, without images, shipped in
 *   `Resources/kb-content/content.json`. install() replaces the whole knowledge base
 *   (introduction, blocks, sub-blocks) with it and removes the images of the replaced blocks; untouched() tells whether the current
 *   content was never changed in the administration (then a release may replace it on its own).
 * @note The texts keep only the languages of the web (WebContentLanguages::codes(), Czech always),
 *   like a save in the administration.
 * @dependencies WebKbSection, WebKbItem, WebKbImage, WebContentLanguages
 */

namespace App\Apps\Web\Support;

use App\Apps\Web\Models\WebKbItem;
use App\Apps\Web\Models\WebKbSection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class WebKbSystemContent
{
    /** @description Folder of the shipped content (content.json). */
    public const SOURCE = __DIR__ . '/../Resources/kb-content';

    /**
     * @description The shipped content.
     * @return array{intro: array, sections: array<int, array>}
     * @throws RuntimeException When content.json is missing or not valid.
     */
    public static function content(): array
    {
        $data = json_decode((string) @file_get_contents(self::SOURCE . '/content.json'), true);
        if (!is_array($data) || ($data['format'] ?? null) !== 1 || !isset($data['intro'], $data['sections'])) {
            throw new RuntimeException('The shipped knowledge base content is missing or not valid.');
        }

        return $data;
    }

    /**
     * @description Whether the current knowledge base was never changed in the administration:
     *   no row was saved after it was created and no block has an image. An empty knowledge base
     *   counts as untouched.
     * @return bool
     */
    public static function untouched(): bool
    {
        $edited = fn (string $table) => DB::table($table)->whereColumn('updated_at', '!=', 'created_at')->exists();

        return !$edited('web_kb_sections') && !$edited('web_kb_items')
            && !DB::table('web_kb_sections')->whereNotNull('image_path')->exists();
    }

    /**
     * @description Replaces the whole knowledge base with the shipped content.
     * @return array{blocks: int, items: int} What was written.
     */
    public static function install(): array
    {
        $content = self::content();
        $languages = array_values(array_unique(array_merge(['cz'], WebContentLanguages::codes())));
        $pick = fn (array $texts) => array_intersect_key($texts, array_flip($languages));

        $oldImages = DB::table('web_kb_sections')->whereNotNull('image_path')->pluck('image_path')->all();
        $written = ['blocks' => 0, 'items' => 0];

        DB::transaction(function () use ($content, $pick, &$written) {
            WebKbItem::query()->delete();
            WebKbSection::query()->delete();

            WebKbSection::create([
                'is_intro' => true,
                'heading_i18n' => $pick($content['intro']['heading']),
                'text_i18n' => $pick($content['intro']['text']),
                'is_active' => true,
                'sort_order' => 0,
            ]);

            foreach (array_values($content['sections']) as $index => $block) {
                $section = WebKbSection::create([
                    'is_intro' => false,
                    'heading_i18n' => $pick($block['heading']),
                    'text_i18n' => $pick($block['text']),
                    'is_active' => true,
                    'sort_order' => $index + 1,
                ]);
                $written['blocks']++;

                foreach (array_values($block['items']) as $order => $item) {
                    WebKbItem::create([
                        'section_id' => $section->id,
                        'title_i18n' => $pick($item['title']),
                        'text_i18n' => $pick($item['text']),
                        'sort_order' => $order,
                    ]);
                    $written['items']++;
                }
            }
        });

        foreach ($oldImages as $path) {
            WebKbImage::deleteFile($path);
        }

        return $written;
    }
}
