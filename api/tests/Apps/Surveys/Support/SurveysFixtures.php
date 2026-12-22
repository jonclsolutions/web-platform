<?php
/**
 * @file SurveysFixtures.php
 * @path api/tests/Apps/Surveys/Support/SurveysFixtures.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Shared data of the tests of JS Dotazníky: a survey with two sections and a jump
 *   (built through the API of the administration, so the structure is saved the real way), its
 *   publishing and a manager signed in.
 * @dependencies Survey, TestCase helpers (signIn, userWith).
 */

namespace Tests\Apps\Surveys\Support;

use App\Apps\Surveys\Models\Survey;

trait SurveysFixtures
{
    /** @description Signs in an account with every permission of the surveys it needs. */
    protected function manager(array $more = []): void
    {
        $this->signIn($this->userWith(['surveys-manage', ...$more]));
    }

    /**
     * @description The structure of the request: section A (a single choice "Ano"/"Ne" - "Ne" jumps
     *   to the end; a scale 1-5; a required short text) and section B (multiple choice with
     *   "Other…", a number, a date, an e-mail).
     * @return array<int, array<string, mixed>>
     */
    protected function structure(): array
    {
        return [
            [
                'key' => 'a', 'title_i18n' => ['cz' => 'Úvod'], 'next' => null,
                'questions' => [
                    ['type' => 'single', 'is_required' => true, 'title_i18n' => ['cz' => 'Používáte web?'], 'options' => [
                        ['label_i18n' => ['cz' => 'Ano'], 'go_to' => null],
                        ['label_i18n' => ['cz' => 'Ne'], 'go_to' => 'end'],
                    ]],
                    ['type' => 'scale', 'title_i18n' => ['cz' => 'Spokojenost'], 'scale_min' => 1, 'scale_max' => 5,
                        'scale_min_label_i18n' => ['cz' => 'Málo'], 'scale_max_label_i18n' => ['cz' => 'Hodně'], 'options' => []],
                    ['type' => 'short_text', 'is_required' => true, 'title_i18n' => ['cz' => 'Jméno firmy'], 'options' => []],
                ],
            ],
            [
                'key' => 'b', 'title_i18n' => ['cz' => 'Detail'], 'next' => 'end',
                'questions' => [
                    ['type' => 'multiple', 'allow_other' => true, 'title_i18n' => ['cz' => 'Co používáte?'], 'options' => [
                        ['label_i18n' => ['cz' => 'E-shop']],
                        ['label_i18n' => ['cz' => 'Rezervace']],
                    ]],
                    ['type' => 'number', 'title_i18n' => ['cz' => 'Počet zaměstnanců'], 'options' => []],
                    ['type' => 'date', 'title_i18n' => ['cz' => 'Od kdy'], 'options' => []],
                    ['type' => 'email', 'title_i18n' => ['cz' => 'E-mail (nepovinné)'], 'options' => []],
                ],
            ],
        ];
    }

    /**
     * @description A draft with the structure() (created and saved by the API as a manager).
     * @param array<string, mixed> $over Other fields of the save (visibility, slug…).
     * @return Survey
     */
    protected function draft(array $over = []): Survey
    {
        $this->manager();
        $id = $this->postJson('/api/surveys/surveys', ['title_i18n' => ['cz' => 'Spokojenost zákazníků'], 'thank_you_i18n' => ['cz' => 'Děkujeme!']])
            ->assertCreated()->json('data.id');
        $this->putJson("/api/surveys/surveys/{$id}", $over + ['sections' => $this->structure()])->assertOk();

        return Survey::with('sections.questions.options')->findOrFail($id);
    }

    /**
     * @description A published public survey with the structure().
     * @param array<string, mixed> $over
     * @return Survey
     */
    protected function published(array $over = []): Survey
    {
        $survey = $this->draft(['visibility' => 'public'] + $over);
        $this->postJson("/api/surveys/surveys/{$survey->id}/publish")->assertOk();

        return $survey->fresh(['sections.questions.options']);
    }

    /**
     * @description The ids of the questions in their order.
     * @param Survey $survey
     * @return array<int, int>
     */
    protected function questionIds(Survey $survey): array
    {
        return $survey->sections->flatMap(fn ($section) => $section->questions)->pluck('id')->all();
    }

    /**
     * @description The id of a choice by its Czech label.
     * @param Survey $survey
     * @param string $label
     * @return int
     */
    protected function optionId(Survey $survey, string $label): int
    {
        return $survey->sections->flatMap(fn ($s) => $s->questions)->flatMap(fn ($q) => $q->options)
            ->first(fn ($o) => ($o->label_i18n['cz'] ?? null) === $label)->id;
    }
}
