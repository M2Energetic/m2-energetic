<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Service;

use Energetic\M2Energetic\Api\ConfigMetadataInterface;
use Energetic\M2Energetic\Provider\ConfigProvider;

class CryptographyService
{
    // used in normal flow - not deferrable

    private const MAGIC = 'P1';
    private const DEFAULT_KEY_ID = 1;
    private const DERIVED_KEY_ALGORITHM = 'sha256';

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    public function __construct(
        ConfigProvider $energeticConfigProvider
    ) {
        $this->energeticConfigProvider = $energeticConfigProvider;
    }

    /**
     * @param string $plaintext
     * @param int $keyId
     *
     * @return string
     */
    public function encryptText($plaintext, $keyId = self::DEFAULT_KEY_ID)
    {
        $key = $this->getKey();
        $header = self::MAGIC . chr($keyId);

        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $plaintext,
            $header,
            $nonce,
            $key
        );

        return $header . $nonce . $ciphertext;
    }

    /**
     * @return string
     */
    public function getKey()
    {
        $cryptKey = (string) $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::CRYPT_KEY);

        return hash(
            self::DERIVED_KEY_ALGORITHM,
            $cryptKey,
            true
        );
    }
}
