<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_admin.php';

$admin = require_role('quan_tri_vien');
$adminId = (int)$admin['ma_nguoi_dung'];
$tab = $_GET['tab'] ?? 'moderation';
if (!in_array($tab, ['moderation', 'songs', 'albums', 'artists', 'genres'], true)) {
    $tab = 'moderation';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $returnTab = (string)($_POST['return_tab'] ?? $tab);
    if (!in_array($returnTab, ['moderation', 'songs', 'albums', 'artists', 'genres'], true)) {
        $returnTab = 'moderation';
    }

    // Strictly block Admin from adding/editing/deleting Provider-owned works (moderation & takedown only)
    $blockedActions = [
        'save_song', 'add_song', 'edit_song', 'delete_song',
        'save_album', 'add_album', 'edit_album', 'delete_album',
        'save_artist', 'add_artist', 'edit_artist', 'delete_artist',
    ];
    if (in_array($action, $blockedActions, true)) {
        flash_set('error', 'Quản trị viên chỉ có thẩm quyền kiểm duyệt và gỡ phát hành, không thêm, chỉnh sửa hoặc xóa tác phẩm của Nhà cung cấp.');
        redirect('admin/content.php?tab=' . $returnTab);
    }

    if ($action === 'approve_song') {
        $id = (int)($_POST['ma_bai_hat'] ?? 0);
        $s = db()->prepare('SELECT bh.ten_bai_hat, ns.ma_nguoi_dung FROM bai_hat bh JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si WHERE bh.ma_bai_hat = ? LIMIT 1');
        $s->execute([$id]);
        $row = $s->fetch();
        if ($row) {
            db()->prepare("UPDATE bai_hat SET trang_thai = 'da_duyet', nguoi_duyet = ?, ly_do_tu_choi = NULL WHERE ma_bai_hat = ?")
                ->execute([$adminId, $id]);
            create_notification(
                (int)$row['ma_nguoi_dung'],
                'Bài hát "' . $row['ten_bai_hat'] . '" đã được duyệt',
                'Tác phẩm của bạn đã vượt qua kiểm duyệt và đang phát trực tuyến trên PRISM Music.',
                'noi_dung'
            );
            flash_set('success', 'Đã phê duyệt bài hát "' . $row['ten_bai_hat'] . '".');
        }
        redirect('admin/content.php?tab=' . $returnTab);
    } elseif ($action === 'reject_song') {
        $id = (int)($_POST['ma_bai_hat'] ?? 0);
        $reason = trim((string)($_POST['ly_do_tu_choi'] ?? ''));
        if ($reason === '') {
            $reason = 'Nội dung chưa đáp ứng tiêu chuẩn chất lượng.';
        }
        $s = db()->prepare('SELECT bh.ten_bai_hat, ns.ma_nguoi_dung FROM bai_hat bh JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si WHERE bh.ma_bai_hat = ? LIMIT 1');
        $s->execute([$id]);
        $row = $s->fetch();
        if ($row) {
            db()->prepare("UPDATE bai_hat SET trang_thai = 'tu_choi', nguoi_duyet = ?, ly_do_tu_choi = ? WHERE ma_bai_hat = ?")
                ->execute([$adminId, $reason, $id]);
            create_notification(
                (int)$row['ma_nguoi_dung'],
                'Bài hát "' . $row['ten_bai_hat'] . '" bị từ chối',
                'Lý do từ chối: ' . $reason . '. Vui lòng chỉnh sửa và gửi duyệt lại.',
                'noi_dung'
            );
            flash_set('info', 'Đã từ chối bài hát "' . $row['ten_bai_hat'] . '" và gửi lý do về cho Nhà cung cấp.');
        }
        redirect('admin/content.php?tab=' . $returnTab);
    } elseif ($action === 'takedown_song') {
        $id = (int)($_POST['ma_bai_hat'] ?? 0);
        $reason = trim((string)($_POST['ly_do_tu_choi'] ?? ''));
        if ($reason === '') {
            flash_set('error', 'Vui lòng nhập lý do gỡ phát hành bài hát.');
            redirect('admin/content.php?tab=songs');
        }
        $s = db()->prepare('SELECT bh.ten_bai_hat, ns.ma_nguoi_dung FROM bai_hat bh JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si WHERE bh.ma_bai_hat = ? LIMIT 1');
        $s->execute([$id]);
        $row = $s->fetch();
        if ($row) {
            db()->prepare("UPDATE bai_hat SET trang_thai = 'an', nguoi_duyet = ?, ly_do_tu_choi = ? WHERE ma_bai_hat = ?")
                ->execute([$adminId, $reason, $id]);
            create_notification(
                (int)$row['ma_nguoi_dung'],
                'Bài hát "' . $row['ten_bai_hat'] . '" đã bị gỡ phát hành',
                'Quản trị viên đã gỡ phát hành bài hát "' . $row['ten_bai_hat'] . '". Lý do: ' . $reason,
                'noi_dung'
            );
            flash_set('info', 'Đã gỡ phát hành bài hát "' . $row['ten_bai_hat'] . '" và gửi thông báo tới Nhà cung cấp.');
        }
        redirect('admin/content.php?tab=songs');
    } elseif ($action === 'restore_song') {
        $id = (int)($_POST['ma_bai_hat'] ?? 0);
        $s = db()->prepare('SELECT bh.ten_bai_hat, ns.ma_nguoi_dung FROM bai_hat bh JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si WHERE bh.ma_bai_hat = ? LIMIT 1');
        $s->execute([$id]);
        $row = $s->fetch();
        if ($row) {
            db()->prepare("UPDATE bai_hat SET trang_thai = 'da_duyet', nguoi_duyet = ?, ly_do_tu_choi = NULL WHERE ma_bai_hat = ?")
                ->execute([$adminId, $id]);
            create_notification(
                (int)$row['ma_nguoi_dung'],
                'Bài hát "' . $row['ten_bai_hat'] . '" đã được khôi phục phát hành',
                'Quản trị viên đã khôi phục hiển thị bài hát "' . $row['ten_bai_hat'] . '" trên PRISM Music.',
                'noi_dung'
            );
            flash_set('success', 'Đã khôi phục phát hành bài hát "' . $row['ten_bai_hat'] . '".');
        }
        redirect('admin/content.php?tab=songs');
    } elseif ($action === 'toggle_album_visibility') {
        $id = (int)($_POST['ma_album'] ?? 0);
        $st = db()->prepare(
            'SELECT al.trang_thai, al.ten_album, ns.ma_nguoi_dung
             FROM album al
             JOIN nghe_si ns ON ns.ma_nghe_si = al.ma_nghe_si
             WHERE al.ma_album = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch();
        if ($row) {
            $next = $row['trang_thai'] === 'an' ? 'da_duyet' : 'an';
            db()->prepare('UPDATE album SET trang_thai = ? WHERE ma_album = ?')->execute([$next, $id]);
            create_notification(
                (int)$row['ma_nguoi_dung'],
                $next === 'an' ? ('Album "' . $row['ten_album'] . '" đã bị ẩn khỏi nền tảng') : ('Album "' . $row['ten_album'] . '" đã được hiện lại'),
                $next === 'an'
                    ? 'Quản trị viên đã tạm ẩn hiển thị công khai đối với album "' . $row['ten_album'] . '".'
                    : 'Quản trị viên đã khôi phục hiển thị công khai đối với album "' . $row['ten_album'] . '".',
                'noi_dung'
            );
            flash_set(
                $next === 'an' ? 'info' : 'success',
                $next === 'an' ? 'Đã ẩn album "' . $row['ten_album'] . '" và thông báo cho Nhà cung cấp.' : 'Đã hiện lại album "' . $row['ten_album'] . '".'
            );
        }
        redirect('admin/content.php?tab=albums');
    } elseif ($action === 'toggle_artist_visibility') {
        $id = (int)($_POST['ma_nghe_si'] ?? 0);
        $st = db()->prepare('SELECT trang_thai, ten_nghe_si, ma_nguoi_dung FROM nghe_si WHERE ma_nghe_si = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch();
        if ($row) {
            $next = $row['trang_thai'] === 'an' ? 'hoat_dong' : 'an';
            db()->prepare('UPDATE nghe_si SET trang_thai = ? WHERE ma_nghe_si = ?')->execute([$next, $id]);
            create_notification(
                (int)$row['ma_nguoi_dung'],
                $next === 'an' ? ('Hồ sơ nghệ sĩ "' . $row['ten_nghe_si'] . '" đã bị ẩn') : ('Hồ sơ nghệ sĩ "' . $row['ten_nghe_si'] . '" đã được hiện lại'),
                $next === 'an'
                    ? 'Quản trị viên đã tạm ẩn hồ sơ nghệ sĩ "' . $row['ten_nghe_si'] . '" khỏi hiển thị công khai.'
                    : 'Quản trị viên đã khôi phục hiển thị hồ sơ nghệ sĩ "' . $row['ten_nghe_si'] . '".',
                'noi_dung'
            );
            flash_set(
                $next === 'an' ? 'info' : 'success',
                $next === 'an' ? 'Đã ẩn hồ sơ nghệ sĩ "' . $row['ten_nghe_si'] . '" và thông báo cho Nhà cung cấp.' : 'Đã hiện lại hồ sơ nghệ sĩ "' . $row['ten_nghe_si'] . '".'
            );
        }
        redirect('admin/content.php?tab=artists');
    } elseif ($action === 'save_genre') {
        $id = (int)($_POST['ma_the_loai'] ?? 0);
        $ten = trim((string)($_POST['ten_the_loai'] ?? ''));
        $moTa = trim((string)($_POST['mo_ta'] ?? ''));
        if ($ten !== '') {
            if ($id > 0) {
                db()->prepare('UPDATE the_loai SET ten_the_loai = ?, mo_ta = ? WHERE ma_the_loai = ?')->execute([$ten, $moTa, $id]);
                flash_set('success', 'Đã cập nhật thể loại "' . $ten . '".');
            } else {
                db()->prepare('INSERT INTO the_loai (ten_the_loai, mo_ta) VALUES (?, ?)')->execute([$ten, $moTa]);
                flash_set('success', 'Đã thêm thể loại mới "' . $ten . '".');
            }
        }
        redirect('admin/content.php?tab=genres');
    } elseif ($action === 'delete_genre') {
        $id = (int)($_POST['ma_the_loai'] ?? 0);
        $usedSongs = (int)db()->query("SELECT COUNT(*) FROM bai_hat WHERE ma_the_loai = {$id}")->fetchColumn();
        $usedAlbums = (int)db()->query("SELECT COUNT(*) FROM album WHERE ma_the_loai = {$id}")->fetchColumn();
        if ($usedSongs > 0 || $usedAlbums > 0) {
            flash_set('error', 'Không thể xóa thể loại đang có bài hát hoặc album sử dụng.');
        } else {
            try {
                db()->prepare('DELETE FROM the_loai WHERE ma_the_loai = ?')->execute([$id]);
                flash_set('info', 'Đã xóa thể loại.');
            } catch (Throwable $e) {
                flash_set('error', 'Không thể xóa thể loại đang được sử dụng.');
            }
        }
        redirect('admin/content.php?tab=genres');
    }
}

$q = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$genreFilter = (int)($_GET['genre'] ?? 0);

render_admin_header('Quản lý nội dung & Kiểm duyệt', 'content');

$allGenres = db()->query(
    "SELECT tl.*,
            (SELECT COUNT(*) FROM bai_hat bh WHERE bh.ma_the_loai = tl.ma_the_loai) AS so_bai_hat,
            (SELECT COUNT(*) FROM album al WHERE al.ma_the_loai = tl.ma_the_loai) AS so_album
     FROM the_loai tl
     ORDER BY tl.ma_the_loai ASC"
)->fetchAll();

$allArtists = db()->query(
    "SELECT ns.*, nd.ho_ten AS ten_ncc, nd.email AS email_ncc,
            (SELECT COUNT(*) FROM bai_hat bh WHERE bh.ma_nghe_si = ns.ma_nghe_si) AS so_bai_hat,
            (SELECT COUNT(*) FROM bai_hat bh WHERE bh.ma_nghe_si = ns.ma_nghe_si AND bh.trang_thai = 'da_duyet') AS so_bai_da_duyet,
            (SELECT COUNT(*) FROM album al WHERE al.ma_nghe_si = ns.ma_nghe_si) AS so_album
     FROM nghe_si ns
     JOIN nguoi_dung nd ON nd.ma_nguoi_dung = ns.ma_nguoi_dung
     ORDER BY ns.ma_nghe_si DESC"
)->fetchAll();

$allAlbums = db()->query(
    "SELECT al.*, ns.ten_nghe_si, tl.ten_the_loai, nd.ho_ten AS ten_ncc, nd.email AS email_ncc,
            (SELECT COUNT(*) FROM bai_hat bh WHERE bh.ma_album = al.ma_album) AS so_bai_hat,
            (SELECT COUNT(*) FROM bai_hat bh WHERE bh.ma_album = al.ma_album AND bh.trang_thai = 'da_duyet') AS so_bai_da_duyet
     FROM album al
     JOIN nghe_si ns ON ns.ma_nghe_si = al.ma_nghe_si
     JOIN nguoi_dung nd ON nd.ma_nguoi_dung = ns.ma_nguoi_dung
     JOIN the_loai tl ON tl.ma_the_loai = al.ma_the_loai
     ORDER BY al.ma_album DESC"
)->fetchAll();

$allSongs = db()->query(
    "SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album, nd.ho_ten AS ten_ncc
     FROM bai_hat bh
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     JOIN nguoi_dung nd ON nd.ma_nguoi_dung = ns.ma_nguoi_dung
     JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
     LEFT JOIN album al ON al.ma_album = bh.ma_album
     ORDER BY FIELD(bh.trang_thai, 'cho_duyet', 'da_duyet', 'tu_choi', 'an'), bh.ma_bai_hat DESC"
)->fetchAll();

// Group lightweight track lists for Album & Artist read-only detail modals
$songsByAlbum = [];
$songsByArtist = [];
foreach ($allSongs as $sg) {
    $trackSummary = [
        'title' => (string)$sg['ten_bai_hat'],
        'duration' => format_duration((int)$sg['thoi_luong_giay']),
        'plays' => number_format((int)$sg['luot_nghe'], 0, ',', '.'),
        'statusLabel' => status_label($sg['trang_thai']),
        'statusClass' => status_class($sg['trang_thai']),
    ];
    if (!empty($sg['ma_album'])) {
        $songsByAlbum[(int)$sg['ma_album']][] = $trackSummary;
    }
    $songsByArtist[(int)$sg['ma_nghe_si']][] = $trackSummary;
}

$allPendingSongs = array_values(array_filter($allSongs, static fn(array $x): bool => $x['trang_thai'] === 'cho_duyet'));

// Apply search & filter per active tab
$qLower = mb_strtolower($q, 'UTF-8');
$matchesText = static function (array $fields) use ($qLower): bool {
    if ($qLower === '') {
        return true;
    }
    foreach ($fields as $f) {
        if ($f !== null && str_contains(mb_strtolower((string)$f, 'UTF-8'), $qLower)) {
            return true;
        }
    }
    return false;
};

$pendingSongs = array_values(array_filter($allPendingSongs, static function (array $s) use ($tab, $matchesText, $genreFilter): bool {
    if ($tab !== 'moderation') return true;
    if ($genreFilter > 0 && (int)$s['ma_the_loai'] !== $genreFilter) return false;
    return $matchesText([$s['ten_bai_hat'], $s['ten_nghe_si'], $s['ten_ncc'], $s['ten_the_loai']]);
}));

$songs = array_values(array_filter($allSongs, static function (array $s) use ($tab, $matchesText, $statusFilter, $genreFilter): bool {
    if ($tab !== 'songs') return true;
    if ($statusFilter !== '' && $s['trang_thai'] !== $statusFilter) return false;
    if ($genreFilter > 0 && (int)$s['ma_the_loai'] !== $genreFilter) return false;
    return $matchesText([$s['ten_bai_hat'], $s['ten_nghe_si'], $s['ten_album'], $s['ten_the_loai'], $s['ten_ncc']]);
}));

$albums = array_values(array_filter($allAlbums, static function (array $al) use ($tab, $matchesText, $statusFilter): bool {
    if ($tab !== 'albums') return true;
    if ($statusFilter !== '' && $al['trang_thai'] !== $statusFilter) return false;
    return $matchesText([$al['ten_album'], $al['ten_nghe_si'], $al['ten_the_loai'], $al['ten_ncc']]);
}));

$artists = array_values(array_filter($allArtists, static function (array $a) use ($tab, $matchesText, $statusFilter): bool {
    if ($tab !== 'artists') return true;
    if ($statusFilter !== '' && $a['trang_thai'] !== $statusFilter) return false;
    return $matchesText([$a['ten_nghe_si'], $a['ten_ncc'], $a['quoc_gia'], $a['tieu_su']]);
}));

$genres = array_values(array_filter($allGenres, static function (array $g) use ($tab, $matchesText): bool {
    if ($tab !== 'genres') return true;
    return $matchesText([$g['ten_the_loai'], $g['mo_ta']]);
}));

$hasFilter = ($q !== '' || $statusFilter !== '' || $genreFilter > 0);

// Paginate active tab (15/page)
$modPage = paginate_slice($pendingSongs, 15);
$pendingSongsTotal = $modPage['meta']['total_rows'];
$pendingSongs = $modPage['items'];

$songsPage = paginate_slice($songs, 15);
$songsTotal = $songsPage['meta']['total_rows'];
$songs = $songsPage['items'];

$albumsPage = paginate_slice($albums, 15);
$albumsTotal = $albumsPage['meta']['total_rows'];
$albums = $albumsPage['items'];

$artistsPage = paginate_slice($artists, 15);
$artistsTotal = $artistsPage['meta']['total_rows'];
$artists = $artistsPage['items'];

$genresPage = paginate_slice($genres, 15);
$genresTotal = $genresPage['meta']['total_rows'];
$genres = $genresPage['items'];
?>

<div class="tab-bar">
  <a class="tab-btn <?= $tab === 'moderation' ? 'active' : '' ?>" href="<?= e(url('admin/content.php?tab=moderation')) ?>">Duyệt nội dung NCC (<?= count($allPendingSongs) ?> chờ)</a>
  <a class="tab-btn <?= $tab === 'songs' ? 'active' : '' ?>" href="<?= e(url('admin/content.php?tab=songs')) ?>">Bài hát (<?= count($allSongs) ?>)</a>
  <a class="tab-btn <?= $tab === 'albums' ? 'active' : '' ?>" href="<?= e(url('admin/content.php?tab=albums')) ?>">Album (<?= count($allAlbums) ?>)</a>
  <a class="tab-btn <?= $tab === 'artists' ? 'active' : '' ?>" href="<?= e(url('admin/content.php?tab=artists')) ?>">Nghệ sĩ (<?= count($allArtists) ?>)</a>
  <a class="tab-btn <?= $tab === 'genres' ? 'active' : '' ?>" href="<?= e(url('admin/content.php?tab=genres')) ?>">Thể loại (<?= count($allGenres) ?>)</a>
</div>

<?php if ($tab === 'moderation'): ?>
  <section class="panel">
    <div class="table-toolbar">
      <form method="get" action="<?= e(url('admin/content.php')) ?>" class="toolbar-filters">
        <input type="hidden" name="tab" value="moderation">
        <div class="search-box">
          <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
          <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm bài hát, nghệ sĩ, nhà cung cấp...">
          <?php if ($q !== ''): ?>
            <a class="search-clear-btn" href="<?= e(url('admin/content.php?tab=moderation' . ($genreFilter > 0 ? '&genre=' . $genreFilter : ''))) ?>" title="Xóa từ khóa">×</a>
          <?php endif; ?>
        </div>
        <select name="genre" class="form-control" style="width:auto;min-width:160px;" onchange="PRISMApp.submitForm(this.form)">
          <option value="0">Tất cả thể loại</option>
          <?php foreach ($allGenres as $g): ?>
            <option value="<?= (int)$g['ma_the_loai'] ?>" <?= $genreFilter === (int)$g['ma_the_loai'] ? 'selected' : '' ?>><?= e($g['ten_the_loai']) ?></option>
          <?php endforeach; ?>
        </select>
      </form>
      <div class="toolbar-actions">
        <span class="badge badge-warning"><?= count($allPendingSongs) ?> bài chờ duyệt</span>
      </div>
    </div>

    <?php if ($hasFilter): ?>
      <div class="filter-result-bar">
        <span>Đang hiển thị <strong><?= number_format($pendingSongsTotal, 0, ',', '.') ?></strong> bài chờ duyệt<?= $q !== '' ? ' cho "' . e($q) . '"' : '' ?></span>
        <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/content.php?tab=moderation')) ?>">Xóa bộ lọc</a>
      </div>
    <?php endif; ?>

    <div class="table-scroll">
      <?php if (empty($pendingSongs)): ?>
        <?= render_empty_state('Hàng đợi kiểm duyệt trống', $hasFilter ? 'Không có bài hát chờ duyệt nào khớp với bộ lọc hiện tại.' : 'Tất cả tác phẩm từ Nhà cung cấp đã được xử lý.') ?>
      <?php else: ?>
        <table class="light-table">
          <thead><tr><th>Bài hát</th><th>Nhà cung cấp / Nghệ sĩ</th><th>Nghe thử</th><th>Trạng thái</th><th style="text-align:right;">Kiểm duyệt</th></tr></thead>
          <tbody>
            <?php foreach ($pendingSongs as $ps):
                $modPreview = [
                    'id' => (int)$ps['ma_bai_hat'],
                    'title' => (string)$ps['ten_bai_hat'],
                    'artist' => (string)$ps['ten_nghe_si'] . ' · NCC: ' . (string)$ps['ten_ncc'] . ' · ' . (string)$ps['ten_the_loai'],
                    'cover' => asset_url($ps['url_anh_bia']),
                    'audioUrl' => audio_url($ps['url_mp3_320'] ?: $ps['url_mp3_128']),
                    'duration' => (int)$ps['thoi_luong_giay'],
                    'statusLabel' => status_label('cho_duyet'),
                    'statusClass' => status_class('cho_duyet'),
                    'lyrics' => (string)($ps['loi_bai_hat'] ?? ''),
                ];
            ?>
              <tr>
                <td>
                  <div class="track-cell">
                    <img class="track-thumb" src="<?= e(asset_url($ps['url_anh_bia'])) ?>" alt="">
                    <div>
                      <strong><?= e($ps['ten_bai_hat']) ?></strong>
                      <div style="font-size:12px;color:var(--text-secondary);"><?= e($ps['ten_the_loai']) ?> · <span class="mono-meta"><?= format_duration((int)$ps['thoi_luong_giay']) ?></span></div>
                    </div>
                  </div>
                </td>
                <td>
                  <strong><?= e($ps['ten_nghe_si']) ?></strong>
                  <div style="font-size:12px;color:var(--text-secondary);">NCC: <?= e($ps['ten_ncc']) ?></div>
                </td>
                <td>
                  <button type="button"
                          class="prov-preview-btn"
                          data-prov-preview-id="<?= (int)$ps['ma_bai_hat'] ?>"
                          onclick='PRISMProviderPlayer.toggleTrack(<?= e(json_encode($modPreview, JSON_UNESCAPED_UNICODE)) ?>, this)'>
                    <span class="pp-row-icon">▶</span>
                    <span class="pp-row-label">Nghe thử</span>
                  </button>
                </td>
                <td><?= render_status_badge('cho_duyet') ?></td>
                <td style="text-align:right;white-space:nowrap;">
                  <div class="action-grid action-grid-mod">
                    <button type="button"
                            class="btn btn-outline btn-sm"
                            title="Xem lời bài hát"
                            onclick='PRISMApp.openLyricsModal(<?= e(json_encode($modPreview, JSON_UNESCAPED_UNICODE)) ?>, this)'>
                      <?= prism_icon('mic', 13) ?> Lời
                    </button>
                    <form method="post">
                      <input type="hidden" name="action" value="approve_song">
                      <input type="hidden" name="return_tab" value="moderation">
                      <input type="hidden" name="ma_bai_hat" value="<?= (int)$ps['ma_bai_hat'] ?>">
                      <button type="submit" class="btn btn-primary btn-sm">Duyệt</button>
                    </form>
                    <button type="button" class="btn btn-danger btn-sm" onclick='openRejectSong(<?= (int)$ps['ma_bai_hat'] ?>, <?= e(json_encode($ps['ten_bai_hat'], JSON_UNESCAPED_UNICODE)) ?>, "moderation")'>Từ chối</button>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
    <?= render_pagination($modPage['meta'], '', 'bài chờ duyệt') ?>
  </section>

<?php elseif ($tab === 'songs'): ?>
  <section class="panel">
    <div class="table-toolbar">
      <form method="get" action="<?= e(url('admin/content.php')) ?>" class="toolbar-filters">
        <input type="hidden" name="tab" value="songs">
        <div class="search-box">
          <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
          <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm bài hát, nghệ sĩ, album, nhà cung cấp...">
          <?php if ($q !== ''): ?>
            <a class="search-clear-btn" href="<?= e(url('admin/content.php?tab=songs' . ($statusFilter !== '' ? '&status=' . urlencode($statusFilter) : '') . ($genreFilter > 0 ? '&genre=' . $genreFilter : ''))) ?>" title="Xóa từ khóa">×</a>
          <?php endif; ?>
        </div>
        <select name="status" class="form-control" style="width:auto;min-width:155px;" onchange="PRISMApp.submitForm(this.form)">
          <option value="">Tất cả trạng thái</option>
          <option value="da_duyet" <?= $statusFilter === 'da_duyet' ? 'selected' : '' ?>>Đã duyệt</option>
          <option value="cho_duyet" <?= $statusFilter === 'cho_duyet' ? 'selected' : '' ?>>Chờ duyệt</option>
          <option value="tu_choi" <?= $statusFilter === 'tu_choi' ? 'selected' : '' ?>>Từ chối</option>
          <option value="an" <?= $statusFilter === 'an' ? 'selected' : '' ?>>Đang ẩn</option>
        </select>
        <select name="genre" class="form-control" style="width:auto;min-width:155px;" onchange="PRISMApp.submitForm(this.form)">
          <option value="0">Tất cả thể loại</option>
          <?php foreach ($allGenres as $g): ?>
            <option value="<?= (int)$g['ma_the_loai'] ?>" <?= $genreFilter === (int)$g['ma_the_loai'] ? 'selected' : '' ?>><?= e($g['ten_the_loai']) ?></option>
          <?php endforeach; ?>
        </select>
      </form>
      <div class="toolbar-actions">
        <span class="badge badge-muted mono-num"><?= number_format($songsTotal, 0, ',', '.') ?> bài hát</span>
      </div>
    </div>

    <?php if ($hasFilter): ?>
      <div class="filter-result-bar">
        <span>Đang hiển thị <strong><?= number_format($songsTotal, 0, ',', '.') ?></strong> bài hát<?= $q !== '' ? ' cho "' . e($q) . '"' : '' ?></span>
        <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/content.php?tab=songs')) ?>">Xóa bộ lọc</a>
      </div>
    <?php endif; ?>

    <div class="table-scroll">
      <?php if (empty($songs)): ?>
        <?= render_empty_state('Không tìm thấy bài hát nào', 'Hãy thử từ khóa hoặc bộ lọc trạng thái khác.') ?>
      <?php else: ?>
        <table class="light-table">
          <thead><tr><th>Bài hát</th><th>Nghe thử</th><th>Nghệ sĩ / NCC</th><th style="text-align:right;">Lượt nghe</th><th>Trạng thái</th><th style="text-align:right;">Kiểm duyệt</th></tr></thead>
          <tbody>
            <?php foreach ($songs as $s):
                $songPreview = [
                    'id' => (int)$s['ma_bai_hat'],
                    'title' => (string)$s['ten_bai_hat'],
                    'artist' => (string)$s['ten_nghe_si'] . ' · NCC: ' . (string)$s['ten_ncc'] . ' · ' . (string)($s['ten_album'] ?: 'Đĩa đơn'),
                    'cover' => asset_url($s['url_anh_bia']),
                    'audioUrl' => audio_url($s['url_mp3_320'] ?: $s['url_mp3_128']),
                    'duration' => (int)$s['thoi_luong_giay'],
                    'statusLabel' => status_label($s['trang_thai']),
                    'statusClass' => status_class($s['trang_thai']),
                    'lyrics' => (string)($s['loi_bai_hat'] ?? ''),
                ];
            ?>
              <tr>
                <td>
                  <div class="track-cell">
                    <img class="track-thumb" src="<?= e(asset_url($s['url_anh_bia'])) ?>" alt="">
                    <div>
                      <strong><?= e($s['ten_bai_hat']) ?></strong>
                      <div style="font-size:12px;color:var(--text-secondary);"><?= e($s['ten_album'] ?: 'Đĩa đơn') ?> · <?= e($s['ten_the_loai']) ?> · <span class="mono-meta"><?= format_duration((int)$s['thoi_luong_giay']) ?></span></div>
                    </div>
                  </div>
                </td>
                <td>
                  <button type="button"
                          class="prov-preview-btn"
                          data-prov-preview-id="<?= (int)$s['ma_bai_hat'] ?>"
                          onclick='PRISMProviderPlayer.toggleTrack(<?= e(json_encode($songPreview, JSON_UNESCAPED_UNICODE)) ?>, this)'>
                    <span class="pp-row-icon">▶</span>
                    <span class="pp-row-label">Nghe thử</span>
                  </button>
                </td>
                <td>
                  <div><strong><?= e($s['ten_nghe_si']) ?></strong></div>
                  <div style="font-size:12px;color:var(--text-secondary);">NCC: <?= e($s['ten_ncc']) ?></div>
                </td>
                <td class="mono-num" style="text-align:right;font-weight:600;"><?= number_format((int)$s['luot_nghe'], 0, ',', '.') ?></td>
                <td>
                  <?= render_status_badge($s['trang_thai']) ?>
                  <?php if (!empty($s['ly_do_tu_choi'])): ?>
                    <div style="font-size:11.5px;color:var(--danger-text);margin-top:3px;max-width:220px;"><?= e($s['ly_do_tu_choi']) ?></div>
                  <?php endif; ?>
                </td>
                <td style="text-align:right;white-space:nowrap;">
                  <div class="action-grid action-grid-adm-songs">
                    <button type="button"
                            class="btn btn-outline btn-sm"
                            title="Xem thông tin & lời bài hát"
                            onclick='PRISMApp.openLyricsModal(<?= e(json_encode($songPreview, JSON_UNESCAPED_UNICODE)) ?>, this)'>
                      <?= prism_icon('mic', 13) ?> Lời
                    </button>
                    <?php if ($s['trang_thai'] === 'cho_duyet'): ?>
                      <form method="post">
                        <input type="hidden" name="action" value="approve_song">
                        <input type="hidden" name="return_tab" value="songs">
                        <input type="hidden" name="ma_bai_hat" value="<?= (int)$s['ma_bai_hat'] ?>">
                        <button type="submit" class="btn btn-primary btn-sm">Duyệt</button>
                      </form>
                      <button type="button" class="btn btn-danger btn-sm" onclick='openRejectSong(<?= (int)$s['ma_bai_hat'] ?>, <?= e(json_encode($s['ten_bai_hat'], JSON_UNESCAPED_UNICODE)) ?>, "songs")'>Từ chối</button>
                    <?php elseif ($s['trang_thai'] === 'da_duyet'): ?>
                      <button type="button" class="btn btn-danger btn-sm" onclick='openTakedownSong(<?= (int)$s['ma_bai_hat'] ?>, <?= e(json_encode($s['ten_bai_hat'], JSON_UNESCAPED_UNICODE)) ?>)'>Gỡ phát hành</button>
                      <span class="action-slot-empty" aria-hidden="true"></span>
                    <?php else: ?>
                      <form method="post" data-confirm="Khôi phục phát hành|Xác nhận duyệt hiển thị lại bài hát &quot;<?= e($s['ten_bai_hat']) ?>&quot; trên PRISM Music?|Khôi phục|primary">
                        <input type="hidden" name="action" value="restore_song">
                        <input type="hidden" name="return_tab" value="songs">
                        <input type="hidden" name="ma_bai_hat" value="<?= (int)$s['ma_bai_hat'] ?>">
                        <button type="submit" class="btn btn-outline btn-sm">Khôi phục</button>
                      </form>
                      <span class="action-slot-empty" aria-hidden="true"></span>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
    <?= render_pagination($songsPage['meta'], '', 'bài hát') ?>
  </section>

<?php elseif ($tab === 'albums'): ?>
  <section class="panel">
    <div class="table-toolbar">
      <form method="get" action="<?= e(url('admin/content.php')) ?>" class="toolbar-filters">
        <input type="hidden" name="tab" value="albums">
        <div class="search-box">
          <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
          <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm tên album, nghệ sĩ, nhà cung cấp...">
          <?php if ($q !== ''): ?>
            <a class="search-clear-btn" href="<?= e(url('admin/content.php?tab=albums' . ($statusFilter !== '' ? '&status=' . urlencode($statusFilter) : ''))) ?>" title="Xóa từ khóa">×</a>
          <?php endif; ?>
        </div>
        <select name="status" class="form-control" style="width:auto;min-width:155px;" onchange="PRISMApp.submitForm(this.form)">
          <option value="">Tất cả trạng thái</option>
          <option value="da_duyet" <?= $statusFilter === 'da_duyet' ? 'selected' : '' ?>>Đã duyệt</option>
          <option value="cho_duyet" <?= $statusFilter === 'cho_duyet' ? 'selected' : '' ?>>Chờ duyệt</option>
          <option value="an" <?= $statusFilter === 'an' ? 'selected' : '' ?>>Đang ẩn</option>
        </select>
      </form>
      <div class="toolbar-actions">
        <span class="badge badge-muted mono-num"><?= number_format($albumsTotal, 0, ',', '.') ?> album</span>
      </div>
    </div>

    <?php if ($hasFilter): ?>
      <div class="filter-result-bar">
        <span>Đang hiển thị <strong><?= number_format($albumsTotal, 0, ',', '.') ?></strong> album<?= $q !== '' ? ' cho "' . e($q) . '"' : '' ?></span>
        <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/content.php?tab=albums')) ?>">Xóa bộ lọc</a>
      </div>
    <?php endif; ?>

    <div class="table-scroll">
      <?php if (empty($albums)): ?>
        <?= render_empty_state('Chưa có album phù hợp', 'Thử xóa bộ lọc hoặc tìm từ khóa khác.') ?>
      <?php else: ?>
        <table class="light-table">
          <thead><tr><th>Album</th><th>Nghệ sĩ / NCC</th><th>Thể loại</th><th style="text-align:right;">Bài hát</th><th style="text-align:right;">Năm</th><th>Trạng thái</th><th style="text-align:right;">Thao tác</th></tr></thead>
          <tbody>
            <?php foreach ($albums as $al):
                $isPublicAl = ($al['trang_thai'] === 'da_duyet' && (int)$al['so_bai_da_duyet'] > 0);
                $albumDetailPayload = [
                    'kind' => 'Album',
                    'circle' => false,
                    'image' => asset_url($al['url_anh_bia']),
                    'title' => (string)$al['ten_album'],
                    'subtitle' => 'Nghệ sĩ: ' . (string)$al['ten_nghe_si'],
                    'statusLabel' => status_label($al['trang_thai']),
                    'statusClass' => status_class($al['trang_thai']),
                    'meta' => [
                        ['label' => 'Nhà cung cấp chủ quản', 'value' => (string)$al['ten_ncc']],
                        ['label' => 'Thể loại', 'value' => (string)$al['ten_the_loai']],
                        ['label' => 'Năm phát hành', 'value' => (string)(int)$al['nam_phat_hanh']],
                        ['label' => 'Số bài hát', 'value' => (int)$al['so_bai_hat'] . ' bài (' . (int)$al['so_bai_da_duyet'] . ' đã duyệt)'],
                    ],
                    'bio' => '',
                    'songs' => $songsByAlbum[(int)$al['ma_album']] ?? [],
                ];
            ?>
              <tr>
                <td>
                  <div class="track-cell">
                    <img class="track-thumb" src="<?= e(asset_url($al['url_anh_bia'])) ?>" alt="">
                    <strong><?= e($al['ten_album']) ?></strong>
                  </div>
                </td>
                <td>
                  <div><strong><?= e($al['ten_nghe_si']) ?></strong></div>
                  <div style="font-size:12px;color:var(--text-secondary);">NCC: <?= e($al['ten_ncc']) ?></div>
                </td>
                <td><span class="badge badge-muted"><?= e($al['ten_the_loai']) ?></span></td>
                <td class="mono-num" style="text-align:right;font-weight:600;"><?= number_format((int)$al['so_bai_hat'], 0, ',', '.') ?></td>
                <td class="mono-num" style="text-align:right;"><?= (int)$al['nam_phat_hanh'] ?></td>
                <td>
                  <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
                    <?= render_status_badge($al['trang_thai']) ?>
                    <?php if ($isPublicAl): ?>
                      <span class="badge badge-lime">Đang công khai</span>
                    <?php elseif ($al['trang_thai'] !== 'an'): ?>
                      <span class="badge badge-muted">Chưa công khai · Cần bài được duyệt</span>
                    <?php endif; ?>
                  </div>
                </td>
                <td style="text-align:right;white-space:nowrap;">
                  <div class="action-grid action-grid-adm-view">
                    <button type="button" class="btn btn-outline btn-sm" onclick='openEntityDetailModal(<?= e(json_encode($albumDetailPayload, JSON_UNESCAPED_UNICODE)) ?>)'>Xem chi tiết</button>
                    <?php if ($al['trang_thai'] === 'an'): ?>
                      <form method="post">
                        <input type="hidden" name="action" value="toggle_album_visibility">
                        <input type="hidden" name="ma_album" value="<?= (int)$al['ma_album'] ?>">
                        <button type="submit" class="btn btn-outline btn-sm">Hiện lại</button>
                      </form>
                    <?php else: ?>
                      <form method="post" data-confirm="Ẩn album|Tạm ẩn hiển thị công khai album &quot;<?= e($al['ten_album']) ?>&quot; và gửi thông báo cho Nhà cung cấp?|Ẩn album|danger">
                        <input type="hidden" name="action" value="toggle_album_visibility">
                        <input type="hidden" name="ma_album" value="<?= (int)$al['ma_album'] ?>">
                        <button type="submit" class="btn btn-outline btn-sm">Ẩn</button>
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
    <?= render_pagination($albumsPage['meta'], '', 'album') ?>
  </section>

<?php elseif ($tab === 'artists'): ?>
  <section class="panel">
    <div class="table-toolbar">
      <form method="get" action="<?= e(url('admin/content.php')) ?>" class="toolbar-filters">
        <input type="hidden" name="tab" value="artists">
        <div class="search-box">
          <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
          <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm nghệ sĩ, nhà cung cấp, quốc gia...">
          <?php if ($q !== ''): ?>
            <a class="search-clear-btn" href="<?= e(url('admin/content.php?tab=artists' . ($statusFilter !== '' ? '&status=' . urlencode($statusFilter) : ''))) ?>" title="Xóa từ khóa">×</a>
          <?php endif; ?>
        </div>
        <select name="status" class="form-control" style="width:auto;min-width:155px;" onchange="PRISMApp.submitForm(this.form)">
          <option value="">Tất cả trạng thái</option>
          <option value="hoat_dong" <?= $statusFilter === 'hoat_dong' ? 'selected' : '' ?>>Hoạt động</option>
          <option value="an" <?= $statusFilter === 'an' ? 'selected' : '' ?>>Đang ẩn</option>
        </select>
      </form>
      <div class="toolbar-actions">
        <span class="badge badge-muted mono-num"><?= number_format($artistsTotal, 0, ',', '.') ?> nghệ sĩ</span>
      </div>
    </div>

    <?php if ($hasFilter): ?>
      <div class="filter-result-bar">
        <span>Đang hiển thị <strong><?= number_format($artistsTotal, 0, ',', '.') ?></strong> nghệ sĩ<?= $q !== '' ? ' cho "' . e($q) . '"' : '' ?></span>
        <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/content.php?tab=artists')) ?>">Xóa bộ lọc</a>
      </div>
    <?php endif; ?>

    <div class="table-scroll">
      <?php if (empty($artists)): ?>
        <?= render_empty_state('Không tìm thấy nghệ sĩ nào', 'Thử thay đổi từ khóa hoặc bộ lọc trạng thái.') ?>
      <?php else: ?>
        <table class="light-table">
          <thead><tr><th>Nghệ sĩ</th><th>Nhà cung cấp quản lý</th><th>Quốc gia</th><th style="text-align:right;">Bài hát</th><th>Trạng thái</th><th style="text-align:right;">Thao tác</th></tr></thead>
          <tbody>
            <?php foreach ($artists as $a):
                $isPublicAr = ($a['trang_thai'] === 'hoat_dong' && (int)$a['so_bai_da_duyet'] > 0);
                $artistDetailPayload = [
                    'kind' => 'Hồ sơ nghệ sĩ',
                    'circle' => true,
                    'image' => asset_url($a['url_anh']),
                    'title' => (string)$a['ten_nghe_si'],
                    'subtitle' => 'Quốc gia: ' . (string)$a['quoc_gia'],
                    'statusLabel' => status_label($a['trang_thai']),
                    'statusClass' => status_class($a['trang_thai']),
                    'meta' => [
                        ['label' => 'Nhà cung cấp chủ quản', 'value' => (string)$a['ten_ncc']],
                        ['label' => 'Quốc gia', 'value' => (string)$a['quoc_gia']],
                        ['label' => 'Số album', 'value' => (int)$a['so_album'] . ' album'],
                        ['label' => 'Số bài hát', 'value' => (int)$a['so_bai_hat'] . ' bài (' . (int)$a['so_bai_da_duyet'] . ' đã duyệt)'],
                    ],
                    'bio' => (string)($a['tieu_su'] ?? ''),
                    'songs' => $songsByArtist[(int)$a['ma_nghe_si']] ?? [],
                ];
            ?>
              <tr>
                <td>
                  <div class="track-cell">
                    <img class="track-thumb" style="border-radius:50%;" src="<?= e(asset_url($a['url_anh'])) ?>" alt="">
                    <div>
                      <strong><?= e($a['ten_nghe_si']) ?></strong>
                      <div style="font-size:12px;color:var(--text-secondary);"><?= e($a['tieu_su'] ?: 'Chưa cập nhật tiểu sử') ?></div>
                    </div>
                  </div>
                </td>
                <td><?= e($a['ten_ncc']) ?></td>
                <td><?= e($a['quoc_gia']) ?></td>
                <td class="mono-num" style="text-align:right;font-weight:600;"><?= number_format((int)$a['so_bai_hat'], 0, ',', '.') ?></td>
                <td>
                  <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
                    <?= render_status_badge($a['trang_thai']) ?>
                    <?php if ($isPublicAr): ?>
                      <span class="badge badge-lime">Đang công khai</span>
                    <?php elseif ($a['trang_thai'] !== 'an'): ?>
                      <span class="badge badge-muted">Chưa công khai · Cần bài được duyệt</span>
                    <?php endif; ?>
                  </div>
                </td>
                <td style="text-align:right;white-space:nowrap;">
                  <div class="action-grid action-grid-adm-view">
                    <button type="button" class="btn btn-outline btn-sm" onclick='openEntityDetailModal(<?= e(json_encode($artistDetailPayload, JSON_UNESCAPED_UNICODE)) ?>)'>Xem chi tiết</button>
                    <?php if ($a['trang_thai'] === 'an'): ?>
                      <form method="post">
                        <input type="hidden" name="action" value="toggle_artist_visibility">
                        <input type="hidden" name="ma_nghe_si" value="<?= (int)$a['ma_nghe_si'] ?>">
                        <button type="submit" class="btn btn-outline btn-sm">Hiện lại</button>
                      </form>
                    <?php else: ?>
                      <form method="post" data-confirm="Ẩn hồ sơ nghệ sĩ|Tạm ẩn hiển thị công khai hồ sơ nghệ sĩ &quot;<?= e($a['ten_nghe_si']) ?>&quot; và gửi thông báo cho Nhà cung cấp?|Ẩn hồ sơ|danger">
                        <input type="hidden" name="action" value="toggle_artist_visibility">
                        <input type="hidden" name="ma_nghe_si" value="<?= (int)$a['ma_nghe_si'] ?>">
                        <button type="submit" class="btn btn-outline btn-sm">Ẩn</button>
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
    <?= render_pagination($artistsPage['meta'], '', 'nghệ sĩ') ?>
  </section>

<?php else: ?>
  <section class="panel">
    <div class="table-toolbar">
      <form method="get" action="<?= e(url('admin/content.php')) ?>" class="toolbar-filters">
        <input type="hidden" name="tab" value="genres">
        <div class="search-box">
          <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
          <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm thể loại nhạc...">
          <?php if ($q !== ''): ?>
            <a class="search-clear-btn" href="<?= e(url('admin/content.php?tab=genres')) ?>" title="Xóa từ khóa">×</a>
          <?php endif; ?>
        </div>
      </form>
      <div class="toolbar-actions">
        <button type="button" class="btn btn-primary" onclick="openGenreDrawer(null)">+ Thêm Thể loại</button>
      </div>
    </div>

    <?php if ($hasFilter): ?>
      <div class="filter-result-bar">
        <span>Đang hiển thị <strong><?= number_format($genresTotal, 0, ',', '.') ?></strong> thể loại<?= $q !== '' ? ' cho "' . e($q) . '"' : '' ?></span>
        <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/content.php?tab=genres')) ?>">Xóa bộ lọc</a>
      </div>
    <?php endif; ?>

    <div class="table-scroll">
      <?php if (empty($genres)): ?>
        <?= render_empty_state('Không tìm thấy thể loại nào', 'Hãy thêm thể loại mới cho danh mục nhạc.', '<button type="button" class="btn btn-primary btn-sm" onclick="openGenreDrawer(null)">+ Thêm Thể loại</button>') ?>
      <?php else: ?>
        <table class="light-table">
          <thead><tr><th>#</th><th>Thể loại</th><th>Mô tả</th><th style="text-align:right;">Bài hát</th><th style="text-align:right;">Thao tác</th></tr></thead>
          <tbody>
            <?php foreach ($genres as $g):
                $canDeleteGenre = ((int)$g['so_bai_hat'] === 0 && (int)$g['so_album'] === 0);
            ?>
              <tr>
                <td class="mono-num">#<?= (int)$g['ma_the_loai'] ?></td>
                <td><strong><?= e($g['ten_the_loai']) ?></strong></td>
                <td style="color:var(--text-secondary);"><?= e($g['mo_ta'] ?: '—') ?></td>
                <td class="mono-num" style="text-align:right;font-weight:600;"><?= number_format((int)$g['so_bai_hat'], 0, ',', '.') ?></td>
                <td style="text-align:right;white-space:nowrap;">
                  <div class="action-grid action-grid-genres">
                    <button type="button" class="btn btn-outline btn-sm" onclick='openGenreDrawer(<?= e(json_encode($g, JSON_UNESCAPED_UNICODE)) ?>)'>Sửa</button>
                    <?php if ($canDeleteGenre): ?>
                      <form method="post" data-confirm="Xóa thể loại nhạc|Bạn có chắc chắn muốn xóa thể loại &quot;<?= e($g['ten_the_loai']) ?>&quot; khỏi hệ thống?|Xóa thể loại|danger">
                        <input type="hidden" name="action" value="delete_genre">
                        <input type="hidden" name="ma_the_loai" value="<?= (int)$g['ma_the_loai'] ?>">
                        <button type="submit" class="btn btn-danger btn-sm">Xóa</button>
                      </form>
                    <?php else: ?>
                      <span class="action-slot-empty" aria-hidden="true"></span>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
    <?= render_pagination($genresPage['meta'], '', 'thể loại') ?>
  </section>
<?php endif; ?>

<!-- Slide-Over Drawer: Thêm / Sửa Thể loại (System Taxonomy) -->
<div id="genre-drawer" class="drawer-backdrop" onclick="if(event.target===this)PRISMApp.closeDrawer('genre-drawer')">
  <form method="post" action="<?= e(url('admin/content.php?tab=genres')) ?>" class="drawer-panel">
    <input type="hidden" name="action" value="save_genre">
    <input type="hidden" name="ma_the_loai" id="gd-id" value="0">
    <div class="drawer-header">
      <div>
        <div id="gd-kicker" class="modal-kicker">Thể loại</div>
        <h2 id="gd-title" class="modal-title" style="margin:0;">Thêm Thể loại mới</h2>
      </div>
      <button type="button" class="modal-close-btn" style="position:static;" onclick="PRISMApp.closeDrawer('genre-drawer')"><?= prism_icon('x', 16) ?></button>
    </div>
    <div class="drawer-body">
      <div class="form-group">
        <label class="form-label">Tên thể loại *</label>
        <input type="text" name="ten_the_loai" id="gd-ten" class="form-control" required>
      </div>
      <div class="form-group">
        <label class="form-label">Mô tả ngắn</label>
        <textarea name="mo_ta" id="gd-mota" class="form-control" rows="3"></textarea>
      </div>
    </div>
    <div class="drawer-footer">
      <button type="button" class="btn btn-secondary" onclick="PRISMApp.closeDrawer('genre-drawer')">Hủy bỏ</button>
      <button type="submit" class="btn btn-primary">Lưu Thể loại</button>
    </div>
  </form>
</div>

<!-- Reject Song Modal -->
<div id="reject-song-modal" class="modal-backdrop" onclick="if(event.target===this)PRISMApp.closeModal('reject-song-modal')">
  <div class="modal-box" style="max-width:460px;">
    <button type="button" class="modal-close-btn" onclick="PRISMApp.closeModal('reject-song-modal')"><?= prism_icon('x', 16) ?></button>
    <div class="modal-kicker">Từ chối nội dung</div>
    <h2 id="reject-song-title" class="modal-title">Từ chối bài hát</h2>
    <form method="post" action="<?= e(url('admin/content.php')) ?>">
      <input type="hidden" name="action" value="reject_song">
      <input type="hidden" name="return_tab" id="reject-song-tab" value="moderation">
      <input type="hidden" name="ma_bai_hat" id="reject-song-id" value="0">
      <div class="form-group">
        <label class="form-label">Lý do từ chối *</label>
        <textarea name="ly_do_tu_choi" id="reject-song-reason" class="form-control" rows="3" placeholder="VD: Chất lượng âm thanh chưa đạt hoặc thiếu thông tin bản quyền..." required></textarea>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn btn-secondary" onclick="PRISMApp.closeModal('reject-song-modal')">Hủy bỏ</button>
        <button type="submit" class="btn btn-danger">Xác nhận Từ chối</button>
      </div>
    </form>
  </div>
</div>

<!-- Takedown Song Modal (Gỡ phát hành bài đã duyệt) -->
<div id="takedown-song-modal" class="modal-backdrop" onclick="if(event.target===this)PRISMApp.closeModal('takedown-song-modal')">
  <div class="modal-box" style="max-width:460px;">
    <button type="button" class="modal-close-btn" onclick="PRISMApp.closeModal('takedown-song-modal')"><?= prism_icon('x', 16) ?></button>
    <div class="modal-kicker">Chế tài kiểm duyệt</div>
    <h2 id="takedown-song-title" class="modal-title">Gỡ phát hành bài hát</h2>
    <form method="post" action="<?= e(url('admin/content.php?tab=songs')) ?>">
      <input type="hidden" name="action" value="takedown_song">
      <input type="hidden" name="return_tab" value="songs">
      <input type="hidden" name="ma_bai_hat" id="takedown-song-id" value="0">
      <div class="form-group">
        <label class="form-label">Lý do vi phạm / bản quyền *</label>
        <textarea name="ly_do_tu_choi" id="takedown-song-reason" class="form-control" rows="3" placeholder="VD: Tranh chấp bản quyền âm thanh hoặc vi phạm tiêu chuẩn nội dung..." required></textarea>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn btn-secondary" onclick="PRISMApp.closeModal('takedown-song-modal')">Hủy bỏ</button>
        <button type="submit" class="btn btn-danger">Xác nhận Gỡ phát hành</button>
      </div>
    </form>
  </div>
</div>

<!-- Read-Only Entity Detail Modal (Album & Artist) -->
<div id="entity-detail-modal" class="modal-backdrop" onclick="if(event.target===this)PRISMApp.closeModal('entity-detail-modal')">
  <div class="modal-box lyrics-modal-box" style="max-width:620px;">
    <button type="button" class="modal-close-btn" onclick="PRISMApp.closeModal('entity-detail-modal')" aria-label="Đóng"><?= prism_icon('x', 16) ?></button>
    <div class="lyrics-modal-head">
      <img id="edm-img" class="lyrics-modal-cover" src="" alt="">
      <div class="lyrics-modal-meta">
        <div id="edm-kicker" class="modal-kicker" style="margin-bottom:2px;">Chi tiết</div>
        <div class="lyrics-modal-title-row">
          <h3 id="edm-title" class="lyrics-modal-title">—</h3>
          <span id="edm-status" class="badge badge-muted">—</span>
        </div>
        <div id="edm-subtitle" class="lyrics-modal-artist">—</div>
      </div>
    </div>
    <div class="lyrics-modal-body" style="padding:14px 2px;">
      <div id="edm-meta-grid" class="renewal-summary-grid" style="grid-template-columns:repeat(2,minmax(0,1fr));margin-bottom:14px;"></div>
      <div id="edm-bio-wrap" style="display:none;margin-bottom:14px;font-size:13px;color:var(--text-secondary);line-height:1.6;"></div>
      <div style="font-size:12px;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:0.04em;margin-bottom:8px;">Danh sách bài hát liên quan</div>
      <div id="edm-songs-list" class="entity-detail-songs"></div>
    </div>
    <div class="lyrics-modal-foot" style="justify-content:flex-end;">
      <button type="button" class="btn btn-secondary btn-sm" onclick="PRISMApp.closeModal('entity-detail-modal')">Đóng</button>
    </div>
  </div>
</div>

<script data-pjax-run>
(function () {
  function initAdminContentModeration() {
    window.openRejectSong = function (id, title, returnTab) {
      document.getElementById('reject-song-id').value = String(id);
      document.getElementById('reject-song-tab').value = returnTab || 'moderation';
      document.getElementById('reject-song-title').textContent = 'Từ chối: ' + title;
      const ta = document.getElementById('reject-song-reason');
      if (ta) ta.value = '';
      PRISMApp.openModal('reject-song-modal');
    };

    window.openTakedownSong = function (id, title) {
      document.getElementById('takedown-song-id').value = String(id);
      document.getElementById('takedown-song-title').textContent = 'Gỡ phát hành: ' + title;
      const ta = document.getElementById('takedown-song-reason');
      if (ta) ta.value = '';
      PRISMApp.openModal('takedown-song-modal');
    };

    window.openGenreDrawer = function (g) {
      if (!g) {
        document.getElementById('gd-kicker').textContent = 'Thêm thể loại';
        document.getElementById('gd-title').textContent = 'Thêm Thể loại mới';
        document.getElementById('gd-id').value = '0';
        document.getElementById('gd-ten').value = '';
        document.getElementById('gd-mota').value = '';
      } else {
        document.getElementById('gd-kicker').textContent = 'Chỉnh sửa thể loại';
        document.getElementById('gd-title').textContent = 'Cập nhật: ' + g.ten_the_loai;
        document.getElementById('gd-id').value = String(g.ma_the_loai);
        document.getElementById('gd-ten').value = g.ten_the_loai || '';
        document.getElementById('gd-mota').value = g.mo_ta || '';
      }
      PRISMApp.openDrawer('genre-drawer');
    };

    window.openEntityDetailModal = function (info) {
      if (!info) return;
      const img = document.getElementById('edm-img');
      const kicker = document.getElementById('edm-kicker');
      const title = document.getElementById('edm-title');
      const sub = document.getElementById('edm-subtitle');
      const st = document.getElementById('edm-status');
      const metaGrid = document.getElementById('edm-meta-grid');
      const bioWrap = document.getElementById('edm-bio-wrap');
      const songsList = document.getElementById('edm-songs-list');

      if (img) {
        img.src = info.image || '';
        img.style.borderRadius = info.circle ? '50%' : 'var(--radius-md)';
      }
      if (kicker) kicker.textContent = info.kind || 'Chi tiết';
      if (title) title.textContent = info.title || '—';
      if (sub) sub.textContent = info.subtitle || '—';
      if (st) {
        st.textContent = info.statusLabel || '—';
        st.className = 'badge ' + (info.statusClass || 'badge-muted');
      }
      if (metaGrid) {
        metaGrid.innerHTML = '';
        (info.meta || []).forEach((item) => {
          const cell = document.createElement('div');
          const lbl = document.createElement('div');
          lbl.className = 'renewal-summary-label';
          lbl.textContent = item.label || '';
          const val = document.createElement('div');
          val.className = 'renewal-summary-val';
          val.textContent = item.value || '—';
          cell.appendChild(lbl);
          cell.appendChild(val);
          metaGrid.appendChild(cell);
        });
      }
      if (bioWrap) {
        const bioText = String(info.bio || '').trim();
        if (bioText !== '') {
          bioWrap.textContent = bioText;
          bioWrap.style.display = '';
        } else {
          bioWrap.style.display = 'none';
        }
      }
      if (songsList) {
        songsList.innerHTML = '';
        const list = Array.isArray(info.songs) ? info.songs : [];
        if (list.length === 0) {
          const empty = document.createElement('div');
          empty.className = 'lyrics-modal-empty';
          empty.style.padding = '20px 10px';
          empty.textContent = 'Chưa có bài hát nào liên kết.';
          songsList.appendChild(empty);
        } else {
          list.forEach((tr) => {
            const row = document.createElement('div');
            row.className = 'entity-detail-song-row';
            const left = document.createElement('div');
            left.className = 'entity-detail-song-title';
            left.textContent = tr.title || '';
            const right = document.createElement('div');
            right.className = 'entity-detail-song-right';
            const metaSpan = document.createElement('span');
            metaSpan.className = 'mono-meta';
            metaSpan.textContent = (tr.duration || '') + ' · ' + (tr.plays || '0') + ' lượt';
            const badge = document.createElement('span');
            badge.className = 'badge ' + (tr.statusClass || 'badge-muted');
            badge.textContent = tr.statusLabel || '';
            right.appendChild(metaSpan);
            right.appendChild(badge);
            row.appendChild(left);
            row.appendChild(right);
            songsList.appendChild(row);
          });
        }
      }
      PRISMApp.openModal('entity-detail-modal');
    };

    if (window.PRISMProviderPlayer && typeof window.PRISMProviderPlayer.syncRowButtons === 'function') {
      window.PRISMProviderPlayer.syncRowButtons();
    }
  }

  if (window.PRISMApp) initAdminContentModeration();
  else document.addEventListener('DOMContentLoaded', initAdminContentModeration, { once: true });
})();
</script>

<?php render_admin_footer(); ?>
