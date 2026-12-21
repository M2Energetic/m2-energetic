<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Model;

class Registry
{
    // used in normal flow - not deferrable

    /**
     * @var array
     */
    private $store = [];

    /**
     * @param string $key
     *
     * @return bool
     */
    public function has($key): bool
    {
        return isset($this->store[$key]);
    }

    /**
     * @param string $key
     * @param mixed $value
     *
     * @return void
     */
    public function set($key, $value)
    {
        $this->store[$key] = $value;
    }

    /**
     * @param string $key
     *
     * @return mixed
     */
    public function get($key)
    {
        if (!isset($this->store[$key])) {
            return null;
        }

        return $this->store[$key];
    }

    /**
     * @param string $key
     *
     * @return void
     */
    public function unset($key)
    {
        unset($this->store[$key]);
    }

    /**
     * @return void
     */
    public function _resetState(): void
    {
        $this->store = [];
    }
}
