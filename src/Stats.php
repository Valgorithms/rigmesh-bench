<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Bench;

final class Stats
{
    /**
     * @param list<float> $samples
     * @return array{count: int, mean: float, p50: float, p95: float, p99: float, jitter: float, min: float, max: float}
     */
    public static function summarize(array $samples): array
    {
        if ($samples === []) {
            return [
                'count' => 0,
                'mean' => 0.0,
                'p50' => 0.0,
                'p95' => 0.0,
                'p99' => 0.0,
                'jitter' => 0.0,
                'min' => 0.0,
                'max' => 0.0,
            ];
        }

        $sorted = $samples;
        sort($sorted, SORT_NUMERIC);
        $count = count($sorted);
        $mean = array_sum($sorted) / $count;
        $p50 = self::percentile($sorted, 0.50);
        $p95 = self::percentile($sorted, 0.95);
        $p99 = self::percentile($sorted, 0.99);

        return [
            'count' => $count,
            'mean' => round($mean, 3),
            'p50' => round($p50, 3),
            'p95' => round($p95, 3),
            'p99' => round($p99, 3),
            'jitter' => round(max(0.0, $p95 - $p50), 3),
            'min' => round($sorted[0], 3),
            'max' => round($sorted[$count - 1], 3),
        ];
    }

    /**
     * @param list<float> $sorted
     */
    private static function percentile(array $sorted, float $q): float
    {
        $n = count($sorted);
        if ($n === 0) {
            return 0.0;
        }
        $idx = min($n - 1, max(0, (int) floor(($n - 1) * $q)));

        return $sorted[$idx];
    }

    public static function throughputOpsPerSec(int $successCount, float $elapsedSeconds): float
    {
        if ($elapsedSeconds <= 0.0) {
            return 0.0;
        }

        return round($successCount / $elapsedSeconds, 2);
    }
}
