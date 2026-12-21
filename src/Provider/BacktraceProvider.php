<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Provider;

use Energetic\M2Energetic\Api\ConfigMetadataInterface;
use Energetic\M2Energetic\Traits\DeferredAssertTrait;
use Energetic\M2Energetic\Model\Registry;
use Energetic\M2Energetic\Provider\ConfigProvider;

class BacktraceProvider
{
    use DeferredAssertTrait;

    public function __construct(
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider
    ) {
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
     * @param int|null $depth
     *
     * @return array
     */
    public function provide($depth = null)
    {
        if (null === $depth) {
            $depth = $this->energeticConfigProvider->getConfig(
                ConfigMetadataInterface::LOG_BACKTRACE_DEPTH
            );
        }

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

            if ($i === $depth + 1) {
                break;
            }
            $i++;
        }

        return $trace;
    }
}
