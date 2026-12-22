<?php
/**
 * @file config.php
 * @path app/Apps/Surveys/config.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Configuration of JS Dotazníky, available as `config('surveys.…')` (merged by
 *   AppServiceProvider from AppManifest::configFile()). Guards against a runaway script or a
 *   mistake in the administration - not business limits.
 */

return [
    // Most surveys of one installation.
    'max_surveys' => 500,

    // Most sections, questions (of the whole survey) and choices of one question.
    'max_sections' => 30,
    'max_questions' => 200,
    'max_options' => 100,

    // Rows of one page of the responses and of the CSV export.
    'responses_per_page' => 50,
    'responses_per_page_max' => 200,
    'export_max' => 20000,

    // Most responses deleted at once.
    'bulk_max' => 1000,
];
