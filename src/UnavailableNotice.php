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
use Swoole\Http2\Response;

/**
 * Terminal delivery pushed into every in-flight stream when the keepalive
 * probe has declared the connection dead (spec 20261207-e8e3 实现决策 5).
 * Shaped as a trailers-only gRPC UNAVAILABLE response so UnaryCall surfaces
 * it through its normal status path, while StreamingCall turns it into its
 * type-unchanged disconnect exception carrying code 14. It never travels on
 * the socket — it only rides the in-process recv channel.
 */
final class UnavailableNotice extends Response
{
    public function __construct()
    {
        $this->statusCode = 503;
        $this->pipeline = false;
        $this->headers = [
            'grpc-status' => StatusCode::UNAVAILABLE,
            'grpc-message' => 'connection lost and rebuilding',
        ];
    }
}
