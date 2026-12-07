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
# source: grpc_big.proto

namespace GPBMetadata;

use Google\Protobuf\Internal\DescriptorPool;

class GrpcBig
{
    public static $is_initialized = false;

    public static function initOnce()
    {
        $pool = DescriptorPool::getGeneratedPool();

        if (static::$is_initialized == true) {
            return;
        }
        $pool->internalAddGeneratedFile(hex2bin(
            '0A3D0A0E677270635F6269672E70726F746F120467727063221D0A0C4269'
            . '674C6973745265706C79120D0A056974656D73180120032809620670726F'
            . '746F33'
        ));

        static::$is_initialized = true;
    }
}
