<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Service;

use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Provider\ConfigProvider;

class CryptographyService
{
    // used in normal flow - not deferrable

    private const MAGIC = 'P1';
    private const DEFAULT_KEY_ID = 1;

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
    private function getKey()
    {
        $base64Key = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::CRYPT_KEY);
        $key = base64_decode($base64Key, true);

        if (false === $key
            || strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES
        ) {
            throw new \RuntimeException('Invalid key length');
        }

        return $key;
    }
}
