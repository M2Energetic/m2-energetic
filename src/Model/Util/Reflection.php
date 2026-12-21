<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Model\Util;

use Energetic\M2Energetic\Model\Registry;
use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2Energetic\Traits\DeferredAssertTrait;

class Reflection
{
    use DeferredAssertTrait;

    public function __construct(
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider
    ) {
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;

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
     * @param object|string $classOrObject
     * @param string $methodName
     *
     * @return bool
     */
    public function hasMethod(
        $classOrObject,
        $methodName
    ) {
        return method_exists($classOrObject, $methodName);
    }

    /**
     * @param object|string $classOrObject
     * @param string $methodName
     * @param string $argumentName
     *
     * @return bool
     */
    public function methodHasParameter(
        $classOrObject,
        $methodName,
        $argumentName
    ) {
        if (!method_exists($classOrObject, $methodName)) {
            return false;
        }

        $method = new \ReflectionMethod($classOrObject, $methodName);

        foreach ($method->getParameters() as $parameter) {
            if ($parameter->getName() === $argumentName) {
                return true;
            }
        }

        return false;
    }
}
