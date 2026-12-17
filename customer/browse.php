<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_customer.php';
require_once PRISM_ROOT . '/includes/customer_music_helpers.php';

$q = trim((string)($_GET['q'] ?? ''));
$genreId = (int)($_GET['the_loai'] ?? 0);
$artistId = (int)($_GET['nghe_si'] ?? 0);
$albumId = (int)($_GET['album'] ?? 0);
$collectionKey = trim((string)($_GET['collection'] ?? ''));
if ($collectionKey !== 'intl') {
    $collectionKey = '';
}
$sort = $_GET['sort'] ?? 'popular';
if (!in_array($sort, ['popular', 'latest'], true)) {
    $sort = 'popular';
}

$ctx = render_customer_header('Kho nhạc PRISM', 'browse', '');
$user = $ctx['user'];
$ent = $ctx['entitlement'];
$userId = (int)$user['ma_nguoi_dung'];

$songPub = prism_sql_song_public('bh', 'ns');
$artistLic = prism_sql_active_copyright_exists('ns.ma_nguoi_dung');
$songPubSub = prism_sql_song_public('bh_pub', 'ns_pub');

$genres = db()->query('SELECT * FROM the_loai ORDER BY ten_the_loai ASC')->fetchAll();
$artists = db()->query(
    "SELECT ns.*
     FROM nghe_si ns
     WHERE ns.trang_thai = 'hoat_dong'
       AND {$artistLic}
       AND EXISTS (SELECT 1 FROM bai_hat bh_pub WHERE bh_pub.ma_nghe_si = ns.ma_nghe_si AND bh_pub.trang_thai = 'da_duyet')
     ORDER BY ns.ten_nghe_si ASC"
)->fetchAll();
$albums = db()->query(
    "SELECT al.*, ns.ten_nghe_si, tl.ten_the_loai
     FROM album al
     JOIN nghe_si ns ON ns.ma_nghe_si = al.ma_nghe_si
     JOIN the_loai tl ON tl.ma_the_loai = al.ma_the_loai
     WHERE al.trang_thai = 'da_duyet'
       AND {$artistLic}
       AND EXISTS (SELECT 1 FROM bai_hat bh_pub JOIN nghe_si ns_pub ON ns_pub.ma_nghe_si = bh_pub.ma_nghe_si WHERE bh_pub.ma_album = al.ma_album AND {$songPubSub})
     ORDER BY al.ma_album ASC"
)->fetchAll();

$favIds = prism_get_user_fav_ids($userId);

$where = [$songPub];
$params = [];
if ($q !== '') {
    $where[] = '(bh.ten_bai_hat LIKE ? OR ns.ten_nghe_si LIKE ? OR tl.ten_the_loai LIKE ? OR COALESCE(al.ten_album, \'\') LIKE ?)';
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like);
}
if ($genreId > 0) {
    $where[] = 'bh.ma_the_loai = ?';
    $params[] = $genreId;
}
if ($artistId > 0) {
    $where[] = 'bh.ma_nghe_si = ?';
    $params[] = $artistId;
}
if ($albumId > 0) {
    $where[] = 'bh.ma_album = ?';
    $params[] = $albumId;
}
if ($collectionKey === 'intl') {
    $where[] = 'bh.ma_the_loai IN (4, 5)';
}

$hasActiveFilter = ($q !== '' || $genreId > 0 || $artistId > 0 || $albumId > 0 || $collectionKey !== '');
$orderSql = $sort === 'latest' ? 'bh.ngay_tao DESC, bh.ma_bai_hat DESC' : 'bh.luot_nghe DESC, bh.ma_bai_hat ASC';

// Total & Pagination (15 tracks / page)
$cntStmt = db()->prepare(
    "SELECT COUNT(*)
     FROM bai_hat bh
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
     LEFT JOIN album al ON al.ma_album = bh.ma_album
     WHERE " . implode(' AND ', $where)
);
$cntStmt->execute($params);
$totalSongsFiltered = (int)$cntStmt->fetchColumn();
$songPag = paginate_params($totalSongsFiltered, 15);

$songStmt = db()->prepare(
    "SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album
     FROM bai_hat bh
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
     LEFT JOIN album al ON al.ma_album = bh.ma_album
     WHERE " . implode(' AND ', $where) . "
     ORDER BY {$orderSql}
     LIMIT {$songPag['limit']} OFFSET {$songPag['offset']}"
);
$songStmt->execute($params);
$songs = $songStmt->fetchAll();

// Optional Collection Banner when filtering by Genre / Artist / Album / Curated Intl
$collectionBanner = null;
$collectionTracks = [];
if ($albumId > 0 || $artistId > 0 || $genreId > 0 || $collectionKey !== '') {
    $colStmt = db()->prepare(
        "SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album
         FROM bai_hat bh
         JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
         JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
         LEFT JOIN album al ON al.ma_album = bh.ma_album
         WHERE " . implode(' AND ', $where) . "
         ORDER BY {$orderSql}
         LIMIT 100"
    );
    $colStmt->execute($params);
    $colRows = $colStmt->fetchAll();
    $collectionTracks = array_map(static fn(array $r): array => prism_build_track_payload($r, $favIds), $colRows);
    $colTotalPlays = array_sum(array_map(static fn(array $r): int => (int)$r['luot_nghe'], $colRows));

    if ($collectionKey === 'intl') {
        $collectionBanner = [
            'kicker' => 'TUYỂN TẬP QUỐC TẾ',
            'title' => 'US-UK & K-Pop Hits',
            'desc' => 'Tuyển tập bản hit quốc tế đỉnh cao từ The Weeknd, Justin Bieber và G-DRAGON.',
            'cover' => asset_url('assets/covers/album_after_hours.jpg'),
            'count' => $totalSongsFiltered,
            'plays' => $colTotalPlays,
        ];
    } elseif ($albumId > 0) {
        foreach ($albums as $al) {
            if ((int)$al['ma_album'] === $albumId) {
                $collectionBanner = [
                    'kicker' => 'ALBUM · ' . (int)$al['nam_phat_hanh'],
                    'title' => $al['ten_album'],
                    'desc' => 'Nghệ sĩ: ' . $al['ten_nghe_si'] . ' · Thể loại: ' . $al['ten_the_loai'],
                    'cover' => asset_url($al['url_anh_bia']),
                    'count' => $totalSongsFiltered,
                    'plays' => $colTotalPlays,
                ];
                break;
            }
        }
    } elseif ($artistId > 0) {
        foreach ($artists as $ar) {
            if ((int)$ar['ma_nghe_si'] === $artistId) {
                $collectionBanner = [
                    'kicker' => 'NGHỆ SĨ · ' . ($ar['quoc_gia'] ?: 'Việt Nam'),
                    'title' => $ar['ten_nghe_si'],
                    'desc' => $ar['tieu_su'] ?: 'Tuyển tập ca khúc phát hành chính thức trên PRISM Music.',
                    'cover' => asset_url($ar['url_anh']),
                    'count' => $totalSongsFiltered,
                    'plays' => $colTotalPlays,
                ];
                break;
            }
        }
    } elseif ($genreId > 0) {
        foreach ($genres as $g) {
            if ((int)$g['ma_the_loai'] === $genreId) {
                $collectionBanner = [
                    'kicker' => 'TUYỂN TẬP THỂ LOẠI',
                    'title' => $g['ten_the_loai'],
                    'desc' => $g['mo_ta'] ?: 'Những ca khúc nổi bật nhất thuộc thể loại ' . $g['ten_the_loai'] . '.',
                    'cover' => asset_url(prism_genre_cover($genreId)),
                    'count' => $totalSongsFiltered,
                    'plays' => $colTotalPlays,
                ];
                break;
            }
        }
    }
}

$buildBrowseUrl = static function (array $overrides = []) use ($q, $genreId, $artistId, $albumId, $collectionKey, $sort): string {
    $merged = array_merge([
        'q' => $q !== '' ? $q : null,
        'the_loai' => $genreId > 0 ? $genreId : null,
        'nghe_si' => $artistId > 0 ? $artistId : null,
        'album' => $albumId > 0 ? $albumId : null,
        'collection' => $collectionKey !== '' ? $collectionKey : null,
        'sort' => $sort !== 'popular' ? $sort : null,
    ], $overrides);
    $clean = array_filter($merged, static fn($v): bool => $v !== null && $v !== '' && $v !== 0);
    return url('customer/browse.php' . (!empty($clean) ? '?' . http_build_query($clean) : ''));
};
?>

<?php if ($collectionBanner !== null): ?>
  <section class="collection-banner">
    <img class="collection-banner-cover" src="<?= e($collectionBanner['cover']) ?>" alt="<?= e($collectionBanner['title']) ?>">
    <div class="collection-banner-info">
      <div class="collection-banner-kicker"><?= e($collectionBanner['kicker']) ?></div>
      <h2 class="collection-banner-title"><?= e($collectionBanner['title']) ?></h2>
      <p class="collection-banner-desc"><?= e($collectionBanner['desc']) ?></p>
      <div class="collection-banner-meta mono-meta">
        <span><?= number_format((int)$collectionBanner['count'], 0, ',', '.') ?> bài hát</span>
        <span>·</span>
        <span><?= number_format((int)$collectionBanner['plays'], 0, ',', '.') ?> lượt nghe</span>
      </div>
    </div>
    <div class="collection-banner-actions">
      <?php if (!empty($collectionTracks)): ?>
        <button type="button" class="btn btn-primary"
                onclick='PRISMPlayer.playQueue(<?= e(json_encode($collectionTracks, JSON_UNESCAPED_UNICODE)) ?>)'>
          <?= prism_icon('play', 14) ?> Phát tất cả
        </button>
        <button type="button" class="btn btn-secondary"
                onclick='PRISMPlayer.playQueueShuffled(<?= e(json_encode($collectionTracks, JSON_UNESCAPED_UNICODE)) ?>)'>
          <?= prism_icon('shuffle', 14) ?> Trộn bài
        </button>
      <?php endif; ?>
      <a class="btn btn-outline" href="<?= e(url('customer/browse.php')) ?>">Xóa lọc</a>
    </div>
  </section>
<?php endif; ?>

<section id="kho-nhac" class="panel">
  <div class="panel-header" style="margin-bottom:14px;">
    <div>
      <h2 class="panel-title">Toàn bộ kho nhạc PRISM</h2>
      <div class="panel-sub">Lọc theo thể loại, tìm theo tên bài hát, nghệ sĩ hoặc album và sắp xếp (15 bài / trang)</div>
    </div>
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
      <a class="filter-pill <?= $sort === 'popular' ? 'active' : '' ?>" href="<?= e($buildBrowseUrl(['sort' => 'popular'])) ?>">Phổ biến</a>
      <a class="filter-pill <?= $sort === 'latest' ? 'active' : '' ?>" href="<?= e($buildBrowseUrl(['sort' => 'latest'])) ?>">Mới nhất</a>
      <a class="btn btn-secondary btn-sm" href="<?= e(url('customer/index.php')) ?>">← Về Khám phá</a>
    </div>
  </div>

  <div class="filter-bar">
    <a class="filter-pill <?= (!$hasActiveFilter) ? 'active' : '' ?>" href="<?= e(url('customer/browse.php')) ?>">Tất cả</a>
    <?php foreach ($genres as $g): ?>
      <a class="filter-pill <?= $genreId === (int)$g['ma_the_loai'] ? 'active' : '' ?>"
         href="<?= e($buildBrowseUrl(['the_loai' => (int)$g['ma_the_loai'], 'collection' => null])) ?>">
        <?= e($g['ten_the_loai']) ?>
      </a>
    <?php endforeach; ?>
  </div>

  <form method="get" action="<?= e(url('customer/browse.php')) ?>" class="table-toolbar">
    <div class="toolbar-filters">
      <input type="hidden" name="sort" value="<?= e($sort) ?>">
      <?php if ($genreId > 0): ?><input type="hidden" name="the_loai" value="<?= $genreId ?>"><?php endif; ?>
      <?php if ($collectionKey !== ''): ?><input type="hidden" name="collection" value="<?= e($collectionKey) ?>"><?php endif; ?>
      <div class="search-box" style="max-width:440px;width:100%;">
        <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
        <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm tên bài hát, nghệ sĩ hoặc tên album...">
        <?php if ($q !== ''): ?>
          <a class="search-clear-btn" href="<?= e($buildBrowseUrl(['q' => null])) ?>" title="Xóa từ khóa">×</a>
        <?php endif; ?>
      </div>
    </div>
  </form>

  <?php if ($hasActiveFilter): ?>
    <div class="filter-result-bar">
      <span>
        Đang hiển thị <strong><?= number_format($totalSongsFiltered, 0, ',', '.') ?></strong> bài hát<?= $q !== '' ? ' cho "' . e($q) . '"' : ' theo bộ lọc đang chọn' ?>
      </span>
      <a class="btn btn-secondary btn-sm" href="<?= e(url('customer/browse.php')) ?>">Xóa bộ lọc</a>
    </div>
  <?php endif; ?>

  <div class="table-wrap">
    <?php if (empty($songs)): ?>
      <?= render_empty_state(
          'Không tìm thấy bài hát phù hợp',
          'Thử từ khóa khác hoặc xóa bộ lọc để xem lại toàn bộ kho nhạc PRISM.',
          '<a class="btn btn-primary btn-sm" href="' . e(url('customer/browse.php')) . '">Xem toàn bộ bài hát</a>'
      ) ?>
    <?php else: ?>
      <table class="prism-table">
        <thead>
          <tr>
            <th style="width:48px;">#</th>
            <th>Bài hát / Nghệ sĩ</th>
            <th>Thể loại</th>
            <th>Album</th>
            <th style="text-align:right;">Lượt nghe</th>
            <th style="text-align:right;">Thời lượng</th>
            <th style="text-align:right;">Thao tác</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($songs as $idx => $s): ?>
            <?= prism_render_track_row($s, $songPag['offset'] + $idx + 1, $favIds, $ent) ?>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>

  <?= render_pagination($songPag, 'kho-nhac', 'bài hát') ?>
</section>

<?php render_customer_footer($ent); ?>
