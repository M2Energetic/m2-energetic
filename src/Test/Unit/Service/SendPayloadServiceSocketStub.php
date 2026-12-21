<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Service;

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

    /**
     * @var bool
     */
    public static $shouldFailConnection = false;

    /**
     * @var int
     */
    public static $errorCode = 0;

    /**
     * @var string
     */
    public static $errorMessage = '';

    public static function reset()
    {
        self::$address = null;
        self::$isWriteShutdown = false;
        self::$shouldFailConnection = false;
        self::$errorCode = 0;
        self::$errorMessage = '';
    }
}

function stream_socket_client(
    $address,
    &$errorCode = null,
    &$errorMessage = null
) {
    SendPayloadServiceSocketStub::$address = $address;

    if (SendPayloadServiceSocketStub::$shouldFailConnection) {
        $errorCode = SendPayloadServiceSocketStub::$errorCode;
        $errorMessage = SendPayloadServiceSocketStub::$errorMessage;
        return false;
    }

    return fopen('php://temp', 'r+');
}

function stream_socket_shutdown($socket, $mode)
{
    SendPayloadServiceSocketStub::$isWriteShutdown = true;

    return true;
}
