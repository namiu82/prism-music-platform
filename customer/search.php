<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_customer.php';
require_once PRISM_ROOT . '/includes/customer_music_helpers.php';

$q = trim((string)($_GET['q'] ?? ''));
$type = (string)($_GET['type'] ?? 'all');
if (!in_array($type, ['all', 'songs', 'artists', 'albums'], true)) {
    $type = 'all';
}

$pageHeading = $q !== '' ? 'Kết quả tìm kiếm' : 'Tìm kiếm';
$pageSub = $q !== '' ? 'Từ khóa: "' . $q . '"' : 'Duyệt theo thể loại & tìm kiếm nhanh';
$ctx = render_customer_header($pageHeading, 'search', $q, $pageSub);
$user = $ctx['user'];
$ent = $ctx['entitlement'];
$userId = (int)$user['ma_nguoi_dung'];

$favIds = prism_get_user_fav_ids($userId);
$followedArtistIds = prism_get_user_followed_artist_ids($userId);
$songPub = prism_sql_song_public('bh', 'ns');
$artistLic = prism_sql_active_copyright_exists('ns.ma_nguoi_dung');
$songPubSub = prism_sql_song_public('bh_pub', 'ns_pub');

$matchingArtists = [];
$matchingSongs = [];
$matchingAlbums = [];
$featuredArtist = null;
$featuredArtistTracks = [];

if ($q !== '') {
    $like = '%' . $q . '%';

    // 1. Matching Artists (strictly with active copyright + >= 1 approved song)
    $arStmt = db()->prepare(
        "SELECT ns.*,
                (SELECT COUNT(*) FROM bai_hat bh WHERE bh.ma_nghe_si = ns.ma_nghe_si AND bh.trang_thai = 'da_duyet') AS so_bai,
                (SELECT COALESCE(SUM(bh.luot_nghe), 0) FROM bai_hat bh WHERE bh.ma_nghe_si = ns.ma_nghe_si AND bh.trang_thai = 'da_duyet') AS tong_luot_nghe,
                (SELECT COUNT(*) FROM theo_doi_nghe_si td WHERE td.ma_nghe_si = ns.ma_nghe_si) AS so_theo_doi
         FROM nghe_si ns
         WHERE ns.trang_thai = 'hoat_dong'
           AND {$artistLic}
           AND EXISTS (SELECT 1 FROM bai_hat bh_pub WHERE bh_pub.ma_nghe_si = ns.ma_nghe_si AND bh_pub.trang_thai = 'da_duyet')
           AND (ns.ten_nghe_si LIKE ? OR COALESCE(ns.quoc_gia, '') LIKE ?)
         ORDER BY tong_luot_nghe DESC, ns.ma_nghe_si ASC
         LIMIT 12"
    );
    $arStmt->execute([$like, $like]);
    $matchingArtists = $arStmt->fetchAll();

    // 2. Matching Songs (approved + active copyright)
    $sStmt = db()->prepare(
        "SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album
         FROM bai_hat bh
         JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
         JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
         LEFT JOIN album al ON al.ma_album = bh.ma_album
         WHERE {$songPub}
           AND (bh.ten_bai_hat LIKE ? OR ns.ten_nghe_si LIKE ? OR COALESCE(al.ten_album, '') LIKE ? OR tl.ten_the_loai LIKE ?)
         ORDER BY bh.luot_nghe DESC, bh.ma_bai_hat ASC
         LIMIT 30"
    );
    $sStmt->execute([$like, $like, $like, $like]);
    $matchingSongs = $sStmt->fetchAll();

    // 3. Matching Albums (strictly with active copyright + >= 1 licensed approved song)
    $alStmt = db()->prepare(
        "SELECT al.*, ns.ten_nghe_si, tl.ten_the_loai,
                (SELECT COUNT(*) FROM bai_hat bh_pub JOIN nghe_si ns_pub ON ns_pub.ma_nghe_si = bh_pub.ma_nghe_si WHERE bh_pub.ma_album = al.ma_album AND {$songPubSub}) AS so_bai
         FROM album al
         JOIN nghe_si ns ON ns.ma_nghe_si = al.ma_nghe_si
         JOIN the_loai tl ON tl.ma_the_loai = al.ma_the_loai
         WHERE al.trang_thai = 'da_duyet'
           AND {$artistLic}
           AND EXISTS (SELECT 1 FROM bai_hat bh_pub JOIN nghe_si ns_pub ON ns_pub.ma_nghe_si = bh_pub.ma_nghe_si WHERE bh_pub.ma_album = al.ma_album AND {$songPubSub})
           AND (al.ten_album LIKE ? OR ns.ten_nghe_si LIKE ? OR tl.ten_the_loai LIKE ?)
         ORDER BY al.nam_phat_hanh DESC, al.ma_album ASC
         LIMIT 12"
    );
    $alStmt->execute([$like, $like, $like]);
    $matchingAlbums = $alStmt->fetchAll();

    // Featured top artist card when an artist matches
    if (!empty($matchingArtists)) {
        $featuredArtist = $matchingArtists[0];
        $faStmt = db()->prepare(
            "SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album
             FROM bai_hat bh
             JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
             JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
             LEFT JOIN album al ON al.ma_album = bh.ma_album
             WHERE {$songPub} AND bh.ma_nghe_si = ?
             ORDER BY bh.luot_nghe DESC"
        );
        $faStmt->execute([(int)$featuredArtist['ma_nghe_si']]);
        $featuredArtistTracks = array_map(
            static fn(array $row): array => prism_build_track_payload($row, $favIds),
            $faStmt->fetchAll()
        );
    }

    // Helper: preload tracks per matching artist/album for hover Play buttons
    $artistTracksMap = [];
    foreach ($matchingArtists as $ma) {
        $aid = (int)$ma['ma_nghe_si'];
        if ($featuredArtist && $aid === (int)$featuredArtist['ma_nghe_si']) {
            $artistTracksMap[$aid] = $featuredArtistTracks;
            continue;
        }
        $st = db()->prepare(
            "SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album
             FROM bai_hat bh
             JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
             JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
             LEFT JOIN album al ON al.ma_album = bh.ma_album
             WHERE {$songPub} AND bh.ma_nghe_si = ?
             ORDER BY bh.luot_nghe DESC LIMIT 15"
        );
        $st->execute([$aid]);
        $artistTracksMap[$aid] = array_map(static fn(array $r): array => prism_build_track_payload($r, $favIds), $st->fetchAll());
    }

    $albumTracksMap = [];
    foreach ($matchingAlbums as $mal) {
        $alid = (int)$mal['ma_album'];
        $st = db()->prepare(
            "SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album
             FROM bai_hat bh
             JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
             JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
             LEFT JOIN album al ON al.ma_album = bh.ma_album
             WHERE {$songPub} AND bh.ma_album = ?
             ORDER BY bh.ma_bai_hat ASC"
        );
        $st->execute([$alid]);
        $albumTracksMap[$alid] = array_map(static fn(array $r): array => prism_build_track_payload($r, $favIds), $st->fetchAll());
    }
} else {
    // Empty Search State: 5 Genre Browse Cards + Popular Searches + Top 6 Trending Tracks
    $genres = db()->query(
        "SELECT tl.*,
                (SELECT COUNT(*) FROM bai_hat bh JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si WHERE bh.ma_the_loai = tl.ma_the_loai AND {$songPub}) AS so_bai
         FROM the_loai tl
         ORDER BY tl.ma_the_loai ASC"
    )->fetchAll();

    $trendingSongs = db()->query(
        "SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album
         FROM bai_hat bh
         JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
         JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
         LEFT JOIN album al ON al.ma_album = bh.ma_album
         WHERE {$songPub}
         ORDER BY bh.luot_nghe DESC
         LIMIT 6"
    )->fetchAll();

    $popularQueries = [
        'Sơn Tùng M-TP', 'Obito', 'MCK', 'HIEUTHUHAI', 'SOOBIN',
        'tlinh', 'The Weeknd', 'G-DRAGON', 'Đánh Đổi', 'After Hours',
    ];
}
?>

<?php if ($q === ''): ?>
  <!-- Empty Search: Duyệt theo thể loại & Tìm kiếm phổ biến -->
  <div class="section-head" style="margin-top:4px;">
    <h2 class="section-title">Duyệt theo thể loại</h2>
    <a class="section-link" href="<?= e(url('customer/browse.php')) ?>">Xem toàn bộ kho nhạc →</a>
  </div>
  <div class="genre-browse-grid">
    <?php foreach ($genres as $g):
        $gid = (int)$g['ma_the_loai'];
    ?>
      <a class="genre-browse-card"
         href="<?= e(url('customer/browse.php?the_loai=' . $gid)) ?>"
         style="background:<?= e(prism_genre_accent($gid)) ?>;">
        <div class="genre-browse-info">
          <div class="genre-browse-title"><?= e($g['ten_the_loai']) ?></div>
          <div class="genre-browse-sub mono-meta"><?= (int)$g['so_bai'] ?> bài hát</div>
        </div>
        <img class="genre-browse-cover" src="<?= e(asset_url(prism_genre_cover($gid))) ?>" alt="<?= e($g['ten_the_loai']) ?>">
      </a>
    <?php endforeach; ?>
  </div>

  <div class="section-head" style="margin-top:28px;">
    <h2 class="section-title">Tìm kiếm phổ biến</h2>
  </div>
  <div class="quick-search-chips">
    <?php foreach ($popularQueries as $pq): ?>
      <a class="filter-pill" href="<?= e(url('customer/search.php?q=' . urlencode($pq))) ?>">
        <?= prism_icon('search', 12) ?> <span><?= e($pq) ?></span>
      </a>
    <?php endforeach; ?>
  </div>

  <section class="panel" style="margin-top:24px;">
    <div class="panel-header" style="margin-bottom:14px;">
      <div>
        <h2 class="panel-title">Đang thịnh hành trên PRISM</h2>
        <div class="panel-sub">Các ca khúc được nghe nhiều nhất hiện tại</div>
      </div>
      <a class="btn btn-secondary btn-sm" href="<?= e(url('customer/browse.php')) ?>">Khám phá thêm →</a>
    </div>
    <div class="table-wrap">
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
          <?php foreach ($trendingSongs as $idx => $s): ?>
            <?= prism_render_track_row($s, $idx + 1, $favIds, $ent) ?>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>

<?php else:
    $totalMatches = count($matchingSongs) + count($matchingArtists) + count($matchingAlbums);
    $chipBase = static fn(string $t): string => url('customer/search.php?' . http_build_query(['q' => $q, 'type' => $t]));
?>
  <!-- Filter Chips: Tất cả | Bài hát | Nghệ sĩ | Album -->
  <div class="filter-bar" style="margin-bottom:20px;">
    <a class="filter-pill <?= $type === 'all' ? 'active' : '' ?>" href="<?= e($chipBase('all')) ?>">Tất cả (<?= $totalMatches ?>)</a>
    <a class="filter-pill <?= $type === 'songs' ? 'active' : '' ?>" href="<?= e($chipBase('songs')) ?>">Bài hát (<?= count($matchingSongs) ?>)</a>
    <a class="filter-pill <?= $type === 'artists' ? 'active' : '' ?>" href="<?= e($chipBase('artists')) ?>">Nghệ sĩ (<?= count($matchingArtists) ?>)</a>
    <a class="filter-pill <?= $type === 'albums' ? 'active' : '' ?>" href="<?= e($chipBase('albums')) ?>">Album (<?= count($matchingAlbums) ?>)</a>
  </div>

  <?php if ($totalMatches === 0): ?>
    <section class="panel">
      <?= render_empty_state(
          'Không tìm thấy kết quả cho "' . $q . '"',
          'Hãy kiểm tra lại chính tả hoặc thử tìm kiếm theo tên nghệ sĩ, tên album hoặc thể loại khác.',
          '<a class="btn btn-primary btn-sm" href="' . e(url('customer/search.php')) . '">Duyệt theo thể loại</a>'
      ) ?>
    </section>
  <?php else: ?>

    <!-- Featured Artist Hero Card (when searching an artist in "Tất cả") -->
    <?php if ($type === 'all' && $featuredArtist):
        $faId = (int)$featuredArtist['ma_nghe_si'];
        $faFollowing = in_array($faId, $followedArtistIds, true);
    ?>
      <section class="search-top-artist-card">
        <a class="search-top-artist-avatar-link" href="<?= e(url('customer/artist.php?id=' . $faId)) ?>">
          <img class="search-top-artist-avatar" src="<?= e(asset_url($featuredArtist['url_anh'])) ?>" alt="<?= e($featuredArtist['ten_nghe_si']) ?>">
        </a>
        <div class="search-top-artist-info">
          <span class="badge badge-lime" style="margin-bottom:8px;">Nghệ sĩ nổi bật</span>
          <h2 class="search-top-artist-name">
            <a href="<?= e(url('customer/artist.php?id=' . $faId)) ?>"><?= e($featuredArtist['ten_nghe_si']) ?></a>
          </h2>
          <div class="mono-meta" style="margin-top:4px;">
            <?= (int)$featuredArtist['so_bai'] ?> bài hát · <?= number_format((int)$featuredArtist['tong_luot_nghe'], 0, ',', '.') ?> lượt nghe
            · <span data-follower-count="<?= $faId ?>"><?= number_format((int)$featuredArtist['so_theo_doi'], 0, ',', '.') ?></span> người theo dõi
          </div>
          <?php if (!empty($featuredArtist['tieu_su'])): ?>
            <p class="search-top-artist-bio"><?= e($featuredArtist['tieu_su']) ?></p>
          <?php endif; ?>
        </div>
        <div class="search-top-artist-actions">
          <?php if (!empty($featuredArtistTracks)): ?>
            <button type="button" class="btn btn-primary"
                    onclick='PRISMPlayer.playQueue(<?= e(json_encode($featuredArtistTracks, JSON_UNESCAPED_UNICODE)) ?>)'>
              <?= prism_icon('play', 14) ?> Phát
            </button>
          <?php endif; ?>
          <button type="button"
                  class="btn <?= $faFollowing ? 'btn-secondary' : 'btn-outline' ?> follow-artist-btn<?= $faFollowing ? ' is-following' : '' ?>"
                  data-follow-artist="<?= $faId ?>"
                  aria-pressed="<?= $faFollowing ? 'true' : 'false' ?>">
            <?= $faFollowing ? 'Đang theo dõi' : 'Theo dõi' ?>
          </button>
          <a class="btn btn-secondary" href="<?= e(url('customer/artist.php?id=' . $faId)) ?>">Xem nghệ sĩ</a>
        </div>
      </section>
    <?php endif; ?>

    <!-- Matching Songs -->
    <?php if ($type === 'all' || $type === 'songs'): ?>
      <section class="panel">
        <div class="panel-header" style="margin-bottom:14px;">
          <div>
            <h2 class="panel-title">Bài hát khớp</h2>
            <div class="panel-sub"><?= count($matchingSongs) ?> bài hát phù hợp với "<?= e($q) ?>"</div>
          </div>
          <?php if (!empty($matchingSongs)):
              $matchPayloads = array_map(static fn(array $r): array => prism_build_track_payload($r, $favIds), $matchingSongs);
          ?>
            <button type="button" class="btn btn-secondary btn-sm"
                    onclick='PRISMPlayer.playQueue(<?= e(json_encode($matchPayloads, JSON_UNESCAPED_UNICODE)) ?>)'>
              <?= prism_icon('play', 13) ?> Phát tất cả
            </button>
          <?php endif; ?>
        </div>

        <?php if (empty($matchingSongs)): ?>
          <?= render_empty_state('Không có bài hát khớp', 'Thử chuyển sang tab Nghệ sĩ hoặc Album để xem kết quả khác.') ?>
        <?php else: ?>
          <div class="table-wrap">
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
                <?php foreach ($matchingSongs as $idx => $s): ?>
                  <?= prism_render_track_row($s, $idx + 1, $favIds, $ent) ?>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <!-- Matching Artists Grid -->
    <?php if ($type === 'artists' || ($type === 'all' && count($matchingArtists) > 1)): ?>
      <div class="section-head" style="margin-top:24px;">
        <h2 class="section-title">Nghệ sĩ liên quan</h2>
      </div>
      <?php if (empty($matchingArtists)): ?>
        <section class="panel"><?= render_empty_state('Không tìm thấy nghệ sĩ khớp', 'Thử từ khóa khác.') ?></section>
      <?php else: ?>
        <div class="spotify-shelf-grid">
          <?php foreach ($matchingArtists as $ar):
              $aid = (int)$ar['ma_nghe_si'];
              $aTracks = $artistTracksMap[$aid] ?? [];
              $isFol = in_array($aid, $followedArtistIds, true);
          ?>
            <div class="artist-card">
              <a class="artist-card-link" href="<?= e(url('customer/artist.php?id=' . $aid)) ?>">
                <div class="artist-card-avatar-wrap">
                  <img class="artist-card-avatar" src="<?= e(asset_url($ar['url_anh'])) ?>" alt="<?= e($ar['ten_nghe_si']) ?>">
                  <?php if (!empty($aTracks)): ?>
                    <button type="button" class="shelf-play-btn" title="Phát nhạc của <?= e($ar['ten_nghe_si']) ?>" aria-label="Phát nhạc của <?= e($ar['ten_nghe_si']) ?>"
                            onclick='event.preventDefault();event.stopPropagation();PRISMPlayer.playQueue(<?= e(json_encode($aTracks, JSON_UNESCAPED_UNICODE)) ?>)'>
                      <?= prism_icon('play', 16) ?>
                    </button>
                  <?php endif; ?>
                </div>
                <div class="artist-card-name"><?= e($ar['ten_nghe_si']) ?></div>
                <div class="artist-card-sub">Nghệ sĩ · <?= (int)$ar['so_bai'] ?> bài</div>
              </a>
              <button type="button"
                      class="btn btn-sm <?= $isFol ? 'btn-secondary' : 'btn-outline' ?> follow-artist-btn<?= $isFol ? ' is-following' : '' ?>"
                      style="margin-top:10px;width:100%;"
                      data-follow-artist="<?= $aid ?>"
                      aria-pressed="<?= $isFol ? 'true' : 'false' ?>">
                <?= $isFol ? 'Đang theo dõi' : 'Theo dõi' ?>
              </button>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    <?php endif; ?>

    <!-- Matching Albums Row -->
    <?php if ($type === 'albums' || ($type === 'all' && !empty($matchingAlbums))): ?>
      <div class="section-head" style="margin-top:26px;">
        <h2 class="section-title">Album liên quan</h2>
      </div>
      <?php if (empty($matchingAlbums)): ?>
        <section class="panel"><?= render_empty_state('Không tìm thấy album khớp', 'Thử từ khóa khác.') ?></section>
      <?php else: ?>
        <div class="spotify-shelf-grid">
          <?php foreach ($matchingAlbums as $al):
              $alid = (int)$al['ma_album'];
              $alTracks = $albumTracksMap[$alid] ?? [];
          ?>
            <div class="album-card">
              <a class="album-card-link" href="<?= e(url('customer/album.php?id=' . $alid)) ?>">
                <div class="album-card-cover-wrap">
                  <img class="album-card-cover" src="<?= e(asset_url($al['url_anh_bia'])) ?>" alt="<?= e($al['ten_album']) ?>">
                  <?php if (!empty($alTracks)): ?>
                    <button type="button" class="shelf-play-btn" title="Phát album <?= e($al['ten_album']) ?>" aria-label="Phát album <?= e($al['ten_album']) ?>"
                            onclick='event.preventDefault();event.stopPropagation();PRISMPlayer.playQueue(<?= e(json_encode($alTracks, JSON_UNESCAPED_UNICODE)) ?>)'>
                      <?= prism_icon('play', 16) ?>
                    </button>
                  <?php endif; ?>
                </div>
                <div class="album-card-title"><?= e($al['ten_album']) ?></div>
                <div class="album-card-sub"><?= e($al['ten_nghe_si']) ?> · <?= (int)$al['nam_phat_hanh'] ?></div>
              </a>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    <?php endif; ?>

  <?php endif; ?>
<?php endif; ?>

<?php render_customer_footer($ent); ?>
