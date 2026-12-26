<?php
/** From — GET /api/export.php?format=csv|xlsx&dim=path&range=30d */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/Bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Database.php';
require_once dirname(__DIR__, 2) . '/src/Security.php';
require_once dirname(__DIR__, 2) . '/src/Session.php';
require_once dirname(__DIR__, 2) . '/src/Plans.php';
require_once dirname(__DIR__, 2) . '/src/Auth.php';
require_once dirname(__DIR__, 2) . '/src/Sites.php';
require_once dirname(__DIR__, 2) . '/src/Analytics.php';
require_once dirname(__DIR__, 2) . '/src/Export.php';
require_once dirname(__DIR__, 2) . '/src/ApiAuth.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    api_error(405, 'Method tidak diizinkan.');
}
$user = \From\ApiAuth::user();
$plan = (string) $user['plan_code'];
$format = strtolower((string) ($_GET['format'] ?? 'csv'));
if ($format === 'xlsx') {
    if (!\From\Plans::allows($plan, 'export_xlsx')) {
        api_error(403, 'Export .xlsx hanya tersedia pada paket Premium.');
    }
} elseif ($format !== 'csv') {
    api_error(400, 'Format export tidak dikenal.');
} elseif (!\From\Plans::allows($plan, 'export_csv')) {
    api_error(403, 'Export CSV tersedia mulai paket Starter.');
}

$data = \From\Analytics::fullData($user, $_GET);
$mode = (string) ($_GET['mode'] ?? 'dimension');
if ($mode === 'daily') {
    $headers = ['Tanggal', 'Pageviews', 'Unique Visitors', 'Sessions'];
    $rows = [];
    foreach ($data['series'] as $r) {
        $rows[] = [$r['stat_date'], (int) $r['pageviews'], (int) $r['unique_visitors'], (int) $r['sessions']];
    }
    $name = 'from-daily-' . $data['from'] . '-' . $data['to'];
} else {
    $headers = ['Dimensi', 'Nilai', 'Hits', 'Unique Visitors'];
    $rows = [];
    foreach ($data['dimension'] as $r) {
        $rows[] = [$data['dim'], $r['dim_value'], (int) $r['hits'], (int) $r['unique_visitors']];
    }
    $name = 'from-' . $data['dim'] . '-' . $data['from'] . '-' . $data['to'];
}
// Read-only API key hanya boleh mengakses data, bukan export bila tidak diizinkan paket
if ($format === 'xlsx') {
    \From\Export::xlsx($name, $headers, $rows);
} else {
    \From\Export::csv($name, $headers, $rows);
}
