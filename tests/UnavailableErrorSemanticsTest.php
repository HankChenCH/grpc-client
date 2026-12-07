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

use Grpc\Info;
use Grpc\UserReply;
use Hyperf\Context\ApplicationContext;
use Hyperf\Coroutine\Channel\Pool as ChannelPool;
use Hyperf\Coroutine\Coroutine;
use Hyperf\Di\Container;
use Hyperf\Grpc\Parser;
use Hyperf\Grpc\StatusCode;
use Hyperf\GrpcClient\BaseClient;
use Hyperf\GrpcClient\Exception\GrpcClientException;
use HyperfTest\GrpcClient\Stub\HiClient;
use HyperfTest\GrpcClient\Stub\Http2MockServer;
use Mockery;
use Swoole\Coroutine\System;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * UNAVAILABLE(14) error semantics for the liveness-death and rebuild paths
 * (spec 20261207-e8e3 实现决策 4/5/6, ticket 20261207-db2b): in-flight
 * requests terminated by a death teardown surface UNAVAILABLE within the
 * configured timeout, in-flight streams (incl. streaming remnants) end
 * through the existing cleanup path with the unchanged exception type but
 * code 14, and healthy-but-slow connections keep the existing
 * 'No response' semantics. The wire-level half-open simulation reuses the
 * keepalive suite's mock server (ADR 20261207-c2d4).
 *
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class UnavailableErrorSemanticsTest extends TestCase
{
    private const MOCK_PORT = 2247;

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

    /**
     * 验收标准 1（spec 场景 FR-3 之一）: a request issued inside the
     * pre-death window of a half-open connection must end with a
     * UNAVAILABLE(14) status when the keepalive probe declares the
     * connection dead — bounded by its configured timeout, never hanging.
     */
    public function testUnaryRequestInFlightAtDeathReturnsUnavailableWithinConfiguredTimeout()
    {
        $this->getContainer();
        // timeout 4.0 doubles as the receive-pad cycle: with
        // permit_without_stream the probe fires at the first pad boundary
        // past the 10s silence floor and death lands one cycle later, so a
        // request issued midway (probe fired, death not yet declared) ends
        // well inside its 4s receive timeout.
        $client = new HiClient('127.0.0.1:' . self::MOCK_PORT, [
            'retry_attempts' => 0,
            'timeout' => 4.0,
            'keepalive_enabled' => true,
            'keepalive_interval' => 10,
            'keepalive_confirm_timeout' => 2,
            'keepalive_permit_without_stream' => true,
        ]);

        [$reply, $status] = $client->sayHello()->wait();
        $this->assertSame(0, $status->code);
        $this->assertInstanceOf(UserReply::class, $reply);

        // Half-open: the accepted connection goes silent (no response, no
        // RST/FIN); the request below is issued while the connection is not
        // yet declared dead.
        self::$server->silenceCurrentConnections();

        $this->waitForProbePing(15.0);
        $pingAt = self::$server->pingTimes()[0];

        // Start midway into the final pad cycle: the probe has fired, death
        // has not been declared yet (决策 5: 探活判死时的在途请求).
        $startAt = $pingAt + 2.0;
        System::sleep(max(0.0, $startAt - microtime(true)));

        $startedAt = microtime(true);
        [$reply, $status] = $client->sayHello()->wait();
        $elapsed = microtime(true) - $startedAt;

        $this->assertSame(StatusCode::UNAVAILABLE, $status->code, 'the death teardown must surface UNAVAILABLE, got ' . $status->code);
        $this->assertSame('connection lost and rebuilding', $status->details);
        $this->assertNull($reply);
        $this->assertLessThan(4.0, $elapsed, sprintf('the in-flight request must end within the configured timeout, took %.2fs', $elapsed));

        // The rebuild loop is still parked in its backoff: close() must
        // abandon it so the test leaves no late connection attempts behind.
        $client->_getGrpcClient()->close();
        System::sleep(0.5);
    }

    /**
     * 验收标准 3（spec 场景 FR-6）: when the death teardown ends in-flight
     * streams, a parked server-streaming call terminates with the unchanged
     * exception type carrying code 14, and a fresh streaming call works
     * normally after the rebuild.
     */
    public function testInFlightServerStreamTerminatesAsUnavailableAndNewStreamWorksAfterRebuild()
    {
        $this->getContainer();
        $client = new HiClient('127.0.0.1:' . self::MOCK_PORT, [
            'retry_attempts' => 0,
            'timeout' => 1.0,
            'keepalive_enabled' => true,
            'keepalive_interval' => 10,
            'keepalive_confirm_timeout' => 2,
            'keepalive_rebuild_initial_backoff' => 0.2,
            'keepalive_rebuild_max_backoff' => 0.5,
            'keepalive_rebuild_jitter' => 0,
        ]);

        [$reply, $status] = $client->sayHello()->wait();
        $this->assertSame(0, $status->code);

        // Half-open, then start a server-streaming call on the same
        // connection: the mock never answers, so recv() parks indefinitely
        // until the death teardown ends it (含 streaming 残尾按断连错误路径终结).
        self::$server->silenceCurrentConnections();
        $call = $client->sayHelloStream();
        $call->send(new Info());

        $startedAt = microtime(true);
        try {
            $call->recv();
            $this->fail('the in-flight streaming call must be terminated by the death teardown');
        } catch (GrpcClientException $exception) {
            $this->assertInstanceOf(GrpcClientException::class, $exception, 'the streaming exception type must not change');
            $this->assertSame(StatusCode::UNAVAILABLE, $exception->getCode(), 'the streaming disconnect code must be 14, got ' . $exception->getCode());
        }
        $this->assertLessThan(15.0, microtime(true) - $startedAt, 'the parked stream must be ended by the teardown, not hang');

        // The rebuild lands on a healthy server; new streams must work
        // normally (FR-6: 重建完成后新流正常，不做流内恢复).
        self::$server->serveAll();
        $this->waitForAcceptCount(2, 10.0);
        $this->pollUntilOk($client, 10.0, 'the unary request after the rebuild');

        $call = $client->sayHelloStream();
        $call->send(new Info());
        [$reply, $status] = $call->recv();
        $this->assertInstanceOf(UserReply::class, $reply);
        $this->assertSame(0, $status);

        [$reply, $status, $response] = $call->recv();
        $this->assertNull($reply);
        $this->assertSame(0, $status);
        $this->assertFalse($response->pipeline, 'the stream must end cleanly');
    }

    /**
     * 验收标准 2（spec 场景 FR-3 之二，决策卡 ②）: a new request issued
     * while the connection is mid-rebuild (backoff wait or failing connect
     * attempts) must fail immediately with UNAVAILABLE — no queueing behind
     * the rebuild, no retry storm (grpc-go TRANSIENT_FAILURE alignment).
     */
    public function testNewRequestDuringRebuildWindowFailsImmediatelyWithUnavailable()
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
        // so the rebuild loop keeps spinning — the whole accept stream is
        // one long rebuild window.
        self::$server->refuse();
        $this->waitForAcceptCount(3, 15.0);

        $startedAt = microtime(true);
        try {
            $client->sayHello()->wait();
            $this->fail('a request inside the rebuild window must be rejected immediately');
        } catch (GrpcClientException $exception) {
            $this->assertSame(StatusCode::UNAVAILABLE, $exception->getCode(), 'the rebuild-window reject must carry code 14, got ' . $exception->getCode());
            $this->assertLessThan(0.5, microtime(true) - $startedAt, sprintf('the reject must be immediate, took %.2fs', microtime(true) - $startedAt));
        }

        // The rebuild lands once the server recovers: new requests flow again.
        self::$server->serveAll();
        $this->pollUntilOk($client, 10.0, 'the request after the recovered server');
    }

    /**
     * 验收标准 4（FR-5 兼容守护）: a receive timeout on a HEALTHY but slow
     * connection keeps the existing 'No response' semantics — the new
     * UNAVAILABLE paths must not leak into ordinary timeouts, and the
     * healthy connection must see neither a probe nor a rebuild.
     */
    public function testSlowButHealthyConnectionKeepsNoResponseSemantics()
    {
        $this->getContainer();
        $client = new HiClient('127.0.0.1:' . self::MOCK_PORT, [
            'retry_attempts' => 0,
            'timeout' => 1.0,
            'keepalive_enabled' => true,
            'keepalive_interval' => 10,
            'keepalive_confirm_timeout' => 2,
        ]);

        [$reply, $status] = $client->sayHello()->wait();
        $this->assertSame(0, $status->code);

        // The server turns slow (3s per answer) — healthy, just slow.
        self::$server->delayCurrentConnections(3.0);
        [$reply, $status] = $client->sayHello()->wait();
        $this->assertSame(Parser::GRPC_ERROR_NO_RESPONSE, $status->code, 'an ordinary receive timeout must keep the No response code, got ' . $status->code);
        $this->assertSame('No response', $status->details);
        $this->assertNull($reply);

        // The connection stays healthy: after the slow answer drains, the
        // next request succeeds on the same connection with no probe and no
        // rebuild (间隔未届满：无探活).
        self::$server->delayCurrentConnections(0.0);
        System::sleep(2.5);
        [$reply, $status] = $client->sayHello()->wait();
        $this->assertSame(0, $status->code);
        $this->assertInstanceOf(UserReply::class, $reply);
        $this->assertSame(1, self::$server->connectionCount(), 'the healthy connection must not be rebuilt');
        $this->assertSame(0, self::$server->pingCount(), 'a healthy connection below the interval must not be probed');
    }

    protected function waitForProbePing(float $deadlineSeconds): void
    {
        $deadline = microtime(true) + $deadlineSeconds;
        while (microtime(true) < $deadline) {
            if (self::$server->pingCount() > 0) {
                return;
            }
            System::sleep(0.1);
        }
        $this->fail(sprintf('the probe PING never fired within %.1fs', $deadlineSeconds));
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
