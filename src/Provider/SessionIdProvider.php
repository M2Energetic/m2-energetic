<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

class SessionIdProvider
{
    /**
     * Genrate session ID as 16 random chars from 0-9a-f
     *
     * @return string
     */
    public function provide()
    {
        return bin2hex(random_bytes(8));
    }
}
