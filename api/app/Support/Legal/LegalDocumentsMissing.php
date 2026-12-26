<?php
/**
 * @file LegalDocumentsMissing.php
 * @path app/Support/Legal/LegalDocumentsMissing.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Legal documents without a version that applies today in a language - a language
 *   is switched on only when it has all of them (LanguageCompleteness), and the menu shows the
 *   number for the switched-on languages (orange dot of Legal documents, CoreNotificationSource).
 * @dependencies DocumentType, LegalDocuments, TranslationController (language codes).
 */

namespace App\Support\Legal;

use App\Http\Controllers\Api\TranslationController;
use App\Models\Legal\DocumentType;

final class LegalDocumentsMissing
{
    /** @description Documents not everybody has to publish - they are never reported as missing (accessibility: a microenterprise has no duty). */
    public const OPTIONAL = ['accessibility'];

    /**
     * @description Number of document types without an applying version in a language.
     * @param string $code Language code.
     * @return int
     */
    public static function forLanguage(string $code): int
    {
        $code = strtolower($code);

        return DocumentType::query()->whereNotIn('slug', self::OPTIONAL)->pluck('id')
            ->filter(fn ($id) => LegalDocuments::effective((int) $id, $code) === null)
            ->count();
    }

    /**
     * @description Languages with a missing document and the number of the missing ones.
     * @param list<string>|null $codes Languages (default the switched-on languages of all modules).
     * @return array<string, int> Code => count (only the languages that lack something).
     */
    public static function byLanguage(?array $codes = null): array
    {
        $missing = [];
        foreach ($codes ?? TranslationController::activeLanguageCodesOfAll() as $code) {
            $count = self::forLanguage((string) $code);
            if ($count > 0) {
                $missing[strtolower((string) $code)] = $count;
            }
        }

        return $missing;
    }
}
