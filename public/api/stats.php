<?php
/** From — GET /api/stats.php (ringkasan, real-time, dimensi, time series) */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/Bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Database.php';
require_once dirname(__DIR__, 2) . '/src/Security.php';
require_once dirname(__DIR__, 2) . '/src/Session.php';
require_once dirname(__DIR__, 2) . '/src/Plans.php';
require_once dirname(__DIR__, 2) . '/src/Auth.php';
require_once dirname(__DIR__, 2) . '/src/Sites.php';
require_once dirname(__DIR__, 2) . '/src/Usage.php';
require_once dirname(__DIR__, 2) . '/src/Analytics.php';
require_once dirname(__DIR__, 2) . '/src/ApiAuth.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    api_error(405, 'Method tidak diizinkan.');
}
$user = \From\ApiAuth::user();
$data = \From\Analytics::fullData($user, $_GET);
api_ok($data);
