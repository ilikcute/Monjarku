<?php

use App\Models\Device;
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
                    'name' => 'disabled-limit',
                    'target' => '192.168.25.188/32',
                    'bytes' => '9000/18000',
                    'max-limit' => '1000000/2000000',
                    'disabled' => 'true',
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
        'params' => ['=.proplist=name,target,dst,bytes,max-limit,disabled'],
    ]);

    expect($client->lastQueueGroups(new Router(['name' => 'MikroTik 236'])))->toBe([
        '192.168.25.28' => '1.1 VIP & Server',
        '192.168.25.38' => '1.1 VIP & Server',
        '192.168.25.50' => '1.1 VIP & Server',
        '192.168.25.18' => '1.2 Divisi Prioritas',
        '192.168.25.37' => '1.2 Divisi Prioritas',
        '192.168.25.20' => '1.3 WiFi Office',
        '192.168.25.49' => '1.3 WiFi Office',
        '192.168.25.53' => '1.3 WiFi Office',
        '192.168.25.99' => 'single-host-no-prefix',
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

it('places per-host /32 simple queues after local bypass queues and before PCQ subnet catch-all queues', function () {
    $client = new RouterOsV6Client;

    $rows = [
        ['.id' => '*1', 'name' => '0. Bypass Lokal 192.168', 'target' => '192.168.48.0/24', 'dst' => '192.168.0.0/16', 'disabled' => 'false'],
        ['.id' => '*2', 'name' => '0. Bypass HO 172.16', 'target' => '192.168.48.0/24', 'dst' => '172.16.0.0/12', 'disabled' => 'false'],
        ['.id' => '*3', 'name' => 'disabled-subnet', 'target' => '192.168.48.0/24', 'dst' => '', 'disabled' => 'true'],
        ['.id' => '*4', 'name' => '1. Total Internet 2-ISP (237)', 'target' => '192.168.48.0/24', 'dst' => '', 'disabled' => 'false'],
        ['.id' => '*5', 'name' => '1.4 Semua Staf Umum (PCQ)', 'target' => '192.168.48.0/24', 'dst' => '', 'disabled' => 'false'],
    ];

    expect($client->findSimpleQueueInsertBefore($rows, '192.168.48.77'))->toBe([
        'id' => '*4',
        'index' => 3,
    ]);

    // IP outside 192.168.48.0/24 returns null unless a broader catch-all (e.g. 0.0.0.0/0) exists.
    expect($client->findSimpleQueueInsertBefore($rows, '10.99.0.5'))->toBeNull();
});

it('prioritizes highest-byte WAN flows and DNS bypass probes before slicing active connections', function () {
    $captured = null;

    $client = new class($captured) extends RouterOsV6Client
    {
        public function __construct(private mixed &$captured) {}

        protected function run(Router $router, string $mode, string $command, array $params = []): array
        {
            $this->captured = compact('mode', 'command', 'params');

            return [
                // Idle LAN-to-LAN flow appearing first in RouterOS output must NOT crowd out active WAN flows.
                ['src-address' => '192.168.25.10:50000', 'dst-address' => '192.168.25.246:445', 'protocol' => 'tcp', 'orig-bytes' => '100', 'repl-bytes' => '200'],
                ['src-address' => '192.168.25.20:51000', 'dst-address' => '142.250.1.1:443', 'protocol' => 'tcp', 'orig-bytes' => '1000', 'repl-bytes' => '5000'],
                ['src-address' => '192.168.25.30:52000', 'dst-address' => '1.1.1.1:853', 'reply-src-address' => '1.1.1.1:853', 'protocol' => 'tcp', 'orig-bytes' => '300', 'repl-bytes' => '400'],
                ['src-address' => '192.168.25.40:53000', 'dst-address' => '36.66.179.217:30001', 'protocol' => 'udp', 'orig-bytes' => '500000', 'repl-bytes' => '9000000'],
            ];
        }
    };

    $conns = $client->fetchActiveConnections(new Router(['name' => 'MikroTik 238']), 3);

    expect($captured['params'])->toBe(['=.proplist=src-address,dst-address,reply-src-address,protocol,orig-bytes,repl-bytes']);
    expect($conns)->toHaveCount(3);
    expect($conns[0]['dst_ip'])->toBe('36.66.179.217'); // Highest-byte WAN flow first
    expect($conns[1]['dst_ip'])->toBe('142.250.1.1');   // Second WAN flow
    expect($conns[2]['dst_port'])->toBe(853);           // DNS probe retained ahead of LAN-to-LAN
    expect($conns[2]['reply_src_ip'])->toBe('1.1.1.1');
});

it('captures ALLOWED-INTERNET comments alongside IPs and parses L2 neighbors cleanly', function () {
    $client = new class extends RouterOsV6Client
    {
        protected function run(Router $router, string $mode, string $command, array $params = []): array
        {
            if ($command === '/ip/firewall/address-list/print') {
                return [
                    ['list' => 'ALLOWED-INTERNET', 'address' => '192.168.125.19', 'comment' => 'RB CEKLIST POS SATPAM', 'disabled' => 'false'],
                    ['list' => 'ALLOWED-INTERNET', 'address' => '192.168.25.50', 'comment' => 'SERVER CABANG', 'disabled' => 'false'],
                    ['list' => 'ALLOWED-INTERNET', 'address' => '192.168.25.99', 'comment' => 'DISABLED ENTRY', 'disabled' => 'true'],
                ];
            }

            return [
                [
                    'address' => '192.168.25.250',
                    'mac-address' => '80:30:e0:62:1d:79',
                    'identity' => 'YOG-IDM-A01-DISTI-03',
                    'platform' => '',
                    'board' => '',
                    'system-description' => 'HP J9776A 2530-24G Switch, revision YA.16.06.0006',
                ],
                [
                    'address' => '192.168.25.175',
                    'mac-address' => '6C:3B:6B:C0:A6:A9',
                    'identity' => 'RB_IPP_YOG',
                    'platform' => 'MikroTik',
                    'board' => 'RB951Ui-2HnD',
                    'system-description' => '',
                ],
                // Neighbor without IPv4 address should be skipped cleanly.
                ['mac-address' => '4C:5E:0C:3E:8E:66', 'identity' => 'NoIpRouter', 'platform' => 'MikroTik'],
            ];
        }
    };

    $router = new Router(['name' => 'MikroTik 236']);
    $router->id = 1;

    $lists = $client->fetchAddressListIps($router, [RouterOsV6Client::ALLOWED_INTERNET_LIST_NAME]);
    expect($lists['ALLOWED-INTERNET'])->toBe(['192.168.125.19', '192.168.25.50']);
    expect($client->lastAllowedComments($router))->toBe([
        '192.168.125.19' => 'RB CEKLIST POS SATPAM',
        '192.168.25.50' => 'SERVER CABANG',
    ]);

    $neighbors = $client->fetchNeighbors($router);
    expect($neighbors)->toHaveCount(2);
    expect($neighbors[0]['ip'])->toBe('192.168.25.250');
    expect($neighbors[0]['mac'])->toBe('80:30:E0:62:1D:79');
    expect($neighbors[0]['identity'])->toBe('YOG-IDM-A01-DISTI-03');
    expect($neighbors[1]['board'])->toBe('RB951Ui-2HnD');
});

it('flushes active public WAN connections while preserving LAN connections when assigning a restrictive access profile', function () {
    $removedIds = [];

    $client = new class($removedIds) extends RouterOsV6Client
    {
        public function __construct(private array &$removedIds) {}

        protected function connectAndLogin(Router $router, string $mode)
        {
            return fopen('php://memory', 'r+');
        }

        protected function command($socket, string $command, array $params = []): array
        {
            if ($command === '/ip/firewall/filter/print') {
                return [['.id' => '*1', 'disabled' => 'false']];
            }
            if ($command === '/ip/firewall/connection/print') {
                return [
                    ['.id' => '*A', 'src-address' => '192.168.125.134:51000', 'dst-address' => '36.91.231.227:443'],
                    ['.id' => '*B', 'src-address' => '192.168.125.134:51001', 'dst-address' => '192.168.25.50:8002'],
                    ['.id' => '*C', 'src-address' => '192.168.125.99:51002', 'dst-address' => '36.91.231.227:443'],
                ];
            }
            if ($command === '/ip/firewall/connection/remove') {
                $this->removedIds[] = $params[0] ?? '';
            }

            return [];
        }
    };

    $client->setAccessProfileAddress(
        new Router(['name' => 'MikroTik 238']),
        '192.168.125.134',
        Device::PROFILE_ONLY_CHAT_GOOGLE,
        'Pola B'
    );

    // Only the public WAN connection of 192.168.125.134 (*A) is flushed; LAN (*B) and other hosts (*C) remain untouched.
    expect($removedIds)->toBe(['=.id=*A']);
});
