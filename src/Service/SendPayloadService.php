<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Service;

use Magento\Framework\Exception\LocalizedException;
use Energetic\M2Energetic\Api\ConfigMetadataInterface;
use Energetic\M2Energetic\Api\MessageTypeMetadataInterface;
use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2Energetic\Service\CryptographyService;
use Psr\Log\LoggerInterface;
use RuntimeException;

class SendPayloadService
{
    // used in normal flow - not deferrable

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var CryptographyService
     */
    private $cryptographyService;

    /**
     * @var LoggerInterface
     */
    private $logger;

    public function __construct(
        ConfigProvider $energeticConfigProvider,
        CryptographyService $cryptographyService,
        LoggerInterface $logger
    ) {
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->cryptographyService = $cryptographyService;
        $this->logger = $logger;
    }

    /**
     * @param array $payload
     * @param callable|null $getResultCallback
     *
     * @return void
     */
    public function execute(
        $payload,
        $getResultCallback = null
    ) {
        $isTrigger = $this->isTrigger($payload);
        $protocol = $isTrigger ? 'udp' : 'tcp';
        $port = $isTrigger
            ? $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::TRIGGER_PORT)
            : $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::TCP_PORT);
        $address = sprintf(
            '%s://%s:%d',
            $protocol,
            $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::TRIGGER_HOST),
            $port
        );

        /** @var string $payloadJson */
        $payloadJson = json_encode($payload);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->error(
                sprintf('Failed to encode payload json: %s', json_last_error_msg())
            );
            return;
        }

        try {
            $encryptedPayload = $this->cryptographyService->encryptText($payloadJson);
        } catch (RuntimeException $exception) {
            $this->logger->error(
                sprintf('Failed to encrypt payload: %s', $exception->getMessage())
            );
            return;
        }

        // phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged
        // phpcs:disable Magento2.Exceptions.TryProcessSystemResources.MissingTryCatch
        // phpcs:disable Generic.PHP.NoSilencedErrors.Discouraged
        $socket = @stream_socket_client($address, $errno, $errstr);
        // phpcs:enable Generic.PHP.NoSilencedErrors.Discouraged
        // phpcs:enable Magento2.Exceptions.TryProcessSystemResources.MissingTryCatch
        // phpcs:enable Magento2.Functions.DiscouragedFunction.Discouraged
        if ($socket) {
            try {
                // phpcs:disable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative
                $written = fwrite($socket, $encryptedPayload);
                // phpcs:enable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative

                if (false === $written) {
                    $this->logger->error('Failed to write data to socket');
                    return;
                }

                if (strlen($encryptedPayload) !== $written) {
                    $this->logger->error('Failed to write all data to socket');
                    return;
                }

                if (!$isTrigger) {
                    // phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged
                    $isWriteShutdown = stream_socket_shutdown($socket, STREAM_SHUT_WR);
                    // phpcs:enable Magento2.Functions.DiscouragedFunction.Discouraged
                    if (!$isWriteShutdown) {
                        $this->logger->error('Failed to close socket write stream');
                        return;
                    }
                }

                if ($getResultCallback) {
                    if (!stream_set_timeout($socket, $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::TCP_WAIT_TIME))) {
                        if (!$isTrigger) {
                            throw new LocalizedException(__("Failed to set timeout on socket"));
                        }
                        $this->logger->error("Failed to set timeout on socket");
                        return;
                    }

                    $resultJson = stream_get_contents($socket, 65535);
                    if (false === $resultJson || '' === $resultJson) {
                        $this->logger->error('Failed to read response from socket');
                        return;
                    }

                    $result = json_decode($resultJson, true);
                    if (json_last_error() !== JSON_ERROR_NONE) {
                        $this->logger->error(
                            sprintf('Failed to decode response json: %s', json_last_error_msg())
                        );
                        return;
                    }

                    $getResultCallback($result);
                }

            } finally {
                // phpcs:disable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative
                if (!fclose($socket)) {
                    if (!$isTrigger) {
                        throw new LocalizedException(__("Failed to close socket"));
                    }
                    $this->logger->error("Failed to close socket");
                }
                // phpcs:enable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative
            }
        } else {
            if (!$isTrigger) {
                throw new LocalizedException(__('Could not connect to scheduler'));
            }
            $this->logger->error("Failed to create socket: $errstr ($errno)");
        }
    }

    /**
     * @param array $payload
     *
     * @return bool
     */
    private function isTrigger($payload)
    {
        return isset($payload[MessageTypeMetadataInterface::FIELD_NAME])
            && $payload[MessageTypeMetadataInterface::FIELD_NAME] === MessageTypeMetadataInterface::TRIGGER;
    }
}
