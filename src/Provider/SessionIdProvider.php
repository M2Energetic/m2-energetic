<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Provider;

class SessionIdProvider
{
    // used in normal flow - not deferrable

    /**
     * Generate session ID (16 random chars from [0-9a-f] range)
     *
     * @return string
     */
    public function provide()
    {
        return bin2hex(random_bytes(8));
    }
}
