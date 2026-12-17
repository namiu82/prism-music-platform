<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_customer.php';

$user = require_role('khach_hang');
$userId = (int)$user['ma_nguoi_dung'];

$planId = (int)($_GET['plan_id'] ?? $_POST['plan_id'] ?? 2);
$stmt = db()->prepare("SELECT * FROM goi_dich_vu WHERE ma_goi = ? AND trang_thai = 'dang_ban' AND loai_goi <> 'mien_phi' LIMIT 1");
$stmt->execute([$planId]);
$plan = $stmt->fetch();

if (!$plan) {
    $plan = db()->query("SELECT * FROM goi_dich_vu WHERE trang_thai = 'dang_ban' AND loai_goi <> 'mien_phi' ORDER BY ma_goi ASC LIMIT 1")->fetch();
    if (!$plan) {
        flash_set('error', 'Hiện chưa có gói trả phí nào khả dụng.');
        redirect('customer/plans.php');
    }
    $planId = (int)$plan['ma_goi'];
}

$paymentModalData = null;
$checkoutError = '';
$fieldErrors = [];
$selectedMethod = (string)($_POST['phuong_thuc'] ?? 'the_ngan_hang');
if (!in_array($selectedMethod, ['the_ngan_hang', 'vi_dien_tu', 'qr_ngan_hang', 'quy_doi_so_du'], true)) {
    $selectedMethod = 'the_ngan_hang';
}

// Form values: ALWAYS empty on initial load (no prefilled fake values!)
$formCardHolder = trim((string)($_POST['card_holder'] ?? ''));
$formCardNumber = trim((string)($_POST['card_number'] ?? ''));
$formCardExpiry = trim((string)($_POST['card_expiry'] ?? ''));
$formWalletProvider = (string)($_POST['wallet_provider'] ?? 'MoMo');
if (!in_array($formWalletProvider, ['MoMo', 'ZaloPay', 'VNPay'], true)) {
    $formWalletProvider = 'MoMo';
}
$formWalletPhone = trim((string)($_POST['wallet_phone'] ?? ''));
$formAutoRenew = $_SERVER['REQUEST_METHOD'] === 'POST' ? isset($_POST['tu_dong_gia_han']) : true;

$summary = calculate_checkout_summary($userId, $plan);
$isTimeConversion = ($summary['can_purchase'] && !empty($summary['is_time_conversion']) && (float)$summary['tong_tien'] <= 0);
$qrTransferRef = 'PRISM U' . $userId . ' G' . $planId . ' ' . date('dm');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'pay') {
    if (!$summary['can_purchase']) {
        $checkoutError = (string)($summary['block_reason'] ?: 'Không thể chuyển xuống gói thấp hơn khi gói hiện tại còn hiệu lực.');
    } elseif ($isTimeConversion) {
        // Case B: Spotify Time Conversion (0 VND) — no payment instrument required
        $res = process_plan_checkout($userId, $planId, 'quy_doi_so_du', 'thanh_cong', $formAutoRenew);
        if ($res['ok']) {
            flash_set(
                'success',
                'Chuyển đổi thành công sang gói ' . $res['ten_goi'] . ' (0đ)! Bạn nhận ngay ' . (int)$res['converted_days'] . ' ngày sử dụng đến hết ngày ' . format_date($res['ngay_ket_thuc']) . '.'
            );
            redirect('customer/plans.php');
        } else {
            $checkoutError = (string)($res['error'] ?? 'Chuyển đổi gói không thành công.');
        }
    } else {
        if ($selectedMethod === 'quy_doi_so_du') {
            $selectedMethod = 'the_ngan_hang';
        }
        // Strict server-side payment field validation per selected method
        if ($selectedMethod === 'the_ngan_hang') {
            $cardDigits = preg_replace('/\D+/', '', $formCardNumber) ?? '';
            $cardCvv = trim((string)($_POST['card_cvv'] ?? ''));

            if (mb_strlen($formCardHolder, 'UTF-8') < 2) {
                $fieldErrors['card_holder'] = 'Vui lòng nhập họ và tên chủ thẻ in trên thẻ.';
            }
            if (!preg_match('/^\d{16}$/', $cardDigits)) {
                $fieldErrors['card_number'] = 'Số thẻ ngân hàng phải gồm đủ 16 chữ số.';
            }
            if (!preg_match('/^(0[1-9]|1[0-2])\/(\d{2})$/', $formCardExpiry, $m)) {
                $fieldErrors['card_expiry'] = 'Ngày hết hạn không hợp lệ (định dạng MM/YY).';
            } else {
                $expMonth = (int)$m[1];
                $expYear = 2000 + (int)$m[2];
                $curYear = (int)date('Y');
                $curMonth = (int)date('n');
                if ($expYear < $curYear || ($expYear === $curYear && $expMonth < $curMonth)) {
                    $fieldErrors['card_expiry'] = 'Thẻ ngân hàng đã hết hạn sử dụng.';
                }
            }
            if (!preg_match('/^\d{3,4}$/', $cardCvv)) {
                $fieldErrors['card_cvv'] = 'Mã bảo mật CVV phải gồm 3 hoặc 4 chữ số.';
            }
        } elseif ($selectedMethod === 'vi_dien_tu') {
            $phoneDigits = preg_replace('/\D+/', '', $formWalletPhone) ?? '';
            if (!in_array($formWalletProvider, ['MoMo', 'ZaloPay', 'VNPay'], true)) {
                $fieldErrors['wallet_provider'] = 'Vui lòng chọn nhà cung cấp ví điện tử hợp lệ.';
            }
            if (!preg_match('/^0\d{9}$/', $phoneDigits)) {
                $fieldErrors['wallet_phone'] = 'Số điện thoại ví phải gồm đủ 10 chữ số và bắt đầu bằng số 0.';
            }
        } elseif ($selectedMethod === 'qr_ngan_hang') {
            if (!isset($_POST['qr_confirmed']) || (string)$_POST['qr_confirmed'] !== '1') {
                $fieldErrors['qr_confirmed'] = 'Vui lòng đánh dấu xác nhận bạn đã chuyển khoản đúng số tiền và nội dung.';
            }
        }

        if (!empty($fieldErrors)) {
            $checkoutError = reset($fieldErrors);
        } else {
            $res = process_plan_checkout($userId, $planId, $selectedMethod, 'thanh_cong', $formAutoRenew);
            if ($res['ok']) {
                $paymentModalData = $res;
                $formCardHolder = '';
                $formCardNumber = '';
                $formCardExpiry = '';
                $formWalletPhone = '';
            } else {
                $checkoutError = (string)($res['error'] ?? 'Thanh toán không thành công.');
            }
        }
    }
}

$summary = calculate_checkout_summary($userId, $plan);
$isTimeConversion = ($summary['can_purchase'] && !empty($summary['is_time_conversion']) && (float)$summary['tong_tien'] <= 0);
$pageTitle = $isTimeConversion ? 'Quy đổi số dư thuê bao' : 'Hoàn tất đăng ký';
$pageSub = $isTimeConversion
    ? ('Chuyển đổi sang gói ' . $plan['ten_goi'] . ' (0đ)')
    : ('Thanh toán gói ' . $plan['ten_goi']);
$ctx = render_customer_header($pageTitle, 'billing', null, $pageSub);
$ent = $ctx['entitlement'];
$formattedTotal = format_vnd($summary['tong_tien']);
if ($selectedMethod === 'quy_doi_so_du' && !$isTimeConversion) {
    $selectedMethod = 'the_ngan_hang';
}
?>

<div style="margin-bottom:20px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
  <div>
    <h2 style="margin:0 0 4px;font-size:22px;font-weight:500;"><?= $isTimeConversion ? 'Chuyển đổi gói bằng Quy đổi số dư' : 'Hoàn tất đăng ký' ?></h2>
    <div style="color:var(--text-secondary);font-size:13.5px;">
      <?= $isTimeConversion
          ? 'Số dư gói hiện tại lớn hơn giá gói mới — toàn bộ giá trị còn lại được quy đổi trực tiếp thành ngày sử dụng (0đ hôm nay)'
          : 'Chọn phương thức thanh toán và nhập chính xác thông tin thanh toán của bạn' ?>
    </div>
  </div>
  <a class="btn btn-secondary btn-sm" href="<?= e(url('customer/plans.php')) ?>">← Đổi gói khác</a>
</div>

<?php if (!$summary['can_purchase'] && !$paymentModalData): ?>
  <div class="alert alert-error" style="margin-bottom:16px;">
    <strong>Không thể đăng ký gói này:</strong> <?= e((string)$summary['block_reason']) ?>
    <div style="margin-top:10px;">
      <a class="btn btn-secondary btn-sm" href="<?= e(url('customer/plans.php')) ?>">Quay lại trang Gói dịch vụ</a>
    </div>
  </div>
<?php elseif ($checkoutError !== ''): ?>
  <div class="alert alert-error" style="margin-bottom:16px;"><?= e($checkoutError) ?></div>
<?php endif; ?>

<form id="prism-checkout-form"
      method="post"
      action="<?= e(url('customer/checkout.php?plan_id=' . $planId)) ?>"
      class="checkout-grid"
      data-total-label="<?= e($formattedTotal) ?>"
      data-time-conversion="<?= $isTimeConversion ? '1' : '0' ?>"
      novalidate>
  <input type="hidden" name="action" value="pay">
  <input type="hidden" name="plan_id" value="<?= $planId ?>">

  <div>
    <?php if ($isTimeConversion): ?>
      <!-- Trường hợp B: Quy đổi số dư thuê bao (0đ) — Ẩn hoàn toàn Thẻ / Ví / QR -->
      <input type="hidden" name="phuong_thuc" value="quy_doi_so_du">
      <div class="card conversion-card">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:14px;">
          <div>
            <h3 style="margin:0 0 4px;font-size:17px;color:var(--text-primary);">Quy đổi số dư thuê bao</h3>
            <div style="font-size:12.5px;color:var(--text-secondary);">Không cần nhập thẻ hay chuyển khoản — hệ thống tự động quy đổi số dư còn lại sang gói mới</div>
          </div>
          <span class="badge badge-lime">0đ hôm nay</span>
        </div>

        <div class="conversion-breakdown">
          <div class="conversion-row">
            <span class="conversion-lbl">Gói hiện tại</span>
            <strong class="conversion-val">
              <?= e((string)$summary['old_plan_name']) ?>
              <span class="mono-num" style="color:var(--text-secondary);font-weight:500;">
                (còn <?= (int)$summary['remaining_days'] ?> ngày ≈ <?= format_vnd($summary['remaining_value']) ?>)
              </span>
            </strong>
          </div>
          <div class="conversion-row">
            <span class="conversion-lbl">Quy đổi sang gói mới</span>
            <strong class="conversion-val">
              <?= e($plan['ten_goi']) ?>
              <span class="mono-num" style="color:var(--text-secondary);font-weight:500;">
                (<?= format_vnd($summary['base_price']) ?> / <?= (int)$summary['target_duration_days'] ?> ngày · <?= format_vnd(round((float)$summary['target_daily_rate'])) ?>/ngày)
              </span>
            </strong>
          </div>
          <div class="conversion-row is-highlight">
            <span class="conversion-lbl">Thời hạn nhận ngay</span>
            <strong class="conversion-val mono-num" style="color:var(--accent-ink);font-size:15px;">
              <?= (int)$summary['converted_days'] ?> ngày sử dụng (hết hạn mới: <?= format_date($summary['projected_end_date']) ?>)
            </strong>
          </div>
          <div class="conversion-row">
            <span class="conversion-lbl">Tổng thanh toán hôm nay</span>
            <strong class="conversion-val mono-num" style="color:var(--success-text);font-size:16px;">0đ</strong>
          </div>
        </div>

        <?php if ($plan['loai_goi'] === 'gia_dinh'): ?>
          <div class="alert alert-success" style="margin:14px 0 0;font-size:12.5px;">
            Ngay sau khi xác nhận, Nhóm Gia đình của bạn sẽ được kích hoạt để mời thêm tới <strong>5 thành viên</strong> cùng nghe nhạc 320 kbps không quảng cáo.
          </div>
        <?php endif; ?>

        <div style="border-top:1px solid var(--border);padding-top:16px;margin-top:16px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:14px;">
          <label class="switch-row">
            <input type="checkbox" class="switch-input" name="tu_dong_gia_han" value="1" <?= $formAutoRenew ? 'checked' : '' ?>>
            <span>Tự động gia hạn chu kỳ tiếp theo</span>
          </label>
          <span style="font-size:12px;color:var(--text-muted);">
            Chỉ gia hạn <strong class="mono-num"><?= format_vnd($plan['gia']) ?></strong> sau khi hết <strong class="mono-num"><?= (int)$summary['converted_days'] ?> ngày</strong> quy đổi (<?= format_date($summary['projected_end_date']) ?>)
          </span>
        </div>
      </div>

    <?php else: ?>
      <!-- Trường hợp A & Đăng ký mới / Mua thêm chu kỳ: Thanh toán chuẩn -->
      <div style="font-weight:700;font-size:15px;margin-bottom:12px;">Chọn phương thức thanh toán</div>
      <div class="method-grid">
        <label class="method-card <?= $selectedMethod === 'the_ngan_hang' ? 'active' : '' ?>" onclick="selectMethod('the_ngan_hang', this)">
          <input type="radio" name="phuong_thuc" value="the_ngan_hang" <?= $selectedMethod === 'the_ngan_hang' ? 'checked' : '' ?>>
          <span>Thẻ ngân hàng</span>
        </label>
        <label class="method-card <?= $selectedMethod === 'vi_dien_tu' ? 'active' : '' ?>" onclick="selectMethod('vi_dien_tu', this)">
          <input type="radio" name="phuong_thuc" value="vi_dien_tu" <?= $selectedMethod === 'vi_dien_tu' ? 'checked' : '' ?>>
          <span>Ví điện tử</span>
        </label>
        <label class="method-card <?= $selectedMethod === 'qr_ngan_hang' ? 'active' : '' ?>" onclick="selectMethod('qr_ngan_hang', this)">
          <input type="radio" name="phuong_thuc" value="qr_ngan_hang" <?= $selectedMethod === 'qr_ngan_hang' ? 'checked' : '' ?>>
          <span>QR ngân hàng</span>
        </label>
      </div>

      <div class="card">
        <h3 style="margin:0 0 4px;font-size:16px;">Thông tin thanh toán</h3>
        <div style="font-size:12.5px;color:var(--text-secondary);margin-bottom:18px;">Thông tin được xác thực trực tiếp trước khi kích hoạt gói và xuất hóa đơn điện tử</div>

        <!-- 1. Thẻ ngân hàng -->
        <div id="method-panel-the_ngan_hang" style="<?= $selectedMethod === 'the_ngan_hang' ? '' : 'display:none;' ?>">
          <div class="form-row-2">
            <div class="form-group">
              <label class="form-label" for="checkout-card-holder">Họ và tên chủ thẻ</label>
              <input type="text"
                     id="checkout-card-holder"
                     name="card_holder"
                     class="form-control<?= isset($fieldErrors['card_holder']) ? ' is-invalid' : '' ?>"
                     value="<?= e($formCardHolder) ?>"
                     placeholder="NGUYEN VAN A"
                     autocomplete="cc-name">
              <div class="field-error-msg<?= isset($fieldErrors['card_holder']) ? ' is-visible' : '' ?>" data-err-for="card_holder"><?= e($fieldErrors['card_holder'] ?? '') ?></div>
            </div>
            <div class="form-group">
              <label class="form-label" for="checkout-card-number">Số thẻ (16 chữ số)</label>
              <input type="text"
                     id="checkout-card-number"
                     name="card_number"
                     class="form-control mono-num<?= isset($fieldErrors['card_number']) ? ' is-invalid' : '' ?>"
                     value="<?= e($formCardNumber) ?>"
                     placeholder="0000 0000 0000 0000"
                     inputmode="numeric"
                     maxlength="19"
                     autocomplete="cc-number">
              <div class="field-error-msg<?= isset($fieldErrors['card_number']) ? ' is-visible' : '' ?>" data-err-for="card_number"><?= e($fieldErrors['card_number'] ?? '') ?></div>
            </div>
          </div>
          <div class="form-row-2">
            <div class="form-group">
              <label class="form-label" for="checkout-card-expiry">Ngày hết hạn (MM/YY)</label>
              <input type="text"
                     id="checkout-card-expiry"
                     name="card_expiry"
                     class="form-control mono-num<?= isset($fieldErrors['card_expiry']) ? ' is-invalid' : '' ?>"
                     value="<?= e($formCardExpiry) ?>"
                     placeholder="MM/YY"
                     inputmode="numeric"
                     maxlength="5"
                     autocomplete="cc-exp">
              <div class="field-error-msg<?= isset($fieldErrors['card_expiry']) ? ' is-visible' : '' ?>" data-err-for="card_expiry"><?= e($fieldErrors['card_expiry'] ?? '') ?></div>
            </div>
            <div class="form-group">
              <label class="form-label" for="checkout-card-cvv">Mã bảo mật CVV</label>
              <input type="password"
                     id="checkout-card-cvv"
                     name="card_cvv"
                     class="form-control mono-num<?= isset($fieldErrors['card_cvv']) ? ' is-invalid' : '' ?>"
                     value=""
                     placeholder="3–4 chữ số"
                     inputmode="numeric"
                     maxlength="4"
                     autocomplete="cc-csc">
              <div class="field-error-msg<?= isset($fieldErrors['card_cvv']) ? ' is-visible' : '' ?>" data-err-for="card_cvv"><?= e($fieldErrors['card_cvv'] ?? '') ?></div>
            </div>
          </div>
        </div>

        <!-- 2. Ví điện tử -->
        <div id="method-panel-vi_dien_tu" style="<?= $selectedMethod === 'vi_dien_tu' ? '' : 'display:none;' ?>">
          <div class="form-row-2">
            <div class="form-group">
              <label class="form-label" for="checkout-wallet-provider">Nhà cung cấp ví</label>
              <select id="checkout-wallet-provider" name="wallet_provider" class="form-control<?= isset($fieldErrors['wallet_provider']) ? ' is-invalid' : '' ?>">
                <option value="MoMo" <?= $formWalletProvider === 'MoMo' ? 'selected' : '' ?>>MoMo</option>
                <option value="ZaloPay" <?= $formWalletProvider === 'ZaloPay' ? 'selected' : '' ?>>ZaloPay</option>
                <option value="VNPay" <?= $formWalletProvider === 'VNPay' ? 'selected' : '' ?>>VNPay</option>
              </select>
              <div class="field-error-msg<?= isset($fieldErrors['wallet_provider']) ? ' is-visible' : '' ?>" data-err-for="wallet_provider"><?= e($fieldErrors['wallet_provider'] ?? '') ?></div>
            </div>
            <div class="form-group">
              <label class="form-label" for="checkout-wallet-phone">Số điện thoại đăng ký ví</label>
              <input type="tel"
                     id="checkout-wallet-phone"
                     name="wallet_phone"
                     class="form-control mono-num<?= isset($fieldErrors['wallet_phone']) ? ' is-invalid' : '' ?>"
                     value="<?= e($formWalletPhone) ?>"
                     placeholder="Nhập số điện thoại 10 số (VD: 09xxxxxxxx)"
                     inputmode="numeric"
                     maxlength="10"
                     autocomplete="tel">
              <div class="field-error-msg<?= isset($fieldErrors['wallet_phone']) ? ' is-visible' : '' ?>" data-err-for="wallet_phone"><?= e($fieldErrors['wallet_phone'] ?? '') ?></div>
            </div>
          </div>
        </div>

        <!-- 3. QR Ngân hàng -->
        <div id="method-panel-qr_ngan_hang" style="<?= $selectedMethod === 'qr_ngan_hang' ? '' : 'display:none;' ?>">
          <div class="qr-bank-box">
            <div class="qr-bank-svg-card" aria-label="Mã VietQR thanh toán PRISM Music">
              <svg viewBox="0 0 120 120" xmlns="http://www.w3.org/2000/svg" role="img">
                <rect width="120" height="120" fill="#FFFFFF"/>
                <rect x="6" y="6" width="30" height="30" rx="2" fill="#0B0E11"/>
                <rect x="11" y="11" width="20" height="20" fill="#FFFFFF"/>
                <rect x="16" y="16" width="10" height="10" fill="#0B0E11"/>
                <rect x="84" y="6" width="30" height="30" rx="2" fill="#0B0E11"/>
                <rect x="89" y="11" width="20" height="20" fill="#FFFFFF"/>
                <rect x="94" y="16" width="10" height="10" fill="#0B0E11"/>
                <rect x="6" y="84" width="30" height="30" rx="2" fill="#0B0E11"/>
                <rect x="11" y="89" width="20" height="20" fill="#FFFFFF"/>
                <rect x="16" y="94" width="10" height="10" fill="#0B0E11"/>
                <rect x="42" y="8" width="6" height="6" fill="#0B0E11"/>
                <rect x="54" y="8" width="6" height="6" fill="#0B0E11"/>
                <rect x="66" y="8" width="12" height="6" fill="#0B0E11"/>
                <rect x="42" y="20" width="12" height="6" fill="#0B0E11"/>
                <rect x="60" y="20" width="6" height="12" fill="#0B0E11"/>
                <rect x="72" y="26" width="6" height="12" fill="#0B0E11"/>
                <rect x="8" y="42" width="12" height="6" fill="#0B0E11"/>
                <rect x="26" y="42" width="6" height="12" fill="#0B0E11"/>
                <rect x="8" y="54" width="6" height="12" fill="#0B0E11"/>
                <rect x="18" y="60" width="14" height="6" fill="#0B0E11"/>
                <rect x="8" y="72" width="18" height="6" fill="#0B0E11"/>
                <rect x="44" y="44" width="32" height="32" rx="6" fill="#0B0E11"/>
                <polygon points="60,50 70,68 50,68" fill="#B8FF00"/>
                <rect x="84" y="42" width="12" height="6" fill="#0B0E11"/>
                <rect x="102" y="42" width="12" height="6" fill="#0B0E11"/>
                <rect x="84" y="54" width="6" height="18" fill="#0B0E11"/>
                <rect x="96" y="54" width="18" height="6" fill="#0B0E11"/>
                <rect x="96" y="66" width="6" height="12" fill="#0B0E11"/>
                <rect x="108" y="66" width="6" height="18" fill="#0B0E11"/>
                <rect x="42" y="84" width="6" height="18" fill="#0B0E11"/>
                <rect x="54" y="84" width="18" height="6" fill="#0B0E11"/>
                <rect x="60" y="96" width="12" height="6" fill="#0B0E11"/>
                <rect x="48" y="108" width="18" height="6" fill="#0B0E11"/>
                <rect x="78" y="84" width="12" height="12" fill="#0B0E11"/>
                <rect x="96" y="90" width="6" height="12" fill="#0B0E11"/>
                <rect x="78" y="102" width="18" height="12" fill="#0B0E11"/>
                <rect x="102" y="102" width="12" height="12" fill="#0B0E11"/>
              </svg>
            </div>
            <div class="qr-bank-rows">
              <div style="font-weight:700;color:var(--accent-ink);font-size:14px;margin-bottom:2px;">Chuyển khoản nhanh VietQR 24/7</div>
              <div class="qr-bank-row"><span>Ngân hàng</span><strong>Vietcombank (VCB)</strong></div>
              <div class="qr-bank-row"><span>Số tài khoản</span><strong class="mono-num">1029 3847 56</strong></div>
              <div class="qr-bank-row"><span>Chủ tài khoản</span><strong>PRISM MUSIC JSC</strong></div>
              <div class="qr-bank-row"><span>Số tiền chính xác</span><strong class="mono-num" style="color:var(--accent-ink);"><?= e($formattedTotal) ?></strong></div>
              <div class="qr-bank-row"><span>Nội dung chuyển khoản</span><strong class="mono-num"><?= e($qrTransferRef) ?></strong></div>
            </div>
          </div>
          <label class="qr-confirm-label" for="checkout-qr-confirmed">
            <input type="checkbox" id="checkout-qr-confirmed" name="qr_confirmed" value="1" <?= isset($_POST['qr_confirmed']) ? 'checked' : '' ?>>
            <span>Tôi xác nhận đã chuyển khoản đúng số tiền <strong class="mono-num"><?= e($formattedTotal) ?></strong> với nội dung <strong class="mono-num"><?= e($qrTransferRef) ?></strong>.</span>
          </label>
          <div class="field-error-msg<?= isset($fieldErrors['qr_confirmed']) ? ' is-visible' : '' ?>" data-err-for="qr_confirmed"><?= e($fieldErrors['qr_confirmed'] ?? '') ?></div>
        </div>

        <div style="border-top:1px solid var(--border);padding-top:16px;margin-top:16px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:14px;">
          <label class="switch-row">
            <input type="checkbox" class="switch-input" name="tu_dong_gia_han" value="1" <?= $formAutoRenew ? 'checked' : '' ?>>
            <span>Tự động gia hạn chu kỳ tiếp theo</span>
          </label>
          <span style="font-size:12px;color:var(--text-muted);">Bạn có thể hủy gia hạn bất cứ lúc nào trong mục Gói dịch vụ</span>
        </div>
      </div>
    <?php endif; ?>
  </div>

  <!-- Hộp Tóm tắt đơn hàng (Proration / Quy đổi số dư) -->
  <aside class="card">
    <div style="font-size:16px;font-weight:700;">Gói <?= e($plan['ten_goi']) ?></div>
    <div style="font-size:12.5px;color:var(--text-secondary);margin-bottom:14px;">
      Chu kỳ chuẩn: <?= e(cycle_label($plan['chu_ky'], (int)$plan['so_chu_ky'])) ?> · Loại giao dịch: <strong><?= e(tx_type_label($summary['loai_giao_dich'])) ?></strong>
    </div>
    <div style="font-size:28px;font-weight:500;color:var(--accent-ink);margin-bottom:16px;" class="mono-num"><?= e($formattedTotal) ?></div>

    <?php if ($isTimeConversion): ?>
      <div class="summary-row">
        <span>Giá trị còn lại gói <?= e((string)$summary['old_plan_name']) ?> (<?= (int)$summary['remaining_days'] ?> ngày)</span>
        <span class="mono-num"><?= format_vnd($summary['remaining_value']) ?></span>
      </div>
      <div class="summary-row">
        <span>Đơn giá gói <?= e($plan['ten_goi']) ?></span>
        <span class="mono-num"><?= format_vnd($summary['base_price']) ?> / <?= (int)$summary['target_duration_days'] ?> ngày</span>
      </div>
      <div class="summary-row discount">
        <span>Quy đổi thành thời hạn sử dụng</span>
        <span class="mono-num"><?= (int)$summary['converted_days'] ?> ngày</span>
      </div>
      <div class="summary-row">
        <span>Ngày hết hạn mới</span>
        <span class="mono-num"><?= format_date($summary['projected_end_date']) ?></span>
      </div>
      <div class="summary-total">
        <span>Tổng thanh toán hôm nay</span>
        <span class="mono-num" style="color:var(--success-text);">0đ</span>
      </div>

      <button type="submit"
              id="checkout-submit-btn"
              class="btn btn-primary btn-block"
              style="margin-top:20px;">
        <?= prism_icon('check', 16) ?>
        <span id="checkout-submit-label">Xác nhận chuyển đổi sang gói <?= e($plan['ten_goi']) ?> (0đ)</span>
      </button>
      <div style="text-align:center;font-size:12px;color:var(--text-muted);margin-top:12px;">Phương thức ghi nhận: Quy đổi số dư · Kích hoạt ngay lập tức</div>
    <?php else: ?>
      <div class="summary-row">
        <span>Giá gói mới</span>
        <span class="mono-num"><?= format_vnd($summary['base_price']) ?></span>
      </div>
      <?php if ($summary['proration_credit'] > 0): ?>
        <div class="summary-row discount">
          <span>Khấu trừ <?= (int)$summary['remaining_days'] ?> ngày còn lại của gói <?= e((string)$summary['old_plan_name']) ?></span>
          <span class="mono-num">-<?= format_vnd($summary['proration_credit']) ?></span>
        </div>
      <?php endif; ?>
      <?php if ($summary['vat_percent'] > 0): ?>
        <div class="summary-row">
          <span>Tiền trước thuế</span>
          <span class="mono-num"><?= format_vnd($summary['tien_truoc_thue']) ?></span>
        </div>
        <div class="summary-row">
          <span>Thuế VAT (<?= e((string)$summary['vat_percent']) ?>%)</span>
          <span class="mono-num"><?= format_vnd($summary['tien_thue']) ?></span>
        </div>
      <?php endif; ?>
      <?php if (!empty($summary['projected_end_date'])): ?>
        <div class="summary-row">
          <span><?= $summary['purchase_mode'] === 'extend' ? 'Cộng dồn hiệu lực đến' : 'Hiệu lực sau kích hoạt' ?></span>
          <span class="mono-num"><?= format_date($summary['projected_end_date']) ?></span>
        </div>
      <?php endif; ?>
      <div class="summary-total">
        <span>Tổng cộng cần thanh toán</span>
        <span class="mono-num"><?= e($formattedTotal) ?></span>
      </div>

      <button type="submit"
              id="checkout-submit-btn"
              class="btn btn-primary btn-block"
              style="margin-top:20px;"
              <?= (!$summary['can_purchase'] && !$paymentModalData) ? 'disabled' : '' ?>>
        <?= prism_icon('check', 16) ?>
        <span id="checkout-submit-label"><?= $selectedMethod === 'qr_ngan_hang' ? 'Xác nhận đã chuyển khoản' : ('Thanh toán · ' . e($formattedTotal)) ?></span>
      </button>
      <div style="text-align:center;font-size:12px;color:var(--text-muted);margin-top:12px;">Hóa đơn điện tử sẽ được xuất tự động sau khi thanh toán thành công</div>
    <?php endif; ?>
  </aside>
</form>

<!-- Modal Thanh toán thành công -->
<?php if ($paymentModalData): ?>
<div id="payment-success-modal" class="modal-backdrop open">
  <div class="modal-box" style="text-align:center;max-width:440px;">
    <div class="modal-check-icon"><?= prism_icon('check', 24) ?></div>
    <h2 style="margin:0 0 8px;color:var(--text-primary);font-size:20px;font-weight:600;">Thanh toán thành công</h2>
    <p style="margin:0 0 16px;color:var(--text-secondary);font-size:13.5px;">Gói dịch vụ đã được kích hoạt cho tài khoản của bạn</p>
    <div style="background:var(--bg-elevated);border:1px solid var(--border);border-radius:var(--radius-md);padding:12px 16px;text-align:left;font-size:13px;color:var(--text-primary);margin-bottom:20px;display:flex;flex-direction:column;gap:6px;">
      <div>Gói kích hoạt: <strong style="color:var(--accent-ink);"><?= e($paymentModalData['ten_goi']) ?></strong></div>
      <div>Số tiền thanh toán: <strong class="mono-num"><?= format_vnd($paymentModalData['tong_tien']) ?></strong></div>
      <div>Hiệu lực đến: <strong class="mono-num"><?= format_date($paymentModalData['ngay_ket_thuc']) ?></strong></div>
      <div>Số hóa đơn: <strong class="mono-meta" style="color:var(--text-primary);"><?= e($paymentModalData['so_hoa_don']) ?></strong></div>
    </div>
    <div style="display:flex;flex-direction:column;gap:8px;">
      <a class="btn btn-primary btn-block" href="<?= e(url('customer/plans.php')) ?>">Hoàn tất</a>
      <a class="btn btn-secondary btn-block" href="<?= e(url('customer/invoice.php?id=' . (int)$paymentModalData['ma_hoa_don'])) ?>" target="_blank" data-no-pjax>Xem và tải hóa đơn PDF</a>
    </div>
  </div>
</div>
<?php endif; ?>

<?php render_customer_footer($ent); ?>
