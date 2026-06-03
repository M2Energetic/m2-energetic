<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Model;

use Closure;
use Iterator;

class IteratorInterceptor implements Iterator
{
    /**
     * @var Iterator
     */
    private $wrappedIterator;

    /**
     * @var Closure|null
     */
    private $preCurrentCallback = null;

    /**
     * @var Closure|null
     */
    private $postValidCallback = null;

    /**
     * @var Closure|null
     */
    private $preRewindCallback = null;

    public function __construct(
        Iterator $wrappedIterator,
        ?Closure $preCurrentCallback = null,
        ?Closure $postValidCallback = null,
        ?Closure $preRewindCallback = null
    ) {
        $this->wrappedIterator = $wrappedIterator;
        $this->preCurrentCallback = $preCurrentCallback;
        $this->postValidCallback = $postValidCallback;
        $this->preRewindCallback = $preRewindCallback;
    }

    /**
     * @return mixed
     */
    #[\ReturnTypeWillChange]
    public function current()
    {
        if ($this->preCurrentCallback) {
            ($this->preCurrentCallback)();
        }

        return $this->wrappedIterator->current();
    }

    /**
     * @return void
     */
    #[\ReturnTypeWillChange]
    public function next()
    {
        $this->wrappedIterator->next();
    }

    /**
     * @return mixed|null
     */
    #[\ReturnTypeWillChange]
    public function key()
    {
        return $this->wrappedIterator->key();
    }

    /**
     * @return bool
     */
    #[\ReturnTypeWillChange]
    public function valid()
    {
        $result = $this->wrappedIterator->valid();

        if ($this->postValidCallback) {
            ($this->postValidCallback)($result);
        }

        return $result;
    }

    /**
     * @return void
     */
    #[\ReturnTypeWillChange]
    public function rewind()
    {
        if ($this->preRewindCallback) {
            ($this->preRewindCallback)();
        }

        $this->wrappedIterator->rewind();
    }

    /**
     * @return void
     */
    public function __destruct()
    {
        if ($this->wrappedIterator->valid()) {
            if ($this->postValidCallback) {
                ($this->postValidCallback)(false);
            }
        }
    }
}
