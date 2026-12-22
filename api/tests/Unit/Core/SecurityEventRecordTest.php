<?php

/**
 * @file SecurityEventRecordTest.php
 * @path api/tests/Unit/Core/SecurityEventRecordTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of CoreSecurityEvent::record() and ::contextFromRequest(): the
 *   bucketed, atomic aggregation of security events, the minimal request context, its metadata
 *   (`request_meta`) and the hits of an event (issue #84).
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema).
 */

namespace Tests\Unit\Core;

use App\Models\Core\CoreSecurityEvent;
use App\Models\Core\CoreSecurityEventHit;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * @description App\Models\Core\CoreSecurityEvent (write path).
 */
class SecurityEventRecordTest extends TestCase
{
    /**
     * @description Repeated events (same type, IP, route, 5-minute window) aggregate into one
     *   row - occurrences grows, first_seen_at stays, last_seen_at moves.
     * @input record() twice within the same window (10 s apart).
     * @output One row, occurrences 2, status 'new', last_seen_at 10 s after first_seen_at.
     */
    public function test_same_event_in_window_is_aggregated(): void
    {
        $this->travelTo(now()->startOfHour());
        CoreSecurityEvent::record('login_failed', 'warning', '1.2.3.4', ['route' => 'api/login', 'method' => 'POST', 'user_agent' => 'UA']);
        $this->travel(10)->seconds();
        CoreSecurityEvent::record('login_failed', 'warning', '1.2.3.4', ['route' => 'api/login']);

        $event = CoreSecurityEvent::sole();
        $this->assertSame(2, $event->occurrences);
        $this->assertSame('new', $event->status);
        $this->assertSame('POST', $event->method);
        $this->assertSame('UA', $event->user_agent);
        $this->assertSame(10, (int) $event->first_seen_at->diffInSeconds($event->last_seen_at));
    }

    /**
     * @description A different route, IP or time window starts a new row.
     * @input Same type: route A, route B, other IP, route A again 6 minutes later.
     * @output Four rows.
     */
    public function test_route_ip_and_window_split_rows(): void
    {
        $this->travelTo(now()->startOfHour());
        CoreSecurityEvent::record('throttle_exceeded', 'warning', '1.1.1.1', ['route' => 'api/login']);
        CoreSecurityEvent::record('throttle_exceeded', 'warning', '1.1.1.1', ['route' => 'api/forgot-password']);
        CoreSecurityEvent::record('throttle_exceeded', 'warning', '2.2.2.2', ['route' => 'api/login']);
        $this->travel(6)->minutes();
        CoreSecurityEvent::record('throttle_exceeded', 'warning', '1.1.1.1', ['route' => 'api/login']);

        $this->assertSame(4, CoreSecurityEvent::count());
    }

    /**
     * @description scan_probe aggregates across all routes probed by one IP in a window.
     * @input scan_probe from one IP on '.env' and 'wp-login.php'.
     * @output One row, occurrences 2, route of the first probe.
     */
    public function test_scan_probe_is_route_agnostic(): void
    {
        CoreSecurityEvent::record('scan_probe', 'warning', '6.6.6.6', ['route' => 'api/.env']);
        CoreSecurityEvent::record('scan_probe', 'warning', '6.6.6.6', ['route' => 'wp-login.php']);

        $this->assertSame(2, CoreSecurityEvent::sole()->occurrences);
    }

    /**
     * @description The stored context is always valid JSON of at most 500 characters: an
     *   over-long context is shortened value by value, one that still does not fit is
     *   replaced by a marker; without context (or when it cannot be encoded) nothing is stored.
     * @input Context with a 1000-character note; context with a big nested array; no context;
     *        context with invalid UTF-8.
     * @output a: valid JSON, note cut to 60 chars, route kept; b: {"_truncated":true};
     *   c and d: NULL; missing severity = 'warning', missing IP = NULL.
     */
    public function test_context_is_valid_capped_json(): void
    {
        CoreSecurityEvent::record('a', 'info', '1.1.1.1', ['route' => 'api/login', 'note' => str_repeat('x', 1000)]);
        CoreSecurityEvent::record('b', 'info', '1.1.1.1', ['ids' => range(1, 300)]);
        CoreSecurityEvent::record('c');
        CoreSecurityEvent::record('d', 'info', null, ['user_agent' => "\xB1\x31"]);

        $a = CoreSecurityEvent::where('event_type', 'a')->sole();
        $this->assertLessThanOrEqual(500, mb_strlen($a->getRawOriginal('context_data')));
        $this->assertSame(['route' => 'api/login', 'note' => str_repeat('x', 60)], $a->context_data);
        $this->assertSame(['_truncated' => true], CoreSecurityEvent::where('event_type', 'b')->sole()->context_data);
        $c = CoreSecurityEvent::where('event_type', 'c')->sole();
        $this->assertNull($c->context_data);
        $this->assertSame('warning', $c->severity);
        $d = CoreSecurityEvent::where('event_type', 'd')->sole();
        $this->assertNull($d->context_data);
        $this->assertNull($d->ip_address);
    }

    /**
     * @description Client-controlled columns are cut to their column length, so an over-long
     *   User-Agent / URL / method can never make the insert fail.
     * @input user_agent 300 chars, route 300 chars, method 12 chars.
     * @output Stored lengths 255, 255, 10.
     */
    public function test_client_controlled_columns_are_limited(): void
    {
        CoreSecurityEvent::record('login_failed', 'warning', '1.1.1.1', [
            'user_agent' => str_repeat('u', 300), 'route' => str_repeat('r', 300), 'method' => 'PROPFINDXXXX',
        ]);

        $event = CoreSecurityEvent::sole();
        $this->assertSame(255, mb_strlen($event->user_agent));
        $this->assertSame(255, mb_strlen($event->route));
        $this->assertSame('PROPFINDXX', $event->method);
    }

    /**
     * @description The request context holds only metadata (route, method, user agent, user id,
     *   `_meta`) plus the given extra keys - never the request body, never a value of the query.
     * @input POST /api/login?next=/x&token=abc with a password in the body, a Referer with a query,
     *   extra ['email' => 'a@b.cz'].
     * @output route, method, user_agent, user_id null, _meta (host, referer without its query,
     *   content type, language, protocol, query_keys 'next,token'), _payload null (a login is
     *   never sampled), email; no 'secret' / 'abc'.
     */
    public function test_context_from_request(): void
    {
        $request = Request::create('/api/login?next=/x&token=abc', 'POST', ['password' => 'secret'], [], [], [
            'HTTP_USER_AGENT' => 'UA', 'HTTP_REFERER' => 'https://evil.test/a/b?reset=TOKEN',
        ]);

        $context = CoreSecurityEvent::contextFromRequest($request, ['email' => 'a@b.cz']);

        $this->assertSame([
            'route' => 'api/login', 'method' => 'POST', 'user_agent' => 'UA', 'user_id' => null,
            '_meta' => [
                'host' => 'localhost', 'referer' => 'https://evil.test/a/b', 'content_type' => 'application/x-www-form-urlencoded',
                'accept_language' => 'en-us,en;q=0.5', 'protocol' => 'HTTP/1.1', 'query_keys' => 'next,token',
            ],
            '_payload' => null,
            'email' => 'a@b.cz',
        ], $context);
        $this->assertStringNotContainsString('secret', json_encode($context));
        $this->assertStringNotContainsString('abc', json_encode($context));
    }

    /**
     * @description The metadata of the request go to `request_meta`, the context keeps its own
     *   keys only (its 500-character cap is not spent on them).
     * @input record() with a context from contextFromRequest().
     * @output context_data without `_meta`; request_meta with the host and the query keys.
     */
    public function test_request_meta_is_stored_apart(): void
    {
        $request = Request::create('/api/x?id=1', 'GET');
        CoreSecurityEvent::record('scan_probe', 'warning', '1.1.1.1', CoreSecurityEvent::contextFromRequest($request));

        $event = CoreSecurityEvent::sole();
        $this->assertArrayNotHasKey('_meta', $event->context_data);
        $meta = json_decode($event->getRawOriginal('request_meta'), true);
        $this->assertSame('localhost', $meta['host']);
        $this->assertSame('id', $meta['query_keys']);
    }

    /**
     * @description Every request of an event is a hit: a repeated one counts up, another method,
     *   path, query keys or note is a row of its own; the probing types aggregate every path of
     *   one IP into one event.
     * @input scan_probe from one IP: GET wp-login.php twice, POST wp-login.php, GET .env?x=1;
     *   injection_attempt on two routes with different notes.
     * @output scan_probe: 1 event, occurrences 4, 3 hits (wp-login GET 2×, POST 1×, .env with
     *   query_keys 'x'); injection_attempt: 1 event, 2 hits with their notes.
     */
    public function test_hits_list_the_requests_of_an_event(): void
    {
        foreach ([['GET', '/wp-login.php'], ['GET', '/wp-login.php'], ['POST', '/wp-login.php'], ['GET', '/.env?x=1']] as [$method, $uri]) {
            CoreSecurityEvent::record('scan_probe', 'warning', '6.6.6.6', CoreSecurityEvent::contextFromRequest(Request::create($uri, $method)));
        }
        CoreSecurityEvent::record('injection_attempt', 'warning', '6.6.6.6', ['route' => 'api/a', 'method' => 'GET', 'note' => 'sqli: query.id']);
        CoreSecurityEvent::record('injection_attempt', 'warning', '6.6.6.6', ['route' => 'api/b', 'method' => 'GET', 'note' => 'xss: query.q']);

        $probe = CoreSecurityEvent::where('event_type', 'scan_probe')->sole();
        $this->assertSame(4, $probe->occurrences);
        $hits = $probe->hits()->orderBy('id')->get();
        $this->assertSame([['GET', 'wp-login.php', null, 2], ['POST', 'wp-login.php', null, 1], ['GET', '.env', 'x', 1]],
            $hits->map(fn ($hit) => [$hit->method, $hit->path, $hit->query_keys, $hit->hits])->all());

        $injection = CoreSecurityEvent::where('event_type', 'injection_attempt')->sole();
        $this->assertSame(['sqli: query.id', 'xss: query.q'], $injection->hits()->orderBy('id')->pluck('note')->all());
    }

    /**
     * @description An event keeps at most MAX_HITS distinct requests; the occurrences go on
     *   counting. Its hits are deleted with it.
     * @input MAX_HITS + 5 distinct paths of one scan; the event deleted.
     * @output MAX_HITS hits, occurrences MAX_HITS + 5; after the delete no hit.
     */
    public function test_hits_are_capped_and_go_with_their_event(): void
    {
        for ($i = 0; $i < CoreSecurityEvent::MAX_HITS + 5; $i++) {
            CoreSecurityEvent::record('scan_probe', 'warning', '7.7.7.7', ['route' => "p{$i}", 'method' => 'GET']);
        }

        $event = CoreSecurityEvent::sole();
        $this->assertSame(CoreSecurityEvent::MAX_HITS + 5, $event->occurrences);
        $this->assertSame(CoreSecurityEvent::MAX_HITS, CoreSecurityEventHit::count());

        $event->delete();
        $this->assertSame(0, CoreSecurityEventHit::count());
    }

    /**
     * @description A path with control characters or invalid UTF-8 is stored printable; an event
     *   without a route has no hit.
     * @input route "a\x00b\x1B[31mc\xB1"; an event without context.
     * @output Hit path 'ab[31mc?'; the second event has no hit.
     */
    public function test_hit_path_is_printable_and_needs_a_route(): void
    {
        CoreSecurityEvent::record('scan_probe', 'warning', '8.8.8.8', ['route' => "a\x00b\x1B[31mc\xB1"]);
        CoreSecurityEvent::record('login_failed', 'warning', '8.8.8.8');

        $this->assertSame('ab[31mc?', CoreSecurityEventHit::sole()->path);
    }

    /**
     * @description A random token in the path (a secret link) never reaches the log: the route of
     *   the context, the hit and the path of the Referer get `[token]`; ids and slugs stay.
     * @input POST /api/forms/link/<48 letters>/responses with a Referer /cs/form/link/<the token>;
     *   the path api/items/12/my-slug.
     * @output route api/forms/link/[token]/responses; referer …/cs/form/link/[token]; the hit
     *   path masked; the short path unchanged.
     */
    public function test_tokens_in_paths_are_masked(): void
    {
        $token = str_repeat('Ab3', 16);
        $request = Request::create("/api/forms/link/{$token}/responses", 'POST', [], [], [], ['HTTP_REFERER' => "https://site.example/cs/form/link/{$token}"]);
        $context = CoreSecurityEvent::contextFromRequest($request);
        $this->assertSame('api/forms/link/[token]/responses', $context['route']);
        $this->assertSame('https://site.example/cs/form/link/[token]', $context['_meta']['referer']);
        CoreSecurityEvent::record('throttle_exceeded', 'warning', '1.2.3.4', $context);
        $this->assertStringNotContainsString($token, json_encode(CoreSecurityEvent::sole()->toArray()));
        $this->assertSame('api/items/12/my-slug', CoreSecurityEvent::maskTokens('api/items/12/my-slug'));
    }
}
