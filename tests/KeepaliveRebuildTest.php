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

use Grpc\UserReply;
use Hyperf\Context\ApplicationContext;
use Hyperf\Coroutine\Channel\Pool as ChannelPool;
use Hyperf\Coroutine\Coroutine;
use Swoole\Coroutine\System;
use Hyperf\Di\Container;
use Hyperf\Grpc\Parser;
use Hyperf\GrpcClient\BaseClient;
use Hyperf\GrpcClient\Exception\GrpcClientException;
use HyperfTest\GrpcClient\Stub\HiClient;
use HyperfTest\GrpcClient\Stub\Http2MockServer;
use Mockery;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Keepalive liveness detection and automatic rebuild (spec 20261207-e8e3
 * FR-2, ticket 20261207-7fc3). The wire-level half-open simulation follows
 * the spec test decision: the raw HTTP/2 mock server accepts the connection
 * and then stays silent (never RST/FIN); liveness = no read activity within
 * the confirmation window after a PING.
 *
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class KeepaliveRebuildTest extends TestCase
{
    private const MOCK_PORT = 2246;

    public static Http2MockServer $server;

    public static function setUpBeforeClass(): void
    {
        Coroutine::create(function () {
            self::$server = new Http2MockServer('127.0.0.1', self::MOCK_PORT);
        });
    }

    public static function tearDownAfterClass(): void
    {
        Coroutine::create(function () {
            self::$server->stop();
        });
    }

    protected function setUp(): void
    {
        self::$server->serveAll();
        self::$server->resetStats();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function testDefaultOffKeepaliveKeepsSilentHalfOpenConnectionUntouched()
    {
        $this->getContainer();
        $client = new HiClient('127.0.0.1:' . self::MOCK_PORT, ['retry_attempts' => 0, 'timeout' => 1.0]);

        [$reply, $status] = $client->sayHello()->wait();
        $this->assertSame(0, $status->code);
        $this->assertInstanceOf(UserReply::class, $reply);

        // Server goes silent on the established connection (half-open: no
        // response, no RST/FIN). Without keepalive configuration the library
        // must behave exactly as before this feature: the request surfaces
        // the existing 'No response' status and the connection is left as is.
        self::$server->silenceCurrentConnections();
        [$reply, $status] = $client->sayHello()->wait();
        $this->assertSame(Parser::GRPC_ERROR_NO_RESPONSE, $status->code);
        $this->assertSame('No response', $status->details);
        $this->assertNull($reply);

        System::sleep(2.0);
        $grpcClient = $client->_getGrpcClient();
        $this->assertSame(1, self::$server->connectionCount(), 'no automatic rebuild may happen without keepalive');
        $this->assertTrue($grpcClient->isConnected(), 'the half-open connection must not be torn down');
    }

    /**
     * Waits until the callable reports success, polling to ride out the
     * rebuild window; failures inside the window are the documented
     * fail-fast behavior, not test failures.
     */
    protected function pollUntilOk(BaseClient $client, float $deadlineSeconds, string $what): void
    {
        $deadline = microtime(true) + $deadlineSeconds;
        $lastError = null;
        while (microtime(true) < $deadline) {
            try {
                [$reply, $status] = $client->sayHello()->wait();
                if ($status->code === 0 && $reply instanceof UserReply) {
                    return;
                }
                $lastError = sprintf('status code %s', $status->code);
            } catch (GrpcClientException $exception) {
                $lastError = $exception->getMessage();
            }
            System::sleep(0.3);
        }
        $this->fail(sprintf('%s did not succeed within %.1fs (last: %s)', $what, $deadlineSeconds, $lastError));
    }

    protected function getContainer()
    {
        $container = Mockery::mock(Container::class);
        $container->shouldReceive('get')->with(ChannelPool::class)->andReturn(new ChannelPool());
        $container->shouldReceive('has')->andReturn(false);
        ApplicationContext::setContainer($container);
        return $container;
    }
}
