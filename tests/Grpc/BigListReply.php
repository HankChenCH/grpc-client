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

namespace Grpc;

use Google\Protobuf\Internal\GPBUtil;
use Google\Protobuf\Internal\Message;
use GPBMetadata\GrpcBig;

/**
 * Test fixture generated from protobuf message <code>grpc.BigListReply</code>.
 * Only exists so the large-message tests can exercise repeated fields
 * (>100 entries, >64KB payloads); no other existing stub carries a
 * repeated field.
 */
class BigListReply extends Message
{
    /**
     * Generated from protobuf field <code>repeated string items = 1;</code>.
     */
    private $items;

    /**
     * Constructor.
     *
     * @param array $data {
     *                    Optional. Data for populating the Message object.
     *
     * @var array<string> $items
     *                    }
     */
    public function __construct($data = null)
    {
        GrpcBig::initOnce();
        parent::__construct($data);
    }

    /**
     * Generated from protobuf field <code>repeated string items = 1;</code>.
     * @return \Google\Protobuf\Internal\RepeatedField
     */
    public function getItems()
    {
        return $this->items;
    }

    /**
     * Generated from protobuf field <code>repeated string items = 1;</code>.
     * @param array<string>|\Google\Protobuf\Internal\RepeatedField $var
     * @return $this
     */
    public function setItems($var)
    {
        $arr = GPBUtil::checkRepeatedField($var, \Google\Protobuf\Internal\GPBType::STRING);
        $this->items = $arr;

        return $this;
    }
}
