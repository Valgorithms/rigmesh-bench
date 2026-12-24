<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Bench;

use Valgorithms\Rigmesh\Protocol\Dto\WorkloadSpec;

/**
 * Defines the four synthetic workload archetypes and deterministic structured payload generators.
 * Uses structured compressible patterns matching real tensor/image-crop entropy rather than white noise.
 */
final class ArchetypeCatalog
{
    /**
     * @return array<string, array{spec: WorkloadSpec, input_bytes: int, output_bytes: int, simulated_compute_ms: float, description: string}>
     */
    public static function all(): array
    {
        return [
            'echo_rpc' => [
                'spec' => new WorkloadSpec('echo_rpc', '1.0', 'raw-bytes', 'raw-bytes', maxP95Ms: 15.0, maxMissRate: 0.02, accuracyTolerance: null),
                'input_bytes' => 1024,
                'output_bytes' => 1024,
                'simulated_compute_ms' => 0.2,
                'description' => 'Control RPC isolating framing, encryption, RTT, and jitter.',
            ],
            'ml_small_rt' => [
                'spec' => new WorkloadSpec('ml_small_rt', '1.0', 'tensor-f32', 'tensor-f32', maxP95Ms: 25.0, maxMissRate: 0.02, accuracyTolerance: 0.02),
                'input_bytes' => 32_768,
                'output_bytes' => 4_096,
                'simulated_compute_ms' => 8.5,
                'description' => 'Real-time small inference (e.g., 24-60 Hz tracking/crop-style workload).',
            ],
            'ml_medium_stream' => [
                'spec' => new WorkloadSpec('ml_medium_stream', '1.0', 'tensor-f32', 'tensor-f32', maxP95Ms: 50.0, maxMissRate: 0.05, accuracyTolerance: 0.02),
                'input_bytes' => 524_288,
                'output_bytes' => 16_384,
                'simulated_compute_ms' => 18.0,
                'description' => 'Bandwidth-sensitive streaming workload exposing Wi-Fi and Bluetooth limits.',
            ],
            'compute_heavy_small_io' => [
                'spec' => new WorkloadSpec('compute_heavy_small_io', '1.0', 'tensor-f32', 'tensor-f32', maxP95Ms: 250.0, maxMissRate: 0.02, accuracyTolerance: 0.02),
                'input_bytes' => 2_048,
                'output_bytes' => 2_048,
                'simulated_compute_ms' => 95.0,
                'description' => 'Compute-bound small-IO workload testing benefit even over slower links.',
            ],
        ];
    }

    public static function generatePayload(int $bytes, int $seed = 1): string
    {
        if ($bytes <= 0) {
            return '';
        }

        // Smooth repeating gradient block emulating structured tensor/crop data.
        $block = '';
        for ($i = 0; $i < 256; $i++) {
            $block .= chr(($i + $seed) % 256);
        }

        $repeated = str_repeat($block, intdiv($bytes, 256) + 1);

        return substr($repeated, 0, $bytes);
    }
}
