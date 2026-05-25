<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Model;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem as CoreFilesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;

class Filesystem
{
    /**
     * @var CoreFilesystem
     */
    private $filesystem;

    public function __construct(
        CoreFilesystem $filesystem
    ) {
        $this->filesystem = $filesystem;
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
        return $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
    }
}
