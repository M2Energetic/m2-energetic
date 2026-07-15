<?php

declare(strict_types=1);

namespace {
    use PCODE\M2Energetic\Provider\Payload\AutoProductsPayloadProvider;
    use PHPUnit\Framework\TestCase;

    final class AutoProductsPayloadProviderTest extends TestCase
    {
        public function testClassCanBeLoaded()
        {
            $this->assertTrue(
                class_exists(AutoProductsPayloadProvider::class)
            );
        }
    }
}
