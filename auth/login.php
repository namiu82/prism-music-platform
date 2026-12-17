<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/mailer.php';

if ($u = current_user()) {
    redirect_by_role($u['ten_vai_tro']);
}

$activeTab = $_GET['tab'] ?? ($defaultAuthTab ?? 'login');
if (!in_array($activeTab, ['login', 'register', 'forgot'], true)) {
    $activeTab = 'login';
}

// Clear client-side player storage once right after logout
$clearPlayerStorageFlag = !empty($_SESSION['prism_clear_player_storage']) || (($_GET['logged_out'] ?? '') === '1');
if (!empty($_SESSION['prism_clear_player_storage'])) {
    unset($_SESSION['prism_clear_player_storage']);
}

// Ensure CSRF token for forgot-password flow
if (empty($_SESSION['prism_forgot_csrf']) || !is_string($_SESSION['prism_forgot_csrf'])) {
    $_SESSION['prism_forgot_csrf'] = bin2hex(random_bytes(32));
}
$forgotCsrfToken = $_SESSION['prism_forgot_csrf'];

$error = '';
$success = '';
$forgotState = $_SESSION['prism_pwd_reset'] ?? null;
if (is_array($forgotState) && time() > (int)($forgotState['expires_at'] ?? 0)) {
    unset($_SESSION['prism_pwd_reset']);
    $forgotState = null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'login') {
        $activeTab = 'login';
        $identity = trim((string)($_POST['identity'] ?? ''));
        $password = (string)($_POST['password'] ?? '');

        if ($identity === '' || $password === '') {
            $error = 'Vui lòng nhập đầy đủ tên đăng nhập/email và mật khẩu.';
        } else {
            $stmt = db()->prepare(
                'SELECT nd.*, vt.ten_vai_tro
                 FROM nguoi_dung nd
                 JOIN vai_tro vt ON vt.ma_vai_tro = nd.ma_vai_tro
                 WHERE nd.ten_dang_nhap = ? OR LOWER(nd.email) = LOWER(?)
                 LIMIT 1'
            );
            $stmt->execute([$identity, $identity]);
            $user = $stmt->fetch();

            if (!$user || !password_verify($password, $user['mat_khau_bam'])) {
                $error = 'Thông tin đăng nhập hoặc mật khẩu không chính xác.';
            } elseif ($user['trang_thai'] !== 'hoat_dong') {
                $error = 'Tài khoản này đang bị khóa. Vui lòng liên hệ quản trị viên.';
            } else {
                login_user($user);
                if ($user['ten_vai_tro'] === 'khach_hang') {
                    ensure_free_subscription((int)$user['ma_nguoi_dung']);
                }
                redirect_by_role($user['ten_vai_tro']);
            }
        }
    } elseif ($action === 'register') {
        $activeTab = 'register';
        $hoTen = trim((string)($_POST['ho_ten'] ?? ''));
        $username = trim((string)($_POST['ten_dang_nhap'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        $password = (string)($_POST['mat_khau'] ?? '');
        $confirm = (string)($_POST['nhap_lai_mat_khau'] ?? '');
        $phone = trim((string)($_POST['so_dien_thoai'] ?? ''));

        $pwdErr = validate_strong_password($password);
        if ($hoTen === '' || $username === '' || $email === '' || $password === '') {
            $error = 'Vui lòng điền đầy đủ Họ và tên, Tên đăng nhập, Email và Mật khẩu.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Địa chỉ email không hợp lệ.';
        } elseif ($pwdErr !== null) {
            $error = $pwdErr;
        } elseif ($password !== $confirm) {
            $error = 'Mật khẩu nhập lại không khớp.';
        } else {
            $chk = db()->prepare('SELECT ma_nguoi_dung FROM nguoi_dung WHERE ten_dang_nhap = ? OR LOWER(email) = LOWER(?) LIMIT 1');
            $chk->execute([$username, $email]);
            if ($chk->fetch()) {
                $error = 'Tên đăng nhập hoặc Email đã tồn tại trong hệ thống.';
            } else {
                $roleId = (int)db()->query("SELECT ma_vai_tro FROM vai_tro WHERE ten_vai_tro = 'khach_hang'")->fetchColumn();
                $hash = password_hash($password, PASSWORD_BCRYPT);

                $ins = db()->prepare(
                    "INSERT INTO nguoi_dung (ma_vai_tro, ten_dang_nhap, ho_ten, email, so_dien_thoai, mat_khau_bam, trang_thai)
                     VALUES (?, ?, ?, ?, ?, ?, 'hoat_dong')"
                );
                $ins->execute([$roleId, $username, $hoTen, $email, $phone !== '' ? $phone : null, $hash]);
                $newUserId = (int)db()->lastInsertId();

                ensure_free_subscription($newUserId);
                create_notification(
                    $newUserId,
                    'Tài khoản PRISM Music đã sẵn sàng',
                    'Tài khoản của bạn đã được kích hoạt với gói Miễn phí. Bạn có thể nâng cấp gói Cao Cấp bất cứ lúc nào.',
                    'dang_ky'
                );

                $uStmt = db()->prepare(
                    'SELECT nd.*, vt.ten_vai_tro FROM nguoi_dung nd JOIN vai_tro vt ON vt.ma_vai_tro = nd.ma_vai_tro WHERE nd.ma_nguoi_dung = ?'
                );
                $uStmt->execute([$newUserId]);
                $newUser = $uStmt->fetch();
                login_user($newUser);
                flash_set('success', 'Đăng ký tài khoản thành công. Gói Miễn phí đã được kích hoạt.');
                redirect('customer/index.php');
            }
        }
    } elseif ($action === 'forgot_reset_email') {
        $activeTab = 'forgot';
        $postedCsrf = (string)($_POST['csrf_token'] ?? '');
        if (!hash_equals($forgotCsrfToken, $postedCsrf)) {
            $error = 'Phiên bảo mật không hợp lệ. Vui lòng tải lại trang và thử lại.';
        } else {
            unset($_SESSION['prism_pwd_reset']);
            $forgotState = null;
        }
    } elseif ($action === 'forgot_request' || $action === 'forgot_resend') {
        $activeTab = 'forgot';
        $postedCsrf = (string)($_POST['csrf_token'] ?? '');
        $email = $action === 'forgot_resend'
            ? trim((string)($forgotState['email'] ?? ''))
            : trim((string)($_POST['email'] ?? ''));

        $lastSent = (int)($_SESSION['prism_pwd_reset_last_sent'] ?? 0);
        $cooldownLeft = max(0, 60 - (time() - $lastSent));

        if (!hash_equals($forgotCsrfToken, $postedCsrf)) {
            $error = 'Phiên bảo mật không hợp lệ. Vui lòng tải lại trang và thử lại.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Vui lòng nhập địa chỉ email hợp lệ.';
        } elseif (!prism_mail_is_configured()) {
            $error = 'Hệ thống chưa cấu hình máy chủ gửi email (SMTP). Vui lòng cấu hình trong config/mail.php để sử dụng chức năng khôi phục mật khẩu.';
        } elseif ($cooldownLeft > 0) {
            $error = 'Vui lòng đợi ' . $cooldownLeft . ' giây trước khi gửi lại mã xác nhận.';
        } else {
            $stmt = db()->prepare('SELECT ma_nguoi_dung, email, trang_thai FROM nguoi_dung WHERE LOWER(email) = LOWER(?) LIMIT 1');
            $stmt->execute([$email]);
            $u = $stmt->fetch();

            $sendOk = true;
            if ($u && ($u['trang_thai'] ?? '') === 'hoat_dong') {
                $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                $mailRes = prism_send_password_reset_otp((string)$u['email'], $otp);
                if (!$mailRes['ok']) {
                    $sendOk = false;
                    $error = (string)($mailRes['error'] ?? 'Không thể gửi email xác nhận lúc này. Vui lòng thử lại sau.');
                } else {
                    $_SESSION['prism_pwd_reset'] = [
                        'user_id' => (int)$u['ma_nguoi_dung'],
                        'email' => (string)$u['email'],
                        'otp_hash' => password_hash($otp, PASSWORD_BCRYPT),
                        'expires_at' => time() + 600,
                        'attempts' => 0,
                        'exists' => true,
                    ];
                }
                unset($otp);
            } else {
                // Neutral anti-enumeration state: do not send mail and do not reveal account existence
                $_SESSION['prism_pwd_reset'] = [
                    'user_id' => 0,
                    'email' => $email,
                    'otp_hash' => password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT),
                    'expires_at' => time() + 600,
                    'attempts' => 0,
                    'exists' => false,
                ];
            }

            if ($sendOk) {
                $_SESSION['prism_pwd_reset_last_sent'] = time();
                $forgotState = $_SESSION['prism_pwd_reset'];
                $success = 'Nếu email tồn tại trong hệ thống, mã xác nhận 6 chữ số đã được gửi tới hộp thư của bạn (có hiệu lực trong 10 phút). Vui lòng kiểm tra cả mục Thư rác/Spam.';
            }
        }
    } elseif ($action === 'forgot_confirm') {
        $activeTab = 'forgot';
        $postedCsrf = (string)($_POST['csrf_token'] ?? '');
        $otpInput = preg_replace('/\s+/', '', trim((string)($_POST['reset_token'] ?? ''))) ?? '';
        $newPwd = (string)($_POST['new_password'] ?? '');
        $confirmPwd = (string)($_POST['confirm_password'] ?? '');
        $saved = $_SESSION['prism_pwd_reset'] ?? null;

        if (!hash_equals($forgotCsrfToken, $postedCsrf)) {
            $error = 'Phiên bảo mật không hợp lệ. Vui lòng tải lại trang và thử lại.';
        } elseif (!is_array($saved) || time() > (int)($saved['expires_at'] ?? 0)) {
            $error = 'Mã xác nhận đã hết hạn hoặc không tồn tại. Vui lòng yêu cầu gửi lại mã mới.';
            unset($_SESSION['prism_pwd_reset']);
            $forgotState = null;
        } elseif ((int)($saved['attempts'] ?? 0) >= 5) {
            $error = 'Bạn đã nhập sai mã xác nhận quá 5 lần. Vui lòng yêu cầu gửi mã mới.';
            unset($_SESSION['prism_pwd_reset']);
            $forgotState = null;
        } else {
            $otpValid = preg_match('/^\d{6}$/', $otpInput) === 1
                && !empty($saved['exists'])
                && (int)($saved['user_id'] ?? 0) > 0
                && password_verify($otpInput, (string)($saved['otp_hash'] ?? ''));

            if (!$otpValid) {
                $attempts = (int)($saved['attempts'] ?? 0) + 1;
                if ($attempts >= 5) {
                    unset($_SESSION['prism_pwd_reset']);
                    $forgotState = null;
                    $error = 'Bạn đã nhập sai mã xác nhận quá 5 lần. Mã hiện tại đã bị hủy, vui lòng yêu cầu mã mới.';
                } else {
                    $_SESSION['prism_pwd_reset']['attempts'] = $attempts;
                    $forgotState = $_SESSION['prism_pwd_reset'];
                    $remaining = 5 - $attempts;
                    $error = 'Mã xác nhận 6 chữ số không chính xác. Bạn còn ' . $remaining . ' lần thử.';
                }
            } else {
                $pwdErr = validate_strong_password($newPwd);
                if ($pwdErr !== null) {
                    $error = $pwdErr;
                } elseif ($newPwd !== $confirmPwd) {
                    $error = 'Mật khẩu xác nhận không khớp.';
                } else {
                    $resetUid = (int)$saved['user_id'];
                    $curHashStmt = db()->prepare('SELECT mat_khau_bam FROM nguoi_dung WHERE ma_nguoi_dung = ? LIMIT 1');
                    $curHashStmt->execute([$resetUid]);
                    $curHash = (string)($curHashStmt->fetchColumn() ?: '');

                    if ($curHash !== '' && password_verify($newPwd, $curHash)) {
                        $error = 'Mật khẩu mới không được trùng với mật khẩu hiện tại.';
                    } else {
                        $newHash = password_hash($newPwd, PASSWORD_BCRYPT);
                        db()->prepare('UPDATE nguoi_dung SET mat_khau_bam = ? WHERE ma_nguoi_dung = ?')
                            ->execute([$newHash, $resetUid]);

                        unset($_SESSION['prism_pwd_reset'], $_SESSION['prism_pwd_reset_last_sent']);
                        $_SESSION['prism_forgot_csrf'] = bin2hex(random_bytes(32));
                        session_regenerate_id(true);

                        create_notification(
                            $resetUid,
                            'Cảnh báo bảo mật: Mật khẩu đã được đặt lại',
                            'Mật khẩu tài khoản của bạn vừa được đặt lại qua email lúc ' . date('H:i d/m/Y') . '. Nếu không phải bạn thực hiện, hãy đổi mật khẩu ngay lập tức.',
                            'he_thong'
                        );

                        flash_set('success', 'Đã đặt lại mật khẩu thành công. Bạn có thể đăng nhập bằng mật khẩu mới ngay bây giờ.');
                        redirect('auth/login.php?tab=login');
                    }
                }
            }
        }
    }
}

$forgotCooldownRemaining = max(0, 60 - (time() - (int)($_SESSION['prism_pwd_reset_last_sent'] ?? 0)));
$forgotStepTwoActive = is_array($forgotState) && time() <= (int)($forgotState['expires_at'] ?? 0);

$flashes = flash_get();
$siteName = get_config('ten_website', 'PRISM Music');
$pageTitle = match ($activeTab) {
    'register' => 'Đăng ký tài khoản',
    'forgot' => 'Quên mật khẩu',
    default => 'Đăng nhập',
};
$headingCopy = match ($activeTab) {
    'register' => 'Tạo tài khoản PRISM',
    'forgot' => 'Đặt lại mật khẩu',
    default => 'Đăng nhập PRISM',
};
?>
<!DOCTYPE html>
<html lang="vi" data-theme="dark">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($pageTitle) ?> — <?= e($siteName) ?></title>
  <link rel="icon" type="image/svg+xml" href="<?= e(url('assets/img/favicon.svg?v=1')) ?>">
  <link rel="shortcut icon" href="<?= e(url('assets/img/favicon.svg?v=1')) ?>">
  <?= prism_fonts_head_links() ?>
  <link rel="stylesheet" href="<?= e(url('assets/css/prism.css?v=28')) ?>">
</head>
<body>
<div class="auth-viewport">
  <div class="auth-backdrop" aria-hidden="true">
    <div class="auth-bg-glow auth-bg-glow-1"></div>
    <div class="auth-bg-glow auth-bg-glow-2"></div>
    <div class="auth-bg-grid"></div>
    <svg class="auth-bg-svg" viewBox="0 0 1440 900" preserveAspectRatio="xMidYMid slice" fill="none" xmlns="http://www.w3.org/2000/svg">
      <defs>
        <linearGradient id="prismWaveA" x1="0" y1="0" x2="1440" y2="0" gradientUnits="userSpaceOnUse">
          <stop offset="0%" stop-color="#B8FF00" stop-opacity="0"/>
          <stop offset="28%" stop-color="#B8FF00" stop-opacity="0.22"/>
          <stop offset="68%" stop-color="#10B981" stop-opacity="0.20"/>
          <stop offset="100%" stop-color="#10B981" stop-opacity="0"/>
        </linearGradient>
        <linearGradient id="prismWaveB" x1="0" y1="0" x2="1440" y2="0" gradientUnits="userSpaceOnUse">
          <stop offset="0%" stop-color="#10B981" stop-opacity="0"/>
          <stop offset="35%" stop-color="#34D399" stop-opacity="0.16"/>
          <stop offset="72%" stop-color="#B8FF00" stop-opacity="0.18"/>
          <stop offset="100%" stop-color="#B8FF00" stop-opacity="0"/>
        </linearGradient>
        <linearGradient id="prismFacetA" x1="120" y1="40" x2="520" y2="460" gradientUnits="userSpaceOnUse">
          <stop offset="0%" stop-color="#B8FF00" stop-opacity="0.11"/>
          <stop offset="100%" stop-color="#10B981" stop-opacity="0.01"/>
        </linearGradient>
        <linearGradient id="prismFacetB" x1="1020" y1="520" x2="1420" y2="880" gradientUnits="userSpaceOnUse">
          <stop offset="0%" stop-color="#10B981" stop-opacity="0.12"/>
          <stop offset="100%" stop-color="#B8FF00" stop-opacity="0.01"/>
        </linearGradient>
      </defs>
      <!-- Subtle geometric prism facets on opposite diagonal corners -->
      <polygon points="-40,120 340,-30 220,330" fill="url(#prismFacetA)" stroke="rgba(184,255,0,0.08)" stroke-width="1"/>
      <polygon points="140,-40 430,110 220,330" fill="none" stroke="rgba(255,255,255,0.035)" stroke-width="1"/>
      <polygon points="1490,740 1090,930 1230,540" fill="url(#prismFacetB)" stroke="rgba(16,185,129,0.09)" stroke-width="1"/>
      <polygon points="1310,940 1010,770 1230,540" fill="none" stroke="rgba(255,255,255,0.035)" stroke-width="1"/>
      <!-- Soft flowing acoustic soundwave ribbons -->
      <path d="M-80 260 C 180 180, 360 350, 640 280 C 920 210, 1140 340, 1520 230" stroke="url(#prismWaveA)" stroke-width="1.4"/>
      <path d="M-80 300 C 210 230, 410 390, 690 310 C 970 230, 1180 370, 1520 275" stroke="url(#prismWaveB)" stroke-width="1"/>
      <path d="M-80 650 C 240 560, 480 730, 780 640 C 1060 555, 1240 695, 1520 590" stroke="url(#prismWaveB)" stroke-width="1.3"/>
      <path d="M-80 695 C 260 615, 520 770, 820 675 C 1100 585, 1280 725, 1520 635" stroke="url(#prismWaveA)" stroke-width="0.9"/>
    </svg>
  </div>
  <div class="auth-card-shell">
    <!-- Left Column: Clean Form -->
    <div class="auth-form-col">
      <div><a href="<?= e(url('auth/login.php')) ?>"><?= prism_logo_svg(true) ?></a></div>

      <div class="auth-form-inner">
        <h1 class="auth-title"><?= e($headingCopy) ?></h1>
        <p class="auth-subtitle">Nghe nhạc 320 kbps và quản lý gói thuê bao của bạn</p>

        <div class="auth-tabs">
          <a class="auth-tab <?= $activeTab === 'login' ? 'active' : '' ?>" href="<?= e(url('auth/login.php?tab=login')) ?>">Đăng nhập</a>
          <a class="auth-tab <?= $activeTab === 'register' ? 'active' : '' ?>" href="<?= e(url('auth/register.php')) ?>">Đăng ký</a>
          <?php if ($activeTab === 'forgot'): ?>
            <span class="auth-tab active">Quên mật khẩu</span>
          <?php endif; ?>
        </div>

        <?php if ($error !== ''): ?>
          <div class="alert alert-error"><?= e($error) ?></div>
        <?php endif; ?>
        <?php if ($success !== ''): ?>
          <div class="alert alert-success"><?= e($success) ?></div>
        <?php endif; ?>

        <?php if ($activeTab === 'login'): ?>
          <form method="post" action="<?= e(url('auth/login.php?tab=login')) ?>">
            <input type="hidden" name="action" value="login">
            <div class="form-group">
              <label class="form-label" for="login-identity">Tên đăng nhập hoặc email</label>
              <input id="login-identity" type="text" name="identity" class="form-control" value="<?= e($_POST['identity'] ?? '') ?>" placeholder="Tên đăng nhập hoặc email" autocomplete="username" required>
            </div>
            <div class="form-group">
              <label class="form-label" for="login-password">Mật khẩu</label>
              <?= render_password_input('password', [
                  'id' => 'login-password',
                  'autocomplete' => 'current-password',
                  'placeholder' => '••••••••',
              ]) ?>
            </div>
            <div style="text-align:right;margin:-4px 0 20px;">
              <a href="<?= e(url('auth/forgot_password.php')) ?>" style="font-size:13px;color:var(--text-secondary);font-weight:500;">Quên mật khẩu?</a>
            </div>
            <button type="submit" class="btn btn-primary btn-block">Đăng nhập</button>
          </form>

          <div style="margin-top:18px;text-align:center;font-size:13px;color:var(--text-secondary);">
            Chưa có tài khoản? <a href="<?= e(url('auth/register.php')) ?>" style="color:var(--accent-ink);font-weight:500;">Đăng ký miễn phí</a>
          </div>

        <?php elseif ($activeTab === 'register'): ?>
          <form method="post" action="<?= e(url('auth/login.php?tab=register')) ?>">
            <input type="hidden" name="action" value="register">
            <div class="form-group">
              <label class="form-label">Họ và tên</label>
              <input type="text" name="ho_ten" class="form-control" value="<?= e($_POST['ho_ten'] ?? '') ?>" placeholder="Nguyễn Văn A" required>
            </div>
            <div class="form-row-2">
              <div class="form-group">
                <label class="form-label">Tên đăng nhập</label>
                <input type="text" name="ten_dang_nhap" class="form-control" value="<?= e($_POST['ten_dang_nhap'] ?? '') ?>" placeholder="nguyenvana" required>
              </div>
              <div class="form-group">
                <label class="form-label">Số điện thoại</label>
                <input type="text" name="so_dien_thoai" class="form-control" value="<?= e($_POST['so_dien_thoai'] ?? '') ?>" placeholder="0901234567">
              </div>
            </div>
            <div class="form-group">
              <label class="form-label">Email</label>
              <input type="email" name="email" class="form-control" value="<?= e($_POST['email'] ?? '') ?>" placeholder="email@domain.com" required>
            </div>
            <div class="form-group">
              <label class="form-label" for="reg-new-pwd">Mật khẩu mới</label>
              <?= render_password_input('mat_khau', [
                  'id' => 'reg-new-pwd',
                  'autocomplete' => 'new-password',
                  'minlength' => 8,
                  'pattern' => '(?=.*[A-Za-z])(?=.*\d).{8,}',
                  'title' => 'Mật khẩu phải có tối thiểu 8 ký tự, gồm cả chữ cái và chữ số.',
                  'placeholder' => 'Tối thiểu 8 ký tự, gồm cả chữ và số',
                  'strength_id' => 'reg-pwd-meter',
              ]) ?>
              <?= render_password_strength_meter('reg-pwd-meter') ?>
            </div>
            <div class="form-group">
              <label class="form-label" for="reg-confirm-pwd">Xác nhận mật khẩu mới</label>
              <?= render_password_input('nhap_lai_mat_khau', [
                  'id' => 'reg-confirm-pwd',
                  'autocomplete' => 'new-password',
                  'minlength' => 8,
                  'placeholder' => 'Nhập lại mật khẩu mới',
                  'confirm_for' => 'reg-new-pwd',
              ]) ?>
              <?= render_password_match_status('reg-new-pwd') ?>
            </div>
            <div style="text-align:right;margin:-4px 0 16px;">
              <a href="<?= e(url('auth/login.php?tab=login')) ?>" style="font-size:13px;color:var(--text-secondary);font-weight:500;">Đã có tài khoản? Đăng nhập</a>
            </div>
            <button type="submit" class="btn btn-primary btn-block">Đăng ký</button>
          </form>

        <?php else: ?>
          <?php if (!$forgotStepTwoActive): ?>
            <!-- Bước 1: Nhập Email & Gửi mã OTP thật qua Gmail SMTP -->
            <form method="post" action="<?= e(url('auth/login.php?tab=forgot')) ?>" style="margin-bottom:16px;">
              <input type="hidden" name="action" value="forgot_request">
              <input type="hidden" name="csrf_token" value="<?= e($forgotCsrfToken) ?>">
              <div class="form-group">
                <label class="form-label" for="forgot-email-input">Email tài khoản cần đặt lại mật khẩu</label>
                <input id="forgot-email-input" type="email" name="email" class="form-control" value="<?= e($_POST['email'] ?? '') ?>" placeholder="Nhập email đã đăng ký" autocomplete="email" required>
              </div>
              <button type="submit" id="forgot-send-btn" class="btn btn-primary btn-block" <?= $forgotCooldownRemaining > 0 ? 'disabled' : '' ?>>
                <?= $forgotCooldownRemaining > 0 ? ('Gửi lại sau ' . $forgotCooldownRemaining . 's') : 'Gửi mã xác nhận' ?>
              </button>
            </form>
          <?php else: ?>
            <!-- Bước 2: Nhập mã OTP 6 chữ số từ hộp thư & đặt mật khẩu mới -->
            <div style="padding:12px 14px;border-radius:var(--radius-md);background:var(--bg-elevated);border:1px solid var(--border);font-size:13px;color:var(--text-secondary);margin-bottom:16px;line-height:1.5;">
              Nhập mã xác nhận 6 chữ số đã được gửi tới <strong style="color:var(--text-primary);"><?= e((string)$forgotState['email']) ?></strong> (hiệu lực 10 phút).
            </div>

            <form method="post" action="<?= e(url('auth/login.php?tab=forgot')) ?>">
              <input type="hidden" name="action" value="forgot_confirm">
              <input type="hidden" name="csrf_token" value="<?= e($forgotCsrfToken) ?>">
              <div class="form-group">
                <label class="form-label" for="forgot-otp-input">Mã xác nhận 6 chữ số</label>
                <input id="forgot-otp-input"
                       type="text"
                       name="reset_token"
                       class="form-control mono-num"
                       value=""
                       placeholder="Nhập 6 chữ số từ email"
                       inputmode="numeric"
                       maxlength="6"
                       pattern="\d{6}"
                       autocomplete="one-time-code"
                       required>
              </div>
              <div class="form-group">
                <label class="form-label" for="forgot-new-pwd">Mật khẩu mới</label>
                <?= render_password_input('new_password', [
                    'id' => 'forgot-new-pwd',
                    'autocomplete' => 'new-password',
                    'minlength' => 8,
                    'pattern' => '(?=.*[A-Za-z])(?=.*\d).{8,}',
                    'title' => 'Mật khẩu phải có tối thiểu 8 ký tự, gồm cả chữ cái và chữ số.',
                    'placeholder' => 'Tối thiểu 8 ký tự, gồm cả chữ và số',
                    'strength_id' => 'forgot-pwd-meter',
                ]) ?>
                <?= render_password_strength_meter('forgot-pwd-meter') ?>
              </div>
              <div class="form-group">
                <label class="form-label" for="forgot-confirm-pwd">Xác nhận mật khẩu mới</label>
                <?= render_password_input('confirm_password', [
                    'id' => 'forgot-confirm-pwd',
                    'autocomplete' => 'new-password',
                    'minlength' => 8,
                    'placeholder' => 'Nhập lại mật khẩu mới',
                    'confirm_for' => 'forgot-new-pwd',
                ]) ?>
                <?= render_password_match_status('forgot-new-pwd') ?>
              </div>
              <button type="submit" class="btn btn-primary btn-block">Đổi mật khẩu mới</button>
            </form>

            <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-top:14px;flex-wrap:wrap;">
              <form method="post" action="<?= e(url('auth/login.php?tab=forgot')) ?>" style="margin:0;">
                <input type="hidden" name="action" value="forgot_resend">
                <input type="hidden" name="csrf_token" value="<?= e($forgotCsrfToken) ?>">
                <button type="submit"
                        id="forgot-resend-btn"
                        class="btn btn-secondary btn-sm"
                        data-cooldown="<?= $forgotCooldownRemaining ?>"
                        <?= $forgotCooldownRemaining > 0 ? 'disabled' : '' ?>>
                  <?= $forgotCooldownRemaining > 0 ? ('Gửi lại mã (' . $forgotCooldownRemaining . 's)') : 'Gửi lại mã' ?>
                </button>
              </form>
              <form method="post" action="<?= e(url('auth/login.php?tab=forgot')) ?>" style="margin:0;">
                <input type="hidden" name="action" value="forgot_reset_email">
                <input type="hidden" name="csrf_token" value="<?= e($forgotCsrfToken) ?>">
                <button type="submit" class="btn btn-outline btn-sm">Nhập lại email khác</button>
              </form>
            </div>
          <?php endif; ?>

          <?php if ($forgotCooldownRemaining > 0): ?>
            <script>
            (function () {
              var sec = <?= (int)$forgotCooldownRemaining ?>;
              var resendBtn = document.getElementById('forgot-resend-btn');
              var sendBtn = document.getElementById('forgot-send-btn');
              var timer = setInterval(function () {
                sec--;
                if (sec <= 0) {
                  clearInterval(timer);
                  if (resendBtn) { resendBtn.disabled = false; resendBtn.textContent = 'Gửi lại mã'; }
                  if (sendBtn) { sendBtn.disabled = false; sendBtn.textContent = 'Gửi mã xác nhận'; }
                  return;
                }
                if (resendBtn) resendBtn.textContent = 'Gửi lại mã (' + sec + 's)';
                if (sendBtn) sendBtn.textContent = 'Gửi lại sau ' + sec + 's';
              }, 1000);
            })();
            </script>
          <?php endif; ?>

          <div style="margin-top:16px;text-align:center;">
            <a href="<?= e(url('auth/login.php?tab=login')) ?>" style="font-size:13px;color:var(--text-secondary);">← Quay lại đăng nhập</a>
          </div>
        <?php endif; ?>
      </div>

      <div style="font-size:12px;color:var(--text-muted);">© <?= date('Y') ?> <?= e($siteName) ?> · Nền tảng âm nhạc và thuê bao</div>
    </div>

    <!-- Right Column: Ember Studio Precision Audio Card -->
    <div class="auth-hero-col">
      <div class="auth-hero-top" style="display:flex;justify-content:space-between;align-items:center;">
        <span class="auth-pill"><span class="auth-pill-dot"></span> PRISM Studio</span>
        <span class="mono-meta" style="color:#5D6570;">48 kHz · 320 kbps</span>
      </div>

      <div class="auth-hero-center" style="margin:24px 0;">
        <div class="auth-studio-card">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:18px;">
            <div style="display:flex;align-items:center;gap:12px;min-width:0;">
              <img src="<?= e(asset_url('assets/covers/sontung_noi_nay_co_anh.jpg')) ?>" alt="Nơi Này Có Anh"
                   style="width:48px;height:48px;border-radius:8px;object-fit:cover;border:1px solid rgba(255,255,255,0.12);flex-shrink:0;">
              <div style="min-width:0;">
                <div style="font-weight:600;font-size:14.5px;color:#F4F6F8;">Nơi Này Có Anh</div>
                <div style="font-size:12.5px;color:#8A929E;margin-top:2px;">Sơn Tùng M-TP · V-Pop</div>
              </div>
            </div>
            <span class="mono-meta" style="padding:3px 8px;border-radius:6px;background:rgba(184,255,0,0.09);color:#B8FF00;border:1px solid rgba(184,255,0,0.22);">320 kbps</span>
          </div>

          <div class="auth-eq-frame" aria-hidden="true">
            <div class="auth-eq-grid">
              <?php
                $bars = [32, 54, 74, 48, 86, 60, 42, 70, 92, 66, 50, 82, 96, 62, 76, 46, 84, 58, 40, 30];
                foreach ($bars as $idx => $h):
                  $lit = $idx < 13;
              ?>
                <span class="auth-eq-bar <?= $lit ? 'lit' : '' ?>" style="height:<?= $h ?>%;"></span>
              <?php endforeach; ?>
            </div>
            <div class="auth-eq-scale">
              <span>60 Hz</span>
              <span>250 Hz</span>
              <span>1 kHz</span>
              <span>4 kHz</span>
              <span>16 kHz</span>
            </div>
          </div>

          <div class="hero-studio-foot">
            <span style="color:#8A929E;">2:14</span>
            <span style="color:#5D6570;">-1.2 dBFS</span>
            <span style="color:#8A929E;">3:32</span>
          </div>
        </div>
      </div>

      <div class="auth-hero-bottom">
        <h2 class="auth-hero-heading">Âm nhạc cho mọi khoảnh khắc<span>trọn vẹn từng thanh âm</span></h2>
        <p class="auth-hero-desc">Khám phá nghệ sĩ mới, lưu playlist cá nhân và linh hoạt chuyển đổi gói thuê bao trên PRISM.</p>
        <div class="auth-feature-strip">
          <span class="auth-feature-tag">320 kbps</span>
          <span class="auth-feature-tag">Không quảng cáo</span>
          <span class="auth-feature-tag">Gia đình 6 người</span>
        </div>
      </div>
    </div>
  </div>
</div>

<?php render_global_toast_and_confirm($flashes); ?>
<?php if ($clearPlayerStorageFlag): ?>
<script>
(function () {
  var legacy = ['prism_player_state_v2', 'prism_player_state', 'prism_ad_track_count'];
  [window.sessionStorage, window.localStorage].forEach(function (st) {
    if (!st) return;
    legacy.forEach(function (k) { try { st.removeItem(k); } catch (e) {} });
    try {
      for (var i = st.length - 1; i >= 0; i--) {
        var key = st.key(i);
        if (key && (key.indexOf('prism_player_') === 0 || key.indexOf('prism_ads_') === 0 || key.indexOf('prism_ad_track_count') === 0)) {
          st.removeItem(key);
        }
      }
    } catch (e) {}
  });
  if (window.history && window.history.replaceState && window.location.search.indexOf('logged_out=1') !== -1) {
    var cleanUrl = window.location.pathname;
    window.history.replaceState(null, '', cleanUrl);
  }
})();
</script>
<?php endif; ?>
<script src="<?= e(url('assets/js/app.js?v=27')) ?>"></script>
</body>
</html>
