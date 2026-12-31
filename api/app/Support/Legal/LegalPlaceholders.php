<?php
/**
 * @file LegalPlaceholders.php
 * @path app/Support/Legal/LegalPlaceholders.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Placeholders of the legal document templates ([Company name], [VAT ID] …) filled in
 *   from the company profile when a version is published (and in its preview), so visitors never
 *   see a bracket. A known placeholder without a value (an empty field, or one the profile does not
 *   keep - [Hosting provider]) is reported by unresolved(): the
 *   version cannot be published until the text is written instead of it. Another text in
 *   brackets (e.g. "[masked]") is left alone.
 * @note [Effective date] = the date from which the published version applies (d.m.Y).
 * @dependencies SiteSetting (company profile), config app.frontend_url (website).
 */

namespace App\Support\Legal;

use App\Models\Legal\SiteSetting;

final class LegalPlaceholders
{
    /** @description Placeholder => column of the company profile (null = no source, write it in the text). */
    public const PROFILE_FIELDS = [
        'Company name'              => 'company_name',
        'Registered office'         => 'address',
        'Company ID'                => 'ico',
        'VAT ID'                    => 'dic',
        'Contact e-mail'            => 'contact_email',
        'Phone'                     => 'contact_phone',
        'Website'                   => null,
        'Effective date'            => null,
        'Commercial register entry' => 'register_entry',
        'Hosting provider'          => null,
        // Accessibility statement: only the operator knows how the e-shop was checked and what does not work.
        'Accessibility check'           => null,
        'Known accessibility limitations' => null,
    ];

    /**
     * @description Values of the placeholders for a version (empty string = no value).
     * @param string $effectiveFrom Day from which the version applies (Y-m-d).
     * @param SiteSetting|null $settings Company profile (default the saved one).
     * @return array<string, string> Placeholder name => value.
     */
    public static function values(string $effectiveFrom, ?SiteSetting $settings = null): array
    {
        $settings ??= SiteSetting::query()->first();
        $values = [];
        foreach (self::PROFILE_FIELDS as $name => $column) {
            $value = '';
            if ($column !== null && $settings !== null) {
                // a field switched off in the profile (e.g. VAT ID of a non-payer) has no value
                $value = $settings->isFieldHidden($column) ? '' : trim((string) $settings->{$column});
            }
            $values[$name] = $value;
        }
        $values['Website'] = rtrim((string) config('app.frontend_url'), '/');
        $values['Effective date'] = date('d.m.Y', (int) strtotime($effectiveFrom));

        return $values;
    }

    /**
     * @description Fills the known placeholders that have a value; the others stay as they are.
     * @param string|null $text Heading or content.
     * @param array<string, string> $values values().
     * @return string|null
     */
    public static function fill(?string $text, array $values): ?string
    {
        if ($text === null) {
            return null;
        }

        return preg_replace_callback(self::pattern(), function (array $m) use ($values) {
            $value = $values[$m[1]] ?? '';

            return $value !== '' ? $value : $m[0];
        }, $text);
    }

    /**
     * @description Known placeholders left in texts after fill() (no value) - in the order of
     *   their first occurrence.
     * @param iterable<string|null> $texts Headings and contents (already filled).
     * @return list<string> Placeholder names, e.g. ['Hosting provider'].
     */
    public static function unresolved(iterable $texts): array
    {
        $found = [];
        foreach ($texts as $text) {
            if ($text !== null && preg_match_all(self::pattern(), $text, $m)) {
                foreach ($m[1] as $name) {
                    $found[$name] = true;
                }
            }
        }

        return array_keys($found);
    }

    /**
     * @description Columns of the company profile a text takes data from.
     * @param string|null $text Heading or content with placeholders.
     * @return list<string> Columns, e.g. ['company_name', 'ico'].
     */
    public static function profileFields(?string $text): array
    {
        preg_match_all(self::pattern(), (string) $text, $m);

        return array_values(array_unique(array_filter(array_map(fn (string $name) => self::PROFILE_FIELDS[$name], $m[1]))));
    }

    /**
     * @description Pattern of the known placeholders, e.g. /\[(Company name|VAT ID|…)\]/.
     * @return string
     */
    private static function pattern(): string
    {
        $names = array_map(fn (string $name) => preg_quote($name, '/'), array_keys(self::PROFILE_FIELDS));

        return '/\[(' . implode('|', $names) . ')\]/';
    }
}
