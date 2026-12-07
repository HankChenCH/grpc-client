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
}
