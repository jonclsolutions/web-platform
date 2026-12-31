<?php
/**
 * @file LegalDocumentController.php
 * @path app/Http/Controllers/Api/Legal/LegalDocumentController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Publishing of the legal documents (page Core → Legal documents):
 *   - status: of one document type and language - the version visitors see now, a version
 *     published for a later day, whether the draft changed since the newest version, the preview
 *     of the draft with the company profile filled in (today) and its placeholders without a
 *     value, and the archive of all versions;
 *   - publish: the draft becomes the next version applying from the given day (today or later);
 *   - version: the full wording of one archived version (what a customer was shown);
 *   - pdf: an archived version as a PDF (the annex of a contract).
 * @dependencies LegalDocuments, LegalPlaceholders (through it), DocumentType, DocumentVersion,
 *   LogsActivity (CoreLog).
 * @security The routes require core-legal-documents-view (status, version, pdf) and
 *   core-legal-documents-update (publish).
 */

namespace App\Http\Controllers\Api\Legal;

use App\Http\Controllers\Controller;
use App\Models\Core\CoreLog;
use App\Models\Legal\DocumentType;
use App\Models\Legal\DocumentVersion;
use App\Support\Legal\LegalDocumentPdf;
use App\Support\Legal\LegalDocuments;
use App\Support\Time\AppTime;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;

class LegalDocumentController extends Controller
{
    use LogsActivity;

    /**
     * @description Publishing state of one document type and language.
     * @param Request $request `lang`.
     * @param int|string $typeId Document type.
     * @return JsonResponse { lang, today (the day of the installation), current, upcoming,
     *   draft_changed, sections_count, preview, unresolved, versions } - current / upcoming /
     *   versions[] = summary().
     */
    public function status(Request $request, $typeId): JsonResponse
    {
        $type = DocumentType::findOrFail($typeId);
        $lang = $this->lang($request);
        $today = AppTime::today(AppTime::displayZone()); // the day of the installation (issue #86)
        $preview = LegalDocuments::preview($type->id, $lang, $today);
        $versions = DocumentVersion::with('publisher:id,full_name')->where('document_type_id', $type->id)->where('lang', $lang)
            ->orderByDesc('version')->get();

        return $this->respond([
            'lang'           => $lang,
            // the first day a version may apply from - the day of the installation (audit U8)
            'today'          => $today,
            'current'        => $this->summary(LegalDocuments::effective($type->id, $lang)),
            'upcoming'       => $this->summary(LegalDocuments::upcoming($type->id, $lang)),
            'draft_changed'  => LegalDocuments::draftChanged($type->id, $lang),
            'sections_count' => count($preview),
            'preview'        => $preview,
            'unresolved'     => LegalDocuments::unresolved($preview),
            'versions'       => $versions->map(fn (DocumentVersion $v) => $this->summary($v))->all(),
        ]);
    }

    /**
     * @description Publishes the draft of a document type and language as a new version.
     * @param Request $request `lang`, `effective_from` (Y-m-d, today or later).
     * @param int|string $typeId Document type.
     * @return JsonResponse 201 summary(); 422 { message, code: empty|past|placeholders|unchanged,
     *   placeholders? }.
     */
    public function publish(Request $request, $typeId): JsonResponse
    {
        $type = DocumentType::findOrFail($typeId);
        $request->validate([
            'lang'           => ['required', 'string', 'regex:/^[a-z]{2}$/'],
            'effective_from' => 'required|date_format:Y-m-d',
        ]);
        $lang = (string) $request->input('lang');

        try {
            $version = LegalDocuments::publish($type->id, $lang, (string) $request->input('effective_from'), $request->user()?->id);
        } catch (RuntimeException $e) {
            [$code, $detail] = array_pad(explode(':', $e->getMessage(), 2), 2, '');
            $messages = [
                'empty'        => 'The draft has no sections.',
                'past'         => 'A version cannot apply from a past day.',
                'placeholders' => 'Some placeholders have no value in the company profile - write the text instead of them.',
                'unchanged'    => 'Nothing changed since the newest version.',
            ];

            return response()->json(array_filter([
                'message'      => $messages[$code] ?? 'The version could not be published.',
                'code'         => $code,
                'placeholders' => $code === 'placeholders' ? explode('|', $detail) : null,
            ]), 422);
        }

        $this->logAction($request, CoreLog::class, 'create', 'Legal',
            "Published {$type->slug} ({$lang}) version {$version->version}, effective from {$version->effective_from->toDateString()}",
            $version->id, 'DocumentVersion');

        return $this->respond($this->summary($version->load('publisher:id,full_name')), 201);
    }

    /**
     * @description Full wording of one archived version.
     * @param int|string $id Version.
     * @return JsonResponse summary() + sections.
     */
    public function version($id): JsonResponse
    {
        $version = DocumentVersion::with('publisher:id,full_name')->findOrFail($id);

        return $this->respond([...$this->summary($version), 'sections' => array_values($version->sections ?? [])]);
    }

    /**
     * @description One archived version as a PDF.
     * @param int|string $id Version.
     * @return Response application/pdf
     */
    public function pdf($id): Response
    {
        return LegalDocumentPdf::download(DocumentVersion::with('documentType')->findOrFail($id));
    }

    /**
     * @description Short description of a version.
     * @param DocumentVersion|null $version
     * @return array<string, mixed>|null { id, version, lang, effective_from (Y-m-d), published_at
     *   (ISO 8601), published_by (name or null), hash, auto_numbering }
     */
    private function summary(?DocumentVersion $version): ?array
    {
        if ($version === null) {
            return null;
        }

        return [
            'id'             => $version->id,
            'version'        => $version->version,
            'lang'           => $version->lang,
            'effective_from' => $version->effective_from->toDateString(),
            'published_at'   => AppTime::api($version->published_at),
            'published_by'   => $version->publisher?->full_name,
            'hash'           => $version->hash,
            'auto_numbering' => $version->auto_numbering,
        ];
    }

    /**
     * @description Language of the request (2 lowercase letters, default cz).
     * @param Request $request
     * @return string
     */
    private function lang(Request $request): string
    {
        $lang = (string) $request->input('lang', LegalDocuments::FALLBACK_LANG);

        return preg_match('/^[a-z]{2}$/', $lang) ? $lang : LegalDocuments::FALLBACK_LANG;
    }
}
