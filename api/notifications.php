<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';

header('Content-Type: application/json; charset=utf-8');

$user = current_user();
if (!$user) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Chưa đăng nhập.']);
    exit;
}

$userId = (int)$user['ma_nguoi_dung'];
$action = (string)($_POST['action'] ?? $_GET['action'] ?? '');

$countTotal = static function (int $uid): int {
    $st = db()->prepare('SELECT COUNT(*) FROM thong_bao WHERE ma_nguoi_dung = ?');
    $st->execute([$uid]);
    return (int)$st->fetchColumn();
};

if ($action === 'mark_read') {
    $id = (int)($_POST['ma_thong_bao'] ?? 0);
    if ($id > 0) {
        db()->prepare('UPDATE thong_bao SET da_doc = 1 WHERE ma_thong_bao = ? AND ma_nguoi_dung = ?')
            ->execute([$id, $userId]);
    }
    echo json_encode([
        'ok' => true,
        'unread' => get_unread_notification_count($userId),
        'total' => $countTotal($userId),
    ]);
    exit;
}

if ($action === 'mark_all_read') {
    db()->prepare('UPDATE thong_bao SET da_doc = 1 WHERE ma_nguoi_dung = ?')
        ->execute([$userId]);
    echo json_encode([
        'ok' => true,
        'unread' => 0,
        'total' => $countTotal($userId),
    ]);
    exit;
}

if ($action === 'delete_one') {
    $id = (int)($_POST['ma_thong_bao'] ?? 0);
    if ($id > 0) {
        db()->prepare('DELETE FROM thong_bao WHERE ma_thong_bao = ? AND ma_nguoi_dung = ?')
            ->execute([$id, $userId]);
    }
    echo json_encode([
        'ok' => true,
        'unread' => get_unread_notification_count($userId),
        'total' => $countTotal($userId),
    ]);
    exit;
}

if ($action === 'delete_all') {
    db()->prepare('DELETE FROM thong_bao WHERE ma_nguoi_dung = ?')
        ->execute([$userId]);
    echo json_encode([
        'ok' => true,
        'unread' => 0,
        'total' => 0,
    ]);
    exit;
}

echo json_encode([
    'ok' => true,
    'unread' => get_unread_notification_count($userId),
    'total' => $countTotal($userId),
]);
