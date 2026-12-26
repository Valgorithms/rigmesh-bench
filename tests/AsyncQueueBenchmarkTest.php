<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Bench\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use React\Socket\ConnectionInterface;
use React\Socket\Connector;
use React\Socket\TcpServer;
use Throwable;
use Valgorithms\Rigmesh\Bench\AsyncQueueBenchmark;
use Valgorithms\Rigmesh\Bench\BenchmarkRunner;
use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Protocol\Enum\VerdictKind;
use Valgorithms\Rigmesh\Protocol\Framing\Frame;
use Valgorithms\Rigmesh\Protocol\Framing\FrameCodec;
use Valgorithms\Rigmesh\Transport\SimProfile;

final class AsyncQueueBenchmarkTest extends TestCase
{
    public function testSimulatedQueueComparisonCoversSpeedupRoundtripReductionAndAdvisorVerdicts(): void
    {
        $bench = new AsyncQueueBenchmark();
        $report = $bench->runComparison(
            osEnv: OsEnvironment::Windows,
            steps: 32,
            batchDepth: 16,
        );

        self::assertSame(AsyncQueueBenchmark::SCHEMA, $report['schema']);
        self::assertSame(Provenance::Simulated->value, $report['provenance']);
        self::assertSame(OsEnvironment::Windows->value, $report['os_env']);
        self::assertSame(32, $report['steps']);
        self::assertSame(16, $report['batch_depth']);
        self::assertSame(2, $report['async_batches']);
        self::assertSame(93.75, $report['roundtrips_saved_pct']);
        self::assertCount(count(SimProfile::presets()), $report['results']);

        $byTransport = [];
        foreach ($report['results'] as $row) {
            $byTransport[$row['transport']] = $row;
        }

        // Fast wired and 6 GHz links: async pipelining beats local CPU/iGPU while sync-heavy loop loses.
        foreach (['cable', 'wifi_7_6ghz_strong', 'wifi_6e_6ghz_strong'] as $fastPreset) {
            $row = $byTransport[$fastPreset];
            self::assertSame(Provenance::Simulated->value, $row['provenance']);
            self::assertSame(32, $row['sync_roundtrips']);
            self::assertSame(2, $row['async_roundtrips']);
            self::assertSame(93.75, $row['roundtrips_saved_pct']);
            self::assertGreaterThan(1.5, $row['speedup_factor']);
            self::assertLessThan($row['sync_metrics']['wire_rtt_p95_ms'], $row['async_metrics']['wire_rtt_p95_ms']);

            self::assertSame(VerdictKind::Benefits->value, $row['verdict']['verdict']);
            self::assertFalse($row['verdict']['stay_local']);
            self::assertTrue($row['verdict']['measurements']['async_pipelined']);

            self::assertSame(VerdictKind::DoesNotBenefit->value, $row['sync_verdict']['verdict']);
            self::assertTrue($row['sync_verdict']['stay_local']);
            self::assertFalse($row['sync_verdict']['measurements']['async_pipelined']);
        }

        // Negative cases: slow/jittery/high-stall links must stay local even with async batching.
        foreach (['bluetooth_pan', 'wifi_24ghz_weak', 'wifi_5ghz_weak', 'wifi_6ghz_weak'] as $slowPreset) {
            $row = $byTransport[$slowPreset];
            self::assertSame(VerdictKind::DoesNotBenefit->value, $row['verdict']['verdict']);
            self::assertTrue($row['verdict']['stay_local']);
            self::assertSame(VerdictKind::DoesNotBenefit->value, $row['sync_verdict']['verdict']);
            self::assertTrue($row['sync_verdict']['stay_local']);
        }

        // BenchmarkRunner delegation matches AsyncQueueBenchmark directly.
        $runner = new BenchmarkRunner();
        $delegated = $runner->runAsyncQueueComparison(
            osEnv: OsEnvironment::Windows,
            steps: 32,
            batchDepth: 16,
            presetNames: ['cable', 'bluetooth_pan'],
        );
        self::assertCount(2, $delegated['results']);
        self::assertSame($byTransport['cable']['verdict']['verdict'], $delegated['results'][0]['verdict']['verdict']);
        self::assertSame($byTransport['bluetooth_pan']['verdict']['verdict'], $delegated['results'][1]['verdict']['verdict']);
    }

    public function testLiveBridgeRunnerMeasuresRealLoopbackRm01RoundTrips(): void
    {
        $loop = new StreamSelectLoop();
        $codec = new FrameCodec();
        $server = new TcpServer('127.0.0.1:0', $loop);
        $server->on('connection', static function (ConnectionInterface $conn) use ($codec): void {
            $buf = '';
            $conn->on('data', static function (string $chunk) use ($conn, &$buf, $codec): void {
                $buf .= $chunk;
                try {
                    $frames = $codec->drain($buf);
                } catch (Throwable) {
                    $conn->close();

                    return;
                }
                foreach ($frames as $frame) {
                    $op = (string) ($frame->header['op'] ?? '');
                    if ($op === 'sync_cmd') {
                        $reply = new Frame([
                            'ok' => true,
                            'op' => 'sync_cmd_ack',
                            'seq' => (int) ($frame->header['seq'] ?? 0),
                        ]);
                    } elseif ($op === 'submit_batch') {
                        $batchSize = (int) ($frame->header['batch_size'] ?? 0);
                        $reply = new Frame([
                            'ok' => true,
                            'op' => 'submit_batch_ack',
                            'executed_count' => $batchSize,
                            'payload_bytes' => strlen($frame->payload),
                        ]);
                    } else {
                        $reply = new Frame(['ok' => false, 'error' => 'unknown_op']);
                    }
                    $conn->write($codec->encode($reply));
                }
            });
        });

        $address = (string) $server->getAddress();
        $endpoint = str_replace('tcp://', '', $address);
        $connector = new Connector(['dns' => false, 'timeout' => 2.0], $loop);

        $liveRunner = static function (string $presetId, SimProfile $profile, int $steps, int $batchDepth) use ($loop, $connector, $endpoint, $codec): array {
            $iterations = 6;
            $asyncBatches = (int) ceil($steps / $batchDepth);
            $syncRtts = [];
            $asyncRtts = [];
            $syncResponses = 0;
            $asyncExecutedTotal = 0;

            $sendSequence = static function (ConnectionInterface $conn, array $framesToSend, float &$elapsedMsOut, callable $onDone) use ($codec, &$syncResponses, &$asyncExecutedTotal): void {
                $buf = '';
                $idx = 0;
                $total = count($framesToSend);
                $t0 = hrtime(true);

                $onData = null;
                $onData = static function (string $chunk) use ($conn, &$buf, $codec, &$idx, $total, $framesToSend, $t0, &$elapsedMsOut, $onDone, &$onData, &$syncResponses, &$asyncExecutedTotal): void {
                    $buf .= $chunk;
                    $replies = $codec->drain($buf);
                    foreach ($replies as $reply) {
                        if (($reply->header['op'] ?? '') === 'sync_cmd_ack') {
                            $syncResponses++;
                        } elseif (($reply->header['op'] ?? '') === 'submit_batch_ack') {
                            $asyncExecutedTotal += (int) ($reply->header['executed_count'] ?? 0);
                        }
                        $idx++;
                        if ($idx >= $total) {
                            $elapsedMsOut = (hrtime(true) - $t0) / 1_000_000.0;
                            $conn->removeListener('data', $onData);
                            $onDone();

                            return;
                        }
                        $conn->write($codec->encode($framesToSend[$idx]));
                    }
                };
                $conn->on('data', $onData);
                $conn->write($codec->encode($framesToSend[0]));
            };

            $connector->connect($endpoint)->then(static function (ConnectionInterface $conn) use (
                $loop,
                $iterations,
                $steps,
                $batchDepth,
                $asyncBatches,
                $sendSequence,
                &$syncRtts,
                &$asyncRtts
            ): void {
                $runAsyncIter = null;
                $runSyncIter = null;

                $runSyncIter = static function (int $iter) use (&$runSyncIter, &$runAsyncIter, $iterations, $steps, $conn, $sendSequence, &$syncRtts): void {
                    if ($iter >= $iterations) {
                        $runAsyncIter(0);

                        return;
                    }
                    $frames = [];
                    for ($i = 0; $i < $steps; $i++) {
                        $frames[] = new Frame(['op' => 'sync_cmd', 'seq' => $i], str_repeat('a', 64));
                    }
                    $elapsed = 0.0;
                    $sendSequence($conn, $frames, $elapsed, static function () use (&$runSyncIter, $iter, &$syncRtts, &$elapsed): void {
                        $syncRtts[] = $elapsed;
                        $runSyncIter($iter + 1);
                    });
                };

                $runAsyncIter = static function (int $iter) use (&$runAsyncIter, $iterations, $steps, $batchDepth, $asyncBatches, $conn, $sendSequence, &$asyncRtts, $loop): void {
                    if ($iter >= $iterations) {
                        $conn->close();
                        $loop->stop();

                        return;
                    }
                    $frames = [];
                    $remaining = $steps;
                    for ($b = 0; $b < $asyncBatches; $b++) {
                        $count = min($batchDepth, $remaining);
                        $remaining -= $count;
                        $frames[] = new Frame(['op' => 'submit_batch', 'batch_size' => $count], str_repeat('b', 64 * $count));
                    }
                    $elapsed = 0.0;
                    $sendSequence($conn, $frames, $elapsed, static function () use (&$runAsyncIter, $iter, &$asyncRtts, &$elapsed): void {
                        $asyncRtts[] = $elapsed;
                        $runAsyncIter($iter + 1);
                    });
                };

                $runSyncIter(0);
            }, static function (Throwable $_) use ($loop): void {
                $loop->stop();
            });

            $timeout = $loop->addTimer(3.0, static function () use ($loop): void {
                $loop->stop();
            });
            $loop->run();
            $loop->cancelTimer($timeout);

            return [
                'sync_rtts_ms' => $syncRtts,
                'async_rtts_ms' => $asyncRtts,
                'sync_roundtrips' => $steps,
                'async_roundtrips' => $asyncBatches,
                'samples' => $iterations,
                'target_peer_id' => 'loopback-rm01-' . $endpoint,
                'provenance' => ($syncResponses === $iterations * $steps && $asyncExecutedTotal === $iterations * $steps)
                    ? Provenance::Measured->value
                    : Provenance::Untested->value,
            ];
        };

        try {
            $bench = new AsyncQueueBenchmark();
            $report = $bench->runComparison(
                osEnv: OsEnvironment::LinuxNative,
                steps: 16,
                batchDepth: 8,
                presetNames: ['cable'],
                liveBridgeRunner: $liveRunner,
            );
        } finally {
            $server->close();
        }

        self::assertSame(AsyncQueueBenchmark::SCHEMA, $report['schema']);
        self::assertSame(Provenance::Measured->value, $report['provenance']);
        self::assertSame(16, $report['steps']);
        self::assertSame(8, $report['batch_depth']);
        self::assertSame(2, $report['async_batches']);
        self::assertSame(87.5, $report['roundtrips_saved_pct']);
        self::assertCount(1, $report['results']);

        $row = $report['results'][0];
        self::assertSame('cable', $row['transport']);
        self::assertSame(Provenance::Measured->value, $row['provenance']);
        self::assertSame(16, $row['sync_roundtrips']);
        self::assertSame(2, $row['async_roundtrips']);
        self::assertSame(87.5, $row['roundtrips_saved_pct']);
        self::assertGreaterThan(1.0, $row['speedup_factor']);
        self::assertLessThan($row['sync_metrics']['wire_rtt_p95_ms'], $row['async_metrics']['wire_rtt_p95_ms']);
        self::assertSame(VerdictKind::Benefits->value, $row['verdict']['verdict']);
        self::assertFalse($row['verdict']['stay_local']);

        // PrivacySanitizer must redact any loopback IP embedded in target_peer_id or notes.
        $json = (string) json_encode($report);
        self::assertStringNotContainsString('127.0.0.1', $json);
    }

    public function testLiveRunnerWithZeroExecutedRoundtripsIsMarkedUntested(): void
    {
        $bench = new AsyncQueueBenchmark();
        $report = $bench->runComparison(
            osEnv: OsEnvironment::Windows,
            steps: 16,
            batchDepth: 8,
            presetNames: ['cable'],
            liveBridgeRunner: static fn (): array => [
                'executed_roundtrips' => false,
                'sync_roundtrips' => 0,
                'async_roundtrips' => 0,
                'sync_rtts_ms' => [],
                'async_rtts_ms' => [],
            ],
        );

        self::assertSame(Provenance::Untested->value, $report['provenance']);
        self::assertSame(Provenance::Untested->value, $report['results'][0]['provenance']);
        self::assertSame(VerdictKind::Unknown->value, $report['results'][0]['verdict']['verdict']);
        self::assertTrue($report['results'][0]['verdict']['stay_local']);
    }

    public function testBatchDepthOneDisablesAsyncPipeliningFlagAndSavesZeroRoundtrips(): void
    {
        $bench = new AsyncQueueBenchmark();
        $report = $bench->runComparison(
            osEnv: OsEnvironment::Windows,
            steps: 32,
            batchDepth: 1,
            presetNames: ['cable'],
        );

        self::assertSame(32, $report['async_batches']);
        self::assertSame(0.0, $report['roundtrips_saved_pct']);
        self::assertCount(1, $report['results']);

        $row = $report['results'][0];
        self::assertSame(32, $row['sync_roundtrips']);
        self::assertSame(32, $row['async_roundtrips']);
        self::assertSame(0.0, $row['roundtrips_saved_pct']);
        self::assertFalse($row['verdict']['measurements']['async_pipelined']);
        self::assertSame(VerdictKind::DoesNotBenefit->value, $row['verdict']['verdict']);
        self::assertTrue($row['verdict']['stay_local']);
    }

    public function testInvalidStepsOrBatchDepthThrows(): void
    {
        $bench = new AsyncQueueBenchmark();
        $this->expectException(InvalidArgumentException::class);
        $bench->runComparison(OsEnvironment::Windows, steps: 0, batchDepth: 8);
    }

    public function testCliQueueBenchSubcommandOutputsAndWritesSanitizedJson(): void
    {
        $bin = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'rigmesh-bench';
        $pipes = [];
        $proc = proc_open(
            [PHP_BINARY, $bin, 'queue-bench', '--steps', '16', '--batch-depth', '8', '--presets', 'cable,bluetooth_pan'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__),
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        self::assertSame(0, $exitCode, $stderr);
        $decoded = json_decode($stdout, true);
        self::assertIsArray($decoded);
        self::assertSame(AsyncQueueBenchmark::SCHEMA, $decoded['schema']);
        self::assertSame(Provenance::Simulated->value, $decoded['provenance']);
        self::assertSame(16, $decoded['steps']);
        self::assertSame(8, $decoded['batch_depth']);
        self::assertSame(2, $decoded['async_batches']);
        self::assertSame(87.5, $decoded['roundtrips_saved_pct']);
        self::assertCount(2, $decoded['results']);
        self::assertSame('cable', $decoded['results'][0]['transport']);
        self::assertSame(VerdictKind::Benefits->value, $decoded['results'][0]['verdict']['verdict']);
        self::assertSame('bluetooth_pan', $decoded['results'][1]['transport']);
        self::assertSame(VerdictKind::DoesNotBenefit->value, $decoded['results'][1]['verdict']['verdict']);

        $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh_queue_bench_' . bin2hex(random_bytes(4)) . '.json';
        try {
            $pipes2 = [];
            $proc2 = proc_open(
                [PHP_BINARY, $bin, 'queue-bench', '--steps', '8', '--batch-depth', '4', '--presets', 'cable', '--out', $tmpFile],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes2,
                dirname(__DIR__),
                null,
                ['bypass_shell' => true],
            );
            self::assertIsResource($proc2);
            fclose($pipes2[0]);
            stream_get_contents($pipes2[1]);
            stream_get_contents($pipes2[2]);
            fclose($pipes2[1]);
            fclose($pipes2[2]);
            self::assertSame(0, proc_close($proc2));
            self::assertFileExists($tmpFile);
            $fileJson = json_decode((string) file_get_contents($tmpFile), true);
            self::assertIsArray($fileJson);
            self::assertSame(AsyncQueueBenchmark::SCHEMA, $fileJson['schema']);
        } finally {
            @unlink($tmpFile);
        }
    }
}
