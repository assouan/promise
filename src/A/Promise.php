<?php

namespace A;

use Fiber;

/**
 * Class Promise
 * The Promise object represents the eventual completion (or failure) of an asynchronous operation and its resulting value.
 */
class Promise implements \Stringable, \IteratorAggregate, \Countable, \ArrayAccess
{
    protected const PENDING   = 0; // Initial state, neither fulfilled nor rejected
    protected const FULFILLED = 1; // Meaning that the operation was completed successfully
    protected const REJECTED  = 2; // Meaning that the operation failed

    /**
     * @var static[]
     */
    protected static array $pool = [];

    protected int $state = self::PENDING;

    protected bool $is_pending {
        get => $this->state === static::PENDING;
    }
    protected bool $is_settled {
        get => $this->state !== static::PENDING;
    }
    protected bool $is_fulfilled {
        get => $this->state === static::FULFILLED;
    }
    protected bool $is_rejected {
        get => $this->state === static::REJECTED;
    }

    protected Fiber $fiber;

    protected mixed $result;

    public function __construct(callable $callback)
    {
        $this->fiber = new Fiber($callback);

        static::$pool[spl_object_id($this)] = $this;

        $this->settle();
    }

    public function then(callable $on_fulfilled) : static
    {
        return new static(function () use ($on_fulfilled) {
            return $on_fulfilled($this->await());
        });
    }

    public function catch(callable $on_rejected, string $exception = \Throwable::class) : static
    {
        return new static(function () use ($on_rejected, $exception) {
            try
            {
                return $this->await();
            }
            catch (\Throwable $e)
            {
                if ($e instanceof $exception)
                {
                    return $on_rejected($e);
                }

                throw $e; // Propagate the exception
            }
        });
    }

    public function finally(callable $on_finally) : static
    {
        return new static(function () use ($on_finally) {
            try
            {
                $result = $this->await();
            }
            catch (\Throwable $e)
            {
                $on_finally();
                throw $e;
            }

            $on_finally();

            return $result;
        });
    }

    public function await() : mixed
    {
        while ($this->is_pending)
        {
            if (Fiber::getCurrent())
            {
                Fiber::suspend();
            }
            else
            {
                static::schedule(false);

                if ($this->is_pending)
                {
                    usleep(1_000);
                }
            }
        }

        if ($this->is_rejected)
        {
            throw $this->result;
        }

        return $this->result;
    }

    protected function settle() : void
    {
        if ($this->is_pending)
        {
            try
            {
                if (!$this->fiber->isStarted())
                {
                    $this->fiber->start();
                }
                else if ($this->fiber->isSuspended())
                {
                    $this->fiber->resume();
                }

                if ($this->fiber->isTerminated())
                {
                    $this->resolve($this->fiber->getReturn());
                }
            }
            catch (\Throwable $exception)
            {
                $this->reject($exception);
            }
        }
    }

    protected function resolve($result = null) : void
    {
        if ($this->is_pending)
        {
            if ($result instanceof static)
            {
                unset(static::$pool[spl_object_id($this)]); // @todo look how to optimize logically later

                try
                {
                    $result = $result->await();
                }
                catch (\Throwable $exception)
                {
                    $this->reject($exception);
                    return;
                }
            }

            $this->result = $result;
            $this->state  = static::FULFILLED;
            unset(static::$pool[spl_object_id($this)]);
        }
    }

    protected function reject(\Throwable $exception) : void
    {
        if ($this->is_pending)
        {
            $this->result = $exception;
            $this->state  = static::REJECTED;
            unset(static::$pool[spl_object_id($this)]);
        }
    }

    public static function schedule($wait = true) : void
    {
        do
        {
            foreach (static::$pool as $id => $promise)
            {
                if (!isset(static::$pool[$id])) // @todo look later to optimize that
                {
                    continue;
                }

                if ($promise->is_pending)
                {
                    $promise->settle();
                }
                else
                {
                    trigger_error("Promise (id={$id}) is already settled but still in the pool, this should not happen", E_USER_WARNING);
                    unset(static::$pool[$id]);
                }
            }

            if ($wait and static::$pool)
            {
                usleep(1_000);
            }
        } while ($wait and static::$pool);
    }




    // —— PromisedObject ——————————————————————————————————
    // Dynamic Promise
    // To be able to use promise in synchrone code !


    // String gateway

    public function __toString() : string
    {
        return (string)$this->await();
    }

    // Object gateway

    public function __isset(string $name) : bool
    {
        return isset($this->await()->$name);
    }

    public function __get(string $name) : mixed
    {
        return $this->await()->$name;
    }

    public function __set(string $name, mixed $value) : void
    {
        $this->await()->$name = $value;
    }

    public function __call(string $name, array $arguments) : mixed
    {
        return $this->await()->$name(...$arguments);
    }

    // Collection gateway - \IteratorAggregate

    public function getIterator() : \Traversable
    {
        $value = $this->await();

        return is_array($value) ? new \ArrayIterator($value) : $value;
    }

    // Collection gateway - \Countable

    public function count() : int
    {
        return count($this->await());
    }

    // Collection gateway - \ArrayAccess

    public function offsetExists(mixed $offset) : bool
    {
        return isset($this->await()[$offset]);
    }

    public function offsetGet(mixed $offset) : mixed
    {
        return $this->await()[$offset];
    }

    public function offsetSet(mixed $offset, mixed $value) : void
    {
        $this->await();

        if ($offset === null)
        {
            $this->result[] = $value;
        }
        else
        {
            $this->result[$offset] = $value;
        }
    }

    public function offsetUnset(mixed $offset) : void
    {
        $this->await();

        unset($this->result[$offset]);
    }
}
