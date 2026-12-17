<?php
declare(strict_types=1);
require_once __DIR__ . '/config/app.php';

$user = current_user();
if ($user) {
    redirect_by_role($user['ten_vai_tro']);
}
redirect('auth/login.php');
