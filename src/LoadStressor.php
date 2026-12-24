<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Bench;

/**
 * Deterministic bounded synthetic CPU stressor helper for load-sweep benchmarks.
 */
final class LoadStressor
{
    public static function burnCpuMilliseconds(float $targetMs): float
    {
        if ($targetMs <= 0.0) {
            return 0.0;
        }

        $start = hrtime(true);
        $deadline = $start + (int) ($targetMs * 1_000_000);
        $acc = 0.0;
        $i = 1;
        while (hrtime(true) < $deadline) {
            $acc += sqrt((float) $i) * 1.00001;
            $i++;
        }

        // Prevent dead-code assumptions; return actual elapsed ms.
        if ($acc < 0.0) {
            return -1.0;
        }

        return (hrtime(true) - $start) / 1_000_000.0;
    }
}
