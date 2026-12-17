<?php
declare(strict_types=1);

function render_provider_header(
    string $pageTitle,
    string $activeNav,
    ?string $headingOverride = null,
    ?string $contextSubtitle = null
): array {
    $user = require_role('nha_cung_cap');
    $userId = (int)$user['ma_nguoi_dung'];
    $unread = get_unread_notification_count($userId);
    $siteName = get_config('ten_website', 'PRISM Music');
    $flashes = flash_get();

    // Recent real notifications from thong_bao for this provider
    $notiStmt = db()->prepare(
        'SELECT ma_thong_bao, tieu_de, noi_dung, loai, da_doc, ngay_tao
         FROM thong_bao
         WHERE ma_nguoi_dung = ?
         ORDER BY ngay_tao DESC
         LIMIT 8'
    );
    $notiStmt->execute([$userId]);
    $recentNotifs = $notiStmt->fetchAll();

    // Ember Grouped Sidebar Navigation for Provider (3 groups, 6 items)
    $navGroups = [
        [
            'title' => 'Tổng quan',
            'items' => [
                'dashboard' => ['label' => 'Tổng quan', 'icon' => 'layout-grid', 'href' => url('provider/index.php'), 'badge' => 0],
            ],
        ],
        [
            'title' => 'Nội dung & Hiệu suất',
            'items' => [
                'works' => ['label' => 'Quản lý tác phẩm', 'icon' => 'music', 'href' => url('provider/works.php'), 'badge' => 0],
                'stats' => ['label' => 'Thống kê lượt nghe', 'icon' => 'bar-chart', 'href' => url('provider/stats.php'), 'badge' => 0],
            ],
        ],
        [
            'title' => 'Tài chính & Tài khoản',
            'items' => [
                'royalties' => ['label' => 'Phí bản quyền', 'icon' => 'receipt', 'href' => url('provider/royalties.php'), 'badge' => 0],
                'notifications' => ['label' => 'Thông báo', 'icon' => 'bell', 'href' => url('provider/notifications.php'), 'badge' => $unread],
                'settings' => ['label' => 'Cài đặt', 'icon' => 'settings', 'href' => url('provider/settings.php'), 'badge' => 0],
            ],
        ],
    ];

    $activeIcon = 'layout-grid';
    foreach ($navGroups as $grp) {
        if (isset($grp['items'][$activeNav])) {
            $activeIcon = $grp['items'][$activeNav]['icon'];
            break;
        }
    }

    $defaultSubtitles = [
        'dashboard' => 'Hiệu suất phát hành âm nhạc',
        'works' => 'Bài hát, album & hồ sơ nghệ sĩ',
        'stats' => 'Phân tích lượt nghe thực tế',
        'royalties' => 'Hợp đồng & đối soát chi trả',
        'notifications' => 'Kiểm duyệt tác phẩm & đối soát bản quyền',
        'settings' => 'Hồ sơ đơn vị & giao diện',
    ];
    $subText = $contextSubtitle ?? ($defaultSubtitles[$activeNav] ?? '');
    ?>
<!DOCTYPE html>
<html lang="vi" data-user-id="<?= $userId ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($pageTitle) ?> — Nhà cung cấp <?= e($siteName) ?></title>
  <link rel="icon" type="image/svg+xml" href="<?= e(url('assets/img/favicon.svg?v=1')) ?>">
  <link rel="shortcut icon" href="<?= e(url('assets/img/favicon.svg?v=1')) ?>">
  <?= prism_theme_head_script('dark', $userId) ?>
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
      <a href="<?= e(url('provider/index.php')) ?>"><?= prism_logo_svg() ?></a>
      <button type="button" class="sidebar-close-btn" onclick="PRISMApp.toggleSidebar(false)" aria-label="Đóng menu"><?= prism_icon('x', 16) ?></button>
    </div>

    <nav class="sidebar-nav" aria-label="Điều hướng nhà cung cấp">
      <?php foreach ($navGroups as $grp): ?>
        <div class="sidebar-group">
          <div class="sidebar-group-label"><?= e($grp['title']) ?></div>
          <?php foreach ($grp['items'] as $key => $item): ?>
            <a class="nav-item <?= $activeNav === $key ? 'active' : '' ?>"
               data-nav-key="<?= e($key) ?>"
               href="<?= e($item['href']) ?>">
              <span class="nav-item-main">
                <span class="nav-item-icon"><?= prism_icon($item['icon'], 16) ?></span>
                <span class="nav-item-label"><?= e($item['label']) ?></span>
              </span>
              <?php if ($key === 'notifications'): ?>
                <span class="nav-count" data-sidebar-notif-count<?= $item['badge'] > 0 ? '' : ' style="display:none;"' ?>><?= $item['badge'] ?></span>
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
        <div class="sidebar-role-label">Nhà cung cấp nội dung</div>
        <div class="sidebar-role-name"><?= e($user['ho_ten']) ?></div>
        <div class="sidebar-plan-line">Đối tác bản quyền PRISM</div>
      </div>
    </div>
  </aside>

  <!-- PJAX Swappable Container for Provider Portal (keeps Preview Audio Bar uninterrupted outside!) -->
  <div id="prism-provider-pjax" class="main-area" data-page="<?= e($activeNav) ?>">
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
        <!-- 1. Provider Notification Center Popover -->
        <div class="notif-menu">
          <button type="button" id="prism-notif-btn" class="icon-btn" title="Thông báo" aria-label="Thông báo">
            <?= prism_icon('bell', 16) ?>
            <?php if ($unread > 0): ?>
              <span id="prism-notif-badge" class="notif-dot"><?= $unread ?></span>
            <?php else: ?>
              <span id="prism-notif-badge" class="notif-dot" style="display:none;">0</span>
            <?php endif; ?>
          </button>

          <div id="prism-notif-popover" class="notif-popover"
               data-notif-api="<?= e(url('api/notifications.php')) ?>"
               data-pending-count="0">
            <div class="notif-popover-head">
              <span class="notif-popover-title">Thông báo nhà cung cấp</span>
              <div class="notif-head-actions">
                <button type="button" id="prism-notif-mark-all" class="notif-mark-all-btn"<?= $unread > 0 ? '' : ' style="display:none;"' ?>>Đọc hết</button>
                <button type="button" id="prism-notif-delete-all" class="notif-clear-all-btn"<?= !empty($recentNotifs) ? '' : ' style="display:none;"' ?>>Xóa tất cả</button>
              </div>
            </div>
            <div class="notif-popover-body">
              <div class="notif-list" data-notif-list>
                <?php if (empty($recentNotifs)): ?>
                  <div class="notif-empty">Không có thông báo nào.</div>
                <?php else: foreach ($recentNotifs as $rn):
                    $isUnread = (int)$rn['da_doc'] === 0;
                    $targetUrl = prism_notification_target_url($rn, 'nha_cung_cap');
                ?>
                  <div class="notif-row notif-row-clickable <?= $isUnread ? 'is-unread' : '' ?>"
                       data-notif-id="<?= (int)$rn['ma_thong_bao'] ?>"
                       data-notif-href="<?= e($targetUrl) ?>"
                       role="button"
                       tabindex="0">
                    <div class="notif-row-content">
                      <div class="notif-row-title"><?= e($rn['tieu_de']) ?></div>
                      <div class="notif-row-desc"><?= e($rn['noi_dung']) ?></div>
                      <div class="notif-row-time"><?= format_datetime($rn['ngay_tao']) ?></div>
                    </div>
                    <div class="notif-row-actions">
                      <?php if ($isUnread): ?>
                        <button type="button" class="notif-read-btn" data-mark-read-id="<?= (int)$rn['ma_thong_bao'] ?>">Đã đọc</button>
                      <?php endif; ?>
                      <button type="button" class="notif-del-btn" data-delete-notif-id="<?= (int)$rn['ma_thong_bao'] ?>" title="Xóa thông báo" aria-label="Xóa thông báo"><?= prism_icon('trash', 13) ?></button>
                    </div>
                  </div>
                <?php endforeach; endif; ?>
              </div>
            </div>
            <div class="notif-popover-foot">
              <a href="<?= e(url('provider/notifications.php')) ?>">Xem tất cả thông báo →</a>
            </div>
          </div>
        </div>

        <!-- 2. Provider Avatar Dropdown -->
        <div class="account-menu">
          <button type="button" id="prism-avatar-btn" class="avatar-btn" title="<?= e($user['ho_ten']) ?>">
            <?php if (!empty($user['url_anh_dai_dien'])): ?>
              <img src="<?= e(asset_url($user['url_anh_dai_dien'])) ?>" alt="Avatar">
            <?php else: ?>
              <?= e(user_initials($user['ho_ten'])) ?>
            <?php endif; ?>
          </button>
          <div id="prism-account-dropdown" class="account-dropdown">
            <div class="account-dropdown-head">
              <div class="account-dropdown-name"><?= e($user['ho_ten']) ?></div>
              <div class="account-dropdown-meta">Nhà cung cấp · <?= e($user['email']) ?></div>
            </div>
            <a class="account-dropdown-item" href="<?= e(url('provider/royalties.php')) ?>">
              <span>Phí bản quyền</span>
            </a>
            <a class="account-dropdown-item" href="<?= e(url('provider/settings.php')) ?>">
              <span>Cài đặt &amp; Giao diện</span>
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

function render_provider_footer(): void
{
    ?>
    </main>
  </div><!-- /#prism-provider-pjax -->
</div><!-- /.app-shell -->

<?php render_preview_player_and_lyrics_modal(); ?>

<?php render_global_toast_and_confirm($GLOBALS['__prism_flashes'] ?? []); ?>
<script>
window.PRISM_PROVIDER_BASE = <?= json_encode(url('provider/'), JSON_UNESCAPED_SLASHES) ?>;
</script>
<script src="<?= e(url('assets/js/app.js?v=27')) ?>"></script>
<script src="<?= e(url('assets/js/pjax.js?v=10')) ?>"></script>
</body>
</html>
    <?php
}
