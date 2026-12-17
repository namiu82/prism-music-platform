<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_admin.php';

$admin = require_role('quan_tri_vien');
$adminId = (int)$admin['ma_nguoi_dung'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'mark_all') {
        db()->prepare('UPDATE thong_bao SET da_doc = 1 WHERE ma_nguoi_dung = ?')->execute([$adminId]);
        flash_set('success', 'Đã đánh dấu tất cả thông báo quản trị là đã đọc.');
    } elseif ($action === 'mark_one') {
        $nid = (int)($_POST['ma_thong_bao'] ?? 0);
        db()->prepare('UPDATE thong_bao SET da_doc = 1 WHERE ma_thong_bao = ? AND ma_nguoi_dung = ?')->execute([$nid, $adminId]);
    } elseif ($action === 'delete_one') {
        $nid = (int)($_POST['ma_thong_bao'] ?? 0);
        db()->prepare('DELETE FROM thong_bao WHERE ma_thong_bao = ? AND ma_nguoi_dung = ?')->execute([$nid, $adminId]);
        flash_set('info', 'Đã xóa thông báo.');
    } elseif ($action === 'delete_all') {
        db()->prepare('DELETE FROM thong_bao WHERE ma_nguoi_dung = ?')->execute([$adminId]);
        flash_set('info', 'Đã xóa toàn bộ thông báo quản trị.');
    }
    $redirectFilter = in_array((string)($_POST['filter'] ?? ''), ['all', 'unread', 'read'], true) ? (string)$_POST['filter'] : 'all';
    redirect('admin/notifications.php?tab=new' . ($redirectFilter !== 'all' ? '&filter=' . $redirectFilter : ''));
}

$tab = (string)($_GET['tab'] ?? 'new');
if (!in_array($tab, ['new', 'pending'], true)) {
    $tab = 'new';
}

$filter = (string)($_GET['filter'] ?? 'all');
if (!in_array($filter, ['all', 'unread', 'read'], true)) {
    $filter = 'all';
}

render_admin_header('Thông báo quản trị', 'notifications', 'Thông báo quản trị', 'Thông báo mới nhất & danh sách hàng chờ phê duyệt');

// Tab 1: Strictly newest notifications from thong_bao
$stmt = db()->prepare('SELECT * FROM thong_bao WHERE ma_nguoi_dung = ? ORDER BY ngay_tao DESC, ma_thong_bao DESC');
$stmt->execute([$adminId]);
$allList = $stmt->fetchAll();

$unreadCount = 0;
$readCount = 0;
foreach ($allList as $item) {
    if ((int)$item['da_doc'] === 1) {
        $readCount++;
    } else {
        $unreadCount++;
    }
}

$filteredList = array_values(array_filter($allList, static function (array $n) use ($filter): bool {
    if ($filter === 'unread') return (int)$n['da_doc'] === 0;
    if ($filter === 'read') return (int)$n['da_doc'] === 1;
    return true;
}));
$notiPage = paginate_slice($filteredList, 15);
$list = $notiPage['items'];

// Tab 2: Consolidated Pending Queue (songs, albums, students, contract renewals, royalties)
$pendingSongs = db()->query(
    "SELECT bh.ma_bai_hat, bh.ten_bai_hat, ns.ten_nghe_si, bh.ngay_tao
     FROM bai_hat bh
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     WHERE bh.trang_thai = 'cho_duyet'
     ORDER BY bh.ngay_tao DESC"
)->fetchAll();

$pendingAlbums = db()->query(
    "SELECT al.ma_album, al.ten_album, al.nam_phat_hanh, ns.ten_nghe_si
     FROM album al
     JOIN nghe_si ns ON ns.ma_nghe_si = al.ma_nghe_si
     WHERE al.trang_thai = 'cho_duyet'
     ORDER BY al.ma_album DESC"
)->fetchAll();

$pendingStudents = db()->query(
    "SELECT x.ma_xac_minh, nd.ho_ten, nd.email, x.truong_hoc, x.ma_so_sv, x.ngay_nop
     FROM xac_minh_sv x
     JOIN nguoi_dung nd ON nd.ma_nguoi_dung = x.ma_nguoi_dung
     WHERE x.trang_thai = 'cho_duyet'
     ORDER BY x.ngay_nop DESC"
)->fetchAll();

$pendingRenewals = prism_get_all_pending_contract_renewals();

$pendingRoyalties = db()->query(
    "SELECT cp.ma_chi_phi, cp.ky_doi_soat, cp.so_tien_tra, nd.ho_ten AS ten_ncc, hd.so_hop_dong, cp.ngay_tao
     FROM chi_phi_ban_quyen cp
     JOIN hop_dong_ban_quyen hd ON hd.ma_hop_dong = cp.ma_hop_dong
     JOIN nguoi_dung nd ON nd.ma_nguoi_dung = hd.ma_nha_cung_cap
     WHERE cp.trang_thai = 'cho_thanh_toan'
     ORDER BY cp.ngay_tao DESC"
)->fetchAll();

$totalPendingQueue = count($pendingSongs) + count($pendingAlbums) + count($pendingStudents) + count($pendingRenewals) + count($pendingRoyalties);

$notifApiUrl = url('api/notifications.php');
$selfNotifUrl = url('admin/notifications.php');
?>

<!-- Primary 2-Tab Navigation synced with Admin Topbar Popover -->
<div class="tab-bar">
  <a class="tab-btn <?= $tab === 'new' ? 'active' : '' ?>" href="<?= e(url('admin/notifications.php?tab=new')) ?>">
    <span class="tab-btn-icon"><?= prism_icon('bell', 15) ?></span>
    <span>Thông báo mới (<?= count($allList) ?>)</span>
    <?php if ($unreadCount > 0): ?>
      <span class="badge badge-lime mono-num" style="margin-left:4px;"><?= $unreadCount ?> chưa đọc</span>
    <?php endif; ?>
  </a>
  <a class="tab-btn <?= $tab === 'pending' ? 'active' : '' ?>" href="<?= e(url('admin/notifications.php?tab=pending')) ?>">
    <span class="tab-btn-icon"><?= prism_icon('check', 15) ?></span>
    <span>Cần duyệt (<?= $totalPendingQueue ?>)</span>
  </a>
</div>

<?php if ($tab === 'new'): ?>
  <section class="panel">
    <div class="panel-header" style="margin-bottom:14px;">
      <div>
        <h2 class="panel-title">Hộp thư thông báo mới</h2>
        <div class="panel-sub">Sắp xếp mới nhất lên đầu · Bấm trực tiếp vào thông báo để đánh dấu đã đọc và mở trang xử lý</div>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <?php if ($unreadCount > 0): ?>
          <form method="post">
            <input type="hidden" name="action" value="mark_all">
            <input type="hidden" name="filter" value="<?= e($filter) ?>">
            <button type="submit" class="btn btn-secondary btn-sm"><?= prism_icon('check', 14) ?> Đọc hết</button>
          </form>
        <?php endif; ?>
        <?php if (!empty($allList)): ?>
          <form method="post" data-confirm="Xóa tất cả thông báo|Toàn bộ thông báo trong hộp thư quản trị sẽ bị xóa vĩnh viễn.|Xóa tất cả|danger">
            <input type="hidden" name="action" value="delete_all">
            <input type="hidden" name="filter" value="<?= e($filter) ?>">
            <button type="submit" class="btn btn-danger btn-sm">Xóa tất cả</button>
          </form>
        <?php endif; ?>
      </div>
    </div>

    <div class="filter-bar" style="margin-bottom:16px;">
      <a class="filter-pill <?= $filter === 'all' ? 'active' : '' ?>" href="<?= e(url('admin/notifications.php?tab=new&filter=all')) ?>">Tất cả (<?= count($allList) ?>)</a>
      <a class="filter-pill <?= $filter === 'unread' ? 'active' : '' ?>" href="<?= e(url('admin/notifications.php?tab=new&filter=unread')) ?>">Chưa đọc (<?= $unreadCount ?>)</a>
      <a class="filter-pill <?= $filter === 'read' ? 'active' : '' ?>" href="<?= e(url('admin/notifications.php?tab=new&filter=read')) ?>">Đã đọc (<?= $readCount ?>)</a>
    </div>

    <?php if (empty($list)): ?>
      <?php
        $emptyTitle = $filter === 'unread' ? 'Không có thông báo chưa đọc' : ($filter === 'read' ? 'Chưa có thông báo đã đọc' : 'Không có thông báo nào');
        $emptySub = $filter === 'unread' ? 'Bạn đã xem hết các thông báo mới nhất của hệ thống.' : 'Các thông báo về kiểm duyệt, giao dịch, xác minh sinh viên và bản quyền sẽ hiển thị tại đây.';
      ?>
      <?= render_empty_state($emptyTitle, $emptySub) ?>
    <?php else: ?>
      <div id="prism-notif-page-list" style="display:flex;flex-direction:column;gap:10px;" data-notif-api="<?= e($notifApiUrl) ?>">
        <?php foreach ($list as $n):
          $isRead = (int)$n['da_doc'] === 1;
          $targetUrl = prism_notification_target_url($n, 'quan_tri_vien');
          $hasDestination = ($targetUrl !== $selfNotifUrl);
        ?>
          <div class="notif-page-card notif-row-clickable <?= $isRead ? '' : 'is-unread' ?>"
               data-notif-id="<?= (int)$n['ma_thong_bao'] ?>"
               data-notif-href="<?= e($targetUrl) ?>"
               role="button"
               tabindex="0">
            <div style="min-width:0;flex:1;">
              <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px;flex-wrap:wrap;">
                <?php if (!$isRead): ?><span class="badge badge-lime" data-notif-new-badge>Mới</span><?php endif; ?>
                <strong class="notif-page-title"><?= e($n['tieu_de']) ?></strong>
                <span class="mono-meta" style="font-size:12px;">· <?= format_datetime($n['ngay_tao']) ?></span>
              </div>
              <div style="font-size:13.5px;color:var(--text-secondary);line-height:1.5;"><?= e($n['noi_dung']) ?></div>
              <?php if ($hasDestination): ?>
                <div class="notif-page-dest-hint">Mở mục liên quan →</div>
              <?php endif; ?>
            </div>
            <div class="notif-row-actions">
              <?php if (!$isRead): ?>
                <form method="post">
                  <input type="hidden" name="action" value="mark_one">
                  <input type="hidden" name="filter" value="<?= e($filter) ?>">
                  <input type="hidden" name="ma_thong_bao" value="<?= (int)$n['ma_thong_bao'] ?>">
                  <button type="submit" class="btn btn-outline btn-sm">Đã đọc</button>
                </form>
              <?php endif; ?>
              <form method="post">
                <input type="hidden" name="action" value="delete_one">
                <input type="hidden" name="filter" value="<?= e($filter) ?>">
                <input type="hidden" name="ma_thong_bao" value="<?= (int)$n['ma_thong_bao'] ?>">
                <button type="submit" class="notif-del-btn" title="Xóa thông báo" aria-label="Xóa thông báo"><?= prism_icon('trash', 14) ?></button>
              </form>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
      <?= render_pagination($notiPage['meta'], '', 'thông báo') ?>
    <?php endif; ?>
  </section>

<?php else: ?>
  <!-- Tab 2: Hàng chờ Cần duyệt -->
  <section class="panel">
    <div class="panel-header">
      <div>
        <h2 class="panel-title">Danh sách cần phê duyệt &amp; xử lý</h2>
        <div class="panel-sub">Tổng hợp bài hát, album, hồ sơ sinh viên, yêu cầu gia hạn hợp đồng và phiếu bản quyền chờ thanh toán</div>
      </div>
      <span class="badge <?= $totalPendingQueue > 0 ? 'badge-warning' : 'badge-success' ?> mono-num">
        <?= $totalPendingQueue ?> mục chờ xử lý
      </span>
    </div>

    <?php if ($totalPendingQueue === 0): ?>
      <?= render_empty_state('Tất cả đã được xử lý xong', 'Hiện không có tác phẩm, hồ sơ sinh viên, yêu cầu gia hạn hay phiếu bản quyền nào đang chờ duyệt.') ?>
    <?php else: ?>
      <div style="display:flex;flex-direction:column;gap:10px;">
        <?php foreach ($pendingRenewals as $ren): ?>
          <div class="notif-page-card">
            <div style="display:flex;align-items:flex-start;gap:12px;min-width:0;flex:1;">
              <span class="notif-row-icon" style="margin-top:2px;"><?= prism_icon('file-text', 15) ?></span>
              <div style="min-width:0;flex:1;">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
                  <span class="badge badge-warning">Gia hạn HĐ</span>
                  <strong>Yêu cầu gia hạn hợp đồng <?= e($ren['so_hop_dong']) ?></strong>
                  <span class="mono-meta" style="font-size:12px;">· <?= e($ren['created_at_fmt']) ?></span>
                </div>
                <div style="font-size:13.5px;color:var(--text-secondary);">
                  Đối tác: <strong style="color:var(--text-primary);"><?= e($ren['ten_ncc']) ?></strong> · Đề nghị gia hạn thêm <strong class="mono-num"><?= (int)$ren['months'] ?> tháng</strong> · Hạn hiện tại: <span class="mono-num"><?= format_date($ren['ngay_ket_thuc']) ?></span>
                </div>
              </div>
            </div>
            <a class="btn btn-primary btn-sm" href="<?= e(url('admin/contracts.php?q=' . urlencode($ren['so_hop_dong']))) ?>">Duyệt →</a>
          </div>
        <?php endforeach; ?>

        <?php foreach ($pendingSongs as $ps): ?>
          <div class="notif-page-card">
            <div style="display:flex;align-items:flex-start;gap:12px;min-width:0;flex:1;">
              <span class="notif-row-icon" style="margin-top:2px;"><?= prism_icon('music', 15) ?></span>
              <div style="min-width:0;flex:1;">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
                  <span class="badge badge-warning">Bài hát</span>
                  <strong><?= e($ps['ten_bai_hat']) ?></strong>
                  <span class="mono-meta" style="font-size:12px;">· <?= format_datetime($ps['ngay_tao']) ?></span>
                </div>
                <div style="font-size:13.5px;color:var(--text-secondary);">Nghệ sĩ: <?= e($ps['ten_nghe_si']) ?> · Đang chờ kiểm duyệt xuất bản</div>
              </div>
            </div>
            <a class="btn btn-primary btn-sm" href="<?= e(url('admin/content.php?tab=moderation')) ?>">Duyệt →</a>
          </div>
        <?php endforeach; ?>

        <?php foreach ($pendingAlbums as $pa): ?>
          <div class="notif-page-card">
            <div style="display:flex;align-items:flex-start;gap:12px;min-width:0;flex:1;">
              <span class="notif-row-icon" style="margin-top:2px;"><?= prism_icon('disc', 15) ?></span>
              <div style="min-width:0;flex:1;">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
                  <span class="badge badge-warning">Album</span>
                  <strong><?= e($pa['ten_album']) ?></strong>
                  <span class="mono-meta" style="font-size:12px;">· Năm <?= (int)$pa['nam_phat_hanh'] ?></span>
                </div>
                <div style="font-size:13.5px;color:var(--text-secondary);">Nghệ sĩ: <?= e($pa['ten_nghe_si']) ?> · Đang chờ kiểm duyệt album</div>
              </div>
            </div>
            <a class="btn btn-primary btn-sm" href="<?= e(url('admin/content.php?tab=albums&status=cho_duyet')) ?>">Duyệt →</a>
          </div>
        <?php endforeach; ?>

        <?php foreach ($pendingStudents as $sv): ?>
          <div class="notif-page-card">
            <div style="display:flex;align-items:flex-start;gap:12px;min-width:0;flex:1;">
              <span class="notif-row-icon" style="margin-top:2px;"><?= prism_icon('graduation-cap', 15) ?></span>
              <div style="min-width:0;flex:1;">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
                  <span class="badge badge-warning">Hồ sơ SV</span>
                  <strong><?= e($sv['ho_ten']) ?></strong>
                  <span class="mono-meta" style="font-size:12px;">· <?= format_datetime($sv['ngay_nop']) ?></span>
                </div>
                <div style="font-size:13.5px;color:var(--text-secondary);"><?= e($sv['truong_hoc']) ?> · MSSV <strong class="mono-num"><?= e($sv['ma_so_sv']) ?></strong> (<?= e($sv['email']) ?>)</div>
              </div>
            </div>
            <a class="btn btn-primary btn-sm" href="<?= e(url('admin/students.php?status=cho_duyet')) ?>">Duyệt →</a>
          </div>
        <?php endforeach; ?>

        <?php foreach ($pendingRoyalties as $pr): ?>
          <div class="notif-page-card">
            <div style="display:flex;align-items:flex-start;gap:12px;min-width:0;flex:1;">
              <span class="notif-row-icon" style="margin-top:2px;"><?= prism_icon('receipt', 15) ?></span>
              <div style="min-width:0;flex:1;">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
                  <span class="badge badge-warning">Bản quyền</span>
                  <strong>Kỳ <?= e($pr['ky_doi_soat']) ?> · <?= format_vnd($pr['so_tien_tra']) ?></strong>
                  <span class="mono-meta" style="font-size:12px;">· <?= format_datetime($pr['ngay_tao']) ?></span>
                </div>
                <div style="font-size:13.5px;color:var(--text-secondary);">Đối tác: <?= e($pr['ten_ncc']) ?> (HĐ <?= e($pr['so_hop_dong']) ?>) · Chờ thanh toán</div>
              </div>
            </div>
            <a class="btn btn-primary btn-sm" href="<?= e(url('admin/royalties.php?status=cho_thanh_toan')) ?>">Chi trả →</a>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
<?php endif; ?>

<?php render_admin_footer(); ?>
