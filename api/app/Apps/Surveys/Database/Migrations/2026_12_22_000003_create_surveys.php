<?php
/**
 * @file 2026_12_22_000003_create_surveys.php
 * @path app/Apps/Surveys/Database/Migrations/2026_12_22_000003_create_surveys.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The surveys and their answers:
 *   - surveys: a survey (draft / published / closed, public or link-only, closing date), its texts
 *     per language (`*_i18n` `{ "cz": "…", "en": "…" }`, Czech copy of the title for the lists);
 *   - survey_sections: the sections (pages) of a survey in their order and where to go after them
 *     (next section, a later section or the end);
 *   - survey_questions: the questions of a section (type, required, help text, scale, "Other…");
 *   - survey_options: the choices of a choice question and where an answer jumps (a later section
 *     or the end);
 *   - survey_responses / survey_answers: the anonymous responses - the language, the time and the
 *     answer of every question; no IP address, e-mail or any other identifier of the respondent.
 */

use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Creates the tables (each skipped when it exists). */
    public function up(): void
    {
        if (!Schema::hasTable('surveys')) {
            Schema::create('surveys', function (Blueprint $table) {
                $table->id();
                $table->string('slug', 120)->unique()->comment('Address of a public survey: /survey/{slug}');
                $table->string('link_token', 64)->unique()->comment('Secret address: /survey/link/{token}');
                $table->string('status', 16)->default('draft')->comment('draft | published | closed');
                $table->string('visibility', 16)->default('link')->comment('public | link');
                $table->string('title', 200)->comment('Czech title (lists, search, logs)');
                $table->json('title_i18n')->nullable();
                $table->json('description_i18n')->nullable();
                $table->json('thank_you_i18n')->nullable();
                $table->timestamp('closes_at')->nullable()->comment('Closes by itself (UTC)');
                $table->timestamp('published_at')->nullable();
                $table->timestamp('closed_at')->nullable();
                Authorship::columns($table);
                $table->timestamps();
                $table->index(['status', 'visibility']);
            });
        }
        if (!Schema::hasTable('survey_sections')) {
            Schema::create('survey_sections', function (Blueprint $table) {
                $table->id();
                $table->foreignId('survey_id')->constrained('surveys')->cascadeOnDelete();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->json('title_i18n')->nullable();
                $table->json('description_i18n')->nullable();
                // after the section: null + false = the next one, an id = a later section, end = the end
                $table->unsignedBigInteger('next_section_id')->nullable();
                $table->boolean('next_is_end')->default(false);
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('survey_questions')) {
            Schema::create('survey_questions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('survey_id')->constrained('surveys')->cascadeOnDelete();
                $table->foreignId('section_id')->constrained('survey_sections')->cascadeOnDelete();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->string('type', 20);
                $table->boolean('is_required')->default(false);
                $table->boolean('allow_other')->default(false)->comment('Choice questions: the option "Other…" with an own text');
                $table->json('title_i18n')->nullable();
                $table->json('help_i18n')->nullable();
                $table->smallInteger('scale_min')->nullable();
                $table->smallInteger('scale_max')->nullable();
                $table->json('scale_min_label_i18n')->nullable();
                $table->json('scale_max_label_i18n')->nullable();
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('survey_options')) {
            Schema::create('survey_options', function (Blueprint $table) {
                $table->id();
                $table->foreignId('question_id')->constrained('survey_questions')->cascadeOnDelete();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->json('label_i18n')->nullable();
                // the jump of this answer (single choice / list only): a later section or the end
                $table->unsignedBigInteger('go_to_section_id')->nullable();
                $table->boolean('go_to_end')->default(false);
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('survey_responses')) {
            Schema::create('survey_responses', function (Blueprint $table) {
                $table->id();
                $table->foreignId('survey_id')->constrained('surveys')->cascadeOnDelete();
                $table->string('lang', 10);
                $table->unsignedInteger('duration_seconds')->nullable()->comment('Time from opening to sending');
                $table->timestamps();
                $table->index(['survey_id', 'created_at']);
            });
        }
        if (!Schema::hasTable('survey_answers')) {
            Schema::create('survey_answers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('response_id')->constrained('survey_responses')->cascadeOnDelete();
                $table->foreignId('question_id')->constrained('survey_questions')->cascadeOnDelete();
                $table->json('value')->comment('Text, number, date (Y-m-d) or the ids of the chosen options');
                $table->text('other_text')->nullable()->comment('Own text of the option "Other…"');
                $table->index(['question_id']);
            });
        }
    }

    /** @description Drops the tables. */
    public function down(): void
    {
        foreach (['survey_answers', 'survey_responses', 'survey_options', 'survey_questions', 'survey_sections', 'surveys'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
