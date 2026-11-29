<?php
/**
 * @file 2026_11_30_000004_legal_document_versions.php
 * @path api/database/migrations/2026_11_30_000004_legal_document_versions.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Published versions of the legal documents (DocumentVersion) - the sections of the
 *   admin become the draft, visitors see the published version:
 *   1. table document_versions;
 *   2. sections of one document type and language sharing a position get distinct positions
 *      (1, 2 … in the current order) - a new section used to take "count + 1";
 *   3. the current sections of every document type and language become version 1 exactly as
 *      visitors saw them (applying from the day of their last change, numbers in the headings
 *      kept - auto_numbering false), so the hash kept by the e-shop orders still finds the wording;
 *   4. the drafts lose the hand-written number of their headings ("1. Intro" → "Intro") - the
 *      public page numbers the sections of the next versions itself;
 *   5. a position is unique within a document type and language.
 * @note down() drops the table and the index; the numbers of the headings are not put back.
 * @dependencies LegalDocuments::hash() (the same wording hash as TermsVersion keeps).
 */

use App\Support\Legal\LegalDocuments;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Name of the unique index of the positions. */
    private const POSITION_INDEX = 'document_sections_type_lang_position_unique';

    /**
     * @description Creates the versions, version 1 of the current texts and the unique positions.
     * @return void
     */
    public function up(): void
    {
        if (!Schema::hasTable('document_versions')) {
            Schema::create('document_versions', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('document_type_id');
                $t->string('lang', 5);
                $t->unsignedInteger('version')->comment('Number within the document type and language');
                $t->date('effective_from')->comment('Day from which the version applies');
                $t->dateTime('published_at');
                $t->unsignedInteger('published_by')->nullable();
                $t->boolean('auto_numbering')->default(true)->comment('The public page numbers the headings');
                $t->longText('sections')->comment('JSON [{heading, content}] - the published wording');
                $t->char('hash', 64)->comment('SHA-256 of the published wording');
                $t->char('source_hash', 64)->comment('SHA-256 of the draft it was made from');
                $t->timestamps();
                $t->unique(['document_type_id', 'lang', 'version'], 'document_versions_type_lang_version_unique');
                $t->index(['document_type_id', 'lang', 'effective_from'], 'document_versions_type_lang_effective_index');
                $t->foreign('document_type_id')->references('id')->on('document_types')->cascadeOnDelete();
                $t->foreign('published_by')->references('id')->on('users')->nullOnDelete();
            });
        }

        $groups = DB::table('document_sections')->select('document_type_id', 'lang')->distinct()->get();
        foreach ($groups as $group) {
            $rows = DB::table('document_sections')->where('document_type_id', $group->document_type_id)->where('lang', $group->lang)
                ->orderBy('position')->orderBy('id')->get(['id', 'position', 'heading', 'content', 'updated_at']);

            // 2. distinct positions (only where some are shared)
            if ($rows->pluck('position')->unique()->count() !== $rows->count()) {
                foreach ($rows->values() as $i => $row) {
                    DB::table('document_sections')->where('id', $row->id)->update(['position' => $i + 1]);
                }
            }

            // 3. version 1 = what visitors saw
            $exists = DB::table('document_versions')->where('document_type_id', $group->document_type_id)->where('lang', $group->lang)->exists();
            if (!$exists && $rows->isNotEmpty()) {
                $sections = $rows->map(fn ($r) => ['heading' => $r->heading, 'content' => (string) $r->content])->values()->all();
                $changed = $rows->max('updated_at') ?? now()->toDateTimeString();
                $hash = LegalDocuments::hash($sections);
                DB::table('document_versions')->insert([
                    'document_type_id' => $group->document_type_id,
                    'lang'             => $group->lang,
                    'version'          => 1,
                    'effective_from'   => substr((string) $changed, 0, 10),
                    'published_at'     => $changed,
                    'published_by'     => null,
                    'auto_numbering'   => false,
                    'sections'         => json_encode($sections, JSON_UNESCAPED_UNICODE),
                    'hash'             => $hash,
                    'source_hash'      => $hash,
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ]);
            }

            // 4. headings of the draft without their hand-written number
            foreach ($rows as $row) {
                $heading = preg_replace('/^\s*\d+\.\s+/u', '', (string) $row->heading);
                if ($row->heading !== null && $heading !== $row->heading) {
                    DB::table('document_sections')->where('id', $row->id)->update(['heading' => $heading]);
                }
            }
        }

        // 5. unique positions
        if (!Schema::hasIndex('document_sections', self::POSITION_INDEX)) {
            Schema::table('document_sections', fn (Blueprint $t) => $t->unique(['document_type_id', 'lang', 'position'], self::POSITION_INDEX));
        }
    }

    /**
     * @description Drops the unique positions and the versions.
     * @return void
     */
    public function down(): void
    {
        if (Schema::hasIndex('document_sections', self::POSITION_INDEX)) {
            Schema::table('document_sections', fn (Blueprint $t) => $t->dropUnique(self::POSITION_INDEX));
        }
        Schema::dropIfExists('document_versions');
    }
};
