<?php

namespace App\Services\MikroTik;

use App\Contracts\MikroTikClient;
use App\Models\Device;
use App\Models\Router;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Pure PHP MikroTik RouterOS v6 binary API client (ports 8728 TCP / 8729 TLS).
 * Uses PHP stream sockets so it works without ext-sockets.
 */
class RouterOsV6Client implements MikroTikClient
{
    private const CONNECT_TIMEOUT = 5;

    private const STREAM_TIMEOUT = 8;

    public const BLOCK_LIST_NAME = 'netwatch-blocked';

    public const ALLOWED_INTERNET_LIST_NAME = 'ALLOWED-INTERNET';

    public const ISP_PIN_LISTS = [
        'FORCE-GMEDIA',
        'FORCE-ASTINET',
    ];

    public const PROFILE_LISTS = [
        Device::PROFILE_BLOCK_GAME_SOSMED => 'netwatch-block-game-sosmed',
        Device::PROFILE_ONLY_CHAT_GOOGLE => 'netwatch-only-chat-google',
    ];

    public const CATEGORY_LISTS = [
        'game-online' => 'nw-cat-game',
        'streaming' => 'nw-cat-streaming',
        'sosmed' => 'nw-cat-sosmed',
    ];

    public const DNS_BYPASS_LIST_NAME = 'nw-dns-bypass';

    private const PROFILE_JUMP_COMMENTS = [
        Device::PROFILE_BLOCK_GAME_SOSMED => 'netwatch-profile-block-game-sosmed',
        Device::PROFILE_ONLY_CHAT_GOOGLE => 'netwatch-profile-only-chat-google',
    ];

    /** @var array<int, array<string, string>> */
    private array $lastQueueGroups = [];

    /** @var array<int, array<string, string>> */
    private array $lastAllowedComments = [];

    /** @var array<int, resource> */
    private array $readSockets = [];

    /** @var array<int, bool> */
    private array $activeReadSessions = [];

    /**
     * Reuse one authenticated RouterOS read socket across all read commands in a polling cycle.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function withReadSession(Router $router, callable $callback): mixed
    {
        $routerId = (int) $router->id;
        $alreadyOpen = ! empty($this->activeReadSessions[$routerId]);
        $this->activeReadSessions[$routerId] = true;

        try {
            return $callback();
        } finally {
            if (! $alreadyOpen) {
                unset($this->activeReadSessions[$routerId]);
                $this->closeReadSocket($routerId);
            }
        }
    }

    public function testConnection(Router $router, string $mode = 'read'): array
    {
        try {
            $socket = $this->connectAndLogin($router, $mode);
            try {
                $resource = $this->command($socket, '/system/resource/print');
                $identity = $this->command($socket, '/system/identity/print');

                // Verify write privilege lightly without mutating router state.
                if ($mode === 'write') {
                    $this->command($socket, '/queue/simple/print', ['=.proplist=.id,name']);
                }

                return [
                    'ok' => true,
                    'message' => $mode === 'write'
                        ? 'Koneksi API tulis berhasil dan memiliki akses kontrol.'
                        : 'Koneksi API baca berhasil.',
                    'version' => $resource[0]['version'] ?? null,
                    'identity' => $identity[0]['name'] ?? null,
                ];
            } finally {
                fclose($socket);
            }
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    public function fetchResource(Router $router): array
    {
        $rows = $this->run($router, 'read', '/system/resource/print');
        $row = $rows[0] ?? [];

        $totalBytes = (int) ($row['total-memory'] ?? 0);
        $freeBytes = (int) ($row['free-memory'] ?? 0);
        $usedMb = (int) round(max(0, $totalBytes - $freeBytes) / 1048576);
        $totalMb = (int) round($totalBytes / 1048576);

        return [
            'cpu_load' => min(100, max(0, (int) ($row['cpu-load'] ?? 0))),
            'memory_used_mb' => $usedMb,
            'memory_total_mb' => $totalMb,
            'uptime' => (string) ($row['uptime'] ?? '-'),
            'version' => (string) ($row['version'] ?? 'RouterOS v6'),
        ];
    }

    public function fetchInterfaces(Router $router): array
    {
        $rows = $this->run($router, 'read', '/interface/print', [
            '=.proplist=name,rx-byte,tx-byte,running',
        ]);

        return array_values(array_filter(array_map(function (array $row): ?array {
            $name = $row['name'] ?? null;
            if (! $name) {
                return null;
            }

            return [
                'name' => (string) $name,
                'rx_bytes' => max(0, (int) ($row['rx-byte'] ?? 0)),
                'tx_bytes' => max(0, (int) ($row['tx-byte'] ?? 0)),
                'running' => ($row['running'] ?? 'false') === 'true',
            ];
        }, $rows)));
    }

    public function fetchDhcpLeases(Router $router): array
    {
        $rows = $this->run($router, 'read', '/ip/dhcp-server/lease/print', [
            '=.proplist=address,mac-address,host-name,status',
        ]);

        return array_values(array_filter(array_map(function (array $row): ?array {
            $ip = $row['address'] ?? null;
            if (! $ip || ! filter_var($ip, FILTER_VALIDATE_IP)) {
                return null;
            }

            return [
                'ip' => $ip,
                'mac' => isset($row['mac-address']) ? strtoupper((string) $row['mac-address']) : null,
                'hostname' => isset($row['host-name']) && $row['host-name'] !== '' ? (string) $row['host-name'] : null,
                'active' => ($row['status'] ?? '') === 'bound',
            ];
        }, $rows)));
    }

    public function fetchArpEntries(Router $router): array
    {
        $rows = $this->run($router, 'read', '/ip/arp/print', [
            '=.proplist=address,mac-address,complete,invalid,disabled',
        ]);

        return array_values(array_filter(array_map(function (array $row): ?array {
            $ip = $row['address'] ?? null;
            if (! $ip || ! filter_var($ip, FILTER_VALIDATE_IP)) {
                return null;
            }

            $mac = isset($row['mac-address']) && $row['mac-address'] !== ''
                ? strtoupper((string) $row['mac-address'])
                : null;
            $invalid = ($row['invalid'] ?? 'false') === 'true';
            $disabled = ($row['disabled'] ?? 'false') === 'true';
            $complete = array_key_exists('complete', $row)
                ? $row['complete'] === 'true'
                : ($mac !== null && ! $invalid && ! $disabled);

            return [
                'ip' => $ip,
                'mac' => $mac,
                'complete' => $complete,
            ];
        }, $rows)));
    }

    public function fetchSimpleQueues(Router $router): array
    {
        $rows = $this->run($router, 'read', '/queue/simple/print', [
            '=.proplist=name,target,dst,bytes,max-limit,disabled',
        ]);

        $this->lastQueueGroups[(int) ($router->id ?? 0)] = $this->parseSimpleQueueGroupMap($rows);

        return $this->parseSimpleQueueRows($rows);
    }

    /**
     * Return IP -> Simple Queue group name captured during the most recent fetchSimpleQueues() call.
     *
     * @return array<string, string>|null
     */
    public function lastQueueGroups(Router $router): ?array
    {
        return $this->lastQueueGroups[(int) ($router->id ?? 0)] ?? null;
    }

    /**
     * Map explicit host (/32) IP addresses to their active MikroTik Simple Queue group name
     * (e.g. "1.1 VIP & Server", "1.2 Divisi Prioritas", "1.3 WiFi Office"), skipping NetWatch-managed
     * per-device limit queues, local bypass queues (with dst), disabled queues, and /24 subnet catch-alls.
     *
     * @param  array<int, array<string, string>>  $rows
     * @return array<string, string>
     */
    public function parseSimpleQueueGroupMap(array $rows): array
    {
        $map = [];
        foreach ($rows as $row) {
            if (strtolower((string) ($row['disabled'] ?? 'false')) === 'true') {
                continue;
            }

            if (trim((string) ($row['dst'] ?? '')) !== '') {
                continue;
            }

            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '' || str_starts_with(strtolower($name), 'netwatch-')) {
                continue;
            }

            $target = trim((string) ($row['target'] ?? ''));
            if ($target === '') {
                continue;
            }

            foreach (explode(',', $target) as $rawEntry) {
                $entry = trim($rawEntry);
                if ($entry === '') {
                    continue;
                }

                [$targetIp, $prefix] = array_pad(explode('/', $entry), 2, '32');
                $lastOctet = str_contains($targetIp, '.') ? (int) substr($targetIp, strrpos($targetIp, '.') + 1) : -1;

                if (
                    ! filter_var($targetIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                    || $targetIp === '0.0.0.0'
                    || ! ctype_digit((string) $prefix)
                    || (int) $prefix !== 32
                    || $lastOctet === 0
                    || $lastOctet === 255
                ) {
                    continue;
                }

                // Preserve first matching queue name to match RouterOS top-to-bottom Simple Queue precedence.
                if (! isset($map[$targetIp])) {
                    $map[$targetIp] = mb_substr($name, 0, 120);
                }
            }
        }

        return $map;
    }

    /**
     * Parse raw RouterOS /queue/simple/print rows into single-host (/32) device queue metrics.
     *
     * @param  array<int, array<string, string>>  $rows
     * @return array<int, array{name: string, target_ip: string, rx_bytes: int, tx_bytes: int, max_limit_up: ?string, max_limit_down: ?string}>
     */
    public function parseSimpleQueueRows(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            if (strtolower((string) ($row['disabled'] ?? 'false')) === 'true') {
                continue;
            }

            $target = trim((string) ($row['target'] ?? ''));

            // Skip empty or multi-IP group queues (comma-separated targets like PCQ VIP/Server groups)
            // so aggregate group traffic is never falsely attributed to the first IP in the list.
            if ($target === '' || str_contains($target, ',')) {
                continue;
            }

            [$targetIp, $prefix] = array_pad(explode('/', $target), 2, '32');

            // Skip global/subnet/broadcast queues (e.g. 0.0.0.0/0, 192.168.25.0/24) so only host /32 queues map to devices.
            $lastOctet = str_contains($targetIp, '.') ? (int) substr($targetIp, strrpos($targetIp, '.') + 1) : -1;
            if (
                ! filter_var($targetIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                || $targetIp === '0.0.0.0'
                || ! ctype_digit((string) $prefix)
                || (int) $prefix !== 32
                || $lastOctet === 0
                || $lastOctet === 255
            ) {
                continue;
            }

            // RouterOS reports Simple Queue bytes as "upload/download" (tx/rx from client perspective).
            [$txBytes, $rxBytes] = array_pad(explode('/', (string) ($row['bytes'] ?? '0/0')), 2, '0');
            [$maxUp, $maxDown] = array_pad(explode('/', (string) ($row['max-limit'] ?? '/')), 2, null);

            $result[] = [
                'name' => (string) ($row['name'] ?? "queue-{$targetIp}"),
                'target_ip' => $targetIp,
                'rx_bytes' => max(0, (int) $rxBytes),
                'tx_bytes' => max(0, (int) $txBytes),
                'max_limit_up' => $this->normalizeQueueRate($maxUp),
                'max_limit_down' => $this->normalizeQueueRate($maxDown),
            ];
        }

        return $result;
    }

    public function fetchActiveConnections(Router $router, int $limit = 4000): array
    {
        $rows = $this->run($router, 'read', '/ip/firewall/connection/print', [
            '=.proplist=src-address,dst-address,reply-src-address,protocol,orig-bytes,repl-bytes',
        ]);

        return $this->parseActiveConnectionRows($rows, $limit);
    }

    /**
     * Parse and prioritize active connections before slicing so high-traffic WAN sessions
     * and DNS bypass probes are never dropped behind idle/LAN connections.
     *
     * @param  array<int, array<string, string>>  $rows
     * @return array<int, array{src_ip: string, dst_ip: string, dst_port: int, reply_src_ip: ?string, protocol: string, rx_bytes: int, tx_bytes: int}>
     */
    public function parseActiveConnectionRows(array $rows, int $limit = 4000): array
    {
        $max = max(1, $limit);
        $defaultDoh = ['1.1.1.1', '1.0.0.1', '8.8.8.8', '8.8.4.4', '9.9.9.9', '149.112.112.112'];
        $config = Config::getFacadeRoot();
        $configuredDoh = $config instanceof ConfigRepository
            ? $config->get('netwatch.doh_server_ips', $defaultDoh)
            : $defaultDoh;
        $dohIps = is_array($configuredDoh) ? $configuredDoh : $defaultDoh;
        $knownDohIps = array_fill_keys($dohIps, true);

        $dnsProbes = [];
        $wanFlows = [];
        $otherFlows = [];

        foreach ($rows as $row) {
            [$srcIp] = $this->splitAddressPort((string) ($row['src-address'] ?? ''));
            [$dstIp, $dstPort] = $this->splitAddressPort((string) ($row['dst-address'] ?? ''));
            [$replySrcIp] = $this->splitAddressPort((string) ($row['reply-src-address'] ?? ''));

            if (! $srcIp || ! $dstIp) {
                continue;
            }

            $item = [
                'src_ip' => $srcIp,
                'dst_ip' => $dstIp,
                'dst_port' => $dstPort,
                'reply_src_ip' => $replySrcIp ?: null,
                'protocol' => strtolower((string) ($row['protocol'] ?? 'tcp')),
                'tx_bytes' => max(0, (int) ($row['orig-bytes'] ?? 0)),
                'rx_bytes' => max(0, (int) ($row['repl-bytes'] ?? 0)),
            ];

            $isDnsProbe = $dstPort === 53
                || $dstPort === 853
                || ($dstPort === 443 && isset($knownDohIps[$dstIp]));

            if ($isDnsProbe) {
                $dnsProbes[] = $item;

                continue;
            }

            $srcIsPrivate = filter_var($srcIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
            $dstIsPublic = filter_var($dstIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;

            if ($srcIsPrivate && $dstIsPublic) {
                $wanFlows[] = $item;
            } else {
                $otherFlows[] = $item;
            }
        }

        $byBytesDesc = static fn (array $a, array $b): int => ($b['rx_bytes'] + $b['tx_bytes']) <=> ($a['rx_bytes'] + $a['tx_bytes']);
        usort($wanFlows, $byBytesDesc);
        usort($otherFlows, $byBytesDesc);

        return array_slice(array_merge($wanFlows, $dnsProbes, $otherFlows), 0, $max);
    }

    public function fetchDnsCache(Router $router): array
    {
        // RouterOS v6.49+ uses "name,type,data" (no "address" field; requesting unknown proplist fails).
        $rows = $this->run($router, 'read', '/ip/dns/cache/print', [
            '=.proplist=name,type,data',
        ]);

        // Map CNAME target -> original requested alias so CDN A-records resolve back to real app domains (e.g. tiktokcdn.com).
        $cnameReverse = [];
        $ipToDomain = [];

        foreach ($rows as $row) {
            $name = strtolower(trim((string) ($row['name'] ?? '')));
            $data = strtolower(trim((string) ($row['data'] ?? '')));
            $type = strtoupper((string) ($row['type'] ?? ''));

            if ($name === '' || $data === '') {
                continue;
            }

            if ($type === 'CNAME') {
                $cnameReverse[$data] = $name;
            } elseif (filter_var($data, FILTER_VALIDATE_IP)) {
                $ipToDomain[$data] = $name;
            }
        }

        // Walk reverse CNAME chain (max 5 hops) to surface the user-facing domain name.
        foreach ($ipToDomain as $ip => $domain) {
            $hops = 0;
            while (isset($cnameReverse[$domain]) && $hops < 5) {
                $domain = $cnameReverse[$domain];
                $hops++;
            }
            $ipToDomain[$ip] = $domain;
        }

        return $ipToDomain;
    }

    public function fetchFirewallCounters(Router $router): array
    {
        $rows = $this->run($router, 'read', '/ip/firewall/filter/print', [
            '=.proplist=comment,bytes,packets,src-address,dst-address,dst-address-list,dst-port,layer7-protocol,tls-host',
        ]);
        $mangle = $this->run($router, 'read', '/ip/firewall/mangle/print', [
            '=.proplist=comment,bytes,packets,src-address,dst-address,dst-address-list,dst-port,layer7-protocol,tls-host',
        ]);

        $result = [];
        foreach (array_merge($rows, $mangle) as $row) {
            $comment = trim((string) ($row['comment'] ?? ''));
            if ($comment === '' || ! str_starts_with($comment, 'netwatch-')) {
                continue;
            }

            $hasMatcher = filled($row['dst-address-list'] ?? null)
                || filled($row['dst-address'] ?? null)
                || filled($row['dst-port'] ?? null)
                || filled($row['layer7-protocol'] ?? null)
                || filled($row['tls-host'] ?? null);

            $result[] = [
                'comment' => $comment,
                'bytes' => max(0, (int) ($row['bytes'] ?? 0)),
                'packets' => max(0, (int) ($row['packets'] ?? 0)),
                'src_ip' => isset($row['src-address']) && filter_var($row['src-address'], FILTER_VALIDATE_IP) ? $row['src-address'] : null,
                'dst_address' => isset($row['dst-address']) ? (string) $row['dst-address'] : null,
                'has_matcher' => $hasMatcher,
            ];
        }

        return $result;
    }

    public function pingHost(Router $router, string $target, int $count = 4): array
    {
        $this->assertSafeHostOrIp($target);
        $count = max(1, min(10, $count));

        $rows = $this->run($router, 'read', '/ping', [
            '=address='.$target,
            '=count='.(string) $count,
        ]);

        $received = 0;
        $latencies = [];

        foreach ($rows as $row) {
            if (isset($row['received'])) {
                $received = (int) $row['received'];
            } elseif (isset($row['time'])) {
                $received++;
            }

            if (isset($row['time']) && preg_match('/(\d+(?:\.\d+)?)\s*ms/i', (string) $row['time'], $m)) {
                $latencies[] = (float) $m[1];
            } elseif (isset($row['avg-rtt']) && preg_match('/(\d+(?:\.\d+)?)\s*ms/i', (string) $row['avg-rtt'], $m)) {
                $latencies[] = (float) $m[1];
            }
        }

        $loss = (int) round((($count - min($count, $received)) / $count) * 100);
        $avgLatency = count($latencies) > 0 ? round(array_sum($latencies) / count($latencies), 2) : null;

        return [
            'reachable' => $received > 0,
            'latency_ms' => $avgLatency,
            'packet_loss_percent' => max(0, min(100, $loss)),
        ];
    }

    public function setSimpleQueueLimit(Router $router, string $ip, string $queueName, string $maxLimitUp, string $maxLimitDown): void
    {
        $this->assertValidIp($ip);
        $this->assertSafeRate($maxLimitUp);
        $this->assertSafeRate($maxLimitDown);
        $safeName = $this->sanitizeTag($queueName);
        $target = "{$ip}/32";
        $maxLimit = "{$maxLimitUp}/{$maxLimitDown}";

        $socket = $this->connectAndLogin($router, 'write');
        try {
            $allQueues = $this->command($socket, '/queue/simple/print', [
                '=.proplist=.id,name,target,dst,disabled',
            ]);

            $existingId = null;
            $existingIdx = null;
            foreach ($allQueues as $idx => $row) {
                if (($row['name'] ?? '') === $safeName && ! empty($row['.id'])) {
                    $existingId = (string) $row['.id'];
                    $existingIdx = $idx;
                    break;
                }
            }

            $placeBefore = $this->findSimpleQueueInsertBefore($allQueues, $ip);

            if ($existingId !== null) {
                $this->command($socket, '/queue/simple/set', [
                    '=.id='.$existingId,
                    '=target='.$target,
                    '=max-limit='.$maxLimit,
                    '=queue=default/default',
                    '=disabled=no',
                ]);

                // Ensure existing queue sits above subnet/PCQ catch-all queues so packets actually match.
                if ($placeBefore !== null && $existingIdx !== null && $existingIdx > $placeBefore['index']) {
                    $this->command($socket, '/queue/simple/move', [
                        '=numbers='.$existingId,
                        '=destination='.$placeBefore['id'],
                    ]);
                }
            } else {
                $params = [
                    '=name='.$safeName,
                    '=target='.$target,
                    '=max-limit='.$maxLimit,
                    '=queue=default/default',
                    '=comment=Managed by NetWatch',
                ];
                if ($placeBefore !== null) {
                    $params[] = '=place-before='.$placeBefore['id'];
                }
                $this->command($socket, '/queue/simple/add', $params);
            }
        } finally {
            fclose($socket);
        }
    }

    /**
     * Find the first active subnet/catch-all queue covering $ip (excluding local/HO bypass queues with dst)
     * so a per-host /32 queue is placed above PCQ /24 queues instead of silently sitting behind them.
     *
     * @param  array<int, array<string, string>>  $rows
     * @return array{id: string, index: int}|null
     */
    public function findSimpleQueueInsertBefore(array $rows, string $ip): ?array
    {
        foreach ($rows as $idx => $row) {
            if (empty($row['.id']) || strtolower((string) ($row['disabled'] ?? 'false')) === 'true') {
                continue;
            }

            $dst = trim((string) ($row['dst'] ?? ''));
            if ($dst !== '' && $dst !== '0.0.0.0/0') {
                continue;
            }

            $targets = array_filter(array_map('trim', explode(',', (string) ($row['target'] ?? ''))));
            foreach ($targets as $cidr) {
                if ($this->ipMatchesSubnetCidr($ip, $cidr)) {
                    return ['id' => (string) $row['.id'], 'index' => (int) $idx];
                }
            }
        }

        return null;
    }

    private function ipMatchesSubnetCidr(string $ip, string $cidr): bool
    {
        if (! str_contains($cidr, '/')) {
            return false;
        }

        [$network, $prefixStr] = explode('/', $cidr, 2);
        if (! ctype_digit($prefixStr)) {
            return false;
        }

        $prefix = (int) $prefixStr;
        if ($prefix < 0 || $prefix >= 32) {
            return false;
        }

        $ipLong = ip2long($ip);
        $netLong = ip2long($network);
        if ($ipLong === false || $netLong === false) {
            return false;
        }

        if ($prefix === 0) {
            return true;
        }

        $mask = (-1 << (32 - $prefix)) & 0xFFFFFFFF;

        return ($ipLong & $mask) === ($netLong & $mask);
    }

    public function removeSimpleQueue(Router $router, string $queueName): void
    {
        $safeName = $this->sanitizeTag($queueName);
        $socket = $this->connectAndLogin($router, 'write');
        try {
            $existing = $this->command($socket, '/queue/simple/print', [
                '?name='.$safeName,
                '=.proplist=.id',
            ]);

            foreach ($existing as $row) {
                if (! empty($row['.id'])) {
                    $this->command($socket, '/queue/simple/remove', ['=.id='.$row['.id']]);
                }
            }
        } finally {
            fclose($socket);
        }
    }

    public function addBlockedAddress(Router $router, string $ip, string $comment, ?int $durationMinutes = null): void
    {
        $this->assertValidIp($ip);
        $safeComment = $this->sanitizeComment($comment);

        $socket = $this->connectAndLogin($router, 'write');
        try {
            $existing = $this->command($socket, '/ip/firewall/address-list/print', [
                '?list='.self::BLOCK_LIST_NAME,
                '?address='.$ip,
                '=.proplist=.id',
            ]);

            $params = [
                '=list='.self::BLOCK_LIST_NAME,
                '=address='.$ip,
                '=comment='.$safeComment,
            ];

            if ($durationMinutes !== null && $durationMinutes > 0) {
                $params[] = '=timeout='.($durationMinutes * 60).'s';
            }

            if (! empty($existing[0]['.id'])) {
                $this->command($socket, '/ip/firewall/address-list/set', array_merge(
                    ['=.id='.$existing[0]['.id']],
                    $params
                ));
            } else {
                $this->command($socket, '/ip/firewall/address-list/add', $params);
            }
        } finally {
            fclose($socket);
        }
    }

    public function removeBlockedAddress(Router $router, string $ip): void
    {
        $this->removeAddressListEntry($router, self::BLOCK_LIST_NAME, $ip);
    }

    public function removeAllowedInternetAddress(Router $router, string $ip): void
    {
        $this->removeAddressListEntry($router, self::ALLOWED_INTERNET_LIST_NAME, $ip);
    }

    private function removeAddressListEntry(Router $router, string $listName, string $ip): void
    {
        $this->assertValidIp($ip);
        $socket = $this->connectAndLogin($router, 'write');
        try {
            $existing = $this->command($socket, '/ip/firewall/address-list/print', [
                '?list='.$listName,
                '?address='.$ip,
                '=.proplist=.id',
            ]);

            foreach ($existing as $row) {
                if (! empty($row['.id'])) {
                    $this->command($socket, '/ip/firewall/address-list/remove', ['=.id='.$row['.id']]);
                }
            }
        } finally {
            fclose($socket);
        }
    }

    public function setAccessProfileAddress(Router $router, string $ip, string $profile, string $comment): void
    {
        $this->assertValidIp($ip);
        $safeComment = $this->sanitizeComment($comment);
        $targetList = self::PROFILE_LISTS[$profile] ?? null;

        if ($profile !== Device::PROFILE_NORMAL && $targetList === null) {
            throw new InvalidArgumentException("Profil akses tidak dikenal: {$profile}");
        }

        $socket = $this->connectAndLogin($router, 'write');
        try {
            // Verify the router actually has the corresponding firewall jump rule active before assigning a profile.
            if ($targetList !== null) {
                $jumpComment = self::PROFILE_JUMP_COMMENTS[$profile];
                $jumpRules = $this->command($socket, '/ip/firewall/filter/print', [
                    '?comment='.$jumpComment,
                    '=.proplist=.id,disabled',
                ]);
                $hasActiveRule = false;
                foreach ($jumpRules as $rule) {
                    if (($rule['disabled'] ?? 'false') !== 'true') {
                        $hasActiveRule = true;
                        break;
                    }
                }
                if (! $hasActiveRule) {
                    throw new RuntimeException(
                        "Rule firewall profil akses ({$targetList}) belum terpasang atau sedang nonaktif di router {$router->name}."
                    );
                }
            }

            // Ensure IP never sits in two conflicting profile lists at the same time.
            foreach (self::PROFILE_LISTS as $listName) {
                $existing = $this->command($socket, '/ip/firewall/address-list/print', [
                    '?list='.$listName,
                    '?address='.$ip,
                    '=.proplist=.id',
                ]);
                foreach ($existing as $row) {
                    if (! empty($row['.id'])) {
                        $this->command($socket, '/ip/firewall/address-list/remove', ['=.id='.$row['.id']]);
                    }
                }
            }

            if ($targetList !== null) {
                $this->command($socket, '/ip/firewall/address-list/add', [
                    '=list='.$targetList,
                    '=address='.$ip,
                    '=comment='.$safeComment,
                ]);
                // Drop existing public conntrack entries so Fast-accept (>6KB) does not keep pre-existing sessions alive.
                $this->removePublicConnectionsBySrcIp($socket, $ip);
            }
        } finally {
            fclose($socket);
        }
    }

    /**
     * Terminate active public WAN connections for an IP without disrupting LAN/internal traffic.
     *
     * @param  resource  $socket
     */
    protected function removePublicConnectionsBySrcIp($socket, string $ip): void
    {
        $rows = null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $rows = $this->command($socket, '/ip/firewall/connection/print', [
                    '=.proplist=.id,src-address,dst-address',
                ]);
                break;
            } catch (Throwable $e) {
                if ($attempt === 0 && str_contains(strtolower($e->getMessage()), 'no such item')) {
                    continue;
                }

                return;
            }
        }

        if (! is_array($rows)) {
            return;
        }

        foreach ($rows as $row) {
            $id = $row['.id'] ?? '';
            if ($id === '') {
                continue;
            }
            [$srcIp] = $this->splitAddressPort((string) ($row['src-address'] ?? ''));
            if ($srcIp !== $ip) {
                continue;
            }
            [$dstIp] = $this->splitAddressPort((string) ($row['dst-address'] ?? ''));
            if (! $dstIp || filter_var($dstIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                continue;
            }
            try {
                $this->command($socket, '/ip/firewall/connection/remove', ['=.id='.$id]);
            } catch (Throwable) {
                // Connection may already have expired between print and remove.
            }
        }
    }

    public function fetchAddressListIps(Router $router, array $lists): array
    {
        $wanted = array_fill_keys($lists, true);
        $result = [];
        foreach ($lists as $name) {
            $result[$name] = [];
        }

        $rows = $this->run($router, 'read', '/ip/firewall/address-list/print', [
            '=.proplist=list,address,comment,disabled',
        ]);

        $allowedComments = [];
        foreach ($rows as $row) {
            $list = (string) ($row['list'] ?? '');
            if (! isset($wanted[$list]) || strtolower((string) ($row['disabled'] ?? 'false')) === 'true') {
                continue;
            }

            $raw = trim((string) ($row['address'] ?? ''));
            $ip = str_ends_with($raw, '/32') ? substr($raw, 0, -3) : $raw;
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $result[$list][$ip] = true;
                if ($list === self::ALLOWED_INTERNET_LIST_NAME) {
                    $comment = trim((string) ($row['comment'] ?? ''));
                    if ($comment !== '' && ! isset($allowedComments[$ip])) {
                        $allowedComments[$ip] = mb_substr($comment, 0, 120);
                    }
                }
            }
        }

        if (isset($wanted[self::ALLOWED_INTERNET_LIST_NAME])) {
            $this->lastAllowedComments[(int) ($router->id ?? 0)] = $allowedComments;
        }

        return array_map(fn (array $ips) => array_keys($ips), $result);
    }

    /**
     * Return IP -> comment map captured from ALLOWED-INTERNET during the most recent fetchAddressListIps() call.
     *
     * @return array<string, string>|null
     */
    public function lastAllowedComments(Router $router): ?array
    {
        return $this->lastAllowedComments[(int) ($router->id ?? 0)] ?? null;
    }

    /**
     * Read L2 MNDP/CDP/LLDP neighbors so Managed Switches, Routers, and MikroTik APs can be identified accurately.
     *
     * @return array<int, array{ip: string, mac: ?string, identity: ?string, platform: ?string, board: ?string, system_description: ?string}>
     */
    public function fetchNeighbors(Router $router): array
    {
        $rows = $this->run($router, 'read', '/ip/neighbor/print', [
            '=.proplist=address,mac-address,identity,platform,board,system-description',
        ]);

        return $this->parseNeighborRows($rows);
    }

    /**
     * @param  array<int, array<string, string>>  $rows
     * @return array<int, array{ip: string, mac: ?string, identity: ?string, platform: ?string, board: ?string, system_description: ?string}>
     */
    public function parseNeighborRows(array $rows): array
    {
        $seen = [];
        $result = [];

        foreach ($rows as $row) {
            $ip = trim((string) ($row['address'] ?? ''));
            if ($ip === '' || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || isset($seen[$ip])) {
                continue;
            }
            $seen[$ip] = true;

            $mac = trim((string) ($row['mac-address'] ?? ''));
            $identity = trim((string) ($row['identity'] ?? ''));
            $platform = trim((string) ($row['platform'] ?? ''));
            $board = trim((string) ($row['board'] ?? ''));
            $sysDesc = trim((string) ($row['system-description'] ?? ''));

            $result[] = [
                'ip' => $ip,
                'mac' => $mac !== '' ? strtoupper($mac) : null,
                'identity' => $identity !== '' ? mb_substr($identity, 0, 120) : null,
                'platform' => $platform !== '' ? mb_substr($platform, 0, 60) : null,
                'board' => $board !== '' ? mb_substr($board, 0, 80) : null,
                'system_description' => $sysDesc !== '' ? mb_substr(preg_replace('/\s+/', ' ', $sysDesc) ?? $sysDesc, 0, 180) : null,
            ];
        }

        return $result;
    }

    /**
     * @param  array<int, string>  $params
     * @return array<int, array<string, string>>
     */
    protected function run(Router $router, string $mode, string $command, array $params = []): array
    {
        $routerId = (int) $router->id;
        if ($mode === 'read' && ! empty($this->activeReadSessions[$routerId])) {
            $socket = $this->readSockets[$routerId] ?? null;
            if (! is_resource($socket) || feof($socket)) {
                $this->closeReadSocket($routerId);
                $socket = $this->connectAndLogin($router, 'read');
                $this->readSockets[$routerId] = $socket;
            }

            try {
                return $this->command($socket, $command, $params);
            } catch (Throwable $e) {
                // Close on any trap/timeout/EOF so the next sub-collector starts with a clean session.
                $this->closeReadSocket($routerId);
                throw $e;
            }
        }

        $socket = $this->connectAndLogin($router, $mode);
        try {
            return $this->command($socket, $command, $params);
        } finally {
            fclose($socket);
        }
    }

    private function closeReadSocket(int $routerId): void
    {
        if (isset($this->readSockets[$routerId])) {
            if (is_resource($this->readSockets[$routerId])) {
                @fclose($this->readSockets[$routerId]);
            }
            unset($this->readSockets[$routerId]);
        }
    }

    /**
     * @return resource
     */
    protected function connectAndLogin(Router $router, string $mode)
    {
        $username = $mode === 'write' ? $router->write_username : $router->read_username;
        $password = $mode === 'write' ? $router->write_password : $router->read_password;

        if (blank($username) || blank($password)) {
            throw new RuntimeException($mode === 'write'
                ? 'Kredensial API tulis MikroTik belum diatur di Pengaturan Router.'
                : 'Kredensial API baca MikroTik belum diatur di Pengaturan Router.');
        }

        $scheme = $router->use_ssl ? 'ssl' : 'tcp';
        $endpoint = "{$scheme}://{$router->host}:{$router->port}";

        // shortcut: internal RouterOS boxes often use self-signed certificates; enable verify_peer once an internal CA bundle is configured.
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            $endpoint,
            $errno,
            $errstr,
            self::CONNECT_TIMEOUT,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if (! is_resource($socket)) {
            throw new RuntimeException("Router tidak dapat dijangkau di {$router->host}:{$router->port} ({$errstr}).");
        }

        stream_set_timeout($socket, self::STREAM_TIMEOUT);

        // RouterOS v6.43+ plaintext login over encrypted/internal channel.
        $this->writeSentence($socket, [
            '/login',
            '=name='.$username,
            '=password='.$password,
        ]);

        try {
            $reply = $this->readResponse($socket);
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), 'terputus secara tidak terduga')) {
                $localEndpoint = @stream_socket_get_name($socket, false) ?: 'IP server ini';
                $localIp = explode(':', (string) $localEndpoint)[0];
                fclose($socket);
                throw new RuntimeException(
                    "Koneksi port {$router->port} tersambung lalu langsung ditutup MikroTik (EOF). "
                    ."Pastikan di MikroTik (/ip service -> api) kolom 'Available From' mengizinkan IP server ({$localIp}) atau kosongkan, "
                    .'dan cek apakah port tersebut memakai SSL (api-ssl).',
                    previous: $e
                );
            }
            fclose($socket);
            throw $e;
        }

        // Fallback for RouterOS v6 < 6.43 challenge-response login.
        if (isset($reply['done']['ret'])) {
            $challenge = pack('H*', $reply['done']['ret']);
            $hash = '00'.md5("\x00".$password.$challenge);
            $this->writeSentence($socket, [
                '/login',
                '=name='.$username,
                '=response='.$hash,
            ]);
            $this->readResponse($socket);
        }

        return $socket;
    }

    /**
     * @param  resource  $socket
     * @param  array<int, string>  $params
     * @return array<int, array<string, string>>
     */
    protected function command($socket, string $command, array $params = []): array
    {
        $this->writeSentence($socket, array_merge([$command], $params));
        $response = $this->readResponse($socket);

        return $response['rows'];
    }

    /**
     * @param  resource  $socket
     * @param  array<int, string>  $words
     */
    private function writeSentence($socket, array $words): void
    {
        foreach ($words as $word) {
            $this->writeWord($socket, $word);
        }
        $this->writeWord($socket, '');
    }

    /**
     * @param  resource  $socket
     */
    private function writeWord($socket, string $word): void
    {
        $len = strlen($word);
        if ($len < 0x80) {
            $prefix = chr($len);
        } elseif ($len < 0x4000) {
            $prefix = pack('n', $len | 0x8000);
        } elseif ($len < 0x200000) {
            $prefix = chr(($len >> 16) | 0xC0).chr(($len >> 8) & 0xFF).chr($len & 0xFF);
        } elseif ($len < 0x10000000) {
            $prefix = pack('N', $len | 0xE0000000);
        } else {
            $prefix = chr(0xF0).pack('N', $len);
        }

        $payload = $prefix.$word;
        $written = @fwrite($socket, $payload);
        if ($written === false || $written < strlen($payload)) {
            throw new RuntimeException('Gagal mengirim perintah ke API MikroTik.');
        }
    }

    /**
     * @param  resource  $socket
     * @return array{rows: array<int, array<string, string>>, done: array<string, string>}
     */
    private function readResponse($socket): array
    {
        $rows = [];
        $done = [];

        while (true) {
            $sentence = $this->readSentence($socket);
            if ($sentence === []) {
                continue;
            }

            $type = $sentence[0];
            $attrs = [];
            for ($i = 1; $i < count($sentence); $i++) {
                $word = $sentence[$i];
                if (str_starts_with($word, '=')) {
                    $pos = strpos($word, '=', 1);
                    if ($pos !== false) {
                        $attrs[substr($word, 1, $pos - 1)] = substr($word, $pos + 1);
                    }
                }
            }

            if ($type === '!re') {
                $rows[] = $attrs;
            } elseif ($type === '!trap' || $type === '!fatal') {
                $msg = $attrs['message'] ?? 'Perintah ditolak oleh RouterOS.';
                throw new RuntimeException("MikroTik API error: {$msg}");
            } elseif ($type === '!done') {
                $done = $attrs;
                break;
            }
        }

        return ['rows' => $rows, 'done' => $done];
    }

    /**
     * @param  resource  $socket
     * @return array<int, string>
     */
    private function readSentence($socket): array
    {
        $words = [];
        while (true) {
            $word = $this->readWord($socket);
            if ($word === '') {
                return $words;
            }
            $words[] = $word;
        }
    }

    /**
     * @param  resource  $socket
     */
    private function readWord($socket): string
    {
        $first = $this->readExact($socket, 1);
        $byte = ord($first);

        if (($byte & 0x80) === 0x00) {
            $len = $byte;
        } elseif (($byte & 0xC0) === 0x80) {
            $len = (($byte & ~0xC0) << 8) + ord($this->readExact($socket, 1));
        } elseif (($byte & 0xE0) === 0xC0) {
            $b = $this->readExact($socket, 2);
            $len = (($byte & ~0xE0) << 16) + (ord($b[0]) << 8) + ord($b[1]);
        } elseif (($byte & 0xF0) === 0xE0) {
            $b = $this->readExact($socket, 3);
            $len = (($byte & ~0xF0) << 24) + (ord($b[0]) << 16) + (ord($b[1]) << 8) + ord($b[2]);
        } elseif ($byte === 0xF0) {
            $b = unpack('Nlen', $this->readExact($socket, 4));
            $len = (int) $b['len'];
        } else {
            throw new RuntimeException('Header protokol API RouterOS tidak valid.');
        }

        return $len > 0 ? $this->readExact($socket, $len) : '';
    }

    /**
     * @param  resource  $socket
     */
    private function readExact($socket, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = fread($socket, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($socket);
                if (! empty($meta['timed_out'])) {
                    throw new RuntimeException('Koneksi ke MikroTik timeout saat membaca respons.');
                }
                throw new RuntimeException('Koneksi ke MikroTik terputus secara tidak terduga.');
            }
            $data .= $chunk;
        }

        return $data;
    }

    /**
     * @return array{0: ?string, 1: int}
     */
    private function splitAddressPort(string $value): array
    {
        if ($value === '') {
            return [null, 0];
        }

        $lastColon = strrpos($value, ':');
        if ($lastColon !== false) {
            $ip = trim(substr($value, 0, $lastColon), '[]');
            $port = (int) substr($value, $lastColon + 1);
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return [$ip, $port];
            }
        }

        return filter_var($value, FILTER_VALIDATE_IP) ? [$value, 0] : [null, 0];
    }

    private function assertValidIp(string $ip): void
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            throw new InvalidArgumentException("Alamat IP tidak valid: {$ip}");
        }
    }

    private function assertSafeHostOrIp(string $target): void
    {
        if (filter_var($target, FILTER_VALIDATE_IP)) {
            return;
        }
        if (! preg_match('/^[a-zA-Z0-9.-]{1,100}$/', $target)) {
            throw new InvalidArgumentException("Target ping tidak valid: {$target}");
        }
    }

    private function assertSafeRate(string $rate): void
    {
        if (! preg_match('/^\d{1,6}[kMG]?$/', $rate)) {
            throw new InvalidArgumentException("Format batas bandwidth tidak valid: {$rate}");
        }
    }

    private function sanitizeTag(string $value): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9._-]/', '', $value) ?? '';
        if ($clean === '') {
            throw new InvalidArgumentException('Nama queue tidak valid.');
        }

        return substr($clean, 0, 100);
    }

    private function sanitizeComment(string $comment): string
    {
        return substr(preg_replace('/[\r\n\x00-\x1F]+/', ' ', trim($comment)) ?? '', 0, 180);
    }

    /**
     * Convert raw RouterOS bps strings (e.g. "10000000") into compact MikroTik units ("10M").
     */
    private function normalizeQueueRate(?string $raw): ?string
    {
        if ($raw === null || $raw === '' || $raw === '0') {
            return null;
        }

        if (! ctype_digit($raw)) {
            return $raw;
        }

        $bps = (int) $raw;
        if ($bps >= 1_000_000_000 && $bps % 1_000_000_000 === 0) {
            return (int) ($bps / 1_000_000_000).'G';
        }
        if ($bps >= 1_000_000 && $bps % 1_000_000 === 0) {
            return (int) ($bps / 1_000_000).'M';
        }
        if ($bps >= 1_000 && $bps % 1_000 === 0) {
            return (int) ($bps / 1_000).'k';
        }

        return $raw;
    }
}
