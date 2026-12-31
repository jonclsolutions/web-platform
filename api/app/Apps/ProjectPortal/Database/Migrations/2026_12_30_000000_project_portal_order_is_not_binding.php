<?php

/**
 * @file 2026_12_30_000000_project_portal_order_is_not_binding.php
 * @path app/Apps/ProjectPortal/Database/Migrations/2026_12_30_000000_project_portal_order_is_not_binding.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The confirmation e-mail of the order form no longer sounds like an acceptance of the order: the form is not
 *   binding, the contract is concluded only when both parties sign it (terms of service, 2026-12-30).
 * @note Only the shipped texts are replaced; a text edited in the administration stays. down() does nothing.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Column => language => [former shipped text, new text]. */
    private const TEXTS = [
        'sales_order_email_subject_i18n' => [
            'cz' => ['Vaše objednávka byla přijata', 'Přijali jsme vaši nezávaznou objednávku'],
            'en' => ['Your order has been received', 'We have received your non-binding order'],
        ],
        'sales_order_email_title_i18n' => [
            'cz' => ['Vaše objednávka byla přijata', 'Přijali jsme vaši nezávaznou objednávku'],
            'en' => ['Your order has been received', 'We have received your non-binding order'],
        ],
        'sales_order_email_intro_i18n' => [
            'cz' => ['děkujeme za Vaši objednávku. Byla úspěšně přijata a náš tým se jí bude v nejbližší době věnovat.',
                'děkujeme za zájem o spolupráci. Vaše podklady projdeme a ozveme se vám. Objednávka vás k ničemu nezavazuje, smlouva vznikne až podpisem.'],
            'en' => ['thank you for your order. It has been successfully received and our team will attend to it shortly.',
                'thank you for your interest in working with us. We will go through your materials and get back to you. The order does not bind you to anything, the contract is concluded only when signed.'],
        ],
    ];

    /**
     * @description Replaces the former shipped texts.
     * @return void
     */
    public function up(): void
    {
        if (!Schema::hasTable('project_portal_settings')) {
            return;
        }
        foreach (DB::table('project_portal_settings')->get() as $row) {
            $changes = [];
            foreach (self::TEXTS as $column => $languages) {
                $texts = json_decode((string) ($row->{$column} ?? ''), true);
                if (!is_array($texts)) {
                    continue;
                }
                $new = $texts;
                foreach ($languages as $lang => [$from, $to]) {
                    if (trim((string) ($texts[$lang] ?? '')) === $from) {
                        $new[$lang] = $to;
                    }
                }
                if ($new !== $texts) {
                    $changes[$column] = json_encode($new, JSON_UNESCAPED_UNICODE);
                }
            }
            if ($changes) {
                DB::table('project_portal_settings')->where('id', $row->id)->update($changes);
            }
        }
    }

    /** @description Nothing to undo (see the header). */
    public function down(): void
    {
    }
};
