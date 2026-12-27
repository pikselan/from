-- ============================================================================
-- From — Upgrade manual untuk instalasi LAMA (Fase 13 / Migrations VERSION 5)
-- ----------------------------------------------------------------------------
-- Menambahkan kolom `users.trial_used_at` yang dipakai
-- SubscriptionService::requestPlanChange() untuk mengunci uji coba gratis
-- menjadi SEKALI per akun.
--
-- NORMALNYA TIDAK PERLU dijalankan: aplikasi menerapkan migrasi bertahap
-- otomatis pada request pertama setelah kode baru di-deploy
-- (src/Core/Migrations.php, penanda versi di storage/cache/schema-version.txt).
-- Berkas ini hanya untuk kondisi:
--   * user database tidak punya hak ALTER, atau
--   * migrasi otomatis tidak bisa jalan (storage/cache read-only), atau
--   * operator ingin menerapkan perubahan manual lewat phpMyAdmin.
--
-- Cara pakai di phpMyAdmin: pilih database aplikasi (mis. from_analytics) ->
-- tab "SQL" -> tempel isi perintah di bawah -> Go.
--
-- Catatan portabilitas: MySQL 8 belum mendukung "ADD COLUMN IF NOT EXISTS".
-- Bila kolom sudah ada, perintah ini gagal dengan error #1060
-- "Duplicate column name 'trial_used_at'" — artinya tidak ada yang perlu
-- dikerjakan, tidak ada data yang rusak.
-- ============================================================================

ALTER TABLE `users`
    ADD COLUMN `trial_used_at` DATETIME NULL
    COMMENT 'Set when the account started its one-time paid-plan trial'
    AFTER `session_epoch`;

-- Verifikasi (harus mengembalikan 1 baris):
-- SHOW COLUMNS FROM `users` LIKE 'trial_used_at';

-- OPSIONAL — jangan dijalankan bila tidak diminta.
-- Tanpa backfill, tenant lama yang sudah berbayar tetap punya jatah 1x trial.
-- Jalankan hanya bila ingin menganggap semua akun yang pernah memakai paket
-- berbayar sebagai "sudah memakai trial":
--
-- UPDATE `users`
--    SET `trial_used_at` = COALESCE(`trial_used_at`, `created_at`)
--  WHERE `plan_code` <> 'free';
