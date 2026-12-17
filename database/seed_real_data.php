<?php
declare(strict_types=1);

/**
 * PRISM Music — Real Large-Scale Production Dataset Seeder
 * ---------------------------------------------------------
 * Re-runnable CLI script that cleanly resets and populates `prism_subscription_db`
 * while preserving 100% of the 21-table MySQL schema and 6 performance indexes:
 *   - 500 users (1 Admin, 4 Providers, 6 Demo Customers, 489 realistic Customers)
 *   - 5 Genres, 12 Artists, 9 Albums, 37 real MP3 songs (35 da_duyet, 2 cho_duyet)
 *   - 37 real UTF-8 lyrics loaded from assets/lyrics/*.txt + real MPEG durations
 *   - ~600 transactions & invoices (growth from 06/2026 to 11/2026, healthy profit)
 *   - 11,500 real weighted listens in lich_su_nghe synced 100% to bai_hat.luot_nghe
 *   - 12 copyright royalty statements (2026-09, 2026-10, 2026-11) matched 100% to lich_su_nghe
 *   - 60 playlists, ~900 favorites, realistic role-scoped notifications
 *
 * Usage: php database/seed_real_data.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo 'This seeder must be executed from CLI: php database/seed_real_data.php';
    exit(1);
}

set_time_limit(0);
ini_set('memory_limit', '512M');

require_once dirname(__DIR__) . '/config/app.php';

mt_srand(20261201);

$pdo = db();
$startTime = microtime(true);

echo "=================================================================\n";
echo " PRISM REAL DATASET SEEDER (prism_subscription_db — 21 tables)\n";
echo "=================================================================\n";

/**
 * Read real MP3 duration in seconds from MPEG frame header + Xing/Info/VBRI VBR tags.
 * Falls back cleanly to deterministic 180-270s if file uses exotic framing.
 */
function read_mp3_duration_seconds(string $absPath): int
{
    $fallback = static fn(string $p): int => 180 + (abs(crc32(basename($p))) % 91);

    if (!is_file($absPath)) {
        return $fallback($absPath);
    }
    $fileSize = (int)filesize($absPath);
    if ($fileSize < 1024) {
        return $fallback($absPath);
    }

    $fp = fopen($absPath, 'rb');
    if (!$fp) {
        return $fallback($absPath);
    }

    $id3v2Size = 0;
    $head10 = fread($fp, 10);
    if ($head10 !== false && strlen($head10) === 10 && substr($head10, 0, 3) === 'ID3') {
        $flags = ord($head10[5]);
        $size = ((ord($head10[6]) & 0x7F) << 21)
            | ((ord($head10[7]) & 0x7F) << 14)
            | ((ord($head10[8]) & 0x7F) << 7)
            | (ord($head10[9]) & 0x7F);
        $id3v2Size = 10 + $size + (($flags & 0x10) ? 10 : 0);
    }

    // Check trailing ID3v1 tag (128 bytes)
    $id3v1Size = 0;
    if ($fileSize > 128) {
        fseek($fp, -128, SEEK_END);
        if (fread($fp, 3) === 'TAG') {
            $id3v1Size = 128;
        }
    }

    // Read scan window starting at ID3v2 end
    fseek($fp, $id3v2Size, SEEK_SET);
    $buf = fread($fp, min(131072, max(0, $fileSize - $id3v2Size)));
    fclose($fp);

    if ($buf === false || strlen($buf) < 64) {
        return $fallback($absPath);
    }

    // Bitrate tables (kbps)
    $bitratesMpeg1L3 = [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 0];
    $bitratesMpeg2L3 = [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160, 0];
    $bitratesMpeg1L2 = [0, 32, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 384, 0];
    $bitratesMpeg1L1 = [0, 32, 64, 96, 128, 160, 192, 224, 256, 288, 320, 352, 384, 416, 448, 0];

    $sampleRates = [
        3 => [44100, 48000, 32000], // MPEG 1
        2 => [22050, 24000, 16000], // MPEG 2
        0 => [11025, 12000, 8000],  // MPEG 2.5
    ];

    $len = strlen($buf);
    for ($i = 0; $i < $len - 40; $i++) {
        $b0 = ord($buf[$i]);
        if ($b0 !== 0xFF) {
            continue;
        }
        $b1 = ord($buf[$i + 1]);
        if (($b1 & 0xE0) !== 0xE0) {
            continue;
        }

        $ver = ($b1 >> 3) & 0x03;
        $layer = ($b1 >> 1) & 0x03;
        if ($ver === 1 || $layer === 0) {
            continue;
        }

        $b2 = ord($buf[$i + 2]);
        $brIdx = ($b2 >> 4) & 0x0F;
        $srIdx = ($b2 >> 2) & 0x03;
        $pad = ($b2 >> 1) & 0x01;
        if ($brIdx === 0 || $brIdx === 15 || $srIdx === 3) {
            continue;
        }

        $sr = $sampleRates[$ver][$srIdx] ?? 0;
        if ($sr <= 0) {
            continue;
        }

        if ($layer === 1) {
            $br = ($ver === 3) ? $bitratesMpeg1L3[$brIdx] : $bitratesMpeg2L3[$brIdx];
            $spf = ($ver === 3) ? 1152 : 576;
            $frameLen = (int)floor((($ver === 3 ? 144000 : 72000) * $br) / $sr) + $pad;
        } elseif ($layer === 2) {
            $br = ($ver === 3) ? $bitratesMpeg1L2[$brIdx] : $bitratesMpeg2L3[$brIdx];
            $spf = 1152;
            $frameLen = (int)floor((144000 * $br) / $sr) + $pad;
        } else {
            $br = $bitratesMpeg1L1[$brIdx];
            $spf = 384;
            $frameLen = ((int)floor((12000 * $br) / $sr) + $pad) * 4;
        }

        if ($br <= 0 || $frameLen < 24) {
            continue;
        }

        // Verify next frame sync if inside buffer
        $nextPos = $i + $frameLen;
        if ($nextPos + 2 < $len) {
            if (ord($buf[$nextPos]) !== 0xFF || (ord($buf[$nextPos + 1]) & 0xE0) !== 0xE0) {
                continue;
            }
        }

        $b3 = ord($buf[$i + 3]);
        $chanMode = ($b3 >> 6) & 0x03;
        $isMono = ($chanMode === 3);

        // 1) Check Xing / Info VBR header inside frame
        $sideInfo = ($ver === 3) ? ($isMono ? 17 : 32) : ($isMono ? 9 : 17);
        $xingPos = $i + 4 + $sideInfo;
        if ($xingPos + 12 < $len) {
            $tag = substr($buf, $xingPos, 4);
            if ($tag === 'Xing' || $tag === 'Info') {
                $xFlags = unpack('N', substr($buf, $xingPos + 4, 4))[1];
                if (($xFlags & 0x01) !== 0) {
                    $frames = unpack('N', substr($buf, $xingPos + 8, 4))[1];
                    $dur = (int)round(($frames * $spf) / $sr);
                    if ($dur >= 60 && $dur <= 900) {
                        return $dur;
                    }
                }
            }
        }

        // 2) Check VBRI header
        $vbriPos = $i + 36;
        if ($vbriPos + 18 < $len && substr($buf, $vbriPos, 4) === 'VBRI') {
            $frames = unpack('N', substr($buf, $vbriPos + 14, 4))[1];
            $dur = (int)round(($frames * $spf) / $sr);
            if ($dur >= 60 && $dur <= 900) {
                return $dur;
            }
        }

        // 3) CBR calculation from total audio bytes
        $audioBytes = max(0, $fileSize - $id3v2Size - $i - $id3v1Size);
        $dur = (int)round(($audioBytes * 8) / ($br * 1000));
        if ($dur >= 60 && $dur <= 900) {
            return $dur;
        }
    }

    return $fallback($absPath);
}

/**
 * Load clean UTF-8 lyrics from assets/lyrics/<stem>.txt
 */
function load_lyric_text(string $stem): string
{
    $path = PRISM_ROOT . '/assets/lyrics/' . $stem . '.txt';
    if (!is_file($path)) {
        throw new RuntimeException("Missing lyric file: {$path}");
    }
    $raw = file_get_contents($path);
    if ($raw === false) {
        throw new RuntimeException("Cannot read lyric file: {$path}");
    }
    // Strip UTF-8 BOM if present
    if (str_starts_with($raw, "\xEF\xBB\xBF")) {
        $raw = substr($raw, 3);
    }
    $raw = str_replace(["\r\n", "\r"], "\n", $raw);
    return trim($raw);
}

/**
 * Fast multi-row batch insert helper.
 */
function batch_insert(PDO $pdo, string $table, array $columns, array $rows, int $chunkSize = 400): void
{
    if (empty($rows)) {
        return;
    }
    $colSql = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $columns));
    $rowPlaceholder = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';

    foreach (array_chunk($rows, $chunkSize) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), $rowPlaceholder));
        $sql = "INSERT INTO `{$table}` ({$colSql}) VALUES {$placeholders}";
        $flat = [];
        foreach ($chunk as $r) {
            foreach ($r as $val) {
                $flat[] = $val;
            }
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($flat);
    }
}

/**
 * Pick an element from weighted associative array [key => weight].
 */
function pick_weighted(array $weights): int|string
{
    $total = array_sum($weights);
    $r = mt_rand(1, (int)$total);
    $acc = 0;
    foreach ($weights as $k => $w) {
        $acc += (int)$w;
        if ($r <= $acc) {
            return $k;
        }
    }
    return array_key_first($weights);
}

// =============================================================================
// 0. TRUNCATE ALL 21 TABLES CLEANLY & VERIFY 6 INDEXES
// =============================================================================
// Ensure theo_doi_nghe_si table exists
$pdo->exec("
CREATE TABLE IF NOT EXISTS theo_doi_nghe_si (
    ma_nguoi_dung INT NOT NULL,
    ma_nghe_si INT NOT NULL,
    ngay_theo_doi DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (ma_nguoi_dung, ma_nghe_si),
    INDEX idx_tdns_nghe_si (ma_nghe_si),
    CONSTRAINT fk_tdns_nguoi_dung FOREIGN KEY (ma_nguoi_dung) REFERENCES nguoi_dung(ma_nguoi_dung) ON DELETE CASCADE,
    CONSTRAINT fk_tdns_nghe_si FOREIGN KEY (ma_nghe_si) REFERENCES nghe_si(ma_nghe_si) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

echo "[1/9] Truncating all tables cleanly...\n";
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
$allTables = [
    'chi_phi_ban_quyen', 'hop_dong_ban_quyen', 'cau_hinh_he_thong',
    'theo_doi_nghe_si', 'lich_su_nghe', 'yeu_thich', 'bai_trong_playlist', 'danh_sach_phat',
    'bai_hat', 'album', 'nghe_si', 'the_loai',
    'thong_bao', 'thanh_vien_gd', 'nhom_gia_dinh',
    'hoa_don', 'giao_dich', 'dang_ky', 'xac_minh_sv',
    'goi_dich_vu', 'nguoi_dung', 'vai_tro',
];
foreach ($allTables as $tbl) {
    $pdo->exec("TRUNCATE TABLE `{$tbl}`");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

// Ensure the 6 performance indexes exist
$perfIndexes = [
    ['lich_su_nghe', 'idx_lsn_thoi_gian', '`thoi_gian_nghe`'],
    ['lich_su_nghe', 'idx_lsn_bai_hat', '`ma_bai_hat`'],
    ['lich_su_nghe', 'idx_lsn_nguoi_dung', '`ma_nguoi_dung`'],
    ['giao_dich', 'idx_gd_thoi_gian', '`thoi_gian`'],
    ['dang_ky', 'idx_dk_tt_ket_thuc', '`trang_thai`, `ngay_ket_thuc`'],
    ['thong_bao', 'idx_tb_nd_dadoc', '`ma_nguoi_dung`, `da_doc`'],
];
foreach ($perfIndexes as [$tbl, $idx, $cols]) {
    $chk = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?");
    $chk->execute([$tbl, $idx]);
    if ((int)$chk->fetchColumn() === 0) {
        $pdo->exec("CREATE INDEX `{$idx}` ON `{$tbl}` ({$cols})");
    }
}

$pdo->beginTransaction();

try {
    // =========================================================================
    // 1. ROLES, SYSTEM CONFIG, SUBSCRIPTION PLANS & GENRES
    // =========================================================================
    echo "[2/9] Seeding roles, system config, plans, and 5 genres...\n";

    batch_insert($pdo, 'vai_tro', ['ma_vai_tro', 'ten_vai_tro', 'mo_ta'], [
        [1, 'khach_hang', 'Người dùng nghe nhạc và đăng ký gói dịch vụ'],
        [2, 'quan_tri_vien', 'Quản trị hệ thống, gói dịch vụ, duyệt nội dung & sinh viên'],
        [3, 'nha_cung_cap', 'Nhà cung cấp nội dung âm nhạc / Hãng đĩa / Đơn vị phân phối'],
    ]);

    batch_insert($pdo, 'cau_hinh_he_thong', ['khoa_cau_hinh', 'gia_tri', 'mo_ta'], [
        ['ten_website', 'PRISM Music', 'Tên hiển thị của hệ thống trên giao diện và hóa đơn'],
        ['thue_vat_phan_tram', '0', 'Tỷ lệ phần trăm thuế giá trị gia tăng (VAT) áp dụng khi thanh toán'],
        ['so_ngay_nhac_han', '3', 'Số ngày trước khi gói hết hạn để hệ thống gửi thông báo nhắc gia hạn'],
        ['email_ho_tro', 'support@prismmusic.vn', 'Email chăm sóc khách hàng và hỗ trợ kỹ thuật'],
    ]);

    batch_insert($pdo, 'goi_dich_vu', [
        'ma_goi', 'ten_goi', 'loai_goi', 'mo_ta', 'gia', 'don_vi_tien_te',
        'chu_ky', 'so_chu_ky', 'chat_luong', 'gioi_han_skip', 'co_quang_cao',
        'tai_ngoai_tuyen', 'so_thanh_vien_toi_da', 'yeu_cau_xac_minh',
        'so_thang_hieu_luc_xac_minh', 'trang_thai', 'ngay_tao',
    ], [
        [1, 'Miễn phí', 'mien_phi', 'Nghe tiêu chuẩn 128 kbps · Có quảng cáo âm thanh sau mỗi 3 bài · Không hỗ trợ tải ngoại tuyến.', 0.00, 'VND', 'vinh_vien', 1, 128, null, 1, 0, 1, 0, null, 'dang_ban', '2026-06-01 08:00:00'],
        [2, 'Cao Cấp', 'cao_cap', 'Âm thanh chất lượng cao 320kbps, không quảng cáo, tải nhạc ngoại tuyến và chuyển bài không giới hạn.', 59000.00, 'VND', 'thang', 1, 320, null, 0, 1, 1, 0, null, 'dang_ban', '2026-06-01 08:00:00'],
        [3, 'Gia đình', 'gia_dinh', 'Đầy đủ quyền lợi Cao Cấp cho tối đa 6 tài khoản độc lập cùng chung một hóa đơn tiết kiệm.', 99000.00, 'VND', 'thang', 1, 320, null, 0, 1, 6, 0, null, 'dang_ban', '2026-06-01 08:00:00'],
        [4, 'Sinh viên', 'sinh_vien', 'Ưu đãi dành riêng cho sinh viên với đầy đủ quyền lợi Cao Cấp 320kbps sau khi xác minh thẻ sinh viên.', 29000.00, 'VND', 'thang', 1, 320, null, 0, 1, 1, 1, 12, 'dang_ban', '2026-06-01 08:00:00'],
        [5, 'Cao Cấp 1 Năm', 'cao_cap', 'Tiết kiệm gần 2 tháng phí so với trả theo tháng. Trọn bộ quyền lợi Cao Cấp 320kbps suốt 12 tháng.', 590000.00, 'VND', 'nam', 1, 320, null, 0, 1, 1, 0, null, 'dang_ban', '2026-06-01 08:00:00'],
    ]);

    batch_insert($pdo, 'the_loai', ['ma_the_loai', 'ten_the_loai', 'mo_ta'], [
        [1, 'Rap / Hip-hop', 'Hip-hop, Rap Việt hiện đại & underground giàu cá tính, flow sắc nét'],
        [2, 'V-Pop', 'Nhạc trẻ Việt Nam hiện đại, giai điệu bắt tai và giàu cảm xúc'],
        [3, 'R&B / Soul', 'Âm sắc R&B đương đại mượt mà, tinh tế và giàu chiều sâu'],
        [4, 'US-UK Pop', 'Các bản hit Pop/Synth-pop quốc tế hàng đầu từ Âu Mỹ'],
        [5, 'K-Pop', 'Âm nhạc Hàn Quốc bùng nổ năng lượng và sáng tạo'],
    ]);

    // =========================================================================
    // 2. 500 USERS (1 ADMIN, 4 PROVIDERS, 6 DEMO CUSTOMERS, 489 BULK CUSTOMERS)
    // =========================================================================
    echo "[3/9] Generating 500 users (bcrypt passwords >= 8 chars)...\n";

    $hashAdmin = password_hash('Admin2026', PASSWORD_BCRYPT, ['cost' => 10]);
    $hashProvider = password_hash('Provider2026', PASSWORD_BCRYPT, ['cost' => 10]);
    $hashCustomer = password_hash('Prism2026', PASSWORD_BCRYPT, ['cost' => 10]);

    $userRows = [
        // 1 Admin
        [1, 2, 'admin', 'Quản trị viên PRISM', 'admin@prismmusic.vn', '0901000001', null, $hashAdmin, '1994-05-12', 'hoat_dong', '2026-06-01 08:00:00'],
        // 4 Providers
        [2, 3, 'provider1', 'Saigon Rap Collective', 'provider1@prismmusic.vn', '0902000001', null, $hashProvider, '2019-06-15', 'hoat_dong', '2026-06-01 08:15:00'],
        [3, 3, 'provider2', 'V-Pop Prime Entertainment', 'provider2@prismmusic.vn', '0902000002', null, $hashProvider, '2017-09-20', 'hoat_dong', '2026-06-01 08:20:00'],
        [4, 3, 'provider3', 'Global Pulse Distribution', 'provider3@prismmusic.vn', '0902000003', null, $hashProvider, '2015-03-10', 'hoat_dong', '2026-06-01 08:25:00'],
        [5, 3, 'provider4', 'Seoul Wave Records', 'provider4@prismmusic.vn', '0902000004', null, $hashProvider, '2018-11-08', 'hoat_dong', '2026-06-01 08:30:00'],
        // 6 Demo Customers
        [6, 1, 'khach_free', 'Nguyễn Minh Anh', 'free@prismmusic.vn', '0911000006', null, $hashCustomer, '2002-03-15', 'hoat_dong', '2026-07-03 09:20:00'],
        [7, 1, 'khach_vip', 'Trần Quốc Tuấn', 'vip@prismmusic.vn', '0911000007', null, $hashCustomer, '1998-07-22', 'hoat_dong', '2026-07-02 14:10:00'],
        [8, 1, 'khach_giadinh', 'Võ Đức Thành', 'giadinh@prismmusic.vn', '0911000008', null, $hashCustomer, '1991-01-19', 'hoat_dong', '2026-07-05 19:05:00'],
        [9, 1, 'khach_sinhvien', 'Phạm Hoàng Nam', 'sinhvien@prismmusic.vn', '0911000009', null, $hashCustomer, '2005-06-08', 'hoat_dong', '2026-10-18 11:30:00'],
        [10, 1, 'khach_saphan', 'Lê Thị Hương', 'saphan@prismmusic.vn', '0911000010', null, $hashCustomer, '1999-09-10', 'hoat_dong', '2026-07-04 16:40:00'],
        [11, 1, 'nagi_ahihi', 'Nagi ahihi', 'nagi@prismmusic.vn', '0911000011', null, $hashCustomer, '2003-11-24', 'hoat_dong', '2026-07-10 20:15:00'],
    ];

    $hoList = ['Nguyễn', 'Trần', 'Lê', 'Phạm', 'Hoàng', 'Huỳnh', 'Phan', 'Vũ', 'Võ', 'Đặng', 'Bùi', 'Đỗ', 'Hồ', 'Ngô', 'Dương', 'Lý', 'Trương', 'Đinh', 'Lâm', 'Mai', 'Tô', 'Cao', 'Châu', 'Lương'];
    $demNam = ['Minh', 'Quốc', 'Gia', 'Đức', 'Hoàng', 'Thanh', 'Tuấn', 'Bảo', 'Hữu', 'Anh', 'Nhật', 'Trung', 'Khánh', 'Thiên', 'Phúc'];
    $tenNam = ['Khang', 'Kiệt', 'Huy', 'Long', 'Duy', 'Phát', 'Thịnh', 'Khoa', 'Tài', 'Đạt', 'Sơn', 'Nam', 'Quân', 'Vinh', 'Hải', 'Tùng', 'Bình', 'Phong', 'Trí', 'Hùng'];
    $demNu = ['Thị', 'Ngọc', 'Thùy', 'Khánh', 'Phương', 'Minh', 'Hoài', 'Thanh', 'Bảo', 'Gia', 'Yến', 'Thu', 'Hồng', 'Kim', 'Mỹ'];
    $tenNu = ['Linh', 'Vy', 'Anh', 'Nhi', 'Thảo', 'Hương', 'Trâm', 'Hân', 'My', 'Ngân', 'Trang', 'Uyên', 'Quyên', 'Châu', 'Tiên', 'Hà', 'Chi', 'Thư', 'Duyên', 'Nhung'];

    $nickPrefixes = [
        'nagi', 'minh', 'khanhvy', 'bo', 'duy.kiet', 'meo', 'huy', 'linh', 'khang', 'tun',
        'bap', 'ken', 'vyvy', 'tuan', 'nhi', 'kiet', 'milo', 'pika', 'sun', 'leo',
        'zin', 'khoa', 'gau', 'cua', 'mimi', 'ty', 'bin', 'su', 'na', 'cam',
        'den', 'sao', 'gio', 'may', 'tra', 'boba', 'choco', 'mochi', 'matcha', 'latte',
        'kai', 'ryo', 'hana', 'yuna', 'ren', 'sora', 'yuki', 'mika', 'taki', 'kuro',
        'nam', 'phong', 'dat', 'thao', 'ngan', 'tram', 'quynh', 'phuc', 'hoang', 'bao',
    ];
    $nickSuffixes = [
        '.chill', '.lofi', '99', '_rapviet', '05', '.nghe.nhac', '_mtpfan', '.dinh', '.gdragon', '.vibe',
        '_beat', '.music', '2004', '_indie', '.night', '03', '_soul', '.pop', '2k2', '_flow',
        '.wave', '_rnb', '01', '.fm', '_tune', '.mood', '98', '_vinyl', '.tape', '_sound',
        '.echo', '_prism', '06', '.loop', '_vpop', '.kpop', '_uk', '02', '.jam', '_drop',
    ];

    $seedNicknames = [
        'nagi.chill', 'minh.lofi', 'khanhvy99', 'bo_rapviet', 'duy.kiet05',
        'meo.nghe.nhac', 'huy_mtpfan', 'linh.dinh', 'khang.gdragon', 'tun.vibe',
        'bap.rnb', 'vyvy_pop', 'khoa_obito', 'tram.chill', 'milo_lofi',
        'kai.afterhours', 'mochi.music', 'bin_hieuthuhai', 'hana.kpop', 'duy_soobin',
    ];

    // Signup month distribution for 489 users (organic upward ramp from 07/2026 to 11/2026 + early 01/12/2026)
    $signupMonthWeights = [
        '2026-07' => 68,
        '2026-08' => 84,
        '2026-09' => 98,
        '2026-10' => 112,
        '2026-11' => 123,
        '2026-12' => 4,
    ]; // sum = 489

    $signupDates = [];
    foreach ($signupMonthWeights as $ym => $cnt) {
        $daysInMonth = ($ym === '2026-12') ? 1 : (int)date('t', strtotime($ym . '-01'));
        for ($i = 0; $i < $cnt; $i++) {
            $day = mt_rand(1, $daysInMonth);
            $h = ($ym === '2026-12') ? mt_rand(1, 9) : mt_rand(7, 23);
            $m = mt_rand(0, 59);
            $s = mt_rand(0, 59);
            $signupDates[] = sprintf('%s-%02d %02d:%02d:%02d', $ym, $day, $h, $m, $s);
        }
    }
    // Shuffle deterministically so Paid & Free users are evenly distributed across 07/2026 -> 11/2026
    shuffle($signupDates);

    $usedUsernames = [];
    foreach ($userRows as $ur) {
        $usedUsernames[$ur[2]] = true;
    }

    $userCreatedAt = [];
    foreach ($userRows as $ur) {
        $userCreatedAt[$ur[0]] = $ur[10];
    }

    // Reserve 6 locked Free accounts (picked later from tail Free IDs)
    $lockedUserIds = [492, 494, 495, 497, 498, 500];

    $nickIdx = 0;
    for ($uid = 12; $uid <= 500; $uid++) {
        $idx = $uid - 12;
        $isNickname = ($idx % 5 === 1 || $idx % 5 === 3); // ~40% nicknames, ~60% Vietnamese full names

        if ($isNickname) {
            if ($nickIdx < count($seedNicknames)) {
                $displayName = $seedNicknames[$nickIdx++];
            } else {
                $p = $nickPrefixes[($uid * 7 + mt_rand(0, 11)) % count($nickPrefixes)];
                $sf = $nickSuffixes[($uid * 13 + mt_rand(0, 7)) % count($nickSuffixes)];
                $displayName = $p . $sf;
                if (mt_rand(1, 3) === 1) {
                    $displayName .= mt_rand(1, 99);
                }
            }
            $baseUname = strtolower(preg_replace('/[^a-z0-9_]/i', '_', $displayName));
            $baseUname = trim((string)preg_replace('/_+/', '_', $baseUname), '_');
            if ($baseUname === '') {
                $baseUname = 'user' . $uid;
            }
        } else {
            $isMale = (($uid + mt_rand(0, 1)) % 2 === 0);
            $ho = $hoList[mt_rand(0, count($hoList) - 1)];
            if ($isMale) {
                $dem = $demNam[mt_rand(0, count($demNam) - 1)];
                $ten = $tenNam[mt_rand(0, count($tenNam) - 1)];
            } else {
                $dem = $demNu[mt_rand(0, count($demNu) - 1)];
                $ten = $tenNu[mt_rand(0, count($tenNu) - 1)];
            }
            $displayName = "{$ho} {$dem} {$ten}";
            $slug = strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $ten . '_' . $ho) ?: ('khach_' . $uid));
            $baseUname = trim((string)preg_replace('/[^a-z0-9_]/', '', str_replace(' ', '_', $slug)), '_') ?: ('khach_' . $uid);
        }

        $uname = substr($baseUname, 0, 48);
        if (isset($usedUsernames[$uname])) {
            $uname = substr($baseUname, 0, 42) . '_' . $uid;
        }
        $usedUsernames[$uname] = true;

        $emailDomain = ($uid % 4 === 0) ? 'prismmail.vn' : (($uid % 3 === 0) ? 'gmail.com' : 'prismmusic.vn');
        $email = str_replace('_', '.', $uname) . '.' . $uid . '@' . $emailDomain;
        $phone = '09' . str_pad((string)(12000000 + $uid * 137), 8, '0', STR_PAD_LEFT);
        $dobYear = mt_rand(1992, 2006);
        $dob = sprintf('%04d-%02d-%02d', $dobYear, mt_rand(1, 12), mt_rand(1, 28));
        $status = in_array($uid, $lockedUserIds, true) ? 'bi_khoa' : 'hoat_dong';
        $created = $signupDates[$idx];

        $userRows[] = [$uid, 1, $uname, $displayName, $email, $phone, null, $hashCustomer, $dob, $status, $created];
        $userCreatedAt[$uid] = $created;
    }

    batch_insert($pdo, 'nguoi_dung', [
        'ma_nguoi_dung', 'ma_vai_tro', 'ten_dang_nhap', 'ho_ten', 'email',
        'so_dien_thoai', 'url_anh_dai_dien', 'mat_khau_bam', 'ngay_sinh', 'trang_thai', 'ngay_tao',
    ], $userRows);

    $userEmailMap = [];
    $userNameMap = [];
    foreach ($userRows as $ur) {
        $userEmailMap[$ur[0]] = $ur[4];
        $userNameMap[$ur[0]] = $ur[3];
    }

    // =========================================================================
    // 3. 4 COPYRIGHT CONTRACTS, 12 ARTISTS, 9 ALBUMS & 37 REAL MP3 SONGS
    // =========================================================================
    echo "[4/9] Scanning 37 MP3 files, 18 covers & 37 lyrics files...\n";

    $contracts = [
        [1, 2, 'HD-BQ-2026-001', 160.00, '2026-06-01', '2027-06-01', 'hieu_luc', 'Hợp đồng phân phối danh mục Rap / Hip-hop & R&B (Obito, MCK, tlinh, Dangrangto, Wxrdie). Đối soát cuối mỗi tháng.', '2026-06-01 09:00:00'],
        [2, 3, 'HD-BQ-2026-002', 180.00, '2026-07-01', '2026-12-22', 'hieu_luc', 'Hợp đồng bản quyền V-Pop & R&B (Sơn Tùng M-TP, SOOBIN, HIEUTHUHAI, J97). Sắp hết hạn trong 30 ngày — cần gia hạn sớm.', '2026-07-01 09:00:00'],
        [3, 4, 'HD-BQ-2026-003', 200.00, '2026-06-01', '2027-06-01', 'hieu_luc', 'Hợp đồng phân phối nhạc quốc tế US-UK Pop (The Weeknd, Justin Bieber) khu vực Việt Nam.', '2026-06-01 09:30:00'],
        [4, 5, 'HD-BQ-2026-004', 210.00, '2026-07-01', '2027-07-01', 'hieu_luc', 'Hợp đồng phân phối bản quyền K-Pop độc quyền danh mục G-DRAGON — Übermensch.', '2026-07-01 09:00:00'],
    ];
    batch_insert($pdo, 'hop_dong_ban_quyen', [
        'ma_hop_dong', 'ma_nha_cung_cap', 'so_hop_dong', 'don_gia_luot_nghe',
        'ngay_bat_dau', 'ngay_ket_thuc', 'trang_thai', 'ghi_chu', 'ngay_tao',
    ], $contracts);

    // 12 Artists mapped to 4 Providers
    $artistRows = [
        // NCC 1 (ma_nguoi_dung = 2)
        [1, 2, 'Obito', 'assets/covers/album_danh_doi.jpg', 'Rapper trẻ nổi bật của thế hệ mới Việt Nam với chất tự sự sâu sắc trong album Đánh Đổi.', 'Việt Nam', 'hoat_dong'],
        [2, 2, 'MCK', 'assets/covers/album_hvl.jpg', 'Nghệ sĩ Hip-hop đa sắc màu nổi bật với flow linh hoạt và tư duy sản xuất âm nhạc hiện đại.', 'Việt Nam', 'hoat_dong'],
        [3, 2, 'tlinh', 'assets/covers/album_ai.jpg', 'Ca sĩ - rapper thế hệ Gen Z mang màu sắc R&B, Pop và Hip-hop giàu cảm xúc qua album ái.', 'Việt Nam', 'hoat_dong'],
        [4, 2, 'Dangrangto', 'assets/covers/dangrangto_trai_tim_bang_bo.jpg', 'Rapper underground nổi bật với giai điệu bắt tai, mộc mạc và lời ca gần gũi.', 'Việt Nam', 'hoat_dong'],
        [5, 2, 'Wxrdie', 'assets/covers/album_the_wxrdies.jpg', 'Nghệ sĩ Hip-hop & Trap cá tính với album phòng thu THE WXRDIES.', 'Việt Nam', 'hoat_dong'],
        // NCC 2 (ma_nguoi_dung = 3)
        [6, 3, 'Sơn Tùng M-TP', 'assets/covers/sontung_noi_nay_co_anh.jpg', 'Biểu tượng V-Pop đương đại với hàng loạt bản hit tạo dấu ấn mạnh mẽ trong lòng khán giả.', 'Việt Nam', 'hoat_dong'],
        [7, 3, 'SOOBIN', 'assets/covers/album_bat_no_len.jpg', 'Ca sĩ - nhạc sĩ R&B hàng đầu Việt Nam với giọng hát nội lực và album Bật Nó Lên.', 'Việt Nam', 'hoat_dong'],
        [8, 3, 'HIEUTHUHAI', 'assets/covers/album_acpbdtdd.jpg', 'Rapper & nghệ sĩ giải trí được yêu thích nhất thế hệ mới với album Ai Cũng Phải Bắt Đầu Từ Đâu Đó.', 'Việt Nam', 'hoat_dong'],
        [9, 3, 'J97', 'assets/covers/j97_dom_dom.jpg', 'Ca sĩ - nhạc sĩ V-Pop nổi bật với chất liệu giai điệu ngũ cung kết hợp Pop hiện đại.', 'Việt Nam', 'hoat_dong'],
        // NCC 3 (ma_nguoi_dung = 4)
        [10, 4, 'The Weeknd', 'assets/covers/album_after_hours.jpg', 'Siêu sao R&B / Synth-pop toàn cầu chủ nhân kiệt tác After Hours và kỷ lục Blinding Lights.', 'Canada', 'hoat_dong'],
        [11, 4, 'Justin Bieber', 'assets/covers/album_purpose.jpg', 'Biểu tượng Pop quốc tế với hàng loạt bản hit đình đám từ album Purpose.', 'Canada', 'hoat_dong'],
        // NCC 4 (ma_nguoi_dung = 5)
        [12, 5, 'G-DRAGON', 'assets/covers/album_ubermensch.jpg', 'Biểu tượng âm nhạc và thời trang K-Pop trở lại bùng nổ cùng album phòng thu Übermensch.', 'Hàn Quốc', 'hoat_dong'],
    ];
    batch_insert($pdo, 'nghe_si', ['ma_nghe_si', 'ma_nguoi_dung', 'ten_nghe_si', 'url_anh', 'tieu_su', 'quoc_gia', 'trang_thai'], $artistRows);

    // 9 Albums
    $albumRows = [
        [1, 1, 1, 'Đánh Đổi', 'assets/covers/album_danh_doi.jpg', 2023, 'da_duyet'],
        [2, 2, 1, 'HVL', 'assets/covers/album_hvl.jpg', 2025, 'da_duyet'],
        [3, 3, 3, 'ái', 'assets/covers/album_ai.jpg', 2023, 'da_duyet'],
        [4, 5, 1, 'THE WXRDIES', 'assets/covers/album_the_wxrdies.jpg', 2024, 'da_duyet'],
        [5, 7, 3, 'Bật Nó Lên', 'assets/covers/album_bat_no_len.jpg', 2024, 'da_duyet'],
        [6, 8, 1, 'Ai Cũng Phải Bắt Đầu Từ Đâu Đó', 'assets/covers/album_acpbdtdd.jpg', 2023, 'da_duyet'],
        [7, 10, 4, 'After Hours', 'assets/covers/album_after_hours.jpg', 2020, 'da_duyet'],
        [8, 11, 4, 'Purpose', 'assets/covers/album_purpose.jpg', 2015, 'da_duyet'],
        [9, 12, 5, 'Übermensch', 'assets/covers/album_ubermensch.jpg', 2025, 'da_duyet'],
    ];
    batch_insert($pdo, 'album', ['ma_album', 'ma_nghe_si', 'ma_the_loai', 'ten_album', 'url_anh_bia', 'nam_phat_hanh', 'trang_thai'], $albumRows);

    // 37 Real Songs: [artistId, albumId|null, genreId, stem, title, coverFile, status, weight]
    $songSpecs = [
        // NCC 1 — Saigon Rap Collective
        [1, 1, 1, 'obito_danh_doi', 'Đánh Đổi', 'album_danh_doi.jpg', 'da_duyet', 58],
        [1, 1, 1, 'obito_sai_gon_oi', 'Sài Gòn Ơi', 'album_danh_doi.jpg', 'da_duyet', 48],
        [1, 1, 1, 'obito_tell_the_kids', 'Tell The Kids I Love Them', 'album_danh_doi.jpg', 'da_duyet', 44],

        [2, 2, 1, 'mck_mat_moi_tay_chan', 'Mắt Môi Tay Chân', 'album_hvl.jpg', 'da_duyet', 54],
        [2, 2, 1, 'mck_nguyen_van_muoi', 'Nguyễn Văn Mười', 'album_hvl.jpg', 'da_duyet', 38],
        [2, 2, 1, 'mck_xa_xoi', 'Xa Xôi', 'album_hvl.jpg', 'da_duyet', 36],

        [3, 3, 3, 'tlinh_neu_luc_do', 'nếu lúc đó', 'album_ai.jpg', 'da_duyet', 62],
        [3, 3, 3, 'tlinh_ghe_iu_dau', 'ghệ iu dấu của em ơi', 'album_ai.jpg', 'da_duyet', 42],
        [3, 3, 3, 'tlinh_nu_sieu_anh_hung', 'nữ siêu anh hùng', 'album_ai.jpg', 'da_duyet', 34],

        [4, null, 1, 'dangrangto_xuong_rong', 'Xương Rồng', 'dangrangto_trai_tim_bang_bo.jpg', 'da_duyet', 36],
        [4, null, 1, 'dangrangto_de_danh_cho_em', 'Để Dành Cho Em', 'dangrangto_de_danh_cho_em.jpg', 'da_duyet', 32],
        [4, null, 1, 'dangrangto_mot_ly', 'Một Ly', 'dangrangto_trai_tim_bang_bo.jpg', 'cho_duyet', 0],

        [5, 4, 1, 'wxrdie_tro_ve', 'Trở Về', 'album_the_wxrdies.jpg', 'da_duyet', 34],
        [5, 4, 1, 'wxrdie_lau_dai', 'Lâu Đài', 'album_the_wxrdies.jpg', 'da_duyet', 30],
        [5, 4, 1, 'wxrdie_lonely_stonie', 'Lonely Stonie', 'album_the_wxrdies.jpg', 'cho_duyet', 0],

        // NCC 2 — V-Pop Prime Entertainment
        [6, null, 2, 'sontung_noi_nay_co_anh', 'Nơi Này Có Anh', 'sontung_noi_nay_co_anh.jpg', 'da_duyet', 82],
        [6, null, 2, 'sontung_hay_trao_cho_anh', 'Hãy Trao Cho Anh', 'sontung_hay_trao_cho_anh.jpg', 'da_duyet', 76],
        [6, null, 2, 'sontung_lac_troi', 'Lạc Trôi', 'sontung_lac_troi.jpg', 'da_duyet', 68],
        [6, null, 2, 'sontung_come_my_way', 'Come My Way', 'sontung_come_my_way.jpg', 'da_duyet', 44],

        [7, 5, 3, 'soobin_gia_nhu', 'Giá Như', 'album_bat_no_len.jpg', 'da_duyet', 64],
        [7, 5, 3, 'soobin_dancing_in_the_dark', 'Dancing In The Dark', 'album_bat_no_len.jpg', 'da_duyet', 50],
        [7, 5, 3, 'soobin_ai_ma_biet_duoc', 'Ai Mà Biết Được', 'album_bat_no_len.jpg', 'da_duyet', 38],

        [8, 6, 1, 'hieuthuhai_khong_the_say', 'Không Thể Say', 'album_acpbdtdd.jpg', 'da_duyet', 72],
        [8, 6, 1, 'hieuthuhai_exit_sign', 'Exit Sign', 'album_acpbdtdd.jpg', 'da_duyet', 66],
        [8, 6, 1, 'hieuthuhai_khong_phai_gu', 'Không Phải Gu', 'album_acpbdtdd.jpg', 'da_duyet', 52],

        [9, null, 2, 'j97_dom_dom', 'Đom Đóm', 'j97_dom_dom.jpg', 'da_duyet', 46],
        [9, null, 2, 'j97_luu_nien', 'Lưu Niên', 'j97_luu_nien.jpg', 'da_duyet', 28],
        [9, null, 2, 'j97_sao_em_vo_tinh', 'Sao Em Vô Tình', 'j97_sao_em_vo_tinh.jpg', 'da_duyet', 30],

        // NCC 3 — Global Pulse Distribution
        [10, 7, 4, 'weeknd_blinding_lights', 'Blinding Lights', 'album_after_hours.jpg', 'da_duyet', 74],
        [10, 7, 4, 'weeknd_save_your_tears', 'Save Your Tears', 'album_after_hours.jpg', 'da_duyet', 60],
        [10, 7, 4, 'weeknd_in_your_eyes', 'In Your Eyes', 'album_after_hours.jpg', 'da_duyet', 40],

        [11, 8, 4, 'bieber_sorry', 'Sorry', 'album_purpose.jpg', 'da_duyet', 56],
        [11, 8, 4, 'bieber_love_yourself', 'Love Yourself', 'album_purpose.jpg', 'da_duyet', 54],
        [11, 8, 4, 'bieber_what_do_you_mean', 'What Do You Mean?', 'album_purpose.jpg', 'da_duyet', 42],

        // NCC 4 — Seoul Wave Records
        [12, 9, 5, 'gd_power', 'POWER', 'album_ubermensch.jpg', 'da_duyet', 70],
        [12, 9, 5, 'gd_home_sweet_home', 'HOME SWEET HOME', 'album_ubermensch.jpg', 'da_duyet', 64],
        [12, 9, 5, 'gd_too_bad', 'TOO BAD', 'album_ubermensch.jpg', 'da_duyet', 58],
    ];

    $songRows = [];
    $songDurations = [];
    $approvedSongWeights = [];
    $songId = 0;

    foreach ($songSpecs as $idx => [$arId, $alId, $gId, $stem, $title, $coverFile, $status, $weight]) {
        $songId++;
        $audioRel = "assets/audio/{$stem}.mp3";
        $audioAbs = PRISM_ROOT . '/' . $audioRel;
        $coverRel = "assets/covers/{$coverFile}";
        $coverAbs = PRISM_ROOT . '/' . $coverRel;

        if (!is_file($audioAbs)) {
            throw new RuntimeException("Missing MP3 asset: {$audioAbs}");
        }
        if (!is_file($coverAbs)) {
            throw new RuntimeException("Missing Cover asset: {$coverAbs}");
        }

        $durSec = read_mp3_duration_seconds($audioAbs);
        $lyrics = load_lyric_text($stem);
        $songDurations[$songId] = $durSec;

        if ($status === 'da_duyet') {
            $approvedSongWeights[$songId] = $weight;
            $createdDate = date('Y-m-d H:i:s', strtotime('2026-06-01 10:00:00') + ($idx * 43200));
            $approver = 1;
        } else {
            $createdDate = $stem === 'dangrangto_mot_ly' ? '2026-11-29 14:20:00' : '2026-11-30 10:45:00';
            $approver = null;
        }

        $songRows[] = [
            $songId, $arId, $alId, $gId, $title, $durSec,
            $audioRel, $audioRel, $coverRel, $lyrics,
            0, $status, $approver, null, $createdDate,
        ];
    }

    batch_insert($pdo, 'bai_hat', [
        'ma_bai_hat', 'ma_nghe_si', 'ma_album', 'ma_the_loai', 'ten_bai_hat',
        'thoi_luong_giay', 'url_mp3_128', 'url_mp3_320', 'url_anh_bia', 'loi_bai_hat',
        'luot_nghe', 'trang_thai', 'nguoi_duyet', 'ly_do_tu_choi', 'ngay_tao',
    ], $songRows);

    // =========================================================================
    // 4. PLANS, STUDENT VERIFICATIONS, FAMILY GROUPS, TRANSACTIONS & INVOICES
    // =========================================================================
    echo "[5/9] Generating subscriptions, family groups, student verifications, transactions & invoices...\n";

    // Partition 495 customers (IDs 6..500) to realistic streaming conversion (~23.4% = 116 paid subs):
    //   Family Owners (12): ID 8 + IDs 13..23  |  Family Members (28): IDs 11, 12 + IDs 24..49
    //   Student Paid (32): IDs 50..81 (all approved xac_minh_sv + active plan 4)
    //   Cao Cấp Monthly (64): ID 7 (vip), ID 10 (saphan), IDs 82..143
    //   Cao Cấp Annual (8): IDs 144..151  => Total active paid subs = 12 + 32 + 64 + 8 = 116 (23.4%)
    //   Free Only (351): ID 6 (free), ID 9 (sinhvien pending), IDs 152..500 (incl. 4 extra pending SV & 6 locked)
    $familyOwnerIds = array_merge([8], range(13, 23));        // 12 owners
    $familyMemberIds = array_merge([11, 12], range(24, 49));  // 28 members
    $studentActiveIds = range(50, 81);                        // 32 active students
    $pendingStudentIds = [9, 152, 153, 154, 155];             // 5 pending SV cards for Admin demo
    $vipMonthlyIds = array_merge([7, 10], range(82, 143));    // 64 monthly Cao Cấp
    $vipAnnualIds = range(144, 151);                          // 8 annual Cao Cấp 1 Năm
    $freeOnlyIds = array_merge([6, 9], range(152, 500));      // 351 Free accounts

    // 4a. Student Verifications (32 approved + 5 pending = 37 rows)
    $universities = [
        'Đại học Cần Thơ',
        'Đại học Bách Khoa - ĐHQG TP.HCM',
        'Đại học Công nghệ Thông tin - ĐHQG TP.HCM',
        'Đại học Kinh tế TP.HCM (UEH)',
        'Đại học Khoa học Tự nhiên - ĐHQG TP.HCM',
        'Đại học FPT Cần Thơ',
        'Đại học Ngoại thương (FTU)',
        'Đại học Sư phạm Kỹ thuật TP.HCM',
        'Đại học Tôn Đức Thắng',
        'Đại học Bách Khoa Hà Nội',
    ];

    $svRows = [];
    $svIdByUser = [];
    $svId = 0;

    foreach ($studentActiveIds as $i => $uid) {
        $svId++;
        $uni = $universities[$i % count($universities)];
        $mssv = ($i % 2 === 0)
            ? sprintf('B2%d%05d', mt_rand(1, 4), 10000 + $uid * 73)
            : sprintf('2252%04d', 1000 + $uid * 11);
        $createdTs = strtotime($userCreatedAt[$uid]);
        $submitTs = min(strtotime('2026-11-25 18:00:00'), $createdTs + mt_rand(3600, 86400 * 3));
        $approveTs = $submitTs + mt_rand(7200, 86400);
        $expDate = date('Y-m-d', strtotime('+1 year', $approveTs));

        $svRows[] = [
            $svId, $uid, $uni, $mssv, 'uploads/student_cards/sample_sv_card.svg',
            date('Y-m-d H:i:s', $submitTs), 'da_duyet', null, 1,
            date('Y-m-d H:i:s', $approveTs), $expDate,
        ];
        $svIdByUser[$uid] = $svId;
    }

    // 5 Pending Student Verification rows (with ID 9 Phạm Hoàng Nam — ĐH Cần Thơ — B2300001 first!)
    $pendingDetails = [
        [9, 'Đại học Cần Thơ', 'B2300001', '2026-11-29 15:20:00'],
        [152, 'Đại học FPT Cần Thơ', 'CE180412', '2026-11-29 19:45:00'],
        [153, 'Đại học Công nghệ Thông tin - ĐHQG TP.HCM', '23520814', '2026-11-30 09:10:00'],
        [154, 'Đại học Kinh tế TP.HCM (UEH)', '3123102495', '2026-11-30 14:35:00'],
        [155, 'Đại học Cần Thơ', 'B2205918', '2026-11-30 20:05:00'],
    ];
    foreach ($pendingDetails as [$uid, $uni, $mssv, $submitAt]) {
        $svId++;
        $svRows[] = [
            $svId, $uid, $uni, $mssv, 'uploads/student_cards/sample_sv_card.svg',
            $submitAt, 'cho_duyet', null, null, null, null,
        ];
    }
    batch_insert($pdo, 'xac_minh_sv', [
        'ma_xac_minh', 'ma_nguoi_dung', 'truong_hoc', 'ma_so_sv', 'url_the_sv',
        'ngay_nop', 'trang_thai', 'ly_do_tu_choi', 'nguoi_duyet', 'ngay_duyet', 'ngay_het_han',
    ], $svRows);

    // 4b. Subscriptions (dang_ky), Transactions (giao_dich), Invoices (hoa_don)
    $dkRows = [];
    $txRows = [];
    $hdRows = [];
    $dkId = 0;
    $txId = 0;
    $hdId = 0;

    $methods = ['the_ngan_hang', 'vi_dien_tu', 'qr_ngan_hang'];
    $todayStr = date('Y-m-d');
    $refEndDate = '2026-11-30';

    $addTxAndInvoice = static function (
        int $maDangKy,
        int $uid,
        float $amount,
        string $txType,
        string $txTime,
        ?string $method = null,
        string $txStatus = 'thanh_cong',
        ?int $origTxId = null
    ) use (&$txRows, &$hdRows, &$txId, &$hdId, $methods): int {
        $txId++;
        $m = $method ?? $methods[$txId % 3];
        $extPrefix = $txType === 'hoan_tien' ? 'PRISM-RF-' : 'PRISM-TX-';
        $extRef = $extPrefix . date('Ym', strtotime($txTime)) . '-' . str_pad((string)$txId, 4, '0', STR_PAD_LEFT);

        $txRows[] = [
            $txId, $maDangKy, $uid, $origTxId, $amount, 'VND', $m, $txType, $txStatus, $txTime, $extRef,
        ];

        if ($txType !== 'hoan_tien') {
            $hdId++;
            $invNo = 'HD-PRISM-' . date('Ym', strtotime($txTime)) . str_pad((string)$hdId, 4, '0', STR_PAD_LEFT);
            $invStatus = $txStatus === 'da_hoan_tien' ? 'da_hoan_tien' : 'da_xuat';
            $hdRows[] = [
                $hdId, $txId, $invNo, $amount, 0.00, $amount, $txTime, $invStatus,
            ];
        }
        return $txId;
    };

    // Helper: generate historical monthly cycles + 1 active cycle for a recurring subscriber
    $seedRecurringSubscriber = static function (
        int $uid,
        int $planId,
        float $price,
        ?int $maXacMinh,
        string $firstStartYmd,
        string $activeStartYmd,
        string $activeEndYmd,
        bool $includeUpgrade = false
    ) use (&$dkRows, &$dkId, $addTxAndInvoice): int {
        // Generate prior expired cycles stepping strictly month-by-month until the month before activeStartYmd
        $activeYm = substr($activeStartYmd, 0, 7);
        $cursor = strtotime($firstStartYmd);
        $cycleNum = 0;

        while (date('Y-m', $cursor) < $activeYm) {
            $nextMonthTs = strtotime('+1 month', $cursor);
            $cycleEndTs = (date('Y-m', $nextMonthTs) >= $activeYm) ? strtotime($activeStartYmd) : $nextMonthTs;
            $dkId++;
            $cycleNum++;
            $cStart = date('Y-m-d', $cursor);
            $cEnd = date('Y-m-d', $cycleEndTs);
            $cTime = $cStart . ' ' . sprintf('%02d:%02d:00', mt_rand(8, 22), mt_rand(0, 59));

            $usePlan = $planId;
            $usePrice = $price;
            $txType = ($cycleNum === 1) ? 'dang_ky_moi' : 'gia_han';

            // Optional realistic upgrade flow (Cao Cấp 59k -> Gia đình 99k)
            if ($includeUpgrade && $cycleNum === 1 && $planId === 3) {
                $usePlan = 2;
                $usePrice = 59000.00;
            } elseif ($includeUpgrade && $cycleNum === 2 && $planId === 3) {
                $txType = 'nang_cap';
            }

            $dkRows[] = [
                $dkId, $uid, $usePlan, $usePlan === 4 ? $maXacMinh : null,
                $cTime, $cStart, $cEnd, 'het_han', 1, null, $usePrice, null, null,
            ];
            $addTxAndInvoice($dkId, $uid, $usePrice, $txType, $cTime);
            $cursor = $nextMonthTs;
        }

        // Active current subscription cycle
        $dkId++;
        $aTime = $activeStartYmd . ' ' . sprintf('%02d:%02d:00', mt_rand(8, 22), mt_rand(0, 59));
        $txType = ($cycleNum === 0) ? 'dang_ky_moi' : (($includeUpgrade && $cycleNum === 1 && $planId === 3) ? 'nang_cap' : 'gia_han');
        $dkRows[] = [
            $dkId, $uid, $planId, $planId === 4 ? $maXacMinh : null,
            $aTime, $activeStartYmd, $activeEndYmd, 'dang_hoat_dong', 1, $activeEndYmd, $price, null, null,
        ];
        $addTxAndInvoice($dkId, $uid, $price, $txType, $aTime);
        return $dkId;
    };

    // 1) Demo VIP (ID 7): Cao Cấp monthly with ~20 days left from today
    $vipActiveStart = date('Y-m-d', strtotime('-10 days'));
    $vipActiveEnd = date('Y-m-d', strtotime('+20 days'));
    $seedRecurringSubscriber(7, 2, 59000.00, null, '2026-07-10', $vipActiveStart, $vipActiveEnd);

    // 2) Demo Sắp Hạn (ID 10): Cao Cấp monthly expiring in EXACTLY 2 days, auto_renew = 1
    $saphanActiveStart = date('Y-m-d', strtotime('-28 days'));
    $saphanActiveEnd = date('Y-m-d', strtotime('+2 days'));
    $seedRecurringSubscriber(10, 2, 59000.00, null, '2026-07-05', $saphanActiveStart, $saphanActiveEnd);

    // 3) Demo Family Owner (ID 8): Gia đình 99k/tháng
    $famOwnerDkMap = [];
    $famActiveStart = date('Y-m-d', strtotime('-8 days'));
    $famActiveEnd = date('Y-m-d', strtotime('+22 days'));
    $famOwnerDkMap[8] = $seedRecurringSubscriber(8, 3, 99000.00, null, '2026-07-15', $famActiveStart, $famActiveEnd, true);

    // 4) 11 Bulk Family Owners (IDs 13..23)
    foreach (range(13, 23) as $i => $uid) {
        $joinDay = substr($userCreatedAt[$uid], 0, 10);
        $daysAgo = mt_rand(2, 24);
        $aStart = date('Y-m-d', strtotime("-{$daysAgo} days"));
        $aEnd = date('Y-m-d', strtotime('+' . (30 - $daysAgo) . ' days'));
        $firstStart = ($joinDay < $aStart) ? $joinDay : $aStart;
        $famOwnerDkMap[$uid] = $seedRecurringSubscriber($uid, 3, 99000.00, null, $firstStart, $aStart, $aEnd, ($i % 2 === 0));
    }

    // 5) 62 Bulk Monthly Cao Cấp (IDs 82..143)
    foreach (range(82, 143) as $i => $uid) {
        $joinDay = substr($userCreatedAt[$uid], 0, 10);
        $daysAgo = ($i < 3) ? 0 : mt_rand(1, 27); // 3 morning renewals on 01/12/2026
        $aStart = date('Y-m-d', strtotime("-{$daysAgo} days"));
        $aEnd = date('Y-m-d', strtotime('+' . (30 - $daysAgo) . ' days'));
        $firstStart = ($joinDay < $aStart) ? $joinDay : $aStart;
        $seedRecurringSubscriber($uid, 2, 59000.00, null, $firstStart, $aStart, $aEnd);
    }

    // 6) 8 Bulk Annual Cao Cấp 1 Năm (IDs 144..151) spread cleanly across 07/2026..11/2026
    $annualMonths = ['2026-07', '2026-08', '2026-09', '2026-09', '2026-10', '2026-10', '2026-11', '2026-11'];
    foreach ($vipAnnualIds as $i => $uid) {
        $ym = $annualMonths[$i % count($annualMonths)];
        $d = mt_rand(3, 25);
        $aStart = sprintf('%s-%02d', $ym, $d);
        $aEnd = date('Y-m-d', strtotime('+1 year', strtotime($aStart)));
        $aTime = $aStart . ' ' . sprintf('%02d:%02d:00', mt_rand(9, 21), mt_rand(0, 59));
        $dkId++;
        $txType = ($i % 3 === 0) ? 'nang_cap' : 'dang_ky_moi';
        $dkRows[] = [
            $dkId, $uid, 5, null, $aTime, $aStart, $aEnd, 'dang_hoat_dong', 1, $aEnd, 590000.00, null, null,
        ];
        $addTxAndInvoice($dkId, $uid, 590000.00, $txType, $aTime);
    }

    // 7) 32 Active Students (IDs 50..81, ma_goi = 4, 29k/tháng)
    foreach ($studentActiveIds as $uid) {
        $joinDay = substr($userCreatedAt[$uid], 0, 10);
        $daysAgo = mt_rand(1, 26);
        $aStart = date('Y-m-d', strtotime("-{$daysAgo} days"));
        $aEnd = date('Y-m-d', strtotime('+' . (30 - $daysAgo) . ' days'));
        $firstStart = ($joinDay < $aStart) ? $joinDay : $aStart;
        $seedRecurringSubscriber($uid, 4, 29000.00, $svIdByUser[$uid], $firstStart, $aStart, $aEnd);
    }

    // 8) 9 Realistic Refund Pairs (ma_giao_dich_goc linked cleanly) across Free users (including ID 6 khach_free!)
    $refundTargets = [
        [6, 2, 59000.00, '2026-10-12', '2026-10-14', 'Khách hàng yêu cầu hoàn tiền trong 48 giờ'],
        [230, 2, 59000.00, '2026-07-18', '2026-07-19', 'Đăng ký nhầm gói tháng'],
        [235, 2, 59000.00, '2026-08-09', '2026-08-11', 'Hoàn tiền theo chính sách 7 ngày'],
        [240, 3, 99000.00, '2026-08-22', '2026-08-23', 'Chưa đủ thành viên lập nhóm Gia đình'],
        [245, 2, 59000.00, '2026-09-07', '2026-09-08', 'Thanh toán trùng giao dịch ví điện tử'],
        [250, 2, 59000.00, '2026-09-21', '2026-09-22', 'Hoàn tiền theo yêu cầu khách hàng'],
        [255, 3, 99000.00, '2026-10-05', '2026-10-06', 'Chuyển sang dùng chung gói Gia đình khác'],
        [260, 2, 59000.00, '2026-11-04', '2026-11-05', 'Khách hàng đổi ý sau khi đăng ký'],
        [265, 2, 59000.00, '2026-11-19', '2026-11-20', 'Hoàn tiền do lỗi thẻ ngân hàng'],
    ];
    foreach ($refundTargets as [$uid, $pId, $amt, $buyYmd, $refYmd, $reason]) {
        $dkId++;
        $buyTime = $buyYmd . ' 10:15:00';
        $refTime = $refYmd . ' 15:30:00';
        $endYmd = date('Y-m-d', strtotime('+30 days', strtotime($buyYmd)));
        $dkRows[] = [
            $dkId, $uid, $pId, null, $buyTime, $buyYmd, $endYmd, 'da_huy', 0, null, $amt, $refTime, $reason,
        ];
        $origTxId = $addTxAndInvoice($dkId, $uid, $amt, 'dang_ky_moi', $buyTime, 'vi_dien_tu', 'da_hoan_tien', null);
        $addTxAndInvoice($dkId, $uid, $amt, 'hoan_tien', $refTime, 'vi_dien_tu', 'thanh_cong', $origTxId);
    }

    // 9) Base Free plan rows for all Free customers + Family members (so every customer has a clean dang_ky row)
    $freeBaseUsers = array_merge($freeOnlyIds, $familyMemberIds);
    sort($freeBaseUsers);
    foreach ($freeBaseUsers as $uid) {
        $dkId++;
        $cAt = $userCreatedAt[$uid];
        $cDate = substr($cAt, 0, 10);
        $dkRows[] = [
            $dkId, $uid, 1, null, $cAt, $cDate, null, 'dang_hoat_dong', 0, null, 0.00, null, null,
        ];
    }

    batch_insert($pdo, 'dang_ky', [
        'ma_dang_ky', 'ma_nguoi_dung', 'ma_goi', 'ma_xac_minh', 'ngay_dang_ky',
        'ngay_bat_dau', 'ngay_ket_thuc', 'trang_thai', 'tu_dong_gia_han',
        'ngay_gia_han_ke_tiep', 'gia_ap_dung', 'ngay_huy', 'ly_do_huy',
    ], $dkRows);

    batch_insert($pdo, 'giao_dich', [
        'ma_giao_dich', 'ma_dang_ky', 'ma_nguoi_dung', 'ma_giao_dich_goc',
        'so_tien', 'don_vi_tien_te', 'phuong_thuc', 'loai_giao_dich',
        'trang_thai', 'thoi_gian', 'ma_giao_dich_ngoai',
    ], $txRows);

    batch_insert($pdo, 'hoa_don', [
        'ma_hoa_don', 'ma_giao_dich', 'so_hoa_don', 'tien_truoc_thue',
        'tien_thue', 'tong_tien', 'ngay_xuat', 'trang_thai',
    ], $hdRows);

    // 4c. 12 Family Groups & 28 Real Active Members (ID 8 has 2 active members = 3/6 seats!)
    $nhomRows = [];
    $tvRows = [];
    $nhomId = 0;
    $tvId = 0;

    // Demo Group 1: Võ Đức Thành (ID 8) + 2 active members (ID 11 Nagi ahihi + ID 12) => 3/6 seats!
    $nhomId++;
    $nhomRows[] = [$nhomId, 8, $famOwnerDkMap[8], 'Gia đình nhà Thành', 'hoat_dong', '2026-07-15 19:15:00'];
    foreach ([11, 12] as $mUid) {
        $tvId++;
        $tvRows[] = [$tvId, $nhomId, $mUid, $userEmailMap[$mUid], 'da_tham_gia', '2026-07-16 20:30:00'];
    }

    // Remaining 11 Family Groups (owners 13..23) sharing 26 members (IDs 24..49)
    $bulkMembersPool = range(24, 49); // 26 members
    $poolIdx = 0;
    foreach (range(13, 23) as $gIdx => $ownerUid) {
        $nhomId++;
        $ownerLast = explode(' ', trim($userNameMap[$ownerUid]));
        $grpName = 'Nhóm Gia đình ' . end($ownerLast);
        $nhomRows[] = [$nhomId, $ownerUid, $famOwnerDkMap[$ownerUid], $grpName, 'hoat_dong', $userCreatedAt[$ownerUid]];

        $memberCountForGroup = ($gIdx < 4) ? 3 : 2; // 4*3 + 7*2 = 12 + 14 = 26 exact!
        for ($m = 0; $m < $memberCountForGroup && $poolIdx < count($bulkMembersPool); $m++) {
            $mUid = $bulkMembersPool[$poolIdx++];
            $tvId++;
            $joinTs = max(strtotime($userCreatedAt[$ownerUid]), strtotime($userCreatedAt[$mUid])) + 3600;
            $tvRows[] = [$tvId, $nhomId, $mUid, $userEmailMap[$mUid], 'da_tham_gia', date('Y-m-d H:i:s', min(strtotime('2026-11-28 22:00:00'), $joinTs))];
        }
    }

    batch_insert($pdo, 'nhom_gia_dinh', ['ma_nhom', 'ma_chu_nhom', 'ma_dang_ky', 'ten_nhom', 'trang_thai', 'ngay_tao'], $nhomRows);
    batch_insert($pdo, 'thanh_vien_gd', ['ma_thanh_vien', 'ma_nhom', 'ma_nguoi_dung', 'email_moi', 'trang_thai', 'ngay_tham_gia'], $tvRows);

    // =========================================================================
    // 5. ~60,000 REAL WEIGHTED LISTENS (07/2026 -> 01/12/2026) AT 45%-60% ROYALTY MARGIN
    // =========================================================================
    // Compute exact monthly net subscription revenue from DB to calibrate natural streaming volume
    $netRevByMonth = [];
    foreach ($pdo->query(
        "SELECT DATE_FORMAT(thoi_gian, '%Y-%m') AS ym,
                SUM(CASE WHEN loai_giao_dich = 'hoan_tien' THEN -so_tien ELSE so_tien END) AS net_rev
         FROM giao_dich
         WHERE trang_thai = 'thanh_cong'
         GROUP BY ym"
    )->fetchAll() as $r) {
        $netRevByMonth[$r['ym']] = max(0.0, (float)$r['net_rev']);
    }

    // Compute exact expected weighted-average royalty cost per listen across 4 contracts
    $providerRateByArtist = [];
    $contractRateByProv = [];
    foreach ($contracts as $c) {
        $contractRateByProv[(int)$c[1]] = (float)$c[3];
    }
    foreach ($artistRows as $ar) {
        $providerRateByArtist[(int)$ar[0]] = $contractRateByProv[(int)$ar[1]] ?? 180.0;
    }
    $wSum = 0.0;
    $wRateSum = 0.0;
    foreach ($songSpecs as $sp) {
        if ($sp[6] === 'da_duyet' && $sp[7] > 0) {
            $wSum += $sp[7];
            $wRateSum += $sp[7] * ($providerRateByArtist[(int)$sp[0]] ?? 180.0);
        }
    }
    $avgRoyaltyPerListen = $wSum > 0 ? ($wRateSum / $wSum) : 181.0;

    // Target realistic streaming royalty margin (49% - 56% per month, slight scale improvement over time)
    $targetRoyaltyShare = [
        '2026-07' => 0.56,
        '2026-08' => 0.54,
        '2026-09' => 0.53,
        '2026-10' => 0.51,
        '2026-11' => 0.50,
    ];

    $monthlyListenTargets = [];
    foreach ($targetRoyaltyShare as $ym => $share) {
        $rev = $netRevByMonth[$ym] ?? 0.0;
        $monthlyListenTargets[$ym] = max(1200, (int)round(($rev * $share) / $avgRoyaltyPerListen));
    }
    // Add early-morning listens on 01/12/2026 (current month — not yet reconciled)
    $monthlyListenTargets['2026-12'] = 460;

    $plannedTotalListens = array_sum($monthlyListenTargets);
    echo "[6/9] Generating {$plannedTotalListens} weighted listening records in lich_su_nghe (1,000-row batches)...\n";

    $allCustomerIds = range(6, 500);
    $customerCount = count($allCustomerIds);

    $listenRows = [];
    foreach ($monthlyListenTargets as $ym => $monthCount) {
        $daysInMonth = ($ym === '2026-12') ? 1 : (int)date('t', strtotime($ym . '-01'));
        for ($i = 0; $i < $monthCount; $i++) {
            if ($i % 40 === 0) {
                $uid = mt_rand(6, 11);
            } else {
                $uid = $allCustomerIds[mt_rand(0, $customerCount - 1)];
            }

            $sId = (int)pick_weighted($approvedSongWeights);
            $day = mt_rand(1, $daysInMonth);
            if ($ym === '2026-11' && $i >= $monthCount - 1600) {
                $day = mt_rand(25, 30);
            }
            $hour = ($ym === '2026-12') ? mt_rand(0, 10) : mt_rand(6, 23);
            $min = mt_rand(0, 59);
            $sec = mt_rand(0, 59);
            $ts = sprintf('%s-%02d %02d:%02d:%02d', $ym, $day, $hour, $min, $sec);

            $fullDur = $songDurations[$sId] ?? 210;
            $listenedSec = (mt_rand(1, 10) <= 8)
                ? $fullDur
                : mt_rand(max(35, (int)($fullDur * 0.4)), $fullDur);

            $listenRows[] = [$uid, $sId, $ts, $listenedSec];

            // Flush every 1,000 rows to keep memory low & insert blazing fast
            if (count($listenRows) >= 1000) {
                batch_insert($pdo, 'lich_su_nghe', ['ma_nguoi_dung', 'ma_bai_hat', 'thoi_gian_nghe', 'thoi_gian_nghe_giay'], $listenRows, 1000);
                $listenRows = [];
            }
        }
    }
    if (!empty($listenRows)) {
        batch_insert($pdo, 'lich_su_nghe', ['ma_nguoi_dung', 'ma_bai_hat', 'thoi_gian_nghe', 'thoi_gian_nghe_giay'], $listenRows, 1000);
        $listenRows = [];
    }

    // Sync bai_hat.luot_nghe 100% directly from lich_su_nghe!
    $pdo->exec('UPDATE bai_hat b SET b.luot_nghe = (SELECT COUNT(*) FROM lich_su_nghe l WHERE l.ma_bai_hat = b.ma_bai_hat)');

    // =========================================================================
    // 6. 20 ROYALTY STATEMENTS (ALL 5 PAST MONTHS 2026-07 -> 2026-11 x 4 PROVIDERS)
    // =========================================================================
    echo "[7/9] Computing 20 exact copyright royalty statements (2026-07 -> 2026-11)...\n";

    $countProviderListensStmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM lich_su_nghe lsn
         JOIN bai_hat bh ON bh.ma_bai_hat = lsn.ma_bai_hat
         JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
         WHERE ns.ma_nguoi_dung = ? AND DATE(lsn.thoi_gian_nghe) BETWEEN ? AND ?"
    );

    // Reconcile ALL completed months 2026-07 -> 2026-11 (2026-12 not reconciled yet!)
    $periods = [
        ['2026-07', '2026-07-01', '2026-07-31', '2026-08-02 09:30:00', '2026-08-05 14:00:00'],
        ['2026-08', '2026-08-01', '2026-08-31', '2026-09-02 09:30:00', '2026-09-05 14:30:00'],
        ['2026-09', '2026-09-01', '2026-09-30', '2026-10-02 09:30:00', '2026-10-05 14:15:00'],
        ['2026-10', '2026-10-01', '2026-10-31', '2026-11-02 09:30:00', '2026-11-05 15:00:00'],
        ['2026-11', '2026-11-01', '2026-11-30', '2026-11-30 23:58:00', '2026-11-30 23:59:00'],
    ];

    $cpRows = [];
    $cpId = 0;
    $pendingRoyaltySummaries = [];

    foreach ($periods as [$ky, $tuNgay, $denNgay, $ngayLap, $ngayTra]) {
        foreach ($contracts as $c) {
            $maHd = (int)$c[0];
            $nccId = (int)$c[1];
            $donGia = (float)$c[3];

            $countProviderListensStmt->execute([$nccId, $tuNgay, $denNgay]);
            $exactListens = (int)$countProviderListensStmt->fetchColumn();
            $soTienTra = round($exactListens * $donGia, 2);

            $cpId++;
            // For 2026-11: NCC 1 (id 2) & NCC 2 (id 3) paid; NCC 3 (id 4) & NCC 4 (id 5) pending!
            $isPending = ($ky === '2026-11' && in_array($nccId, [4, 5], true));
            $status = $isPending ? 'cho_thanh_toan' : 'da_thanh_toan';
            $confirmer = $isPending ? null : 1;
            $payRef = $isPending ? null : sprintf('PAY-BQ-%s-%03d', str_replace('-', '', $ky), $cpId);
            $paidAt = $isPending ? null : $ngayTra;

            $cpRows[] = [
                $cpId, $maHd, $confirmer, $ky, $tuNgay, $denNgay,
                $exactListens, $donGia, $soTienTra, $status, $payRef, $paidAt, $ngayLap,
            ];

            if ($isPending) {
                $pendingRoyaltySummaries[] = [
                    'id' => $cpId,
                    'ncc' => $userNameMap[$nccId],
                    'listens' => $exactListens,
                    'amount' => $soTienTra,
                ];
            }
        }
    }

    batch_insert($pdo, 'chi_phi_ban_quyen', [
        'ma_chi_phi', 'ma_hop_dong', 'nguoi_xac_nhan', 'ky_doi_soat', 'tu_ngay', 'den_ngay',
        'tong_luot_nghe', 'don_gia_ap_dung', 'so_tien_tra', 'trang_thai',
        'ma_giao_dich_chi', 'ngay_thanh_toan', 'ngay_tao',
    ], $cpRows);

    // =========================================================================
    // 7. PLAYLISTS (60), PLAYLIST TRACKS (~320) & FAVORITES (~900)
    // =========================================================================
    echo "[8/9] Seeding 60 playlists, playlist tracks, and ~900 favorites...\n";

    $approvedSongIds = array_keys($approvedSongWeights);
    $playlistTitles = [
        'Rap Việt Chạy Deadline', 'Sài Gòn Đêm Khuya', 'V-Pop Huyền Thoại', 'R&B Chill Cuối Tuần',
        'Workout US-UK Hits', 'K-Pop Năng Lượng', 'Giai Điệu Mưa Rơi', 'Lái Xe Đường Dài',
        'Focus Code & Coffee', 'Top Hits 2026', 'Obito & MCK Vibes', 'Sơn Tùng Replay',
        'After Hours Midnight', 'Thư Giãn Sau Giờ Học', 'Underground Chọn Lọc', 'Ballad & Soul Việt',
    ];

    $dspRows = [];
    $btpRows = [];
    $dspId = 0;

    // Curated playlists for Demo Accounts (great 2x2 collages!)
    $demoPlaylists = [
        [7, 'V-Pop & R&B Yêu Thích', 1, [16, 17, 20, 7, 23, 24]],
        [7, 'Rap Việt Chạy Deadline', 0, [1, 2, 4, 23, 13, 10]],
        [8, 'Nhạc Gia Đình Cuối Tuần', 1, [16, 20, 29, 32, 35, 7]],
        [6, 'Tuyển Tập Nghe Hàng Ngày', 0, [16, 1, 7, 29, 35]],
        [11, 'Nagi Late Night Chill', 1, [7, 20, 21, 29, 30, 1]],
        [9, 'Học Bài Tập Trung', 0, [2, 8, 21, 30, 33]],
        [10, 'US-UK & K-Pop Hits', 1, [29, 30, 32, 35, 36, 37]],
    ];
    foreach ($demoPlaylists as [$ownerUid, $plName, $isPub, $trackList]) {
        $dspId++;
        $dspRows[] = [$dspId, $ownerUid, $plName, $isPub, '2026-10-' . sprintf('%02d', mt_rand(1, 28)) . ' 18:00:00'];
        foreach ($trackList as $ord => $sId) {
            $btpRows[] = [$dspId, $sId, $ord + 1, '2026-11-' . sprintf('%02d', mt_rand(1, 28)) . ' 19:00:00'];
        }
    }

    // 53 additional playlists across bulk users (total = 60 playlists)
    for ($p = 0; $p < 53; $p++) {
        $dspId++;
        $ownerUid = mt_rand(12, 350);
        $plName = $playlistTitles[$p % count($playlistTitles)] . ($p >= count($playlistTitles) ? ' #' . (($p % 5) + 1) : '');
        $isPub = ($p % 2 === 0) ? 1 : 0;
        $createdAt = '2026-' . sprintf('%02d-%02d %02d:%02d:00', mt_rand(7, 11), mt_rand(1, 28), mt_rand(8, 22), mt_rand(0, 59));
        $dspRows[] = [$dspId, $ownerUid, $plName, $isPub, $createdAt];

        $shuffled = $approvedSongIds;
        shuffle($shuffled);
        $pickCnt = mt_rand(4, 7);
        for ($k = 0; $k < $pickCnt; $k++) {
            $btpRows[] = [$dspId, $shuffled[$k], $k + 1, $createdAt];
        }
    }

    batch_insert($pdo, 'danh_sach_phat', ['ma_dsp', 'ma_nguoi_dung', 'ten_dsp', 'la_cong_khai', 'ngay_tao'], $dspRows);
    batch_insert($pdo, 'bai_trong_playlist', ['ma_dsp', 'ma_bai_hat', 'thu_tu', 'ngay_them'], $btpRows);

    // ~900 Favorites (unique user_id + song_id pairs)
    $favSet = [];
    $favRows = [];
    // Ensure demo accounts have rich favorites
    $demoFavSeeds = [
        6 => [16, 1, 7, 29, 35],
        7 => [16, 17, 1, 4, 20, 23, 29, 35],
        8 => [16, 18, 20, 32, 36],
        9 => [1, 2, 7, 24],
        10 => [29, 30, 33, 35, 37],
        11 => [7, 8, 20, 21, 1, 29, 36],
    ];
    foreach ($demoFavSeeds as $uid => $sList) {
        foreach ($sList as $sId) {
            $key = "{$uid}-{$sId}";
            if (!isset($favSet[$key])) {
                $favSet[$key] = true;
                $favRows[] = [$uid, $sId, '2026-11-' . sprintf('%02d %02d:%02d:00', mt_rand(1, 29), mt_rand(8, 23), mt_rand(0, 59))];
            }
        }
    }
    while (count($favRows) < 900) {
        $uid = mt_rand(12, 500);
        $sId = (int)pick_weighted($approvedSongWeights);
        $key = "{$uid}-{$sId}";
        if (isset($favSet[$key])) {
            continue;
        }
        $favSet[$key] = true;
        $favRows[] = [$uid, $sId, sprintf('2026-%02d-%02d %02d:%02d:00', mt_rand(6, 11), mt_rand(1, 28), mt_rand(7, 23), mt_rand(0, 59))];
    }
    batch_insert($pdo, 'yeu_thich', ['ma_nguoi_dung', 'ma_bai_hat', 'ngay_them'], $favRows);

    // Demo Followed Artists (theo_doi_nghe_si)
    $followRows = [];
    $demoFollowSeeds = [
        6  => [6, 2, 8],          // free@prismmusic.vn
        7  => [6, 1, 7, 10],      // vip@prismmusic.vn
        8  => [6, 7, 10, 12],     // giadinh@prismmusic.vn
        9  => [1, 2, 3, 8],       // sinhvien@prismmusic.vn
        10 => [10, 11, 12],       // saphan@prismmusic.vn
        11 => [6, 1, 2, 8],       // nagi@prismmusic.vn
    ];
    foreach ($demoFollowSeeds as $uid => $aList) {
        foreach ($aList as $aId) {
            $followRows[] = [$uid, $aId, '2026-11-' . sprintf('%02d %02d:%02d:00', mt_rand(1, 29), mt_rand(8, 22), mt_rand(0, 59))];
        }
    }
    batch_insert($pdo, 'theo_doi_nghe_si', ['ma_nguoi_dung', 'ma_nghe_si', 'ngay_theo_doi'], $followRows);

    // =========================================================================
    // 8. REALISTIC ROLE-SCOPED NOTIFICATIONS (thong_bao)
    // =========================================================================
    echo "[9/9] Creating role-scoped notifications for Admin, Providers & Demo Customers...\n";

    $pendSummaryText = implode(' và ', array_map(
        static fn(array $p): string => sprintf('Phiếu #%d — %s (%s lượt, %sđ)', $p['id'], $p['ncc'], number_format($p['listens'], 0, ',', '.'), number_format((int)$p['amount'], 0, ',', '.')),
        $pendingRoyaltySummaries
    ));

    $notifRows = [
        // Admin (ID 1) — strictly Admin operational view
        [1, '5 hồ sơ xác minh Sinh viên mới chờ duyệt', 'Phạm Hoàng Nam (ĐH Cần Thơ — MSSV B2300001) cùng 4 sinh viên khác vừa nộp ảnh thẻ SV chờ phê duyệt.', 'he_thong', 0, '2026-11-30 20:10:00'],
        [1, '2 bài hát mới từ Saigon Rap Collective chờ kiểm duyệt', 'Ca khúc "Một Ly" (Dangrangto) và "Lonely Stonie" (Wxrdie) đang chờ duyệt phát hành trên PRISM.', 'noi_dung', 0, '2026-11-30 11:00:00'],
        [1, '2 phiếu đối soát bản quyền kỳ 2026-11 chờ thanh toán', $pendSummaryText . ' đã chốt số liệu khớp 100% từ lịch sử nghe.', 'thanh_toan', 0, '2026-11-30 23:59:00'],
        [1, 'Hợp đồng bản quyền V-Pop Prime Entertainment sắp hết hạn', 'Hợp đồng HD-BQ-2026-002 sẽ hết hiệu lực vào 22/12/2026. Hãy lên lịch trao đổi gia hạn với đối tác.', 'nhac_han', 0, '2026-11-28 09:00:00'],
        [1, 'Thuê bao sắp đến hạn cần chạy tác vụ nhắc hạn', 'Khách hàng Lê Thị Hương (gói Cao Cấp) sẽ đến hạn sau 2 ngày nữa (tự động gia hạn đang bật).', 'nhac_han', 1, '2026-11-29 08:30:00'],

        // Providers (IDs 2..5)
        [2, 'Đã thanh toán phí bản quyền kỳ 2026-11', 'PRISM Music đã hoàn tất chi trả kỳ 2026-11 cho hợp đồng HD-BQ-2026-001. Xem phiếu đối soát PDF trong mục Phí bản quyền.', 'thanh_toan', 0, '2026-11-30 23:59:00'],
        [2, '2 tác phẩm mới đang chờ Quản trị viên duyệt', 'Các bài hát "Một Ly" và "Lonely Stonie" đã được tiếp nhận và sẽ sớm được kiểm duyệt.', 'noi_dung', 0, '2026-11-30 10:50:00'],
        [3, 'Hợp đồng HD-BQ-2026-002 sắp hết hạn (22/12/2026)', 'Hợp đồng bản quyền của V-Pop Prime Entertainment còn dưới 30 ngày hiệu lực. Vui lòng liên hệ PRISM để gia hạn.', 'nhac_han', 0, '2026-11-28 09:10:00'],
        [3, 'Đã thanh toán phí bản quyền kỳ 2026-11', 'Kỳ đối soát 2026-11 của V-Pop Prime Entertainment đã được giải ngân đầy đủ.', 'thanh_toan', 1, '2026-11-30 23:59:00'],
        [4, 'Đã chốt kỳ đối soát bản quyền 2026-11', 'Phiếu đối soát kỳ 2026-11 cho Global Pulse Distribution đã được lập và đang chờ giải ngân.', 'thanh_toan', 0, '2026-11-30 23:58:00'],
        [5, 'Đã chốt kỳ đối soát bản quyền 2026-11', 'Phiếu đối soát kỳ 2026-11 cho Seoul Wave Records (G-DRAGON — Übermensch) đã sẵn sàng.', 'thanh_toan', 0, '2026-11-30 23:58:00'],

        // Demo Customers (IDs 6..11)
        [6, 'Hoàn tiền thành công giao dịch trước đó', 'Giao dịch gói Cao Cấp (59.000đ) đã được hoàn tiền vào ví điện tử. Tài khoản hiện sử dụng gói Miễn phí.', 'thanh_toan', 1, '2026-10-14 15:35:00'],
        [6, 'Trải nghiệm PRISM Cao Cấp 320kbps không quảng cáo', 'Nâng cấp từ 29.000đ/tháng để nghe 320kbps, chuyển bài không giới hạn và tải nhạc ngoại tuyến.', 'he_thong', 0, '2026-11-25 10:00:00'],
        [7, 'Gia hạn gói Cao Cấp thành công', 'Gói Cao Cấp (59.000đ/tháng) đã được gia hạn thành công. Hóa đơn điện tử đã sẵn sàng trong Thanh toán.', 'thanh_toan', 0, date('Y-m-d H:i:s', strtotime('-10 days'))],
        [8, 'Nhóm Gia đình nhà Thành đang hoạt động (3/6 chỗ)', 'Nhóm của bạn hiện có 3 thành viên đang hưởng quyền lợi 320kbps và còn 3 chỗ trống để mời thêm người thân.', 'dang_ky', 0, date('Y-m-d H:i:s', strtotime('-8 days'))],
        [9, 'Đã tiếp nhận hồ sơ xác minh Sinh viên', 'Hồ sơ thẻ sinh viên ĐH Cần Thơ (MSSV B2300001) đang chờ Quản trị viên phê duyệt để mở khóa gói 29.000đ/tháng.', 'he_thong', 0, '2026-11-29 15:25:00'],
        [10, 'Nhắc hẹn gia hạn gói Cao Cấp', 'Gói Cao Cấp của bạn sẽ hết hạn sau 2 ngày nữa. Hệ thống sẽ tự động gia hạn khi đến kỳ.', 'nhac_han', 0, '2026-11-30 09:00:00'],
        [11, 'Bạn đang hưởng quyền lợi nhóm Gia đình nhà Thành', 'Tài khoản của bạn đã kích hoạt đầy đủ chất lượng 320kbps, không quảng cáo và tải nhạc ngoại tuyến.', 'dang_ky', 0, '2026-11-22 19:00:00'],
    ];

    batch_insert($pdo, 'thong_bao', ['ma_nguoi_dung', 'tieu_de', 'noi_dung', 'loai', 'da_doc', 'ngay_tao'], $notifRows);

    $pdo->commit();

    $elapsed = round(microtime(true) - $startTime, 2);
    echo "\n-----------------------------------------------------------------\n";
    echo " SEED COMPLETED SUCCESSFULLY in {$elapsed}s!\n";
    echo "-----------------------------------------------------------------\n";
    echo ' Users:         ' . $pdo->query('SELECT COUNT(*) FROM nguoi_dung')->fetchColumn() . "\n";
    echo ' Songs:         ' . $pdo->query('SELECT COUNT(*) FROM bai_hat')->fetchColumn() . " (35 da_duyet, 2 cho_duyet)\n";
    echo ' Subscriptions: ' . $pdo->query('SELECT COUNT(*) FROM dang_ky')->fetchColumn() . "\n";
    echo ' Transactions:  ' . $pdo->query('SELECT COUNT(*) FROM giao_dich')->fetchColumn() . "\n";
    echo ' Invoices:      ' . $pdo->query('SELECT COUNT(*) FROM hoa_don')->fetchColumn() . "\n";
    echo ' Listens:       ' . $pdo->query('SELECT COUNT(*) FROM lich_su_nghe')->fetchColumn() . "\n";
    echo ' Sum(luot):     ' . $pdo->query('SELECT SUM(luot_nghe) FROM bai_hat')->fetchColumn() . "\n";
    echo ' Royalties:     ' . $pdo->query('SELECT COUNT(*) FROM chi_phi_ban_quyen')->fetchColumn() . " statements\n";
    echo ' Playlists:     ' . $pdo->query('SELECT COUNT(*) FROM danh_sach_phat')->fetchColumn() . "\n";
    echo ' Favorites:     ' . $pdo->query('SELECT COUNT(*) FROM yeu_thich')->fetchColumn() . "\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "SEED ERROR: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
}
