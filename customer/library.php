<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_customer.php';
require_once PRISM_ROOT . '/includes/customer_music_helpers.php';

$user = require_role('khach_hang');
$userId = (int)$user['ma_nguoi_dung'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'create_playlist') {
        $name = trim((string)($_POST['ten_dsp'] ?? ''));
        $isPublic = isset($_POST['la_cong_khai']) ? 1 : 0;
        if ($name === '') {
            flash_set('error', 'Vui lòng nhập tên playlist.');
        } else {
            db()->prepare('INSERT INTO danh_sach_phat (ma_nguoi_dung, ten_dsp, la_cong_khai) VALUES (?, ?, ?)')
                ->execute([$userId, $name, $isPublic]);
            $newPlId = (int)db()->lastInsertId();
            flash_set('success', 'Đã tạo playlist "' . $name . '" thành công.');
            redirect('customer/library.php?tab=playlists&pl=' . $newPlId);
        }
        redirect('customer/library.php?tab=playlists');
    } elseif ($action === 'rename_playlist') {
        $id = (int)($_POST['ma_dsp'] ?? 0);
        $name = trim((string)($_POST['ten_dsp'] ?? ''));
        $isPublic = isset($_POST['la_cong_khai']) ? 1 : 0;
        if ($id > 0 && $name !== '') {
            db()->prepare('UPDATE danh_sach_phat SET ten_dsp = ?, la_cong_khai = ? WHERE ma_dsp = ? AND ma_nguoi_dung = ?')
                ->execute([$name, $isPublic, $id, $userId]);
            flash_set('success', 'Đã cập nhật thông tin playlist.');
        }
        redirect('customer/library.php?tab=playlists&pl=' . $id);
    } elseif ($action === 'delete_playlist') {
        $id = (int)($_POST['ma_dsp'] ?? 0);
        db()->prepare('DELETE FROM danh_sach_phat WHERE ma_dsp = ? AND ma_nguoi_dung = ?')->execute([$id, $userId]);
        flash_set('info', 'Đã xóa playlist.');
        redirect('customer/library.php?tab=playlists');
    } elseif ($action === 'remove_from_playlist') {
        $plId = (int)($_POST['ma_dsp'] ?? 0);
        $songId = (int)($_POST['ma_bai_hat'] ?? 0);
        $own = db()->prepare('SELECT ma_dsp FROM danh_sach_phat WHERE ma_dsp = ? AND ma_nguoi_dung = ?');
        $own->execute([$plId, $userId]);
        if ($own->fetch()) {
            db()->prepare('DELETE FROM bai_trong_playlist WHERE ma_dsp = ? AND ma_bai_hat = ?')->execute([$plId, $songId]);
            flash_set('info', 'Đã xóa bài hát khỏi playlist.');
        }
        redirect('customer/library.php?tab=playlists&pl=' . $plId);
    }
}

$tab = $_GET['tab'] ?? 'playlists';
if (!in_array($tab, ['playlists', 'favorites', 'artists', 'history'], true)) {
    $tab = 'playlists';
}
$q = trim((string)($_GET['q'] ?? ''));
$qLower = mb_strtolower($q, 'UTF-8');

$ctx = render_customer_header('Thư viện của tôi', 'library');
$ent = $ctx['entitlement'];

$favIds = prism_get_user_fav_ids($userId);
$followedArtistIds = prism_get_user_followed_artist_ids($userId);
$songPub = prism_sql_song_public('bh', 'ns');
$artistLic = prism_sql_active_copyright_exists('ns.ma_nguoi_dung');

$matchText = static function (array $fields) use ($qLower): bool {
    if ($qLower === '') return true;
    foreach ($fields as $f) {
        if ($f !== null && str_contains(mb_strtolower((string)$f, 'UTF-8'), $qLower)) {
            return true;
        }
    }
    return false;
};

// 1. Playlists (count & display only approved + licensed songs; rows remain preserved in DB)
$plStmt = db()->prepare(
    "SELECT dsp.*,
            (SELECT COUNT(*)
             FROM bai_trong_playlist btp
             JOIN bai_hat bh ON bh.ma_bai_hat = btp.ma_bai_hat
             JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
             WHERE btp.ma_dsp = dsp.ma_dsp AND {$songPub}) AS so_bai
     FROM danh_sach_phat dsp
     WHERE dsp.ma_nguoi_dung = ?
     ORDER BY dsp.ma_dsp DESC"
);
$plStmt->execute([$userId]);
$allPlaylists = $plStmt->fetchAll();
$playlists = $tab === 'playlists'
    ? array_values(array_filter($allPlaylists, static fn(array $p): bool => $matchText([$p['ten_dsp']])))
    : $allPlaylists;

$selectedPlId = (int)($_GET['pl'] ?? ($playlists[0]['ma_dsp'] ?? 0));
$selectedPl = null;
$plSongs = [];
foreach ($allPlaylists as $p) {
    if ((int)$p['ma_dsp'] === $selectedPlId) {
        $selectedPl = $p;
        break;
    }
}
if ($selectedPl) {
    $sStmt = db()->prepare(
        "SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album, btp.ngay_them
         FROM bai_trong_playlist btp
         JOIN bai_hat bh ON bh.ma_bai_hat = btp.ma_bai_hat
         JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
         JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
         LEFT JOIN album al ON al.ma_album = bh.ma_album
         WHERE btp.ma_dsp = ? AND {$songPub}
         ORDER BY btp.thu_tu ASC, btp.ngay_them DESC"
    );
    $sStmt->execute([$selectedPlId]);
    $plSongs = $sStmt->fetchAll();
}

// 2. Favorites (paginated 15/page — only approved + licensed songs)
$favSongsStmt = db()->prepare(
    "SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album, yt.ngay_them
     FROM yeu_thich yt
     JOIN bai_hat bh ON bh.ma_bai_hat = yt.ma_bai_hat
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
     LEFT JOIN album al ON al.ma_album = bh.ma_album
     WHERE yt.ma_nguoi_dung = ? AND {$songPub}
     ORDER BY yt.ngay_them DESC"
);
$favSongsStmt->execute([$userId]);
$allFavSongs = $favSongsStmt->fetchAll();
$filteredFavSongs = $tab === 'favorites'
    ? array_values(array_filter($allFavSongs, static fn(array $s): bool => $matchText([$s['ten_bai_hat'], $s['ten_nghe_si'], $s['ten_the_loai']])))
    : $allFavSongs;
$favPage = paginate_slice($filteredFavSongs, 15);
$favSongs = $favPage['items'];

// 3. Followed Artists (strictly with active copyright + >= 1 approved song)
$folStmt = db()->prepare(
    "SELECT ns.*, td.ngay_theo_doi,
            (SELECT COUNT(*) FROM bai_hat bh WHERE bh.ma_nghe_si = ns.ma_nghe_si AND bh.trang_thai = 'da_duyet') AS so_bai,
            (SELECT COALESCE(SUM(bh.luot_nghe), 0) FROM bai_hat bh WHERE bh.ma_nghe_si = ns.ma_nghe_si AND bh.trang_thai = 'da_duyet') AS tong_luot
     FROM theo_doi_nghe_si td
     JOIN nghe_si ns ON ns.ma_nghe_si = td.ma_nghe_si AND ns.trang_thai = 'hoat_dong'
     WHERE td.ma_nguoi_dung = ?
       AND {$artistLic}
       AND EXISTS (SELECT 1 FROM bai_hat bh_pub WHERE bh_pub.ma_nghe_si = ns.ma_nghe_si AND bh_pub.trang_thai = 'da_duyet')
     ORDER BY td.ngay_theo_doi DESC, ns.ten_nghe_si ASC"
);
$folStmt->execute([$userId]);
$allFollowedArtists = $folStmt->fetchAll();
$followedArtists = $tab === 'artists'
    ? array_values(array_filter($allFollowedArtists, static fn(array $a): bool => $matchText([$a['ten_nghe_si'], $a['quoc_gia']])))
    : $allFollowedArtists;

$followedArtistTracks = [];
$suggestedArtists = [];
if ($tab === 'artists') {
    foreach ($followedArtists as $fa) {
        $aid = (int)$fa['ma_nghe_si'];
        $st = db()->prepare(
            "SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album
             FROM bai_hat bh
             JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
             JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
             LEFT JOIN album al ON al.ma_album = bh.ma_album
             WHERE {$songPub} AND bh.ma_nghe_si = ?
             ORDER BY bh.luot_nghe DESC LIMIT 20"
        );
        $st->execute([$aid]);
        $followedArtistTracks[$aid] = array_map(static fn(array $r): array => prism_build_track_payload($r, $favIds), $st->fetchAll());
    }
    if (empty($allFollowedArtists)) {
        $suggestedArtists = db()->query(
            "SELECT ns.*,
                    (SELECT COUNT(*) FROM bai_hat bh WHERE bh.ma_nghe_si = ns.ma_nghe_si AND bh.trang_thai = 'da_duyet') AS so_bai,
                    (SELECT COALESCE(SUM(bh.luot_nghe), 0) FROM bai_hat bh WHERE bh.ma_nghe_si = ns.ma_nghe_si AND bh.trang_thai = 'da_duyet') AS tong_luot
             FROM nghe_si ns
             WHERE ns.trang_thai = 'hoat_dong'
               AND {$artistLic}
               AND EXISTS (SELECT 1 FROM bai_hat bh_pub WHERE bh_pub.ma_nghe_si = ns.ma_nghe_si AND bh_pub.trang_thai = 'da_duyet')
             ORDER BY tong_luot DESC
             LIMIT 4"
        )->fetchAll();
    }
}

// 4. Listening History (SQL COUNT + LIMIT/OFFSET 15/page — only approved + licensed songs)
$histTotalAllStmt = db()->prepare(
    "SELECT COUNT(*)
     FROM lich_su_nghe lsn
     JOIN bai_hat bh ON bh.ma_bai_hat = lsn.ma_bai_hat
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     WHERE lsn.ma_nguoi_dung = ? AND {$songPub}"
);
$histTotalAllStmt->execute([$userId]);
$totalHistoryAll = (int)$histTotalAllStmt->fetchColumn();

$histWhere = ['lsn.ma_nguoi_dung = ?', $songPub];
$histParams = [$userId];
if ($tab === 'history' && $q !== '') {
    $histWhere[] = '(bh.ten_bai_hat LIKE ? OR ns.ten_nghe_si LIKE ?)';
    $like = '%' . $q . '%';
    array_push($histParams, $like, $like);
}
$histCntStmt = db()->prepare(
    'SELECT COUNT(*)
     FROM lich_su_nghe lsn
     JOIN bai_hat bh ON bh.ma_bai_hat = lsn.ma_bai_hat
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     WHERE ' . implode(' AND ', $histWhere)
);
$histCntStmt->execute($histParams);
$filteredHistoryCount = (int)$histCntStmt->fetchColumn();
$histPag = paginate_params($filteredHistoryCount, 15);

$history = [];
if ($tab === 'history') {
    $histStmt = db()->prepare(
        "SELECT lsn.*, bh.ma_nghe_si, bh.ma_album, bh.ma_the_loai, bh.ten_bai_hat, bh.url_anh_bia, bh.url_mp3_128, bh.url_mp3_320, bh.thoi_luong_giay, bh.luot_nghe,
                ns.ten_nghe_si, tl.ten_the_loai, al.ten_album
         FROM lich_su_nghe lsn
         JOIN bai_hat bh ON bh.ma_bai_hat = lsn.ma_bai_hat
         JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
         JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
         LEFT JOIN album al ON al.ma_album = bh.ma_album
         WHERE " . implode(' AND ', $histWhere) . "
         ORDER BY lsn.thoi_gian_nghe DESC, lsn.ma_lich_su DESC
         LIMIT {$histPag['limit']} OFFSET {$histPag['offset']}"
    );
    $histStmt->execute($histParams);
    $history = $histStmt->fetchAll();
}

$searchPlaceholder = match ($tab) {
    'playlists' => 'Tìm tên playlist',
    'artists' => 'Tìm tên nghệ sĩ đang theo dõi',
    default => 'Tìm bài hát, nghệ sĩ',
};
$filteredResultCount = match ($tab) {
    'playlists' => count($playlists),
    'favorites' => $favPage['meta']['total_rows'],
    'artists' => count($followedArtists),
    default => $filteredHistoryCount,
};
?>

<div class="tab-bar">
  <a class="tab-btn <?= $tab === 'playlists' ? 'active' : '' ?>" href="<?= e(url('customer/library.php?tab=playlists')) ?>">
    <span class="tab-btn-icon"><?= prism_icon('list-music', 15) ?></span>
    <span>Playlist của tôi (<?= count($allPlaylists) ?>)</span>
  </a>
  <a class="tab-btn <?= $tab === 'favorites' ? 'active' : '' ?>" href="<?= e(url('customer/library.php?tab=favorites')) ?>">
    <span class="tab-btn-icon"><?= prism_icon('heart', 15) ?></span>
    <span>Bài hát yêu thích (<?= count($allFavSongs) ?>)</span>
  </a>
  <a class="tab-btn <?= $tab === 'artists' ? 'active' : '' ?>" href="<?= e(url('customer/library.php?tab=artists')) ?>">
    <span class="tab-btn-icon"><?= prism_icon('user-check', 15) ?></span>
    <span>Nghệ sĩ yêu thích (<span data-user-follow-count><?= count($allFollowedArtists) ?></span>)</span>
  </a>
  <a class="tab-btn <?= $tab === 'history' ? 'active' : '' ?>" href="<?= e(url('customer/library.php?tab=history')) ?>">
    <span class="tab-btn-icon"><?= prism_icon('history', 15) ?></span>
    <span>Lịch sử nghe (<?= number_format($totalHistoryAll, 0, ',', '.') ?>)</span>
  </a>
</div>

<!-- List-First Toolbar -->
<div class="table-toolbar">
  <form method="get" action="<?= e(url('customer/library.php')) ?>" class="toolbar-filters">
    <input type="hidden" name="tab" value="<?= e($tab) ?>">
    <?php if ($tab === 'playlists' && $selectedPlId > 0): ?>
      <input type="hidden" name="pl" value="<?= $selectedPlId ?>">
    <?php endif; ?>
    <div class="search-box">
      <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
      <input type="text" name="q" value="<?= e($q) ?>" placeholder="<?= e($searchPlaceholder) ?>">
      <?php if ($q !== ''): ?>
        <a class="search-clear-btn" href="<?= e(url('customer/library.php?tab=' . urlencode($tab))) ?>" title="Xóa từ khóa">×</a>
      <?php endif; ?>
    </div>
  </form>
  <div class="toolbar-actions">
    <button type="button" class="btn btn-primary" onclick="PRISMApp.openModal('create-playlist-modal')">+ Tạo Playlist mới</button>
  </div>
</div>

<?php if ($q !== ''): ?>
  <div class="filter-result-bar">
    <span>Đang hiển thị <strong><?= number_format((int)$filteredResultCount, 0, ',', '.') ?></strong> kết quả cho "<?= e($q) ?>"</span>
    <a class="btn btn-secondary btn-sm" href="<?= e(url('customer/library.php?tab=' . urlencode($tab))) ?>">Xóa bộ lọc</a>
  </div>
<?php endif; ?>

<?php if ($tab === 'playlists'):
    $pickerOpenByDefault = ($selectedPl && count($plSongs) === 0);
?>
  <div id="library-workspace" class="library-workspace<?= $pickerOpenByDefault ? ' is-picker-open' : '' ?>">
    <!-- Column 1 (240px): Playlist List -->
    <section class="panel" style="margin-bottom:0;">
      <div class="panel-header" style="margin-bottom:14px;">
        <div>
          <h2 class="panel-title">Danh sách Playlist</h2>
          <div class="panel-sub"><?= count($playlists) ?> playlist cá nhân</div>
        </div>
      </div>

      <?php if (empty($playlists)): ?>
        <?= render_empty_state(
            'Chưa có playlist phù hợp',
            $q !== '' ? 'Không có playlist nào khớp từ khóa hiện tại.' : 'Tạo playlist đầu tiên để sắp xếp các bản nhạc yêu thích.',
            '<button type="button" class="btn btn-primary btn-sm" onclick="PRISMApp.openModal(\'create-playlist-modal\')">+ Tạo Playlist mới</button>'
        ) ?>
      <?php else: ?>
        <div style="display:flex;flex-direction:column;gap:8px;">
          <?php foreach ($playlists as $pl):
              $isSel = $selectedPlId === (int)$pl['ma_dsp'];
          ?>
            <a href="<?= e(url('customer/library.php?tab=playlists&pl=' . (int)$pl['ma_dsp'])) ?>"
               style="display:flex;justify-content:space-between;align-items:center;padding:12px 14px;border-radius:var(--radius-md);border:1px solid <?= $isSel ? 'var(--accent-border)' : 'var(--border)' ?>;background:<?= $isSel ? 'var(--nav-active-bg)' : 'var(--bg-elevated)' ?>;box-shadow:<?= $isSel ? 'var(--nav-active-shadow)' : 'none' ?>;">
              <div style="min-width:0;">
                <div style="font-weight:600;font-size:13.5px;color:var(--text-primary);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?= e($pl['ten_dsp']) ?></div>
                <div class="mono-meta" style="margin-top:2px;">
                  <span data-pl-sidebar-count="<?= (int)$pl['ma_dsp'] ?>"><?= (int)$pl['so_bai'] ?></span> bài · <?= (int)$pl['la_cong_khai'] ? 'Công khai' : 'Riêng tư' ?>
                </div>
              </div>
              <span style="color:<?= $isSel ? 'var(--accent-ink)' : 'var(--text-muted)' ?>;"><?= prism_icon('arrow-right', 15) ?></span>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

    <!-- Column 2 (1fr): Selected Playlist Header + Tracks Table -->
    <section class="panel" style="margin-bottom:0;min-width:0;">
      <?php if (!$selectedPl): ?>
        <?= render_empty_state('Chưa chọn Playlist', 'Chọn một playlist ở cột bên trái hoặc tạo playlist mới để thêm bài hát.') ?>
      <?php else:
          $plId = (int)$selectedPl['ma_dsp'];
          $plQueuePayloads = array_map(static fn(array $row): array => prism_build_track_payload($row, $favIds), $plSongs);
          $plTotalDuration = array_sum(array_map(static fn(array $row): int => (int)$row['thoi_luong_giay'], $plSongs));
          $collageCovers = array_slice(array_map(static fn(array $row): string => asset_url($row['url_anh_bia']), $plSongs), 0, 4);
      ?>
        <div class="playlist-hero-head">
          <div class="playlist-hero-left">
            <div class="playlist-collage <?= count($collageCovers) >= 2 ? 'is-grid' : '' ?>">
              <?php if (empty($collageCovers)): ?>
                <div class="playlist-collage-empty"><?= prism_icon('disc', 30) ?></div>
              <?php elseif (count($collageCovers) === 1): ?>
                <img src="<?= e($collageCovers[0]) ?>" alt="<?= e($selectedPl['ten_dsp']) ?>">
              <?php else:
                  for ($ci = 0; $ci < 4; $ci++):
                      $cSrc = $collageCovers[$ci % count($collageCovers)];
              ?>
                <img src="<?= e($cSrc) ?>" alt="">
              <?php endfor; endif; ?>
            </div>
            <div class="playlist-hero-meta">
              <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
                <span class="badge <?= (int)$selectedPl['la_cong_khai'] ? 'badge-lime' : 'badge-muted' ?>">
                  <?= (int)$selectedPl['la_cong_khai'] ? 'Công khai' : 'Riêng tư' ?>
                </span>
                <span class="mono-meta">PLAYLIST</span>
              </div>
              <h2 class="playlist-hero-title"><?= e($selectedPl['ten_dsp']) ?></h2>
              <div id="pl-hero-stats" class="mono-meta" style="margin-top:4px;">
                <?= count($plSongs) ?> bài hát<?= $plTotalDuration > 0 ? ' · ' . format_duration($plTotalDuration) : '' ?>
              </div>
            </div>
          </div>

          <div class="playlist-hero-actions">
            <button type="button" class="btn btn-primary btn-sm"
                    onclick="PRISMPlayer.playFirst()"
                    id="pl-play-all-btn"<?= empty($plQueuePayloads) ? ' style="display:none;"' : '' ?>>
              <?= prism_icon('play', 14) ?> Phát tất cả
            </button>
            <button type="button" class="btn btn-secondary btn-sm"
                    id="pl-shuffle-btn"<?= empty($plQueuePayloads) ? ' style="display:none;"' : '' ?>
                    onclick="PRISMPlayer.playQueueShuffled(Array.from(document.querySelectorAll('#pl-tracks-tbody tr[data-track-json]')).map(r=>JSON.parse(r.dataset.trackJson)))">
              <?= prism_icon('shuffle', 14) ?> Trộn bài
            </button>
            <button type="button"
                    id="pl-picker-toggle-btn"
                    class="btn btn-outline btn-sm<?= $pickerOpenByDefault ? ' is-picker-active' : '' ?>"
                    aria-expanded="<?= $pickerOpenByDefault ? 'true' : 'false' ?>"
                    aria-controls="pl-picker-panel">
              <?= prism_icon('plus', 13) ?> Thêm bài
            </button>
            <button type="button" class="btn btn-outline btn-sm" onclick="PRISMApp.openModal('edit-playlist-modal')">
              <?= prism_icon('edit', 13) ?> Chỉnh sửa
            </button>
            <form method="post" action="<?= e(url('customer/library.php')) ?>" data-confirm="Xóa Playlist|Bạn có chắc chắn muốn xóa vĩnh viễn playlist này?|Xóa Playlist|danger">
              <input type="hidden" name="action" value="delete_playlist">
              <input type="hidden" name="ma_dsp" value="<?= $plId ?>">
              <button type="submit" class="btn btn-danger btn-sm">Xóa</button>
            </form>
          </div>
        </div>

        <!-- Playlist Tracks Table (live-updated via AJAX without reload) -->
        <div id="pl-tracks-empty"<?= empty($plSongs) ? '' : ' style="display:none;"' ?>>
          <?= render_empty_state('Playlist chưa có bài hát nào', 'Tìm kiếm hoặc chọn bài hát từ bảng gợi ý bên phải để thêm ngay lập tức.') ?>
        </div>
        <div class="table-wrap" id="pl-tracks-table-wrap"<?= empty($plSongs) ? ' style="display:none;"' : '' ?>>
          <table class="prism-table">
            <thead>
              <tr>
                <th style="width:42px;">#</th>
                <th>Bài hát</th>
                <th style="text-align:right;">Lượt nghe</th>
                <th style="text-align:right;">Thời lượng</th>
                <th style="text-align:right;">Thao tác</th>
              </tr>
            </thead>
            <tbody id="pl-tracks-tbody" data-playlist-id="<?= $plId ?>" data-can-offline="<?= $ent['tai_ngoai_tuyen'] ? '1' : '0' ?>">
              <?php foreach ($plSongs as $pi => $s):
                  $remBtn = '<button type="button" class="mini-btn" data-pl-remove-song="' . (int)$s['ma_bai_hat'] . '" data-pl-id="' . $plId . '" title="Xóa khỏi playlist">Xóa</button>';
              ?>
                <?= prism_render_track_row($s, $pi + 1, $favIds, $ent, [
                    'show_genre' => false,
                    'show_album' => false,
                    'extra_action_html' => $remBtn,
                ]) ?>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>

    <!-- Column 3 (340px): Spotify-Style Dedicated Right-Hand Add-to-Playlist Panel -->
    <?php if ($selectedPl): ?>
      <aside id="pl-picker-panel"
             class="panel playlist-picker-aside"
             data-pl-picker="<?= $plId ?>"
             data-api-url="<?= e(url('api/music.php')) ?>"
             aria-label="Thêm bài hát vào playlist">
        <div class="playlist-picker-aside-head">
          <div>
            <h3 class="playlist-picker-title">Thêm vào playlist</h3>
          </div>
          <button type="button" id="pl-picker-close-btn" class="picker-close-btn" title="Đóng bảng thêm bài" aria-label="Đóng bảng thêm bài">✕</button>
        </div>

        <div class="playlist-picker-search-wrap">
          <span class="search-box-icon"><?= prism_icon('search', 14) ?></span>
          <input type="text"
                 id="pl-picker-search"
                 class="playlist-picker-input"
                 placeholder="Tìm tên bài hát hoặc nghệ sĩ..."
                 autocomplete="off">
          <button type="button" id="pl-picker-clear" class="topbar-search-clear" title="Xóa từ khóa" aria-label="Xóa từ khóa">✕</button>
        </div>

        <div class="playlist-picker-subhead">
          <span id="pl-picker-mode-label">Gợi ý cho playlist này</span>
          <button type="button" id="pl-picker-refresh" class="picker-refresh-link">Làm mới</button>
        </div>

        <div id="pl-picker-results" class="playlist-picker-list">
          <div class="playlist-picker-loading">Đang tải gợi ý bài hát...</div>
        </div>
      </aside>
    <?php endif; ?>
  </div>

<?php elseif ($tab === 'favorites'): ?>
  <section class="panel">
    <div class="table-wrap">
      <?php if (empty($favSongs)): ?>
        <?= render_empty_state('Chưa có bài hát yêu thích', $q !== '' ? 'Không có bài hát yêu thích nào khớp từ khóa.' : 'Nhấn biểu tượng trái tim bên cạnh bài hát ở trang Khám phá để lưu lại đây.', '<a class="btn btn-primary btn-sm" href="' . e(url('customer/index.php')) . '">Khám phá nhạc</a>') ?>
      <?php else: ?>
        <table class="prism-table">
          <thead>
            <tr>
              <th style="width:44px;">#</th>
              <th>Bài hát / Nghệ sĩ</th>
              <th>Thể loại</th>
              <th>Album</th>
              <th style="text-align:right;">Lượt nghe</th>
              <th style="text-align:right;">Thời lượng</th>
              <th style="text-align:right;">Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($favSongs as $fi => $s): ?>
              <?= prism_render_track_row($s, $favPage['meta']['offset'] + $fi + 1, $favIds, $ent) ?>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
    <?= render_pagination($favPage['meta'], '', 'bài hát yêu thích') ?>
  </section>

<?php elseif ($tab === 'artists'): ?>
  <?php if (empty($followedArtists)): ?>
    <section class="panel">
      <?= render_empty_state(
          $q !== '' ? 'Không tìm thấy nghệ sĩ phù hợp' : 'Bạn chưa theo dõi nghệ sĩ nào',
          $q !== '' ? 'Thử từ khóa khác hoặc xóa bộ lọc tìm kiếm.' : 'Theo dõi nghệ sĩ yêu thích để nhanh chóng mở trang hồ sơ và phát trọn bộ ca khúc của họ.',
          '<a class="btn btn-primary btn-sm" href="' . e(url('customer/index.php')) . '">Khám phá nghệ sĩ</a>'
      ) ?>

      <?php if (!empty($suggestedArtists)): ?>
        <div style="margin-top:24px;padding-top:20px;border-top:1px solid var(--border);">
          <div class="section-head" style="margin-bottom:14px;">
            <h3 class="section-title" style="font-size:16px;">Gợi ý nghệ sĩ nổi bật cho bạn</h3>
          </div>
          <div class="spotify-shelf-grid">
            <?php foreach ($suggestedArtists as $sa):
                $said = (int)$sa['ma_nghe_si'];
            ?>
              <div class="artist-card">
                <a class="artist-card-link" href="<?= e(url('customer/artist.php?id=' . $said)) ?>">
                  <div class="artist-card-avatar-wrap">
                    <img class="artist-card-avatar" src="<?= e(asset_url($sa['url_anh'])) ?>" alt="<?= e($sa['ten_nghe_si']) ?>">
                  </div>
                  <div class="artist-card-name"><?= e($sa['ten_nghe_si']) ?></div>
                  <div class="artist-card-sub"><?= (int)$sa['so_bai'] ?> bài hát</div>
                </a>
                <button type="button"
                        class="btn btn-outline btn-sm follow-artist-btn"
                        style="margin-top:10px;width:100%;"
                        data-follow-artist="<?= $said ?>"
                        aria-pressed="false">Theo dõi</button>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endif; ?>
    </section>
  <?php else: ?>
    <div class="spotify-shelf-grid" id="library-followed-artists-grid">
      <?php foreach ($followedArtists as $fa):
          $aid = (int)$fa['ma_nghe_si'];
          $aTracks = $followedArtistTracks[$aid] ?? [];
      ?>
        <div class="artist-card" data-followed-artist-card="<?= $aid ?>">
          <a class="artist-card-link" href="<?= e(url('customer/artist.php?id=' . $aid)) ?>">
            <div class="artist-card-avatar-wrap">
              <img class="artist-card-avatar" src="<?= e(asset_url($fa['url_anh'])) ?>" alt="<?= e($fa['ten_nghe_si']) ?>">
              <?php if (!empty($aTracks)): ?>
                <button type="button" class="shelf-play-btn" title="Phát tất cả nhạc của <?= e($fa['ten_nghe_si']) ?>" aria-label="Phát tất cả nhạc của <?= e($fa['ten_nghe_si']) ?>"
                        onclick='event.preventDefault();event.stopPropagation();PRISMPlayer.playQueue(<?= e(json_encode($aTracks, JSON_UNESCAPED_UNICODE)) ?>)'>
                  <?= prism_icon('play', 16) ?>
                </button>
              <?php endif; ?>
            </div>
            <div class="artist-card-name"><?= e($fa['ten_nghe_si']) ?></div>
            <div class="artist-card-sub"><?= (int)$fa['so_bai'] ?> bài hát · <?= number_format((int)$fa['tong_luot'], 0, ',', '.') ?> lượt nghe</div>
          </a>
          <div style="display:flex;gap:6px;margin-top:10px;">
            <?php if (!empty($aTracks)): ?>
              <button type="button" class="btn btn-primary btn-sm" style="flex:1;"
                      onclick='PRISMPlayer.playQueue(<?= e(json_encode($aTracks, JSON_UNESCAPED_UNICODE)) ?>)'>
                <?= prism_icon('play', 12) ?> Phát
              </button>
            <?php endif; ?>
            <button type="button"
                    class="btn btn-secondary btn-sm follow-artist-btn is-following"
                    style="flex:1;"
                    data-follow-artist="<?= $aid ?>"
                    data-unfollow-remove-card="1"
                    aria-pressed="true">Đang theo dõi</button>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

<?php else: ?>
  <section class="panel">
    <div class="table-wrap">
      <?php if (empty($history)): ?>
        <?= render_empty_state('Chưa có lịch sử phát nhạc', $q !== '' ? 'Không có bản ghi lịch sử nào khớp từ khóa.' : 'Bắt đầu nghe bài hát đầu tiên ở trang Khám phá.', '<a class="btn btn-primary btn-sm" href="' . e(url('customer/index.php')) . '">Nghe nhạc ngay</a>') ?>
      <?php else: ?>
        <table class="prism-table">
          <thead>
            <tr>
              <th>Bài hát / Nghệ sĩ</th>
              <th>Thời điểm nghe</th>
              <th style="text-align:right;">Thời lượng nghe</th>
              <th style="text-align:right;">Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($history as $h):
                $isFav = in_array((int)$h['ma_bai_hat'], $favIds, true);
                $tj = json_encode(prism_build_track_payload($h, $favIds), JSON_UNESCAPED_UNICODE);
                $aid = (int)$h['ma_nghe_si'];
            ?>
              <tr data-track-id="<?= (int)$h['ma_bai_hat'] ?>" data-track-json="<?= e($tj) ?>">
                <td>
                  <div class="track-cell">
                    <button type="button" class="track-thumb-play" onclick='PRISMPlayer.playTrack(<?= e($tj) ?>)' title="Phát lại <?= e($h['ten_bai_hat']) ?>">
                      <img class="track-thumb" src="<?= e(asset_url($h['url_anh_bia'])) ?>" alt="">
                      <span class="track-thumb-overlay" aria-hidden="true">▶</span>
                    </button>
                    <div class="track-text-col">
                      <button type="button" class="track-name-btn" onclick='PRISMPlayer.playTrack(<?= e($tj) ?>)'><?= e($h['ten_bai_hat']) ?></button>
                      <a class="track-artist-link" href="<?= e(url('customer/artist.php?id=' . $aid)) ?>"><?= e($h['ten_nghe_si']) ?></a>
                    </div>
                  </div>
                </td>
                <td class="mono-meta"><?= format_datetime($h['thoi_gian_nghe']) ?></td>
                <td class="mono-meta" style="text-align:right;"><?= format_duration((int)$h['thoi_gian_nghe_giay']) ?></td>
                <td style="text-align:right;">
                  <div class="track-actions">
                    <button type="button" class="mini-btn play-btn" onclick='PRISMPlayer.playTrack(<?= e($tj) ?>)'>▶ Phát lại</button>
                    <button type="button" class="mini-btn heart-btn track-like-btn <?= $isFav ? 'fav-active' : '' ?>" data-fav-song="<?= (int)$h['ma_bai_hat'] ?>" onclick="PRISMPlayer.toggleFavorite(<?= (int)$h['ma_bai_hat'] ?>, this)" title="Yêu thích"><?= prism_icon('heart', 15) ?></button>
                    <button type="button" class="mini-btn track-icon-btn" onclick="PRISMPlayer.openAddToPlaylist(<?= (int)$h['ma_bai_hat'] ?>)" title="Thêm vào Playlist"><?= prism_icon('list-plus', 15) ?></button>
                    <button type="button" class="mini-btn" onclick="PRISMPlayer.openLyrics(<?= (int)$h['ma_bai_hat'] ?>)" title="Xem lời bài hát">Lời</button>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
    <?= render_pagination($histPag, '', 'lượt nghe') ?>
  </section>
<?php endif; ?>

<!-- Ember Modal: Tạo Playlist mới -->
<div id="create-playlist-modal" class="modal-backdrop" onclick="if(event.target===this)PRISMApp.closeModal('create-playlist-modal')">
  <div class="modal-box" style="max-width:440px;">
    <button type="button" class="modal-close-btn" onclick="PRISMApp.closeModal('create-playlist-modal')"><?= prism_icon('x', 16) ?></button>
    <div class="modal-kicker">Thư viện cá nhân</div>
    <h3 class="modal-title">Tạo Playlist mới</h3>
    <form method="post" action="<?= e(url('customer/library.php')) ?>">
      <input type="hidden" name="action" value="create_playlist">
      <div class="form-group">
        <label class="form-label">Tên playlist *</label>
        <input type="text" name="ten_dsp" class="form-control" placeholder="VD: Nhạc Indie buổi tối" required>
      </div>
      <div class="form-group">
        <label class="switch-row">
          <input type="checkbox" class="switch-input" name="la_cong_khai" value="1">
          <span>Công khai playlist</span>
        </label>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn btn-secondary" onclick="PRISMApp.closeModal('create-playlist-modal')">Hủy bỏ</button>
        <button type="submit" class="btn btn-primary">Tạo Playlist</button>
      </div>
    </form>
  </div>
</div>

<!-- Ember Modal: Chỉnh sửa Playlist đang chọn -->
<?php if ($selectedPl): ?>
<div id="edit-playlist-modal" class="modal-backdrop" onclick="if(event.target===this)PRISMApp.closeModal('edit-playlist-modal')">
  <div class="modal-box" style="max-width:440px;">
    <button type="button" class="modal-close-btn" onclick="PRISMApp.closeModal('edit-playlist-modal')"><?= prism_icon('x', 16) ?></button>
    <div class="modal-kicker">Chỉnh sửa Playlist</div>
    <h3 class="modal-title"><?= e($selectedPl['ten_dsp']) ?></h3>
    <form method="post" action="<?= e(url('customer/library.php')) ?>">
      <input type="hidden" name="action" value="rename_playlist">
      <input type="hidden" name="ma_dsp" value="<?= (int)$selectedPl['ma_dsp'] ?>">
      <div class="form-group">
        <label class="form-label">Tên playlist *</label>
        <input type="text" name="ten_dsp" class="form-control" value="<?= e($selectedPl['ten_dsp']) ?>" required>
      </div>
      <div class="form-group">
        <label class="switch-row">
          <input type="checkbox" class="switch-input" name="la_cong_khai" value="1" <?= (int)$selectedPl['la_cong_khai'] ? 'checked' : '' ?>>
          <span>Công khai playlist</span>
        </label>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn btn-secondary" onclick="PRISMApp.closeModal('edit-playlist-modal')">Hủy bỏ</button>
        <button type="submit" class="btn btn-primary">Lưu thay đổi</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<?php render_customer_footer($ent); ?>
