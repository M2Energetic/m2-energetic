<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Provider;

use Magento\Framework\App\Filesystem\DirectoryList;
use Energetic\M2Energetic\Api\SchedulerMetadataInterface;

class SchedulerConfigProvider
{
    // used in normal flow - not deferrable

    /**
     * @var DirectoryList
     */
    private $directoryList;

    /**
     * @var array|null
     */
    private $cachedConfig = null;

    public function __construct(
        DirectoryList $directoryList
    ) {
        $this->directoryList = $directoryList;
    }

    /**
     * @return bool
     */
    public function isEnableCron()
    {
        return (bool) $this->get('enable_cron', true);
    }

    /**
     * @return string|null
     */
    public function getCryptKey()
    {
        $value = $this->get('crypt_key');
        return $value !== null ? (string) $value : null;
    }

    /**
     * @param string $key
     * @param mixed $defaultValue
     * @return mixed
     */
    private function get($key, $defaultValue = null)
    {
        if (null === $this->cachedConfig) {
            $this->cachedConfig = $this->loadConfig();
        }

        return array_key_exists($key, $this->cachedConfig)
            ? $this->cachedConfig[$key]
            : $defaultValue;
    }

    /**
     * @return array
     */
    private function loadConfig()
    {
        $configPath = $this->getConfigFilePath();

        if (!is_readable($configPath)) {
            return [];
        }

        $contents = file_get_contents($configPath);
        if (false === $contents) {
            return [];
        }

        return $this->parseToml($contents);
    }

    /**
     * @return string
     */
    public function getConfigFilePath()
    {
        return $this->directoryList->getPath(DirectoryList::VAR_DIR)
            . '/' . SchedulerMetadataInterface::ENERGETIC_DIRECTORY
            . '/' . SchedulerMetadataInterface::SCHEDULER_SUBDIRECTORY
            . '/config.toml';
    }

    /**
     * @param string $contents
     * @return array
     */
    private function parseToml($contents)
    {
        $result = [];

        foreach (preg_split('/\r\n|\r|\n/', (string) $contents) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if ($line[0] === '[') {
                continue;
            }

            $eqPos = strpos($line, '=');
            if (false === $eqPos) {
                continue;
            }

            $key = trim(substr($line, 0, $eqPos));
            $rawValue = trim(substr($line, $eqPos + 1));

            $result[$key] = $this->parseValue($rawValue);
        }

        return $result;
    }

    /**
     * @param string $rawValue
     * @return mixed
     */
    private function parseValue($rawValue)
    {
        if (strlen($rawValue) >= 2
            && $rawValue[0] === '"'
            && substr($rawValue, -1) === '"'
        ) {
            return stripslashes(substr($rawValue, 1, -1));
        }

        if (strlen($rawValue) >= 2
            && $rawValue[0] === "'"
            && substr($rawValue, -1) === "'"
        ) {
            return substr($rawValue, 1, -1);
        }

        if ($rawValue === 'true') {
            return true;
        }
        if ($rawValue === 'false') {
            return false;
        }

        if (is_numeric($rawValue)) {
            if (strpos($rawValue, '.') !== false) {
                return (float) $rawValue;
            }
            return (int) $rawValue;
        }

        return $rawValue;
    }
}
