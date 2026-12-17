<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';

$user = require_login();
$statementId = (int)($_GET['id'] ?? 0);

$stmt = db()->prepare(
    "SELECT cp.*, hd.so_hop_dong, hd.ma_nha_cung_cap, hd.ngay_bat_dau AS hd_bat_dau, hd.ngay_ket_thuc AS hd_ket_thuc,
            ncc.ho_ten AS ten_ncc, ncc.email AS email_ncc, ncc.so_dien_thoai AS sdt_ncc,
            xn.ho_ten AS ten_nguoi_xac_nhan
     FROM chi_phi_ban_quyen cp
     JOIN hop_dong_ban_quyen hd ON hd.ma_hop_dong = cp.ma_hop_dong
     JOIN nguoi_dung ncc ON ncc.ma_nguoi_dung = hd.ma_nha_cung_cap
     LEFT JOIN nguoi_dung xn ON xn.ma_nguoi_dung = cp.nguoi_xac_nhan
     WHERE cp.ma_chi_phi = ?
     LIMIT 1"
);
$stmt->execute([$statementId]);
$st = $stmt->fetch();

if (!$st) {
    http_response_code(404);
    echo 'Không tìm thấy phiếu đối soát bản quyền.';
    exit;
}

if ($user['ten_vai_tro'] !== 'quan_tri_vien' && (int)$st['ma_nha_cung_cap'] !== (int)$user['ma_nguoi_dung']) {
    http_response_code(403);
    echo 'Bạn không có quyền xem phiếu đối soát này.';
    exit;
}

// Per-song listens breakdown recorded in lich_su_nghe during the period
$bdStmt = db()->prepare(
    "SELECT bh.ten_bai_hat, ns.ten_nghe_si, COUNT(lsn.ma_lich_su) AS luot_trong_ky
     FROM lich_su_nghe lsn
     JOIN bai_hat bh ON bh.ma_bai_hat = lsn.ma_bai_hat
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     WHERE ns.ma_nguoi_dung = ? AND DATE(lsn.thoi_gian_nghe) BETWEEN ? AND ?
     GROUP BY bh.ma_bai_hat, bh.ten_bai_hat, ns.ten_nghe_si
     ORDER BY luot_trong_ky DESC"
);
$bdStmt->execute([(int)$st['ma_nha_cung_cap'], $st['tu_ngay'], $st['den_ngay']]);
$songBreakdown = $bdStmt->fetchAll();

$reconciledTotal = (int)$st['tong_luot_nghe'];
$recordedSum = 0;
foreach ($songBreakdown as $sbRow) {
    $recordedSum += (int)$sbRow['luot_trong_ky'];
}
$reconcileDiff = $reconciledTotal - $recordedSum;

$backListUrl = ($user['ten_vai_tro'] === 'quan_tri_vien')
    ? url('admin/royalties.php')
    : url('provider/royalties.php');

$siteName = get_config('ten_website', 'PRISM Music');
$supportEmail = get_config('email_ho_tro', 'support@prismmusic.vn');
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8">
  <title>Phiếu đối soát bản quyền #<?= (int)$st['ma_chi_phi'] ?> — <?= e($siteName) ?></title>
  <link rel="icon" type="image/svg+xml" href="<?= e(url('assets/img/favicon.svg?v=1')) ?>">
  <link rel="shortcut icon" href="<?= e(url('assets/img/favicon.svg?v=1')) ?>">
  <style>
    * { box-sizing: border-box; }
    body { font-family: 'Segoe UI', Arial, sans-serif; background: #EEF3EB; color: #111815; margin: 0; padding: 28px; }
    .toolbar { max-width: 820px; margin: 0 auto 16px; display: flex; justify-content: space-between; align-items: center; }
    .btn { padding: 9px 16px; border-radius: 6px; font-weight: 700; font-size: 13px; border: 1px solid #C2D0BB; cursor: pointer; text-decoration: none; color: #111815; background: #FFFFFF; }
    .btn-primary { background: #B8FF00; border-color: #B8FF00; color: #0B0E0D; }
    .sheet { max-width: 820px; margin: 0 auto; background: #FFFFFF; border: 1px solid #D5E0CF; border-radius: 8px; padding: 42px 48px; }
    .head { display: flex; justify-content: space-between; align-items: flex-start; padding-bottom: 22px; border-bottom: 2px solid #111815; margin-bottom: 26px; }
    .grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; margin-bottom: 24px; font-size: 13.5px; }
    .lbl { font-size: 11.5px; text-transform: uppercase; letter-spacing: 0.06em; color: #536159; font-weight: 700; margin-bottom: 6px; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 24px; }
    th { text-align: left; background: #F3F6F1; padding: 11px 14px; font-size: 12px; color: #536159; border-bottom: 1px solid #D5E0CF; }
    td { padding: 12px 14px; border-bottom: 1px solid #EEF3EB; font-size: 13.5px; }
    .stamp { display: inline-block; padding: 4px 10px; border-radius: 6px; font-size: 12px; font-weight: 700; background: #DCF2D4; color: #1E5D17; }
    .stamp.pending { background: #FEF3C7; color: #92400E; }
    .stamp.cancelled { background: #FEE4E2; color: #B42318; }
    .summary-box { background: #F3F6F1; border: 1px solid #D5E0CF; border-radius: 8px; padding: 18px 20px; display: flex; justify-content: space-between; align-items: center; margin-bottom: 28px; }
    .sigs { display: grid; grid-template-columns: 1fr 1fr; gap: 32px; margin-top: 34px; text-align: center; font-size: 13px; }
    @media print {
      body { background: #FFFFFF; padding: 0; }
      .toolbar { display: none; }
      .sheet { border: none; padding: 18px; max-width: 100%; }
    }
  </style>
</head>
<body>
  <div class="toolbar">
    <a id="doc-back-btn" class="btn" href="<?= e($backListUrl) ?>">← Về danh sách</a>
    <button type="button" class="btn btn-primary" onclick="window.print()">In / Lưu Phiếu đối soát PDF</button>
  </div>

  <div class="sheet">
    <div class="head">
      <div>
        <?= prism_logo_svg(false) ?>
        <div style="margin-top:8px;font-size:12.5px;color:#536159;"><?= e($siteName) ?> • <?= e($supportEmail) ?></div>
      </div>
      <div style="text-align:right;">
        <div style="font-size:20px;font-weight:800;letter-spacing:0.03em;">PHIẾU ĐỐI SOÁT BẢN QUYỀN</div>
        <div style="font-size:13.5px;font-weight:700;margin-top:4px;">Mã phiếu: #BQ-<?= str_pad((string)$st['ma_chi_phi'], 4, '0', STR_PAD_LEFT) ?> • Kỳ <?= e($st['ky_doi_soat']) ?></div>
        <div style="font-size:12.5px;color:#536159;">Ngày lập: <?= format_datetime($st['ngay_tao']) ?></div>
        <div style="margin-top:8px;">
          <span class="stamp <?= $st['trang_thai'] === 'cho_thanh_toan' ? 'pending' : ($st['trang_thai'] === 'da_huy' ? 'cancelled' : '') ?>">
            <?= e(status_label($st['trang_thai'])) ?>
          </span>
        </div>
      </div>
    </div>

    <div class="grid-2">
      <div>
        <div class="lbl">Nhà cung cấp nội dung</div>
        <div><strong><?= e($st['ten_ncc']) ?></strong></div>
        <div>Email: <?= e($st['email_ncc']) ?></div>
        <div>Điện thoại: <?= e($st['sdt_ncc'] ?: '—') ?></div>
      </div>
      <div>
        <div class="lbl">Căn cứ hợp đồng & Giải ngân</div>
        <div>Số hợp đồng: <strong><?= e($st['so_hop_dong']) ?></strong></div>
        <div>Hiệu lực HĐ: <?= format_date($st['hd_bat_dau']) ?> – <?= format_date($st['hd_ket_thuc']) ?></div>
        <div>Kỳ đối soát: <strong><?= format_date($st['tu_ngay']) ?> → <?= format_date($st['den_ngay']) ?></strong></div>
        <?php if (!empty($st['ma_giao_dich_chi'])): ?>
          <div>Mã giao dịch chi: <strong><?= e($st['ma_giao_dich_chi']) ?></strong> (<?= format_datetime($st['ngay_thanh_toan']) ?>)</div>
        <?php endif; ?>
      </div>
    </div>

    <table>
      <thead>
        <tr>
          <th>Nội dung thanh toán bản quyền</th>
          <th style="text-align:right;">Tổng lượt nghe đối soát</th>
          <th style="text-align:right;">Đơn giá áp dụng</th>
          <th style="text-align:right;">Thành tiền</th>
        </tr>
      </thead>
      <tbody>
        <tr>
          <td>
            <strong>Chi trả phí bản quyền âm nhạc kỳ <?= e($st['ky_doi_soat']) ?></strong>
            <div style="font-size:12px;color:#536159;">Theo hợp đồng <?= e($st['so_hop_dong']) ?> (<?= format_date($st['tu_ngay']) ?> – <?= format_date($st['den_ngay']) ?>)</div>
          </td>
          <td style="text-align:right;font-weight:700;"><?= number_format((int)$st['tong_luot_nghe'], 0, ',', '.') ?></td>
          <td style="text-align:right;"><?= format_vnd($st['don_gia_ap_dung']) ?></td>
          <td style="text-align:right;font-weight:800;font-size:15px;"><?= format_vnd($st['so_tien_tra']) ?></td>
        </tr>
      </tbody>
    </table>

    <div class="summary-box">
      <div style="font-weight:700;font-size:14px;">Tổng số tiền bản quyền chi trả kỳ <?= e($st['ky_doi_soat']) ?></div>
      <div style="font-weight:800;font-size:22px;color:#1E5D17;"><?= format_vnd($st['so_tien_tra']) ?></div>
    </div>

    <?php if ($reconciledTotal > 0 || !empty($songBreakdown)): ?>
      <div class="lbl" style="margin-bottom:8px;">CHI TIẾT LƯỢT NGHE THEO BÀI HÁT TRONG KỲ</div>
      <table>
        <thead><tr><th>Bài hát / Hạng mục</th><th>Nghệ sĩ</th><th style="text-align:right;">Lượt nghe trong kỳ</th></tr></thead>
        <tbody>
          <?php foreach ($songBreakdown as $sb): ?>
            <tr>
              <td><strong><?= e($sb['ten_bai_hat']) ?></strong></td>
              <td><?= e($sb['ten_nghe_si']) ?></td>
              <td style="text-align:right;font-weight:700;"><?= number_format((int)$sb['luot_trong_ky'], 0, ',', '.') ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if ($reconcileDiff > 0): ?>
            <tr>
              <td>
                <strong>Lượt nghe ghi nhận từ các phiên phát khác trong kỳ</strong>
                <div style="font-size:12px;color:#536159;">Tổng hợp đối soát theo hợp đồng ngoài nhật ký phát mẫu chi tiết</div>
              </td>
              <td style="color:#536159;">Tổng hợp kỳ <?= e($st['ky_doi_soat']) ?></td>
              <td style="text-align:right;font-weight:700;"><?= number_format($reconcileDiff, 0, ',', '.') ?></td>
            </tr>
          <?php elseif ($reconcileDiff < 0): ?>
            <tr>
              <td>
                <strong>Điều chỉnh chốt kỳ đối soát</strong>
                <div style="font-size:12px;color:#536159;">Các lượt phát ghi nhận sau thời điểm chốt phiếu đối soát</div>
              </td>
              <td style="color:#536159;">—</td>
              <td style="text-align:right;font-weight:700;"><?= number_format($reconcileDiff, 0, ',', '.') ?></td>
            </tr>
          <?php endif; ?>
        </tbody>
        <tfoot>
          <tr style="background:#F3F6F1;">
            <td colspan="2" style="font-weight:800;border-top:2px solid #111815;border-bottom:none;">Tổng cộng lượt nghe đối soát</td>
            <td style="text-align:right;font-weight:800;font-size:15px;border-top:2px solid #111815;border-bottom:none;"><?= number_format($reconciledTotal, 0, ',', '.') ?></td>
          </tr>
        </tfoot>
      </table>
    <?php endif; ?>

    <div class="sigs">
      <div>
        <strong>Đại diện <?= e($siteName) ?></strong>
        <div style="color:#536159;font-size:12px;margin-top:4px;">Người xác nhận: <?= e($st['ten_nguoi_xac_nhan'] ?: 'Chờ xác nhận giải ngân') ?></div>
      </div>
      <div>
        <strong>Đại diện Nhà cung cấp</strong>
        <div style="color:#536159;font-size:12px;margin-top:4px;"><?= e($st['ten_ncc']) ?></div>
      </div>
    </div>
  </div>
  <script>
  (function () {
    var btn = document.getElementById('doc-back-btn');
    if (!btn) return;
    var fallbackUrl = btn.getAttribute('href');
    var openedInNewTab = (window.opener !== null && window.opener !== window) || window.history.length <= 1;
    if (openedInNewTab) {
      btn.textContent = '× Đóng tab';
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        window.close();
        setTimeout(function () {
          if (!window.closed) {
            window.location.href = fallbackUrl;
          }
        }, 150);
      });
    }
  })();
  </script>
</body>
</html>
