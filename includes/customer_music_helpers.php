<?php
declare(strict_types=1);

/**
 * Shared helpers for Customer Music views (Spotify-style Ember UI).
 * Guarantees consistent track payloads, artist/album links, action buttons,
 * and active copyright-contract licensing enforcement across all customer views & API.
 */

/**
 * Returns an SQL EXISTS predicate verifying that a provider (`ma_nguoi_dung`)
 * currently holds at least one active, in-term copyright contract in `hop_dong_ban_quyen`.
 * Does NOT modify `bai_hat.trang_thai`, so approved tracks automatically resume when renewed.
 */
function prism_sql_active_copyright_exists(string $providerIdExpr = 'ns.ma_nguoi_dung'): string
{
    return "EXISTS (SELECT 1 FROM hop_dong_ban_quyen hd_bq"
        . " WHERE hd_bq.ma_nha_cung_cap = {$providerIdExpr}"
        . " AND hd_bq.trang_thai = 'hieu_luc'"
        . " AND hd_bq.ngay_bat_dau <= CURDATE()"
        . " AND hd_bq.ngay_ket_thuc >= CURDATE())";
}

/**
 * Combined SQL predicate for songs publicly visible/playable/downloadable to customers.
 */
function prism_sql_song_public(string $songAlias = 'bh', string $artistAlias = 'ns'): string
{
    return "({$songAlias}.trang_thai = 'da_duyet' AND " . prism_sql_active_copyright_exists("{$artistAlias}.ma_nguoi_dung") . ')';
}

/**
 * Verifies in PHP whether a specific song ID is approved AND licensed by an active in-term contract.
 */
function prism_is_song_publicly_licensed(int $songId): bool
{
    if ($songId <= 0) {
        return false;
    }
    $cond = prism_sql_song_public('bh', 'ns');
    $stmt = db()->prepare(
        "SELECT 1
         FROM bai_hat bh
         JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
         WHERE bh.ma_bai_hat = ? AND {$cond}
         LIMIT 1"
    );
    $stmt->execute([$songId]);
    return (bool)$stmt->fetchColumn();
}

function prism_get_user_fav_ids(int $userId): array
{
    $cond = prism_sql_song_public('bh', 'ns');
    $stmt = db()->prepare(
        "SELECT yt.ma_bai_hat
         FROM yeu_thich yt
         JOIN bai_hat bh ON bh.ma_bai_hat = yt.ma_bai_hat
         JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
         WHERE yt.ma_nguoi_dung = ? AND {$cond}"
    );
    $stmt->execute([$userId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function prism_get_user_followed_artist_ids(int $userId): array
{
    $artistLic = prism_sql_active_copyright_exists('ns.ma_nguoi_dung');
    $stmt = db()->prepare(
        "SELECT td.ma_nghe_si
         FROM theo_doi_nghe_si td
         JOIN nghe_si ns ON ns.ma_nghe_si = td.ma_nghe_si AND ns.trang_thai = 'hoat_dong'
         WHERE td.ma_nguoi_dung = ?
           AND {$artistLic}
           AND EXISTS (SELECT 1 FROM bai_hat bh_pub WHERE bh_pub.ma_nghe_si = ns.ma_nghe_si AND bh_pub.trang_thai = 'da_duyet')"
    );
    $stmt->execute([$userId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function prism_build_track_payload(array $s, array $favIds = [], bool $forceFav = false): array
{
    $id = (int)$s['ma_bai_hat'];
    $artistId = isset($s['ma_nghe_si']) ? (int)$s['ma_nghe_si'] : 0;
    $albumId = !empty($s['ma_album']) ? (int)$s['ma_album'] : null;

    return [
        'id' => $id,
        'title' => (string)$s['ten_bai_hat'],
        'artist' => (string)$s['ten_nghe_si'],
        'artist_id' => $artistId,
        'artist_url' => $artistId > 0 ? url('customer/artist.php?id=' . $artistId) : null,
        'album' => (string)($s['ten_album'] ?? 'Đĩa đơn'),
        'album_id' => $albumId,
        'album_url' => $albumId ? url('customer/album.php?id=' . $albumId) : null,
        'genre' => (string)($s['ten_the_loai'] ?? ''),
        'cover' => asset_url($s['url_anh_bia'] ?? ''),
        'audio128' => audio_url($s['url_mp3_128'] ?? ''),
        'audio320' => audio_url($s['url_mp3_320'] ?? ''),
        'duration' => (int)($s['thoi_luong_giay'] ?? 0),
        'plays' => (int)($s['luot_nghe'] ?? 0),
        'favorited' => $forceFav || in_array($id, $favIds, true),
    ];
}

function prism_genre_cover(int $genreId): string
{
    return match ($genreId) {
        1 => 'assets/covers/album_danh_doi.jpg',
        2 => 'assets/covers/sontung_noi_nay_co_anh.jpg',
        3 => 'assets/covers/album_bat_no_len.jpg',
        4 => 'assets/covers/album_after_hours.jpg',
        5 => 'assets/covers/album_ubermensch.jpg',
        default => 'assets/covers/sontung_noi_nay_co_anh.jpg',
    };
}

function prism_genre_accent(int $genreId): string
{
    return match ($genreId) {
        1 => 'linear-gradient(135deg, #272235 0%, #15171E 100%)',
        2 => 'linear-gradient(135deg, #1E2E24 0%, #131817 100%)',
        3 => 'linear-gradient(135deg, #2E2326 0%, #171519 100%)',
        4 => 'linear-gradient(135deg, #1C2736 0%, #121720 100%)',
        5 => 'linear-gradient(135deg, #2C271B 0%, #161614 100%)',
        default => 'linear-gradient(135deg, #22262E 0%, #14161B 100%)',
    };
}

/**
 * Render a reusable Spotify-style track table row with clickable Artist/Album links
 * and full Play / Heart / +Playlist / Lyrics / Offline Download buttons.
 */
function prism_render_track_row(
    array $s,
    int $rowNum,
    array $favIds,
    array $ent,
    array $opts = []
): string {
    $showGenre = $opts['show_genre'] ?? true;
    $showAlbum = $opts['show_album'] ?? true;
    $showPlays = $opts['show_plays'] ?? true;
    $showDuration = $opts['show_duration'] ?? true;
    $showIndex = $opts['show_index'] ?? true;
    $extraActionHtml = (string)($opts['extra_action_html'] ?? '');

    $songId = (int)$s['ma_bai_hat'];
    $artistId = isset($s['ma_nghe_si']) ? (int)$s['ma_nghe_si'] : 0;
    $albumId = !empty($s['ma_album']) ? (int)$s['ma_album'] : 0;
    $isFav = in_array($songId, $favIds, true);
    $payload = prism_build_track_payload($s, $favIds);
    $tj = json_encode($payload, JSON_UNESCAPED_UNICODE);
    $canOff = !empty($ent['tai_ngoai_tuyen']);

    $html = '<tr data-track-id="' . $songId . '" data-track-json="' . e($tj) . '">';
    if ($showIndex) {
        $html .= '<td class="mono-meta track-idx-cell">'
            . '<span class="track-idx-num">' . $rowNum . '</span>'
            . '<span class="eq-indicator" aria-hidden="true"><i></i><i></i><i></i></span>'
            . '</td>';
    }

    $html .= '<td><div class="track-cell">'
        . '<button type="button" class="track-thumb-play" onclick=\'PRISMPlayer.playTrack(' . e($tj) . ')\' title="Phát ' . e($s['ten_bai_hat']) . '" aria-label="Phát ' . e($s['ten_bai_hat']) . '">'
        . '<img class="track-thumb" src="' . e(asset_url($s['url_anh_bia'])) . '" alt="' . e($s['ten_bai_hat']) . '">'
        . '<span class="track-thumb-overlay" aria-hidden="true">▶</span>'
        . '</button>'
        . '<div class="track-text-col">'
        . '<button type="button" class="track-name-btn" onclick=\'PRISMPlayer.playTrack(' . e($tj) . ')\'>' . e($s['ten_bai_hat']) . '</button>';

    if ($artistId > 0) {
        $html .= '<a class="track-artist-link" href="' . e(url('customer/artist.php?id=' . $artistId)) . '">' . e($s['ten_nghe_si']) . '</a>';
    } else {
        $html .= '<div class="track-artist">' . e($s['ten_nghe_si']) . '</div>';
    }
    $html .= '</div></div></td>';

    if ($showGenre) {
        $genreHref = !empty($s['ma_the_loai']) ? url('customer/browse.php?the_loai=' . (int)$s['ma_the_loai']) : '';
        if ($genreHref !== '') {
            $html .= '<td><a class="badge badge-muted badge-link" href="' . e($genreHref) . '">' . e($s['ten_the_loai']) . '</a></td>';
        } else {
            $html .= '<td><span class="badge badge-muted">' . e($s['ten_the_loai'] ?? '') . '</span></td>';
        }
    }

    if ($showAlbum) {
        if ($albumId > 0 && !empty($s['ten_album'])) {
            $html .= '<td><a class="table-sub-link" href="' . e(url('customer/album.php?id=' . $albumId)) . '">' . e($s['ten_album']) . '</a></td>';
        } else {
            $html .= '<td style="color:var(--text-muted);">Đĩa đơn</td>';
        }
    }

    if ($showPlays) {
        $html .= '<td data-plays-for="' . $songId . '" class="mono-meta" style="text-align:right;color:var(--text-primary);">'
            . number_format((int)($s['luot_nghe'] ?? 0), 0, ',', '.')
            . '</td>';
    }

    if ($showDuration) {
        $html .= '<td class="mono-meta" style="text-align:right;">' . format_duration((int)$s['thoi_luong_giay']) . '</td>';
    }

    $dlTitle = $canOff ? 'Tải ngoại tuyến (320kbps)' : 'Nâng cấp gói trả phí để tải nhạc ngoại tuyến';
    $dlLock = !$canOff ? '<span class="dl-lock-badge" aria-hidden="true">' . prism_icon('lock', 8) . '</span>' : '';

    $html .= '<td style="text-align:right;"><div class="track-actions">'
        . '<button type="button" class="mini-btn play-btn" onclick=\'PRISMPlayer.playTrack(' . e($tj) . ')\'>▶ Phát</button>'
        . '<button type="button" class="mini-btn heart-btn track-like-btn ' . ($isFav ? 'fav-active' : '') . '" data-fav-song="' . $songId . '" onclick="PRISMPlayer.toggleFavorite(' . $songId . ', this)" title="Yêu thích" aria-label="Yêu thích">' . prism_icon('heart', 15) . '</button>'
        . '<button type="button" class="mini-btn track-icon-btn" onclick="PRISMPlayer.openAddToPlaylist(' . $songId . ')" title="Thêm vào Playlist" aria-label="Thêm vào Playlist">' . prism_icon('list-plus', 15) . '</button>'
        . '<button type="button" class="mini-btn" onclick="PRISMPlayer.openLyrics(' . $songId . ')" title="Xem lời bài hát">Lời</button>'
        . '<button type="button" class="mini-btn track-icon-btn' . ($canOff ? '' : ' is-locked') . '" onclick="PRISMPlayer.downloadOffline(' . $songId . ', ' . e(json_encode((string)$s['ten_bai_hat'], JSON_UNESCAPED_UNICODE)) . ')" title="' . e($dlTitle) . '" aria-label="Tải ngoại tuyến"><span class="dl-btn-icon">' . prism_icon('download', 15) . $dlLock . '</span></button>'
        . $extraActionHtml
        . '</div></td></tr>';

    return $html;
}
