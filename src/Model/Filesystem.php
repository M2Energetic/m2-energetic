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
        $directory = dirname($relativePath);
        $varDirectory = $this->getVarDirectory();

        if (!$varDirectory->isExist($directory)) {
            $varDirectory->create($directory);
        }

        $varDirectory->writeFile($relativePath, $content);
    }

    /**
     * @return WriteInterface
     */
    private function getVarDirectory()
    {
        return $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
    }
}
