<?php
/**
 * @file ChannelAudience.php
 * @path app/Support/Realtime/ChannelAudience.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A fixed list of channels - an audience resolved BEFORE the sessions end (the
 *   signal "your session ended" goes to sessions that will no longer exist when it is sent).
 * @dependencies Audience
 */

namespace App\Support\Realtime;

final class ChannelAudience implements Audience
{
    /** @param array<int, string> $channels Channel names. */
    public function __construct(private readonly array $channels)
    {
    }

    /** @description See Audience::channels(). */
    public function channels(): array
    {
        return array_values(array_unique($this->channels));
    }
}
