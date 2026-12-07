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

namespace HyperfTest\GrpcClient\Stub;

use Grpc\BigListReply;
use Grpc\Info;
use Hyperf\GrpcClient\BaseClient;

class BigListClient extends BaseClient
{
    public function fetchBigList()
    {
        return $this->_simpleRequest(
            '/grpc.big/fetchList',
            new Info(),
            [BigListReply::class, 'decode']
        );
    }

    public function echoBigList(BigListReply $argument)
    {
        return $this->_simpleRequest(
            '/grpc.big/echoList',
            $argument,
            [BigListReply::class, 'decode']
        );
    }
}
