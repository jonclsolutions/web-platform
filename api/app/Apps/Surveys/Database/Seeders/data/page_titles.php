<?php
/**
 * @file page_titles.php
 * @path app/Apps/Surveys/Database/Seeders/data/page_titles.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Browser tab titles of the public survey pages (legal_page_titles, area `surveys`):
 *   one row per page key of the Angular routes (`title: 'surveys.page_key'`). Added only here
 *   (SurveysBaseDataSeeder - a missing row on the next deploy, existing texts stay); the
 *   administration edits their texts (Texty dotazníků). A survey page adds the title of the survey.
 */

return [
    [
        'area' => 'surveys',
        'page_key' => 'list',
        'route_path' => '/survey',
        'title_i18n' => ['cz' => 'Dotazníky | Company name', 'en' => 'Surveys | Company name'],
        'sort_order' => 5,
    ],
    [
        'area' => 'surveys',
        'page_key' => 'survey',
        'route_path' => '/survey/:slug',
        'title_i18n' => ['cz' => 'Dotazník | Company name', 'en' => 'Survey | Company name'],
        'sort_order' => 10,
    ],
    [
        'area' => 'surveys',
        'page_key' => 'maintenance',
        'route_path' => '/survey/maintenance',
        'title_i18n' => ['cz' => 'Dotazníky jsou v údržbě | Company name', 'en' => 'Surveys under maintenance | Company name'],
        'sort_order' => 20,
    ],
    [
        // the privacy policy in the layout of the surveys (the link under the form)
        'area' => 'surveys',
        'page_key' => 'privacy-policy',
        'route_path' => '/survey/privacy-policy',
        'title_i18n' => ['cz' => 'Ochrana osobních údajů | Company name', 'en' => 'Privacy policy | Company name'],
        'sort_order' => 30,
    ],
    [
        'area' => 'surveys',
        'page_key' => 'not-found',
        'route_path' => '/survey/…',
        'title_i18n' => ['cz' => 'Stránka nenalezena | Company name', 'en' => 'Page not found | Company name'],
        'sort_order' => 40,
    ],
];
