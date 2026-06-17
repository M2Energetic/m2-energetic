#!/usr/bin/env php
<?php

declare(strict_types=1);

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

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

    $maxUrlsPerStore = $arguments['max_urls_per_store'];
    if ($maxUrlsPerStore === null) {
        fwrite(STDERR, usage($argv[0]));
        return 2;
    }

    $magentoRoot = findMagentoRoot($argv[0]);

    require $magentoRoot . '/app/bootstrap.php';

    $bootstrap = Bootstrap::create(BP, $_SERVER);
    $objectManager = $bootstrap->getObjectManager();

    /** @var StoreManagerInterface $storeManager */
    $storeManager = $objectManager->get(StoreManagerInterface::class);
    /** @var ResourceConnection $resourceConnection */
    $resourceConnection = $objectManager->get(ResourceConnection::class);

    $targets = generateTargets($storeManager, $resourceConnection, $maxUrlsPerStore);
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
 * @return array{max_urls_per_store: ?int, help: bool}
 */
function parseArguments(array $argv): array
{
    $result = [
        'max_urls_per_store' => null,
        'help' => false,
    ];

    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '-h' || $argument === '--help') {
            $result['help'] = true;
            continue;
        }

        if ($result['max_urls_per_store'] === null) {
            if (!ctype_digit($argument) || (int)$argument <= 0) {
                throw new InvalidArgumentException('max-urls-per-store must be a positive integer.');
            }
            $result['max_urls_per_store'] = (int)$argument;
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
    ResourceConnection $resourceConnection,
    int $maxUrlsPerStore
): array {
    $targets = [];

    foreach ($storeManager->getStores(false) as $store) {
        if (method_exists($store, 'isActive') && !$store->isActive()) {
            continue;
        }

        $baseUrl = rtrim((string)$store->getBaseUrl(UrlInterface::URL_TYPE_WEB), '/');
        if ($baseUrl === '') {
            continue;
        }

        $requestPaths = fetchProductRequestPaths(
            $resourceConnection,
            (int)$store->getId(),
            $maxUrlsPerStore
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
    ResourceConnection $resourceConnection,
    int $storeId,
    int $limit
): array {
    $connection = $resourceConnection->getConnection();
    $select = $connection->select()
        ->distinct(true)
        ->from(
            $resourceConnection->getTableName('url_rewrite'),
            ['request_path']
        )
        ->where('store_id = ?', $storeId)
        ->where('entity_type = ?', 'product')
        ->where('redirect_type = ?', 0)
        ->where('request_path IS NOT NULL')
        ->where('request_path <> ?', '')
        ->order('request_path ASC')
        ->limit($limit);

    return array_values(array_filter(
        array_map('strval', $connection->fetchCol($select)),
        static function (string $requestPath): bool {
            return trim($requestPath) !== '';
        }
    ));
}

function usage(string $script): string
{
    return <<<TXT
Usage:
  php {$script} [max-urls-per-store]

Generates targets file. Requires max-urls-per-store argument.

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
