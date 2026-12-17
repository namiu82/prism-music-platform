<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_admin.php';

$admin = require_role('quan_tri_vien');
$adminId = (int)$admin['ma_nguoi_dung'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'cleanup_expired_sv_images') {
        if (!prism_verify_csrf($_POST['csrf_token'] ?? null)) {
            flash_set('error', 'Phiên làm việc không hợp lệ. Vui lòng thử lại.');
            redirect('admin/students.php');
        }
        $cleanRes = cleanupExpiredStudentCardImages(db());
        if ($cleanRes['cleaned_records'] > 0) {
            flash_set(
                'success',
                'Đã dọn ảnh bảo mật cho ' . $cleanRes['cleaned_records'] . ' hồ sơ thẻ SV quá ' . $cleanRes['retention_days'] . ' ngày (xóa ' . $cleanRes['deleted_files'] . ' tệp vật lý).'
            );
        } else {
            flash_set(
                'info',
                'Không có ảnh thẻ sinh viên nào vượt quá thời hạn lưu trữ (' . $cleanRes['retention_days'] . ' ngày) cần dọn.'
            );
        }
        redirect('admin/students.php');
    }

    $id = (int)($_POST['ma_xac_minh'] ?? 0);

    $stmt = db()->prepare('SELECT * FROM xac_minh_sv WHERE ma_xac_minh = ? LIMIT 1');
    $stmt->execute([$id]);
    $rec = $stmt->fetch();

    if ($rec) {
        if ($action === 'approve') {
            $monthsValid = (int)db()->query("SELECT COALESCE(so_thang_hieu_luc_xac_minh, 12) FROM goi_dich_vu WHERE loai_goi='sinh_vien' ORDER BY ma_goi ASC LIMIT 1")->fetchColumn();
            $monthsValid = max(1, $monthsValid ?: 12);
            $expiry = (new DateTimeImmutable('today'))->modify("+{$monthsValid} months")->format('Y-m-d');

            db()->prepare(
                "UPDATE xac_minh_sv
                 SET trang_thai = 'da_duyet', ly_do_tu_choi = NULL, nguoi_duyet = ?, ngay_duyet = NOW(), ngay_het_han = ?
                 WHERE ma_xac_minh = ?"
            )->execute([$adminId, $expiry, $id]);

            create_notification(
                (int)$rec['ma_nguoi_dung'],
                'Hồ sơ xác minh Sinh viên đã được duyệt!',
                'Thẻ sinh viên MSSV ' . $rec['ma_so_sv'] . ' đã được phê duyệt (hiệu lực đến ' . format_date($expiry) . '). Bạn đã có thể đăng ký gói Sinh viên 29.000đ/tháng!',
                'dang_ky'
            );
            flash_set('success', 'Đã phê duyệt hồ sơ sinh viên #' . $id . ' (hiệu lực đến ' . format_date($expiry) . ').');
        } elseif ($action === 'reject') {
            $reason = trim((string)($_POST['ly_do_tu_choi'] ?? ''));
            if ($reason === '') {
                $reason = 'Ảnh thẻ sinh viên chưa rõ thông tin hoặc không hợp lệ.';
            }
            db()->prepare(
                "UPDATE xac_minh_sv
                 SET trang_thai = 'tu_choi', ly_do_tu_choi = ?, nguoi_duyet = ?, ngay_duyet = NOW(), ngay_het_han = NULL
                 WHERE ma_xac_minh = ?"
            )->execute([$reason, $adminId, $id]);

            create_notification(
                (int)$rec['ma_nguoi_dung'],
                'Hồ sơ xác minh Sinh viên bị từ chối',
                'Hồ sơ MSSV ' . $rec['ma_so_sv'] . ' chưa đạt yêu cầu. Lý do: ' . $reason . '. Bạn có thể nộp lại ảnh rõ nét hơn.',
                'he_thong'
            );
            flash_set('info', 'Đã từ chối hồ sơ #' . $id . ' và gửi thông báo lý do cho khách hàng.');
        }
    }
    redirect('admin/students.php');
}

$q = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
render_admin_header('Duyệt xác minh sinh viên', 'students');

$where = ['1=1'];
$params = [];
if ($statusFilter !== '') {
    $where[] = 'x.trang_thai = ?';
    $params[] = $statusFilter;
}
if ($q !== '') {
    $where[] = '(nd.ho_ten LIKE ? OR nd.email LIKE ? OR x.truong_hoc LIKE ? OR x.ma_so_sv LIKE ?)';
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like);
}
$cntStmt = db()->prepare(
    'SELECT COUNT(*)
     FROM xac_minh_sv x
     JOIN nguoi_dung nd ON nd.ma_nguoi_dung = x.ma_nguoi_dung
     WHERE ' . implode(' AND ', $where)
);
$cntStmt->execute($params);
$totalRecords = (int)$cntStmt->fetchColumn();
$pag = paginate_params($totalRecords, 15);

$sql = "SELECT x.*, nd.ho_ten, nd.email, nd.ten_dang_nhap, ad.ho_ten AS ten_nguoi_duyet
        FROM xac_minh_sv x
        JOIN nguoi_dung nd ON nd.ma_nguoi_dung = x.ma_nguoi_dung
        LEFT JOIN nguoi_dung ad ON ad.ma_nguoi_dung = x.nguoi_duyet
        WHERE " . implode(' AND ', $where) . "
        ORDER BY FIELD(x.trang_thai, 'cho_duyet', 'da_duyet', 'tu_choi', 'het_han'), x.ngay_nop DESC
        LIMIT {$pag['limit']} OFFSET {$pag['offset']}";
$stmt = db()->prepare($sql);
$stmt->execute($params);
$records = $stmt->fetchAll();

$hasFilter = ($q !== '' || $statusFilter !== '');
$svRetentionDays = max(0, min(30, (int)get_config('so_ngay_luu_anh_sv', '7')));
$csrfToken = prism_csrf_token();
?>

<div class="tab-bar">
  <a class="tab-btn <?= $statusFilter === '' ? 'active' : '' ?>" href="<?= e(url('admin/students.php' . ($q !== '' ? '?q=' . urlencode($q) : ''))) ?>">Tất cả</a>
  <a class="tab-btn <?= $statusFilter === 'cho_duyet' ? 'active' : '' ?>" href="<?= e(url('admin/students.php?status=cho_duyet' . ($q !== '' ? '&q=' . urlencode($q) : ''))) ?>">Chờ duyệt</a>
  <a class="tab-btn <?= $statusFilter === 'da_duyet' ? 'active' : '' ?>" href="<?= e(url('admin/students.php?status=da_duyet' . ($q !== '' ? '&q=' . urlencode($q) : ''))) ?>">Đã duyệt</a>
  <a class="tab-btn <?= $statusFilter === 'tu_choi' ? 'active' : '' ?>" href="<?= e(url('admin/students.php?status=tu_choi' . ($q !== '' ? '&q=' . urlencode($q) : ''))) ?>">Từ chối</a>
</div>

<section class="panel">
  <div class="table-toolbar">
    <form method="get" class="toolbar-filters">
      <?php if ($statusFilter !== ''): ?><input type="hidden" name="status" value="<?= e($statusFilter) ?>"><?php endif; ?>
      <div class="search-box">
        <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
        <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm họ tên, trường học, MSSV...">
        <?php if ($q !== ''): ?>
          <a class="search-clear-btn" href="<?= e(url('admin/students.php' . ($statusFilter !== '' ? '?status=' . urlencode($statusFilter) : ''))) ?>" title="Xóa từ khóa">×</a>
        <?php endif; ?>
      </div>
    </form>
    <div class="toolbar-actions">
      <span class="badge badge-muted mono-num"><?= number_format($totalRecords, 0, ',', '.') ?> hồ sơ</span>
      <form method="post" style="margin:0;"
            data-confirm="Dọn ảnh thẻ SV quá hạn|Tự động xóa vĩnh viễn ảnh thẻ của các hồ sơ đã duyệt/từ chối/hết hạn quá <?= $svRetentionDays ?> ngày (giữ nguyên toàn bộ trạng thái duyệt, trường học và MSSV). Tiếp tục?|Dọn ảnh ngay|danger">
        <input type="hidden" name="action" value="cleanup_expired_sv_images">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <button type="submit" class="btn btn-secondary btn-sm"><?= prism_icon('trash', 14) ?> Dọn ảnh quá hạn ngay</button>
      </form>
    </div>
  </div>

  <?php if ($hasFilter): ?>
    <div class="filter-result-bar">
      <span>Đang hiển thị <strong><?= number_format($totalRecords, 0, ',', '.') ?></strong> hồ sơ xác minh<?= $q !== '' ? ' cho "' . e($q) . '"' : '' ?></span>
      <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/students.php')) ?>">Xóa bộ lọc</a>
    </div>
  <?php endif; ?>

  <div class="table-scroll">
    <?php if (empty($records)): ?>
      <?= render_empty_state('Không có hồ sơ xác minh nào', 'Chưa có yêu cầu nào khớp với bộ lọc hiện tại.') ?>
    <?php else: ?>
      <table class="light-table">
        <thead>
          <tr>
            <th>#</th>
            <th>Sinh viên</th>
            <th>Trường &amp; MSSV</th>
            <th>Ảnh thẻ SV</th>
            <th>Trạng thái / Hạn</th>
            <th style="text-align:right;">Phê duyệt</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($records as $r):
              $hasCardImg = trim((string)($r['url_the_sv'] ?? '')) !== '';
              $cardLightbox = $hasCardImg ? [
                  'src' => asset_url($r['url_the_sv']),
                  'studentName' => (string)$r['ho_ten'],
                  'school' => (string)$r['truong_hoc'],
                  'mssv' => (string)$r['ma_so_sv'],
                  'submittedAt' => format_datetime($r['ngay_nop']),
                  'statusLabel' => status_label($r['trang_thai']),
                  'statusClass' => status_class($r['trang_thai']),
              ] : null;
          ?>
            <tr>
              <td>#<?= (int)$r['ma_xac_minh'] ?></td>
              <td>
                <strong><?= e($r['ho_ten']) ?></strong>
                <div style="font-size:12px;color:var(--text-secondary);"><?= e($r['email']) ?></div>
                <div style="font-size:11.5px;color:var(--text-muted);">Nộp: <?= format_datetime($r['ngay_nop']) ?></div>
              </td>
              <td>
                <strong><?= e($r['truong_hoc']) ?></strong>
                <div style="font-size:12.5px;color:var(--text-secondary);">MSSV: <strong style="color:var(--text-primary);"><?= e($r['ma_so_sv']) ?></strong></div>
              </td>
              <td>
                <?php if ($hasCardImg && $cardLightbox !== null): ?>
                  <img src="<?= e(asset_url($r['url_the_sv'])) ?>" alt="Thẻ SV"
                       style="width:108px;height:66px;object-fit:cover;border-radius:6px;border:1px solid var(--border-strong);cursor:pointer;display:block;"
                       onclick='PRISMApp.openStudentLightbox(<?= e(json_encode($cardLightbox, JSON_UNESCAPED_UNICODE)) ?>)'>
                  <button type="button" style="background:none;border:none;padding:3px 0 0;font-size:12px;font-weight:600;color:var(--accent-ink);cursor:pointer;"
                          onclick='PRISMApp.openStudentLightbox(<?= e(json_encode($cardLightbox, JSON_UNESCAPED_UNICODE)) ?>)'>Xem chi tiết ↗</button>
                <?php else: ?>
                  <span class="badge badge-muted sv-privacy-badge"><?= prism_icon('lock', 12) ?> Đã xóa ảnh bảo mật</span>
                <?php endif; ?>
              </td>
              <td>
                <?= render_status_badge($r['trang_thai']) ?>
                <?php if ($r['ngay_het_han']): ?>
                  <div style="font-size:12px;color:var(--accent-ink);margin-top:4px;font-weight:600;">Hiệu lực đến: <?= format_date($r['ngay_het_han']) ?></div>
                <?php endif; ?>
                <?php if (!empty($r['ly_do_tu_choi'])): ?>
                  <div style="font-size:12px;color:var(--danger-text);margin-top:4px;">Lý do: <?= e($r['ly_do_tu_choi']) ?></div>
                <?php endif; ?>
              </td>
              <td style="text-align:right;white-space:nowrap;">
                <?php if ($r['trang_thai'] === 'cho_duyet'): ?>
                  <form method="post" style="display:inline;">
                    <input type="hidden" name="action" value="approve">
                    <input type="hidden" name="ma_xac_minh" value="<?= (int)$r['ma_xac_minh'] ?>">
                    <button type="submit" class="btn btn-primary btn-sm">Duyệt</button>
                  </form>
                  <button type="button" class="btn btn-danger btn-sm" onclick="openRejectSv(<?= (int)$r['ma_xac_minh'] ?>)">Từ chối</button>
                <?php else: ?>
                  <span style="font-size:12px;color:var(--text-muted);">Duyệt bởi <?= e($r['ten_nguoi_duyet'] ?: 'Hệ thống') ?></span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
  <?= render_pagination($pag, '', 'hồ sơ') ?>
</section>

<!-- Student Card Lightbox Modal -->
<div id="student-card-lightbox" class="modal-backdrop" onclick="if(event.target===this)PRISMApp.closeModal('student-card-lightbox')">
  <div class="modal-box student-lightbox-box">
    <button type="button" class="modal-close-btn" onclick="PRISMApp.closeModal('student-card-lightbox')" aria-label="Đóng"><?= prism_icon('x', 16) ?></button>
    <div class="modal-kicker">Chi tiết thẻ sinh viên</div>
    <h2 id="scl-title" class="modal-title">Thẻ sinh viên</h2>
    <div class="student-lightbox-img-wrap">
      <img id="scl-img" class="student-lightbox-img" src="" alt="Thẻ SV">
    </div>
    <div class="student-lightbox-meta">
      <div class="student-lightbox-meta-item">
        <span class="student-lightbox-meta-label">Trường học</span>
        <span id="scl-school" class="student-lightbox-meta-val">—</span>
      </div>
      <div class="student-lightbox-meta-item">
        <span class="student-lightbox-meta-label">Mã số sinh viên (MSSV)</span>
        <span id="scl-mssv" class="student-lightbox-meta-val mono-num">—</span>
      </div>
      <div class="student-lightbox-meta-item">
        <span class="student-lightbox-meta-label">Ngày nộp</span>
        <span id="scl-date" class="student-lightbox-meta-val mono-num">—</span>
      </div>
      <div class="student-lightbox-meta-item">
        <span class="student-lightbox-meta-label">Trạng thái</span>
        <div><span id="scl-status" class="badge badge-muted">—</span></div>
      </div>
    </div>
  </div>
</div>

<!-- Reject Student Modal -->
<div id="reject-sv-modal" class="modal-backdrop" onclick="if(event.target===this)PRISMApp.closeModal('reject-sv-modal')">
  <div class="modal-box" style="max-width:460px;">
    <button type="button" class="modal-close-btn" onclick="PRISMApp.closeModal('reject-sv-modal')"><?= prism_icon('x', 16) ?></button>
    <div class="modal-kicker">Từ chối hồ sơ</div>
    <h2 class="modal-title">Nhập lý do từ chối</h2>
    <form method="post">
      <input type="hidden" name="action" value="reject">
      <input type="hidden" name="ma_xac_minh" id="reject-sv-id" value="0">
      <div class="form-group">
        <label class="form-label">Lý do từ chối *</label>
        <textarea name="ly_do_tu_choi" class="form-control" rows="3" placeholder="VD: Ảnh mờ không đọc được MSSV hoặc thẻ đã hết hạn..." required></textarea>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn btn-secondary" onclick="PRISMApp.closeModal('reject-sv-modal')">Hủy bỏ</button>
        <button type="submit" class="btn btn-danger">Xác nhận Từ chối</button>
      </div>
    </form>
  </div>
</div>

<script data-pjax-run>
window.openRejectSv = function (id) {
  document.getElementById('reject-sv-id').value = id;
  PRISMApp.openModal('reject-sv-modal');
};
</script>

<?php render_admin_footer(); ?>
