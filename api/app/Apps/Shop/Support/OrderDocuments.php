<?php

/**
 * @file OrderDocuments.php
 * @path app/Apps/Shop/Support/OrderDocuments.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Legal documents of an order: whether the shop may sell at all (its terms and its privacy policy are published) and
 *   the wording of the terms the buyer accepted. The confirmation e-mail contains the whole wording - a web page the shop can change
 *   is not a durable medium (Directive 2011/83/EU Art. 8(7), § 1824a of the Czech Civil Code).
 * @dependencies LegalDocuments, TermsVersion, DocumentVersion (the archive of the published wordings)
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopOrder;
use App\Models\Legal\DocumentVersion;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\TermsVersion;

final class OrderDocuments
{
    /** @description Code of the refusal when a document is missing. */
    public const MISSING = 'SHOP_DOCUMENTS_MISSING';

    /** @description Documents without which nothing can be ordered: the consent with nothing proves nothing. */
    private const REQUIRED = [TermsVersion::SLUG, 'gdpr'];

    /**
     * @description Whether the shop has published everything a buyer must be able to read before ordering.
     * @param string $lang Language of the storefront.
     * @return bool
     */
    public static function arePublished(string $lang = 'cz'): bool
    {
        foreach (self::REQUIRED as $slug) {
            if (LegalDocuments::versionIdFor($slug, $lang) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * @description The wording of the terms the buyer accepted.
     * @param ShopOrder $order The order.
     * @return DocumentVersion|null Null = an order entered by the shop or from before the versions.
     */
    public static function acceptedTerms(ShopOrder $order): ?DocumentVersion
    {
        return $order->terms_hash
            ? DocumentVersion::where('hash', $order->terms_hash)->whereHas('documentType', fn ($type) => $type->where('slug', TermsVersion::SLUG))->orderByDesc('id')->first()
            : null;
    }
}
