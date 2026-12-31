<?php
/**
 * @file LegalDocuments.php
 * @path app/Support/Legal/LegalDocuments.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Drafts and published versions of the legal documents:
 *   - the draft = the sections edited in the admin (DocumentSection, ordered by position);
 *   - publish() freezes the draft of one document type and language as the next DocumentVersion
 *     with the day from which it applies (today or later - never backdated), the placeholders of
 *     the company profile filled in (LegalPlaceholders); refused while a placeholder has no value,
 *     for an empty draft and when nothing changed since the newest version;
 *   - effective() = the version visitors see now (the newest that applies today), upcoming() = a
 *     version published for a later day;
 *   - forVisitor() = effective() of the language, else of Czech, else of any language (the public
 *     page then says the document is not available in the language of the visitor);
 *   - hash() = SHA-256 of the wording [[heading, content], …] (the same as the e-shop orders keep);
 *   - versionIdFor() / cookiePolicyMarker() = the version a consent is given to (proof of the
 *     consent of the public forms and of the cookie bar).
 * @dependencies DocumentSection, DocumentVersion, LegalPlaceholders.
 */

namespace App\Support\Legal;

use App\Models\Legal\DocumentSection;
use App\Models\Legal\DocumentType;
use App\Models\Legal\DocumentVersion;
use App\Support\Time\AppTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class LegalDocuments
{
    /** @description Language whose version is shown when the visitor's language has none. */
    public const FALLBACK_LANG = 'cz';

    /**
     * @description Sections of the draft in the order of the document.
     * @param int $typeId Document type.
     * @param string $lang Language.
     * @return list<array{heading: string|null, content: string}>
     */
    public static function draft(int $typeId, string $lang): array
    {
        return DocumentSection::where('document_type_id', $typeId)->where('lang', $lang)
            ->orderBy('position')->orderBy('id')->get(['heading', 'content'])
            ->map(fn (DocumentSection $s) => ['heading' => $s->heading, 'content' => (string) $s->content])
            ->all();
    }

    /**
     * @description The draft with the placeholders filled in - what a version published for the
     *   given day would contain.
     * @param int $typeId Document type.
     * @param string $lang Language.
     * @param string $effectiveFrom Day from which it would apply (Y-m-d).
     * @return list<array{heading: string|null, content: string}>
     */
    public static function preview(int $typeId, string $lang, string $effectiveFrom): array
    {
        $values = LegalPlaceholders::values($effectiveFrom);

        return array_map(fn (array $s) => [
            'heading' => LegalPlaceholders::fill($s['heading'], $values),
            'content' => (string) LegalPlaceholders::fill($s['content'], $values),
        ], self::draft($typeId, $lang));
    }

    /**
     * @description Which data of the company profile the drafts use: such a document cannot be published while
     *   the field is empty or switched off (the note at the field in the company profile).
     * @return array<string, list<string>> Column of the profile => titles of the documents.
     */
    public static function profileFieldsInUse(): array
    {
        $used = [];
        $titles = DocumentType::query()->orderBy('id')->pluck('title', 'id');
        $sections = DocumentSection::query()->where('content', 'like', '%[%')->orWhere('heading', 'like', '%[%')
            ->orderBy('document_type_id')->get(['document_type_id', 'heading', 'content']);
        foreach ($sections as $section) {
            foreach (LegalPlaceholders::profileFields($section->heading . "\n" . $section->content) as $field) {
                $used[$field][$section->document_type_id] = (string) ($titles[$section->document_type_id] ?? '');
            }
        }

        return array_map(fn (array $documents) => array_values(array_filter($documents)), $used);
    }

    /**
     * @description Placeholders without a value in a preview.
     * @param list<array{heading: string|null, content: string}> $sections preview().
     * @return list<string>
     */
    public static function unresolved(array $sections): array
    {
        $texts = [];
        foreach ($sections as $section) {
            $texts[] = $section['heading'];
            $texts[] = $section['content'];
        }

        return LegalPlaceholders::unresolved($texts);
    }

    /**
     * @description SHA-256 of a wording.
     * @param list<array{heading: string|null, content: string}> $sections
     * @return string
     */
    public static function hash(array $sections): string
    {
        return hash('sha256', (string) json_encode(array_map(fn ($s) => [$s['heading'], $s['content']], $sections), JSON_UNESCAPED_UNICODE));
    }

    /**
     * @description The draft differs from the newest version (or no version exists while the
     *   draft has sections).
     * @param int $typeId
     * @param string $lang
     * @return bool
     */
    public static function draftChanged(int $typeId, string $lang): bool
    {
        $draft = self::draft($typeId, $lang);
        $latest = self::latest($typeId, $lang);
        if ($latest === null) {
            return $draft !== [];
        }

        return self::hash($draft) !== $latest->source_hash;
    }

    /**
     * @description Newest version (whatever its day).
     * @param int $typeId
     * @param string $lang
     * @return DocumentVersion|null
     */
    public static function latest(int $typeId, string $lang): ?DocumentVersion
    {
        return DocumentVersion::where('document_type_id', $typeId)->where('lang', $lang)->orderByDesc('version')->first();
    }

    /**
     * @description Version that applies on a day (the newest by day, then by number).
     * @param int $typeId
     * @param string $lang
     * @param Carbon|null $day Default today.
     * @return DocumentVersion|null
     */
    public static function effective(int $typeId, string $lang, ?Carbon $day = null): ?DocumentVersion
    {
        // the documents take effect by the days of the installation (issue #86)
        $day ??= Carbon::parse(AppTime::today(AppTime::displayZone()));

        return DocumentVersion::where('document_type_id', $typeId)->where('lang', $lang)
            ->whereDate('effective_from', '<=', $day->toDateString())
            ->orderByDesc('effective_from')->orderByDesc('version')->first();
    }

    /**
     * @description Version published for a later day (the nearest), if any.
     * @param int $typeId
     * @param string $lang
     * @return DocumentVersion|null
     */
    public static function upcoming(int $typeId, string $lang): ?DocumentVersion
    {
        return DocumentVersion::where('document_type_id', $typeId)->where('lang', $lang)
            ->whereDate('effective_from', '>', AppTime::today(AppTime::displayZone()))
            ->orderBy('effective_from')->orderByDesc('version')->first();
    }

    /**
     * @description Version a visitor of a language sees: of the language, else of Czech, else of
     *   any language (sorted by code).
     * @param int $typeId
     * @param string $lang
     * @return DocumentVersion|null
     */
    public static function forVisitor(int $typeId, string $lang): ?DocumentVersion
    {
        $version = self::effective($typeId, $lang);
        if ($version === null && $lang !== self::FALLBACK_LANG) {
            $version = self::effective($typeId, self::FALLBACK_LANG);
        }
        if ($version === null) {
            $langs = DocumentVersion::where('document_type_id', $typeId)->distinct()->orderBy('lang')->pluck('lang');
            foreach ($langs as $other) {
                if ($version = self::effective($typeId, (string) $other)) {
                    break;
                }
            }
        }

        return $version;
    }

    /**
     * @description Id of the version a visitor of a language sees now (forVisitor()) of a document
     *   given by its slug - kept with a consent as its proof (audit of the public part 2026-11,
     *   VP-13).
     * @param string $slug Slug of the document type ('gdpr' | 'tos' | 'cookies').
     * @param string|null $lang Language of the visitor (null / unknown = FALLBACK_LANG).
     * @return int|null Null when nothing of the document is published.
     */
    public static function versionIdFor(string $slug, ?string $lang): ?int
    {
        $typeId = DB::table('document_types')->where('slug', $slug)->value('id');
        if ($typeId === null) {
            return null;
        }
        $lang = is_string($lang) && preg_match('/^[a-z]{2}$/', $lang) ? $lang : self::FALLBACK_LANG;

        return self::forVisitor((int) $typeId, $lang)?->id;
    }

    /**
     * @description Short description of a published version for the proof of a consent shown in
     *   the administration (which document, version and language the visitor agreed to).
     * @param int|null $versionId document_versions.id kept with the consent.
     * @return array{id: int, document: string, version: int, lang: string, effective_from: string}|null
     *   Null for none / a version that no longer exists.
     */
    public static function versionSummary(?int $versionId): ?array
    {
        if ($versionId === null) {
            return null;
        }

        // once(): one query per version and request (a list shows many records of one version).
        return once(function () use ($versionId) {
            $row = DB::table('document_versions')->join('document_types', 'document_types.id', '=', 'document_versions.document_type_id')
                ->where('document_versions.id', $versionId)
                ->first(['document_versions.id', 'document_types.slug', 'document_versions.version', 'document_versions.lang', 'document_versions.effective_from']);

            return $row === null ? null : [
                'id'             => (int) $row->id,
                'document'       => (string) $row->slug,
                'version'        => (int) $row->version,
                'lang'           => (string) $row->lang,
                'effective_from' => substr((string) $row->effective_from, 0, 10),
            ];
        });
    }

    /**
     * @description Marker of the cookie policy in effect: the highest id among the versions of all
     *   languages that apply today. It grows whenever a new wording takes effect in any language -
     *   the cookie bar then asks for the consent again (VP-13).
     * @return int|null Null when no cookie policy is published.
     */
    public static function cookiePolicyMarker(): ?int
    {
        $typeId = DB::table('document_types')->where('slug', 'cookies')->value('id');
        if ($typeId === null) {
            return null;
        }
        $marker = null;
        foreach (DocumentVersion::where('document_type_id', $typeId)->distinct()->pluck('lang') as $lang) {
            $id = self::effective((int) $typeId, (string) $lang)?->id;
            if ($id !== null && ($marker === null || $id > $marker)) {
                $marker = $id;
            }
        }

        return $marker;
    }

    /**
     * @description Publishes the draft as the next version.
     * @param int $typeId Document type.
     * @param string $lang Language.
     * @param string $effectiveFrom Day from which it applies (Y-m-d, today or later).
     * @param int|null $userId Publishing administrator.
     * @return DocumentVersion
     * @throws RuntimeException Code 'empty' | 'past' | 'placeholders' (message = the names) | 'unchanged'.
     */
    public static function publish(int $typeId, string $lang, string $effectiveFrom, ?int $userId): DocumentVersion
    {
        $draft = self::draft($typeId, $lang);
        if ($draft === []) {
            throw new RuntimeException('empty');
        }
        if ($effectiveFrom < AppTime::today(AppTime::displayZone())) {
            throw new RuntimeException('past');
        }
        $sections = self::preview($typeId, $lang, $effectiveFrom);
        if ($missing = self::unresolved($sections)) {
            throw new RuntimeException('placeholders:' . implode('|', $missing));
        }
        $latest = self::latest($typeId, $lang);
        $hash = self::hash($sections);
        if ($latest !== null && $latest->hash === $hash && $latest->effective_from->toDateString() === $effectiveFrom) {
            throw new RuntimeException('unchanged');
        }

        return DB::transaction(fn () => DocumentVersion::create([
            'document_type_id' => $typeId,
            'lang'             => $lang,
            'version'          => ((int) DocumentVersion::where('document_type_id', $typeId)->where('lang', $lang)->lockForUpdate()->max('version')) + 1,
            'effective_from'   => $effectiveFrom,
            'published_at'     => now(),
            'published_by'     => $userId,
            'auto_numbering'   => true,
            'sections'         => $sections,
            'hash'             => $hash,
            'source_hash'      => self::hash($draft),
        ]));
    }
}
