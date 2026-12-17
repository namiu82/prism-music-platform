<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Asia/Ho_Chi_Minh');

define('PRISM_ROOT', dirname(__DIR__));
define('PRISM_BASE_URL', '/prism');

require_once PRISM_ROOT . '/config/database.php';
require_once PRISM_ROOT . '/includes/helpers.php';
require_once PRISM_ROOT . '/includes/pagination.php';
require_once PRISM_ROOT . '/includes/auth.php';
require_once PRISM_ROOT . '/includes/subscription_service.php';
require_once PRISM_ROOT . '/includes/backup_service.php';
