<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Service;

use PCODE\M2Energetic\Model\Util;
use Symfony\Component\Process\Process;

class ProcessCreatorService
{
    /**
     * @var Util
     */
    private $energeticUtil;

    public function __construct(
        Util $energeticUtil
    ) {
        $this->energeticUtil = $energeticUtil;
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
