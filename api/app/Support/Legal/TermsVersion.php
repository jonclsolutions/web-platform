<?php

/**
 * @file TermsVersion.php
 * @path app/Support/Legal/TermsVersion.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Version of the terms and conditions (legal document `tos`) a buyer agrees to:
 * the publication of the version shown to him and the fingerprint of its wording - stored with an
 * e-shop order together with the time of the consent (audit U-04), so it can be proved which
 * wording the buyer accepted (Act No. 89/2012 Coll. § 1751; Directive 2011/83/EU art. 6 and 8).
 * The wording itself stays in the archive of the versions (DocumentVersion, found by the hash).
 * @note The version the visitor sees (LegalDocuments::forVisitor - the order's language, else
 * Czech, else any). `version` = its publication (ISO 8601, UTC); `hash` = SHA-256 of its headings
 * and texts in their order. Nothing published: both null.
 * @dependencies DocumentType, LegalDocuments.
 */

namespace App\Support\Legal;

use App\Models\Legal\DocumentType;

final class TermsVersion
{
    /** @description Slug of the terms and conditions among the legal documents. */
    public const SLUG = 'tos';

    /**
     * @description Version and fingerprint of the terms shown in a language.
     * @param string $lang Language of the order (lower case).
     * @return array{version: ?string, hash: ?string}
     */
    public static function current(string $lang): array
    {
        $typeId = DocumentType::where('slug', self::SLUG)->value('id');
        $version = $typeId === null ? null : LegalDocuments::forVisitor((int) $typeId, $lang);
        if ($version === null) {
            return ['version' => null, 'hash' => null];
        }

        return [
            'version' => $version->published_at->clone()->utc()->format('Y-m-d\TH:i:s\Z'),
            'hash'    => $version->hash,
        ];
    }
}
