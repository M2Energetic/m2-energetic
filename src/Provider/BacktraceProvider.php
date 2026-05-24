<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Traits\DeferredAssertTrait;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\ConfigProvider;

class BacktraceProvider
{
    use DeferredAssertTrait;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    public function __construct(
        ConfigProvider $configProvider,
        Registry $registry
    ) {
        $this->energeticConfigProvider = $configProvider;
        $this->energeticRegistry = $registry;

        assert(
            $this->isLogging() || $this->isCollect(),
            'Should only be used when logging or collect'
        );
    }

    /**
     * @return array
     */
    public function provide()
    {
        $debugBackTrace = debug_backtrace();
        $i = 0;
        $trace = [];
        foreach ($debugBackTrace as $item) {
            if ($i >= 2) {
                // phpcs:disable Generic.PHP.NoSilencedErrors.Discouraged
                $trace[] = @$item['class'] // @phpstan-ignore-line
                    .@$item['type'] // @phpstan-ignore-line
                    .@$item['function']
                    .'('.@$item['file'].':'.@$item['line'].')'; // @phpstan-ignore-line
                // phpcs:enable Generic.PHP.NoSilencedErrors.Discouraged
            }

            if ($i === $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::LOG_BACKTRACE_DEPTH) + 1) {
                break;
            }
            $i++;
        }

        return $trace;
    }
}
