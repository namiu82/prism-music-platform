<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_customer.php';

$ctx = render_customer_header('Thanh toán & Hóa đơn', 'billing');
$user = $ctx['user'];
$ent = $ctx['entitlement'];
$userId = (int)$user['ma_nguoi_dung'];

$typeFilter = trim((string)($_GET['loai'] ?? ''));
$allowedTypes = ['dang_ky_moi', 'nang_cap', 'gia_han', 'hoan_tien'];
if (!in_array($typeFilter, $allowedTypes, true)) {
    $typeFilter = '';
}

$statusFilter = trim((string)($_GET['status'] ?? ''));
$allowedStatuses = ['thanh_cong', 'that_bai', 'da_hoan_tien'];
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}

$txStmt = db()->prepare(
    "SELECT gd.*, dk.ngay_bat_dau, dk.ngay_ket_thuc, g.ten_goi,
            hd.ma_hoa_don, hd.so_hoa_don, hd.trang_thai AS trang_thai_hd
     FROM giao_dich gd
     JOIN dang_ky dk ON dk.ma_dang_ky = gd.ma_dang_ky
     JOIN goi_dich_vu g ON g.ma_goi = dk.ma_goi
     LEFT JOIN hoa_don hd ON hd.ma_giao_dich = gd.ma_giao_dich
     WHERE gd.ma_nguoi_dung = ?
     ORDER BY gd.thoi_gian DESC, gd.ma_giao_dich DESC"
);
$txStmt->execute([$userId]);
$allTransactions = $txStmt->fetchAll();

$totalSpent = 0.0;
$totalRefunded = 0.0;
foreach ($allTransactions as $t) {
    if ($t['loai_giao_dich'] === 'hoan_tien' && $t['trang_thai'] === 'thanh_cong') {
        $totalRefunded += (float)$t['so_tien'];
    } elseif ($t['trang_thai'] === 'thanh_cong') {
        $totalSpent += (float)$t['so_tien'];
    }
}

$filteredTransactions = array_values(array_filter($allTransactions, static function (array $t) use ($typeFilter, $statusFilter): bool {
    if ($typeFilter !== '' && $t['loai_giao_dich'] !== $typeFilter) return false;
    if ($statusFilter !== '' && $t['trang_thai'] !== $statusFilter) return false;
    return true;
}));
$txPage = paginate_slice($filteredTransactions, 15);
$transactions = $txPage['items'];
$filteredTotal = $txPage['meta']['total_rows'];
$hasFilter = ($typeFilter !== '' || $statusFilter !== '');
?>

<div class="three-col-grid" style="margin-bottom:20px;">
  <div class="kpi-card">
    <div class="kpi-label">Gói hiện tại</div>
    <div class="kpi-value" style="font-size:24px;color:var(--accent-ink);"><?= e($ent['ten_goi']) ?></div>
    <div class="kpi-sub"><?= $ent['ngay_ket_thuc'] ? 'Hết hạn: ' . format_date($ent['ngay_ket_thuc']) : 'Không giới hạn thời gian' ?></div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Tổng đã thanh toán</div>
    <div class="kpi-value" style="font-size:24px;"><?= format_vnd($totalSpent) ?></div>
    <div class="kpi-sub"><span class="kpi-delta-down">− <?= format_vnd($totalRefunded) ?></span> đã hoàn tiền</div>
  </div>
  <div class="kpi-card" style="display:flex;flex-direction:column;justify-content:space-between;">
    <div>
      <div class="kpi-label">Nâng cấp hoặc gia hạn gói</div>
      <div class="kpi-sub">Chuyển đổi chu kỳ tháng / năm linh hoạt</div>
    </div>
    <a class="btn btn-primary btn-sm" style="margin-top:12px;align-self:flex-start;" href="<?= e(url('customer/plans.php')) ?>">Chọn gói dịch vụ →</a>
  </div>
</div>

<section class="panel">
  <div class="panel-header" style="margin-bottom:14px;">
    <div>
      <h2 class="panel-title">Lịch sử giao dịch &amp; Hóa đơn</h2>
      <div class="panel-sub">Toàn bộ giao dịch thanh toán, nâng cấp và hoàn tiền kèm hóa đơn PDF</div>
    </div>
    <form method="get" class="toolbar-filters" style="flex:0 0 auto;min-width:0;">
      <select name="loai" class="form-control" style="width:auto;min-width:170px;" onchange="PRISMApp.submitForm(this.form)">
        <option value="">Tất cả loại giao dịch</option>
        <option value="dang_ky_moi" <?= $typeFilter === 'dang_ky_moi' ? 'selected' : '' ?>>Đăng ký mới</option>
        <option value="nang_cap" <?= $typeFilter === 'nang_cap' ? 'selected' : '' ?>>Nâng cấp</option>
        <option value="gia_han" <?= $typeFilter === 'gia_han' ? 'selected' : '' ?>>Gia hạn</option>
        <option value="hoan_tien" <?= $typeFilter === 'hoan_tien' ? 'selected' : '' ?>>Hoàn tiền</option>
      </select>
      <select name="status" class="form-control" style="width:auto;min-width:165px;" onchange="PRISMApp.submitForm(this.form)">
        <option value="">Tất cả trạng thái</option>
        <option value="thanh_cong" <?= $statusFilter === 'thanh_cong' ? 'selected' : '' ?>>Thành công</option>
        <option value="that_bai" <?= $statusFilter === 'that_bai' ? 'selected' : '' ?>>Thất bại</option>
        <option value="da_hoan_tien" <?= $statusFilter === 'da_hoan_tien' ? 'selected' : '' ?>>Đã hoàn tiền</option>
      </select>
    </form>
  </div>

  <?php if ($hasFilter): ?>
    <div class="filter-result-bar">
      <span>Đang hiển thị <strong><?= number_format($filteredTotal, 0, ',', '.') ?></strong> / <?= count($allTransactions) ?> giao dịch theo bộ lọc đang chọn</span>
      <a class="btn btn-secondary btn-sm" href="<?= e(url('customer/billing.php')) ?>">Xóa bộ lọc</a>
    </div>
  <?php endif; ?>

  <div class="table-wrap">
    <?php if (empty($transactions)): ?>
      <?= render_empty_state(
          $hasFilter ? 'Không có giao dịch khớp bộ lọc' : 'Chưa có giao dịch thanh toán nào',
          $hasFilter ? 'Thử thay đổi loại giao dịch hoặc trạng thái để xem đầy đủ lịch sử.' : 'Khi bạn nâng cấp gói Cao Cấp, Gia đình hoặc Sinh viên, hóa đơn PDF sẽ hiển thị tại đây.',
          $hasFilter
            ? '<a class="btn btn-secondary btn-sm" href="' . e(url('customer/billing.php')) . '">Xóa bộ lọc</a>'
            : '<a class="btn btn-primary btn-sm" href="' . e(url('customer/plans.php')) . '">Xem các gói dịch vụ</a>'
      ) ?>
    <?php else: ?>
      <table class="prism-table">
        <thead>
          <tr>
            <th>Mã GD</th>
            <th>Thời gian</th>
            <th>Gói dịch vụ</th>
            <th>Loại</th>
            <th>Phương thức</th>
            <th style="text-align:right;">Số tiền</th>
            <th>Trạng thái</th>
            <th style="text-align:right;">Hóa đơn PDF</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($transactions as $t): ?>
            <tr>
              <td>
                <strong class="mono-num">#<?= (int)$t['ma_giao_dich'] ?></strong>
                <div class="mono-meta" style="font-size:11px;"><?= e($t['ma_giao_dich_ngoai'] ?? '') ?></div>
                <?php if (!empty($t['ma_giao_dich_goc'])): ?>
                  <div style="font-size:11px;color:var(--warning-text);">Hoàn cho GD #<?= (int)$t['ma_giao_dich_goc'] ?></div>
                <?php endif; ?>
              </td>
              <td class="mono-meta"><?= format_datetime($t['thoi_gian']) ?></td>
              <td><strong><?= e($t['ten_goi']) ?></strong></td>
              <td><span class="badge <?= $t['loai_giao_dich'] === 'hoan_tien' ? 'badge-warning' : 'badge-muted' ?>"><?= e(tx_type_label($t['loai_giao_dich'])) ?></span></td>
              <td style="color:var(--text-secondary);"><?= e(payment_method_label($t['phuong_thuc'], $t['ma_giao_dich_ngoai'] ?? null)) ?></td>
              <td class="mono-num" style="text-align:right;font-weight:600;color:<?= $t['loai_giao_dich'] === 'hoan_tien' ? 'var(--danger-text)' : 'var(--text-primary)' ?>;">
                <?= $t['loai_giao_dich'] === 'hoan_tien' ? '-' : '' ?><?= format_vnd($t['so_tien']) ?>
              </td>
              <td><?= render_status_badge($t['trang_thai']) ?></td>
              <td style="text-align:right;">
                <?php if (!empty($t['ma_hoa_don'])): ?>
                  <a class="btn btn-outline btn-sm" href="<?= e(url('customer/invoice.php?id=' . (int)$t['ma_hoa_don'])) ?>" target="_blank">
                    Xem / PDF
                  </a>
                <?php else: ?>
                  <span style="color:var(--text-muted);font-size:12px;">—</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
  <?= render_pagination($txPage['meta'], '', 'giao dịch') ?>
</section>

<?php render_customer_footer($ent); ?>
