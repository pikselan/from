<?php
/** From — GET /api/sites.php (daftar domain & snippet untuk read-only API key) */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/Bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Database.php';
require_once dirname(__DIR__, 2) . '/src/Security.php';
require_once dirname(__DIR__, 2) . '/src/Session.php';
require_once dirname(__DIR__, 2) . '/src/Plans.php';
require_once dirname(__DIR__, 2) . '/src/Auth.php';
require_once dirname(__DIR__, 2) . '/src/Sites.php';
require_once dirname(__DIR__, 2) . '/src/ApiAuth.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') api_error(405, 'Method tidak diizinkan.');
$user = \From\ApiAuth::user();
$out = [];
foreach (\From\Sites::allForUser((int) $user['id']) as $s) {
    $out[] = [
        'id' => (int) $s['id'], 'domain' => $s['domain'], 'site_key' => $s['site_key'],
        'timezone' => $s['timezone'], 'is_active' => (bool) $s['is_active'],
        'snippet' => \From\Sites::snippet($s),
    ];
}
api_ok(['plan' => (string) $user['plan_code'], 'sites' => $out]);
