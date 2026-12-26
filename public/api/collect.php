<?php
/** From — Collector API (POST /api/collect.php) */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/Bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Database.php';
require_once dirname(__DIR__, 2) . '/src/Security.php';
require_once dirname(__DIR__, 2) . '/src/Plans.php';
require_once dirname(__DIR__, 2) . '/src/AuditLog.php';
require_once dirname(__DIR__, 2) . '/src/Mailer.php';
require_once dirname(__DIR__, 2) . '/src/Sites.php';
require_once dirname(__DIR__, 2) . '/src/Usage.php';
require_once dirname(__DIR__, 2) . '/src/UserAgent.php';
require_once dirname(__DIR__, 2) . '/src/Geo.php';
require_once dirname(__DIR__, 2) . '/src/Collector.php';

\From\Collector::handle();
