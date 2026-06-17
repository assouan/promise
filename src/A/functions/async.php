<?php

use A\Promise;

if (!function_exists('async'))
{
    function async(callable $callback) : Promise
    {
        return new Promise($callback);
    }
}
