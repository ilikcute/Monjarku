# PRD: NetWatch (Monitoring & Kontrol Jaringan MikroTik)

> **Nama sementara:** NetWatch
> **Versi dokumen:** 1.0
> **Tanggal:** 10 Desember 2026
> **Lokasi file:** `.agents/PRD.md`
> **Stack:** Laravel + Vue 3 + Inertia.js + Tailwind CSS + Pinia
> **Perangkat target:** MikroTik RouterOS v6 (API klasik, port 8728/8729)

---

## Bagian 1: Visi & Tujuan Produk

### Visi Produk

Menjadi pusat kendali jaringan kantor yang membuat tim IT langsung tahu **siapa, aplikasi apa, dan kapan** bandwidth terserap, tanpa menebak-nebak dan tanpa harus membuka Winbox. Dashboard dan laporan dirancang agar mudah dipahami, dan tim IT mendapat peringatan lewat Telegram sebelum pengguna mulai mengeluh.

### Tujuan Utama

1. **Mengetahui penyebab internet lambat dalam hitungan menit.** Indikator: tim IT bisa mengidentifikasi top user/perangkat pemakai bandwidth dari dashboard dalam < 2 menit, tanpa membuka Winbox.
2. **Memberi visibilitas jenis pemakaian bandwidth** (game online, download besar, sosmed). Indikator: laporan harian/mingguan menampilkan pemakaian per user/perangkat dan per kategori layanan.
3. **Mengetahui aktivitas tiap user: website/layanan yang diakses, bandwidth yang dipakai, dan sejak kapan.** Indikator: untuk setiap user aktif tersedia daftar domain, bandwidth, waktu mulai, dan durasi.
4. **Mengelola pengaturan MikroTik dari web.** Indikator: aksi umum (limit bandwidth, blokir/izinkan perangkat) bisa dilakukan lewat web via API, dengan catatan riwayat perubahan (audit log).
5. **Peringatan dini realtime.** Indikator: notifikasi Telegram terkirim < 1 menit setelah kondisi ambang terlewati (bandwidth jenuh, link ISP putus, user melebihi batas).

### Value Proposition

- **Dashboard sesuai kebutuhan kantor sendiri**: bahasa Indonesia, tampilan sederhana, fokus pada pertanyaan "kenapa lambat?".
- **Monitoring + kontrol dalam satu tempat**: lihat masalah dan langsung ambil tindakan di MikroTik lewat web, tidak perlu pindah ke Winbox.
- **Notifikasi proaktif**: tim IT diberi tahu lewat Telegram sebelum keluhan masuk.

---

## Bagian 2: User Persona

### Persona 1: Rahmad, Administrator Jaringan (pengguna utama)

- **Usia/Pekerjaan:** 28-35 tahun, staf IT yang mengelola jaringan, server, dan aplikasi kantor
- **Level Teknis:** Mahir. Paham MikroTik dan Winbox, tapi tidak punya waktu memantau jaringan sepanjang hari
- **Tujuan:** Menemukan penyebab internet lambat dengan cepat, menjaga bandwidth tetap adil untuk semua pegawai, dan mengatur MikroTik tanpa harus membuka Winbox
- **Pain Points:**
  - Keluhan "internet lambat" datang tanpa data pendukung, jadi harus menebak-nebak
  - Belum ada alat monitoring, sehingga tidak ada riwayat untuk dilihat kembali
  - Tidak tahu siapa atau perangkat mana yang sedang menyedot bandwidth (game online, download besar, sosmed)
  - Mengetahui masalah setelah pegawai complain, bukan sebelumnya
  - Setiap perubahan kecil (limit bandwidth, blokir perangkat) harus buka Winbox dulu
- **Motivasi:** Ingin kerja IT yang proaktif dan berbasis data, bukan reaktif. Data yang jelas juga membantu menjelaskan kondisi jaringan ke atasan dan menjadi dasar keputusan, misalnya upgrade paket ISP.

### Persona 2: Dimas, Teknisi IT Support (pengguna harian)

- **Usia/Pekerjaan:** 22-28 tahun, teknisi/helpdesk IT yang melayani keluhan pegawai
- **Level Teknis:** Menengah. Bisa troubleshooting dasar, tapi belum terbiasa dengan konfigurasi MikroTik tingkat lanjut
- **Tujuan:** Menjawab keluhan pegawai dengan cepat dan melakukan tindakan sederhana (misalnya membatasi bandwidth satu perangkat) tanpa risiko merusak konfigurasi router
- **Pain Points:**
  - Takut salah konfigurasi saat membuka Winbox karena akses penuh ke router
  - Tidak tahu harus mulai cek dari mana saat ada keluhan internet lambat
  - Harus menunggu admin senior untuk urusan yang sebenarnya sederhana
  - Notifikasi masalah jaringan tidak ada, jadi baru tahu saat pegawai datang
- **Motivasi:** Butuh dashboard yang jelas dan tindakan terbatas yang aman (hak akses sesuai peran) agar bisa menangani masalah sendiri dengan cepat dan percaya diri.

### Implikasi ke Desain Produk

- Dua level hak akses: **Admin** (semua fitur, termasuk setting MikroTik) dan **Teknisi** (melihat dashboard dan tindakan terbatas).
- Dashboard menjawab "kenapa lambat?" dalam satu layar; istilah teknis yang rumit disembunyikan di belakang tampilan sederhana.

---

## Bagian 3: User Stories

Format: `Sebagai [peran], saya ingin [tindakan], agar [manfaat].`

### Modul 1: Autentikasi & Hak Akses

1. Sebagai admin/teknisi, saya ingin login dengan akun pribadi, agar hanya tim IT yang bisa mengakses data jaringan.
2. Sebagai admin, saya ingin mengatur peran pengguna (Admin/Teknisi), agar teknisi hanya bisa melakukan tindakan yang aman.

### Modul 2: Dashboard Monitoring

3. Sebagai teknisi, saya ingin melihat ringkasan kondisi jaringan dalam satu layar (traffic WAN, CPU/RAM router, status link ISP), agar bisa langsung menilai apakah masalah ada di jaringan atau di tempat lain.
4. Sebagai admin, saya ingin melihat grafik traffic upload/download secara realtime per interface, agar tahu kapan bandwidth mulai jenuh.
5. Sebagai teknisi, saya ingin melihat daftar perangkat yang sedang terhubung (IP, MAC, hostname), agar bisa mengenali perangkat di jaringan.

### Modul 3: Analisis Pemakaian Bandwidth

6. Sebagai teknisi, saya ingin melihat daftar *top user* pemakai bandwidth saat ini, agar bisa menemukan penyebab internet lambat dalam hitungan menit.
7. Sebagai admin, saya ingin melihat pemakaian bandwidth per kategori (game online, sosmed, download besar), agar tahu jenis aktivitas yang menyedot bandwidth.
8. Sebagai teknisi, saya ingin melihat per user/perangkat: website/layanan yang sedang diakses, bandwidth yang dipakai, dan sejak kapan aktivitas itu berlangsung, agar bisa menentukan siapa yang perlu ditindak saat internet lambat.
9. Sebagai admin, saya ingin tahu perangkat mana yang mencoba menghindari DNS router, agar pemantauan tetap akurat dan celahnya bisa ditutup.
10. Sebagai admin, saya ingin melihat riwayat pemakaian bandwidth per jam/hari/minggu, agar bisa menelusuri kapan masalah terjadi dan melihat polanya.

### Modul 4: Kontrol MikroTik dari Web

11. Sebagai admin, saya ingin mengatur batas bandwidth (limit) untuk user atau perangkat dari web, agar tidak perlu membuka Winbox.
12. Sebagai admin, saya ingin memblokir atau mengizinkan perangkat/IP dari web, agar bisa menindak penyalahgunaan dengan cepat.
13. Sebagai admin, saya ingin semua perubahan konfigurasi tercatat (siapa, apa, kapan), agar ada jejak audit bila terjadi masalah.

### Modul 5: Notifikasi Realtime

14. Sebagai admin, saya ingin menerima notifikasi Telegram saat bandwidth melewati ambang batas atau link ISP putus, agar bisa bertindak sebelum pegawai mengeluh.
15. Sebagai admin, saya ingin mengatur ambang batas dan penerima notifikasi, agar peringatan sesuai kebutuhan dan tidak terlalu berisik.

### Modul 6: Laporan

16. Sebagai admin, saya ingin laporan harian/mingguan yang mudah dipahami (top user, kategori terbesar, jam tersibuk), agar bisa dijadikan bahan evaluasi.
17. Sebagai admin, saya ingin mengekspor laporan ke PDF/Excel, agar bisa dibagikan ke atasan sebagai dasar keputusan, misalnya upgrade paket ISP.

*(Total 17 user stories)*

---

## Bagian 4: Functional Requirements

### Modul 1: Autentikasi & Hak Akses

**FR-01: Login Pengguna**
- **Input:** Email/username, password
- **Proses:** Verifikasi kredensial, buat sesi, catat waktu login terakhir
- **Output:** Masuk ke dashboard sesuai peran
- **Aturan Bisnis:** 5x gagal = blokir 15 menit; tidak ada registrasi publik (akun dibuat admin)

**FR-02: Manajemen Pengguna & Peran**
- **Input:** Nama, email, password, peran (Admin/Teknisi), status aktif
- **Proses:** Simpan akun, tetapkan peran, nonaktifkan akun bila perlu
- **Output:** Daftar pengguna terbarui
- **Aturan Bisnis:** Hanya Admin yang bisa mengelola pengguna; Teknisi hanya bisa melihat dan melakukan tindakan terbatas (lihat FR-12 dan FR-13); minimal 1 Admin aktif harus selalu ada

### Modul 2: Pengambilan Data & Dashboard

**FR-03: Polling Data MikroTik Terjadwal**
- **Input:** Jadwal (default traffic/resource tiap 1 menit, koneksi aktif tiap 30-60 detik), kredensial API read-only (RouterOS v6, port 8728/8729)
- **Proses:** Ambil data interface (rx/tx byte), resource router, DHCP lease, simple queue, koneksi aktif (`/ip firewall connection`), dan DNS cache; hitung rate dari selisih counter; simpan ke database
- **Output:** Data historis tersimpan
- **Aturan Bisnis:** Jika counter lebih kecil dari polling sebelumnya (router reboot), abaikan selisih itu; jika router tidak terjangkau, catat sebagai "offline" dan picu alert (FR-16); polling tidak boleh tumpang tindih; ada batas jumlah koneksi yang dibaca per siklus agar router tidak terbebani

**FR-04: Dashboard Ringkasan**
- **Input:** Rentang waktu (default: live)
- **Proses:** Gabungkan data terbaru: traffic WAN, CPU/RAM, uptime, status link ISP, jumlah perangkat aktif, 5 top user
- **Output:** Satu halaman ringkasan dengan indikator status berwarna (normal/waspada/kritis)
- **Aturan Bisnis:** Data otomatis diperbarui tiap 10-30 detik; semua istilah dalam Bahasa Indonesia

**FR-05: Grafik Traffic Interface**
- **Input:** Interface, rentang waktu (live, 1 jam, 24 jam, 7 hari, 30 hari)
- **Proses:** Ambil data dari database, agregasi sesuai rentang
- **Output:** Grafik upload/download
- **Aturan Bisnis:** Satuan otomatis (Kbps/Mbps); interface yang ditampilkan bisa dipilih Admin

**FR-06: Daftar Perangkat Terhubung**
- **Input:** Filter (IP, MAC, hostname), urutan
- **Proses:** Gabungkan data DHCP lease dan ARP
- **Output:** Tabel perangkat (IP, MAC, hostname, status, terakhir terlihat)
- **Aturan Bisnis:** Admin bisa memberi nama/label pada perangkat (misalnya "Laptop Bu Ani") agar mudah dikenali

### Modul 3: Analisis Pemakaian Bandwidth

**FR-07: Top User Pemakai Bandwidth**
- **Input:** Rentang waktu (live s/d 30 hari), jumlah teratas (default 10)
- **Proses:** Ambil data dari Simple Queue/accounting per IP, urutkan berdasarkan pemakaian
- **Output:** Daftar top user: upload, download, total, persentase dari total bandwidth
- **Aturan Bisnis:** Tampilan live memakai data polling terbaru; ada tombol aksi cepat ke FR-12/FR-13 sesuai hak akses

**FR-08: Pemakaian per Kategori Layanan**
- **Input:** Rentang waktu, kategori (game online, sosmed, download besar)
- **Proses:** Baca counter dari aturan firewall MikroTik (address-list/Layer7) yang sudah disiapkan, simpan per polling
- **Output:** Grafik dan tabel pemakaian per kategori, per user
- **Aturan Bisnis:** Hasil bersifat **perkiraan** dan harus ditandai demikian di UI; daftar domain/aturan kategori bisa diubah Admin; "download besar" dideteksi dari ukuran/durasi koneksi, bukan nama situs

**FR-09: Aktivitas Pengguna (Website, Bandwidth, Durasi)**
- **Input:** User/perangkat (opsional), rentang waktu (live s/d 30 hari), filter domain/kategori
- **Proses:**
  1. Setiap polling, ambil koneksi aktif per IP (`/ip firewall connection`): tujuan, jumlah byte, status koneksi
  2. Petakan IP tujuan ke nama domain lewat DNS cache router (`/ip dns cache`) dan, bila tersedia, pencocokan nama host TLS pada firewall
  3. Gabungkan per user + domain, hitung bandwidth dari selisih byte antar polling
  4. Hitung durasi: aktivitas dianggap satu sesi selama domain terdeteksi berturut-turut; sesi berakhir bila tidak terlihat > N menit (default 5)
- **Output:** Tabel per user: domain/layanan, kategori (game/sosmed/download/lainnya), bandwidth (up/down/total), **mulai sejak**, **durasi**, status (aktif/selesai)
- **Aturan Bisnis:**
  - Yang tercatat hanya **nama domain**, bukan URL/path atau isi, karena lalu lintas HTTPS terenkripsi
  - Domain dari CDN bisa tampil sebagai nama CDN, jadi tandai sebagai perkiraan
  - Perangkat yang terdeteksi tidak lewat DNS router ditandai "domain tidak terpantau" di UI, bukan ditampilkan seolah-olah tidak ada aktivitas
  - Satu klik pada baris menuju aksi limit/blokir (FR-12/FR-13) sesuai hak akses
  - Domain bisa dipetakan ke kategori oleh Admin (misalnya `*.tiktok.com` → Sosmed)
  - Setiap pembukaan detail aktivitas per user dicatat di audit log (FR-14)

**FR-10: Deteksi Bypass DNS**
- **Input:** Counter aturan firewall (DNS keluar langsung ke server publik, port 853, alamat DoH yang dikenal)
- **Proses:** Baca counter per IP sumber tiap polling; tandai perangkat yang masih mencoba DNS di luar router
- **Output:** Daftar perangkat "kemungkinan menghindari pemantauan" beserta jenisnya (DNS publik / DoT / DoH)
- **Aturan Bisnis:** Hanya informasi untuk tim IT, tidak otomatis memblokir; alert opsional ke Telegram lewat FR-16; data masuk audit log

**FR-11: Riwayat & Agregasi Data**
- **Input:** Data mentah hasil polling
- **Proses:** Agregasi otomatis per jam dan per hari; hapus data yang melewati masa simpan
- **Output:** Data historis ringan untuk grafik jangka panjang
- **Aturan Bisnis:** Data mentah traffic disimpan minimal 30 hari; data agregat disimpan lebih lama (usulan 12 bulan); data aktivitas per domain (FR-09) disimpan **30 hari**, lalu dihapus atau diringkas per kategori

### Modul 4: Kontrol MikroTik dari Web

**FR-12: Atur Batas Bandwidth (Limit)**
- **Input:** Target (IP/perangkat/queue), batas upload dan download
- **Proses:** Buat atau ubah Simple Queue (`max-limit`) lewat API menggunakan kredensial tulis
- **Output:** Konfirmasi berhasil/gagal, queue terbarui
- **Aturan Bisnis:** Hanya Admin; wajib konfirmasi sebelum diterapkan; catat ke audit log (FR-14); user API tulis terpisah dari user baca

**FR-13: Blokir / Izinkan Perangkat**
- **Input:** IP atau MAC, aksi (blokir/izinkan), alasan, durasi (opsional)
- **Proses:** Tambah atau hapus entri di address-list MikroTik yang terhubung ke aturan firewall drop
- **Output:** Status perangkat berubah, konfirmasi ditampilkan
- **Aturan Bisnis:** Admin bisa semua aksi; Teknisi hanya bisa blokir sementara (maks. durasi ditentukan Admin); IP gateway/server penting masuk daftar proteksi dan tidak bisa diblokir

**FR-14: Audit Log Perubahan**
- **Input:** Setiap aksi yang mengubah konfigurasi (FR-12, FR-13, FR-15) dan pembukaan detail aktivitas user (FR-09)
- **Proses:** Simpan siapa, aksi apa, target, nilai sebelum/sesudah, waktu, hasil
- **Output:** Halaman riwayat yang bisa difilter dan diekspor
- **Aturan Bisnis:** Log tidak bisa diedit atau dihapus lewat aplikasi

**FR-15: Pengaturan Koneksi Router**
- **Input:** Host, port, kredensial baca dan tulis, opsi SSL
- **Proses:** Simpan terenkripsi; tombol "Tes Koneksi" yang memeriksa hak akses
- **Output:** Status koneksi dan hak akses (baca/tulis)
- **Aturan Bisnis:** Hanya Admin; kredensial disimpan terenkripsi dan tidak pernah ditampilkan ulang

### Modul 5: Notifikasi Realtime

**FR-16: Aturan Alert**
- **Input:** Jenis kondisi (traffic WAN melewati X% kapasitas selama Y menit, link ISP putus, router tidak terjangkau, user melewati batas pemakaian, CPU router tinggi, bypass DNS terdeteksi), ambang batas, penerima
- **Proses:** Evaluasi tiap siklus polling; buat alert saat kondisi terpenuhi dan saat kembali normal
- **Output:** Alert tercatat dan dikirim lewat FR-17
- **Aturan Bisnis:** Cooldown agar alert yang sama tidak dikirim berulang (default 15 menit); Admin bisa mengaktifkan/menonaktifkan tiap aturan

**FR-17: Pengiriman Notifikasi Telegram**
- **Input:** Pesan alert, token bot, chat ID (grup/personal)
- **Proses:** Kirim lewat Telegram Bot API menggunakan antrean (queue) agar tidak menghambat polling
- **Output:** Pesan terkirim, status tercatat
- **Aturan Bisnis:** Pesan berisi jenis masalah, waktu, nilai saat ini, dan tautan ke dashboard; coba ulang bila gagal (maks. 3x); WhatsApp ditunda ke V2

**FR-18: Pemantauan Status Link ISP**
- **Input:** Target ping (misalnya 8.8.8.8 dan gateway ISP), interval
- **Proses:** Cek lewat ping/netwatch MikroTik, hitung latency dan packet loss
- **Output:** Status link (up/down), latency, riwayat gangguan
- **Aturan Bisnis:** Dianggap putus setelah N kali gagal berturut-turut (bukan sekali gagal); riwayat gangguan bisa dipakai sebagai bukti ke ISP

### Modul 6: Laporan

**FR-19: Laporan Harian/Mingguan**
- **Input:** Periode (harian/mingguan/rentang kustom)
- **Proses:** Rangkum data agregat: total traffic, top user, kategori terbesar, jam tersibuk, jumlah insiden/alert
- **Output:** Halaman laporan dengan ringkasan dan grafik yang mudah dipahami
- **Aturan Bisnis:** Laporan bisa dijadwalkan dikirim otomatis ke Telegram (ringkasan singkat)

**FR-20: Ekspor Laporan**
- **Input:** Laporan terpilih, format (PDF/Excel)
- **Proses:** Buat file dari data laporan
- **Output:** File siap unduh
- **Aturan Bisnis:** PDF untuk dibagikan ke atasan, Excel untuk analisis lanjutan

*(Total 20 FR)*

### Catatan Teknis

- FR-08, FR-10, FR-12, dan FR-13 mengharuskan **persiapan awal di MikroTik** (aturan mangle/address-list/Layer7, aturan firewall drop, redirect DNS). Script RouterOS siap tempel akan disediakan di Tech Spec.
- Pemetaan domain paling akurat bila semua perangkat memakai DNS router. Aturan NAT *redirect* DNS (port 53) memaksa perangkat yang diset manual ke 8.8.8.8/1.1.1.1 tetap lewat router; DoT (port 853) diblokir, dan DoH ditangani lewat address-list serta deteksi (FR-10).

---

## Bagian 5: Non-Functional Requirements

### Performa

- Halaman dashboard termuat < 2 detik dengan data 30 hari
- Respons API internal untuk data grafik < 500 ms
- Satu siklus polling MikroTik selesai < 15 detik, dan tidak tumpang tindih dengan siklus berikutnya
- Beban polling terhadap router rendah: kenaikan CPU router akibat aplikasi < 5%, dengan batas jumlah koneksi yang dibaca per siklus
- Notifikasi Telegram terkirim < 1 menit setelah kondisi alert terpenuhi
- Mendukung minimal 10 pengguna tim IT bersamaan

### Keamanan

- **Akses jaringan:** aplikasi hanya bisa diakses dari jaringan internal/VPN kantor, tidak dibuka ke internet publik
- **HTTPS wajib** untuk akses web; koneksi ke router memakai **api-ssl (8729)** bila memungkinkan
- **Pemisahan hak akses router:** user API **baca** (read-only) untuk monitoring dan user API **tulis** terpisah khusus fitur kontrol (FR-12, FR-13); keduanya dibatasi ke IP server aplikasi di MikroTik
- **Kredensial** router dan token bot Telegram disimpan **terenkripsi**, tidak pernah ditampilkan ulang di UI maupun log
- Password di-hash (bcrypt/argon2), pembatasan percobaan login (FR-01), sesi kedaluwarsa otomatis (usulan 8 jam tidak aktif)
- **Role-based access control** (Admin/Teknisi) ditegakkan di sisi server (Policy/Gate), bukan hanya disembunyikan di tampilan
- **Audit log** untuk semua perubahan konfigurasi dan pembukaan detail aktivitas user, tidak bisa diubah lewat aplikasi
- Validasi input ketat pada fitur kontrol (IP/MAC, nilai limit) untuk mencegah salah konfigurasi dan injeksi perintah ke router
- Proteksi: IP gateway, server penting, dan perangkat IT masuk daftar *protected* yang tidak bisa diblokir/dilimit

### Privasi & Kepatuhan Data

- Data aktivitas website per user **hanya** berupa nama domain, tanpa URL lengkap atau isi komunikasi
- Retensi: data aktivitas per domain 30 hari; traffic agregat lebih lama (usulan 12 bulan); data dihapus otomatis sesuai masa simpan
- Akses data aktivitas per user dibatasi untuk tim IT; sebaiknya ada **kebijakan penggunaan jaringan** kantor yang diketahui pegawai (selaras dengan prinsip transparansi UU PDP)

### Keandalan

- Jika router tidak terjangkau, aplikasi tetap berjalan, menampilkan status "offline" dan data terakhir, dan tidak error
- Kegagalan pengiriman notifikasi tidak menghentikan polling (pengiriman via antrean, coba ulang maks. 3x)
- Backup database harian otomatis, dengan prosedur pemulihan terdokumentasi
- Pemantauan kesehatan aplikasi sendiri: bila polling berhenti > 5 menit, tim IT mendapat peringatan

### Skalabilitas

- Target awal: 1 router, ±100-300 perangkat, riwayat 12 bulan
- Struktur data dan kode disiapkan agar bisa **menambah beberapa router/cabang** di V2 (tabel `routers`, bukan konfigurasi tunggal), meski V1 cukup satu router
- Tabel riwayat memakai indeks `[interface, waktu]` dan agregasi per jam/hari agar grafik tetap cepat

### Usability

- Bahasa Indonesia penuh, istilah teknis diberi penjelasan singkat (tooltip)
- Dashboard menjawab "kenapa lambat?" dalam satu layar, dengan indikator status berwarna (normal/waspada/kritis)
- Responsif (desktop utama, bisa dibuka dari tablet/HP untuk cek cepat)
- Dark mode (opsional)
- Aksi berisiko (limit, blokir) selalu meminta konfirmasi

### Maintainability

- Kode mengikuti praktik Laravel (service/action class, Form Request, Policy, antrean) dan didukung tes otomatis (Pest) untuk logika inti: perhitungan rate dari counter, deteksi sesi, aturan alert
- Konfigurasi (interval polling, ambang alert, masa retensi) bisa diatur tanpa mengubah kode
- Koneksi MikroTik dibungkus service class tersendiri, sehingga bila upgrade ke RouterOS v7 (REST API), cukup mengganti implementasi klien

---

## Bagian 6: Out of Scope & Dependensi

### Out of Scope (Tidak Dikerjakan di V1)

- **Notifikasi WhatsApp**: ditunda ke V2 karena butuh gateway pihak ketiga (biaya dan risiko pembatasan); V1 memakai Telegram
- **Inspeksi URL lengkap / isi lalu lintas HTTPS**: V1 hanya mencatat nama domain
- **Pemblokiran otomatis** berdasarkan kategori atau bypass DNS: V1 hanya mendeteksi dan memberi tahu, tindakan tetap manual oleh tim IT
- **Banyak router/cabang** dalam satu dashboard: struktur data disiapkan, fiturnya di V2
- **Dukungan RouterOS v7 (REST API)**: V1 fokus pada v6 (API klasik)
- **Portal/halaman untuk pegawai biasa** (misalnya melihat pemakaian sendiri) dan manajemen hotspot/voucher
- **Manajemen konfigurasi MikroTik tingkat lanjut** (routing, VPN, firewall bebas): V1 terbatas pada limit bandwidth dan blokir/izinkan perangkat
- **Prediksi/analitik berbasis AI** (deteksi anomali otomatis, perkiraan kebutuhan bandwidth)
- **Aplikasi mobile native**: cukup web responsif

### Dependensi

**Perangkat & jaringan**
- MikroTik RouterOS v6 dengan service API aktif (8728, atau api-ssl 8729) dan dua user API (baca dan tulis) yang dibatasi ke IP server
- Konfigurasi awal di router: redirect DNS (`allow-remote-requests`), pemblokiran DoT (port 853), address-list DoH, aturan counter untuk kategori layanan, dan address-list untuk blokir
- Server aplikasi di jaringan internal dengan IP tetap dan akses ke router

**Stack aplikasi**
- Laravel + Vue 3 + Inertia.js + Tailwind CSS + Pinia
- `evilfreelancer/routeros-api-php`: koneksi ke API MikroTik
- Laravel Scheduler + Queue (database/Redis): polling dan pengiriman notifikasi
- MySQL/MariaDB: penyimpanan data (PostgreSQL/TimescaleDB bila data time-series membesar)
- Chart.js atau ApexCharts: grafik
- Laravel DomPDF dan Laravel Excel (`maatwebsite/excel`): ekspor laporan
- Pest: pengujian otomatis

**Layanan eksternal**
- Telegram Bot API (token bot dan chat ID grup IT)
- Sertifikat HTTPS (internal CA atau Let's Encrypt jika memakai domain)

**Infrastruktur**
- Server/VM dengan PHP, web server, cron aktif untuk scheduler, dan worker antrean berjalan (Supervisor)
- Backup database harian

### Asumsi

- Perangkat pegawai secara default memakai DNS router; sisanya ditangani aturan redirect DNS
- Router menjalankan RouterOS v6 dan cukup kuat untuk polling tiap 30-60 detik tanpa terbebani
- Tim IT memegang kendali penuh atas router dan boleh menambah user API serta aturan firewall
- Server aplikasi selalu bisa menjangkau router; jika terputus, aplikasi menampilkan status offline
- Pegawai sudah diberi tahu lewat kebijakan penggunaan jaringan bahwa lalu lintas kantor dipantau
- Kategori layanan (game, sosmed, download besar) berupa **perkiraan** dan daftarnya disesuaikan oleh Admin seiring waktu
- Koneksi internet stabil untuk pengiriman notifikasi Telegram

---

## Langkah Berikutnya

1. Simpan dokumen ini sebagai `.agents/PRD.md` di root proyek Laravel.
2. Lanjut ke Tech Spec dengan perintah: `Buat Tech Spec berdasarkan PRD yang sudah dibuat`
