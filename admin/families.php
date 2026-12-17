<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_admin.php';

render_admin_header('Quản lý Nhóm Gia đình', 'families', 'Quản lý Nhóm Gia đình', 'Theo dõi các nhóm chia sẻ gói Gia đình & danh sách thành viên');

$q = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
if (!in_array($statusFilter, ['', 'hoat_dong', 'tam_khoa', 'da_giai_tan'], true)) {
    $statusFilter = '';
}

// 4 Real KPI Cards
$totalGroups = (int)db()->query('SELECT COUNT(*) FROM nhom_gia_dinh')->fetchColumn();
$activeGroups = (int)db()->query("SELECT COUNT(*) FROM nhom_gia_dinh WHERE trang_thai = 'hoat_dong'")->fetchColumn();
$activeJoinedMembers = (int)db()->query(
    "SELECT COUNT(*)
     FROM thanh_vien_gd tv
     JOIN nhom_gia_dinh ng ON ng.ma_nhom = tv.ma_nhom
     WHERE ng.trang_thai = 'hoat_dong' AND tv.trang_thai = 'da_tham_gia'"
)->fetchColumn();
$totalEntitledAccounts = $activeGroups + $activeJoinedMembers;
$pendingInvitesCount = (int)db()->query(
    "SELECT COUNT(*)
     FROM thanh_vien_gd tv
     JOIN nhom_gia_dinh ng ON ng.ma_nhom = tv.ma_nhom
     WHERE ng.trang_thai = 'hoat_dong' AND tv.trang_thai = 'cho_xac_nhan'"
)->fetchColumn();

// Status tab counts
$statusCountsRaw = db()->query('SELECT trang_thai, COUNT(*) AS c FROM nhom_gia_dinh GROUP BY trang_thai')->fetchAll();
$statusCounts = ['hoat_dong' => 0, 'tam_khoa' => 0, 'da_giai_tan' => 0];
foreach ($statusCountsRaw as $sr) {
    if (isset($statusCounts[$sr['trang_thai']])) {
        $statusCounts[$sr['trang_thai']] = (int)$sr['c'];
    }
}

// Filtered Family Groups list
$where = ['1=1'];
$params = [];
if ($statusFilter !== '') {
    $where[] = 'ng.trang_thai = ?';
    $params[] = $statusFilter;
}
if ($q !== '') {
    $like = '%' . $q . '%';
    $where[] = "(ng.ten_nhom LIKE ? OR chu.ho_ten LIKE ? OR chu.email LIKE ? OR EXISTS (
        SELECT 1 FROM thanh_vien_gd tvs
        LEFT JOIN nguoi_dung nds ON nds.ma_nguoi_dung = tvs.ma_nguoi_dung
        WHERE tvs.ma_nhom = ng.ma_nhom
          AND (tvs.email_moi LIKE ? OR nds.ho_ten LIKE ? OR nds.email LIKE ?)
    ))";
    array_push($params, $like, $like, $like, $like, $like, $like);
}

$sql = "SELECT ng.ma_nhom, ng.ma_chu_nhom, ng.ma_dang_ky, ng.ten_nhom, ng.trang_thai, ng.ngay_tao,
               chu.ho_ten AS ten_chu_nhom, chu.email AS email_chu_nhom,
               dk.trang_thai AS trang_thai_dk, dk.ngay_bat_dau, dk.ngay_ket_thuc,
               gd.ten_goi, COALESCE(gd.so_thanh_vien_toi_da, 6) AS so_thanh_vien_toi_da,
               (SELECT COUNT(*) FROM thanh_vien_gd tv WHERE tv.ma_nhom = ng.ma_nhom AND tv.trang_thai = 'da_tham_gia') AS so_da_tham_gia,
               (SELECT COUNT(*) FROM thanh_vien_gd tv WHERE tv.ma_nhom = ng.ma_nhom AND tv.trang_thai = 'cho_xac_nhan') AS so_cho_xac_nhan
        FROM nhom_gia_dinh ng
        JOIN nguoi_dung chu ON chu.ma_nguoi_dung = ng.ma_chu_nhom
        LEFT JOIN dang_ky dk ON dk.ma_dang_ky = ng.ma_dang_ky
        LEFT JOIN goi_dich_vu gd ON gd.ma_goi = dk.ma_goi
        WHERE " . implode(' AND ', $where) . "
        ORDER BY FIELD(ng.trang_thai, 'hoat_dong', 'tam_khoa', 'da_giai_tan'), ng.ngay_tao DESC, ng.ma_nhom DESC";

$stmt = db()->prepare($sql);
$stmt->execute($params);
$allGroups = $stmt->fetchAll();

$hasFilter = ($q !== '' || $statusFilter !== '');
$pageData = paginate_slice($allGroups, 15, 'page');
$groups = $pageData['items'];

// Batch-fetch all members (da_tham_gia, cho_xac_nhan, da_xoa) for current page's groups in 1 query
$membersByGroup = [];
if (!empty($groups)) {
    $gIds = array_map(static fn(array $g): int => (int)$g['ma_nhom'], $groups);
    $ph = implode(',', array_fill(0, count($gIds), '?'));
    $mStmt = db()->prepare(
        "SELECT tv.ma_thanh_vien, tv.ma_nhom, tv.ma_nguoi_dung, tv.email_moi, tv.trang_thai, tv.ngay_tham_gia,
                nd.ho_ten, nd.email AS email_tk
         FROM thanh_vien_gd tv
         LEFT JOIN nguoi_dung nd ON nd.ma_nguoi_dung = tv.ma_nguoi_dung
         WHERE tv.ma_nhom IN ({$ph})
         ORDER BY FIELD(tv.trang_thai, 'da_tham_gia', 'cho_xac_nhan', 'da_xoa'), tv.ma_thanh_vien ASC"
    );
    $mStmt->execute($gIds);
    foreach ($mStmt->fetchAll() as $m) {
        $membersByGroup[(int)$m['ma_nhom']][] = $m;
    }
}

$buildUrl = static function (array $overrides = []) use ($q, $statusFilter): string {
    $merged = array_merge([
        'q' => $q !== '' ? $q : null,
        'status' => $statusFilter !== '' ? $statusFilter : null,
    ], $overrides);
    $clean = array_filter($merged, static fn($v): bool => $v !== null && $v !== '');
    return url('admin/families.php' . (!empty($clean) ? '?' . http_build_query($clean) : ''));
};
?>

<!-- 4 Real KPI Cards -->
<div class="kpi-grid">
  <div class="kpi-card">
    <div class="kpi-label">Tổng số nhóm gia đình</div>
    <div class="kpi-value"><?= number_format($totalGroups, 0, ',', '.') ?></div>
    <div class="kpi-sub">Toàn bộ nhóm đã khởi tạo trên hệ thống</div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Nhóm đang hoạt động</div>
    <div class="kpi-value" style="color:var(--accent-ink);"><?= number_format($activeGroups, 0, ',', '.') ?></div>
    <div class="kpi-sub">
      <span class="mono-num"><?= $statusCounts['tam_khoa'] ?></span> tạm khóa ·
      <span class="mono-num"><?= $statusCounts['da_giai_tan'] ?></span> đã giải tán
    </div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Tài khoản đang hưởng quyền</div>
    <div class="kpi-value"><?= number_format($totalEntitledAccounts, 0, ',', '.') ?></div>
    <div class="kpi-sub">
      <span class="kpi-delta-up mono-num"><?= $activeGroups ?></span> chủ nhóm +
      <span class="kpi-delta-up mono-num"><?= $activeJoinedMembers ?></span> thành viên đã tham gia
    </div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Lời mời chờ xác nhận</div>
    <div class="kpi-value" style="color:<?= $pendingInvitesCount > 0 ? 'var(--warning-text)' : 'var(--text-primary)' ?>;"><?= number_format($pendingInvitesCount, 0, ',', '.') ?></div>
    <div class="kpi-sub">Lời mời chưa phản hồi trong các nhóm hoạt động</div>
  </div>
</div>

<!-- Filter & Search -->
<section class="panel">
  <div class="panel-header" style="margin-bottom:14px;">
    <div>
      <h2 class="panel-title">Danh sách Nhóm Gia đình</h2>
      <div class="panel-sub">Tra cứu nhóm theo tên nhóm, chủ nhóm hoặc email thành viên và kiểm tra chi tiết danh sách thành viên</div>
    </div>
  </div>

  <div class="filter-bar" style="margin-bottom:14px;">
    <a class="filter-pill <?= $statusFilter === '' ? 'active' : '' ?>" href="<?= e($buildUrl(['status' => null])) ?>">Tất cả (<?= $totalGroups ?>)</a>
    <a class="filter-pill <?= $statusFilter === 'hoat_dong' ? 'active' : '' ?>" href="<?= e($buildUrl(['status' => 'hoat_dong'])) ?>">Hoạt động (<?= $statusCounts['hoat_dong'] ?>)</a>
    <a class="filter-pill <?= $statusFilter === 'tam_khoa' ? 'active' : '' ?>" href="<?= e($buildUrl(['status' => 'tam_khoa'])) ?>">Tạm khóa (<?= $statusCounts['tam_khoa'] ?>)</a>
    <a class="filter-pill <?= $statusFilter === 'da_giai_tan' ? 'active' : '' ?>" href="<?= e($buildUrl(['status' => 'da_giai_tan'])) ?>">Đã giải tán (<?= $statusCounts['da_giai_tan'] ?>)</a>
  </div>

  <div class="table-toolbar">
    <form method="get" action="<?= e(url('admin/families.php')) ?>" class="toolbar-filters">
      <?php if ($statusFilter !== ''): ?><input type="hidden" name="status" value="<?= e($statusFilter) ?>"><?php endif; ?>
      <div class="search-box" style="max-width:460px;width:100%;">
        <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
        <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm tên nhóm, tên/email chủ nhóm hoặc email thành viên...">
        <?php if ($q !== ''): ?>
          <a class="search-clear-btn" href="<?= e($buildUrl(['q' => null])) ?>" title="Xóa từ khóa">×</a>
        <?php endif; ?>
      </div>
    </form>
  </div>

  <?php if ($hasFilter): ?>
    <div class="filter-result-bar">
      <span>Đang hiển thị <strong><?= number_format($pageData['meta']['total_rows'], 0, ',', '.') ?></strong> nhóm<?= $q !== '' ? ' khớp "' . e($q) . '"' : ' theo bộ lọc đang chọn' ?></span>
      <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/families.php')) ?>">Xóa bộ lọc</a>
    </div>
  <?php endif; ?>

  <div class="table-scroll">
    <?php if (empty($groups)): ?>
      <?= render_empty_state(
          'Không tìm thấy nhóm gia đình nào',
          $hasFilter ? 'Thử thay đổi từ khóa tìm kiếm hoặc bộ lọc trạng thái.' : 'Chưa có khách hàng nào đăng ký gói Gia đình và khởi tạo nhóm.'
      ) ?>
    <?php else: ?>
      <table class="light-table">
        <thead>
          <tr>
            <th>Tên nhóm</th>
            <th>Chủ nhóm</th>
            <th>Gói &amp; hạn Gia đình</th>
            <th>Thành viên</th>
            <th>Trạng thái</th>
            <th>Ngày tạo</th>
            <th style="text-align:right;">Thao tác</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($groups as $g):
              $gid = (int)$g['ma_nhom'];
              $maxSlots = max(2, (int)$g['so_thanh_vien_toi_da']);
              $usedSlots = 1 + (int)$g['so_da_tham_gia'];
              $pendingInGroup = (int)$g['so_cho_xac_nhan'];
              $rawMembers = $membersByGroup[$gid] ?? [];

              $rosterPayload = [
                  [
                      'name' => (string)$g['ten_chu_nhom'],
                      'email' => (string)$g['email_chu_nhom'],
                      'role' => 'Chủ nhóm',
                      'isOwner' => true,
                      'statusLabel' => 'Đang hoạt động',
                      'statusClass' => 'badge-lime',
                      'joinedAt' => format_date($g['ngay_tao']),
                  ],
              ];
              foreach ($rawMembers as $rm) {
                  $rosterPayload[] = [
                      'name' => !empty($rm['ho_ten']) ? (string)$rm['ho_ten'] : 'Chưa đăng ký tài khoản',
                      'email' => (string)($rm['email_moi'] ?: ($rm['email_tk'] ?? '—')),
                      'role' => 'Thành viên',
                      'isOwner' => false,
                      'statusLabel' => status_label((string)$rm['trang_thai']),
                      'statusClass' => status_class((string)$rm['trang_thai']),
                      'joinedAt' => !empty($rm['ngay_tham_gia']) ? format_datetime((string)$rm['ngay_tham_gia']) : '—',
                  ];
              }
              $modalPayload = [
                  'id' => $gid,
                  'name' => (string)$g['ten_nhom'],
                  'statusLabel' => status_label((string)$g['trang_thai']),
                  'statusClass' => status_class((string)$g['trang_thai']),
                  'planName' => (string)($g['ten_goi'] ?: 'Gia đình'),
                  'subEndDate' => !empty($g['ngay_ket_thuc']) ? format_date((string)$g['ngay_ket_thuc']) : '—',
                  'createdAt' => format_datetime((string)$g['ngay_tao']),
                  'usedSlots' => $usedSlots,
                  'maxSlots' => $maxSlots,
                  'pendingCount' => $pendingInGroup,
                  'members' => $rosterPayload,
              ];
          ?>
            <tr>
              <td>
                <strong><?= e($g['ten_nhom']) ?></strong>
                <div class="mono-meta" style="font-size:11.5px;margin-top:2px;">Nhóm #<?= $gid ?></div>
              </td>
              <td>
                <div style="font-weight:500;color:var(--text-primary);"><?= e($g['ten_chu_nhom']) ?></div>
                <div style="font-size:12px;color:var(--text-secondary);"><?= e($g['email_chu_nhom']) ?></div>
              </td>
              <td>
                <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                  <span style="font-weight:500;"><?= e($g['ten_goi'] ?: 'Gia đình') ?></span>
                  <?php if (!empty($g['trang_thai_dk'])): ?>
                    <?= render_status_badge((string)$g['trang_thai_dk']) ?>
                  <?php endif; ?>
                </div>
                <div class="mono-meta" style="font-size:12px;margin-top:2px;">
                  Hạn gói: <?= !empty($g['ngay_ket_thuc']) ? format_date((string)$g['ngay_ket_thuc']) : '—' ?>
                </div>
              </td>
              <td>
                <div class="mono-num" style="font-weight:600;color:var(--text-primary);"><?= $usedSlots ?> / <?= $maxSlots ?></div>
                <?php if ($pendingInGroup > 0): ?>
                  <div style="font-size:11.5px;color:var(--warning-text);margin-top:2px;">+<?= $pendingInGroup ?> chờ xác nhận</div>
                <?php endif; ?>
              </td>
              <td><?= render_status_badge((string)$g['trang_thai']) ?></td>
              <td class="mono-meta"><?= format_date((string)$g['ngay_tao']) ?></td>
              <td style="text-align:right;white-space:nowrap;">
                <button type="button"
                        class="btn btn-outline btn-sm"
                        onclick='window.openFamilyMembersModal(<?= e(json_encode($modalPayload, JSON_UNESCAPED_UNICODE)) ?>)'>
                  <?= prism_icon('users', 14) ?> Xem thành viên
                </button>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
  <?= render_pagination($pageData['meta'], '', 'nhóm') ?>
</section>

<!-- Modal Chi tiết thành viên Nhóm Gia đình -->
<div id="family-members-modal" class="modal-backdrop" onclick="if(event.target===this)PRISMApp.closeModal('family-members-modal')">
  <div class="modal-box" style="max-width:720px;">
    <button type="button" class="modal-close-btn" onclick="PRISMApp.closeModal('family-members-modal')" aria-label="Đóng"><?= prism_icon('x', 16) ?></button>
    <div class="modal-kicker">Chi tiết Nhóm Gia đình</div>
    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:8px;">
      <h3 id="fmm-title" class="modal-title" style="margin:0;">Nhóm Gia đình</h3>
      <span id="fmm-status" class="badge badge-muted">—</span>
    </div>
    <div id="fmm-meta" class="family-modal-meta"></div>

    <div class="table-scroll" style="max-height:360px;overflow-y:auto;">
      <table class="light-table">
        <thead>
          <tr>
            <th>Họ tên</th>
            <th>Email</th>
            <th>Vai trò</th>
            <th>Trạng thái</th>
            <th style="text-align:right;">Ngày tham gia</th>
          </tr>
        </thead>
        <tbody id="fmm-tbody"></tbody>
      </table>
    </div>

    <div class="modal-actions">
      <button type="button" class="btn btn-secondary btn-sm" onclick="PRISMApp.closeModal('family-members-modal')">Đóng</button>
    </div>
  </div>
</div>

<script data-pjax-run>
(function () {
  function escHtml(str) {
    return String(str == null ? '' : str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  window.openFamilyMembersModal = function (data) {
    if (!data || !window.PRISMApp) return;
    const titleEl = document.getElementById('fmm-title');
    const statusEl = document.getElementById('fmm-status');
    const metaEl = document.getElementById('fmm-meta');
    const tbody = document.getElementById('fmm-tbody');
    if (!titleEl || !tbody) return;

    titleEl.textContent = data.name || 'Nhóm Gia đình';
    if (statusEl) {
      statusEl.textContent = data.statusLabel || '—';
      statusEl.className = 'badge ' + (data.statusClass || 'badge-muted');
    }
    if (metaEl) {
      const pendingTxt = data.pendingCount > 0 ? ' · <strong style="color:var(--warning-text);">' + data.pendingCount + ' lời mời chờ</strong>' : '';
      metaEl.innerHTML =
        '<span>Gói: <strong>' + escHtml(data.planName) + '</strong></span>' +
        '<span>Hạn gói: <strong class="mono-num">' + escHtml(data.subEndDate) + '</strong></span>' +
        '<span>Số chỗ: <strong class="mono-num">' + escHtml(data.usedSlots) + ' / ' + escHtml(data.maxSlots) + '</strong>' + pendingTxt + '</span>' +
        '<span>Ngày tạo: <strong class="mono-num">' + escHtml(data.createdAt) + '</strong></span>';
    }

    const rows = Array.isArray(data.members) ? data.members : [];
    if (!rows.length) {
      tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;color:var(--text-muted);padding:20px;">Chưa có thành viên nào trong nhóm.</td></tr>';
    } else {
      tbody.innerHTML = rows.map((m) => {
        const roleBadge = m.isOwner
          ? '<span class="badge badge-lime">Chủ nhóm</span>'
          : '<span class="badge badge-muted">Thành viên</span>';
        const statusBadge = '<span class="badge ' + escHtml(m.statusClass || 'badge-muted') + '">' + escHtml(m.statusLabel || '—') + '</span>';
        return '<tr>' +
          '<td><strong>' + escHtml(m.name) + '</strong></td>' +
          '<td style="color:var(--text-secondary);">' + escHtml(m.email) + '</td>' +
          '<td>' + roleBadge + '</td>' +
          '<td>' + statusBadge + '</td>' +
          '<td class="mono-meta" style="text-align:right;">' + escHtml(m.joinedAt || '—') + '</td>' +
        '</tr>';
      }).join('');
    }
    PRISMApp.openModal('family-members-modal');
  };
})();
</script>

<?php render_admin_footer(); ?>
