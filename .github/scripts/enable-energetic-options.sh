#!/usr/bin/env bash
set -Eeuo pipefail

MAGENTO_ROOT=${MAGENTO_ROOT:-${RUNNER_TEMP:-${TMPDIR:-/tmp}}/magento}
MAGENTO_CLI="$MAGENTO_ROOT/bin/magento"
ENV_FILE="$MAGENTO_ROOT/app/etc/env.php"

[[ -x "$MAGENTO_CLI" ]] || {
    printf 'Magento CLI is not executable: %s\n' "$MAGENTO_CLI" >&2
    exit 1
}
[[ -f "$ENV_FILE" ]] || {
    printf 'Magento deployment configuration is missing: %s\n' "$ENV_FILE" >&2
    exit 1
}

MAGENTO_ROOT="$MAGENTO_ROOT" php -r '
$magentoRoot = getenv("MAGENTO_ROOT");
define("BP", $magentoRoot);
require $magentoRoot . "/app/bootstrap.php";

$bootstrap = \Magento\Framework\App\Bootstrap::create(BP, $_SERVER);
$objectManager = $bootstrap->getObjectManager();
$deploymentConfig = $objectManager->get(\Magento\Framework\App\DeploymentConfig::class);
$deploymentConfigWriter = $objectManager->get(
    \Magento\Framework\App\DeploymentConfig\Writer::class
);
$configFilePool = $objectManager->get(\Magento\Framework\Config\File\ConfigFilePool::class);
$envFile = $magentoRoot . "/app/etc/env.php";
$env = require $envFile;
$env = array_replace_recursive($env, [
    "energetic" => [
        "log" => [
            "stats" => 1,
            "per_session" => 1,
        ],
        "debug" => [
            "wait_after_trigger" => 1,
        ],
    ],
]);
$deploymentConfigWriter->saveConfig([
    $configFilePool::APP_ENV => $env,
], true);

foreach ([
    "energetic/log/stats",
    "energetic/log/per_session",
    "energetic/debug/wait_after_trigger",
] as $path) {
    if ((string) $deploymentConfig->get($path) !== "1") {
        fwrite(STDERR, "Effective deployment configuration is not 1 for {$path}.\n");
        exit(1);
    }
}

$writtenEnv = require $envFile;
foreach ([
    "log/stats" => 1,
    "log/per_session" => 1,
    "debug/wait_after_trigger" => 1,
] as $path => $expectedValue) {
    [$section, $key] = explode("/", $path, 2);
    if ((string) ($writtenEnv["energetic"][$section][$key] ?? null) !== (string) $expectedValue) {
        fwrite(STDERR, "app/etc/env.php does not contain {$expectedValue} for energetic/{$path}.\n");
        exit(1);
    }
}
'

printf 'Verified app/etc/env.php and effective deployment config: energetic/log/stats=1, energetic/log/per_session=1, energetic/debug/wait_after_trigger=1\n'
