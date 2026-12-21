<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Setup;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Setup\InstallDataInterface;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Energetic\M2Energetic\Provider\SchedulerConfigProvider;
use RuntimeException;

class RecurringData implements InstallDataInterface
{
    private const DERIVED_KEY_ALGORITHM = 'sha256';

    /**
     * @var DirectoryList
     */
    private $directoryList;

    /**
     * @var SchedulerConfigProvider
     */
    private $schedulerConfigProvider;

    /**
     * @var DeploymentConfig
     */
    private $deploymentConfig;

    public function __construct(
        DirectoryList $directoryList,
        SchedulerConfigProvider $schedulerConfigProvider,
        DeploymentConfig $deploymentConfig
    ) {
        $this->directoryList = $directoryList;
        $this->schedulerConfigProvider = $schedulerConfigProvider;
        $this->deploymentConfig = $deploymentConfig;
    }

    /**
     * @param ModuleDataSetupInterface $setup
     * @param ModuleContextInterface $context
     * @return void
     */
    public function install(ModuleDataSetupInterface $setup, ModuleContextInterface $context)
    {
        $configPath = $this->schedulerConfigProvider->getConfigFilePath();
        $configDir = dirname($configPath);

        if (!is_dir($configDir)) {
            if (!mkdir($configDir, 0775, true) && !is_dir($configDir)) {
                return;
            }
        }

        $existingKey = $this->schedulerConfigProvider->getCryptKey();
        if ($existingKey !== null && $existingKey !== '') {
            return;
        }

        $magentoCryptKey = (string) $this->deploymentConfig->get('crypt/key');
        if (!$magentoCryptKey) {
            throw new RuntimeException('Missing Magento crypt key.');
        }

        $key = hash(self::DERIVED_KEY_ALGORITHM, $magentoCryptKey, false);

        if (is_file($configPath)) {
            $contents = (string) file_get_contents($configPath);
            $contents = rtrim($contents) . "\ncrypt_key = \"" . $key . "\"\n";
            file_put_contents($configPath, $contents, LOCK_EX);
        } else {
            file_put_contents($configPath, "crypt_key = \"" . $key . "\"\n", LOCK_EX);
        }
    }
}
