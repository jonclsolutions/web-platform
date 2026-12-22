<?php

/**
 * @file 2026_12_22_000004_add_range_to_survey_questions.php
 * @path app/Apps/Surveys/Database/Migrations/2026_12_22_000004_add_range_to_survey_questions.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The optional range of a number question (the lowest / highest number) and of a date
 *   question (the first / last day, Y-m-d) - text columns, the type of the question says how they
 *   are read (SurveyFlow, SurveyStructure); empty = no limit (UX audit 2026-12-22 B10).
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Adds the columns of the range. */
    public function up(): void
    {
        if (Schema::hasColumn('survey_questions', 'range_min')) {
            return;
        }
        Schema::table('survey_questions', function (Blueprint $table) {
            $table->string('range_min', 20)->nullable()->after('scale_max');
            $table->string('range_max', 20)->nullable()->after('range_min');
        });
    }

    /** @description Drops the columns of the range. */
    public function down(): void
    {
        if (Schema::hasColumn('survey_questions', 'range_min')) {
            Schema::table('survey_questions', function (Blueprint $table) {
                $table->dropColumn(['range_min', 'range_max']);
            });
        }
    }
};
