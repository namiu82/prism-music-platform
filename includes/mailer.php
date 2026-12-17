<?php
declare(strict_types=1);

/**
 * Bộ gửi Email SMTP thuần PHP (không cần Composer / thư viện ngoài).
 * Hỗ trợ đầy đủ SSL (cổng 465) và STARTTLS (cổng 587), AUTH LOGIN, UTF-8 Base64 cho tiếng Việt.
 */

function prism_mail_config(): array
{
    $cfgPath = PRISM_ROOT . '/config/mail.php';
    if (!is_file($cfgPath)) {
        return [];
    }
    $cfg = require $cfgPath;
    return is_array($cfg) ? $cfg : [];
}

function prism_mail_is_configured(): bool
{
    $cfg = prism_mail_config();
    $user = trim((string)($cfg['username'] ?? ''));
    $pass = trim((string)($cfg['password'] ?? ''));
    return $user !== '' && $pass !== '';
}

function prism_smtp_read_response($fp): array
{
    $lines = [];
    $code = 0;
    while (!feof($fp)) {
        $line = fgets($fp, 1024);
        if ($line === false) {
            break;
        }
        $lines[] = rtrim($line, "\r\n");
        if (strlen($line) >= 3 && ctype_digit(substr($line, 0, 3))) {
            $code = (int)substr($line, 0, 3);
        }
        if (strlen($line) < 4 || $line[3] === ' ') {
            break;
        }
    }
    return ['code' => $code, 'message' => implode(' | ', $lines)];
}

function prism_smtp_command($fp, string $command, array $expectedCodes): array
{
    if (fwrite($fp, $command . "\r\n") === false) {
        return ['ok' => false, 'code' => 0, 'message' => 'Không thể gửi lệnh tới máy chủ SMTP.'];
    }
    $resp = prism_smtp_read_response($fp);
    if (!in_array($resp['code'], $expectedCodes, true)) {
        return ['ok' => false, 'code' => $resp['code'], 'message' => $resp['message'] ?: 'Phản hồi SMTP không hợp lệ.'];
    }
    return ['ok' => true, 'code' => $resp['code'], 'message' => $resp['message']];
}

function prism_mime_header_utf8(string $text): string
{
    return '=?UTF-8?B?' . base64_encode($text) . '?=';
}

/**
 * Gửi email thật qua kết nối SMTP trực tiếp (stream_socket_client).
 */
function prism_send_smtp_mail(string $toEmail, string $toName, string $subject, string $htmlBody, string $plainBody = ''): array
{
    if (!prism_mail_is_configured()) {
        return [
            'ok' => false,
            'not_configured' => true,
            'error' => 'Hệ thống chưa cấu hình máy chủ gửi email (SMTP). Vui lòng cấu hình trong config/mail.php để sử dụng chức năng khôi phục mật khẩu.',
        ];
    }

    $cfg = prism_mail_config();
    $host = trim((string)($cfg['host'] ?? 'smtp.gmail.com'));
    $port = (int)($cfg['port'] ?? 465);
    $encryption = strtolower(trim((string)($cfg['encryption'] ?? 'ssl')));
    $username = trim((string)($cfg['username'] ?? ''));
    // Strip spaces from Google 16-char App Password if pasted in groups
    $password = preg_replace('/\s+/', '', trim((string)($cfg['password'] ?? ''))) ?? '';
    $fromEmail = trim((string)($cfg['from_email'] ?? '')) ?: $username;
    $fromName = trim((string)($cfg['from_name'] ?? 'PRISM Music')) ?: 'PRISM Music';
    $timeout = max(5, (int)($cfg['timeout'] ?? 15));

    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Địa chỉ email người nhận không hợp lệ.'];
    }
    if (($encryption === 'ssl' || $encryption === 'tls') && !extension_loaded('openssl')) {
        return ['ok' => false, 'error' => 'PHP chưa bật phần mở rộng OpenSSL để kết nối SMTP SSL/TLS.'];
    }

    $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $ctx = stream_context_create([
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
        ],
    ]);

    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        return [
            'ok' => false,
            'error' => 'Không thể kết nối tới máy chủ SMTP (' . $host . ':' . $port . '): ' . ($errstr ?: 'Lỗi mạng #' . $errno),
        ];
    }

    stream_set_timeout($fp, $timeout);

    try {
        $greet = prism_smtp_read_response($fp);
        if ($greet['code'] !== 220) {
            return ['ok' => false, 'error' => 'Máy chủ SMTP không sẵn sàng (mã ' . $greet['code'] . ').'];
        }

        $ehloHost = preg_replace('/[^a-zA-Z0-9.\-]/', '', (string)($_SERVER['SERVER_NAME'] ?? 'localhost')) ?: 'localhost';
        $ehlo = prism_smtp_command($fp, 'EHLO ' . $ehloHost, [250]);
        if (!$ehlo['ok']) {
            return ['ok' => false, 'error' => 'Lỗi bắt tay EHLO với máy chủ SMTP.'];
        }

        if ($encryption === 'tls') {
            $startTls = prism_smtp_command($fp, 'STARTTLS', [220]);
            if (!$startTls['ok']) {
                return ['ok' => false, 'error' => 'Máy chủ SMTP không hỗ trợ STARTTLS.'];
            }
            $cryptoMethod = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
                $cryptoMethod |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
            }
            if (!@stream_socket_enable_crypto($fp, true, $cryptoMethod)) {
                return ['ok' => false, 'error' => 'Không thể thiết lập phiên mã hóa TLS với máy chủ SMTP.'];
            }
            $ehlo2 = prism_smtp_command($fp, 'EHLO ' . $ehloHost, [250]);
            if (!$ehlo2['ok']) {
                return ['ok' => false, 'error' => 'Lỗi EHLO sau khi bật STARTTLS.'];
            }
        }

        // AUTH LOGIN
        $auth = prism_smtp_command($fp, 'AUTH LOGIN', [334]);
        if (!$auth['ok']) {
            return ['ok' => false, 'error' => 'Máy chủ SMTP từ chối phương thức AUTH LOGIN.'];
        }
        $authUser = prism_smtp_command($fp, base64_encode($username), [334]);
        if (!$authUser['ok']) {
            return ['ok' => false, 'error' => 'Tên tài khoản SMTP không được chấp nhận.'];
        }
        $authPass = prism_smtp_command($fp, base64_encode($password), [235]);
        if (!$authPass['ok']) {
            return ['ok' => false, 'error' => 'Xác thực SMTP thất bại. Vui lòng kiểm tra lại Gmail và Mật khẩu ứng dụng 16 ký tự trong config/mail.php.'];
        }

        $mailFrom = prism_smtp_command($fp, 'MAIL FROM:<' . $fromEmail . '>', [250]);
        if (!$mailFrom['ok']) {
            return ['ok' => false, 'error' => 'Máy chủ SMTP từ chối địa chỉ người gửi.'];
        }

        $rcptTo = prism_smtp_command($fp, 'RCPT TO:<' . $toEmail . '>', [250, 251]);
        if (!$rcptTo['ok']) {
            return ['ok' => false, 'error' => 'Máy chủ SMTP từ chối địa chỉ email người nhận.'];
        }

        $dataCmd = prism_smtp_command($fp, 'DATA', [354]);
        if (!$dataCmd['ok']) {
            return ['ok' => false, 'error' => 'Máy chủ SMTP không sẵn sàng nhận nội dung email.'];
        }

        $boundary = 'PRISM_ALT_' . bin2hex(random_bytes(12));
        $msgIdDomain = str_contains($fromEmail, '@') ? substr($fromEmail, strpos($fromEmail, '@') + 1) : 'prismmusic.vn';
        $messageId = '<' . date('YmdHis') . '.' . bin2hex(random_bytes(6)) . '@' . $msgIdDomain . '>';
        $toHeader = $toName !== '' ? (prism_mime_header_utf8($toName) . ' <' . $toEmail . '>') : ('<' . $toEmail . '>');
        $plain = $plainBody !== '' ? $plainBody : trim(strip_tags($htmlBody));

        $headers = [
            'Date: ' . date('r'),
            'Message-ID: ' . $messageId,
            'From: ' . prism_mime_header_utf8($fromName) . ' <' . $fromEmail . '>',
            'To: ' . $toHeader,
            'Subject: ' . prism_mime_header_utf8($subject),
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];

        $bodyParts = [
            '--' . $boundary,
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            rtrim(chunk_split(base64_encode($plain), 76, "\r\n")),
            '--' . $boundary,
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            rtrim(chunk_split(base64_encode($htmlBody), 76, "\r\n")),
            '--' . $boundary . '--',
        ];

        $rawMessage = implode("\r\n", $headers) . "\r\n\r\n" . implode("\r\n", $bodyParts);
        // RFC 5321 dot-stuffing
        $rawMessage = preg_replace('/^\./m', '..', $rawMessage);

        $sendData = prism_smtp_command($fp, $rawMessage . "\r\n.", [250]);
        if (!$sendData['ok']) {
            return ['ok' => false, 'error' => 'Không thể hoàn tất gửi email qua máy chủ SMTP.'];
        }

        @fwrite($fp, "QUIT\r\n");
        return ['ok' => true];
    } finally {
        @fclose($fp);
    }
}

/**
 * Gửi email chứa mã OTP 6 chữ số đặt lại mật khẩu (hiệu lực 10 phút).
 */
function prism_send_password_reset_otp(string $toEmail, string $otpCode): array
{
    $siteName = get_config('ten_website', 'PRISM Music');
    $safeOtp = htmlspecialchars($otpCode, ENT_QUOTES, 'UTF-8');
    $safeSite = htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');
    $year = date('Y');

    $subject = '[' . $siteName . '] Mã xác nhận đặt lại mật khẩu';

    $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="vi">
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background-color:#0B0E11;font-family:'Segoe UI',Roboto,Arial,sans-serif;color:#F4F6F8;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#0B0E11;padding:32px 16px;">
    <tr>
      <td align="center">
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:520px;background-color:#13161D;border:1px solid #262C38;border-radius:14px;overflow:hidden;">
          <tr>
            <td style="padding:26px 30px 18px;border-bottom:1px solid #222733;">
              <div style="font-size:20px;font-weight:800;letter-spacing:0.08em;color:#B8FF00;">PRISM <span style="color:#F4F6F8;font-weight:500;letter-spacing:0.02em;">Music</span></div>
              <div style="font-size:12.5px;color:#8A929E;margin-top:4px;">Yêu cầu khôi phục mật khẩu tài khoản</div>
            </td>
          </tr>
          <tr>
            <td style="padding:26px 30px;">
              <p style="margin:0 0 14px;font-size:14.5px;line-height:1.6;color:#E2E8F0;">Xin chào,</p>
              <p style="margin:0 0 20px;font-size:14.5px;line-height:1.6;color:#C3CBD6;">
                Chúng tôi nhận được yêu cầu đặt lại mật khẩu cho tài khoản {$safeSite} của bạn. Vui lòng sử dụng mã xác nhận 6 chữ số dưới đây để tiếp tục:
              </p>
              <div style="background-color:#0B0E11;border:1px solid #303846;border-radius:10px;padding:20px 16px;text-align:center;margin:0 0 20px;">
                <div style="font-size:11.5px;text-transform:uppercase;letter-spacing:0.12em;color:#8A929E;margin-bottom:8px;">Mã xác nhận OTP</div>
                <div style="font-family:'Courier New',Consolas,monospace;font-size:34px;font-weight:800;letter-spacing:10px;color:#B8FF00;padding-left:10px;">{$safeOtp}</div>
              </div>
              <p style="margin:0 0 12px;font-size:13.5px;line-height:1.6;color:#C3CBD6;">
                Mã xác nhận có hiệu lực trong vòng <strong style="color:#F4F6F8;">10 phút</strong> và tối đa <strong style="color:#F4F6F8;">5 lần nhập</strong>. Không chia sẻ mã này cho bất kỳ ai.
              </p>
              <p style="margin:0;font-size:13px;line-height:1.6;color:#8A929E;padding-top:12px;border-top:1px solid #222733;">
                Nếu bạn không yêu cầu đặt lại mật khẩu, hãy bỏ qua email này. Tài khoản của bạn vẫn an toàn.
              </p>
            </td>
          </tr>
          <tr>
            <td style="padding:16px 30px;background-color:#0E1116;border-top:1px solid #222733;font-size:12px;color:#6E7785;text-align:center;">
              © {$year} {$safeSite} · Email tự động, vui lòng không trả lời.
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;

    $plainBody = "PRISM Music - Đặt lại mật khẩu\n\n"
        . "Mã xác nhận 6 chữ số của bạn là: {$otpCode}\n"
        . "Mã có hiệu lực trong 10 phút (tối đa 5 lần nhập).\n\n"
        . "Nếu bạn không yêu cầu đặt lại mật khẩu, hãy bỏ qua email này.";

    return prism_send_smtp_mail($toEmail, '', $subject, $htmlBody, $plainBody);
}
