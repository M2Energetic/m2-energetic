<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Service;

final class SendPayloadServiceSocketStub
{
    /**
     * @var string|null
     */
    public static $address;

    /**
     * @var bool
     */
    public static $isWriteShutdown = false;

    public static function reset()
    {
        self::$address = null;
        self::$isWriteShutdown = false;
    }
}

function stream_socket_client(
    $address,
    &$errorCode = null,
    &$errorMessage = null
) {
    SendPayloadServiceSocketStub::$address = $address;

    return fopen('php://temp', 'r+');
}

function stream_socket_shutdown($socket, $mode)
{
    SendPayloadServiceSocketStub::$isWriteShutdown = true;

    return true;
}
