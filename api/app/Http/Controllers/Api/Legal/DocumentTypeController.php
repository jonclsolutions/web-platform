<?php

/**
 * @file DocumentTypeController.php
 * @path app/Http/Controllers/Api/Legal/DocumentTypeController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The legal document types for the admin (GET, the tabs of Core → Právní dokumenty).
 * @dependencies DocumentType, RespondsWithData (Controller).
 */

namespace App\Http\Controllers\Api\Legal;

use App\Http\Controllers\Controller;
use App\Models\Legal\DocumentType;
use Illuminate\Http\JsonResponse;

/**
 * @description Lists the legal document types (GDPR, TOS, cookies, ...), so the admin renders
 * its tabs from the `document_types` table - a new type needs no code change.
 */
class DocumentTypeController extends Controller
{
    /**
     * @description Returns every document type ordered by ID (creation order).
     */
    public function index(): JsonResponse
    {
        $types = DocumentType::query()
            ->orderBy('id')
            ->get(['id', 'slug', 'title']);

        return $this->respond($types);
    }
}
