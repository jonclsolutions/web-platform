<?php
/**
 * @file Audience.php
 * @path app/Support/Realtime/Audience.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Who receives a signal: the private channels of the sessions that may see the
 *   change (plan 2.3 - one channel per session). Resolved by the server when the signal is sent,
 *   with the same rules as the API, so an ended session or a removed permission simply gets
 *   nothing more.
 * @dependencies AdminAudience (core), ChannelAudience; applications add their own (e.g.
 *   ProjectPortal PortalAudience).
 */

namespace App\Support\Realtime;

interface Audience
{
    /**
     * @description Channel names of the receiving sessions.
     * @return array<int, string>
     */
    public function channels(): array;
}
