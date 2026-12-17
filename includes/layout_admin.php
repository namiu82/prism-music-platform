<?php
declare(strict_types=1);

function render_admin_header(
    string $pageTitle,
    string $activeNav,
    ?string $headingOverride = null,
    ?string $contextSubtitle = null
): array {
    $user = require_role('quan_tri_vien');
    $adminId = (int)$user['ma_nguoi_dung'];
    $siteName = get_config('ten_website', 'PRISM Music');
    $flashes = flash_get();

    // Live pending counts & actionable items directly from MySQL
    $pendingSongsList = db()->query(
        "SELECT bh.ma_bai_hat, bh.ten_bai_hat, ns.ten_nghe_si, bh.ngay_tao
         FROM bai_hat bh
         JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
         WHERE bh.trang_thai = 'cho_duyet'
         ORDER BY bh.ngay_tao DESC LIMIT 5"
    )->fetchAll();
    $pendingSongsCount = (int)db()->query("SELECT COUNT(*) FROM bai_hat WHERE trang_thai = 'cho_duyet'")->fetchColumn();

    $pendingAlbumsList = db()->query(
        "SELECT al.ma_album, al.ten_album, al.nam_phat_hanh, ns.ten_nghe_si
         FROM album al
         JOIN nghe_si ns ON ns.ma_nghe_si = al.ma_nghe_si
         WHERE al.trang_thai = 'cho_duyet'
         ORDER BY al.ma_album DESC LIMIT 3"
    )->fetchAll();
    $pendingAlbumsCount = (int)db()->query("SELECT COUNT(*) FROM album WHERE trang_thai = 'cho_duyet'")->fetchColumn();

    $pendingStudentsList = db()->query(
        "SELECT x.ma_xac_minh, nd.ho_ten, x.truong_hoc, x.ma_so_sv, x.ngay_nop
         FROM xac_minh_sv x
         JOIN nguoi_dung nd ON nd.ma_nguoi_dung = x.ma_nguoi_dung
         WHERE x.trang_thai = 'cho_duyet'
         ORDER BY x.ngay_nop DESC LIMIT 5"
    )->fetchAll();
    $pendingStudentsCount = (int)db()->query("SELECT COUNT(*) FROM xac_minh_sv WHERE trang_thai = 'cho_duyet'")->fetchColumn();

    $pendingRoyaltiesList = db()->query(
        "SELECT cp.ma_chi_phi, cp.ky_doi_soat, cp.so_tien_tra, nd.ho_ten AS ten_ncc, cp.ngay_tao
         FROM chi_phi_ban_quyen cp
         JOIN hop_dong_ban_quyen hd ON hd.ma_hop_dong = cp.ma_hop_dong
         JOIN nguoi_dung nd ON nd.ma_nguoi_dung = hd.ma_nha_cung_cap
         WHERE cp.trang_thai = 'cho_thanh_toan'
         ORDER BY cp.ngay_tao DESC LIMIT 5"
    )->fetchAll();
    $pendingRoyaltiesCount = (int)db()->query("SELECT COUNT(*) FROM chi_phi_ban_quyen WHERE trang_thai = 'cho_thanh_toan'")->fetchColumn();

    $pendingRenewalsList = prism_get_all_pending_contract_renewals();
    $pendingRenewalsCount = count($pendingRenewalsList);

    $activeFamiliesCount = (int)db()->query("SELECT COUNT(*) FROM nhom_gia_dinh WHERE trang_thai = 'hoat_dong'")->fetchColumn();

    $totalPendingActions = $pendingSongsCount + $pendingAlbumsCount + $pendingStudentsCount + $pendingRenewalsCount + $pendingRoyaltiesCount;

    // Strictly own Admin notifications stored in MySQL (newest strictly on top)
    $notiStmt = db()->prepare(
        'SELECT ma_thong_bao, tieu_de, noi_dung, loai, da_doc, ngay_tao
         FROM thong_bao
         WHERE ma_nguoi_dung = ?
         ORDER BY ngay_tao DESC, ma_thong_bao DESC
         LIMIT 15'
    );
    $notiStmt->execute([$adminId]);
    $systemNotifs = $notiStmt->fetchAll();

    $unreadSystemNotifs = get_unread_notification_count($adminId);
    $totalSystemNotifs = count($systemNotifs);
    $bellTotalCount = $unreadSystemNotifs;

    // Ember Grouped Sidebar Navigation (4 groups, 11 items)
    $navGroups = [
        [
            'title' => 'Tổng quan',
            'items' => [
                'dashboard' => ['label' => 'Tổng quan', 'icon' => 'layout-grid', 'href' => url('admin/index.php'), 'badge' => 0],
            ],
        ],
        [
            'title' => 'Kinh doanh & Khách hàng',
            'items' => [
                'plans' => ['label' => 'Quản lý gói dịch vụ', 'icon' => 'layers', 'href' => url('admin/plans.php'), 'badge' => 0],
                'transactions' => ['label' => 'Đăng ký & Giao dịch', 'icon' => 'credit-card', 'href' => url('admin/transactions.php'), 'badge' => 0],
                'users' => ['label' => 'Quản lý người dùng', 'icon' => 'users', 'href' => url('admin/users.php'), 'badge' => 0],
                'students' => ['label' => 'Duyệt sinh viên', 'icon' => 'graduation-cap', 'href' => url('admin/students.php'), 'badge' => $pendingStudentsCount],
                'families' => ['label' => 'Nhóm Gia đình', 'icon' => 'home', 'href' => url('admin/families.php'), 'badge' => $activeFamiliesCount],
            ],
        ],
        [
            'title' => 'Nội dung & Bản quyền',
            'items' => [
                'content' => ['label' => 'Quản lý nội dung', 'icon' => 'music', 'href' => url('admin/content.php'), 'badge' => $pendingSongsCount + $pendingAlbumsCount],
                'contracts' => ['label' => 'Đối tác & Hợp đồng', 'icon' => 'file-text', 'href' => url('admin/contracts.php'), 'badge' => $pendingRenewalsCount],
                'royalties' => ['label' => 'Chi phí bản quyền', 'icon' => 'receipt', 'href' => url('admin/royalties.php'), 'badge' => $pendingRoyaltiesCount],
            ],
        ],
        [
            'title' => 'Hệ thống',
            'items' => [
                'reports' => ['label' => 'Báo cáo & Thống kê', 'icon' => 'bar-chart', 'href' => url('admin/reports.php'), 'badge' => 0],
                'notifications' => ['label' => 'Thông báo', 'icon' => 'bell', 'href' => url('admin/notifications.php'), 'badge' => $unreadSystemNotifs, 'is_notif' => true],
                'settings' => ['label' => 'Cấu hình hệ thống', 'icon' => 'settings', 'href' => url('admin/settings.php'), 'badge' => 0],
            ],
        ],
    ];

    // Resolve active icon & default contextual subtitle
    $activeIcon = 'layout-grid';
    foreach ($navGroups as $grp) {
        if (isset($grp['items'][$activeNav])) {
            $activeIcon = $grp['items'][$activeNav]['icon'];
            break;
        }
    }
    $defaultSubtitles = [
        'dashboard' => 'Tháng ' . date('n') . ' · ' . date('Y'),
        'plans' => 'Cấu hình gói & quyền lợi',
        'transactions' => 'Thuê bao, giao dịch & hoàn tiền',
        'users' => 'Tài khoản & phân quyền',
        'students' => 'Xác minh ưu đãi sinh viên',
        'families' => 'Theo dõi nhóm & thành viên gói Gia đình',
        'content' => 'Kiểm duyệt & kho nhạc',
        'contracts' => 'Nhà cung cấp & hợp đồng bản quyền',
        'royalties' => 'Đối soát & chi trả định kỳ',
        'reports' => 'Phân tích tài chính & lượt nghe',
        'notifications' => 'Thông báo hệ thống & phê duyệt',
        'settings' => 'Giao diện & tham số hệ thống',
    ];
    $subText = $contextSubtitle ?? ($defaultSubtitles[$activeNav] ?? '');
    ?>
<!DOCTYPE html>
<html lang="vi" data-user-id="<?= $adminId ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($pageTitle) ?> — Quản trị <?= e($siteName) ?></title>
  <link rel="icon" type="image/svg+xml" href="<?= e(url('assets/img/favicon.svg?v=1')) ?>">
  <link rel="shortcut icon" href="<?= e(url('assets/img/favicon.svg?v=1')) ?>">
  <?= prism_theme_head_script('dark', $adminId) ?>
  <?= prism_fonts_head_links() ?>
  <link rel="stylesheet" href="<?= e(url('assets/css/prism.css?v=28')) ?>">
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
</head>
<body>
<div id="prism-pjax-progress" class="pjax-progress-bar" aria-hidden="true"></div>
<div class="app-shell">
  <div id="prism-sidebar-overlay" class="sidebar-overlay" onclick="PRISMApp.toggleSidebar(false)"></div>

  <aside id="prism-sidebar" class="sidebar">
    <div class="sidebar-logo">
      <a href="<?= e(url('admin/index.php')) ?>"><?= prism_logo_svg() ?></a>
      <button type="button" class="sidebar-close-btn" onclick="PRISMApp.toggleSidebar(false)" aria-label="Đóng menu"><?= prism_icon('x', 16) ?></button>
    </div>

    <nav class="sidebar-nav" aria-label="Điều hướng quản trị">
      <?php foreach ($navGroups as $grp): ?>
        <div class="sidebar-group">
          <div class="sidebar-group-label"><?= e($grp['title']) ?></div>
          <?php foreach ($grp['items'] as $key => $item): ?>
            <a class="nav-item <?= $activeNav === $key ? 'active' : '' ?>" data-nav-key="<?= e($key) ?>" href="<?= e($item['href']) ?>">
              <span class="nav-item-main">
                <span class="nav-item-icon"><?= prism_icon($item['icon'], 16) ?></span>
                <span class="nav-item-label"><?= e($item['label']) ?></span>
              </span>
              <?php if (!empty($item['is_notif'])): ?>
                <span class="nav-count" data-sidebar-notif-count<?= $item['badge'] > 0 ? '' : ' style="display:none;"' ?>><?= (int)$item['badge'] ?></span>
              <?php elseif ($item['badge'] > 0): ?>
                <span class="nav-count"><?= $item['badge'] ?></span>
              <?php endif; ?>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
    </nav>

    <div class="sidebar-footer">
      <div id="prism-sidebar-meta-card" class="sidebar-meta-card">
        <div class="sidebar-role-label">Quản trị viên</div>
        <div class="sidebar-role-name"><?= e($user['ho_ten']) ?></div>
        <div class="sidebar-plan-line">Toàn quyền điều hành</div>
      </div>
    </div>
  </aside>

  <div id="prism-admin-pjax" class="main-area" data-page="<?= e($activeNav) ?>">
    <header class="topbar">
      <div class="topbar-left">
        <button type="button" class="menu-toggle-btn" onclick="PRISMApp.toggleSidebar()" aria-label="Mở menu"><?= prism_icon('menu', 18) ?></button>
        <div class="topbar-title-group">
          <span class="topbar-page-icon"><?= prism_icon($activeIcon, 16) ?></span>
          <div class="topbar-title-stack">
            <h1 class="page-heading"><?= e($headingOverride ?? $pageTitle) ?></h1>
            <?php if ($subText !== ''): ?>
              <span class="page-heading-sub"><?= e($subText) ?></span>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="topbar-right">
        <!-- 1. Admin Notification Center (Pending Approvals + System Notifications) -->
        <div class="notif-menu">
          <button type="button" id="prism-notif-btn" class="icon-btn" title="Trung tâm thông báo" aria-label="Trung tâm thông báo">
            <?= prism_icon('bell', 16) ?>
            <?php if ($bellTotalCount > 0): ?>
              <span id="prism-notif-badge" class="notif-dot"><?= $bellTotalCount ?></span>
            <?php else: ?>
              <span id="prism-notif-badge" class="notif-dot" style="display:none;">0</span>
            <?php endif; ?>
          </button>

          <div id="prism-notif-popover" class="notif-popover"
               data-notif-api="<?= e(url('api/notifications.php')) ?>"
               data-pending-count="0">
            <div class="notif-popover-head">
              <span class="notif-popover-title">Trung tâm thông báo</span>
              <div class="notif-head-actions" id="prism-notif-head-actions">
                <button type="button" id="prism-notif-mark-all" class="notif-mark-all-btn"<?= $unreadSystemNotifs > 0 ? '' : ' style="display:none;"' ?>>Đọc hết</button>
                <button type="button" id="prism-notif-delete-all" class="notif-clear-all-btn"<?= $totalSystemNotifs > 0 ? '' : ' style="display:none;"' ?>>Xóa tất cả</button>
              </div>
            </div>

            <!-- 2 Tabs: Tab 1 (Default) Thông báo mới | Tab 2 Cần duyệt (N) -->
            <div class="notif-popover-tabs" role="tablist">
              <button type="button" class="notif-pop-tab active" data-notif-pop-tab="new" role="tab" aria-selected="true">
                <span>Thông báo mới</span>
                <span class="notif-pop-tab-badge mono-num" id="prism-notif-tab-unread"<?= $unreadSystemNotifs > 0 ? '' : ' style="display:none;"' ?>><?= $unreadSystemNotifs ?></span>
              </button>
              <button type="button" class="notif-pop-tab" data-notif-pop-tab="pending" role="tab" aria-selected="false">
                <span>Cần duyệt</span>
                <span class="notif-pop-tab-badge <?= $totalPendingActions > 0 ? 'is-warn' : '' ?> mono-num"><?= $totalPendingActions ?></span>
              </button>
            </div>

            <div class="notif-popover-body">
              <!-- Tab 1 (Default): Own Admin Notifications strictly ordered newest first -->
              <div class="notif-pop-panel" data-notif-pop-panel="new">
                <div class="notif-list" data-notif-list>
                  <?php if (empty($systemNotifs)): ?>
                    <div class="notif-empty">Không có thông báo nào.</div>
                  <?php else: foreach ($systemNotifs as $sn):
                      $isUnread = (int)$sn['da_doc'] === 0;
                      $targetUrl = prism_notification_target_url($sn, 'quan_tri_vien');
                  ?>
                    <div class="notif-row notif-row-clickable <?= $isUnread ? 'is-unread' : '' ?>"
                         data-notif-id="<?= (int)$sn['ma_thong_bao'] ?>"
                         data-notif-href="<?= e($targetUrl) ?>"
                         role="button"
                         tabindex="0">
                      <?php if ($isUnread): ?><span class="notif-unread-bullet" aria-hidden="true"></span><?php endif; ?>
                      <div class="notif-row-content">
                        <div class="notif-row-title"><?= e($sn['tieu_de']) ?></div>
                        <div class="notif-row-desc"><?= e($sn['noi_dung']) ?></div>
                        <div class="notif-row-time"><?= format_datetime($sn['ngay_tao']) ?></div>
                      </div>
                      <div class="notif-row-actions">
                        <?php if ($isUnread): ?>
                          <button type="button" class="notif-read-btn" data-mark-read-id="<?= (int)$sn['ma_thong_bao'] ?>">Đã đọc</button>
                        <?php endif; ?>
                        <button type="button" class="notif-del-btn" data-delete-notif-id="<?= (int)$sn['ma_thong_bao'] ?>" title="Xóa thông báo" aria-label="Xóa thông báo"><?= prism_icon('trash', 13) ?></button>
                      </div>
                    </div>
                  <?php endforeach; endif; ?>
                </div>
              </div>

              <!-- Tab 2: Consolidated Pending Approvals -->
              <div class="notif-pop-panel" data-notif-pop-panel="pending" style="display:none;">
                <div class="notif-list">
                  <?php if ($totalPendingActions === 0): ?>
                    <div class="notif-empty">Không có mục nào đang chờ duyệt.</div>
                  <?php else: ?>
                    <?php foreach ($pendingRenewalsList as $ren): ?>
                      <a class="notif-row" href="<?= e(url('admin/contracts.php?q=' . urlencode($ren['so_hop_dong']))) ?>">
                        <span class="notif-row-icon"><?= prism_icon('file-text', 15) ?></span>
                        <div class="notif-row-content">
                          <div class="notif-row-title">Gia hạn HĐ: <?= e($ren['so_hop_dong']) ?></div>
                          <div class="notif-row-desc"><?= e($ren['ten_ncc']) ?> · Đề nghị +<?= (int)$ren['months'] ?> tháng</div>
                          <div class="notif-row-time"><?= e($ren['created_at_fmt']) ?></div>
                        </div>
                        <span class="notif-row-action">Duyệt →</span>
                      </a>
                    <?php endforeach; ?>

                    <?php foreach ($pendingSongsList as $ps): ?>
                      <a class="notif-row" href="<?= e(url('admin/content.php?tab=moderation')) ?>">
                        <span class="notif-row-icon"><?= prism_icon('music', 15) ?></span>
                        <div class="notif-row-content">
                          <div class="notif-row-title">Duyệt bài hát: <?= e($ps['ten_bai_hat']) ?></div>
                          <div class="notif-row-desc">Nghệ sĩ: <?= e($ps['ten_nghe_si']) ?></div>
                          <div class="notif-row-time"><?= format_datetime($ps['ngay_tao']) ?></div>
                        </div>
                        <span class="notif-row-action">Duyệt →</span>
                      </a>
                    <?php endforeach; ?>

                    <?php foreach ($pendingAlbumsList as $pa): ?>
                      <a class="notif-row" href="<?= e(url('admin/content.php?tab=albums&status=cho_duyet')) ?>">
                        <span class="notif-row-icon"><?= prism_icon('disc', 15) ?></span>
                        <div class="notif-row-content">
                          <div class="notif-row-title">Duyệt album: <?= e($pa['ten_album']) ?></div>
                          <div class="notif-row-desc">Nghệ sĩ: <?= e($pa['ten_nghe_si']) ?></div>
                          <div class="notif-row-time">Phát hành <?= (int)$pa['nam_phat_hanh'] ?></div>
                        </div>
                        <span class="notif-row-action">Duyệt →</span>
                      </a>
                    <?php endforeach; ?>

                    <?php foreach ($pendingStudentsList as $sv): ?>
                      <a class="notif-row" href="<?= e(url('admin/students.php?status=cho_duyet')) ?>">
                        <span class="notif-row-icon"><?= prism_icon('graduation-cap', 15) ?></span>
                        <div class="notif-row-content">
                          <div class="notif-row-title">Hồ sơ SV: <?= e($sv['ho_ten']) ?></div>
                          <div class="notif-row-desc"><?= e($sv['truong_hoc']) ?> · MSSV <?= e($sv['ma_so_sv']) ?></div>
                          <div class="notif-row-time"><?= format_datetime($sv['ngay_nop']) ?></div>
                        </div>
                        <span class="notif-row-action">Duyệt →</span>
                      </a>
                    <?php endforeach; ?>

                    <?php foreach ($pendingRoyaltiesList as $pr): ?>
                      <a class="notif-row" href="<?= e(url('admin/royalties.php?status=cho_thanh_toan')) ?>">
                        <span class="notif-row-icon"><?= prism_icon('receipt', 15) ?></span>
                        <div class="notif-row-content">
                          <div class="notif-row-title">Bản quyền kỳ <?= e($pr['ky_doi_soat']) ?> · <?= format_vnd($pr['so_tien_tra']) ?></div>
                          <div class="notif-row-desc">NCC: <?= e($pr['ten_ncc']) ?> (Chờ thanh toán)</div>
                          <div class="notif-row-time"><?= format_datetime($pr['ngay_tao']) ?></div>
                        </div>
                        <span class="notif-row-action">Chi trả →</span>
                      </a>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </div>
              </div>
            </div>
            <div class="notif-popover-foot">
              <a id="prism-notif-pop-footer-link" href="<?= e(url('admin/notifications.php')) ?>"
                 data-href-new="<?= e(url('admin/notifications.php?tab=new')) ?>"
                 data-href-pending="<?= e(url('admin/notifications.php?tab=pending')) ?>">Xem tất cả thông báo →</a>
            </div>
          </div>
        </div>

        <!-- 2. Admin Avatar Dropdown -->
        <div class="account-menu">
          <button type="button" id="prism-avatar-btn" class="avatar-btn" title="<?= e($user['ho_ten']) ?>">
            <?= e(user_initials($user['ho_ten'], $user['ten_vai_tro'])) ?>
          </button>
          <div id="prism-account-dropdown" class="account-dropdown">
            <div class="account-dropdown-head">
              <div class="account-dropdown-name"><?= e($user['ho_ten']) ?></div>
              <div class="account-dropdown-meta">Quản trị viên · <?= e($user['email']) ?></div>
            </div>
            <a class="account-dropdown-item" href="<?= e(url('admin/settings.php')) ?>">
              <span>Cấu hình &amp; Giao diện</span>
            </a>
            <a class="account-dropdown-item danger" href="<?= e(url('auth/logout.php')) ?>" data-no-pjax>
              <span>Đăng xuất</span>
            </a>
          </div>
        </div>
      </div>
    </header>

    <main class="content-wrap">
    <?php
    $GLOBALS['__prism_flashes'] = $flashes;
    return $user;
}

function render_admin_footer(): void
{
    ?>
    </main>
  </div><!-- /#prism-admin-pjax -->
</div><!-- /.app-shell -->

<?php render_preview_player_and_lyrics_modal(); ?>

<?php render_global_toast_and_confirm($GLOBALS['__prism_flashes'] ?? []); ?>
<script>
window.PRISM_ADMIN_BASE = <?= json_encode(url('admin/'), JSON_UNESCAPED_SLASHES) ?>;
</script>
<script src="<?= e(url('assets/js/app.js?v=27')) ?>"></script>
<script src="<?= e(url('assets/js/pjax.js?v=10')) ?>"></script>
</body>
</html>
    <?php
}
