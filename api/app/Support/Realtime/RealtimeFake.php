<?php
/**
 * @file RealtimeFake.php
 * @path app/Support/Realtime/RealtimeFake.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Hub of the tests (Realtime::fake(), on by default in Tests\TestCase): validates
 *   and resolves every signal like the real hub, honours the commit, but records it instead of
 *   sending it - so a test can check WHO received WHAT.
 * @dependencies RealtimeHub
 */

namespace App\Support\Realtime;

use PHPUnit\Framework\Assert;

final class RealtimeFake extends RealtimeHub
{
    /** @var array<int, array{type: string, ids: array<string, int>, channels: array<int, string>}> */
    private array $sent = [];

    /** @description See RealtimeHub::queue() - recorded at once (after the commit). */
    protected function queue(Signal $signal, array $channels): void
    {
        $this->sent[] = ['type' => $signal->type, 'ids' => $signal->ids, 'channels' => array_values(array_unique($channels))];
    }

    /** @description Nothing is sent. */
    public function flush(): void
    {
    }

    /**
     * @description Recorded signals, optionally of one type.
     * @param string|null $type Type.
     * @return array<int, array{type: string, ids: array<string, int>, channels: array<int, string>}>
     */
    public function sent(?string $type = null): array
    {
        return array_values(array_filter($this->sent, fn (array $s) => $type === null || $s['type'] === $type));
    }

    /**
     * @description Signals received by one channel.
     * @param string $channel Channel.
     * @return array<int, array{type: string, ids: array<string, int>, channels: array<int, string>}>
     */
    public function sentTo(string $channel): array
    {
        return array_values(array_filter($this->sent, fn (array $s) => in_array($channel, $s['channels'], true)));
    }

    /**
     * @description Asserts a signal of the type (matching the callback, if given) was sent.
     * @param string $type Type.
     * @param callable|null $where fn (array $signal): bool
     * @return void
     */
    public function assertSent(string $type, ?callable $where = null): void
    {
        $matching = array_filter($this->sent($type), fn (array $s) => $where === null || $where($s));
        Assert::assertNotEmpty($matching, "No realtime signal '{$type}' was sent.");
    }

    /**
     * @description Asserts no signal of the type was sent.
     * @param string $type Type.
     * @return void
     */
    public function assertNotSent(string $type): void
    {
        Assert::assertSame([], $this->sent($type), "A realtime signal '{$type}' was sent.");
    }

    /** @description Asserts nothing was sent. */
    public function assertNothingSent(): void
    {
        Assert::assertSame([], $this->sent, 'Realtime signals were sent.');
    }

    /** @description Forgets the recorded signals. */
    public function reset(): void
    {
        $this->sent = [];
    }
}
