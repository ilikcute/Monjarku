<?php

namespace App\Contracts;

use App\Models\Router;

interface MikroTikClient
{
    /**
     * Test connectivity and permissions for read or write credentials.
     *
     * @return array{ok: bool, message: string, version?: string, identity?: string}
     */
    public function testConnection(Router $router, string $mode = 'read'): array;

    /**
     * @return array{cpu_load: int, memory_used_mb: int, memory_total_mb: int, uptime: string, version: string}
     */
    public function fetchResource(Router $router): array;

    /**
     * @return array<int, array{name: string, rx_bytes: int, tx_bytes: int, running: bool}>
     */
    public function fetchInterfaces(Router $router): array;

    /**
     * @return array<int, array{ip: string, mac: ?string, hostname: ?string, active: bool}>
     */
    public function fetchDhcpLeases(Router $router): array;

    /**
     * @return array<int, array{ip: string, mac: ?string, complete: bool}>
     */
    public function fetchArpEntries(Router $router): array;

    /**
     * @return array<int, array{name: string, target_ip: string, rx_bytes: int, tx_bytes: int, max_limit_up: ?string, max_limit_down: ?string}>
     */
    public function fetchSimpleQueues(Router $router): array;

    /**
     * @return array<int, array{src_ip: string, dst_ip: string, dst_port: int, reply_src_ip?: ?string, protocol: string, rx_bytes: int, tx_bytes: int, tls_host?: ?string}>
     */
    public function fetchActiveConnections(Router $router, int $limit = 4000): array;

    /**
     * Map destination IP address -> domain name from RouterOS DNS cache.
     *
     * @return array<string, string>
     */
    public function fetchDnsCache(Router $router): array;

    /**
     * Firewall mangle/filter counters used for category traffic & DNS bypass detection.
     *
     * @return array<int, array{comment: string, bytes: int, packets: int, src_ip: ?string, dst_address: ?string}>
     */
    public function fetchFirewallCounters(Router $router): array;

    /**
     * @return array{reachable: bool, latency_ms: ?float, packet_loss_percent: int}
     */
    public function pingHost(Router $router, string $target, int $count = 4): array;

    public function setSimpleQueueLimit(Router $router, string $ip, string $queueName, string $maxLimitUp, string $maxLimitDown): void;

    public function removeSimpleQueue(Router $router, string $queueName): void;

    public function addBlockedAddress(Router $router, string $ip, string $comment, ?int $durationMinutes = null): void;

    public function removeBlockedAddress(Router $router, string $ip): void;

    public function removeAllowedInternetAddress(Router $router, string $ip): void;

    public function setAccessProfileAddress(Router $router, string $ip, string $profile, string $comment): void;

    /**
     * Fetch active IPv4 addresses belonging to specific firewall address-lists for two-way state sync.
     *
     * @param  array<int, string>  $lists
     * @return array<string, array<int, string>>
     */
    public function fetchAddressListIps(Router $router, array $lists): array;
}
