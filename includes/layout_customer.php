<?php
declare(strict_types=1);

function render_customer_header(
    string $pageTitle,
    string $activeNav,
    ?string $searchQuery = null,
    ?string $contextSubtitle = null
): array {
    $user = require_role('khach_hang');
    $userId = (int)$user['ma_nguoi_dung'];
    $ent = get_effective_entitlement($userId);
    $unread = get_unread_notification_count($userId);
    $siteName = get_config('ten_website', 'PRISM Music');
    $flashes = flash_get();

    // Recent real notifications from thong_bao for this customer
    $notiStmt = db()->prepare(
        'SELECT ma_thong_bao, tieu_de, noi_dung, loai, da_doc, ngay_tao
         FROM thong_bao
         WHERE ma_nguoi_dung = ?
         ORDER BY ngay_tao DESC
         LIMIT 8'
    );
    $notiStmt->execute([$userId]);
    $recentNotifs = $notiStmt->fetchAll();

    // Ember Grouped Sidebar Navigation for Customer (3 groups, 6 items — synced with Provider)
    $navGroups = [
        [
            'title' => 'Âm nhạc',
            'items' => [
                'discover' => ['label' => 'Khám phá', 'icon' => 'compass', 'href' => url('customer/index.php'), 'badge' => 0],
                'library' => ['label' => 'Thư viện', 'icon' => 'library', 'href' => url('customer/library.php'), 'badge' => 0],
            ],
        ],
        [
            'title' => 'Thuê bao & Thanh toán',
            'items' => [
                'plans' => ['label' => 'Gói dịch vụ', 'icon' => 'layers', 'href' => url('customer/plans.php'), 'badge' => 0],
                'billing' => ['label' => 'Thanh toán & Hóa đơn', 'icon' => 'credit-card', 'href' => url('customer/billing.php'), 'badge' => 0],
            ],
        ],
        [
            'title' => 'Tài khoản',
            'items' => [
                'notifications' => ['label' => 'Thông báo', 'icon' => 'bell', 'href' => url('customer/notifications.php'), 'badge' => $unread],
                'settings' => ['label' => 'Cài đặt', 'icon' => 'settings', 'href' => url('customer/settings.php'), 'badge' => 0],
            ],
        ],
    ];

    $showPlayer = in_array($activeNav, ['discover', 'library', 'search', 'artist', 'album', 'browse'], true);
    $GLOBALS['__prism_customer_show_player'] = $showPlayer;

    $sidebarActiveNav = in_array($activeNav, ['search', 'artist', 'album', 'browse'], true) ? 'discover' : $activeNav;
    $globalSearchVal = $searchQuery !== null ? $searchQuery : ($activeNav === 'search' ? trim((string)($_GET['q'] ?? '')) : '');

    $adCatalog = [
        [
            'id' => 1,
            'src' => url('assets/ads/ad_01.wav'),
            'title' => 'PRISM Cao Cấp — Nghe nhạc 320kbps không quảng cáo',
            'subtitle' => 'Chỉ 59.000đ/tháng · Không quảng cáo · Tải ngoại tuyến',
        ],
        [
            'id' => 2,
            'src' => url('assets/ads/ad_02.wav'),
            'title' => 'Ưu đãi Sinh Viên — Chỉ 29.000đ/tháng trọn quyền Cao Cấp',
            'subtitle' => 'Xác minh thẻ sinh viên nhanh · 320kbps không quảng cáo',
        ],
        [
            'id' => 3,
            'src' => url('assets/ads/ad_03.wav'),
            'title' => 'PRISM Gia Đình — Chia sẻ tới 6 tài khoản chỉ 99.000đ/tháng',
            'subtitle' => '6 tài khoản độc lập · Playlist riêng tư · 320kbps',
        ],
    ];

    $playerCfg = [
        'apiBase' => url('api/music.php'),
        'downloadUrl' => url('customer/download.php'),
        'userId' => $userId,
        'quality' => (int)$ent['chat_luong'],
        'hasAds' => (bool)$ent['co_quang_cao'],
        'canOffline' => (bool)$ent['tai_ngoai_tuyen'],
        'plansUrl' => url('customer/plans.php'),
        'searchUrl' => url('customer/search.php'),
        'adCover' => url('assets/img/ad_badge.svg'),
        'ads' => $adCatalog,
    ];
    $GLOBALS['__prism_customer_player_cfg'] = $playerCfg;

    $activeIcon = match ($activeNav) {
        'search' => 'search',
        'artist' => 'user',
        'album' => 'disc',
        'browse' => 'music',
        default => 'compass',
    };
    foreach ($navGroups as $grp) {
        if (isset($grp['items'][$activeNav])) {
            $activeIcon = $grp['items'][$activeNav]['icon'];
            break;
        }
    }

    $defaultSubtitles = [
        'discover' => 'Nghe nhạc & đề xuất nổi bật',
        'browse' => 'Toàn bộ kho nhạc & bộ lọc nâng cao',
        'search' => 'Tìm bài hát, nghệ sĩ và album',
        'artist' => 'Hồ sơ nghệ sĩ & danh sách phát hành',
        'album' => 'Chi tiết album & danh sách bài hát',
        'library' => 'Playlist, yêu thích, nghệ sĩ & lịch sử',
        'plans' => 'Quản lý thuê bao & ưu đãi',
        'billing' => 'Lịch sử giao dịch & hóa đơn PDF',
        'notifications' => 'Thanh toán, nhắc hạn & lời mời nhóm',
        'settings' => 'Hồ sơ & giao diện',
    ];
    $subText = $contextSubtitle ?? ($defaultSubtitles[$activeNav] ?? '');
    ?>
<!DOCTYPE html>
<html lang="vi" data-user-id="<?= $userId ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($pageTitle) ?> — <?= e($siteName) ?></title>
  <link rel="icon" type="image/svg+xml" href="<?= e(url('assets/img/favicon.svg?v=1')) ?>">
  <link rel="shortcut icon" href="<?= e(url('assets/img/favicon.svg?v=1')) ?>">
  <?= prism_theme_head_script('dark', $userId) ?>
  <?= prism_fonts_head_links() ?>
  <link rel="stylesheet" href="<?= e(url('assets/css/prism.css?v=28')) ?>">
</head>
<body class="<?= $showPlayer ? 'player-always-visible' : '' ?>">
<div id="prism-pjax-progress" class="pjax-progress-bar" aria-hidden="true"></div>

<div class="app-shell">
  <div id="prism-sidebar-overlay" class="sidebar-overlay" onclick="PRISMApp.toggleSidebar(false)"></div>

  <!-- Persistent Sidebar (stays mounted across PJAX navigations) -->
  <aside id="prism-sidebar" class="sidebar">
    <div class="sidebar-logo">
      <a href="<?= e(url('customer/index.php')) ?>"><?= prism_logo_svg() ?></a>
      <button type="button" class="sidebar-close-btn" onclick="PRISMApp.toggleSidebar(false)" aria-label="Đóng menu"><?= prism_icon('x', 16) ?></button>
    </div>

    <nav class="sidebar-nav" aria-label="Điều hướng khách hàng">
      <?php foreach ($navGroups as $grp): ?>
        <div class="sidebar-group">
          <div class="sidebar-group-label"><?= e($grp['title']) ?></div>
          <?php foreach ($grp['items'] as $key => $item): ?>
            <a class="nav-item <?= $sidebarActiveNav === $key ? 'active' : '' ?>" data-nav-key="<?= e($key) ?>" href="<?= e($item['href']) ?>">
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
      <div class="sidebar-meta-card" id="prism-sidebar-meta-card">
        <div class="sidebar-role-label">Khách hàng</div>
        <div class="sidebar-role-name"><?= e($user['ho_ten']) ?></div>
        <div class="sidebar-plan-line"><?= e($ent['ten_goi']) ?> · <?= (int)$ent['chat_luong'] ?>kbps</div>
      </div>
    </div>
  </aside>

  <!-- PJAX Swappable Container (Topbar + Main Content; Player stays strictly OUTSIDE) -->
  <div id="prism-pjax-container"
       class="main-area"
       data-page="<?= e($sidebarActiveNav) ?>"
       data-view="<?= e($activeNav) ?>"
       data-show-player="<?= $showPlayer ? '1' : '0' ?>"
       data-player-config="<?= e(json_encode($playerCfg, JSON_UNESCAPED_SLASHES)) ?>">
    <header class="topbar topbar-customer">
      <div class="topbar-left">
        <button type="button" class="menu-toggle-btn" onclick="PRISMApp.toggleSidebar()" aria-label="Mở menu"><?= prism_icon('menu', 18) ?></button>
        <div class="topbar-title-group">
          <span class="topbar-page-icon"><?= prism_icon($activeIcon, 16) ?></span>
          <div class="topbar-title-stack">
            <h1 class="page-heading"><?= e($pageTitle) ?></h1>
            <?php if ($subText !== ''): ?>
              <span class="page-heading-sub"><?= e($subText) ?></span>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <!-- Global Spotify-Style Search Pill (PJAX debounced, keeps audio uninterrupted) -->
      <form id="prism-global-search-form" class="topbar-global-search" method="get" action="<?= e(url('customer/search.php')) ?>" role="search">
        <span class="topbar-search-icon" aria-hidden="true"><?= prism_icon('search', 15) ?></span>
        <input type="text"
               id="prism-global-search-input"
               name="q"
               value="<?= e($globalSearchVal) ?>"
               placeholder="Bạn muốn nghe gì? (Bài hát, nghệ sĩ, album...)"
               autocomplete="off"
               aria-label="Tìm kiếm bài hát, nghệ sĩ, album">
        <button type="button"
                id="prism-global-search-clear"
                class="topbar-search-clear<?= $globalSearchVal !== '' ? ' is-visible' : '' ?>"
                title="Xóa từ khóa tìm kiếm"
                aria-label="Xóa từ khóa tìm kiếm">✕</button>
      </form>

      <div class="topbar-right">
        <!-- 1. Customer Notification Center Popover -->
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
              <span class="notif-popover-title">Thông báo của bạn</span>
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
                    $targetUrl = prism_notification_target_url($rn, 'khach_hang');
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
              <a href="<?= e(url('customer/notifications.php')) ?>">Xem tất cả thông báo →</a>
            </div>
          </div>
        </div>

        <!-- 2. Customer Avatar Dropdown -->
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
              <div class="account-dropdown-meta"><?= e($ent['ten_goi']) ?> · <?= e($user['email']) ?></div>
            </div>
            <a class="account-dropdown-item" href="<?= e(url('customer/plans.php')) ?>">
              <span>Gói của tôi (<?= e($ent['ten_goi']) ?>)</span>
            </a>
            <a class="account-dropdown-item" href="<?= e(url('customer/settings.php')) ?>">
              <span>Cài đặt &amp; Giao diện</span>
            </a>
            <a class="account-dropdown-item danger" href="<?= e(url('auth/logout.php')) ?>" data-no-pjax>
              <span>Đăng xuất</span>
            </a>
          </div>
        </div>
      </div>
    </header>

    <main class="content-wrap<?= $showPlayer ? ' has-player' : '' ?>">
      <?php if ($ent['co_quang_cao']): ?>
        <div class="ad-strip">
          <div>
            <span class="badge badge-muted" style="margin-right:8px;">Gói Miễn phí</span>
            <span>Nghe tiêu chuẩn <strong class="mono-num">128 kbps</strong> · Có quảng cáo âm thanh sau mỗi 3 bài · Không hỗ trợ tải ngoại tuyến. Nâng cấp từ <strong class="mono-num">29.000đ/tháng</strong> để nghe 320 kbps không quảng cáo.</span>
          </div>
          <a class="btn btn-primary btn-sm" href="<?= e(url('customer/plans.php')) ?>">Nâng cấp</a>
        </div>
      <?php endif; ?>
    <?php
    $GLOBALS['__prism_flashes'] = $flashes;
    return ['user' => $user, 'entitlement' => $ent];
}

function render_customer_footer(array $entitlement, ?bool $showPlayer = null): void
{
    $playerCfg = $GLOBALS['__prism_customer_player_cfg'] ?? [
        'apiBase' => url('api/music.php'),
        'downloadUrl' => url('customer/download.php'),
        'userId' => 0,
        'quality' => (int)$entitlement['chat_luong'],
        'hasAds' => (bool)$entitlement['co_quang_cao'],
        'canOffline' => (bool)$entitlement['tai_ngoai_tuyen'],
        'plansUrl' => url('customer/plans.php'),
        'adCover' => url('assets/img/ad_badge.svg'),
        'ads' => [],
    ];
    ?>
    </main>
  </div><!-- /#prism-pjax-container -->
</div><!-- /.app-shell -->

<!-- Persistent Audio Player, Lyrics Overlay & Queue Drawer (mounted across ALL customer/ pages) -->
<div class="audio-player-bar" id="prism-player-bar">
  <audio id="prism-audio" preload="metadata"></audio>

  <!-- Col 1: Track Info (Clickable Cover -> Lyrics) + Snug Heart Button (12px gap) -->
  <div class="player-now">
    <button type="button" id="player-cover-trigger" class="player-cover-btn" title="Mở màn hình Đang phát & Lời bài hát" aria-label="Mở màn hình Lời bài hát">
      <img id="player-thumb" class="player-thumb" src="<?= e(asset_url('assets/covers/sontung_noi_nay_co_anh.jpg')) ?>" alt="Ảnh bìa bài hát">
    </button>
    <div class="player-meta">
      <div class="player-title-row">
        <span id="player-ad-badge" class="player-ad-badge" style="display:none;">QUẢNG CÁO · Còn 15s</span>
        <div id="player-title" class="player-title">Chọn bài hát để phát</div>
      </div>
      <a id="player-artist" class="player-artist player-artist-link" href="#">PRISM Music</a>
    </div>
    <button type="button" id="player-fav-btn" class="player-heart-btn" title="Thêm vào Yêu thích" aria-label="Yêu thích">
      <?= prism_icon('heart', 19) ?>
    </button>
  </div>

  <!-- Col 2: Strictly Centered 5-Button Transport + Smooth Progress Bar -->
  <div class="player-center">
    <div class="player-controls">
      <button type="button" id="player-shuffle-btn" class="ctrl-btn transport-toggle" title="Trộn bài (Tắt)" aria-label="Trộn bài">
        <?= prism_icon('shuffle', 15) ?>
      </button>
      <button type="button" id="player-prev-btn" class="ctrl-btn" title="Bài trước" aria-label="Bài trước">
        <?= prism_icon('skip-back', 16) ?>
      </button>
      <button type="button" id="player-play-btn" class="ctrl-btn play-main" title="Phát / Tạm dừng (Space)" aria-label="Phát hoặc tạm dừng">▶</button>
      <button type="button" id="player-next-btn" class="ctrl-btn" title="Bài tiếp theo" aria-label="Bài tiếp theo">
        <?= prism_icon('skip-forward', 16) ?>
      </button>
      <button type="button" id="player-repeat-btn" class="ctrl-btn transport-toggle" title="Lặp lại (Tắt)" aria-label="Lặp lại">
        <?= prism_icon('repeat', 15) ?>
        <span class="repeat-one-badge" aria-hidden="true">1</span>
      </button>
    </div>
    <div class="player-seek-row">
      <span id="player-current-time">0:00</span>
      <input type="range" id="player-seek" class="player-range" min="0" max="100" value="0" step="0.2" aria-label="Tiến độ bài hát">
      <span id="player-total-time">0:00</span>
    </div>
  </div>

  <!-- Col 3: Offline Download, Lyrics, Queue, Quality, Mute Button & Volume -->
  <div class="player-right">
    <button type="button" id="player-download-btn"
            class="ctrl-btn<?= $entitlement['tai_ngoai_tuyen'] ? '' : ' is-locked' ?>"
            title="<?= $entitlement['tai_ngoai_tuyen'] ? 'Tải ngoại tuyến (320kbps)' : 'Nâng cấp gói trả phí để tải nhạc ngoại tuyến' ?>"
            aria-label="Tải ngoại tuyến">
      <span class="dl-btn-icon">
        <?= prism_icon('download', 15) ?>
        <span id="player-dl-lock" class="dl-lock-badge" aria-hidden="true"<?= $entitlement['tai_ngoai_tuyen'] ? ' style="display:none;"' : '' ?>><?= prism_icon('lock', 9) ?></span>
      </span>
    </button>
    <button type="button" id="player-lyrics-btn" class="ctrl-btn" title="Lời bài hát toàn màn hình (L)" aria-label="Lời bài hát">
      <?= prism_icon('mic', 15) ?>
    </button>
    <button type="button" id="player-queue-btn" class="ctrl-btn" title="Hàng đợi phát" aria-label="Hàng đợi phát">
      <?= prism_icon('list-music', 15) ?>
    </button>
    <button type="button" id="player-pl-btn" class="ctrl-btn" title="Thêm vào Playlist" aria-label="Thêm vào Playlist">
      <?= prism_icon('list-plus', 15) ?>
    </button>
    <a id="player-ad-upgrade-link" class="btn btn-primary btn-sm player-ad-upgrade-btn" href="<?= e(url('customer/plans.php')) ?>" style="display:none;">Tắt quảng cáo</a>
    <span id="player-quality-badge" class="badge <?= $entitlement['chat_luong'] >= 320 ? 'badge-lime' : 'badge-muted' ?> mono-num"><?= (int)$entitlement['chat_luong'] ?>kbps</span>
    <div class="player-volume-wrap">
      <button type="button" id="player-mute-btn" class="ctrl-btn player-mute-btn" title="Tắt tiếng (M)" aria-label="Tắt hoặc bật tiếng">
        <?= prism_icon('volume-2', 16) ?>
      </button>
      <input type="range" id="player-volume" class="player-range player-volume-range" min="0" max="1" step="0.02" value="0.8" aria-label="Âm lượng">
    </div>
  </div>
</div>

<!-- Immersive Full-Viewport Lyrics & Now Playing Overlay -->
<div id="lyrics-overlay" class="lyrics-overlay" aria-hidden="true">
  <div id="lyrics-ambient-bg" class="lyrics-ambient-bg" aria-hidden="true"></div>
  <div class="lyrics-shell">
    <div class="lyrics-topbar">
      <div class="lyrics-brand-label">
        <span class="lyrics-live-dot"></span>
        <span>Đang phát · Lời bài hát</span>
      </div>
      <div class="lyrics-tab-pills" role="tablist">
        <button type="button" class="lyrics-tab-pill active" data-lyrics-tab="lyrics">Lời bài hát</button>
        <button type="button" class="lyrics-tab-pill" data-lyrics-tab="queue">Tiếp theo trong hàng đợi</button>
      </div>
      <button type="button" id="lyrics-close-btn" class="btn btn-secondary btn-sm">
        <?= prism_icon('x', 14) ?> Thu gọn (Esc)
      </button>
    </div>

    <div class="lyrics-body-grid">
      <div class="lyrics-left-col">
        <div class="lyrics-art-card">
          <img id="lyrics-cover" class="lyrics-cover-img" src="<?= e(asset_url('assets/covers/sontung_noi_nay_co_anh.jpg')) ?>" alt="Ảnh bìa bài hát">
          <h2 id="lyrics-title" class="lyrics-track-title">Chọn bài hát để phát</h2>
          <a id="lyrics-artist" class="lyrics-track-artist lyrics-artist-link" href="#">PRISM Music</a>
          <div id="lyrics-meta" class="lyrics-track-meta mono-meta"></div>
          <div class="lyrics-quick-actions">
            <button type="button" id="lyrics-fav-btn" class="btn btn-secondary btn-sm lyrics-heart-btn">
              <?= prism_icon('heart', 15) ?> <span>Yêu thích</span>
            </button>
            <button type="button" id="lyrics-pl-btn" class="btn btn-secondary btn-sm">
              <?= prism_icon('list-plus', 15) ?> <span>+ Playlist</span>
            </button>
            <button type="button" id="lyrics-dl-btn"
                    class="btn btn-secondary btn-sm<?= $entitlement['tai_ngoai_tuyen'] ? '' : ' is-locked' ?>"
                    title="<?= $entitlement['tai_ngoai_tuyen'] ? 'Tải ngoại tuyến (320kbps)' : 'Nâng cấp gói trả phí để tải nhạc ngoại tuyến' ?>">
              <?= prism_icon($entitlement['tai_ngoai_tuyen'] ? 'download' : 'lock', 14) ?> <span>Tải ngoại tuyến</span>
            </button>
          </div>
        </div>
      </div>

      <div class="lyrics-right-col">
        <div id="lyrics-panel-text" class="lyrics-scroll-pane">
          <div id="lyrics-lines-wrap" class="lyrics-lines-wrap"></div>
        </div>
        <div id="lyrics-panel-queue" class="lyrics-scroll-pane" style="display:none;">
          <div id="lyrics-inline-queue" class="lyrics-inline-queue"></div>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Queue Slide-Over Drawer (Right side, above Player) -->
<div id="queue-drawer-backdrop" class="queue-drawer-backdrop" onclick="if(event.target===this)PRISMPlayer.toggleQueue(false)">
  <aside id="queue-drawer" class="queue-drawer" aria-label="Hàng đợi phát">
    <div class="queue-drawer-head">
      <div>
        <div class="modal-kicker" style="margin-bottom:2px;">Danh sách phát</div>
        <h3 class="panel-title" style="margin:0;">Hàng đợi phát</h3>
      </div>
      <div style="display:flex;align-items:center;gap:8px;">
        <span id="queue-count-badge" class="badge badge-muted mono-num">0 bài</span>
        <button type="button" class="modal-close-btn" style="position:static;" onclick="PRISMPlayer.toggleQueue(false)" aria-label="Đóng hàng đợi"><?= prism_icon('x', 16) ?></button>
      </div>
    </div>
    <div id="queue-drawer-body" class="queue-drawer-body"></div>
  </aside>
</div>

<!-- Add to Playlist Modal -->
<div id="playlist-modal" class="modal-backdrop" onclick="if(event.target===this)PRISMApp.closeModal('playlist-modal')">
  <div class="modal-box">
    <button type="button" class="modal-close-btn" onclick="PRISMApp.closeModal('playlist-modal')"><?= prism_icon('x', 16) ?></button>
    <div class="modal-kicker">Thư viện cá nhân</div>
    <h3 class="modal-title">Thêm vào Playlist</h3>
    <input type="hidden" id="pl-modal-song-id" value="">
    <div id="pl-modal-list" style="margin-bottom:16px;"></div>
    <form id="pl-quick-create-form" data-no-pjax style="border-top:1px solid var(--border);padding-top:16px;">
      <label class="form-label">Hoặc tạo playlist mới</label>
      <div style="display:flex;gap:8px;">
        <input type="text" id="pl-quick-name" class="form-control" placeholder="Tên playlist mới" required>
        <button type="submit" class="btn btn-primary btn-sm">Tạo và thêm</button>
      </div>
    </form>
  </div>
</div>

<?php render_global_toast_and_confirm($GLOBALS['__prism_flashes'] ?? []); ?>

<script>
window.PRISM_USER_ID = <?= (int)($playerCfg['userId'] ?? 0) ?>;
window.PRISM_PLAYER_CONFIG = <?= json_encode($playerCfg, JSON_UNESCAPED_SLASHES) ?>;
window.PRISM_CUSTOMER_BASE = <?= json_encode(url('customer/'), JSON_UNESCAPED_SLASHES) ?>;
</script>
<script src="<?= e(url('assets/js/app.js?v=27')) ?>"></script>
<script src="<?= e(url('assets/js/player.js?v=17')) ?>"></script>
<script src="<?= e(url('assets/js/pjax.js?v=10')) ?>"></script>
</body>
</html>
    <?php
}
