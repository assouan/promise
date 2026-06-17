<?php

use A\Promise;

if (!function_exists('await'))
{
    function await(mixed $value) : mixed
    {
        if ($value instanceof Promise)
            return $value->await();
        else if (is_callable($value))
            return (new Promise($value))->await();
        else
            return $value;
    }
}
