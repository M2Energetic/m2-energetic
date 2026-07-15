<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Service;

use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2Energetic\Service\CryptographyService;
use Psr\Log\LoggerInterface;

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
        $address = sprintf(
            'udp://%s:%d',
            $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::TRIGGER_HOST),
            $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::TRIGGER_PORT)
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
        } catch (\RuntimeException $exception) {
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
                fwrite($socket, $encryptedPayload);
                // phpcs:enable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative

                if ($getResultCallback) {
                    // TODO: implement getResultCallback
                    // read response from socket

                }

            } finally {
                // phpcs:disable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative
                fclose($socket);
                // phpcs:enable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative
            }
        } else {
            $this->logger->error("Failed to create socket: $errstr ($errno)");
        }
    }
}
