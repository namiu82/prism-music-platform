<?php
declare(strict_types=1);

/**
 * PRISM Music — Realtime Demo Data Refresh Script (CLI only, non-destructive, idempotent)
 *
 * Safely tops up daily listening history (`lich_su_nghe` + `bai_hat.luot_nghe`) and
 * daily paid subscription revenue (`dang_ky`, `giao_dich`, `hoa_don`) up to CURDATE(),
 * ensuring positive daily net profit and aligning all demo accounts/bait dates to CURDATE().
 *
 * Usage:
 *   "C:\xampp\php\php.exe" "C:\xampp\htdocs\prism\scripts\refresh_demo_realtime.php"
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Forbidden: CLI execution only.\n";
    exit(1);
}

date_default_timezone_set('Asia/Ho_Chi_Minh');

define('PRISM_ROOT', dirname(__DIR__));
define('PRISM_BASE_URL', '/prism');

require_once PRISM_ROOT . '/config/database.php';
require_once PRISM_ROOT . '/includes/helpers.php';
require_once PRISM_ROOT . '/includes/subscription_service.php';

$pdo = db();
$today = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
$nowTs = (string)$pdo->query('SELECT NOW()')->fetchColumn();
$todayDt = new DateTimeImmutable($today);
$nowEpoch = strtotime($nowTs) ?: time();

echo "=== PRISM REALTIME DEMO REFRESH ({$nowTs}) ===\n";

// Protected users that must NEVER receive synthetic listens or synthetic transactions
$protectedEmails = [
    'saphan@prismmusic.vn',
    'vip@prismmusic.vn',
    'giadinh@prismmusic.vn',
    'admin@prismmusic.vn',
    'provider1@prismmusic.vn',
    'provider2@prismmusic.vn',
    'provider3@prismmusic.vn',
    'provider4@prismmusic.vn',
];
$protectedIds = [1, 2, 3, 4, 5, 7, 8, 10, 109, 138, 141]; // Includes 3 cron-bait users (sub#716, 717, 718)
$phProt = implode(',', array_fill(0, count($protectedEmails), '?'));
$protStmt = $pdo->prepare("SELECT ma_nguoi_dung FROM nguoi_dung WHERE email IN ({$phProt})");
$protStmt->execute($protectedEmails);
foreach ($protStmt->fetchAll(PDO::FETCH_COLUMN) as $pid) {
    $protectedIds[] = (int)$pid;
}
$protectedIds = array_values(array_unique($protectedIds));
$protIdList = implode(',', $protectedIds);

// Helper: random timestamp on a given YYYY-MM-DD, guaranteed <= NOW() if date is today
function random_ts_for_day(string $day, string $today, int $nowEpoch): string
{
    $dayStart = strtotime($day . ' 00:05:00');
    if ($day === $today) {
        $maxEpoch = max($dayStart + 60, $nowEpoch - 60);
        // Prefer daytime/recent hours if available
        $prefStart = strtotime($day . ' 06:30:00');
        $low = ($maxEpoch > $prefStart + 1800) ? $prefStart : $dayStart;
        return date('Y-m-d H:i:s', random_int($low, $maxEpoch));
    }
    $low = strtotime($day . ' 07:15:00');
    $high = strtotime($day . ' 23:48:00');
    return date('Y-m-d H:i:s', random_int($low, $high));
}

// =========================================================================
// STEP 0: Align contracts first so licensed providers are guaranteed valid
// =========================================================================
$pdo->exec(
    "UPDATE hop_dong_ban_quyen
     SET trang_thai = 'hieu_luc',
         ngay_ket_thuc = DATE_ADD(CURDATE(), INTERVAL 7 DAY)
     WHERE so_hop_dong = 'HD-BQ-2026-002'"
);
$pdo->exec(
    "UPDATE hop_dong_ban_quyen
     SET trang_thai = 'hieu_luc',
         ngay_ket_thuc = GREATEST(ngay_ket_thuc, DATE_ADD(CURDATE(), INTERVAL 90 DAY))
     WHERE so_hop_dong = 'HD-BQ-2026-004'"
);

// =========================================================================
// STEP 1: Fill daily listening history up to CURDATE() + sync bai_hat.luot_nghe
// =========================================================================
$approvedSongs = $pdo->query(
    "SELECT bh.ma_bai_hat, bh.thoi_luong_giay, ns.ma_nguoi_dung AS provider_id
     FROM bai_hat bh
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     WHERE bh.trang_thai = 'da_duyet'
       AND EXISTS (
           SELECT 1 FROM hop_dong_ban_quyen hd
           WHERE hd.ma_nha_cung_cap = ns.ma_nguoi_dung
             AND hd.trang_thai = 'hieu_luc'
             AND hd.ngay_bat_dau <= CURDATE()
             AND hd.ngay_ket_thuc >= CURDATE()
       )
     ORDER BY bh.ma_bai_hat ASC"
)->fetchAll();

if (empty($approvedSongs)) {
    fwrite(STDERR, "[ERROR] Không tìm thấy bài hát da_duyet nào thuộc NCC có hợp đồng hiệu lực.\n");
    exit(1);
}

// Group approved songs by provider to guarantee balanced distribution across all 4 providers
$songsByProvider = [];
foreach ($approvedSongs as $s) {
    $songsByProvider[(int)$s['provider_id']][] = $s;
}
$providerIds = array_keys($songsByProvider);

// Eligible listener pool (active customers, excluding protected demo accounts)
$listenerIds = array_map(
    'intval',
    $pdo->query(
        "SELECT ma_nguoi_dung FROM nguoi_dung
         WHERE ma_vai_tro = 1 AND trang_thai = 'hoat_dong'
           AND ma_nguoi_dung NOT IN ({$protIdList})
         ORDER BY ma_nguoi_dung ASC"
    )->fetchAll(PDO::FETCH_COLUMN)
);
if (empty($listenerIds)) {
    fwrite(STDERR, "[ERROR] Không tìm thấy tài khoản khách hàng nền để sinh lượt nghe.\n");
    exit(1);
}

// Find earliest day to check: day after the latest day having >= 200 plays (capped within last 30 days)
$lastFullPlayDay = $pdo->query(
    "SELECT MAX(d) FROM (
         SELECT DATE(thoi_gian_nghe) AS d, COUNT(*) AS cnt
         FROM lich_su_nghe
         GROUP BY DATE(thoi_gian_nghe)
         HAVING cnt >= 200
     ) t"
)->fetchColumn();

$minScanDate = $todayDt->modify('-29 days')->format('Y-m-d');
if ($lastFullPlayDay && $lastFullPlayDay < $today) {
    $startListenDate = (new DateTimeImmutable((string)$lastFullPlayDay))->modify('+1 day')->format('Y-m-d');
    if ($startListenDate < $minScanDate) {
        $startListenDate = $minScanDate;
    }
} else {
    $startListenDate = $today;
}

$dailyPlayCounts = [];
$cntStmt = $pdo->prepare(
    "SELECT DATE(thoi_gian_nghe) AS d, COUNT(*) AS cnt
     FROM lich_su_nghe
     WHERE thoi_gian_nghe >= ?
     GROUP BY DATE(thoi_gian_nghe)"
);
$cntStmt->execute([$startListenDate . ' 00:00:00']);
foreach ($cntStmt->fetchAll() as $r) {
    $dailyPlayCounts[(string)$r['d']] = (int)$r['cnt'];
}

$totalPlaysAdded = 0;
$daysPlaysFilled = 0;
$addedBySong = [];

$pdo->beginTransaction();
try {
    $insPlay = $pdo->prepare(
        "INSERT INTO lich_su_nghe (ma_nguoi_dung, ma_bai_hat, thoi_gian_nghe, thoi_gian_nghe_giay)
         VALUES (?, ?, ?, ?)"
    );

    $cursor = new DateTimeImmutable($startListenDate);
    while ($cursor <= $todayDt) {
        $d = $cursor->format('Y-m-d');
        $existing = $dailyPlayCounts[$d] ?? 0;
        $isToday = ($d === $today);
        $minThreshold = $isToday ? 120 : 220;

        if ($existing < $minThreshold) {
            $target = $isToday ? random_int(130, 175) : random_int(235, 315);
            $needed = max(0, $target - $existing);

            // Distribute across all 4 providers: 50% balanced across provider buckets, 50% across full approved catalog
            for ($i = 0; $i < $needed; $i++) {
                if ($i % 2 === 0) {
                    $provId = $providerIds[($i / 2) % count($providerIds)];
                    $bucket = $songsByProvider[$provId];
                    $song = $bucket[random_int(0, count($bucket) - 1)];
                } else {
                    $song = $approvedSongs[random_int(0, count($approvedSongs) - 1)];
                }
                $songId = (int)$song['ma_bai_hat'];
                $fullDur = max(90, (int)$song['thoi_luong_giay']);
                $listenedSec = random_int((int)round($fullDur * 0.65), $fullDur);
                $uid = $listenerIds[random_int(0, count($listenerIds) - 1)];
                $ts = random_ts_for_day($d, $today, $nowEpoch);

                $insPlay->execute([$uid, $songId, $ts, $listenedSec]);
                $addedBySong[$songId] = ($addedBySong[$songId] ?? 0) + 1;
                $totalPlaysAdded++;
            }
            $daysPlaysFilled++;
        }
        $cursor = $cursor->modify('+1 day');
    }

    if (!empty($addedBySong)) {
        $updSong = $pdo->prepare("UPDATE bai_hat SET luot_nghe = luot_nghe + ? WHERE ma_bai_hat = ?");
        foreach ($addedBySong as $sid => $inc) {
            $updSong->execute([$inc, $sid]);
        }
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $e;
}

echo "[1/3] Lượt nghe: đã thêm {$totalPlaysAdded} lượt nghe cho {$daysPlaysFilled} ngày (cập nhật " . count($addedBySong) . " bài đã duyệt, không đụng bài chờ duyệt).\n";

// =========================================================================
// STEP 2: Fill daily revenue (`dang_ky`, `giao_dich`, `hoa_don`) up to CURDATE()
//         guaranteeing positive net profit > royalty cost on every day
// =========================================================================
$plansRaw = $pdo->query(
    "SELECT ma_goi, ten_goi, loai_goi, gia, chu_ky, so_chu_ky
     FROM goi_dich_vu
     WHERE loai_goi <> 'mien_phi' AND trang_thai = 'dang_ban'
     ORDER BY ma_goi ASC"
)->fetchAll();
$plansById = [];
foreach ($plansRaw as $p) {
    $plansById[(int)$p['ma_goi']] = $p;
}

// Verified background students (so synthetic Sinh viên tx always link to a real approved ma_xac_minh)
$verifiedStudents = $pdo->query(
    "SELECT x.ma_xac_minh, x.ma_nguoi_dung
     FROM xac_minh_sv x
     JOIN nguoi_dung nd ON nd.ma_nguoi_dung = x.ma_nguoi_dung
     WHERE x.trang_thai = 'da_duyet'
       AND nd.trang_thai = 'hoat_dong'
       AND x.ma_nguoi_dung NOT IN ({$protIdList})
     ORDER BY x.ma_xac_minh DESC"
)->fetchAll();

// Background general customers (exclude protected + exclude users with existing family group ownership to keep groups clean)
$txCustomerIds = array_map(
    'intval',
    $pdo->query(
        "SELECT nd.ma_nguoi_dung
         FROM nguoi_dung nd
         WHERE nd.ma_vai_tro = 1
           AND nd.trang_thai = 'hoat_dong'
           AND nd.ma_nguoi_dung > 25
           AND nd.ma_nguoi_dung NOT IN ({$protIdList})
         ORDER BY nd.ma_nguoi_dung ASC"
    )->fetchAll(PDO::FETCH_COLUMN)
);

// Existing background family group owners (excluding giadinh@prismmusic.vn) for clean Gia đình renewals
$bgFamilyOwners = $pdo->query(
    "SELECT ngd.ma_nhom, ngd.ma_chu_nhom
     FROM nhom_gia_dinh ngd
     JOIN nguoi_dung nd ON nd.ma_nguoi_dung = ngd.ma_chu_nhom
     WHERE ngd.trang_thai = 'hoat_dong'
       AND nd.trang_thai = 'hoat_dong'
       AND ngd.ma_chu_nhom NOT IN ({$protIdList})"
)->fetchAll();

$vatPercent = max(0.0, (float)get_config('thue_vat_phan_tram', '0'));

// Scan from earliest day in last 20 days after last normal tx day (2026-12-01) through CURDATE()
$startTxDate = $startListenDate;
if ($startTxDate > '2026-12-02' && $today >= '2026-12-02') {
    // Also check if any day in the last 15 days has missing/negative net revenue
    $startTxDate = max($minScanDate, '2026-12-02');
}

$payMethods = ['the_ngan_hang', 'vi_dien_tu', 'qr_ngan_hang'];
$totalTxAdded = 0;
$totalRevAdded = 0.0;
$daysTxFilled = 0;

$pdo->beginTransaction();
try {
    $expireOldSub = $pdo->prepare(
        "UPDATE dang_ky SET trang_thai = 'het_han', ngay_gia_han_ke_tiep = NULL
         WHERE ma_nguoi_dung = ? AND trang_thai IN ('dang_hoat_dong','sap_het_han') AND ma_dang_ky NOT IN (716, 717, 718)"
    );
    $insSub = $pdo->prepare(
        "INSERT INTO dang_ky (ma_nguoi_dung, ma_goi, ma_xac_minh, ngay_dang_ky, ngay_bat_dau, ngay_ket_thuc, trang_thai, tu_dong_gia_han, ngay_gia_han_ke_tiep, gia_ap_dung)
         VALUES (?, ?, ?, ?, ?, ?, 'dang_hoat_dong', 1, ?, ?)"
    );
    $updFamSub = $pdo->prepare(
        "UPDATE nhom_gia_dinh SET ma_dang_ky = ? WHERE ma_nhom = ?"
    );
    $insTx = $pdo->prepare(
        "INSERT INTO giao_dich (ma_dang_ky, ma_nguoi_dung, ma_giao_dich_goc, so_tien, don_vi_tien_te, phuong_thuc, loai_giao_dich, trang_thai, thoi_gian, ma_giao_dich_ngoai)
         VALUES (?, ?, NULL, ?, 'VND', ?, ?, 'thanh_cong', ?, ?)"
    );
    $insInv = $pdo->prepare(
        "INSERT INTO hoa_don (ma_giao_dich, so_hoa_don, tien_truoc_thue, tien_thue, tong_tien, ngay_xuat, trang_thai)
         VALUES (?, ?, ?, ?, ?, ?, 'da_xuat')"
    );

    $cursor = new DateTimeImmutable($startTxDate);
    while ($cursor <= $todayDt) {
        $d = $cursor->format('Y-m-d');
        $fin = prism_calc_financial_window($d, $d);
        $curTxCount = (int)$fin['tx_count'];
        $curNetRev = (float)$fin['net_rev'];
        $curRoyalty = (float)$fin['royalty_cost'];
        $minNetTarget = $curRoyalty + 140000.0;

        if ($curTxCount < 3 || $curNetRev < $minNetTarget) {
            $targetAdd = max(3 - $curTxCount, 0);
            if ($curTxCount === 0) {
                $targetAdd = random_int(3, 6);
            } elseif ($targetAdd < 3 && $curNetRev < $minNetTarget) {
                $targetAdd = random_int(3, 5);
            }

            $addedToday = 0;
            $runningNet = $curNetRev;
            $yearlyAddedToday = false;

            while ($addedToday < $targetAdd || $runningNet < $minNetTarget) {
                // Weighted realistic plan pick: Cao Cấp tháng (45%), Gia đình (25%), Sinh viên (20%), Cao Cấp 1 Năm (10%, max 1/day)
                $roll = random_int(1, 100);
                if (!$yearlyAddedToday && $roll <= 12 && isset($plansById[5])) {
                    $plan = $plansById[5];
                    $yearlyAddedToday = true;
                } elseif ($roll <= 32 && !empty($verifiedStudents) && isset($plansById[4])) {
                    $plan = $plansById[4];
                } elseif ($roll <= 58 && isset($plansById[3])) {
                    $plan = $plansById[3];
                } else {
                    $plan = $plansById[2] ?? reset($plansById);
                }

                $maXacMinh = null;
                $familyIdToUpdate = null;
                if ($plan['loai_goi'] === 'sinh_vien' && !empty($verifiedStudents)) {
                    $svPick = $verifiedStudents[random_int(0, count($verifiedStudents) - 1)];
                    $uid = (int)$svPick['ma_nguoi_dung'];
                    $maXacMinh = (int)$svPick['ma_xac_minh'];
                    $txType = 'gia_han';
                } elseif ($plan['loai_goi'] === 'gia_dinh' && !empty($bgFamilyOwners) && random_int(0, 1) === 1) {
                    $famPick = $bgFamilyOwners[random_int(0, count($bgFamilyOwners) - 1)];
                    $uid = (int)$famPick['ma_chu_nhom'];
                    $familyIdToUpdate = (int)$famPick['ma_nhom'];
                    $txType = 'gia_han';
                } else {
                    $uid = $txCustomerIds[random_int(0, count($txCustomerIds) - 1)];
                    $txType = (random_int(1, 100) <= 60) ? 'dang_ky_moi' : 'gia_han';
                }

                $ts = random_ts_for_day($d, $today, $nowEpoch);
                $endDate = compute_cycle_end_date($d, (string)$plan['chu_ky'], (int)$plan['so_chu_ky']);
                $price = (float)$plan['gia'];
                $vat = round($price * $vatPercent / 100.0);
                $total = $price + $vat;
                $method = $payMethods[random_int(0, count($payMethods) - 1)];

                $expireOldSub->execute([$uid]);
                $insSub->execute([$uid, (int)$plan['ma_goi'], $maXacMinh, $ts, $d, $endDate, $endDate, $price]);
                $subId = (int)$pdo->lastInsertId();

                if ($familyIdToUpdate !== null) {
                    $updFamSub->execute([$subId, $familyIdToUpdate]);
                }

                $extRef = 'PRISM-RT-' . str_replace('-', '', $d) . '-' . $subId . '-' . random_int(100, 999);
                $insTx->execute([$subId, $uid, $total, $method, $txType, $ts, $extRef]);
                $txId = (int)$pdo->lastInsertId();

                $invNo = 'HD-PRISM-' . str_replace('-', '', $d) . '-' . str_pad((string)$txId, 4, '0', STR_PAD_LEFT);
                $insInv->execute([$txId, $invNo, $price, $vat, $total, $ts]);

                $addedToday++;
                $totalTxAdded++;
                $totalRevAdded += $total;
                $runningNet += $total;

                if ($addedToday >= 8) {
                    break; // Safety cap per day
                }
            }
            $daysTxFilled++;
        }

        $cursor = $cursor->modify('+1 day');
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $e;
}

echo "[2/3] Doanh thu: đã thêm {$totalTxAdded} giao dịch + hóa đơn cho {$daysTxFilled} ngày (tổng thu bổ sung " . format_vnd($totalRevAdded) . ").\n";

// =========================================================================
// STEP 3: Align all demo accounts, 3 cron-bait subs, contracts & pending SV dates to CURDATE()
// =========================================================================

// 3a. saphan@prismmusic.vn -> Free plan, no pending SV, not in any Family group
$saphanId = (int)$pdo->query("SELECT ma_nguoi_dung FROM nguoi_dung WHERE email = 'saphan@prismmusic.vn' LIMIT 1")->fetchColumn();
if ($saphanId > 0) {
    $pdo->prepare(
        "UPDATE dang_ky dk
         JOIN goi_dich_vu gd ON gd.ma_goi = dk.ma_goi
         SET dk.trang_thai = 'het_han', dk.ngay_gia_han_ke_tiep = NULL
         WHERE dk.ma_nguoi_dung = ? AND gd.loai_goi <> 'mien_phi' AND dk.trang_thai IN ('dang_hoat_dong','sap_het_han')"
    )->execute([$saphanId]);
    ensure_free_subscription($saphanId);
    $pdo->prepare("DELETE FROM xac_minh_sv WHERE ma_nguoi_dung = ? AND trang_thai = 'cho_duyet'")->execute([$saphanId]);
    $pdo->prepare("DELETE FROM thanh_vien_gd WHERE ma_nguoi_dung = ? AND trang_thai IN ('da_tham_gia','cho_xac_nhan')")->execute([$saphanId]);
}

// 3b. vip@prismmusic.vn -> Cao Cấp tháng active, ngay_ket_thuc = CURDATE() + 12 days (clean 30-day cycle)
$vipId = (int)$pdo->query("SELECT ma_nguoi_dung FROM nguoi_dung WHERE email = 'vip@prismmusic.vn' LIMIT 1")->fetchColumn();
if ($vipId > 0) {
    $vipSubId = (int)$pdo->query(
        "SELECT dk.ma_dang_ky FROM dang_ky dk
         JOIN goi_dich_vu gd ON gd.ma_goi = dk.ma_goi
         WHERE dk.ma_nguoi_dung = {$vipId} AND gd.loai_goi = 'cao_cap' AND gd.chu_ky = 'thang'
         ORDER BY dk.ma_dang_ky DESC LIMIT 1"
    )->fetchColumn();
    if ($vipSubId > 0) {
        $pdo->prepare("UPDATE dang_ky SET trang_thai = 'het_han', ngay_gia_han_ke_tiep = NULL WHERE ma_nguoi_dung = ? AND ma_dang_ky <> ? AND trang_thai IN ('dang_hoat_dong','sap_het_han')")
            ->execute([$vipId, $vipSubId]);
        $pdo->prepare(
            "UPDATE dang_ky
             SET trang_thai = 'dang_hoat_dong',
                 tu_dong_gia_han = 1,
                 ngay_bat_dau = DATE_SUB(CURDATE(), INTERVAL 18 DAY),
                 ngay_ket_thuc = DATE_ADD(CURDATE(), INTERVAL 12 DAY),
                 ngay_gia_han_ke_tiep = DATE_ADD(CURDATE(), INTERVAL 12 DAY),
                 ngay_huy = NULL,
                 ly_do_huy = NULL
             WHERE ma_dang_ky = ?"
        )->execute([$vipSubId]);
    }
}

// 3c. giadinh@prismmusic.vn -> Gia đình active, ngay_ket_thuc = CURDATE() + 15 days + Gia đình nhà Thành active
$gdId = (int)$pdo->query("SELECT ma_nguoi_dung FROM nguoi_dung WHERE email = 'giadinh@prismmusic.vn' LIMIT 1")->fetchColumn();
if ($gdId > 0) {
    $gdSubId = (int)$pdo->query(
        "SELECT dk.ma_dang_ky FROM dang_ky dk
         JOIN goi_dich_vu gd ON gd.ma_goi = dk.ma_goi
         WHERE dk.ma_nguoi_dung = {$gdId} AND gd.loai_goi = 'gia_dinh'
         ORDER BY dk.ma_dang_ky DESC LIMIT 1"
    )->fetchColumn();
    if ($gdSubId > 0) {
        $pdo->prepare("UPDATE dang_ky SET trang_thai = 'het_han', ngay_gia_han_ke_tiep = NULL WHERE ma_nguoi_dung = ? AND ma_dang_ky <> ? AND trang_thai IN ('dang_hoat_dong','sap_het_han')")
            ->execute([$gdId, $gdSubId]);
        $pdo->prepare(
            "UPDATE dang_ky
             SET trang_thai = 'dang_hoat_dong',
                 tu_dong_gia_han = 1,
                 ngay_bat_dau = DATE_SUB(CURDATE(), INTERVAL 15 DAY),
                 ngay_ket_thuc = DATE_ADD(CURDATE(), INTERVAL 15 DAY),
                 ngay_gia_han_ke_tiep = DATE_ADD(CURDATE(), INTERVAL 15 DAY),
                 ngay_huy = NULL,
                 ly_do_huy = NULL
             WHERE ma_dang_ky = ?"
        )->execute([$gdSubId]);
        $pdo->prepare("UPDATE nhom_gia_dinh SET ma_dang_ky = ?, trang_thai = 'hoat_dong' WHERE ma_chu_nhom = ?")
            ->execute([$gdSubId, $gdId]);
    }
}

// 3d. 3 cron-bait subscriptions (sub#718 remind, sub#717 auto-renew, sub#716 expire->Free)
$pdo->exec(
    "UPDATE dang_ky
     SET trang_thai = 'dang_hoat_dong',
         tu_dong_gia_han = 1,
         ngay_bat_dau = DATE_SUB(DATE_ADD(CURDATE(), INTERVAL 2 DAY), INTERVAL 1 MONTH),
         ngay_ket_thuc = DATE_ADD(CURDATE(), INTERVAL 2 DAY),
         ngay_gia_han_ke_tiep = DATE_ADD(CURDATE(), INTERVAL 2 DAY),
         ngay_huy = NULL,
         ly_do_huy = NULL
     WHERE ma_dang_ky = 718"
);
$pdo->exec(
    "UPDATE dang_ky
     SET trang_thai = 'sap_het_han',
         tu_dong_gia_han = 1,
         ngay_bat_dau = DATE_SUB(CURDATE(), INTERVAL 1 MONTH),
         ngay_ket_thuc = CURDATE(),
         ngay_gia_han_ke_tiep = CURDATE(),
         ngay_huy = NULL,
         ly_do_huy = NULL
     WHERE ma_dang_ky = 717"
);
$pdo->exec(
    "UPDATE dang_ky
     SET trang_thai = 'sap_het_han',
         tu_dong_gia_han = 0,
         ngay_bat_dau = DATE_SUB(DATE_SUB(CURDATE(), INTERVAL 1 DAY), INTERVAL 1 MONTH),
         ngay_ket_thuc = DATE_SUB(CURDATE(), INTERVAL 1 DAY),
         ngay_gia_han_ke_tiep = NULL
     WHERE ma_dang_ky = 716"
);

// 3e. Refresh pending student verifications (`cho_duyet`) ngay_nop to within the last 1-3 days
$pendingSvIds = array_map(
    'intval',
    $pdo->query("SELECT ma_xac_minh FROM xac_minh_sv WHERE trang_thai = 'cho_duyet' ORDER BY ma_xac_minh ASC")->fetchAll(PDO::FETCH_COLUMN)
);
$updSvDate = $pdo->prepare("UPDATE xac_minh_sv SET ngay_nop = ? WHERE ma_xac_minh = ? AND trang_thai = 'cho_duyet'");
$svCount = count($pendingSvIds);
foreach ($pendingSvIds as $idx => $svId) {
    // Spread naturally from 3 days ago up to 1 day ago (most recent ID newest)
    $daysAgo = ($svCount > 1) ? (3 - (int)floor(($idx / ($svCount - 1)) * 2)) : 1;
    $targetDay = $todayDt->modify("-{$daysAgo} days")->format('Y-m-d');
    $hour = 9 + (($idx * 2) % 11);
    $min = 12 + (($idx * 13) % 45);
    $sec = 10 + (($idx * 7) % 45);
    $newNop = sprintf('%s %02d:%02d:%02d', $targetDay, $hour, $min, $sec);
    $updSvDate->execute([$newNop, $svId]);
}

// 3f. Ensure pending song 'Bật Nó Lên (Acoustic Session)' remains cho_duyet with 0 plays
$pdo->exec("UPDATE bai_hat SET trang_thai = 'cho_duyet', luot_nghe = 0 WHERE ten_bai_hat = 'Bật Nó Lên (Acoustic Session)'");

echo "[3/3] Đã căn chỉnh 4 tài khoản demo, 3 gói mồi cron, 2 hợp đồng và {$svCount} hồ sơ SV chờ duyệt theo CURDATE() ({$today}).\n\n";

// =========================================================================
// SUMMARY REPORT
// =========================================================================
$todayFin = prism_calc_financial_window($today, $today);
$fin7d = prism_calc_financial_window($todayDt->modify('-6 days')->format('Y-m-d'), $today);
$fin30d = prism_calc_financial_window($todayDt->modify('-29 days')->format('Y-m-d'), $today);

echo "==================== TÓM TẮT KIỂM TRA NHANH ====================\n";
echo sprintf(
    "Hôm nay (%s): %d lượt nghe | %d giao dịch | Thu ròng: %s | Bản quyền: %s | Lợi nhuận ròng: %s\n",
    format_date($today),
    (int)$todayFin['listens'],
    (int)$todayFin['tx_count'],
    format_vnd($todayFin['net_rev']),
    format_vnd($todayFin['royalty_cost']),
    format_vnd($todayFin['net_profit'])
);
echo sprintf(
    "7 ngày gần nhất : %d lượt nghe | %d giao dịch | Thu ròng: %s | Bản quyền: %s | Lợi nhuận ròng: %s\n",
    (int)$fin7d['listens'],
    (int)$fin7d['tx_count'],
    format_vnd($fin7d['net_rev']),
    format_vnd($fin7d['royalty_cost']),
    format_vnd($fin7d['net_profit'])
);
echo sprintf(
    "30 ngày gần nhất: %d lượt nghe | %d giao dịch | Thu ròng: %s | Bản quyền: %s | Lợi nhuận ròng: %s\n",
    (int)$fin30d['listens'],
    (int)$fin30d['tx_count'],
    format_vnd($fin30d['net_rev']),
    format_vnd($fin30d['royalty_cost']),
    format_vnd($fin30d['net_profit'])
);

// Verify no day in last 14 days has negative profit or 0 listens
$negDays = 0;
$zeroListenDays = 0;
for ($i = 13; $i >= 0; $i--) {
    $d = $todayDt->modify("-{$i} days")->format('Y-m-d');
    $df = prism_calc_financial_window($d, $d);
    if ($df['net_profit'] <= 0) $negDays++;
    if ($df['listens'] <= 0) $zeroListenDays++;
}
echo "Kiểm tra 14 ngày liên tiếp gần nhất: ngày âm lợi nhuận = {$negDays}, ngày 0 lượt nghe = {$zeroListenDays}\n\n";

echo "--- 4 tài khoản demo ---\n";
foreach (['saphan@prismmusic.vn', 'vip@prismmusic.vn', 'giadinh@prismmusic.vn', 'provider2@prismmusic.vn'] as $em) {
    $u = $pdo->prepare("SELECT ma_nguoi_dung, ho_ten, email, trang_thai FROM nguoi_dung WHERE email = ? LIMIT 1");
    $u->execute([$em]);
    $u = $u->fetch();
    $uid = (int)$u['ma_nguoi_dung'];
    if ($em === 'provider2@prismmusic.vn') {
        $hd = $pdo->query("SELECT so_hop_dong, trang_thai, ngay_ket_thuc, DATEDIFF(ngay_ket_thuc, CURDATE()) AS d FROM hop_dong_ban_quyen WHERE ma_nha_cung_cap = {$uid} ORDER BY ma_hop_dong DESC LIMIT 1")->fetch();
        $pend = (int)$pdo->query("SELECT COUNT(*) FROM bai_hat bh JOIN nghe_si ns ON ns.ma_nghe_si=bh.ma_nghe_si WHERE ns.ma_nguoi_dung={$uid} AND bh.trang_thai='cho_duyet'")->fetchColumn();
        echo sprintf("  %s (%s): HĐ %s [%s, hạn %s, còn %d ngày] | Bài chờ duyệt: %d\n",
            $u['email'], $u['ho_ten'], $hd['so_hop_dong'], $hd['trang_thai'], format_date($hd['ngay_ket_thuc']), $hd['d'], $pend);
    } else {
        $sub = $pdo->query("SELECT gd.ten_goi, dk.trang_thai, dk.ngay_ket_thuc, DATEDIFF(dk.ngay_ket_thuc, CURDATE()) AS d FROM dang_ky dk JOIN goi_dich_vu gd ON gd.ma_goi=dk.ma_goi WHERE dk.ma_nguoi_dung={$uid} AND dk.trang_thai IN ('dang_hoat_dong','sap_het_han') ORDER BY dk.ma_dang_ky DESC LIMIT 1")->fetch();
        $svPend = (int)$pdo->query("SELECT COUNT(*) FROM xac_minh_sv WHERE ma_nguoi_dung={$uid} AND trang_thai='cho_duyet'")->fetchColumn();
        $famOwn = $pdo->query("SELECT ten_nhom, trang_thai FROM nhom_gia_dinh WHERE ma_chu_nhom={$uid} LIMIT 1")->fetch();
        $famMem = (int)$pdo->query("SELECT COUNT(*) FROM thanh_vien_gd WHERE ma_nguoi_dung={$uid} AND trang_thai IN ('da_tham_gia','cho_xac_nhan')")->fetchColumn();
        echo sprintf("  %s (%s): Gói %s [%s, hạn %s%s] | SV chờ duyệt: %d | Chủ nhóm: %s | Thành viên nhóm khác: %d\n",
            $u['email'], $u['ho_ten'], $sub['ten_goi'] ?? '-', $sub['trang_thai'] ?? '-',
            format_date($sub['ngay_ket_thuc'] ?? null),
            isset($sub['d']) && $sub['d'] !== null ? " (còn {$sub['d']} ngày)" : '',
            $svPend,
            $famOwn ? ($famOwn['ten_nhom'] . ' [' . $famOwn['trang_thai'] . ']') : 'Không',
            $famMem
        );
    }
}

echo "\n--- Hợp đồng HD-BQ-2026-004 (Seoul Wave Records) ---\n";
$hd4 = $pdo->query("SELECT so_hop_dong, trang_thai, ngay_bat_dau, ngay_ket_thuc FROM hop_dong_ban_quyen WHERE so_hop_dong = 'HD-BQ-2026-004'")->fetch();
$powerSong = $pdo->query("SELECT ten_bai_hat, trang_thai, luot_nghe FROM bai_hat WHERE ma_bai_hat = 35")->fetch();
echo sprintf("  %s: [%s, %s → %s] | Bài \"%s\" [%s, %d lượt nghe]\n",
    $hd4['so_hop_dong'], $hd4['trang_thai'], format_date($hd4['ngay_bat_dau']), format_date($hd4['ngay_ket_thuc']),
    $powerSong['ten_bai_hat'], $powerSong['trang_thai'], $powerSong['luot_nghe']);

echo "\n--- 3 gói mồi Quét nhắc hạn và gia hạn ---\n";
foreach ($pdo->query("SELECT dk.ma_dang_ky, nd.ho_ten, gd.ten_goi, dk.trang_thai, dk.tu_dong_gia_han, dk.ngay_ket_thuc, DATEDIFF(dk.ngay_ket_thuc, CURDATE()) AS d FROM dang_ky dk JOIN nguoi_dung nd ON nd.ma_nguoi_dung=dk.ma_nguoi_dung JOIN goi_dich_vu gd ON gd.ma_goi=dk.ma_goi WHERE dk.ma_dang_ky IN (718,717,716) ORDER BY dk.ma_dang_ky DESC")->fetchAll() as $b) {
    echo sprintf("  sub#%d (%s - %s): %s | auto=%d | hạn %s (d=%+d)\n",
        $b['ma_dang_ky'], $b['ho_ten'], $b['ten_goi'], $b['trang_thai'], $b['tu_dong_gia_han'], format_date($b['ngay_ket_thuc']), $b['d']);
}

$svOverdue = (int)$pdo->query("SELECT COUNT(*) FROM xac_minh_sv WHERE trang_thai IN ('da_duyet','tu_choi','het_han') AND url_the_sv IS NOT NULL AND TRIM(url_the_sv)<>'' AND ngay_duyet IS NOT NULL AND ngay_duyet <= DATE_SUB(NOW(), INTERVAL 7 DAY)")->fetchColumn();
$svCleaned = (int)$pdo->query("SELECT COUNT(*) FROM xac_minh_sv WHERE url_the_sv IS NULL")->fetchColumn();
$song39 = $pdo->query("SELECT ma_bai_hat, ten_bai_hat, trang_thai, luot_nghe FROM bai_hat WHERE ten_bai_hat = 'Bật Nó Lên (Acoustic Session)' LIMIT 1")->fetch();
echo "\n--- Hồ sơ SV & Bài chờ duyệt ---\n";
echo "  Hồ sơ SV chờ duyệt: " . count($pendingSvIds) . " (ngày nộp mới nhất trong 1–3 ngày qua)\n";
echo "  Hồ sơ SV đã xóa ảnh bảo mật: {$svCleaned} | Hồ sơ SV quá hạn sẵn sàng dọn: {$svOverdue}\n";
echo sprintf("  Bài chờ duyệt provider2: #%d \"%s\" [%s, %d lượt nghe]\n", $song39['ma_bai_hat'], $song39['ten_bai_hat'], $song39['trang_thai'], $song39['luot_nghe']);
