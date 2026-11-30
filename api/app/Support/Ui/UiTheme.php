<?php
/**
 * @file UiTheme.php
 * @path app/Support/Ui/UiTheme.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Colour mode of the administration and of the client project portal, chosen by each
 *   account for itself (My account → Preferences; portal My account): light (the default, the look
 *   so far) or dark. Only the colours change - the layout stays. The public web and the e-shop are
 *   never affected. Stored on the account (`users.ui_theme`, `project_portal_project_accounts.ui_theme`)
 *   so it follows the account to every browser.
 * @dependencies none
 */

namespace App\Support\Ui;

final class UiTheme
{
    /** @description Light mode - the default of every account. */
    public const LIGHT = 'light';

    /** @description Dark mode. */
    public const DARK = 'dark';

    /** @description Allowed values (validation, the column). */
    public const VALUES = [self::LIGHT, self::DARK];

    /** @description Longest value (length of the column). */
    public const MAX_LENGTH = 5;

    /**
     * @description A stored value as the API sends it - anything unknown is the light mode.
     * @param mixed $value Stored value.
     * @return string
     */
    public static function of(mixed $value): string
    {
        return in_array($value, self::VALUES, true) ? $value : self::LIGHT;
    }
}
