# From — Web Analytics & Monitoring

> **From raw data to clear reports.** — *From A to B.*

**From — Web Analytics & Monitoring** adalah aplikasi web SaaS multi-tenant *privacy-first web analytics* berbasis tracking snippet ringan (`t.js`, ±2,9 KB / ≈1,4 KB gzip) di `<head>` yang menyatukan analitik pengunjung, **SEO Diagnostic Lite**, **Security Header & TLS Hygiene Check**, serta **Uptime & Latency Monitor** dalam satu platform PHP native (PHP 8.1+) + MariaDB 10.11 / MySQL 8 + Tailwind CSS.

---

## Identitas Brand

Seluruh teks brand bersumber dari satu tempat: **`src/Core/Brand.php`**.

| Elemen | Nilai resmi |
| --- | --- |
| Nama | `From — Web Analytics & Monitoring` |
| Tagline | *From raw data to clear reports.* |
| Filosofi | **From A to B** |
| Meta title | `From — Web Analytics & Monitoring` |
| Meta description | `From — Web Analytics & Monitoring. Privacy-first multi-tenant web analytics, SEO diagnostic lite, security header & TLS hygiene, uptime/latency monitoring, and automated reporting. From raw data to clear reports.` |

**Modul & tagline modul** (`Brand::MODULES`):

| Kunci | Modul | Tagline |
| --- | --- | --- |
| `analytics` | Privacy-First Web Analytics | *From visits to clear insights* |
| `seo` | SEO Diagnostic Lite | *From hidden errors to search-ready pages* |
| `security` | Security Header & TLS Hygiene | *From blind spots to stronger protection* |
| `uptime` | Uptime & Latency Monitoring | *From silent downtime to instant awareness* |
| `reports` | Automated Reporting | *From daily logs to ready-to-share reports* |

**Microcopy** (`Brand::MICROCOPY`): empty state *From zero to insight — add your first domain to start monitoring.* · kondisi sehat *Everything looks healthy. From checks to peace of mind.* · ekspor *From daily logs to ready-to-share reports.*

**Tagline paket** (`config/config.php`): Free *Start From the essentials.* · Starter *Grow From data to decisions.* · Premium *Scale From monitoring to full visibility.* · Unlimited *(internal, superadmin — no monthly billing, no resource limits; tidak dijual dan tidak tampil di halaman billing).*

Judul tab memakai format `{Halaman} · From — Web Analytics & Monitoring` lewat `Brand::title()`. Admin dapat menimpa nama, tagline, dan meta description di **`/admin/settings` → grup Branding** (`branding.app_name`, `branding.tagline`, `branding.meta_description`).


---

## Fitur Utama

1. **Tracking Snippet (`t.js`, ±2,9 KB / ≈1,4 KB gzip) & Kualitas Data**
   - Embed sekali di `<head>`: `<script defer data-site-id="SITE_KEY" src="https://domain-from/t.js"></script>`.
   - Mencatat `pageview`, *active heartbeat* (tiap 25 detik hanya saat tab aktif), custom events (Premium), dan flush `pagehide`/`visibilitychange` via `navigator.sendBeacon`.
   - Bot filtering (client & server), normalisasi URL (*trailing slash*, *lowercase path*, pembersihan query non-`utm_*`), dan **Self-Exclusion toggle** (`localStorage` + cookie `from_ignore=1`).
   - **Privasi IP (Invariant #1):** Tidak pernah menyimpan IP mentah secara permanen di tabel analitik; memakai daily rotating hash `SHA256(IP + UserAgent + site_id + YYYY-MM-DD + server_salt)`.

2. **Dashboard Multi-Tenant (Light & Dark Mode)**
   - Auth lengkap (Register, Login, Logout, Reset Password), proteksi CSRF di seluruh form & mutasi API, enkripsi AES-256-GCM untuk rahasia sensitif (webhook URL/secret), dan Audit Log untuk aksi krusial.
   - Manajemen domain multi-tenant, `site_key` 16 karakter unik, dan zona waktu per domain (default `Asia/Jakarta`).
   - Metrik *real-time* (5 menit terakhir), Unique Visitors, Total Pageviews, Bounce Rate, Avg Active Duration, dimensi bertingkat paket (Pages, Countries, Device, Referrers, OS, Browser, UTM, Cities, Custom Events), filter tanggal (`Hari ini`, `7 Hari`, `30 Hari`, `Custom`), export **CSV** (Starter/Premium) & **`.xlsx`** murni PHP (Premium), serta *read-only share link* dengan watermark (Starter/Premium).
   - **Laporan lengkap gaya AWStats** (`/app/reports`) dengan pemilih bulan & tahun: summary, monthly history 12 bulan, days of month, days of week, distribusi jam, Locales TOP 25 **berbendera negara**, Hosts (visitor hash teranonimkan), Authenticated users (kosong by design), Robots/spiders TOP 25, visit duration, file type, downloads, Pages-URL TOP 25, OS, browsers, devices, connect-from, search keyphrases & keywords, serta HTTP status codes.
   - **Tampilan laporan berbasis diagram + siap cetak:** tabel panjang diganti grafik SVG murni (`src/Core/Chart.php` — bar, area, donut + legenda, bar horizontal) dalam grid 4 kolom yang rapat, tanpa JS library atau CDN.
   - **Chart.js lokal (`public/assets/vendor/chart.umd.js`) + Tailwind yang dibangun ulang** (`tools/tailwind-build`) sehingga tiap kartu punya padding konsisten (`p-4`), sumbu rapi, dan angka mentah selalu tampil di samping grafik (chip angka per bulan + baris meter berlabel nilai & persen).
   - **Ekspor gambar JPG untuk dicetak:** tombol *Unduh JPG* merender laporan satu halaman (A4 **portrait** 1240×1754) dari endpoint `/app/reports/export?year=YYYY&month=M` lalu merasterisasinya di browser (`canvas.toDataURL('image/jpeg', 0.94)`, skala 2×), sedangkan tautan **SVG** mengunduh vektor aslinya. Tersedia pula tombol *Cetak* dengan stylesheet `@media print` (sidebar/header/toolbar disembunyikan, grid 3 kolom, `@page A4 portrait`).

3. **Diagnostik & Monitoring Terpadu (SSRF-Protected)**
   - **SEO Diagnostic Lite:** `<title>`, meta description, canonical, robots/noindex, Open Graph, `<h1>`, `/robots.txt`, `/sitemap.xml`, serta *404/traffic hygiene* dari data kunjungan.
   - **Security Header & TLS Hygiene:** HSTS, CSP, X-Frame-Options, X-Content-Type-Options, Referrer-Policy, Permissions-Policy, redirect HTTP->HTTPS, masa berlaku SSL/TLS, skor & grade `A–F`, serta rekomendasi perbaikan praktis.
   - **Uptime & Latency Monitoring:** Probe berkala via cron dengan *retry/backoff* ringan, ambang *consecutive failure* sebelum status `DOWN`, riwayat uptime %, insiden, serta alert email/webhook dengan *cooldown* anti-spam.

4. **3 Paket Langganan, Kuota, Grace Period & Billing**
   - **Free (Rp0/bln):** 1 domain, 10.000 pv/bln, retensi 14 hari, metrik inti + real-time, audit keamanan/SEO manual terbatas (1x/hari), tanpa export/share link/alert uptime otomatis.
   - **Starter (Rp25.000/bln):** 5 domain, 150.000 pv/bln, retensi 6 bulan, + Referrer/OS/Browser/UTM, export CSV, 1 read-only share link (watermark), digest mingguan, SEO lite mingguan + uptime check berkala + alert email.
   - **Premium (Rp100.000/bln):** 25 domain, 1.000.000 pv/bln, retensi 2 tahun, + Kota, Custom Events, export CSV & `.xlsx`, read-only API key, multi-user/tim (hingga 5 seat), custom CNAME/proxy support, digest harian/mingguan, audit lebih sering + SSL expiry alert & webhook.
   - **Anti-Boncos & Grace Period (Invariant #5):** Saat kuota bulanan mencapai 100%, sistem memberikan *grace period* 3 hari (dengan notifikasi dashboard) sebelum mem-pause pencatatan baru (`429`).
   - **Downgrade Rule (Invariant #6):** Penurunan paket otomatis mengunci/nonaktifkan domain berlebih secara deterministik dan menyediakan alur interaktif pemilihan domain aktif/arsip di dashboard.
   - **Siklus Billing:** Status `trial`, `active`, `past_due`, `expired`, verifikasi pembayaran manual (`payment_logs`), serta webhook gateway idempoten (`POST /api/billing-webhook.php`).
   - **Aktivasi paket bergerbang (`SubscriptionService::requestPlanChange`):** tombol paket di `/app/billing` tidak pernah lagi mengaktifkan paket berbayar secara langsung. Turun paket (termasuk ke Free) berlaku seketika; naik paket/perpanjangan hanya aktif lewat `payment_logs` yang **diverifikasi admin** atau **webhook gateway**. Status langganan tidak pernah dibaca dari klien, dan tenant tidak lagi punya aksi `verify_payment` (hanya admin di `/admin/payments`).
   - **Uji coba sekali pakai:** setiap akun punya tepat satu trial paket berbayar (`users.trial_used_at`, durasi `BILLING_TRIAL_DAYS`, default 14 hari, maks 30). Masa trial tidak bisa dipakai untuk "pindah" ke paket berbayar lain secara gratis — pindah paket saat trial tetap butuh pembayaran, sedangkan batal ke Free tetap instan.
   - **Saklar operator:** grup konfigurasi **Billing & plans** di `/admin/settings` menyediakan `billing.self_service_upgrade` (default **off**) untuk demo/instalasi internal yang memang ingin peralihan paket instan, dan `billing.trial_enabled` untuk mematikan uji coba gratis.
   - **Paket internal `unlimited` (superadmin):** akun dengan `users.is_admin = 1` selalu memakai paket internal `unlimited` — **tanpa tagihan bulanan** (tanpa invoice, pengingat pembayaran, uji coba, atau kedaluwarsa) dan **tanpa batas resource**: 100.000 domain, 1 M pageview/bulan, retensi data 10 tahun (data mentah 1 tahun), semua dimensi, ekspor CSV/`.xlsx`, API key, anggota tim, share link, webhook alert, serta audit SEO/keamanan & uptime. Paket ini tidak pernah dijual: `SubscriptionService::publicPlans()` menyembunyikannya dari `/app/billing` dan `GET /api/billing.php`, dan seluruh aksi billing (`change_plan`, `submit_manual_payment`, webhook gateway, konsol admin) menolak akun superadmin dengan pesan yang jelas. Hak superadmin bisa dicabut kapan saja; paket tersimpan tenant tidak diubah sehingga akun kembali ke paket aslinya.
   - **Konfigurasi pembayaran lewat antarmuka:** rekening bank, nama pemilik, QRIS, instruksi transfer, merchant ID, API key gateway & webhook secret (terenkripsi), serta saklar `payment.enabled` dan `payment.auto_activate_on_paid`. Admin dapat mencatat pembayaran manual, menandai lunas (otomatis mengaktifkan paket), pending, atau gagal.

5. **Panel Superadmin (`/admin`) — Back-Office Operator**
   - Ringkasan platform: jumlah tenant aktif/ditangguhkan, domain aktif/terkunci, pageview hari ini & 7 hari, pendapatan bulan berjalan, pembayaran menunggu, insiden uptime terbuka, distribusi paket, dan kesehatan `cron_state`.
   - Manajemen tenant: pencarian & filter (paket, status), detail per tenant (langganan, kuota, domain, pembayaran, API key, audit), **tangguhkan/aktifkan akun**, **ubah paket manual** (hasil verifikasi transfer), serta **beri/cabut hak superadmin**.
   - Manajemen domain: kunci/arsipkan domain dengan alasan (collector langsung menolak `403 SITE_LOCKED`, cron uptime/audit melewatinya) dan buka kembali.
   - Daftar pembayaran (total lunas, menunggu verifikasi) dan **audit log global** dengan pencarian aksi/email.
   - **Guard rail:** CSRF wajib pada setiap mutasi, penangguhan otomatis mencabut seluruh API key dan memblokir login/sesi, tidak bisa menangguhkan atau mencabut superadmin milik sendiri, dan superadmin aktif terakhir tidak bisa dihapus. Semua aksi tercatat di `audit_logs` dengan `admin.*`.

---

## Struktur Direktori (Konfigurasi di Luar Akses Publik)

```text
from/
├── public/                 # Satu-satunya DocumentRoot publik (web-accessible)
│   ├── index.php           # Front controller & routing web
│   ├── t.js                # Tracking snippet ringan (±2,9 KB, ≈1,4 KB gzip)
│   ├── api/                # REST / AJAX endpoints (collect, stats, audits, uptime, billing, export, dll.)
│   └── assets/             # CSS (Tailwind lokal light/dark) & JS (vanilla AJAX + SVG chart); favicon.svg/.ico/.png di root public/
├── src/                    # Kode inti PHP 8.1+ (di luar public/, strict_types=1)
│   ├── Core/               # Database (PDO + migrasi bertahap), Security (CSRF/CORS/IP Hash/search parser), Crypto (AES-GCM), SsrfGuard, Logger, Cache, RateLimiter
│   ├── Services/           # Auth, Admin, Sites, Tracking, Analytics, Billing, SeoAuditor, SecurityAuditor, UptimeMonitor, Alerts
│   ├── Http/               # AdminRouter (back-office /admin/*)
│   └── Views/              # Antarmuka Tailwind CSS (Light & Dark Mode), termasuk Views/admin/
├── config/                 # Konfigurasi & rahasia (di luar public/, muat dari env / local.php)
├── database/               # Skema MariaDB 10.11 / MySQL 8 (database.sql) & mirror SQLite
├── cron/                   # Cron Runner Tunggal (run.php berbasis flock) + modul tugas terpisah
├── scripts/                # Skrip backup DB (mysqldump tanpa DEFINER + rsync), restore, dan seed demo
├── storage/                # Log berotasi+gzip, cache, lock flock, GeoLite2 .mmdb opsional, cadangan DB
└── tests/                  # Suite pengujian otomatis untuk seluruh invariant & alur bisnis
```

---

## Persyaratan Sistem

- **PHP 8.1+** (ekstensi: `pdo`, `pdo_mysql` untuk MariaDB/MySQL, `pdo_sqlite` opsional untuk mode lokal/preview, `curl`, `mbstring`, `openssl`, `json`, `zip`).
- **MariaDB 10.11+ / MySQL 8.0+** (direkomendasikan untuk produksi; mode SQLite 3 didukung otomatis untuk pengembangan/preview tanpa instalasi DB).
- Web server (Nginx / Apache) dengan `DocumentRoot` diarahkan ke folder `public/`.
- Cron job sistem (`crontab`) untuk menjalankan `php /path/to/from/cron/run.php` setiap 5 menit.

---

## Instalasi Cepat (Produksi — MariaDB 10.11 / MySQL 8)

1. **Salin konfigurasi & amankan rahasia di luar akses publik:**
   ```bash
   cp .env.example .env
   # Atau simpan rahasia di luar direktori web: ../from-secrets/local.php
   ```
2. **Impor skema database** (database harus sudah ada & memakai `utf8mb4`):
   ```bash
   mysql -u root -p -e "CREATE DATABASE IF NOT EXISTS from_analytics CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   mysql -u root -p from_analytics < database/database.sql
   # via phpMyAdmin: pilih database tujuan lebih dulu, lalu tab "Import" -> database/database.sql
   ```

   **Verifikasi hasil import** (memeriksa 20 tabel, seluruh kolom, foreign key, indeks unik roll-up, serta charset):
   ```bash
   php scripts/check_schema.php              # cek DDL + database aktif sesuai .env
   php scripts/check_schema.php --ddl-only   # cek berkas DDL saja (tanpa koneksi)
   ```

   Jika import gagal di tengah jalan, buang state parsial lalu ulangi dari bersih:
   ```bash
   mysql -u root -p -e "DROP DATABASE from_analytics; CREATE DATABASE from_analytics CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   mysql -u root -p from_analytics < database/database.sql
   ```
3. **Atur DocumentRoot web server ke `public/`:**
   - Apache sudah dilengkapi `public/.htaccess` serta proteksi direktori privat.
   - Contoh Nginx:
     ```nginx
     root /var/www/from/public;
     index index.php;
     location / {
         try_files $uri $uri/ /index.php?$query_string;
     }
     location ~ \.php$ {
         include fastcgi_params;
         fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
         fastcgi_pass unix:/run/php/php8.3-fpm.sock;
     }
     ```
4. **Pasang Cron Runner Tunggal (setiap 5 menit):**
   ```cron
   */5 * * * * /usr/bin/php /var/www/from/cron/run.php --batch=50 >> /var/www/from/storage/logs/cron.log 2>&1
   ```
   Modul tugas juga dapat dipanggil terpisah bila diperlukan (`--json` menghasilkan ringkasan mesin, `--force` mengabaikan `flock`, `--lookback=0` me-roll-up semua tanggal yang tercatat):
   ```bash
   php cron/run.php --module=rollup
   php cron/run.php --module=maintenance
   php cron/run.php --module=uptime     # probe uptime & insiden (Starter/Premium)
   php cron/run.php --module=audits     # SEO Diagnostic Lite + Security/TLS audit terjadwal
   php cron/run.php --module=digest     # digest email harian/mingguan
   php cron/run.php --module=all --json
   ```
5. **Jadwalkan Backup DB + Sinkronisasi rsync:**
   ```bash
   # Melalui shell (mysqldump tanpa DEFINER + kompresi gzip + rsync)
   ./scripts/backup.sh
   # Atau melalui PHP CLI (otomatis memilih mysqldump / SQLite VACUUM INTO + rsync)
   php scripts/backup.php
   ```

---

## Upgrade Instalasi Lama (Migrasi Bertahap)

`database/database.sql` **bukan** skrip upgrade: seluruh 28 tabel memakai `CREATE TABLE IF NOT EXISTS`, tidak ada
`ALTER TABLE`, dan tidak ada `INSERT`. Jadi mengimpor ulang berkas itu ke database yang **sudah** berisi tabel akan
berakhir "sukses" tanpa error, tetapi **tidak menambahkan kolom baru** (mis. `users.trial_used_at` pada Fase 13) —
tabel yang sudah ada dilewati begitu saja.

**Jalur yang benar untuk instalasi lama:**

1. **Otomatis (disarankan).** Setelah kode baru di-deploy, request pertama menjalankan
   `src/Core/Migrations.php` (`VERSION` dinaikkan setiap ada perubahan skema) dan menulis penanda
   `storage/cache/schema-version.txt` (`5:mysql` / `5:sqlite`). Syarat: user database punya hak `ALTER`,
   dan `storage/cache/` writable oleh proses PHP. Perubahan yang diterapkan tercatat di `storage/logs/db.log`
   (`Applied incremental migrations`). Bila migrasi gagal, penanda **tidak** ditulis sehingga dicoba lagi pada
   request berikutnya (muncul peringatan `Incremental migration skipped` di log).
2. **Manual via phpMyAdmin** (bila hak `ALTER` dibatasi atau ingin kontrol penuh): pilih database aplikasi →
   tab **SQL** → tempel isi `database/upgrade_fase13.sql` (atau perintahnya langsung):
   ```sql
   ALTER TABLE `users`
       ADD COLUMN `trial_used_at` DATETIME NULL
       COMMENT 'Set when the account started its one-time paid-plan trial'
       AFTER `session_epoch`;
   ```
   Error **#1060 (Duplicate column name)** berarti kolom sudah ada — aman, tidak ada yang perlu dilakukan.
3. **Verifikasi** setelah salah satu langkah di atas:
   ```sql
   SHOW COLUMNS FROM `users` LIKE 'trial_used_at';
   ```
   ```bash
   php scripts/check_schema.php     # paritas skema + kolom pada database aktif -> harus "BERSIH"
   cat storage/cache/schema-version.txt   # harus versi terbaru, saat ini 5:mysql / 5:sqlite
   ```

**Catatan data:** tidak ada tabel baru dan tidak ada backfill. Tenant lama yang sudah berbayar tetap memiliki jatah
**satu** uji coba gratis (`trial_used_at` masih `NULL`); bila itu tidak diinginkan, jalankan blok `UPDATE` opsional
yang dikomentari di akhir `database/upgrade_fase13.sql`. Konfigurasi baru (`billing.self_service_upgrade`,
`billing.trial_enabled`) tidak butuh migrasi karena nilai default berasal dari `SettingsService::SCHEMA` —
baris `app_settings` hanya dibuat saat operator menyimpannya di `/admin/settings`.

---

## Menjalankan Mode Lokal / Preview Cepat (SQLite Otomatis)

Jika `DB_DRIVER=sqlite`, skema `database/schema_sqlite.sql` otomatis diinisialisasi pada permintaan pertama. Untuk mengisi data demo lengkap (akun demo, domain contoh, analitik, audit SEO/Security, uptime, billing):

```bash
php scripts/seed.php
```

Kemudian jalankan server lokal PHP bawaan:

```bash
php -S 0.0.0.0:8080 -t public public/index.php
```

Buka `http://127.0.0.1:8080` di browser. Kredensial akun demo bawaan:
- **Tenant Premium:** `demo@from.app` — password `DemoFrom2026!`
- **Tenant Free:** `free@from.app` — password `DemoFrom2026!`
- **Superadmin:** `admin@from.app` — password `AdminFrom2026!` → buka `/admin`

> Akun-akun di atas hanya dibuat oleh `scripts/seed.php` untuk pengembangan/preview.
> **Jangan** menjalankan seeder di produksi: buat akun sendiri lewat `/register`, lalu angkat
> superadmin dengan `php scripts/make_admin.php email@anda.com` (lihat bagian Panel Superadmin).

### Runner PHP-WASM untuk Lingkungan Tanpa PHP (opsional)

Bila mesin pengembangan tidak menyediakan binary `php` (misalnya sandbox CI minimal), repo ini menyertakan harness tipis berbasis `@php-wasm/node` yang menjalankan kode PHP 8.3 asli yang sama:

```bash
npm --prefix tools install                    # sekali saja
node tools/php-wasm-runner.js serve 8080      # server HTTP di 0.0.0.0:8080
node tools/php-wasm-runner.js cli scripts/seed.php --force
node tools/php-wasm-runner.js lint src/Core/Security.php
```

Harness ini hanya alat pengembangan/preview dan tidak dipakai di produksi.

---

## Panel Superadmin (`/admin`)

Konsol back-office untuk operator platform. Akses ditentukan oleh kolom `users.is_admin = 1`
(bukan nama paket), sehingga akun Free pun bisa menjadi superadmin dan sebaliknya.

**Memberi akses di produksi** (tidak perlu seeder):

```bash
php scripts/make_admin.php --list                    # daftar superadmin saat ini
php scripts/make_admin.php owner@domain.com          # angkat akun terdaftar jadi superadmin
php scripts/make_admin.php owner@domain.com --revoke # cabut hak superadmin
```

**Halaman yang tersedia**

| Rute | Isi |
| --- | --- |
| `/admin` | Ringkasan platform: tenant, domain, pageview, pendapatan bulan ini, pembayaran pending, insiden uptime, distribusi paket, kesehatan cron |
| `/admin/users` | Daftar tenant + pencarian (email/nama), filter paket & status, paginasi 20/halaman |
| `/admin/users/{id}` | Detail tenant: langganan, kuota, domain, pembayaran, API key, audit; aksi status/paket/superadmin |
| `/admin/sites` | Daftar domain lintas tenant + pencarian, filter aktif/terkunci, kunci & buka kunci |
| `/admin/payments` | Riwayat transaksi, total lunas, nominal menunggu verifikasi |
| `/admin/audit` | Audit log global dengan pencarian aksi/email (IP dimasking) |
| `/admin/settings` | Konfigurasi aplikasi: branding, pembayaran, billing & paket, analitik, notifikasi, keamanan (allowlist IP) |

**Efek samping yang dijamin**

- **Tangguhkan akun** → login ditolak, sesi aktif berikutnya gugur, seluruh API key read-only dicabut, dan jejak `admin.user_status_changed` tercatat.
- **Kunci domain** → collector membalas `403 SITE_LOCKED`, cron uptime & audit melewati domain tersebut, dashboard menandainya `[Terkunci]`.
- **Ubah paket** → `users.plan_code` dan `subscriptions` berubah bersamaan lewat `SubscriptionService::changePlan()` (aturan downgrade/arsip domain tetap berlaku). Ini satu-satunya jalur aktivasi selain verifikasi pembayaran/webhook. Akun **superadmin ditolak**: paketnya selalu `unlimited` dan tidak pernah ditagih.
- **Verifikasi pembayaran** → menandai `payment_logs.status = paid` lalu mengaktifkan paket bila `payment.auto_activate_on_paid` aktif (audit `admin.payment_status_changed`).
- **Beri/cabut superadmin** → flag `is_admin` berubah + audit `admin.granted` / `admin.revoked`.

**Konfigurasi aplikasi (`/admin/settings`)**

| Grup | Contoh isi |
| --- | --- |
| Branding | Nama aplikasi, URL dasar (dipakai snippet/share link/webhook), email dukungan |
| Pembayaran | Provider gateway, merchant ID, API key & webhook secret (AES-256-GCM), rekening bank, QRIS, instruksi, auto-activate saat lunas |
| Analitik | Catat kunjungan bot (`bot_hits`), rentang laporan default, catatan retensi |
| Notifikasi | Email pengirim, saklar digest, jumlah percobaan ulang webhook |
| Keamanan | IP allowlist panel admin (IP/CIDR), SameSite cookie sesi |

Nilai di database menimpa `.env`/`config/config.php`; rahasia tidak pernah dikirim balik ke browser
(hanya penanda "tersimpan" dan opsi hapus). Semua perubahan tercatat sebagai `admin.settings_updated`.
Tabel `app_settings` dan kolom `raw_events.search_engine/search_query` + tabel `bot_hits` dibuat otomatis
pada instalasi lama lewat `src/Core/Migrations.php` (penanda versi di `storage/cache/schema-version.txt`).

**Laporan bulanan & ekspor gambar**

`/app/reports` menampilkan laporan gaya AWStats sebagai kumpulan diagram (SVG dibuat di server oleh
`src/Core/Chart.php`), bukan tabel panjang — sehingga satu layar memuat 19 blok laporan.

| Aksi | Endpoint / tombol | Hasil |
| --- | --- | --- |
| Ganti periode | `GET /app/reports?year=YYYY&month=M` | Semua blok dihitung ulang untuk bulan tersebut (UTC) |
| **Unduh JPG** | tombol di toolbar | Satu lembar A4 **portrait** dirender dari `/app/reports/export`, dirasterisasi di browser menjadi JPEG 2× (siap dicetak/dikirim) |
| Unduh SVG | `GET /app/reports/export?year&month&format=svg&dl=1` | Vektor asli (bisa diedit di Inkscape/Illustrator) |
| Cetak | tombol *Cetak* | `window.print()` + `@media print`: sidebar, header, dan toolbar disembunyikan, grid menjadi 3 kolom, `@page A4 portrait` |

Lembar ekspor (`src/Services/ReportExportService.php`) berisi 12 panel: monthly history, days of month,
hours, devices, OS, browsers, locales berbendera, pages-URL, connect-from, HTTP status, robots, serta
keyphrase pencarian (atau days of week untuk paket Free). Tidak ada resource eksternal di dalam SVG,
jadi hasil rasterisasi tidak pernah bergantung pada layanan pihak ketiga; IP pengunjung tetap tidak
disimpan dan catatan privasi ikut tercetak di footer lembar.

**Guard rail keamanan**

- Setiap POST wajib CSRF; token salah → redirect dengan pesan, tidak ada perubahan data.
- Tidak bisa menangguhkan akun sendiri, tidak bisa mencabut hak superadmin sendiri.
- Superadmin aktif terakhir tidak bisa ditangguhkan/dicabut (`Minimal satu superadmin aktif harus tersisa`).
- Semua halaman `/admin` mengirim `403` untuk akun non-superadmin dan mengarahkan tamu ke `/login?next=/admin`.

---

## Multi-bahasa (English default + Bahasa Indonesia)

Seluruh antarmuka tersedia dalam **English (default)** dan **Bahasa Indonesia**. Teks sumber di view
selalu Bahasa Inggris; katalog terjemahan tinggal memetakan teks Inggris ke Bahasa Indonesia, sehingga
English tidak pernah kosong dan terjemahan bisa ditambah bertahap.

### Cara memilih bahasa
1. `?lang=en` / `?lang=id` pada URL mana pun — pilihan disimpan di sesi + cookie `from_lang` (1 tahun).
2. Tombol **EN / ID** di header & footer landing, header dashboard, dan header panel admin.
3. Tanpa pilihan eksplisit: urutan prioritas `?lang` → sesi → cookie → `Accept-Language: id` → `en`.

### Arsitektur
| Berkas | Peran |
| --- | --- |
| `src/Core/I18n.php` | `I18n::init()`, `locale()`, `htmlLang()`, `t($en, $params)`, `switchUrl($locale)`, helper global `t()`; `SUPPORTED = ['en','id']` |
| `lang/en.php` | Kosong secara sengaja — English adalah teks sumber di view |
| `lang/id.php` | Katalog `'English source' => 'Terjemahan'` |
| `src/Views/partials/lang-switcher.php` | Komponen EN/ID (`$variant = 'pill' \| 'bare'`) |

`src/bootstrap.php` memanggil `I18n::init()` setelah sesi dimulai. `t()` menerima placeholder gaya
`:name` (`t('Hi :name', ['name' => $user])`) dan selalu fallback ke teks Inggris bila kunci belum ada.

### Menambah terjemahan
1. Tulis teks Inggris baru di view/service sebagai `<?= t('Save changes') ?>` (kutip tunggal).
2. Tambahkan pasangan di `lang/id.php`:
   ```php
   'Save changes' => 'Simpan perubahan',
   ```
3. Nilai dinamis di-escape: `<?= Security::e(t('Hi :name', ['name' => $name])) ?>`; string untuk
   JavaScript memakai `json_encode(t('...'))`.

### Cakupan lokalisasi
- Halaman publik: `/`, `/demo`, `/share/{token}`, seluruh halaman auth (`login`, `login/totp`,
  `register`, `forgot-password`, `reset-password`, `verify-email`).
- Dashboard tenant: analytics, SEO, security, uptime, reports (termasuk lembar ekspor SVG/JPG/Cetak),
  growth, sites, billing (termasuk faktur PDF), settings.
- Panel admin: overview, users, sites, payments, audit, settings, ops, user detail, error/forbidden.
- Pesan layanan: validasi & flash `SiteService`, `BillingService`, `SubscriptionService`,
  `AdminService`, `SeoAuditService`, `SecurityAuditService`, `CollectorService` (JSON API),
  `SsrfGuard`, `InvoiceService`, `ExportService`, `MailService`, `PaymentGatewayService`, `Chart`.

## Responsif & Keamanan Panel Admin

### Tata letak di ponsel
- Navigasi homepage memakai **drawer sidebar** (`#landingMenu`): tombol hamburger di topbar membuka panel
  kanan berisi tautan Fitur / Privasi / Harga / Snippet demo, pemilih bahasa, tombol tema, dan CTA.
  Badge "Privacy-First" disembunyikan di layar sempit agar topbar tidak tumpang tindih.
- Sidebar dashboard memuat navigasi + status paket; pemilih bahasa hanya ada di topbar (tidak lagi
  diduplikasi di sidebar).
- Pencegahan geser horizontal: `body { overflow-x: clip }`, `min-width: 0` untuk `.from-card`,
  `max-width: 100%` untuk `img/svg/canvas/pre/table`, `<pre>` snippet memakai `whitespace-pre-wrap break-all`,
  dan setiap tabel data dibungkus `overflow-x-auto` (scroll di dalam kartu, bukan di halaman).
- Kanvas grafik (`/app/reports`) memakai `responsive` + `maintainAspectRatio: false` di dalam kontainer
  `relative h-44/48 w-full min-w-0`; di layar ≤640px ukuran font, jumlah tick, dan panjang label legenda
  diturunkan otomatis. Grafik SVG dashboard memakai `preserveAspectRatio="xMidYMid meet"`.
- Tombol **Cetak** hanya membuka **satu** dialog cetak (flag `printed` + tunggu `img.onload`).
- Aset statis memakai versi otomatis `?v=<mtime>` (`From\Core\Asset::url()`), jadi CSS/JS terbaru
  selalu terpakai setelah rebuild Tailwind.

### Perlindungan `/admin`
- `AdminRouter` menolak semua rute `/admin*` kecuali sesi login aktif **dan** `users.is_admin = 1`
  (status akun harus `active`); IP juga harus lolos `security.admin_ip_allowlist`.
- Tamu → redirect `/login?next=/admin`; pengguna non-admin → halaman **403 mandiri** tanpa navigasi admin
  (`src/Views/admin/denied.php`).
- Respons panel admin mengirim `X-Robots-Tag: noindex, nofollow`, `Cache-Control: no-store`,
  `X-Frame-Options: DENY`, ditambah `<meta name="robots" content="noindex, nofollow">`.
- `/robots.txt` (rute baru) melarang `/app`, `/admin`, `/api/`, halaman auth, dan `/share/`.
- Tidak ada tautan atau teks rute `/admin` di antarmuka tenant (blok "Admin notes" di `/app/settings` dihapus).

## Menjalankan Pengujian Otomatis

**Audit alur pengguna (end-to-end, butuh server berjalan):**
```bash
node tools/php-wasm-runner.js serve 8080        # terminal 1
python3 tools/journey-audit.py                 # terminal 2 (62 langkah)
```
Skrip menelusuri persis perjalanan tenant baru — daftar → login → input domain → cek domain → test snippet →
pasang snippet (collector) → cek report → growth/settings/share/demo/healthz/robots → pembayaran (tenant →
verifikasi admin) → subscription (trial sekali pakai, downgrade, batas paket). Isi `FROM_BASE` /
`FROM_ADMIN_EMAIL` bila server atau akun superadmin berbeda.

Suite pengujian utama berjalan **offline** memakai database SQLite sekali-pakai (`storage/testsuite-<pid>.db`) sehingga tidak pernah menyentuh data produksi:

```bash
php tests/run_tests.php                 # seluruh suite (>= 460 assertion)
php tests/run_tests.php --verbose       # tampilkan semua assertion
php tests/run_tests.php --group=core    # schema|core|plans|auth|sites|analytics|billing|billing_gate|monitoring|audits|settings|admin|config|reports|ui|ops

# di lingkungan tanpa PHP:
node tools/php-wasm-runner.js cli tests/run_tests.php
```

Cakupan: integritas skema (backtick berpasangan, prefix indeks, paritas kolom MySQL↔SQLite, tipe foreign key), enkripsi AES-256-GCM & masking, blokir SSRF (IPv4/IPv6/metadata/redirect), matriks paket & Aturan Downgrade (Invariant #6), auth/API key read-only, CRUD domain & share link, roll-up + analitik + export CSV/`.xlsx`, idempotensi `payment_logs` & HMAC webhook billing, klasifikasi uptime + cooldown alert, analyzer SEO (`analyzeHtml`) dan grading header keamanan (A–F), batas seat tim, konsol superadmin (promote/demote, suspensi + pencabutan API key, kunci domain, guard rail anti lock-out, kelengkapan audit `admin.*`), konfigurasi aplikasi (validasi email/URL/select/allowlist IP, enkripsi & hapus rahasia), laporan AWStats-style (ringkasan, jam/hari, locales, robot, durasi, file type, downloads, search keyphrase/keyword, status HTTP, gating paket), serta generator grafik SVG (`Chart`: bar/area/donut/legend, posisi `embed`, empty state) dan lembar ekspor A4 (`ReportExportService`: 12 panel, panel penutup adaptif paket, escapement XML).

Untuk menguji probe uptime/audit yang butuh target HTTP nyata, sediakan stub deterministik:

```bash
node tests/fixtures/http_stub.js 18099 rich &   # halaman SEO/header lengkap + /slow + /error
node tests/fixtures/http_stub.js 18098 bare &   # halaman tanpa sinyal SEO/header
```

Probe keluar ke IP privat/loopback sengaja diblokir (Invariant #3). Uji jalur positif dapat mengaktifkan opt-in eksplisit lewat `ALLOW_PRIVATE_PROBES_FOR_TESTS=true` di `.env`/`config/local.php` **hanya** pada lingkungan uji — jangan diaktifkan di produksi.

---

## Keamanan & Invariant Keras

- **Privasi IP:** `SHA256(IP + UserAgent + site_id + YYYY-MM-DD + server_salt)` — tidak ada IP mentah di tabel analitik.
- **Skala DB:** Pemisahan ketat antara `raw_events` (retensi pendek 7–30 hari) dan roll-up `daily_site_stats` / `daily_dimension_stats`.
- **SSRF & Probe Guard:** Blokir IP privat/loopback/link-local/metadata (IPv4 & IPv6), timeout maks 10 detik, batas ukuran respons maks 1 MB, validasi tiap redirect. Penolakan SSRF ditandai eksplisit (`ssrf_blocked`) dan dapat di-opt-in hanya lewat `ALLOW_PRIVATE_PROBES_FOR_TESTS` untuk lingkungan uji.
- **Cookie Sesi:** default `SameSite=Lax` + `HttpOnly` (dan `Secure` saat HTTPS). Untuk host pratinjau/embedded iframe (default sufiks `.e2b.app`) cookie otomatis menjadi `SameSite=None; Secure`; dapat diubah lewat `SESSION_SAMESITE` / `PREVIEW_HOST_SUFFIX`.
- **Webhook Keluar:** `POST` JSON dengan header `X-From-Event` dan `X-From-Signature: sha256=<HMAC-SHA256(body, webhook_secret)>`; URL & secret pelanggan disimpan terenkripsi AES-256-GCM.
- **Webhook Billing Masuk:** `POST /api/billing-webhook.php` wajib menyertakan `X-From-Signature` (HMAC `BILLING_WEBHOOK_SECRET`) atau `X-From-Webhook-Secret`, dan idempoten terhadap `reference_id` (tidak ada duplikasi `payment_logs`).
- **Origin & CORS Ketat:** Collector memverifikasi `Origin`/`Referer` terhadap `sites.domain` untuk `site_key` terkait; hanya origin terdaftar yang diizinkan CORS.
- **Anti-Boncos & Grace Period:** Grace period 3 hari saat kuota 100% tercapai sebelum pause pencatatan baru.
- **Downgrade Rule:** Penguncian deterministik + alur pemilihan domain arsip yang sesuai batas paket baru.

---

## Fase 9 — Email, 2FA, Ops, Billing Otomatis, Growth & RUM

### Keamanan akun & email
- `MailService` baru: transport **log / mail() / SMTP** (socket murni + STARTTLS), antrean `email_outbox`,
  retry oleh cron (`--module=mail`), dan statistik di `/admin/ops`. Kredensial SMTP diatur di
  `/admin/settings` grup **Email** (password terenkripsi AES-256-GCM).
- **Verifikasi email**: tabel `email_verifications`, tautan `/verify-email?token=…`, saklar
  `email.require_verification` (bila aktif, akun baru wajib verifikasi sebelum login).
- **2FA TOTP** (`TotpService`, RFC 6238, tanpa dependensi) + langkah login `/login/totp`, aktif/nonaktif
  dari `/app/settings`.
- **Kontrol sesi**: kolom `users.session_epoch`; tombol "Cabut semua sesi lain" menaikkan epoch sehingga
  perangkat lain otomatis keluar. Peran tenant (`owner/admin/viewer`) kini ditegakkan pada mutasi
  `/app/settings` dan `/app/growth`.

### Operasional
- Endpoint publik **`/healthz`** (JSON, 200/503) memeriksa database, storage, versi skema, cron terakhir,
  antrean email, backup terbaru, dan ruang disk.
- Halaman admin baru **`/admin/ops`**: kartu kesehatan, tabel cron, daftar backup, dan tombol pembersihan
  retensi (`raw_events` + `web_vitals` lebih lama dari `ops.raw_events_retention_days`).
- Cron baru: `mail`, `alerts`, `ops` (melengkapi `rollup`, `maintenance`, `uptime`, `audits`, `digest`).

### Billing
- **Invoice PDF** (`InvoiceService`, PDF murni PHP) di `/app/billing/invoice?id=…` (pemilik atau superadmin).
- **Prorata** upgrade ditampilkan di halaman Billing (`PaymentGatewayService::proration`).
- **Gateway otomatis Midtrans**: pembuatan transaksi Snap + verifikasi signature webhook
  `sha512(order_id+status_code+gross_amount+server_key)`; kredensial di grup Pembayaran.

### Growth & RUM
- Halaman **`/app/growth`**: goal + funnel konversi 30 hari, anotasi (deploy/kampanye/insiden), dan
  **aturan alert kustom** (traffic drop/spike, 404 melonjak, kuota) yang dievaluasi cron tiap 5 menit
  dengan cooldown 15 menit.
- **Core Web Vitals RUM**: snippet `t.js` mengirim LCP/CLS/INP/TTFB, tabel `web_vitals`, ringkasan p75 +
  rating di halaman laporan.
- **Broadcast Slack/Telegram** untuk alert (webhook/token di grup Notifikasi) dan **Public API v1**
  `GET /api/v1-stats.php?range=7d|30d` dengan API key read-only.

### Verifikasi
- Suite **367 assertion lulus** (grup baru `ops` 25 assertion; skema 28 tabel MySQL & SQLite).
- `/healthz` → 200 setelah cron & backup dijalankan; `/admin/ops` menampilkan seluruh pemeriksaan hijau.
- Halaman `/app/reports`, `/app/growth`, `/app/settings`, `/app/billing`, `/admin/ops`, `/admin/settings`
  diuji lewat HTTP nyata tanpa `Warning`/`Fatal error`.
