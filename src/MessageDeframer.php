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

use Hyperf\Grpc\StatusCode;
use Hyperf\GrpcClient\Exception\GrpcClientException;

/**
 * Reassembles gRPC length-prefixed messages from arbitrarily chunked HTTP/2
 * DATA payloads — the HTTP/2 spec leaves DATA frame boundaries unrelated to
 * message boundaries, so chunks are accumulated and a message is handed out
 * only once its 5-byte prefix (1-byte compressed flag + 4-byte big-endian
 * length) announces completion. Shaped after grpc-java MessageDeframer and the
 * grpc-go parser (report 20261206-5f53 §RQ-2b).
 *
 * The receive-side limit is pre-checked on the prefix: an oversized message
 * fails fast with RESOURCE_EXHAUSTED before any of its body is waited for
 * (spec need20261206-bedf FR-4). The send side stays unlimited.
 *
 * This unit is shared by the receive layer: streaming consumes it through
 * StreamingCall::recv, and unary precheck wires the same deframer in a
 * follow-up ticket.
 */
class MessageDeframer
{
    /**
     * 1-byte compressed flag + 4-byte big-endian message length.
     */
    public const LENGTH_PREFIX_SIZE = 5;

    /**
     * Default receive-side limit, aligned with the gRPC ecosystem (4MB).
     */
    public const DEFAULT_MAX_MESSAGE_LENGTH = 4 * 1024 * 1024;

    private string $buffer = '';

    /**
     * Payload length announced by the pending message's prefix, null while no
     * full prefix has been buffered.
     */
    private ?int $pendingLength = null;

    public function __construct(private int $maxMessageLength = self::DEFAULT_MAX_MESSAGE_LENGTH)
    {
    }

    /**
     * Feed one received chunk (an HTTP/2 DATA payload of any size). Throws a
     * RESOURCE_EXHAUSTED GrpcClientException as soon as the pending message's
     * prefix exceeds the configured limit — before the rest of its body is
     * read or waited for.
     */
    public function push(string $chunk): void
    {
        $this->buffer .= $chunk;
        $this->armPendingLength();
    }

    /**
     * Hand out the next complete length-prefixed message (raw record including
     * its prefix), or null while the buffer holds no full message.
     */
    public function nextMessage(): ?string
    {
        if ($this->pendingLength === null) {
            return null;
        }
        $recordLength = self::LENGTH_PREFIX_SIZE + $this->pendingLength;
        if (strlen($this->buffer) < $recordLength) {
            return null;
        }
        $record = substr($this->buffer, 0, $recordLength);
        $this->buffer = substr($this->buffer, $recordLength);
        $this->pendingLength = null;
        // Re-arm from the leftovers so a trailing oversized prefix already in
        // the buffer fails on the next read, without needing more chunks.
        $this->armPendingLength();

        return $record;
    }

    /**
     * Whether nothing is left half-parsed: only then may a stream end be
     * treated as clean instead of truncated.
     */
    public function isBufferEmpty(): bool
    {
        return $this->buffer === '';
    }

    /**
     * Decide the pending message's length as soon as its prefix is fully
     * buffered; a set compressed flag or an announced length over the limit
     * fails fast right here.
     */
    private function armPendingLength(): void
    {
        if ($this->pendingLength !== null || strlen($this->buffer) < self::LENGTH_PREFIX_SIZE) {
            return;
        }
        $compressedFlag = ord($this->buffer[0]);
        if ($compressedFlag !== 0) {
            // gRPC wire spec: a non-zero compressed-flag without a negotiated
            // message encoding MUST fail as INTERNAL (grpc-go / grpc-java alike).
            throw new GrpcClientException(
                sprintf('Received message with unsupported compressed flag %d', $compressedFlag),
                StatusCode::INTERNAL
            );
        }
        $length = unpack('N', substr($this->buffer, 1, 4))[1];
        if ($length > $this->maxMessageLength) {
            throw new GrpcClientException(
                sprintf(
                    'Received message length %d exceeds the configured max_message_length %d',
                    $length,
                    $this->maxMessageLength
                ),
                StatusCode::RESOURCE_EXHAUSTED
            );
        }
        $this->pendingLength = $length;
    }
}
