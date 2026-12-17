<?php
declare(strict_types=1);

/**
 * Mẫu cấu hình kết nối cơ sở dữ liệu PDO cho PRISM (MySQL XAMPP).
 * Sao chép file này thành `config/database.php` và cập nhật thông tin kết nối của bạn.
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = '127.0.0.1';
    $port = 3306;
    $dbname = 'prism_subscription_db';
    $username = 'YOUR_DB_USERNAME'; // Mặc định XAMPP: 'root'
    $password = 'YOUR_DB_PASSWORD'; // Mặc định XAMPP: '' (chuỗi rỗng)

    $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    try {
        $pdo = new PDO($dsn, $username, $password, $options);
    } catch (PDOException $e) {
        http_response_code(500);
        echo '<div style="font-family:Segoe UI,Arial,sans-serif;max-width:640px;margin:40px auto;padding:24px;border:1px solid #26302B;background:#141917;color:#fff;border-radius:8px;">';
        echo '<h2 style="color:#B8FF00;margin-top:0;">Không thể kết nối cơ sở dữ liệu PRISM</h2>';
        echo '<p>Hãy chắc chắn dịch vụ <strong>MySQL</strong> trong XAMPP đã được khởi động và bạn đã nạp tệp <code>database/prism_db.sql</code> vào database <code>prism_subscription_db</code>.</p>';
        echo '<p style="color:#9AA5A0;font-size:13px;">Chi tiết kỹ thuật: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>';
        echo '</div>';
        exit;
    }

    return $pdo;
}
