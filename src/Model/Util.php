<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Model;

class Util
{
    // used in normal flow - not deferrable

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

    /**
     * @param string $sql
     * @param string $initiator
     *
     * @return string
     */
    public function normalizeEnergeticSql($sql, $initiator)
    {
        $sql = preg_replace('/\s+/', ' ', $sql);

        return trim(sprintf('%s -- initiator: M2Energetic %s', $sql, $initiator));
    }
}
