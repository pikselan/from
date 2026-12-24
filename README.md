# From — Privacy-First Web Analytics & Site Health Platform

**From** adalah aplikasi SaaS multi-tenant berbasis **PHP native + MariaDB/MySQL** yang menyatukan:

- Analitik pengunjung ringan via snippet `< 2 KB` (`t.js`)
- SEO Diagnostic Lite
- Security Header & TLS Hygiene Check (skor A–F)
- Uptime & Latency Monitor dengan alert email/webhook

Dirancang khusus agar **siap di-deploy di cPanel shared hosting**: tanpa Node.js server, tanpa Docker, tanpa reverse proxy, tanpa socket lokal, tanpa daemon/worker persisten. Satu Cron Runner (`cron/run.php`) menjalankan seluruh tugas terjadwal secara *stateless* dan bertahap.

---

## 0. Kebutuhan Sistem

| Komponen | Minimum | Catatan |
|---|---|---|
| PHP | 7.3+ | Ekstensi `pdo_mysql`, `openssl`, `curl`, `mbstring`, `json`, `zip`, `dom`, `filter` |
| Database | MariaDB 10.11 / MySQL 8 | `utf8mb4`, `utf8mb4_unicode_ci` |
| Web Server | Apache (cPanel / EasyApache 4) | `mod_rewrite`, `mod_headers` opsional |
| Cron | cPanel Cron Jobs | 1 entri untuk `cron/run.php` |
| Backup | `mysqldump` + `rsync` | VPS / storage cadangan eksternal |
| Opsional | MaxMind GeoLite2 City `.mmdb` | Letakkan di `storage/geoip/GeoLite2-City.mmdb` |

> Tidak ada `composer install`, `npm install`, atau build step yang dibutuhkan di server produksi. Aset CSS Tailwind sudah dikompilasi statis di `public/assets/app.css`.

---

## 1. Struktur Folder & Pemasangan di cPanel

```text
from/
├── public/                 # Document Root domain (di cPanel: public_html)
│   ├── .htaccess           # Routing + PHP INI di atas aturan PHP cPanel + security headers
│   ├── index.php           # Router halaman aplikasi
│   ├── t.js                # Tracking snippet (< 2 KB)
│   ├── assets/             # app.css (Tailwind terkompilasi), app.js
│   └── api/                # collect, stats, audits, audit-run, uptime, billing, webhook, share, sites, ...
├── config/
│   ├── .htaccess           # Deny from all
│   ├── config.sample.php   # Salin ke config.php lalu isi kredensial
│   └── plans.php           # Definisi 3 tier paket
├── src/                    # Kelas PHP native (autoload PSR-like sederhana)
├── views/                  # Template PHP (auth, layout, dashboard)
├── cron/
│   ├── .htaccess           # Deny from all
│   ├── run.php             # Single runner berbasis flock + mode bertahap
│   └── jobs/               # Modul job terpisah (bisa dipanggil manual)
├── scripts/backup.sh       # mysqldump idempoten + rsync
├── storage/                # Lock file, log terrotasi, GeoLite2 (.htaccess Deny)
├── database.sql            # Skema terpadu (idempoten CREATE TABLE IF NOT EXISTS)
├── README.md
└── progress.md
```

### Opsional: GeoLite2 lokal & verifikasi pembayaran

- **GeoIP:** unduh MaxMind GeoLite2 City (`.mmdb`, lisensi/gratis dengan akun MaxMind), unggah ke `storage/geoip/GeoLite2-City.mmdb`. Reader pure-PHP streaming di `src/Geo.php` membaca langsung dari file tanpa Composer dan tanpa memuat seluruh database ke memori; jika file tidak ada, aplikasi fallback ke header CDN tersanitasi (`CF-IPCountry`, `X-Country-Code`, `CF-IPCity`).
- **Verifikasi pembayaran manual:** pengguna mengirim `reference_id` melalui **Billing**, lalu admin memverifikasi lewat webhook gateway (disarankan) atau endpoint `/api/billing.php` dengan `action=verify_manual`, `X-From-Admin-Token: <payment_admin_token>`, dan body `{"reference_id":"...","user_id":123}`. Pengguna **tidak dapat** memverifikasi pembayarannya sendiri. Pembayaran idempoten berkat `UNIQUE(reference_id)` pada `payment_logs`.

### Cara pasang (cPanel)

1. Upload seluruh isi repo ke `/home/<cpanel-user>/from` (atau clone via Git di cPanel).
2. Di **cPanel → Domains → Domain Document Root**, arahkan domain ke `/home/<cpanel-user>/from/public`.
   - Alternatif bila hanya bisa memakai `public_html`: salin isi `public/*` ke `public_html/`, dan simpan `config/`, `src/`, `views/`, `cron/`, `storage/` di luar `public_html` (mis. `/home/<cpanel-user>/from-app/`), lalu sesuaikan `BASE_PATH` di `config/config.php`.
3. Salin `config/config.sample.php` → `config/config.php`, isi `DB_*`, `APP_URL`, `SALT`, `ENCRYPTION_KEY`, `PAYMENT_WEBHOOK_SECRET`.
   ```bash
   openssl rand -hex 32   # untuk SALT / ENCRYPTION_KEY / secret
   ```
4. Import `database.sql` lewat **phpMyAdmin** atau `mysql -u user -p dbname < database.sql`.
5. Pastikan `storage/` writable oleh user cPanel (chmod `0750`), dan **tidak** bisa diakses lewat web (`.htaccess Deny from all` sudah disediakan).
6. Tambahkan **Cron Job** (1 baris saja, setiap 5 menit):
   ```cron
   */5 * * * * /usr/local/bin/php /home/<cpanel-user>/from/cron/run.php >/dev/null 2>&1
   ```
   Jika host menyediakan `php-cli` di path lain, sesuaikan. Runner memakai `flock` sehingga aman bila cron tumpang tindih.
7. Buka `https://domain-anda/register` untuk membuat akun pertama.

### Catatan `.htaccess` & `.user.ini` di cPanel

`public/.htaccess` **sengaja tidak memakai** `php_flag`/`php_value`, `Options`, maupun `DirectoryIndex`: pada cPanel dengan PHP-FPM/FastCGI/LSAPI atau `AllowOverride` yang ketat, direktif tersebut sering memicu **Apache 500 Internal Server Error**. Pengaturan PHP diletakkan di `public/.user.ini` (didukung cPanel untuk PHP-FPM/FastCGI/LSAPI/CGI), sedangkan pengaturan penting (`session.cookie_secure`, `display_errors`, dll.) juga diterapkan lewat `ini_set()` di `src/Bootstrap.php`. File `.user.ini` tidak bisa diakses langsung lewat web karena aturan `<FilesMatch>` di `public/.htaccess`.

### Troubleshooting 500 Internal Server Error

1. **Lihat error log dulu** (paling cepat): cPanel → **Metrics → Errors**, atau SSH:
   ```bash
   tail -50 /home/USER/logs/domain-anda.com/error_log
   tail -50 /usr/local/apache/logs/error_log     # bila perlu akses root/VPS
   tail -30 /home/USER/from/storage/logs/from-$(date -u +%F).log
   ```
2. Jika log menyebut `php_flag not allowed here`, `Options not allowed here`, atau `DirectoryIndex not allowed here`: pastikan `public/.htaccess` sudah versi terbaru (tanpa direktif tersebut) dan gunakan `public/.user.ini`.
3. Jika log menyebut `Uncaught Error`/`Fatal error`: cek versi PHP (min. 7.3, disarankan 8.1–8.3), ekstensi wajib (`pdo_mysql`, `openssl`, `curl`, `mbstring`, `json`, `zip`, `dom`, `filter`), serta sintaks `config/config.php` (`php -l config/config.php`).
4. Jika `SQLSTATE[HY000] [1045]` / `Unknown database`: kredensial `db_*` di `config/config.php` atau `database.sql` belum di-import.
5. Pastikan **Document Root** domain mengarah ke folder `public/` (bukan root repo yang `.htaccess`-nya `Require all denied` → 403), dan `config/config.php` sudah ada (bukan hanya `config.sample.php`).
6. Jika log menyebut `Class "Session" not found` atau `Class "Sites" not found`: versi lama belum memiliki `use From\...;` pada `public/index.php` dan `views/` — ambil commit terbaru.
7. `PHP Deprecated: Return type of From\Session::gc(...)` pada PHP 8.1+ sudah ditekan dengan `#[\ReturnTypeWillChange]` (tetap kompatibel PHP 7.3+).

---

## 2. Invariant Privasi & Keamanan

1. **Tanpa IP mentah di analitik.** `raw_events.visitor_hash = SHA256(IP + UserAgent + site_id + YYYY-MM-DD + SALT)` — rotasi harian, tidak dapat dienkripsi balik ke IP. `audit_logs.ip_address` juga menyimpan hash harian.
2. **Pemisahan skala DB.** `raw_events` retensi pendek (7–30 hari, default 14) vs roll-up harian `daily_site_stats` & `daily_dimension_stats` untuk query dashboard.
3. **SSRF & Probe Guard.** Semua probe (SEO, Security, Uptime, webhook alert) memblokir IP privat/loopback/link-local/metadata/CGNAT, hanya port 80/443, timeout ≤ 10 detik (default connect 4s / total 8s), batas respons 1 MB, dan memvalidasi ulang setiap redirect.
4. **Origin & CORS ketat.** `POST /api/collect.php` memverifikasi `Origin` (atau `Referer`) terhadap domain terdaftar pada `site_key`; CORS memantulkan origin yang valid saja (tidak pernah `*`).
5. **Anti-Boncos & Grace Period.** Saat kuota pageview bulanan ≥ 100%, pemberian grace period **3 hari** disertai peringatan di dashboard & email sekali; sesudah itu pencatatan baru di-pause (HTTP 429).
6. **Downgrade Rule.** Saat paket turun, domain aktif yang melebihi batas paket baru di-*archive* secara deterministik (terbaru di-archive lebih dulu) dan dicatat di audit log; user dapat memilih domain mana yang tetap aktif lewat alur pemilihan di halaman Domains.

Keamanan lainnya: CSRF token pada seluruh form & aksi mutasi, DB-backed session, password bcrypt, reset password berbasis token sekali pakai, enkripsi `webhook_url` (AES-256-GCM), rate limit berbasis DB, dan Audit Log untuk aksi krusial.

---

## 3. Fitur & Paket

| Fitur | Free | Starter | Premium |
|---|---|---|---|
| Harga | Rp0/bln | Rp25.000/bln | Rp100.000/bln |
| Domain aktif | 1 | 5 | 25 |
| Pageview / bulan | 10.000 | 150.000 | 1.000.000 |
| Retensi data | 14 hari | 6 bulan | 2 tahun |
| Metrik inti & real-time (5 menit) | ✓ | ✓ | ✓ |
| Referrer, OS, Browser, UTM | — | ✓ | ✓ |
| Kota | — | — | ✓ |
| Custom Events | — | — | ✓ |
| Export CSV / XLSX | — | CSV | CSV + XLSX |
| Read-only share link | — | 1 | ✓ |
| Read-only API key | — | — | ✓ |
| Multi-user / tim | — | — | ✓ |
| CNAME / proxy support | — | — | ✓ |
| Digest email | — | Mingguan | Harian / mingguan |
| SEO diagnostic | Manual (1×/hari) | Mingguan | Harian |
| Security header & TLS audit | Manual (1×/hari) | Mingguan | Harian + SSL expiry alert |
| Uptime check berkala & alert | — | Berkala (15 mnt) | Berkala (5 mnt) + webhook |

Batasan: audit ringan & alerting, **bukan** pengganti Google Search Console maupun pentest penuh.

---

## 4. Tracking Snippet

Pasang di `<head>` halaman klien:

```html
<script defer data-site-id="SITE_KEY_16KARAKTER" src="https://domain-from-anda/t.js"></script>
```

`SITE_KEY` didapat dari **Domains → Generate Snippet**. Fitur `t.js`: pageview, active heartbeat tiap 25 detik (hanya saat tab `visible`), `pagehide`/`visibilitychange` lewat `navigator.sendBeacon`, batching ringan, bot/headless filter, normalisasi URL (trailing slash, lowercase path bila aman, hanya `utm_*` yang dipertahankan), dan dukungan self-exclusion.

Self-exclusion: aktifkan toggle di dashboard, lalu pasang tag opt-out yang diberikan di `<head>` situs pemilik (menyimpan token di `localStorage`); collector memvalidasi token HMAC dan mengabaikan event tersebut.

---

## 5. Endpoint & Cron

| Endpoint | Method | Keterangan |
|---|---|---|
| `/api/collect.php` | POST, OPTIONS | Collector (CORS ketat, origin check, rate limit, hash harian, kuota/grace) |
| `/api/stats.php` | GET | Ringkasan, real-time, dimensi, filter tanggal |
| `/api/audits.php` | GET | Riwayat SEO & security audit terbaru |
| `/api/audit-run.php` | POST | Jalankan audit manual (throttle sesuai paket) |
| `/api/uptime.php` | GET | Status, latency, uptime %, insiden |
| `/api/sites.php` | POST | CRUD domain, snippet token, pemilihan domain aktif pasca-downgrade |
| `/api/billing.php` | POST | Ganti paket, verifikasi pembayaran manual |
| `/api/webhook.php` | POST | Webhook gateway pembayaran (HMAC + idempotensi `reference_id`) |
| `/api/share.php` | GET | Data read-only untuk share link |
| `/api/export.php` | GET | Export CSV / XLSX |

Semua error API memakai kontrak JSON konsisten: `{"ok":false,"error":{"code":400|401|403|404|429|500,"message":"...","details":...}}`.

**Cron Runner:** `cron/run.php` mengunci `storage/cron.lock` dengan `flock(LOCK_EX|LOCK_NB)`, lalu menjalankan tahap sesuai jadwal: `rollup`, `uptime`, `audits`, `billing`, `digest`, `retention`. Setiap job memakai batching + cursor di tabel `cron_state` agar aman di bawah batas LVE. Modul dapat juga dipanggil terpisah:
```bash
php cron/run.php --job=uptime
php cron/jobs/rollup.php
```

---

## 6. Backup & Restore

```bash
cp config/config.sample.php config/config.php   # isi kredensial
bash scripts/backup.sh
```

`scripts/backup.sh` memakai `mysqldump --single-transaction --skip-definer --no-tablespaces --hex-blob --add-drop-table --create-options` (tanpa `DEFINER`, aman saat import ke user DB lain), menghasilkan dump `.sql.gz` dan sinkronisasi ke target `rsync` (VPS/storage cadangan) bila `BACKUP_RSYNC_TARGET` disetel. Rotasi lokal default 7 hari untuk menghemat inode.

Restore:
```bash
gunzip -c backup/from-YYYYMMDD-HHMMSS.sql.gz | mysql -u USER -p DBNAME
```

---

## 7. Operasional, Batasan & Verifikasi

- **Cron runner** memilih job yang paling lama tertunda terlebih dahulu (maks 6 job / invoke, budget 240 detik) agar job mingguan/bulanan tidak kelaparan oleh job 5 menit. Setiap job memakai batch + cursor di `cron_state`.
- **Retensi:** `raw_events` 7/14/30 hari sesuai paket; `daily_site_stats` & `daily_dimension_stats` 14 hari/6 bulan/2 tahun; log teks maksimal 14 file di `storage/logs`.
- **Batasan audit:** SEO/Security check adalah diagnostic lite & alerting, bukan pengganti Google Search Console atau pentest penuh. Probe dibatasi ≤ 10 detik dan ≤ 1 MB per respons.
- **Verifikasi mandiri (Fase 5):** seluruh file PHP lulus `php -l` (PHP 8.5 CLI), smoke test untuk SSRF guard, enkripsi AES-256-GCM, daily hash, normalisasi URL, parser UA, paket, export XLSX (OOXML valid), dan reader `.mmdb` dibandingkan langsung terhadap implementasi resmi MaxMind pada test database resmi (24/28/32-bit record, IPv4/IPv6). Tidak ada Node.js/Docker yang dibutuhkan saat runtime produksi.

## 8. Status Pengerjaan

Lihat [`progress.md`](progress.md) untuk checkpoint tiap fase, keputusan teknis, dan catatan hardening.
