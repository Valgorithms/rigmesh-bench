<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Bench;

use React\Datagram\Socket;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use React\Socket\ConnectionInterface;
use React\Socket\Connector;
use RuntimeException;
use Throwable;
use Valgorithms\Rigmesh\Peripherals\Driver\NativeBridgeInjector;
use Valgorithms\Rigmesh\Peripherals\Model\HidEvent;
use Valgorithms\Rigmesh\Peripherals\Model\InputEventKind;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;
use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Protocol\Framing\Frame;
use Valgorithms\Rigmesh\Protocol\Framing\FrameCodec;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;
use Valgorithms\Rigmesh\Security\DeviceIdentity;
use Valgorithms\Rigmesh\Security\TrustStore;
use Valgorithms\Rigmesh\Stream\Capture\NativeCaptureProbe;
use Valgorithms\Rigmesh\Stream\Capture\SyntheticCaptureEncoder;
use Valgorithms\Rigmesh\Stream\Packet\FrameReassembler;
use Valgorithms\Rigmesh\Stream\Packet\MediaPacketCodec;
use Valgorithms\Rigmesh\Transport\Wan\BlindRelayServer;
use Valgorithms\Rigmesh\Transport\Wan\RelayedTransportClient;
use Valgorithms\Rigmesh\Transport\Wan\RelayPeerEndpoint;
use Valgorithms\Rigmesh\Transport\Wan\StunClient;
use Valgorithms\Rigmesh\Transport\Wan\StunCodec;
use Valgorithms\Rigmesh\Transport\Wan\UdpTransportClient;
use Valgorithms\Rigmesh\Transport\Wan\UdpTransportServer;

/**
 * Automated local desktop & WAN validation harness producing a privacy-sanitized,
 * honestly labeled checklist report (rigmesh.validation.report.v1).
 *
 * Raw IP addresses, hostnames, usernames, and SSIDs are never emitted in reports.
 */
final class HardwareValidationHarness
{
    public readonly OsEnvironment $osEnv;

    public function __construct(?OsEnvironment $osEnv = null)
    {
        $this->osEnv = $osEnv ?? self::detectOsEnvironment();
    }

    /**
     * Probe ffmpeg hardware encoders and optionally execute a 1-second 720p60 synthetic encode test.
     *
     * @param (callable(string): array{passed: bool, elapsed_ms: float, effective_fps: float, error?: string})|null $encoderBenchRunner
     * @return array<string, mixed>
     */
    public function probeAndBenchmarkEncoders(
        bool $executeRealBench = false,
        ?string $ffmpegOutputOverride = null,
        ?callable $encoderBenchRunner = null,
    ): array {
        $probe = $ffmpegOutputOverride !== null
            ? NativeCaptureProbe::parseFfmpegEncoders($ffmpegOutputOverride, $this->osEnv, true)
            : NativeCaptureProbe::probeHost($this->osEnv);

        $benchmarks = [];
        $anyMeasuredPass = false;

        if ($executeRealBench && $probe['ffmpeg_available']) {
            foreach ($probe['video_encoders'] as $encoder) {
                $res = $encoderBenchRunner !== null
                    ? $encoderBenchRunner($encoder)
                    : $this->runFfmpegEncoderBench($encoder);
                $passed = (bool) ($res['passed'] ?? false);
                if ($passed) {
                    $anyMeasuredPass = true;
                }
                $benchmarks[$encoder] = [
                    'encoder' => $encoder,
                    'passed' => $passed,
                    'elapsed_ms' => round((float) ($res['elapsed_ms'] ?? 0.0), 2),
                    'effective_fps' => round((float) ($res['effective_fps'] ?? 0.0), 2),
                    'provenance' => $passed ? Provenance::Measured->value : Provenance::Untested->value,
                    'error' => isset($res['error']) ? PrivacySanitizer::sanitizeString((string) $res['error']) : null,
                ];
            }
        }

        return [
            'probe' => $probe,
            'executed_real_bench' => $executeRealBench,
            'any_encoder_passed' => $anyMeasuredPass,
            'benchmarks' => $benchmarks,
            'provenance' => $anyMeasuredPass ? Provenance::Measured->value : Provenance::Untested->value,
        ];
    }

    /**
     * Validate the native C11 rigmesh_hid_bridge binary in --dry-run --self-test mode,
     * and optionally test harmless live +1/-1 relative mouse motion + RELEASE_ALL.
     *
     * @return array<string, mixed>
     */
    public function validateHidBridge(?string $binaryPath = null, bool $liveSendInput = false): array
    {
        if ($binaryPath === null || $binaryPath === '' || !is_file($binaryPath)) {
            return [
                'available' => false,
                'dry_run_passed' => false,
                'live_attempted' => false,
                'live_passed' => false,
                'provenance' => Provenance::Untested->value,
                'notes' => 'Build components/rigmesh-peripherals/native/hid_bridge with CMake to validate the native HID bridge.',
            ];
        }

        $pipes = [];
        $proc = @proc_open(
            [$binaryPath, '--dry-run', '--self-test'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        if (!is_resource($proc)) {
            return [
                'available' => true,
                'dry_run_passed' => false,
                'live_attempted' => false,
                'live_passed' => false,
                'provenance' => Provenance::Untested->value,
                'notes' => 'Failed to execute native HID bridge binary.',
            ];
        }
        fclose($pipes[0]);
        $out = trim((string) stream_get_contents($pipes[1]));
        $err = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $dryOk = $code === 0 && str_contains($out, 'SELF_TEST_OK');

        $livePassed = false;
        $liveElapsedMs = 0.0;
        $liveError = null;
        if ($dryOk && $liveSendInput) {
            $injector = new NativeBridgeInjector($binaryPath, dryRun: false);
            $startNs = hrtime(true);
            try {
                $injector->inject(new HidEvent(1, 100, InputEventKind::PointerMoveRel, dx: 1, dy: 0));
                $injector->inject(new HidEvent(2, 200, InputEventKind::PointerMoveRel, dx: -1, dy: 0));
                $injector->releaseAll();
                $livePassed = true;
            } catch (Throwable $e) {
                $liveError = PrivacySanitizer::sanitizeString($e->getMessage());
            } finally {
                $liveElapsedMs = (hrtime(true) - $startNs) / 1_000_000.0;
                $injector->close();
            }
        }

        return [
            'available' => true,
            'dry_run_passed' => $dryOk,
            'dry_run_output' => PrivacySanitizer::sanitizeString($out !== '' ? $out : $err),
            'live_attempted' => $liveSendInput,
            'live_passed' => $livePassed,
            'live_elapsed_ms' => round($liveElapsedMs, 2),
            'live_error' => $liveError,
            'provenance' => $livePassed
                ? Provenance::Measured->value
                : ($dryOk ? Provenance::Simulated->value : Provenance::Untested->value),
            'gamepad_driver_provenance' => Provenance::Untested->value,
        ];
    }

    /**
     * Validate the native C11 rigmesh_tun_bridge binary in --self-test mode
     * and check whether the OS TUN driver is available without leaking paths.
     *
     * @param (callable(string): array{passed: bool, output?: string})|null $selfTestRunner
     * @return array<string, mixed>
     */
    public function validateTunBridge(?string $binaryPath = null, ?callable $selfTestRunner = null): array
    {
        $osDriverAvailable = $this->detectTunDriverAvailable($binaryPath);

        if ($binaryPath === null || $binaryPath === '' || !is_file($binaryPath)) {
            return [
                'available' => false,
                'self_test_passed' => false,
                'os_driver_available' => $osDriverAvailable,
                'provenance' => Provenance::Untested->value,
                'notes' => 'Build or download rigmesh_tun_bridge from Valgorithms/rigmesh-network releases to validate the native L3 TUN bridge.',
            ];
        }

        $res = $selfTestRunner !== null
            ? $selfTestRunner($binaryPath)
            : $this->runTunBridgeSelfTest($binaryPath);
        $passed = (bool) ($res['passed'] ?? false);
        $output = (string) ($res['output'] ?? '');

        return [
            'available' => true,
            'self_test_passed' => $passed,
            'self_test_output' => PrivacySanitizer::sanitizeString($output),
            'os_driver_available' => $osDriverAvailable,
            'provenance' => $passed ? Provenance::Simulated->value : Provenance::Untested->value,
        ];
    }

    /**
     * Benchmark STUN NAT port consistency, direct UDP RTT, blind relay RTT, and MTU-safe IDR burst.
     * Runs on loopback when no external endpoint is passed (labeled public_wan_tested: false).
     *
     * @return array<string, mixed>
     */
    public function benchmarkWanAndRelay(
        ?string $stunServer = null,
        ?string $stunServer2 = null,
        ?string $udpPeer = null,
        ?string $relayUri = null,
        int $samples = 8,
        ?LoopInterface $loop = null,
    ): array {
        $samples = max(1, min(100, $samples));
        $isExternal = ($stunServer !== null && $stunServer !== '')
            || ($udpPeer !== null && $udpPeer !== '')
            || ($relayUri !== null && $relayUri !== '');

        if (!$isExternal) {
            return $this->runLoopbackWanAndRelay($samples, $loop ?? new StreamSelectLoop());
        }

        $activeLoop = $loop ?? new StreamSelectLoop();
        $stunResult = null;
        $natSymmetric = null;
        if ($stunServer !== null && $stunServer !== '') {
            $resolved1 = self::resolveHostPort($stunServer);
            $resolved2 = ($stunServer2 !== null && $stunServer2 !== '') ? self::resolveHostPort($stunServer2) : null;
            $stunCheck = $this->probeStunPair($activeLoop, $resolved1, $resolved2);
            $stunResult = $stunCheck['summary'];
            $natSymmetric = $stunCheck['nat_symmetric_detected'];
        }

        $udpStats = null;
        if ($udpPeer !== null && $udpPeer !== '') {
            $udpStats = $this->probeExternalUdpRtt($activeLoop, self::resolveHostPort($udpPeer), $samples);
        }

        $relayStats = null;
        if ($relayUri !== null && $relayUri !== '') {
            $relayStats = $this->probeExternalRelayRtt($activeLoop, self::resolveHostPort($relayUri), $samples);
        }

        return [
            'public_wan_tested' => true,
            'network_scope' => 'wan',
            'samples' => $samples,
            'stun' => $stunResult,
            'nat_symmetric_detected' => $natSymmetric,
            'direct_udp' => $udpStats,
            'blind_relay' => $relayStats,
            'media_fragment_burst' => null,
            'provenance' => Provenance::Measured->value,
        ];
    }

    /**
     * Execute the full hardware & WAN validation harness and return a sanitized checklist report.
     *
     * @param array{
     *   bench_encoders?: bool,
     *   ffmpeg_output_override?: string|null,
     *   encoder_bench_runner?: callable|null,
     *   hid_bin?: string|null,
     *   live_hid?: bool,
     *   tun_bin?: string|null,
     *   tun_self_test_runner?: callable|null,
     *   stun?: string|null,
     *   stun2?: string|null,
     *   udp_peer?: string|null,
     *   relay?: string|null,
     *   samples?: int,
     *   loop?: LoopInterface|null
     * } $options
     * @return array<string, mixed>
     */
    public function run(array $options = []): array
    {
        $encoders = $this->probeAndBenchmarkEncoders(
            executeRealBench: (bool) ($options['bench_encoders'] ?? false),
            ffmpegOutputOverride: $options['ffmpeg_output_override'] ?? null,
            encoderBenchRunner: $options['encoder_bench_runner'] ?? null,
        );
        $hid = $this->validateHidBridge(
            binaryPath: $options['hid_bin'] ?? null,
            liveSendInput: (bool) ($options['live_hid'] ?? false),
        );
        $tun = $this->validateTunBridge(
            binaryPath: $options['tun_bin'] ?? null,
            selfTestRunner: $options['tun_self_test_runner'] ?? null,
        );
        $wan = $this->benchmarkWanAndRelay(
            stunServer: $options['stun'] ?? null,
            stunServer2: $options['stun2'] ?? null,
            udpPeer: $options['udp_peer'] ?? null,
            relayUri: $options['relay'] ?? null,
            samples: (int) ($options['samples'] ?? 8),
            loop: $options['loop'] ?? null,
        );

        $checklist = [
            [
                'id' => 'php_runtime',
                'label' => 'PHP 8.6 runtime with sodium and sockets extensions',
                'status' => (version_compare(PHP_VERSION, '8.6.0', '>=') && extension_loaded('sodium') && extension_loaded('sockets')) ? 'pass' : 'fail',
                'provenance' => Provenance::Measured->value,
                'notes' => 'PHP ' . PHP_VERSION,
            ],
            [
                'id' => 'video_encoders',
                'label' => 'Hardware video capture/encode benchmark (NVENC/AMF/QSV/VAAPI/libx264)',
                'status' => $encoders['any_encoder_passed'] ? 'pass' : ($encoders['executed_real_bench'] ? 'fail' : 'untested'),
                'provenance' => $encoders['provenance'],
                'notes' => count($encoders['probe']['video_encoders']) . ' encoders detected; pass --bench-encoders for live 720p60 test.',
            ],
            [
                'id' => 'hid_bridge_dry_run',
                'label' => 'Native C11 HID bridge --dry-run --self-test',
                'status' => $hid['dry_run_passed'] ? 'pass' : ($hid['available'] ? 'fail' : 'untested'),
                'provenance' => $hid['dry_run_passed'] ? Provenance::Simulated->value : Provenance::Untested->value,
                'notes' => $hid['available'] ? 'Binary executed in dry-run mode.' : 'Build rigmesh_hid_bridge with CMake first.',
            ],
            [
                'id' => 'hid_bridge_live',
                'label' => 'Live OS desktop input injection (SendInput / uinput) + panic chord',
                'status' => $hid['live_passed'] ? 'pass' : ($hid['live_attempted'] ? 'fail' : 'untested'),
                'provenance' => $hid['live_passed'] ? Provenance::Measured->value : Provenance::Untested->value,
                'notes' => $hid['live_passed'] ? 'Relative +1/-1 pointer nudge + RELEASE_ALL succeeded.' : 'Pass --live-hid on an interactive desktop session.',
            ],
            [
                'id' => 'virtual_gamepad',
                'label' => 'Virtual gamepad driver (ViGEmBus on Windows / uinput on Linux)',
                'status' => 'untested',
                'provenance' => Provenance::Untested->value,
                'notes' => 'Verify ViGEmBus (Windows) or /dev/uinput permissions (Linux) manually with a controller-aware game.',
            ],
            [
                'id' => 'stun_nat_check',
                'label' => 'Public-Internet STUN & Symmetric NAT detection',
                'status' => ($wan['public_wan_tested'] && ($wan['stun'] !== null))
                    ? (($wan['stun']['reachable'] ?? false) ? 'pass' : 'fail')
                    : 'untested',
                'provenance' => ($wan['public_wan_tested'] && ($wan['stun'] !== null))
                    ? Provenance::Measured->value
                    : Provenance::Untested->value,
                'notes' => $wan['public_wan_tested']
                    ? ($wan['stun'] === null
                        ? 'No STUN server provided; pass --stun and --stun2 for NAT detection.'
                        : ($wan['nat_symmetric_detected'] === null
                            ? 'Single STUN endpoint probed.'
                            : ($wan['nat_symmetric_detected']
                                ? 'Symmetric NAT detected; relay fallback required.'
                                : 'Port-consistent NAT mapping observed.')))
                    : 'Loopback only; pass --stun and --stun2 for public NAT detection.',
            ],
            [
                'id' => 'udp_vs_relay',
                'label' => 'Direct UDP vs self-hosted blind relay RTT benchmark',
                'status' => (($wan['direct_udp'] === null) && ($wan['blind_relay'] === null))
                    ? 'untested'
                    : ((($wan['direct_udp']['reachable'] ?? false) || ($wan['blind_relay']['reachable'] ?? false)) ? 'pass' : 'fail'),
                'provenance' => (($wan['direct_udp'] === null) && ($wan['blind_relay'] === null))
                    ? Provenance::Untested->value
                    : $wan['provenance'],
                'notes' => (($wan['direct_udp'] === null) && ($wan['blind_relay'] === null))
                    ? 'Pass --udp-peer or --relay to benchmark live WAN UDP/relay RTT.'
                    : ($wan['public_wan_tested'] ? 'Live WAN probe.' : 'Loopback baseline measured (public_wan_tested=false).'),
            ],
            [
                'id' => 'media_fragment_burst',
                'label' => 'MTU-safe 3200-byte IDR keyframe UDP fragmentation & reassembly',
                'status' => ($wan['media_fragment_burst']['passed'] ?? null) === true ? 'pass' : (($wan['media_fragment_burst'] ?? null) === null ? 'untested' : 'fail'),
                'provenance' => ($wan['media_fragment_burst'] ?? null) === null ? Provenance::Untested->value : Provenance::Measured->value,
                'notes' => ($wan['media_fragment_burst'] ?? null) !== null
                    ? 'Synthetic IDR frame fragmented and reassembled over encrypted UDP.'
                    : 'Run without external WAN overrides for loopback IDR burst test.',
            ],
            [
                'id' => 'tun_bridge_self_test',
                'label' => 'Native C11 TUN bridge --self-test (L3 VPN framing & IP header validation)',
                'status' => $tun['self_test_passed'] ? 'pass' : ($tun['available'] ? 'fail' : 'untested'),
                'provenance' => $tun['self_test_passed'] ? Provenance::Simulated->value : Provenance::Untested->value,
                'notes' => $tun['available']
                    ? ($tun['self_test_passed']
                        ? 'Offline TUN framing self-test passed (live OS TUN creation requires Administrator/CAP_NET_ADMIN).'
                        : 'Native TUN bridge --self-test failed.')
                    : 'Build or download rigmesh_tun_bridge first.',
            ],
        ];

        $report = [
            'schema' => 'rigmesh.validation.report.v1',
            'os_env' => $this->osEnv->value,
            'php_version' => PHP_VERSION,
            'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'encoders' => $encoders,
            'hid_bridge' => $hid,
            'tun_bridge' => $tun,
            'wan' => $wan,
            'checklist' => $checklist,
        ];

        /** @var array<string, mixed> */
        return PrivacySanitizer::sanitizeArray($report);
    }

    /**
     * Resolve a hostname:port into numeric ip:port (leaving numeric IPs untouched) to avoid
     * blocking wmic DNS discovery inside ReactPHP on Windows.
     */
    public static function resolveHostPort(string $hostPort): string
    {
        [$host, $port] = StunCodec::splitHostPort($hostPort);
        if (@inet_pton($host) !== false) {
            return StunCodec::normalizeEndpoint($hostPort);
        }
        $resolved = gethostbyname($host);
        if ($resolved === $host) {
            throw new RuntimeException("Unable to resolve hostname for endpoint (port {$port}).");
        }

        return "{$resolved}:{$port}";
    }

    public static function detectOsEnvironment(): OsEnvironment
    {
        return match (PHP_OS_FAMILY) {
            'Windows' => OsEnvironment::Windows,
            'Darwin' => OsEnvironment::MacOs,
            'Linux' => (is_readable('/proc/version') && stripos((string) file_get_contents('/proc/version'), 'microsoft') !== false)
                ? OsEnvironment::Wsl2
                : OsEnvironment::LinuxNative,
            default => OsEnvironment::Unknown,
        };
    }

    private function detectTunDriverAvailable(?string $binaryPath): bool
    {
        if ($this->osEnv === OsEnvironment::Windows) {
            if ($binaryPath !== null && $binaryPath !== '') {
                $besideBinary = dirname($binaryPath) . DIRECTORY_SEPARATOR . 'wintun.dll';
                if (is_file($besideBinary)) {
                    return true;
                }
            }
            $systemRoot = getenv('SystemRoot');

            return is_string($systemRoot)
                && $systemRoot !== ''
                && is_file(rtrim($systemRoot, "\\/") . '\\System32\\wintun.dll');
        }

        if ($this->osEnv === OsEnvironment::LinuxNative || $this->osEnv === OsEnvironment::Wsl2) {
            return file_exists('/dev/net/tun');
        }

        return false;
    }

    /**
     * @return array{passed: bool, output: string}
     */
    private function runTunBridgeSelfTest(string $binaryPath): array
    {
        $pipes = [];
        $proc = @proc_open(
            [$binaryPath, '--self-test'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        if (!is_resource($proc)) {
            return ['passed' => false, 'output' => 'Failed to execute native TUN bridge binary.'];
        }
        fclose($pipes[0]);
        $out = trim((string) stream_get_contents($pipes[1]));
        $err = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $passed = $code === 0 && str_contains($out, 'self-test OK');
        $combined = ($out !== '' && $err !== '')
            ? "{$out}\n{$err}"
            : ($out !== '' ? $out : $err);

        return ['passed' => $passed, 'output' => $combined];
    }

    /**
     * @return array{passed: bool, elapsed_ms: float, effective_fps: float, error?: string}
     */
    private function runFfmpegEncoderBench(string $encoder): array
    {
        $cmd = [
            'ffmpeg', '-hide_banner', '-loglevel', 'error',
            '-f', 'lavfi', '-i', 'testsrc2=size=1280x720:rate=60',
            '-t', '1',
            '-c:v', $encoder,
            '-f', 'null', '-',
        ];
        $pipes = [];
        $startNs = hrtime(true);
        $proc = @proc_open(
            $cmd,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        if (!is_resource($proc)) {
            return ['passed' => false, 'elapsed_ms' => 0.0, 'effective_fps' => 0.0, 'error' => 'failed to launch ffmpeg'];
        }
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        $err = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $elapsedMs = (hrtime(true) - $startNs) / 1_000_000.0;
        if ($code !== 0) {
            return ['passed' => false, 'elapsed_ms' => $elapsedMs, 'effective_fps' => 0.0, 'error' => $err !== '' ? $err : "exit {$code}"];
        }

        return ['passed' => true, 'elapsed_ms' => $elapsedMs, 'effective_fps' => $elapsedMs > 0.0 ? (60_000.0 / $elapsedMs) : 0.0];
    }

    /**
     * @return array<string, mixed>
     */
    private function runLoopbackWanAndRelay(int $samples, LoopInterface $loop): array
    {
        $hostId = DeviceIdentity::generate();
        $clientId = DeviceIdentity::generate();
        $hostTrust = new TrustStore();
        $hostTrust->trust($clientId->publicKey, 'bench-client', [CapabilityScope::StreamView]);
        $clientTrust = new TrustStore();
        $clientTrust->trust($hostId->publicKey, 'bench-host', [CapabilityScope::StreamView]);

        $reassembler = new FrameReassembler();
        $idrReassembledBytes = 0;

        $udpServer = new UdpTransportServer(
            $hostId,
            $hostTrust,
            static fn (Frame $f): Frame => new Frame(['op' => 'pong'], $f->payload),
            $loop,
            null,
            static function (string $datagram) use ($reassembler, &$idrReassembledBytes): void {
                try {
                    $frame = $reassembler->ingest($datagram, 'h265', 'opus');
                    if ($frame !== null && $frame->isKeyframe) {
                        $idrReassembledBytes = strlen($frame->payload);
                    }
                } catch (Throwable) {
                }
            },
            enableStunResponder: true,
        );
        $udpAddr = $udpServer->listen('127.0.0.1:0');

        $relay = new BlindRelayServer(null, $loop);
        $relayUri = $relay->listen('127.0.0.1:0');
        $relayEndpoint = new RelayPeerEndpoint(
            $relayUri,
            $hostId,
            $hostTrust,
            static fn (Frame $f): Frame => new Frame(['op' => 'pong'], $f->payload),
            3.0,
            $loop,
        );

        $stunClient = new StunClient($loop);
        $udpClient = new UdpTransportClient($udpAddr, $clientId, $clientTrust, 3.0, $loop);
        $relayClient = new RelayedTransportClient($relayUri, $hostId->peerId, $clientId, $clientTrust, 3.0, $loop);

        $stunRtts = [];
        $udpRtts = [];
        $relayRtts = [];
        $idrFragmentsSent = 0;
        $doneCount = 0;

        $checkDone = static function () use (&$doneCount, $udpClient, $relayEndpoint, $udpServer, $relay, $loop): void {
            $doneCount++;
            if ($doneCount >= 3) {
                $udpClient->close();
                $relayEndpoint->close();
                $udpServer->close();
                $relay->close();
                $loop->stop();
            }
        };

        // 1) STUN loopback probes
        $runStun = null;
        $runStun = static function (int $remaining) use (&$runStun, $stunClient, $udpAddr, &$stunRtts, $checkDone): void {
            if ($remaining <= 0) {
                $checkDone();

                return;
            }
            $stunClient->discover($udpAddr, 1.0)->then(
                static function (array $res) use (&$runStun, $remaining, &$stunRtts): void {
                    $stunRtts[] = (float) $res['rtt_ms'];
                    $runStun($remaining - 1);
                },
                static function (Throwable $_) use (&$runStun, $remaining): void {
                    $runStun($remaining - 1);
                },
            );
        };
        $runStun($samples);

        // 2) Encrypted UDP RTT + 3200-byte IDR fragment burst
        $runUdp = null;
        $runUdp = static function (int $remaining) use (&$runUdp, $udpClient, &$udpRtts, &$idrFragmentsSent, $checkDone): void {
            if ($remaining <= 0) {
                $encoder = new SyntheticCaptureEncoder();
                $idr = $encoder->captureVideoFrame(1, (int) (hrtime(true) / 1_000));
                $frags = MediaPacketCodec::fragment($idr, 1170);
                $idrFragmentsSent = count($frags);
                foreach ($frags as $pkt) {
                    $udpClient->sendDatagram($pkt);
                }
                $checkDone();

                return;
            }
            $t0 = hrtime(true);
            $udpClient->sendFrame(new Frame(['op' => 'ping'], 'u'))->then(
                static function () use (&$runUdp, $remaining, $t0, &$udpRtts): void {
                    $udpRtts[] = (hrtime(true) - $t0) / 1_000_000.0;
                    $runUdp($remaining - 1);
                },
                static function (Throwable $_) use (&$runUdp, $remaining): void {
                    $runUdp($remaining - 1);
                },
            );
        };
        $runUdp($samples);

        // 3) Encrypted blind relay RTT probes
        $relayEndpoint->connect()->then(static function () use ($relayClient, $samples, &$relayRtts, $checkDone): void {
            $runRelay = null;
            $runRelay = static function (int $remaining) use (&$runRelay, $relayClient, &$relayRtts, $checkDone): void {
                if ($remaining <= 0) {
                    $checkDone();

                    return;
                }
                $t0 = hrtime(true);
                $relayClient->sendFrame(new Frame(['op' => 'ping'], 'r'))->then(
                    static function () use (&$runRelay, $remaining, $t0, &$relayRtts): void {
                        $relayRtts[] = (hrtime(true) - $t0) / 1_000_000.0;
                        $runRelay($remaining - 1);
                    },
                    static function (Throwable $_) use (&$runRelay, $remaining): void {
                        $runRelay($remaining - 1);
                    },
                );
            };
            $runRelay($samples);
        }, static function (Throwable $_) use ($checkDone): void {
            $checkDone();
        });

        $loop->addTimer(3.0, static function () use ($udpClient, $relayEndpoint, $udpServer, $relay, $loop): void {
            $udpClient->close();
            $relayEndpoint->close();
            $udpServer->close();
            $relay->close();
            $loop->stop();
        });
        $loop->run();

        $stunStats = $stunRtts !== [] ? Stats::summarize($stunRtts) : null;
        $udpStats = $udpRtts !== [] ? Stats::summarize($udpRtts) : null;
        $relayStats = $relayRtts !== [] ? Stats::summarize($relayRtts) : null;

        return [
            'public_wan_tested' => false,
            'network_scope' => 'loopback',
            'samples' => $samples,
            'stun' => [
                'reachable' => $stunRtts !== [],
                'mapped_address' => $stunRtts !== [] ? PrivacySanitizer::REDACTED : null,
                'rtt_ms' => $stunStats,
            ],
            'nat_symmetric_detected' => null,
            'direct_udp' => [
                'reachable' => $udpRtts !== [],
                'packet_loss_percent' => round((($samples - count($udpRtts)) / $samples) * 100.0, 2),
                'rtt_ms' => $udpStats,
            ],
            'blind_relay' => [
                'reachable' => $relayRtts !== [],
                'packet_loss_percent' => round((($samples - count($relayRtts)) / $samples) * 100.0, 2),
                'rtt_ms' => $relayStats,
            ],
            'media_fragment_burst' => [
                'fragments_sent' => $idrFragmentsSent,
                'reassembled_bytes' => $idrReassembledBytes,
                'passed' => $idrFragmentsSent >= 3 && $idrReassembledBytes === 3200,
            ],
            'provenance' => Provenance::Measured->value,
        ];
    }

    /**
     * Probe one or two STUN endpoints from the SAME local UDP port to detect Symmetric NAT.
     *
     * @return array{summary: array<string, mixed>, nat_symmetric_detected: ?bool}
     */
    private function probeStunPair(LoopInterface $loop, string $endpoint1, ?string $endpoint2): array
    {
        $isLoopback = str_starts_with($endpoint1, '127.0.0.1:');
        $bind = $isLoopback ? 'udp://127.0.0.1:0' : 'udp://0.0.0.0:0';
        $errno = 0;
        $errstr = '';
        $resource = @stream_socket_server($bind, $errno, $errstr, STREAM_SERVER_BIND);
        if (!is_resource($resource)) {
            return [
                'summary' => ['reachable' => false, 'mapped_address' => null, 'rtt_ms' => null],
                'nat_symmetric_detected' => null,
            ];
        }

        $socket = new Socket($loop, $resource);
        $tx1 = random_bytes(12);
        $tx2 = $endpoint2 !== null ? random_bytes(12) : null;
        $res1 = null;
        $res2 = null;
        $t1 = hrtime(true);
        $t2 = hrtime(true);
        $rtt1 = null;
        $rtt2 = null;

        $socket->on('message', static function (string $data) use ($tx1, $tx2, $t1, $t2, &$res1, &$res2, &$rtt1, &$rtt2, $socket, $loop): void {
            try {
                $decoded = StunCodec::decode($data);
            } catch (Throwable) {
                return;
            }
            if ($decoded['type'] !== StunCodec::TYPE_BINDING_RESPONSE || $decoded['mapped_port'] === null) {
                return;
            }
            if ($res1 === null && hash_equals($tx1, $decoded['transaction_id'])) {
                $res1 = $decoded;
                $rtt1 = (hrtime(true) - $t1) / 1_000_000.0;
            } elseif ($tx2 !== null && $res2 === null && hash_equals($tx2, $decoded['transaction_id'])) {
                $res2 = $decoded;
                $rtt2 = (hrtime(true) - $t2) / 1_000_000.0;
            }
            if ($res1 !== null && ($tx2 === null || $res2 !== null)) {
                $socket->close();
                $loop->stop();
            }
        });
        $socket->on('error', static function (Throwable $_): void {
        });

        $timer = $loop->addTimer(2.5, static function () use ($socket, $loop): void {
            $socket->close();
            $loop->stop();
        });

        $socket->send(StunCodec::encodeBindingRequest($tx1), $endpoint1);
        if ($endpoint2 !== null && $tx2 !== null) {
            $socket->send(StunCodec::encodeBindingRequest($tx2), $endpoint2);
        }
        $loop->run();
        $loop->cancelTimer($timer);
        $socket->close();

        $natSymmetric = null;
        if ($res1 !== null && $res2 !== null) {
            $natSymmetric = ($res1['mapped_port'] !== $res2['mapped_port'])
                || (($res1['mapped_address'] ?? '') !== ($res2['mapped_address'] ?? ''));
        }

        $rtts = array_values(array_filter([$rtt1, $rtt2], static fn (?float $v): bool => $v !== null));

        return [
            'summary' => [
                'reachable' => $res1 !== null || $res2 !== null,
                'servers_responded' => ($res1 !== null ? 1 : 0) + ($res2 !== null ? 1 : 0),
                'mapped_address' => ($res1 !== null || $res2 !== null) ? PrivacySanitizer::REDACTED : null,
                'rtt_ms' => $rtts !== [] ? Stats::summarize($rtts) : null,
            ],
            'nat_symmetric_detected' => $natSymmetric,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function probeExternalUdpRtt(LoopInterface $loop, string $endpoint, int $samples): array
    {
        $bind = str_starts_with($endpoint, '127.0.0.1:') ? '127.0.0.1:0' : '0.0.0.0:0';
        $client = new UdpTransportClient($endpoint, DeviceIdentity::generate(), new TrustStore(), 1.5, $loop, null, $bind);
        $rtts = [];

        $run = null;
        $run = static function (int $remaining) use (&$run, $client, &$rtts, $loop): void {
            if ($remaining <= 0) {
                $client->close();
                $loop->stop();

                return;
            }
            $client->probeRttMs(1.0)->then(
                static function (float $ms) use (&$run, $remaining, &$rtts): void {
                    $rtts[] = $ms;
                    $run($remaining - 1);
                },
                static function (Throwable $_) use (&$run, $remaining): void {
                    $run($remaining - 1);
                },
            );
        };
        $run($samples);
        $loop->addTimer(max(3.0, $samples * 1.2), static function () use ($client, $loop): void {
            $client->close();
            $loop->stop();
        });
        $loop->run();

        return [
            'reachable' => $rtts !== [],
            'packet_loss_percent' => round((($samples - count($rtts)) / $samples) * 100.0, 2),
            'rtt_ms' => $rtts !== [] ? Stats::summarize($rtts) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function probeExternalRelayRtt(LoopInterface $loop, string $endpoint, int $samples): array
    {
        $connector = new Connector(['dns' => false, 'timeout' => 2.5], $loop);
        $codec = new FrameCodec();
        $rtts = [];

        $run = null;
        $run = static function (int $remaining) use (&$run, $connector, $endpoint, $codec, &$rtts, $loop): void {
            if ($remaining <= 0) {
                $loop->stop();

                return;
            }
            $t0 = hrtime(true);
            $connector->connect($endpoint)->then(
                static function (ConnectionInterface $conn) use (&$run, $remaining, $codec, $t0, &$rtts): void {
                    $buf = '';
                    $done = false;
                    $conn->on('data', static function (string $chunk) use ($conn, &$buf, $codec, $t0, &$rtts, &$done, &$run, $remaining): void {
                        if ($done) {
                            return;
                        }
                        $buf .= $chunk;
                        try {
                            $frames = $codec->drain($buf);
                        } catch (Throwable) {
                            $done = true;
                            $conn->close();
                            $run($remaining - 1);

                            return;
                        }
                        foreach ($frames as $frame) {
                            if (($frame->header['op'] ?? '') === 'relay_challenge') {
                                $done = true;
                                $rtts[] = (hrtime(true) - $t0) / 1_000_000.0;
                                $conn->close();
                                $run($remaining - 1);

                                return;
                            }
                        }
                    });
                    $conn->on('error', static function (Throwable $_) use (&$done, &$run, $remaining): void {
                        if (!$done) {
                            $done = true;
                            $run($remaining - 1);
                        }
                    });
                    $conn->on('close', static function () use (&$done, &$run, $remaining): void {
                        if (!$done) {
                            $done = true;
                            $run($remaining - 1);
                        }
                    });
                },
                static function (Throwable $_) use (&$run, $remaining): void {
                    $run($remaining - 1);
                },
            );
        };
        $run($samples);
        $loop->addTimer(max(4.0, $samples * 3.0), static function () use ($loop): void {
            $loop->stop();
        });
        $loop->run();

        return [
            'reachable' => $rtts !== [],
            'packet_loss_percent' => round((($samples - count($rtts)) / $samples) * 100.0, 2),
            'rtt_ms' => $rtts !== [] ? Stats::summarize($rtts) : null,
        ];
    }
}
