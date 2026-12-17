<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_customer.php';
require_once PRISM_ROOT . '/includes/customer_music_helpers.php';

// Preserve backward compatibility if old bookmarks link to index.php with filter query params
if (
    isset($_GET['the_loai']) || isset($_GET['nghe_si']) || isset($_GET['album'])
    || isset($_GET['collection']) || isset($_GET['page']) || isset($_GET['sort'])
) {
    $qs = http_build_query($_GET);
    redirect('customer/browse.php' . ($qs !== '' ? '?' . $qs : ''));
}
if (!empty($_GET['q'])) {
    redirect('customer/search.php?q=' . urlencode(trim((string)$_GET['q'])));
}

$ctx = render_customer_header('Khám phá', 'discover', '');
$user = $ctx['user'];
$ent = $ctx['entitlement'];
$userId = (int)$user['ma_nguoi_dung'];

$favIds = prism_get_user_fav_ids($userId);
$songPub = prism_sql_song_public('bh', 'ns');
$artistLic = prism_sql_active_copyright_exists('ns.ma_nguoi_dung');
$songPubSub = prism_sql_song_public('bh_pub', 'ns_pub');

// 1. Top 10 Trending Songs (approved + active copyright contract)
$top10Songs = db()->query(
    "SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album
     FROM bai_hat bh
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
     LEFT JOIN album al ON al.ma_album = bh.ma_album
     WHERE {$songPub}
     ORDER BY bh.luot_nghe DESC, bh.ma_bai_hat ASC
     LIMIT 10"
)->fetchAll();
$top10Payloads = array_map(static fn(array $r): array => prism_build_track_payload($r, $favIds), $top10Songs);
$totalApprovedSongs = (int)db()->query(
    "SELECT COUNT(*)
     FROM bai_hat bh
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     WHERE {$songPub}"
)->fetchColumn();
$totalPublicArtists = (int)db()->query(
    "SELECT COUNT(*) FROM nghe_si ns
     WHERE ns.trang_thai = 'hoat_dong'
       AND {$artistLic}
       AND EXISTS (SELECT 1 FROM bai_hat bh WHERE bh.ma_nghe_si = ns.ma_nghe_si AND bh.trang_thai = 'da_duyet')"
)->fetchColumn();
$totalPublicAlbums = (int)db()->query(
    "SELECT COUNT(*) FROM album al
     JOIN nghe_si ns ON ns.ma_nghe_si = al.ma_nghe_si
     WHERE al.trang_thai = 'da_duyet'
       AND {$artistLic}
       AND EXISTS (SELECT 1 FROM bai_hat bh_pub JOIN nghe_si ns_pub ON ns_pub.ma_nghe_si = bh_pub.ma_nghe_si WHERE bh_pub.ma_album = al.ma_album AND {$songPubSub})"
)->fetchColumn();

// 2. Featured Artists Shelf (top 6 by plays, strictly with >= 1 licensed approved song)
$featuredArtists = db()->query(
    "SELECT ns.*,
            (SELECT COUNT(*) FROM bai_hat bh WHERE bh.ma_nghe_si = ns.ma_nghe_si AND bh.trang_thai = 'da_duyet') AS so_bai,
            (SELECT COALESCE(SUM(bh.luot_nghe), 0) FROM bai_hat bh WHERE bh.ma_nghe_si = ns.ma_nghe_si AND bh.trang_thai = 'da_duyet') AS tong_luot
     FROM nghe_si ns
     WHERE ns.trang_thai = 'hoat_dong'
       AND {$artistLic}
       AND EXISTS (SELECT 1 FROM bai_hat bh_pub WHERE bh_pub.ma_nghe_si = ns.ma_nghe_si AND bh_pub.trang_thai = 'da_duyet')
     ORDER BY tong_luot DESC, ns.ma_nghe_si ASC
     LIMIT 6"
)->fetchAll();

$artistTracksMap = [];
foreach ($featuredArtists as $fa) {
    $aid = (int)$fa['ma_nghe_si'];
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

// 3. Trending Albums Shelf (top 6 by total plays, strictly with >= 1 licensed approved song)
$trendingAlbums = db()->query(
    "SELECT al.*, ns.ten_nghe_si, tl.ten_the_loai,
            (SELECT COUNT(*) FROM bai_hat bh_pub JOIN nghe_si ns_pub ON ns_pub.ma_nghe_si = bh_pub.ma_nghe_si WHERE bh_pub.ma_album = al.ma_album AND {$songPubSub}) AS so_bai,
            (SELECT COALESCE(SUM(bh_pub.luot_nghe), 0) FROM bai_hat bh_pub JOIN nghe_si ns_pub ON ns_pub.ma_nghe_si = bh_pub.ma_nghe_si WHERE bh_pub.ma_album = al.ma_album AND {$songPubSub}) AS tong_luot
     FROM album al
     JOIN nghe_si ns ON ns.ma_nghe_si = al.ma_nghe_si
     JOIN the_loai tl ON tl.ma_the_loai = al.ma_the_loai
     WHERE al.trang_thai = 'da_duyet'
       AND {$artistLic}
       AND EXISTS (SELECT 1 FROM bai_hat bh_pub JOIN nghe_si ns_pub ON ns_pub.ma_nghe_si = bh_pub.ma_nghe_si WHERE bh_pub.ma_album = al.ma_album AND {$songPubSub})
     ORDER BY tong_luot DESC, al.nam_phat_hanh DESC
     LIMIT 6"
)->fetchAll();

$albumTracksMap = [];
foreach ($trendingAlbums as $tal) {
    $alid = (int)$tal['ma_album'];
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

// 4. Recently Played (compact chips — only currently licensed approved tracks)
$recStmt = db()->prepare(
    "SELECT bh.ma_bai_hat, bh.ma_nghe_si, bh.ma_album, bh.ten_bai_hat, bh.url_mp3_128, bh.url_mp3_320, bh.url_anh_bia, bh.thoi_luong_giay, bh.luot_nghe,
            ns.ten_nghe_si, tl.ten_the_loai, al.ten_album, MAX(lsn.thoi_gian_nghe) AS lan_cuoi
     FROM lich_su_nghe lsn
     JOIN bai_hat bh ON bh.ma_bai_hat = lsn.ma_bai_hat
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
     LEFT JOIN album al ON al.ma_album = bh.ma_album
     WHERE lsn.ma_nguoi_dung = ? AND {$songPub}
     GROUP BY bh.ma_bai_hat, bh.ma_nghe_si, bh.ma_album, bh.ten_bai_hat, bh.url_mp3_128, bh.url_mp3_320, bh.url_anh_bia, bh.thoi_luong_giay, bh.luot_nghe, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album
     ORDER BY lan_cuoi DESC
     LIMIT 6"
);
$recStmt->execute([$userId]);
$recentTracks = $recStmt->fetchAll();

// 5. Featured Curated Collections (4 cards)
$fetchCuratedGenres = static function (array $genreIds) use ($favIds, $songPub): array {
    $ph = implode(',', array_fill(0, count($genreIds), '?'));
    $st = db()->prepare(
        "SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album
         FROM bai_hat bh
         JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
         JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
         LEFT JOIN album al ON al.ma_album = bh.ma_album
         WHERE {$songPub} AND bh.ma_the_loai IN ({$ph})
         ORDER BY bh.luot_nghe DESC LIMIT 20"
    );
    $st->execute($genreIds);
    return array_map(static fn(array $r): array => prism_build_track_payload($r, $favIds), $st->fetchAll());
};

$featuredCards = [
    [
        'title' => 'V-Pop Đỉnh Cao',
        'sub' => 'Sơn Tùng M-TP, J97',
        'cover' => 'assets/covers/sontung_noi_nay_co_anh.jpg',
        'href' => url('customer/browse.php?the_loai=2'),
        'tracks' => $fetchCuratedGenres([2]),
    ],
    [
        'title' => 'Rap Việt Underground',
        'sub' => 'Obito, MCK, HIEUTHUHAI, Wxrdie',
        'cover' => 'assets/covers/album_danh_doi.jpg',
        'href' => url('customer/browse.php?the_loai=1'),
        'tracks' => $fetchCuratedGenres([1]),
    ],
    [
        'title' => 'R&B & Chill',
        'sub' => 'tlinh, SOOBIN',
        'cover' => 'assets/covers/album_bat_no_len.jpg',
        'href' => url('customer/browse.php?the_loai=3'),
        'tracks' => $fetchCuratedGenres([3]),
    ],
    [
        'title' => 'US-UK & K-Pop Hits',
        'sub' => 'The Weeknd, Justin Bieber, G-DRAGON',
        'cover' => 'assets/covers/album_after_hours.jpg',
        'href' => url('customer/browse.php?collection=intl'),
        'tracks' => $fetchCuratedGenres([4, 5]),
    ],
];

$leadSong = $top10Songs[0] ?? null;
?>

<!-- 1. Hero Banner -->
<section class="hero-banner <?= $leadSong ? 'has-cover-bg' : '' ?>">
  <?php if ($leadSong): ?>
    <div class="hero-bg-art" style="background-image:url('<?= e(asset_url($leadSong['url_anh_bia'])) ?>');" aria-hidden="true"></div>
  <?php endif; ?>
  <div class="hero-bg-scrim" aria-hidden="true"></div>

  <div class="hero-banner-content">
    <h1>Giai điệu cho những ngày<span>thật chill</span></h1>
    <p>Tìm soundtrack phù hợp với từng khoảnh khắc — phát nhạc tức thì ngay trên trình duyệt ở chất lượng <span class="mono-num"><?= (int)$ent['chat_luong'] ?> kbps</span>.</p>

    <div class="hero-stats-strip">
      <div class="hero-stat-item">
        <span class="hero-stat-val mono-num"><?= number_format($totalApprovedSongs, 0, ',', '.') ?></span>
        <span class="hero-stat-lbl">Bài hát bản quyền</span>
      </div>
      <span class="hero-stat-sep" aria-hidden="true"></span>
      <div class="hero-stat-item">
        <span class="hero-stat-val mono-num"><?= number_format($totalPublicArtists, 0, ',', '.') ?></span>
        <span class="hero-stat-lbl">Nghệ sĩ · <?= number_format($totalPublicAlbums, 0, ',', '.') ?> album</span>
      </div>
      <span class="hero-stat-sep" aria-hidden="true"></span>
      <div class="hero-stat-item">
        <span class="hero-stat-val mono-num">320 kbps</span>
        <span class="hero-stat-lbl"><?= $ent['co_quang_cao'] ? 'Nâng cấp không quảng cáo' : 'Không quảng cáo · Tải offline' ?></span>
      </div>
    </div>

    <div style="display:flex;gap:12px;flex-wrap:wrap;">
      <button type="button" class="btn btn-primary btn-lg" onclick="PRISMPlayer.playFirst()"><?= prism_icon('play', 15) ?> Nghe ngay</button>
      <a class="btn btn-secondary btn-lg" href="<?= e(url('customer/plans.php')) ?>">Gói dịch vụ (<?= e($ent['ten_goi']) ?>)</a>
    </div>
  </div>

  <?php if ($leadSong):
      $leadPayload = prism_build_track_payload($leadSong, $favIds);
  ?>
    <button type="button" class="hero-studio-card is-playable"
            title="Bấm để phát bài hát nổi bật: <?= e($leadSong['ten_bai_hat']) ?>"
            onclick='PRISMPlayer.playTrack(<?= e(json_encode($leadPayload, JSON_UNESCAPED_UNICODE)) ?>)'>
      <div class="hero-studio-badge-row">
        <span class="hero-trending-badge">
          <?= prism_icon('flame', 13) ?>
          <span>#1 Thịnh hành</span>
        </span>
        <span class="hero-studio-quality mono-num"><?= (int)$ent['chat_luong'] ?> kbps</span>
      </div>
      <div class="hero-studio-head">
        <img class="hero-studio-cover" src="<?= e(asset_url($leadSong['url_anh_bia'])) ?>" alt="<?= e($leadSong['ten_bai_hat']) ?>">
        <div style="min-width:0;flex:1;">
          <div class="hero-studio-title"><?= e($leadSong['ten_bai_hat']) ?></div>
          <div class="hero-studio-artist"><?= e($leadSong['ten_nghe_si']) ?> · <?= e($leadSong['ten_the_loai']) ?></div>
        </div>
        <span class="hero-studio-play-pill" aria-hidden="true">▶</span>
      </div>
      <div class="hero-studio-bars is-animated" aria-hidden="true">
        <?php
          $hBars = [34, 58, 82, 48, 92, 62, 40, 74, 88, 52, 68, 96, 60, 44, 78, 54, 72, 46];
          foreach ($hBars as $bi => $bh):
        ?>
          <span class="<?= $bi < 11 ? 'lit' : '' ?>" style="--bar-h:<?= $bh ?>%;--bar-delay:<?= ($bi % 7) * 140 ?>ms;height:<?= $bh ?>%;"></span>
        <?php endforeach; ?>
      </div>
      <div class="hero-studio-foot">
        <span class="mono-num"><?= number_format((int)$leadSong['luot_nghe'], 0, ',', '.') ?> lượt nghe</span>
        <span class="mono-num">Thời lượng <?= format_duration((int)$leadSong['thoi_luong_giay']) ?></span>
      </div>
    </button>
  <?php endif; ?>
</section>

<!-- 2. Gợi ý dành cho bạn (4 Curated Cards) -->
<div class="section-head">
  <h2 class="section-title">Gợi ý dành cho bạn</h2>
  <a class="section-link" href="<?= e(url('customer/browse.php')) ?>">Xem kho nhạc →</a>
</div>
<div class="featured-grid">
  <?php foreach ($featuredCards as $card): ?>
    <div class="media-card">
      <a class="media-card-link" href="<?= e($card['href']) ?>">
        <div class="media-card-thumb-wrap">
          <img class="media-card-thumb" src="<?= e(asset_url($card['cover'])) ?>" alt="<?= e($card['title']) ?>">
          <?php if (!empty($card['tracks'])): ?>
            <button type="button"
                    class="media-card-play-btn"
                    title="Phát tuyển tập <?= e($card['title']) ?>"
                    aria-label="Phát tuyển tập <?= e($card['title']) ?>"
                    onclick='event.preventDefault();event.stopPropagation();PRISMPlayer.playQueue(<?= e(json_encode($card['tracks'], JSON_UNESCAPED_UNICODE)) ?>)'>
              <?= prism_icon('play', 16) ?>
            </button>
          <?php endif; ?>
        </div>
        <div class="media-card-body">
          <div class="media-card-title"><?= e($card['title']) ?></div>
          <div class="media-card-sub"><?= e($card['sub']) ?></div>
        </div>
      </a>
    </div>
  <?php endforeach; ?>
</div>

<!-- 3. Hàng Nghệ sĩ nổi bật (Circular Real-Photo Shelf) -->
<div class="section-head">
  <h2 class="section-title">Nghệ sĩ nổi bật</h2>
  <a class="section-link" href="<?= e(url('customer/search.php?type=artists')) ?>">Khám phá nghệ sĩ →</a>
</div>
<div class="spotify-shelf-grid" style="margin-bottom:32px;">
  <?php foreach ($featuredArtists as $ar):
      $aid = (int)$ar['ma_nghe_si'];
      $aTracks = $artistTracksMap[$aid] ?? [];
  ?>
    <div class="artist-card">
      <a class="artist-card-link" href="<?= e(url('customer/artist.php?id=' . $aid)) ?>">
        <div class="artist-card-avatar-wrap">
          <img class="artist-card-avatar" src="<?= e(asset_url($ar['url_anh'])) ?>" alt="<?= e($ar['ten_nghe_si']) ?>">
          <?php if (!empty($aTracks)): ?>
            <button type="button"
                    class="shelf-play-btn"
                    title="Phát nhạc của <?= e($ar['ten_nghe_si']) ?>"
                    aria-label="Phát nhạc của <?= e($ar['ten_nghe_si']) ?>"
                    onclick='event.preventDefault();event.stopPropagation();PRISMPlayer.playQueue(<?= e(json_encode($aTracks, JSON_UNESCAPED_UNICODE)) ?>)'>
              <?= prism_icon('play', 16) ?>
            </button>
          <?php endif; ?>
        </div>
        <div class="artist-card-name"><?= e($ar['ten_nghe_si']) ?></div>
        <div class="artist-card-sub">Nghệ sĩ</div>
      </a>
    </div>
  <?php endforeach; ?>
</div>

<!-- 4. Hàng Album thịnh hành (Square Cover Shelf) -->
<div class="section-head">
  <h2 class="section-title">Album thịnh hành</h2>
  <a class="section-link" href="<?= e(url('customer/browse.php')) ?>">Tất cả album →</a>
</div>
<div class="spotify-shelf-grid" style="margin-bottom:32px;">
  <?php foreach ($trendingAlbums as $al):
      $alid = (int)$al['ma_album'];
      $alTracks = $albumTracksMap[$alid] ?? [];
  ?>
    <div class="album-card">
      <a class="album-card-link" href="<?= e(url('customer/album.php?id=' . $alid)) ?>">
        <div class="album-card-cover-wrap">
          <img class="album-card-cover" src="<?= e(asset_url($al['url_anh_bia'])) ?>" alt="<?= e($al['ten_album']) ?>">
          <?php if (!empty($alTracks)): ?>
            <button type="button"
                    class="shelf-play-btn"
                    title="Phát album <?= e($al['ten_album']) ?>"
                    aria-label="Phát album <?= e($al['ten_album']) ?>"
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

<!-- 5. Phát gần đây (Compact) -->
<?php if (!empty($recentTracks)): ?>
  <div class="section-head">
    <h2 class="section-title">Phát gần đây</h2>
    <a class="section-link" href="<?= e(url('customer/library.php?tab=history')) ?>">Xem toàn bộ lịch sử →</a>
  </div>
  <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:32px;">
    <?php foreach ($recentTracks as $rt):
        $rtPayload = prism_build_track_payload($rt, $favIds);
    ?>
      <button type="button" class="mini-btn" style="height:34px;padding:0 12px;background:var(--bg-card);color:var(--text-primary);"
              onclick='PRISMPlayer.playTrack(<?= e(json_encode($rtPayload, JSON_UNESCAPED_UNICODE)) ?>)'>
        <span style="color:var(--text-muted);display:inline-flex;"><?= prism_icon('music', 14) ?></span>
        <span><?= e($rt['ten_bai_hat']) ?></span>
        <span style="color:var(--text-muted);">· <?= e($rt['ten_nghe_si']) ?></span>
      </button>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<!-- 6. Bảng xếp hạng Thịnh hành (Top 10) + CTA tới Kho nhạc đầy đủ -->
<section id="kho-nhac" class="panel">
  <div class="panel-header" style="margin-bottom:14px;">
    <div>
      <h2 class="panel-title">Bảng xếp hạng Thịnh hành (Top 10)</h2>
      <div class="panel-sub">10 ca khúc được nghe nhiều nhất trên PRISM</div>
    </div>
    <div style="display:flex;gap:14px;align-items:center;flex-wrap:wrap;">
      <?php if (!empty($top10Payloads)): ?>
        <button type="button" class="btn btn-secondary btn-sm"
                onclick='PRISMPlayer.playQueue(<?= e(json_encode($top10Payloads, JSON_UNESCAPED_UNICODE)) ?>)'>
          <?= prism_icon('play', 13) ?> Phát Top 10
        </button>
      <?php endif; ?>
      <a class="section-link" href="<?= e(url('customer/browse.php')) ?>">Xem tất cả →</a>
    </div>
  </div>

  <div class="table-wrap">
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
        <?php foreach ($top10Songs as $idx => $s): ?>
          <?= prism_render_track_row($s, $idx + 1, $favIds, $ent) ?>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div style="display:flex;justify-content:center;padding-top:18px;margin-top:10px;border-top:1px solid var(--border);">
    <a class="btn btn-secondary" href="<?= e(url('customer/browse.php')) ?>">
      Xem toàn bộ kho nhạc →
    </a>
  </div>
</section>

<?php render_customer_footer($ent); ?>
