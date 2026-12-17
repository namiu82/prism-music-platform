<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';

logout_user();
session_start();
session_regenerate_id(true);
$_SESSION['prism_clear_player_storage'] = true;
flash_set('info', 'Bạn đã đăng xuất khỏi hệ thống PRISM.');
redirect('auth/login.php?logged_out=1');
