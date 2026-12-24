# Progress — From

Checkpoint pengerjaan per fase. Setiap akhir fase diperbarui dengan status `[x]`, keputusan teknis, perubahan skema, dan catatan kompatibilitas cPanel.

---

## Fase 0 — Bootstrap `[x]`

- [x] `README.md` & `progress.md` dibuat **sebelum** fitur inti
- [x] Struktur folder cPanel-ready (`public/`, `config/`, `src/`, `views/`, `cron/`, `storage/`, `scripts/`)
- [x] `public/.htaccess` (PHP INI di atas aturan PHP cPanel, routing, security headers) + `.htaccess` pelindung `config/`, `cron/`, `storage/`
- [x] `config/config.sample.php` & `config/plans.php`
- [x] `database.sql` (12 tabel inti + 9 tabel pendukung, MariaDB 10.11 / MySQL 8)
- [x] Helper keamanan: CSRF, CORS, SSRF/Probe Guard, enkripsi AES-256-GCM, daily IP hash, rate limit DB
- [x] `scripts/backup.sh` (`mysqldump` tanpa DEFINER + `rsync`)
- [x] `cron/run.php` kerangka lock `flock` + 6 stub job bertahap

**Keputusan teknis Fase 0:**
- PHP native 7.3+ tanpa Composer di runtime; autoload PSR-like manual di `src/Bootstrap.php`.
- Aset Tailwind dikompilasi statis ke `public/assets/app.css` (tidak perlu Node.js di cPanel).
- Session disimpan di DB (`sessions`) untuk menekan inode & menghindari dependency `session.save_path` hosting; ID session di-hash SHA-256 sebelum disimpan.
- Probe guard mem-pin DNS ke IP tervalidasi (`CURLOPT_RESOLVE`) untuk mitigasi DNS rebinding, batas 8s total dan 1 MB respons.
- Kontrak JSON error seragam: `api_error(400|401|403|404|429|500, ...)`.

**Perubahan skema:** `database.sql` — 12 tabel wajib + `sessions`, `password_resets`, `rate_limits`, `share_links`, `api_keys`, `team_members`, `alert_deliveries`, `cron_state`. Kolom tambahan `raw_events.http_status` untuk 404/traffic hygiene; `sites.self_exclude_token` untuk self-exclusion; `usage_monthly.grace_until` & `grace_notified_at`; `subscriptions.last_downgrade_at`.

**Catatan cPanel:** Pengaturan PHP dipindah ke `public/.user.ini` agar tidak memicu Apache 500 pada PHP-FPM/FastCGI/LSAPI; `public/.htaccess` tidak memakai `php_flag`/`php_value`/`Options`/`DirectoryIndex`; folder sensitif di luar document root dengan `.htaccess Deny from all`; seluruh state di DB / satu file lock `storage/cron.lock`; backup 1 file `.sql.gz` per hari dengan rotasi 7 hari (hemat inode).

---

## Fase 1 — Auth, Multi-Tenant & UI `[x]`

- [x] Register, Login, Logout, Reset Password (token sekali pakai, 1 jam, rate limit)
- [x] CSRF protection pada seluruh form/aksi mutasi + DB session + bcrypt + Audit Log
- [x] Layout dashboard light/dark mode (Tailwind statis terkompilasi), empty states & micro-interactions
- [x] CRUD domain (`site_key` 16 karakter unik, timezone per domain default `Asia/Jakarta`, arsip/aktif/hapus)
- [x] Generator snippet & tag opt-out self-exclusion (token per domain, flag di `localStorage`)
- [x] Share link read-only + pencabutan (batas & watermark sesuai paket)
- [x] Halaman Pengaturan (profil, ganti password, pembaca Audit Log)

**Keputusan teknis Fase 1:**
- Front controller tunggal `public/index.php` → `From\Controller`; semua mutasi memakai PRG + CSRF + flash message.
- Tailwind CSS dikompilasi ke satu file statis `public/assets/app.css` (~25 KB) saat development; **tidak ada build step di cPanel**.
- Semua komponen UI memakai class Tailwind & `data-*` (tanpa inline script/style) agar patuh CSP ketat di `public/.htaccess`.

**Perubahan skema:** memakai kolom yang sudah didefinisikan Fase 0 (`users.self_exclude`, `sites.self_exclude_token`, `sessions`, `password_resets`, `share_links`, `audit_logs`).

**Catatan cPanel:** `mail()` untuk email reset (tanpa SMTP daemon); cookie `from_session` dengan `HttpOnly`, `SameSite=Lax`, `Secure` saat HTTPS.
## Fase 2 — Tracker & Collector `[x]`

- [x] `public/t.js` **1.927 byte** (< 2 KB): pageview, heartbeat 25 detik (hanya saat `visibilityState==='visible'`), `pagehide`/`visibilitychange` via `navigator.sendBeacon`, batching 5 detik, custom events (`window.fromTrack`)
- [x] Bot/headless filter (client `navigator.webdriver` + UA regex client & server)
- [x] Normalisasi URL: trailing slash, lowercase path bila aman (tidak ada escape `%[0-9A-F]`), hanya `utm_*` terurut (client + server defense-in-depth)
- [x] Self-exclusion: token per domain di `localStorage` divalidasi terhadap `sites.self_exclude_token` di collector (constant-time), plus dukungan cookie owner
- [x] `api/collect.php`: CORS ketat & verifikasi `Origin`/`Referer` vs domain `site_key`, rate limit 2 lapis berbasis DB, daily rotating `visitor_hash` (`SHA256(IP+UA+site_id+YYYY-MM-DD+salt)`), UA/GeoIP parser, kuota + grace period 3 hari + email peringatan, multi-row batch INSERT
- [x] `src/Geo.php`: reader MaxMind GeoLite2 `.mmdb` v2 pure-PHP streaming (`fseek`, hemat memori) + fallback header CDN tersanitasi

**Keputusan teknis Fase 2:**
- `t.js` memakai `fetch` tanpa header kustom (`text/plain`) → *simple request*, menghindari preflight CORS; `sendBeacon` untuk exit/heartbeat akhir.
- `visitor_hash` memakai `site_id` (integer) sesuai invariant, bukan `site_key`; durasi aktif disimpan pada event `pageleave` lalu di-propagasi ke event sesi agar rollup akurat.
- Probe geolokasi MMDB membaca hanya node & data yang diperlukan (tidak `file_get_contents` 60 MB) agar aman di bawah `memory_limit` cPanel.

**Perubahan skema:** tidak ada tabel baru; memakai `raw_events` (termasuk `http_status` untuk 404 hygiene), `usage_monthly.grace_until`, `sites.self_exclude_token`, `rate_limits`.

**Catatan cPanel:** Satu batch INSERT untuk ≤25 event per request menekan beban MySQL; tidak ada file small-write per kunjungan.
## Fase 3 — Rollup, Analitik, Export & Downgrade `[x]`

- [x] `cron/jobs/rollup.php`: agregasi `raw_events` → `daily_site_stats` & 12 `daily_dimension_stats`, cursor per site di `cron_state`, hanya menghitung ulang tanggal belum ada + hari berjalan, batas aman LVE per invocation, `CONVERT_TZ` memakai offset numerik sesuai zona waktu tiap domain
- [x] `api/stats.php`: ringkasan, real-time 5 menit, time series, dimensi, filter (`today`/`7d`/`30d`/`custom`), autentikasi session atau read-only API key (Premium)
- [x] Dashboard Ringkasan & Analitik: kartu metrik, grafik SVG, tab dimensi, empty state, share link read-only berwatermark
- [x] `api/export.php` + `src/Export.php`: CSV (BOM UTF-8) untuk Starter+, XLSX (OOXML via `ZipArchive`, tanpa library) untuk Premium
- [x] **Downgrade Rule** (`src/Billing.php::applyPlan`): domain aktif berlebih diarsipkan deterministik (tertua dipertahankan) + alur pemilihan domain di halaman Domains; `Usage::syncAfterPlanChange` memicu grace period bila pemakaian melebihi kuota baru

**Keputusan teknis Fase 3:**
- `stat_date` mengikuti zona waktu domain (offset numerik PHP `DateTimeZone::format('P')`), sehingga tidak bergantung pada tabel timezone MySQL yang belum tentu terpasang di cPanel.
- Grafik memakai atribut SVG (bukan inline `style`) agar tetap patuh CSP `style-src 'self'`.
- `unique_visitors` pada roll-up dimensi adalah penjumlahan estimasi harian (standar roll-up); ringkasan memakai `COUNT(DISTINCT visitor_hash)` harian.
- Export XLSX menghasilkan file OOXML minimal dengan inline strings tanpa dependensi Composer.

**Perubahan skema:** tidak ada tabel baru; memanfaatkan `daily_site_stats`, `daily_dimension_stats`, `cron_state`, `usage_monthly`, `sites.archived_at`.

**Catatan cPanel:** Rollup dibatasi `batch * 2` tanggal per invoke sehingga aman pada LVE; `SELECT ... FOR UPDATE` pada transaksi `usage_monthly` mencegah race kondisi kuota.
## Fase 4 — Uptime, SEO/Security Audit, Alert & Billing `[x]`

- [x] `src/Probes.php`: SEO Diagnostic Lite (`<title>`, meta description, canonical, robots/noindex, OG dasar, `<h1>`, `/robots.txt`, `/sitemap.xml`, 404 hygiene dari kunjungan) + Security Header & TLS Hygiene (HSTS, CSP, XFO, XCTO, Referrer-Policy, Permissions-Policy, redirect HTTP→HTTPS, sisa umur SSL, skor & grade A–F + rekomendasi)
- [x] `src/Uptime.php`: probe berkala, threshold 3 kegagalan beruntun sebelum `DOWN`, insiden open/resolve, uptime % 30 hari, alert dengan cooldown 30 menit
- [x] `src/Notifier.php`: alert email via `mail()` + webhook terenkripsi (AES-256-GCM) yang tetap melalui SSRF guard, dedupe `alert_deliveries`
- [x] API: `api/audits.php`, `api/audit-run.php` (CSRF + throttle manual Free 1×/24 jam), `api/uptime.php`, `api/billing.php`, `api/webhook.php` (HMAC + idempotensi `reference_id`), `api/sites.php`
- [x] Cron job aktif: `uptime`, `audits` (+ SSL expiry alert Premium), `billing` (expiry + downgrade), `digest`, `retention`
- [x] Tab UI Diagnostik & Uptime, manajemen billing & `payment_logs`, kanal alert, API key read-only & tim (Premium)

**Keputusan teknis Fase 4:**
- Manual audit untuk Free dibatasi 1×/24 jam (sesuai "audit keamanan manual terbatas 1x/hari"); Starter/Premium juga memiliki throttle manual agar tidak menyalahgunakan probe, di luar jadwal cron otomatis.
- Sisa umur TLS dibaca via `stream_socket_client('ssl://...')` dengan `peer_name` & verifikasi sertifikat; probe DNS divalidasi lebih dulu oleh SSRF guard.
- Webhook kustom pengguna **tidak dipercaya**: didekripsi lalu tetap melewati `Security::httpProbe` (blokir IP privat/metadata, timeout ≤10s, 1 MB).
- Tim Premium bersifat read-only pada analitik/diagnostik (owner tetap satu-satunya yang dapat memutasi domain/billing); `team_members` menyimpan relasi owner↔member.

**Perubahan skema:** tidak ada tabel baru; mengisi `seo_audits`, `security_audits`, `uptime_checks`, `uptime_incidents`, `payment_logs`, `alert_deliveries`, `api_keys`, `team_members`, `users.webhook_url_enc`, `users.digest_frequency`.

**Catatan cPanel:** Semua probe memakai `CURLOPT_NOSIGNAL` & `CURLOPT_RESOLVE` agar stabil pada PHP-FPM/LVE; `mail()` & `ZipArchive` adalah ekstensi bawaan cPanel (tanpa daemon tambahan).
## Fase 5 — Self-Review & Hardening `[x]`

### Temuan & Perbaikan
1. **KRITIS — Deklarasi fungsi ganda `from_config()`** di `src/Bootstrap.php` (fatal error pada setiap request). Digabung jadi satu fungsi dengan parameter opsional `$key`; diverifikasi dengan `php -l` sungguhan.
2. **KRITIS — Eskalasi hak verifikasi pembayaran:** `api/billing.php::verify_manual` awalnya menerima `user_id` dari sesi pengguna, memungkinkan user mengaktifkan paket berbayar tanpa pembayaran. Sekarang mewajibkan `X-From-Admin-Token` (`payment_admin_token`) dari config, atau memakai webhook gateway bertanda tangan HMAC.
3. **KRITIS — Reader MMDB pure-PHP** (`src/Geo.php`): ditemukan & diperbaiki 4 bug lewat uji against test database resmi MaxMind — metadata scalar tidak di-decode, `self::$meta` null saat decode metadata, ukuran node `record_size/4` (bukan `/8`), dan double-skip prefix IPv4 pada tree IPv6. Hasil kini **identik** dengan `MaxMind\Db\Reader` resmi (GeoLite2-City/Country, record 24/28/32, IPv4 & IPv6); sanitasi kota kini menjaga Unicode (mis. `Linköping`).
4. **Starvation cron:** `max-jobs=2` + urutan tetap membuat `audits`/`billing`/`digest`/`retention` tidak pernah jalan saat cron 5 menit. Diubah ke `max-jobs=6` dan diurutkan berdasarkan job paling lama tertunda.
5. **Kolisi unique key rollup:** `daily_dimension_stats.dim_value` dipotong ke 191 karakter agar selaras dengan prefix `UNIQUE KEY (..., dim_value(191))`.
6. **Retensi paket lengkap:** `cron/jobs/retention.php` kini juga membuang `daily_site_stats` & `daily_dimension_stats` sesuai retensi paket (14 hari / 6 bulan / 2 tahun), selain `raw_events`.
7. **Dedupe digest:** `cron/jobs/digest.php` mencatat `alert_deliveries` per hari/minggu ISO agar tidak terkirim dua kali saat cron 12 jam.
8. **Self-exclusion multi-domain:** kunci `localStorage` diubah per `site_key` (`from_se_<site_key>`, fallback `from_se`) agar token beberapa domain tidak saling menimpa; `t.js` tetap **1.963 byte** (< 2 KB).
9. **Upgrade memulihkan grace:** `Usage::syncAfterPlanChange` menghapus `grace_until`/`paused_at` bila pemakaian sudah masuk kuota paket baru.
10. **Webhook alert diperketat:** wajib HTTPS selain melewati SSRF guard; `amount` webhook dibatasi; `Billing::applyPlan` membersihkan status grace saat upgrade.
11. **Alur pilih domain pasca-downgrade:** formulir pemilihan kini menampilkan semua domain (aktif & diarsipkan) sehingga pengguna dapat menukar domain mana yang dipertahankan.
12. **Konsistensi sesi:** `Session::bindUser` memakai upsert agar baris sesi ada segera setelah `session_regenerate_id(true)`.
13. **Kompatibilitas cPanel 500 (hotfix deployment):** `php_flag`/`php_value`, `Options`, dan `DirectoryIndex` di seluruh `.htaccess` dihapus karena memicu Apache 500 pada handler PHP-FPM/FastCGI/LSAPI atau `AllowOverride` ketat; pengaturan PHP dipindahkan ke `public/.user.ini` (dilindungi `<FilesMatch>`), ditambah panduan troubleshooting 500 di `README.md`.
14. **KRITIS — Fatal `Class "Session" not found` (runtime PHP 8.x):** `public/index.php` dan 9 file view memanggil class `From\*` tanpa import namespace. Ditambahkan `use From\...;` pada seluruh file global-namespace; diaudit dengan parser AST (54 file, **0 referensi class tak terselesaikan**) dan diuji eksekusi entry point.
15. **Deprecation PHP 8.1+ `SessionHandlerInterface::gc`:** ditambahkan `#[\ReturnTypeWillChange]` (komentar `#` aman di PHP 7.3) dan `gc()` kini mengembalikan jumlah baris terhapus (`int`), terverifikasi pada PHP 8.5 tanpa notice.

### Verifikasi
- `php -l` (PHP 8.5) pada seluruh 54 file PHP: **0 error**.
- Smoke test: 16 alamat IP privat/loopback/metadata/CGNAT/IPv6 diblokir; CORS/origin, AES-256-GCM (termasuk deteksi tamper), daily hash, normalisasi URL, UA parser, paket, range tanggal, XLSX (ZIP + escaping XML), MMDB vs reader resmi: **lulus**.
- `node --check` pada `t.js` & `assets/app.js`: **lulus**; `bash -n scripts/backup.sh`: **lulus**.
- Audit kompatibilitas PHP 7.3: tidak ada typed properties, `match`, `str_contains`, arrow function, nullsafe, atau `??=`; tidak ada inline `<script>`/inline `style` di view (patuh CSP).

### Keputusan teknis & cPanel
- Seluruh dependensi runtime adalah ekstensi bawaan cPanel (`pdo_mysql`, `openssl`, `curl`, `mbstring`, `json`, `zip`, `dom`, `filter`); tidak ada `composer install` / `npm install` / daemon di server.
- Satu file CSS Tailwind statis (~29 KB) + satu `app.js` + `t.js` (< 2 KB); seluruh state di DB dengan session DB, satu lock file cron, dan maksimal 14 file log harian → hemat inode & storage.
- `README.md` dan `progress.md` difinalisasi pada fase ini.
