<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_provider.php';

$provider = require_role('nha_cung_cap');
$providerId = (int)$provider['ma_nguoi_dung'];
$tab = $_GET['tab'] ?? 'songs';
if (!in_array($tab, ['songs', 'albums', 'artists'], true)) {
    $tab = 'songs';
}

/**
 * Safely deletes a provider-uploaded file under uploads/ ONLY if no other DB record still references it.
 */
function provider_safe_unlink_upload(?string $relPath): void
{
    $rel = ltrim(trim((string)$relPath), '/');
    if ($rel === '' || !str_starts_with($rel, 'uploads/')) {
        return;
    }
    $refSong = db()->prepare('SELECT COUNT(*) FROM bai_hat WHERE url_mp3_128 = ? OR url_mp3_320 = ? OR url_anh_bia = ?');
    $refSong->execute([$rel, $rel, $rel]);
    if ((int)$refSong->fetchColumn() > 0) {
        return;
    }
    $refAl = db()->prepare('SELECT COUNT(*) FROM album WHERE url_anh_bia = ?');
    $refAl->execute([$rel]);
    if ((int)$refAl->fetchColumn() > 0) {
        return;
    }
    $refAr = db()->prepare('SELECT COUNT(*) FROM nghe_si WHERE url_anh = ?');
    $refAr->execute([$rel]);
    if ((int)$refAr->fetchColumn() > 0) {
        return;
    }
    $abs = PRISM_ROOT . '/' . $rel;
    if (is_file($abs)) {
        @unlink($abs);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'upload_song' || $action === 'save_song') {
        $id = (int)($_POST['ma_bai_hat'] ?? 0);
        $ten = trim((string)($_POST['ten_bai_hat'] ?? ''));
        $ngheSi = (int)($_POST['ma_nghe_si'] ?? 0);
        $album = (int)($_POST['ma_album'] ?? 0) ?: null;
        $theLoai = (int)($_POST['ma_the_loai'] ?? 0);
        $dur = max(1, (int)($_POST['thoi_luong_giay'] ?? 0));
        $lyrics = trim((string)($_POST['loi_bai_hat'] ?? ''));

        // Ownership check on artist
        $ownArtist = db()->prepare('SELECT ma_nghe_si FROM nghe_si WHERE ma_nghe_si = ? AND ma_nguoi_dung = ? LIMIT 1');
        $ownArtist->execute([$ngheSi, $providerId]);
        if (!$ownArtist->fetch()) {
            flash_set('error', 'Vui lòng chọn Nghệ sĩ hợp lệ thuộc quyền quản lý của bạn.');
            redirect('provider/works.php?tab=songs');
        }

        // Validate album belongs to selected artist if specified
        if ($album !== null) {
            $ownAlbum = db()->prepare(
                'SELECT al.ma_album FROM album al JOIN nghe_si ns ON ns.ma_nghe_si = al.ma_nghe_si
                 WHERE al.ma_album = ? AND al.ma_nghe_si = ? AND ns.ma_nguoi_dung = ? LIMIT 1'
            );
            $ownAlbum->execute([$album, $ngheSi, $providerId]);
            if (!$ownAlbum->fetch()) {
                $album = null;
            }
        }

        // Check existing song ownership when editing
        $existing = null;
        if ($id > 0) {
            $exStmt = db()->prepare(
                'SELECT bh.* FROM bai_hat bh
                 JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
                 WHERE bh.ma_bai_hat = ? AND ns.ma_nguoi_dung = ? LIMIT 1'
            );
            $exStmt->execute([$id, $providerId]);
            $existing = $exStmt->fetch() ?: null;
            if (!$existing) {
                flash_set('error', 'Không tìm thấy bài hát thuộc quyền sở hữu của bạn.');
                redirect('provider/works.php?tab=songs');
            }
        }

        // Real audio file required for new uploads; optional when editing existing song
        $hasNewAudio = !empty($_FILES['audio_file']['name']);
        if (!$existing && !$hasNewAudio) {
            flash_set('error', 'Vui lòng tải lên tệp âm thanh thật (.mp3, .wav, .ogg, .m4a, tối đa 20 MB) cho bài hát mới.');
            redirect('provider/works.php?tab=songs');
        }

        $audioPath = $existing ? (string)$existing['url_mp3_320'] : '';
        if ($hasNewAudio) {
            $upA = handle_file_upload($_FILES['audio_file'], 'songs', ['mp3', 'wav', 'ogg', 'm4a'], 20971520);
            if (!$upA['ok']) {
                flash_set('error', $upA['error']);
                redirect('provider/works.php?tab=songs');
            }
            $audioPath = $upA['path'];
        }

        if ($dur <= 1 && $existing) {
            $dur = max(15, (int)$existing['thoi_luong_giay']);
        } elseif ($dur <= 1) {
            $dur = 180;
        }

        $coverPath = $existing ? (string)$existing['url_anh_bia'] : 'assets/images/covers/cover_01.svg';
        if (!empty($_FILES['cover_file']['name'])) {
            $upC = handle_file_upload($_FILES['cover_file'], 'covers', ['jpg', 'jpeg', 'png', 'webp', 'svg'], 15728640);
            if (!$upC['ok']) {
                flash_set('error', $upC['error']);
                redirect('provider/works.php?tab=songs');
            }
            $coverPath = $upC['path'];
        }

        if ($ten === '' || $theLoai <= 0) {
            flash_set('error', 'Vui lòng nhập đầy đủ Tên bài hát và Thể loại.');
        } elseif ($id > 0 && $existing) {
            $nextStatus = $existing['trang_thai'] === 'tu_choi' ? 'cho_duyet' : $existing['trang_thai'];
            $nextReason = $existing['trang_thai'] === 'tu_choi' ? null : $existing['ly_do_tu_choi'];
            db()->prepare(
                'UPDATE bai_hat
                 SET ma_nghe_si=?, ma_album=?, ma_the_loai=?, ten_bai_hat=?, thoi_luong_giay=?,
                     url_mp3_128=?, url_mp3_320=?, url_anh_bia=?, loi_bai_hat=?, trang_thai=?, ly_do_tu_choi=?
                 WHERE ma_bai_hat=?'
            )->execute([$ngheSi, $album, $theLoai, $ten, $dur, $audioPath, $audioPath, $coverPath, $lyrics, $nextStatus, $nextReason, $id]);

            if ($existing['trang_thai'] === 'tu_choi') {
                notify_all_admins(
                    'Bài hát gửi duyệt lại: ' . $ten,
                    $provider['ho_ten'] . ' vừa chỉnh sửa và gửi duyệt lại bài hát "' . $ten . '".',
                    'noi_dung'
                );
                flash_set('success', 'Đã cập nhật "' . $ten . '" và gửi lại để Quản trị viên kiểm duyệt.');
            } else {
                flash_set('success', 'Đã cập nhật thông tin bài hát "' . $ten . '".');
            }
        } else {
            db()->prepare(
                "INSERT INTO bai_hat (ma_nghe_si, ma_album, ma_the_loai, ten_bai_hat, thoi_luong_giay, url_mp3_128, url_mp3_320, url_anh_bia, loi_bai_hat, trang_thai)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'cho_duyet')"
            )->execute([$ngheSi, $album, $theLoai, $ten, $dur, $audioPath, $audioPath, $coverPath, $lyrics]);

            notify_all_admins(
                'Bài hát mới chờ duyệt: ' . $ten,
                $provider['ho_ten'] . ' vừa gửi bài hát "' . $ten . '" cần kiểm duyệt.',
                'noi_dung'
            );

            flash_set('success', 'Đã đăng tải bài hát "' . $ten . '"! Trạng thái hiện tại: Chờ duyệt.');
        }
        redirect('provider/works.php?tab=songs');
    } elseif ($action === 'delete_song') {
        $id = (int)($_POST['ma_bai_hat'] ?? 0);
        $chk = db()->prepare(
            'SELECT bh.ma_bai_hat, bh.ten_bai_hat, bh.trang_thai, bh.luot_nghe, bh.url_mp3_128, bh.url_mp3_320, bh.url_anh_bia,
                    (SELECT COUNT(*) FROM lich_su_nghe lsn WHERE lsn.ma_bai_hat = bh.ma_bai_hat) AS ls_cnt
             FROM bai_hat bh
             JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
             WHERE bh.ma_bai_hat = ? AND ns.ma_nguoi_dung = ?
             LIMIT 1'
        );
        $chk->execute([$id, $providerId]);
        $row = $chk->fetch();
        if (!$row) {
            flash_set('error', 'Không tìm thấy bài hát thuộc quyền sở hữu của bạn.');
        } elseif ((int)$row['luot_nghe'] > 0 || (int)$row['ls_cnt'] > 0 || !in_array($row['trang_thai'], ['cho_duyet', 'tu_choi'], true)) {
            flash_set('error', 'Tác phẩm đã phát hành hoặc có lượt nghe không thể xóa vĩnh viễn để bảo toàn lịch sử đối soát bản quyền. Vui lòng dùng tính năng Ẩn bài.');
        } else {
            db()->prepare('DELETE FROM bai_hat WHERE ma_bai_hat = ?')->execute([$id]);
            provider_safe_unlink_upload($row['url_mp3_128'] ?? null);
            provider_safe_unlink_upload($row['url_mp3_320'] ?? null);
            provider_safe_unlink_upload($row['url_anh_bia'] ?? null);
            flash_set('info', 'Đã xóa vĩnh viễn bài hát "' . $row['ten_bai_hat'] . '".');
        }
        redirect('provider/works.php?tab=songs');
    } elseif ($action === 'soft_hide_song') {
        $id = (int)($_POST['ma_bai_hat'] ?? 0);
        $chk = db()->prepare(
            'SELECT bh.trang_thai, bh.nguoi_duyet, bh.ten_bai_hat
             FROM bai_hat bh
             JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
             WHERE bh.ma_bai_hat = ? AND ns.ma_nguoi_dung = ? LIMIT 1'
        );
        $chk->execute([$id, $providerId]);
        $row = $chk->fetch();
        if ($row) {
            if ($row['trang_thai'] === 'an') {
                $restore = !empty($row['nguoi_duyet']) ? 'da_duyet' : 'cho_duyet';
                db()->prepare('UPDATE bai_hat SET trang_thai = ? WHERE ma_bai_hat = ?')->execute([$restore, $id]);
                flash_set('success', 'Đã hiện lại bài hát "' . $row['ten_bai_hat'] . '".');
            } else {
                db()->prepare("UPDATE bai_hat SET trang_thai = 'an' WHERE ma_bai_hat = ?")->execute([$id]);
                flash_set('info', 'Đã ẩn bài hát "' . $row['ten_bai_hat'] . '" khỏi danh sách phát nhạc.');
            }
        }
        redirect('provider/works.php?tab=songs');
    } elseif ($action === 'delete_album') {
        $id = (int)($_POST['ma_album'] ?? 0);
        $chk = db()->prepare(
            'SELECT al.ma_album, al.ten_album, al.url_anh_bia,
                    (SELECT COUNT(*) FROM bai_hat bh WHERE bh.ma_album = al.ma_album) AS so_bai
             FROM album al
             JOIN nghe_si ns ON ns.ma_nghe_si = al.ma_nghe_si
             WHERE al.ma_album = ? AND ns.ma_nguoi_dung = ? LIMIT 1'
        );
        $chk->execute([$id, $providerId]);
        $row = $chk->fetch();
        if (!$row) {
            flash_set('error', 'Không tìm thấy album thuộc quyền sở hữu của bạn.');
        } elseif ((int)$row['so_bai'] > 0) {
            flash_set('error', 'Album đang chứa bài hát không thể xóa vĩnh viễn. Vui lòng dùng tính năng Ẩn album.');
        } else {
            db()->prepare('DELETE FROM album WHERE ma_album = ?')->execute([$id]);
            provider_safe_unlink_upload($row['url_anh_bia'] ?? null);
            flash_set('info', 'Đã xóa vĩnh viễn album "' . $row['ten_album'] . '".');
        }
        redirect('provider/works.php?tab=albums');
    } elseif ($action === 'toggle_album_visibility') {
        $id = (int)($_POST['ma_album'] ?? 0);
        $chk = db()->prepare(
            'SELECT al.trang_thai, al.ten_album
             FROM album al
             JOIN nghe_si ns ON ns.ma_nghe_si = al.ma_nghe_si
             WHERE al.ma_album = ? AND ns.ma_nguoi_dung = ? LIMIT 1'
        );
        $chk->execute([$id, $providerId]);
        $row = $chk->fetch();
        if ($row) {
            $next = $row['trang_thai'] === 'an' ? 'da_duyet' : 'an';
            db()->prepare('UPDATE album SET trang_thai = ? WHERE ma_album = ?')->execute([$next, $id]);
            flash_set(
                $next === 'an' ? 'info' : 'success',
                $next === 'an'
                    ? 'Đã ẩn album "' . $row['ten_album'] . '".'
                    : 'Đã hiện lại album "' . $row['ten_album'] . '".'
            );
        }
        redirect('provider/works.php?tab=albums');
    } elseif ($action === 'delete_artist') {
        $id = (int)($_POST['ma_nghe_si'] ?? 0);
        $chk = db()->prepare(
            'SELECT ns.ma_nghe_si, ns.ten_nghe_si, ns.url_anh,
                    (SELECT COUNT(*) FROM bai_hat bh WHERE bh.ma_nghe_si = ns.ma_nghe_si) AS so_bai
             FROM nghe_si ns
             WHERE ns.ma_nghe_si = ? AND ns.ma_nguoi_dung = ? LIMIT 1'
        );
        $chk->execute([$id, $providerId]);
        $row = $chk->fetch();
        if (!$row) {
            flash_set('error', 'Không tìm thấy hồ sơ nghệ sĩ thuộc quyền sở hữu của bạn.');
        } elseif ((int)$row['so_bai'] > 0) {
            flash_set('error', 'Nghệ sĩ đã có bài hát trên hệ thống không thể xóa vĩnh viễn. Vui lòng dùng tính năng Ẩn hồ sơ.');
        } else {
            $pdo = db();
            $pdo->beginTransaction();
            try {
                // Collect empty album covers before deletion
                $alCovStmt = $pdo->prepare('SELECT url_anh_bia FROM album WHERE ma_nghe_si = ?');
                $alCovStmt->execute([$id]);
                $alCovers = $alCovStmt->fetchAll(PDO::FETCH_COLUMN);

                $pdo->prepare('DELETE FROM theo_doi_nghe_si WHERE ma_nghe_si = ?')->execute([$id]);
                $pdo->prepare('DELETE FROM album WHERE ma_nghe_si = ?')->execute([$id]);
                $pdo->prepare('DELETE FROM nghe_si WHERE ma_nghe_si = ? AND ma_nguoi_dung = ?')->execute([$id, $providerId]);
                $pdo->commit();

                foreach ($alCovers as $cov) {
                    provider_safe_unlink_upload((string)$cov);
                }
                provider_safe_unlink_upload($row['url_anh'] ?? null);
                flash_set('info', 'Đã xóa vĩnh viễn hồ sơ nghệ sĩ "' . $row['ten_nghe_si'] . '" cùng các album rỗng đi kèm (nếu có).');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                flash_set('error', 'Không thể xóa hồ sơ nghệ sĩ: ' . $e->getMessage());
            }
        }
        redirect('provider/works.php?tab=artists');
    } elseif ($action === 'toggle_artist_visibility') {
        $id = (int)($_POST['ma_nghe_si'] ?? 0);
        $chk = db()->prepare('SELECT trang_thai, ten_nghe_si FROM nghe_si WHERE ma_nghe_si = ? AND ma_nguoi_dung = ? LIMIT 1');
        $chk->execute([$id, $providerId]);
        $row = $chk->fetch();
        if ($row) {
            $next = $row['trang_thai'] === 'an' ? 'hoat_dong' : 'an';
            db()->prepare('UPDATE nghe_si SET trang_thai = ? WHERE ma_nghe_si = ? AND ma_nguoi_dung = ?')->execute([$next, $id, $providerId]);
            flash_set(
                $next === 'an' ? 'info' : 'success',
                $next === 'an'
                    ? 'Đã ẩn hồ sơ nghệ sĩ "' . $row['ten_nghe_si'] . '".'
                    : 'Đã hiện lại hồ sơ nghệ sĩ "' . $row['ten_nghe_si'] . '".'
            );
        }
        redirect('provider/works.php?tab=artists');
    } elseif ($action === 'save_album') {
        $id = (int)($_POST['ma_album'] ?? 0);
        $ngheSi = (int)($_POST['ma_nghe_si'] ?? 0);
        $theLoai = (int)($_POST['ma_the_loai'] ?? 0);
        $ten = trim((string)($_POST['ten_album'] ?? ''));
        $nam = (int)($_POST['nam_phat_hanh'] ?? date('Y'));

        $ownArtist = db()->prepare('SELECT ma_nghe_si FROM nghe_si WHERE ma_nghe_si = ? AND ma_nguoi_dung = ? LIMIT 1');
        $ownArtist->execute([$ngheSi, $providerId]);
        $existingAlbum = null;
        if ($id > 0) {
            $exAl = db()->prepare(
                'SELECT al.ma_album, al.url_anh_bia
                 FROM album al
                 JOIN nghe_si ns ON ns.ma_nghe_si = al.ma_nghe_si
                 WHERE al.ma_album = ? AND ns.ma_nguoi_dung = ? LIMIT 1'
            );
            $exAl->execute([$id, $providerId]);
            $existingAlbum = $exAl->fetch() ?: null;
            if (!$existingAlbum) {
                flash_set('error', 'Không tìm thấy album thuộc quyền sở hữu của bạn.');
                redirect('provider/works.php?tab=albums');
            }
        }

        $coverPath = $existingAlbum ? (string)$existingAlbum['url_anh_bia'] : 'assets/images/covers/cover_08.svg';
        $uploadedCoverPath = null;
        if (!empty($_FILES['cover_file']['name'])) {
            $upC = handle_file_upload($_FILES['cover_file'], 'covers', ['jpg', 'jpeg', 'png', 'webp', 'svg'], 15728640);
            if (!$upC['ok']) {
                flash_set('error', $upC['error']);
                redirect('provider/works.php?tab=albums');
            }
            $uploadedCoverPath = $upC['path'];
            $coverPath = $uploadedCoverPath;
        }

        if (!$ownArtist->fetch()) {
            flash_set('error', 'Vui lòng chọn Nghệ sĩ hợp lệ cho album.');
        } elseif ($ten === '') {
            flash_set('error', 'Vui lòng nhập Tên Album.');
        } else {
            if ($id > 0 && $existingAlbum) {
                db()->prepare(
                    'UPDATE album al JOIN nghe_si ns ON ns.ma_nghe_si = al.ma_nghe_si
                     SET al.ma_nghe_si=?, al.ma_the_loai=?, al.ten_album=?, al.url_anh_bia=?, al.nam_phat_hanh=?
                     WHERE al.ma_album=? AND ns.ma_nguoi_dung=?'
                )->execute([$ngheSi, $theLoai, $ten, $coverPath, $nam, $id, $providerId]);
                if ($uploadedCoverPath && $existingAlbum['url_anh_bia'] !== $uploadedCoverPath) {
                    prism_safe_unlink_upload((string)$existingAlbum['url_anh_bia']);
                }
                flash_set('success', 'Đã cập nhật album "' . $ten . '".');
            } else {
                db()->prepare("INSERT INTO album (ma_nghe_si, ma_the_loai, ten_album, url_anh_bia, nam_phat_hanh, trang_thai) VALUES (?, ?, ?, ?, ?, 'cho_duyet')")
                    ->execute([$ngheSi, $theLoai, $ten, $coverPath, $nam]);
                flash_set('success', 'Đã tạo album mới "' . $ten . '" (chờ duyệt).');
            }
        }
        redirect('provider/works.php?tab=albums');
    } elseif ($action === 'save_artist') {
        $id = (int)($_POST['ma_nghe_si'] ?? 0);
        $ten = trim((string)($_POST['ten_nghe_si'] ?? ''));
        $quocGia = trim((string)($_POST['quoc_gia'] ?? 'Việt Nam'));
        $tieuSu = trim((string)($_POST['tieu_su'] ?? ''));

        $existingArtist = null;
        if ($id > 0) {
            $exAr = db()->prepare('SELECT ma_nghe_si, url_anh FROM nghe_si WHERE ma_nghe_si = ? AND ma_nguoi_dung = ? LIMIT 1');
            $exAr->execute([$id, $providerId]);
            $existingArtist = $exAr->fetch() ?: null;
            if (!$existingArtist) {
                flash_set('error', 'Không tìm thấy hồ sơ nghệ sĩ thuộc quyền sở hữu của bạn.');
                redirect('provider/works.php?tab=artists');
            }
        }

        $avatarPath = $existingArtist ? (string)$existingArtist['url_anh'] : 'assets/images/covers/cover_01.svg';
        $uploadedAvatarPath = null;
        if (!empty($_FILES['avatar_file']['name'])) {
            $upAv = handle_file_upload($_FILES['avatar_file'], 'artists', ['jpg', 'jpeg', 'png', 'webp', 'svg'], 15728640);
            if (!$upAv['ok']) {
                flash_set('error', $upAv['error']);
                redirect('provider/works.php?tab=artists');
            }
            $uploadedAvatarPath = $upAv['path'];
            $avatarPath = $uploadedAvatarPath;
        }

        if ($ten !== '') {
            if ($id > 0 && $existingArtist) {
                db()->prepare('UPDATE nghe_si SET ten_nghe_si=?, url_anh=?, quoc_gia=?, tieu_su=? WHERE ma_nghe_si=? AND ma_nguoi_dung=?')
                    ->execute([$ten, $avatarPath, $quocGia, $tieuSu, $id, $providerId]);
                if ($uploadedAvatarPath && $existingArtist['url_anh'] !== $uploadedAvatarPath) {
                    prism_safe_unlink_upload((string)$existingArtist['url_anh']);
                }
                flash_set('success', 'Đã cập nhật hồ sơ nghệ sĩ "' . $ten . '".');
            } else {
                db()->prepare("INSERT INTO nghe_si (ma_nguoi_dung, ten_nghe_si, url_anh, tieu_su, quoc_gia, trang_thai) VALUES (?, ?, ?, ?, ?, 'hoat_dong')")
                    ->execute([$providerId, $ten, $avatarPath, $tieuSu, $quocGia]);
                flash_set('success', 'Đã tạo hồ sơ nghệ sĩ "' . $ten . '".');
            }
        }
        redirect('provider/works.php?tab=artists');
    }
}

$q = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$genreFilter = (int)($_GET['genre'] ?? 0);
render_provider_header('Quản lý tác phẩm', 'works');

$genres = db()->query('SELECT * FROM the_loai ORDER BY ten_the_loai ASC')->fetchAll();

$arStmt = db()->prepare(
    "SELECT ns.*,
            (SELECT COUNT(*) FROM bai_hat bh WHERE bh.ma_nghe_si = ns.ma_nghe_si) AS so_bai_hat,
            (SELECT COUNT(*) FROM bai_hat bh WHERE bh.ma_nghe_si = ns.ma_nghe_si AND bh.trang_thai = 'da_duyet') AS so_bai_da_duyet,
            (SELECT COUNT(*) FROM album al WHERE al.ma_nghe_si = ns.ma_nghe_si) AS so_album
     FROM nghe_si ns
     WHERE ns.ma_nguoi_dung = ?
     ORDER BY ns.ma_nghe_si DESC"
);
$arStmt->execute([$providerId]);
$allMyArtists = $arStmt->fetchAll();

$alStmt = db()->prepare(
    "SELECT al.*, ns.ten_nghe_si, tl.ten_the_loai,
            (SELECT COUNT(*) FROM bai_hat bh WHERE bh.ma_album = al.ma_album) AS so_bai_hat,
            (SELECT COUNT(*) FROM bai_hat bh WHERE bh.ma_album = al.ma_album AND bh.trang_thai = 'da_duyet') AS so_bai_da_duyet
     FROM album al
     JOIN nghe_si ns ON ns.ma_nghe_si = al.ma_nghe_si
     JOIN the_loai tl ON tl.ma_the_loai = al.ma_the_loai
     WHERE ns.ma_nguoi_dung = ?
     ORDER BY al.ma_album DESC"
);
$alStmt->execute([$providerId]);
$allMyAlbums = $alStmt->fetchAll();

$sStmt = db()->prepare(
    'SELECT bh.*, ns.ten_nghe_si, tl.ten_the_loai, al.ten_album
     FROM bai_hat bh
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     JOIN the_loai tl ON tl.ma_the_loai = bh.ma_the_loai
     LEFT JOIN album al ON al.ma_album = bh.ma_album
     WHERE ns.ma_nguoi_dung = ?
     ORDER BY bh.ma_bai_hat DESC'
);
$sStmt->execute([$providerId]);
$allMySongs = $sStmt->fetchAll();

// Filter per active tab
$qLower = mb_strtolower($q, 'UTF-8');
$matchesText = static function (array $fields) use ($qLower): bool {
    if ($qLower === '') return true;
    foreach ($fields as $f) {
        if ($f !== null && str_contains(mb_strtolower((string)$f, 'UTF-8'), $qLower)) {
            return true;
        }
    }
    return false;
};

$mySongs = array_values(array_filter($allMySongs, static function (array $s) use ($tab, $matchesText, $statusFilter, $genreFilter): bool {
    if ($tab !== 'songs') return true;
    if ($statusFilter !== '' && $s['trang_thai'] !== $statusFilter) return false;
    if ($genreFilter > 0 && (int)$s['ma_the_loai'] !== $genreFilter) return false;
    return $matchesText([$s['ten_bai_hat'], $s['ten_nghe_si'], $s['ten_the_loai'], $s['ten_album']]);
}));

$myAlbums = array_values(array_filter($allMyAlbums, static function (array $al) use ($tab, $matchesText, $statusFilter): bool {
    if ($tab !== 'albums') return true;
    if ($statusFilter !== '' && $al['trang_thai'] !== $statusFilter) return false;
    return $matchesText([$al['ten_album'], $al['ten_nghe_si'], $al['ten_the_loai']]);
}));

$myArtists = array_values(array_filter($allMyArtists, static function (array $ar) use ($tab, $matchesText, $statusFilter): bool {
    if ($tab !== 'artists') return true;
    if ($statusFilter !== '' && $ar['trang_thai'] !== $statusFilter) return false;
    return $matchesText([$ar['ten_nghe_si'], $ar['quoc_gia'], $ar['tieu_su']]);
}));

$hasFilter = ($q !== '' || $statusFilter !== '' || ($tab === 'songs' && $genreFilter > 0));

$songsPage = paginate_slice($mySongs, 15);
$mySongsTotal = $songsPage['meta']['total_rows'];
$mySongs = $songsPage['items'];

$albumsPage = paginate_slice($myAlbums, 15);
$myAlbumsTotal = $albumsPage['meta']['total_rows'];
$myAlbums = $albumsPage['items'];

$artistsPage = paginate_slice($myArtists, 15);
$myArtistsTotal = $artistsPage['meta']['total_rows'];
$myArtists = $artistsPage['items'];

// Combobox datasets (with thumbnails)
$artistComboItems = array_map(static fn(array $a): array => [
    'value' => (string)(int)$a['ma_nghe_si'],
    'label' => (string)$a['ten_nghe_si'],
    'sub' => (string)($a['quoc_gia'] ?: 'Việt Nam'),
    'thumb' => asset_url($a['url_anh']),
], $allMyArtists);

$albumComboItems = array_map(static fn(array $al): array => [
    'value' => (string)(int)$al['ma_album'],
    'artistId' => (string)(int)$al['ma_nghe_si'],
    'label' => (string)$al['ten_album'],
    'sub' => (string)$al['ten_nghe_si'] . ' · ' . (int)$al['nam_phat_hanh'],
    'thumb' => asset_url($al['url_anh_bia']),
], $allMyAlbums);
?>

<div class="tab-bar">
  <a class="tab-btn <?= $tab === 'songs' ? 'active' : '' ?>" href="<?= e(url('provider/works.php?tab=songs')) ?>">Bài hát (<?= count($allMySongs) ?>)</a>
  <a class="tab-btn <?= $tab === 'albums' ? 'active' : '' ?>" href="<?= e(url('provider/works.php?tab=albums')) ?>">Album (<?= count($allMyAlbums) ?>)</a>
  <a class="tab-btn <?= $tab === 'artists' ? 'active' : '' ?>" href="<?= e(url('provider/works.php?tab=artists')) ?>">Hồ sơ Nghệ sĩ (<?= count($allMyArtists) ?>)</a>
</div>

<?php if ($tab === 'songs'): ?>
  <?php if (empty($allMyArtists)): ?>
    <div class="alert alert-warning">Bạn cần tạo ít nhất 1 hồ sơ Nghệ sĩ ở tab <strong>Hồ sơ Nghệ sĩ</strong> trước khi tải lên bài hát.</div>
  <?php endif; ?>

  <section class="panel">
    <div class="table-toolbar">
      <form method="get" action="<?= e(url('provider/works.php')) ?>" class="toolbar-filters">
        <input type="hidden" name="tab" value="songs">
        <div class="search-box">
          <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
          <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm tên bài hát, nghệ sĩ, album, thể loại...">
          <?php if ($q !== ''):
              $clearSongQ = http_build_query(array_filter(['tab' => 'songs', 'genre' => $genreFilter ?: null, 'status' => $statusFilter ?: null]));
          ?>
            <a class="search-clear-btn" href="<?= e(url('provider/works.php?' . $clearSongQ)) ?>" title="Xóa từ khóa">×</a>
          <?php endif; ?>
        </div>
        <select name="genre" class="form-control" style="width:auto;min-width:155px;" onchange="PRISMApp.submitForm(this.form)">
          <option value="0">Tất cả thể loại</option>
          <?php foreach ($genres as $g): ?>
            <option value="<?= (int)$g['ma_the_loai'] ?>" <?= $genreFilter === (int)$g['ma_the_loai'] ? 'selected' : '' ?>><?= e($g['ten_the_loai']) ?></option>
          <?php endforeach; ?>
        </select>
        <select name="status" class="form-control" style="width:auto;min-width:160px;" onchange="PRISMApp.submitForm(this.form)">
          <option value="">Tất cả trạng thái</option>
          <option value="da_duyet" <?= $statusFilter === 'da_duyet' ? 'selected' : '' ?>>Đã duyệt</option>
          <option value="cho_duyet" <?= $statusFilter === 'cho_duyet' ? 'selected' : '' ?>>Chờ duyệt</option>
          <option value="tu_choi" <?= $statusFilter === 'tu_choi' ? 'selected' : '' ?>>Từ chối</option>
          <option value="an" <?= $statusFilter === 'an' ? 'selected' : '' ?>>Đang ẩn</option>
        </select>
      </form>
      <div class="toolbar-actions">
        <?php if (!empty($allMyArtists)): ?>
          <button type="button" class="btn btn-primary" onclick="openProvSongDrawer(null)">+ Đăng tải bài hát</button>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($hasFilter): ?>
      <div class="filter-result-bar">
        <span>Đang hiển thị <strong><?= number_format($mySongsTotal, 0, ',', '.') ?></strong> bài hát<?= $q !== '' ? ' cho "' . e($q) . '"' : '' ?></span>
        <a class="btn btn-secondary btn-sm" href="<?= e(url('provider/works.php?tab=songs')) ?>">Xóa bộ lọc</a>
      </div>
    <?php endif; ?>

    <div class="table-scroll">
      <?php if (empty($mySongs)): ?>
        <?= render_empty_state(
            'Chưa có bài hát phù hợp',
            $hasFilter ? 'Không có bài hát nào khớp với từ khóa hoặc bộ lọc hiện tại.' : 'Hãy tải lên tác phẩm đầu tiên để phát hành trên PRISM Music.',
            !empty($allMyArtists) ? '<button type="button" class="btn btn-primary btn-sm" onclick="openProvSongDrawer(null)">+ Đăng tải bài hát</button>' : ''
        ) ?>
      <?php else: ?>
        <table class="light-table">
          <thead><tr><th>Bài hát</th><th>Nghe thử</th><th style="text-align:right;">Lượt nghe</th><th>Trạng thái &amp; Phản hồi</th><th style="text-align:right;">Thao tác</th></tr></thead>
          <tbody>
            <?php foreach ($mySongs as $s):
                $canHardDeleteSong = ((int)$s['luot_nghe'] === 0 && in_array($s['trang_thai'], ['cho_duyet', 'tu_choi'], true));
                $songDrawerPayload = array_merge($s, [
                    'audio_preview_url' => audio_url($s['url_mp3_320'] ?: $s['url_mp3_128']),
                ]);
                $previewPayload = [
                    'id' => (int)$s['ma_bai_hat'],
                    'title' => (string)$s['ten_bai_hat'],
                    'artist' => (string)$s['ten_nghe_si'],
                    'cover' => asset_url($s['url_anh_bia']),
                    'audioUrl' => audio_url($s['url_mp3_320'] ?: $s['url_mp3_128']),
                    'duration' => (int)$s['thoi_luong_giay'],
                    'statusLabel' => status_label($s['trang_thai']),
                    'statusClass' => status_class($s['trang_thai']),
                    'lyrics' => (string)($s['loi_bai_hat'] ?? ''),
                    'editObj' => $songDrawerPayload,
                ];
            ?>
              <tr>
                <td>
                  <div class="track-cell">
                    <img class="track-thumb" src="<?= e(asset_url($s['url_anh_bia'])) ?>" alt="">
                    <div>
                      <strong><?= e($s['ten_bai_hat']) ?></strong>
                      <div style="font-size:12px;color:var(--text-secondary);">
                        <?= e($s['ten_nghe_si']) ?> · <?= e($s['ten_the_loai']) ?>
                        <?php if (!empty($s['ten_album'])): ?> · <?= e($s['ten_album']) ?><?php endif; ?>
                        · <span class="mono-meta"><?= format_duration((int)$s['thoi_luong_giay']) ?></span>
                      </div>
                    </div>
                  </div>
                </td>
                <td>
                  <button type="button"
                          class="prov-preview-btn"
                          data-prov-preview-id="<?= (int)$s['ma_bai_hat'] ?>"
                          onclick='PRISMProviderPlayer.toggleTrack(<?= e(json_encode($previewPayload, JSON_UNESCAPED_UNICODE)) ?>, this)'>
                    <span class="pp-row-icon">▶</span>
                    <span class="pp-row-label">Nghe thử</span>
                  </button>
                </td>
                <td class="mono-num" style="text-align:right;font-weight:600;"><?= number_format((int)$s['luot_nghe'], 0, ',', '.') ?></td>
                <td>
                  <?= render_status_badge($s['trang_thai']) ?>
                  <?php if ($s['trang_thai'] === 'tu_choi' && !empty($s['ly_do_tu_choi'])): ?>
                    <div style="font-size:12px;color:var(--danger-text);margin-top:4px;">Lý do từ chối: <?= e($s['ly_do_tu_choi']) ?></div>
                  <?php elseif (!empty($s['ly_do_tu_choi'])): ?>
                    <div style="font-size:12px;color:var(--text-secondary);margin-top:4px;">Ghi chú: <?= e($s['ly_do_tu_choi']) ?></div>
                  <?php endif; ?>
                </td>
                <td style="text-align:right;white-space:nowrap;">
                  <div class="action-grid action-grid-songs">
                    <button type="button"
                            class="btn btn-outline btn-sm"
                            title="Xem lời bài hát"
                            onclick='PRISMApp.openLyricsModal(<?= e(json_encode($previewPayload, JSON_UNESCAPED_UNICODE)) ?>, this)'>
                      <?= prism_icon('mic', 13) ?> Lời
                    </button>
                    <button type="button"
                            class="btn btn-outline btn-sm"
                            title="<?= $s['trang_thai'] === 'tu_choi' ? 'Chỉnh sửa & gửi duyệt lại' : 'Chỉnh sửa bài hát' ?>"
                            onclick='openProvSongDrawer(<?= e(json_encode($songDrawerPayload, JSON_UNESCAPED_UNICODE)) ?>)'>Sửa</button>
                    <?php if ($s['trang_thai'] === 'an'): ?>
                      <form method="post">
                        <input type="hidden" name="action" value="soft_hide_song">
                        <input type="hidden" name="ma_bai_hat" value="<?= (int)$s['ma_bai_hat'] ?>">
                        <button type="submit" class="btn btn-outline btn-sm"<?= !$canHardDeleteSong ? ' title="Tác phẩm đã phát hành/có lượt nghe chỉ hỗ trợ Ẩn/Hiện để bảo toàn lịch sử đối soát bản quyền"' : '' ?>>Hiện lại</button>
                      </form>
                    <?php else: ?>
                      <form method="post" data-confirm="Ẩn bài hát|Bài hát này sẽ tạm ẩn khỏi nền tảng phát nhạc cho đến khi bạn hiện lại.|Ẩn bài|danger">
                        <input type="hidden" name="action" value="soft_hide_song">
                        <input type="hidden" name="ma_bai_hat" value="<?= (int)$s['ma_bai_hat'] ?>">
                        <button type="submit" class="btn btn-outline btn-sm"<?= !$canHardDeleteSong ? ' title="Tác phẩm đã phát hành/có lượt nghe chỉ hỗ trợ Ẩn để bảo toàn lịch sử đối soát bản quyền"' : '' ?>>Ẩn bài</button>
                      </form>
                    <?php endif; ?>
                    <?php if ($canHardDeleteSong): ?>
                      <form method="post" data-confirm="Xóa vĩnh viễn bài hát|Bạn có chắc chắn muốn xóa vĩnh viễn bài hát &quot;<?= e($s['ten_bai_hat']) ?>&quot;? Thao tác này không thể hoàn tác.|Xóa vĩnh viễn|danger">
                        <input type="hidden" name="action" value="delete_song">
                        <input type="hidden" name="ma_bai_hat" value="<?= (int)$s['ma_bai_hat'] ?>">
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
    <?= render_pagination($songsPage['meta'], '', 'bài hát') ?>
  </section>

<?php elseif ($tab === 'albums'): ?>
  <section class="panel">
    <div class="table-toolbar">
      <form method="get" action="<?= e(url('provider/works.php')) ?>" class="toolbar-filters">
        <input type="hidden" name="tab" value="albums">
        <div class="search-box">
          <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
          <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm tên album, nghệ sĩ, thể loại...">
          <?php if ($q !== ''): ?>
            <a class="search-clear-btn" href="<?= e(url('provider/works.php?tab=albums' . ($statusFilter !== '' ? '&status=' . urlencode($statusFilter) : ''))) ?>" title="Xóa từ khóa">×</a>
          <?php endif; ?>
        </div>
        <select name="status" class="form-control" style="width:auto;min-width:160px;" onchange="PRISMApp.submitForm(this.form)">
          <option value="">Tất cả trạng thái</option>
          <option value="da_duyet" <?= $statusFilter === 'da_duyet' ? 'selected' : '' ?>>Đã duyệt</option>
          <option value="cho_duyet" <?= $statusFilter === 'cho_duyet' ? 'selected' : '' ?>>Chờ duyệt</option>
          <option value="tu_choi" <?= $statusFilter === 'tu_choi' ? 'selected' : '' ?>>Từ chối</option>
          <option value="an" <?= $statusFilter === 'an' ? 'selected' : '' ?>>Đang ẩn</option>
        </select>
      </form>
      <div class="toolbar-actions">
        <?php if (!empty($allMyArtists)): ?>
          <button type="button" class="btn btn-primary" onclick="openProvAlbumDrawer(null)">+ Tạo Album</button>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($hasFilter): ?>
      <div class="filter-result-bar">
        <span>Đang hiển thị <strong><?= number_format($myAlbumsTotal, 0, ',', '.') ?></strong> album<?= $q !== '' ? ' cho "' . e($q) . '"' : '' ?></span>
        <a class="btn btn-secondary btn-sm" href="<?= e(url('provider/works.php?tab=albums')) ?>">Xóa bộ lọc</a>
      </div>
    <?php endif; ?>

    <div class="table-scroll">
      <?php if (empty($myAlbums)): ?>
        <?= render_empty_state('Chưa có album phù hợp', 'Tạo album để gom nhóm các đĩa nhạc của nghệ sĩ.', !empty($allMyArtists) ? '<button type="button" class="btn btn-primary btn-sm" onclick="openProvAlbumDrawer(null)">+ Tạo Album</button>' : '') ?>
      <?php else: ?>
        <table class="light-table">
          <thead><tr><th>Album</th><th>Nghệ sĩ</th><th>Thể loại</th><th style="text-align:right;">Số bài hát</th><th style="text-align:right;">Năm</th><th>Trạng thái hiển thị</th><th style="text-align:right;">Thao tác</th></tr></thead>
          <tbody>
            <?php foreach ($myAlbums as $al):
                $canDeleteAl = ((int)$al['so_bai_hat'] === 0);
                $isPublicAl = ($al['trang_thai'] === 'da_duyet' && (int)$al['so_bai_da_duyet'] > 0);
            ?>
              <tr>
                <td>
                  <div class="track-cell">
                    <img class="track-thumb" src="<?= e(asset_url($al['url_anh_bia'])) ?>" alt="">
                    <strong><?= e($al['ten_album']) ?></strong>
                  </div>
                </td>
                <td><?= e($al['ten_nghe_si']) ?></td>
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
                  <div class="action-grid action-grid-albums">
                    <button type="button" class="btn btn-outline btn-sm" onclick='openProvAlbumDrawer(<?= e(json_encode($al, JSON_UNESCAPED_UNICODE)) ?>)'>Sửa</button>
                    <?php if ($al['trang_thai'] === 'an'): ?>
                      <form method="post">
                        <input type="hidden" name="action" value="toggle_album_visibility">
                        <input type="hidden" name="ma_album" value="<?= (int)$al['ma_album'] ?>">
                        <button type="submit" class="btn btn-outline btn-sm">Hiện lại</button>
                      </form>
                    <?php else: ?>
                      <form method="post" data-confirm="Ẩn album|Album này sẽ tạm ẩn khỏi bộ lọc hiển thị cho đến khi bạn hiện lại.|Ẩn album|danger">
                        <input type="hidden" name="action" value="toggle_album_visibility">
                        <input type="hidden" name="ma_album" value="<?= (int)$al['ma_album'] ?>">
                        <button type="submit" class="btn btn-outline btn-sm"<?= !$canDeleteAl ? ' title="Album đang chứa bài hát chỉ hỗ trợ Ẩn để bảo toàn dữ liệu phát hành"' : '' ?>>Ẩn album</button>
                      </form>
                    <?php endif; ?>
                    <?php if ($canDeleteAl): ?>
                      <form method="post" data-confirm="Xóa vĩnh viễn album|Bạn có chắc chắn muốn xóa vĩnh viễn album rỗng &quot;<?= e($al['ten_album']) ?>&quot;?|Xóa vĩnh viễn|danger">
                        <input type="hidden" name="action" value="delete_album">
                        <input type="hidden" name="ma_album" value="<?= (int)$al['ma_album'] ?>">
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
    <?= render_pagination($albumsPage['meta'], '', 'album') ?>
  </section>

<?php else: ?>
  <section class="panel">
    <div class="table-toolbar">
      <form method="get" action="<?= e(url('provider/works.php')) ?>" class="toolbar-filters">
        <input type="hidden" name="tab" value="artists">
        <div class="search-box">
          <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
          <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm tên nghệ sĩ, quốc gia, tiểu sử...">
          <?php if ($q !== ''): ?>
            <a class="search-clear-btn" href="<?= e(url('provider/works.php?tab=artists' . ($statusFilter !== '' ? '&status=' . urlencode($statusFilter) : ''))) ?>" title="Xóa từ khóa">×</a>
          <?php endif; ?>
        </div>
        <select name="status" class="form-control" style="width:auto;min-width:160px;" onchange="PRISMApp.submitForm(this.form)">
          <option value="">Tất cả trạng thái</option>
          <option value="hoat_dong" <?= $statusFilter === 'hoat_dong' ? 'selected' : '' ?>>Hoạt động</option>
          <option value="an" <?= $statusFilter === 'an' ? 'selected' : '' ?>>Đang ẩn</option>
        </select>
      </form>
      <div class="toolbar-actions">
        <button type="button" class="btn btn-primary" onclick="openProvArtistDrawer(null)">+ Thêm Nghệ sĩ</button>
      </div>
    </div>

    <?php if ($hasFilter): ?>
      <div class="filter-result-bar">
        <span>Đang hiển thị <strong><?= number_format($myArtistsTotal, 0, ',', '.') ?></strong> hồ sơ nghệ sĩ<?= $q !== '' ? ' cho "' . e($q) . '"' : '' ?></span>
        <a class="btn btn-secondary btn-sm" href="<?= e(url('provider/works.php?tab=artists')) ?>">Xóa bộ lọc</a>
      </div>
    <?php endif; ?>

    <div class="table-scroll">
      <?php if (empty($myArtists)): ?>
        <?= render_empty_state('Chưa có hồ sơ nghệ sĩ nào', 'Hãy thêm hồ sơ nghệ sĩ trực thuộc để bắt đầu phát hành bài hát và album.', '<button type="button" class="btn btn-primary btn-sm" onclick="openProvArtistDrawer(null)">+ Thêm Nghệ sĩ</button>') ?>
      <?php else: ?>
        <table class="light-table">
          <thead><tr><th>Nghệ sĩ / Ban nhạc</th><th>Quốc gia</th><th style="text-align:right;">Bài hát</th><th style="text-align:right;">Album</th><th>Trạng thái hiển thị</th><th style="text-align:right;">Thao tác</th></tr></thead>
          <tbody>
            <?php foreach ($myArtists as $a):
                $canDeleteAr = ((int)$a['so_bai_hat'] === 0);
                $isPublicAr = ($a['trang_thai'] === 'hoat_dong' && (int)$a['so_bai_da_duyet'] > 0);
                $delArtistMsg = (int)$a['so_album'] > 0
                    ? ('Bạn có chắc chắn muốn xóa vĩnh viễn nghệ sĩ "' . $a['ten_nghe_si'] . '"? ' . (int)$a['so_album'] . ' album rỗng đi kèm cũng sẽ bị xóa cùng lúc.')
                    : ('Bạn có chắc chắn muốn xóa vĩnh viễn hồ sơ nghệ sĩ "' . $a['ten_nghe_si'] . '"?');
            ?>
              <tr>
                <td>
                  <div class="track-cell">
                    <img class="track-thumb" style="border-radius:50%;" src="<?= e(asset_url($a['url_anh'])) ?>" alt="">
                    <div>
                      <strong><?= e($a['ten_nghe_si']) ?></strong>
                      <div style="font-size:12px;color:var(--text-secondary);"><?= e($a['tieu_su'] ?: 'Chưa có tiểu sử') ?></div>
                    </div>
                  </div>
                </td>
                <td><?= e($a['quoc_gia']) ?></td>
                <td class="mono-num" style="text-align:right;font-weight:600;"><?= number_format((int)$a['so_bai_hat'], 0, ',', '.') ?></td>
                <td class="mono-num" style="text-align:right;"><?= number_format((int)$a['so_album'], 0, ',', '.') ?></td>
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
                  <div class="action-grid action-grid-artists">
                    <button type="button" class="btn btn-outline btn-sm" onclick='openProvArtistDrawer(<?= e(json_encode($a, JSON_UNESCAPED_UNICODE)) ?>)'>Sửa hồ sơ</button>
                    <?php if ($a['trang_thai'] === 'an'): ?>
                      <form method="post">
                        <input type="hidden" name="action" value="toggle_artist_visibility">
                        <input type="hidden" name="ma_nghe_si" value="<?= (int)$a['ma_nghe_si'] ?>">
                        <button type="submit" class="btn btn-outline btn-sm">Hiện lại</button>
                      </form>
                    <?php else: ?>
                      <form method="post" data-confirm="Ẩn hồ sơ nghệ sĩ|Hồ sơ nghệ sĩ này sẽ tạm ẩn khỏi bộ lọc công khai cho đến khi bạn hiện lại.|Ẩn hồ sơ|danger">
                        <input type="hidden" name="action" value="toggle_artist_visibility">
                        <input type="hidden" name="ma_nghe_si" value="<?= (int)$a['ma_nghe_si'] ?>">
                        <button type="submit" class="btn btn-outline btn-sm"<?= !$canDeleteAr ? ' title="Nghệ sĩ đã có bài hát chỉ hỗ trợ Ẩn để bảo toàn dữ liệu phát hành"' : '' ?>>Ẩn</button>
                      </form>
                    <?php endif; ?>
                    <?php if ($canDeleteAr): ?>
                      <form method="post" data-confirm="Xóa vĩnh viễn nghệ sĩ|<?= e($delArtistMsg) ?>|Xóa vĩnh viễn|danger">
                        <input type="hidden" name="action" value="delete_artist">
                        <input type="hidden" name="ma_nghe_si" value="<?= (int)$a['ma_nghe_si'] ?>">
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
    <?= render_pagination($artistsPage['meta'], '', 'nghệ sĩ') ?>
  </section>
<?php endif; ?>

<!-- Slide-Over Drawer: Đăng tải / Sửa Bài hát -->
<div id="prov-song-drawer" class="drawer-backdrop" onclick="if(event.target===this)PRISMApp.closeDrawer('prov-song-drawer')">
  <form id="prov-song-form" method="post" action="<?= e(url('provider/works.php?tab=songs')) ?>" enctype="multipart/form-data" class="drawer-panel">
    <input type="hidden" name="action" value="save_song">
    <input type="hidden" name="ma_bai_hat" id="psd-id" value="0">
    <input type="hidden" name="thoi_luong_giay" id="psd-dur-hidden" value="0">
    <div class="drawer-header">
      <div>
        <div id="psd-kicker" class="modal-kicker">Đăng tải tác phẩm</div>
        <h2 id="psd-title" class="modal-title" style="margin:0;">Đăng tải bài hát mới</h2>
      </div>
      <button type="button" class="modal-close-btn" style="position:static;" onclick="PRISMApp.closeDrawer('prov-song-drawer')">×</button>
    </div>
    <div class="drawer-body">
      <div class="form-group">
        <label class="form-label" for="psd-ten">Tên bài hát *</label>
        <input type="text" name="ten_bai_hat" id="psd-ten" class="form-control" placeholder="VD: Gió chiều cuối hạ" required>
      </div>
      <div class="form-row-2">
        <div class="form-group">
          <label class="form-label">Nghệ sĩ *</label>
          <div id="cb-song-artist" class="prism-combobox">
            <input type="hidden" name="ma_nghe_si" id="psd-ns" value="">
            <div class="prism-combobox-input-wrap">
              <input type="text" class="form-control prism-combobox-input" placeholder="Gõ tên nghệ sĩ để chọn..." autocomplete="off">
              <button type="button" class="prism-combobox-clear" title="Xóa chọn" aria-label="Xóa chọn">✕</button>
            </div>
            <div class="prism-combobox-dropdown" role="listbox"></div>
          </div>
        </div>
        <div class="form-group">
          <label class="form-label" for="psd-tl">Thể loại *</label>
          <select name="ma_the_loai" id="psd-tl" class="form-control" required>
            <?php foreach ($genres as $g): ?>
              <option value="<?= (int)$g['ma_the_loai'] ?>"><?= e($g['ten_the_loai']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="form-row-2">
        <div class="form-group">
          <label class="form-label">Album (tùy chọn)</label>
          <div id="cb-song-album" class="prism-combobox">
            <input type="hidden" name="ma_album" id="psd-al" value="0">
            <div class="prism-combobox-input-wrap">
              <input type="text" class="form-control prism-combobox-input" placeholder="Gõ tên album hoặc để trống cho Đĩa đơn..." autocomplete="off">
              <button type="button" class="prism-combobox-clear" title="Chọn Đĩa đơn" aria-label="Chọn Đĩa đơn">✕</button>
            </div>
            <div class="prism-combobox-dropdown" role="listbox"></div>
          </div>
        </div>
        <div class="form-group">
          <label class="form-label" for="psd-dur-display">Thời lượng</label>
          <input type="text" id="psd-dur-display" class="form-control mono-num" value="Tự động khi chọn tệp âm thanh" readonly style="cursor:default;color:var(--text-secondary);">
        </div>
      </div>
      <div class="form-group">
        <label class="form-label" id="psd-audio-field-label">Tệp âm thanh (.mp3 / .wav / .ogg / .m4a) *</label>
        <label class="upload-box">
          <input type="file" name="audio_file" id="psd-audio-input" accept=".mp3,.wav,.ogg,.m4a">
          <div class="upload-box-preview"><?= prism_icon('music', 18) ?></div>
          <div class="upload-box-info">
            <div class="upload-box-title" id="psd-audio-label">Chọn tệp âm thanh từ máy tính</div>
            <div class="upload-box-sub" id="psd-audio-sub">Bắt buộc với bài mới · Tối đa 20 MB · Tự đọc thời lượng chuẩn</div>
          </div>
        </label>
        <div id="psd-audio-preview-wrap" class="upload-audio-preview-box" style="display:none;">
          <audio id="psd-audio-preview" controls preload="metadata"></audio>
        </div>
      </div>
      <div class="form-group">
        <label class="form-label">Tải ảnh bìa (JPG, PNG, WEBP, SVG)</label>
        <label class="upload-box">
          <input type="file" name="cover_file" id="psd-cover-input" accept=".jpg,.jpeg,.png,.webp,.svg">
          <div class="upload-box-preview" id="psd-cover-prev"><?= prism_icon('image', 18) ?></div>
          <div class="upload-box-info">
            <div class="upload-box-title" id="psd-cover-label">Chọn ảnh bìa tác phẩm</div>
            <div class="upload-box-sub">Tối đa 15 MB · Hiển thị ảnh xem trước ngay khi chọn</div>
          </div>
        </label>
      </div>
      <div class="form-group">
        <label class="form-label" for="psd-lyrics">Lời bài hát</label>
        <textarea name="loi_bai_hat" id="psd-lyrics" class="form-control" rows="3" placeholder="Nhập lời bài hát..."></textarea>
      </div>
    </div>
    <div class="drawer-footer">
      <button type="button" class="btn btn-secondary" onclick="PRISMApp.closeDrawer('prov-song-drawer')">Hủy bỏ</button>
      <button type="submit" class="btn btn-primary" id="psd-submit">Gửi bài hát chờ duyệt</button>
    </div>
  </form>
</div>

<!-- Slide-Over Drawer: Tạo / Sửa Album -->
<div id="prov-album-drawer" class="drawer-backdrop" onclick="if(event.target===this)PRISMApp.closeDrawer('prov-album-drawer')">
  <form id="prov-album-form" method="post" action="<?= e(url('provider/works.php?tab=albums')) ?>" enctype="multipart/form-data" class="drawer-panel">
    <input type="hidden" name="action" value="save_album">
    <input type="hidden" name="ma_album" id="pald-id" value="0">
    <div class="drawer-header">
      <div>
        <div id="pald-kicker" class="modal-kicker">Album</div>
        <h2 id="pald-title" class="modal-title" style="margin:0;">Tạo Album mới</h2>
      </div>
      <button type="button" class="modal-close-btn" style="position:static;" onclick="PRISMApp.closeDrawer('prov-album-drawer')">×</button>
    </div>
    <div class="drawer-body">
      <div class="form-group">
        <label class="form-label" for="pald-ten">Tên Album *</label>
        <input type="text" name="ten_album" id="pald-ten" class="form-control" required>
      </div>
      <div class="form-row-2">
        <div class="form-group">
          <label class="form-label">Nghệ sĩ *</label>
          <div id="cb-album-artist" class="prism-combobox">
            <input type="hidden" name="ma_nghe_si" id="pald-ns" value="">
            <div class="prism-combobox-input-wrap">
              <input type="text" class="form-control prism-combobox-input" placeholder="Gõ tên nghệ sĩ để chọn..." autocomplete="off">
              <button type="button" class="prism-combobox-clear" title="Xóa chọn" aria-label="Xóa chọn">✕</button>
            </div>
            <div class="prism-combobox-dropdown" role="listbox"></div>
          </div>
        </div>
        <div class="form-group">
          <label class="form-label" for="pald-tl">Thể loại *</label>
          <select name="ma_the_loai" id="pald-tl" class="form-control" required>
            <?php foreach ($genres as $g): ?>
              <option value="<?= (int)$g['ma_the_loai'] ?>"><?= e($g['ten_the_loai']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="form-group">
        <label class="form-label" for="pald-nam">Năm phát hành</label>
        <input type="number" name="nam_phat_hanh" id="pald-nam" class="form-control" value="<?= date('Y') ?>">
      </div>
      <div class="form-group">
        <label class="form-label">Ảnh bìa album (JPG, PNG, WEBP, SVG)</label>
        <label class="upload-box">
          <input type="file" name="cover_file" id="pald-cover-input" accept=".jpg,.jpeg,.png,.webp,.svg">
          <div class="upload-box-preview" id="pald-cover-prev"><?= prism_icon('image', 18) ?></div>
          <div class="upload-box-info">
            <div class="upload-box-title" id="pald-cover-label">Chọn ảnh bìa album</div>
            <div class="upload-box-sub">Tối đa 15 MB · Xem trước tức thì khi chọn ảnh</div>
          </div>
        </label>
      </div>
    </div>
    <div class="drawer-footer">
      <button type="button" class="btn btn-secondary" onclick="PRISMApp.closeDrawer('prov-album-drawer')">Hủy bỏ</button>
      <button type="submit" class="btn btn-primary">Lưu Album</button>
    </div>
  </form>
</div>

<!-- Slide-Over Drawer: Tạo / Sửa Nghệ sĩ -->
<div id="prov-artist-drawer" class="drawer-backdrop" onclick="if(event.target===this)PRISMApp.closeDrawer('prov-artist-drawer')">
  <form id="prov-artist-form" method="post" action="<?= e(url('provider/works.php?tab=artists')) ?>" enctype="multipart/form-data" class="drawer-panel">
    <input type="hidden" name="action" value="save_artist">
    <input type="hidden" name="ma_nghe_si" id="pard-id" value="0">
    <div class="drawer-header">
      <div>
        <div id="pard-kicker" class="modal-kicker">Hồ sơ nghệ sĩ</div>
        <h2 id="pard-title" class="modal-title" style="margin:0;">Thêm Nghệ sĩ mới</h2>
      </div>
      <button type="button" class="modal-close-btn" style="position:static;" onclick="PRISMApp.closeDrawer('prov-artist-drawer')">×</button>
    </div>
    <div class="drawer-body">
      <div class="form-group">
        <label class="form-label" for="pard-ten">Tên nghệ sĩ / Ban nhạc *</label>
        <input type="text" name="ten_nghe_si" id="pard-ten" class="form-control" required>
      </div>
      <div class="form-group">
        <label class="form-label" for="pard-qg">Quốc gia</label>
        <input type="text" name="quoc_gia" id="pard-qg" class="form-control" value="Việt Nam">
      </div>
      <div class="form-group">
        <label class="form-label">Ảnh đại diện nghệ sĩ (JPG, PNG, WEBP, SVG)</label>
        <label class="upload-box">
          <input type="file" name="avatar_file" id="pard-avatar-input" accept=".jpg,.jpeg,.png,.webp,.svg">
          <div class="upload-box-preview" id="pard-avatar-prev" style="border-radius:50%;"><?= prism_icon('user', 18) ?></div>
          <div class="upload-box-info">
            <div class="upload-box-title" id="pard-avatar-label">Chọn ảnh đại diện nghệ sĩ</div>
            <div class="upload-box-sub">Tối đa 15 MB · Xem trước tức thì khi chọn ảnh</div>
          </div>
        </label>
      </div>
      <div class="form-group">
        <label class="form-label" for="pard-bio">Tiểu sử</label>
        <textarea name="tieu_su" id="pard-bio" class="form-control" rows="4" placeholder="Giới thiệu ngắn về nghệ sĩ hoặc nhóm nhạc..."></textarea>
      </div>
    </div>
    <div class="drawer-footer">
      <button type="button" class="btn btn-secondary" onclick="PRISMApp.closeDrawer('prov-artist-drawer')">Hủy bỏ</button>
      <button type="submit" class="btn btn-primary">Lưu hồ sơ</button>
    </div>
  </form>
</div>

<script data-pjax-run>
(function () {
  const PRISM_BASE = <?= json_encode(PRISM_BASE_URL) ?>;
  const IMG_PLACEHOLDER_SVG = <?= json_encode(prism_icon('image', 18)) ?>;
  const USER_PLACEHOLDER_SVG = <?= json_encode(prism_icon('user', 18)) ?>;
  const ARTIST_ITEMS = <?= json_encode($artistComboItems, JSON_UNESCAPED_UNICODE) ?>;
  const ALBUM_ITEMS = <?= json_encode($albumComboItems, JSON_UNESCAPED_UNICODE) ?>;
  const DEFAULT_YEAR = <?= (int)date('Y') ?>;
  const CAN_AUTO_OPEN_UPLOAD = <?= (!empty($allMyArtists) && $tab === 'songs') ? 'true' : 'false' ?>;

  let currentPreviewObjectUrl = null;

  function formatDurationBadge(sec) {
    const s = Math.max(0, Math.round(Number(sec) || 0));
    if (s <= 0) return 'Tự động khi chọn tệp âm thanh';
    const m = Math.floor(s / 60);
    const r = s % 60;
    return m + ':' + (r < 10 ? '0' + r : r) + ' (' + s + ' giây)';
  }

  function revokeAudioObjectUrl() {
    if (currentPreviewObjectUrl) {
      try { URL.revokeObjectURL(currentPreviewObjectUrl); } catch (e) {}
      currentPreviewObjectUrl = null;
    }
  }

  function initWorksPage() {
    if (!window.PRISMApp) return;

    const songAlbumCb = PRISMApp.mountCombobox({
      root: 'cb-song-album',
      items: ALBUM_ITEMS,
      allowEmpty: true,
      emptyLabel: '— Đĩa đơn —',
      emptyValue: '0',
    });

    const filterAlbumsForArtist = (artistId, preserveIfValid) => {
      if (!songAlbumCb) return;
      const aid = String(artistId || '');
      const filtered = aid ? ALBUM_ITEMS.filter((al) => String(al.artistId) === aid) : [];
      songAlbumCb.setOptions(filtered, !!preserveIfValid);
    };

    const songArtistCb = PRISMApp.mountCombobox({
      root: 'cb-song-artist',
      items: ARTIST_ITEMS,
      allowEmpty: false,
      onChange: (val) => filterAlbumsForArtist(val, false),
    });

    const albumArtistCb = PRISMApp.mountCombobox({
      root: 'cb-album-artist',
      items: ARTIST_ITEMS,
      allowEmpty: false,
    });

    // Audio file input -> instant metadata duration read + inline <audio controls> preview
    const audioInput = document.getElementById('psd-audio-input');
    const audioPreview = document.getElementById('psd-audio-preview');
    const audioPreviewWrap = document.getElementById('psd-audio-preview-wrap');
    const durHidden = document.getElementById('psd-dur-hidden');
    const durDisplay = document.getElementById('psd-dur-display');

    if (audioInput && audioInput.dataset.prismDurBound !== '1') {
      audioInput.dataset.prismDurBound = '1';
      audioInput.addEventListener('change', () => {
        const file = audioInput.files && audioInput.files[0];
        if (!file) return;
        revokeAudioObjectUrl();
        currentPreviewObjectUrl = URL.createObjectURL(file);
        if (durDisplay) durDisplay.value = 'Đang đọc thời lượng...';
        if (audioPreview && audioPreviewWrap) {
          audioPreview.src = currentPreviewObjectUrl;
          audioPreviewWrap.style.display = '';
          audioPreview.onloadedmetadata = () => {
            if (isFinite(audioPreview.duration) && audioPreview.duration > 0) {
              const secs = Math.max(1, Math.round(audioPreview.duration));
              if (durHidden) durHidden.value = String(secs);
              if (durDisplay) durDisplay.value = formatDurationBadge(secs);
            }
          };
        }
      });
    }

    // Strict client validation before submitting Song drawer
    const songForm = document.getElementById('prov-song-form');
    if (songForm && songForm.dataset.prismValBound !== '1') {
      songForm.dataset.prismValBound = '1';
      songForm.addEventListener('submit', (ev) => {
        const songId = parseInt(document.getElementById('psd-id')?.value || '0', 10);
        const artistId = parseInt(document.getElementById('psd-ns')?.value || '0', 10);
        if (!artistId) {
          ev.preventDefault();
          ev.stopImmediatePropagation();
          PRISMApp.toast('error', 'Vui lòng chọn Nghệ sĩ trong danh sách gợi ý.');
          return;
        }
        const hasAudioFile = audioInput && audioInput.files && audioInput.files.length > 0;
        if (songId === 0 && !hasAudioFile) {
          ev.preventDefault();
          ev.stopImmediatePropagation();
          PRISMApp.toast('error', 'Vui lòng tải lên tệp âm thanh (.mp3, .wav, .ogg, .m4a) cho bài hát mới.');
          return;
        }
      });
    }

    // Strict client validation for Album drawer artist selection
    const albumForm = document.getElementById('prov-album-form');
    if (albumForm && albumForm.dataset.prismValBound !== '1') {
      albumForm.dataset.prismValBound = '1';
      albumForm.addEventListener('submit', (ev) => {
        const artistId = parseInt(document.getElementById('pald-ns')?.value || '0', 10);
        if (!artistId) {
          ev.preventDefault();
          ev.stopImmediatePropagation();
          PRISMApp.toast('error', 'Vui lòng chọn Nghệ sĩ cho album.');
        }
      });
    }

    window.openProvSongDrawer = function (song) {
      revokeAudioObjectUrl();
      if (audioInput) audioInput.value = '';
      const coverInput = document.getElementById('psd-cover-input');
      if (coverInput) coverInput.value = '';
      const coverPrev = document.getElementById('psd-cover-prev');

      if (!song) {
        document.getElementById('psd-kicker').textContent = 'Đăng tải tác phẩm';
        document.getElementById('psd-title').textContent = 'Đăng tải bài hát mới';
        document.getElementById('psd-submit').textContent = 'Gửi bài hát chờ duyệt';
        document.getElementById('psd-id').value = '0';
        document.getElementById('psd-ten').value = '';
        if (durHidden) durHidden.value = '0';
        if (durDisplay) durDisplay.value = 'Tự động khi chọn tệp âm thanh';
        document.getElementById('psd-lyrics').value = '';
        document.getElementById('psd-audio-field-label').textContent = 'Tệp âm thanh (.mp3 / .wav / .ogg / .m4a) *';
        document.getElementById('psd-audio-label').textContent = 'Chọn tệp âm thanh từ máy tính';
        document.getElementById('psd-audio-sub').textContent = 'Bắt buộc với bài mới · Tối đa 20 MB · Tự đọc thời lượng chuẩn';
        if (audioPreview) { audioPreview.pause(); audioPreview.removeAttribute('src'); }
        if (audioPreviewWrap) audioPreviewWrap.style.display = 'none';
        document.getElementById('psd-cover-label').textContent = 'Chọn ảnh bìa tác phẩm';
        if (coverPrev) coverPrev.innerHTML = IMG_PLACEHOLDER_SVG;
        if (songArtistCb && ARTIST_ITEMS.length > 0) {
          songArtistCb.setValue(ARTIST_ITEMS[0].value, true);
          filterAlbumsForArtist(ARTIST_ITEMS[0].value, false);
        }
      } else {
        document.getElementById('psd-kicker').textContent = 'Chỉnh sửa tác phẩm';
        document.getElementById('psd-title').textContent = 'Cập nhật: ' + song.ten_bai_hat;
        document.getElementById('psd-submit').textContent = song.trang_thai === 'tu_choi' ? 'Lưu và gửi duyệt lại' : 'Lưu thay đổi';
        document.getElementById('psd-id').value = String(song.ma_bai_hat);
        document.getElementById('psd-ten').value = song.ten_bai_hat || '';
        document.getElementById('psd-tl').value = String(song.ma_the_loai);
        if (songArtistCb) {
          songArtistCb.setValue(String(song.ma_nghe_si), true);
          filterAlbumsForArtist(String(song.ma_nghe_si), false);
        }
        if (songAlbumCb) {
          songAlbumCb.setValue(String(song.ma_album || 0), true);
        }
        const secs = Math.max(1, parseInt(song.thoi_luong_giay || 0, 10));
        if (durHidden) durHidden.value = String(secs);
        if (durDisplay) durDisplay.value = formatDurationBadge(secs);
        document.getElementById('psd-lyrics').value = song.loi_bai_hat || '';
        document.getElementById('psd-audio-field-label').textContent = 'Thay tệp âm thanh mới (tùy chọn)';
        document.getElementById('psd-audio-label').textContent = 'Giữ tệp hiện tại hoặc chọn tệp mới để thay thế';
        document.getElementById('psd-audio-sub').textContent = 'Để trống nếu giữ nguyên tệp cũ · Tối đa 20 MB';
        if (audioPreview && audioPreviewWrap && song.audio_preview_url) {
          audioPreview.src = song.audio_preview_url;
          audioPreviewWrap.style.display = '';
        } else if (audioPreviewWrap) {
          audioPreviewWrap.style.display = 'none';
        }
        document.getElementById('psd-cover-label').textContent = 'Giữ ảnh bìa cũ hoặc chọn ảnh mới';
        if (coverPrev) {
          if (song.url_anh_bia) {
            const imgUrl = song.url_anh_bia.startsWith('http') ? song.url_anh_bia : PRISM_BASE + '/' + song.url_anh_bia.replace(/^\/+/, '');
            coverPrev.innerHTML = '<img src="' + imgUrl + '" alt="Cover">';
          } else {
            coverPrev.innerHTML = IMG_PLACEHOLDER_SVG;
          }
        }
      }
      PRISMApp.openDrawer('prov-song-drawer');
    };

    window.openProvAlbumDrawer = function (al) {
      const alCoverInput = document.getElementById('pald-cover-input');
      const alCoverPrev = document.getElementById('pald-cover-prev');
      const alCoverLabel = document.getElementById('pald-cover-label');
      if (alCoverInput) alCoverInput.value = '';
      if (!al) {
        document.getElementById('pald-kicker').textContent = 'Tạo album';
        document.getElementById('pald-title').textContent = 'Tạo Album mới';
        document.getElementById('pald-id').value = '0';
        document.getElementById('pald-ten').value = '';
        document.getElementById('pald-nam').value = String(DEFAULT_YEAR);
        if (alCoverLabel) alCoverLabel.textContent = 'Chọn ảnh bìa album';
        if (alCoverPrev) alCoverPrev.innerHTML = IMG_PLACEHOLDER_SVG;
        if (albumArtistCb && ARTIST_ITEMS.length > 0) {
          albumArtistCb.setValue(ARTIST_ITEMS[0].value, true);
        }
      } else {
        document.getElementById('pald-kicker').textContent = 'Chỉnh sửa album';
        document.getElementById('pald-title').textContent = 'Cập nhật: ' + al.ten_album;
        document.getElementById('pald-id').value = String(al.ma_album);
        document.getElementById('pald-ten').value = al.ten_album || '';
        document.getElementById('pald-tl').value = String(al.ma_the_loai);
        document.getElementById('pald-nam').value = String(al.nam_phat_hanh || DEFAULT_YEAR);
        if (alCoverLabel) alCoverLabel.textContent = 'Giữ ảnh bìa cũ hoặc chọn ảnh mới';
        if (alCoverPrev) {
          if (al.url_anh_bia) {
            const imgUrl = al.url_anh_bia.startsWith('http') ? al.url_anh_bia : PRISM_BASE + '/' + al.url_anh_bia.replace(/^\/+/, '');
            alCoverPrev.innerHTML = '<img src="' + imgUrl + '" alt="Album cover">';
          } else {
            alCoverPrev.innerHTML = IMG_PLACEHOLDER_SVG;
          }
        }
        if (albumArtistCb) {
          albumArtistCb.setValue(String(al.ma_nghe_si), true);
        }
      }
      PRISMApp.openDrawer('prov-album-drawer');
    };

    window.openProvArtistDrawer = function (ar) {
      const arAvatarInput = document.getElementById('pard-avatar-input');
      const arAvatarPrev = document.getElementById('pard-avatar-prev');
      const arAvatarLabel = document.getElementById('pard-avatar-label');
      if (arAvatarInput) arAvatarInput.value = '';
      if (!ar) {
        document.getElementById('pard-kicker').textContent = 'Hồ sơ nghệ sĩ';
        document.getElementById('pard-title').textContent = 'Thêm Nghệ sĩ mới';
        document.getElementById('pard-id').value = '0';
        document.getElementById('pard-ten').value = '';
        document.getElementById('pard-qg').value = 'Việt Nam';
        document.getElementById('pard-bio').value = '';
        if (arAvatarLabel) arAvatarLabel.textContent = 'Chọn ảnh đại diện nghệ sĩ';
        if (arAvatarPrev) arAvatarPrev.innerHTML = USER_PLACEHOLDER_SVG;
      } else {
        document.getElementById('pard-kicker').textContent = 'Chỉnh sửa hồ sơ';
        document.getElementById('pard-title').textContent = 'Cập nhật: ' + ar.ten_nghe_si;
        document.getElementById('pard-id').value = String(ar.ma_nghe_si);
        document.getElementById('pard-ten').value = ar.ten_nghe_si || '';
        document.getElementById('pard-qg').value = ar.quoc_gia || 'Việt Nam';
        document.getElementById('pard-bio').value = ar.tieu_su || '';
        if (arAvatarLabel) arAvatarLabel.textContent = 'Giữ ảnh đại diện cũ hoặc chọn ảnh mới';
        if (arAvatarPrev) {
          if (ar.url_anh) {
            const imgUrl = ar.url_anh.startsWith('http') ? ar.url_anh : PRISM_BASE + '/' + ar.url_anh.replace(/^\/+/, '');
            arAvatarPrev.innerHTML = '<img src="' + imgUrl + '" alt="Artist avatar">';
          } else {
            arAvatarPrev.innerHTML = USER_PLACEHOLDER_SVG;
          }
        }
      }
      PRISMApp.openDrawer('prov-artist-drawer');
    };

    if (window.PRISMProviderPlayer && typeof window.PRISMProviderPlayer.syncRowButtons === 'function') {
      window.PRISMProviderPlayer.syncRowButtons();
    }

    const params = new URLSearchParams(window.location.search);
    if (params.get('open') === 'upload' && CAN_AUTO_OPEN_UPLOAD) {
      window.openProvSongDrawer(null);
    }
  }

  if (window.PRISMApp) initWorksPage();
  else document.addEventListener('DOMContentLoaded', initWorksPage, { once: true });
})();
</script>

<?php render_provider_footer(); ?>
