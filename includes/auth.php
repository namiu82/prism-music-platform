<?php
declare(strict_types=1);

function current_user(bool $refresh = false): ?array
{
    static $cached = null;
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    if ($cached !== null && !$refresh) {
        return $cached;
    }

    $stmt = db()->prepare(
        'SELECT nd.*, vt.ten_vai_tro
         FROM nguoi_dung nd
         JOIN vai_tro vt ON vt.ma_vai_tro = nd.ma_vai_tro
         WHERE nd.ma_nguoi_dung = ?
         LIMIT 1'
    );
    $stmt->execute([(int)$_SESSION['user_id']]);
    $user = $stmt->fetch();

    if (!$user || $user['trang_thai'] !== 'hoat_dong') {
        unset($_SESSION['user_id']);
        $cached = null;
        return null;
    }

    $cached = $user;
    return $cached;
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

function login_user(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$user['ma_nguoi_dung'];
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    session_destroy();
}

function redirect_by_role(string $role): never
{
    match ($role) {
        'quan_tri_vien' => redirect('admin/index.php'),
        'nha_cung_cap' => redirect('provider/index.php'),
        default => redirect('customer/index.php'),
    };
}

function require_login(): array
{
    $user = current_user();
    if (!$user) {
        flash_set('warning', 'Vui lòng đăng nhập để tiếp tục.');
        redirect('auth/login.php');
    }
    return $user;
}

function require_role(string|array $roles): array
{
    $user = require_login();
    $allowed = is_array($roles) ? $roles : [$roles];
    if (!in_array($user['ten_vai_tro'], $allowed, true)) {
        flash_set('error', 'Bạn không có quyền truy cập khu vực này.');
        redirect_by_role($user['ten_vai_tro']);
    }
    return $user;
}
