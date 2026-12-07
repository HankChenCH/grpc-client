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

use Grpc\BigListReply;
use Hyperf\Context\ApplicationContext;
use Hyperf\Coroutine\Channel\Pool as ChannelPool;
use Hyperf\Coroutine\Coroutine;
use Hyperf\Di\Container;
use Hyperf\Grpc\Parser;
use HyperfTest\GrpcClient\Stub\BigListClient;
use Mockery;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine\Http\Server;
use Throwable;

/**
 * Large-message unary round trips (spec 20261207-44c7 FR-4 scenarios 3 & 5):
 * both directions carry >100 repeated entries totaling >64KB, i.e. payloads
 * that cross the pre-swoole#5005 default flow-control window of 65535 bytes.
 *
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class UnaryLargeMessageTest extends TestCase
{
    public static $server;

    /**
     * What the echoList handler received, recorded by the server coroutine:
     * framing integrity of the LPM body, decoded entry count, and whether the
     * entries equal the fixture literally.
     */
    public static $receivedEchoList = [];

    private const ITEM_COUNT = 150;

    private const ITEM_BODY_SIZE = 600;

    private const ITEM_PREFIX = 'item';

    public static function setUpBeforeClass(): void
    {
        // Dummy server pretending as gRPC (same seam as BaseClientTest).
        Coroutine::create(function () {
            self::$server = new Server('127.0.0.1', 2225, false);
            self::$server->handle('/grpc.big/fetchList', function ($request, $response) {
                $response->end(Parser::serializeMessage(self::buildBigListReply()));
            });
            self::$server->handle('/grpc.big/echoList', function ($request, $response) {
                // Validate the received request body (5-byte LPM framing +
                // repeated field count) and echo the decoded entries back.
                $body = (string) $request->rawContent();
                $framingOk = strlen($body) >= 5
                    && strlen($body) - 5 === unpack('N', substr($body, 1, 4))[1];
                $decoded = null;
                if ($framingOk) {
                    try {
                        $decoded = new BigListReply();
                        $decoded->mergeFromString(substr($body, 5));
                    } catch (Throwable) {
                        $decoded = null;
                    }
                }
                $items = $decoded !== null ? iterator_to_array($decoded->getItems()) : [];
                self::$receivedEchoList = [
                    'framing_ok' => $framingOk,
                    'item_count' => count($items),
                    'items_match' => $items === self::buildExpectedItems(),
                ];
                $response->end(Parser::serializeMessage($decoded ?? new BigListReply()));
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

    public function testUnaryCallWithOverOneHundredRepeatedFieldResponseIsFullyDeserialized()
    {
        // Scenario precondition: the fixture really exceeds the 65535-byte
        // window that blanked responses before swoole#5005.
        $this->assertGreaterThan(100, self::ITEM_COUNT);
        $this->assertGreaterThan(65536, strlen(self::buildBigListReply()->serializeToString()));

        $this->getContainer();
        $client = new BigListClient('127.0.0.1:2225', ['retry_attempts' => 0]);

        [$reply, $status] = $client->fetchBigList()->wait();

        $this->assertSame(0, $status->code, sprintf('Expected OK status, got %s: %s', $status->code, $status->details));
        $this->assertInstanceOf(BigListReply::class, $reply);
        $items = $reply->getItems();
        $expectedItems = self::buildExpectedItems();
        $this->assertCount(self::ITEM_COUNT, $items, 'Repeated field entries must survive the response path completely');
        foreach ($items as $i => $item) {
            $this->assertSame($expectedItems[$i], $item, sprintf('Repeated entry #%d arrived incomplete or corrupted', $i));
        }
    }

    public function testClientSendingOverOneHundredRepeatedFieldsRequestReachesServerFully()
    {
        // Scenario precondition: the fixture really exceeds the 65535-byte
        // window (>100 entries and >64KB), per spec FR-4 scenario 5.
        $this->assertGreaterThan(100, self::ITEM_COUNT);
        $this->assertGreaterThan(65536, strlen(self::buildBigListReply()->serializeToString()));

        $this->getContainer();
        $client = new BigListClient('127.0.0.1:2225', ['retry_attempts' => 0]);
        $request = self::buildBigListReply();

        [$reply, $status] = $client->echoBigList($request)->wait();

        // The handler replies only after validating the body, so an OK status
        // with matching echo proves the request arrived complete.
        $this->assertSame(0, $status->code, sprintf('Expected OK status, got %s: %s', $status->code, $status->details));
        $this->assertSame(
            ['framing_ok' => true, 'item_count' => self::ITEM_COUNT, 'items_match' => true],
            self::$receivedEchoList,
            'Server-side receipt of the large request body was incomplete'
        );
        $this->assertInstanceOf(BigListReply::class, $reply);
        $items = $reply->getItems();
        $expectedItems = self::buildExpectedItems();
        $this->assertCount(self::ITEM_COUNT, $items, 'Echoed response must be non-blank and complete');
        foreach ($items as $i => $item) {
            $this->assertSame($expectedItems[$i], $item, sprintf('Echoed entry #%d does not match the request', $i));
        }
    }

    private static function buildBigListReply(): BigListReply
    {
        $reply = new BigListReply();
        $reply->setItems(self::buildExpectedItems());
        return $reply;
    }

    private static function buildExpectedItems(): array
    {
        $items = [];
        for ($i = 0; $i < self::ITEM_COUNT; ++$i) {
            $items[] = sprintf('%s-%03d:%s', self::ITEM_PREFIX, $i, str_repeat('x', self::ITEM_BODY_SIZE));
        }
        return $items;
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
