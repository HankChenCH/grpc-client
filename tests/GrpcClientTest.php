<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace HyperfTest\GrpcClient;

use Hyperf\Coroutine\Channel\Pool as ChannelPool;
use Hyperf\GrpcClient\GrpcClient;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Receive-side message length limit configuration: defaults to the ecosystem
 * value of 4MB and is overridable through the max_message_length option
 * (spec 20261207-44c7 FR-4, 验收标准 3).
 *
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class GrpcClientTest extends TestCase
{
    public function testMaxMessageLengthDefaultsToFourMegabytesOnReceive()
    {
        $client = new GrpcClient(new ChannelPool());
        $client->set('127.0.0.1:50051');

        $this->assertSame(4 * 1024 * 1024, $client->getMaxMessageLength());
    }

    public function testMaxMessageLengthOptionOverridesTheDefault()
    {
        $client = new GrpcClient(new ChannelPool());
        $client->set('127.0.0.1:50051', ['max_message_length' => 1024]);

        $this->assertSame(1024, $client->getMaxMessageLength());
    }

    public function testInvalidMaxMessageLengthOptionIsRejectedWithContext()
    {
        // Non-positive and non-integer values must fail assembly loudly with
        // the offending value in the message — never a silent (int) cast.
        foreach (['abc', 0, -5] as $invalid) {
            $client = new GrpcClient(new ChannelPool());
            try {
                $client->set('127.0.0.1:50051', ['max_message_length' => $invalid]);
                $this->fail(sprintf(
                    'max_message_length = %s must be rejected with context',
                    var_export($invalid, true)
                ));
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('max_message_length', $exception->getMessage());
                $this->assertStringContainsString(var_export($invalid, true), $exception->getMessage());
            }
        }
    }

    public function testKeepaliveIntervalDefaultsToThirtySeconds()
    {
        // Spec 20261207-e8e3 实现决策 2: keepalive off by default, probe
        // interval defaults to the ecosystem value of 30s.
        $client = new GrpcClient(new ChannelPool());
        $client->set('127.0.0.1:50051');

        $this->assertFalse($client->isKeepaliveEnabled());
        $this->assertSame(30, $client->getKeepaliveInterval());
    }

    public function testKeepaliveIntervalBelowTenSecondFloorIsClamped()
    {
        // 验收标准 4: an interval below the 10s floor is clamped at set() time.
        $client = new GrpcClient(new ChannelPool());
        $client->set('127.0.0.1:50051', ['keepalive_enabled' => true, 'keepalive_interval' => 5]);

        $this->assertSame(10, $client->getKeepaliveInterval());

        $client = new GrpcClient(new ChannelPool());
        $client->set('127.0.0.1:50051', ['keepalive_enabled' => true, 'keepalive_interval' => 15]);
        $this->assertSame(15, $client->getKeepaliveInterval());
    }

    public function testKeepaliveOptionDefaultsMatchSpecParameterModel()
    {
        $client = new GrpcClient(new ChannelPool());
        $client->set('127.0.0.1:50051', ['keepalive_enabled' => true]);

        $this->assertSame(20, $client->getKeepaliveConfirmTimeout());
        $this->assertFalse($client->getKeepalivePermitWithoutStream());
        $this->assertSame(1.0, $client->getRebuildInitialBackoff());
        $this->assertSame(1.6, $client->getRebuildMultiplier());
        $this->assertSame(120.0, $client->getRebuildMaxBackoff());
        $this->assertSame(0.2, $client->getRebuildJitter());
        $this->assertSame(20.0, $client->getRebuildConnectTimeout());
    }

    public function testKeepaliveOptionOverridesTakeEffect()
    {
        $client = new GrpcClient(new ChannelPool());
        $client->set('127.0.0.1:50051', [
            'keepalive_enabled' => true,
            'keepalive_interval' => 45,
            'keepalive_confirm_timeout' => 9,
            'keepalive_permit_without_stream' => true,
            'keepalive_rebuild_initial_backoff' => 2.0,
            'keepalive_rebuild_multiplier' => 2.0,
            'keepalive_rebuild_max_backoff' => 60.0,
            'keepalive_rebuild_jitter' => 0.5,
            'keepalive_rebuild_connect_timeout' => 7.0,
        ]);

        $this->assertSame(45, $client->getKeepaliveInterval());
        $this->assertSame(9, $client->getKeepaliveConfirmTimeout());
        $this->assertTrue($client->getKeepalivePermitWithoutStream());
        $this->assertSame(2.0, $client->getRebuildInitialBackoff());
        $this->assertSame(2.0, $client->getRebuildMultiplier());
        $this->assertSame(60.0, $client->getRebuildMaxBackoff());
        $this->assertSame(0.5, $client->getRebuildJitter());
        $this->assertSame(7.0, $client->getRebuildConnectTimeout());
    }

    public function testInvalidKeepaliveOptionsAreRejectedWithContext()
    {
        // Malformed values must fail assembly loudly naming the option —
        // never a silent cast that would poison the background probe loop.
        foreach ([
            ['keepalive_interval', 'abc'],
            ['keepalive_interval', 0],
            ['keepalive_confirm_timeout', -3],
            ['keepalive_rebuild_multiplier', 0.5],
            ['keepalive_rebuild_jitter', 1.5],
        ] as [$option, $value]) {
            $client = new GrpcClient(new ChannelPool());
            try {
                $client->set('127.0.0.1:50051', ['keepalive_enabled' => true, $option => $value]);
                $this->fail(sprintf('%s = %s must be rejected with context', $option, var_export($value, true)));
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString($option, $exception->getMessage());
                $this->assertStringContainsString(var_export($value, true), $exception->getMessage());
            }
        }
    }
}
