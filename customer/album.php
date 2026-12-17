<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_customer.php';
require_once PRISM_ROOT . '/includes/customer_music_helpers.php';

$albumId = (int)($_GET['id'] ?? 0);
$songPub = prism_sql_song_public('bh', 'ns');
$artistLic = prism_sql_active_copyright_exists('ns.ma_nguoi_dung');
$songPubSub = prism_sql_song_public('bh_pub', 'ns_pub');

$alStmt = db()->prepare(
    "SELECT al.*, ns.ten_nghe_si, ns.url_anh AS anh_nghe_si, tl.ten_the_loai
     FROM album al
     JOIN nghe_si ns ON ns.ma_nghe_si = al.ma_nghe_si
     JOIN the_loai tl ON tl.ma_the_loai = al.ma_the_loai
     WHERE al.ma_album = ?
       AND al.trang_thai = 'da_duyet'
       AND {$artistLic}
       AND EXISTS (SELECT 1 FROM bai_hat bh_pub JOIN nghe_si ns_pub ON ns_pub.ma_nghe_si = bh_pub.ma_nghe_si WHERE bh_pub.ma_album = al.ma_album AND {$songPubSub})
     LIMIT 1"
);
$alStmt->execute([$albumId]);
$album = $alStmt->fetch();

if (!$album) {
    flash_set('warning', 'Album hiện chưa có tác phẩm phát hành hoặc tạm ngừng bản quyền.');
    redirect('customer/index.php');
}

$ctx = render_customer_header($album['ten_album'], 'album', '', 'Album · ' . $album['ten_nghe_si']);
$user = $ctx['user'];
$ent = $ctx['entitlement'];
$userId = (int)$user['ma_nguoi_dung'];

$favIds = prism_get_user_fav_ids($userId);

// Tracks in this album (approved + active copyright)
$tStmt = db()->prepare(
    "SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album
     FROM bai_hat bh
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
     LEFT JOIN album al ON al.ma_album = bh.ma_album
     WHERE {$songPub} AND bh.ma_album = ?
     ORDER BY bh.ma_bai_hat ASC"
);
$tStmt->execute([$albumId]);
$albumSongs = $tStmt->fetchAll();
$albumPayloads = array_map(static fn(array $r): array => prism_build_track_payload($r, $favIds), $albumSongs);
$totalDur = array_sum(array_map(static fn(array $r): int => (int)$r['thoi_luong_giay'], $albumSongs));
$totalPlays = array_sum(array_map(static fn(array $r): int => (int)$r['luot_nghe'], $albumSongs));

// Other trending albums (strictly with active copyright + >= 1 licensed approved song)
$otherAlStmt = db()->prepare(
    "SELECT al.*, ns.ten_nghe_si,
            (SELECT COUNT(*) FROM bai_hat bh_pub JOIN nghe_si ns_pub ON ns_pub.ma_nghe_si = bh_pub.ma_nghe_si WHERE bh_pub.ma_album = al.ma_album AND {$songPubSub}) AS so_bai
     FROM album al
     JOIN nghe_si ns ON ns.ma_nghe_si = al.ma_nghe_si
     WHERE al.trang_thai = 'da_duyet'
       AND al.ma_album <> ?
       AND {$artistLic}
       AND EXISTS (SELECT 1 FROM bai_hat bh_pub JOIN nghe_si ns_pub ON ns_pub.ma_nghe_si = bh_pub.ma_nghe_si WHERE bh_pub.ma_album = al.ma_album AND {$songPubSub})
     ORDER BY al.nam_phat_hanh DESC, al.ma_album ASC
     LIMIT 6"
);
$otherAlStmt->execute([$albumId]);
$otherAlbums = $otherAlStmt->fetchAll();

$coverUrl = asset_url($album['url_anh_bia']);
?>

<!-- Spotify-Style Album Hero -->
<section class="entity-hero entity-hero-album">
  <div class="entity-hero-backdrop" style="background-image:url('<?= e($coverUrl) ?>');" aria-hidden="true"></div>
  <div class="entity-hero-inner">
    <img class="entity-hero-cover" src="<?= e($coverUrl) ?>" alt="<?= e($album['ten_album']) ?>">
    <div class="entity-hero-content">
      <div class="entity-hero-kicker">ALBUM · <?= e($album['ten_the_loai']) ?></div>
      <h1 class="entity-hero-title"><?= e($album['ten_album']) ?></h1>
      <div class="entity-hero-artist-row">
        <a class="entity-artist-pill" href="<?= e(url('customer/artist.php?id=' . (int)$album['ma_nghe_si'])) ?>">
          <img src="<?= e(asset_url($album['anh_nghe_si'])) ?>" alt="<?= e($album['ten_nghe_si']) ?>">
          <span><?= e($album['ten_nghe_si']) ?></span>
        </a>
        <span class="mono-meta">·</span>
        <span class="mono-meta"><?= (int)$album['nam_phat_hanh'] ?></span>
        <span class="mono-meta">·</span>
        <span class="mono-meta"><?= count($albumSongs) ?> bài hát</span>
        <?php if ($totalDur > 0): ?>
          <span class="mono-meta">·</span>
          <span class="mono-meta"><?= format_duration($totalDur) ?></span>
        <?php endif; ?>
        <span class="mono-meta">·</span>
        <span class="mono-meta"><?= number_format($totalPlays, 0, ',', '.') ?> lượt nghe</span>
      </div>
      <div class="entity-hero-actions">
        <?php if (!empty($albumPayloads)): ?>
          <button type="button" class="btn btn-primary"
                  onclick='PRISMPlayer.playQueue(<?= e(json_encode($albumPayloads, JSON_UNESCAPED_UNICODE)) ?>)'>
            <?= prism_icon('play', 14) ?> Phát tất cả
          </button>
          <button type="button" class="btn btn-secondary"
                  onclick='PRISMPlayer.playQueueShuffled(<?= e(json_encode($albumPayloads, JSON_UNESCAPED_UNICODE)) ?>)'>
            <?= prism_icon('shuffle', 14) ?> Trộn bài
          </button>
        <?php endif; ?>
        <a class="btn btn-outline" href="<?= e(url('customer/artist.php?id=' . (int)$album['ma_nghe_si'])) ?>">Xem nghệ sĩ</a>
      </div>
    </div>
  </div>
</section>

<!-- Danh sách Track trong Album -->
<section class="panel">
  <div class="panel-header" style="margin-bottom:14px;">
    <div>
      <h2 class="panel-title">Danh sách bài hát</h2>
      <div class="panel-sub"><?= count($albumSongs) ?> track · Tổng thời lượng <?= format_duration($totalDur) ?></div>
    </div>
  </div>

  <?php if (empty($albumSongs)): ?>
    <?= render_empty_state('Album chưa có bài hát nào', 'Các ca khúc thuộc album này sẽ sớm được cập nhật.') ?>
  <?php else: ?>
    <div class="table-wrap">
      <table class="prism-table">
        <thead>
          <tr>
            <th style="width:48px;">#</th>
            <th>Bài hát</th>
            <th>Thể loại</th>
            <th style="text-align:right;">Lượt nghe</th>
            <th style="text-align:right;">Thời lượng</th>
            <th style="text-align:right;">Thao tác</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($albumSongs as $idx => $s): ?>
            <?= prism_render_track_row($s, $idx + 1, $favIds, $ent, ['show_album' => false]) ?>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- Khám phá thêm Album khác -->
<?php if (!empty($otherAlbums)): ?>
  <div class="section-head" style="margin-top:26px;">
    <h2 class="section-title">Các album khác trên PRISM</h2>
    <a class="section-link" href="<?= e(url('customer/browse.php')) ?>">Xem kho nhạc →</a>
  </div>
  <div class="spotify-shelf-grid">
    <?php foreach ($otherAlbums as $oa): ?>
      <div class="album-card">
        <a class="album-card-link" href="<?= e(url('customer/album.php?id=' . (int)$oa['ma_album'])) ?>">
          <div class="album-card-cover-wrap">
            <img class="album-card-cover" src="<?= e(asset_url($oa['url_anh_bia'])) ?>" alt="<?= e($oa['ten_album']) ?>">
          </div>
          <div class="album-card-title"><?= e($oa['ten_album']) ?></div>
          <div class="album-card-sub"><?= e($oa['ten_nghe_si']) ?> · <?= (int)$oa['nam_phat_hanh'] ?></div>
        </a>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<?php render_customer_footer($ent); ?>
