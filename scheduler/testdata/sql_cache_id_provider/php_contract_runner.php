<?php

declare(strict_types=1);

use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\MySqlComments;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\SqlCacheIdProvider;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../php_contract_bootstrap.php';

if ($argc !== 4) {
    fwrite(STDERR, "Usage: php_contract_runner.php <fixture.json> <magento-root> <module-root>\n");
    exit(2);
}

$fixturePath = $argv[1];
$magentoRoot = rtrim($argv[2], DIRECTORY_SEPARATOR);
$moduleRoot = rtrim($argv[3], DIRECTORY_SEPARATOR);
registerM2EnergeticContractAutoload($moduleRoot);

$registryMetadataInterfacePath = $moduleRoot . '/src/Api/RegistryMetadataInterface.php';
$statsMetadataInterfacePath = $moduleRoot . '/src/Api/StatsMetadataInterface.php';
$registryPath = $moduleRoot . '/src/Model/Registry.php';
$providerPath = $moduleRoot . '/src/Provider/SqlCacheIdProvider.php';
$psrLogPath = is_dir($magentoRoot . '/vendor/psr/log/src')
    ? $magentoRoot . '/vendor/psr/log/src'
    : $magentoRoot . '/vendor/psr/log/Psr/Log';
$loggerInterfacePath = $psrLogPath . '/LoggerInterface.php';
$logLevelPath = $psrLogPath . '/LogLevel.php';
$loggerTraitPath = $psrLogPath . '/LoggerTrait.php';
$abstractLoggerPath = $psrLogPath . '/AbstractLogger.php';
$nullLoggerPath = $psrLogPath . '/NullLogger.php';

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

$fixture = decodeM2EnergeticContractJsonFile($fixturePath);

$registry = new Registry();
initializeM2EnergeticContractRegistry($registry);
$registry->set(RegistryMetadataInterface::SESSION_ID, (string) $fixture['session_id']);
$configProvider = createM2EnergeticContractConfigProvider();
$provider = new SqlCacheIdProvider($registry, $configProvider, new MySqlComments(), new NullLogger());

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

echo encodeM2EnergeticContractJson(
    [
        'hash_algorithm' => SqlCacheIdProvider::getHashAlgorithm(),
        'cases' => $results,
    ],
    JSON_UNESCAPED_SLASHES
) . PHP_EOL;
