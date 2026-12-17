<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_customer.php';

$user = require_role('khach_hang');
$userId = (int)$user['ma_nguoi_dung'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'mark_all') {
        db()->prepare('UPDATE thong_bao SET da_doc = 1 WHERE ma_nguoi_dung = ?')->execute([$userId]);
        flash_set('success', 'Đã đánh dấu tất cả thông báo là đã đọc.');
    } elseif ($action === 'mark_one') {
        $nid = (int)($_POST['ma_thong_bao'] ?? 0);
        db()->prepare('UPDATE thong_bao SET da_doc = 1 WHERE ma_thong_bao = ? AND ma_nguoi_dung = ?')->execute([$nid, $userId]);
    } elseif ($action === 'delete_one') {
        $nid = (int)($_POST['ma_thong_bao'] ?? 0);
        db()->prepare('DELETE FROM thong_bao WHERE ma_thong_bao = ? AND ma_nguoi_dung = ?')->execute([$nid, $userId]);
        flash_set('info', 'Đã xóa thông báo.');
    } elseif ($action === 'delete_all') {
        db()->prepare('DELETE FROM thong_bao WHERE ma_nguoi_dung = ?')->execute([$userId]);
        flash_set('info', 'Đã xóa toàn bộ thông báo.');
    }
    $redirectFilter = in_array((string)($_POST['filter'] ?? ''), ['all', 'unread', 'read'], true) ? (string)$_POST['filter'] : 'all';
    redirect('customer/notifications.php' . ($redirectFilter !== 'all' ? '?filter=' . $redirectFilter : ''));
}

$filter = (string)($_GET['filter'] ?? 'all');
if (!in_array($filter, ['all', 'unread', 'read'], true)) {
    $filter = 'all';
}

$ctx = render_customer_header('Thông báo', 'notifications');
$ent = $ctx['entitlement'];

$stmt = db()->prepare('SELECT * FROM thong_bao WHERE ma_nguoi_dung = ? ORDER BY ngay_tao DESC, ma_thong_bao DESC');
$stmt->execute([$userId]);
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
$notifApiUrl = url('api/notifications.php');
$selfNotifUrl = url('customer/notifications.php');
?>

<div class="tab-bar">
  <a class="tab-btn <?= $filter === 'all' ? 'active' : '' ?>" href="<?= e(url('customer/notifications.php?filter=all')) ?>">Tất cả (<?= count($allList) ?>)</a>
  <a class="tab-btn <?= $filter === 'unread' ? 'active' : '' ?>" href="<?= e(url('customer/notifications.php?filter=unread')) ?>">Chưa đọc (<?= $unreadCount ?>)</a>
  <a class="tab-btn <?= $filter === 'read' ? 'active' : '' ?>" href="<?= e(url('customer/notifications.php?filter=read')) ?>">Đã đọc (<?= $readCount ?>)</a>
</div>

<section class="panel">
  <div class="panel-header">
    <div>
      <h2 class="panel-title">Hộp thư thông báo của bạn</h2>
      <div class="panel-sub">Bấm trực tiếp vào từng thông báo để đánh dấu đã đọc và chuyển tới mục liên quan</div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
      <?php if ($unreadCount > 0): ?>
        <form method="post">
          <input type="hidden" name="action" value="mark_all">
          <input type="hidden" name="filter" value="<?= e($filter) ?>">
          <button type="submit" class="btn btn-outline btn-sm">Đọc hết</button>
        </form>
      <?php endif; ?>
      <?php if (!empty($allList)): ?>
        <form method="post" data-confirm="Xóa tất cả thông báo|Toàn bộ thông báo trong hộp thư của bạn sẽ bị xóa vĩnh viễn.|Xóa tất cả|danger">
          <input type="hidden" name="action" value="delete_all">
          <input type="hidden" name="filter" value="<?= e($filter) ?>">
          <button type="submit" class="btn btn-danger btn-sm">Xóa tất cả</button>
        </form>
      <?php endif; ?>
    </div>
  </div>

  <?php if (empty($list)): ?>
    <?php
      $emptyTitle = $filter === 'unread' ? 'Không có thông báo chưa đọc' : ($filter === 'read' ? 'Chưa có thông báo đã đọc' : 'Không có thông báo nào');
      $emptySub = $filter === 'unread' ? 'Bạn đã đọc hết mọi cập nhật mới nhất từ PRISM.' : 'Mọi cập nhật về gói dịch vụ, hóa đơn và lời mời Nhóm Gia đình sẽ hiển thị tại đây.';
    ?>
    <?= render_empty_state($emptyTitle, $emptySub) ?>
  <?php else: ?>
    <div id="prism-notif-page-list" style="display:flex;flex-direction:column;gap:10px;" data-notif-api="<?= e($notifApiUrl) ?>">
      <?php foreach ($list as $n):
        $isRead = (int)$n['da_doc'] === 1;
        $targetUrl = prism_notification_target_url($n, 'khach_hang');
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

<?php render_customer_footer($ent); ?>
