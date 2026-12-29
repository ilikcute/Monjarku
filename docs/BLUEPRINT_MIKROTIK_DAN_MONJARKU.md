# Blueprint Infrastruktur MikroTik (236, 237, 238) & Aplikasi Monjarku (NetWatch)

> **Versi Dokumen:** 1.0 — Diperbarui berdasarkan konfigurasi live **17 Desember 2026**
> **Tujuan Dokumen:** Menjadi buku panduan lengkap sekaligus **blueprint teknis** bagi siapa saja — mulai dari **orang awam IT/manajemen**, **teknisi jaringan**, hingga **programmer** yang kelak merawat, menambah router, atau mengembangkan fitur baru di Monjarku.
> **Catatan Keamanan:** Dokumen ini sengaja **tidak memuat password, token Telegram, maupun kunci API**. Semua kredensial tersimpan terenkripsi di database aplikasi atau file `.env` server.

---

## Daftar Isi

1. [Gambaran Besar (Untuk Orang Awam)](#1-gambaran-besar-untuk-orang-awam)
2. [Kamus Istilah Sederhana (Glosarium)](#2-kamus-istilah-sederhana-glosarium)
3. [Topologi Jaringan Kantor & Posisi 3 MikroTik](#3-topologi-jaringan-kantor--posisi-3-mikrotik)
4. [Dokumentasi Detail Konfigurasi MikroTik 236, 237, dan 238](#4-dokumentasi-detail-konfigurasi-mikrotik-236-237-dan-238)
   - [4.1 Identitas, Hardware & Pembagian Subnet](#41-identitas-hardware--pembagian-subnet)
   - [4.2 Load Balance, Failover & Recursive Routing](#42-load-balance-failover--recursive-routing)
   - [4.3 Manajemen Bandwidth: Simple Queue Parent–Child & PCQ](#43-manajemen-bandwidth-simple-queue-parentchild--pcq)
   - [4.4 Keamanan Firewall: Chain Input & Chain Forward](#44-keamanan-firewall-chain-input--chain-forward)
   - [4.5 Sistem Pembatasan Aplikasi: Pola A & Pola B](#45-sistem-pembatasan-aplikasi-pola-a--pola-b)
   - [4.6 NAT, Redirect DNS & Deteksi Kategori TLS-SNI (Mangle)](#46-nat-redirect-dns--deteksi-kategori-tls-sni-mangle)
   - [4.7 Pengamanan Akses Manajemen Router (Service Whitelist)](#47-pengamanan-akses-manajemen-router-service-whitelist)
   - [4.8 Daftar Address-List Penting & Fungsinya](#48-daftar-address-list-penting--fungsinya)
5. [Arsitektur & Cara Kerja Program Monjarku (NetWatch)](#5-arsitektur--cara-kerja-program-monjarku-netwatch)
   - [5.1 Teknologi yang Digunakan](#51-teknologi-yang-digunakan)
   - [5.2 Peta Struktur Folder & File Kunci](#52-peta-struktur-folder--file-kunci)
   - [5.3 Alur Kerja Otomatis Setiap 1 Menit (Siklus Polling)](#53-alur-kerja-otomatis-setiap-1-menit-siklus-polling)
   - [5.4 Bagaimana Monjarku Mengenali Domain / Website (6 Lapis)](#54-bagaimana-monjarku-mengenali-domain--website-6-lapis)
   - [5.5 Bagaimana Monjarku Menghitung Bandwidth & Sesi Akurat](#55-bagaimana-monjarku-menghitung-bandwidth--sesi-akurat)
   - [5.6 Bagaimana Monjarku Mengenali Jenis Perangkat (4 Prioritas)](#56-bagaimana-monjarku-mengenali-jenis-perangkat-4-prioritas)
   - [5.7 Alur Kontrol 2-Arah (Monjarku ↔ MikroTik) & Hak Akses (RBAC)](#57-alur-kontrol-2-arah-monjarku--mikrotik--hak-akses-rbac)
   - [5.8 Audit Duplikat IP Lintas Router (Kebijakan 1 IP = 1 Router)](#58-audit-duplikat-ip-lintas-router-kebijakan-1-ip--1-router)
   - [5.9 Scheduler Otomatis, Agregasi Data, Retensi & Alert Telegram](#59-scheduler-otomatis-agregasi-data-retensi--alert-telegram)
6. [Struktur Database Monjarku (ERD & Fungsi Setiap Tabel)](#6-struktur-database-monjarku-erd--fungsi-setiap-tabel)
7. [Daftar Lengkap Fitur & Menu Web Monjarku](#7-daftar-lengkap-fitur--menu-web-monjarku)
8. [Panduan Operasional, Deploy Server & Troubleshooting](#8-panduan-operasional-deploy-server--troubleshooting)
9. [Blueprint Pengembangan & Skalabilitas Masa Depan](#9-blueprint-pengembangan--skalabilitas-masa-depan)
   - [9.1 Cara Menambah Router ke-4 / Cabang Baru](#91-cara-menambah-router-ke-4--cabang-baru)
   - [9.2 Cara Menambah Fitur Baru Tanpa Merusak Pola Kode](#92-cara-menambah-fitur-baru-tanpa-merusak-pola-kode)
   - [9.3 Rencana Skalabilitas Jika Router Bertambah (>10–20 Router)](#93-rencana-skalabilitas-jika-router-bertambah-1020-router)
   - [9.4 Backlog Rekomendasi Peningkatan Berikutnya](#94-backlog-rekomendasi-peningkatan-berikutnya)

---

## 1. Gambaran Besar (Untuk Orang Awam)

Bayangkan kantor memiliki **3 pintu gerbang utama menuju internet**, yaitu **MikroTik 236**, **MikroTik 237**, dan **MikroTik 238**. Setiap pintu gerbang bertugas melayani satu gedung/kelompok jaringan karyawan dan terhubung ke **2 jalur internet (ISP)** sekaligus — jadi kalau satu ISP putus, internet otomatis pindah ke ISP cadangan tanpa perlu mencabut kabel.

Di setiap pintu gerbang tersebut, kita memasang 4 aturan kerja otomatis:
1. **Buku Tamu Ketat (Whitelist `ALLOWED-INTERNET`):** Hanya komputer/perangkat yang IP-nya sudah didaftarkan oleh tim IT yang boleh keluar ke internet. Perangkat asing/tamu yang mencolok kabel atau dapat IP sembarangan otomatis ditolak ke internet (tapi jaringan lokal kantor tetap aman).
2. **Pembagi Jalur Adil (Simple Queue + PCQ):** Agar satu orang yang sedang mengunduh file besar tidak membuat satu kantor lemot. Pejabat/VIP & Server mendapat jalur cepat prioritas, sedangkan staf umum berbagi kecepatan secara adil dan otomatis.
3. **Aturan Penggunaan Aplikasi (Pola A & Pola B):**
   - **Pola A:** Boleh kerja & buka web bebas, tetapi **Game Online, YouTube, TikTok, Instagram, dan Facebook diblokir**.
   - **Pola B:** Sangat ketat — hanya boleh **WhatsApp, Telegram, Google (tanpa YouTube), dan situs kerja tertentu** (iLovePDF, IndoPaket, Indomaret, Shopee Help). Semua situs lain diblokir.
4. **Penjaga Keamanan:** Memblokir akses ilegal dari luar internet, memblokir penyebaran virus ransomware (port SMB), dan mencegah karyawan diam-diam melewati pemantauan DNS.

Lalu, **apa tugas program web Monjarku (NetWatch)?**
Bayangkan Monjarku sebagai **Ruang Kontrol CCTV & Dasbor Otomatis** yang berjalan di server lokal (`192.168.25.50:8002`):
- **Setiap 1 menit sekali**, Monjarku "bertanya" ke ketiga MikroTik: *berapa pemakaian internet sekarang, siapa saja yang online, buka domain apa, ISP sehat atau putus, ada IP duplikat di dua router atau tidak?*
- Semua jawaban disimpan ke database menjadi **grafik real-time**, **daftar perangkat**, **riwayat aktivitas**, **laporan PDF/Excel**, dan **notifikasi otomatis ke Telegram** jika ada masalah.
- Lewat web Monjarku, Admin cukup klik tombol (tanpa harus membuka Winbox satu per satu) untuk **membatasi kecepatan**, **memasang Pola A/B**, **memblokir perangkat bermasalah**, atau **membersihkan IP yang dobel di dua router**, dan semua aksi tercatat permanen di **Audit Log**.

---

## 2. Kamus Istilah Sederhana (Glosarium)

| Istilah | Arti Sederhana untuk Orang Awam |
| :--- | :--- |
| **Router (MikroTik)** | Perangkat pengatur lalu lintas data antara jaringan lokal kantor (LAN) dan internet (WAN). |
| **LAN & WAN** | **LAN** = jaringan dalam kantor; **WAN** = jalur keluar menuju internet (ISP seperti Indibiz, Starlink, GMedia, Astinet). |
| **Subnet** | Kelompok alamat IP. Contoh: `192.168.25.0/24` berarti alamat IP dari `.1` sampai `.254` milik grup Office 236. |
| **Load Balance (PCC)** | Teknik membagi beban lalu lintas internet ke 2 ISP secara bersamaan agar tidak menumpuk di satu ISP saja. |
| **Failover (Recursive Routing)** | Sistem pengecekan otomatis ke alamat luar (seperti `1.0.0.1` / `8.8.4.4` / `9.9.9.9`). Jika ISP utama putus walau modem masih menyala, router otomatis memindahkan semua trafik ke ISP cadangan dalam hitungan detik. |
| **Firewall (Input & Forward)** | Satpam router. **Input** memeriksa paket yang ditujukan *ke router itu sendiri* (mis. login Winbox/VPN). **Forward** memeriksa paket yang *lewat melintasi router* (mis. karyawan membuka internet). |
| **Address-List** | Daftar kelompok IP di MikroTik (mis. `ALLOWED-INTERNET`, `netwatch-blocked`, `netwatch-only-chat-google`). Cukup masukkan IP ke daftar ini, aturan firewall langsung berlaku. |
| **Simple Queue & Parent–Child** | Pembatas kecepatan internet. **Parent** adalah total jatah seluruh grup, **Child** adalah sub-grup di bawahnya (VIP, Prioritas, WiFi, Staf Umum) yang bisa saling pinjam bandwidth jika grup lain sedang sepi. |
| **PCQ (Per Connection Queue)** | Pembagi bandwidth otomatis secara adil per IP. Jika 1 orang online ia bisa dapat penuh (mis. 10 Mbps); jika 20 orang online bersamaan, jatah otomatis dibagi merata. |
| **DNS & DNS Bypass (DoH/DoT)** | **DNS** adalah "buku telepon internet" yang menerjemahkan nama situs (mis. `google.com`) ke alamat IP. **Bypass DNS** adalah upaya HP/browser memakai DNS luar terenkripsi (DoH/DoT) sehingga tidak tercatat di buku telepon router. |
| **TLS-SNI (`tls-host`)** | Nama tujuan website yang terlihat pada tahap perkenalan awal koneksi HTTPS. MikroTik memakainya untuk mengenali/memblokir situs (seperti YouTube/TikTok) tanpa membuka isi data pribadi. |
| **Polling** | Proses program Monjarku mengambil data terbaru dari MikroTik secara berkala (otomatis setiap 1 menit). |
| **API Read & API Write** | Dua akun terpisah di MikroTik untuk Monjarku: akun **Read** hanya boleh membaca data (aman), akun **Write** khusus dipakai saat Admin menekan tombol kontrol (limit/blokir/ubah profil). |
| **LLDP / MNDP (Neighbor)** | Sinyal "perkenalan" otomatis antar perangkat jaringan (Switch, Router, AP) dalam satu jalur kabel sehingga MikroTik tahu model perangkat tetangganya (mis. `HP 2530-24G Switch`). |
| **RBAC** | Pembagian hak akses pengguna web Monjarku: **Admin Jaringan** (akses penuh) dan **Teknisi** (pantau + blokir darurat sementara). |

---

## 3. Topologi Jaringan Kantor & Posisi 3 MikroTik

Seluruh komputer dan Access Point kantor tidak terhubung langsung ke 3 MikroTik internet, melainkan melewati **Switch Distribusi & Core Router Layer 3 (`Cascade-YOG`)** terlebih dahulu. Baru setelah itu lalu lintas internet diarahkan ke salah satu dari 3 MikroTik internet sesuai subnet masing-masing.

```mermaid
flowchart TD
    subgraph ClientLAN["Perangkat Kantor (Belakang Core Switch L3)"]
        S25["Subnet Office 192.168.25.0/24\n(PC Staf, Server, VIP, WiFi Office)"]
        S48["Subnet DC 192.168.48.0/24\n(PC DC, Server IIS, WiFi DC)"]
        S125["Subnet FAD/Dev 192.168.125.0/24\n(PC FAD/Dev, CCTV, Pos Satpam)"]
        DNS["DNS Internal Kantor\n192.168.25.246 & 192.168.25.237"]
        MON["Server Web Monjarku\n192.168.25.50:8002"]
    end

    CORE["Core Router & Switch L3\nCascade-YOG (CCR1036 - 172.31.253.225)\nSW_CASCADE_YOG (HPE 1920-24G)\nYOG-IDM-A01-DISTI-03 (HP 2530-24G)"]

    S25 --> CORE
    S48 --> CORE
    S125 --> CORE
    DNS --> CORE

    subgraph Routers["3 Router Internet MikroTik (RouterOS v6.49.24)"]
        R236["MikroTik 236\n172.31.253.236\nRB1100AHx4 (4 Core, 1 GB RAM)"]
        R237["MikroTik 237\n172.31.253.237\nRB1100Hx2 (2 Core, 1 GB RAM)"]
        R238["MikroTik 238\n172.31.253.238\nRB1100Hx2 (2 Core, 1 GB RAM)"]
    end

    CORE -- "ether12 / ether3-Lokal" --> R236
    CORE -- "ether12 / ether3-Lokal" --> R237
    CORE -- "ether12 / ether3-Lokal" --> R238

    MON -. "API Read/Write Port 8728 (tiap 60 dtk)" .-> R236
    MON -. "API Read/Write Port 8728 (tiap 60 dtk)" .-> R237
    MON -. "API Read/Write Port 8728 (tiap 60 dtk)" .-> R238

    R236 --> ISP236["ISP 1: Starlink (ether7)\nISP 2: GMedia (GMEDIA)\nTotal Kapasitas: 180 Mbps"]
    R237 --> ISP237["ISP 1: Indibiz 100M (ether9)\nISP 2: Indibiz LMDC (ether2)\nTotal Kapasitas: 150 Mbps"]
    R238 --> ISP238["ISP 1: Indibiz 150M (ether9)\nISP 2: Astinet 10M Dedicated (ether5)\nTotal Kapasitas: 160 Mbps"]
```

> [!IMPORTANT]
> **Implikasi Penting Topologi Layer 3:**
> Karena klien berada di belakang `Cascade-YOG` (routing Layer 3), **MAC address asli PC/HP klien dan tabel DHCP tidak sampai ke MikroTik 236, 237, atau 238** (DHCP lease di 3 router ini = 0, ARP hanya 3–4 entri gateway/next-hop). Oleh karena itu, Monjarku mengidentifikasi perangkat melalui gabungan **koneksi aktif, Simple Queue, comment `ALLOWED-INTERNET`, Neighbor LLDP/MNDP, dan sidik jari domain** — bukan bergantung pada ARP/DHCP lokal.

---

## 4. Dokumentasi Detail Konfigurasi MikroTik 236, 237, dan 238

### 4.1 Identitas, Hardware & Pembagian Subnet

| Parameter | MikroTik 236 | MikroTik 237 | MikroTik 238 |
| :--- | :--- | :--- | :--- |
| **Identity RouterOS** | `internet_Office_Yog_236` | `internet_Office_Yog_237` | `internet_Office_Yog_238` |
| **IP Manajemen (ether12)** | `172.31.253.236/27` | `172.31.253.237/27` | `172.31.253.238/27` |
| **Model Hardware** | RB1100AHx4 Dude Edition (4 Core, 1 GB RAM) | RB1100Hx2 (2 Core, 1 GB RAM) | RB1100Hx2 (2 Core, 1 GB RAM) |
| **Versi RouterOS** | `6.49.24 (long-term)` | `6.49.24 (long-term)` | `6.49.24 (long-term)` |
| **Subnet Utama Dilayani** | `192.168.25.0/24` (Office) | `192.168.48.0/24` (DC / Gudang) | `192.168.125.0/24` (FAD / Dev / Ops) |
| **Interface List `LAN`** | `ether3-Lokal`, `ether12` | `ether3-Lokal`, `ether12` | `ether3-Lokal`, `ether12` |
| **Interface List `WAN`** | `ether7-STARLINK`, `GMEDIA`, `ether1-GMEDIA`, `ether8`, `ether9` | `ether9_INDIBIZ100MB`, `ether2-2_INDIBIZ_LMDC`, `ether6` | `ether9-INDIBIZ_150MBPS`, `ether5-5_ASTINETN 10 DEDICATED` |
| **ISP Aktif & Kapasitas** | Starlink (`192.168.1.2/24`) + GMedia (`202.46.148.102/32`) — **180 Mbps** | Indibiz 100M (`192.168.10.2/24`) + Indibiz LMDC (`192.168.30.2/24`) — **150 Mbps** | Indibiz 150M (`192.168.15.5/24`) + Astinet 10M Dedicated (`36.91.77.143/24`) — **160 Mbps** |
| **DNS Server Router** | `192.168.25.246, 192.168.25.237` (`allow-remote-requests=yes`, cache `8192 KiB`, max-ttl `1w`) | Sama | Sama |
| **Jumlah IP Whitelist (`ALLOWED-INTERNET`)** | 128 IP | 47 IP | 150 IP |
| **Jumlah IP di Pola B** | 111 IP | 69 IP | 144 IP |

---

### 4.2 Load Balance, Failover & Recursive Routing

Ketiga router menggunakan mekanisme **Recursive Routing + `check-gateway=ping`** untuk memastikan failover tidak tertipu saat modem ISP menyala tetapi jalur internet ke luar putus. Setiap ISP dicek dengan menembak satu IP publik khusus (*probe host*) melalui gateway modem masing-masing (plus route `blackhole` distance 20 agar ping probe tidak nyasar lewat ISP sebelah saat ISP-nya mati).

| Router | Strategi Multi-ISP | ISP Utama & Probe | ISP Kedua & Probe | Pengecualian / Pinning Khusus |
| :--- | :--- | :--- | :--- | :--- |
| **MikroTik 236** | **Primary + Failover + Policy Pinning** | **Starlink** (`192.168.1.1`) via probe `1.0.0.1` (`LB-Main-STARLINK`, distance 1) | **GMedia** (`10.251.251.121`) via probe `9.9.9.9` (`LB-Main-GMEDIA`, distance 2) | Server/aplikasi yang butuh IP Publik statis GMedia (Port Forwarding Web/Email/Nextcloud/Ticketing/NAS + list `FORCE-GMEDIA` termasuk Ruang Meeting `25.17` & `25.92`) serta jalur media real-time ringan (**Lapis 2:** Zoom UDP `8801–8810`/TCP `8801–8802`, Google Meet UDP `19302–19309`, WhatsApp Chat/Call `TCP 5222,5223,5242,4244` & `UDP 3478,4244,5222,5242,50318,59234`) di-pin lewat `CONN-GMEDIA` (`TO-GMEDIA`) dengan failover otomatis ke Starlink. Trafik lokal/HO & IPsec di-bypass dari mangle LB. |
| **MikroTik 237** | **Load Balance PCC 2:1 + Auto Failover** | **ISP1 Indibiz 100M** (`192.168.10.1`) via probe `8.8.4.4` — mendapat **2 slot PCC** (`both-addresses:3/0` & `3/1` = ~67% trafik) | **ISP2 Indibiz LMDC** (`192.168.30.1`) via probe `1.0.0.1` — mendapat **1 slot PCC** (`both-addresses:3/2` = ~33% trafik) | Jika ISP1 putus, route `TO-ISP1` otomatis jatuh ke `1.0.0.1` (distance 2). Jika ISP2 putus, `TO-ISP2` otomatis jatuh ke `8.8.4.4` (distance 2). Trafik ke list `HO` & router di-bypass. |
| **MikroTik 238** | **Primary + Dedicated Failover + Policy Pinning** | **Indibiz 150M** (`192.168.15.1`) via probe `8.8.4.4` (`WAN1-Main-INDIBIZ-150M`, distance 1) | **Astinet 10M Dedicated** (`36.91.77.142`) via probe `9.9.9.9` (`WAN2-Failover-ASTINET-10M`, distance 2) | Server publik/email cabang (dst-nat IP `36.91.77.143`) dan host khusus di-pin via `LB-Pin-Host-ASTINET` → `LB-Route-ASTINET`. Kedua jalur punya fallback silang (distance 2) jika salah satu mati. |

---

### 4.3 Manajemen Bandwidth: Simple Queue Parent–Child & PCQ

Ketiga router menerapkan arsitektur **Simple Queue 2-tingkat (Parent–Child)** yang identik polanya:
1. **4 Aturan Bypass Lokal & HO (`0.1` s/d `0.4`) di paling atas (`max-limit=0/0`):** Trafik antar gedung/server lokal (`192.168.0.0/16`, `172.16.0.0/12`, `10.0.0.0/8`, `172.32.0.0/16`) **tidak ikut dibatasi kecepatan internet**, sehingga akses ERP, file sharing, dan server lokal tetap kecepatan penuh LAN.
2. **Queue Induk (`1. Total Internet ...`)** membatasi total bandwidth internet sesuai kapasitas gabungan ISP router tersebut.
3. **4 Queue Anak (`1.1` s/d `1.4`)** membagi prioritas (`priority 1` tertinggi, `8` terendah), jaminan minimal (`limit-at`), dan batas maksimal (`max-limit`) menggunakan **PCQ**:
   - `pcq-up-vip` / `pcq-down-vip` (`pcq-rate=0`): Membagi adil tanpa batas per-IP kaku di dalam grup VIP/Prioritas.
   - `pcq-up-umum` / `pcq-down-umum`: Membagi adil dengan batas maksimal per-IP (di **236 & 238**: `3 Mbps Up / 10 Mbps Down` per IP; di **237**: `10 Mbps Up / 20 Mbps Down` per IP).

| Urutan Queue | MikroTik 236 (`192.168.25.0/24`) | MikroTik 237 (`192.168.48.0/24`) | MikroTik 238 (`192.168.125.0/24`) |
| :--- | :--- | :--- | :--- |
| **`0.1–0.4` Bypass** | Lokal `192.168/16`, `172.16/12`, `10/8`, `172.32/16` (Unlimited) | Sama | Sama |
| **`1.` Parent Total** | `1. Total Internet 2-ISP (236)` — **50M Up / 180M Down** | `1. Total Internet LB (237)` — **60M Up / 135M Down** | `1. Total Internet 2-ISP (238)` — **40M Up / 160M Down** |
| **`1.1` Child Prio 1** | `1.1 VIP & Server` (19 IP, Prio 1, Min 15M/50M, Max 45M/160M) | `1.1 VIP & Server` (7 IP, Prio 1, Min 15M/35M, Max 50M/100M) | `1.1 VIP & Manager` (1 IP, Prio 2, Min 10M/40M, Max 40M/160M) |
| **`1.2` Child Prio 2** | `1.2 Divisi Prioritas` (10 IP, Prio 3, Min 10M/40M, Max 40M/140M) | `1.2 Divisi Prioritas` (3 IP, Prio 3, Min 15M/30M, Max 40M/80M) | `1.2 CCTV & Operasional` (2 IP, Prio 3, Min 8M/20M, Max 25M/60M) |
| **`1.3` Child WiFi** | `1.3 WiFi Office` (1 IP, Prio 8, Min 5M/15M, Max 15M/40M) | `1.3 WiFi DC` (3 IP, Prio 8, Min 5M/10M, Max 10M/20M) | `1.3 WiFi Office` (1 IP, Prio 6, Min 4M/15M, Max 15M/40M) |
| **`1.4` Child Umum** | `1.4 Semua Staf Umum (PCQ)` (`/24`, Prio 7, Min 15M/60M, Max 35M/135M, PCQ **3M/10M per IP**) | `1.4 Semua Staf Umum (PCQ)` (`/24`, Prio 7, Min 25M/60M, Max 60M/135M, PCQ **10M/20M per IP**) | `1.4 Semua Staf Umum (PCQ)` (`/24`, Prio 5, Min 18M/85M, Max 35M/140M, PCQ **3M/10M per IP**) |

> [!TIP]
> **Integrasi Limit dari Monjarku:** Saat Admin menekan tombol **Limit Bandwidth** pada suatu IP di Monjarku, Monjarku otomatis menyisipkan Simple Queue bernama `netwatch-<IP>` tepat **di bawah `0.4 Bypass`** dan **di atas `1. Total Internet`** (`place-before`) agar limit per-IP tersebut menang atas aturan umum, namun tetap tidak mengganggu kecepatan LAN/HO dan tidak menghapus grup manual (`1.1–1.4`).

---

### 4.4 Keamanan Firewall: Chain Input & Chain Forward

Urutan rule di MikroTik dibaca **dari atas ke bawah** (aturan yang cocok duluan langsung dieksekusi). Ketiga router sudah disamakan baseline keamanannya:

#### A. Chain `input` (Melindungi Router Itu Sendiri — 16–17 Rule Aktif)
1. **Accept `established,related`:** Izinkan balasan koneksi yang memang dimulai oleh router.
2. **Drop `invalid`:** Buang paket rusak/aneh.
3. **Reject `BLOCKED` (src & dst):** Tolak daftar IP terlarang.
4. **Accept dari `LAN & CASCADE`:** Izinkan manajemen/akses dari jaringan internal kantor.
5. **Accept VPN Resmi:** Izinkan IPsec/IKEv2 (UDP 500, 4500, ESP & trafik terdekripsi), PPTP (TCP 1723, GRE), SSTP (TCP 443), L2TP (UDP 1701), dan OpenVPN (TCP 1194 — pada 236 & 238) agar VPN cabang/HO tidak pernah terputus.
6. **Accept ICMP terbatas dari WAN:** Untuk ping diagnostik seperlunya.
7. **Drop DNS (UDP/TCP 53) dari WAN:** Mencegah router disalahgunakan sebagai *open DNS resolver* (serangan DNS amplification).
8. **Drop semua input lain dari WAN:** Menutup seluruh port tak dikenal dari internet luar.

#### B. Chain `forward` (Mengatur Trafik Karyawan Menuju Internet — 20–22 Rule Aktif)
```mermaid
flowchart TD
    PKT["Paket Data dari Klien LAN\nMenuju Internet"] --> R0{"Ada di\nnetwatch-blocked?"}
    R0 -- Ya --> D0["DROP\n(Blokir dari Monjarku)"]
    R0 -- Tidak --> R1{"Koneksi invalid?"}
    R1 -- Ya --> D1["DROP"]
    R1 -- Tidak --> R2["Accept IPsec/IKEv2\n(khusus 236 & 238)"]
    R2 --> R3{"Coba Bypass DNS?\nPort 853 (DoT) / DoH 443"}
    R3 -- Ya --> D3["Catat IP ke nw-dns-bypass (1 jam)\nlalu DROP DoT/DoH"]
    R3 -- Tidak --> R4{"Ada di list BLOCKED\natau BUKAN di ALLOWED-INTERNET?"}
    R4 -- Ya --> D4["REJECT / DROP\n(Hanya IP Whitelist boleh internet)"]
    R4 -- Tidak --> R5{"Port SMB/Ransomware\n135-139, 445 ke WAN?"}
    R5 -- Ya --> D5["DROP\n(Cegah Ransomware keluar)"]
    R5 -- Tidak --> R6{"Ada di Pola B\n(netwatch-only-chat-google)?"}
    R6 -- Ya --> PB["JUMP ke Chain Pola B\n(71 Rule Whitelist Ketat + Fast-Accept >6KB)"]
    R6 -- Tidak --> R7{"Ada di Pola A\n(netwatch-block-game-sosmed)?"}
    R7 -- Ya --> PA["JUMP ke Chain Pola A\n(37 Rule Blokir Game & Sosmed)"]
    R7 -- Tidak --> R8["ACCEPT established/related\n& DROP new tak diundang dari WAN"]
```

---

### 4.5 Sistem Pembatasan Aplikasi: Pola A & Pola B

Ketiga router (`236`, `237`, `238`) memiliki dua custom chain firewall dengan susunan aturan yang **100% seragam**:

1. **Pola A — Chain `netwatch-block-game-sosmed` (37 Rule, Konsep *Blacklist*):**
   - **Optimasi CPU (Rule #0):** `Fast-return established HTTPS stream (>6KB)` langsung meloloskan paket data lanjutan >6 KB agar tidak memindai ulang 29 rule `tls-host`.
   - **Cara kerja:** Memblokir hiburan & game, mengizinkan semua situs kerja lainnya.
   - **Yang diblokir:**
     - QUIC/HTTP3 (UDP 443) & DoH (`netwatch-doh-servers`) — agar browser tidak bisa menyelundup melewati inspeksi TLS-SNI.
     - **Streaming & Sosmed (`tls-host`):** YouTube (`*youtube*`, `*youtu.be*`, `*googlevideo*`, `*ytimg*`, `*yt3.*`), TikTok (`*tiktok*`, `*bytedance*`, `*byteoversea*`, `*ibytedtos*`, `*muscdn*`, `*ttwstatic*`), Instagram (`*instagram*`, `*cdninstagram*`), Facebook & Threads (`*facebook*`, `*fbcdn*`, `*fbsbx*`, `*threads.net*`).
     - **Game Online (`tls-host` + Port):** Mobile Legends/Moonton, Garena/Free Fire, PUBG, Roblox, Riot/Valorant, Steam, HoYoverse/Genshin, Epic Games + blokir rentang port UDP/TCP game (`5000–5500` kecuali port WA/FCM `5222, 5223, 5228, 5242`, `7000–8800`, `9000–9030`, `10000–10500`, `17000–18500`, `27000–27050`, `30000–30200`).
   - **Di akhir chain:** `return` (trafik lain seperti WhatsApp, Telegram, Google, web kantor tetap diizinkan).

2. **Pola B — Chain `netwatch-only-chat-google` (71 Rule, Konsep *Whitelist Ketat*):**
   - **Cara kerja:** Hanya mengizinkan daftar tertentu, lalu **menolak semua sisanya**.
   - **Urutan aturan:**
     1. **Fast-accept HTTPS lanjutan (`>6 KB`):** `accept protocol=tcp dst-port=443 connection-state=established connection-bytes=6001-0` — koneksi yang sudah lolos handshake tidak lagi memindai 35 rule `tls-host` pada paket data berikutnya (menghemat ~60–80% beban CPU firewall).
     2. Drop QUIC (UDP 443), Reject DoH, dan Reject YouTube secara eksplisit.
     2. **Izinkan Chat & Dasar:** CIDR resmi Telegram (`netwatch-telegram-cidr`), port WhatsApp Chat/FCM/Call (`TCP 5222,5223,5228,4244,5242` & `UDP 3478,4244,5222,5242,50318,59234`), NTP (`UDP 123`), dan ICMP Ping.
     3. **Izinkan Domain HTTPS (`tls-host`):**
        - **WhatsApp:** `*.whatsapp.net`, `*.whatsapp.com`, `whatsapp.com`, `*wa.me`
        - **Telegram:** `*.telegram.org`, `telegram.org`, `*t.me`, `*.tdesktop.com`, `*.telesco.pe`
        - **Google (tanpa YouTube):** `*.google.com`, `google.com`, `*.google.co.id`, `google.co.id`, `*.gstatic.com`, `*.googleapis.com`, `*.googleusercontent.com`, `*.ggpht.com`, `*.gvt1.com`, `*.gvt2.com`, `*.pki.goog`, `*.digicert.com`
        - **Web Kerja Tambahan:** **iLovePDF** (`*.ilovepdf.com`, `ilovepdf.com`, `*.iloveapi.com`), **IndoPaket** (`*.indopaket.co.id`, `indopaket.co.id`, `drr3ep4o5ez48.cloudfront.net`, `storage-indopaket.s3.ap-southeast-1.amazonaws.com`), **Indomaret** (`*.indomaret.co.id`, `indomaret.co.id`), **Shopee Help** (`help.shopee.co.id`, `cs.deo.shopeemobile.com`), **Linktree & Google Forms Shortlink** (`linktr.ee`, `*.linktr.ee`, `forms.gle`), **Perbankan Indonesia** (`*.klikbca.com`, `klikbca.com`, `*.bca.co.id`, `*.bankmandiri.co.id`, `*.koprabymandiri.com`, `*.bri.co.id`, `*.bni.co.id`, `*.bnidirect.co.id`, `*.bankbsi.co.id`, `*.cimbniaga.co.id`, `*.octoclicks.co.id`, `*.permatabank.com`, `*.permatanet.com`, `*.danamon.co.id`, `*.ocbc.id`, `*.btn.co.id`, `*.maybank.co.id`, `*.bpddiy.co.id`), dan aset CDN pendukung (`cdnjs.cloudflare.com`, `cdn.jsdelivr.net`, `cdn.tailwindcss.com`, `unpkg.com`, `*.bootstrapcdn.com`, `code.jquery.com`, `cdn.datatables.net`, `*.fontawesome.com`).
     4. **Penutup Ketat:** Reject semua domain HTTPS lain (`tls-host=*`), reject IP game (`dst-address-list=nw-cat-game`) untuk menutup celah ECH/tanpa SNI tanpa berisiko memblokir IP bersama WhatsApp/Google, izinkan handshake/kelanjutan sesi TCP 443 yang sudah lolos di atas, lalu **DROP semua trafik internet lainnya**. Saat Monjarku menerapkan Pola A/B pada sebuah IP, koneksi WAN lama milik IP tersebut otomatis diputus (`conntrack remove`) agar sesi lama tidak bertahan lewat rule Fast-accept.

---

### 4.6 NAT, Redirect DNS & Deteksi Kategori TLS-SNI (Mangle)

1. **NAT Masquerade:** Setiap router melakukan `srcnat masquerade` keluar lewat masing-masing ISP aktif serta untuk subnet VPN (`10.10.20.0/24`, `172.10.10.0/24`, `10.10.10.0/24`, `10.20.30.0/24`). Router 236 & 238 juga memiliki aturan `dst-nat` (Port Forwarding) untuk server internal (Email, Web Cabang, Nextcloud, NAS, Ticketing, StockEdp).
2. **Transparan DNS Redirect (`netwatch-dns-redirect-udp` & `tcp`):** Di ketiga router, permintaan DNS port 53 dari `in-interface-list=LAN` dengan pengecualian `src-address-list=!netwatch-trusted-dns` (`192.168.25.246`, `192.168.25.237`) otomatis dibelokkan (`redirect`) ke DNS resolver MikroTik sendiri, agar nama domain tercatat di `/ip/dns/cache` untuk dibaca Monjarku tanpa memicu *DNS infinite loop* pada server DNS internal.
3. **Deteksi Kategori HTTPS Tanpa Membebani CPU (`mangle chain=nw-detect-tls` — 26 Rule):**
   - Pada chain `forward`, paket TCP port 443 (`connection-bytes=0-6000`, mengecualikan `src-address-list=!netwatch-only-chat-google` agar tidak terjadi inspeksi ganda pada user Pola B) melompat ke `nw-detect-tls`.
   - Timeout conntrack disetel hemat resource (`tcp-established-timeout=1h`, `tcp-unacked-timeout=30s`, `tcp-max-retrans-timeout=30s`) dan Parent Simple Queue 238 memakai `default-small` (tanpa Double-PCQ).
   - IP tujuan otomatis dimasukkan sementara ke address-list:
     - `nw-cat-game` (Moonton, Mobile Legends, Garena, Free Fire, PUBG, Tencent/ProximaBeta, Steam, Roblox, Riot, HoYoverse, Epic, Supercell)
     - `nw-cat-streaming` (GoogleVideo, YouTube, Netflix, Twitch, Vidio)
     - `nw-cat-sosmed` (TikTok, ByteOversea, Instagram, Facebook, X.com, Threads — `*fbcdn*` dinonaktifkan agar CDN media WhatsApp tidak ikut tercampur)
   - Monjarku membaca daftar IP ini setiap menit untuk membantu klasifikasi kategori meskipun DNS cache TTL-nya sudah habis.

---

### 4.7 Pengamanan Akses Manajemen Router (Service Whitelist)

Layanan tidak aman (**Telnet, FTP, WWW, WWW-SSL, API-SSL**) dalam kondisi **NONAKTIF (`disabled=yes`)** di ketiga router. Layanan aktif hanya dibuka pada port non-standar (untuk SSH/Winbox) dan **dikunci hanya untuk IP Admin/Server tertentu**:

| Layanan | Port | Status | IP Diizinkan (Ringkasan) |
| :--- | :---: | :---: | :--- |
| **API (Monjarku)** | `8728` | Aktif | Server Monjarku (`192.168.25.50/32`), PC Admin (`192.168.25.182/32`), & IP manajemen HO (di 236) |
| **Winbox** | `1976` | Aktif | Khusus 4 IP Admin lokal (`25.40`, `25.128`, `25.182`, `25.124`) + 2 IP HO (`172.20.109.36`, `172.20.160.8`) |
| **SSH** | `223` | Aktif | Khusus PC Admin & Server (`192.168.25.50`, `192.168.25.182`, + IP HO di 236) |
| **Telnet / FTP / HTTP / HTTPS** | — | **Dimatikan** | Tidak dapat diakses |

---

### 4.8 Daftar Address-List Penting & Fungsinya

| Nama Address-List di MikroTik | Dikelola Oleh | Fungsi Utama |
| :--- | :--- | :--- |
| `ALLOWED-INTERNET` | Admin / Monjarku (cleanup duplikat) | Whitelist IP yang diizinkan keluar ke internet. Kolom `comment`-nya juga otomatis dipakai Monjarku sebagai nama & tipe perangkat. |
| `netwatch-blocked` | Monjarku (otomatis) | Daftar IP yang diblokir lewat tombol Blokir di Monjarku (bisa permanen atau pakai timeout sementara). |
| `netwatch-only-chat-google` | Monjarku (sinkron 2-arah) | Daftar IP yang terkena pembatasan **Pola B** (WA, Telegram, Google, web kerja). |
| `netwatch-block-game-sosmed` | Monjarku (sinkron 2-arah) | Daftar IP yang terkena pembatasan **Pola A** (blokir game & sosmed). |
| `netwatch-doh-servers` | Konfigurasi tetap router | Daftar 10 IP server DoH publik (`1.1.1.1`, `8.8.8.8`, `9.9.9.9`, dst.) yang diblokir & dilacak. |
| `netwatch-telegram-cidr` | Konfigurasi tetap router | 9 blok IP resmi datacenter Telegram MTProto agar chat Telegram lancar di Pola B. |
| `nw-dns-bypass` | Otomatis (dinamis 1 jam) | IP klien yang terdeteksi mencoba menghubungi DoT/DoH. |
| `nw-cat-game`, `nw-cat-streaming`, `nw-cat-sosmed` | Otomatis (dinamis dari Mangle) | IP tujuan HTTPS yang teridentifikasi masuk kategori Game, Streaming, atau Sosmed. |
| `HO`, `Local`, `BLOCKED`, `FORCE-GMEDIA` | Admin Jaringan | Daftar jaringan HO/Lokal (bypass LB/filter), IP diblokir manual, dan IP khusus GMedia (di 236). |

---

## 5. Arsitektur & Cara Kerja Program Monjarku (NetWatch)

### 5.1 Teknologi yang Digunakan

| Lapisan | Teknologi | Peran dalam Program |
| :--- | :--- | :--- |
| **Backend** | **PHP 8.3+ / 8.5 + Laravel 13** | Otak utama: komunikasi ke MikroTik, pengolahan data, autentikasi, keamanan hak akses (RBAC), scheduler, export laporan. |
| **Frontend** | **Vue 3 + Inertia.js v3 + Tailwind CSS v4** | Tampilan web modern tanpa reload penuh (SPA feel) namun tetap sederhana dikelola seperti aplikasi Laravel tunggal. |
| **Grafik & Ikon** | **Chart.js 4 + Lucide Icons** | Grafik bandwidth real-time/historis, pie/bar chart kategori, dan ikon jenis perangkat. |
| **Export Laporan** | **DomPDF** (PDF) & **OpenSpout** (Excel `.xlsx`) | Membuat file laporan eksekutif 8 bagian / 8 sheet untuk manajemen. |
| **Komunikasi MikroTik** | **Pure PHP Socket Client (`RouterOsV6Client`)** | Klien protokol biner API RouterOS v6 (port 8728 TCP / 8729 TLS) tanpa dependensi ekstensi luar, mendukung *connection reuse* (`withReadSession`) agar 1 siklus polling hanya membuka 1 koneksi baca. |
| **Database & Cache** | **MySQL / MariaDB** (Production Laragon) / SQLite (Testing) | Penyimpanan metrik, riwayat sesi, perangkat, audit log, dan cache bersama. |
| **Pengujian Otomatis** | **Pest v5** (52 test, 519 assertions) + **Laravel Pint** | Memastikan perubahan kode baru tidak merusak fitur lama. |

---

### 5.2 Peta Struktur Folder & File Kunci

```text
Monjarku/
├── app/
│   ├── Contracts/MikroTikClient.php          # Kontrak standar klien MikroTik (memudahkan upgrade ke RouterOS v7!)
│   ├── Http/Controllers/                     # Pintu masuk setiap halaman web (Dashboard, Device, Activity, Bandwidth, ISP, Alerts, Reports, AuditLog, RouterSetting, User)
│   ├── Jobs/SendTelegramAlertJob.php         # Worker antrean pengiriman alert Telegram (retry 3x otomatis)
│   ├── Models/                               # 15 model database (Router, Device, TrafficMetric, DomainActivity, AuditLog, dll.)
│   ├── Providers/AppServiceProvider.php      # Binding MikroTikClient & definisi 10 Gate hak akses (Admin vs Teknisi)
│   └── Services/
│       ├── MikroTik/RouterOsV6Client.php     # Implementasi protokol biner RouterOS v6 + parser aman
│       ├── PollingService.php                # Mesin utama penarik & pengolah data tiap 60 detik
│       ├── RouterControlService.php          # Mesin eksekusi kontrol (limit, blokir, Pola A/B, jadwal jam kerja, cleanup duplikat)
│       ├── BandwidthCalculator.php           # Perhitungan delta byte, bps, format satuan, pencocokan pola domain/port/CIDR
│       ├── ActiveRouterResolver.php          # Pengelola konteks filter "Semua Router" vs 1 router tertentu
│       ├── TrafficWindowService.php          # Analisa jendela waktu (drill-down grafik lonjakan trafik)
│       ├── AlertEvaluatorService.php         # Evaluasi aturan alert (WAN penuh, ISP mati, CPU/RAM tinggi, Bypass DNS, polling macet)
│       ├── ReportService.php                 # Generator laporan harian/mingguan/bulanan + Audit Duplikat IP Lintas Router
│       ├── ReportExporter.php                # Generator file Excel (.xlsx) 8 sheet
│       ├── DataRetentionService.php          # Agregasi data per jam/hari & pembersihan data lama sesuai retensi
│       ├── TelegramNotifier.php              # Pengirim pesan ke Telegram Bot API
│       ├── AuditLogger.php                   # Pencatat permanen (immutable) seluruh aksi admin/teknisi
│       └── RouterOsScriptGenerator.php       # Generator skrip siap pakai untuk setup MikroTik baru
├── config/netwatch.php                       # Pusat konfigurasi (interval, threshold, game ports, CIDR, DoH, CDN)
├── database/migrations/                      # 14 file migrasi skema & indeks performa database
├── resources/js/
│   ├── Layouts/AppLayout.vue                 # Kerangka utama (sidebar bisa di-collapse, switcher multi-router, dark mode)
│   ├── Components/                           # Komponen pakai-ulang (DeviceControlModals, TrafficSpikeModal, SortableTh, Chart)
│   ├── composables/useTableSort.js           # Helper universal pengurutan kolom tabel (string, angka, IP, tanggal)
│   └── Pages/                                # 11 halaman utama web (Dashboard, Devices, Bandwidth, Activities, Isp, Alerts, Reports, AuditLogs, Settings/Router, Users, Auth/Login)
├── routes/
│   ├── web.php                               # Daftar seluruh URL web & API internal frontend
│   └── console.php                           # Definisi perintah artisan & jadwal cron Laravel Scheduler
├── scripts/                                  # Penginstal Windows Task Scheduler background tanpa jendela CMD
└── tests/                                    # 52 test otomatis (Feature & Unit)
```

---

### 5.3 Alur Kerja Otomatis Setiap 1 Menit (Siklus Polling)

Setiap menit, Laravel Scheduler menjalankan perintah `php artisan netwatch:poll`. Berikut urutan langkah yang dikerjakan untuk **masing-masing router aktif** (`MikroTik 236`, `237`, `238`), dilengkapi *distributed lock* (`Cache::lock`) 55 detik agar dua siklus tidak pernah bertabrakan:

```mermaid
sequenceDiagram
    participant SCH as Scheduler (Tiap 1 Menit)
    participant POL as PollingService
    participant MT as MikroTik (API Read 8728)
    participant DB as Database & Cache
    participant ALT as AlertEvaluator & Telegram

    SCH->>POL: Jalankan netwatch:poll
    POL->>MT: Buka 1 Sesi Baca (withReadSession)
    POL->>MT: 1. Resource (CPU, RAM, Uptime, Versi)
    POL->>MT: 2. Interfaces (Counter Rx/Tx WAN & LAN)
    POL->>MT: 3. DHCP Leases, ARP, Simple Queues & Grup
    POL->>MT: 4. Active Connections (maks 4.000, prioritas byte terbesar)
    POL->>MT: 5. DNS Cache, Firewall Counters, Address-Lists (+ comment), Neighbors (LLDP/MNDP)
    POL->>MT: 6. Ping Target ISP (4x ping per target)
    MT-->>POL: Kirim seluruh data & tutup sesi baca

    POL->>DB: Simpan metrik interface (hitung delta & anti-spike reboot)
    POL->>DB: Sinkronisasi perangkat (online/offline, 2-arah ALLOWED-INTERNET, blokir, Pola A/B, grup queue)
    POL->>DB: Hitung bandwidth per perangkat (Simple Queue atau fallback koneksi aktif)
    POL->>DB: Deteksi Bypass DNS (abaikan DNS lokal, redirect NAT, & paket 0-byte drop)
    POL->>DB: Petakan koneksi ke domain (6 lapis), hitung snapshot delta & rollover harian
    POL->>DB: Klasifikasikan jenis & model perangkat (4 prioritas)
    POL->>DB: Simpan hasil ping ISP (nyatakan DOWN jika gagal 3x berturut-turut)

    POL->>ALT: Evaluasi semua aturan alert (WAN, CPU, RAM, ISP, Bypass DNS)
    ALT-->>DB: Catat AlertEvent & kirim ke antrean Telegram (jika melanggar threshold)
    SCH->>MT: Cek auto-unblock blokir kadaluarsa & sinkronisasi jadwal Pola A/B jam kerja
```

---

### 5.4 Bagaimana Monjarku Mengenali Domain / Website (6 Lapis)

Karena trafik HTTPS modern terenkripsi dan DNS cache router punya masa kedaluwarsa (TTL) singkat, Monjarku menggabungkan **6 lapisan pengenalan secara berurutan** (berhenti di lapisan pertama yang cocok):

1. **Lapis 1 — Shared DNS Cache (24 Jam):** Menggabungkan `/ip/dns/cache/print` (termasuk rantai CNAME terbalik) dari ketiga router ke dalam cache bersama selama 24 jam (maks 10.000 IP). Jadi domain yang ter-cache di Router 236 ikut terbaca di Router 237 & 238.
2. **Lapis 2 — TLS-SNI Mangle Address-List (`nw-cat-*`):** Jika IP tidak ada di DNS cache, cek apakah IP tersebut sudah ditangkap oleh Mangle `nw-detect-tls` MikroTik ke dalam `nw-cat-game`, `nw-cat-streaming`, atau `nw-cat-sosmed` (shared cache 2 jam).
3. **Lapis 3 — Heuristik Port Game Online:** Koneksi publik `>= 100 KB` ke rentang port khas server game (mis. UDP `30001` Mobile Legends) otomatis dilabeli `game-udp:<port>` → kategori **Game Online**.
4. **Lapis 4 — CIDR Layanan Direct-IP:** IP datacenter Telegram (`149.154.160.0/20`, `91.108.x.x/22`) langsung dipetakan ke `telegram.org`.
5. **Lapis 5 — Reverse DNS (PTR Lookup):** Untuk koneksi publik `>= 256 KB` yang belum dikenal, Monjarku melakukan lookup PTR otomatis (maks 8 IP/poll, budget 2.5 detik, hasil di-cache 24 jam) untuk mengungkap host seperti `*.1e100.net`, `*.googleusercontent.com`, `*.facebook.com`, `*.fbcdn.net`.
6. **Lapis 6 — Fallback CIDR Provider & Transparansi IP Tujuan:**
   - Jika PTR kosong, cek blok CIDR resmi milik **Google** (`142.250/15`, `172.217/16`, `173.194/16`, `74.125/16`), **Meta** (`57.144/14`, `157.240/16`, `31.13.64/18`), dan **Cloudflare** (`104.16/12`, `172.64/13`).
   - Jika tetap tidak ada nama (mis. server cache lokal ISP Telkom/Indibiz yang tanpa PTR), Monjarku **tidak mengarang nama domain** — ia menampilkan `(domain tidak terpantau)` atau `(trafik-ip-langsung)` lengkap dengan **3 IP tujuan terbesar (`IP:port`)** di kolom `sample_targets` agar Admin langsung tahu tujuannya.

---

### 5.5 Bagaimana Monjarku Menghitung Bandwidth & Sesi Akurat

- **Anti-Lonjakan Palsu (Anti-Spike):** Saat router baru reboot atau perangkat baru pertama kali terbaca (counter lama > counter baru, atau belum ada baseline), delta byte dianggap `0` agar grafik tidak pernah melonjak palsu menjadi ratusan Gbps.
- **Snapshot Delta Sesi Domain:** Tabel `domain_activities` menyimpan `last_snapshot_rx_bytes` & `last_snapshot_tx_bytes` (total byte koneksi aktif pada poll sebelumnya). Jadi ketika sebuah koneksi besar selesai lalu koneksi baru dibuka, kecepatan live (`bps`) dan statistik kategori **tidak pernah macet di `0 bps`**.
- **Rollover Harian Otomatis:** Setiap pergantian hari pukul `00:00 WIB`, sesi yang masih terbuka dari hari kemarin otomatis ditutup (`status=ended`) dan hari baru dimulai dari delta murni (menghindari sesi "abadi" ratusan jam dan menghindari perhitungan ganda lintas hari).
- **Akurasi Deteksi Bypass DNS:** Monjarku ikut membaca `reply-src-address` dari tabel koneksi. Query ke `8.8.8.8:53` yang sudah berhasil dibelokkan ke MikroTik (`reply-src-address` = IP router), query ke DNS internal kantor (`192.168.25.246`), dan paket DoH yang sudah di-drop (`rx_bytes=0`) **tidak lagi menimbulkan peringatan palsu**.

---

### 5.6 Bagaimana Monjarku Mengenali Jenis Perangkat (4 Prioritas)

Setiap perangkat di tabel `devices` diklasifikasikan menggunakan 4 tingkat prioritas ketat (tingkat bawah **tidak pernah** menimpa tingkat atas):

| Prioritas | Sumber (`device_type_source`) | Jenis Data | Contoh Hasil Nyata |
| :---: | :--- | :--- | :--- |
| **1 (Tertinggi)** | `manual` (Pilihan Admin di Web) | **Pasti** (dikunci permanen) | Apa pun yang ditetapkan Admin lewat modal Edit Perangkat |
| **2** | `neighbor` (`/ip/neighbor/print` LLDP/MNDP) | **Pasti** (hardware asli + model) | `Switch` (`HP J9776A 2530-24G Switch`, `1920-24G Switch`), `Router` (`MikroTik CCR1036-12G-4S`, `RB1100AHx2`), `Access Point` (`MikroTik RB951Ui-2HnD`) |
| **3** | `mikrotik_comment` (Comment `ALLOWED-INTERNET`) | **Pasti** (label admin MikroTik) | `Server` (`SERVER CABANG`, `Server HRD`), `Access Point` (`WIFI VIP BM`, `RB CEKLIST POS SATPAM`), `CCTV` (`CCTV OFFICE`, `DVR CCTV`), `Komputer` (`PC CCTV BU ERNI`) |
| **4 (Terendah)** | `domain_estimate` (Sidik jari domain OS ketat) | **Perkiraan** (tampil garis putus-putus & tanda `~`) | `~Komputer / PC` (`windowsupdate.com`, `msftconnecttest.com`), `~Handphone` (`miui.com`, `xiaomi`, `oppo`, `vivo`, `samsungcloud`, `apple.com` iOS), `~CCTV` (`hik-connect`, `ezviz`), `~Access Point` (campuran OS Windows + HP atau ≥150 koneksi paralel) |

---

### 5.7 Alur Kontrol 2-Arah (Monjarku ↔ MikroTik) & Hak Akses (RBAC)

Semua perubahan yang dilakukan lewat web Monjarku menggunakan **kredensial API Write** (terpisah dari API Read), wajib melalui **dialog konfirmasi**, menolak perangkat berstatus **Daftar Proteksi (`is_protected=true`)**, dan langsung dicatat ke **Audit Log permanen** (nilai sebelum & sesudah).

```mermaid
flowchart LR
    U["User Web\n(Admin / Teknisi)"] --> GATE{"Cek Hak Akses\n(RBAC Gate)"}
    GATE -- Ditolak --> E403["403 Forbidden"]
    GATE -- Lolos --> PROT{"Perangkat di\nDaftar Proteksi?"}
    PROT -- Ya --> EPROT["Tolak dengan Pesan\n(Server/Gateway Aman)"]
    PROT -- Tidak --> EXEC["RouterControlService\nEksekusi via API Write (8728)"]
    EXEC --> MT["MikroTik\n(Simple Queue / Address-List)"]
    MT -- Berhasil --> DB["Update Tabel devices\n& Tulis AuditLog Permanen"]
    MT -- Gagal --> ERR["Rollback / Tampilkan Error\n& Catat AuditLog Gagal"]
```

**Matriks Hak Akses (RBAC) di `AppServiceProvider.php`:**

| Fitur / Aksi | Admin Jaringan (`admin`) | Teknisi (`technician`) |
| :--- | :---: | :---: |
| Pantau Dashboard, Perangkat, Bandwidth, Aktivitas, ISP, Laporan, Audit Log | Ya | Ya |
| Blokir perangkat **sementara** (dibatasi `technician_max_block_minutes`, default 60 mnt) | Ya (boleh permanen) | Ya (sementara saja) |
| Buka blokir (`unblock`), Limit Bandwidth, Atur Pola A/B & Jadwal Jam Kerja | Ya | Tidak |
| Edit Label, Jenis Perangkat manual, & Daftar Proteksi | Ya | Tidak |
| Bersihkan Duplikat IP Lintas Router (`resolve-duplicate`) | Ya | Tidak |
| Export Laporan PDF/Excel, Kelola Kategori, Alert/Telegram, Router, & User | Ya | Tidak |

> [!NOTE]
> **Sinkronisasi 2-Arah:** Jika suatu hari Admin mengubah `ALLOWED-INTERNET`, `netwatch-blocked`, Pola A/B, atau Simple Queue langsung lewat **Winbox** tanpa lewat web Monjarku, siklus polling berikutnya (maks 60 detik) otomatis menyinkronkan perubahan tersebut kembali ke database Monjarku.

---

### 5.8 Audit Duplikat IP Lintas Router (Kebijakan 1 IP = 1 Router)

Untuk mencegah konflik kebijakan (misalnya 1 IP karyawan terdaftar `ALLOWED-INTERNET` atau Pola B di Router 236 sekaligus di Router 238), Monjarku menyediakan sistem audit otomatis:
1. **`ReportService::duplicateIpAudit()`** memindai seluruh router aktif setiap kali halaman Laporan atau Perangkat dibuka.
2. Hanya menghitung perangkat yang benar-benar punya konfigurasi aktif (`ALLOWED-INTERNET`, Pola A/B, `netwatch-blocked`, atau Simple Queue) — IP transit/ARP pasif (seperti `172.31.253.225`) otomatis diabaikan.
3. Menilai dan memberi rekomendasi **Router Utama** berdasarkan status online, keberadaan di `ALLOWED-INTERNET`, dan grup Simple Queue.
4. Menyediakan **filter `Duplikat Lintas Router`** + badge kuning di `/devices`, **peringatan di modal kontrol** sebelum mengubah pengaturan IP ganda, tabel & **tombol 1-klik "Hapus dari {Router}"** di `/reports` (khusus Admin, membersihkan `ALLOWED-INTERNET`, Pola A/B, blokir, & queue `netwatch-*` di router yang salah tanpa menyentuh Simple Queue manual), serta ikut masuk ke **PDF Bagian 8** & **Excel Sheet 8**.

---

### 5.9 Scheduler Otomatis, Agregasi Data, Retensi & Alert Telegram

Seluruh pekerjaan latar belakang didefinisikan di [routes/console.php](file:///d:/laragon/www/Monjarku/routes/console.php):

| Perintah Artisan | Jadwal | Fungsi |
| :--- | :--- | :--- |
| `netwatch:poll` | Setiap 1 menit | Polling semua router aktif + auto-unblock blokir kedaluwarsa + sinkronisasi jadwal Pola A/B jam kerja (`work_hours_start` s/d `work_hours_end`). |
| `netwatch:check-health` | Setiap 1 menit | Self-health check: memicu alert jika polling sebuah router macet > 5 menit. |
| `queue:work --stop-when-empty --max-time=45 --tries=3` | Setiap 1 menit | Memproses antrean pengiriman notifikasi Telegram secara asinkron tanpa memperlambat halaman web. |
| `netwatch:aggregate` | Setiap 1 jam | Meringkas data traffic mentah menjadi agregat per jam/hari (`traffic_aggregates`) dan menghapus data lama melewati masa retensi (default raw: 30 hari, agregat: 12 bulan). |
| `netwatch:send-scheduled-report` | Setiap 1 jam | Mengirim ringkasan laporan harian/mingguan otomatis ke Telegram sesuai jam yang diatur di menu Alert. |

**Berjalan di Background Windows Tanpa Jendela CMD:**
Di server Windows (Laragon), cukup jalankan sekali `scripts/install-windows-scheduler.ps1`. Skrip ini mendaftarkan Windows Scheduled Task `NetWatch_Laravel_Scheduler` yang mengeksekusi `wscript.exe //B //NoLogo scripts/run-scheduler.vbs` setiap 1 menit (termasuk otomatis jalan 30 detik setelah login Windows) tanpa memunculkan pop-up Command Prompt sama sekali.

---

## 6. Struktur Database Monjarku (ERD & Fungsi Setiap Tabel)

```mermaid
erDiagram
    routers ||--o{ devices : "memiliki"
    routers ||--o{ traffic_metrics : "mencatat"
    routers ||--o{ traffic_aggregates : "meringkas"
    routers ||--o{ device_traffic_samples : "merekam"
    routers ||--o{ category_traffic_samples : "merekam"
    routers ||--o{ domain_activities : "mencatat"
    routers ||--o{ dns_bypass_events : "mendeteksi"
    routers ||--o{ isp_link_checks : "memantau"
    routers ||--o{ alert_rules : "memiliki"
    routers ||--o{ alert_events : "memicu"
    routers ||--o| notification_settings : "konfigurasi"

    devices ||--o{ device_traffic_samples : "konsumsi"
    devices ||--o{ domain_activities : "mengakses"
    devices ||--o{ dns_bypass_events : "terdeteksi"
    devices ||--o{ category_traffic_samples : "kontribusi"

    service_categories ||--o{ domain_activities : "mengelompokkan"
    service_categories ||--o{ category_traffic_samples : "agregasi"

    alert_rules ||--o{ alert_events : "menghasilkan"
    users ||--o{ audit_logs : "melakukan"
```

| Tabel Database | Fungsi & Catatan Retensi |
| :--- | :--- |
| `users` | Akun login web Monjarku (`role`: `admin` / `technician`, `is_active`). |
| `routers` | Daftar MikroTik, kredensial API read/write terenkripsi (Laravel `encrypted` cast), daftar interface WAN, kapasitas paket, jadwal jam kerja, `connection_read_limit` (`4000`), status CPU/RAM/uptime. |
| `devices` | Daftar unik `[router_id, ip_address]`: MAC, hostname, label custom, `device_type` + `device_type_source` + `device_model`, `is_online`, `is_protected`, `is_internet_allowed`, status blokir, Pola A/B + jadwal, Simple Queue + grup manual, `isp_pin_list` (`FORCE-GMEDIA`/`FORCE-ASTINET`), flag `dns_bypass_suspected`, rate bandwidth terkini. |
| `traffic_metrics` | Metrik bandwidth interface per menit (raw, dihapus otomatis setelah `raw_retention_days` = 30 hari). |
| `traffic_aggregates` | Ringkasan traffic per jam & per hari (disimpan `aggregate_retention_months` = 12 bulan untuk tren jangka panjang). |
| `device_traffic_samples` | Sampel delta bandwidth per perangkat per menit (raw, retensi 30 hari). |
| `service_categories` | Master kategori layanan (Streaming, Sosmed, Game Online, Download Besar, Antivirus, Perbankan, Meeting & Komunikasi, Lainnya) beserta pola domain wildcard (`*.youtube.com`, `*trendmicro*`, `*.klikbca.com`, `*.zoom.us`, dll.). |
| `category_traffic_samples` | Sampel delta byte per kategori per menit untuk pie/bar chart bandwidth & laporan (raw, retensi 30 hari). |
| `domain_activities` | Riwayat sesi akses per `[device_id, domain]` harian: `sample_targets` (3 IP tujuan terbesar jika tanpa domain), `rx_bytes`/`tx_bytes`, `last_snapshot_rx/tx_bytes`, rate `bps`, `started_at`, `last_seen_at`, `status` (`active`/`ended`). |
| `dns_bypass_events` | Catatan pelanggaran/percobaan bypass DNS (`dot`, `doh`, `public_dns`) beserta `hit_count`, `first_detected_at`, `last_detected_at`. |
| `isp_link_checks` | Hasil ping per target ISP per menit (`up`/`down`, latency ms, packet loss %, `consecutive_failures`). |
| `alert_rules` & `alert_events` | Aturan ambang batas alert (WAN, CPU, RAM, ISP Down, Router Offline, Bypass DNS, Polling Macet) dan riwayat kejadian beserta status kirim Telegram. |
| `notification_settings` | Bot Token & Chat ID Telegram (terenkripsi) serta jadwal laporan otomatis harian/mingguan. |
| `audit_logs` | Log audit **permanen** (tidak ikut dihapus retensi): mencatat siapa, kapan, aksi apa, target, kondisi sebelum & sesudah, dan alamat IP pengakses. |

---

## 7. Daftar Lengkap Fitur & Menu Web Monjarku

| Menu / URL | Fungsi Utama |
| :--- | :--- |
| **Dashboard** (`/`) | Ringkasan real-time seluruh router sekaligus (atau 1 router pilihan): kartu KPI per router & gabungan, grafik WAN multi-router (klik titik lonjakan untuk membuka *Traffic Spike Drill-Down Modal* melihat siapa & domain apa penyebab lonjakan), top pengguna aktif, status ISP, dan ringkasan alert. Auto-refresh otomatis terjeda saat tab browser tidak aktif. |
| **Perangkat Terhubung** (`/devices`) | Daftar seluruh perangkat dengan ikon & badge jenis perangkat, model hardware LLDP/MNDP, grup Simple Queue (VIP/Prioritas/WiFi), indikator duplikat lintas router, filter lengkap (jenis perangkat, status online/offline, dilimit, Pola A/B, duplikat, proteksi), dan tombol aksi (Edit, Limit, Pola A/B + jadwal jam kerja, Blokir). |
| **Analisa Bandwidth** (`/bandwidth`) | Grafik komposisi pemakaian per kategori, top pengguna & top domain dalam rentang 1j/24j/7h/30h, daftar deteksi Bypass DNS, serta pengelolaan kategori layanan (Admin). |
| **Aktivitas Pengguna** (`/activities`) | Riwayat domain yang diakses per perangkat (termasuk `IP Tujuan` bila domain tanpa DNS/PTR), filter domain/kategori/rentang waktu, aksi cepat limit/blokir. Membuka detail per perangkat otomatis tercatat di Audit Log demi transparansi privasi. |
| **Monitor Link ISP** (`/isp`) | Status STABIL (UP) / TIDAK STABIL (Flapping/Packet Loss) / PUTUS (DOWN) real-time, hitungan flapping & uptime 24 jam, daftar perangkat **Pin ISP Khusus (`FORCE-GMEDIA`/`FORCE-ASTINET`)**, grafik latency/packet loss, dan riwayat gangguan lengkap (termasuk partial packet loss sebagai bukti ke ISP). |
| **Alert & Telegram** (`/alerts`) | Pengaturan ambang batas alert per router, konfigurasi Bot Telegram + tombol Tes Kirim, jadwal laporan otomatis, dan riwayat kejadian alert. |
| **Laporan & Export** (`/reports`) | Analisa kebijakan lengkap (KPI 6 kartu, rekomendasi otomatis, jam sibuk, top boros, top kategori, top domain, kesehatan ISP, dan **Audit Duplikat IP Lintas Router dengan tombol cleanup 1-klik**). Tersedia export **PDF (8 bagian)** dan **Excel `.xlsx` (8 sheet)**. |
| **Audit Log** (`/audit-logs`) | Jejak audit permanen seluruh tindakan Admin/Teknisi, bisa difilter dan di-export CSV. |
| **Pengaturan Router** (`/settings/router`) | Kelola multi-router (tambah/edit/hapus), tes koneksi API Read & Write terpisah, pemicu Poll Sekarang, atur jadwal jam kerja, batas baca koneksi, retensi data, dan generator skrip RouterOS siap tempel. |
| **Manajemen Pengguna** (`/users`) | Tambah/edit/nonaktifkan akun Admin Jaringan dan Teknisi. |

---

## 8. Panduan Operasional, Deploy Server & Troubleshooting

### A. Update Aplikasi di Server Production (`192.168.25.50:8002`)

Setiap kali ada pembaruan kode di repository Git (`https://github.com/ilikcute/Monjarku`, branch `main`), jalankan urutan berikut di folder proyek server:

```powershell
git pull origin main
composer install --no-dev --optimize-autoloader
php artisan migrate --force
npm install
npm run build
php artisan optimize:clear
php artisan netwatch:poll
```

### B. Pemasangan Scheduler Background (Hanya Sekali di Server Baru)

```powershell
powershell -ExecutionPolicy Bypass -File scripts\install-windows-scheduler.ps1 -PhpPath "D:\laragon\bin\php\php-8.5.12-Win32-vs17-x64\php.exe"
```

### C. Troubleshooting Cepat Masalah Umum

| Gejala | Penyebab Paling Umum | Solusi Cepat |
| :--- | :--- | :--- |
| **Grafik Dashboard kosong saat dibuka dari IP lain / server baru** | Scheduler belum berjalan sehingga tabel `traffic_metrics` kosong, atau `APP_URL` / Vite build belum dijalankan. | Jalankan `php artisan netwatch:poll`, pastikan task `NetWatch_Laravel_Scheduler` aktif di Windows Task Scheduler, dan jalankan `npm run build`. |
| **Router tampil `OFFLINE` di Monjarku** | IP server Monjarku belum masuk whitelist `/ip service set api address=...` di MikroTik, atau akun API Read berubah. | Cek menu **Pengaturan Router → Tes Koneksi**, pastikan IP `192.168.25.50/32` ada di whitelist API port `8728` MikroTik. |
| **Website kerja baru terblokir pada user Pola B** | Domain/CDN website tersebut belum masuk daftar whitelist `tls-host` di chain `netwatch-only-chat-google`. | Cek domain yang diakses di menu **Aktivitas Pengguna**, lalu tambahkan rule `accept protocol=tcp dst-port=443 tls-host=<domain>` di chain `netwatch-only-chat-google` **tepat di atas** rule `nw-b: Reject all other HTTPS domains` pada ketiga router. |
| **Domain banyak tampil `(trafik-ip-langsung)` di 237/238** | Klien/AP WiFi memakai DNS internal (`192.168.25.246`) langsung lewat Core Switch tanpa melewati DNS MikroTik 237/238. | Arahkan DNS pada AP WiFi ke IP gateway MikroTik masing-masing (MikroTik sudah meneruskan ke `192.168.25.246, 192.168.25.237`), dan cek kolom `IP Tujuan` di menu Aktivitas. |
| **1 IP muncul di dua router berbeda** | IP pernah dipindah gedung/router tapi lupa dihapus dari `ALLOWED-INTERNET` atau Pola B di router lama. | Buka menu **Laporan → Audit Duplikat IP Lintas Router**, cek rekomendasi **Router Utama**, lalu klik **Hapus dari {Router Lama}**. |
| **Limit bandwidth tidak bisa dihapus dari Monjarku** | Queue tersebut adalah Simple Queue manual grup (mis. `1.1 VIP & Server`), bukan queue `netwatch-<IP>`. | Sengaja dilindungi Monjarku; ubah keanggotaan grup manual langsung melalui Winbox. |

---

## 9. Blueprint Pengembangan & Skalabilitas Masa Depan

Bagian ini dirancang khusus bagi tim IT & developer yang akan mengembangkan Monjarku ke skala lebih besar.

### 9.1 Cara Menambah Router ke-4 / Cabang Baru

#### Langkah di MikroTik Baru:
1. Buat akun API Read (`policy=read,api,test`) dan API Write (`policy=read,write,api,test`), aktifkan `/ip service api` port `8728` dan kunci `address=` hanya untuk IP server Monjarku.
2. Buat interface list `LAN` & `WAN`, aktifkan DNS `allow-remote-requests=yes` (`cache-size=8192KiB`), serta pasang NAT `netwatch-dns-redirect-udp/tcp`.
3. Pasang baseline firewall (`input` & `forward`), address-list `ALLOWED-INTERNET`, `netwatch-doh-servers`, `netwatch-telegram-cidr`, chain Pola A (`netwatch-block-game-sosmed`), chain Pola B (`netwatch-only-chat-google`), dan Mangle `nw-detect-tls` (bisa salin langsung dari menu **Pengaturan Router → Skrip Setup MikroTik** atau ekspor dari MikroTik 236/237/238).
4. Buat Simple Queue `0.1–0.4 Bypass Lokal/HO`, `1. Parent Total`, dan `1.1–1.4 Child PCQ` sesuai kapasitas ISP router baru.

#### Langkah di Web Monjarku:
1. Buka **Pengaturan Router → Tambah Router Baru**, isi nama, IP host, port `8728`, kredensial Read & Write, interface WAN, kapasitas Mbps, target ping ISP, dan `connection_read_limit` (`4000`).
2. Klik **Tes Koneksi (Read & Write)** hingga keduanya hijau, lalu klik **Poll Sekarang**.
3. Seluruh grafik multi-router, kartu KPI, daftar perangkat, laporan, dan audit duplikat IP **otomatis mengenali router ke-4 tanpa mengubah satu baris kode pun**.

---

### 9.2 Cara Menambah Fitur Baru Tanpa Merusak Pola Kode

Monjarku sengaja dibangun dengan pola arsitektur berlapis yang sederhana dan konsisten. Setiap fitur baru cukup mengikuti alur 6 langkah ini:

1. **Skema Data:** Buat migrasi baru di `database/migrations/` (jangan pernah mengedit migrasi lama yang sudah jalan di production; selalu tambah indeks komposit untuk kolom yang sering difilter/diurutkan).
2. **Model:** Daftarkan kolom baru di `$fillable`, `casts()`, dan konstanta pada model terkait di `app/Models/`.
3. **Logika Bisnis (Service):** Taruh seluruh aturan bisnis dan komunikasi MikroTik di `app/Services/` (bukan di Controller!). Untuk operasi MikroTik baru, deklarasikan dulu di `app/Contracts/MikroTikClient.php` lalu implementasikan di `app/Services/MikroTik/RouterOsV6Client.php` (selalu pakai `assertSafeIp`/`assertSafeComment` untuk mencegah injeksi parameter API).
4. **Controller & RBAC:** Buat endpoint tipis di `app/Http/Controllers/`, wajib pasang `Gate::authorize(...)` dari `AppServiceProvider`, validasi input ketat, dan panggil `AuditLogger::record()` untuk setiap perubahan state.
5. **Frontend Vue/Inertia:** Tambahkan tampilan di `resources/js/Pages/` atau komponen pakai-ulang di `resources/js/Components/`. Gunakan `useTableSort.js` + `SortableTh.vue` untuk tabel baru agar konsisten mendukung sorting.
6. **Pengujian & Standar Kode:** Tambah test Pest di `tests/Feature/` atau `tests/Unit/`, lalu jalankan `vendor/bin/pint --dirty`, `vendor/bin/pest`, dan `npm run build` sebelum commit.

---

### 9.3 Rencana Skalabilitas Jika Router Bertambah (>10–20 Router)

Kode Monjarku sudah menyiapkan penanda batas skalabilitas (`shortcut:` comments di dalam kode) agar transisi dari skala kantor (3 router) ke skala regional/enterprise (>20 router) jelas dan terukur:

| Titik Batas Saat Ini | Dampak Jika Melewati Batas | Solusi Upgrade Terstruktur (Blueprint) |
| :--- | :--- | :--- |
| **Polling Sekuensial di `netwatch:poll`** (saat ini ~10–15 dtk/router → 3 router = ~30–40 dtk) | Jika router > 5–6 unit, total waktu polling melebihi 60 detik sehingga jadwal 1 menit saling menunggu. | Ubah `netwatch:poll` agar men-dispatch `PollRouterJob::dispatch($router)` secara **paralel** ke Laravel Queue Worker (Redis + 4–8 worker proses / Supervisor / Horizon). |
| **Cache Tunggal (`netwatch:shared_dns_cache` maks 10k IP & `netwatch:ptr_cache` maks 4k IP)** | Pada >20 router, ukuran payload cache tunggal bisa melambat saat serialize/unserialize file/DB cache. | Pindah `CACHE_STORE` ke **Redis** (simpan per-key dengan TTL otomatis) atau tabel DB terindeks `ip_domain_cache`. |
| **Database Tunggal Tanpa Partisi (`traffic_metrics`, `device_traffic_samples`, `domain_activities`)** | Pada >20 router dengan retensi >90 hari, ukuran tabel raw bisa menembus puluhan juta baris. | Gunakan **MySQL 8 / PostgreSQL** dengan partisi bulanan (*range partitioning* pada `recorded_at`), atau aktifkan *read-replica* untuk query halaman Laporan. |
| **Dukungan RouterOS v7 (REST API)** | Router MikroTik generasi baru memakai RouterOS v7 yang punya REST API HTTPS native dan perubahan sintaks kecil pada beberapa menu. | Karena seluruh service Monjarku sudah bergantung pada interface **`App\Contracts\MikroTikClient`**, cukup buat kelas baru `RouterOsV7RestClient implements MikroTikClient` dan pilih implementasi berdasarkan kolom `routeros_version` / `api_driver` tanpa mengubah `PollingService` maupun `RouterControlService`! |
| **Arsitektur Multi-Cabang / Multi-Tenant** | Jika Monjarku dipakai memantau beberapa cabang kota dengan Admin cabang terpisah. | Tambah tabel `branches` (atau `sites`), relasikan `routers.branch_id` dan `users.branch_id`, lalu batasi `ActiveRouterResolver` berdasarkan cabang milik user yang login. |

---

### 9.4 Backlog Rekomendasi Peningkatan Berikutnya

Beberapa pengembangan bernilai tinggi yang sudah teridentifikasi dari kondisi live jaringan kantor saat ini:

1. **Integrasi Read-Only ke `Cascade-YOG` (`192.168.25.241`) / DHCP Server (`192.168.25.246`):** Untuk menarik tabel ARP & DHCP Layer 2 asli sehingga Monjarku bisa menampilkan **MAC address & vendor asli (Apple, Samsung, Dell, Asus, TP-Link)** untuk 100% perangkat klien, meningkatkan akurasi deteksi HP vs Komputer dari ~70% menjadi >95%.
2. **Standarisasi DNS Access Point & Pemisahan Mode Bridge AP:** Mengarahkan DNS AP WiFi (`192.168.125.19`, `192.168.25.20`, `192.168.25.53`) ke gateway MikroTik masing-masing (agar 100% DNS masuk cache router), dan bila memungkinkan mengubah AP mode NAT seperti `RB CEKLIST POS SATPAM` (`192.168.125.19`) ke mode Bridge agar tiap HP terpantau per perangkat.
3. **Pembersihan 23 IP Duplikat Lintas Router & Konsistensi Firewall 237:** Membersihkan IP yang masih dobel antar router 236/237/238 lewat halaman `/reports`, serta melengkapi komentar pada 2 rule `reject BLOCKED` di MikroTik 237 agar seluruh log/audit 3 router 100% seragam.
4. **Backup Konfigurasi Otomatis MikroTik:** Menambahkan jadwal mingguan `/export` konfigurasi MikroTik (disimpan terenkripsi/aman di server) beserta diff perubahan antar minggu untuk pemulihan cepat jika hardware router rusak.
5. **Enkripsi API RouterOS (`api-ssl` Port `8729`):** Mengaktifkan sertifikat TLS lokal pada MikroTik agar komunikasi API antara server Monjarku dan 3 router terenkripsi penuh meski berada di jaringan internal.
