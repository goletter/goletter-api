<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */
use Carbon\Carbon;
use Hyperf\Collection\Arr;

/**
 * @return Carbon
 */
function now()
{
    return Carbon::now();
}

function setOrderNo($class, $prefix = 'PO')
{
    $orderCount = $class::whereBetween('created_at', [now()->startOfDay(), now()->endOfDay()])->count();
    $orderCount = $orderCount + 1;

    return $prefix . substr((string) now()->year, 2) . date('md') . mt_rand(10000, 99999) . str_pad((string) $orderCount, 5, '0', STR_PAD_LEFT);
}