<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Api;

interface ConceptProviderInterface
{
    /**
     * @return ConceptDTOInterface
     */
    public function provide();
}
