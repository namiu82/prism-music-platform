<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_admin.php';

$admin = require_role('quan_tri_vien');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'save_plan') {
        $id = (int)($_POST['ma_goi'] ?? 0);
        $ten = trim((string)($_POST['ten_goi'] ?? ''));
        $loai = (string)($_POST['loai_goi'] ?? 'cao_cap');
        $moTa = trim((string)($_POST['mo_ta'] ?? ''));
        $gia = max(0.0, (float)($_POST['gia'] ?? 0));
        $chuKy = (string)($_POST['chu_ky'] ?? 'thang');
        $soChuKy = max(1, (int)($_POST['so_chu_ky'] ?? 1));
        $chatLuong = ((int)($_POST['chat_luong'] ?? 320)) === 128 ? 128 : 320;
        $gioiHanSkip = null;
        $coQuangCao = isset($_POST['co_quang_cao']) ? 1 : 0;
        $taiOffline = isset($_POST['tai_ngoai_tuyen']) ? 1 : 0;
        $soTv = max(1, (int)($_POST['so_thanh_vien_toi_da'] ?? 1));
        $yeuCauXm = isset($_POST['yeu_cau_xac_minh']) ? 1 : 0;
        $thangXmRaw = trim((string)($_POST['so_thang_hieu_luc_xac_minh'] ?? '12'));
        $thangXm = $yeuCauXm ? max(1, (int)$thangXmRaw) : null;
        $trangThai = ($_POST['trang_thai'] ?? 'dang_ban') === 'ngung_ban' ? 'ngung_ban' : 'dang_ban';

        // Protect default Free plan from ever being disabled
        if ($id > 0) {
            $curPlanStmt = db()->prepare('SELECT loai_goi FROM goi_dich_vu WHERE ma_goi = ? LIMIT 1');
            $curPlanStmt->execute([$id]);
            $curLoai = (string)($curPlanStmt->fetchColumn() ?: '');
            if ($curLoai === 'mien_phi') {
                $loai = 'mien_phi';
                $trangThai = 'dang_ban';
            }
        } elseif ($loai === 'mien_phi') {
            $trangThai = 'dang_ban';
        }

        if ($ten === '') {
            flash_set('error', 'Tên gói dịch vụ không được để trống.');
        } elseif ($id > 0) {
            db()->prepare(
                'UPDATE goi_dich_vu
                 SET ten_goi=?, loai_goi=?, mo_ta=?, gia=?, chu_ky=?, so_chu_ky=?, chat_luong=?,
                     gioi_han_skip=?, co_quang_cao=?, tai_ngoai_tuyen=?, so_thanh_vien_toi_da=?,
                     yeu_cau_xac_minh=?, so_thang_hieu_luc_xac_minh=?, trang_thai=?
                 WHERE ma_goi=?'
            )->execute([$ten, $loai, $moTa, $gia, $chuKy, $soChuKy, $chatLuong, $gioiHanSkip, $coQuangCao, $taiOffline, $soTv, $yeuCauXm, $thangXm, $trangThai, $id]);
            flash_set('success', 'Đã cập nhật gói dịch vụ "' . $ten . '".');
        } else {
            db()->prepare(
                'INSERT INTO goi_dich_vu
                 (ten_goi, loai_goi, mo_ta, gia, don_vi_tien_te, chu_ky, so_chu_ky, chat_luong,
                  gioi_han_skip, co_quang_cao, tai_ngoai_tuyen, so_thanh_vien_toi_da,
                  yeu_cau_xac_minh, so_thang_hieu_luc_xac_minh, trang_thai)
                 VALUES (?, ?, ?, ?, \'VND\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$ten, $loai, $moTa, $gia, $chuKy, $soChuKy, $chatLuong, $gioiHanSkip, $coQuangCao, $taiOffline, $soTv, $yeuCauXm, $thangXm, $trangThai]);
            flash_set('success', 'Đã tạo gói dịch vụ mới "' . $ten . '".');
        }
        redirect('admin/plans.php');
    } elseif ($action === 'toggle_status') {
        $id = (int)($_POST['ma_goi'] ?? 0);
        $chkStmt = db()->prepare('SELECT loai_goi, ten_goi FROM goi_dich_vu WHERE ma_goi = ? LIMIT 1');
        $chkStmt->execute([$id]);
        $targetPlan = $chkStmt->fetch();
        if (!$targetPlan) {
            flash_set('error', 'Không tìm thấy gói dịch vụ.');
        } elseif ($targetPlan['loai_goi'] === 'mien_phi') {
            flash_set('error', 'Không thể ngừng bán gói Miễn phí mặc định của hệ thống.');
        } else {
            db()->prepare("UPDATE goi_dich_vu SET trang_thai = IF(trang_thai='dang_ban','ngung_ban','dang_ban') WHERE ma_goi = ?")->execute([$id]);
            flash_set('info', 'Đã thay đổi trạng thái bán của gói "' . $targetPlan['ten_goi'] . '".');
        }
        redirect('admin/plans.php');
    }
}

$q = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));

render_admin_header('Quản lý gói dịch vụ', 'plans');

// 4 Real KPIs
$totalSubs = (int)db()->query('SELECT COUNT(*) FROM dang_ky')->fetchColumn();
$grossRev = (float)db()->query("SELECT COALESCE(SUM(so_tien),0) FROM giao_dich WHERE trang_thai='thanh_cong' AND loai_giao_dich<>'hoan_tien'")->fetchColumn();
$refundRev = (float)db()->query("SELECT COALESCE(SUM(so_tien),0) FROM giao_dich WHERE trang_thai='thanh_cong' AND loai_giao_dich='hoan_tien'")->fetchColumn();
$netRev = max(0.0, $grossRev - $refundRev);
$activeSubs = (int)db()->query("SELECT COUNT(*) FROM dang_ky WHERE trang_thai IN ('dang_hoat_dong','sap_het_han')")->fetchColumn();
$totalCustomers = max(1, (int)db()->query("SELECT COUNT(*) FROM nguoi_dung nd JOIN vai_tro vt ON vt.ma_vai_tro=nd.ma_vai_tro WHERE vt.ten_vai_tro='khach_hang'")->fetchColumn());
$paidCustomers = (int)db()->query(
    "SELECT COUNT(DISTINCT dk.ma_nguoi_dung)
     FROM dang_ky dk JOIN goi_dich_vu gd ON gd.ma_goi = dk.ma_goi
     WHERE gd.loai_goi <> 'mien_phi' AND dk.trang_thai IN ('dang_hoat_dong','sap_het_han')"
)->fetchColumn();
$conversionRate = round(($paidCustomers / $totalCustomers) * 100, 1);

$where = ['1=1'];
$params = [];
if ($q !== '') {
    $where[] = '(gd.ten_goi LIKE ? OR COALESCE(gd.mo_ta, \'\') LIKE ?)';
    $params[] = '%' . $q . '%';
    $params[] = '%' . $q . '%';
}
if ($statusFilter !== '') {
    $where[] = 'gd.trang_thai = ?';
    $params[] = $statusFilter;
}
$pStmt = db()->prepare(
    "SELECT gd.*,
            (SELECT COUNT(*) FROM dang_ky dk WHERE dk.ma_goi = gd.ma_goi AND dk.trang_thai IN ('dang_hoat_dong','sap_het_han')) AS dang_su_dung,
            (SELECT COUNT(*) FROM dang_ky dk WHERE dk.ma_goi = gd.ma_goi) AS tong_luot_dk
     FROM goi_dich_vu gd
     WHERE " . implode(' AND ', $where) . "
     ORDER BY FIELD(gd.loai_goi, 'mien_phi', 'cao_cap', 'gia_dinh', 'sinh_vien'), gd.gia ASC"
);
$pStmt->execute($params);
$plans = $pStmt->fetchAll();

$planTypeLabels = ['mien_phi' => 'Miễn phí', 'cao_cap' => 'Cao Cấp', 'gia_dinh' => 'Gia đình', 'sinh_vien' => 'Sinh viên'];
?>

<div class="kpi-grid">
  <div class="kpi-card">
    <div class="kpi-label">Tổng lượt đăng ký</div>
    <div class="kpi-value"><?= number_format($totalSubs, 0, ',', '.') ?></div>
    <div class="kpi-sub"><span class="kpi-delta-up">↑</span> Toàn bộ lịch sử thuê bao</div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Doanh thu ròng</div>
    <div class="kpi-value"><?= format_vnd($netRev) ?></div>
    <div class="kpi-sub"><span class="kpi-delta-up">↑</span> Sau khấu trừ hoàn tiền</div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Gói đang hoạt động</div>
    <div class="kpi-value"><?= number_format($activeSubs, 0, ',', '.') ?></div>
    <div class="kpi-sub"><span class="kpi-delta-up"><?= $paidCustomers ?></span> thuê bao trả phí</div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Tỷ lệ chuyển đổi</div>
    <div class="kpi-value"><?= number_format($conversionRate, 1, ',', '.') ?>%</div>
    <div class="kpi-sub"><span class="kpi-delta-up">↑</span> Khách Miễn phí → Trả phí</div>
  </div>
</div>

<!-- List-First Table + Toolbar -->
<section class="panel">
  <div class="table-toolbar">
    <form method="get" class="toolbar-filters">
      <div class="search-box">
        <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
        <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm theo tên gói, mô tả...">
        <?php if ($q !== ''): ?>
          <a class="search-clear-btn" href="<?= e(url('admin/plans.php' . ($statusFilter !== '' ? '?status=' . urlencode($statusFilter) : ''))) ?>" title="Xóa từ khóa">×</a>
        <?php endif; ?>
      </div>
      <select name="status" class="form-control" style="width:auto;min-width:160px;" onchange="PRISMApp.submitForm(this.form)">
        <option value="">Tất cả trạng thái</option>
        <option value="dang_ban" <?= $statusFilter === 'dang_ban' ? 'selected' : '' ?>>Đang bán</option>
        <option value="ngung_ban" <?= $statusFilter === 'ngung_ban' ? 'selected' : '' ?>>Ngừng bán</option>
      </select>
    </form>
    <div class="toolbar-actions">
      <button type="button" class="btn btn-primary" onclick="openPlanDrawer(null)">+ Tạo gói mới</button>
    </div>
  </div>

  <?php if ($q !== '' || $statusFilter !== ''): ?>
    <div class="filter-result-bar">
      <span>Đang hiển thị <strong><?= count($plans) ?></strong> gói dịch vụ<?= $q !== '' ? ' cho "' . e($q) . '"' : '' ?></span>
      <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/plans.php')) ?>">Xóa bộ lọc</a>
    </div>
  <?php endif; ?>

  <div class="table-scroll">
    <?php if (empty($plans)): ?>
      <?= render_empty_state('Không tìm thấy gói dịch vụ nào', 'Hãy thử từ khóa khác hoặc tạo gói dịch vụ mới.', '<button type="button" class="btn btn-primary btn-sm" onclick="openPlanDrawer(null)">+ Tạo gói mới</button>') ?>
    <?php else: ?>
      <table class="light-table">
        <thead>
          <tr>
            <th>Tên gói</th>
            <th style="text-align:right;">Giá</th>
            <th>Thời hạn</th>
            <th>Quyền lợi chính</th>
            <th style="text-align:right;">Đang dùng</th>
            <th>Trạng thái</th>
            <th style="text-align:right;">Thao tác</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($plans as $p): ?>
            <tr>
              <td>
                <strong><?= e($p['ten_goi']) ?></strong>
                <div style="font-size:12px;color:var(--text-secondary);">Nhóm: <?= e($planTypeLabels[$p['loai_goi']] ?? $p['loai_goi']) ?></div>
              </td>
              <td class="mono-num" style="text-align:right;font-weight:600;"><?= format_vnd($p['gia']) ?></td>
              <td><?= e(cycle_label($p['chu_ky'], (int)$p['so_chu_ky'])) ?></td>
              <td style="font-size:12.5px;color:var(--text-secondary);">
                <?= (int)$p['chat_luong'] ?>kbps ·
                <?= (int)$p['co_quang_cao'] ? 'Quảng cáo sau mỗi 3 bài' : 'Không quảng cáo' ?> ·
                <?= (int)$p['tai_ngoai_tuyen'] ? 'Tải ngoại tuyến' : 'Nghe trực tuyến' ?>
                <?php if ((int)$p['so_thanh_vien_toi_da'] > 1): ?> · Tối đa <?= (int)$p['so_thanh_vien_toi_da'] ?> thành viên<?php endif; ?>
                <?php if ((int)$p['yeu_cau_xac_minh']): ?> · Cần xác minh SV<?php endif; ?>
              </td>
              <td class="mono-num" style="text-align:right;"><strong><?= number_format((int)$p['dang_su_dung'], 0, ',', '.') ?></strong> <span style="font-size:11.5px;color:var(--text-muted);">(tổng <?= (int)$p['tong_luot_dk'] ?>)</span></td>
              <td><?= render_status_badge($p['trang_thai']) ?></td>
              <td style="text-align:right;white-space:nowrap;">
                <div class="action-grid action-grid-plans">
                  <button type="button" class="btn btn-outline btn-sm" onclick='openPlanDrawer(<?= e(json_encode($p, JSON_UNESCAPED_UNICODE)) ?>)'>Sửa</button>
                  <?php if ($p['loai_goi'] === 'mien_phi'): ?>
                    <span class="action-static-badge" title="Gói Miễn phí mặc định luôn mở">Mặc định</span>
                  <?php else: ?>
                    <form method="post">
                      <input type="hidden" name="action" value="toggle_status">
                      <input type="hidden" name="ma_goi" value="<?= (int)$p['ma_goi'] ?>">
                      <button type="submit" class="btn btn-outline btn-sm"><?= $p['trang_thai'] === 'dang_ban' ? 'Ngừng bán' : 'Mở bán' ?></button>
                    </form>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
</section>

<!-- Slide-Over Drawer: Tạo / Chỉnh sửa Gói dịch vụ -->
<div id="plan-drawer" class="drawer-backdrop" onclick="if(event.target===this)PRISMApp.closeDrawer('plan-drawer')">
  <form method="post" class="drawer-panel">
    <input type="hidden" name="action" value="save_plan">
    <input type="hidden" name="ma_goi" id="pm-id" value="0">

    <div class="drawer-header">
      <div>
        <div id="pm-kicker" class="modal-kicker">Chỉnh sửa</div>
        <h2 id="pm-title" class="modal-title" style="margin:0;">Cập nhật gói dịch vụ</h2>
      </div>
      <button type="button" class="modal-close-btn" style="position:static;" onclick="PRISMApp.closeDrawer('plan-drawer')"><?= prism_icon('x', 16) ?></button>
    </div>

    <div class="drawer-body">
      <div class="form-row-2">
        <div class="form-group">
          <label class="form-label">Tên gói *</label>
          <input type="text" name="ten_goi" id="pm-ten" class="form-control" required>
        </div>
        <div class="form-group">
          <label class="form-label">Nhóm gói</label>
          <select name="loai_goi" id="pm-loai" class="form-control">
            <option value="mien_phi">Miễn phí</option>
            <option value="cao_cap">Cao Cấp</option>
            <option value="gia_dinh">Gia đình</option>
            <option value="sinh_vien">Sinh viên</option>
          </select>
        </div>
      </div>

      <div class="form-row-3">
        <div class="form-group">
          <label class="form-label">Giá (VND) *</label>
          <input type="number" name="gia" id="pm-gia" class="form-control" min="0" step="1000" required>
        </div>
        <div class="form-group">
          <label class="form-label">Chu kỳ</label>
          <select name="chu_ky" id="pm-chuky" class="form-control">
            <option value="vinh_vien">Vĩnh viễn</option>
            <option value="thang">Tháng</option>
            <option value="nam">Năm</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Số chu kỳ</label>
          <input type="number" name="so_chu_ky" id="pm-sochuky" class="form-control" min="1" value="1" required>
        </div>
      </div>

      <div class="form-row-2">
        <div class="form-group">
          <label class="form-label">Chất lượng</label>
          <select name="chat_luong" id="pm-chatluong" class="form-control">
            <option value="128">128 kbps</option>
            <option value="320">320 kbps</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Số TV tối đa</label>
          <input type="number" name="so_thanh_vien_toi_da" id="pm-sotv" class="form-control" min="1" value="1">
        </div>
      </div>

      <div class="form-row-2">
        <div class="form-group">
          <label class="form-label">Hiệu lực xác minh SV (tháng)</label>
          <input type="number" name="so_thang_hieu_luc_xac_minh" id="pm-thangxm" class="form-control" min="1" value="12">
        </div>
        <div class="form-group">
          <label class="form-label">Trạng thái bán</label>
          <select name="trang_thai" id="pm-trangthai" class="form-control">
            <option value="dang_ban">Đang bán</option>
            <option value="ngung_ban">Ngừng bán</option>
          </select>
        </div>
      </div>

      <div class="form-group">
        <label class="form-label">Mô tả quyền lợi</label>
        <textarea name="mo_ta" id="pm-mota" class="form-control" rows="3"></textarea>
      </div>

      <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
        <label class="checkbox-chip"><input type="checkbox" name="co_quang_cao" id="pm-qc" value="1"> Có quảng cáo (sau mỗi 3 bài)</label>
        <label class="checkbox-chip"><input type="checkbox" name="tai_ngoai_tuyen" id="pm-offline" value="1"> Tải ngoại tuyến</label>
        <label class="checkbox-chip"><input type="checkbox" name="yeu_cau_xac_minh" id="pm-xm" value="1"> Yêu cầu xác minh SV</label>
      </div>
    </div>

    <div class="drawer-footer">
      <button type="button" class="btn btn-secondary" onclick="PRISMApp.closeDrawer('plan-drawer')">Hủy</button>
      <button type="submit" class="btn btn-primary">Lưu thay đổi</button>
    </div>
  </form>
</div>

<script data-pjax-run>
window.openPlanDrawer = function (plan) {
  const stSel = document.getElementById('pm-trangthai');
  const typeSel = document.getElementById('pm-loai');
  if (!plan) {
    document.getElementById('pm-kicker').textContent = 'Tạo mới';
    document.getElementById('pm-title').textContent = 'Tạo gói dịch vụ mới';
    document.getElementById('pm-id').value = '0';
    document.getElementById('pm-ten').value = '';
    typeSel.value = 'cao_cap';
    document.getElementById('pm-gia').value = '59000';
    document.getElementById('pm-chuky').value = 'thang';
    document.getElementById('pm-sochuky').value = '1';
    document.getElementById('pm-chatluong').value = '320';
    document.getElementById('pm-sotv').value = '1';
    document.getElementById('pm-thangxm').value = '12';
    stSel.value = 'dang_ban';
    stSel.disabled = false;
    document.getElementById('pm-mota').value = '';
    document.getElementById('pm-qc').checked = false;
    document.getElementById('pm-offline').checked = true;
    document.getElementById('pm-xm').checked = false;
  } else {
    document.getElementById('pm-kicker').textContent = 'Chỉnh sửa';
    document.getElementById('pm-title').textContent = 'Cập nhật ' + plan.ten_goi;
    document.getElementById('pm-id').value = plan.ma_goi;
    document.getElementById('pm-ten').value = plan.ten_goi;
    typeSel.value = plan.loai_goi;
    document.getElementById('pm-gia').value = Math.round(Number(plan.gia));
    document.getElementById('pm-chuky').value = plan.chu_ky;
    document.getElementById('pm-sochuky').value = plan.so_chu_ky;
    document.getElementById('pm-chatluong').value = String(plan.chat_luong);
    document.getElementById('pm-sotv').value = plan.so_thanh_vien_toi_da;
    document.getElementById('pm-thangxm').value = plan.so_thang_hieu_luc_xac_minh || 12;
    const isFree = plan.loai_goi === 'mien_phi';
    stSel.value = isFree ? 'dang_ban' : plan.trang_thai;
    stSel.disabled = isFree;
    document.getElementById('pm-mota').value = plan.mo_ta || '';
    document.getElementById('pm-qc').checked = Number(plan.co_quang_cao) === 1;
    document.getElementById('pm-offline').checked = Number(plan.tai_ngoai_tuyen) === 1;
    document.getElementById('pm-xm').checked = Number(plan.yeu_cau_xac_minh) === 1;
  }
  PRISMApp.openDrawer('plan-drawer');
};
</script>

<?php render_admin_footer(); ?>
