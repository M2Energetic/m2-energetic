#!/usr/bin/env php
<?php

declare(strict_types=1);

use Magento\Framework\App\Bootstrap;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use PCODE\M2Energetic\Api\CollectMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry as EnergeticRegistry;
use PCODE\M2Energetic\Provider\SuitableProductsProvider;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from CLI.\n");
    exit(1);
}

try {
    exit(main($argv));
} catch (Throwable $exception) {
    fwrite(STDERR, 'ERROR: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}

/**
 * @param string[] $argv
 * @return int
 */
function main(array $argv): int
{
    $arguments = parseArguments($argv);

    if ($arguments['help']) {
        echo usage($argv[0]);
        return 0;
    }

    $maxUrlsPerProductType = $arguments['max_urls_per_product_type'];
    if ($maxUrlsPerProductType === null) {
        fwrite(STDERR, usage($argv[0]));
        return 2;
    }

    $fullActionName = $arguments['full_action_name'];
    if (!in_array($fullActionName, CollectMetadataInterface::SUPPORTED_FULL_ACTION_NAMES, true)) {
        fwrite(STDERR, 'Unsupported full action name: ' . $fullActionName . PHP_EOL);
        return 2;
    }

    $magentoRoot = findMagentoRoot($argv[0]);

    require $magentoRoot . '/app/bootstrap.php';

    $bootstrap = Bootstrap::create(BP, $_SERVER);
    $objectManager = $bootstrap->getObjectManager();

    /** @var StoreManagerInterface $storeManager */
    $storeManager = $objectManager->get(StoreManagerInterface::class);

    // SuitableProductsProvider asserts it runs in "collect" mode - flip the registry flag
    // before resolving the provider so the assertion (when assertions are enabled) passes.
    /** @var EnergeticRegistry $energeticRegistry */
    $energeticRegistry = $objectManager->get(EnergeticRegistry::class);
    $energeticRegistry->set(RegistryMetadataInterface::IS_COLLECT, true);
    $energeticRegistry->set(
        RegistryMetadataInterface::COLLECT_FULL_ACTION_NAME,
        $fullActionName
    );

    /** @var SuitableProductsProvider $suitableProductsProvider */
    $suitableProductsProvider = $objectManager->get(SuitableProductsProvider::class);

    $targets = generateTargets(
        $storeManager,
        $suitableProductsProvider,
        $maxUrlsPerProductType,
        $arguments['seed']
    );
    if (count($targets) === 0) {
        throw new RuntimeException('No product URLs found.');
    }

    $targetsDir = $magentoRoot . '/var/energetic/benchmark';
    if (!is_dir($targetsDir) && !mkdir($targetsDir, 0755, true)) {
        throw new RuntimeException('Failed to create directory: ' . $targetsDir);
    }
    $targetsFile = $targetsDir . '/targets.txt';
    if (false === file_put_contents($targetsFile, implode(PHP_EOL, $targets) . PHP_EOL)) {
        throw new RuntimeException('Failed to write targets file: ' . $targetsFile);
    }

    echo sprintf("Wrote %d targets to %s\n", count($targets), $targetsFile);

    return 0;
}

/**
 * @param string[] $argv
 * @return array{max_urls_per_product_type: ?int, full_action_name: string, seed: ?int, help: bool}
 */
function parseArguments(array $argv): array
{
    $result = [
        'max_urls_per_product_type' => null,
        'full_action_name' => CollectMetadataInterface::FULL_ACTION_NAME_CATALOG_PRODUCT_VIEW,
        'seed' => null,
        'help' => false,
    ];

    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '-h' || $argument === '--help') {
            $result['help'] = true;
            continue;
        }

        if (preg_match('/^--full-action-name=(.+)$/', $argument, $matches)) {
            $result['full_action_name'] = $matches[1];
            continue;
        }

        if (preg_match('/^--seed=(.+)$/', $argument, $matches)) {
            $seedValue = $matches[1];
            if (!preg_match('/^-?\d+$/', $seedValue)) {
                throw new InvalidArgumentException('--seed must be an integer.');
            }
            $result['seed'] = (int) $seedValue;
            continue;
        }

        if ($result['max_urls_per_product_type'] === null) {
            if (!ctype_digit($argument) || (int) $argument <= 0) {
                throw new InvalidArgumentException('max-urls-per-product-type must be a positive integer.');
            }
            $result['max_urls_per_product_type'] = (int) $argument;
            continue;
        }

        throw new InvalidArgumentException('Unknown argument: ' . $argument);
    }

    return $result;
}

/**
 * @return string[]
 */
function generateTargets(
    StoreManagerInterface $storeManager,
    SuitableProductsProvider $suitableProductsProvider,
    int $maxUrlsPerProductType,
    ?int $seed
): array {
    $targets = [];

    foreach ($storeManager->getStores(false) as $store) {
        if (method_exists($store, 'isActive') && !$store->isActive()) {
            continue;
        }

        $baseUrl = rtrim((string) $store->getBaseUrl(UrlInterface::URL_TYPE_WEB), '/');
        if ($baseUrl === '') {
            continue;
        }

        $requestPaths = fetchProductRequestPaths(
            $suitableProductsProvider,
            (int) $store->getId(),
            $maxUrlsPerProductType,
            $seed
        );
        foreach ($requestPaths as $requestNum => $requestPath) {
            $targets[] = 'GET '
                . $baseUrl . '/' . ltrim($requestPath, '/')
                . '?vegeta_bypass=' . $requestNum;
        }
    }

    return $targets;
}

/**
 * @return string[]
 */
function fetchProductRequestPaths(
    SuitableProductsProvider $suitableProductsProvider,
    int $storeId,
    int $limit,
    ?int $seed
): array {
    $requestPaths = [];

    foreach (CollectMetadataInterface::SUPPORTED_PRODUCT_TYPES as $productType) {
        $rows = $suitableProductsProvider->provide(
            $storeId,
            $productType,
            $limit,
            false,
            false,
            $seed
        );
        if (!$rows) {
            continue;
        }

        foreach ($rows as $row) {
            $requestPath = isset($row['request_path']) ? (string) $row['request_path'] : '';
            if (trim($requestPath) === '') {
                continue;
            }
            $requestPaths[] = $requestPath;
        }
    }

    return array_values(array_unique($requestPaths));
}

function usage(string $script): string
{
    $defaultFullActionName = CollectMetadataInterface::FULL_ACTION_NAME_CATALOG_PRODUCT_VIEW;

    return <<<TXT
Usage:
  php {$script} [max-urls-per-product-type] [--full-action-name=<name>] [--seed=<int>]

Arguments:
  max-urls-per-product-type   Positive integer, maximum number of product URLs collected
                              per product type per store.

Options:
  --full-action-name=<name>   Full action name. Default: {$defaultFullActionName}
  --seed=<int>                Optional integer seed for reproducible pseudo-random ordering
                              of selected product URLs.
  -h, --help                  Show this help message.

Generates targets file for vegeta benchmark.

TXT;
}

function findMagentoRoot(string $scriptPath): string
{
    $candidates = [
        getenv('MAGE_ROOT') ?: null,
        getcwd() ?: null,
        __DIR__,
        normalizePath(dirname($scriptPath)),
    ];

    foreach ($candidates as $candidate) {
        if ($candidate === null || $candidate === '') {
            continue;
        }

        $root = searchUpForMagentoRoot($candidate);
        if ($root !== null) {
            return $root;
        }
    }

    throw new RuntimeException('Could not locate Magento root. Run from Magento root or set MAGE_ROOT.');
}

function normalizePath(string $path): string
{
    if ($path === '.') {
        return getcwd() ?: $path;
    }

    if ($path !== '' && $path[0] !== '/') {
        return (getcwd() ?: '.') . '/' . $path;
    }

    return $path;
}

function searchUpForMagentoRoot(string $start): ?string
{
    $directory = realpath($start) ?: $start;

    while ($directory !== dirname($directory)) {
        if (is_file($directory . '/app/bootstrap.php')) {
            return $directory;
        }
        $directory = dirname($directory);
    }

    return is_file($directory . '/app/bootstrap.php') ? $directory : null;
}
