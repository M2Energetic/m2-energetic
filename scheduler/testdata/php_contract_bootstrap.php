<?php

declare(strict_types=1);

use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry;

/**
 * @param string $moduleRoot
 *
 * @return void
 */
function registerM2EnergeticContractAutoload($moduleRoot): void
{
    $moduleRoot = rtrim($moduleRoot, DIRECTORY_SEPARATOR);
    $prefix = 'PCODE\\M2Energetic\\';

    /**
     * @param string $class
     *
     * @return void
     */
    spl_autoload_register(static function ($class) use ($moduleRoot, $prefix): void {
        if (strpos($class, $prefix) !== 0) {
            return;
        }

        $relativeClass = substr($class, strlen($prefix));
        $path = $moduleRoot . '/src/' . str_replace('\\', DIRECTORY_SEPARATOR, $relativeClass) . '.php';
        if (is_file($path)) {
            require_once $path;
        }
    });
}

/**
 * @param string $magentoRoot
 *
 * @return string
 */
function findM2EnergeticContractFrameworkRoot($magentoRoot): string
{
    $magentoRoot = rtrim($magentoRoot, DIRECTORY_SEPARATOR);

    foreach (['magento', 'mage-os'] as $packageVendor) {
        $candidate = $magentoRoot . '/vendor/' . $packageVendor . '/framework';
        if (is_file($candidate . '/App/ResourceConnection.php')) {
            return $candidate;
        }
    }

    throw new RuntimeException(
        'Required Magento framework not found in vendor/magento/framework or vendor/mage-os/framework'
    );
}

/**
 * @param string $path
 *
 * @return array
 */
function decodeM2EnergeticContractJsonFile($path): array
{
    $contents = file_get_contents($path);
    if ($contents === false) {
        throw new RuntimeException('Failed to read JSON file: ' . $path);
    }

    $decoded = json_decode($contents, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new RuntimeException('Failed to decode JSON file ' . $path . ': ' . json_last_error_msg());
    }

    return $decoded;
}

/**
 * @param mixed $value
 * @param int $options
 *
 * @return string
 */
function encodeM2EnergeticContractJson($value, int $options = 0): string
{
    $encoded = json_encode($value, $options);
    if ($encoded === false) {
        throw new RuntimeException('Failed to encode JSON: ' . json_last_error_msg());
    }

    return $encoded;
}

/**
 * @return M2EnergeticContractConfigProvider
 */
function createM2EnergeticContractConfigProvider()
{
    require_once __DIR__ . '/php_contract_config_provider.php';

    return new M2EnergeticContractConfigProvider();
}

/**
 * @param Registry $registry
 *
 * @return void
 */
function initializeM2EnergeticContractRegistry($registry): void
{
    $registry->set(RegistryMetadataInterface::IS_COLLECT, true);
}
