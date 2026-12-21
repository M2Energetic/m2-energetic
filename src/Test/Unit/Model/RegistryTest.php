<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Test\Unit\Model;

use Energetic\M2Energetic\Api\RegistryMetadataInterface;
use Energetic\M2Energetic\Model\Registry;
use PHPUnit\Framework\TestCase;

final class RegistryTest extends TestCase
{
    public function testResetStateClearsAllValuesAndRegistryCanBeReused()
    {
        $registry = new Registry();
        $registry->set(RegistryMetadataInterface::SESSION_ID, 'request-one');
        $registry->set(RegistryMetadataInterface::IS_INTERNAL_REFRESH, true);
        $registry->set(RegistryMetadataInterface::STATS, ['queries' => 3]);

        $registry->_resetState();

        $this->assertFalse($registry->has(RegistryMetadataInterface::SESSION_ID));
        $this->assertNull($registry->get(RegistryMetadataInterface::SESSION_ID));
        $this->assertFalse($registry->has(RegistryMetadataInterface::IS_INTERNAL_REFRESH));
        $this->assertNull($registry->get(RegistryMetadataInterface::STATS));

        $registry->set(RegistryMetadataInterface::SESSION_ID, 'request-two');

        $this->assertTrue($registry->has(RegistryMetadataInterface::SESSION_ID));
        $this->assertSame('request-two', $registry->get(RegistryMetadataInterface::SESSION_ID));
    }
}
