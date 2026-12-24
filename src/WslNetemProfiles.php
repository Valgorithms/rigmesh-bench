<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Bench;

use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

/**
 * Generates reproducible WSL2 tc/netem traffic-shaping profiles (explicitly marked simulated + wsl2).
 */
final class WslNetemProfiles
{
    /**
     * @return array<string, array{provenance: string, os_env: string, add_cmd: string, clear_cmd: string}>
     */
    public static function commands(string $interface = 'eth0'): array
    {
        $defs = [
            'wifi_6e_6ghz_strong' => "tc qdisc replace dev {$interface} root netem delay 1.7ms 0.4ms distribution normal",
            'wifi_5ghz_strong' => "tc qdisc replace dev {$interface} root netem delay 3.9ms 1.2ms distribution normal",
            'wifi_5ghz_weak' => "tc qdisc replace dev {$interface} root netem delay 12ms 8ms loss 2%",
            'wifi_24ghz_weak' => "tc qdisc replace dev {$interface} root netem delay 28ms 18ms loss 5%",
            'bluetooth_pan' => "tc qdisc replace dev {$interface} root netem delay 24ms 10ms rate 2100kbit loss 2%",
        ];

        $out = [];
        foreach ($defs as $name => $cmd) {
            $out[$name] = [
                'provenance' => Provenance::Simulated->value,
                'os_env' => OsEnvironment::Wsl2->value,
                'add_cmd' => $cmd,
                'clear_cmd' => "tc qdisc del dev {$interface} root",
            ];
        }

        return $out;
    }
}
