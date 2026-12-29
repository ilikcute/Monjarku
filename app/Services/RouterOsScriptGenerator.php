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

        $trustedDnsLines = collect(config('netwatch.trusted_dns_servers', []))
            ->filter(fn (mixed $ip) => is_string($ip) && filter_var(trim($ip), FILTER_VALIDATE_IP) !== false)
            ->map(fn (string $ip) => '/ip firewall address-list add list=netwatch-trusted-dns address='.trim($ip).' comment="NetWatch Trusted Internal DNS"')
            ->implode("\n");
        $trustedDnsSection = $trustedDnsLines !== ''
            ? $trustedDnsLines
            : '# Tambahkan IP server DNS internal kantor di sini agar tidak terkena DNS redirect loop:'."\n".'# /ip firewall address-list add list=netwatch-trusted-dns address=IP_DNS_INTERNAL comment="NetWatch Trusted Internal DNS"';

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

# 3. Aktifkan DNS Router, paksa DNS port 53 hanya dari LAN (kecuali DNS internal), dan tutup DNS dari WAN (anti Open Resolver)
/ip dns set allow-remote-requests=yes cache-size=8192KiB
{$trustedDnsSection}
/ip firewall filter add chain=input in-interface-list=WAN protocol=udp dst-port=53 action=drop comment="netwatch-drop-wan-dns-udp"
/ip firewall filter add chain=input in-interface-list=WAN protocol=tcp dst-port=53 action=drop comment="netwatch-drop-wan-dns-tcp"
/ip firewall nat add chain=dstnat in-interface-list=LAN protocol=udp dst-port=53 action=redirect to-ports=53 src-address-list=!netwatch-trusted-dns comment="netwatch-dns-redirect-udp"
/ip firewall nat add chain=dstnat in-interface-list=LAN protocol=tcp dst-port=53 action=redirect to-ports=53 src-address-list=!netwatch-trusted-dns comment="netwatch-dns-redirect-tcp"

# 4. Deteksi Bypass DNS (FR-10): DNS Publik, DoT (port 853), & DoH
{$dohLines}

/ip firewall filter add chain=forward in-interface-list=LAN protocol=tcp dst-port=853 action=add-src-to-address-list address-list=nw-dns-bypass address-list-timeout=1h comment="nw-track-bypass-dot"
/ip firewall filter add chain=forward in-interface-list=LAN protocol=tcp dst-port=443 dst-address-list=netwatch-doh-servers action=add-src-to-address-list address-list=nw-dns-bypass address-list-timeout=1h comment="nw-track-bypass-doh"
/ip firewall filter add chain=forward in-interface-list=LAN protocol=udp dst-port=443 dst-address-list=netwatch-doh-servers action=add-src-to-address-list address-list=nw-dns-bypass address-list-timeout=1h comment="nw-track-bypass-doh-udp"
/ip firewall filter add chain=forward protocol=tcp dst-port=853 action=drop comment="netwatch-bypass-dot"
/ip firewall filter add chain=forward protocol=udp dst-port=53 action=passthrough comment="netwatch-bypass-public-dns"
/ip firewall filter add chain=forward protocol=tcp dst-port=443 dst-address-list=netwatch-doh-servers action=passthrough comment="netwatch-bypass-doh"

# 5. Aturan Firewall Drop untuk fitur Blokir Perangkat (FR-13)
/ip firewall filter add chain=forward src-address-list=netwatch-blocked action=drop place-before=0 comment="netwatch-drop-blocked-devices"

# 6. Deteksi Ringan Kategori HTTPS (TLS SNI) untuk Game, Streaming, & Sosmed (aman dengan PCC)
# Hanya memeriksa 6KB pertama (handshake TLS) pada port 443 dan melewati IP Pola B agar CPU router tetap rendah.
/ip firewall connection tracking set tcp-established-timeout=1h tcp-unacked-timeout=30s tcp-max-retrans-timeout=30s
/ip firewall mangle add chain=forward in-interface-list=LAN src-address-list=!netwatch-only-chat-google protocol=tcp dst-port=443 connection-bytes=0-6000 action=jump jump-target=nw-detect-tls comment="nw-detect-tls-gate"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*moonton* action=add-dst-to-address-list address-list=nw-cat-game address-list-timeout=1h passthrough=no comment="nw-tls-game-moonton"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*mobilelegends* action=add-dst-to-address-list address-list=nw-cat-game address-list-timeout=1h passthrough=no comment="nw-tls-game-mlbb"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*garena* action=add-dst-to-address-list address-list=nw-cat-game address-list-timeout=1h passthrough=no comment="nw-tls-game-garena"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*freefire* action=add-dst-to-address-list address-list=nw-cat-game address-list-timeout=1h passthrough=no comment="nw-tls-game-freefire"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*pubgmobile* action=add-dst-to-address-list address-list=nw-cat-game address-list-timeout=1h passthrough=no comment="nw-tls-game-pubg"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*igamecj* action=add-dst-to-address-list address-list=nw-cat-game address-list-timeout=1h passthrough=no comment="nw-tls-game-igamecj"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*proximabeta* action=add-dst-to-address-list address-list=nw-cat-game address-list-timeout=1h passthrough=no comment="nw-tls-game-tencent"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*steam* action=add-dst-to-address-list address-list=nw-cat-game address-list-timeout=1h passthrough=no comment="nw-tls-game-steam"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*roblox* action=add-dst-to-address-list address-list=nw-cat-game address-list-timeout=1h passthrough=no comment="nw-tls-game-roblox"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*riotgames* action=add-dst-to-address-list address-list=nw-cat-game address-list-timeout=1h passthrough=no comment="nw-tls-game-riot"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*hoyoverse* action=add-dst-to-address-list address-list=nw-cat-game address-list-timeout=1h passthrough=no comment="nw-tls-game-hoyo"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*mihoyo* action=add-dst-to-address-list address-list=nw-cat-game address-list-timeout=1h passthrough=no comment="nw-tls-game-mihoyo"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*epicgames* action=add-dst-to-address-list address-list=nw-cat-game address-list-timeout=1h passthrough=no comment="nw-tls-game-epic"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*supercell* action=add-dst-to-address-list address-list=nw-cat-game address-list-timeout=1h passthrough=no comment="nw-tls-game-supercell"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*googlevideo* action=add-dst-to-address-list address-list=nw-cat-streaming address-list-timeout=1h passthrough=no comment="nw-tls-stream-gvideo"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*youtube* action=add-dst-to-address-list address-list=nw-cat-streaming address-list-timeout=1h passthrough=no comment="nw-tls-stream-youtube"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*netflix* action=add-dst-to-address-list address-list=nw-cat-streaming address-list-timeout=1h passthrough=no comment="nw-tls-stream-netflix"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*twitch.tv* action=add-dst-to-address-list address-list=nw-cat-streaming address-list-timeout=1h passthrough=no comment="nw-tls-stream-twitch"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*vidio.com* action=add-dst-to-address-list address-list=nw-cat-streaming address-list-timeout=1h passthrough=no comment="nw-tls-stream-vidio"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*tiktok* action=add-dst-to-address-list address-list=nw-cat-sosmed address-list-timeout=1h passthrough=no comment="nw-tls-sosmed-tiktok"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*byteoversea* action=add-dst-to-address-list address-list=nw-cat-sosmed address-list-timeout=1h passthrough=no comment="nw-tls-sosmed-bytedance"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*instagram* action=add-dst-to-address-list address-list=nw-cat-sosmed address-list-timeout=1h passthrough=no comment="nw-tls-sosmed-ig"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*facebook* action=add-dst-to-address-list address-list=nw-cat-sosmed address-list-timeout=1h passthrough=no comment="nw-tls-sosmed-fb"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*x.com* action=add-dst-to-address-list address-list=nw-cat-sosmed address-list-timeout=1h passthrough=no comment="nw-tls-sosmed-x"
/ip firewall mangle add chain=nw-detect-tls protocol=tcp dst-port=443 tls-host=*threads.net* action=add-dst-to-address-list address-list=nw-cat-sosmed address-list-timeout=1h passthrough=no comment="nw-tls-sosmed-threads"
RSC;
    }
}
