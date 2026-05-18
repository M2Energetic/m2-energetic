<?php

declare(strict_types=1);

use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\SqlCacheIdProvider;
use Psr\Log\NullLogger;

if ($argc !== 4) {
    fwrite(STDERR, "Usage: php_contract_runner.php <fixture.json> <magento-root> <module-root>\n");
    exit(2);
}

$fixturePath = $argv[1];
$magentoRoot = rtrim($argv[2], DIRECTORY_SEPARATOR);
$moduleRoot = rtrim($argv[3], DIRECTORY_SEPARATOR);

$registryMetadataInterfacePath = $moduleRoot . '/src/Api/RegistryMetadataInterface.php';
$statsMetadataInterfacePath = $moduleRoot . '/src/Api/StatsMetadataInterface.php';
$registryPath = $moduleRoot . '/src/Model/Registry.php';
$providerPath = $moduleRoot . '/src/Provider/SqlCacheIdProvider.php';
$loggerInterfacePath = $magentoRoot . '/vendor/psr/log/src/LoggerInterface.php';
$logLevelPath = $magentoRoot . '/vendor/psr/log/src/LogLevel.php';
$loggerTraitPath = $magentoRoot . '/vendor/psr/log/src/LoggerTrait.php';
$abstractLoggerPath = $magentoRoot . '/vendor/psr/log/src/AbstractLogger.php';
$nullLoggerPath = $magentoRoot . '/vendor/psr/log/src/NullLogger.php';

foreach (
    [
        $registryMetadataInterfacePath,
        $statsMetadataInterfacePath,
        $registryPath,
        $providerPath,
        $loggerInterfacePath,
        $logLevelPath,
        $loggerTraitPath,
        $abstractLoggerPath,
        $nullLoggerPath,
        $fixturePath,
    ] as $path
) {
    if (!is_file($path)) {
        fwrite(STDERR, "Required file not found: " . $path . "\n");
        exit(2);
    }
}

require_once $registryMetadataInterfacePath;
require_once $statsMetadataInterfacePath;
require_once $registryPath;
require_once $loggerInterfacePath;
require_once $logLevelPath;
require_once $loggerTraitPath;
require_once $abstractLoggerPath;
require_once $nullLoggerPath;
require_once $providerPath;

$fixture = json_decode(
    file_get_contents($fixturePath),
    true,
    512,
    JSON_THROW_ON_ERROR
);

$registry = new Registry();
$registry->set(RegistryMetadataInterface::SESSION_ID, (string) $fixture['session_id']);
$provider = new SqlCacheIdProvider($registry, new NullLogger());

$results = [];
foreach ($fixture['cases'] as $case) {
    [$cacheId, $cacheIdParts] = $provider->provide(
        (string) $case['sql'],
        $case['bind'] ?? [],
        true
    );

    $results[] = [
        'name' => (string) $case['name'],
        'result' => [
            'cache_id' => $cacheId,
            'parts' => $cacheIdParts,
        ],
    ];
}

echo json_encode($results, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
