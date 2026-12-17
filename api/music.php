<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/customer_music_helpers.php';

header('Content-Type: application/json; charset=utf-8');

$user = current_user();
if (!$user) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Chưa đăng nhập.']);
    exit;
}

$userId = (int)$user['ma_nguoi_dung'];
$action = $_POST['action'] ?? $_GET['action'] ?? '';
$songPub = prism_sql_song_public('bh', 'ns');
$artistLic = prism_sql_active_copyright_exists('ns.ma_nguoi_dung');

try {
    switch ($action) {
        case 'log_listen': {
            $songId = (int)($_POST['ma_bai_hat'] ?? 0);
            $seconds = max(1, (int)($_POST['thoi_gian_nghe_giay'] ?? 30));
            if ($songId <= 0) {
                echo json_encode(['ok' => false, 'error' => 'Thiếu mã bài hát.']);
                exit;
            }
            if (!prism_is_song_publicly_licensed($songId)) {
                echo json_encode(['ok' => false, 'error' => 'Bài hát hiện không khả dụng hoặc đã hết hạn bản quyền.']);
                exit;
            }

            $pdo = db();
            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO lich_su_nghe (ma_nguoi_dung, ma_bai_hat, thoi_gian_nghe_giay) VALUES (?, ?, ?)')
                ->execute([$userId, $songId, $seconds]);
            $pdo->prepare('UPDATE bai_hat SET luot_nghe = luot_nghe + 1 WHERE ma_bai_hat = ?')
                ->execute([$songId]);
            $pdo->commit();

            $newCountStmt = $pdo->prepare('SELECT luot_nghe FROM bai_hat WHERE ma_bai_hat = ?');
            $newCountStmt->execute([$songId]);
            echo json_encode(['ok' => true, 'luot_nghe' => (int)$newCountStmt->fetchColumn()]);
            break;
        }

        case 'check_skip': {
            // Skip limit removed site-wide; Free tier uses mandatory audio ads after every 3 tracks instead.
            echo json_encode(['ok' => true, 'allowed' => true, 'unlimited' => true, 'used' => 0, 'limit' => null]);
            break;
        }

        case 'toggle_favorite': {
            $songId = (int)($_POST['ma_bai_hat'] ?? 0);
            if ($songId <= 0) {
                echo json_encode(['ok' => false, 'error' => 'Thiếu mã bài hát.']);
                exit;
            }
            $stmt = db()->prepare('SELECT 1 FROM yeu_thich WHERE ma_nguoi_dung = ? AND ma_bai_hat = ?');
            $stmt->execute([$userId, $songId]);
            if ($stmt->fetch()) {
                db()->prepare('DELETE FROM yeu_thich WHERE ma_nguoi_dung = ? AND ma_bai_hat = ?')
                    ->execute([$userId, $songId]);
                echo json_encode(['ok' => true, 'favorited' => false]);
            } else {
                if (!prism_is_song_publicly_licensed($songId)) {
                    echo json_encode(['ok' => false, 'error' => 'Bài hát hiện không khả dụng hoặc đã hết hạn bản quyền.']);
                    exit;
                }
                db()->prepare('INSERT INTO yeu_thich (ma_nguoi_dung, ma_bai_hat) VALUES (?, ?)')
                    ->execute([$userId, $songId]);
                echo json_encode(['ok' => true, 'favorited' => true]);
            }
            break;
        }

        case 'get_playlists': {
            $stmt = db()->prepare(
                "SELECT dsp.ma_dsp, dsp.ten_dsp, dsp.la_cong_khai,
                        (SELECT COUNT(*)
                         FROM bai_trong_playlist btp
                         JOIN bai_hat bh ON bh.ma_bai_hat = btp.ma_bai_hat
                         JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
                         WHERE btp.ma_dsp = dsp.ma_dsp AND {$songPub}) AS so_bai
                 FROM danh_sach_phat dsp
                 WHERE dsp.ma_nguoi_dung = ?
                 ORDER BY dsp.ma_dsp DESC"
            );
            $stmt->execute([$userId]);
            echo json_encode(['ok' => true, 'playlists' => $stmt->fetchAll()]);
            break;
        }

        case 'add_to_playlist': {
            $dspId = (int)($_POST['ma_dsp'] ?? 0);
            $songId = (int)($_POST['ma_bai_hat'] ?? 0);
            $own = db()->prepare('SELECT ma_dsp, ten_dsp FROM danh_sach_phat WHERE ma_dsp = ? AND ma_nguoi_dung = ?');
            $own->execute([$dspId, $userId]);
            $plRow = $own->fetch();
            if (!$plRow) {
                echo json_encode(['ok' => false, 'error' => 'Playlist không tồn tại.']);
                exit;
            }
            if ($songId <= 0 || !prism_is_song_publicly_licensed($songId)) {
                echo json_encode(['ok' => false, 'error' => 'Bài hát hiện không khả dụng hoặc đã hết hạn bản quyền.']);
                exit;
            }
            $maxOrder = db()->prepare('SELECT COALESCE(MAX(thu_tu), 0) + 1 FROM bai_trong_playlist WHERE ma_dsp = ?');
            $maxOrder->execute([$dspId]);
            $nextOrder = (int)$maxOrder->fetchColumn();

            $ins = db()->prepare('INSERT IGNORE INTO bai_trong_playlist (ma_dsp, ma_bai_hat, thu_tu) VALUES (?, ?, ?)');
            $ins->execute([$dspId, $songId, $nextOrder]);
            $inserted = $ins->rowCount() > 0;

            $statStmt = db()->prepare(
                "SELECT COUNT(*) AS cnt, COALESCE(SUM(bh.thoi_luong_giay), 0) AS total_dur
                 FROM bai_trong_playlist btp
                 JOIN bai_hat bh ON bh.ma_bai_hat = btp.ma_bai_hat
                 JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
                 WHERE btp.ma_dsp = ? AND {$songPub}"
            );
            $statStmt->execute([$dspId]);
            $stat = $statStmt->fetch() ?: ['cnt' => 0, 'total_dur' => 0];

            $songStmt = db()->prepare(
                "SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album,
                        EXISTS(SELECT 1 FROM yeu_thich yt WHERE yt.ma_nguoi_dung = ? AND yt.ma_bai_hat = bh.ma_bai_hat) AS is_fav
                 FROM bai_hat bh
                 JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
                 JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
                 LEFT JOIN album al ON al.ma_album = bh.ma_album
                 WHERE bh.ma_bai_hat = ? AND {$songPub} LIMIT 1"
            );
            $songStmt->execute([$userId, $songId]);
            $s = $songStmt->fetch();
            $trackOut = null;
            if ($s) {
                $trackOut = [
                    'id' => (int)$s['ma_bai_hat'],
                    'title' => $s['ten_bai_hat'],
                    'artist' => $s['ten_nghe_si'],
                    'artist_id' => (int)$s['ma_nghe_si'],
                    'artist_url' => url('customer/artist.php?id=' . (int)$s['ma_nghe_si']),
                    'album' => $s['ten_album'] ?: 'Đĩa đơn',
                    'album_id' => $s['ma_album'] ? (int)$s['ma_album'] : null,
                    'album_url' => $s['ma_album'] ? url('customer/album.php?id=' . (int)$s['ma_album']) : null,
                    'genre' => $s['ten_the_loai'],
                    'cover' => asset_url($s['url_anh_bia']),
                    'audio128' => audio_url($s['url_mp3_128']),
                    'audio320' => audio_url($s['url_mp3_320']),
                    'duration' => (int)$s['thoi_luong_giay'],
                    'duration_fmt' => format_duration((int)$s['thoi_luong_giay']),
                    'plays' => (int)$s['luot_nghe'],
                    'plays_fmt' => number_format((int)$s['luot_nghe'], 0, ',', '.'),
                    'favorited' => (int)$s['is_fav'] === 1,
                ];
            }

            echo json_encode([
                'ok' => true,
                'inserted' => $inserted,
                'message' => $inserted ? 'Đã thêm bài hát vào playlist.' : 'Bài hát đã có trong playlist này.',
                'playlist_name' => $plRow['ten_dsp'],
                'song_count' => (int)$stat['cnt'],
                'total_duration' => (int)$stat['total_dur'],
                'total_duration_fmt' => format_duration((int)$stat['total_dur']),
                'track' => $trackOut,
            ]);
            break;
        }

        case 'remove_from_playlist': {
            $dspId = (int)($_POST['ma_dsp'] ?? 0);
            $songId = (int)($_POST['ma_bai_hat'] ?? 0);
            $own = db()->prepare('SELECT ma_dsp FROM danh_sach_phat WHERE ma_dsp = ? AND ma_nguoi_dung = ?');
            $own->execute([$dspId, $userId]);
            if (!$own->fetch()) {
                echo json_encode(['ok' => false, 'error' => 'Playlist không tồn tại.']);
                exit;
            }
            db()->prepare('DELETE FROM bai_trong_playlist WHERE ma_dsp = ? AND ma_bai_hat = ?')
                ->execute([$dspId, $songId]);
            $statStmt = db()->prepare(
                "SELECT COUNT(*) AS cnt, COALESCE(SUM(bh.thoi_luong_giay), 0) AS total_dur
                 FROM bai_trong_playlist btp
                 JOIN bai_hat bh ON bh.ma_bai_hat = btp.ma_bai_hat
                 JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
                 WHERE btp.ma_dsp = ? AND {$songPub}"
            );
            $statStmt->execute([$dspId]);
            $stat = $statStmt->fetch() ?: ['cnt' => 0, 'total_dur' => 0];
            echo json_encode([
                'ok' => true,
                'song_count' => (int)$stat['cnt'],
                'total_duration' => (int)$stat['total_dur'],
                'total_duration_fmt' => format_duration((int)$stat['total_dur']),
            ]);
            break;
        }

        case 'search_tracks_for_playlist': {
            $dspId = (int)($_GET['ma_dsp'] ?? $_POST['ma_dsp'] ?? 0);
            $q = trim((string)($_GET['q'] ?? $_POST['q'] ?? ''));
            $offset = max(0, (int)($_GET['offset'] ?? $_POST['offset'] ?? 0));

            $own = db()->prepare('SELECT ma_dsp FROM danh_sach_phat WHERE ma_dsp = ? AND ma_nguoi_dung = ?');
            $own->execute([$dspId, $userId]);
            if (!$own->fetch()) {
                echo json_encode(['ok' => false, 'error' => 'Playlist không tồn tại.']);
                exit;
            }

            if ($q !== '') {
                $like = '%' . $q . '%';
                $stmt = db()->prepare(
                    "SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album,
                            EXISTS(SELECT 1 FROM yeu_thich yt WHERE yt.ma_nguoi_dung = ? AND yt.ma_bai_hat = bh.ma_bai_hat) AS is_fav
                     FROM bai_hat bh
                     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
                     JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
                     LEFT JOIN album al ON al.ma_album = bh.ma_album
                     WHERE {$songPub}
                       AND bh.ma_bai_hat NOT IN (SELECT ma_bai_hat FROM bai_trong_playlist WHERE ma_dsp = ?)
                       AND (bh.ten_bai_hat LIKE ? OR ns.ten_nghe_si LIKE ? OR tl.ten_the_loai LIKE ? OR COALESCE(al.ten_album, '') LIKE ?)
                     ORDER BY bh.luot_nghe DESC, bh.ma_bai_hat ASC
                     LIMIT 10"
                );
                $stmt->execute([$userId, $dspId, $like, $like, $like, $like]);
                $rows = $stmt->fetchAll();
                $mode = 'search';
                $totalEligible = count($rows);
            } else {
                $cntStmt = db()->prepare(
                    "SELECT COUNT(*)
                     FROM bai_hat bh
                     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
                     WHERE {$songPub}
                       AND bh.ma_bai_hat NOT IN (SELECT ma_bai_hat FROM bai_trong_playlist WHERE ma_dsp = ?)"
                );
                $cntStmt->execute([$dspId]);
                $totalEligible = (int)$cntStmt->fetchColumn();
                $safeOffset = $totalEligible > 0 ? ($offset % $totalEligible) : 0;

                $stmt = db()->prepare(
                    "SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album,
                            EXISTS(SELECT 1 FROM yeu_thich yt WHERE yt.ma_nguoi_dung = ? AND yt.ma_bai_hat = bh.ma_bai_hat) AS is_fav,
                            (SELECT COUNT(*) FROM lich_su_nghe lsn WHERE lsn.ma_nguoi_dung = ? AND lsn.ma_bai_hat = bh.ma_bai_hat) AS user_plays
                     FROM bai_hat bh
                     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
                     JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
                     LEFT JOIN album al ON al.ma_album = bh.ma_album
                     WHERE {$songPub}
                       AND bh.ma_bai_hat NOT IN (SELECT ma_bai_hat FROM bai_trong_playlist WHERE ma_dsp = ?)
                     ORDER BY user_plays DESC, is_fav DESC, bh.luot_nghe DESC, bh.ma_bai_hat ASC
                     LIMIT 6 OFFSET {$safeOffset}"
                );
                $stmt->execute([$userId, $userId, $dspId]);
                $rows = $stmt->fetchAll();
                if (count($rows) < 6 && $safeOffset > 0 && $totalEligible > count($rows)) {
                    $need = 6 - count($rows);
                    $stmt2 = db()->prepare(
                        "SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album,
                                EXISTS(SELECT 1 FROM yeu_thich yt WHERE yt.ma_nguoi_dung = ? AND yt.ma_bai_hat = bh.ma_bai_hat) AS is_fav,
                                (SELECT COUNT(*) FROM lich_su_nghe lsn WHERE lsn.ma_nguoi_dung = ? AND lsn.ma_bai_hat = bh.ma_bai_hat) AS user_plays
                         FROM bai_hat bh
                         JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
                         JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
                         LEFT JOIN album al ON al.ma_album = bh.ma_album
                         WHERE {$songPub}
                           AND bh.ma_bai_hat NOT IN (SELECT ma_bai_hat FROM bai_trong_playlist WHERE ma_dsp = ?)
                         ORDER BY user_plays DESC, is_fav DESC, bh.luot_nghe DESC, bh.ma_bai_hat ASC
                         LIMIT {$need} OFFSET 0"
                    );
                    $stmt2->execute([$userId, $userId, $dspId]);
                    $seen = array_column($rows, 'ma_bai_hat');
                    foreach ($stmt2->fetchAll() as $extra) {
                        if (!in_array($extra['ma_bai_hat'], $seen, true)) {
                            $rows[] = $extra;
                        }
                    }
                }
                $mode = 'recommend';
            }

            $tracks = array_map(static function (array $s): array {
                return [
                    'id' => (int)$s['ma_bai_hat'],
                    'title' => $s['ten_bai_hat'],
                    'artist' => $s['ten_nghe_si'],
                    'artist_id' => (int)$s['ma_nghe_si'],
                    'artist_url' => url('customer/artist.php?id=' . (int)$s['ma_nghe_si']),
                    'album' => $s['ten_album'] ?: 'Đĩa đơn',
                    'album_id' => $s['ma_album'] ? (int)$s['ma_album'] : null,
                    'genre' => $s['ten_the_loai'],
                    'cover' => asset_url($s['url_anh_bia']),
                    'audio128' => audio_url($s['url_mp3_128']),
                    'audio320' => audio_url($s['url_mp3_320']),
                    'duration' => (int)$s['thoi_luong_giay'],
                    'duration_fmt' => format_duration((int)$s['thoi_luong_giay']),
                    'plays' => (int)$s['luot_nghe'],
                    'plays_fmt' => number_format((int)$s['luot_nghe'], 0, ',', '.'),
                    'favorited' => (int)$s['is_fav'] === 1,
                ];
            }, $rows);

            echo json_encode([
                'ok' => true,
                'mode' => $mode,
                'total_eligible' => $totalEligible,
                'next_offset' => $totalEligible > 0 ? (($offset + 6) % $totalEligible) : 0,
                'tracks' => $tracks,
            ]);
            break;
        }

        case 'toggle_follow_artist': {
            $artistId = (int)($_POST['ma_nghe_si'] ?? 0);
            if ($artistId <= 0) {
                echo json_encode(['ok' => false, 'error' => 'Thiếu mã nghệ sĩ.']);
                exit;
            }
            $chk = db()->prepare('SELECT 1 FROM theo_doi_nghe_si WHERE ma_nguoi_dung = ? AND ma_nghe_si = ?');
            $chk->execute([$userId, $artistId]);
            $alreadyFollowing = (bool)$chk->fetch();

            $arStmt = db()->prepare(
                "SELECT ns.ma_nghe_si, ns.ten_nghe_si
                 FROM nghe_si ns
                 WHERE ns.ma_nghe_si = ?
                   AND ns.trang_thai = 'hoat_dong'
                   AND {$artistLic}
                   AND EXISTS (SELECT 1 FROM bai_hat bh_pub WHERE bh_pub.ma_nghe_si = ns.ma_nghe_si AND bh_pub.trang_thai = 'da_duyet')
                 LIMIT 1"
            );
            $arStmt->execute([$artistId]);
            $artist = $arStmt->fetch();

            if ($alreadyFollowing) {
                db()->prepare('DELETE FROM theo_doi_nghe_si WHERE ma_nguoi_dung = ? AND ma_nghe_si = ?')
                    ->execute([$userId, $artistId]);
                $following = false;
                $artistName = $artist ? (string)$artist['ten_nghe_si'] : '';
            } else {
                if (!$artist) {
                    echo json_encode(['ok' => false, 'error' => 'Nghệ sĩ hiện không khả dụng hoặc tạm ngừng bản quyền.']);
                    exit;
                }
                db()->prepare('INSERT IGNORE INTO theo_doi_nghe_si (ma_nguoi_dung, ma_nghe_si) VALUES (?, ?)')
                    ->execute([$userId, $artistId]);
                $following = true;
                $artistName = (string)$artist['ten_nghe_si'];
            }

            $cntStmt = db()->prepare('SELECT COUNT(*) FROM theo_doi_nghe_si WHERE ma_nghe_si = ?');
            $cntStmt->execute([$artistId]);
            $followerCount = (int)$cntStmt->fetchColumn();

            $userFollowCount = count(prism_get_user_followed_artist_ids($userId));

            echo json_encode([
                'ok' => true,
                'artist_id' => $artistId,
                'artist_name' => $artistName,
                'following' => $following,
                'follower_count' => $followerCount,
                'user_follow_count' => $userFollowCount,
            ]);
            break;
        }

        case 'create_playlist_quick': {
            $name = trim((string)($_POST['ten_dsp'] ?? ''));
            $songId = (int)($_POST['ma_bai_hat'] ?? 0);
            if ($name === '') {
                echo json_encode(['ok' => false, 'error' => 'Vui lòng nhập tên playlist.']);
                exit;
            }
            $stmt = db()->prepare('INSERT INTO danh_sach_phat (ma_nguoi_dung, ten_dsp, la_cong_khai) VALUES (?, ?, 0)');
            $stmt->execute([$userId, $name]);
            $newId = (int)db()->lastInsertId();
            if ($songId > 0 && prism_is_song_publicly_licensed($songId)) {
                db()->prepare('INSERT IGNORE INTO bai_trong_playlist (ma_dsp, ma_bai_hat, thu_tu) VALUES (?, ?, 1)')
                    ->execute([$newId, $songId]);
            }
            echo json_encode(['ok' => true, 'ma_dsp' => $newId, 'ten_dsp' => $name]);
            break;
        }

        case 'get_lyrics': {
            $songId = (int)($_GET['ma_bai_hat'] ?? $_POST['ma_bai_hat'] ?? 0);
            $stmt = db()->prepare(
                "SELECT bh.ma_bai_hat, bh.ma_nghe_si, bh.ma_album, bh.ten_bai_hat, bh.loi_bai_hat, bh.url_anh_bia, bh.thoi_luong_giay, bh.luot_nghe,
                        ns.ten_nghe_si, tl.ten_the_loai, al.ten_album,
                        EXISTS(SELECT 1 FROM yeu_thich yt WHERE yt.ma_nguoi_dung = ? AND yt.ma_bai_hat = bh.ma_bai_hat) AS is_fav
                 FROM bai_hat bh
                 JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
                 JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
                 LEFT JOIN album al ON al.ma_album = bh.ma_album
                 WHERE bh.ma_bai_hat = ? AND {$songPub}"
            );
            $stmt->execute([$userId, $songId]);
            $row = $stmt->fetch();
            if (!$row) {
                echo json_encode(['ok' => false, 'error' => 'Bài hát không tồn tại hoặc tạm ngừng bản quyền.']);
                exit;
            }
            $rawLyrics = trim((string)($row['loi_bai_hat'] ?? ''));
            echo json_encode([
                'ok' => true,
                'id' => (int)$row['ma_bai_hat'],
                'title' => $row['ten_bai_hat'],
                'artist' => $row['ten_nghe_si'],
                'artist_id' => (int)$row['ma_nghe_si'],
                'artist_url' => url('customer/artist.php?id=' . (int)$row['ma_nghe_si']),
                'album' => $row['ten_album'] ?: 'Đĩa đơn',
                'album_id' => $row['ma_album'] ? (int)$row['ma_album'] : null,
                'genre' => $row['ten_the_loai'],
                'cover' => asset_url($row['url_anh_bia']),
                'duration' => (int)$row['thoi_luong_giay'],
                'plays' => (int)$row['luot_nghe'],
                'favorited' => (int)$row['is_fav'] === 1,
                'has_lyrics' => $rawLyrics !== '',
                'lyrics' => $rawLyrics,
            ]);
            break;
        }

        case 'download': {
            $ent = get_effective_entitlement($userId);
            $notExpired = empty($ent['ngay_ket_thuc']) || (string)$ent['ngay_ket_thuc'] >= date('Y-m-d');
            if (!$ent['tai_ngoai_tuyen'] || !$notExpired) {
                http_response_code(403);
                echo json_encode([
                    'ok' => false,
                    'requires_upgrade' => true,
                    'error' => 'Tính năng Tải nhạc ngoại tuyến chỉ dành cho gói Cao Cấp, Gia đình và Sinh viên.',
                ]);
                exit;
            }
            $songId = (int)($_GET['ma_bai_hat'] ?? $_POST['ma_bai_hat'] ?? 0);
            $stmt = db()->prepare(
                "SELECT bh.ten_bai_hat, bh.url_mp3_320, bh.url_mp3_128, ns.ten_nghe_si
                 FROM bai_hat bh
                 JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
                 WHERE bh.ma_bai_hat = ? AND {$songPub}
                 LIMIT 1"
            );
            $stmt->execute([$songId]);
            $song = $stmt->fetch();
            if (!$song) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Bài hát không tồn tại hoặc tạm ngừng bản quyền.']);
                exit;
            }
            $relPath = trim((string)($song['url_mp3_320'] ?: $song['url_mp3_128']));
            if (str_ends_with(strtolower($relPath), '.wav')) {
                $mp3Alt = substr($relPath, 0, -4) . '.mp3';
                if (is_file(PRISM_ROOT . '/' . ltrim($mp3Alt, '/'))) {
                    $relPath = $mp3Alt;
                }
            }
            $absPath = PRISM_ROOT . '/' . ltrim($relPath, '/');
            if (!is_file($absPath)) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Tệp âm thanh không tồn tại trên máy chủ.']);
                exit;
            }
            $ext = strtolower(pathinfo($absPath, PATHINFO_EXTENSION)) ?: 'wav';
            $safeName = preg_replace('/[^\p{L}\p{N}\s\-_]/u', '', $song['ten_bai_hat'] . ' - ' . $song['ten_nghe_si']);
            $safeName = trim((string)$safeName) ?: ('PRISM_Track_' . $songId);
            $mime = $ext === 'mp3' ? 'audio/mpeg' : ($ext === 'ogg' ? 'audio/ogg' : 'audio/wav');
            header('Content-Type: ' . $mime);
            header('Content-Length: ' . (string)filesize($absPath));
            header('Content-Disposition: attachment; filename="' . rawurlencode($safeName) . '.' . $ext . '"; filename*=UTF-8\'\'' . rawurlencode($safeName . '.' . $ext));
            readfile($absPath);
            exit;
        }

        default:
            echo json_encode(['ok' => false, 'error' => 'Hành động không hợp lệ.']);
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
