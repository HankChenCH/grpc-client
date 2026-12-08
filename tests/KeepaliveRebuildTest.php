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

    public function testKeepaliveDetectsSilentHalfOpenAndRebuildsSoNewRequestSucceeds()
    {
        $this->getContainer();
        $client = new HiClient('127.0.0.1:' . self::MOCK_PORT, [
            'retry_attempts' => 0,
            'timeout' => 0.5,
            'keepalive_enabled' => true,
            'keepalive_interval' => 10,
            'keepalive_confirm_timeout' => 2,
            'keepalive_rebuild_initial_backoff' => 0.2,
            'keepalive_rebuild_max_backoff' => 0.5,
            'keepalive_rebuild_jitter' => 0,
        ]);

        [$reply, $status] = $client->sayHello()->wait();
        $this->assertSame(0, $status->code);
        $this->assertInstanceOf(UserReply::class, $reply);

        // Half-open: the accepted connection goes silent (no response, no
        // RST/FIN); new connections land on a healthy server, modeling the
        // recovered backend the rebuild must find.
        self::$server->silenceCurrentConnections();

        // 验收标准 2: 间隔+确认窗口届满判死并自动重建，重建后新请求成功，
        // 调用方零补偿代码（轮询只为穿越重建窗口，窗口内失败即既有 fail-fast）。
        $this->pollUntilOk($client, 20.0, 'the request after automatic rebuild');

        $this->assertSame(2, self::$server->connectionCount(), 'exactly one rebuild connection expected');
        $this->assertSame(1, self::$server->pingCount(), 'exactly one probe PING on the half-open connection expected');
    }

    public function testKeepaliveSkipsPingWhileConnectionShowsReadActivity()
    {
        $this->getContainer();
        $client = new HiClient('127.0.0.1:' . self::MOCK_PORT, [
            'retry_attempts' => 0,
            'timeout' => 0.5,
            'keepalive_enabled' => true,
            'keepalive_interval' => 10,
            'keepalive_confirm_timeout' => 2,
        ]);

        // Read activity at t≈0 ...
        [$reply, $status] = $client->sayHello()->wait();
        $this->assertSame(0, $status->code);
        System::sleep(5.5);
        // ... and again at t≈5.5, refreshing the window before the interval
        // elapses (验收标准 3: 窗口内有活动则间隔届满也不发 PING).
        [$reply, $status] = $client->sayHello()->wait();
        $this->assertSame(0, $status->code);

        // Cross the 10s mark measured from the FIRST activity: a probe
        // anchored anywhere but the last read activity would have fired by
        // now; the healthy connection must have seen zero PINGs.
        System::sleep(5.9);
        $this->assertSame(0, self::$server->pingCount(), 'no probe PING may be sent while activity keeps the window fresh');
        $this->assertSame(1, self::$server->connectionCount(), 'the healthy connection must not be rebuilt');

        [$reply, $status] = $client->sayHello()->wait();
        $this->assertSame(0, $status->code);
    }

    public function testRebuildBackoffGrowsByMultiplierCapsAtMaxAndResetsAfterSuccess()
    {
        $this->getContainer();
        $client = new HiClient('127.0.0.1:' . self::MOCK_PORT, [
            'retry_attempts' => 0,
            'timeout' => 0.5,
            'keepalive_enabled' => true,
            'keepalive_interval' => 10,
            'keepalive_confirm_timeout' => 2,
            'keepalive_rebuild_initial_backoff' => 0.5,
            'keepalive_rebuild_multiplier' => 1.6,
            'keepalive_rebuild_max_backoff' => 1.2,
            'keepalive_rebuild_jitter' => 0,
        ]);

        [$reply, $status] = $client->sayHello()->wait();
        $this->assertSame(0, $status->code);

        // Hostile server: FIN the established connection (an instant hard
        // death) and RST every later accept — each failed rebuild attempt
        // surfaces as a mock accept timestamp, making the backoff series
        // observable (验收标准 5: 连续失败按初始×倍率递增且不超上限).
        // acceptTimes[0] is the initial request's connection; the rebuild
        // attempts follow it.
        self::$server->refuse();
        $this->waitForAcceptCount(4, 15.0);
        $times = self::$server->acceptTimes();
        // Waits precede attempts: gap1 = 0.5 × 1.6 = 0.8, gap2 = min(0.5 × 1.6², 1.2) = 1.2 (cap reached).
        $this->assertEqualsWithDelta(0.8, $times[2] - $times[1], 0.25, 'second wait must grow by the multiplier');
        $this->assertEqualsWithDelta(1.2, $times[3] - $times[2], 0.3, 'third wait must be capped at max_backoff');

        // Server recovers: the next attempt succeeds (accept #5).
        self::$server->serveAll();
        $this->pollUntilOk($client, 10.0, 'the request after the recovered server');

        // Second failure series: the gap between its first two attempts must
        // restart at initial × multiplier = 0.8 — a carried counter would be
        // capped at 1.2 (验收标准 5: 重建成功后计数重置).
        self::$server->refuse();
        $this->waitForAcceptCount(7, 15.0);
        $times = self::$server->acceptTimes();
        $this->assertEqualsWithDelta(0.8, $times[6] - $times[5], 0.3, 'the counter must reset after a successful rebuild');

        self::$server->serveAll();
        $this->pollUntilOk($client, 10.0, 'the request after the second rebuild');
    }

    public function testGoawayTooManyPingsDoublesKeepaliveIntervalForFollowingConnections()
    {
        $this->getContainer();
        $client = new HiClient('127.0.0.1:' . self::MOCK_PORT, [
            'retry_attempts' => 0,
            'timeout' => 0.5,
            'keepalive_enabled' => true,
            'keepalive_interval' => 10,
            'keepalive_confirm_timeout' => 2,
            'keepalive_rebuild_initial_backoff' => 0.2,
            'keepalive_rebuild_max_backoff' => 0.5,
            'keepalive_rebuild_jitter' => 0,
        ]);

        // The server answers the request and then sends
        // GOAWAY(ENHANCE_YOUR_CALM, "too_many_pings"), holding the connection
        // open (no FIN): the client must identify the signal, declare death,
        // rebuild, and probe future connections at a doubled interval
        // (验收标准 6).
        self::$server->sendGoawayTooManyPingsAfterNextResponse();
        [$reply, $status] = $client->sayHello()->wait();
        $this->assertSame(0, $status->code);

        $this->pollUntilOk($client, 10.0, 'the request after the goaway-triggered rebuild');
        $this->assertSame(2, self::$server->connectionCount(), 'the goaway must have caused one rebuild');

        $grpcClient = $client->_getGrpcClient();
        $this->assertSame(20, $grpcClient->getKeepaliveInterval(), 'the interval must double after too_many_pings');

        // Behavioral half-window check: the rebuilt connection stays silent
        // past the UN-doubled interval mark (10s + recv-granularity margin).
        // An implementation that did not double would have probed by now.
        $bornAt = self::$server->acceptTimes()[1];
        System::sleep(max(0.0, $bornAt + 11.5 - microtime(true)));
        $this->assertSame(0, self::$server->pingCount(2), 'no probe may fire within the un-doubled interval on the rebuilt connection');
        $this->assertSame(2, self::$server->connectionCount(), 'the rebuilt connection must stay alive');

        [$reply, $status] = $client->sayHello()->wait();
        $this->assertSame(0, $status->code);
    }

    public function testKeepaliveIntervalOptionClampsThroughBaseClientEntry()
    {
        // 验收标准 4 的调用方入口形态：经 BaseClient options 配置的间隔在
        // 初始化（首个请求装配连接）时被钳到下限。
        $this->getContainer();
        $client = new HiClient('127.0.0.1:' . self::MOCK_PORT, [
            'retry_attempts' => 0,
            'keepalive_enabled' => true,
            'keepalive_interval' => 5,
        ]);

        [$reply, $status] = $client->sayHello()->wait();
        $this->assertSame(0, $status->code);
        $this->assertSame(10, $client->_getGrpcClient()->getKeepaliveInterval());
    }

    public function testCloseTerminatesRebuildLoopAfterDeathWhileDisconnected()
    {
        $this->getContainer();
        $client = new HiClient('127.0.0.1:' . self::MOCK_PORT, [
            'retry_attempts' => 0,
            'timeout' => 0.5,
            'keepalive_enabled' => true,
            'keepalive_interval' => 10,
            'keepalive_confirm_timeout' => 2,
            'keepalive_rebuild_initial_backoff' => 0.1,
            'keepalive_rebuild_max_backoff' => 0.3,
            'keepalive_rebuild_jitter' => 0,
        ]);

        [$reply, $status] = $client->sayHello()->wait();
        $this->assertSame(0, $status->code);

        // Hostile server: instant death (FIN) and a refused port afterwards,
        // so the rebuild loop spins with a short backoff.
        self::$server->refuse();
        $this->waitForAcceptCount(4, 15.0);

        // close() while disconnected — mid-rebuild, isConnected() already
        // false: the rebuild loop must stop. A background loop with endless
        // connection attempts that the caller cannot cancel is a leak.
        $client->_getGrpcClient()->close();
        $attemptsAtClose = count(self::$server->acceptTimes());
        System::sleep(1.5);
        $this->assertSame(
            $attemptsAtClose,
            count(self::$server->acceptTimes()),
            'no further rebuild attempts may happen after close()'
        );
    }

    protected function waitForAcceptCount(int $count, float $deadlineSeconds): void
    {
        $deadline = microtime(true) + $deadlineSeconds;
        while (microtime(true) < $deadline) {
            if (count(self::$server->acceptTimes()) >= $count) {
                return;
            }
            System::sleep(0.05);
        }
        $this->fail(sprintf('expected %d connection attempts within %.1fs, saw %d', $count, $deadlineSeconds, count(self::$server->acceptTimes())));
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
