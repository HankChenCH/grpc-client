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
use Hyperf\Coroutine\Parallel;
use Hyperf\Di\Container;
use Hyperf\Grpc\Parser;
use Hyperf\GrpcClient\BaseClient;
use Hyperf\GrpcClient\Exception\GrpcClientException;
use Hyperf\GrpcClient\GrpcClient;
use HyperfTest\GrpcClient\Stub\HiClient;
use Mockery;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine\Http\Server;
use Swoole\Coroutine\System;
use RuntimeException;
use TypeError;

/**
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class BaseClientTest extends TestCase
{
    public static $server;

    public static function setUpBeforeClass(): void
    {
        // Dummy server pretending as gRPC
        Coroutine::create(function () {
            self::$server = new Server('127.0.0.1', 2222, false);
            self::$server->handle('/', function ($request, $response) {
                $response->end(Parser::serializeMessage(new UserReply()));
            });
            self::$server->handle('/bug', function ($request, $response) {
                $response->end('');
            });
            self::$server->start();
        });
    }

    public static function tearDownAfterClass(): void
    {
        Coroutine::create(function () {
            self::$server->shutdown();
        });
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function testGrpcClientConnectionFailure()
    {
        $this->getContainer();
        $client = new BaseClient('127.0.0.1:1111');
        $this->expectException(GrpcClientException::class);
        $client->_getGrpcClient();
    }

    public function testGrpcClientLaziness()
    {
        $this->getContainer();
        $client = new HiClient('127.0.0.1:2222');
        $this->assertTrue(true); // No Exception Occurs
        $this->assertNotNull($client->_getGrpcClient());
    }

    public function testGrpcClientAutoClose()
    {
        $this->getContainer();
        $client = new HiClient('127.0.0.1:2222');
        $this->assertTrue($client->isConnected());
        $grpcClient = $client->_getGrpcClient();
        unset($client);
        $this->assertFalse($grpcClient->isConnected());
    }

    public function testGrpcClientReconnect()
    {
        $this->getContainer();
        $client = new HiClient('127.0.0.1:2222');
        $this->assertGreaterThan(0, $client->sayHello());
        $client->close();
        $this->assertGreaterThan(0, $client->sayHello());
    }

    public function testGrpcClientConcurrent()
    {
        $this->getContainer();

        $p = new Parallel();
        $p->add(function () {
            $client = new HiClient('127.0.0.1:2222', ['retry_attempts' => 0]);
            $this->assertGreaterThan(0, $client->sayHello());
            $this->assertGreaterThan(0, $client->sayHello());
            $this->assertGreaterThan(0, $client->sayHello());
            $this->assertGreaterThan(0, $client->sayHello());
            return true;
        });
        $p->add(function () {
            $client = new HiClient('127.0.0.1:2222', ['retry_attempts' => 0]);
            $this->assertGreaterThan(0, $client->sayHello());
            $this->assertGreaterThan(0, $client->sayHello());
            $this->assertGreaterThan(0, $client->sayHello());
            $this->assertGreaterThan(0, $client->sayHello());
            return true;
        });
        $p->wait(true);
    }

    public function testDifferentClientCountInstancesDoNotPolluteEachOthersRouting()
    {
        $this->getContainer();

        $p = new Parallel();
        $taskCount = 8;
        for ($i = 0; $i < $taskCount; ++$i) {
            $p->add(function () {
                $countThree = new HiClient('127.0.0.1:2222', ['client_count' => 3, 'retry_attempts' => 0]);
                $countOne = new HiClient('127.0.0.1:2222', ['client_count' => 1, 'retry_attempts' => 0]);

                // Interleave both instances: each must pick from its own client
                // pool and complete a full unary round trip.
                [$replyThree, $statusThree] = $countThree->sayHello()->wait();
                $this->assertSame(0, $statusThree->code);
                $this->assertInstanceOf(UserReply::class, $replyThree);

                [$replyOne, $statusOne] = $countOne->sayHello()->wait();
                $this->assertSame(0, $statusOne->code);
                $this->assertInstanceOf(UserReply::class, $replyOne);

                [$replyThreeAgain, $statusThreeAgain] = $countThree->sayHello()->wait();
                $this->assertSame(0, $statusThreeAgain->code);
                $this->assertInstanceOf(UserReply::class, $replyThreeAgain);

                [$replyOneAgain, $statusOneAgain] = $countOne->sayHello()->wait();
                $this->assertSame(0, $statusOneAgain->code);
                $this->assertInstanceOf(UserReply::class, $replyOneAgain);

                return true;
            });
        }
        $p->wait(true);
        $this->assertTrue(true); // No routing pollution exception occurred in any task
    }

    public function testRecreatedInstanceDoesNotInheritDestroyedInstanceRouting()
    {
        $this->getContainer();

        $p = new Parallel();
        $taskCount = 8;
        for ($i = 0; $i < $taskCount; ++$i) {
            $p->add(function () {
                $countThree = new HiClient('127.0.0.1:2222', ['client_count' => 3, 'retry_attempts' => 0]);
                [$replyThree, $statusThree] = $countThree->sayHello()->wait();
                $this->assertSame(0, $statusThree->code);
                $this->assertInstanceOf(UserReply::class, $replyThree);
                unset($countThree);

                // Same coroutine, recreated instance: PHP may hand the new
                // object the destroyed one's spl_object_hash, so it must not
                // inherit the destroyed instance's routing index.
                $countOne = new HiClient('127.0.0.1:2222', ['client_count' => 1, 'retry_attempts' => 0]);
                [$replyOne, $statusOne] = $countOne->sayHello()->wait();
                $this->assertSame(0, $statusOne->code);
                $this->assertInstanceOf(UserReply::class, $replyOne);

                return true;
            });
        }
        $p->wait(true);
        $this->assertTrue(true); // Recreated instances routed on their own pool
    }

    public function testConcurrentFirstInitializationRacersAllGetInitializedClient()
    {
        // First pool resolution fails transiently while yielding, so the init
        // holder fails mid-initialization while contenders are parked on the
        // init lock: every contender must wait and reuse (or take over), never
        // silently proceed with an uninitialized (null) client group.
        $this->getContainer(delayResolution: true);
        $client = new HiClient('127.0.0.1:2222', ['retry_attempts' => 0]);

        $p = new Parallel();
        $racerCount = 8;
        for ($i = 0; $i < $racerCount; ++$i) {
            $p->add(function () use ($client) {
                $attempts = 0;
                while (true) {
                    try {
                        $grpcClient = $client->_getGrpcClient();
                        break;
                    } catch (RuntimeException $transient) {
                        // Only the documented transient infrastructure failure
                        // is retryable; anything else must propagate.
                        if (++$attempts >= 3) {
                            throw $transient;
                        }
                    }
                }
                $this->assertInstanceOf(GrpcClient::class, $grpcClient);
                $this->assertTrue($grpcClient->isRunning());

                return true;
            });
        }
        $p->wait(true);
        $this->assertTrue(true); // Every racer obtained an initialized, running client
    }

    public function testPureConcurrentFirstInitializationRacersAllGetRunningClient()
    {
        // Control case for spec FR-1 scenario 2 literal wording: pure success
        // race, no failure injection — every racer must end up with a running
        // client. (The failure-revealing variant lives in
        // testConcurrentFirstInitializationRacersAllGetInitializedClient.)
        $this->getContainer();
        $client = new HiClient('127.0.0.1:2222', ['retry_attempts' => 0]);

        $p = new Parallel();
        $racerCount = 8;
        for ($i = 0; $i < $racerCount; ++$i) {
            $p->add(function () use ($client) {
                $grpcClient = $client->_getGrpcClient();
                $this->assertInstanceOf(GrpcClient::class, $grpcClient);
                $this->assertTrue($grpcClient->isRunning());

                return true;
            });
        }
        $p->wait(true);
        $this->assertTrue(true); // Every racer obtained a running client
    }

    public function testGrpcClientWithBuggyServer()
    {
        $this->getContainer();
        $client = new HiClient('127.0.0.1:2222', ['retry_attempts' => 0]);
        try {
            $client->sayBug();
        } catch (TypeError $e) {
            $this->assertNotNull($e);
        } finally {
            $this->assertGreaterThan(0, $client->sayHello());
            $this->assertGreaterThan(0, $client->sayHello());
            $this->assertGreaterThan(0, $client->sayHello());
        }
    }

    protected function getContainer(bool $delayResolution = false)
    {
        $container = Mockery::mock(Container::class);
        if ($delayResolution) {
            // Yield on every resolution so concurrent first-time callers pile up
            // on the init lock; the very first resolution then fails transiently
            // while they are parked on it.
            $attempts = 0;
            $container->shouldReceive('get')->with(ChannelPool::class)->andReturnUsing(function () use (&$attempts) {
                ++$attempts;
                System::sleep(0.05);
                if ($attempts === 1) {
                    throw new RuntimeException('channel pool temporarily unavailable');
                }
                return new ChannelPool();
            });
        } else {
            $container->shouldReceive('get')->with(ChannelPool::class)->andReturn(new ChannelPool());
        }
        $container->shouldReceive('has')->andReturn(false);
        ApplicationContext::setContainer($container);
        return $container;
    }
}
