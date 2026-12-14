<?php

use App\Models\Router;
use App\Services\MikroTik\RouterOsV6Client;

it('skips comma-separated multi-IP group queues and subnet queues in fetchSimpleQueues', function () {
    $captured = null;

    $client = new class($captured) extends RouterOsV6Client
    {
        public function __construct(private mixed &$captured) {}

        protected function run(Router $router, string $mode, string $command, array $params = []): array
        {
            $this->captured = compact('mode', 'command', 'params');

            return [
                [
                    'name' => '1. Total Internet 2-ISP (236)',
                    'target' => '192.168.25.0/24',
                    'bytes' => '500000000/2000000000',
                    'max-limit' => '50000000/180000000',
                ],
                [
                    'name' => '1.1 VIP & Server',
                    'target' => '192.168.25.28/32,192.168.25.38/32,192.168.25.50/32',
                    'bytes' => '120000000/980000000',
                    'max-limit' => '45000000/160000000',
                ],
                [
                    'name' => '1.2 Divisi Prioritas',
                    'target' => '192.168.25.18/32, 192.168.25.37/32',
                    'bytes' => '90000000/450000000',
                    'max-limit' => '40000000/140000000',
                ],
                [
                    'name' => '1.3 WiFi Office',
                    'target' => '192.168.25.20/32,192.168.25.49/32,192.168.25.53/32',
                    'bytes' => '25000000/110000000',
                    'max-limit' => '15000000/40000000',
                ],
                [
                    'name' => 'netwatch-192.168.25.176',
                    'target' => '192.168.25.176/32',
                    'bytes' => '123456/654321',
                    'max-limit' => '3000000/10000000',
                ],
                [
                    'name' => 'single-host-no-prefix',
                    'target' => '192.168.25.99',
                    'bytes' => '1000/2000',
                    'max-limit' => '0/0',
                ],
            ];
        }
    };

    $queues = $client->fetchSimpleQueues(new Router(['name' => 'MikroTik 236']));

    expect($captured)->toBe([
        'mode' => 'read',
        'command' => '/queue/simple/print',
        'params' => ['=.proplist=name,target,bytes,max-limit'],
    ]);

    expect($queues)->toHaveCount(2);
    expect($queues[0])->toBe([
        'name' => 'netwatch-192.168.25.176',
        'target_ip' => '192.168.25.176',
        'rx_bytes' => 654321,
        'tx_bytes' => 123456,
        'max_limit_up' => '3M',
        'max_limit_down' => '10M',
    ]);
    expect($queues[1])->toBe([
        'name' => 'single-host-no-prefix',
        'target_ip' => '192.168.25.99',
        'rx_bytes' => 2000,
        'tx_bytes' => 1000,
        'max_limit_up' => null,
        'max_limit_down' => null,
    ]);
});

it('ignores invalid, empty, network, broadcast, and non-32 targets in parseSimpleQueueRows', function () {
    $client = new RouterOsV6Client;

    $parsed = $client->parseSimpleQueueRows([
        ['name' => 'empty-target', 'target' => '', 'bytes' => '10/20', 'max-limit' => '1M/2M'],
        ['name' => 'global-all', 'target' => '0.0.0.0/0', 'bytes' => '10/20', 'max-limit' => '0/0'],
        ['name' => 'network-addr', 'target' => '192.168.25.0/32', 'bytes' => '10/20', 'max-limit' => '0/0'],
        ['name' => 'broadcast-addr', 'target' => '192.168.25.255/32', 'bytes' => '10/20', 'max-limit' => '0/0'],
        ['name' => 'non-32-cidr', 'target' => '192.168.25.10/30', 'bytes' => '10/20', 'max-limit' => '0/0'],
        ['name' => 'invalid-prefix', 'target' => '192.168.25.10/abc', 'bytes' => '10/20', 'max-limit' => '0/0'],
        ['name' => 'trailing-comma-group', 'target' => '192.168.25.10/32,', 'bytes' => '10/20', 'max-limit' => '0/0'],
        ['name' => 'valid-host', 'target' => '192.168.25.40/32', 'bytes' => '512/1024', 'max-limit' => '512k/2M'],
    ]);

    expect($parsed)->toHaveCount(1);
    expect($parsed[0]['target_ip'])->toBe('192.168.25.40');
    expect($parsed[0]['rx_bytes'])->toBe(1024);
    expect($parsed[0]['tx_bytes'])->toBe(512);
    expect($parsed[0]['max_limit_up'])->toBe('512k');
    expect($parsed[0]['max_limit_down'])->toBe('2M');
});