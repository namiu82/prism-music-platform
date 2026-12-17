<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_customer.php';
require_once PRISM_ROOT . '/includes/customer_music_helpers.php';

$artistId = (int)($_GET['id'] ?? 0);
$songPub = prism_sql_song_public('bh', 'ns');
$artistLic = prism_sql_active_copyright_exists('ns.ma_nguoi_dung');
$songPubSub = prism_sql_song_public('bh_pub', 'ns_pub');

$arStmt = db()->prepare(
    "SELECT ns.*,
            (SELECT COUNT(*) FROM theo_doi_nghe_si td WHERE td.ma_nghe_si = ns.ma_nghe_si) AS so_theo_doi
     FROM nghe_si ns
     WHERE ns.ma_nghe_si = ?
       AND ns.trang_thai = 'hoat_dong'
       AND {$artistLic}
       AND EXISTS (SELECT 1 FROM bai_hat bh_pub WHERE bh_pub.ma_nghe_si = ns.ma_nghe_si AND bh_pub.trang_thai = 'da_duyet')
     LIMIT 1"
);
$arStmt->execute([$artistId]);
$artist = $arStmt->fetch();

if (!$artist) {
    flash_set('warning', 'Nghệ sĩ hiện chưa có tác phẩm phát hành hoặc tạm ngừng bản quyền.');
    redirect('customer/index.php');
}

$ctx = render_customer_header($artist['ten_nghe_si'], 'artist', '', 'Hồ sơ nghệ sĩ · ' . ($artist['quoc_gia'] ?: 'Việt Nam'));
$user = $ctx['user'];
$ent = $ctx['entitlement'];
$userId = (int)$user['ma_nguoi_dung'];

$favIds = prism_get_user_fav_ids($userId);
$followedArtistIds = prism_get_user_followed_artist_ids($userId);
$isFollowing = in_array($artistId, $followedArtistIds, true);

// Popular songs by this artist (approved + active copyright)
$songStmt = db()->prepare(
    "SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album
     FROM bai_hat bh
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
     LEFT JOIN album al ON al.ma_album = bh.ma_album
     WHERE {$songPub} AND bh.ma_nghe_si = ?
     ORDER BY bh.luot_nghe DESC, bh.ma_bai_hat ASC"
);
$songStmt->execute([$artistId]);
$artistSongs = $songStmt->fetchAll();
$artistPayloads = array_map(static fn(array $r): array => prism_build_track_payload($r, $favIds), $artistSongs);
$totalPlays = array_sum(array_map(static fn(array $r): int => (int)$r['luot_nghe'], $artistSongs));

// Albums by this artist (strictly with active copyright + >= 1 licensed approved song)
$alStmt = db()->prepare(
    "SELECT al.*, ns.ten_nghe_si, tl.ten_the_loai,
            (SELECT COUNT(*) FROM bai_hat bh_pub JOIN nghe_si ns_pub ON ns_pub.ma_nghe_si = bh_pub.ma_nghe_si WHERE bh_pub.ma_album = al.ma_album AND {$songPubSub}) AS so_bai
     FROM album al
     JOIN nghe_si ns ON ns.ma_nghe_si = al.ma_nghe_si
     JOIN the_loai tl ON tl.ma_the_loai = al.ma_the_loai
     WHERE al.trang_thai = 'da_duyet'
       AND al.ma_nghe_si = ?
       AND {$artistLic}
       AND EXISTS (SELECT 1 FROM bai_hat bh_pub JOIN nghe_si ns_pub ON ns_pub.ma_nghe_si = bh_pub.ma_nghe_si WHERE bh_pub.ma_album = al.ma_album AND {$songPubSub})
     ORDER BY al.nam_phat_hanh DESC, al.ma_album DESC"
);
$alStmt->execute([$artistId]);
$artistAlbums = $alStmt->fetchAll();

$albumTracksMap = [];
foreach ($artistAlbums as $al) {
    $alid = (int)$al['ma_album'];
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

// Related / Other Artists to explore (strictly with active copyright + >= 1 approved song)
$otherStmt = db()->prepare(
    "SELECT ns.*,
            (SELECT COALESCE(SUM(bh.luot_nghe), 0) FROM bai_hat bh WHERE bh.ma_nghe_si = ns.ma_nghe_si AND bh.trang_thai = 'da_duyet') AS tong_luot
     FROM nghe_si ns
     WHERE ns.trang_thai = 'hoat_dong'
       AND ns.ma_nghe_si <> ?
       AND {$artistLic}
       AND EXISTS (SELECT 1 FROM bai_hat bh_pub WHERE bh_pub.ma_nghe_si = ns.ma_nghe_si AND bh_pub.trang_thai = 'da_duyet')
     ORDER BY tong_luot DESC
     LIMIT 6"
);
$otherStmt->execute([$artistId]);
$otherArtists = $otherStmt->fetchAll();

$coverUrl = asset_url($artist['url_anh']);
?>

<!-- Spotify-Style Blurred Ambient Artist Hero -->
<section class="entity-hero entity-hero-artist">
  <div class="entity-hero-backdrop" style="background-image:url('<?= e($coverUrl) ?>');" aria-hidden="true"></div>
  <div class="entity-hero-inner">
    <img class="entity-hero-avatar" src="<?= e($coverUrl) ?>" alt="<?= e($artist['ten_nghe_si']) ?>">
    <div class="entity-hero-content">
      <div class="entity-hero-kicker">NGHỆ SĨ ĐÃ XÁC MINH · <?= e($artist['quoc_gia'] ?: 'Việt Nam') ?></div>
      <h1 class="entity-hero-title"><?= e($artist['ten_nghe_si']) ?></h1>
      <?php if (!empty($artist['tieu_su'])): ?>
        <p class="entity-hero-desc"><?= e($artist['tieu_su']) ?></p>
      <?php endif; ?>
      <div class="entity-hero-stats mono-meta">
        <span><?= count($artistSongs) ?> bài hát</span>
        <span>·</span>
        <span><?= number_format($totalPlays, 0, ',', '.') ?> lượt nghe</span>
        <span>·</span>
        <span><strong data-follower-count="<?= $artistId ?>"><?= number_format((int)$artist['so_theo_doi'], 0, ',', '.') ?></strong> người theo dõi</span>
      </div>
      <div class="entity-hero-actions">
        <?php if (!empty($artistPayloads)): ?>
          <button type="button" class="btn btn-primary"
                  onclick='PRISMPlayer.playQueue(<?= e(json_encode($artistPayloads, JSON_UNESCAPED_UNICODE)) ?>)'>
            <?= prism_icon('play', 14) ?> Phát tất cả
          </button>
          <button type="button" class="btn btn-secondary"
                  onclick='PRISMPlayer.playQueueShuffled(<?= e(json_encode($artistPayloads, JSON_UNESCAPED_UNICODE)) ?>)'>
            <?= prism_icon('shuffle', 14) ?> Trộn bài
          </button>
        <?php endif; ?>
        <button type="button"
                class="btn <?= $isFollowing ? 'btn-secondary' : 'btn-outline' ?> follow-artist-btn<?= $isFollowing ? ' is-following' : '' ?>"
                data-follow-artist="<?= $artistId ?>"
                aria-pressed="<?= $isFollowing ? 'true' : 'false' ?>">
          <?= $isFollowing ? 'Đang theo dõi' : 'Theo dõi' ?>
        </button>
      </div>
    </div>
  </div>
</section>

<!-- Bài hát phổ biến của Nghệ sĩ -->
<section class="panel">
  <div class="panel-header" style="margin-bottom:14px;">
    <div>
      <h2 class="panel-title">Bài hát phổ biến</h2>
      <div class="panel-sub"><?= count($artistSongs) ?> ca khúc phát hành chính thức của <?= e($artist['ten_nghe_si']) ?></div>
    </div>
  </div>

  <?php if (empty($artistSongs)): ?>
    <?= render_empty_state('Chưa có bài hát được phát hành', 'Nghệ sĩ này hiện chưa có ca khúc nào ở trạng thái đã duyệt.') ?>
  <?php else: ?>
    <div class="table-wrap">
      <table class="prism-table">
        <thead>
          <tr>
            <th style="width:48px;">#</th>
            <th>Bài hát</th>
            <th>Thể loại</th>
            <th>Album</th>
            <th style="text-align:right;">Lượt nghe</th>
            <th style="text-align:right;">Thời lượng</th>
            <th style="text-align:right;">Thao tác</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($artistSongs as $idx => $s): ?>
            <?= prism_render_track_row($s, $idx + 1, $favIds, $ent) ?>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- Album của Nghệ sĩ -->
<?php if (!empty($artistAlbums)): ?>
  <div class="section-head" style="margin-top:26px;">
    <h2 class="section-title">Album của <?= e($artist['ten_nghe_si']) ?></h2>
  </div>
  <div class="spotify-shelf-grid" style="margin-bottom:32px;">
    <?php foreach ($artistAlbums as $al):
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
          <div class="album-card-sub"><?= (int)$al['nam_phat_hanh'] ?> · <?= (int)$al['so_bai'] ?> bài hát</div>
        </a>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<!-- Khám phá thêm Nghệ sĩ khác -->
<?php if (!empty($otherArtists)): ?>
  <div class="section-head" style="margin-top:24px;">
    <h2 class="section-title">Nghệ sĩ khác bạn có thể thích</h2>
  </div>
  <div class="spotify-shelf-grid">
    <?php foreach ($otherArtists as $oa): ?>
      <div class="artist-card">
        <a class="artist-card-link" href="<?= e(url('customer/artist.php?id=' . (int)$oa['ma_nghe_si'])) ?>">
          <div class="artist-card-avatar-wrap">
            <img class="artist-card-avatar" src="<?= e(asset_url($oa['url_anh'])) ?>" alt="<?= e($oa['ten_nghe_si']) ?>">
          </div>
          <div class="artist-card-name"><?= e($oa['ten_nghe_si']) ?></div>
          <div class="artist-card-sub">Nghệ sĩ</div>
        </a>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<?php render_customer_footer($ent); ?>
