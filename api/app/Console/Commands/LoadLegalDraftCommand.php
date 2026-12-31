<?php
/**
 * @file LoadLegalDraftCommand.php
 * @path app/Console/Commands/LoadLegalDraftCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Loads the prepared texts of jonclsolutions.com (resources/legal/jonclsolutions/<document>.<language>.md)
 *   into the DRAFT of a legal document: `php artisan legal:load-draft gdpr`.
 *   - It is run by hand and never by a release: the texts name one company, other installations must not get them.
 *   - A language that already has a draft is left alone and reported; `--replace` puts the new draft instead of it.
 *   - Published versions and the other languages are never touched; visitors see the text only after it is
 *     published in Core → Legal documents.
 * @dependencies DocumentType, DocumentSection, CoreLog.
 */

namespace App\Console\Commands;

use App\Models\Core\CoreLog;
use App\Models\Legal\DocumentSection;
use App\Models\Legal\DocumentType;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class LoadLegalDraftCommand extends Command
{
    /** @var string */
    protected $signature = 'legal:load-draft {document=gdpr : Document, e.g. gdpr} {--replace : Replace a draft that already exists}';

    /** @var string */
    protected $description = 'Loads the prepared legal texts of jonclsolutions.com as a draft (nothing is published).';

    /**
     * @description Loads every prepared language of the document.
     * @return int 0 = loaded or nothing to change, 1 = unknown document or no prepared text.
     */
    public function handle(): int
    {
        $slug = (string) $this->argument('document');
        $type = DocumentType::where('slug', $slug)->first();
        // the name goes into a path - only a slug that exists in the database gets there
        $files = $type ? glob(resource_path("legal/jonclsolutions/{$slug}.*.md")) : [];
        if (!$files) {
            $this->error("No prepared text for the document: {$slug}");

            return self::FAILURE;
        }

        foreach ($files as $file) {
            $this->load($type, explode('.', basename($file))[1], self::sections((string) file_get_contents($file)));
        }

        return self::SUCCESS;
    }

    /**
     * @description Sections of a prepared text: a line "## Heading" starts a section, what stands before the first
     *   one (the file header) is left out.
     * @param string $text Content of the file.
     * @return list<array{heading: string, content: string}>
     */
    public static function sections(string $text): array
    {
        $parts = array_slice(preg_split('/^## /m', str_replace("\r\n", "\n", $text)), 1);

        return array_map(function (string $part) {
            [$heading, $content] = explode("\n", $part, 2) + [1 => ''];

            return ['heading' => trim($heading), 'content' => trim($content)];
        }, $parts);
    }

    /**
     * @description Writes the draft of one language.
     * @param DocumentType $type Document.
     * @param string $lang Language.
     * @param list<array{heading: string, content: string}> $sections sections().
     * @return void
     */
    private function load(DocumentType $type, string $lang, array $sections): void
    {
        $existing = DocumentSection::where('document_type_id', $type->id)->where('lang', $lang);
        $count = (clone $existing)->count();
        if ($count > 0 && !$this->option('replace')) {
            $this->warn("{$lang}: a draft with {$count} sections exists - left as it is (--replace puts the new text instead of it).");

            return;
        }

        DB::transaction(function () use ($type, $lang, $sections, $existing) {
            $existing->delete();
            foreach ($sections as $i => $section) {
                DocumentSection::create($section + ['document_type_id' => $type->id, 'lang' => $lang, 'position' => $i + 1]);
            }
            CoreLog::create([
                'origin'               => 'cli',
                'event_type'           => 'update',
                'module'               => 'Legal',
                'description'          => "Loaded the prepared draft {$type->slug} ({$lang}) from the server console",
                'affected_entity_type' => 'DocumentType',
                'affected_entity_id'   => $type->id,
                'user_id'              => null,
                'context_data'         => ['command' => 'legal:load-draft'],
                'user_id_plain'        => '0',
                'user_plain'           => 'system',
            ]);
        });
        $this->info("{$lang}: draft with " . count($sections) . ' sections loaded. Check it and publish it in Core → Legal documents.');
    }
}
