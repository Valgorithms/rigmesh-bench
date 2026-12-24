<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Bench\Tests;

use PHPUnit\Framework\TestCase;
use Valgorithms\Rigmesh\Bench\AccuracyGate;
use Valgorithms\Rigmesh\Bench\ArchetypeCatalog;
use Valgorithms\Rigmesh\Bench\BenchmarkRunner;
use Valgorithms\Rigmesh\Bench\LoadStressor;
use Valgorithms\Rigmesh\Bench\Stats;
use Valgorithms\Rigmesh\Bench\WslNetemProfiles;
use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

final class BenchTest extends TestCase
{
    public function testArchetypesGenerateDeterministicStructuredPayloads(): void
    {
        $all = ArchetypeCatalog::all();
        self::assertCount(4, $all);
        self::assertArrayHasKey('echo_rpc', $all);
        self::assertArrayHasKey('ml_small_rt', $all);
        self::assertArrayHasKey('ml_medium_stream', $all);
        self::assertArrayHasKey('compute_heavy_small_io', $all);

        $p1 = ArchetypeCatalog::generatePayload(1024, 3);
        $p2 = ArchetypeCatalog::generatePayload(1024, 3);
        self::assertSame($p1, $p2);
        self::assertSame(1024, strlen($p1));
    }

    public function testStatsAndAccuracyGate(): void
    {
        $s = Stats::summarize([10.0, 20.0, 30.0, 40.0, 100.0]);
        self::assertSame(5, $s['count']);
        self::assertSame(30.0, $s['p50']);
        self::assertSame(40.0, $s['p95']);
        self::assertSame(10.0, $s['jitter']);
        self::assertGreaterThan(0.0, Stats::throughputOpsPerSec(50, 2.0));

        self::assertTrue(AccuracyGate::compare([1.0, 2.0, 3.0], [1.01, 2.0, 2.99])['passed']);
        self::assertFalse(AccuracyGate::compare([1.0, 2.0, 3.0], [1.0, 2.0, 3.5])['passed']);
        self::assertFalse(AccuracyGate::compare([1.0, 2.0], [NAN, 2.0])['passed']);
    }

    public function testSimulatedMatrixProducesLabeledVerdictsAndDistinguishesScenarios(): void
    {
        $runner = new BenchmarkRunner();
        $report = $runner->runSimulatedMatrix(
            OsEnvironment::Windows,
            samples: 25,
            presetNames: ['cable', 'wifi_6e_6ghz_strong', 'bluetooth_pan'],
        );

        self::assertSame('rigmesh.bench.report.v1', $report['schema']);
        self::assertSame(Provenance::Simulated->value, $report['provenance']);
        self::assertSame(OsEnvironment::Windows->value, $report['os_env']);
        self::assertNotEmpty($report['results']);

        $find = static function (array $results, string $arch, string $scenario, string $transport): ?array {
            foreach ($results as $row) {
                if ($row['archetype'] === $arch && $row['scenario'] === $scenario && $row['transport'] === $transport) {
                    return $row;
                }
            }

            return null;
        };

        // Idle desktop on 6 GHz should NOT benefit from remote NPU offload for small RT ML
        $idle6 = $find($report['results'], 'ml_small_rt', 'idle_desktop_dgpu', 'wifi_6e_6ghz_strong');
        self::assertNotNull($idle6);
        self::assertSame('does_not_benefit', $idle6['verdict']['verdict']);
        self::assertTrue($idle6['verdict']['stay_local']);

        // Contended game/OBS desktop on 6 GHz SHOULD benefit from offloading to NPU within SLO
        $contended6 = $find($report['results'], 'ml_small_rt', 'contended_game_obs_dgpu', 'wifi_6e_6ghz_strong');
        self::assertNotNull($contended6);
        self::assertSame('benefits', $contended6['verdict']['verdict']);
        self::assertFalse($contended6['verdict']['stay_local']);

        // Bluetooth PAN should NOT benefit for real-time small ML (exceeds 25 ms SLO)
        $btRt = $find($report['results'], 'ml_small_rt', 'contended_game_obs_dgpu', 'bluetooth_pan');
        self::assertNotNull($btRt);
        self::assertSame('does_not_benefit', $btRt['verdict']['verdict']);

        $netem = WslNetemProfiles::commands();
        self::assertSame('wsl2', $netem['wifi_6e_6ghz_strong']['os_env']);
        self::assertSame('simulated', $netem['wifi_6e_6ghz_strong']['provenance']);

        self::assertGreaterThan(0.0, LoadStressor::burnCpuMilliseconds(2.0));
    }
}
