<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Service;

use PCODE\M2Energetic\Model\Util;
use Symfony\Component\Process\Process;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2Energetic\Traits\DeferredAssertTrait;

class ProcessCreatorService
{
    use DeferredAssertTrait;

    /**
     * @var Util
     */
    private $energeticUtil;

    public function __construct(
        Registry $energeticRegistry,
        ConfigProvider $energetiConfigProvider,
        Util $energeticUtil
    ) {
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energetiConfigProvider;
        $this->energeticUtil = $energeticUtil;

        if (PHP_SAPI !== 'cli') {
            // phpcs:disable Magento2.Security.InsecureFunction.Found
            assert(
                $this->isCollect(),
                'Should only be used when collect'
            );
            // phpcs:enable Magento2.Security.InsecureFunction.Found
        }
    }

    /**
     * @param string[] $command
     * @param string $cwd
     *
     * @return Process
     */
    public function execute($command, $cwd)
    {
        $isOldSymfonyProcessVersion = $this->energeticUtil->methodHasParameter(
            Process::class,
            '__construct',
            'commandline'
        );
        if ($isOldSymfonyProcessVersion) {
            // @phpstan-ignore-next-line
            return new Process($this->buildCommandLine($command), $cwd);
        }

        return new Process($command, $cwd);
    }

    /**
     * @param string[] $command
     *
     * @return string
     */
    private function buildCommandLine(array $command)
    {
        return implode(
            ' ',
            array_map('escapeshellarg', $command)
        );
    }
}
