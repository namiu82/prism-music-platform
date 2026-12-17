<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_provider.php';

$provider = require_role('nha_cung_cap');
$providerId = (int)$provider['ma_nguoi_dung'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'update_profile') {
        $hoTen = trim((string)($_POST['ho_ten'] ?? ''));
        $phone = trim((string)($_POST['so_dien_thoai'] ?? ''));
        $dob = trim((string)($_POST['ngay_sinh'] ?? ''));
        $avatarPath = $provider['url_anh_dai_dien'] ?? null;

        if (!empty($_FILES['avatar']['name'])) {
            $up = handle_file_upload($_FILES['avatar'], 'avatars', ['jpg', 'jpeg', 'png', 'webp', 'svg'], 15728640);
            if (!$up['ok']) {
                flash_set('error', $up['error']);
                redirect('provider/settings.php');
            }
            $avatarPath = $up['path'];
        }

        if ($hoTen === '') {
            flash_set('error', 'Tên đơn vị / Nhà cung cấp không được để trống.');
        } else {
            db()->prepare('UPDATE nguoi_dung SET ho_ten=?, so_dien_thoai=?, ngay_sinh=?, url_anh_dai_dien=? WHERE ma_nguoi_dung=?')
                ->execute([$hoTen, $phone !== '' ? $phone : null, $dob !== '' ? $dob : null, $avatarPath, $providerId]);
            current_user(true);
            flash_set('success', 'Đã cập nhật thông tin tài khoản Nhà cung cấp.');
        }
        redirect('provider/settings.php');
    } elseif ($action === 'change_password') {
        $cur = (string)($_POST['mat_khau_cu'] ?? '');
        $new = (string)($_POST['mat_khau_moi'] ?? '');
        $conf = (string)($_POST['xac_nhan_mk'] ?? '');
        $pwdErr = validate_strong_password($new);

        $hashStmt = db()->prepare('SELECT mat_khau_bam FROM nguoi_dung WHERE ma_nguoi_dung = ? LIMIT 1');
        $hashStmt->execute([$providerId]);
        $currentHash = (string)($hashStmt->fetchColumn() ?: '');

        if ($cur === '' || $currentHash === '' || !password_verify($cur, $currentHash)) {
            flash_set('error', 'Mật khẩu hiện tại không chính xác.');
        } elseif ($pwdErr !== null) {
            flash_set('error', $pwdErr);
        } elseif (password_verify($new, $currentHash)) {
            flash_set('error', 'Mật khẩu mới không được trùng với mật khẩu hiện tại.');
        } elseif ($new !== $conf) {
            flash_set('error', 'Mật khẩu xác nhận không trùng khớp.');
        } else {
            $newHash = password_hash($new, PASSWORD_BCRYPT);
            $updStmt = db()->prepare('UPDATE nguoi_dung SET mat_khau_bam = ? WHERE ma_nguoi_dung = ?');
            $ok = $updStmt->execute([$newHash, $providerId]);
            if ($ok && $updStmt->rowCount() > 0) {
                current_user(true);
                flash_set('success', 'Đã cập nhật mật khẩu thành công. Lần đăng nhập tới hãy dùng mật khẩu mới.');
            } else {
                flash_set('error', 'Không thể cập nhật mật khẩu vào cơ sở dữ liệu. Vui lòng thử lại.');
            }
        }
        redirect('provider/settings.php');
    }
}

$provider = render_provider_header('Cài đặt tài khoản', 'settings');

// Fetch active copyright contract for partner security status card
$contractStmt = db()->prepare(
    "SELECT so_hop_dong, don_gia_luot_nghe, ngay_ket_thuc, trang_thai
     FROM hop_dong_ban_quyen
     WHERE ma_nha_cung_cap = ?
     ORDER BY FIELD(trang_thai, 'hieu_luc', 'het_han', 'cham_dut'), ma_hop_dong DESC
     LIMIT 1"
);
$contractStmt->execute([$providerId]);
$activeContract = $contractStmt->fetch() ?: null;
?>

<!-- Giao diện hiển thị (Chế độ Sáng / Tối) -->
<section class="panel" id="giao-dien">
  <div class="panel-header">
    <div>
      <h2 class="panel-title">Giao diện hiển thị (Chế độ Sáng / Tối)</h2>
      <div class="panel-sub">Chọn giao diện sáng hoặc tối cho tài khoản của bạn</div>
    </div>
  </div>
  <div class="theme-picker-grid">
    <button type="button" class="theme-option-card" data-theme-choice="dark" aria-pressed="true">
      <div class="theme-preview-mock mock-dark" aria-hidden="true">
        <div class="mock-sb">
          <span class="act" style="width:76%;"></span>
          <span style="width:62%;"></span>
          <span style="width:70%;"></span>
          <span style="width:52%;"></span>
        </div>
        <div class="mock-body">
          <div class="mock-bar"></div>
          <div class="mock-cards">
            <div class="mock-card"></div>
            <div class="mock-card"></div>
          </div>
        </div>
      </div>
      <div class="theme-option-head">
        <span class="theme-option-title">Chế độ Tối (Mặc định)</span>
        <span class="theme-option-check"><?= prism_icon('check', 12) ?></span>
      </div>
      <div class="theme-option-desc">Nền than chì chiều sâu dịu mắt, mặc định cho PRISM.</div>
    </button>

    <button type="button" class="theme-option-card" data-theme-choice="light" aria-pressed="false">
      <div class="theme-preview-mock mock-light" aria-hidden="true">
        <div class="mock-sb">
          <span class="act" style="width:76%;"></span>
          <span style="width:62%;"></span>
          <span style="width:70%;"></span>
          <span style="width:52%;"></span>
        </div>
        <div class="mock-body">
          <div class="mock-bar"></div>
          <div class="mock-cards">
            <div class="mock-card"></div>
            <div class="mock-card"></div>
          </div>
        </div>
      </div>
      <div class="theme-option-head">
        <span class="theme-option-title">Chế độ Sáng (Dịu mắt)</span>
        <span class="theme-option-check"><?= prism_icon('check', 12) ?></span>
      </div>
      <div class="theme-option-desc">Tông xám đá nhẹ không chói gắt khi làm việc ban ngày.</div>
    </button>
  </div>
</section>

<!-- 2 cột cân bằng chiều cao: Thông tin Nhà cung cấp & Đổi mật khẩu -->
<div class="two-col-grid grid-stretch">
  <section class="panel" style="margin-bottom:0;height:100%;">
    <div class="panel-header">
      <div>
        <h2 class="panel-title">Thông tin Nhà cung cấp</h2>
        <div class="panel-sub">Cập nhật tên đơn vị, thông tin liên hệ và logo đại diện</div>
      </div>
    </div>
    <form id="provider-profile-form" method="post" action="<?= e(url('provider/settings.php')) ?>" enctype="multipart/form-data" autocomplete="off" style="display:flex;flex-direction:column;flex:1;justify-content:space-between;">
      <div>
        <input type="hidden" name="action" value="update_profile">
        <div class="form-row-2">
          <div class="form-group">
            <label class="form-label">Tên đăng nhập</label>
            <input type="text" class="form-control" value="<?= e($provider['ten_dang_nhap']) ?>" autocomplete="off" disabled>
          </div>
          <div class="form-group">
            <label class="form-label">Email</label>
            <input type="email" class="form-control" value="<?= e($provider['email']) ?>" autocomplete="off" disabled>
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">Tên đơn vị / Nhà cung cấp</label>
          <input type="text" name="ho_ten" class="form-control" value="<?= e($provider['ho_ten']) ?>" autocomplete="organization" required>
        </div>
        <div class="form-row-2">
          <div class="form-group">
            <label class="form-label">Số điện thoại</label>
            <input type="text" name="so_dien_thoai" class="form-control" value="<?= e($provider['so_dien_thoai'] ?? '') ?>" autocomplete="tel">
          </div>
          <div class="form-group">
            <label class="form-label">Ngày thành lập / sinh</label>
            <input type="date" name="ngay_sinh" class="form-control" value="<?= e($provider['ngay_sinh'] ?? '') ?>" autocomplete="bday">
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">Logo / Ảnh đại diện đơn vị</label>
          <label class="upload-box">
            <input type="file" name="avatar" accept=".jpg,.jpeg,.png,.webp,.svg">
            <div class="upload-box-preview">
              <?php if (!empty($provider['url_anh_dai_dien'])): ?>
                <img src="<?= e(asset_url($provider['url_anh_dai_dien'])) ?>" alt="Logo đơn vị">
              <?php else: ?>
                <?= prism_icon('user', 18) ?>
              <?php endif; ?>
            </div>
            <div class="upload-box-info">
              <div class="upload-box-title">Chọn logo hoặc ảnh đại diện mới</div>
              <div class="upload-box-sub">JPG, PNG, WEBP, SVG · Tối đa 15 MB · Hiển thị trên thanh Topbar</div>
            </div>
          </label>
        </div>
      </div>
      <div style="margin-top:4px;">
        <button type="submit" class="btn btn-primary btn-sm">Lưu thay đổi</button>
      </div>
    </form>
  </section>

  <section class="panel" style="margin-bottom:0;height:100%;">
    <div class="panel-header">
      <div>
        <h2 class="panel-title">Đổi mật khẩu</h2>
        <div class="panel-sub">Bảo vệ tài khoản đối tác với mật khẩu tối thiểu 8 ký tự, gồm cả chữ và số</div>
      </div>
      <?php if ($activeContract): ?>
        <span class="badge <?= $activeContract['trang_thai'] === 'hieu_luc' ? 'badge-lime' : 'badge-muted' ?> mono-num"><?= e($activeContract['so_hop_dong']) ?></span>
      <?php else: ?>
        <span class="badge badge-muted">Đối tác</span>
      <?php endif; ?>
    </div>
    <form id="provider-password-form" method="post" action="<?= e(url('provider/settings.php')) ?>" style="display:flex;flex-direction:column;flex:1;justify-content:space-between;">
      <div>
        <input type="hidden" name="action" value="change_password">
        <div class="form-group">
          <label class="form-label" for="prov-cur-pwd">Mật khẩu hiện tại</label>
          <?= render_password_input('mat_khau_cu', [
              'id' => 'prov-cur-pwd',
              'autocomplete' => 'current-password',
              'placeholder' => 'Nhập mật khẩu hiện tại',
          ]) ?>
        </div>
        <div class="form-group">
          <label class="form-label" for="prov-new-pwd">Mật khẩu mới</label>
          <?= render_password_input('mat_khau_moi', [
              'id' => 'prov-new-pwd',
              'autocomplete' => 'new-password',
              'minlength' => 8,
              'pattern' => '(?=.*[A-Za-z])(?=.*\d).{8,}',
              'title' => 'Mật khẩu phải có tối thiểu 8 ký tự, gồm cả chữ cái và chữ số.',
              'placeholder' => 'Tối thiểu 8 ký tự, gồm cả chữ và số',
              'strength_id' => 'prov-pwd-meter',
          ]) ?>
          <?= render_password_strength_meter('prov-pwd-meter') ?>
        </div>
        <div class="form-group">
          <label class="form-label" for="prov-confirm-pwd">Xác nhận mật khẩu mới</label>
          <?= render_password_input('xac_nhan_mk', [
              'id' => 'prov-confirm-pwd',
              'autocomplete' => 'new-password',
              'minlength' => 8,
              'placeholder' => 'Nhập lại mật khẩu mới',
              'confirm_for' => 'prov-new-pwd',
          ]) ?>
          <?= render_password_match_status('prov-new-pwd') ?>
        </div>
      </div>
      <div style="margin-top:4px;">
        <button type="submit" class="btn btn-primary btn-sm">Cập nhật mật khẩu</button>
      </div>
    </form>
  </section>
</div>

<?php render_provider_footer(); ?>
