# Progress Pembangunan — From (Privacy-First Web Analytics SaaS)

Status Legenda: `[ ]` Belum mulai | `[-]` Sedang dikerjakan | `[x]` Selesai

---

## Ringkasan Progres Fase

- [x] **Fase 0 — Bootstrap** (Selesai)
- [x] **Fase 1 — Auth, Layout Light/Dark, CRUD Sites, Share Link & Self-Exclusion** (Selesai)
- [x] **Fase 2 — Tracking Snippet (`t.js`) & Collector API (`api/collect.php`)** (Selesai)
- [x] **Fase 3 — Cron Runner (`cron/run.php`), Rollup, Dashboard Analitik, Export CSV/.xlsx & Downgrade Rule** (Selesai)
- [x] **Fase 4 — Uptime Monitor, SEO/Security Audits, Alert Email/Webhook & Billing/`payment_logs`** (Selesai)
- [x] **Fase 5 — Self-Review, Hardening, Pengujian Menyeluruh & Finalisasi Dokumentasi** (Selesai)

---

## Detail Per Fase

### Fase 0 — Bootstrap `[x]`
- **Target:** Struktur direktori publik/privat, konfigurasi rahasia di luar akses publik, skema `database.sql` (MariaDB 10.11 / MySQL 8) + mirror SQLite, helper keamanan inti (CSRF, CORS, SSRF, enkripsi AES-256-GCM, rotasi log, cache, rate limiter DB, respons JSON konsisten), skrip backup `mysqldump` tanpa `DEFINER` + `rsync`, serta `README.md` dan `progress.md`.
- **Keputusan Teknis:**
  - Memisahkan `public/` sebagai satu-satunya direktori yang dapat diakses publik; `config/`, `src/`, `cron/`, `database/`, `scripts/`, dan `storage/` berada di luar `public/` serta diproteksi tambahan via `.htaccess`.
  - `declare(strict_types=1);` diterapkan menyeluruh pada seluruh berkas PHP.
  - `database/database.sql` ditulis khusus untuk MariaDB 10.11 / MySQL 8 (InnoDB, `utf8mb4_unicode_ci`, indeks teroptimasi pada `raw_events(site_id, created_at)` dan `raw_events(site_id, session_id)`, `PRIMARY KEY (site_id, stat_date)` pada `daily_site_stats`, `UNIQUE KEY (site_id, stat_date, dim_type, dim_value(191))` pada `daily_dimension_stats`).
  - `src/Core/Database.php` mendukung PDO MariaDB/MySQL (`DB_DRIVER=mysql`) sebagai target produksi utama dan PDO SQLite (`DB_DRIVER=sqlite`) sebagai fallback otomatis untuk lingkungan lokal/preview tanpa server MariaDB aktif, dengan seluruh query berbasis *prepared statements*.
  - `src/Core/Logger.php` memakai satu berkas log per kanal dengan rotasi ukuran (`max 2 MB`) dan kompresi `.gz` (maks 5 arsip) agar tidak menumpuk ribuan file kecil.
  - `src/Core/RateLimiter.php` berbasis tabel `rate_limits` di database agar tidak membuat file kecil per IP/pengguna.
  - `src/Core/SsrfGuard.php` memblokir seluruh rentang IP privat/loopback/link-local/metadata (IPv4 & IPv6 termasuk IPv4-mapped), validasi tiap redirect, timeout maks 10 detik, dan batas respons maks 1 MB.
- **Perubahan Skema:**
  - Menyusun skema awal `database/database.sql` dan `database/schema_sqlite.sql` mencakup 12 tabel inti sesuai spesifikasi (`users`, `sites`, `subscriptions`, `usage_monthly`, `payment_logs`, `audit_logs`, `raw_events`, `daily_site_stats`, `daily_dimension_stats`, `uptime_checks`, `uptime_incidents`, `security_audits`, `seo_audits`) serta 7 tabel pendukung SaaS (`password_resets`, `share_links`, `api_keys`, `team_members`, `rate_limits`, `notifications`, `cron_state`).
- **Catatan Operasional:**
  - Lingkungan sandbox Arena memiliki Node.js v22 + Python 3.11 tanpa paket `php`/`mariadb` sistem bawaan dan akses `apt-get` dibatasi kebijakan egress. Untuk tetap menjalankan, menguji, dan menampilkan pratinjau langsung aplikasi PHP native ini, disediakan harness runner PHP 8.3 berbasis `@php-wasm/node` di `tools/` (di luar alur produksi dan tidak mengubah arsitektur PHP native murni untuk hosting MariaDB/MySQL).

### Fase 1 — Auth, Layout Light/Dark, CRUD Sites, Share Link & Self-Exclusion `[x]`
- **Target:** Sistem autentikasi multi-tenant (Register, Login, Logout, Reset Password, CSRF, Audit Log), layanan domain multi-tenant dengan `site_key` unik 16 karakter & timezone per domain, layout dashboard responsif Light/Dark Mode berbasis Tailwind CSS ter-kompilasi (`public/assets/css/app.css`), share link read-only dengan watermark, notifikasi in-app, self-exclusion, serta skrip seeder demo.
- **Keputusan Teknis:**
  - `SubscriptionService` mengimplementasikan Anti-Boncos (peringatan 80%, masa tenggang 3 hari di 100%, pause `429`) dan Aturan Downgrade deterministik (mengunci domain berlebih dan menyediakan alur pilihan domain aktif).
  - Rahasia disimpan terenkripsi AES-256-GCM melalui `Crypto` (untuk `webhook_url`/token) dan dicatat di `AuditLogger`.
  - `public/t.js` dibangun secara mandiri dan dioptimalkan menjadi `1.857 byte` (`< 2 KB`), lulus `node --check`.
  - Skrip seeder `scripts/seed.php --force` menyiapkan akun demo Premium (`demo@from.app`) dan Free (`free@from.app`), domain contoh `example.com`, data contoh 14 hari, share link, uptime, audit, notifikasi, dan audit log.
- **Verifikasi:**
  - Seluruh rute HTTP (`/`, `/login`, `/login?demo=1`, `/register`, `/logout`, `/forgot-password`, `/app`, `/app/sites`, `/api/sites.php`, `/api/notifications.php`, `/share/{token}`, `/t.js`, `/assets/css/app.css`) telah diuji langsung di atas PHP 8.3.37 dan lulus termasuk validasi CSRF (`403`), batas domain paket Free (`403 PLAN_LIMIT_REACHED`), CRUD domain (`201`/`200`), rotasi `site_key`, dan share link read-only.

### Fase 2 — Tracking Snippet (`t.js`) & Collector API (`api/collect.php`) `[x]`
- **Target:** Snippet pelacakan privasi < 2 KB (`public/t.js`), mesin ingest event (`POST /api/collect.php` & `OPTIONS /api/collect.php`), parser GeoIP MaxMind `.mmdb` + fallback header CDN (`GeoService`), deteksi bot/UA, serta halaman pengujian langsung `/demo`.
- **Keputusan Teknis:**
  - `public/t.js` berukuran `1.851 byte` (`< 2 KB`), mengirim `pageview`, `heartbeat` khusus saat tab terlihat (`document.visibilityState === 'visible'`, dibatasi maks 30 detik), dan custom event (`window.from.track()`) serta `navigator.sendBeacon` (`text/plain`) saat `pagehide`/`visibilitychange`.
  - `src/Services/GeoService.php` mendukung pembacaan langsung file biner MaxMind `GeoLite2-City.mmdb` / `GeoLite2-Country.mmdb` (baik via Composer `MaxMind\Db\Reader` maupun reader biner internal murni PHP) dan fallback otomatis ke header CDN (`CF-IPCountry`, `CF-IPCity`, `X-Vercel-IP-Country`, `CloudFront-Viewer-Country`, dll.).
  - `src/Services/CollectorService.php` dan `public/api/collect.php` menegakkan Invariant #1 (hash harian `SHA256(IP+UA+site_id+YYYY-MM-DD+server_salt)`, tanpa kolom IP mentah di `raw_events`), Invariant #4 (validasi ketat `Origin`/`Referer` & strict CORS tanpa wildcard `*`), Invariant #5 (Anti-Boncos + grace period 3 hari lalu `429 QUOTA_EXCEEDED`), dan Invariant #6 (domain terkunci ditolak `403 SITE_LOCKED`).
  - `src/Views/demo.php` (`/demo`) menyediakan pengujian interaktif langsung terhadap snippet & collector serta tombol pendaftaran 1-klik host preview agar validasi Origin tetap berjalan nyata tanpa bypass.
- **Verifikasi:**
  - 15 skenario uji HTTP nyata lulus 100% (preflight `OPTIONS` valid `204` vs origin asing `403` tanpa ACAO, normalisasi path & UTM, GeoIP CDN, filter bot, self-exclusion, clamping heartbeat 30 dtk, gating Custom Events Free `403` vs Premium `202`, format `text/plain` sendBeacon, grace period 100% kuota `202` -> kadaluwarsa `429`).
  - Mengubah SQLite fallback dari `WAL` ke `DELETE` (`busy_timeout=5000`) di `Database.php` agar stabil di lingkungan virtual FS sandbox (`SQLSTATE[HY000]: locking protocol` teratasi).

### Fase 3 — Cron Runner (`cron/run.php`), Rollup, Dashboard Analitik, Export CSV/.xlsx & Downgrade Rule `[x]`
- **Target:** Mesin roll-up `raw_events` -> `daily_site_stats` & `daily_dimension_stats` (Invariant #2), cron runner stateless dengan kunci `flock()` (`cron/run.php` + `--module=`), mesin analitik multi-tenant & real-time 5 menit, Export CSV & `.xlsx` murni PHP, API Billing & Downgrade Rule interaktif (Invariant #6), serta halaman Dashboard Analitik, Billing, dan Share Link publik.
- **Keputusan Teknis:**
  - `src/Services/RollupService.php` melakukan agregasi harian idempoten ke `daily_site_stats` dan 12 dimensi di `daily_dimension_stats`, plus pembersihan retensi `raw_events` (7 hari Free / 30 hari Starter-Premium) dan roll-up (14 hari / 180 hari / 730 hari).
  - `src/Services/AnalyticsService.php` menggabungkan data roll-up historis + live hari ini tanpa duplikasi serta menghitung pengunjung aktif 5 menit terakhir (cache 10 detik) dengan timezone per domain (default `Asia/Jakarta`) dan gating dimensi sesuai paket.
  - `src/Services/ExportService.php` menghasilkan file CSV (Starter/Premium) dan workbook Office Open XML `.xlsx` valid 2-sheet (Premium) murni PHP tanpa pustaka eksternal.
  - `cron/run.php` menggunakan `flock(LOCK_EX | LOCK_NB)` di `storage/locks/` serta mencatat status tiap modul ke tabel `cron_state`, mendukung `--module=all|rollup|maintenance|uptime|audits|digest`.
- **Verifikasi:**
  - Seeder menghasilkan 28 baris `daily_site_stats` dan 1.422 baris `daily_dimension_stats` nyata; `cron/run.php --module=all --json` sukses mengeksekusi `rollup` & `maintenance` dan mencatatnya di `cron_state`.
  - Uji HTTP memverifikasi `/app`, `/app?range=30d`, `/app/billing`, `/api/stats.php` (sesi & `share_token`), `/api/export.php` (CSV 200, `.xlsx` 200 terverifikasi struktur ZIP XML valid, Free plan `403 FEATURE_NOT_AVAILABLE`), `/share/{token}` dengan watermark resmi, serta alur downgrade Premium->Free (Invariant #6: domain berlebih terkunci, pemilihan domain aktif interaktif berhasil, dan collector menolak domain terkunci dengan `403 SITE_LOCKED`).

### Fase 4 — Uptime Monitor, SEO/Security Audits, Alert Email/Webhook & Billing/`payment_logs` `[x]`
- **Target:** Monitor uptime & latensi per domain (insiden, threshold kegagalan berurutan, notifikasi pemulihan), SEO Diagnostic Lite, audit Security Header & TLS Hygiene dengan grade A–F + rekomendasi, alert email/webhook terenkripsi dengan cooldown, serta pengaturan akun (webhook, API key read-only, anggota tim, custom CNAME), `payment_logs` + webhook billing idempoten, dan cron `uptime`/`audits`/`digest`.
- **Keputusan Teknis:**
  - `src/Services/UptimeService.php`: `probeSite()` memakai `SsrfGuard::safeHttpFetch()` (timeout ≤ 8 dtk, ≤ 256 KB, validasi tiap redirect), `classifyProbeResult()` memisahkan `up`/`degraded` (ambang `monitoring.uptime_degraded_ms`) /`down`, insiden dibuka hanya setelah `uptime_fail_threshold` kegagalan berurutan, alert ditahan `AlertService::acquireCooldownSlot()` (`monitoring.alert_cooldown_minutes`), dan `getSiteUptimeSummary()` menyajikan uptime %, latensi, 40 check terakhir, dan riwayat insiden.
  - `src/Services/SecurityAuditService.php`: memeriksa HSTS, CSP, `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, redirect HTTP→HTTPS, dan TLS via `SsrfGuard::inspectTls()`; menghasilkan skor, grade A–F, serta rekomendasi; notifikasi SSL expiring memakai `AlertService::notifySslExpiryIfNeeded()`.
  - `src/Services/SeoAuditService.php`: `analyzeHtml()` murni (deterministik, mudah diuji) menilai title, meta description, canonical, `robots`/`noindex`, Open Graph, jumlah `h1`, `/robots.txt`, `/sitemap.xml`, dan dampak trafik 404 dari `daily_dimension_stats`; skor 0–100 + daftar isu ber-severity.
  - `src/Services/AlertService.php` + `SsrfGuard`: webhook keluar kini mengirim `POST` JSON dengan header `Content-Type`, `X-From-Event`, dan `X-From-Signature` (HMAC-SHA256 atas body) sehingga penerima dapat memverifikasi keaslian; email memakai transport `log` yang dapat diganti `mail` via env.
  - `src/Services/BillingService.php`: konfigurasi webhook pelanggan disimpan terenkripsi AES-256-GCM (`webhook_url_enc`/`webhook_secret_enc`), API key read-only hanya ditampilkan sekali (`from_ro_...`, disimpan sebagai SHA-256 + prefix), anggota tim dengan batas seat per paket, custom collector CNAME (Premium), serta `processBillingWebhook()` yang memverifikasi HMAC/secret dan idempoten terhadap `reference_id`.
  - `Config::set()` ditambahkan untuk override runtime (dipakai CLI/tester), dan `SsrfGuard::safeHttpFetch()` mengembalikan penanda `ssrf_blocked` sehingga service dapat membedakan penolakan SSRF dari kegagalan jaringan biasa.
  - API baru: `GET /api/audits.php`, `POST /api/audit-run.php`, `GET|POST /api/uptime.php`, `GET|POST /api/settings.php`, `POST /api/billing-webhook.php`; halaman baru: `/app/seo`, `/app/security`, `/app/uptime` (grafik latensi via `FromCharts.renderLatencyChart`), `/app/settings`.
  - `public/index.php` mendapat fallback front-controller `/api/{endpoint}.php` dan seluruh cabang placeholder Fase 4 dihapus agar tidak ada lagi tampilan "sedang disiapkan".
- **Verifikasi:**
  - `cron/run.php --module=all --json` mengeksekusi **kelima** modul (`rollup`, `maintenance`, `uptime`, `audits`, `digest`) tanpa `skipped_not_installed`, dan kegagalan audit per-domain kini tercatat di `storage/logs/cronaudits.log` (bukan gagal senyap).
  - Suite E2E HTTP (97 assertion, 100% lulus): proteksi sesi (`302`) & `401` pada seluruh API baru, rendering 4 halaman dashboard baru tanpa placeholder, `?site_id=` dipertahankan, audit manual SEO/Security (`201`) + riwayat, penolakan SSRF `400` untuk `127.0.0.1`, `localhost`, dan `169.254.169.254` (uptime & webhook), siklus insiden uptime (`pending_threshold` → `down_opened` → cooldown menahan alert → `down_open`), notifikasi `uptime_down` tersimpan, konfigurasi webhook terenkripsi di DB (plaintext tidak pernah tersimpan; respons selalu termask), pembuatan/revoke API key read-only (`from_ro_...`, hash SHA-256, key dicabut langsung `401`, key read-only tidak bisa menulis), undangan/revoke anggota tim, custom CNAME Premium + embed snippet, batas Free (audit manual ke-2 `429 AUDIT_LIMIT_REACHED`, API key/tim/webhook `403`), dan webhook billing (`401` tanpa signature, `201` dengan HMAC valid, replay `200 idempotent_replay` dengan satu baris `payment_logs`, upgrade `subscription` pelanggan).
  - Suite CLI layanan (20 assertion uptime + 17 assertion audit, 100% lulus) memakai `tests/fixtures/http_stub.js` untuk menguji jalur positif yang tidak bisa dicapai dari runtime server sandbox: probe `up` (HTTP 200 + latensi), klasifikasi `degraded` untuk respons lambat, threshold→insiden→cooldown, pemulihan (`recovered` + notifikasi), `uptime_pct`/ringkasan, penolakan SSRF saat opt-in dimatikan, serta SEO/security audit pada target "rich" (grade A/B, HSTS+CSP terdeteksi, canonical/robots/sitemap) vs target "bare" (skor turun, rekomendasi muncul).
  - Uji regresi UI/HTTP pasca-`seed.php --force`: `/`, `/demo`, `/login`, `/register`, `/forgot-password`, `/t.js`, `/share/{token}`, `/app`, `/app/analytics?range=30d`, `/app/sites`, `/app/seo`, `/app/security`, `/app/uptime`, `/app/settings`, `/app/billing` seluruhnya `200` tanpa `Fatal error`/`Warning`/placeholder.
- **Catatan Lingkungan:**
  - Runtime server `@php-wasm/node` di sandbox tidak memiliki akses HTTP keluar (dan DNS publik di-resolve ke IP proxy egress yang termasuk rentang privat), sehingga probe/audit nyata dari server selalu berakhir sebagai kegagalan; karena itu jalur positif diverifikasi lewat CLI dengan `ALLOW_PRIVATE_PROBES_FOR_TESTS`/`Config::set()`. Di hosting PHP+MariaDB normal, jalur ini berjalan langsung tanpa flag tersebut (default tetap memblokir IP privat — Invariant #3).
- **Perubahan Skema:** tidak ada tabel baru pada fase ini; seluruh kolom (`sites.custom_collector_domain`, `sites.uptime_*`, `users.webhook_*_enc`, `api_keys`, `team_members`, `uptime_checks/incidents`, `security_audits`, `seo_audits`, `payment_logs`) sudah disiapkan sejak Fase 0.

### Fase 5 — Self-Review, Hardening, Pengujian Menyeluruh & Finalisasi Dokumentasi `[x]`
- **Target:** Audit mandiri seluruh kode Fase 0–4, penutupan celah (gap) yang ditemukan, suite pengujian otomatis yang dapat dijalankan ulang, verifikasi pratinjau Arena, serta finalisasi `README.md` dan `progress.md`.
- **Temuan Self-Review & Perbaikan:**
  - **Celah batas seat tim:** `BillingService::inviteTeamMember()` sebelumnya menerima jumlah anggota tak terbatas dan diam-diam mengubah role tak dikenal menjadi `viewer`. Kini role wajib `admin|viewer` (`400`) dan jumlah seat dibatasi `plans.*.max_team_members` (Free/Starter `0`, Premium `5`) dengan pesan `403 PLAN_FEATURE_LOCKED`/`DomainException` saat penuh.
  - **Kegagalan audit senyap di cron:** `cron/tasks/audits.php` menelan exception tanpa jejak. Sekarang setiap domain yang gagal diaudit dicatat ke `storage/logs/cronaudits.log` (kanal `cron.audits`) sehingga operator tahu penyebabnya (mis. SSRF/dns).
  - **Ketidaktegasan penolakan SSRF:** service membedakan blokir SSRF dari kegagalan jaringan hanya lewat pencocokan substring pesan. `SsrfGuard::safeHttpFetch()` kini mengembalikan penanda eksplisit `ssrf_blocked` sehingga `SeoAuditService`/`SecurityAuditService` menolak target terlarang secara deterministik (`400 AUDIT_REJECTED`).
  - **Konsistensi opt-in probe privat:** `safeHttpFetch()` tidak lagi mengabaikan `security.allow_private_probes_for_tests` (sebelumnya hanya `validateUrl()` yang membacanya), sehingga flag opt-in berlaku konsisten; default tetap memblokir (Invariant #3).
  - **Testabilitas klasifikasi uptime:** logika `up`/`degraded`/`down` diekstrak ke `UptimeService::classifyProbeResult()` yang murni dan dapat diuji tanpa jaringan.
  - **Override konfigurasi untuk pengujian:** `Config::set()` (dot notation, tidak persist) ditambahkan agar CLI/tester dapat mengubah nilai runtime tanpa menyentuh berkas konfigurasi produksi.
  - **Kode mati & placeholder:** seluruh cabang `else` placeholder Fase 3/4 di `public/index.php` dihapus; routing `/api/{endpoint}.php` ditangani front controller dengan rapi.
  - **Seeder Free tidak lengkap:** `scripts/seed.php` kini juga membuat domain `warungkopi.example.id` + 7 hari data untuk `free@from.app` sehingga gating paket Free dapat diuji langsung tanpa langkah manual.
  - **Kebocoran rahasia di repo:** `storage/.app_secrets.json` ditambahkan ke `.gitignore` (berisi kunci enkripsi & secret webhook hasil generate otomatis).
  - **Operator experience cron:** `php cron/run.php --help` menampilkan usage lengkap (`--module`, `--json`, `--force`, `--lookback`).
  - **Undefined variable di dashboard:** sweep log server mengungkap `Undefined variable $appUrl` pada `src/Views/dashboard/analytics.php` (dipakai untuk URL share link). Variabel kini di-resolve dari `Config::get('app.url')` di view tersebut; seluruh 24 rute UI (Premium + Free + share + demo + landing, termasuk `?range=custom`, `?new=1`, `?welcome=1`) kembali tanpa `Warning`/`Notice`.
  - **Sesi di iframe pratinjau:** cookie sesi default `SameSite=Lax` akan terbuang saat dashboard di-embed sebagai iframe lintas-situs (mis. proxy pratinjau Arena). `security.session_samesite` + `security.preview_host_suffix` (default `.e2b.app`) membuat host pratinjau memakai `SameSite=None; Secure` secara otomatis, sementara domain produksi tetap `Lax`.
- **Suite Pengujian Otomatis (baru):**
  - `tests/run_tests.php` — 9 grup (`core`, `plans`, `auth`, `sites`, `analytics`, `billing`, `monitoring`, `audits`, `settings`), **182 assertion, 100% lulus**, berjalan offline pada database sekali-pakai `storage/testsuite-<pid>.db` (tidak menyentuh data produksi) dan mendukung `--verbose`, `--group=`, `--help`.
  - `tests/fixtures/http_stub.js` — stub HTTP deterministik (`rich`/`bare`/`slow`/`error`) untuk menguji probe & analyzer tanpa bergantung internet.
  - Cakupan: AES-256-GCM (round-trip, tamper), masking, blokir SSRF (IPv4 privat, loopback, link-local, IPv6, IPv4-mapped, hostname internal, kredensial URL, port ilegal), matriks paket, Aturan Downgrade (Invariant #6: 3 domain Premium -> 1 aktif + 2 terkunci), registrasi/login/ganti password/reset token, API key read-only (hash SHA-256, revoke), CRUD domain, share link (buat/resolve/revoke), embed snippet + custom CNAME, roll-up idempoten (`daily_site_stats` & `daily_dimension_stats`, 404 excluded dari sessions/duration), analitik + gating dimensi paket, export CSV/`.xlsx` (ZIP valid), webhook billing (HMAC `sha256=` prefix, replay idempoten, penolakan signature/pelanggan/paket invalid), uptime classification + insiden + cooldown, SEO `analyzeHtml` (rich vs bare, noindex, duplicate h1, 404 hygiene), grading header A–F, serta seat/role tim.
- **Verifikasi Menyeluruh:**
  - `lint` 65 berkas PHP: 100% bersih; `node --check` untuk seluruh JS.
  - `cron/run.php --module=all --json`: 5/5 modul `ok`.
  - E2E HTTP **97 assertion lulus**, uji layanan CLI (**20 uptime + 17 audit** assertion lulus), suite otomatis **182 assertion lulus**.
  - Smoke UI pasca `seed.php --force`: `/`, `/demo`, `/login`, `/register`, `/forgot-password`, `/t.js`, `/share/{token}`, `/app`, `/app/analytics?range=30d`, `/app/sites`, `/app/seo`, `/app/security`, `/app/uptime`, `/app/settings`, `/app/billing` semuanya `200`, tanpa `Fatal error`/`Warning`/placeholder.
  - Pratinjau Arena: dev server `node tools/php-wasm-runner.js serve 8080` bind `0.0.0.0:8080` sehingga dapat diakses lewat proxy pratinjau; cookie sesi memakai `SameSite=Lax` dan `X-Forwarded-Proto` dihormati, sehingga login/dashboard berjalan di preview HTTPS.
- **Dokumentasi Final:**
  - `README.md`: instruksi cron `--module=...` yang benar, runner PHP-WASM untuk lingkungan tanpa PHP, bagian baru **Menjalankan Pengujian Otomatis** (termasuk stub HTTP & flag `ALLOW_PRIVATE_PROBES_FOR_TESTS`), batas seat tim Premium, serta detail keamanan webhook (HMAC keluar/masuk & idempotensi).
  - `progress.md`: ringkasan seluruh fase, keputusan teknis, dan bukti verifikasi per fase.

### Hotfix — Syntax Error Import MySQL pada `daily_dimension_stats` `[x]`
- **Gejala:** `ERROR 1064 (42000) at line 193 ... near 'idx_dim_site_type_date (\`site_id\`, \`dim_type\`, \`stat_date\`), CONSTRAINT \`fk...'` (terminal `mysql`) dan error serupa di phpMyAdmin (`Syntax error near 'idx_dim_site_type_date ...' at line 15`, hanya 11 query berhasil).
- **Akar masalah:** salah satu definisi indeks di `database/database.sql` menaruh panjang prefix **di dalam** backtick: `` UNIQUE KEY `uq_daily_dim` (..., `dim_value(191)) ``. MySQL/MariaDB membaca `` `dim_value(191)` `` sebagai nama kolom lalu kehilangan tanda kutip penutup, sehingga parser gagal pada token berikutnya (`idx_dim_site_type_date`, `CONSTRAINT fk_daily_dim_site`) — persis seperti pesan error yang muncul.
- **Perbaikan:** `` `dim_value(191) `` → `` `dim_value`(191) `` (panjang prefix di luar identifier). Seluruh `database/database.sql` kini lolos parser MySQL (`sqlglot`, 24 statement) dan pemeriksaan struktur: 20 tabel, backtick berpasangan, tanpa duplikasi nama indeks, tipe kolom foreign key identik dengan kolom tujuan, tidak ada `TEXT`/`VARCHAR(>255)` tanpa prefix pada indeks.
- **Pencegahan regresi:**
  - Grup tes baru `schema` di `tests/run_tests.php` (13 assertion): backtick berpasangan per baris, larangan pola `` `kolom(n)` ``, jumlah tabel MySQL/SQLite, paritas nama tabel & daftar kolom antar engine, kesesuaian tipe kolom foreign key, keberadaan primary key, keunikan nama indeks, dan kecocokan tabel nyata di database dengan DDL.
  - `scripts/check_schema.php` (baru): verifikasi berdiri sendiri untuk operator — lint DDL (`--ddl-only`) atau cek langsung ke MySQL/SQLite (tabel, kolom, indeks `uq_daily_dim`, charset `utf8mb4`, versi server).
  - `README.md`: langkah import diperjelas (CREATE DATABASE `utf8mb4`, pemilihan DB di phpMyAdmin, verifikasi, dan cara mengulang import dari state bersih).

---

## Fase 6 — Panel Superadmin/Admin `[x]`

### Yang dibangun
- **`src/Services/AdminService.php`** — seluruh query & aksi back-office: `overview()`, `cronHealth()`, `listUsers()/getUser()`, `listSites()`, `listPayments()`, `listAudit()`, plus mutasi `setUserStatus()`, `setUserPlan()`, `setUserAdmin()`, `setSiteLock()`.
- **`src/Http/AdminRouter.php`** — routing server-rendered `/admin`, `/admin/users`, `/admin/users/{id}`, `/admin/sites`, `/admin/payments`, `/admin/audit`; pola POST → redirect → GET dengan flash message.
- **`src/Views/admin/*`** — layout back-office + `overview`, `users`, `user_detail`, `sites`, `payments`, `audit`, `forbidden` (403), `error` (404/500). Tema terang/gelap mengikuti `localStorage.from_theme` seperti dashboard tenant.
- **`AuthService::isAdmin()`** — sumber tunggal pemeriksaan hak (kolom `is_admin`, bukan nama paket).
- **`public/index.php`** — hook rute `/admin*`; login menghormati `?next=/admin` hanya bila akun benar-benar superadmin.
- **`scripts/make_admin.php`** (baru) — `--list`, grant, dan `--revoke` untuk produksi tanpa seeder, lengkap dengan proteksi "superadmin aktif terakhir".
- **`scripts/seed.php`** — akun demo tidak lagi superadmin; seeder membuat akun khusus `admin@from.app` (`AdminFrom2026!`) untuk back-office.

### Keputusan desain
- **Hak akses = `users.is_admin`**, terpisah dari paket langganan, sehingga operator tidak perlu berlangganan Premium hanya untuk mengelola platform.
- **Suspensi bersifat menyeluruh:** status `suspended` memblokir login (jalur `AuthService::login`), menggugurkan sesi berikutnya (`currentUser` memfilter `status = 'active'`), dan mencabut semua API key read-only dalam satu aksi.
- **Kunci domain memakai jalur yang sudah diuji**: `sites.is_locked` dihormati collector (`403 SITE_LOCKED`) dan dilewati cron uptime/audit, jadi tidak ada jalur "kunci kosmetik".
- **Audit-first:** setiap mutasi admin menulis `admin.user_status_changed`, `admin.user_plan_changed`, `admin.site_locked`, `admin.site_unlocked`, `admin.granted`, `admin.revoked` dengan actor = id superadmin + target email/domain/ID.

### Verifikasi
- **Grup tes baru `admin`** di `tests/run_tests.php` (65 assertion): default `is_admin = 0`, promote/demote, overview lengkap 16 kunci, pencarian & filter + paginasi, detail tenant, lock/unlock + validasi alasan, ubah paket (users & subscriptions), suspensi → login ditolak + API key dicabut, guard rail self-lockout, serta kelengkapan audit log.
- **Suite total: 258 assertion, 258 lulus** (`--group=admin` → 65/65).
- **E2E HTTP 31/31** terhadap server nyata: redirect tamu ke `/login?next=/admin`, `403` untuk tenant biasa, `?next` hanya untuk superadmin, 10 halaman admin `200` tanpa warning, POST tanpa CSRF ditolak, suspend/aktifkan, ubah paket, beri/cabut superadmin, lock/unlock domain, dan kelengkapan jejak audit.
- **Collector setelah lock:** `202 ok` → setelah admin lock `403 SITE_LOCKED` → setelah unlock `202 ok`.
- **Regression:** suite lama tetap hijau, `/app` dan halaman publik tidak berubah, log server bersih dari `Warning`/`Fatal error` untuk seluruh rute admin.

---

## Fase 7 — Favicon, Konfigurasi Pembayaran/Aplikasi & Laporan AWStats `[x]`

### 1. Favicon sesuai logo
- Aset baru: `public/favicon.svg` (emerald `#059669` + mark "F" putih, sama dengan logo sidebar), `favicon.ico` (PNG-in-ICO 32px), `favicon-16/32/192.png`, `apple-touch-icon.png` (180px) — dibuat dengan rasterisasi SDF + supersampling agar tepi membulat tetap halus.
- Seluruh layout memasang `<link rel="icon">` (SVG + ICO + PNG) dan `apple-touch-icon`: dashboard tenant, konsol admin, landing, share, demo, serta 4 halaman auth.

### 2. Konfigurasi pembayaran lewat antarmuka
- Tabel baru `app_settings` + `SettingsService` (definisi skema terpusat, validasi, enkripsi AES-256-GCM untuk rahasia).
- Grup **Pembayaran**: provider gateway, merchant ID, API key, webhook secret, rekening bank + atas nama, QRIS, instruksi transfer, mata uang, `payment.enabled`, `payment.auto_activate_on_paid`.
- `/admin/payments` kini punya **pencatatan pembayaran manual** (email tenant, paket, nominal, metode, referensi unik, status) dan aksi **Tandai lunas / Pending / Gagal**. Menandai lunas otomatis memanggil `SubscriptionService::changePlan()` (bila auto-activate) + notifikasi ke tenant.
- Halaman Billing tenant menampilkan rekening, QRIS, dan instruksi dari pengaturan; form konfirmasi transfer dinonaktifkan bila `payment.enabled = 0`, dan endpoint `submit_manual_payment` menolak dengan `403 PAYMENT_DISABLED`.
- Webhook billing memakai `payment.webhook_secret` dari pengaturan (fallback ke `.env`).

### 3. Konfigurasi aplikasi menyeluruh
- `/admin/settings`: Branding (nama aplikasi, URL dasar, email dukungan), Pembayaran, Analitik (catat bot, rentang default, catatan retensi), Notifikasi (email pengirim, digest, retry webhook), Keamanan (allowlist IP admin, SameSite).
- Branding benar-benar dipakai: judul halaman & nama brand di dashboard/admin/landing/auth, `SettingsService::appUrl()` untuk snippet, share link, dan halaman billing.
- **IP allowlist** panel admin ditegakkan di `AdminRouter` (mendukung IP tunggal & CIDR) dengan halaman 403 informatif.
- Rahasia tidak pernah dirender ulang: hanya penanda "tersimpan" + opsi "Hapus nilai tersimpan".

### 4. Laporan lengkap gaya AWStats
- Halaman baru `/app/reports` dengan pemilih **bulan & tahun** (daftar tahun diambil dari data nyata) — ukuran grid padat 3 kolom, tabel 11px, bar mini, panel scroll untuk TOP 25.
- Blok yang tersedia: Summary (7 KPI + kunjungan pertama/terakhir), Monthly history (12 bulan), Days of month, Days of week, Hours (grafik 24 batang), Locales TOP 25 **dengan emoji bendera + nama negara**, Hosts TOP 25 (visitor hash, penjelasan privasi), Authenticated users (kosong + alasan desain), Robots/spiders TOP 25, Visit duration (6 bucket), File type, Downloads, Pages-URL TOP 25, Operating systems, Browsers, Devices, Connect to site from, Search engines, Search keyphrases, Search keywords (dari tokenisasi), HTTP status codes.
- **Data baru yang dikumpulkan:**
  - `raw_events.search_engine` & `search_query` — referrer mesin pencari diparse (`Security::parseSearchReferrer`, 13 mesin), URL penuh tetap tidak disimpan.
  - Tabel `bot_hits` — bot tetap ditolak dari `raw_events` (metrik pengunjung bersih, kuota aman) tetapi dicatat terpisah bila `analytics.record_bots` aktif, lengkap dengan `GeoService::botName()` (+33 pola UA).
- Migrasi bertahap `src/Core/Migrations.php` (versi 3) menambah tabel/kolom yang belum ada pada instalasi lama untuk MySQL maupun SQLite, dijalankan sekali per proses dengan penanda `storage/cache/schema-version.txt`.
- Gating paket: Free tetap melihat summary/basic, sementara Hosts, Search, dan Downloads menampilkan ajakan upgrade.

### Verifikasi
- **Suite: 321 assertion, 321 lulus** (grup baru `config` 27 dan `reports` 38; grup `schema` diperbarui ke 22 tabel).
- **E2E Fase 7: 46/46 lulus** — 19 blok laporan tampil, pemilih bulan/tahun, favicon tertaut, settings tersimpan (termasuk enkripsi API key & tidak bocor ke HTML), rekening muncul di Billing, pencatatan pembayaran + auto-activate paket + tandai gagal, audit `admin.settings_updated`/`admin.payment_created`.
- **E2E admin tetap 31/31**, smoke 20 rute PASS, tidak ada `Warning`/`Fatal error` di log server.
- **Collector terverifikasi:** UA Googlebot & AhrefsBot → `bot_hits` (+2) tanpa menambah pageview (+1 hanya dari pengunjung manusia), dan pageview dengan referrer Google menyimpan `search_engine=google`, `search_query="analytics privasi tanpa cookie"`.
- `scripts/check_schema.php` → BERSIH untuk 22 tabel (MySQL & SQLite).

---

## Fase 8 — Laporan Kompak Berbasis Diagram & Ekspor JPG Siap Cetak `[x]`

### 1. Halaman `/app/reports` jauh lebih padat
- Semua tabel TOP-25 diganti diagram: `src/Core/Chart.php` baru menyediakan `bars()` (bulanan/jam),
  `area()` (tren harian), `donut()` + `legend()` (devices, OS, file type, status HTTP), dan
  `hbars()` (locales berbendera, pages-URL, browsers, connect-from, robots, keyphrase) — semuanya
  SVG murni tanpa JS library/CDN.
- Grid dirapatkan: `gap-2`, panel `p-2.5`, judul 9px uppercase, KPI strip 7 kartu sebaris (xl),
  strip KPI + 18 panel dalam satu layar tanpa tabel panjang.
- Sumbu label aman: sistem koordinat tetap 320 unit sehingga teks tidak gepeng saat panel melebar;
  label pertama/terakhir selalu tampil (Desember tidak lagi terpotong); nilai 0 tidak lagi
  menghasilkan batang "semu".

### 2. Ekspor JPG untuk dicetak
- `src/Services/ReportExportService.php` menyusun satu lembar **A4 landscape 1600×1131**: header
  (branding + periode + domain), strip 7 KPI, 12 panel diagram, dan footer catatan privasi.
- Rute baru `GET /app/reports/export?year&month&format=svg[&dl=1]` (wajib login; tamu diarahkan ke
  `/login`) mengirim `image/svg+xml` dengan deklarasi XML, `Content-Disposition`, `nosniff`, dan
  `no-store`.
- Tombol **Unduh JPG** merender SVG tersebut di browser (`Image` → `canvas` → `toDataURL('image/jpeg', 0.94)`,
  skala 2×, latar putih) lalu mengunduh `from-report-<domain>-<YYYY>-<MM>.jpg`; bila rasterisasi
  gagal, SVG dibuka di tab baru sebagai fallback. Tombol **SVG** mengunduh vektor aslinya.
- Tombol **Cetak** memakai `@media print`: sidebar, header (`#appHeader`), toolbar, dan toast
  disembunyikan, grid menjadi 3 kolom, `@page A4 landscape`, dan kartu `break-inside: avoid`.
- Panel penutup adaptif: paket berbayar mendapat *Search keyphrases*, paket Free mendapat *Days of week*.

### Verifikasi
- **Suite: 340 assertion, 340 lulus** — grup `reports` naik 38 → 57 (19 assertion baru untuk `Chart`
  dan lembar ekspor: dimensi kanvas, jumlah SVG seimbang, panel locales, catatan privasi, fallback
  `embed`, format ribuan, legend persen).
- **E2E Fase 7 46/46 lulus** (label blok laporan disesuaikan dengan judul baru), admin 31/31, smoke 20 rute PASS.
- **Ekspor diverifikasi nyata:** `GET /app/reports/export` tanpa sesi → `302 /login`; dengan sesi →
  `200 image/svg+xml`, 33 KB, XML valid (diparse ulang), dan berhasil dirasterisasi menjadi PNG
  (renderer independen) — 1 lembar + 12 panel, semua SVG tertutup rapi.

---

## Fase 9 — Grafik Rapi (Chart.js), Ekspor Portrait & Batch P0/P1/P2 `[x]`

### Grafik & tampilan
- Chart.js 4.4.4 **di-vendor** ke `public/assets/vendor/chart.umd.js` (tanpa CDN) → grafik laporan tidak
  lagi gepeng/acak: `maintainAspectRatio:false`, `maxBarThickness`, legenda persen, tooltip angka
  `id-ID`, dan warna seragam.
- **Penyebab "widget tanpa padding" ditemukan & diperbaiki**: `public/assets/css/app.css` adalah hasil
  build Tailwind, sehingga kelas baru (`p-4`, `xl:col-span-2`, `space-y-1.5`, dst.) tidak pernah ada di
  CSS. CSS kini dibangun ulang lewat `tools/tailwind-build` setiap kali view berubah; semua kartu memakai
  `from-card p-4`.
- **Parameter selalu terbaca**: setiap grafik punya baris meter (label + batang + nilai + persen) atau chip
  angka; ringkasan puncak (bulan/hari/jam tersibuk) ditampilkan di header kartu.
- **Ekspor JPG kini A4 portrait (1240×1754)**: 2 kolom × 6 panel, nilai tercetak di atas batang, dan
  halaman cetak `@page A4 portrait` (grid 2 kolom).

### Batch P0
1. **Email transaksional**: `MailService` (log/mail/SMTP + STARTTLS), antrean `email_outbox`, cron `mail`,
   verifikasi email (`/verify-email`, saklar wajib verifikasi), reset password memakai transport yang sama.
2. **2FA TOTP + sesi**: `TotpService`, `/login/totp`, aktif/nonaktif di `/app/settings`, `session_epoch`
   + "cabut semua sesi lain", penegakan peran owner/admin.
3. **Ops**: `/healthz` (7 pemeriksaan), `/admin/ops` (kesehatan, cron, backup, purge retensi), cron `ops`.
4. **Billing**: invoice PDF murni PHP, prorata upgrade, Midtrans Snap + verifikasi signature webhook.

### Batch P1
5. **Alert rules** kustom (tabel `alert_rules`, evaluasi cron `alerts`, cooldown 15 menit, kanal email/in-app/both).
6. **Anotasi + goal + funnel** (`/app/growth`, tabel `annotations` & `goals`, funnel 30 hari).
7. **Peran tim** ditegakkan pada mutasi pengaturan/growth.
8. **Retensi terjadwal** (`cron --module=ops` + tombol purge di `/admin/ops`).

### Batch P2
9. **Core Web Vitals RUM** (LCP/CLS/INP/TTFB dari `t.js`, tabel `web_vitals`, ringkasan p75 + rating di laporan).
10. **Slack & Telegram broadcast** untuk alert (grup Notifikasi).
11. **Public API v1** `GET /api/v1-stats.php` (Bearer API key, read-only).
12. *Ditunda (perlu keputusan produk):* i18n dua bahasa dan impor Search Console (butuh OAuth Google).

### Verifikasi
- Suite **367 assertion, 367 lulus**; `check_schema.php` BERSIH (28 tabel, MySQL & SQLite).
- Lint **berkas PHP**: semua lolos; `t.js` diparse ulang oleh Node (valid).
- HTTP nyata: `/healthz` 200 (semua pemeriksaan hijau setelah cron+backup), `/app/growth`,
  `/app/settings`, `/app/billing`, `/app/reports`, `/admin/ops`, `/admin/settings` 200 tanpa warning.
- E2E lama tetap hijau: Fase 7 46/46, admin 31/31, smoke 20 rute PASS.


---

## Fase 10 — Rebranding Identitas Resmi "From — Web Analytics & Monitoring" `[x]`

### Satu sumber brand
1. **`src/Core/Brand.php`** (baru): `SHORT`, `NAME`, `TAGLINE`, `PHILOSOPHY` (*From A to B*), `META_TITLE`, `META_DESCRIPTION`, `MODULES` (analytics/seo/security/uptime/reports + tagline resmi), `MICROCOPY` (empty/healthy/export), serta helper `title()`, `name()`, `tagline()`, `metaDescription()`, `module()` yang menghormati override admin.
2. **`SettingsService`**: kunci baru `branding.tagline` & `branding.meta_description` (grup Branding di `/admin/settings`).
3. **`config/config.php`**: `plans.*.tagline` — Free *Start From the essentials.*, Starter *Grow From data to decisions.*, Premium *Scale From monitoring to full visibility.*

### Penerapan di antarmuka
4. **Landing `/`**: title + meta/OG resmi, hero (eyebrow tagline, H1 `From — Web Analytics & Monitoring`), lima pilar dari `Brand::MODULES` + kartu Automated Reporting, tagline tiap kartu harga, footer brand.
5. **Judul tab**: `layout.php`, `admin/layout.php`, seluruh view auth (`login`, `register`, `forgot`, `reset`, `totp`), `demo.php`, `share.php` memakai `Brand::title()`; label nav & sidebar memakai nama modul resmi (Web Analytics, SEO Diagnostic Lite, Security Header & TLS Hygiene, Uptime & Latency Monitoring, Automated Reporting).
6. **Microcopy**: empty-state di `/app` (dashboard analytics), kondisi sehat di `/app/uptime`, footer ekspor di `/app/reports` + `ReportExportService` (sheet & footer), footer halaman auth.
7. **Billing**: kartu paket aktif menampilkan tagline paket.

### Verifikasi
- Suite **367 assertion, 367 lulus**; `check_schema.php` BERSIH.
- Lint seluruh berkas PHP yang disentuh → lolos; Tailwind dibangun ulang.
- HTTP nyata: `/`, `/login`, `/app`, `/app/uptime`, `/app/reports`, `/app/billing`, `/app/settings`, `/app/growth` memakai judul brand resmi tanpa warning; microcopy empty/healthy/export tampil sesuai kondisinya.
- E2E: Fase 7 **47/47**, admin **31/31**, smoke 20 rute **PASS**.

---

## Fase 11 — Perbaikan Batch + Multi-bahasa EN/ID `[x]`

### Lima perbaikan yang diminta
1. **Unduh JPG `/app/reports` error** (`xmlParseEntityRef: no name`, line 2 col 30537) — footer lembar
   ekspor memakai `self::text(self::e(Brand::NAME), …)` sehingga `&` pada nama brand di-escape sebagai
   entitas XML. Ekspor SVG kini **XML valid** (diverifikasi `ElementTree`), kanvas tetap 1240×1754 A4.
2. **Tombol unduh SVG dihapus** dari toolbar `/app/reports`; tombol **JPG** dipertahankan.
3. **Cetak = format JPG** — `#printBtn` memakai `sheetHtml(svg)` + `fetchSheet()` (SVG yang sama dengan
   sumber rasterisasi JPG) lalu dicetak A4 portrait; fallback `window.open(exportUrl)`.
4. **Share link Hari ini / 7 Hari / 30 Hari** — `share.php` mengambil token dari `$share['token'] ?? $share['share']['token']`,
   sehingga `/share/<token>?range=today|7d|30d` tidak lagi error.
5. **Sidebar kiri** — `layout.php`: aside `sticky` + nav `min-h-0 flex-1 overflow-y-auto` + blok bawah
   (paket, user, keluar) `shrink-0`, jadi tetap menempel di dasar viewport saat konten panjang.
6. **Halaman `/demo`** — dijelaskan sebagai *live tracking tester* produksi (bukan konten khusus demo),
   penanda "Fase 2" dihapus, deskripsi kegunaan + langkah uji ditambahkan, dan tampilan memakai
   komponen terang/gelap yang sama dengan dashboard.

### Multi-bahasa (EN default + ID)
- Modul baru `src/Core/I18n.php` (+ `I18n::init()` di `src/bootstrap.php`), helper global `t()`,
  katalog `lang/en.php` (kosong) & `lang/id.php` (**~950 pasangan**), komponen
  `src/Views/partials/lang-switcher.php` (varian `pill` / `bare`).
- Prioritas locale: `?lang=` → sesi → cookie `from_lang` (1 tahun) → `Accept-Language` → `en`.
- Seluruh view publik, auth, dashboard, dan admin memakai `t()`; `<html lang>` mengikuti locale aktif.
- Service yang teksnya tampil ke pengguna ikut dilokalisasi: `ReportService` (label bulan/hari),
  `ReportExportService` (lembar ekspor + footer privasi), `SettingsService` (label/help/grup konfigurasi),
  `SiteService`, `BillingService`, `SubscriptionService`, `AdminService`, `SeoAuditService`,
  `SecurityAuditService`, `CollectorService`, `GrowthService`, `AlertRuleService`, `UptimeService`,
  `ExportService`, `InvoiceService`, `MailService`, `PaymentGatewayService`, `SsrfGuard`, `Security`,
  `Chart` (empty state).
- `I18n::switchUrl()` menyusun ulang path publik dari `route`/`section` internal sehingga tautan
  bahasa tetap bersih (`/app/reports?year=2026&month=12&lang=id`).
- Test suite mendapat 10 assertion i18n baru (default `en`, fallback teks Inggris, placeholder,
  katalog `id`, `htmlLang`, label bulan/hari, kembali ke `en`).

### Verifikasi
- `tests/run_tests.php`: **377 assertion, 377 lulus** (termasuk 10 assertion i18n).
- E2E Fase 7 **47/47**, admin **31/31**, smoke 20 rute **PASS**; `check_schema.php` BERSIH (28 tabel).
- Lint **102/102** berkas PHP; Tailwind dibangun ulang.
- HTTP nyata: `/`, `/login`, `/register`, `/demo`, `/share/<token>`, seluruh `/app/*`, seluruh `/admin/*`
  (termasuk user detail) di `?lang=en` dan `?lang=id` → 200, `html lang` sesuai, tanpa warning;
  ekspor `/app/reports/export?year=2026&month=12&format=svg` valid & berlabel `December 2026`/`Desember 2026`.

---

## Fase 12 — Perbaikan Responsif & Pengetatan Akses Admin `[x]`

### Permintaan yang dikerjakan
1. **Pemilih bahasa EN|ID di sidebar dihapus** (`layout.php`); pemilih bahasa tetap tersedia di topbar dashboard.
2. **Homepage**: topbar tidak lagi tumpang tindih di ponsel — badge *Privacy-First* disembunyikan (`hidden sm:inline-flex`),
   brand memakai `truncate`, dan navigasi kini muncul dari **drawer sidebar** (`#landingMenu` + backdrop +
   tombol hamburger, tutup via backdrop/Escape/tautan). CTA ringkas (`Start free`) tetap di topbar ponsel.
3. **`/app/reports`**: kartu & grid diberi `min-w-0` + `overflow-hidden`, kanvas `max-w-full`, kontainer
   grafik `w-full min-w-0`, toolbar memakai `w-full` di ponsel dan select boleh menyusut. Chart.js diberi
   setelan responsif (font/tick/label legenda mengecil di ≤640px). **Cetak hanya sekali**: satu pemicu
   `contentWindow.print()` dengan flag `printed`, menunggu `img.onload` lembar A4 (sebelumnya ada dua jalur
   `onload` + `setTimeout` yang memunculkan dialog dua kali).
4. **`/app/sites`**: kartu `min-w-0`, domain/site key/share link memakai `break-all`, dan `<pre>` snippet
   `whitespace-pre-wrap break-all` sehingga tidak lagi melebarkan halaman; `<pre>` tetap bisa di-scroll bila perlu.
5. **`/app/settings`**: blok **"Admin notes"** (yang menampilkan rute `/admin/settings`) dihapus. Pesan
   `PaymentGatewayService` yang menyebut `/admin/settings` juga diganti menjadi kalimat netral. Audit seluruh
   view tenant: **tidak ada** lagi teks/tautan `/admin` (dijaga unit test).
6. **Akses `/admin` diperketat**: rute hanya untuk sesi login dengan `is_admin = 1` & status `active`;
   tamu → `/login?next=/admin`, non-admin → **403 mandiri tanpa navigasi admin** (`admin/denied.php`, file
   `admin/forbidden.php` dihapus), header `X-Robots-Tag: noindex`, `Cache-Control: no-store`, `X-Frame-Options: DENY`,
   serta `<meta name="robots">` di layout admin & dashboard. Rute `/robots.txt` baru melarang `/app`, `/admin`,
   `/api/`, halaman auth, dan `/share/`.

### Perbaikan CSS/komponen tambahan
- `body { overflow-x: clip }`, `max-width: 100%` untuk `img/svg/canvas/pre/table`, `.from-card { min-width: 0 }`.
- Kelas `.from-btn-ghost` yang dipakai di beberapa view tapi belum pernah didefinisikan kini tersedia.
- Semua tabel data (dashboard & admin) dibungkus `overflow-x-auto` + `min-w-[26rem]` agar menggulir di dalam kartu.
- `charts.js`: label kosong mengikuti locale (`data-empty`), angka memakai locale halaman, `preserveAspectRatio`
  diganti `xMidYMid meet`, dan log demo memakai `break-words whitespace-pre-wrap` + jam sesuai locale.

### Verifikasi
- Suite **392 assertion, 392 lulus** (15 assertion baru untuk UI/keamanan rute), `check_schema.php` BERSIH.
- Lint **102/102** berkas PHP; Tailwind dibangun ulang (termasuk kelas baru `min-w-[26rem]`, `overflow-x-auto`, `from-btn-ghost`).
- HTTP: 34 kombinasi halaman dashboard/admin (EN & ID) → 200 + `html lang` sesuai, tanpa warning.
- Matriks akses `/admin`: tamu → 302 ke `/login?next=/admin`; `demo@from.app` (non-admin) → **403 tanpa navigasi admin**;
  `admin@from.app` → 200 dengan `x-robots-tag: noindex` + `cache-control: no-store`.
- Uji bypass (`/ADMIN`, `/index.php/admin`, `/app/../admin`, `/?route=admin`, `/admin%2Fusers`, `/app?section=admin`)
  tidak pernah menampilkan konten admin.
- E2E Fase 7 **47/47**, admin **31/31**, smoke **PASS**; ekspor SVG `/app/reports/export` tetap XML valid (EN & ID).

### Cache aset
- `src/Core/Asset.php` + `Asset::url()` menambahkan `?v=<mtime>` pada `app.css`, `app.js`, `charts.js`, dan
  `chart.umd.js` di semua layout (publik, auth, dashboard, admin). Setelah build Tailwind atau perubahan JS,
  peramban langsung memuat aset terbaru tanpa perlu hard-refresh.


---

## Fase 13 — Langganan bergerbang: aktivasi hanya lewat pembayaran/webhook

**Masalah.** Tombol paket di `/app/billing` memanggil `POST /api/billing.php {action: change_plan}` yang
langsung menjalankan `SubscriptionService::changePlan()`. Tidak ada cek pembayaran, trial, atau peran admin,
dan klien ikut mengirim `status` (`active|trial|expired`). Akibatnya tenant bisa bolak-balik Free → Starter →
Premium tanpa membayar, kuota bulanan ikut ter-reset setiap kali, dan tenant bahkan punya aksi
`verify_payment` untuk melunasi pembayarannya sendiri.

**Perubahan**

1. **Gerbang tunggal `SubscriptionService::requestPlanChange()`** (`mode` = `already_active|downgrade|trial|self_service|payment_required`):
   - Turun paket (rank lebih rendah) dan kembali ke Free → **langsung berlaku**, tanpa pembayaran (aturan
     downgrade/arsip domain tetap jalan dan tetap dicatat `subscription.plan_downgraded`).
   - Naik paket / perpanjangan paket berbayar → **hanya** lewat `payment_logs` yang diverifikasi admin
     (`AdminService::setPaymentStatus`, `payment.auto_activate_on_paid`) atau webhook gateway
     (`BillingService::processBillingWebhook`, idempoten per `reference_id`). Tanpa itu API membalas
     **402 `PAYMENT_REQUIRED`** berisi paket, harga, status trial, dan referensi invoice pending.
   - Paket yang sama dan periodenya masih berjalan → `already_active` (tidak menagih ulang).
   - Selama `status = trial`, berpindah ke paket berbayar lain **tetap butuh pembayaran** supaya trial tidak
     bisa dipakai mendapat paket aktif 30 hari gratis; batal ke Free tetap instan.
2. **Uji coba sekali pakai:** kolom baru `users.trial_used_at` (skema MySQL + SQLite + migrasi **VERSION 5**).
   Trial berdurasi `BILLING_TRIAL_DAYS` (default 14, maks 30) dan hanya bisa dimulai sekali per akun —
   percobaan kedua dibalas **403 `TRIAL_ALREADY_USED`**. Mendaftar langsung pada paket berbayar juga
   menghabiskan jatah trial, dan bila `billing.trial_enabled = 0` pendaftaran otomatis mulai dari Free.
3. **Saklar operator di `/admin/settings`** (grup baru **Billing & plans**):
   - `billing.self_service_upgrade` (default **0**) — untuk demo/instalasi internal yang memang ingin
     peralihan paket instan (mode `self_service`, audit `subscription.self_service_activated`).
   - `billing.trial_enabled` (default **1**) — mematikan uji coba gratis.
4. **API tenant dirapikan** (`public/api/billing.php`): `change_plan` sekarang menerima
   `plan_code` + `use_trial` saja (tidak ada `status` dari klien), meneruskan ke `requestPlanChange()`, dan
   memetakan hasilnya ke 402/403. Aksi `verify_payment` **dihapus** — verifikasi hanya di `/admin/payments`.
5. **UI `/app/billing`**: banner "Cara aktivasi paket" (turun paket instan, paket berbayar setelah pembayaran
   diverifikasi, plus status trial), kartu paket dengan CTA berbeda per kondisi (`Downgrade to Free`,
   `Start 14-day free trial`, `Request <plan> upgrade`, atau `Activate <plan> now` saat self-service aktif),
   badge **"Menunggu verifikasi"** berisi referensi invoice pending, tombol "Verify (Admin)" milik tenant
   diganti label "Waiting for admin verification", dan semua label baru melewati `t()` + katalog `lang/id.php`.
6. **Audit baru:** `subscription.upgrade_requires_payment`, `subscription.trial_started`,
   `subscription.self_service_activated`, `subscription.plan_downgraded`.

**Upgrade instalasi lama**
- `database/database.sql` hanya berisi `CREATE TABLE IF NOT EXISTS` (28 tabel) tanpa `ALTER`/`INSERT`, jadi
  import ulang ke database yang sudah berisi tabel **tidak** menambah kolom baru.
- Perubahan skema Fase 13 (`users.trial_used_at`) diterapkan **otomatis** oleh `Migrations::ensure()` pada
  request pertama (`VERSION 5`), atau manual lewat `database/upgrade_fase13.sql` di phpMyAdmin (error #1060 =
  kolom sudah ada). Verifikasi: `SHOW COLUMNS FROM users LIKE 'trial_used_at'` & `php scripts/check_schema.php`.
- Setting `billing.*` tidak butuh migrasi (default dari `SettingsService::SCHEMA`).

**Verifikasi**
- Suite **447 assertion, 447 lulus**; grup baru **`billing_gate`** (36 assertion) menguji: upgrade tanpa
  pembayaran tertahan, tidak ada baris `payment_logs` yang dibuat, referensi invoice pending terlihat,
  aktivasi setelah admin menandai lunas, downgrade instan + audit, trial sekali pakai (termasuk trial →
  paket berbayar lain), pendaftaran paket berbayar menghabiskan trial, saklar self-service/trial, API tidak
  lagi membaca `status` klien, dan view tanpa tombol verifikasi.
- HTTP E2E: register → `/app/billing` (banner + CTA) → `change_plan premium` **402** → `use_trial` **200
  trial** → trial kedua **403** → `change_plan free` **200 downgrade** → `verify_payment` **403**;
  `submit_manual_payment` → badge pending → admin `/admin/payments/{id}/paid` → paket aktif.
- `/admin/settings` menampilkan grup **Billing & plans** dengan kedua saklar; halaman billing EN & ID tanpa
  warning; `check_schema.php` BERSIH; lint 104/104 berkas.

---

## Fase 14 — Audit alur pengguna end-to-end (daftar → bayar → langganan)

**Cara audit.** Skrip baru `tools/journey-audit.py` menelusuri perjalanan tenant baru lewat HTTP
(`daftar → login → input domain → cek domain → test snippet → pasang snippet → cek report → modul lain →
pembayaran → subscription`). Satu kali jalan: **62 langkah**, semua PASS setelah perbaikan di bawah.

**Temuan & perbaikan**

1. **`public/t.js` rusak secara struktural (paling serius).** Blok Web Vitals ditempel setelah
   `onpopstate=()=>…V()` tanpa pemisah, menjadi `...V()(()=>{…vitals…})()`:
   - Web Vitals **tidak pernah dikirim** → panel RUM di laporan selalu kosong (0 `PerformanceObserver` terdaftar).
   - Menekan Back/Forward dengan path berbeda melempar `TypeError: V(...) is not a function` dan pageview hilang.
   - Normalisasi path `a[1]&&(a=a.slice(0,-1))` **memotong karakter terakhir setiap URL** (`/blog/post-1` → `/blog/post-`).
   Perbaikan: file ditulis ulang menjadi dua IIFE terpisah (core + RUM), path hanya memangkas slash di akhir,
   dan nilai metrik `NaN/null` tidak dikirim. Ukuran 2.982 byte (≈1,4 KB gzip) — klaim dokumentasi diperbarui
   dari `< 2 KB` menjadi `±2,9 KB`, dan label di `/app/sites` kini **mengukur berkas asli** (byte + gzip) agar
   tidak pernah salah lagi.
2. **`public/api/collect.php` fatal 500 pada tiga jalur galat.** `Security::` dipakai tanpa `use From\Core\Security;`
   sehingga `GET /api/collect.php`, body bukan JSON, dan payload > 16 KB menghasilkan
   `Fatal error: Class "Security" not found` + path server bocor ke klien. Perbaikan: import ditambahkan;
   kini 405 / 400 / 413 yang benar.
3. **Pesan galat domain menyesatkan.** `SiteService::createSite()` memeriksa batas paket **sebelum** duplikat,
   jadi tenant Free yang mengulang domainnya sendiri diberi pesan "Batas domain paket Free (1 domain) tercapai".
   Perbaikan: validasi domain + duplikat lebih dulu, pesan batas paket memakai `t()` dengan nama paket & kuota.
4. **Pesan validasi auth hardcoded Bahasa Indonesia** padahal English adalah default produk
   (`Nama harus antara 2 hingga 120 karakter.`, `Password minimal 8 karakter.`, dst). 22 pesan
   `AuthService` (daftar, login, rate limit, reset, verifikasi, 2FA) dikonversi ke `I18n::t()` + 21 entri `lang/id.php`.
5. **Base URL snippet tidak konsisten.** `/api/sites.php` memakai `Config::get('app.url')` sementara view memakai
   `SettingsService::appUrl()`, jadi snippet dari API berbeda bila operator mengisi `branding.app_url`.
   Perbaikan: keduanya memakai `SettingsService::appUrl()`.

**Catatan audit (bukan bug)**
- `/healthz` mengembalikan **503** pada instalasi baru sampai `cron` pernah jalan dan ada berkas backup —
  sesuai desain (7 cek: database, storage, schema, cron, mail, backup, disk). Setelah
  `cron/run.php --module=all` + `scripts/backup.php`, statusnya 200.
- Audit/uptime manual untuk domain uji ditolak **rapi** oleh SSRF guard (DNS sandbox mengarah ke IP privat):
  `400 AUDIT_REJECTED` / probe `status: down` dengan alasan jelas, bukan 500.
- Collector membalas **202 Accepted** (bukan 200) untuk event yang diterima; `t.js` mengirim pageview,
  heartbeat 25 detik, custom event, serta LCP/CLS/TTFB/INP.

**Verifikasi**
- `python3 tools/journey-audit.py` → **0 kegagalan** (62 langkah, termasuk pembayaran tenant → verifikasi admin → aktif,
  trial sekali pakai, downgrade + pemilihan domain, share link Starter, invoice PDF, ekspor SVG, robots, share publik).
- Suite **469 assertion, 469 lulus** (18 assertion baru: tracker/RUM, jalur galat collector, urutan validasi domain,
  pesan auth terlokalisasi, label ukuran snippet dinamis); `check_schema.php` BERSIH.
- `node --check public/t.js` lulus; probe Node dengan stub DOM membuktikan path `/blog/post-1` utuh,
  3 observer RUM terdaftar, vitals `ttfb/lcp/cls` terkirim, dan popstate tidak lagi melempar error.

---

## Fase 15 — Toolbar laporan & paket internal superadmin

### 1. Tombol *Download JPG* menabrak dropdown tahun di `/app/reports`

Penyebabnya bukan margin, melainkan lebar: `.from-input` memberi `width:100%` dan kedua `<select>`
memakai `flex-1 … sm:flex-none`. Di layar ≥640px `flex:none` membuang `flex-basis:0` sehingga
`width:100%` kembali berlaku — tiap select meminta 100% lebar form, form membengkak keluar kotak
toolbar, dan luapannya menimpa tombol *Download JPG*/*Print* yang sudah wrap ke baris berikutnya.

Perbaikan di `src/Views/dashboard/reports.php`:

- select bulan & tahun: `sm:w-auto sm:flex-none` (lebar intrinsik sejak 640px, `width:100%` hanya di mobile),
- semua kontrol toolbar memakai `h-9` sehingga satu baris rata dan tidak pernah bertumpuk walau label panjang,
- tombol `whitespace-nowrap shrink-0` (label "Download JPG (A4 portrait)" tidak lagi pecah dua baris),
- wrapper `items-center` (bukan `items-end`) agar tinggi seragam benar-benar sejajar.

### 2. Superadmin: tanpa billing bulanan, tanpa batas resource

Ditambahkan paket internal **`unlimited`** di `config/config.php` (`internal_plans => ['unlimited']`) dengan
nilai di atas Premium: 100.000 domain, 1.000.000.000 pageview/bulan, retensi 3.650 hari (data mentah 365 hari),
semua dimensi + custom events, ekspor CSV/`.xlsx`, API key, 100 seat tim, 1.000 share link, webhook alert,
audit SEO/keamanan & uptime, digest harian.

Resolusi paket terpusat di `SubscriptionService`:

- `planForUserRow()` / `planForUserId()` → superadmin (`users.is_admin = 1`) selalu `unlimited`,
- `isUnlimitedPlan()`, `isAdminUser()`, `publicPlans()` (menyembunyikan paket internal dari UI/API),
- `ensureUserBilling()` menyajikan langganan `active`, nominal **Rp 0**, tanpa kedaluwarsa, dan kuota paket unlimited
  **tanpa menulis ulang** baris `subscriptions` tenant — mencabut hak superadmin otomatis mengembalikan paket aslinya,
- `checkCollectorQuota()` & `recordUsage()` short-circuit: tidak ada grace period, pause ingestion, atau notifikasi kuota 80%/100%,
- `changePlan()`/`requestPlanChange()` menolak akun superadmin dan menolak pemilihan paket `unlimited` oleh tenant,
- cron `processExpiredSubscriptions()` tidak pernah menurunkan superadmin ke Free.

Guard billing lain: `public/api/billing.php` (403 untuk semua aksi tulis superadmin + `plans` hanya paket publik),
`BillingService::processBillingWebhook()` (menolak invoice untuk akun internal), `AdminService::setUserPlan()` /
`createPayment()` / `setPaymentStatus()` (konsol admin tidak bisa menagih superadmin), dan `AlertService`/`RollupService`
memakai paket efektif sehingga webhook alert serta retensi data mentah superadmin ikut unlimited.

UI: `/app/billing` untuk superadmin menampilkan panel **Unlimited** (tanpa matriks paket, tanpa form pembayaran,
tanpa kuota/grace), dan `/admin/users/{id}` menandai akun superadmin sebagai `unlimited` serta menyembunyikan
form ubah paket selama hak superadmin aktif.

### Verifikasi

- Suite: **502 assertion, 502 lulus** (33 assertion baru di grup `unlimited`: paket efektif, kuota, batas domain,
  nol pembayaran, penolakan changePlan/requestPlanChange/konsol admin, `publicPlans()`, gate laporan, kelas toolbar).
- `python3 tools/journey-audit.py` → **0 kegagalan**, kini **FASE 11** menambah 13 pemeriksaan HTTP: panel unlimited,
  tanpa form pembayaran, `GET /api/billing.php` (paket publik 3, kuota > Premium, Rp 0), blokir 403 untuk
  `change_plan`/`submit_manual_payment`, 3 domain tambahan untuk superadmin, dan struktur toolbar laporan.
- `cron/run.php --module=all` ok, `/healthz` 200, `check_schema.php` BERSIH.
