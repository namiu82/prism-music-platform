<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_admin.php';

$admin = require_role('quan_tri_vien');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_lock') {
    $uid = (int)($_POST['ma_nguoi_dung'] ?? 0);
    if ($uid === (int)$admin['ma_nguoi_dung']) {
        flash_set('error', 'Không thể tự khóa tài khoản quản trị đang đăng nhập.');
    } else {
        db()->prepare("UPDATE nguoi_dung SET trang_thai = IF(trang_thai='hoat_dong','bi_khoa','hoat_dong') WHERE ma_nguoi_dung = ?")->execute([$uid]);
        flash_set('success', 'Đã cập nhật trạng thái tài khoản #' . $uid . '.');
    }
    redirect('admin/users.php');
}

$q = trim((string)($_GET['q'] ?? ''));
$roleFilter = trim((string)($_GET['role'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));

render_admin_header('Quản lý người dùng', 'users');

$where = ['1=1'];
$params = [];
if ($q !== '') {
    $where[] = '(nd.ho_ten LIKE ? OR nd.ten_dang_nhap LIKE ? OR nd.email LIKE ?)';
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like);
}
if ($roleFilter !== '') {
    $where[] = 'vt.ten_vai_tro = ?';
    $params[] = $roleFilter;
}
if ($statusFilter !== '') {
    $where[] = 'nd.trang_thai = ?';
    $params[] = $statusFilter;
}

$cntStmt = db()->prepare(
    "SELECT COUNT(*)
     FROM nguoi_dung nd
     JOIN vai_tro vt ON vt.ma_vai_tro = nd.ma_vai_tro
     WHERE " . implode(' AND ', $where)
);
$cntStmt->execute($params);
$totalUsersFiltered = (int)$cntStmt->fetchColumn();
$pag = paginate_params($totalUsersFiltered, 20);

$sql = "SELECT nd.*, vt.ten_vai_tro,
               COALESCE(
                 (SELECT g.ten_goi
                  FROM dang_ky dk
                  JOIN goi_dich_vu g ON g.ma_goi = dk.ma_goi
                  WHERE dk.ma_nguoi_dung = nd.ma_nguoi_dung
                    AND dk.trang_thai IN ('dang_hoat_dong', 'sap_het_han')
                    AND g.loai_goi <> 'mien_phi'
                  ORDER BY dk.ma_dang_ky DESC
                  LIMIT 1),
                 (SELECT 'Gia đình (Thành viên)'
                  FROM thanh_vien_gd tv
                  JOIN nhom_gia_dinh ngd ON ngd.ma_nhom = tv.ma_nhom AND ngd.trang_thai = 'hoat_dong'
                  JOIN dang_ky dk_gd ON dk_gd.ma_dang_ky = ngd.ma_dang_ky
                    AND dk_gd.trang_thai IN ('dang_hoat_dong', 'sap_het_han')
                    AND (dk_gd.ngay_ket_thuc IS NULL OR dk_gd.ngay_ket_thuc >= CURDATE())
                  WHERE tv.ma_nguoi_dung = nd.ma_nguoi_dung
                    AND tv.trang_thai = 'da_tham_gia'
                  LIMIT 1),
                 (SELECT g.ten_goi
                  FROM dang_ky dk
                  JOIN goi_dich_vu g ON g.ma_goi = dk.ma_goi
                  WHERE dk.ma_nguoi_dung = nd.ma_nguoi_dung
                    AND dk.trang_thai IN ('dang_hoat_dong', 'sap_het_han')
                  ORDER BY dk.ma_dang_ky DESC
                  LIMIT 1)
               ) AS goi_hien_tai
        FROM nguoi_dung nd
        JOIN vai_tro vt ON vt.ma_vai_tro = nd.ma_vai_tro
        WHERE " . implode(' AND ', $where) . "
        ORDER BY nd.ma_nguoi_dung ASC
        LIMIT {$pag['limit']} OFFSET {$pag['offset']}";
$stmt = db()->prepare($sql);
$stmt->execute($params);
$users = $stmt->fetchAll();

$hasFilter = ($q !== '' || $roleFilter !== '' || $statusFilter !== '');
$clearQueryUrl = url('admin/users.php' . (($roleFilter !== '' || $statusFilter !== '') ? '?' . http_build_query(array_filter(['role' => $roleFilter, 'status' => $statusFilter])) : ''));
?>

<section class="panel">
  <div class="table-toolbar">
    <form method="get" class="toolbar-filters">
      <div class="search-box">
        <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
        <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm theo họ tên, username, email...">
        <?php if ($q !== ''): ?>
          <a class="search-clear-btn" href="<?= e($clearQueryUrl) ?>" title="Xóa từ khóa">×</a>
        <?php endif; ?>
      </div>
      <select name="role" class="form-control" style="width:auto;min-width:165px;" onchange="PRISMApp.submitForm(this.form)">
        <option value="">Tất cả vai trò</option>
        <option value="khach_hang" <?= $roleFilter === 'khach_hang' ? 'selected' : '' ?>>Khách hàng</option>
        <option value="nha_cung_cap" <?= $roleFilter === 'nha_cung_cap' ? 'selected' : '' ?>>Nhà cung cấp</option>
        <option value="quan_tri_vien" <?= $roleFilter === 'quan_tri_vien' ? 'selected' : '' ?>>Quản trị viên</option>
      </select>
      <select name="status" class="form-control" style="width:auto;min-width:160px;" onchange="PRISMApp.submitForm(this.form)">
        <option value="">Tất cả trạng thái</option>
        <option value="hoat_dong" <?= $statusFilter === 'hoat_dong' ? 'selected' : '' ?>>Hoạt động</option>
        <option value="bi_khoa" <?= $statusFilter === 'bi_khoa' ? 'selected' : '' ?>>Bị khóa</option>
      </select>
    </form>
    <div class="toolbar-actions">
      <span class="badge badge-muted mono-num">Tổng: <?= number_format($totalUsersFiltered, 0, ',', '.') ?> tài khoản</span>
    </div>
  </div>

  <?php if ($hasFilter): ?>
    <div class="filter-result-bar">
      <span>Đang hiển thị <strong><?= number_format($totalUsersFiltered, 0, ',', '.') ?></strong> người dùng<?= $q !== '' ? ' cho "' . e($q) . '"' : '' ?></span>
      <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/users.php')) ?>">Xóa bộ lọc</a>
    </div>
  <?php endif; ?>

  <div class="table-scroll">
    <?php if (empty($users)): ?>
      <?= render_empty_state('Không tìm thấy tài khoản nào', 'Hãy thử từ khóa hoặc bộ lọc vai trò khác.', '<a class="btn btn-secondary btn-sm" href="' . e(url('admin/users.php')) . '">Xem tất cả người dùng</a>') ?>
    <?php else: ?>
      <table class="light-table">
        <thead>
          <tr>
            <th>ID</th>
            <th>Người dùng</th>
            <th>Vai trò</th>
            <th>Gói hiện tại</th>
            <th>Điện thoại</th>
            <th>Ngày tạo</th>
            <th>Trạng thái</th>
            <th style="text-align:right;">Thao tác</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($users as $u): ?>
            <tr>
              <td>#<?= (int)$u['ma_nguoi_dung'] ?></td>
              <td>
                <strong><?= e($u['ho_ten']) ?></strong>
                <div style="font-size:12px;color:var(--text-secondary);">@<?= e($u['ten_dang_nhap']) ?> • <?= e($u['email']) ?></div>
              </td>
              <td><span class="badge badge-muted"><?= e(role_label($u['ten_vai_tro'])) ?></span></td>
              <td><?= e($u['goi_hien_tai'] ?: '—') ?></td>
              <td><?= e($u['so_dien_thoai'] ?: '—') ?></td>
              <td style="font-size:12.5px;color:var(--text-secondary);"><?= format_date($u['ngay_tao']) ?></td>
              <td><?= render_status_badge($u['trang_thai']) ?></td>
              <td style="text-align:right;white-space:nowrap;">
                <?php if ((int)$u['ma_nguoi_dung'] !== (int)$admin['ma_nguoi_dung']): ?>
                  <?php
                    $isActive = $u['trang_thai'] === 'hoat_dong';
                    $confirmSpec = $isActive
                        ? 'Khóa tài khoản|Tài khoản ' . $u['ho_ten'] . ' sẽ không thể đăng nhập cho đến khi được mở khóa.|Khóa tài khoản|danger'
                        : 'Mở khóa tài khoản|Cho phép tài khoản ' . $u['ho_ten'] . ' hoạt động trở lại?|Mở khóa|primary';
                  ?>
                  <form method="post" style="display:inline;" data-confirm="<?= e($confirmSpec) ?>">
                    <input type="hidden" name="action" value="toggle_lock">
                    <input type="hidden" name="ma_nguoi_dung" value="<?= (int)$u['ma_nguoi_dung'] ?>">
                    <button type="submit" class="btn <?= $isActive ? 'btn-danger' : 'btn-primary' ?> btn-sm">
                      <?= $isActive ? 'Khóa tài khoản' : 'Mở khóa' ?>
                    </button>
                  </form>
                <?php else: ?>
                  <span style="font-size:12px;color:var(--text-muted);">Tài khoản hiện tại</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
  <?= render_pagination($pag, '', 'tài khoản') ?>
</section>

<?php render_admin_footer(); ?>
