<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Service;

require_once __DIR__ . '/SendPayloadServiceSocketStub.php';

use Energetic\M2Energetic\Api\ConfigMetadataInterface;
use Energetic\M2Energetic\Api\MessageTypeMetadataInterface;
use Energetic\M2Energetic\Provider\ConfigProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class SendPayloadServiceTest extends TestCase
{
    public function testExecuteSendsTriggerPayloadViaUdp()
    {
        SendPayloadServiceSocketStub::reset();

        $cryptographyService = $this->createCryptographyServiceMock(
            'trigger-payload'
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())
            ->method('error');

        $subject = new SendPayloadService(
            $this->createConfigProviderMock(
                ConfigMetadataInterface::TRIGGER_PORT,
                9456
            ),
            $cryptographyService,
            $logger
        );

        $subject->execute([
            MessageTypeMetadataInterface::FIELD_NAME => MessageTypeMetadataInterface::TRIGGER,
        ]);

        $this->assertSame(
            'udp://127.0.0.1:9456',
            SendPayloadServiceSocketStub::$address
        );
        $this->assertSame(
            false,
            SendPayloadServiceSocketStub::$isWriteShutdown
        );
    }

    public function testExecuteSendsNonTriggerPayloadViaTcp()
    {
        SendPayloadServiceSocketStub::reset();

        $cryptographyService = $this->createCryptographyServiceMock(
            'tcp-payload'
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())
            ->method('error');

        $subject = new SendPayloadService(
            $this->createConfigProviderMock(
                ConfigMetadataInterface::TCP_PORT,
                9456
            ),
            $cryptographyService,
            $logger
        );

        $subject->execute([
            MessageTypeMetadataInterface::FIELD_NAME => MessageTypeMetadataInterface::AUTO_PRODUCTS_PROVIDER,
        ]);

        $this->assertSame(
            'tcp://127.0.0.1:9456',
            SendPayloadServiceSocketStub::$address
        );
        $this->assertSame(
            true,
            SendPayloadServiceSocketStub::$isWriteShutdown
        );
    }

    public function testExecuteThrowsCouldNotConnectToSchedulerWhenTcpConnectionFails()
    {
        SendPayloadServiceSocketStub::reset();
        SendPayloadServiceSocketStub::$shouldFailConnection = true;
        SendPayloadServiceSocketStub::$errorCode = 111;
        SendPayloadServiceSocketStub::$errorMessage = 'Connection refused';
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())
            ->method('error');

        $subject = new SendPayloadService(
            $this->createConfigProviderMock(
                ConfigMetadataInterface::TCP_PORT,
                9456
            ),
            $this->createCryptographyServiceMock('tcp-payload'),
            $logger
        );

        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        $this->expectExceptionMessage('Could not connect to scheduler');

        $subject->execute([
            MessageTypeMetadataInterface::FIELD_NAME => MessageTypeMetadataInterface::AUTO_PRODUCTS_PROVIDER,
        ]);
    }

    private function createConfigProviderMock(
        $expectedPortConfigKey,
        $port
    )
    {
        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->expects($this->exactly(2))
            ->method('getConfig')
            ->willReturnMap([
                [
                    ConfigMetadataInterface::TRIGGER_HOST,
                    '127.0.0.1',
                ],
                [
                    $expectedPortConfigKey,
                    $port,
                ],
            ]);

        return $configProvider;
    }

    private function createCryptographyServiceMock(
        $encryptedPayload
    )
    {
        $cryptographyService = $this->createMock(CryptographyService::class);
        $cryptographyService->expects($this->once())
            ->method('encryptText')
            ->willReturn($encryptedPayload);

        return $cryptographyService;
    }

}
