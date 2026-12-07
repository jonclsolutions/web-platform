<?php

/**
 * @file I18nEmailTemplateTest.php
 * @path api/tests/Unit/Other/I18nEmailTemplateTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the shared confirmation e-mail template logic (I18nEmailTemplate) on
 *   a test template: the texts missing per language and the Czech completion of a stored template
 *   (Czech = the default language). The templates of the applications and their Czech completion
 *   migrations are tested by the applications (the core never needs an installed application).
 * @dependencies
 * - Tests\TestCase; the test template TestEmailTemplate (prefix `test_email`).
 */

namespace Tests\Unit\Other;

use App\Support\Mail\I18nEmailTemplate;
use Tests\TestCase;

/**
 * @description App\Support\Mail\I18nEmailTemplate.
 */
class I18nEmailTemplateTest extends TestCase
{
    /**
     * @description Missing texts: an empty / blank / non-string text counts as missing, flat texts
     *   and labels alike; per language only the languages with something missing (Czech always
     *   checked); no settings row = everything missing.
     * @input Template: cz all but outro (intro blank) and label_ico a number; en only subject.
     * @output missingDefaults [intro, outro, label_ico]; by language cz the same, en all but
     *   subject, de (not stored) every key; null settings: cz every key.
     */
    public function test_missing_texts(): void
    {
        $labels = array_diff_key(TestEmailTemplate::DEFAULTS, array_flip(TestEmailTemplate::FLAT));
        $settings = (object) [
            'test_email_subject_i18n' => ['cz' => 'Předmět', 'en' => 'Subject'],
            'test_email_title_i18n'   => ['cz' => 'Nadpis'],
            'test_email_intro_i18n'   => ['cz' => '   '],
            'test_email_outro_i18n'   => null,
            'test_email_labels_i18n'  => ['cz' => ['label_ico' => 123] + $labels],
        ];
        $all = array_keys(TestEmailTemplate::DEFAULTS);

        $this->assertSame(['intro', 'outro', 'label_ico'], TestEmailTemplate::missingDefaults($settings));
        $this->assertSame([
            'cz' => ['intro', 'outro', 'label_ico'],
            'en' => array_values(array_diff($all, ['subject'])),
            'de' => $all,
        ], TestEmailTemplate::missingByLanguage($settings, ['EN', 'de', 'cz']));
        $this->assertSame(['cz' => $all], TestEmailTemplate::missingByLanguage(null, []));
    }

    /**
     * @description completeDefaults fills only the empty Czech texts with the built-in Czech ones;
     *   filled texts and other languages stay; a complete template is left untouched.
     * @input Template: cz subject 'Můj předmět', labels cz {greeting 'Ahoj'} + en {greeting 'Hi'}.
     * @output true; cz subject kept, title = DEFAULTS; labels cz greeting kept, the rest DEFAULTS;
     *   en kept; nothing missing; a second call false.
     */
    public function test_complete_defaults(): void
    {
        $settings = (object) [
            'test_email_subject_i18n' => ['cz' => 'Můj předmět', 'en' => 'Mine'],
            'test_email_labels_i18n'  => ['cz' => ['greeting' => 'Ahoj'], 'en' => ['greeting' => 'Hi']],
        ];

        $this->assertTrue(TestEmailTemplate::completeDefaults($settings));
        $this->assertSame(['cz' => 'Můj předmět', 'en' => 'Mine'], $settings->test_email_subject_i18n);
        $this->assertSame(['cz' => TestEmailTemplate::DEFAULTS['title']], $settings->test_email_title_i18n);
        $this->assertSame('Ahoj', $settings->test_email_labels_i18n['cz']['greeting']);
        $this->assertSame(TestEmailTemplate::DEFAULTS['label_date'], $settings->test_email_labels_i18n['cz']['label_date']);
        $this->assertSame(['greeting' => 'Hi'], $settings->test_email_labels_i18n['en']);
        $this->assertSame([], TestEmailTemplate::missingDefaults($settings));
        $this->assertFalse(TestEmailTemplate::completeDefaults($settings));
    }
}

/**
 * @description Test template: four flat texts and three labels (`test_email_*_i18n`).
 */
final class TestEmailTemplate extends I18nEmailTemplate
{
    /** @description Column prefix of the test template. */
    public const PREFIX = 'test_email';

    /** @description Built-in Czech texts of the test template. */
    public const DEFAULTS = [
        'subject'    => 'Přijato',
        'title'      => 'Vaše žádost byla přijata',
        'intro'      => 'děkujeme.',
        'outro'      => 'S pozdravem',
        'greeting'   => 'Dobrý den,',
        'label_ico'  => 'IČO',
        'label_date' => 'Datum',
    ];
}
