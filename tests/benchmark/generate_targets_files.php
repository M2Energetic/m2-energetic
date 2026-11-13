#!/usr/bin/env php
<?php

declare(strict_types=1);

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State as AppState;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PCODE\M2Energetic\Api\CollectMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Api\UrlRequesterMetadataInterface;
use PCODE\M2Energetic\Model\Registry as EnergeticRegistry;
use PCODE\M2EnergeticCollector\Provider\AutoProductsProvider;
use PCODE\M2EnergeticCollector\Provider\CustomerCookieProvider;
use PCODE\M2EnergeticCollector\Provider\ProductLinkProductIdsProvider;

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
    $magentoRoot = findMagentoRoot($argv[0]);

    require $magentoRoot . '/app/bootstrap.php';

    $arguments = parseArguments($argv);

    if ($arguments['help']) {
        echo usage($argv[0]);
        return 0;
    }

    $maxUrls = $arguments['max_urls'];
    if ($maxUrls === null) {
        fwrite(STDERR, usage($argv[0]));
        return 2;
    }

    $fullActionName = $arguments['full_action_name'];
    if (!in_array($fullActionName, CollectMetadataInterface::SUPPORTED_FULL_ACTION_NAMES, true)) {
        fwrite(STDERR, 'Unsupported full action name: ' . $fullActionName . PHP_EOL);
        return 2;
    }

    $bootstrap = Bootstrap::create(BP, $_SERVER);
    $objectManager = $bootstrap->getObjectManager();

    // Magento services used below (StoreManager, CustomerCookieProvider, etc.) require an
    // area code. The CLI bootstrap does not set one, so we explicitly set "frontend" here -
    // mirrors what UrlRequesterNativeService does before dispatching frontend requests.
    /** @var AppState $appState */
    $appState = $objectManager->get(AppState::class);
    try {
        $appState->setAreaCode(UrlRequesterMetadataInterface::AREA_FRONTEND);
    } catch (LocalizedException $exception) {
        // area code already set - safe to ignore
    }

    $samplesInfo = readSamplesInfo($magentoRoot, $fullActionName);
    if ($samplesInfo['product_types'] === []) {
        throw new RuntimeException(
            'samples.txt has no product_types - run energetic-collector:collect-samples first.'
        );
    }
    if ($samplesInfo['product_ids'] === []) {
        throw new RuntimeException(
            'samples.txt has no product_ids - run energetic-collector:collect-samples first.'
        );
    }
    if ($samplesInfo['customer'] && $samplesInfo['customer_id'] === null && $samplesInfo['hyva_customer_id'] === null) {
        throw new RuntimeException(
            'samples.txt has "customer: yes" but no "customer_id" or "hyva_customer_id" - re-run energetic-collector:collect-samples '
            . 'with --customer-id to record the customer used during collect.'
        );
    }
    if (!$samplesInfo['customer'] && !$samplesInfo['guest']) {
        throw new RuntimeException(
            'samples.txt has neither customer nor guest variation - nothing to benchmark.'
        );
    }

    /** @var StoreManagerInterface $storeManager */
    $storeManager = $objectManager->get(StoreManagerInterface::class);

    // AutoProductsProvider and CustomerCookieProvider assert they run in "collect" mode -
    // flip the registry flag before resolving them so the assertion passes.
    /** @var EnergeticRegistry $energeticRegistry */
    $energeticRegistry = $objectManager->get(EnergeticRegistry::class);
    $energeticRegistry->set(RegistryMetadataInterface::IS_COLLECT, true);
    $energeticRegistry->set(
        RegistryMetadataInterface::COLLECT_FULL_ACTION_NAME,
        $fullActionName
    );

    /** @var AutoProductsProvider $autoProductsProvider */
    $autoProductsProvider = $objectManager->get(AutoProductsProvider::class);
    $productLinkProductIdsProvider = $objectManager->get(ProductLinkProductIdsProvider::class);
    /** @var CustomerCookieProvider $customerCookieProvider */
    $customerCookieProvider = $objectManager->get(CustomerCookieProvider::class);

    $targets = generateTargets(
        $storeManager,
        $autoProductsProvider,
        $productLinkProductIdsProvider,
        $customerCookieProvider,
        $samplesInfo,
        $maxUrls,
        $arguments['seed']
    );
    if (count($targets) === 0) {
        throw new RuntimeException('No product URLs found.');
    }

    $targetsDir = $magentoRoot . '/var/energetic/benchmark';
    if (!is_dir($targetsDir) && !mkdir($targetsDir, 0755, true)) {
        throw new RuntimeException('Failed to create directory: ' . $targetsDir);
    }

    // split targets into guest and customer
    $guestTargets = [];
    $customerTargets = [];
    foreach ($targets as $target) {
        // if $target string has more than 2 lines, it's a customer target
        if (count(explode("\n", $target)) > 2) {
            $customerTargets[] = $target;
            continue;
        }

        $guestTargets[] = $target;
    }

    if ($guestTargets) {
        $targetsFile = $targetsDir . '/targets_guest.txt';
        // Vegeta multi-line targets are separated by a single blank line; each target
        // block itself ends with a newline. Two-character "\n\n" separator yields the
        // expected layout when joined.
        if (false === file_put_contents($targetsFile, implode("\n", $guestTargets))) {
            throw new RuntimeException('Failed to write targets file: ' . $targetsFile);
        }
        echo sprintf("Wrote %d targets to %s\n", count($guestTargets), $targetsFile);
    }
    if ($customerTargets) {
        $targetsFile = $targetsDir . '/targets_customer.txt';
        // Vegeta multi-line targets are separated by a single blank line; each target
        // block itself ends with a newline. Two-character "\n\n" separator yields the
        // expected layout when joined.
        if (false === file_put_contents($targetsFile, implode("\n", $customerTargets))) {
            throw new RuntimeException('Failed to write targets file: ' . $targetsFile);
        }
        echo sprintf("Wrote %d targets to %s\n", count($customerTargets), $targetsFile);
    }

    return 0;
}

/**
 * @param string[] $argv
 * @return array{max_urls: ?int, full_action_name: string, seed: ?int, help: bool}
 */
function parseArguments(array $argv): array
{
    // for full_action_nameset to 'catalog_product_view'
    // *max_urls means *max_urls_per_product_type
    $result = [
        'max_urls' => null,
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

        if ($result['max_urls'] === null) {
            if (!ctype_digit($argument) || (int) $argument <= 0) {
                throw new InvalidArgumentException('max-urls must be a positive integer.');
            }
            $result['max_urls'] = (int) $argument;
            continue;
        }

        throw new InvalidArgumentException('Unknown argument: ' . $argument);
    }

    return $result;
}

/**
 * Read and parse var/energetic/samples/<fullActionName>/samples.txt.
 *
 * Mirrors the format produced by PCODE\M2Energetic\Console\Command\CollectSamplesCommand.
 *
 * @return array{product_types: string[], customer: bool, customer_id: ?int, guest: bool, cold_requests: bool, hot_requests: bool}
 */
function readSamplesInfo(string $magentoRoot, string $fullActionName): array
{
    $relativePaths = [
        CollectMetadataInterface::OUTPUT_DIRECTORY
        . '/' . $fullActionName
        . '/samples.txt',
        CollectMetadataInterface::OUTPUT_DIRECTORY
        . '/hyva/' . $fullActionName
        . '/samples.txt',
    ];
    $samplesPath = null;
    $candidateSamplesPaths = [];
    foreach ($relativePaths as $relativePath) {
        $candidateSamplesPath = $magentoRoot . '/var/' . $relativePath;
        $candidateSamplesPaths[] = $candidateSamplesPath;
        if (is_file($candidateSamplesPath)) {
            $samplesPath = $candidateSamplesPath;
            break;
        }
    }
    if (!$samplesPath) {
        throw new RuntimeException(
            sprintf(
                'samples.txt not found at [%s]'
                . ' - run bin/magento energetic-collector:collect-samples first.',
                implode(', ', $candidateSamplesPaths)
            )
        );
    }

    $info = [
        'product_types' => [],
        'product_ids' => [],
        'store_id' => null,
        'hyva_store_id' => null,
        'customer' => false,
        'customer_id' => null,
        'hyva_customer_id' => null,
        'guest' => false,
        'cold_requests' => false,
        'hot_requests' => false,
    ];

    $booleanKeys = ['customer', 'guest', 'cold_requests', 'hot_requests'];
    foreach (preg_split('/\R/', (string) file_get_contents($samplesPath)) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $colonPosition = strpos($line, ':');
        if ($colonPosition === false) {
            continue;
        }
        $key = trim(substr($line, 0, $colonPosition));
        $value = trim(substr($line, $colonPosition + 1));

        if ($key === 'product_types') {
            $info['product_types'] = $value === ''
                ? []
                : array_values(array_filter(array_map('trim', explode(',', $value))));
            continue;
        }

        if ($key === 'product_ids') {
            $info['product_ids'] = $value === ''
                ? []
                : array_values(array_filter(array_map('trim', explode(',', $value))));
            continue;
        }

        if (in_array($key, ['store_id', 'hyva_store_id', 'customer_id', 'hyva_customer_id'])) {
            $info[$key] = $value === '' ? null : (int) $value;
            continue;
        }

        if (in_array($key, $booleanKeys, true)) {
            $info[$key] = strtolower($value) === 'yes';
        }
    }

    return $info;
}

/**
 * Build multi-line vegeta target blocks for all stores x (guest|customer) x product paths.
 *
 * @param array{product_types: string[], customer: bool, customer_id: ?int, guest: bool, cold_requests: bool, hot_requests: bool} $samplesInfo
 * @return string[] each element is a multi-line target block ending with "\n"
 */
function generateTargets(
    StoreManagerInterface $storeManager,
    AutoProductsProvider $autoProductsProvider,
    ProductLinkProductIdsProvider $productLinkProductIdsProvider,
    CustomerCookieProvider $customerCookieProvider,
    array $samplesInfo,
    int $maxUrlsPerProductType,
    ?int $seed
): array {
    $targets = [];
    $requestNum = 0;

    foreach ($storeManager->getStores(false) as $store) {
        if (method_exists($store, 'isActive') && !$store->isActive()) {
            continue;
        }

        $storeId = (int) $store->getId();
        if (!in_array($storeId, [$samplesInfo['store_id'], $samplesInfo['hyva_store_id']])) {
            continue;
        }

        $baseUrl = rtrim((string) $store->getBaseUrl(UrlInterface::URL_TYPE_WEB), '/');
        if ($baseUrl === '') {
            continue;
        }

        $requestPaths = fetchProductRequestPaths(
            $autoProductsProvider,
            $productLinkProductIdsProvider,
            $storeId,
            $samplesInfo['product_types'],
            $samplesInfo['product_ids'],
            $maxUrlsPerProductType,
            $seed
        );
        if (!$requestPaths) {
            continue;
        }

        $customerCookieLine = null;
        if ($storeId === $samplesInfo['store_id']
            && $samplesInfo['customer_id']
        ) {
            $customerCookieLine = obtainCustomerCookieLine(
                $storeManager,
                $customerCookieProvider,
                $store,
                (int) $samplesInfo['customer_id']
            );
        }
        if ($storeId === $samplesInfo['hyva_store_id']
            && $samplesInfo['hyva_customer_id']
        ) {
            $customerCookieLine = obtainCustomerCookieLine(
                $storeManager,
                $customerCookieProvider,
                $store,
                (int) $samplesInfo['hyva_customer_id']
            );
        }

        foreach ($requestPaths as $requestPath) {
            $url = $baseUrl . '/' . ltrim($requestPath, '/');

            if ($samplesInfo['guest']) {
                $targets[] = buildTargetBlock(
                    $url . '?vegeta_bypass=' . $requestNum,
                    []
                );
                $requestNum++;
            }

            if ($samplesInfo['customer_id']
                || $samplesInfo['hyva_customer_id']
            ) {
                $targets[] = buildTargetBlock(
                    $url . '?vegeta_bypass=' . $requestNum,
                    null === $customerCookieLine ? [] : [$customerCookieLine]
                );
                $requestNum++;
            }
        }
    }

    return $targets;
}

/**
 * @return string[]
 */
function fetchProductRequestPaths(
    AutoProductsProvider $autoProductsProvider,
    ProductLinkProductIdsProvider $productLinkProductIdsProvider,
    int $storeId,
    array $productTypes,
    array $excludeProductIds,
    int $limit,
    ?int $seed
): array {
    $requestPaths = [];

    echo sprintf(
        "Getting results from AutoProductsProvider in store ID %d\n",
        $storeId
    );

    foreach ($productTypes as $productType) {
        for ($i = 0; $i < $limit; $i++) {
            $rows = $autoProductsProvider->provide(
                $storeId,
                $productType,
                1,
                $seed,
                $excludeProductIds
            );
            if (!$rows) {
                // try without any exclusions
                $rows = $autoProductsProvider->provide(
                    $storeId,
                    $productType,
                    1,
                    $seed
                );
                if (!$rows) {
                    echo sprintf(
                        "AutoProductsProvider returned empty result for product type '%s' in store ID %d\n",
                        $productType,
                        $storeId
                    );
                    continue;
                }
            }

            $requestPath = $rows[0]['request_path'];
            if (trim($requestPath) === '') {
                echo sprintf(
                    "AutoProductsProvider returned empty requestPath for product type '%s' in store ID %d\n",
                    $productType,
                    $storeId
                );
                continue;
            }
            echo sprintf(
                "AutoProductsProvider returned request path '%s' for product type '%s' in store ID %d\n",
                $requestPath,
                $productType,
                $storeId
            );
            $requestPaths[] = $requestPath;

            $productId = $rows[0]['entity_id'];
            $productLinkProductIds = $productLinkProductIdsProvider->provide($productId);

            $excludeProductIds = array_values(
                array_unique(
                    array_merge(
                        $excludeProductIds,
                        [$productId],
                        $productLinkProductIds
                    )
                )
            );
        }
    }

    $result = array_values(array_unique($requestPaths));

    echo sprintf(
        "AutoProductsProvider returned %d request paths in store ID %d\n",
        count($result),
        $storeId
    );

    return $result;
}

/**
 * Resolve a logged-in customer Cookie header for the given store's website.
 * CustomerCookieProvider derives the per-website session namespace from the
 * "current" website on the StoreManager, so we briefly switch to the target
 * store before asking it for a cookie.
 */
function obtainCustomerCookieLine(
    StoreManagerInterface $storeManager,
    CustomerCookieProvider $customerCookieProvider,
    StoreInterface $store,
    int $customerId
): string {
    $previousStoreCode = null;
    if (method_exists($storeManager, 'getStore') && method_exists($storeManager, 'setCurrentStore')) {
        try {
            $previousStoreCode = $storeManager->getStore()->getCode();
        } catch (Throwable $exception) {
            $previousStoreCode = null;
        }
        $storeManager->setCurrentStore($store);
    }

    try {
        $cookieHeader = $customerCookieProvider->provide($customerId);
    } finally {
        if ($previousStoreCode !== null) {
            $storeManager->setCurrentStore($previousStoreCode);
        }
    }

    if (!is_string($cookieHeader) || stripos($cookieHeader, 'Cookie:') !== 0) {
        throw new RuntimeException(
            'CustomerCookieProvider did not return a Cookie header for customer ID ' . $customerId
        );
    }

    return $cookieHeader;
}

/**
 * Build a vegeta multi-line target block: "METHOD URL\n[Header: value\n]*".
 * Trailing newline lets generateTargets() join blocks with "\n", producing the
 * blank-line separators that vegeta expects in -lazy mode.
 *
 * @param string[] $headerLines
 */
function buildTargetBlock(string $url, array $headerLines): string
{
    $block = 'GET ' . $url . "\n";
    foreach ($headerLines as $headerLine) {
        $block .= $headerLine . "\n";
    }

    return $block;
}

function usage(string $script): string
{
    $defaultFullActionName = CollectMetadataInterface::FULL_ACTION_NAME_CATALOG_PRODUCT_VIEW;

    return <<<TXT
Usage:
  php {$script} [max-urls] [--full-action-name=<name>] [--seed=<int>]

Arguments:
  max-urls                    Positive integer, for --full-action-name=catalog_product_view
                              this is maximum number of product URLs collected per product
                              type per store.

Options:
  --full-action-name=<name>   Full action name. Default: {$defaultFullActionName}
  --seed=<int>                Optional integer seed for reproducible pseudo-random ordering
                              of selected product URLs.
  -h, --help                  Show this help message.

Reads var/energetic/samples[/hyva|/]<full-action-name>/samples.txt to find out which product
types, guest/customer variations and (if applicable) customer ID to use, then emits
vegeta multi-line targets to var/energetic/benchmark/targets.txt. For customer
variation requests, attaches a "Cookie: PHPSESSID=..." header obtained from
PCODE\M2Energetic\Provider\CustomerCookieProvider.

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
