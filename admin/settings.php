<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_admin.php';

$admin = require_role('quan_tri_vien');
ensureDailyBackup(db());

// Secure GET download of a .sql backup (Admin-only + strict basename & realpath validation)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['download_backup'])) {
    $requestedFile = (string)$_GET['download_backup'];
    $safePath = resolveDatabaseBackupPath($requestedFile);
    if ($safePath === null) {
        flash_set('error', 'Tệp sao lưu không tồn tại hoặc đường dẫn không hợp lệ.');
        redirect('admin/settings.php');
    }
    $downloadName = basename($safePath);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    header('Content-Length: ' . (string)filesize($safePath));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    readfile($safePath);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!prism_verify_csrf($_POST['csrf_token'] ?? null)) {
        flash_set('error', 'Phiên bảo mật (CSRF) không hợp lệ. Vui lòng thử lại.');
        redirect('admin/settings.php');
    }

    if ($action === 'save_config') {
        $siteName = trim((string)($_POST['ten_website'] ?? ''));
        $supportEmail = trim((string)($_POST['email_ho_tro'] ?? ''));
        $vatRaw = trim((string)($_POST['thue_vat_phan_tram'] ?? '0'));
        $remindRaw = trim((string)($_POST['so_ngay_nhac_han'] ?? '3'));
        $svDaysRaw = trim((string)($_POST['so_ngay_luu_anh_sv'] ?? '7'));
        $backupKeepRaw = trim((string)($_POST['so_ngay_giu_backup'] ?? '7'));

        if ($siteName === '') {
            flash_set('error', 'Tên nền tảng hiển thị không được để trống.');
            redirect('admin/settings.php');
        }
        if ($supportEmail === '' || !filter_var($supportEmail, FILTER_VALIDATE_EMAIL)) {
            flash_set('error', 'Địa chỉ email hỗ trợ khách hàng không hợp lệ.');
            redirect('admin/settings.php');
        }
        if (!is_numeric($vatRaw) || (float)$vatRaw < 0 || (float)$vatRaw > 50) {
            flash_set('error', 'Mức thuế VAT phải nằm trong khoảng 0% đến 50%.');
            redirect('admin/settings.php');
        }
        if (filter_var($remindRaw, FILTER_VALIDATE_INT) === false || (int)$remindRaw < 1 || (int)$remindRaw > 30) {
            flash_set('error', 'Số ngày nhắc hạn phải là số nguyên từ 1 đến 30.');
            redirect('admin/settings.php');
        }
        if (filter_var($svDaysRaw, FILTER_VALIDATE_INT) === false || (int)$svDaysRaw < 0 || (int)$svDaysRaw > 30) {
            flash_set('error', 'Số ngày lưu ảnh thẻ sinh viên phải là số nguyên từ 0 đến 30.');
            redirect('admin/settings.php');
        }
        if (filter_var($backupKeepRaw, FILTER_VALIDATE_INT) === false || (int)$backupKeepRaw < 3 || (int)$backupKeepRaw > 30) {
            flash_set('error', 'Số bản sao lưu CSDL giữ lại phải là số nguyên từ 3 đến 30.');
            redirect('admin/settings.php');
        }

        $updates = [
            'ten_website' => [$siteName, 'Tên nền tảng hiển thị trên toàn hệ thống'],
            'thue_vat_phan_tram' => [(string)(float)$vatRaw, 'Mức thuế giá trị gia tăng (%) áp dụng khi xuất hóa đơn'],
            'so_ngay_nhac_han' => [(string)(int)$remindRaw, 'Số ngày gửi thông báo nhắc trước khi gói hết hạn'],
            'email_ho_tro' => [$supportEmail, 'Email hỗ trợ khách hàng hiển thị trên hóa đơn'],
            'so_ngay_luu_anh_sv' => [(string)(int)$svDaysRaw, 'Số ngày lưu ảnh thẻ sinh viên sau khi duyệt/từ chối trước khi tự động xóa vĩnh viễn (0-30 ngày)'],
            'so_ngay_giu_backup' => [(string)(int)$backupKeepRaw, 'Số bản sao lưu CSDL tự động giữ lại gần nhất (3-30 bản)'],
        ];

        $upsertStmt = db()->prepare(
            'INSERT INTO cau_hinh_he_thong (khoa_cau_hinh, gia_tri, mo_ta)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE gia_tri = VALUES(gia_tri)'
        );
        foreach ($updates as $k => [$val, $desc]) {
            $upsertStmt->execute([$k, $val, $desc]);
        }

        flash_set('success', 'Đã lưu cấu hình hệ thống thành công. Các tham số VAT, nhắc hạn, lưu ảnh thẻ SV và xoay vòng sao lưu đã có hiệu lực ngay.');
        redirect('admin/settings.php');
    }

    if ($action === 'run_backup_now') {
        $res = runDatabaseBackup(db(), 'manual');
        if (!empty($res['ok'])) {
            $msg = 'Đã sao lưu CSDL thành công: ' . $res['filename'] . ' (' . $res['size_fmt'] . ').';
            if ((int)($res['rotated'] ?? 0) > 0) {
                $msg .= ' Tự động xoay vòng xóa ' . (int)$res['rotated'] . ' bản cũ.';
            }
            flash_set('success', $msg);
        } else {
            flash_set('error', (string)($res['error'] ?? 'Không thể thực hiện sao lưu CSDL.'));
        }
        redirect('admin/settings.php');
    }

    if ($action === 'cleanup_sv_images_now') {
        $cleanRes = cleanupExpiredStudentCardImages(db());
        if ((int)$cleanRes['cleaned_records'] > 0) {
            flash_set(
                'success',
                sprintf(
                    'Đã tự động xóa ảnh thẻ sinh viên bảo mật cho %d hồ sơ quá hạn %d ngày (%d tệp vật lý đã xóa vĩnh viễn).',
                    (int)$cleanRes['cleaned_records'],
                    (int)$cleanRes['retention_days'],
                    (int)$cleanRes['deleted_files']
                )
            );
        } else {
            flash_set('info', sprintf('Không có ảnh thẻ sinh viên nào quá hạn lưu trữ %d ngày cần dọn ở thời điểm hiện tại.', (int)$cleanRes['retention_days']));
        }
        redirect('admin/settings.php');
    }

    if ($action === 'delete_backup') {
        $filename = (string)($_POST['filename'] ?? '');
        $delRes = deleteDatabaseBackup($filename);
        if (!empty($delRes['ok'])) {
            flash_set('success', 'Đã xóa tệp sao lưu ' . $delRes['filename'] . '.');
        } else {
            flash_set('error', (string)($delRes['error'] ?? 'Không thể xóa tệp sao lưu.'));
        }
        redirect('admin/settings.php');
    }
}

render_admin_header('Cấu hình hệ thống', 'settings');
$configs = db()->query('SELECT * FROM cau_hinh_he_thong ORDER BY ma_cau_hinh ASC')->fetchAll();
$cfgMap = [];
foreach ($configs as $c) {
    $cfgMap[$c['khoa_cau_hinh']] = $c;
}

$csrfToken = prism_csrf_token();
$svRetentionDays = max(0, min(30, (int)($cfgMap['so_ngay_luu_anh_sv']['gia_tri'] ?? '7')));
$backupKeepCount = max(3, min(30, (int)($cfgMap['so_ngay_giu_backup']['gia_tri'] ?? '7')));

$backups = listDatabaseBackups();
$todayStr = date('Y-m-d');
$hasBackupToday = false;
foreach ($backups as $b) {
    if ($b['date'] === $todayStr && $b['size'] > 0) {
        $hasBackupToday = true;
        break;
    }
}
$latestBackup = $backups[0] ?? null;

$svOverdueSql = $svRetentionDays === 0
    ? "SELECT COUNT(*) FROM xac_minh_sv WHERE trang_thai IN ('da_duyet','tu_choi','het_han') AND url_the_sv IS NOT NULL AND TRIM(url_the_sv) <> '' AND ngay_duyet IS NOT NULL"
    : "SELECT COUNT(*) FROM xac_minh_sv WHERE trang_thai IN ('da_duyet','tu_choi','het_han') AND url_the_sv IS NOT NULL AND TRIM(url_the_sv) <> '' AND ngay_duyet IS NOT NULL AND ngay_duyet <= DATE_SUB(NOW(), INTERVAL {$svRetentionDays} DAY)";
$svOverdueCount = (int)db()->query($svOverdueSql)->fetchColumn();
?>

<div class="grid-2 grid-stretch" style="margin-bottom:20px;">
  <!-- Card 1: Giao diện hiển thị (Chế độ Sáng / Tối) -->
  <section class="panel" style="margin-bottom:0;height:100%;display:flex;flex-direction:column;justify-content:space-between;gap:20px;">
    <div>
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
    </div>
  </section>

  <!-- Card 2: Tham số vận hành hệ thống -->
  <section class="panel" style="margin-bottom:0;height:100%;">
    <div class="panel-header">
      <div>
        <h2 class="panel-title">Tham số vận hành hệ thống</h2>
        <div class="panel-sub">Áp dụng trực tiếp cho thuế VAT, lịch nhắc hạn, bảo vệ ảnh thẻ SV và xoay vòng sao lưu CSDL</div>
      </div>
    </div>

    <form method="post">
      <input type="hidden" name="action" value="save_config">
      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
      <div class="form-group">
        <label class="form-label">Tên nền tảng hiển thị</label>
        <input type="text" name="ten_website" class="form-control" value="<?= e($cfgMap['ten_website']['gia_tri'] ?? 'PRISM Music') ?>" required>
      </div>
      <div class="form-row-2">
        <div class="form-group">
          <label class="form-label">Mức thuế VAT áp dụng (%)</label>
          <input type="number" name="thue_vat_phan_tram" class="form-control mono-num" min="0" max="50" step="0.5" value="<?= e($cfgMap['thue_vat_phan_tram']['gia_tri'] ?? '0') ?>" required>
        </div>
        <div class="form-group">
          <label class="form-label">Số ngày gửi nhắc trước khi hết hạn</label>
          <input type="number" name="so_ngay_nhac_han" class="form-control mono-num" min="1" max="30" step="1" value="<?= e($cfgMap['so_ngay_nhac_han']['gia_tri'] ?? '3') ?>" required>
        </div>
      </div>
      <div class="form-row-2">
        <div class="form-group">
          <label class="form-label">Lưu ảnh thẻ SV sau xét duyệt (ngày)</label>
          <input type="number" name="so_ngay_luu_anh_sv" class="form-control mono-num" min="0" max="30" step="1" value="<?= e((string)$svRetentionDays) ?>" required>
        </div>
        <div class="form-group">
          <label class="form-label">Số bản sao lưu CSDL giữ lại (bản)</label>
          <input type="number" name="so_ngay_giu_backup" class="form-control mono-num" min="3" max="30" step="1" value="<?= e((string)$backupKeepCount) ?>" required>
        </div>
      </div>
      <div class="form-group">
        <label class="form-label">Email hỗ trợ khách hàng</label>
        <input type="email" name="email_ho_tro" class="form-control" value="<?= e($cfgMap['email_ho_tro']['gia_tri'] ?? 'support@prismmusic.vn') ?>" required>
      </div>
      <button type="submit" class="btn btn-primary">Lưu cấu hình hệ thống</button>
    </form>
  </section>
</div>

<!-- Card 3: Sao lưu CSDL tự động & Bảo vệ dữ liệu -->
<section class="panel">
  <div class="panel-header" style="flex-wrap:wrap;gap:12px;">
    <div>
      <h2 class="panel-title">Sao lưu CSDL tự động &amp; Bảo vệ dữ liệu</h2>
      <div class="panel-sub">Tự động sao lưu toàn bộ cơ sở dữ liệu hằng ngày (lưu trong thư mục bảo vệ <code>backups/</code>) và tự động xóa ảnh thẻ sinh viên quá hạn lưu trữ</div>
    </div>
    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
      <form method="post" style="margin:0;">
        <input type="hidden" name="action" value="run_backup_now">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <button type="submit" class="btn btn-primary btn-sm"><?= prism_icon('download', 14) ?> Sao lưu ngay</button>
      </form>
      <form method="post" style="margin:0;"
            data-confirm="Dọn ảnh thẻ SV quá hạn|Xóa vĩnh viễn ảnh thẻ sinh viên của các hồ sơ đã duyệt/từ chối/hết hạn quá <?= $svRetentionDays ?> ngày (giữ nguyên toàn bộ thông tin và trạng thái duyệt). Tiếp tục?|Dọn ảnh ngay|danger">
        <input type="hidden" name="action" value="cleanup_sv_images_now">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <button type="submit" class="btn btn-secondary btn-sm"><?= prism_icon('trash', 14) ?> Dọn ảnh thẻ SV quá hạn ngay</button>
      </form>
    </div>
  </div>

  <div class="backup-status-grid">
    <div class="backup-status-box">
      <div class="backup-status-label">Trạng thái hôm nay (<?= e(date('d/m/Y')) ?>)</div>
      <div class="backup-status-val">
        <?php if ($hasBackupToday): ?>
          <span class="badge badge-success">Đã sao lưu hôm nay</span>
        <?php else: ?>
          <span class="badge badge-warning">Chưa có bản hôm nay</span>
        <?php endif; ?>
      </div>
      <div class="backup-status-sub">Hiện có <strong class="mono-num"><?= count($backups) ?></strong> / <?= $backupKeepCount ?> tệp sao lưu</div>
    </div>

    <div class="backup-status-box">
      <div class="backup-status-label">Bản sao lưu gần nhất</div>
      <div class="backup-status-val mono-num"><?= $latestBackup ? e($latestBackup['created_fmt']) : 'Chưa có' ?></div>
      <div class="backup-status-sub">
        <?php if ($latestBackup): ?>
          <?= e($latestBackup['trigger_label']) ?> · <strong class="mono-num"><?= e($latestBackup['size_fmt']) ?></strong>
        <?php else: ?>
          Bấm "Sao lưu ngay" để khởi tạo bản đầu tiên
        <?php endif; ?>
      </div>
    </div>

    <div class="backup-status-box">
      <div class="backup-status-label">Lịch chạy tự động</div>
      <div class="backup-status-val">02:00 hằng ngày</div>
      <div class="backup-status-sub">Cài Task Scheduler qua <code>scripts/setup_daily_backup.bat</code></div>
    </div>

    <div class="backup-status-box">
      <div class="backup-status-label">Bảo vệ ảnh thẻ sinh viên</div>
      <div class="backup-status-val">Tự xóa sau <span class="mono-num"><?= $svRetentionDays ?></span> ngày</div>
      <div class="backup-status-sub">
        <?php if ($svOverdueCount > 0): ?>
          <span style="color:var(--warning-text);font-weight:600;"><?= $svOverdueCount ?> hồ sơ có ảnh đã quá hạn</span>
        <?php else: ?>
          Không có ảnh thẻ SV quá hạn tồn đọng
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="table-scroll">
    <?php if (empty($backups)): ?>
      <?= render_empty_state('Chưa có tệp sao lưu nào', 'Bấm "Sao lưu ngay" để tạo bản sao lưu SQL đầu tiên cho hệ thống.') ?>
    <?php else: ?>
      <table class="light-table">
        <thead>
          <tr>
            <th>Tên tệp sao lưu</th>
            <th>Phân loại</th>
            <th>Thời gian tạo</th>
            <th>Dung lượng</th>
            <th style="text-align:right;">Thao tác</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($backups as $b): ?>
            <tr>
              <td><code class="backup-file-code"><?= e($b['filename']) ?></code></td>
              <td>
                <span class="badge <?= $b['trigger'] === 'auto' ? 'badge-info' : 'badge-muted' ?>"><?= e($b['trigger_label']) ?></span>
              </td>
              <td class="mono-num" style="font-size:13px;color:var(--text-secondary);"><?= e($b['created_fmt']) ?></td>
              <td class="mono-num" style="font-size:13px;font-weight:600;"><?= e($b['size_fmt']) ?></td>
              <td style="text-align:right;white-space:nowrap;">
                <div style="display:inline-flex;align-items:center;justify-content:flex-end;gap:6px;">
                  <a class="btn btn-outline btn-sm"
                     href="<?= e(url('admin/settings.php?download_backup=' . urlencode($b['filename']))) ?>"
                     data-no-pjax><?= prism_icon('download', 13) ?> Tải .sql</a>
                  <form method="post" style="margin:0;"
                        data-confirm="Xóa tệp sao lưu|Bạn chắc chắn muốn xóa vĩnh viễn tệp <?= e($b['filename']) ?> khỏi máy chủ?|Xóa tệp|danger">
                    <input type="hidden" name="action" value="delete_backup">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="filename" value="<?= e($b['filename']) ?>">
                    <button type="submit" class="btn btn-danger btn-sm"><?= prism_icon('trash', 13) ?> Xóa</button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
</section>

<?php render_admin_footer(); ?>
