<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Bench\Tests;

use PHPUnit\Framework\TestCase;
use Valgorithms\Rigmesh\Bench\AccuracyGate;
use Valgorithms\Rigmesh\Bench\ArchetypeCatalog;
use Valgorithms\Rigmesh\Bench\BenchmarkRunner;
use Valgorithms\Rigmesh\Bench\HardwareValidationHarness;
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

    public function testHardwareValidationHarnessLoopbackChecklistAndPrivacySanitization(): void
    {
        $harness = new HardwareValidationHarness(OsEnvironment::LinuxNative);
        $hidCandidate = dirname(__DIR__, 2) . '/rigmesh-peripherals/native/hid_bridge/build/rigmesh_hid_bridge';

        $report = $harness->run([
            'bench_encoders' => true,
            'ffmpeg_output_override' => " V..... hevc_nvenc\n V..... libx264\n A..... libopus\n",
            'encoder_bench_runner' => static function (string $enc): array {
                if ($enc === 'hevc_nvenc') {
                    return ['passed' => true, 'elapsed_ms' => 420.5, 'effective_fps' => 142.6];
                }

                return ['passed' => false, 'elapsed_ms' => 10.0, 'effective_fps' => 0.0, 'error' => 'Simulated failure at 203.0.113.99'];
            },
            'hid_bin' => is_file($hidCandidate) ? $hidCandidate : null,
            'live_hid' => false,
            'samples' => 3,
        ]);

        self::assertSame('rigmesh.validation.report.v1', $report['schema']);
        self::assertSame('linux-native', $report['os_env']);
        self::assertTrue($report['encoders']['any_encoder_passed']);
        self::assertSame('measured', $report['encoders']['benchmarks']['hevc_nvenc']['provenance']);
        self::assertSame('untested', $report['encoders']['benchmarks']['libx264']['provenance']);
        self::assertFalse($report['wan']['public_wan_tested']);
        self::assertSame('measured', $report['wan']['provenance']);
        self::assertTrue($report['wan']['stun']['reachable']);
        self::assertTrue($report['wan']['direct_udp']['reachable']);
        self::assertTrue($report['wan']['blind_relay']['reachable']);
        self::assertTrue($report['wan']['media_fragment_burst']['passed']);
        self::assertSame(3200, $report['wan']['media_fragment_burst']['reassembled_bytes']);

        if (is_file($hidCandidate)) {
            self::assertTrue($report['hid_bridge']['dry_run_passed']);
            self::assertSame('simulated', $report['hid_bridge']['provenance']);
        } else {
            self::assertFalse($report['hid_bridge']['available']);
            self::assertSame('untested', $report['hid_bridge']['provenance']);
        }

        $json = (string) json_encode($report);
        self::assertStringNotContainsString('127.0.0.1', $json);
        self::assertStringNotContainsString('203.0.113.99', $json);
        self::assertCount(8, $report['checklist']);
    }

    public function testHardwareValidationHarnessStunOnlyWanMarksUnrequestedUdpRelayUntested(): void
    {
        $loop = new \React\EventLoop\StreamSelectLoop();
        $server = new \Valgorithms\Rigmesh\Transport\Wan\UdpTransportServer(
            identity: \Valgorithms\Rigmesh\Security\DeviceIdentity::generate(),
            trustStore: new \Valgorithms\Rigmesh\Security\TrustStore(),
            handler: static fn (\Valgorithms\Rigmesh\Protocol\Framing\Frame $f): \Valgorithms\Rigmesh\Protocol\Framing\Frame => new \Valgorithms\Rigmesh\Protocol\Framing\Frame(['ok' => true]),
            loop: $loop,
            enableStunResponder: true,
        );
        $stunAddr = $server->listen('127.0.0.1:0');
        try {
            $harness = new HardwareValidationHarness(OsEnvironment::LinuxNative);
            $report = $harness->run([
                'stun' => $stunAddr,
                'stun2' => $stunAddr,
                'samples' => 2,
                'loop' => $loop,
            ]);
        } finally {
            $server->close();
        }

        self::assertTrue($report['wan']['public_wan_tested']);
        $byId = [];
        foreach ($report['checklist'] as $item) {
            $byId[$item['id']] = $item;
        }
        self::assertSame('pass', $byId['stun_nat_check']['status']);
        self::assertSame('measured', $byId['stun_nat_check']['provenance']);
        self::assertSame('untested', $byId['udp_vs_relay']['status']);
        self::assertSame('untested', $byId['udp_vs_relay']['provenance']);
        self::assertSame('untested', $byId['media_fragment_burst']['status']);
        self::assertSame('untested', $byId['media_fragment_burst']['provenance']);
        self::assertStringNotContainsString('127.0.0.1', (string) json_encode($report));
    }
}
