<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Model;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem as CoreFilesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Energetic\M2Energetic\Model\Registry;
use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2Energetic\Traits\DeferredAssertTrait;

class Filesystem
{
    use DeferredAssertTrait;

    /**
     * @var CoreFilesystem
     */
    private $coreFilesystem;

    public function __construct(
        CoreFilesystem $coreFilesystem,
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider
    ) {
        $this->coreFilesystem = $coreFilesystem;
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isLogging() || $this->isCollect(),
            'Should only be used when logging or collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * @param string $relativePath
     *
     * @return void
     */
    public function clearOrCreateVarDirectory($relativePath)
    {
        $varDirectory = $this->getVarDirectory();

        if ($varDirectory->isExist($relativePath)) {
            $varDirectory->delete($relativePath);
        }

        $varDirectory->create($relativePath);
    }

    /**
     * @param string $relativePath
     * @param string $content
     *
     * @return void
     */
    public function saveVarFile($relativePath, $content)
    {
        $this->writeVarFile($relativePath, $content, 'w');
    }

    /**
     * @param string $relativePath
     * @param string $content
     *
     * @return void
     */
    public function appendVarFile($relativePath, $content)
    {
        $this->writeVarFile($relativePath, $content, 'a');
    }

    /**
     * @param string $relativePath
     *
     * @return void
     */
    public function truncateVarFile($relativePath)
    {
        $this->writeVarFile($relativePath, '', 'w');
    }

    /**
     * @param string $relativePath
     *
     * @return void
     */
    public function createVarDirectory($relativePath)
    {
        $this->getVarDirectory()->create($relativePath);
    }

    /**
     * @param string $relativePath
     *
     * @return string|null
     */
    public function readVarFile($relativePath)
    {
        $varDirectory = $this->getVarDirectory();

        if (!$varDirectory->isExist($relativePath)) {
            return null;
        }

        return $varDirectory->readFile($relativePath);
    }

    /**
     * @param string $relativePath
     * @param string $content
     * @param string $mode
     *
     * @return void
     */
    private function writeVarFile($relativePath, $content, $mode)
    {
        $directory = dirname($relativePath);
        $varDirectory = $this->getVarDirectory();

        if ($directory !== '.' && !$varDirectory->isExist($directory)) {
            $varDirectory->create($directory);
        }

        $varDirectory->writeFile($relativePath, $content, $mode);
    }

    /**
     * @return WriteInterface
     */
    private function getVarDirectory()
    {
        return $this->coreFilesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
    }
}
