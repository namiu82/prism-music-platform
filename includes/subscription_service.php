<?php
declare(strict_types=1);

/**
 * Subscription, Proration, Family Group, Student Verification, Checkout, Refund & Cron Job services.
 */

function get_free_plan(): array
{
    $stmt = db()->query("SELECT * FROM goi_dich_vu WHERE loai_goi = 'mien_phi' ORDER BY ma_goi ASC LIMIT 1");
    $plan = $stmt->fetch();
    if ($plan) {
        return $plan;
    }
    return [
        'ma_goi' => 1,
        'ten_goi' => 'Miễn phí',
        'loai_goi' => 'mien_phi',
        'gia' => 0,
        'chu_ky' => 'vinh_vien',
        'so_chu_ky' => 1,
        'chat_luong' => 128,
        'gioi_han_skip' => null,
        'co_quang_cao' => 1,
        'tai_ngoai_tuyen' => 0,
        'so_thanh_vien_toi_da' => 1,
        'yeu_cau_xac_minh' => 0,
    ];
}

function ensure_free_subscription(int $userId): int
{
    $existing = get_active_subscription($userId);
    if ($existing) {
        return (int)$existing['ma_dang_ky'];
    }
    $free = get_free_plan();
    $stmt = db()->prepare(
        "INSERT INTO dang_ky (ma_nguoi_dung, ma_goi, ngay_bat_dau, ngay_ket_thuc, trang_thai, tu_dong_gia_han, ngay_gia_han_ke_tiep, gia_ap_dung)
         VALUES (?, ?, CURDATE(), NULL, 'dang_hoat_dong', 0, NULL, 0)"
    );
    $stmt->execute([$userId, (int)$free['ma_goi']]);
    return (int)db()->lastInsertId();
}

function get_active_subscription(int $userId): ?array
{
    $stmt = db()->prepare(
        "SELECT dk.*, gd.ten_goi, gd.loai_goi, gd.mo_ta AS mo_ta_goi, gd.gia AS gia_goi,
                gd.chu_ky, gd.so_chu_ky, gd.chat_luong, gd.gioi_han_skip, gd.co_quang_cao,
                gd.tai_ngoai_tuyen, gd.so_thanh_vien_toi_da, gd.yeu_cau_xac_minh, gd.so_thang_hieu_luc_xac_minh
         FROM dang_ky dk
         JOIN goi_dich_vu gd ON gd.ma_goi = dk.ma_goi
         WHERE dk.ma_nguoi_dung = ? AND dk.trang_thai IN ('dang_hoat_dong', 'sap_het_han')
         ORDER BY FIELD(gd.loai_goi, 'gia_dinh', 'cao_cap', 'sinh_vien', 'mien_phi'), dk.ma_dang_ky DESC
         LIMIT 1"
    );
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function get_latest_subscription_any(int $userId): ?array
{
    $stmt = db()->prepare(
        "SELECT dk.*, gd.ten_goi, gd.loai_goi, gd.gia AS gia_goi, gd.chu_ky, gd.so_chu_ky,
                gd.chat_luong, gd.gioi_han_skip, gd.co_quang_cao, gd.tai_ngoai_tuyen,
                gd.so_thanh_vien_toi_da, gd.yeu_cau_xac_minh
         FROM dang_ky dk
         JOIN goi_dich_vu gd ON gd.ma_goi = dk.ma_goi
         WHERE dk.ma_nguoi_dung = ?
         ORDER BY dk.ma_dang_ky DESC
         LIMIT 1"
    );
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function get_active_family_membership(int $userId): ?array
{
    $stmt = db()->prepare(
        "SELECT tv.ma_thanh_vien, tv.ma_nhom, tv.ngay_tham_gia,
                ngd.ten_nhom, ngd.ma_chu_nhom, ngd.ma_dang_ky,
                chu.ho_ten AS ten_chu_nhom, chu.email AS email_chu_nhom,
                dk.ngay_bat_dau, dk.ngay_ket_thuc, dk.trang_thai AS trang_thai_dk,
                gd.ma_goi, gd.ten_goi, gd.loai_goi, gd.chat_luong, gd.gioi_han_skip,
                gd.co_quang_cao, gd.tai_ngoai_tuyen, gd.so_thanh_vien_toi_da
         FROM thanh_vien_gd tv
         JOIN nhom_gia_dinh ngd ON ngd.ma_nhom = tv.ma_nhom AND ngd.trang_thai = 'hoat_dong'
         JOIN dang_ky dk ON dk.ma_dang_ky = ngd.ma_dang_ky AND dk.trang_thai IN ('dang_hoat_dong', 'sap_het_han')
         JOIN goi_dich_vu gd ON gd.ma_goi = dk.ma_goi
         JOIN nguoi_dung chu ON chu.ma_nguoi_dung = ngd.ma_chu_nhom
         WHERE tv.ma_nguoi_dung = ? AND tv.trang_thai = 'da_tham_gia'
         ORDER BY tv.ma_thanh_vien DESC
         LIMIT 1"
    );
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function get_pending_family_invitations(int $userId, string $email): array
{
    $stmt = db()->prepare(
        "SELECT tv.*, ngd.ten_nhom, chu.ho_ten AS ten_chu_nhom, chu.email AS email_chu_nhom, dk.ngay_ket_thuc
         FROM thanh_vien_gd tv
         JOIN nhom_gia_dinh ngd ON ngd.ma_nhom = tv.ma_nhom AND ngd.trang_thai = 'hoat_dong'
         JOIN dang_ky dk ON dk.ma_dang_ky = ngd.ma_dang_ky AND dk.trang_thai IN ('dang_hoat_dong', 'sap_het_han')
         JOIN nguoi_dung chu ON chu.ma_nguoi_dung = ngd.ma_chu_nhom
         WHERE tv.trang_thai = 'cho_xac_nhan'
           AND (tv.ma_nguoi_dung = ? OR LOWER(tv.email_moi) = LOWER(?))
         ORDER BY tv.ma_thanh_vien DESC"
    );
    $stmt->execute([$userId, $email]);
    return $stmt->fetchAll();
}

/**
 * Returns an active, unexpired paid subscription (gia > 0) for a user if one exists.
 * Used to prevent inviting/accepting users who already hold a personal paid subscription into a Family Group.
 */
function get_blocking_paid_subscription(int $userId): ?array
{
    $stmt = db()->prepare(
        "SELECT dk.*, gd.ten_goi, gd.loai_goi, gd.gia AS gia_goi
         FROM dang_ky dk
         JOIN goi_dich_vu gd ON gd.ma_goi = dk.ma_goi
         WHERE dk.ma_nguoi_dung = ?
           AND dk.trang_thai IN ('dang_hoat_dong', 'sap_het_han')
           AND gd.gia > 0
           AND (dk.ngay_ket_thuc IS NULL OR dk.ngay_ket_thuc > CURDATE())
         ORDER BY dk.ma_dang_ky DESC
         LIMIT 1"
    );
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Returns the active Family group owned by a user, if any.
 */
function get_owned_active_family_group(int $userId): ?array
{
    $stmt = db()->prepare(
        "SELECT ngd.*, dk.ngay_ket_thuc
         FROM nhom_gia_dinh ngd
         JOIN dang_ky dk ON dk.ma_dang_ky = ngd.ma_dang_ky AND dk.trang_thai IN ('dang_hoat_dong', 'sap_het_han')
         WHERE ngd.ma_chu_nhom = ? AND ngd.trang_thai = 'hoat_dong'
         ORDER BY ngd.ma_nhom DESC
         LIMIT 1"
    );
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Returns read-only roster of an active Family group (Owner first + all joined members).
 */
function get_family_group_roster(int $groupId): array
{
    $ownerStmt = db()->prepare(
        "SELECT ngd.ma_chu_nhom AS ma_nguoi_dung, chu.ho_ten, chu.email, ngd.ngay_tao AS ngay_tham_gia
         FROM nhom_gia_dinh ngd
         JOIN nguoi_dung chu ON chu.ma_nguoi_dung = ngd.ma_chu_nhom
         WHERE ngd.ma_nhom = ?
         LIMIT 1"
    );
    $ownerStmt->execute([$groupId]);
    $owner = $ownerStmt->fetch();

    $roster = [];
    if ($owner) {
        $roster[] = [
            'ma_nguoi_dung' => (int)$owner['ma_nguoi_dung'],
            'ho_ten' => (string)$owner['ho_ten'],
            'email' => (string)$owner['email'],
            'ngay_tham_gia' => $owner['ngay_tham_gia'],
            'is_owner' => true,
        ];
    }

    $mStmt = db()->prepare(
        "SELECT tv.ma_nguoi_dung, COALESCE(nd.ho_ten, tv.email_moi) AS ho_ten,
                COALESCE(nd.email, tv.email_moi) AS email,
                tv.ngay_tham_gia
         FROM thanh_vien_gd tv
         LEFT JOIN nguoi_dung nd ON nd.ma_nguoi_dung = tv.ma_nguoi_dung
         WHERE tv.ma_nhom = ? AND tv.trang_thai = 'da_tham_gia'
         ORDER BY tv.ngay_tham_gia ASC, tv.ma_thanh_vien ASC"
    );
    $mStmt->execute([$groupId]);
    foreach ($mStmt->fetchAll() as $m) {
        $roster[] = [
            'ma_nguoi_dung' => (int)($m['ma_nguoi_dung'] ?? 0),
            'ho_ten' => (string)$m['ho_ten'],
            'email' => (string)$m['email'],
            'ngay_tham_gia' => $m['ngay_tham_gia'],
            'is_owner' => false,
        ];
    }
    return $roster;
}

/**
 * Returns the effective plan & music playback privileges for a customer
 * (accounting for own active plan OR active Family group membership).
 */
function get_effective_entitlement(int $userId): array
{
    $own = get_active_subscription($userId);
    if ($own && $own['loai_goi'] !== 'mien_phi') {
        return [
            'source' => 'own',
            'is_paid' => true,
            'ma_goi' => (int)$own['ma_goi'],
            'ten_goi' => $own['ten_goi'],
            'loai_goi' => $own['loai_goi'],
            'chat_luong' => (int)$own['chat_luong'],
            'gioi_han_skip' => $own['gioi_han_skip'] !== null ? (int)$own['gioi_han_skip'] : null,
            'co_quang_cao' => (int)$own['co_quang_cao'] === 1,
            'tai_ngoai_tuyen' => (int)$own['tai_ngoai_tuyen'] === 1,
            'ngay_ket_thuc' => $own['ngay_ket_thuc'],
            'trang_thai' => $own['trang_thai'],
            'subscription' => $own,
            'family_membership' => null,
        ];
    }

    $fam = get_active_family_membership($userId);
    if ($fam) {
        return [
            'source' => 'family_member',
            'is_paid' => true,
            'ma_goi' => (int)$fam['ma_goi'],
            'ten_goi' => $fam['ten_goi'] . ' (Thành viên nhóm)',
            'loai_goi' => 'gia_dinh',
            'chat_luong' => (int)$fam['chat_luong'],
            'gioi_han_skip' => $fam['gioi_han_skip'] !== null ? (int)$fam['gioi_han_skip'] : null,
            'co_quang_cao' => (int)$fam['co_quang_cao'] === 1,
            'tai_ngoai_tuyen' => (int)$fam['tai_ngoai_tuyen'] === 1,
            'ngay_ket_thuc' => $fam['ngay_ket_thuc'],
            'trang_thai' => $fam['trang_thai_dk'],
            'subscription' => $own,
            'family_membership' => $fam,
        ];
    }

    if (!$own) {
        ensure_free_subscription($userId);
        $own = get_active_subscription($userId);
    }

    $free = $own ?: get_free_plan();
    return [
        'source' => 'own',
        'is_paid' => false,
        'ma_goi' => (int)$free['ma_goi'],
        'ten_goi' => $free['ten_goi'] ?? 'Miễn phí',
        'loai_goi' => 'mien_phi',
        'chat_luong' => (int)($free['chat_luong'] ?? 128),
        'gioi_han_skip' => isset($free['gioi_han_skip']) && $free['gioi_han_skip'] !== null ? (int)$free['gioi_han_skip'] : null,
        'co_quang_cao' => (int)($free['co_quang_cao'] ?? 1) === 1,
        'tai_ngoai_tuyen' => (int)($free['tai_ngoai_tuyen'] ?? 0) === 1,
        'ngay_ket_thuc' => $free['ngay_ket_thuc'] ?? null,
        'trang_thai' => $free['trang_thai'] ?? 'dang_hoat_dong',
        'subscription' => $own,
        'family_membership' => null,
    ];
}

function get_latest_student_verification(int $userId): ?array
{
    $stmt = db()->prepare(
        'SELECT x.*, nd.ho_ten AS ten_nguoi_duyet
         FROM xac_minh_sv x
         LEFT JOIN nguoi_dung nd ON nd.ma_nguoi_dung = x.nguoi_duyet
         WHERE x.ma_nguoi_dung = ?
         ORDER BY x.ma_xac_minh DESC
         LIMIT 1'
    );
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function get_valid_student_verification(int $userId): ?array
{
    $stmt = db()->prepare(
        "SELECT * FROM xac_minh_sv
         WHERE ma_nguoi_dung = ?
           AND trang_thai = 'da_duyet'
           AND (ngay_het_han IS NULL OR ngay_het_han >= CURDATE())
         ORDER BY ma_xac_minh DESC
         LIMIT 1"
    );
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function compute_cycle_end_date(string $startDate, string $chuKy, int $soChuKy): ?string
{
    if ($chuKy === 'vinh_vien') {
        return null;
    }
    $dt = new DateTimeImmutable($startDate);
    $n = max(1, $soChuKy);
    if ($chuKy === 'thang') {
        return $dt->modify("+{$n} month")->format('Y-m-d');
    }
    if ($chuKy === 'nam') {
        return $dt->modify("+{$n} year")->format('Y-m-d');
    }
    return $dt->modify('+1 month')->format('Y-m-d');
}

/**
 * Returns true if an active paid subscription has been cancelled by the user
 * (auto-renew turned off + cancellation recorded, still active until ngay_ket_thuc).
 */
function is_subscription_scheduled_cancel(?array $sub): bool
{
    if (!$sub || ($sub['loai_goi'] ?? '') === 'mien_phi') {
        return false;
    }
    $status = (string)($sub['trang_thai'] ?? '');
    if (!in_array($status, ['dang_hoat_dong', 'sap_het_han'], true)) {
        return false;
    }
    return (int)($sub['tu_dong_gia_han'] ?? 0) === 0
        && (!empty($sub['ngay_huy']) || !empty($sub['ly_do_huy']));
}

/**
 * Returns the privilege tier for plan upgrade/downgrade enforcement:
 *   0 = Miễn phí
 *   1 = Sinh viên (29k/tháng)
 *   2 = Cao Cấp (59k/tháng & 590k/năm — distinguished by cycle duration)
 *   3 = Gia đình (99k/tháng, 6 accounts — highest tier!)
 */
function getPlanTier(array $plan): int
{
    $loai = (string)($plan['loai_goi'] ?? 'mien_phi');
    return match ($loai) {
        'mien_phi' => 0,
        'sinh_vien' => 1,
        'cao_cap' => 2,
        'gia_dinh' => 3,
        default => 1,
    };
}

/**
 * Backwards-compatible alias for getPlanTier().
 */
function get_plan_tier_rank(array $plan): int
{
    return getPlanTier($plan);
}

/**
 * Returns the nominal cycle duration in days for a plan (30 per month, 365 per year).
 */
function getPlanDurationDays(array $plan): int
{
    $chuKy = (string)($plan['chu_ky'] ?? 'thang');
    $soChuKy = max(1, (int)($plan['so_chu_ky'] ?? 1));
    return match ($chuKy) {
        'vinh_vien' => 0,
        'nam' => 365 * $soChuKy,
        'thang' => 30 * $soChuKy,
        default => 30 * $soChuKy,
    };
}

/**
 * Enforces privilege-based tier rules:
 * - Always allows upgrading to a higher tier (e.g., Cao Cấp 1 Năm [tier 2] -> Gia đình [tier 3]).
 * - Within the same tier (e.g., Cao Cấp tháng -> Cao Cấp 1 Năm), allows upgrading to a longer cycle,
 *   and blocks downgrading to a shorter cycle while the longer plan is still active.
 * - Blocks downgrading to any lower tier while a higher-tier plan is still active.
 */
function can_purchase_plan(int $userId, array $targetPlan): array
{
    if (($targetPlan['loai_goi'] ?? '') === 'mien_phi') {
        return ['allowed' => false, 'mode' => 'free', 'reason' => 'Gói Miễn phí không cần thanh toán.', 'current_end_date' => null];
    }

    $current = get_active_subscription($userId);
    if (!$current || ($current['loai_goi'] ?? '') === 'mien_phi') {
        return ['allowed' => true, 'mode' => 'new', 'reason' => null, 'current_end_date' => null];
    }

    $curEndDate = !empty($current['ngay_ket_thuc']) ? (string)$current['ngay_ket_thuc'] : null;

    if ((int)$current['ma_goi'] === (int)$targetPlan['ma_goi']) {
        return ['allowed' => true, 'mode' => 'extend', 'reason' => null, 'current_end_date' => $curEndDate];
    }

    $curTier = getPlanTier($current);
    $targetTier = getPlanTier($targetPlan);
    $curDays = getPlanDurationDays($current);
    $targetDays = getPlanDurationDays($targetPlan);

    $isDowngrade = ($targetTier < $curTier) || ($targetTier === $curTier && $targetDays < $curDays);

    if ($isDowngrade) {
        $expStr = $curEndDate ? format_date($curEndDate) : 'cuối chu kỳ';
        $reason = 'Gói này thấp hơn gói hiện tại (' . $current['ten_goi'] . '). Hủy gia hạn gói hiện tại để chuyển xuống gói này sau ngày ' . $expStr . '.';
        return [
            'allowed' => false,
            'mode' => 'blocked_downgrade',
            'reason' => $reason,
            'current_end_date' => $curEndDate,
        ];
    }

    return ['allowed' => true, 'mode' => 'upgrade', 'reason' => null, 'current_end_date' => $curEndDate];
}

/**
 * Calculates checkout breakdown:
 * - Case A ($remainingValue < $targetPrice): Monetary proration discount ($payable = $targetPrice - $remainingValue).
 * - Case B ($remainingValue >= $targetPrice): Spotify-standard Time Conversion ($payable = 0, converted days >= target cycle).
 */
function calculate_checkout_summary(int $userId, array $targetPlan): array
{
    $current = get_active_subscription($userId);
    $purchaseCheck = can_purchase_plan($userId, $targetPlan);
    $basePrice = (float)$targetPlan['gia'];
    $targetDurationDays = max(1, getPlanDurationDays($targetPlan));
    $targetDailyRate = $basePrice / $targetDurationDays;
    $vatPercent = max(0.0, (float)get_config('thue_vat_phan_tram', '0'));

    $prorationCredit = 0.0;
    $remainingDays = 0;
    $remainingValue = 0.0;
    $currentDurationDays = 0;
    $isTimeConversion = false;
    $convertedDays = 0;
    $txType = 'dang_ky_moi';
    $oldPlanName = null;

    $today = date('Y-m-d');
    $projectedStart = $today;
    $projectedEndDate = compute_cycle_end_date($projectedStart, (string)$targetPlan['chu_ky'], (int)$targetPlan['so_chu_ky']);

    if ($current && $current['loai_goi'] !== 'mien_phi') {
        if ($purchaseCheck['mode'] === 'extend') {
            $txType = 'gia_han';
            if (!empty($current['ngay_ket_thuc']) && $current['ngay_ket_thuc'] >= $today) {
                $projectedStart = (string)$current['ngay_ket_thuc'];
            }
            $projectedEndDate = compute_cycle_end_date($projectedStart, (string)$targetPlan['chu_ky'], (int)$targetPlan['so_chu_ky']);
        } elseif ($purchaseCheck['mode'] === 'upgrade') {
            $txType = 'nang_cap';
            $oldPlanName = (string)$current['ten_goi'];
            $curPrice = (float)($current['gia_ap_dung'] ?: $current['gia_goi']);
            $currentDurationDays = max(1, getPlanDurationDays($current));

            if (!empty($current['ngay_ket_thuc'])) {
                $end = new DateTimeImmutable((string)$current['ngay_ket_thuc']);
                $todayDt = new DateTimeImmutable($today);
                if ($end > $todayDt) {
                    $remainingDays = (int)$todayDt->diff($end)->days;
                    $currentDailyRate = $curPrice / $currentDurationDays;
                    $remainingValue = (float)round($remainingDays * $currentDailyRate);
                }
            }

            if ($remainingValue >= $basePrice && $basePrice > 0) {
                // Case B: Spotify Time Conversion — $payable = 0 VND, convert balance into extended days
                $isTimeConversion = true;
                $convertedDays = max($targetDurationDays, (int)floor($remainingValue / $targetDailyRate));
                $prorationCredit = $basePrice;
                $projectedEndDate = (new DateTimeImmutable($today))->modify("+{$convertedDays} days")->format('Y-m-d');
            } else {
                // Case A: Standard Proration — deduct $remainingValue from $basePrice
                $prorationCredit = min($basePrice, $remainingValue);
                $projectedEndDate = compute_cycle_end_date($today, (string)$targetPlan['chu_ky'], (int)$targetPlan['so_chu_ky']);
            }
        }
    }

    if ($isTimeConversion) {
        $subtotal = 0.0;
        $vatAmount = 0.0;
        $total = 0.0;
    } else {
        $subtotal = max(0.0, $basePrice - $prorationCredit);
        $vatAmount = round($subtotal * ($vatPercent / 100));
        $total = $subtotal + $vatAmount;
    }

    return [
        'base_price' => $basePrice,
        'proration_credit' => $prorationCredit,
        'remaining_days' => $remainingDays,
        'remaining_value' => $remainingValue,
        'total_days' => $currentDurationDays,
        'target_duration_days' => $targetDurationDays,
        'target_daily_rate' => $targetDailyRate,
        'is_time_conversion' => $isTimeConversion,
        'converted_days' => $convertedDays,
        'old_plan_name' => $oldPlanName,
        'tien_truoc_thue' => $subtotal,
        'vat_percent' => $vatPercent,
        'tien_thue' => $vatAmount,
        'tong_tien' => $total,
        'loai_giao_dich' => $txType,
        'current_sub' => $current,
        'can_purchase' => $purchaseCheck['allowed'],
        'purchase_mode' => $purchaseCheck['mode'],
        'block_reason' => $purchaseCheck['reason'],
        'current_end_date' => $purchaseCheck['current_end_date'] ?? null,
        'projected_end_date' => $projectedEndDate,
    ];
}

/**
 * Executes payment checkout, creates dang_ky, giao_dich, hoa_don, family group if applicable, and notification.
 */
function process_plan_checkout(
    int $userId,
    int $planId,
    string $method,
    string $simulateResult = 'thanh_cong',
    bool $autoRenew = true
): array {
    $allowedMethods = ['the_ngan_hang', 'vi_dien_tu', 'qr_ngan_hang', 'quy_doi_so_du'];
    if (!in_array($method, $allowedMethods, true)) {
        return ['ok' => false, 'error' => 'Phương thức thanh toán không hợp lệ.'];
    }

    $stmt = db()->prepare("SELECT * FROM goi_dich_vu WHERE ma_goi = ? AND trang_thai = 'dang_ban' LIMIT 1");
    $stmt->execute([$planId]);
    $plan = $stmt->fetch();
    if (!$plan) {
        return ['ok' => false, 'error' => 'Gói dịch vụ không tồn tại hoặc đã ngừng bán.'];
    }

    if ($plan['loai_goi'] === 'mien_phi') {
        return ['ok' => false, 'error' => 'Gói Miễn phí không cần thanh toán.'];
    }

    $studentVerificationId = null;
    if ((int)$plan['yeu_cau_xac_minh'] === 1) {
        $sv = get_valid_student_verification($userId);
        if (!$sv) {
            return [
                'ok' => false,
                'error' => 'Gói Sinh viên yêu cầu hồ sơ thẻ sinh viên đã được Quản trị viên phê duyệt và còn hiệu lực.',
            ];
        }
        $studentVerificationId = (int)$sv['ma_xac_minh'];
    }

    $summary = calculate_checkout_summary($userId, $plan);
    if (!$summary['can_purchase']) {
        return [
            'ok' => false,
            'error' => (string)($summary['block_reason'] ?: 'Không thể chuyển xuống gói thấp hơn khi gói hiện tại vẫn còn hiệu lực.'),
        ];
    }

    $isTimeConversion = !empty($summary['is_time_conversion']) && (float)$summary['tong_tien'] <= 0;
    if ($method === 'quy_doi_so_du' && !$isTimeConversion) {
        return ['ok' => false, 'error' => 'Giao dịch này không đủ điều kiện quy đổi số dư 0đ.'];
    }

    $current = $summary['current_sub'];
    // Keep MySQL ENUM untouched: store 'vi_dien_tu' + PRISM-CV- prefix for balance conversion (rendered as "Quy đổi số dư")
    $dbMethod = $isTimeConversion ? 'vi_dien_tu' : $method;
    $refPrefix = $isTimeConversion ? 'CV' : strtoupper(substr($method, 0, 2));
    $extRef = 'PRISM-' . $refPrefix . '-' . date('YmdHis') . '-' . random_int(100, 999);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($simulateResult === 'that_bai' && !$isTimeConversion) {
            $refSubId = $current ? (int)$current['ma_dang_ky'] : ensure_free_subscription($userId);
            $txStmt = $pdo->prepare(
                "INSERT INTO giao_dich (ma_dang_ky, ma_nguoi_dung, ma_giao_dich_goc, so_tien, don_vi_tien_te, phuong_thuc, loai_giao_dich, trang_thai, ma_giao_dich_ngoai)
                 VALUES (?, ?, NULL, ?, 'VND', ?, ?, 'that_bai', ?)"
            );
            $txStmt->execute([
                $refSubId,
                $userId,
                $summary['tong_tien'],
                $dbMethod,
                $summary['loai_giao_dich'],
                $extRef,
            ]);

            create_notification(
                $userId,
                'Thanh toán không thành công',
                'Giao dịch ' . $extRef . ' cho gói ' . $plan['ten_goi'] . ' (' . format_vnd($summary['tong_tien']) . ') bị từ chối. Vui lòng thử lại.',
                'thanh_toan'
            );

            $pdo->commit();
            return [
                'ok' => false,
                'failed_sim' => true,
                'error' => 'Giao dịch thanh toán thất bại (' . $extRef . ').',
            ];
        }

        // Determine start/end dates
        $today = date('Y-m-d');
        if ($isTimeConversion && !empty($summary['converted_days'])) {
            $convertedDays = (int)$summary['converted_days'];
            $endDate = (new DateTimeImmutable($today))->modify("+{$convertedDays} days")->format('Y-m-d');
        } else {
            $startDate = $today;
            if (
                $summary['loai_giao_dich'] === 'gia_han'
                && $current
                && !empty($current['ngay_ket_thuc'])
                && $current['ngay_ket_thuc'] >= $today
            ) {
                $startDate = (string)$current['ngay_ket_thuc'];
            }
            $endDate = compute_cycle_end_date($startDate, (string)$plan['chu_ky'], (int)$plan['so_chu_ky']);
        }
        $nextRenewDate = ($autoRenew && $endDate !== null) ? $endDate : null;

        // Deactivate previous active subscriptions
        if ($current) {
            $oldStatus = ($summary['loai_giao_dich'] === 'gia_han') ? 'het_han' : 'da_huy';
            $cancelReason = $isTimeConversion
                ? ('Quy đổi số dư nâng cấp lên gói ' . $plan['ten_goi'] . ' (' . (int)$summary['converted_days'] . ' ngày)')
                : (($summary['loai_giao_dich'] === 'nang_cap')
                    ? 'Nâng cấp lên gói ' . $plan['ten_goi']
                    : (($summary['loai_giao_dich'] === 'gia_han') ? null : 'Chuyển sang gói ' . $plan['ten_goi']));
            $updOld = $pdo->prepare(
                "UPDATE dang_ky
                 SET trang_thai = ?, tu_dong_gia_han = 0, ngay_gia_han_ke_tiep = NULL,
                     ngay_huy = CASE WHEN ? = 'da_huy' THEN NOW() ELSE ngay_huy END,
                     ly_do_huy = COALESCE(?, ly_do_huy)
                 WHERE ma_nguoi_dung = ? AND trang_thai IN ('dang_hoat_dong', 'sap_het_han')"
            );
            $updOld->execute([$oldStatus, $oldStatus, $cancelReason, $userId]);
        }

        // Insert new subscription
        $subStmt = $pdo->prepare(
            "INSERT INTO dang_ky (ma_nguoi_dung, ma_goi, ma_xac_minh, ngay_bat_dau, ngay_ket_thuc, trang_thai, tu_dong_gia_han, ngay_gia_han_ke_tiep, gia_ap_dung)
             VALUES (?, ?, ?, ?, ?, 'dang_hoat_dong', ?, ?, ?)"
        );
        $subStmt->execute([
            $userId,
            (int)$plan['ma_goi'],
            $studentVerificationId,
            $today,
            $endDate,
            $autoRenew ? 1 : 0,
            $nextRenewDate,
            $plan['gia'],
        ]);
        $newSubId = (int)$pdo->lastInsertId();

        // Family group provisioning / re-linking
        if ($plan['loai_goi'] === 'gia_dinh') {
            $gStmt = $pdo->prepare('SELECT ma_nhom FROM nhom_gia_dinh WHERE ma_chu_nhom = ? ORDER BY ma_nhom DESC LIMIT 1');
            $gStmt->execute([$userId]);
            $existingGroup = $gStmt->fetch();
            if ($existingGroup) {
                $pdo->prepare("UPDATE nhom_gia_dinh SET ma_dang_ky = ?, trang_thai = 'hoat_dong' WHERE ma_nhom = ?")
                    ->execute([$newSubId, (int)$existingGroup['ma_nhom']]);
            } else {
                $uStmt = $pdo->prepare('SELECT ho_ten FROM nguoi_dung WHERE ma_nguoi_dung = ?');
                $uStmt->execute([$userId]);
                $ownerName = (string)$uStmt->fetchColumn();
                $pdo->prepare("INSERT INTO nhom_gia_dinh (ma_chu_nhom, ma_dang_ky, ten_nhom, trang_thai) VALUES (?, ?, ?, 'hoat_dong')")
                    ->execute([$userId, $newSubId, 'Nhóm Gia đình của ' . $ownerName]);
            }
        } else {
            // If user switched away from Family plan, lock any active group they owned
            $pdo->prepare("UPDATE nhom_gia_dinh SET trang_thai = 'tam_khoa' WHERE ma_chu_nhom = ? AND trang_thai = 'hoat_dong'")
                ->execute([$userId]);
        }

        // Insert successful transaction
        $txStmt = $pdo->prepare(
            "INSERT INTO giao_dich (ma_dang_ky, ma_nguoi_dung, ma_giao_dich_goc, so_tien, don_vi_tien_te, phuong_thuc, loai_giao_dich, trang_thai, ma_giao_dich_ngoai)
             VALUES (?, ?, NULL, ?, 'VND', ?, ?, 'thanh_cong', ?)"
        );
        $txStmt->execute([
            $newSubId,
            $userId,
            $summary['tong_tien'],
            $dbMethod,
            $summary['loai_giao_dich'],
            $extRef,
        ]);
        $txId = (int)$pdo->lastInsertId();

        // Insert invoice
        $invoiceNumber = 'HD-PRISM-' . date('Ymd') . '-' . str_pad((string)$txId, 4, '0', STR_PAD_LEFT);
        $invStmt = $pdo->prepare(
            "INSERT INTO hoa_don (ma_giao_dich, so_hoa_don, tien_truoc_thue, tien_thue, tong_tien, trang_thai)
             VALUES (?, ?, ?, ?, ?, 'da_xuat')"
        );
        $invStmt->execute([
            $txId,
            $invoiceNumber,
            $summary['tien_truoc_thue'],
            $summary['tien_thue'],
            $summary['tong_tien'],
        ]);
        $invoiceId = (int)$pdo->lastInsertId();

        // Create customer & admin notifications
        if ($isTimeConversion) {
            create_notification(
                $userId,
                'Chuyển đổi thành công sang gói ' . $plan['ten_goi'],
                'Số dư gói ' . $summary['old_plan_name'] . ' (' . (int)$summary['remaining_days'] . ' ngày còn lại ≈ ' . format_vnd($summary['remaining_value']) . ') đã được quy đổi thành ' . (int)$summary['converted_days'] . ' ngày sử dụng gói ' . $plan['ten_goi'] . ' (hết hạn mới: ' . format_date($endDate) . ', thanh toán: 0đ).',
                'dang_ky'
            );
        } else {
            create_notification(
                $userId,
                'Thanh toán thành công gói ' . $plan['ten_goi'],
                'Gói ' . $plan['ten_goi'] . ' đã được kích hoạt đến ngày ' . format_date($endDate) . '. Số tiền: ' . format_vnd($summary['tong_tien']) . '. Hóa đơn: ' . $invoiceNumber . '.',
                'thanh_toan'
            );
        }
        $uNameStmt = $pdo->prepare('SELECT ho_ten FROM nguoi_dung WHERE ma_nguoi_dung = ?');
        $uNameStmt->execute([$userId]);
        $buyerName = (string)($uNameStmt->fetchColumn() ?: ('Khách hàng #' . $userId));
        notify_all_admins(
            $isTimeConversion
                ? ('Quy đổi số dư nâng cấp gói ' . $plan['ten_goi'])
                : ('Giao dịch ' . tx_type_label($summary['loai_giao_dich']) . ' gói ' . $plan['ten_goi']),
            $isTimeConversion
                ? ($buyerName . ' vừa chuyển đổi từ ' . $summary['old_plan_name'] . ' sang ' . $plan['ten_goi'] . ' bằng quy đổi số dư (' . (int)$summary['converted_days'] . ' ngày, 0đ, mã ' . $extRef . ').')
                : ($buyerName . ' vừa thanh toán ' . format_vnd($summary['tong_tien']) . ' cho gói ' . $plan['ten_goi'] . ' (HĐ: ' . $invoiceNumber . ').'),
            'thanh_toan'
        );

        $pdo->commit();

        return [
            'ok' => true,
            'is_time_conversion' => $isTimeConversion,
            'converted_days' => (int)$summary['converted_days'],
            'ma_dang_ky' => $newSubId,
            'ma_giao_dich' => $txId,
            'ma_hoa_don' => $invoiceId,
            'so_hoa_don' => $invoiceNumber,
            'ma_giao_dich_ngoai' => $extRef,
            'ten_goi' => $plan['ten_goi'],
            'tong_tien' => $summary['tong_tien'],
            'ngay_ket_thuc' => $endDate,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => 'Lỗi xử lý giao dịch: ' . $e->getMessage()];
    }
}

/**
 * Refunds a successful non-refund transaction: creates child refund tx, marks original tx & invoice refunded,
 * cancels subscription and falls back user to Free plan.
 */
function refund_transaction(int $txId, int $adminId, string $reason = ''): array
{
    $pdo = db();
    $stmt = $pdo->prepare(
        "SELECT gd.*, dk.ma_goi, g.ten_goi, g.loai_goi
         FROM giao_dich gd
         JOIN dang_ky dk ON dk.ma_dang_ky = gd.ma_dang_ky
         JOIN goi_dich_vu g ON g.ma_goi = dk.ma_goi
         WHERE gd.ma_giao_dich = ?
         LIMIT 1"
    );
    $stmt->execute([$txId]);
    $tx = $stmt->fetch();

    if (!$tx) {
        return ['ok' => false, 'error' => 'Không tìm thấy giao dịch.'];
    }
    if ($tx['loai_giao_dich'] === 'hoan_tien') {
        return ['ok' => false, 'error' => 'Không thể hoàn tiền cho giao dịch hoàn tiền.'];
    }
    if ($tx['trang_thai'] !== 'thanh_cong') {
        return ['ok' => false, 'error' => 'Chỉ có thể hoàn tiền cho giao dịch đang ở trạng thái Thành công.'];
    }

    $pdo->beginTransaction();
    try {
        // 1. Mark original tx & invoice refunded
        $pdo->prepare("UPDATE giao_dich SET trang_thai = 'da_hoan_tien' WHERE ma_giao_dich = ?")->execute([$txId]);
        $pdo->prepare("UPDATE hoa_don SET trang_thai = 'da_hoan_tien' WHERE ma_giao_dich = ?")->execute([$txId]);

        // 2. Insert child refund transaction referencing ma_giao_dich_goc
        $rfRef = 'PRISM-RF-' . $txId . '-' . date('His');
        $pdo->prepare(
            "INSERT INTO giao_dich (ma_dang_ky, ma_nguoi_dung, ma_giao_dich_goc, so_tien, don_vi_tien_te, phuong_thuc, loai_giao_dich, trang_thai, ma_giao_dich_ngoai)
             VALUES (?, ?, ?, ?, 'VND', ?, 'hoan_tien', 'thanh_cong', ?)"
        )->execute([
            (int)$tx['ma_dang_ky'],
            (int)$tx['ma_nguoi_dung'],
            $txId,
            $tx['so_tien'],
            $tx['phuong_thuc'],
            $rfRef,
        ]);

        // 3. Cancel associated subscription
        $cancelText = 'Hoàn tiền (Admin #' . $adminId . ')' . ($reason !== '' ? ': ' . $reason : '');
        $pdo->prepare(
            "UPDATE dang_ky
             SET trang_thai = 'da_huy', tu_dong_gia_han = 0, ngay_gia_han_ke_tiep = NULL, ngay_huy = NOW(), ly_do_huy = ?
             WHERE ma_dang_ky = ?"
        )->execute([$cancelText, (int)$tx['ma_dang_ky']]);

        // Dissolve family group linked to this subscription
        if ($tx['loai_goi'] === 'gia_dinh') {
            $pdo->prepare("UPDATE nhom_gia_dinh SET trang_thai = 'da_giai_tan' WHERE ma_dang_ky = ?")
                ->execute([(int)$tx['ma_dang_ky']]);
        }

        // 4. Fallback user to Free plan if no active subscription remains
        ensure_free_subscription((int)$tx['ma_nguoi_dung']);

        // 5. Notify customer
        create_notification(
            (int)$tx['ma_nguoi_dung'],
            'Giao dịch đã được hoàn tiền',
            'Giao dịch #' . $txId . ' (' . format_vnd($tx['so_tien']) . ' — gói ' . $tx['ten_goi'] . ') đã được hoàn tiền. Mã hoàn tiền: ' . $rfRef . '. Tài khoản đã chuyển về gói Miễn phí.',
            'thanh_toan'
        );

        $pdo->commit();
        return ['ok' => true, 'refund_ref' => $rfRef];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => 'Lỗi khi hoàn tiền: ' . $e->getMessage()];
    }
}

/**
 * Permanently deletes student ID card images stored beyond `so_ngay_luu_anh_sv` days
 * after review (da_duyet / tu_choi / het_han) to protect personal data.
 * Strictly validates realpath inside `uploads/student_cards/`, preserves all verification metadata,
 * and skips unlinking a physical file if another pending record still references the exact same file.
 */
function cleanupExpiredStudentCardImages(PDO $pdo): array
{
    $cfgStmt = $pdo->prepare("SELECT gia_tri FROM cau_hinh_he_thong WHERE khoa_cau_hinh = 'so_ngay_luu_anh_sv' LIMIT 1");
    $cfgStmt->execute();
    $rawDays = $cfgStmt->fetchColumn();
    $retentionDays = ($rawDays !== false && $rawDays !== null && $rawDays !== '')
        ? max(0, min(30, (int)$rawDays))
        : 7;

    $dateCond = $retentionDays === 0
        ? 'ngay_duyet <= NOW()'
        : "ngay_duyet <= DATE_SUB(NOW(), INTERVAL {$retentionDays} DAY)";

    $stmt = $pdo->query(
        "SELECT ma_xac_minh, url_the_sv
         FROM xac_minh_sv
         WHERE trang_thai IN ('da_duyet', 'tu_choi', 'het_han')
           AND url_the_sv IS NOT NULL
           AND TRIM(url_the_sv) <> ''
           AND ngay_duyet IS NOT NULL
           AND {$dateCond}"
    );
    $rows = $stmt->fetchAll();

    $allowedDir = realpath(PRISM_ROOT . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'student_cards');
    $allowedPrefix = $allowedDir !== false ? strtolower(rtrim($allowedDir, "\\/") . DIRECTORY_SEPARATOR) : '';

    $updStmt = $pdo->prepare('UPDATE xac_minh_sv SET url_the_sv = NULL WHERE ma_xac_minh = ?');
    $refStmt = $pdo->prepare('SELECT COUNT(*) FROM xac_minh_sv WHERE url_the_sv = ?');

    $cleanedRecords = 0;
    $deletedFiles = 0;

    foreach ($rows as $row) {
        $id = (int)$row['ma_xac_minh'];
        $relPath = trim((string)$row['url_the_sv']);

        // Clear URL in DB while keeping status, school, MSSV, ngay_duyet, and ngay_het_han intact
        $updStmt->execute([$id]);
        $cleanedRecords++;

        if ($relPath === '' || $allowedPrefix === '') {
            continue;
        }

        // Only unlink physical file if no remaining record (e.g., pending demo record) references the same path
        $refStmt->execute([$relPath]);
        if ((int)$refStmt->fetchColumn() > 0) {
            continue;
        }

        $normRel = ltrim(str_replace('\\', '/', $relPath), '/');
        if (!str_starts_with($normRel, 'uploads/student_cards/') || str_contains($normRel, '..')) {
            continue;
        }

        $candidatePath = PRISM_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $normRel);
        $realTarget = realpath($candidatePath);
        if (
            $realTarget !== false
            && is_file($realTarget)
            && str_starts_with(strtolower($realTarget), $allowedPrefix)
        ) {
            if (@unlink($realTarget) || !file_exists($realTarget)) {
                $deletedFiles++;
            }
        }
    }

    return [
        'ok' => true,
        'retention_days' => $retentionDays,
        'cleaned_records' => $cleanedRecords,
        'deleted_files' => $deletedFiles,
    ];
}

/**
 * Simulated Cron Job triggered from Admin Dashboard:
 * 1. Expire old student verifications.
 * 2. Remind subscriptions expiring within `so_ngay_nhac_han` days -> set `sap_het_han` + send notification.
 * 3. Auto-renew due subscriptions with `tu_dong_gia_han = 1` + issue transaction & invoice.
 * 4. Expire overdue subscriptions without auto-renew -> fallback to Free plan.
 * 5. Expire overdue copyright contracts (`hieu_luc` -> `het_han` when `ngay_ket_thuc < CURDATE()`) + notify Provider & Admin (never mutating `bai_hat.trang_thai`).
 * 6. Permanently remove expired student ID card images for personal data protection.
 */
function run_subscription_cron(bool $simulateAutoRenewSoon = false): array
{
    $pdo = db();
    $remindDays = max(1, (int)get_config('so_ngay_nhac_han', '3'));
    $vatPercent = max(0.0, (float)get_config('thue_vat_phan_tram', '0'));

    $stats = [
        'reminded' => 0,
        'auto_renewed' => 0,
        'expired_to_free' => 0,
        'expired_students' => 0,
        'expired_contracts' => 0,
        'cleaned_sv_images' => 0,
        'deleted_sv_files' => 0,
        'logs' => [],
    ];

    // 0. Expire overdue student verifications
    $expSv = $pdo->prepare("UPDATE xac_minh_sv SET trang_thai = 'het_han' WHERE trang_thai = 'da_duyet' AND ngay_het_han < CURDATE()");
    $expSv->execute();
    $stats['expired_students'] = $expSv->rowCount();

    // 1. Send renewal reminders for subscriptions expiring within $remindDays days
    $remStmt = $pdo->prepare(
        "SELECT dk.*, gd.ten_goi, gd.loai_goi, nd.ho_ten
         FROM dang_ky dk
         JOIN goi_dich_vu gd ON gd.ma_goi = dk.ma_goi
         JOIN nguoi_dung nd ON nd.ma_nguoi_dung = dk.ma_nguoi_dung
         WHERE gd.loai_goi <> 'mien_phi'
           AND dk.trang_thai = 'dang_hoat_dong'
           AND dk.ngay_ket_thuc IS NOT NULL
           AND dk.ngay_ket_thuc >= CURDATE()
           AND dk.ngay_ket_thuc <= DATE_ADD(CURDATE(), INTERVAL ? DAY)"
    );
    $remStmt->execute([$remindDays]);
    foreach ($remStmt->fetchAll() as $sub) {
        $pdo->prepare("UPDATE dang_ky SET trang_thai = 'sap_het_han' WHERE ma_dang_ky = ?")
            ->execute([(int)$sub['ma_dang_ky']]);

        $autoNote = (int)$sub['tu_dong_gia_han'] === 1
            ? 'Gói đang bật Tự động gia hạn và sẽ được gia hạn vào ngày hết hạn.'
            : 'Gói đang tắt Tự động gia hạn. Vui lòng gia hạn thủ công để không bị gián đoạn.';
        create_notification(
            (int)$sub['ma_nguoi_dung'],
            'Nhắc hạn: Gói ' . $sub['ten_goi'] . ' sắp hết hạn',
            'Gói ' . $sub['ten_goi'] . ' của bạn sẽ hết hạn vào ngày ' . format_date($sub['ngay_ket_thuc']) . '. ' . $autoNote,
            'nhac_han'
        );
        $stats['reminded']++;
        $stats['logs'][] = "Đã nhắc hạn & chuyển trạng thái 'Sắp hết hạn' cho {$sub['ho_ten']} ({$sub['ten_goi']}, hạn " . format_date($sub['ngay_ket_thuc']) . ').';
    }

    // 2. Auto-renew subscriptions due today (or within remindDays if demo simulation enabled)
    $dueSql = $simulateAutoRenewSoon
        ? "AND dk.ngay_ket_thuc <= DATE_ADD(CURDATE(), INTERVAL {$remindDays} DAY)"
        : 'AND dk.ngay_ket_thuc <= CURDATE()';

    $renewStmt = $pdo->query(
        "SELECT dk.*, gd.ten_goi, gd.loai_goi, gd.gia AS gia_goi, gd.chu_ky, gd.so_chu_ky, gd.yeu_cau_xac_minh, nd.ho_ten
         FROM dang_ky dk
         JOIN goi_dich_vu gd ON gd.ma_goi = dk.ma_goi
         JOIN nguoi_dung nd ON nd.ma_nguoi_dung = dk.ma_nguoi_dung
         WHERE gd.loai_goi <> 'mien_phi'
           AND dk.tu_dong_gia_han = 1
           AND dk.trang_thai IN ('dang_hoat_dong', 'sap_het_han')
           AND dk.ngay_ket_thuc IS NOT NULL
           {$dueSql}"
    );

    foreach ($renewStmt->fetchAll() as $sub) {
        $userId = (int)$sub['ma_nguoi_dung'];
        // Verify student validity if required
        $svId = $sub['ma_xac_minh'] ? (int)$sub['ma_xac_minh'] : null;
        if ((int)$sub['yeu_cau_xac_minh'] === 1) {
            $validSv = get_valid_student_verification($userId);
            if (!$validSv) {
                $pdo->prepare("UPDATE dang_ky SET trang_thai = 'het_han', tu_dong_gia_han = 0, ngay_gia_han_ke_tiep = NULL WHERE ma_dang_ky = ?")
                    ->execute([(int)$sub['ma_dang_ky']]);
                ensure_free_subscription($userId);
                create_notification(
                    $userId,
                    'Không thể tự động gia hạn gói Sinh viên',
                    'Xác minh thẻ sinh viên của bạn đã hết hạn. Tài khoản đã chuyển về gói Miễn phí.',
                    'nhac_han'
                );
                $stats['expired_to_free']++;
                $stats['logs'][] = "Hết hạn xác minh SV của {$sub['ho_ten']} → chuyển về Miễn phí.";
                continue;
            }
            $svId = (int)$validSv['ma_xac_minh'];
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE dang_ky SET trang_thai = 'het_han', ngay_gia_han_ke_tiep = NULL WHERE ma_dang_ky = ?")
                ->execute([(int)$sub['ma_dang_ky']]);

            $startDate = $sub['ngay_ket_thuc'] >= date('Y-m-d') ? $sub['ngay_ket_thuc'] : date('Y-m-d');
            $endDate = compute_cycle_end_date($startDate, $sub['chu_ky'], (int)$sub['so_chu_ky']);
            $price = (float)$sub['gia_goi'];
            $vat = round($price * ($vatPercent / 100));
            $total = $price + $vat;

            $pdo->prepare(
                "INSERT INTO dang_ky (ma_nguoi_dung, ma_goi, ma_xac_minh, ngay_bat_dau, ngay_ket_thuc, trang_thai, tu_dong_gia_han, ngay_gia_han_ke_tiep, gia_ap_dung)
                 VALUES (?, ?, ?, ?, ?, 'dang_hoat_dong', 1, ?, ?)"
            )->execute([$userId, (int)$sub['ma_goi'], $svId, $startDate, $endDate, $endDate, $price]);
            $newSubId = (int)$pdo->lastInsertId();

            if ($sub['loai_goi'] === 'gia_dinh') {
                $pdo->prepare("UPDATE nhom_gia_dinh SET ma_dang_ky = ?, trang_thai = 'hoat_dong' WHERE ma_chu_nhom = ?")
                    ->execute([$newSubId, $userId]);
            }

            $extRef = 'PRISM-AUTO-' . date('YmdHis') . '-' . $newSubId;
            $pdo->prepare(
                "INSERT INTO giao_dich (ma_dang_ky, ma_nguoi_dung, ma_giao_dich_goc, so_tien, don_vi_tien_te, phuong_thuc, loai_giao_dich, trang_thai, ma_giao_dich_ngoai)
                 VALUES (?, ?, NULL, ?, 'VND', 'the_ngan_hang', 'gia_han', 'thanh_cong', ?)"
            )->execute([$newSubId, $userId, $total, $extRef]);
            $txId = (int)$pdo->lastInsertId();

            $invNo = 'HD-PRISM-' . date('Ymd') . '-' . str_pad((string)$txId, 4, '0', STR_PAD_LEFT);
            $pdo->prepare(
                "INSERT INTO hoa_don (ma_giao_dich, so_hoa_don, tien_truoc_thue, tien_thue, tong_tien, trang_thai)
                 VALUES (?, ?, ?, ?, ?, 'da_xuat')"
            )->execute([$txId, $invNo, $price, $vat, $total]);

            create_notification(
                $userId,
                'Tự động gia hạn gói ' . $sub['ten_goi'] . ' thành công',
                'Hệ thống đã tự động gia hạn gói ' . $sub['ten_goi'] . ' đến ' . format_date($endDate) . '. Số tiền: ' . format_vnd($total) . '. Hóa đơn: ' . $invNo . '.',
                'thanh_toan'
            );

            $pdo->commit();
            $stats['auto_renewed']++;
            $stats['logs'][] = "Tự động gia hạn thành công cho {$sub['ho_ten']} ({$sub['ten_goi']} → hạn mới " . format_date($endDate) . ", HĐ {$invNo}).";
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    // 3. Expire overdue/due paid subscriptions without auto-renew -> fallback to Free
    $expStmt = $pdo->query(
        "SELECT dk.*, gd.ten_goi, gd.loai_goi, nd.ho_ten
         FROM dang_ky dk
         JOIN goi_dich_vu gd ON gd.ma_goi = dk.ma_goi
         JOIN nguoi_dung nd ON nd.ma_nguoi_dung = dk.ma_nguoi_dung
         WHERE gd.loai_goi <> 'mien_phi'
           AND dk.trang_thai IN ('dang_hoat_dong', 'sap_het_han')
           AND dk.tu_dong_gia_han = 0
           AND dk.ngay_ket_thuc IS NOT NULL
           AND dk.ngay_ket_thuc <= CURDATE()"
    );
    foreach ($expStmt->fetchAll() as $sub) {
        $userId = (int)$sub['ma_nguoi_dung'];
        $wasCancelled = !empty($sub['ly_do_huy']) || !empty($sub['ngay_huy']);
        $finalStatus = $wasCancelled ? 'da_huy' : 'het_han';
        $pdo->prepare("UPDATE dang_ky SET trang_thai = ?, ngay_gia_han_ke_tiep = NULL WHERE ma_dang_ky = ?")
            ->execute([$finalStatus, (int)$sub['ma_dang_ky']]);
        if ($sub['loai_goi'] === 'gia_dinh') {
            $groupStatus = $wasCancelled ? 'da_giai_tan' : 'tam_khoa';
            $pdo->prepare("UPDATE nhom_gia_dinh SET trang_thai = ? WHERE ma_dang_ky = ?")
                ->execute([$groupStatus, (int)$sub['ma_dang_ky']]);
        }
        ensure_free_subscription($userId);
        create_notification(
            $userId,
            $wasCancelled ? ('Gói ' . $sub['ten_goi'] . ' đã kết thúc theo yêu cầu hủy') : ('Gói ' . $sub['ten_goi'] . ' đã hết hạn'),
            $wasCancelled
                ? 'Chu kỳ gói ' . $sub['ten_goi'] . ' của bạn đã kết thúc theo yêu cầu hủy gia hạn và tài khoản đã tự động chuyển về gói Miễn phí.'
                : 'Gói dịch vụ của bạn đã hết hạn và tài khoản đã tự động chuyển về gói Miễn phí.',
            'nhac_han'
        );
        $stats['expired_to_free']++;
        $stats['logs'][] = "Gói {$sub['ten_goi']} của {$sub['ho_ten']} đã chuyển sang '" . status_label($finalStatus) . "' → về gói Miễn phí.";
    }

    // 4. Expire overdue copyright contracts (hieu_luc -> het_han when ngay_ket_thuc < CURDATE())
    // Strictly do NOT modify bai_hat.trang_thai so renewal automatically restores approved songs.
    $expHdStmt = $pdo->query(
        "SELECT hd.ma_hop_dong, hd.ma_nha_cung_cap, hd.so_hop_dong, hd.ngay_ket_thuc, nd.ho_ten AS ten_ncc
         FROM hop_dong_ban_quyen hd
         JOIN nguoi_dung nd ON nd.ma_nguoi_dung = hd.ma_nha_cung_cap
         WHERE hd.trang_thai = 'hieu_luc'
           AND hd.ngay_ket_thuc < CURDATE()"
    );
    foreach ($expHdStmt->fetchAll() as $hd) {
        $updHd = $pdo->prepare(
            "UPDATE hop_dong_ban_quyen
             SET trang_thai = 'het_han'
             WHERE ma_hop_dong = ? AND trang_thai = 'hieu_luc'"
        );
        $updHd->execute([(int)$hd['ma_hop_dong']]);
        if ($updHd->rowCount() <= 0) {
            continue;
        }

        create_notification(
            (int)$hd['ma_nha_cung_cap'],
            'Hợp đồng bản quyền ' . $hd['so_hop_dong'] . ' đã hết hạn',
            'Hợp đồng bản quyền ' . $hd['so_hop_dong'] . ' đã hết hạn vào ngày ' . format_date($hd['ngay_ket_thuc']) . ' và chuyển sang trạng thái Đã hết hạn. Các tác phẩm đã duyệt sẽ tạm ngừng phát phía khách hàng cho đến khi hợp đồng được gia hạn lại.',
            'nhac_han'
        );
        notify_all_admins(
            'Hợp đồng bản quyền ' . $hd['so_hop_dong'] . ' đã hết hạn',
            'Hợp đồng ' . $hd['so_hop_dong'] . ' của đối tác ' . $hd['ten_ncc'] . ' (hạn ' . format_date($hd['ngay_ket_thuc']) . ') đã tự động chuyển sang trạng thái Đã hết hạn. Gia hạn hợp đồng để khôi phục hiển thị/phát tác phẩm.',
            'nhac_han'
        );
        $stats['expired_contracts']++;
        $stats['logs'][] = "Hợp đồng bản quyền {$hd['so_hop_dong']} ({$hd['ten_ncc']}) hết hạn ngày " . format_date($hd['ngay_ket_thuc']) . " → chuyển sang 'Đã hết hạn'.";
    }

    // 5. Auto-delete expired student ID card images for personal data protection
    $svCleanup = cleanupExpiredStudentCardImages($pdo);
    $stats['cleaned_sv_images'] = (int)$svCleanup['cleaned_records'];
    $stats['deleted_sv_files'] = (int)$svCleanup['deleted_files'];
    if ($stats['cleaned_sv_images'] > 0) {
        $stats['logs'][] = "Đã tự động xóa ảnh thẻ SV bảo mật cho {$stats['cleaned_sv_images']} hồ sơ quá {$svCleanup['retention_days']} ngày ({$stats['deleted_sv_files']} tệp vật lý).";
    }

    $totalAffected = $stats['reminded'] + $stats['auto_renewed'] + $stats['expired_to_free'] + $stats['expired_students'] + $stats['expired_contracts'] + $stats['cleaned_sv_images'];
    if ($totalAffected > 0) {
        notify_all_admins(
            'Hoàn tất quét tác vụ nhắc hạn & gia hạn',
            sprintf(
                'Nhắc hạn: %d · Tự động gia hạn: %d · Hạ gói hết hạn: %d · Hết hạn SV: %d · HĐ bản quyền hết hạn: %d · Xóa ảnh thẻ SV: %d.',
                $stats['reminded'],
                $stats['auto_renewed'],
                $stats['expired_to_free'],
                $stats['expired_students'],
                $stats['expired_contracts'],
                $stats['cleaned_sv_images']
            ),
            'nhac_han'
        );
    }

    return $stats;
}
