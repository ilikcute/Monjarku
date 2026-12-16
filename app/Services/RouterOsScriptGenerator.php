<?php

namespace App\Services;

use App\Models\Router;

class RouterOsScriptGenerator
{
    /**
     * Generate ready-to-paste MikroTik RouterOS v6 setup script covering:
     * API read/write user separation, DNS redirect, DoT/DoH detection, category counters, and block list.
     */
    public function generate(Router $router, string $serverIp = '192.168.88.250'): string
    {
        $safeServerIp = filter_var($serverIp, FILTER_VALIDATE_IP) ? $serverIp : '192.168.88.250';
        $apiPort = $router->port ?: 8728;
        $serviceName = $router->use_ssl ? 'api-ssl' : 'api';

        $dohLines = collect(config('netwatch.doh_server_ips', ['1.1.1.1', '1.0.0.1', '8.8.8.8', '8.8.4.4', '9.9.9.9', '149.112.112.112']))
            ->map(fn (string $ip) => "/ip firewall address-list add list=netwatch-doh-servers address={$ip} comment=\"NetWatch DoH Resolver\"")
            ->implode("\n");

        return <<<RSC
# ==========================================================
# Script Persiapan MikroTik RouterOS v6 untuk NetWatch
# Router: {$router->name} ({$router->host})
# Ganti PASSWORD_BACA & PASSWORD_TULIS sebelum dijalankan!
# Pastikan interface list LAN & WAN sudah terdaftar di /interface list.
# ==========================================================

# 1. Aktifkan API hanya dari IP server NetWatch
/ip service set {$serviceName} port={$apiPort} address={$safeServerIp}/32 disabled=no

# 2. Buat grup & user API terpisah (Baca vs Tulis)
/user group add name=netwatch-read policy=read,api,test
/user group add name=netwatch-write policy=read,write,api,test
/user add name=nw_read group=netwatch-read password="GANTI_PASSWORD_BACA" address={$safeServerIp}/32 comment="NetWatch Read-Only"
/user add name=nw_write group=netwatch-write password="GANTI_PASSWORD_TULIS" address={$safeServerIp}/32 comment="NetWatch Control Write"

# 3. Aktifkan DNS Router, paksa DNS port 53 hanya dari LAN, dan tutup DNS dari WAN (anti Open Resolver)
/ip dns set allow-remote-requests=yes cache-size=8192KiB
/ip firewall filter add chain=input in-interface-list=WAN protocol=udp dst-port=53 action=drop comment="netwatch-drop-wan-dns-udp"
/ip firewall filter add chain=input in-interface-list=WAN protocol=tcp dst-port=53 action=drop comment="netwatch-drop-wan-dns-tcp"
/ip firewall nat add chain=dstnat in-interface-list=LAN protocol=udp dst-port=53 action=redirect to-ports=53 comment="netwatch-dns-redirect-udp"
/ip firewall nat add chain=dstnat in-interface-list=LAN protocol=tcp dst-port=53 action=redirect to-ports=53 comment="netwatch-dns-redirect-tcp"

# 4. Deteksi Bypass DNS (FR-10): DNS Publik, DoT (port 853), & DoH
{$dohLines}

/ip firewall filter add chain=forward protocol=tcp dst-port=853 action=drop comment="netwatch-bypass-dot"
/ip firewall filter add chain=forward protocol=udp dst-port=53 action=passthrough comment="netwatch-bypass-public-dns"
/ip firewall filter add chain=forward protocol=tcp dst-port=443 dst-address-list=netwatch-doh-servers action=passthrough comment="netwatch-bypass-doh"

# 5. Aturan Firewall Drop untuk fitur Blokir Perangkat (FR-13)
/ip firewall filter add chain=forward src-address-list=netwatch-blocked action=drop place-before=0 comment="netwatch-drop-blocked-devices"

# 6. Kategori Layanan (FR-08)
# Klasifikasi kategori per IP otomatis berjalan dari DNS Cache (#3) + Active Connections.
# (Opsional) Jika ingin menambah counter Mangle manual, WAJIB sertakan filter dst-address-list / dst-port,
# JANGAN gunakan passthrough tanpa filter agar semua traffic tidak terhitung ganda.
# Contoh:
# /ip firewall mangle add chain=forward dst-address-list=list-game action=passthrough comment="netwatch-cat-game"
RSC;
    }
}
