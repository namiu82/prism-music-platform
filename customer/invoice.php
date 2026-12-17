<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';

$user = require_login();
$invoiceId = (int)($_GET['id'] ?? 0);

$stmt = db()->prepare(
    "SELECT hd.*, gd.ma_giao_dich, gd.ma_nguoi_dung, gd.phuong_thuc, gd.loai_giao_dich, gd.thoi_gian, gd.ma_giao_dich_ngoai,
            dk.ngay_bat_dau, dk.ngay_ket_thuc, g.ten_goi, g.chu_ky, g.so_chu_ky,
            nd.ho_ten, nd.email, nd.so_dien_thoai
     FROM hoa_don hd
     JOIN giao_dich gd ON gd.ma_giao_dich = hd.ma_giao_dich
     JOIN dang_ky dk ON dk.ma_dang_ky = gd.ma_dang_ky
     JOIN goi_dich_vu g ON g.ma_goi = dk.ma_goi
     JOIN nguoi_dung nd ON nd.ma_nguoi_dung = gd.ma_nguoi_dung
     WHERE hd.ma_hoa_don = ?
     LIMIT 1"
);
$stmt->execute([$invoiceId]);
$inv = $stmt->fetch();

if (!$inv) {
    http_response_code(404);
    echo 'Không tìm thấy hóa đơn.';
    exit;
}

if ($user['ten_vai_tro'] !== 'quan_tri_vien' && (int)$inv['ma_nguoi_dung'] !== (int)$user['ma_nguoi_dung']) {
    http_response_code(403);
    echo 'Bạn không có quyền xem hóa đơn này.';
    exit;
}

$backListUrl = ($user['ten_vai_tro'] === 'quan_tri_vien')
    ? url('admin/transactions.php?tab=invoices')
    : url('customer/billing.php');

$siteName = get_config('ten_website', 'PRISM Music');
$supportEmail = get_config('email_ho_tro', 'support@prismmusic.vn');
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8">
  <title>Hóa đơn <?= e($inv['so_hoa_don']) ?> — <?= e($siteName) ?></title>
  <link rel="icon" type="image/svg+xml" href="<?= e(url('assets/img/favicon.svg?v=1')) ?>">
  <link rel="shortcut icon" href="<?= e(url('assets/img/favicon.svg?v=1')) ?>">
  <style>
    * { box-sizing: border-box; }
    body { font-family: 'Segoe UI', Arial, sans-serif; background: #EEF3EB; color: #111815; margin: 0; padding: 28px; }
    .toolbar { max-width: 794px; margin: 0 auto 16px; display: flex; justify-content: space-between; align-items: center; }
    .btn { padding: 9px 16px; border-radius: 6px; font-weight: 700; font-size: 13px; border: 1px solid #C8D4C2; cursor: pointer; text-decoration: none; color: #111815; background: #FFFFFF; }
    .btn-primary { background: #B8FF00; border-color: #B8FF00; color: #0B0E0D; }
    .sheet { max-width: 794px; margin: 0 auto; background: #FFFFFF; border: 1px solid #DDE5D8; border-radius: 8px; padding: 44px 48px; }
    .head { display: flex; justify-content: space-between; align-items: flex-start; padding-bottom: 24px; border-bottom: 2px solid #111815; margin-bottom: 28px; }
    .grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; margin-bottom: 28px; font-size: 13.5px; }
    .lbl { font-size: 11.5px; text-transform: uppercase; letter-spacing: 0.06em; color: #5E6B64; font-weight: 700; margin-bottom: 6px; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 24px; }
    th { text-align: left; background: #F4F7F2; padding: 11px 14px; font-size: 12px; color: #5E6B64; border-bottom: 1px solid #DDE5D8; }
    td { padding: 13px 14px; border-bottom: 1px solid #EEF3EB; font-size: 13.5px; }
    .totals { width: 320px; margin-left: auto; }
    .totals tr td { padding: 7px 4px; border-bottom: none; }
    .totals tr.grand td { border-top: 2px solid #111815; padding-top: 12px; font-size: 16px; font-weight: 800; }
    .stamp { display: inline-block; padding: 4px 10px; border-radius: 6px; font-size: 12px; font-weight: 700; background: #E1F3DB; color: #206019; }
    .stamp.refunded { background: #FEE4E2; color: #B42318; }
    @media print {
      body { background: #FFFFFF; padding: 0; }
      .toolbar { display: none; }
      .sheet { border: none; padding: 20px; max-width: 100%; }
    }
  </style>
</head>
<body>
  <div class="toolbar">
    <a id="doc-back-btn" class="btn" href="<?= e($backListUrl) ?>">← Về danh sách</a>
    <button type="button" class="btn btn-primary" onclick="window.print()">In / Lưu hóa đơn PDF</button>
  </div>

  <div class="sheet">
    <div class="head">
      <div>
        <?= prism_logo_svg(false) ?>
        <div style="margin-top:8px;font-size:12.5px;color:#5E6B64;"><?= e($siteName) ?> • <?= e($supportEmail) ?></div>
      </div>
      <div style="text-align:right;">
        <div style="font-size:22px;font-weight:800;letter-spacing:0.04em;">HÓA ĐƠN ĐIỆN TỬ</div>
        <div style="font-size:13.5px;font-weight:700;margin-top:4px;">Số: <?= e($inv['so_hoa_don']) ?></div>
        <div style="font-size:12.5px;color:#5E6B64;">Ngày xuất: <?= format_datetime($inv['ngay_xuat']) ?></div>
        <div style="margin-top:8px;">
          <span class="stamp <?= $inv['trang_thai'] === 'da_hoan_tien' ? 'refunded' : '' ?>"><?= e(status_label($inv['trang_thai'])) ?></span>
        </div>
      </div>
    </div>

    <div class="grid-2">
      <div>
        <div class="lbl">Thông tin khách hàng</div>
        <div><strong><?= e($inv['ho_ten']) ?></strong></div>
        <div>Email: <?= e($inv['email']) ?></div>
        <div>Điện thoại: <?= e($inv['so_dien_thoai'] ?: 'Chưa cập nhật') ?></div>
      </div>
      <div>
        <div class="lbl">Thông tin giao dịch</div>
        <div>Mã giao dịch: <strong>#<?= (int)$inv['ma_giao_dich'] ?></strong> (<?= e($inv['ma_giao_dich_ngoai'] ?: '—') ?>)</div>
        <div>Phương thức: <strong><?= e(payment_method_label($inv['phuong_thuc'], $inv['ma_giao_dich_ngoai'] ?? null)) ?></strong></div>
        <div>Loại giao dịch: <strong><?= e(tx_type_label($inv['loai_giao_dich'])) ?></strong></div>
      </div>
    </div>

    <table>
      <thead>
        <tr>
          <th>Mô tả dịch vụ</th>
          <th>Chu kỳ áp dụng</th>
          <th style="text-align:right;">Thành tiền</th>
        </tr>
      </thead>
      <tbody>
        <tr>
          <td>
            <strong>Gói dịch vụ <?= e($inv['ten_goi']) ?></strong>
            <div style="font-size:12px;color:#5E6B64;">Thời hạn: <?= format_date($inv['ngay_bat_dau']) ?> — <?= format_date($inv['ngay_ket_thuc']) ?></div>
          </td>
          <td><?= e(cycle_label($inv['chu_ky'], (int)$inv['so_chu_ky'])) ?></td>
          <td style="text-align:right;font-weight:700;"><?= format_vnd($inv['tien_truoc_thue']) ?></td>
        </tr>
      </tbody>
    </table>

    <table class="totals">
      <tr>
        <td style="color:#5E6B64;">Tiền trước thuế:</td>
        <td style="text-align:right;font-weight:600;"><?= format_vnd($inv['tien_truoc_thue']) ?></td>
      </tr>
      <tr>
        <td style="color:#5E6B64;">Thuế GTGT (VAT):</td>
        <td style="text-align:right;font-weight:600;"><?= format_vnd($inv['tien_thue']) ?></td>
      </tr>
      <tr class="grand">
        <td>Tổng cộng thanh toán:</td>
        <td style="text-align:right;"><?= format_vnd($inv['tong_tien']) ?></td>
      </tr>
    </table>

    <div style="margin-top:42px;padding-top:16px;border-top:1px solid #DDE5D8;font-size:12px;color:#5E6B64;text-align:center;">
      Hóa đơn được tạo tự động bởi hệ thống <?= e($siteName) ?>. Mọi thắc mắc vui lòng liên hệ <?= e($supportEmail) ?>.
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
