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

namespace Hyperf\GrpcClient;

use Hyperf\Grpc\Parser;
use Hyperf\Grpc\StatusCode;
use Hyperf\GrpcClient\Exception\GrpcClientException;
use RuntimeException;
use Swoole\Http2\Response as Http2Response;

class StreamingCall
{
    /**
     * @var GrpcClient
     */
    protected $client;

    /**
     * @var string
     */
    protected $method = '';

    /**
     * @var mixed
     */
    protected $deserialize;

    /**
     * @var int
     */
    protected $streamId = 0;

    /**
     * @var array
     */
    protected $metadata;

    /**
     * Reassembles length-prefixed messages from DATA chunks; created lazily
     * so the client's configured receive limit is read on first recv.
     */
    private ?MessageDeframer $deframer = null;

    public function setClient(GrpcClient $client): self
    {
        $this->client = $client;
        return $this;
    }

    public function setMethod(string $method): self
    {
        $this->method = $method;
        return $this;
    }

    public function setDeserialize($deserialize): self
    {
        $this->deserialize = $deserialize;
        return $this;
    }

    public function getStreamId(): int
    {
        return $this->streamId;
    }

    public function setStreamId(int $streamId): self
    {
        $this->streamId = $streamId;
        return $this;
    }

    public function setMetadata(array $metadata): self
    {
        $this->metadata = $metadata;
        return $this;
    }

    public function send($message = null): void
    {
        if ($this->getStreamId() <= 0) {
            $streamId = $this->client->openStream(
                $this->method,
                Parser::serializeMessage($message),
                '',
                true,
                $this->metadata
            );
            if ($streamId <= 0) {
                throw $this->newException();
            }
            $this->setStreamId($streamId);
            return;
        }
        throw new RuntimeException('You can only send a streaming call once unless retrying after the connection is closed.');
    }

    public function push($message): void
    {
        if (! $this->getStreamId()) {
            $this->setStreamId($this->client->openStream(
                $this->method,
                null,
                '',
                true,
                $this->metadata
            ));
        }
        $success = $this->client->write($this->getStreamId(), Parser::serializeMessage($message), false);
        if (! $success) {
            throw $this->newException();
        }
    }

    public function recv(float $timeout = -1.0)
    {
        $chunk = null;
        while (true) {
            // Deliver buffered messages first, and only once fully reassembled:
            // DATA frame boundaries carry no relation to message boundaries.
            $message = $this->deframer()->nextMessage();
            if ($message !== null) {
                // The chunk that completed the message carries its headers and
                // status; its data becomes the whole length-prefixed record.
                // A message buffered whole by an earlier chunk (servers may
                // coalesce records into one frame) has no completing chunk in
                // this call, so a synthesized empty response carries it.
                $chunk ??= new Http2Response();
                $chunk->data = $message;
                return Parser::parseResponse($chunk, $this->deserialize);
            }

            if ($this->getStreamId() <= 0) {
                $recv = false;
            } else {
                $recv = $this->client->recv($this->getStreamId(), $timeout);
                if (! $this->client->isStreamExist($this->getStreamId())) {
                    // stream lost, we need re-push
                    $this->streamId = 0;
                }
            }
            // disconnected, timed out, or terminated by a liveness-death
            // teardown (the UNAVAILABLE notice)
            if ($recv === false || $recv instanceof UnavailableNotice) {
                throw $this->newException();
            }
            $chunk = $recv;
            $this->deframer()->push($recv->data ?? '');
            // server ended the stream
            if ($recv->pipeline === false) {
                $this->streamId = 0;
                if ($this->deframer()->isBufferEmpty()) {
                    return [null, 0, $recv];
                }
                // A non-empty tail loops back: messages it completes are
                // delivered, a half-parsed tail can only fail on the next pop.
            }
        }
    }

    public function end(): void
    {
        if (! $this->getStreamId()) {
            throw $this->newException();
        }
        // we cannot reset the streamId here, otherwise the client streaming will break.
        $success = $this->client->write($this->getStreamId(), null, true);
        if (! $success) {
            throw $this->newException();
        }
    }

    private function newException(): GrpcClientException
    {
        // spec 20261207-e8e3 实现决策 5: the disconnect exception keeps its
        // type; the code moves INTERNAL → UNAVAILABLE so the death/rebuild
        // paths carry the standard retryable signal (the round's single
        // behavior change).
        return new GrpcClientException('the remote server may have been disconnected or timed out', StatusCode::UNAVAILABLE);
    }

    private function deframer(): MessageDeframer
    {
        return $this->deframer ??= new MessageDeframer($this->client->getMaxMessageLength());
    }
}
