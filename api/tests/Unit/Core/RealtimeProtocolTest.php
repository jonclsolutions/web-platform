<?php
/**
 * @file RealtimeProtocolTest.php
 * @path api/tests/Unit/Core/RealtimeProtocolTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The instant updates speak the Pusher protocol of Laravel Reverb correctly:
 *   signatures checked against the worked examples of the Pusher documentation, the shape of a
 *   signal (ids only), the channel names and the browser configuration, the same credentials in
 *   config/realtime.php and config/reverb.php.
 * @dependencies PusherPublisher, RealtimeChannels, Signal, Realtime
 */

namespace Tests\Unit\Core;

use App\Support\Realtime\PusherPublisher;
use App\Support\Realtime\RealtimeChannels;
use App\Support\Realtime\Signal;
use InvalidArgumentException;
use Tests\TestCase;

class RealtimeProtocolTest extends TestCase
{
    /** @description Key and secret of the examples of the Pusher documentation. */
    private const DOC_KEY = '278d425bdf160c739803';
    private const DOC_SECRET = '7ad3773142a6692b25b8';

    /**
     * @description Publishing is signed like the Pusher REST API: the worked example of
     *   "Generating authentication signatures".
     * @input POST /apps/3/events, body {"name":"foo","channels":["project-3"],"data":"{\"some\":\"data\"}"},
     *   timestamp 1353088179, the documentation key and secret.
     * @output body_md5 ec365a…6f, auth_signature da4548…7e6c, auth_version 1.0.
     */
    public function test_publish_signature_matches_the_pusher_example(): void
    {
        $body = '{"name":"foo","channels":["project-3"],"data":"{\"some\":\"data\"}"}';
        $query = PusherPublisher::signedQuery('post', '/apps/3/events', $body, self::DOC_KEY, self::DOC_SECRET, 1353088179);

        $this->assertSame('ec365a775a4cd0599faeb73354201b6f', $query['body_md5']);
        $this->assertSame('da454824c97ba181a32ccc17a72625ba02771f50b50e1e7430e47a1f3f457e6c', $query['auth_signature']);
        $this->assertSame(['auth_key' => self::DOC_KEY, 'auth_timestamp' => '1353088179', 'auth_version' => '1.0'],
            array_intersect_key($query, array_flip(['auth_key', 'auth_timestamp', 'auth_version'])));
        $this->assertArrayNotHasKey('body_md5', PusherPublisher::signedQuery('GET', '/apps/3/channels', '', 'k', 's', 1));
    }

    /**
     * @description A subscription is authorized like a Pusher private channel: the worked example
     *   of "Private channel authorization"; a malformed socket id is refused.
     * @input socket 1234.1234, channel private-foobar, the documentation key and secret; socket "x".
     * @output auth "278d425bdf160c739803:58df8b…c3a4"; InvalidArgumentException.
     */
    public function test_channel_authorization_matches_the_pusher_example(): void
    {
        config(['realtime.key' => self::DOC_KEY, 'realtime.secret' => self::DOC_SECRET]);

        $this->assertSame(
            ['auth' => '278d425bdf160c739803:58df8b0c36d6982b82c3ecf6b4662e34fe8c25bba48f5369f135bf843651c3a4'],
            RealtimeChannels::authorize('1234.1234', 'private-foobar')
        );
        $this->expectException(InvalidArgumentException::class);
        RealtimeChannels::authorize('x', 'private-foobar');
    }

    /**
     * @description One channel per session: private, scoped, an HMAC of the session (no id in it),
     *   the same for the same session, different for another session / scope / secret.
     * @input forSession('admin', 'fam-1') twice, ('admin', 'fam-2'), ('portal', 'fam-1'), another
     *   secret; a bad scope.
     * @output private-admin.<40 hex>; equal; three different names; InvalidArgumentException.
     */
    public function test_channel_of_a_session(): void
    {
        $channel = RealtimeChannels::forSession('admin', 'fam-1');

        $this->assertMatchesRegularExpression('/^private-admin\.[0-9a-f]{40}$/', $channel);
        $this->assertStringNotContainsString('fam-1', $channel);
        $this->assertSame($channel, RealtimeChannels::forSession('admin', 'fam-1'));
        $this->assertNotSame($channel, RealtimeChannels::forSession('admin', 'fam-2'));
        $this->assertStringStartsWith('private-portal.', RealtimeChannels::forSession('portal', 'fam-1'));
        config(['realtime.secret' => 'other']);
        $this->assertNotSame($channel, RealtimeChannels::forSession('admin', 'fam-1'));
        $this->expectException(InvalidArgumentException::class);
        RealtimeChannels::forSession('Admin!', 'fam-1');
    }

    /**
     * @description The browser gets the key, the path and its channel only when realtime is on
     *   and the session has a channel; never the secret.
     * @input clientConfig('private-admin.x'); clientConfig(null); realtime switched off.
     * @output enabled with key / path /realtime / channel; disabled with nulls twice.
     */
    public function test_client_configuration(): void
    {
        $config = RealtimeChannels::clientConfig('private-admin.x');

        $this->assertSame(['enabled' => true, 'key' => config('realtime.key'), 'path' => '/realtime', 'channel' => 'private-admin.x'], $config);
        $this->assertNotContains(config('realtime.secret'), $config);
        $off = ['enabled' => false, 'key' => null, 'path' => null, 'channel' => null];
        $this->assertSame($off, RealtimeChannels::clientConfig(null));
        config(['realtime.enabled' => false]);
        $this->assertSame($off, RealtimeChannels::clientConfig('private-admin.x'));
    }

    /**
     * @description A signal carries a registered type and integer ids only (zadání 6.2).
     * @input a valid signal; empty ids; an unknown type; a text id; a negative id; a bad key;
     *   too many ids.
     * @output payload {v:1, type, ids}; ids {} as an object; InvalidArgumentException for the rest.
     */
    public function test_signal_carries_ids_only(): void
    {
        $signal = new Signal('core.apps.changed', ['app' => 3]);
        $this->assertSame(['v' => 1, 'type' => 'core.apps.changed', 'ids' => ['app' => 3]], $signal->payload());
        $this->assertSame('{"v":1,"type":"core.apps.changed","ids":{}}', json_encode((new Signal('core.apps.changed'))->payload()));
        $this->assertSame((new Signal('core.apps.changed', ['b' => 2, 'a' => 1]))->key(), (new Signal('core.apps.changed', ['a' => 1, 'b' => 2]))->key());

        foreach ([
            ['nope.unknown', []],
            ['core.apps.changed', ['name' => 'Eva']],
            ['core.apps.changed', ['id' => -1]],
            ['core.apps.changed', ['Bad' => 1]],
            ['core.apps.changed', array_fill_keys(range('a', 'i'), 1)],
            ['CORE', []],
        ] as [$type, $ids]) {
            try {
                new Signal($type, $ids);
                $this->fail("Signal {$type} was accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * @description config/reverb.php (the server) and config/realtime.php (the API) use the same
     *   credentials and path - derived from APP_KEY unless set; the browser sends no events.
     * @input the configuration of the tests.
     * @output equal key, secret, app id, path; key of 20 characters; accept_client_events_from
     *   'none'; rate limiting on.
     */
    public function test_server_and_api_share_the_credentials(): void
    {
        $app = config('reverb.apps.apps.0');

        $this->assertSame(config('realtime.key'), $app['key']);
        $this->assertSame(config('realtime.secret'), $app['secret']);
        $this->assertSame(config('realtime.app_id'), $app['app_id']);
        $this->assertSame(config('realtime.path'), config('reverb.servers.reverb.path'));
        $this->assertSame(20, strlen(config('realtime.key')));
        $this->assertSame('none', $app['accept_client_events_from']);
        $this->assertTrue($app['rate_limiting']['enabled']);
    }
}
