<?php
/**
 * @file DocumentSectionController.php
 * @path app/Http/Controllers/Api/Legal/DocumentSectionController.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Sections of the legal documents - the DRAFT edited in the admin - and the public
 *   delivery of the PUBLISHED version (LegalDocuments):
 *   - index / show / store / update / destroy / move: the draft; the position pairs the sections
 *     of the languages (section 3 in Czech = section 3 in English), so it is unique per document
 *     type and language, a new section goes to the end unless a free position is given, move
 *     swaps two neighbours in every language and destroy removes the position in every language
 *     and closes the gap;
 *   - update refuses (409) a section changed meanwhile by somebody else (expected_updated_at),
 *     unless the admin chose to overwrite (the field left out);
 *   - publicShow: the version that applies today in the visitor's language, else Czech, else any
 *     language (`fallback_lang` tells the page to say so); 404 while nothing is published;
 *   - publicPdf: the same version as a PDF (terms only - LegalDocumentPdf::PUBLIC_SLUGS).
 * @dependencies DocumentSection, DocumentType, LegalDocuments, LogsActivity (CoreLog).
 */

namespace App\Http\Controllers\Api\Legal;

use App\Http\Controllers\Controller;
use App\Models\Legal\DocumentSection;
use App\Models\Legal\DocumentType;
use App\Models\Core\CoreLog;
use App\Http\Resources\Legal\DocumentSectionResource;
use App\Http\Requests\Legal\DocumentSection\StoreDocumentSectionRequest;
use App\Http\Requests\Legal\DocumentSection\UpdateDocumentSectionRequest;
use App\Support\Legal\LegalDocumentPdf;
use App\Support\Legal\LegalDocuments;
use App\Support\Http\RequestText;
use App\Support\Time\AppTime;
use App\Traits\LogsActivity;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * @description Draft sections of the legal documents and their published version for visitors.
 */
class DocumentSectionController extends Controller
{
    use LogsActivity;

    /** @description Position used for a moment while two sections swap (the positions are unique). */
    private const SWAP_POSITION = -1;

    /**
     * @description Sections of the draft, filtered by document type and language, by position.
     * @param Request $request `document_type_id`, `lang`.
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $query = DocumentSection::query();
        if ($typeId = $request->input('document_type_id')) {
            $query->where('document_type_id', $typeId);
        }
        if ($lang = $request->input('lang')) {
            $query->where('lang', $lang);
        }

        return $this->respond(DocumentSectionResource::collection($query->orderBy('position')->orderBy('id')->get()));
    }

    /**
     * @description Adds a section to the draft: at the given free position (a translation of a
     *   section of another language), else at the end.
     * @param StoreDocumentSectionRequest $request
     * @return JsonResponse 201; 422 when the position is taken.
     */
    public function store(StoreDocumentSectionRequest $request): JsonResponse
    {
        $data = $request->validated();
        $siblings = DocumentSection::where('document_type_id', $data['document_type_id'])->where('lang', $data['lang']);
        if (!empty($data['position'])) {
            if ((clone $siblings)->where('position', $data['position'])->exists()) {
                return response()->json(['message' => 'The position is taken.', 'errors' => ['position' => ['The position is taken.']]], 422);
            }
        } else {
            $data['position'] = ((int) (clone $siblings)->max('position')) + 1;
        }

        try {
            $section = DocumentSection::create($data);
        } catch (\Exception $e) {
            return $this->failed($request, $e, 'Error creating section.', null);
        }
        $this->logAction($request, CoreLog::class, 'create', 'Legal', "Created section {$section->position}: {$section->heading} ({$section->lang})", $section->id, 'DocumentSection');

        return $this->respond(new DocumentSectionResource($section), 201);
    }

    /**
     * @description One section of the draft.
     * @param int|string $id
     * @return JsonResponse
     */
    public function show($id): JsonResponse
    {
        return $this->respond(new DocumentSectionResource(DocumentSection::findOrFail($id)));
    }

    /**
     * @description Changes the heading / content of a section of the draft.
     * @param UpdateDocumentSectionRequest $request heading, content, expected_updated_at (optional).
     * @param int|string $id
     * @return JsonResponse 200; 409 { message, data: the current section } when it was changed
     *   meanwhile by somebody else.
     */
    public function update(UpdateDocumentSectionRequest $request, $id): JsonResponse
    {
        $section = DocumentSection::findOrFail($id);
        $expected = $request->input('expected_updated_at');
        if (is_string($expected) && $expected !== '' && $expected !== AppTime::api($section->updated_at)) {
            return response()->json([
                'message' => 'The section was changed meanwhile by somebody else.',
                'data'    => new DocumentSectionResource($section),
            ], 409);
        }

        try {
            $section->update(collect($request->validated())->only(['heading', 'content'])->all());
        } catch (\Exception $e) {
            return $this->failed($request, $e, 'Update failed.', (int) $id);
        }
        $this->logAction($request, CoreLog::class, 'update', 'Legal', "Updated section {$section->position}: {$section->heading} ({$section->lang})", $section->id, 'DocumentSection');

        return $this->respond(new DocumentSectionResource($section));
    }

    /**
     * @description Moves a section one place up or down in the document - in every language
     *   (the section and the neighbouring position of the document, in any language, swap), so
     *   the translations stay paired.
     * @param Request $request `direction` up|down.
     * @param int|string $id
     * @return JsonResponse 200 with the sections of the language; 422 at the edge.
     */
    public function move(Request $request, $id): JsonResponse
    {
        $request->validate(['direction' => 'required|in:up,down']);
        $section = DocumentSection::findOrFail($id);
        $up = $request->input('direction') === 'up';
        // the neighbouring position of the document (in any language - a translation may be missing)
        $to = DocumentSection::where('document_type_id', $section->document_type_id)
            ->where('position', $up ? '<' : '>', $section->position)
            ->orderBy('position', $up ? 'desc' : 'asc')->value('position');
        if ($to === null) {
            return response()->json(['message' => 'The section is at the edge.'], 422);
        }

        $from = $section->position;
        $to = (int) $to;
        try {
            DB::transaction(function () use ($section, $from, $to) {
                $langs = DocumentSection::where('document_type_id', $section->document_type_id)->distinct()->pluck('lang');
                foreach ($langs as $lang) {
                    $rows = DocumentSection::where('document_type_id', $section->document_type_id)->where('lang', $lang)
                        ->whereIn('position', [$from, $to])->get()->keyBy('position');
                    $a = $rows->get($from);
                    $b = $rows->get($to);
                    if ($a) {
                        $a->update(['position' => self::SWAP_POSITION]);
                    }
                    if ($b) {
                        $b->update(['position' => $from]);
                    }
                    if ($a) {
                        $a->update(['position' => $to]);
                    }
                }
            });
        } catch (\Exception $e) {
            return $this->failed($request, $e, 'Error moving section.', (int) $id);
        }
        $this->logAction($request, CoreLog::class, 'update', 'Legal', "Moved section {$from} to {$to}: {$section->heading} (all languages)", $section->id, 'DocumentSection');

        return $this->respond(DocumentSectionResource::collection(
            DocumentSection::where('document_type_id', $section->document_type_id)->where('lang', $section->lang)->orderBy('position')->get()
        ));
    }

    /**
     * @description Removes a section from the draft in every language (its translations go with
     *   it) and moves the following sections one place up, so the positions stay 1, 2, 3 …
     * @param Request $request
     * @param int|string $id
     * @return JsonResponse 204.
     */
    public function destroy(Request $request, $id): JsonResponse
    {
        $section = DocumentSection::findOrFail($id);
        $typeId = $section->document_type_id;
        $position = $section->position;
        $heading = $section->heading;

        try {
            $removed = DB::transaction(function () use ($typeId, $position) {
                $removed = DocumentSection::where('document_type_id', $typeId)->where('position', $position)->delete();
                $following = DocumentSection::where('document_type_id', $typeId)->where('position', '>', $position)
                    ->orderBy('position')->get();
                foreach ($following as $row) {
                    $row->update(['position' => $row->position - 1]);
                }

                return $removed;
            });
        } catch (\Exception $e) {
            return $this->failed($request, $e, 'Error deleting section.', (int) $id);
        }
        $this->logAction($request, CoreLog::class, 'delete', 'Legal', "Deleted section {$position}: {$heading} ({$removed} language(s))", (int) $id, 'DocumentSection');

        return response()->json(null, 204);
    }

    /**
     * @description A database error of a change: full detail to the core log (report), an
     *   `error` entry of the audit log and a 500 without details.
     * @param Request $request
     * @param \Exception $e
     * @param string $message Answer text.
     * @param int|null $id Section.
     * @return JsonResponse 500.
     */
    private function failed(Request $request, \Exception $e, string $message, ?int $id): JsonResponse
    {
        report($e);
        $this->logAction($request, CoreLog::class, 'error', 'Legal', $message . ' ' . $e->getMessage(), $id, 'DocumentSection');

        return response()->json(['message' => $message], 500);
    }

    /**
     * @description The published version of a document for a visitor.
     * @param Request $request `lang` (default cz).
     * @param string $slug Document type (gdpr, tos, cookies …).
     * @return JsonResponse { header_main, last_update_date (d.m.Y of effective_from), footer_effective,
     *   version, lang, fallback_lang (null or the shown language), auto_numbering, sections [{id,
     *   position, heading, content}] }; 404 for an unknown type or nothing published.
     */
    public function publicShow(Request $request, string $slug): JsonResponse
    {
        $documentType = DocumentType::where('slug', $slug)->first();
        if (!$documentType) {
            return response()->json(['message' => 'Document not found.'], 404);
        }
        $lang = $this->visitorLang($request);

        $version = LegalDocuments::forVisitor($documentType->id, $lang);
        if ($version === null) {
            return response()->json(['message' => 'Document not published.'], 404);
        }
        $date = $version->effective_from->format('d.m.Y');
        $sections = [];
        foreach (array_values($version->sections ?? []) as $i => $s) {
            $sections[] = ['id' => $i + 1, 'position' => $i + 1, 'heading' => $s['heading'] ?? null, 'content' => (string) ($s['content'] ?? '')];
        }

        return $this->respond([
            'header_main'      => $documentType->title,
            'last_update_date' => $date,
            'footer_effective' => "This policy is effective from {$date}.",
            'version'          => $version->version,
            'lang'             => $version->lang,
            'fallback_lang'    => $version->lang !== $lang ? $version->lang : null,
            'auto_numbering'   => $version->auto_numbering,
            'sections'         => $sections,
        ]);
    }

    /**
     * @description The published version of a document for a visitor as a PDF - the same version as publicShow().
     * @param Request $request `lang`.
     * @param string $slug One of LegalDocumentPdf::PUBLIC_SLUGS.
     * @return JsonResponse|Response application/pdf; 404 for another document or when nothing is published.
     */
    public function publicPdf(Request $request, string $slug): JsonResponse|Response
    {
        $type = in_array($slug, LegalDocumentPdf::PUBLIC_SLUGS, true) ? DocumentType::where('slug', $slug)->first() : null;
        $version = $type ? LegalDocuments::forVisitor($type->id, $this->visitorLang($request)) : null;

        return $version ? LegalDocumentPdf::download($version) : response()->json(['message' => 'Document not found.'], 404);
    }

    /**
     * @description Language of the visitor (2 lowercase letters, default Czech).
     * @param Request $request `lang`.
     * @return string
     */
    private function visitorLang(Request $request): string
    {
        $lang = RequestText::of($request, 'lang', LegalDocuments::FALLBACK_LANG);

        return preg_match('/^[a-z]{2}$/', $lang) ? $lang : LegalDocuments::FALLBACK_LANG;
    }
}
