<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_admin.php';

render_admin_header('Báo cáo & Thống kê', 'reports', 'Báo cáo Tài chính & Lợi nhuận', 'Doanh thu thực thu, chi phí bản quyền lượt nghe & lợi nhuận ròng theo thời gian thực');

$todayStr = date('Y-m-d');
$rawPreset = trim((string)($_GET['preset'] ?? ''));
$rawFrom = trim((string)($_GET['from'] ?? ''));
$rawTo = trim((string)($_GET['to'] ?? ''));

$isValidDate = static function (string $s): bool {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return false;
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $s);
    return $dt !== false && $dt->format('Y-m-d') === $s;
};

$dateError = '';
$activePreset = '30d';
$startDate = date('Y-m-d', strtotime('-29 days'));
$endDate = $todayStr;

if ($rawFrom !== '' || $rawTo !== '') {
    $candFrom = $isValidDate($rawFrom) ? $rawFrom : $todayStr;
    $candTo = $isValidDate($rawTo) ? $rawTo : $todayStr;
    if ($candFrom > $candTo) {
        $dateError = 'Ngày bắt đầu phải nhỏ hơn hoặc bằng ngày kết thúc. Đã giữ mốc 30 ngày gần nhất.';
    } else {
        $startDate = $candFrom;
        $endDate = $candTo;
        $activePreset = 'custom';
    }
} elseif (in_array($rawPreset, ['today', '7d', '30d', 'month', '6m'], true)) {
    $activePreset = $rawPreset;
    if ($rawPreset === 'today') {
        $startDate = $todayStr;
        $endDate = $todayStr;
    } elseif ($rawPreset === '7d') {
        $startDate = date('Y-m-d', strtotime('-6 days'));
    } elseif ($rawPreset === 'month') {
        $startDate = date('Y-m-01');
    } elseif ($rawPreset === '6m') {
        $startDate = date('Y-m-01', strtotime('-5 months'));
    } else {
        $startDate = date('Y-m-d', strtotime('-29 days'));
    }
}

$startDt = new DateTimeImmutable($startDate);
$endDt = new DateTimeImmutable($endDate);
$daySpan = max(1, (int)$startDt->diff($endDt)->days + 1);
$useMonthlyBuckets = $daySpan > 45;
$startTs = $startDate . ' 00:00:00';
$endTs = $endDate . ' 23:59:59';
$rangeLabel = $startDate === $endDate
    ? ('Hôm nay (' . format_date($startDate) . ')')
    : (format_date($startDate) . ' – ' . format_date($endDate));

// 1. Real-time KPI summary for selected window
$fin = prism_calc_financial_window($startDate, $endDate);
$grossRev = $fin['gross_rev'];
$refundRev = $fin['refund_rev'];
$netRev = $fin['net_rev'];
$totalListens = $fin['listens'];
$royaltyCost = $fin['royalty_cost'];
$netProfit = $fin['net_profit'];
$profitMargin = $fin['profit_margin'];

// Check settled royalty statements overlapping months in selected window (for clear accounting distinction)
$overlapMonths = [];
$mCur = new DateTimeImmutable($startDt->format('Y-m-01'));
$mLast = new DateTimeImmutable($endDt->format('Y-m-01'));
while ($mCur <= $mLast) {
    $overlapMonths[] = $mCur->format('Y-m');
    $mCur = $mCur->modify('+1 month');
}
$settledPaidInOverlap = 0.0;
if (!empty($overlapMonths)) {
    $phM = implode(',', array_fill(0, count($overlapMonths), '?'));
    $stSettled = db()->prepare(
        "SELECT COALESCE(SUM(so_tien_tra), 0)
         FROM chi_phi_ban_quyen
         WHERE trang_thai = 'da_thanh_toan' AND ky_doi_soat IN ({$phM})"
    );
    $stSettled->execute($overlapMonths);
    $settledPaidInOverlap = (float)$stSettled->fetchColumn();
}

// KPI 4: New paid subscriptions in selected range + overall conversion rate
$newPaidSubsStmt = db()->prepare(
    "SELECT COUNT(*)
     FROM dang_ky dk
     JOIN goi_dich_vu gd ON gd.ma_goi = dk.ma_goi
     WHERE gd.loai_goi <> 'mien_phi'
       AND dk.ngay_dang_ky BETWEEN ? AND ?"
);
$newPaidSubsStmt->execute([$startTs, $endTs]);
$newPaidSubsInRange = (int)$newPaidSubsStmt->fetchColumn();

$totalCustomers = max(1, (int)db()->query("SELECT COUNT(*) FROM nguoi_dung nd JOIN vai_tro vt ON vt.ma_vai_tro = nd.ma_vai_tro WHERE vt.ten_vai_tro = 'khach_hang'")->fetchColumn());
$paidCustomers = (int)db()->query(
    "SELECT COUNT(DISTINCT dk.ma_nguoi_dung)
     FROM dang_ky dk
     JOIN goi_dich_vu gd ON gd.ma_goi = dk.ma_goi
     WHERE gd.loai_goi <> 'mien_phi' AND dk.trang_thai IN ('dang_hoat_dong', 'sap_het_han')"
)->fetchColumn();
$convRate = round(($paidCustomers / $totalCustomers) * 100, 1);

// 2. Build time buckets (daily if <= 45 days, monthly if > 45 days) for 2-line chart, breakdown table & new subs chart
$buckets = [];
if ($useMonthlyBuckets) {
    $cur = new DateTimeImmutable($startDt->format('Y-m-01'));
    $lastM = new DateTimeImmutable($endDt->format('Y-m-01'));
    while ($cur <= $lastM) {
        $k = $cur->format('Y-m');
        $buckets[$k] = [
            'label' => $cur->format('m/Y'),
            'table_label' => 'Tháng ' . $cur->format('m/Y'),
            'tx_count' => 0,
            'gross' => 0.0,
            'refund' => 0.0,
            'net' => 0.0,
            'listens' => 0,
            'royalty' => 0.0,
            'profit' => 0.0,
            'new_subs' => 0,
        ];
        $cur = $cur->modify('+1 month');
    }
    $sqlBucketGd = "DATE_FORMAT(thoi_gian, '%Y-%m')";
    $sqlBucketLsn = "DATE_FORMAT(lsn.thoi_gian_nghe, '%Y-%m')";
    $sqlBucketDk = "DATE_FORMAT(dk.ngay_dang_ky, '%Y-%m')";
} else {
    $cur = $startDt;
    while ($cur <= $endDt) {
        $k = $cur->format('Y-m-d');
        $buckets[$k] = [
            'label' => $cur->format('d/m'),
            'table_label' => $cur->format('d/m/Y'),
            'tx_count' => 0,
            'gross' => 0.0,
            'refund' => 0.0,
            'net' => 0.0,
            'listens' => 0,
            'royalty' => 0.0,
            'profit' => 0.0,
            'new_subs' => 0,
        ];
        $cur = $cur->modify('+1 day');
    }
    $sqlBucketGd = "DATE(thoi_gian)";
    $sqlBucketLsn = "DATE(lsn.thoi_gian_nghe)";
    $sqlBucketDk = "DATE(dk.ngay_dang_ky)";
}

// Populate transactions per bucket
$gdBucketStmt = db()->prepare(
    "SELECT {$sqlBucketGd} AS bk,
            COUNT(*) AS tx_count,
            COALESCE(SUM(CASE WHEN loai_giao_dich <> 'hoan_tien' THEN so_tien ELSE 0 END), 0) AS gross_rev,
            COALESCE(SUM(CASE WHEN loai_giao_dich = 'hoan_tien' THEN so_tien ELSE 0 END), 0) AS refund_rev
     FROM giao_dich
     WHERE trang_thai = 'thanh_cong' AND thoi_gian BETWEEN ? AND ?
     GROUP BY bk"
);
$gdBucketStmt->execute([$startTs, $endTs]);
foreach ($gdBucketStmt->fetchAll() as $r) {
    $bk = (string)$r['bk'];
    if (isset($buckets[$bk])) {
        $buckets[$bk]['tx_count'] = (int)$r['tx_count'];
        $buckets[$bk]['gross'] = (float)$r['gross_rev'];
        $buckets[$bk]['refund'] = (float)$r['refund_rev'];
        $buckets[$bk]['net'] = (float)$r['gross_rev'] - (float)$r['refund_rev'];
    }
}

// Populate listen-based royalty per bucket (zero double-counting via provider rate map)
$providerRates = prism_get_provider_royalty_rates();
$lsnBucketStmt = db()->prepare(
    "SELECT {$sqlBucketLsn} AS bk, ns.ma_nguoi_dung AS provider_id, COUNT(*) AS listens
     FROM lich_su_nghe lsn
     JOIN bai_hat bh ON bh.ma_bai_hat = lsn.ma_bai_hat
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     WHERE lsn.thoi_gian_nghe BETWEEN ? AND ?
     GROUP BY bk, ns.ma_nguoi_dung"
);
$lsnBucketStmt->execute([$startTs, $endTs]);
foreach ($lsnBucketStmt->fetchAll() as $r) {
    $bk = (string)$r['bk'];
    if (isset($buckets[$bk])) {
        $cnt = (int)$r['listens'];
        $rate = $providerRates[(int)$r['provider_id']] ?? 0.0;
        $buckets[$bk]['listens'] += $cnt;
        $buckets[$bk]['royalty'] += $cnt * $rate;
    }
}

// Populate new subscriptions per bucket
$dkBucketStmt = db()->prepare(
    "SELECT {$sqlBucketDk} AS bk, COUNT(*) AS cnt
     FROM dang_ky dk
     JOIN goi_dich_vu gd ON gd.ma_goi = dk.ma_goi
     WHERE gd.loai_goi <> 'mien_phi' AND dk.ngay_dang_ky BETWEEN ? AND ?
     GROUP BY bk"
);
$dkBucketStmt->execute([$startTs, $endTs]);
foreach ($dkBucketStmt->fetchAll() as $r) {
    $bk = (string)$r['bk'];
    if (isset($buckets[$bk])) {
        $buckets[$bk]['new_subs'] = (int)$r['cnt'];
    }
}

// Compute net profit per bucket & totals
$totTx = 0;
$totGross = 0.0;
$totRefund = 0.0;
$totNet = 0.0;
$totRoyalty = 0.0;
foreach ($buckets as $k => $b) {
    $buckets[$k]['profit'] = $b['net'] - $b['royalty'];
    $totTx += $b['tx_count'];
    $totGross += $b['gross'];
    $totRefund += $b['refund'];
    $totNet += $b['net'];
    $totRoyalty += $b['royalty'];
}
$totProfit = $totNet - $totRoyalty;

// 3. Revenue by package type (filtered by selected range)
$revPlanStmt = db()->prepare(
    "SELECT g.ten_goi,
            SUM(CASE WHEN gd.loai_giao_dich = 'hoan_tien' THEN -gd.so_tien ELSE gd.so_tien END) AS net_rev
     FROM giao_dich gd
     JOIN dang_ky dk ON dk.ma_dang_ky = gd.ma_dang_ky
     JOIN goi_dich_vu g ON g.ma_goi = dk.ma_goi
     WHERE gd.trang_thai = 'thanh_cong' AND gd.thoi_gian BETWEEN ? AND ?
     GROUP BY g.ma_goi, g.ten_goi
     ORDER BY net_rev DESC"
);
$revPlanStmt->execute([$startTs, $endTs]);
$revByPlan = $revPlanStmt->fetchAll();

// 4. Current active user distribution by plan
$distByPlan = db()->query(
    "SELECT g.ten_goi, COUNT(dk.ma_dang_ky) AS cnt
     FROM goi_dich_vu g
     LEFT JOIN dang_ky dk ON dk.ma_goi = g.ma_goi AND dk.trang_thai IN ('dang_hoat_dong', 'sap_het_han')
     GROUP BY g.ma_goi, g.ten_goi
     HAVING cnt > 0
     ORDER BY cnt DESC"
)->fetchAll();

// 5. Top Songs & Top Artists by listens
$topSongs = db()->query(
    "SELECT bh.ten_bai_hat, ns.ten_nghe_si, bh.luot_nghe
     FROM bai_hat bh JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     WHERE bh.trang_thai = 'da_duyet'
     ORDER BY bh.luot_nghe DESC LIMIT 6"
)->fetchAll();

$topArtists = db()->query(
    "SELECT ns.ten_nghe_si, SUM(bh.luot_nghe) AS tong_nghe
     FROM bai_hat bh JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     WHERE bh.trang_thai = 'da_duyet'
     GROUP BY ns.ma_nghe_si, ns.ten_nghe_si
     ORDER BY tong_nghe DESC LIMIT 6"
)->fetchAll();

$distPalette = ['#84CC16', '#4CC38A', '#38BDF8', '#94A3B8', '#E5B552', '#F97316'];
$totalPlanUsers = array_sum(array_map(static fn(array $r): int => (int)$r['cnt'], $distByPlan));
$totalTopSongPlays = array_sum(array_map(static fn(array $r): int => (int)$r['luot_nghe'], $topSongs));

$chartLabels = array_values(array_column($buckets, 'label'));
$chartRevData = array_values(array_map(static fn(array $b): float => round($b['net'], 2), $buckets));
$chartRoyData = array_values(array_map(static fn(array $b): float => round($b['royalty'], 2), $buckets));
$chartSubsData = array_values(array_column($buckets, 'new_subs'));
?>

<!-- Top Date-Range Bar (Quick Presets + Custom From/To) -->
<section class="panel date-range-panel">
  <div class="date-range-bar">
    <div class="date-range-presets">
      <a class="btn btn-sm <?= $activePreset === 'today' ? 'btn-primary' : 'btn-outline' ?>" href="<?= e(url('admin/reports.php?preset=today')) ?>">Hôm nay</a>
      <a class="btn btn-sm <?= $activePreset === '7d' ? 'btn-primary' : 'btn-outline' ?>" href="<?= e(url('admin/reports.php?preset=7d')) ?>">7 ngày</a>
      <a class="btn btn-sm <?= $activePreset === '30d' ? 'btn-primary' : 'btn-outline' ?>" href="<?= e(url('admin/reports.php?preset=30d')) ?>">30 ngày</a>
      <a class="btn btn-sm <?= $activePreset === 'month' ? 'btn-primary' : 'btn-outline' ?>" href="<?= e(url('admin/reports.php?preset=month')) ?>">Tháng này</a>
      <a class="btn btn-sm <?= $activePreset === '6m' ? 'btn-primary' : 'btn-outline' ?>" href="<?= e(url('admin/reports.php?preset=6m')) ?>">6 tháng</a>
    </div>

    <form method="get" action="<?= e(url('admin/reports.php')) ?>" class="date-range-custom" id="admin-reports-range-form">
      <label class="date-range-field">
        <span>Từ ngày</span>
        <input type="date" name="from" id="rep-date-from" class="form-control date-input-sm" value="<?= e($startDate) ?>" max="<?= e($todayStr) ?>" required>
      </label>
      <label class="date-range-field">
        <span>Đến ngày</span>
        <input type="date" name="to" id="rep-date-to" class="form-control date-input-sm" value="<?= e($endDate) ?>" max="<?= e($todayStr) ?>" required>
      </label>
      <button type="submit" class="btn btn-primary btn-sm">Áp dụng</button>
    </form>
  </div>
  <?php if ($dateError !== ''): ?>
    <div class="alert alert-error" style="margin:12px 0 0;"><?= e($dateError) ?></div>
  <?php endif; ?>
</section>

<!-- 4 Real-Time Range-Filtered KPI Cards -->
<div class="kpi-grid">
  <div class="kpi-card">
    <div class="kpi-label">Tổng doanh thu thu được (Ròng)</div>
    <div class="kpi-value" style="color:var(--accent-ink);"><?= format_vnd($netRev) ?></div>
    <div class="kpi-sub">
      Tổng thu: <span class="mono-num"><?= format_vnd($grossRev) ?></span> · Hoàn: <span class="mono-num"><?= format_vnd($refundRev) ?></span>
    </div>
  </div>

  <div class="kpi-card">
    <div class="kpi-label">Chi phí bản quyền (theo lượt nghe)</div>
    <div class="kpi-value" style="color:#F97316;"><?= format_vnd($royaltyCost) ?></div>
    <div class="kpi-sub" style="flex-wrap:wrap;">
      <span class="mono-num"><?= number_format($totalListens, 0, ',', '.') ?></span> lượt nghe phát sinh
      <?php if ($settledPaidInOverlap > 0): ?>
        <span>· Đã chi trả chốt sổ: <strong class="mono-num"><?= format_vnd($settledPaidInOverlap) ?></strong></span>
      <?php endif; ?>
    </div>
  </div>

  <div class="kpi-card">
    <div class="kpi-label">Lợi nhuận ròng (sau bản quyền)</div>
    <div class="kpi-value" style="color:<?= $netProfit >= 0 ? 'var(--success-text)' : 'var(--danger-text)' ?>;">
      <?= $netProfit < 0 ? '−' . format_vnd(abs($netProfit)) : format_vnd($netProfit) ?>
    </div>
    <div class="kpi-sub">
      <?php if ($profitMargin !== null): ?>
        <span class="<?= $netProfit >= 0 ? 'kpi-delta-up' : 'kpi-delta-down' ?> mono-num">
          <?= $netProfit >= 0 ? '↑' : '↓' ?> <?= number_format($profitMargin, 1, ',', '.') ?>%
        </span>
        <span>tỷ suất lợi nhuận</span>
      <?php else: ?>
        <span>Doanh thu − Bản quyền trong kỳ</span>
      <?php endif; ?>
    </div>
  </div>

  <div class="kpi-card">
    <div class="kpi-label">Đăng ký mới &amp; Chuyển đổi</div>
    <div class="kpi-value"><?= number_format($newPaidSubsInRange, 0, ',', '.') ?> <span style="font-size:15px;font-weight:500;color:var(--text-secondary);">gói trả phí</span></div>
    <div class="kpi-sub">
      Chuyển đổi toàn hệ thống: <strong class="kpi-delta-up mono-num"><?= number_format($convRate, 1, ',', '.') ?>%</strong> (<?= $paidCustomers ?>/<?= $totalCustomers ?> KH)
    </div>
  </div>
</div>

<!-- Full-Width 2-Line Comparison Chart: Total Revenue vs Royalty Cost -->
<section class="panel">
  <div class="panel-header">
    <div>
      <h2 class="panel-title">Đối chiếu Tổng doanh thu và Chi phí bản quyền theo thời gian</h2>
      <div class="panel-sub">
        <?= $useMonthlyBuckets ? 'Tổng hợp theo từng tháng' : 'Biến động theo từng ngày' ?> · Khoảng chọn: <strong class="mono-num"><?= e($rangeLabel) ?></strong> (di chuột vào từng mốc để xem Lợi nhuận ròng)
      </div>
    </div>
    <div style="display:flex;align-items:center;gap:14px;font-size:12.5px;color:var(--text-secondary);flex-wrap:wrap;">
      <span style="display:inline-flex;align-items:center;gap:6px;"><i style="width:10px;height:10px;border-radius:50%;background:#84CC16;display:inline-block;"></i> Tổng doanh thu ròng</span>
      <span style="display:inline-flex;align-items:center;gap:6px;"><i style="width:10px;height:10px;border-radius:50%;background:#F97316;display:inline-block;"></i> Chi phí bản quyền lượt nghe</span>
    </div>
  </div>
  <div style="height:310px;width:100%;position:relative;">
    <canvas id="dualFinanceLineChart"></canvas>
  </div>
</section>

<!-- Detailed Financial Breakdown Table with Sticky Total Footer -->
<section class="panel">
  <div class="panel-header" style="margin-bottom:14px;">
    <div>
      <h2 class="panel-title">Bảng thống kê chi tiết tài chính theo mốc thời gian</h2>
      <div class="panel-sub">Đối soát từng <?= $useMonthlyBuckets ? 'tháng' : 'ngày' ?> trong khoảng <strong class="mono-num"><?= e($rangeLabel) ?></strong></div>
    </div>
    <span class="badge badge-muted mono-num"><?= count($buckets) ?> <?= $useMonthlyBuckets ? 'tháng' : 'ngày' ?></span>
  </div>

  <div class="table-scroll reports-finance-scroll">
    <table class="light-table">
      <thead>
        <tr>
          <th>Thời gian</th>
          <th style="text-align:right;">Giao dịch</th>
          <th style="text-align:right;">Tổng thu</th>
          <th style="text-align:right;">Hoàn tiền</th>
          <th style="text-align:right;">Doanh thu ròng</th>
          <th style="text-align:right;">Phí bản quyền</th>
          <th style="text-align:right;">Lợi nhuận ròng</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($buckets as $b): ?>
          <tr>
            <td class="mono-num" style="font-weight:500;"><?= e($b['table_label']) ?></td>
            <td class="mono-num" style="text-align:right;color:<?= $b['tx_count'] > 0 ? 'var(--text-primary)' : 'var(--text-muted)' ?>;"><?= number_format($b['tx_count'], 0, ',', '.') ?></td>
            <td class="mono-num" style="text-align:right;"><?= format_vnd($b['gross']) ?></td>
            <td class="mono-num" style="text-align:right;color:<?= $b['refund'] > 0 ? 'var(--danger-text)' : 'var(--text-muted)' ?>;"><?= $b['refund'] > 0 ? ('−' . format_vnd($b['refund'])) : '0đ' ?></td>
            <td class="mono-num" style="text-align:right;font-weight:600;color:<?= $b['net'] > 0 ? 'var(--accent-ink)' : 'var(--text-secondary)' ?>;"><?= format_vnd($b['net']) ?></td>
            <td class="mono-num" style="text-align:right;color:<?= $b['royalty'] > 0 ? '#F97316' : 'var(--text-muted)' ?>;"><?= format_vnd($b['royalty']) ?></td>
            <td class="mono-num" style="text-align:right;font-weight:700;color:<?= $b['profit'] >= 0 ? 'var(--success-text)' : 'var(--danger-text)' ?>;">
              <?= $b['profit'] < 0 ? ('−' . format_vnd(abs($b['profit']))) : format_vnd($b['profit']) ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr class="reports-total-row">
          <td><strong>Tổng cộng</strong></td>
          <td class="mono-num" style="text-align:right;"><strong><?= number_format($totTx, 0, ',', '.') ?></strong></td>
          <td class="mono-num" style="text-align:right;"><strong><?= format_vnd($totGross) ?></strong></td>
          <td class="mono-num" style="text-align:right;color:<?= $totRefund > 0 ? 'var(--danger-text)' : 'var(--text-secondary)' ?>;"><strong><?= $totRefund > 0 ? ('−' . format_vnd($totRefund)) : '0đ' ?></strong></td>
          <td class="mono-num" style="text-align:right;color:var(--accent-ink);"><strong><?= format_vnd($totNet) ?></strong></td>
          <td class="mono-num" style="text-align:right;color:#F97316;"><strong><?= format_vnd($totRoyalty) ?></strong></td>
          <td class="mono-num" style="text-align:right;color:<?= $totProfit >= 0 ? 'var(--success-text)' : 'var(--danger-text)' ?>;">
            <strong><?= $totProfit < 0 ? ('−' . format_vnd(abs($totProfit))) : format_vnd($totProfit) ?></strong>
          </td>
        </tr>
      </tfoot>
    </table>
  </div>
</section>

<!-- Row 1 (2-Col Equal Height): New Paid Subscriptions + Revenue by Package (both filtered by selected range) -->
<div class="grid-2 reports-equal-grid">
  <section class="panel">
    <div class="panel-header">
      <div>
        <h2 class="panel-title">Đăng ký thuê bao mới</h2>
        <div class="panel-sub">Lượt đăng ký gói trả phí trong khoảng <strong class="mono-num"><?= e($rangeLabel) ?></strong></div>
      </div>
      <span class="badge badge-lime mono-num"><?= number_format($newPaidSubsInRange, 0, ',', '.') ?> gói</span>
    </div>
    <div class="reports-card-body">
      <div style="height:250px;width:100%;position:relative;"><canvas id="lineSubsChart"></canvas></div>
    </div>
  </section>

  <section class="panel">
    <div class="panel-header">
      <div>
        <h2 class="panel-title">Doanh thu theo loại gói</h2>
        <div class="panel-sub">Đóng góp doanh thu ròng từng gói dịch vụ trong khoảng thời gian đã chọn</div>
      </div>
    </div>
    <div class="reports-card-body">
      <?php if (empty($revByPlan)): ?>
        <?= render_empty_state('Chưa phát sinh doanh thu trong kỳ', 'Không có giao dịch gói trả phí thành công nào trong khoảng thời gian đang chọn.') ?>
      <?php else: ?>
        <div style="height:250px;width:100%;position:relative;"><canvas id="barRevPlanChart"></canvas></div>
      <?php endif; ?>
    </div>
  </section>
</div>

<!-- Row 2 (2-Col Equal Height): Active User Plan Distribution + Top Songs / Artists -->
<div class="grid-2 reports-equal-grid">
  <section class="panel">
    <div class="panel-header">
      <div>
        <h2 class="panel-title">Phân bố người dùng theo gói hiện tại</h2>
        <div class="panel-sub">Tỷ trọng gói đang hoạt động trên toàn hệ thống</div>
      </div>
    </div>
    <div class="reports-card-body">
      <div class="doughnut-layout">
        <div class="doughnut-canvas-box">
          <canvas id="pieUserPlanChart"></canvas>
        </div>
        <div class="doughnut-legend-list">
          <?php foreach ($distByPlan as $di => $dp):
              $pct = $totalPlanUsers > 0 ? round(((int)$dp['cnt'] / $totalPlanUsers) * 100, 1) : 0;
              $sw = $distPalette[$di % count($distPalette)];
          ?>
            <div class="doughnut-legend-row">
              <div class="doughnut-legend-left">
                <span class="doughnut-swatch" style="background:<?= $sw ?>;"></span>
                <span class="doughnut-legend-name"><?= e($dp['ten_goi']) ?></span>
              </div>
              <span class="doughnut-legend-val"><?= (int)$dp['cnt'] ?> · <?= number_format($pct, 1, ',', '.') ?>%</span>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
  </section>

  <section class="panel">
    <div class="panel-header">
      <div>
        <h2 class="panel-title">Top bài hát / Nghệ sĩ nghe nhiều nhất</h2>
        <div class="panel-sub">Số liệu lượt nghe cộng dồn của các tác phẩm đã duyệt</div>
      </div>
      <div class="reports-mini-switch" role="tablist">
        <button type="button" class="reports-mini-btn active" data-top-switch="songs">Bài hát</button>
        <button type="button" class="reports-mini-btn" data-top-switch="artists">Nghệ sĩ</button>
      </div>
    </div>
    <div class="reports-card-body">
      <div data-top-panel="songs">
        <div class="doughnut-layout">
          <div class="doughnut-canvas-box">
            <canvas id="pieTopSongsChart"></canvas>
          </div>
          <div class="doughnut-legend-list">
            <?php foreach ($topSongs as $si => $ts):
                $sw = $distPalette[$si % count($distPalette)];
            ?>
              <div class="doughnut-legend-row">
                <div class="doughnut-legend-left">
                  <span class="doughnut-swatch" style="background:<?= $sw ?>;"></span>
                  <span class="doughnut-legend-name" title="<?= e($ts['ten_bai_hat'] . ' — ' . $ts['ten_nghe_si']) ?>"><?= e($ts['ten_bai_hat']) ?></span>
                </div>
                <span class="doughnut-legend-val"><?= format_short_number((int)$ts['luot_nghe']) ?></span>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

      <div data-top-panel="artists" style="display:none;width:100%;">
        <div class="table-scroll">
          <table class="light-table">
            <thead><tr><th style="width:60px;">Hạng</th><th>Nghệ sĩ</th><th style="text-align:right;">Tổng lượt nghe</th></tr></thead>
            <tbody>
              <?php foreach ($topArtists as $idx => $ar): ?>
                <tr>
                  <td class="mono-meta">#<?= $idx + 1 ?></td>
                  <td><strong><?= e($ar['ten_nghe_si']) ?></strong></td>
                  <td class="mono-num" style="text-align:right;font-weight:600;"><?= number_format((int)$ar['tong_nghe'], 0, ',', '.') ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </section>
</div>

<script data-pjax-run>
(function () {
  const rangeForm = document.getElementById('admin-reports-range-form');
  if (rangeForm && rangeForm.dataset.prismBound !== '1') {
    rangeForm.dataset.prismBound = '1';
    rangeForm.addEventListener('submit', (e) => {
      const f = document.getElementById('rep-date-from')?.value || '';
      const t = document.getElementById('rep-date-to')?.value || '';
      if (f && t && f > t) {
        e.preventDefault();
        e.stopImmediatePropagation();
        if (window.PRISMApp) PRISMApp.toast('error', 'Ngày bắt đầu phải nhỏ hơn hoặc bằng ngày kết thúc.');
      }
    });
  }

  document.querySelectorAll('[data-top-switch]').forEach((btn) => {
    if (btn.dataset.prismBound === '1') return;
    btn.dataset.prismBound = '1';
    btn.addEventListener('click', () => {
      const target = btn.getAttribute('data-top-switch');
      document.querySelectorAll('[data-top-switch]').forEach((b) => b.classList.toggle('active', b === btn));
      document.querySelectorAll('[data-top-panel]').forEach((p) => {
        p.style.display = p.getAttribute('data-top-panel') === target ? '' : 'none';
      });
    });
  });

  function fmtVnd(v) {
    const n = Math.round(Number(v) || 0);
    return (n < 0 ? '−' : '') + Math.abs(n).toLocaleString('vi-VN') + 'đ';
  }

  function initAdminReportsCharts() {
    if (typeof Chart === 'undefined' || !window.PRISMApp) return;
    const dualCanvas = document.getElementById('dualFinanceLineChart');
    if (!dualCanvas || !dualCanvas.isConnected) return;

    const palette = <?= json_encode($distPalette) ?>;
    const labels = <?= json_encode($chartLabels, JSON_UNESCAPED_UNICODE) ?>;
    const revData = <?= json_encode($chartRevData) ?>;
    const royData = <?= json_encode($chartRoyData) ?>;
    const subsData = <?= json_encode($chartSubsData) ?>;
    const ptCount = labels.length;
    const ptRadius = ptCount === 1 ? 6 : (ptCount >= 25 ? 2.5 : 3.5);

    function makeCenterTextPlugin(bigValue, smallLabel) {
      return {
        id: 'prismDoughnutCenter',
        afterDraw(chart) {
          const { ctx, chartArea } = chart;
          if (!chartArea) return;
          const cx = (chartArea.left + chartArea.right) / 2;
          const cy = (chartArea.top + chartArea.bottom) / 2;
          const colors = PRISMApp.chartColors();
          ctx.save();
          ctx.textAlign = 'center';
          ctx.textBaseline = 'middle';
          ctx.fillStyle = colors.primaryText;
          ctx.font = "700 22px 'Plus Jakarta Sans', sans-serif";
          ctx.fillText(bigValue, cx, cy - 8);
          ctx.fillStyle = colors.text;
          ctx.font = "500 11px 'Plus Jakarta Sans', sans-serif";
          ctx.fillText(smallLabel, cx, cy + 13);
          ctx.restore();
        }
      };
    }

    // 1. Full-Width 2-Line Comparison Chart (Revenue vs Royalty Cost, 3-line tooltip w/ Net Profit)
    const dualCtx = dualCanvas.getContext('2d');
    const revGrad = dualCtx.createLinearGradient(0, 0, 0, 300);
    revGrad.addColorStop(0, 'rgba(132, 204, 22, 0.22)');
    revGrad.addColorStop(1, 'rgba(132, 204, 22, 0.00)');

    const royGrad = dualCtx.createLinearGradient(0, 0, 0, 300);
    royGrad.addColorStop(0, 'rgba(249, 115, 22, 0.16)');
    royGrad.addColorStop(1, 'rgba(249, 115, 22, 0.00)');

    PRISMApp.registerChart(new Chart(dualCanvas, {
      type: 'line',
      data: {
        labels: labels,
        datasets: [
          {
            label: 'Tổng doanh thu ròng',
            data: revData,
            borderColor: '#84CC16',
            backgroundColor: revGrad,
            borderWidth: 2.5,
            fill: true,
            cubicInterpolationMode: 'monotone',
            tension: 0.32,
            pointRadius: ptRadius,
            pointHoverRadius: 6,
            pointBackgroundColor: '#B8FF00',
            pointBorderColor: '#84CC16'
          },
          {
            label: 'Chi phí bản quyền lượt nghe',
            data: royData,
            borderColor: '#F97316',
            backgroundColor: royGrad,
            borderWidth: 2.5,
            fill: true,
            cubicInterpolationMode: 'monotone',
            tension: 0.32,
            pointRadius: ptRadius,
            pointHoverRadius: 6,
            pointBackgroundColor: '#FB923C',
            pointBorderColor: '#F97316'
          }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: { display: false },
          tooltip: {
            callbacks: {
              label: (ctx) => ' ' + ctx.dataset.label + ': ' + fmtVnd(ctx.parsed.y),
              afterBody: (items) => {
                if (!items || !items.length) return '';
                const idx = items[0].dataIndex;
                const r = Number(revData[idx] || 0);
                const c = Number(royData[idx] || 0);
                const p = r - c;
                return 'Lợi nhuận ròng: ' + fmtVnd(p) + ' (= Doanh thu − Bản quyền)';
              }
            }
          }
        },
        scales: {
          y: {
            beginAtZero: true,
            min: 0,
            grace: '12%',
            ticks: {
              callback: (val) => Number(val).toLocaleString('vi-VN') + 'đ'
            }
          },
          x: {
            grid: { display: false },
            ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 12 }
          }
        }
      }
    }));

    // 2. New Paid Subscriptions Line Chart
    const subsCanvas = document.getElementById('lineSubsChart');
    if (subsCanvas) {
      const subsCtx = subsCanvas.getContext('2d');
      const subsGrad = subsCtx.createLinearGradient(0, 0, 0, 240);
      subsGrad.addColorStop(0, 'rgba(132, 204, 22, 0.28)');
      subsGrad.addColorStop(1, 'rgba(132, 204, 22, 0.00)');

      PRISMApp.registerChart(new Chart(subsCanvas, {
        type: 'line',
        data: {
          labels: labels,
          datasets: [{
            label: 'Đăng ký mới',
            data: subsData,
            borderColor: '#84CC16',
            backgroundColor: subsGrad,
            borderWidth: 2.5,
            fill: true,
            cubicInterpolationMode: 'monotone',
            tension: 0.35,
            pointRadius: ptRadius,
            pointHoverRadius: 5,
            pointBackgroundColor: '#B8FF00',
            pointBorderColor: '#84CC16'
          }]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: { legend: { display: false } },
          scales: {
            y: { beginAtZero: true, min: 0, grace: '15%', ticks: { precision: 0 } },
            x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 10 } }
          }
        }
      }));
    }

    // 3. Revenue by Plan Bar Chart
    const revPlanCanvas = document.getElementById('barRevPlanChart');
    if (revPlanCanvas) {
      PRISMApp.registerChart(new Chart(revPlanCanvas, {
        type: 'bar',
        data: {
          labels: <?= json_encode(array_column($revByPlan, 'ten_goi'), JSON_UNESCAPED_UNICODE) ?>,
          datasets: [{
            label: 'Doanh thu (VND)',
            data: <?= json_encode(array_map(static fn($x) => max(0, (float)$x['net_rev']), $revByPlan)) ?>,
            backgroundColor: '#84CC16',
            hoverBackgroundColor: '#B8FF00',
            borderRadius: 6,
            borderSkipped: false,
            maxBarThickness: 32
          }]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: {
            legend: { display: false },
            tooltip: { callbacks: { label: (ctx) => ' Doanh thu ròng: ' + fmtVnd(ctx.parsed.y) } }
          },
          scales: {
            y: { beginAtZero: true, min: 0, ticks: { callback: (val) => Number(val).toLocaleString('vi-VN') + 'đ' } },
            x: { grid: { display: false } }
          }
        }
      }));
    }

    // 4. Current Plan Distribution Doughnut
    const planPieCanvas = document.getElementById('pieUserPlanChart');
    if (planPieCanvas) {
      PRISMApp.registerChart(new Chart(planPieCanvas, {
        type: 'doughnut',
        data: {
          labels: <?= json_encode(array_column($distByPlan, 'ten_goi'), JSON_UNESCAPED_UNICODE) ?>,
          datasets: [{
            data: <?= json_encode(array_map('intval', array_column($distByPlan, 'cnt'))) ?>,
            backgroundColor: palette,
            borderWidth: 0,
            hoverOffset: 5
          }]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          cutout: '68%',
          plugins: { legend: { display: false } }
        },
        plugins: [makeCenterTextPlugin(<?= json_encode(number_format($totalPlanUsers, 0, ',', '.')) ?>, 'thuê bao')]
      }));
    }

    // 5. Top Songs Doughnut
    const songPieCanvas = document.getElementById('pieTopSongsChart');
    if (songPieCanvas) {
      PRISMApp.registerChart(new Chart(songPieCanvas, {
        type: 'doughnut',
        data: {
          labels: <?= json_encode(array_column($topSongs, 'ten_bai_hat'), JSON_UNESCAPED_UNICODE) ?>,
          datasets: [{
            data: <?= json_encode(array_map('intval', array_column($topSongs, 'luot_nghe'))) ?>,
            backgroundColor: palette,
            borderWidth: 0,
            hoverOffset: 5
          }]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          cutout: '68%',
          plugins: { legend: { display: false } }
        },
        plugins: [makeCenterTextPlugin(<?= json_encode(format_short_number($totalTopSongPlays)) ?>, 'lượt nghe')]
      }));
    }
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initAdminReportsCharts, { once: true });
  else initAdminReportsCharts();
})();
</script>

<?php render_admin_footer(); ?>
