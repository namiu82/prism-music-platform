<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/customer_music_helpers.php';

/**
 * Protected Offline Audio Download Endpoint for Customers.
 * Enforces logged-in customer role + effective paid/family entitlement (tai_ngoai_tuyen = 1).
 * Never exposes direct static file URLs to Free-tier accounts.
 */

$accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
$xhr = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
$wantsJson = $xhr
    || str_contains($accept, 'application/json')
    || (isset($_GET['format']) && $_GET['format'] === 'json')
    || !str_contains($accept, 'text/html');

$respondError = static function (int $status, string $message, bool $requiresUpgrade = false, string $redirectPath = 'customer/index.php') use ($wantsJson): never {
    if ($wantsJson) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        $payload = ['ok' => false, 'error' => $message];
        if ($requiresUpgrade) {
            $payload['requires_upgrade'] = true;
            $payload['plans_url'] = url('customer/plans.php');
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }

    flash_set($requiresUpgrade ? 'warning' : 'error', $message);
    redirect($redirectPath);
};

// 1. Must be authenticated as Customer
$user = current_user();
if (!$user) {
    $respondError(401, 'Vui lòng đăng nhập tài khoản khách hàng để tải nhạc.', false, 'auth/login.php');
}
if (($user['ten_vai_tro'] ?? '') !== 'khach_hang') {
    $respondError(403, 'Chỉ tài khoản khách hàng mới có thể sử dụng tính năng tải nhạc ngoại tuyến.', false, 'index.php');
}

$userId = (int)$user['ma_nguoi_dung'];

// 2. Verify real effective entitlement in MySQL (own active plan OR active Family group member da_tham_gia)
$ent = get_effective_entitlement($userId);
$today = date('Y-m-d');
$notExpired = empty($ent['ngay_ket_thuc']) || (string)$ent['ngay_ket_thuc'] >= $today;
$canDownloadOffline = !empty($ent['tai_ngoai_tuyen']) && $notExpired;

if (!$canDownloadOffline) {
    $respondError(
        403,
        'Tính năng Tải nhạc ngoại tuyến chỉ dành cho gói Cao Cấp, Gia đình và Sinh viên.',
        true,
        'customer/plans.php'
    );
}

// 3. Validate song ID, approved status & active in-term copyright contract
$songId = (int)($_GET['id'] ?? $_GET['ma_bai_hat'] ?? 0);
if ($songId <= 0) {
    $respondError(400, 'Thiếu mã bài hát hợp lệ.', false, 'customer/index.php');
}

$songPub = prism_sql_song_public('bh', 'ns');
$stmt = db()->prepare(
    "SELECT bh.ma_bai_hat, bh.ten_bai_hat, bh.url_mp3_320, bh.url_mp3_128, ns.ten_nghe_si
     FROM bai_hat bh
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     WHERE bh.ma_bai_hat = ? AND {$songPub}
     LIMIT 1"
);
$stmt->execute([$songId]);
$song = $stmt->fetch();
if (!$song) {
    $respondError(404, 'Bài hát không tồn tại, chưa được phát hành hoặc đã tạm ngừng bản quyền.', false, 'customer/index.php');
}

// 4. Resolve real audio file securely inside PRISM_ROOT (prefer 320kbps, fallback 128kbps)
$relPath = trim((string)($song['url_mp3_320'] ?: $song['url_mp3_128']));
if ($relPath === '') {
    $respondError(404, 'Không tìm thấy tệp âm thanh cho bài hát này.', false, 'customer/index.php');
}

if (str_ends_with(strtolower($relPath), '.wav')) {
    $mp3Alt = substr($relPath, 0, -4) . '.mp3';
    if (is_file(PRISM_ROOT . '/' . ltrim($mp3Alt, '/'))) {
        $relPath = $mp3Alt;
    }
}

$rootReal = realpath(PRISM_ROOT);
$absPath = realpath(PRISM_ROOT . '/' . ltrim($relPath, '/'));
if ($absPath === false || $rootReal === false || !str_starts_with($absPath, $rootReal) || !is_file($absPath)) {
    $respondError(404, 'Tệp âm thanh không tồn tại trên máy chủ.', false, 'customer/index.php');
}

// 5. Stream file with clean attachment filename
$ext = strtolower(pathinfo($absPath, PATHINFO_EXTENSION)) ?: 'wav';
$rawTitle = trim((string)$song['ten_bai_hat']) . ' - ' . trim((string)$song['ten_nghe_si']);
$cleanUtf8 = preg_replace('/[^\p{L}\p{N}\s\-_]/u', '', $rawTitle);
$cleanUtf8 = trim((string)preg_replace('/\s+/u', ' ', (string)$cleanUtf8)) ?: ('PRISM_Track_' . $songId);
$asciiFallback = preg_replace('/[^A-Za-z0-9\-_ ]/', '', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $cleanUtf8) ?: '') ?: ('PRISM_Track_' . $songId);
$asciiFallback = str_replace(' ', '_', trim($asciiFallback));

$mime = match ($ext) {
    'mp3' => 'audio/mpeg',
    'ogg' => 'audio/ogg',
    'm4a' => 'audio/mp4',
    default => 'audio/wav',
};

if (ob_get_level() > 0) {
    ob_end_clean();
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string)filesize($absPath));
header('Content-Disposition: attachment; filename="' . $asciiFallback . '.' . $ext . '"; filename*=UTF-8\'\'' . rawurlencode($cleanUtf8 . '.' . $ext));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');

readfile($absPath);
exit;
