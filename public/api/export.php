<?php

declare(strict_types=1);

/**
 * From — Analytics Export Endpoint (CSV for Starter/Premium, .xlsx for Premium)
 * Endpoint: GET /api/export.php?site_id=...&format=csv|xlsx&from=YYYY-MM-DD&to=YYYY-MM-DD
 */

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use From\Core\Response;
use From\Services\AuthService;
use From\Services\ExportService;
use From\Services\SiteService;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'GET') {
    Response::error('METHOD_NOT_ALLOWED', 'Endpoint export hanya menerima GET.', 405);
}

try {
    $user = AuthService::currentUser();
    if ($user === null) {
        $apiAuth = AuthService::authenticateReadOnlyApiKey();
        if ($apiAuth !== null) {
            $user = $apiAuth['user'];
        }
    }
    if ($user === null) {
        Response::error('UNAUTHORIZED', 'Autentikasi diperlukan untuk mengunduh laporan.', 401);
    }

    $ownerId = (int) $user['tenant_owner_id'];
    $plan = $user['billing']['plan'];
    $siteId = (int) ($_GET['site_id'] ?? 0);
    $format = strtolower(trim((string) ($_GET['format'] ?? 'csv')));
    $from = (string) ($_GET['from'] ?? gmdate('Y-m-d', strtotime('-13 days')));
    $to = (string) ($_GET['to'] ?? gmdate('Y-m-d'));

    if (!in_array($format, ['csv', 'xlsx'], true)) {
        Response::error('INVALID_FORMAT', 'Format export harus csv atau xlsx.', 400);
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
        Response::error('INVALID_DATE_RANGE', 'Format tanggal harus YYYY-MM-DD.', 400);
    }
    if ($format === 'csv' && empty($plan['export_csv'])) {
        Response::error('FEATURE_NOT_AVAILABLE', 'Export CSV tersedia pada paket Starter dan Premium. Silakan upgrade paket Anda.', 403);
    }
    if ($format === 'xlsx' && empty($plan['export_xlsx'])) {
        Response::error('FEATURE_NOT_AVAILABLE', 'Export Excel (.xlsx) hanya tersedia pada paket Premium. Silakan upgrade paket Anda.', 403);
    }

    $site = SiteService::getOwnedSite($ownerId, $siteId);
    if ($site === null) {
        Response::error('SITE_NOT_FOUND', 'Domain tidak ditemukan pada akun Anda.', 404);
    }

    if ($format === 'csv') {
        $content = ExportService::buildCsv($site, $plan, $from, $to);
        $filename = ExportService::buildFilename((string) $site['domain'], $from, $to, 'csv');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');
        echo $content;
        exit;
    }

    $bytes = ExportService::buildXlsxBytes($site, $plan, $from, $to);
    $filename = ExportService::buildFilename((string) $site['domain'], $from, $to, 'xlsx');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . (string) strlen($bytes));
    header('X-Content-Type-Options: nosniff');
    echo $bytes;
    exit;
} catch (\DomainException $e) {
    Response::error('PLAN_FEATURE_LOCKED', $e->getMessage(), 403);
} catch (\InvalidArgumentException $e) {
    Response::error('VALIDATION_ERROR', $e->getMessage(), 400);
} catch (\Throwable $e) {
    \From\Core\Logger::error('export', 'Error in /api/export.php', ['error' => $e->getMessage()]);
    Response::error('SERVER_ERROR', 'Gagal menghasilkan berkas export.', 500);
}
