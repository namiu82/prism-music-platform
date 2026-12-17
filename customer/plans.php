<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_customer.php';

$user = require_role('khach_hang');
$userId = (int)$user['ma_nguoi_dung'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'toggle_auto_renew') {
        $subId = (int)($_POST['ma_dang_ky'] ?? 0);
        $enable = isset($_POST['tu_dong_gia_han']) ? 1 : 0;
        db()->prepare(
            "UPDATE dang_ky
             SET tu_dong_gia_han = ?,
                 ngay_gia_han_ke_tiep = CASE WHEN ? = 1 THEN ngay_ket_thuc ELSE NULL END,
                 ngay_huy = CASE WHEN ? = 1 THEN NULL ELSE ngay_huy END,
                 ly_do_huy = CASE WHEN ? = 1 THEN NULL ELSE ly_do_huy END
             WHERE ma_dang_ky = ? AND ma_nguoi_dung = ? AND trang_thai IN ('dang_hoat_dong', 'sap_het_han')"
        )->execute([$enable, $enable, $enable, $enable, $subId, $userId]);
        flash_set('success', $enable ? 'Đã bật Tự động gia hạn cho gói hiện tại.' : 'Đã tắt Tự động gia hạn.');
        redirect('customer/plans.php');
    } elseif ($action === 'cancel_subscription') {
        // End-of-cycle cancellation: turn off auto-renew & record reason, KEEP active until ngay_ket_thuc!
        $subId = (int)($_POST['ma_dang_ky'] ?? 0);
        $reason = trim((string)($_POST['ly_do_huy'] ?? ''));
        if ($reason === '') {
            $reason = 'Khách hàng chủ động hủy gia hạn';
        }
        $sub = get_active_subscription($userId);
        if ($sub && (int)$sub['ma_dang_ky'] === $subId && $sub['loai_goi'] !== 'mien_phi') {
            db()->prepare(
                "UPDATE dang_ky
                 SET tu_dong_gia_han = 0, ngay_gia_han_ke_tiep = NULL, ngay_huy = NOW(), ly_do_huy = ?
                 WHERE ma_dang_ky = ? AND ma_nguoi_dung = ? AND trang_thai IN ('dang_hoat_dong', 'sap_het_han')"
            )->execute([$reason, $subId, $userId]);

            $expFormatted = !empty($sub['ngay_ket_thuc']) ? format_date($sub['ngay_ket_thuc']) : 'cuối chu kỳ';
            create_notification(
                $userId,
                'Đã hủy tự động gia hạn gói ' . $sub['ten_goi'],
                'Gói ' . $sub['ten_goi'] . ' đã tắt tự động gia hạn (Lý do: ' . $reason . '). Bạn vẫn tiếp tục sử dụng đầy đủ quyền lợi đến hết ngày ' . $expFormatted . '. Bạn có thể khôi phục gia hạn bất cứ lúc nào trước ngày hết hạn.',
                'dang_ky'
            );
            notify_all_admins(
                'Khách hàng hủy gia hạn gói ' . $sub['ten_goi'],
                $user['ho_ten'] . ' (' . $user['email'] . ') đã yêu cầu hủy gia hạn gói ' . $sub['ten_goi'] . ' (còn hiệu lực đến ' . $expFormatted . '). Lý do: ' . $reason . '.',
                'dang_ky'
            );
            flash_set('info', 'Đã hủy tự động gia hạn gói ' . $sub['ten_goi'] . '. Bạn vẫn tiếp tục hưởng đầy đủ quyền lợi đến hết ngày ' . $expFormatted . '.');
        }
        redirect('customer/plans.php');
    } elseif ($action === 'restore_subscription') {
        // Zero-charge restore of auto-renewal before expiry
        $subId = (int)($_POST['ma_dang_ky'] ?? 0);
        $sub = get_active_subscription($userId);
        if ($sub && (int)$sub['ma_dang_ky'] === $subId && $sub['loai_goi'] !== 'mien_phi') {
            db()->prepare(
                "UPDATE dang_ky
                 SET tu_dong_gia_han = 1, ngay_gia_han_ke_tiep = ngay_ket_thuc, ngay_huy = NULL, ly_do_huy = NULL
                 WHERE ma_dang_ky = ? AND ma_nguoi_dung = ? AND trang_thai IN ('dang_hoat_dong', 'sap_het_han')"
            )->execute([$subId, $userId]);

            $expFormatted = !empty($sub['ngay_ket_thuc']) ? format_date($sub['ngay_ket_thuc']) : '';
            create_notification(
                $userId,
                'Đã khôi phục gia hạn gói ' . $sub['ten_goi'],
                'Gói ' . $sub['ten_goi'] . ' đã được bật lại Tự động gia hạn (không thu thêm phí ngay). Kỳ gia hạn tiếp theo dự kiến vào ngày ' . $expFormatted . '.',
                'dang_ky'
            );
            flash_set('success', 'Đã khôi phục tự động gia hạn cho gói ' . $sub['ten_goi'] . ' (không phát sinh chi phí mới).');
        }
        redirect('customer/plans.php');
    } elseif ($action === 'leave_family_group') {
        $fam = get_active_family_membership($userId);
        if ($fam && (int)$fam['ma_chu_nhom'] !== $userId) {
            db()->prepare("UPDATE thanh_vien_gd SET trang_thai = 'da_xoa' WHERE ma_thanh_vien = ? AND ma_nguoi_dung = ?")
                ->execute([(int)$fam['ma_thanh_vien'], $userId]);
            ensure_free_subscription($userId);
            create_notification(
                (int)$fam['ma_chu_nhom'],
                'Thành viên đã rời khỏi Nhóm Gia đình',
                $user['ho_ten'] . ' (' . $user['email'] . ') đã chủ động rời khỏi nhóm "' . $fam['ten_nhom'] . '".',
                'dang_ky'
            );
            create_notification(
                $userId,
                'Bạn đã rời khỏi Nhóm Gia đình',
                'Bạn đã rời khỏi nhóm "' . $fam['ten_nhom'] . '". Tài khoản của bạn đã chuyển về gói Miễn phí.',
                'dang_ky'
            );
            flash_set('info', 'Bạn đã rời khỏi nhóm "' . $fam['ten_nhom'] . '" và chuyển về gói Miễn phí.');
        }
        redirect('customer/plans.php#nhom-gia-dinh');
    } elseif ($action === 'rename_family') {
        $groupId = (int)($_POST['ma_nhom'] ?? 0);
        $newName = trim((string)($_POST['ten_nhom'] ?? ''));
        if ($groupId > 0 && $newName !== '') {
            db()->prepare('UPDATE nhom_gia_dinh SET ten_nhom = ? WHERE ma_nhom = ? AND ma_chu_nhom = ?')
                ->execute([$newName, $groupId, $userId]);
            flash_set('success', 'Đã cập nhật tên Nhóm Gia đình.');
        }
        redirect('customer/plans.php#nhom-gia-dinh');
    } elseif ($action === 'invite_family') {
        $groupId = (int)($_POST['ma_nhom'] ?? 0);
        $inviteEmail = trim((string)($_POST['email_moi'] ?? ''));
        $gStmt = db()->prepare("SELECT ngd.*, gd.so_thanh_vien_toi_da FROM nhom_gia_dinh ngd JOIN dang_ky dk ON dk.ma_dang_ky = ngd.ma_dang_ky JOIN goi_dich_vu gd ON gd.ma_goi = dk.ma_goi WHERE ngd.ma_nhom = ? AND ngd.ma_chu_nhom = ? AND ngd.trang_thai = 'hoat_dong'");
        $gStmt->execute([$groupId, $userId]);
        $grp = $gStmt->fetch();

        if (!$grp) {
            flash_set('error', 'Nhóm Gia đình không tồn tại hoặc không hoạt động.');
        } elseif (!filter_var($inviteEmail, FILTER_VALIDATE_EMAIL)) {
            flash_set('error', 'Email mời không hợp lệ.');
        } elseif (strtolower($inviteEmail) === strtolower($user['email'])) {
            flash_set('error', 'Bạn đã là chủ nhóm Gia đình.');
        } else {
            $cntStmt = db()->prepare("SELECT COUNT(*) FROM thanh_vien_gd WHERE ma_nhom = ? AND trang_thai IN ('cho_xac_nhan', 'da_tham_gia')");
            $cntStmt->execute([$groupId]);
            $currentMembers = (int)$cntStmt->fetchColumn(); // excluding owner
            $maxTotal = max(2, (int)$grp['so_thanh_vien_toi_da']);
            if (($currentMembers + 1) >= $maxTotal) {
                flash_set('error', "Nhóm đã đạt giới hạn tối đa {$maxTotal} tài khoản (gồm cả chủ nhóm).");
            } else {
                $dup = db()->prepare("SELECT 1 FROM thanh_vien_gd WHERE ma_nhom = ? AND LOWER(email_moi) = LOWER(?) AND trang_thai IN ('cho_xac_nhan', 'da_tham_gia')");
                $dup->execute([$groupId, $inviteEmail]);
                if ($dup->fetch()) {
                    flash_set('warning', 'Email này đã có trong nhóm hoặc đang chờ xác nhận.');
                } else {
                    $uChk = db()->prepare('SELECT ma_nguoi_dung, ho_ten FROM nguoi_dung WHERE LOWER(email) = LOWER(?) LIMIT 1');
                    $uChk->execute([$inviteEmail]);
                    $targetUser = $uChk->fetch();
                    $targetUid = $targetUser ? (int)$targetUser['ma_nguoi_dung'] : null;

                    $blockedMsg = null;
                    if ($targetUid) {
                        $targetPaid = get_blocking_paid_subscription($targetUid);
                        if ($targetPaid) {
                            $expFmt = !empty($targetPaid['ngay_ket_thuc']) ? format_date($targetPaid['ngay_ket_thuc']) : 'hết hạn chu kỳ';
                            $blockedMsg = 'Tài khoản này đang dùng gói ' . $targetPaid['ten_goi'] . ' đến hết ngày ' . $expFmt . ' nên chưa thể tham gia Nhóm Gia đình.';
                        } else {
                            $targetOtherFam = get_active_family_membership($targetUid);
                            if ($targetOtherFam) {
                                $blockedMsg = 'Tài khoản này hiện đang là thành viên của Nhóm Gia đình "' . $targetOtherFam['ten_nhom'] . '".';
                            }
                        }
                    }

                    if ($blockedMsg !== null) {
                        flash_set('error', $blockedMsg);
                    } else {
                        db()->prepare("INSERT INTO thanh_vien_gd (ma_nhom, ma_nguoi_dung, email_moi, trang_thai) VALUES (?, ?, ?, 'cho_xac_nhan')")
                            ->execute([$groupId, $targetUid, $inviteEmail]);
                        if ($targetUid) {
                            create_notification(
                                $targetUid,
                                'Lời mời tham gia Nhóm Gia đình',
                                $user['ho_ten'] . ' đã mời bạn tham gia nhóm "' . $grp['ten_nhom'] . '". Vào mục Gói dịch vụ để bấm Chấp nhận.',
                                'dang_ky'
                            );
                        }
                        flash_set('success', 'Đã gửi lời mời tham gia nhóm tới ' . $inviteEmail . '.');
                    }
                }
            }
        }
        redirect('customer/plans.php#nhom-gia-dinh');
    } elseif ($action === 'remove_family_member') {
        $memberId = (int)($_POST['ma_thanh_vien'] ?? 0);
        $chk = db()->prepare(
            'SELECT tv.ma_thanh_vien, tv.ma_nguoi_dung, ngd.ten_nhom
             FROM thanh_vien_gd tv
             JOIN nhom_gia_dinh ngd ON ngd.ma_nhom = tv.ma_nhom
             WHERE tv.ma_thanh_vien = ? AND ngd.ma_chu_nhom = ?'
        );
        $chk->execute([$memberId, $userId]);
        $m = $chk->fetch();
        if ($m) {
            db()->prepare("UPDATE thanh_vien_gd SET trang_thai = 'da_xoa' WHERE ma_thanh_vien = ?")->execute([$memberId]);
            if (!empty($m['ma_nguoi_dung'])) {
                create_notification(
                    (int)$m['ma_nguoi_dung'],
                    'Bạn đã bị xóa khỏi Nhóm Gia đình',
                    'Chủ nhóm đã gỡ tài khoản của bạn khỏi "' . $m['ten_nhom'] . '".',
                    'dang_ky'
                );
            }
            flash_set('info', 'Đã xóa thành viên khỏi nhóm.');
        }
        redirect('customer/plans.php#nhom-gia-dinh');
    } elseif ($action === 'accept_family_invite') {
        $memberId = (int)($_POST['ma_thanh_vien'] ?? 0);
        $inv = db()->prepare(
            "SELECT tv.*, ngd.ten_nhom, ngd.ma_chu_nhom, gd.so_thanh_vien_toi_da
             FROM thanh_vien_gd tv
             JOIN nhom_gia_dinh ngd ON ngd.ma_nhom = tv.ma_nhom AND ngd.trang_thai = 'hoat_dong'
             JOIN dang_ky dk ON dk.ma_dang_ky = ngd.ma_dang_ky AND dk.trang_thai IN ('dang_hoat_dong', 'sap_het_han')
             JOIN goi_dich_vu gd ON gd.ma_goi = dk.ma_goi
             WHERE tv.ma_thanh_vien = ? AND tv.trang_thai = 'cho_xac_nhan'
               AND (tv.ma_nguoi_dung = ? OR LOWER(tv.email_moi) = LOWER(?))"
        );
        $inv->execute([$memberId, $userId, $user['email']]);
        $row = $inv->fetch();
        if ($row) {
            // Backend guard: block users holding an active paid personal plan or owning another Family group
            $ownActiveGroup = get_owned_active_family_group($userId);
            $ownPaidSub = get_blocking_paid_subscription($userId);
            $existingFam = get_active_family_membership($userId);

            if ($ownActiveGroup) {
                flash_set('error', 'Bạn đang là chủ sở hữu nhóm "' . $ownActiveGroup['ten_nhom'] . '". Vui lòng chờ gói Gia đình hiện tại hết hạn trước khi tham gia nhóm khác.');
            } elseif ($ownPaidSub) {
                $expFmt = !empty($ownPaidSub['ngay_ket_thuc']) ? format_date($ownPaidSub['ngay_ket_thuc']) : 'cuối chu kỳ';
                flash_set('error', 'Bạn đang có gói ' . $ownPaidSub['ten_goi'] . ' còn hiệu lực đến ' . $expFmt . '. Vui lòng chờ gói cá nhân hết hạn để tránh lãng phí quyền lợi.');
            } elseif ($existingFam) {
                flash_set('error', 'Bạn đang là thành viên của nhóm "' . $existingFam['ten_nhom'] . '". Hãy rời nhóm hiện tại trước khi tham gia nhóm mới.');
            } else {
                db()->prepare("UPDATE thanh_vien_gd SET ma_nguoi_dung = ?, trang_thai = 'da_tham_gia', ngay_tham_gia = NOW() WHERE ma_thanh_vien = ?")
                    ->execute([$userId, $memberId]);

                // 2-way notifications: Owner + Joining Member
                create_notification(
                    (int)$row['ma_chu_nhom'],
                    'Thành viên đã chấp nhận lời mời Gia đình',
                    $user['ho_ten'] . ' đã chấp nhận lời mời và gia nhập nhóm "' . $row['ten_nhom'] . '".',
                    'dang_ky'
                );
                create_notification(
                    $userId,
                    'Gia nhập Nhóm Gia đình thành công',
                    'Bạn đã gia nhập nhóm "' . $row['ten_nhom'] . '" thành công và đang hưởng trọn vẹn quyền lợi Cao Cấp 320kbps không quảng cáo.',
                    'dang_ky'
                );
                flash_set('success', 'Chúc mừng! Bạn đã gia nhập nhóm "' . $row['ten_nhom'] . '" và được hưởng đầy đủ quyền lợi 320kbps!');
            }
        }
        redirect('customer/plans.php#nhom-gia-dinh');
    } elseif ($action === 'decline_family_invite') {
        $memberId = (int)($_POST['ma_thanh_vien'] ?? 0);
        $inv = db()->prepare(
            "SELECT tv.ma_thanh_vien, ngd.ten_nhom, ngd.ma_chu_nhom
             FROM thanh_vien_gd tv
             JOIN nhom_gia_dinh ngd ON ngd.ma_nhom = tv.ma_nhom
             WHERE tv.ma_thanh_vien = ? AND tv.trang_thai = 'cho_xac_nhan'
               AND (tv.ma_nguoi_dung = ? OR LOWER(tv.email_moi) = LOWER(?))"
        );
        $inv->execute([$memberId, $userId, $user['email']]);
        $row = $inv->fetch();
        if ($row) {
            db()->prepare("UPDATE thanh_vien_gd SET trang_thai = 'da_xoa' WHERE ma_thanh_vien = ?")
                ->execute([$memberId]);
            create_notification(
                (int)$row['ma_chu_nhom'],
                'Thành viên đã từ chối lời mời Gia đình',
                $user['ho_ten'] . ' đã từ chối lời mời tham gia nhóm "' . $row['ten_nhom'] . '".',
                'dang_ky'
            );
            flash_set('info', 'Đã từ chối lời mời tham gia nhóm "' . $row['ten_nhom'] . '".');
        }
        redirect('customer/plans.php#nhom-gia-dinh');
    } elseif ($action === 'cancel_student_verification') {
        $svId = (int)($_POST['ma_xac_minh'] ?? 0);
        $chkStmt = db()->prepare("SELECT ma_xac_minh FROM xac_minh_sv WHERE ma_xac_minh = ? AND ma_nguoi_dung = ? AND trang_thai = 'cho_duyet' LIMIT 1");
        $chkStmt->execute([$svId, $userId]);
        if ($chkStmt->fetch()) {
            db()->prepare("DELETE FROM xac_minh_sv WHERE ma_xac_minh = ? AND ma_nguoi_dung = ? AND trang_thai = 'cho_duyet'")
                ->execute([$svId, $userId]);
            flash_set('info', 'Đã hủy hồ sơ đang chờ duyệt. Bạn có thể điền lại thông tin và nộp ảnh thẻ sinh viên mới.');
        } else {
            flash_set('warning', 'Không tìm thấy hồ sơ đang chờ duyệt để hủy.');
        }
        redirect('customer/plans.php#xac-minh-sv');
    } elseif ($action === 'submit_student_verification') {
        $existingValid = get_valid_student_verification($userId);
        $existingLatest = get_latest_student_verification($userId);
        if ($existingValid) {
            flash_set('warning', 'Hồ sơ sinh viên của bạn đã được xác minh và vẫn còn hiệu lực.');
            redirect('customer/plans.php#xac-minh-sv');
        }
        if ($existingLatest && $existingLatest['trang_thai'] === 'cho_duyet') {
            flash_set('warning', 'Bạn đang có hồ sơ chờ duyệt. Vui lòng chờ duyệt hoặc bấm "Hủy & nộp lại hồ sơ" nếu cần sửa.');
            redirect('customer/plans.php#xac-minh-sv');
        }

        $school = trim((string)($_POST['truong_hoc'] ?? ''));
        $mssv = trim((string)($_POST['ma_so_sv'] ?? ''));
        if ($school === '' || $mssv === '') {
            flash_set('error', 'Vui lòng nhập đầy đủ Tên trường và Mã số sinh viên.');
            redirect('customer/plans.php#xac-minh-sv');
        }
        $up = handle_file_upload($_FILES['the_sv'] ?? [], 'student_cards', ['jpg', 'jpeg', 'png', 'webp', 'svg'], 15728640);
        if (!$up['ok']) {
            flash_set('error', $up['error'] ?? 'Vui lòng tải ảnh thẻ sinh viên hợp lệ.');
            redirect('customer/plans.php#xac-minh-sv');
        }
        db()->prepare(
            "INSERT INTO xac_minh_sv (ma_nguoi_dung, truong_hoc, ma_so_sv, url_the_sv, trang_thai)
             VALUES (?, ?, ?, ?, 'cho_duyet')"
        )->execute([$userId, $school, $mssv, $up['path']]);
        create_notification(
            $userId,
            'Đã nộp hồ sơ xác minh Sinh viên',
            'Hồ sơ trường ' . $school . ' (MSSV: ' . $mssv . ') đã được gửi và đang chờ Quản trị viên duyệt.',
            'he_thong'
        );
        notify_all_admins(
            'Hồ sơ xác minh Sinh viên mới cần duyệt',
            $user['ho_ten'] . ' (' . $school . ' — MSSV: ' . $mssv . ') vừa nộp thẻ sinh viên chờ phê duyệt.',
            'he_thong'
        );
        flash_set('success', 'Đã nộp hồ sơ xác minh sinh viên thành công! Vui lòng chờ Quản trị viên duyệt.');
        redirect('customer/plans.php#xac-minh-sv');
    }
}

$cycleFilter = $_GET['chu_ky'] ?? 'thang';
if (!in_array($cycleFilter, ['thang', 'nam'], true)) {
    $cycleFilter = 'thang';
}

$ctx = render_customer_header('Gói dịch vụ', 'plans');
$ent = $ctx['entitlement'];
$ownSub = get_active_subscription($userId);
$isScheduledCancel = is_subscription_scheduled_cancel($ownSub);
$validSv = get_valid_student_verification($userId);
$latestSv = get_latest_student_verification($userId);
$isPendingSv = ($latestSv && $latestSv['trang_thai'] === 'cho_duyet');
$pendingInvites = get_pending_family_invitations($userId, $user['email']);
$familyMembership = get_active_family_membership($userId);

// Fetch plans for selected cycle (+ Free plan always shown first)
$planStmt = db()->prepare(
    "SELECT * FROM goi_dich_vu
     WHERE trang_thai = 'dang_ban' AND (chu_ky = 'vinh_vien' OR chu_ky = ?)
     ORDER BY FIELD(loai_goi, 'mien_phi', 'cao_cap', 'gia_dinh', 'sinh_vien'), gia ASC"
);
$planStmt->execute([$cycleFilter]);
$plans = $planStmt->fetchAll();

// Dynamic annual offer metrics computed directly from goi_dich_vu (cao_cap monthly vs cao_cap annual)
$capMonthlyRow = db()->query(
    "SELECT gia, so_chu_ky FROM goi_dich_vu
     WHERE loai_goi = 'cao_cap' AND chu_ky = 'thang' AND trang_thai = 'dang_ban'
     ORDER BY gia ASC LIMIT 1"
)->fetch() ?: null;
$capAnnualRow = db()->query(
    "SELECT ma_goi, gia, so_chu_ky FROM goi_dich_vu
     WHERE loai_goi = 'cao_cap' AND chu_ky = 'nam' AND trang_thai = 'dang_ban'
     ORDER BY gia ASC LIMIT 1"
)->fetch() ?: null;

$annualOffer = null;
if ($capMonthlyRow && $capAnnualRow) {
    $monthlyUnit = (float)$capMonthlyRow['gia'] / max(1, (int)$capMonthlyRow['so_chu_ky']);
    $annualMonths = max(1, (int)$capAnnualRow['so_chu_ky']) * 12;
    $annualOriginalPrice = $monthlyUnit * $annualMonths;
    $annualPrice = (float)$capAnnualRow['gia'];
    $annualSavings = max(0.0, $annualOriginalPrice - $annualPrice);
    if ($annualOriginalPrice > 0 && $annualSavings > 0) {
        $annualOffer = [
            'ma_goi' => (int)$capAnnualRow['ma_goi'],
            'original_price' => $annualOriginalPrice,
            'actual_price' => $annualPrice,
            'savings' => $annualSavings,
            'discount_pct' => (int)round(($annualSavings / $annualOriginalPrice) * 100),
            'free_months' => $monthlyUnit > 0 ? (int)round($annualSavings / $monthlyUnit) : 0,
            'monthly_equiv' => (int)round($annualPrice / $annualMonths),
        ];
    }
}

// Student plan lookup for quick CTA after approval
$studentPlanRow = db()->query("SELECT * FROM goi_dich_vu WHERE loai_goi = 'sinh_vien' AND trang_thai = 'dang_ban' ORDER BY ma_goi ASC LIMIT 1")->fetch() ?: null;
$studentPlanCheck = $studentPlanRow ? can_purchase_plan($userId, $studentPlanRow) : null;

// Owner's family group if they have active Family subscription
$ownedGroup = null;
$groupMembers = [];
if ($ownSub && $ownSub['loai_goi'] === 'gia_dinh') {
    $gStmt = db()->prepare("SELECT * FROM nhom_gia_dinh WHERE ma_chu_nhom = ? AND trang_thai = 'hoat_dong' ORDER BY ma_nhom DESC LIMIT 1");
    $gStmt->execute([$userId]);
    $ownedGroup = $gStmt->fetch() ?: null;
    if ($ownedGroup) {
        $mStmt = db()->prepare(
            "SELECT tv.*, nd.ho_ten
             FROM thanh_vien_gd tv
             LEFT JOIN nguoi_dung nd ON nd.ma_nguoi_dung = tv.ma_nguoi_dung
             WHERE tv.ma_nhom = ? AND tv.trang_thai IN ('cho_xac_nhan', 'da_tham_gia')
             ORDER BY tv.trang_thai DESC, tv.ma_thanh_vien ASC"
        );
        $mStmt->execute([(int)$ownedGroup['ma_nhom']]);
        $groupMembers = $mStmt->fetchAll();
    }
}

// Family member roster & count if user is a member of someone else's group
$famRoster = [];
$famJoinedCount = 1;
$famMaxSlots = 6;
if ($familyMembership && !$ownedGroup) {
    $famRoster = get_family_group_roster((int)$familyMembership['ma_nhom']);
    $famJoinedCount = max(1, count($famRoster));
    $famMaxSlots = max(2, (int)($familyMembership['so_thanh_vien_toi_da'] ?? 6));
}
?>

<!-- Trạng thái gói hiện tại -->
<section class="card" style="margin-bottom:24px;">
  <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;">
    <div>
      <div style="font-size:12.5px;color:var(--text-muted);margin-bottom:6px;font-weight:500;">Gói dịch vụ hiện tại</div>
      <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
        <h2 style="margin:0;font-size:24px;font-weight:500;color:var(--accent-ink);"><?= e($ent['ten_goi']) ?></h2>
        <?php if ($isScheduledCancel && $ownSub): ?>
          <span class="badge badge-warning">Đã hủy gia hạn · Còn hiệu lực đến <?= format_date($ownSub['ngay_ket_thuc']) ?></span>
        <?php else: ?>
          <?= render_status_badge($ent['trang_thai']) ?>
        <?php endif; ?>
        <span class="badge badge-muted mono-num"><?= (int)$ent['chat_luong'] ?> kbps</span>
        <span class="badge badge-muted"><?= $ent['co_quang_cao'] ? 'Có quảng cáo sau 3 bài' : 'Không quảng cáo' ?></span>
        <span class="badge badge-muted"><?= $ent['tai_ngoai_tuyen'] ? 'Tải ngoại tuyến' : 'Nghe trực tuyến' ?></span>
      </div>

      <?php if ($ent['source'] === 'family_member' && $familyMembership): ?>
        <div style="margin-top:10px;color:var(--text-secondary);font-size:13.5px;">
          Bạn đang hưởng trọn vẹn quyền lợi Cao Cấp qua nhóm <strong style="color:var(--text-primary);"><?= e($familyMembership['ten_nhom']) ?></strong> (Chủ nhóm: <?= e($familyMembership['ten_chu_nhom']) ?>) · Hiệu lực đến <strong class="mono-num" style="color:var(--text-primary);"><?= format_date($familyMembership['ngay_ket_thuc']) ?></strong>.
        </div>
      <?php elseif ($ownSub): ?>
        <div style="margin-top:10px;display:flex;gap:22px;flex-wrap:wrap;font-size:13px;color:var(--text-secondary);">
          <span>Ngày bắt đầu: <strong class="mono-num" style="color:var(--text-primary);"><?= format_date($ownSub['ngay_bat_dau']) ?></strong></span>
          <span>Ngày hết hạn: <strong class="mono-num" style="color:var(--text-primary);"><?= $ownSub['ngay_ket_thuc'] ? format_date($ownSub['ngay_ket_thuc']) : 'Vĩnh viễn' ?></strong></span>
          <?php if ($ownSub['loai_goi'] !== 'mien_phi'): ?>
            <span>Giá áp dụng: <strong class="mono-num" style="color:var(--text-primary);"><?= format_vnd($ownSub['gia_ap_dung']) ?></strong></span>
          <?php endif; ?>
        </div>
        <?php if ($isScheduledCancel): ?>
          <div style="margin-top:10px;font-size:12.5px;color:var(--warning-text);">
            Bạn đã tắt tự động gia hạn (Lý do: <?= e((string)$ownSub['ly_do_huy']) ?>). Gói vẫn giữ nguyên quyền lợi đến hết ngày <strong class="mono-num"><?= format_date($ownSub['ngay_ket_thuc']) ?></strong>, sau đó sẽ tự động chuyển về gói Miễn phí.
          </div>
        <?php endif; ?>
      <?php endif; ?>
    </div>

    <?php if ($ownSub && $ownSub['loai_goi'] !== 'mien_phi'): ?>
      <div style="display:flex;flex-direction:column;align-items:flex-end;gap:10px;">
        <?php if ($isScheduledCancel): ?>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <form method="post" style="display:inline;">
              <input type="hidden" name="action" value="restore_subscription">
              <input type="hidden" name="ma_dang_ky" value="<?= (int)$ownSub['ma_dang_ky'] ?>">
              <button type="submit" class="btn btn-primary btn-sm">Khôi phục gia hạn</button>
            </form>
            <a class="btn btn-secondary btn-sm" href="<?= e(url('customer/checkout.php?plan_id=' . (int)$ownSub['ma_goi'])) ?>">Mua thêm chu kỳ</a>
          </div>
        <?php else: ?>
          <form method="post" style="display:flex;align-items:center;gap:10px;">
            <input type="hidden" name="action" value="toggle_auto_renew">
            <input type="hidden" name="ma_dang_ky" value="<?= (int)$ownSub['ma_dang_ky'] ?>">
            <label class="switch-row">
              <input type="checkbox" class="switch-input" name="tu_dong_gia_han" value="1" <?= (int)$ownSub['tu_dong_gia_han'] ? 'checked' : '' ?> onchange="PRISMApp.submitForm(this.form)">
              <span>Tự động gia hạn</span>
            </label>
          </form>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a class="btn btn-primary btn-sm" href="<?= e(url('customer/checkout.php?plan_id=' . (int)$ownSub['ma_goi'])) ?>">Mua thêm chu kỳ</a>
            <button type="button" class="btn btn-danger btn-sm" onclick="PRISMApp.openModal('cancel-sub-modal')">Hủy gia hạn</button>
          </div>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<!-- Lời mời Nhóm Gia đình đang chờ xác nhận -->
<?php if (!empty($pendingInvites)): ?>
  <section class="card" style="margin-bottom:24px;border-color:var(--accent-border);">
    <h3 style="margin:0 0 12px;color:var(--accent-ink);font-size:16px;">Bạn có lời mời tham gia Nhóm Gia đình</h3>
    <?php foreach ($pendingInvites as $inv): ?>
      <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;padding:10px 0;border-top:1px solid var(--border);">
        <div>
          <div style="font-weight:700;"><?= e($inv['ten_nhom']) ?></div>
          <div style="font-size:12.5px;color:var(--text-secondary);">Chủ nhóm: <?= e($inv['ten_chu_nhom']) ?> (<?= e($inv['email_chu_nhom']) ?>) · Hạn gói: <span class="mono-num"><?= format_date($inv['ngay_ket_thuc']) ?></span></div>
        </div>
        <div style="display:flex;gap:8px;">
          <form method="post">
            <input type="hidden" name="action" value="accept_family_invite">
            <input type="hidden" name="ma_thanh_vien" value="<?= (int)$inv['ma_thanh_vien'] ?>">
            <button type="submit" class="btn btn-primary btn-sm">Chấp nhận lời mời</button>
          </form>
          <form method="post">
            <input type="hidden" name="action" value="decline_family_invite">
            <input type="hidden" name="ma_thanh_vien" value="<?= (int)$inv['ma_thanh_vien'] ?>">
            <button type="submit" class="btn btn-secondary btn-sm">Từ chối</button>
          </form>
        </div>
      </div>
    <?php endforeach; ?>
  </section>
<?php endif; ?>

<!-- Chọn gói phù hợp với bạn -->
<div style="display:flex;justify-content:space-between;align-items:flex-end;gap:16px;flex-wrap:wrap;">
  <div>
    <h2 style="margin:0 0 4px;font-size:22px;font-weight:500;">Chọn gói phù hợp với bạn</h2>
    <p style="margin:0;color:var(--text-secondary);">Nâng lên gói cao hơn được khấu trừ tự động số ngày chưa sử dụng của gói hiện tại.</p>
  </div>
  <div class="cycle-toggle">
    <a class="cycle-btn <?= $cycleFilter === 'thang' ? 'active' : '' ?>" href="<?= e(url('customer/plans.php?chu_ky=thang')) ?>">Theo tháng</a>
    <a class="cycle-btn <?= $cycleFilter === 'nam' ? 'active' : '' ?>" href="<?= e(url('customer/plans.php?chu_ky=nam')) ?>">
      <span>Theo năm</span>
      <?php if ($annualOffer && $annualOffer['discount_pct'] > 0): ?>
        <span class="cycle-save-badge mono-num">-<?= (int)$annualOffer['discount_pct'] ?>%</span>
      <?php endif; ?>
    </a>
  </div>
</div>

<div class="plans-grid <?= count($plans) <= 2 ? 'plans-grid-2' : '' ?>">
  <?php foreach ($plans as $p):
      $isCurrent = ((int)$ent['ma_goi'] === (int)$p['ma_goi']);
      $calc = $p['loai_goi'] !== 'mien_phi' ? calculate_checkout_summary($userId, $p) : null;
      $needsStudent = ((int)$p['yeu_cau_xac_minh'] === 1 && !$validSv);
      $isLowerTierBlocked = ($calc && !$calc['can_purchase'] && $calc['purchase_mode'] === 'blocked_downgrade');
      $isAnnualPromo = ($annualOffer && (int)$p['ma_goi'] === $annualOffer['ma_goi']);
  ?>
    <div class="plan-card <?= $isCurrent ? 'is-current' : '' ?> <?= $isAnnualPromo ? 'plan-card-featured' : '' ?>">
      <?php if ($isAnnualPromo): ?>
        <div class="plan-offer-ribbon">
          <span class="plan-offer-ribbon-pill mono-num">
            TIẾT KIỆM <?= (int)$annualOffer['discount_pct'] ?>%<?php if ($annualOffer['free_months'] > 0): ?> · TẶNG <?= (int)$annualOffer['free_months'] ?> THÁNG<?php endif; ?>
          </span>
        </div>
      <?php endif; ?>
      <div class="plan-card-body">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:12px;">
          <h3 class="plan-name"><?= e($p['ten_goi']) ?></h3>
          <?php if ($isCurrent): ?><span class="badge badge-lime">Đang dùng</span><?php endif; ?>
        </div>
        <?php if ($isAnnualPromo): ?>
          <div class="plan-price-row">
            <span class="plan-price is-featured-price mono-num"><?= format_vnd($p['gia']) ?></span>
            <span class="plan-cycle-inline"><?= e(cycle_unit_short($p['chu_ky'], (int)$p['so_chu_ky'])) ?></span>
            <span class="plan-price-strike mono-num"><?= format_vnd($annualOffer['original_price']) ?></span>
          </div>
          <div class="plan-savings-highlight">
            Chỉ <strong class="mono-num">~<?= format_vnd($annualOffer['monthly_equiv']) ?>/tháng</strong> · Tiết kiệm <strong class="mono-num"><?= format_vnd($annualOffer['savings']) ?>/năm</strong>
          </div>
        <?php else: ?>
          <div class="plan-price <?= $isCurrent ? 'is-current-price' : '' ?>"><?= format_vnd($p['gia']) ?></div>
          <div class="plan-cycle"><?= e(cycle_unit_short($p['chu_ky'], (int)$p['so_chu_ky'])) ?></div>
        <?php endif; ?>

        <?php if ($calc && $calc['can_purchase'] && !empty($calc['is_time_conversion'])): ?>
          <div class="alert alert-success" style="padding:8px 12px;font-size:12px;margin-bottom:16px;">
            Quy đổi số dư còn lại → Nhận ngay <strong class="mono-num"><?= (int)$calc['converted_days'] ?> ngày</strong> (Thanh toán <strong class="mono-num">0đ</strong>)
          </div>
        <?php elseif ($calc && $calc['can_purchase'] && $calc['proration_credit'] > 0): ?>
          <div class="alert alert-success" style="padding:8px 12px;font-size:12px;margin-bottom:16px;">
            Khấu trừ <strong class="mono-num">-<?= format_vnd($calc['proration_credit']) ?></strong> (còn <?= (int)$calc['remaining_days'] ?> ngày) → Chỉ trả <strong class="mono-num"><?= format_vnd($calc['tong_tien']) ?></strong>
          </div>
        <?php endif; ?>

        <ul class="plan-features">
          <li><span class="chk"><?= prism_icon('check', 14) ?></span> <span>Chất lượng âm thanh <strong class="mono-num"><?= (int)$p['chat_luong'] ?> kbps</strong></span></li>
          <li>
            <span class="<?= (int)$p['co_quang_cao'] ? 'xmk' : 'chk' ?>"><?= (int)$p['co_quang_cao'] ? prism_icon('x', 14) : prism_icon('check', 14) ?></span>
            <span><?= (int)$p['co_quang_cao'] ? 'Có quảng cáo âm thanh sau mỗi 3 bài' : 'Không quảng cáo làm phiền' ?></span>
          </li>
          <li>
            <span class="<?= (int)$p['tai_ngoai_tuyen'] ? 'chk' : 'xmk' ?>"><?= (int)$p['tai_ngoai_tuyen'] ? prism_icon('check', 14) : prism_icon('x', 14) ?></span>
            <span><?= (int)$p['tai_ngoai_tuyen'] ? 'Tải nhạc nghe ngoại tuyến' : 'Không hỗ trợ tải ngoại tuyến' ?></span>
          </li>
          <?php if ((int)$p['so_thanh_vien_toi_da'] > 1): ?>
            <li><span class="chk"><?= prism_icon('check', 14) ?></span> <span>Dùng chung cho <strong>tối đa <?= (int)$p['so_thanh_vien_toi_da'] ?> tài khoản</strong> độc lập</span></li>
          <?php endif; ?>
          <?php if ((int)$p['yeu_cau_xac_minh'] === 1): ?>
            <li><span class="chk"><?= prism_icon('check', 14) ?></span> <span>Yêu cầu xác minh thẻ sinh viên (hiệu lực <?= (int)$p['so_thang_hieu_luc_xac_minh'] ?> tháng)</span></li>
          <?php endif; ?>
        </ul>
      </div>

      <div class="plan-card-footer">
        <?php if ($isCurrent && $ent['source'] === 'family_member'): ?>
          <button type="button" class="btn btn-current-disabled btn-block" disabled>Đang dùng (Nhóm Gia đình)</button>
        <?php elseif ($isCurrent): ?>
          <button type="button" class="btn btn-current-disabled btn-block" disabled>Đang sử dụng</button>
        <?php elseif ($p['loai_goi'] === 'mien_phi'): ?>
          <button type="button" class="btn btn-secondary btn-block" disabled style="opacity:0.65;cursor:default;">Gói mặc định</button>
        <?php elseif ($isLowerTierBlocked): ?>
          <div class="plan-card-note">
            Hủy gia hạn gói hiện tại để chuyển xuống gói này sau ngày <strong class="mono-num"><?= !empty($calc['current_end_date']) ? format_date($calc['current_end_date']) : 'hết hạn' ?></strong>
          </div>
          <button type="button" class="btn btn-current-disabled btn-block" disabled>Gói thấp hơn gói hiện tại</button>
        <?php elseif ($needsStudent): ?>
          <a class="btn btn-plan-alt btn-block" href="#xac-minh-sv">Xác minh thẻ SV để mở khóa</a>
        <?php elseif ($calc && $calc['purchase_mode'] === 'upgrade'): ?>
          <a class="btn <?= $isAnnualPromo ? 'btn-primary' : 'btn-plan-alt' ?> btn-block" href="<?= e(url('customer/checkout.php?plan_id=' . (int)$p['ma_goi'])) ?>">
            <?= !empty($calc['is_time_conversion'])
                ? 'Nâng cấp (quy đổi số dư)'
                : ($calc['proration_credit'] > 0 ? 'Nâng cấp (có khấu trừ)' : 'Nâng cấp gói') ?>
          </a>
        <?php else: ?>
          <a class="btn <?= $isAnnualPromo ? 'btn-primary' : 'btn-plan-alt' ?> btn-block" href="<?= e(url('customer/checkout.php?plan_id=' . (int)$p['ma_goi'])) ?>">
            <?= $isAnnualPromo ? 'Đăng ký gói 1 Năm ngay' : 'Đăng ký gói' ?>
          </a>
        <?php endif; ?>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<div style="text-align:center;color:var(--text-muted);font-size:12.5px;margin:20px 0 32px;">Thanh toán an toàn · Xuất hóa đơn điện tử · Hủy gia hạn bất cứ lúc nào</div>

<!-- Khu vực Quản lý Nhóm Gia đình & Xác minh Sinh viên -->
<div class="two-col-grid grid-stretch">
  <!-- Nhóm Gia đình -->
  <section id="nhom-gia-dinh" class="panel" style="margin-bottom:0;height:100%;">
    <h3 style="margin:0 0 6px;font-size:17px;">Quản lý Nhóm Gia đình</h3>
    <p style="margin:0 0 16px;font-size:13px;color:var(--text-secondary);">Chia sẻ trọn vẹn quyền lợi Cao Cấp 320kbps cho tối đa 6 tài khoản độc lập.</p>

    <?php if ($ownedGroup): ?>
      <form method="post" style="display:flex;gap:8px;align-items:center;margin-bottom:14px;">
        <input type="hidden" name="action" value="rename_family">
        <input type="hidden" name="ma_nhom" value="<?= (int)$ownedGroup['ma_nhom'] ?>">
        <input type="text" name="ten_nhom" class="form-control" value="<?= e($ownedGroup['ten_nhom']) ?>" required>
        <button type="submit" class="btn btn-secondary" style="height:38px;">Đổi tên</button>
      </form>

      <div style="font-size:12.5px;color:var(--accent-ink);margin-bottom:10px;font-weight:700;" class="mono-num">
        Số chỗ đã dùng: <?= count($groupMembers) + 1 ?> / 6 tài khoản (gồm bạn là Chủ nhóm)
      </div>

      <form method="post" style="display:flex;gap:8px;align-items:center;margin-bottom:16px;">
        <input type="hidden" name="action" value="invite_family">
        <input type="hidden" name="ma_nhom" value="<?= (int)$ownedGroup['ma_nhom'] ?>">
        <input type="email" name="email_moi" class="form-control" placeholder="Nhập email thành viên cần mời..." required>
        <button type="submit" class="btn btn-primary" style="height:38px;">Mời</button>
      </form>

      <div class="table-wrap">
        <table class="prism-table">
          <thead><tr><th>Thành viên</th><th>Trạng thái</th><th style="text-align:right;">Thao tác</th></tr></thead>
          <tbody>
            <tr>
              <td><strong><?= e($user['ho_ten']) ?></strong><div style="font-size:11.5px;color:var(--text-secondary);"><?= e($user['email']) ?></div></td>
              <td><span class="badge badge-lime">Chủ nhóm</span></td>
              <td style="text-align:right;color:var(--text-muted);">—</td>
            </tr>
            <?php foreach ($groupMembers as $gm): ?>
              <tr>
                <td>
                  <strong><?= e($gm['ho_ten'] ?: 'Chưa đăng ký') ?></strong>
                  <div style="font-size:11.5px;color:var(--text-secondary);"><?= e($gm['email_moi']) ?></div>
                </td>
                <td><?= render_status_badge($gm['trang_thai']) ?></td>
                <td style="text-align:right;">
                  <form method="post" data-confirm="Xóa thành viên|Bạn có chắc chắn muốn xóa thành viên này khỏi Nhóm Gia đình?|Xóa khỏi nhóm|danger">
                    <input type="hidden" name="action" value="remove_family_member">
                    <input type="hidden" name="ma_thanh_vien" value="<?= (int)$gm['ma_thanh_vien'] ?>">
                    <button type="submit" class="mini-btn" style="color:var(--danger-text);">Xóa</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php elseif ($familyMembership): ?>
      <div style="padding:16px;background:var(--bg-elevated);border:1px solid var(--border);border-radius:var(--radius-md);display:flex;flex-direction:column;gap:14px;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
          <strong style="font-size:15px;color:var(--text-primary);"><?= e($familyMembership['ten_nhom']) ?></strong>
          <span class="badge badge-success">Đang tham gia</span>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;font-size:13px;color:var(--text-secondary);">
          <div>Chủ nhóm: <strong style="color:var(--text-primary);"><?= e($familyMembership['ten_chu_nhom']) ?></strong></div>
          <div>Thành viên: <strong class="mono-num" style="color:var(--text-primary);"><?= $famJoinedCount ?>/<?= $famMaxSlots ?> tài khoản</strong></div>
          <div>Hiệu lực đến: <strong class="mono-num" style="color:var(--accent-ink);"><?= format_date($familyMembership['ngay_ket_thuc']) ?></strong></div>
        </div>
        <div style="font-size:12.5px;color:var(--text-secondary);">
          Bạn đang hưởng trọn vẹn quyền lợi Cao Cấp 320 kbps không quảng cáo và tải nhạc ngoại tuyến từ nhóm này.
        </div>

        <?php if (!empty($famRoster)): ?>
          <div class="table-wrap">
            <table class="prism-table">
              <thead>
                <tr>
                  <th>Thành viên trong nhóm</th>
                  <th>Vai trò</th>
                  <th style="text-align:right;">Ngày tham gia</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($famRoster as $member):
                    $isMe = ((int)$member['ma_nguoi_dung'] === $userId);
                ?>
                  <tr>
                    <td>
                      <strong><?= e($member['ho_ten']) ?><?= $isMe ? ' <span style="color:var(--accent-ink);font-weight:600;">(Bạn)</span>' : '' ?></strong>
                    </td>
                    <td>
                      <?php if ($member['is_owner']): ?>
                        <span class="badge badge-lime">Chủ nhóm</span>
                      <?php else: ?>
                        <span class="badge badge-muted">Thành viên</span>
                      <?php endif; ?>
                    </td>
                    <td class="mono-meta" style="text-align:right;">
                      <?= !empty($member['ngay_tham_gia']) ? format_date($member['ngay_tham_gia']) : '—' ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>

        <div style="padding-top:10px;border-top:1px solid var(--border);display:flex;justify-content:flex-end;">
          <form method="post"
                data-confirm="Rời khỏi Nhóm Gia đình|Bạn có chắc chắn muốn rời khỏi nhóm &quot;<?= e($familyMembership['ten_nhom']) ?>&quot;? Quyền lợi Cao Cấp 320kbps sẽ kết thúc ngay và tài khoản của bạn sẽ chuyển về gói Miễn phí.|Rời khỏi nhóm|danger">
            <input type="hidden" name="action" value="leave_family_group">
            <button type="submit" class="btn btn-danger btn-sm">Rời khỏi nhóm Gia đình</button>
          </form>
        </div>
      </div>
    <?php elseif (!empty($pendingInvites)): ?>
      <div style="display:flex;flex-direction:column;gap:12px;">
        <div style="font-size:13px;color:var(--accent-ink);font-weight:600;">
          Bạn đang có <?= count($pendingInvites) ?> lời mời tham gia Nhóm Gia đình chờ xác nhận
        </div>
        <?php foreach ($pendingInvites as $inv): ?>
          <div style="padding:14px 16px;background:var(--bg-elevated);border:1px solid var(--accent-soft-border);border-radius:var(--radius-md);display:flex;flex-direction:column;gap:10px;">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
              <strong style="font-size:14.5px;color:var(--text-primary);"><?= e($inv['ten_nhom']) ?></strong>
              <span class="badge badge-warning">Chờ xác nhận</span>
            </div>
            <div style="font-size:12.5px;color:var(--text-secondary);line-height:1.5;">
              Chủ nhóm: <strong style="color:var(--text-primary);"><?= e($inv['ten_chu_nhom']) ?></strong> (<?= e($inv['email_chu_nhom']) ?>)<br>
              Hạn gói Gia đình: <strong class="mono-num" style="color:var(--accent-ink);"><?= format_date($inv['ngay_ket_thuc']) ?></strong>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;padding-top:4px;">
              <form method="post">
                <input type="hidden" name="action" value="accept_family_invite">
                <input type="hidden" name="ma_thanh_vien" value="<?= (int)$inv['ma_thanh_vien'] ?>">
                <button type="submit" class="btn btn-primary btn-sm">Chấp nhận</button>
              </form>
              <form method="post">
                <input type="hidden" name="action" value="decline_family_invite">
                <input type="hidden" name="ma_thanh_vien" value="<?= (int)$inv['ma_thanh_vien'] ?>">
                <button type="submit" class="btn btn-secondary btn-sm">Từ chối</button>
              </form>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div style="padding:16px;background:var(--bg-elevated);border:1px solid var(--border);border-radius:8px;color:var(--text-secondary);font-size:13px;">
        Bạn chưa sở hữu gói <strong>Gia đình (99.000đ/tháng)</strong>. Hãy đăng ký gói Gia đình ở phía trên để tạo nhóm và mời tới 5 người thân cùng sử dụng.
      </div>
    <?php endif; ?>
  </section>

  <!-- Xác minh Sinh viên -->
  <section id="xac-minh-sv" class="panel" style="margin-bottom:0;height:100%;">
    <h3 style="margin:0 0 6px;font-size:17px;">Xác minh Thẻ Sinh viên</h3>
    <p style="margin:0 0 16px;font-size:13px;color:var(--text-secondary);">Xác minh để mở khóa gói Sinh viên <strong>29.000đ/tháng</strong> với đầy đủ quyền lợi Cao Cấp 320kbps.</p>

    <?php
    $svRetentionDays = max(0, min(30, (int)get_config('so_ngay_luu_anh_sv', '7')));
    $svLightboxData = null;
    if ($latestSv && trim((string)($latestSv['url_the_sv'] ?? '')) !== '') {
        $svLightboxData = [
            'src' => asset_url($latestSv['url_the_sv']),
            'school' => (string)$latestSv['truong_hoc'],
            'mssv' => (string)$latestSv['ma_so_sv'],
            'submittedAt' => format_datetime($latestSv['ngay_nop']),
            'statusLabel' => status_label($latestSv['trang_thai']),
            'statusClass' => status_class($latestSv['trang_thai']),
        ];
    }
    ?>

    <?php if ($validSv): ?>
      <!-- Case 1: Đã xác minh & còn hiệu lực -> ẨN hoàn toàn form nộp mới -->
      <div style="padding:16px;background:var(--bg-elevated);border:1px solid var(--badge-success-border, var(--border));border-radius:var(--radius-md);display:flex;flex-direction:column;gap:10px;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
          <strong style="font-size:14.5px;color:var(--success-text);">Đã xác minh sinh viên</strong>
          <span class="badge badge-success">Đã duyệt</span>
        </div>
        <div style="font-size:13px;color:var(--text-primary);">
          Trường: <strong><?= e($validSv['truong_hoc']) ?></strong> · MSSV: <strong class="mono-num"><?= e($validSv['ma_so_sv']) ?></strong>
        </div>
        <div style="font-size:12.5px;color:var(--text-secondary);">
          Ngày nộp: <span class="mono-num"><?= format_datetime($validSv['ngay_nop']) ?></span>
          <?php if (!empty($validSv['ngay_het_han'])): ?>
            · Hiệu lực đến: <strong class="mono-num" style="color:var(--accent-ink);"><?= format_date($validSv['ngay_het_han']) ?></strong>
          <?php endif; ?>
        </div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding-top:8px;border-top:1px solid var(--border);">
          <?php if (trim((string)($validSv['url_the_sv'] ?? '')) !== ''):
              $validLightbox = [
                  'src' => asset_url($validSv['url_the_sv']),
                  'school' => (string)$validSv['truong_hoc'],
                  'mssv' => (string)$validSv['ma_so_sv'],
                  'submittedAt' => format_datetime($validSv['ngay_nop']),
                  'statusLabel' => 'Đã duyệt',
                  'statusClass' => 'badge-success',
              ];
          ?>
            <button type="button" class="btn btn-secondary btn-sm"
                    onclick='PRISMApp.openStudentLightbox(<?= e(json_encode($validLightbox, JSON_UNESCAPED_UNICODE)) ?>)'>
              Xem ảnh thẻ đã nộp
            </button>
          <?php else: ?>
            <span class="badge badge-muted sv-privacy-badge"><?= prism_icon('lock', 12) ?> Đã xóa ảnh bảo mật</span>
          <?php endif; ?>
          <?php if ($studentPlanRow && $studentPlanCheck && $studentPlanCheck['allowed'] && (int)$ent['ma_goi'] !== (int)$studentPlanRow['ma_goi']): ?>
            <a class="btn btn-primary btn-sm" href="<?= e(url('customer/checkout.php?plan_id=' . (int)$studentPlanRow['ma_goi'])) ?>">
              Đăng ký gói Sinh viên 29.000đ/tháng →
            </a>
          <?php endif; ?>
        </div>
      </div>

    <?php elseif ($isPendingSv): ?>
      <!-- Case 2: Đang chờ duyệt -> ẨN hoàn toàn form nộp mới + cung cấp nút Hủy & nộp lại -->
      <div style="padding:16px;background:var(--bg-elevated);border:1px solid var(--badge-warning-border, var(--border));border-radius:var(--radius-md);display:flex;flex-direction:column;gap:10px;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
          <strong style="font-size:14px;color:var(--text-primary);">Hồ sơ #<?= (int)$latestSv['ma_xac_minh'] ?></strong>
          <?= render_status_badge($latestSv['trang_thai']) ?>
        </div>
        <div style="font-size:13px;color:var(--text-primary);">
          Trường: <strong><?= e($latestSv['truong_hoc']) ?></strong> · MSSV: <strong class="mono-num"><?= e($latestSv['ma_so_sv']) ?></strong>
        </div>
        <div style="font-size:12px;color:var(--text-secondary);">
          Ngày nộp: <span class="mono-num"><?= format_datetime($latestSv['ngay_nop']) ?></span>
        </div>
        <div style="padding:10px 12px;border-radius:var(--radius-sm);background:var(--badge-warning-bg);border:1px solid var(--badge-warning-border);color:var(--warning-text);font-size:12.5px;">
          Hồ sơ đang chờ quản trị viên xét duyệt. Bạn sẽ nhận được thông báo ngay khi có kết quả.
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;padding-top:6px;">
          <?php if ($svLightboxData): ?>
            <button type="button" class="btn btn-secondary btn-sm"
                    onclick='PRISMApp.openStudentLightbox(<?= e(json_encode($svLightboxData, JSON_UNESCAPED_UNICODE)) ?>)'>
              Xem ảnh thẻ sinh viên đã nộp
            </button>
          <?php endif; ?>
          <form method="post"
                data-confirm="Hủy hồ sơ đang chờ duyệt|Bạn muốn hủy hồ sơ xác minh đang chờ duyệt này để điền lại và nộp ảnh thẻ mới?|Hủy & nộp lại|danger">
            <input type="hidden" name="action" value="cancel_student_verification">
            <input type="hidden" name="ma_xac_minh" value="<?= (int)$latestSv['ma_xac_minh'] ?>">
            <button type="submit" class="btn btn-outline btn-sm" style="color:var(--danger-text);">Hủy &amp; nộp lại hồ sơ</button>
          </form>
        </div>
      </div>

    <?php else: ?>
      <!-- Case 3: Chưa nộp / Bị từ chối / Đã hết hạn -> Hiển thị form nộp hồ sơ -->
      <?php if ($latestSv): ?>
        <div style="padding:14px;background:var(--bg-elevated);border:1px solid var(--border);border-radius:var(--radius-md);margin-bottom:16px;">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;gap:8px;">
            <strong style="font-size:13.5px;">Hồ sơ gần nhất (#<?= (int)$latestSv['ma_xac_minh'] ?>)</strong>
            <?= render_status_badge($latestSv['trang_thai']) ?>
          </div>
          <div style="font-size:13px;color:var(--text-primary);">Trường: <strong><?= e($latestSv['truong_hoc']) ?></strong> · MSSV: <strong class="mono-num"><?= e($latestSv['ma_so_sv']) ?></strong></div>
          <div style="font-size:12px;color:var(--text-secondary);margin-top:4px;">Ngày nộp: <span class="mono-num"><?= format_datetime($latestSv['ngay_nop']) ?></span></div>
          <?php if (!empty($latestSv['ly_do_tu_choi'])): ?>
            <div style="margin-top:8px;padding:8px 10px;border-radius:var(--radius-sm);background:var(--danger-bg);border:1px solid var(--danger-border);color:var(--danger-text);font-size:12.5px;">
              <strong>Lý do từ chối:</strong> <?= e($latestSv['ly_do_tu_choi']) ?>
            </div>
          <?php endif; ?>
          <?php if ($svLightboxData): ?>
            <div style="margin-top:10px;">
              <button type="button" class="btn btn-secondary btn-sm"
                      onclick='PRISMApp.openStudentLightbox(<?= e(json_encode($svLightboxData, JSON_UNESCAPED_UNICODE)) ?>)'>
                Xem ảnh thẻ đã nộp trước đó
              </button>
            </div>
          <?php else: ?>
            <div style="margin-top:10px;">
              <span class="badge badge-muted sv-privacy-badge"><?= prism_icon('lock', 12) ?> Đã xóa ảnh bảo mật</span>
            </div>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="action" value="submit_student_verification">
        <div class="form-group">
          <label class="form-label">Tên trường Đại học / Cao đẳng</label>
          <input type="text" name="truong_hoc" class="form-control" placeholder="VD: Đại học Cần Thơ" required>
        </div>
        <div class="form-group">
          <label class="form-label">Mã số sinh viên (MSSV)</label>
          <input type="text" name="ma_so_sv" class="form-control" placeholder="VD: B2300001" required>
        </div>
        <div class="form-group">
          <label class="form-label">Ảnh chụp thẻ sinh viên</label>
          <label class="upload-box">
            <input type="file" name="the_sv" accept=".jpg,.jpeg,.png,.webp,.svg" required>
            <div class="upload-box-preview"><?= prism_icon('id-card', 20) ?></div>
            <div class="upload-box-info">
              <div class="upload-box-title">Chọn ảnh thẻ sinh viên</div>
              <div class="upload-box-sub">Hỗ trợ JPG, PNG, WEBP, SVG · Tối đa 15 MB</div>
            </div>
          </label>
          <div style="margin-top:8px;font-size:12px;color:var(--text-muted);line-height:1.45;">
            Theo quy định bảo vệ dữ liệu cá nhân, ảnh thẻ sinh viên sẽ tự động xóa vĩnh viễn sau <strong class="mono-num" style="color:var(--text-secondary);"><?= $svRetentionDays ?></strong> ngày kể từ khi hoàn tất xét duyệt.
          </div>
        </div>
        <button type="submit" class="btn btn-primary btn-sm">Gửi hồ sơ xác minh</button>
      </form>
    <?php endif; ?>
  </section>
</div>

<!-- Modal Lightbox Xem ảnh thẻ sinh viên -->
<div id="student-card-lightbox" class="modal-backdrop" onclick="if(event.target===this)PRISMApp.closeModal('student-card-lightbox')">
  <div class="modal-box student-lightbox-box">
    <button type="button" class="modal-close-btn" onclick="PRISMApp.closeModal('student-card-lightbox')" aria-label="Đóng"><?= prism_icon('x', 16) ?></button>
    <div class="modal-kicker">Xác minh sinh viên</div>
    <h3 id="scl-title" class="modal-title">Ảnh thẻ sinh viên đã nộp</h3>
    <div class="student-lightbox-img-wrap">
      <img id="scl-img" class="student-lightbox-img" src="" alt="Ảnh thẻ sinh viên">
    </div>
    <div class="student-lightbox-meta">
      <div class="student-lightbox-meta-item">
        <span class="student-lightbox-meta-label">Trường học</span>
        <span id="scl-school" class="student-lightbox-meta-val">—</span>
      </div>
      <div class="student-lightbox-meta-item">
        <span class="student-lightbox-meta-label">Mã số sinh viên (MSSV)</span>
        <span id="scl-mssv" class="student-lightbox-meta-val mono-num">—</span>
      </div>
      <div class="student-lightbox-meta-item">
        <span class="student-lightbox-meta-label">Ngày nộp</span>
        <span id="scl-date" class="student-lightbox-meta-val mono-num">—</span>
      </div>
      <div class="student-lightbox-meta-item">
        <span class="student-lightbox-meta-label">Trạng thái</span>
        <div><span id="scl-status" class="badge badge-muted">—</span></div>
      </div>
    </div>
  </div>
</div>

<!-- Modal Hủy gia hạn gói (Cuối chu kỳ) -->
<?php if ($ownSub && $ownSub['loai_goi'] !== 'mien_phi' && !$isScheduledCancel): ?>
<div id="cancel-sub-modal" class="modal-backdrop" onclick="if(event.target===this)PRISMApp.closeModal('cancel-sub-modal')">
  <div class="modal-box">
    <button type="button" class="modal-close-btn" onclick="PRISMApp.closeModal('cancel-sub-modal')"><?= prism_icon('x', 16) ?></button>
    <div class="modal-kicker">Hủy gia hạn thuê bao</div>
    <h3 class="modal-title">Xác nhận hủy gia hạn gói <?= e($ownSub['ten_goi']) ?></h3>
    <p style="color:var(--text-secondary);font-size:13.5px;margin:0 0 16px;line-height:1.55;">
      Khi xác nhận hủy, hệ thống sẽ tắt tự động gia hạn cho chu kỳ sau. Bạn <strong>vẫn tiếp tục hưởng trọn vẹn quyền lợi 320 kbps không quảng cáo đến hết ngày <span class="mono-num"><?= format_date($ownSub['ngay_ket_thuc']) ?></span></strong>, sau đó mới tự động chuyển về gói Miễn phí (128 kbps, có quảng cáo âm thanh sau mỗi 3 bài).
    </p>
    <form method="post">
      <input type="hidden" name="action" value="cancel_subscription">
      <input type="hidden" name="ma_dang_ky" value="<?= (int)$ownSub['ma_dang_ky'] ?>">
      <div class="form-group">
        <label class="form-label">Lý do hủy gia hạn</label>
        <textarea name="ly_do_huy" class="form-control" rows="3" placeholder="Cho chúng tôi biết lý do để cải thiện dịch vụ..." required></textarea>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn btn-secondary btn-sm" onclick="PRISMApp.closeModal('cancel-sub-modal')">Giữ nguyên gói</button>
        <button type="submit" class="btn btn-danger btn-sm">Xác nhận hủy gia hạn</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<?php render_customer_footer($ent); ?>
