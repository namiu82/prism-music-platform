<?php
/**
 * Mẫu cấu hình gửi Email SMTP (Gmail App Password).
 * Sao chép file này thành `config/mail.php` và điền thông tin thật của bạn.
 *
 * Hướng dẫn lấy Gmail App Password:
 * 1. Bật Xác minh 2 bước (2-Step Verification) cho tài khoản Google.
 * 2. Truy cập Google Account -> Security -> App passwords để tạo mật khẩu ứng dụng 16 ký tự.
 */
return [
    'host'       => 'smtp.gmail.com',
    'port'       => 465,
    'encryption' => 'ssl',
    'username'   => 'YOUR_GMAIL_ADDRESS@gmail.com',
    'password'   => 'YOUR_GMAIL_APP_PASSWORD',
    'from_email' => 'YOUR_GMAIL_ADDRESS@gmail.com',
    'from_name'  => 'PRISM Music',
];
