<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Bench;

use InvalidArgumentException;
use Valgorithms\Rigmesh\Placement\CandidateMetrics;
use Valgorithms\Rigmesh\Placement\ComputePlacementAdvisor;
use Valgorithms\Rigmesh\Protocol\Dto\WorkloadSpec;
use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;
use Valgorithms\Rigmesh\Transport\SimProfile;

/**
 * Benchmarks sync-heavy round-trip-per-command submission against batched async pipelined
 * command-queue submission, feeding results into ComputePlacementAdvisor and emitting
 * privacy-sanitized, provenance-tagged rigmesh.bench.queue_comparison.v1 reports.
 */
final class AsyncQueueBenchmark
{
    public const string SCHEMA = 'rigmesh.bench.queue_comparison.v1';

    public function __construct(
        private readonly ComputePlacementAdvisor $advisor = new ComputePlacementAdvisor(),
    ) {
    }

    /**
     * Compare sync_heavy_loop (1 blocking round-trip per command) vs async_pipelined
     * (ceil(steps / batchDepth) batched flushes) across SimProfile::presets() or a live runner.
     *
     * @param list<string>|null $presetNames
     * @param (callable(string, SimProfile, int, int): array<string, mixed>)|null $liveBridgeRunner
     * @return array<string, mixed>
     */
    public function runComparison(
        OsEnvironment $osEnv,
        int $steps = 32,
        int $batchDepth = 16,
        ?array $presetNames = null,
        ?callable $liveBridgeRunner = null,
    ): array {
        if ($steps < 1) {
            throw new InvalidArgumentException('Steps must be at least 1.');
        }
        if ($batchDepth < 1) {
            throw new InvalidArgumentException('Batch depth must be at least 1.');
        }

        $presets = SimProfile::presets();
        if ($presetNames !== null) {
            $presets = array_intersect_key($presets, array_flip($presetNames));
        }

        $asyncBatches = (int) ceil($steps / $batchDepth);
        $defaultRoundtripsSavedPct = round((1.0 - ($asyncBatches / $steps)) * 100.0, 2);

        $spec = new WorkloadSpec(
            id: 'compute_queue_step',
            version: '1.0',
            inputCodec: 'rm01-batch',
            outputCodec: 'rm01-batch',
            maxP95Ms: max(25.0, round($steps * 1.3, 2)),
            maxMissRate: 0.05,
            stateful: true,
            requiresLocalFallback: true,
            accuracyTolerance: 0.02,
        );

        $results = [];
        $measuredRows = 0;
        $simulatedRows = 0;

        foreach ($presets as $presetId => $profile) {
            if ($liveBridgeRunner !== null) {
                /** @var array<string, mixed> $liveData */
                $liveData = $liveBridgeRunner($presetId, $profile, $steps, $batchDepth);
                $row = $this->evaluateLivePreset($osEnv, $presetId, $profile, $spec, $steps, $batchDepth, $asyncBatches, $liveData);
            } else {
                $row = $this->evaluateSimulatedPreset($osEnv, $presetId, $profile, $spec, $steps, $batchDepth, $asyncBatches);
            }

            if ($row['provenance'] === Provenance::Measured->value) {
                $measuredRows++;
            } elseif ($row['provenance'] === Provenance::Simulated->value) {
                $simulatedRows++;
            }

            $results[] = $row;
        }

        $overallProvenance = match (true) {
            $liveBridgeRunner !== null && $measuredRows > 0 && $measuredRows === count($results) => Provenance::Measured,
            $liveBridgeRunner !== null => Provenance::Untested,
            default => Provenance::Simulated,
        };

        $notes = $overallProvenance === Provenance::Measured
            ? 'Measured via injected live RM01 command-queue runner comparing sync_heavy_loop vs async_pipelined.'
            : ($overallProvenance === Provenance::Untested
                ? 'Live runner did not execute complete round-trips; marked untested.'
                : 'Simulated calibrated sweeps using rigmesh-transport SimProfile presets; NOT measured on physical radios.');

        $report = [
            'schema' => self::SCHEMA,
            'provenance' => $overallProvenance->value,
            'os_env' => $osEnv->value,
            'steps' => $steps,
            'batch_depth' => $batchDepth,
            'async_batches' => $asyncBatches,
            'roundtrips_saved_pct' => $defaultRoundtripsSavedPct,
            'notes' => $notes,
            'results' => $results,
        ];

        /** @var array<string, mixed> */
        return PrivacySanitizer::sanitizeArray($report);
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluateSimulatedPreset(
        OsEnvironment $osEnv,
        string $presetId,
        SimProfile $profile,
        WorkloadSpec $spec,
        int $steps,
        int $batchDepth,
        int $asyncBatches,
    ): array {
        $samples = 40;
        $cmdBytes = 2048;
        $readbackPerBatchBytes = 2048;
        $seedBase = crc32('async_queue:' . $presetId . ':' . $steps . ':' . $batchDepth);

        $syncSerializeMs = round($steps * 0.08, 3);
        $syncDeserializeMs = round($steps * 0.05, 3);
        // Batching amortizes serialization and readback header overhead across queued commands.
        $asyncSerializeMs = round(max(0.15, $asyncBatches * 0.25 + ($steps * 0.01)), 3);
        $asyncDeserializeMs = round(max(0.10, $asyncBatches * 0.15), 3);

        $localComputeP50 = round($steps * 0.92, 3);
        $localComputeP95 = round($steps * 1.05, 3);
        $remoteComputeP50 = round($steps * 0.25, 3);
        $remoteComputeP95 = round($steps * 0.30, 3);

        $syncRtts = $this->sampleSyncStepRtts($profile, $steps, $cmdBytes, 512, $samples, $seedBase);
        $asyncRtts = $this->sampleAsyncStepRtts($profile, $steps, $batchDepth, $cmdBytes, $readbackPerBatchBytes, $samples, $seedBase ^ 0x9E3779B9);

        $syncStats = Stats::summarize($syncRtts);
        $asyncStats = Stats::summarize($asyncRtts);

        $syncMissRate = $this->computeMissRate($syncRtts, $syncSerializeMs, $remoteComputeP95, $syncDeserializeMs, $spec->maxP95Ms);
        $asyncMissRate = $this->computeMissRate($asyncRtts, $asyncSerializeMs, $remoteComputeP95, $asyncDeserializeMs, $spec->maxP95Ms);

        $localBaseline = new CandidateMetrics(
            targetDeviceId: 'local:cpu_igpu',
            isRemote: false,
            sampleCount: $samples,
            accuracyPassed: true,
            computeP50Ms: $localComputeP50,
            computeP95Ms: $localComputeP95,
            hostCpuPercent: 55.0,
            hostGpuPercent: 25.0,
            localContentionGpuPercent: 30.0,
            provenance: Provenance::Simulated,
        );

        $syncCandidate = new CandidateMetrics(
            targetDeviceId: 'peer:compute',
            targetPeerId: 'simulated-helper',
            isRemote: true,
            sampleCount: $samples,
            accuracyPassed: true,
            coldStartMs: 25.0,
            serializeMs: $syncSerializeMs,
            wireRttP50Ms: $syncStats['p50'],
            wireRttP95Ms: $syncStats['p95'],
            remoteQueueMs: round($steps * 0.04, 3),
            computeP50Ms: $remoteComputeP50,
            computeP95Ms: $remoteComputeP95,
            deserializeMs: $syncDeserializeMs,
            jitterMs: $syncStats['jitter'],
            missRate: $syncMissRate,
            hostCpuPercent: 18.0,
            hostGpuPercent: 2.0,
            localContentionGpuPercent: 30.0,
            provenance: Provenance::Simulated,
        );

        $asyncCandidate = new CandidateMetrics(
            targetDeviceId: 'peer:compute',
            targetPeerId: 'simulated-helper',
            isRemote: true,
            sampleCount: $samples,
            accuracyPassed: true,
            coldStartMs: 25.0,
            serializeMs: $asyncSerializeMs,
            wireRttP50Ms: $asyncStats['p50'],
            wireRttP95Ms: $asyncStats['p95'],
            remoteQueueMs: round($asyncBatches * 0.05, 3),
            computeP50Ms: $remoteComputeP50,
            computeP95Ms: $remoteComputeP95,
            deserializeMs: $asyncDeserializeMs,
            jitterMs: $asyncStats['jitter'],
            missRate: $asyncMissRate,
            hostCpuPercent: 14.0,
            hostGpuPercent: 2.0,
            localContentionGpuPercent: 30.0,
            provenance: Provenance::Simulated,
        );

        // syncCandidate already aggregates all $steps sequential round-trips; pass ops=1 so RTT is not squared.
        $syncVerdict = $this->advisor->evaluateComputeOffload($spec, $localBaseline, $syncCandidate, 1, false);
        $isAsyncPipelined = $batchDepth > 1;
        $asyncVerdict = $this->advisor->evaluateComputeOffload(
            $spec,
            $localBaseline,
            $asyncCandidate,
            $isAsyncPipelined ? $steps : 1,
            $isAsyncPipelined,
        );

        $roundtripsSavedPct = round((1.0 - ($asyncBatches / $steps)) * 100.0, 2);
        $speedupFactor = $asyncCandidate->totalP95Ms() > 0.0
            ? round($syncCandidate->totalP95Ms() / $asyncCandidate->totalP95Ms(), 3)
            : 1.0;

        return [
            'transport' => $presetId,
            'link' => $profile->toLinkInfo($osEnv)->toArray(),
            'provenance' => Provenance::Simulated->value,
            'steps' => $steps,
            'batch_depth' => $batchDepth,
            'sync_roundtrips' => $steps,
            'async_roundtrips' => $asyncBatches,
            'roundtrips_saved_pct' => $roundtripsSavedPct,
            'speedup_factor' => $speedupFactor,
            'local_baseline' => self::candidateMetricsToArray($localBaseline),
            'sync_metrics' => self::candidateMetricsToArray($syncCandidate),
            'async_metrics' => self::candidateMetricsToArray($asyncCandidate),
            'sync_verdict' => $syncVerdict->toArray(),
            'verdict' => $asyncVerdict->toArray(),
        ];
    }

    /**
     * @param array<string, mixed> $liveData
     * @return array<string, mixed>
     */
    private function evaluateLivePreset(
        OsEnvironment $osEnv,
        string $presetId,
        SimProfile $profile,
        WorkloadSpec $spec,
        int $steps,
        int $batchDepth,
        int $defaultAsyncBatches,
        array $liveData,
    ): array {
        $syncRoundtrips = max(0, (int) ($liveData['sync_roundtrips'] ?? $steps));
        $asyncRoundtrips = max(0, (int) ($liveData['async_roundtrips'] ?? $defaultAsyncBatches));

        /** @var list<float> $syncRtts */
        $syncRtts = array_values(array_map('floatval', is_array($liveData['sync_rtts_ms'] ?? null) ? $liveData['sync_rtts_ms'] : []));
        /** @var list<float> $asyncRtts */
        $asyncRtts = array_values(array_map('floatval', is_array($liveData['async_rtts_ms'] ?? null) ? $liveData['async_rtts_ms'] : []));

        $executedFlag = $liveData['executed_roundtrips'] ?? true;
        $rawProvenance = $liveData['provenance'] ?? null;
        $hasRealRoundtrips = $executedFlag !== false
            && $syncRoundtrips > 0
            && $asyncRoundtrips > 0
            && ($syncRtts !== [] || isset($liveData['sync_wire_rtt_p95_ms']))
            && ($asyncRtts !== [] || isset($liveData['async_wire_rtt_p95_ms']))
            && ($rawProvenance !== Provenance::Untested->value && $rawProvenance !== Provenance::Untested);

        $provenance = $hasRealRoundtrips ? Provenance::Measured : Provenance::Untested;

        $syncStats = Stats::summarize($syncRtts);
        $asyncStats = Stats::summarize($asyncRtts);

        $syncWireP50 = isset($liveData['sync_wire_rtt_p50_ms']) ? (float) $liveData['sync_wire_rtt_p50_ms'] : $syncStats['p50'];
        $syncWireP95 = isset($liveData['sync_wire_rtt_p95_ms']) ? (float) $liveData['sync_wire_rtt_p95_ms'] : $syncStats['p95'];
        $asyncWireP50 = isset($liveData['async_wire_rtt_p50_ms']) ? (float) $liveData['async_wire_rtt_p50_ms'] : $asyncStats['p50'];
        $asyncWireP95 = isset($liveData['async_wire_rtt_p95_ms']) ? (float) $liveData['async_wire_rtt_p95_ms'] : $asyncStats['p95'];

        $samples = (int) ($liveData['samples'] ?? max($syncStats['count'], $asyncStats['count']));
        if ($samples < 1 && $hasRealRoundtrips) {
            $samples = 1;
        }

        $syncSerializeMs = (float) ($liveData['sync_serialize_ms'] ?? round($steps * 0.05, 3));
        $syncDeserializeMs = (float) ($liveData['sync_deserialize_ms'] ?? round($steps * 0.03, 3));
        $asyncSerializeMs = (float) ($liveData['async_serialize_ms'] ?? round(max(0.1, $asyncRoundtrips * 0.15), 3));
        $asyncDeserializeMs = (float) ($liveData['async_deserialize_ms'] ?? round(max(0.05, $asyncRoundtrips * 0.1), 3));

        $localComputeP50 = (float) ($liveData['local_compute_p50_ms'] ?? round($steps * 0.92, 3));
        $localComputeP95 = (float) ($liveData['local_compute_p95_ms'] ?? round($steps * 1.05, 3));
        $remoteComputeP50 = (float) ($liveData['remote_compute_p50_ms'] ?? round($steps * 0.25, 3));
        $remoteComputeP95 = (float) ($liveData['remote_compute_p95_ms'] ?? round($steps * 0.30, 3));
        $accuracyPassed = isset($liveData['accuracy_passed']) ? (bool) $liveData['accuracy_passed'] : true;

        $syncMissRate = isset($liveData['sync_miss_rate'])
            ? (float) $liveData['sync_miss_rate']
            : $this->computeMissRate($syncRtts, $syncSerializeMs, $remoteComputeP95, $syncDeserializeMs, $spec->maxP95Ms);
        $asyncMissRate = isset($liveData['async_miss_rate'])
            ? (float) $liveData['async_miss_rate']
            : $this->computeMissRate($asyncRtts, $asyncSerializeMs, $remoteComputeP95, $asyncDeserializeMs, $spec->maxP95Ms);

        $localBaseline = new CandidateMetrics(
            targetDeviceId: 'local:cpu_igpu',
            isRemote: false,
            sampleCount: $samples,
            accuracyPassed: $accuracyPassed,
            computeP50Ms: $localComputeP50,
            computeP95Ms: $localComputeP95,
            hostCpuPercent: 55.0,
            hostGpuPercent: 25.0,
            localContentionGpuPercent: 30.0,
            provenance: $provenance,
        );

        $syncCandidate = new CandidateMetrics(
            targetDeviceId: (string) ($liveData['target_device_id'] ?? 'peer:compute'),
            targetPeerId: (string) ($liveData['target_peer_id'] ?? 'loopback-bridge'),
            isRemote: true,
            sampleCount: $samples,
            accuracyPassed: $accuracyPassed,
            coldStartMs: 5.0,
            serializeMs: $syncSerializeMs,
            wireRttP50Ms: $syncWireP50,
            wireRttP95Ms: $syncWireP95,
            remoteQueueMs: 0.1,
            computeP50Ms: $remoteComputeP50,
            computeP95Ms: $remoteComputeP95,
            deserializeMs: $syncDeserializeMs,
            jitterMs: $syncStats['jitter'],
            missRate: $syncMissRate,
            hostCpuPercent: 18.0,
            hostGpuPercent: 2.0,
            localContentionGpuPercent: 30.0,
            provenance: $provenance,
        );

        $asyncCandidate = new CandidateMetrics(
            targetDeviceId: (string) ($liveData['target_device_id'] ?? 'peer:compute'),
            targetPeerId: (string) ($liveData['target_peer_id'] ?? 'loopback-bridge'),
            isRemote: true,
            sampleCount: $samples,
            accuracyPassed: $accuracyPassed,
            coldStartMs: 5.0,
            serializeMs: $asyncSerializeMs,
            wireRttP50Ms: $asyncWireP50,
            wireRttP95Ms: $asyncWireP95,
            remoteQueueMs: 0.1,
            computeP50Ms: $remoteComputeP50,
            computeP95Ms: $remoteComputeP95,
            deserializeMs: $asyncDeserializeMs,
            jitterMs: $asyncStats['jitter'],
            missRate: $asyncMissRate,
            hostCpuPercent: 14.0,
            hostGpuPercent: 2.0,
            localContentionGpuPercent: 30.0,
            provenance: $provenance,
        );

        $syncVerdict = $this->advisor->evaluateComputeOffload($spec, $localBaseline, $syncCandidate, 1, false);
        $isAsyncPipelined = $batchDepth > 1;
        $asyncVerdict = $this->advisor->evaluateComputeOffload(
            $spec,
            $localBaseline,
            $asyncCandidate,
            $isAsyncPipelined ? $steps : 1,
            $isAsyncPipelined,
        );

        $roundtripsSavedPct = $syncRoundtrips > 0
            ? round((1.0 - ($asyncRoundtrips / $syncRoundtrips)) * 100.0, 2)
            : 0.0;
        $speedupFactor = ($hasRealRoundtrips && $asyncCandidate->totalP95Ms() > 0.0)
            ? round($syncCandidate->totalP95Ms() / $asyncCandidate->totalP95Ms(), 3)
            : 1.0;

        return [
            'transport' => $presetId,
            'link' => $profile->toLinkInfo($osEnv)->toArray(),
            'provenance' => $provenance->value,
            'steps' => $steps,
            'batch_depth' => $batchDepth,
            'sync_roundtrips' => $syncRoundtrips,
            'async_roundtrips' => $asyncRoundtrips,
            'roundtrips_saved_pct' => $roundtripsSavedPct,
            'speedup_factor' => $speedupFactor,
            'local_baseline' => self::candidateMetricsToArray($localBaseline),
            'sync_metrics' => self::candidateMetricsToArray($syncCandidate),
            'async_metrics' => self::candidateMetricsToArray($asyncCandidate),
            'sync_verdict' => $syncVerdict->toArray(),
            'verdict' => $asyncVerdict->toArray(),
        ];
    }

    /**
     * @return list<float>
     */
    private function sampleSyncStepRtts(
        SimProfile $profile,
        int $steps,
        int $inBytesPerCmd,
        int $outBytesPerCmd,
        int $samples,
        int $seed,
    ): array {
        $nextUnit = $this->makePrng($seed);
        $bwBytesPerMs = max(1.0, ($profile->bandwidthMbps * 1_000_000.0) / 8.0 / 1000.0);
        $txMsPerCmd = ($inBytesPerCmd + $outBytesPerCmd) / $bwBytesPerMs;
        $syncOverheadPerOpMs = 0.25;

        $totals = [];
        for ($s = 0; $s < $samples; $s++) {
            $stepTotal = 0.0;
            for ($k = 0; $k < $steps; $k++) {
                $u1 = ($nextUnit() * 2.0) - 1.0;
                $u2 = ($nextUnit() * 2.0) - 1.0;
                $up = max(0.05, $profile->oneWayBaseMs + $u1 * $profile->oneWayJitterMs);
                $down = max(0.05, $profile->oneWayBaseMs + $u2 * $profile->oneWayJitterMs);
                $stall = $nextUnit() < $profile->stallProbability ? $profile->stallMs : 0.0;
                $stepTotal += $up + $down + $txMsPerCmd + $stall + $syncOverheadPerOpMs;
            }
            $totals[] = $stepTotal;
        }

        return $totals;
    }

    /**
     * @return list<float>
     */
    private function sampleAsyncStepRtts(
        SimProfile $profile,
        int $steps,
        int $batchDepth,
        int $inBytesPerCmd,
        int $outBytesPerBatch,
        int $samples,
        int $seed,
    ): array {
        $nextUnit = $this->makePrng($seed);
        $bwBytesPerMs = max(1.0, ($profile->bandwidthMbps * 1_000_000.0) / 8.0 / 1000.0);
        $batches = (int) ceil($steps / $batchDepth);

        $totals = [];
        for ($s = 0; $s < $samples; $s++) {
            $stepTotal = 0.0;
            $remaining = $steps;
            for ($b = 0; $b < $batches; $b++) {
                $batchCmds = min($batchDepth, $remaining);
                $remaining -= $batchCmds;
                $txMs = (($inBytesPerCmd * $batchCmds) + $outBytesPerBatch) / $bwBytesPerMs;
                $u1 = ($nextUnit() * 2.0) - 1.0;
                $u2 = ($nextUnit() * 2.0) - 1.0;
                $up = max(0.05, $profile->oneWayBaseMs + $u1 * $profile->oneWayJitterMs);
                $down = max(0.05, $profile->oneWayBaseMs + $u2 * $profile->oneWayJitterMs);
                $stall = $nextUnit() < $profile->stallProbability ? $profile->stallMs : 0.0;
                $stepTotal += $up + $down + $txMs + $stall;
            }
            $totals[] = $stepTotal;
        }

        return $totals;
    }

    /**
     * @return callable(): float
     */
    private function makePrng(int $seed): callable
    {
        $state = $seed === 0 ? 1 : abs($seed);

        return static function () use (&$state): float {
            $state ^= ($state << 13) & 0xFFFFFFFF;
            $state ^= ($state >> 17) & 0x7FFFFFFF;
            $state ^= ($state << 5) & 0xFFFFFFFF;
            $state &= 0x7FFFFFFF;

            return ($state % 1_000_000) / 1_000_000.0;
        };
    }

    /**
     * @param list<float> $rtts
     */
    private function computeMissRate(
        array $rtts,
        float $serializeMs,
        float $computeP95Ms,
        float $deserializeMs,
        float $maxP95Ms,
    ): float {
        if ($rtts === []) {
            return 1.0;
        }
        $missCount = 0;
        foreach ($rtts as $rtt) {
            if (($serializeMs + $rtt + $computeP95Ms + $deserializeMs) > $maxP95Ms) {
                $missCount++;
            }
        }

        return round($missCount / count($rtts), 4);
    }

    /**
     * @return array<string, mixed>
     */
    private static function candidateMetricsToArray(CandidateMetrics $m): array
    {
        return [
            'target_device_id' => $m->targetDeviceId,
            'target_peer_id' => $m->targetPeerId,
            'is_remote' => $m->isRemote,
            'sample_count' => $m->sampleCount,
            'accuracy_passed' => $m->accuracyPassed,
            'cold_start_ms' => round($m->coldStartMs, 3),
            'serialize_ms' => round($m->serializeMs, 3),
            'wire_rtt_p50_ms' => round($m->wireRttP50Ms, 3),
            'wire_rtt_p95_ms' => round($m->wireRttP95Ms, 3),
            'remote_queue_ms' => round($m->remoteQueueMs, 3),
            'compute_p50_ms' => round($m->computeP50Ms, 3),
            'compute_p95_ms' => round($m->computeP95Ms, 3),
            'deserialize_ms' => round($m->deserializeMs, 3),
            'total_p50_ms' => round($m->totalP50Ms(), 3),
            'total_p95_ms' => round($m->totalP95Ms(), 3),
            'jitter_ms' => round($m->jitterMs, 3),
            'miss_rate' => round($m->missRate, 4),
            'host_cpu_percent' => $m->hostCpuPercent,
            'host_gpu_percent' => $m->hostGpuPercent,
            'local_contention_gpu_percent' => $m->localContentionGpuPercent,
            'provenance' => $m->provenance->value,
        ];
    }
}
