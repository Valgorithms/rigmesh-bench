<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Bench;

use Valgorithms\Rigmesh\Placement\CandidateMetrics;
use Valgorithms\Rigmesh\Placement\PlacementEngine;
use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;
use Valgorithms\Rigmesh\Transport\SimProfile;

/**
 * Generates privacy-sanitized, provenance-labeled simulated network sweep matrices across
 * all 4 synthetic workload archetypes, calibrated transport presets, and idle vs contended local GPU loads.
 */
final class BenchmarkRunner
{
    public function __construct(
        private readonly PlacementEngine $placement = new PlacementEngine(),
        private readonly AsyncQueueBenchmark $asyncQueueBenchmark = new AsyncQueueBenchmark(),
    ) {
    }

    /**
     * Compare sync-heavy round-trip-per-command submission against batched async pipelined
     * command-queue submission across SimProfile presets or an injected live runner.
     *
     * @param list<string>|null $presetNames
     * @param (callable(string, SimProfile, int, int): array<string, mixed>)|null $liveBridgeRunner
     * @return array<string, mixed>
     */
    public function runAsyncQueueComparison(
        OsEnvironment $osEnv = OsEnvironment::Windows,
        int $steps = 32,
        int $batchDepth = 16,
        ?array $presetNames = null,
        ?callable $liveBridgeRunner = null,
    ): array {
        return $this->asyncQueueBenchmark->runComparison(
            osEnv: $osEnv,
            steps: $steps,
            batchDepth: $batchDepth,
            presetNames: $presetNames,
            liveBridgeRunner: $liveBridgeRunner,
        );
    }

    /**
     * Run a deterministic calibrated simulation matrix across all SimProfile presets.
     *
     * @param list<string>|null $presetNames
     * @return array<string, mixed>
     */
    public function runSimulatedMatrix(
        OsEnvironment $osEnv = OsEnvironment::Windows,
        int $samples = 40,
        ?array $presetNames = null,
    ): array {
        $archetypes = ArchetypeCatalog::all();
        $presets = SimProfile::presets();
        if ($presetNames !== null) {
            $presets = array_intersect_key($presets, array_flip($presetNames));
        }

        $scenarios = [
            'idle_desktop_dgpu' => [
                'local_compute_p50_ms' => 10.5,
                'local_compute_p95_ms' => 12.5,
                'remote_compute_p50_ms' => 12.0,
                'remote_compute_p95_ms' => 14.0,
                'local_host_gpu_pct' => 14.0,
                'remote_host_gpu_pct' => 2.5,
                'local_contention_gpu_pct' => 20.0,
                'local_host_cpu_pct' => 42.0,
                'remote_host_cpu_pct' => 21.5,
            ],
            'contended_game_obs_dgpu' => [
                'local_compute_p50_ms' => 18.0,
                'local_compute_p95_ms' => 23.0,
                'remote_compute_p50_ms' => 12.0,
                'remote_compute_p95_ms' => 14.0,
                'local_host_gpu_pct' => 22.0,
                'remote_host_gpu_pct' => 2.5,
                'local_contention_gpu_pct' => 92.0,
                'local_host_cpu_pct' => 48.0,
                'remote_host_cpu_pct' => 21.5,
            ],
        ];

        $results = [];

        foreach ($archetypes as $archetypeId => $arch) {
            $spec = $arch['spec'];
            $inBytes = $arch['input_bytes'];
            $outBytes = $arch['output_bytes'];
            $scale = max(0.1, $arch['simulated_compute_ms'] / 8.5);

            foreach ($scenarios as $scenarioId => $sc) {
                $localBase = new CandidateMetrics(
                    targetDeviceId: 'local:dgpu',
                    isRemote: false,
                    sampleCount: $samples,
                    accuracyPassed: true,
                    computeP50Ms: round($sc['local_compute_p50_ms'] * $scale, 2),
                    computeP95Ms: round($sc['local_compute_p95_ms'] * $scale, 2),
                    hostCpuPercent: $sc['local_host_cpu_pct'],
                    hostGpuPercent: $sc['local_host_gpu_pct'],
                    localContentionGpuPercent: $sc['local_contention_gpu_pct'],
                    provenance: Provenance::Simulated,
                );

                foreach ($presets as $presetId => $profile) {
                    $rtts = self::sampleRtts($profile, $inBytes, $outBytes, $samples, crc32($archetypeId . ':' . $presetId));
                    $rttStats = Stats::summarize($rtts);

                    $serializeMs = round(($inBytes / 65_536.0) * 0.8 + 0.1, 2);
                    $deserializeMs = round(($outBytes / 65_536.0) * 0.4 + 0.05, 2);

                    $computeP50 = round($sc['remote_compute_p50_ms'] * $scale, 2);
                    $computeP95 = round($sc['remote_compute_p95_ms'] * $scale, 2);

                    $missCount = 0;
                    foreach ($rtts as $rtt) {
                        $total = $serializeMs + $rtt + $computeP95 + $deserializeMs;
                        if ($total > $spec->maxP95Ms) {
                            $missCount++;
                        }
                    }
                    $missRate = $samples > 0 ? ($missCount / $samples) : 1.0;

                    $candidate = new CandidateMetrics(
                        targetDeviceId: 'peer:npu',
                        targetPeerId: 'simulated-helper',
                        isRemote: true,
                        sampleCount: $samples,
                        accuracyPassed: true,
                        coldStartMs: 120.0,
                        serializeMs: $serializeMs,
                        wireRttP50Ms: $rttStats['p50'],
                        wireRttP95Ms: $rttStats['p95'],
                        remoteQueueMs: 0.2,
                        computeP50Ms: $computeP50,
                        computeP95Ms: $computeP95,
                        deserializeMs: $deserializeMs,
                        jitterMs: $rttStats['jitter'],
                        missRate: $missRate,
                        hostCpuPercent: $sc['remote_host_cpu_pct'],
                        hostGpuPercent: $sc['remote_host_gpu_pct'],
                        localContentionGpuPercent: $sc['local_contention_gpu_pct'],
                        remoteOnBattery: false,
                        remoteBatteryPercent: 100,
                        provenance: Provenance::Simulated,
                    );

                    $verdict = $this->placement->evaluate($spec, $localBase, $candidate);

                    $results[] = [
                        'archetype' => $archetypeId,
                        'scenario' => $scenarioId,
                        'transport' => $presetId,
                        'link' => $profile->toLinkInfo($osEnv)->toArray(),
                        'verdict' => $verdict->toArray(),
                    ];
                }
            }
        }

        $report = [
            'schema' => 'rigmesh.bench.report.v1',
            'provenance' => Provenance::Simulated->value,
            'os_env' => $osEnv->value,
            'samples_per_cell' => $samples,
            'notes' => 'Simulated calibrated sweeps using rigmesh-transport SimProfile presets; NOT measured on physical radios.',
            'results' => $results,
        ];

        /** @var array<string, mixed> */
        return PrivacySanitizer::sanitizeArray($report);
    }

    /**
     * @return list<float>
     */
    private static function sampleRtts(SimProfile $profile, int $inBytes, int $outBytes, int $samples, int $seed): array
    {
        $state = $seed === 0 ? 1 : abs($seed);
        $nextUnit = static function () use (&$state): float {
            $state ^= ($state << 13) & 0xFFFFFFFF;
            $state ^= ($state >> 17) & 0x7FFFFFFF;
            $state ^= ($state << 5) & 0xFFFFFFFF;
            $state &= 0x7FFFFFFF;

            return ($state % 1_000_000) / 1_000_000.0;
        };

        $bwBytesPerMs = max(1.0, ($profile->bandwidthMbps * 1_000_000.0) / 8.0 / 1000.0);
        $txMs = ($inBytes + $outBytes) / $bwBytesPerMs;

        $rtts = [];
        for ($i = 0; $i < $samples; $i++) {
            $u1 = ($nextUnit() * 2.0) - 1.0;
            $u2 = ($nextUnit() * 2.0) - 1.0;
            $up = max(0.05, $profile->oneWayBaseMs + $u1 * $profile->oneWayJitterMs);
            $down = max(0.05, $profile->oneWayBaseMs + $u2 * $profile->oneWayJitterMs);
            $stall = $nextUnit() < $profile->stallProbability ? $profile->stallMs : 0.0;
            $rtts[] = $up + $down + $txMs + $stall;
        }

        return $rtts;
    }
}
