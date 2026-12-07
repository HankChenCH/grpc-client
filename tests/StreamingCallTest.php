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

use Hyperf\Grpc\StatusCode;
use Hyperf\GrpcClient\Exception\GrpcClientException;
use Hyperf\GrpcClient\GrpcClient;
use Hyperf\GrpcClient\StreamingCall;
use Mockery;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Swoole\Http2\Response as Http2Response;

/**
 * Streaming receive must follow gRPC message boundaries (5-byte length-prefixed
 * messages), not HTTP/2 DATA frame boundaries: a message split across frames is
 * reassembled before delivery, an oversized one fails fast with
 * RESOURCE_EXHAUSTED, and the receive limit defaults to 4MB while sending stays
 * unlimited. Per spec 20261207-44c7 test decision the frame boundaries are
 * expressed at the client->recv seam (mocked GrpcClient responses), following
 * the BaseClientTest mocking precedent.
 *
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class StreamingCallTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function testMessageSplitAcrossDataFramesIsReassembledByLpmBoundary()
    {
        // >64KB message (the production symptom size) chopped into 16KB DATA
        // frames — HTTP/2 default frame size — must arrive as one whole
        // message, followed by a second whole message and a clean end.
        $first = str_repeat('A', 65536) . str_repeat('B', 4464);
        $second = 'second-message';
        $frames = [
            ...$this->framesOf($this->prefixed($first), 16384),
            ...$this->framesOf($this->prefixed($second), 16384),
            $this->frame('', pipeline: false), // trailers, no DATA payload
        ];
        $call = $this->callOnClientReceiving($frames, 4 * 1024 * 1024);

        [$reply, $status] = $call->recv();
        $this->assertSame($first, $reply, 'the split message must be reassembled whole, not delivered half');
        $this->assertSame(0, $status);

        [$reply, $status] = $call->recv();
        $this->assertSame($second, $reply);
        $this->assertSame(0, $status);

        [$reply, $status, $response] = $call->recv();
        $this->assertNull($reply);
        $this->assertSame(0, $status);
        $this->assertFalse($response->pipeline);
    }

    public function testTwoMessagesCoalescedIntoOneFrameAreDeliveredOnSuccessiveRecvs()
    {
        // grpc-go style servers may coalesce several complete LPM records into
        // a single DATA chunk: the second message is already buffered when the
        // first recv() returns, and the next recv() must deliver it — not
        // crash on a missing completing chunk.
        $first = 'coalesced-first';
        $second = 'coalesced-second';
        $frames = [
            $this->frame($this->prefixed($first) . $this->prefixed($second)),
            $this->frame('', pipeline: false),
        ];
        $call = $this->callOnClientReceiving($frames, 4 * 1024 * 1024);

        [$reply] = $call->recv();
        $this->assertSame($first, $reply);

        [$reply] = $call->recv();
        $this->assertSame($second, $reply);

        [$reply, $status, $response] = $call->recv();
        $this->assertNull($reply);
        $this->assertSame(0, $status);
        $this->assertFalse($response->pipeline);
    }

    public function testOversizedMessageFailsFastWithResourceExhaustedBeforeBodyIsRead()
    {
        // The prefix announces 5MB while only 512 body bytes ever arrive: the
        // limit must trip on the prefix alone — a stalled tail must not turn
        // this into a hang, an empty reply, or a plain disconnect error.
        $announced = 5 * 1024 * 1024;
        $frames = [
            $this->frame($this->prefixOf($announced) . str_repeat('X', 512)),
            false, // server stalls; nothing more is ever sent
        ];
        $call = $this->callOnClientReceiving($frames, 4 * 1024 * 1024);

        try {
            $call->recv(0.5);
            $this->fail('recv() must fail fast with RESOURCE_EXHAUSTED on an oversized prefix');
        } catch (GrpcClientException $exception) {
            $this->assertSame(StatusCode::RESOURCE_EXHAUSTED, $exception->getCode());
            $this->assertStringContainsString((string) $announced, $exception->getMessage());
        }
    }

    public function testCompressedFlagSetWithoutNegotiationFailsAsInternal()
    {
        // gRPC wire spec: a non-zero compressed-flag without a negotiated
        // encoding MUST fail as INTERNAL — the flag byte must not silently
        // become payload bytes (data corruption).
        $payload = str_repeat('D', 128);
        $frames = [
            $this->frame(pack('CN', 1, strlen($payload)) . $payload),
            false, // nothing more follows: the flag alone decides
        ];
        $call = $this->callOnClientReceiving($frames, 4 * 1024 * 1024);

        try {
            $call->recv(0.5);
            $this->fail('a set compressed flag must fail as INTERNAL before deserialization');
        } catch (GrpcClientException $exception) {
            $this->assertSame(StatusCode::INTERNAL, $exception->getCode());
            $this->assertStringContainsString('compressed flag', $exception->getMessage());
        }
    }

    public function testDefaultReceiveLimitIsExactlyFourMegabytes()
    {
        // At the default limit the message is delivered whole...
        $payload = str_repeat('M', 4 * 1024 * 1024);
        $frames = [
            ...$this->framesOf($this->prefixed($payload), 65536),
            $this->frame('', pipeline: false),
        ];
        $call = $this->callOnClientReceiving($frames, 4 * 1024 * 1024);
        [$reply] = $call->recv();
        $this->assertSame($payload, $reply);

        // ...one byte over it fails fast with RESOURCE_EXHAUSTED.
        $over = $this->prefixOf(4 * 1024 * 1024 + 1) . str_repeat('M', 64);
        $call = $this->callOnClientReceiving([$this->frame($over), false], 4 * 1024 * 1024);
        try {
            $call->recv(0.5);
            $this->fail('a message one byte over the 4MB default must be rejected');
        } catch (GrpcClientException $exception) {
            $this->assertSame(StatusCode::RESOURCE_EXHAUSTED, $exception->getCode());
        }
    }

    public function testCustomMaxMessageLengthTakesEffect()
    {
        // A custom limit of 1024 accepts exactly 1024 bytes...
        $payload = str_repeat('C', 1024);
        $frames = [
            ...$this->framesOf($this->prefixed($payload), 300),
            $this->frame('', pipeline: false),
        ];
        $call = $this->callOnClientReceiving($frames, 1024);
        [$reply] = $call->recv();
        $this->assertSame($payload, $reply);

        // ...and rejects 1025 bytes with RESOURCE_EXHAUSTED.
        $over = $this->prefixOf(1025) . str_repeat('C', 64);
        $call = $this->callOnClientReceiving([$this->frame($over), false], 1024);
        try {
            $call->recv(0.5);
            $this->fail('a message above the custom limit must be rejected');
        } catch (GrpcClientException $exception) {
            $this->assertSame(StatusCode::RESOURCE_EXHAUSTED, $exception->getCode());
        }
    }

    public function testZeroLengthMessageIsDeliveredAsEmptyPayload()
    {
        // A 0-length LPM record is a complete (empty) message, not a stream end.
        $frames = [
            $this->frame($this->prefixOf(0)),
            $this->frame('', pipeline: false),
        ];
        $call = $this->callOnClientReceiving($frames, 4 * 1024 * 1024);

        [$reply, $status] = $call->recv();
        $this->assertSame('', $reply);
        $this->assertSame(0, $status);

        [$reply, , $response] = $call->recv();
        $this->assertNull($reply);
        $this->assertFalse($response->pipeline);
    }

    public function testLengthPrefixSplitAcrossFramesIsMerged()
    {
        // The 5-byte prefix itself may straddle DATA frames: the framer must
        // keep waiting until the prefix is whole before judging the length.
        $payload = 'prefix-split-payload';
        $record = $this->prefixed($payload);
        $frames = [
            $this->frame(substr($record, 0, 3)),
            $this->frame(substr($record, 3)),
            $this->frame('', pipeline: false),
        ];
        $call = $this->callOnClientReceiving($frames, 4 * 1024 * 1024);

        [$reply, $status] = $call->recv();
        $this->assertSame($payload, $reply);
        $this->assertSame(0, $status);
    }

    public function testTerminalFrameCarryingCompleteMessageDeliversItThenDisconnects()
    {
        // A server writing the last DATA frame with END_STREAM yields one
        // terminal chunk whose data holds a full record: that message is
        // delivered, and the following recv() surfaces the existing
        // disconnect error (pinned mixed-path semantics).
        $payload = 'terminal-carried';
        $frames = [$this->frame($this->prefixed($payload), pipeline: false)];
        $call = $this->callOnClientReceiving($frames, 4 * 1024 * 1024);

        [$reply, $status] = $call->recv();
        $this->assertSame($payload, $reply);
        $this->assertSame(0, $status);

        try {
            $call->recv();
            $this->fail('recv() after the stream ended must raise the existing disconnect error');
        } catch (GrpcClientException $exception) {
            // spec 20261207-e8e3 实现决策 5 (ticket 20261207-db2b): the
            // streaming disconnect exception keeps its type, its code moves
            // INTERNAL → UNAVAILABLE — the round's single behavior change.
            $this->assertSame(StatusCode::UNAVAILABLE, $exception->getCode());
        }
    }

    public function testSendSideIsNotLimitedByMaxMessageLength()
    {
        // Sending keeps no size cap (spec: 上限默认 4MB 收、发送不限): a push
        // far above the receive limit must hand the whole serialized message
        // to the client untouched.
        $payload = str_repeat('S', 8192);
        $written = null;
        $client = Mockery::mock(GrpcClient::class);
        $client->shouldReceive('getMaxMessageLength')->andReturn(1024);
        $client->shouldReceive('openStream')->once()->andReturn(7);
        $client->shouldReceive('write')->once()->with(7, Mockery::capture($written), false)->andReturnTrue();

        $call = (new StreamingCall())
            ->setClient($client)
            ->setMethod('/routeguide.RouteGuide/RecordRoute')
            ->setMetadata([]);
        $call->push($payload);

        $this->assertSame($payload, substr((string) $written, 5), 'the full payload must be sent, not trimmed');
        $this->assertSame($this->prefixOf(8192), substr((string) $written, 0, 5), 'the send prefix carries the full length');
    }

    private function prefixed(string $payload): string
    {
        return $this->prefixOf(strlen($payload)) . $payload;
    }

    /**
     * gRPC length-prefix header: 1-byte compressed flag + 4-byte big-endian
     * message length (the gRPC wire format, not library logic).
     */
    private function prefixOf(int $length): string
    {
        return pack('CN', 0, $length);
    }

    private function framesOf(string $bytes, int $frameSize): array
    {
        $frames = [];
        foreach (str_split($bytes, $frameSize) as $chunk) {
            $frames[] = $this->frame($chunk);
        }

        return $frames;
    }

    private function frame(string $data, bool $pipeline = true): Http2Response
    {
        $response = new Http2Response();
        $response->streamId = 1;
        $response->statusCode = 200;
        $response->pipeline = $pipeline;
        $response->data = $data;

        return $response;
    }

    private function callOnClientReceiving(array $frames, int $maxMessageLength): StreamingCall
    {
        $client = Mockery::mock(GrpcClient::class);
        $client->shouldReceive('getMaxMessageLength')->andReturn($maxMessageLength);
        $client->shouldReceive('recv')->with(1, Mockery::any())->andReturn(...$frames);
        $client->shouldReceive('isStreamExist')->with(1)->andReturn(true);

        $call = new StreamingCall();
        $call->setClient($client)
            ->setMethod('/routeguide.RouteGuide/ListFeatures')
            ->setStreamId(1)
            ->setDeserialize(static fn (string $payload) => $payload);

        return $call;
    }
}
