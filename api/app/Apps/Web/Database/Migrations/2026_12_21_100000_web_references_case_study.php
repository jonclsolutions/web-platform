<?php

/**
 * @file 2026_12_21_100000_web_references_case_study.php
 * @path app/Apps/Web/Database/Migrations/2026_12_21_100000_web_references_case_study.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Case studies of the references (design 2026-12, variant B): every reference gets
 *   its own page /references/{slug} - the URL part `slug` (unique, lower-case letters, digits
 *   and hyphens; filled from the name for the existing rows) and the texts "The challenge" and
 *   "The solution" per language. Adds the browser tab title of the new page (web.reference-detail).
 * @dependencies web_references, legal_page_titles, ModuleBaseDataSeeder::addPageTitles
 */

use Database\Seeders\ModuleBaseDataSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('web_references', function (Blueprint $table) {
            $table->string('slug', 120)->nullable()->unique()->after('id')->comment('URL of the case study: /references/{slug}');
            $table->json('challenge_i18n')->nullable()->after('description_i18n')->comment('The challenge per language (plain text)');
            $table->json('solution_i18n')->nullable()->after('challenge_i18n')->comment('The solution per language (plain text)');
        });

        // the existing references get a URL from their name (Czech first, else the first language)
        $used = [];
        foreach (DB::table('web_references')->orderBy('id')->get(['id', 'name_i18n']) as $row) {
            $names = json_decode((string) $row->name_i18n, true) ?: [];
            $base = Str::slug((string) ($names['cz'] ?? reset($names) ?: '')) ?: 'projekt';
            $base = Str::limit($base, 100, '');
            $slug = $base;
            for ($n = 2; in_array($slug, $used, true); $n++) {
                $slug = $base . '-' . $n;
            }
            $used[] = $slug;
            DB::table('web_references')->where('id', $row->id)->update(['slug' => $slug]);
        }

        if (Schema::hasTable('legal_page_titles')) {
            ModuleBaseDataSeeder::addPageTitles([[
                'area' => 'web',
                'page_key' => 'reference-detail',
                'route_path' => '/references/:slug',
                'title_i18n' => [
                    'cz' => 'Případová studie | Company name',
                    'en' => 'Case study | Company name',
                    'de' => 'Fallstudie | Company name',
                    'pl' => 'Studium przypadku | Company name',
                    'fr' => 'Étude de cas | Company name',
                ],
                'sort_order' => 65,
            ]]);
        }
    }

    public function down(): void
    {
        Schema::table('web_references', function (Blueprint $table) {
            $table->dropUnique(['slug']);
            $table->dropColumn(['slug', 'challenge_i18n', 'solution_i18n']);
        });
        if (Schema::hasTable('legal_page_titles')) {
            DB::table('legal_page_titles')->where('area', 'web')->where('page_key', 'reference-detail')->delete();
        }
    }
};
