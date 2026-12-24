<?php

/**
 * @file WebTextUpdate.php
 * @path app/Apps/Web/Support/WebTextUpdate.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description New wording of the default Czech website content stored in the database (FAQ,
 *   positions, references, help center, e-mail of an inquiry): a file of
 *   `Resources/text-updates/` with pairs old => new and with new questions of the FAQ.
 * @usage In a data migration: `WebTextUpdate::run('2026_12_22')`.
 * @note A Czech text changes ONLY while it still has exactly the former default wording - a text
 *   edited in the administration stays, and so do all other languages, images, order and
 *   visibility. `updated_at` is not touched (nobody edited the record; WebKbSystemContent::
 *   untouched() keeps working). Running it again changes nothing.
 * @dependencies Resources/text-updates/*.json
 */

namespace App\Apps\Web\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class WebTextUpdate
{
    /**
     * @description Replaces the former default texts and adds the new questions of one file.
     * @param string $name File name without `.json`.
     * @return array{replaced: int, added: int} Changed texts and added questions.
     * @throws RuntimeException When the shipped file is missing or not valid.
     */
    public static function run(string $name): array
    {
        $data = json_decode((string) @file_get_contents(self::path($name)), true);
        if (!is_array($data) || ($data['format'] ?? null) !== 1) {
            throw new RuntimeException("The shipped texts text-updates/{$name}.json are missing or not valid.");
        }

        $result = DB::transaction(function () use ($data) {
            $replaced = 0;
            foreach ($data['replace'] as $target => $pairs) {
                [$table, $column] = explode('.', $target, 2);
                $replaced += self::replace($table, $column, array_column($pairs, 'new', 'old'));
            }

            return ['replaced' => $replaced, 'added' => self::addQuestions($data['faq_new'])];
        });

        if (!app()->runningUnitTests()) {
            echo "  Czech website texts: {$result['replaced']} replaced, {$result['added']} questions added (texts edited in the administration are kept)\n";
        }

        return $result;
    }

    /**
     * @description Path of a shipped file.
     * @param string $name File name without `.json`.
     * @return string
     */
    public static function path(string $name): string
    {
        return dirname(__DIR__) . "/Resources/text-updates/{$name}.json";
    }

    /**
     * @description Replaces the Czech texts of one column that still have the former wording.
     * @param string $table Table of the content.
     * @param string $column JSON column with the texts per language.
     * @param array<string, string> $texts Former text => new text.
     * @return int Number of changed rows.
     */
    private static function replace(string $table, string $column, array $texts): int
    {
        if (!Schema::hasTable($table) || !Schema::hasColumn($table, $column)) {
            return 0;
        }

        $changed = 0;
        foreach (DB::table($table)->whereNotNull($column)->get(['id', $column]) as $row) {
            $languages = json_decode((string) $row->{$column}, true);
            $current = is_array($languages) ? ($languages['cz'] ?? null) : null;
            if (!is_string($current) || !isset($texts[$current])) {
                continue;
            }
            $languages['cz'] = $texts[$current];
            DB::table($table)->where('id', $row->id)->update([$column => self::json($languages)]);
            $changed++;
        }

        return $changed;
    }

    /**
     * @description Adds the new questions at the end of their category (found by its Czech name);
     *   a question without its category, or one that is already there, is left out.
     * @param array<int, array{category: string, question: string, answer: string}> $questions
     * @return int Number of added questions.
     */
    private static function addQuestions(array $questions): int
    {
        if (!Schema::hasTable('web_faq_categories') || !Schema::hasTable('web_faq_items')) {
            return 0;
        }

        $czech = fn (?string $json) => json_decode((string) $json, true)['cz'] ?? '';
        $categories = DB::table('web_faq_categories')->pluck('name_i18n', 'id')->map($czech);
        $existing = DB::table('web_faq_items')->pluck('question_i18n')->map($czech)->all();

        $added = 0;
        foreach ($questions as $question) {
            $categoryId = $categories->search($question['category'], true);
            if ($categoryId === false || in_array($question['question'], $existing, true)) {
                continue;
            }
            DB::table('web_faq_items')->insert([
                'category_id'   => $categoryId,
                'question_i18n' => self::json(['cz' => $question['question']]),
                'answer_i18n'   => self::json(['cz' => $question['answer']]),
                'sort_order'    => (int) DB::table('web_faq_items')->where('category_id', $categoryId)->max('sort_order') + 1,
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
            $added++;
        }

        return $added;
    }

    /**
     * @description JSON of texts per language as the models store it.
     * @param array<string, string> $texts Language code => text.
     * @return string
     */
    private static function json(array $texts): string
    {
        return (string) json_encode((object) $texts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
