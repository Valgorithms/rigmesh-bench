<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Bench;

/**
 * Compares candidate float vector outputs against a CPU reference output.
 */
final class AccuracyGate
{
    /**
     * @param list<float> $reference
     * @param list<float> $candidate
     * @return array{passed: bool, median_abs_error: float|null, max_abs_error: float|null, reason: string}
     */
    public static function compare(array $reference, array $candidate, float $maxMedianError = 0.02, float $maxWorstError = 0.10): array
    {
        if ($reference === [] || count($reference) !== count($candidate)) {
            return [
                'passed' => false,
                'median_abs_error' => null,
                'max_abs_error' => null,
                'reason' => 'Vector length mismatch or empty output.',
            ];
        }

        $errors = [];
        foreach ($reference as $i => $refVal) {
            $candVal = $candidate[$i];
            if (is_nan($candVal) || is_infinite($candVal) || is_nan($refVal) || is_infinite($refVal)) {
                return [
                    'passed' => false,
                    'median_abs_error' => null,
                    'max_abs_error' => null,
                    'reason' => 'Non-finite value (NaN/Inf) detected in output.',
                ];
            }
            $errors[] = abs($candVal - $refVal);
        }

        sort($errors, SORT_NUMERIC);
        $mid = $errors[intdiv(count($errors), 2)];
        $max = $errors[count($errors) - 1];
        $passed = $mid <= $maxMedianError && $max <= $maxWorstError;

        return [
            'passed' => $passed,
            'median_abs_error' => round($mid, 6),
            'max_abs_error' => round($max, 6),
            'reason' => $passed ? 'Within accuracy tolerance.' : 'Exceeded accuracy error tolerance.',
        ];
    }
}
