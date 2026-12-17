<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_provider.php';

$provider = render_provider_header('Tổng quan hoạt động', 'dashboard', 'Tổng quan hoạt động', 'Cập nhật lúc ' . date('H:i'));
$providerId = (int)$provider['ma_nguoi_dung'];

// 1. Song counts by moderation status & total lifetime listens for this provider
$kpiSongsStmt = db()->prepare(
    "SELECT COUNT(*) AS tong_bai,
            SUM(CASE WHEN bh.trang_thai = 'da_duyet' THEN 1 ELSE 0 END) AS da_duyet,
            SUM(CASE WHEN bh.trang_thai = 'cho_duyet' THEN 1 ELSE 0 END) AS cho_duyet,
            SUM(CASE WHEN bh.trang_thai = 'tu_choi' THEN 1 ELSE 0 END) AS tu_choi,
            SUM(CASE WHEN bh.trang_thai = 'an' THEN 1 ELSE 0 END) AS da_an,
            COALESCE(SUM(bh.luot_nghe), 0) AS tong_luot_nghe
     FROM bai_hat bh
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     WHERE ns.ma_nguoi_dung = ?"
);
$kpiSongsStmt->execute([$providerId]);
$songKpi = $kpiSongsStmt->fetch() ?: [
    'tong_bai' => 0,
    'da_duyet' => 0,
    'cho_duyet' => 0,
    'tu_choi' => 0,
    'da_an' => 0,
    'tong_luot_nghe' => 0,
];

// 2. Unique listeners & total listening duration (minutes)
$kpiListenStmt = db()->prepare(
    "SELECT COUNT(DISTINCT lsn.ma_nguoi_dung) AS so_nguoi_nghe,
            COALESCE(SUM(lsn.thoi_gian_nghe_giay), 0) AS tong_giay
     FROM lich_su_nghe lsn
     JOIN bai_hat bh ON bh.ma_bai_hat = lsn.ma_bai_hat
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     WHERE ns.ma_nguoi_dung = ?"
);
$kpiListenStmt->execute([$providerId]);
$listenKpi = $kpiListenStmt->fetch() ?: ['so_nguoi_nghe' => 0, 'tong_giay' => 0];
$totalMinutes = (int)round(((int)$listenKpi['tong_giay']) / 60);

// 3. Active / latest contract & current-month estimated royalty
$cStmt = db()->prepare(
    "SELECT * FROM hop_dong_ban_quyen
     WHERE ma_nha_cung_cap = ?
     ORDER BY FIELD(trang_thai, 'hieu_luc', 'het_han', 'cham_dut'), ma_hop_dong DESC
     LIMIT 1"
);
$cStmt->execute([$providerId]);
$contract = $cStmt->fetch() ?: null;

$contractDaysLeft = null;
$contractWarning = null;
$pendingRenewal = null;
if ($contract && !empty($contract['ngay_ket_thuc'])) {
    try {
        $todayDt = new DateTimeImmutable(date('Y-m-d'));
        $endDt = new DateTimeImmutable((string)$contract['ngay_ket_thuc']);
        $contractDaysLeft = (int)$todayDt->diff($endDt)->format('%r%a');
        if ($contract['trang_thai'] !== 'cham_dut' && $contractDaysLeft <= 30) {
            $contractWarning = $contractDaysLeft < 0
                ? 'Đã hết hạn ' . abs($contractDaysLeft) . ' ngày'
                : ($contractDaysLeft === 0 ? 'Hết hạn hôm nay' : 'Sắp hết hạn · Còn ' . $contractDaysLeft . ' ngày');
            $pendingRenewal = prism_get_pending_contract_renewal($contract);
        }
    } catch (Throwable $e) {
        $contractDaysLeft = null;
    }
}

$firstDay = date('Y-m-01');
$lastDay = date('Y-m-t');
$monthListensStmt = db()->prepare(
    "SELECT COUNT(*)
     FROM lich_su_nghe lsn
     JOIN bai_hat bh ON bh.ma_bai_hat = lsn.ma_bai_hat
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     WHERE ns.ma_nguoi_dung = ?
       AND DATE(lsn.thoi_gian_nghe) BETWEEN ? AND ?"
);
$monthListensStmt->execute([$providerId, $firstDay, $lastDay]);
$curMonthListens = (int)$monthListensStmt->fetchColumn();
$unitPrice = ($contract && $contract['trang_thai'] === 'hieu_luc') ? (float)$contract['don_gia_luot_nghe'] : 0.0;
$estimatedThisMonth = $curMonthListens * $unitPrice;

// Latest royalty statement & cumulative paid total
$latestStmt = db()->prepare(
    "SELECT cp.*, hd.so_hop_dong
     FROM chi_phi_ban_quyen cp
     JOIN hop_dong_ban_quyen hd ON hd.ma_hop_dong = cp.ma_hop_dong
     WHERE hd.ma_nha_cung_cap = ?
     ORDER BY cp.ky_doi_soat DESC, cp.ma_chi_phi DESC
     LIMIT 1"
);
$latestStmt->execute([$providerId]);
$latestRoyalty = $latestStmt->fetch() ?: null;

$paidSummaryStmt = db()->prepare(
    "SELECT COALESCE(SUM(CASE WHEN cp.trang_thai = 'da_thanh_toan' THEN cp.so_tien_tra ELSE 0 END), 0) AS tong_da_tra,
            COALESCE(SUM(CASE WHEN cp.trang_thai = 'cho_thanh_toan' THEN cp.so_tien_tra ELSE 0 END), 0) AS tong_cho_tra
     FROM chi_phi_ban_quyen cp
     JOIN hop_dong_ban_quyen hd ON hd.ma_hop_dong = cp.ma_hop_dong
     WHERE hd.ma_nha_cung_cap = ?"
);
$paidSummaryStmt->execute([$providerId]);
$royaltyTotals = $paidSummaryStmt->fetch() ?: ['tong_da_tra' => 0, 'tong_cho_tra' => 0];

// 4. 7-day listens bar chart (real data from lich_su_nghe)
$days = [];
for ($i = 6; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-{$i} days"));
    $days[$d] = ['label' => date('d/m', strtotime($d)), 'cnt' => 0];
}
$dayStmt = db()->prepare(
    "SELECT DATE(lsn.thoi_gian_nghe) AS d, COUNT(*) AS cnt
     FROM lich_su_nghe lsn
     JOIN bai_hat bh ON bh.ma_bai_hat = lsn.ma_bai_hat
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     WHERE ns.ma_nguoi_dung = ?
       AND lsn.thoi_gian_nghe >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
     GROUP BY d"
);
$dayStmt->execute([$providerId]);
foreach ($dayStmt->fetchAll() as $r) {
    if (isset($days[$r['d']])) {
        $days[$r['d']]['cnt'] = (int)$r['cnt'];
    }
}

// 5. Top 5 songs of this provider
$topStmt = db()->prepare(
    "SELECT bh.ma_bai_hat, bh.ten_bai_hat, bh.luot_nghe, bh.url_anh_bia, ns.ten_nghe_si
     FROM bai_hat bh
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     WHERE ns.ma_nguoi_dung = ? AND bh.trang_thai = 'da_duyet'
     ORDER BY bh.luot_nghe DESC
     LIMIT 5"
);
$topStmt->execute([$providerId]);
$topSongs = $topStmt->fetchAll();

// 6. Top managed artists by listens
$topArtistsStmt = db()->prepare(
    "SELECT ns.ma_nghe_si, ns.ten_nghe_si, ns.url_anh,
            COUNT(bh.ma_bai_hat) AS so_bai,
            COALESCE(SUM(bh.luot_nghe), 0) AS tong_luot
     FROM nghe_si ns
     LEFT JOIN bai_hat bh ON bh.ma_nghe_si = ns.ma_nghe_si AND bh.trang_thai = 'da_duyet'
     WHERE ns.ma_nguoi_dung = ?
     GROUP BY ns.ma_nghe_si, ns.ten_nghe_si, ns.url_anh
     ORDER BY tong_luot DESC, so_bai DESC, ns.ten_nghe_si ASC
     LIMIT 4"
);
$topArtistsStmt->execute([$providerId]);
$topManagedArtists = $topArtistsStmt->fetchAll();
?>

<!-- Ember Period Header -->
<div class="ember-period-row">
  <h2 class="ember-period-title">Tổng quan hoạt động<span>Tháng <?= (int)date('n') ?>/<?= date('Y') ?></span></h2>
  <span class="mono-meta">Cập nhật lúc <?= date('H:i') ?></span>
</div>

<!-- 4 Non-Redundant Real KPI Cards -->
<div class="kpi-grid">
  <div class="kpi-card">
    <div class="kpi-label">Lượt nghe</div>
    <div class="kpi-value"><?= format_short_number((int)$songKpi['tong_luot_nghe']) ?></div>
    <div class="kpi-sub"><span class="kpi-delta-up mono-num"><?= number_format((int)$songKpi['tong_luot_nghe'], 0, ',', '.') ?></span> lượt nghe toàn thời gian</div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Người nghe</div>
    <div class="kpi-value"><?= number_format((int)$listenKpi['so_nguoi_nghe'], 0, ',', '.') ?></div>
    <div class="kpi-sub">Tài khoản nghe duy nhất tích lũy</div>
  </div>
  <a class="kpi-card kpi-card-link" href="<?= e(url('provider/royalties.php')) ?>">
    <div class="kpi-label">Phí bản quyền tháng hiện tại</div>
    <div class="kpi-value" style="color:var(--accent-ink);"><?= format_vnd($estimatedThisMonth) ?></div>
    <div class="kpi-sub">
      <span class="kpi-delta-up mono-num"><?= number_format($curMonthListens, 0, ',', '.') ?></span> lượt nghe tháng này · <span class="mono-meta"><?= e($contract ? $contract['so_hop_dong'] : 'Chưa có HĐ') ?></span>
    </div>
  </a>
  <a class="kpi-card kpi-card-link" href="<?= e(url('provider/works.php')) ?>">
    <div class="kpi-label">Tác phẩm</div>
    <div class="kpi-value"><?= number_format((int)$songKpi['tong_bai'], 0, ',', '.') ?></div>
    <div class="kpi-sub">
      <span class="kpi-delta-up mono-num"><?= (int)$songKpi['da_duyet'] ?></span> đã duyệt ·
      <span class="<?= (int)$songKpi['cho_duyet'] > 0 ? 'kpi-delta-warn' : 'mono-meta' ?> mono-num"><?= (int)$songKpi['cho_duyet'] ?></span> chờ duyệt
    </div>
  </a>
</div>

<!-- Row 1: 7-day listens chart & Top Songs -->
<div class="grid-2-1 grid-stretch">
  <section class="panel" style="margin-bottom:0;height:100%;display:flex;flex-direction:column;">
    <div class="panel-header">
      <div>
        <h2 class="panel-title">Lượt nghe theo ngày</h2>
        <div class="panel-sub">
          7 ngày gần nhất · Tổng thời lượng nghe tích lũy: <strong class="mono-num" style="color:var(--text-primary);"><?= number_format($totalMinutes, 0, ',', '.') ?> phút</strong>
        </div>
      </div>
      <a class="btn btn-outline btn-sm" href="<?= e(url('provider/stats.php')) ?>">Chi tiết thống kê →</a>
    </div>
    <div style="flex:1;min-height:280px;position:relative;">
      <canvas id="providerDailyChart"></canvas>
    </div>
  </section>

  <section class="panel" style="margin-bottom:0;height:100%;display:flex;flex-direction:column;">
    <div class="panel-header">
      <div>
        <h2 class="panel-title">Top bài hát</h2>
        <div class="panel-sub">Theo tổng lượt nghe tích lũy · bấm để xem thống kê chi tiết</div>
      </div>
      <a class="btn btn-primary btn-sm" href="<?= e(url('provider/works.php?tab=songs&open=upload')) ?>">+ Đăng tải bài hát</a>
    </div>
    <?php if (empty($topSongs)): ?>
      <?= render_empty_state('Chưa có bài hát nổi bật', 'Tải lên bài hát mới để theo dõi lượt nghe tại đây.', '<a class="btn btn-primary btn-sm" href="' . e(url('provider/works.php?tab=songs&open=upload')) . '">+ Đăng tải bài hát</a>') ?>
    <?php else: ?>
      <div class="top-songs-list">
        <?php foreach ($topSongs as $ts): ?>
          <a class="top-song-row top-song-link" href="<?= e(url('provider/stats.php?q=' . urlencode($ts['ten_bai_hat']) . '#song-stats')) ?>">
            <img class="top-song-thumb" src="<?= e(asset_url($ts['url_anh_bia'])) ?>" alt="<?= e($ts['ten_bai_hat']) ?>">
            <div class="top-song-info">
              <div class="top-song-title"><?= e($ts['ten_bai_hat']) ?></div>
              <div class="top-song-meta"><span class="mono-meta"><?= format_short_number((int)$ts['luot_nghe']) ?></span> lượt nghe · <?= e($ts['ten_nghe_si']) ?></div>
            </div>
            <span class="activity-arrow" aria-hidden="true">→</span>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</div>

<!-- Row 2: Contract & Latest Settlement + Works Moderation & Top Managed Artists -->
<div class="grid-2 grid-stretch" style="margin-top:20px;">
  <!-- Block 1: Hợp đồng & Đối soát gần nhất -->
  <section class="panel" style="margin-bottom:0;height:100%;display:flex;flex-direction:column;gap:16px;">
    <div class="panel-header" style="margin-bottom:0;">
      <div>
        <h2 class="panel-title">Hợp đồng &amp; Đối soát gần nhất</h2>
        <div class="panel-sub">Thông tin điều khoản bản quyền và kỳ thanh toán mới nhất</div>
      </div>
      <a class="btn btn-outline btn-sm" href="<?= e(url('provider/royalties.php')) ?>">Phí bản quyền →</a>
    </div>

    <?php if ($contract): ?>
      <div class="prov-summary-box">
        <div class="prov-summary-head">
          <div>
            <div class="prov-summary-kicker">Hợp đồng hiện hành</div>
            <div class="prov-summary-title mono-num"><?= e($contract['so_hop_dong']) ?></div>
          </div>
          <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
            <?= render_status_badge((string)$contract['trang_thai']) ?>
            <?php if ($contractWarning !== null): ?>
              <span class="badge <?= ($contractDaysLeft !== null && $contractDaysLeft < 0) ? 'badge-danger' : 'badge-warning' ?>"><?= e($contractWarning) ?></span>
            <?php endif; ?>
          </div>
        </div>
        <div class="prov-kv-grid">
          <div class="prov-kv-item">
            <span class="prov-kv-label">Đơn giá bản quyền</span>
            <strong class="prov-kv-val mono-num" style="color:var(--accent-ink);"><?= format_vnd($contract['don_gia_luot_nghe']) ?> / lượt</strong>
          </div>
          <div class="prov-kv-item">
            <span class="prov-kv-label">Thời hạn hợp đồng</span>
            <strong class="prov-kv-val mono-num"><?= format_date($contract['ngay_bat_dau']) ?> – <?= format_date($contract['ngay_ket_thuc']) ?></strong>
          </div>
        </div>
        <?php if ($contractWarning !== null): ?>
          <div class="prov-contract-inline-alert">
            <span>
              <?= $pendingRenewal
                  ? 'Đã gửi yêu cầu gia hạn +' . (int)$pendingRenewal['months'] . ' tháng (đang chờ Quản trị viên duyệt).'
                  : 'Hợp đồng sắp hết hạn trong vòng 30 ngày. Bạn có thể gửi yêu cầu gia hạn ngay.' ?>
            </span>
            <a class="section-link" style="color:var(--warning-text);font-weight:600;" href="<?= e(url('provider/royalties.php')) ?>">
              <?= $pendingRenewal ? 'Theo dõi →' : 'Yêu cầu gia hạn →' ?>
            </a>
          </div>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div class="prov-summary-box" style="color:var(--text-secondary);font-size:13px;">
        Tài khoản chưa được gắn hợp đồng bản quyền hiệu lực. Vui lòng liên hệ Quản trị viên PRISM.
      </div>
    <?php endif; ?>

    <div class="prov-summary-box" style="margin-top:auto;">
      <div class="prov-summary-head">
        <div>
          <div class="prov-summary-kicker">Kỳ đối soát mới nhất</div>
          <div class="prov-summary-title">
            <?= $latestRoyalty ? ('Kỳ ' . e($latestRoyalty['ky_doi_soat'])) : 'Chưa phát sinh kỳ đối soát' ?>
          </div>
        </div>
        <?php if ($latestRoyalty): ?>
          <?= render_status_badge((string)$latestRoyalty['trang_thai']) ?>
        <?php endif; ?>
      </div>
      <?php if ($latestRoyalty): ?>
        <div class="prov-kv-grid">
          <div class="prov-kv-item">
            <span class="prov-kv-label">Số tiền kỳ này</span>
            <strong class="prov-kv-val mono-num"><?= format_vnd($latestRoyalty['so_tien_tra']) ?></strong>
          </div>
          <div class="prov-kv-item">
            <span class="prov-kv-label">Lượt nghe chốt sổ</span>
            <strong class="prov-kv-val mono-num"><?= number_format((int)$latestRoyalty['tong_luot_nghe'], 0, ',', '.') ?> lượt</strong>
          </div>
        </div>
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;padding-top:10px;margin-top:10px;border-top:1px solid var(--border);font-size:12.5px;color:var(--text-secondary);">
          <span>Tổng đã nhận: <strong class="mono-num" style="color:var(--success-text);"><?= format_vnd($royaltyTotals['tong_da_tra']) ?></strong></span>
          <?php if ((float)$royaltyTotals['tong_cho_tra'] > 0): ?>
            <span>Chờ chi trả: <strong class="mono-num" style="color:var(--warning-text);"><?= format_vnd($royaltyTotals['tong_cho_tra']) ?></strong></span>
          <?php elseif (!empty($latestRoyalty['ngay_thanh_toan'])): ?>
            <span>Thanh toán lúc <strong class="mono-num"><?= format_date($latestRoyalty['ngay_thanh_toan']) ?></strong></span>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <div style="font-size:13px;color:var(--text-secondary);">
          Chưa có phiếu đối soát bản quyền nào được lập. Doanh thu tạm tính tháng này là <strong class="mono-num" style="color:var(--accent-ink);"><?= format_vnd($estimatedThisMonth) ?></strong>.
        </div>
      <?php endif; ?>
    </div>
  </section>

  <!-- Block 2: Tình trạng tác phẩm & Hiệu suất theo Nghệ sĩ -->
  <section class="panel" style="margin-bottom:0;height:100%;display:flex;flex-direction:column;gap:16px;">
    <div class="panel-header" style="margin-bottom:0;">
      <div>
        <h2 class="panel-title">Tình trạng tác phẩm &amp; Hiệu suất Nghệ sĩ</h2>
        <div class="panel-sub">Phân bổ kiểm duyệt tác phẩm và nghệ sĩ dẫn đầu lượt nghe</div>
      </div>
      <a class="btn btn-outline btn-sm" href="<?= e(url('provider/works.php')) ?>">Quản lý tác phẩm →</a>
    </div>

    <div class="prov-status-grid">
      <a class="prov-status-tile is-success" href="<?= e(url('provider/works.php?tab=songs&status=da_duyet')) ?>">
        <span class="prov-status-num mono-num"><?= (int)$songKpi['da_duyet'] ?></span>
        <span class="prov-status-lbl">Đã duyệt</span>
      </a>
      <a class="prov-status-tile is-warning" href="<?= e(url('provider/works.php?tab=songs&status=cho_duyet')) ?>">
        <span class="prov-status-num mono-num"><?= (int)$songKpi['cho_duyet'] ?></span>
        <span class="prov-status-lbl">Chờ duyệt</span>
      </a>
      <a class="prov-status-tile is-danger" href="<?= e(url('provider/works.php?tab=songs&status=tu_choi')) ?>">
        <span class="prov-status-num mono-num"><?= (int)$songKpi['tu_choi'] ?></span>
        <span class="prov-status-lbl">Từ chối</span>
      </a>
      <a class="prov-status-tile is-muted" href="<?= e(url('provider/works.php?tab=songs&status=an')) ?>">
        <span class="prov-status-num mono-num"><?= (int)$songKpi['da_an'] ?></span>
        <span class="prov-status-lbl">Đã ẩn</span>
      </a>
    </div>

    <?php if ((int)$songKpi['cho_duyet'] > 0 || (int)$songKpi['tu_choi'] > 0): ?>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <?php if ((int)$songKpi['cho_duyet'] > 0): ?>
          <a class="btn btn-secondary btn-sm" href="<?= e(url('provider/works.php?tab=songs&status=cho_duyet')) ?>">
            Xem <?= (int)$songKpi['cho_duyet'] ?> bài chờ duyệt →
          </a>
        <?php endif; ?>
        <?php if ((int)$songKpi['tu_choi'] > 0): ?>
          <a class="btn btn-danger btn-sm" href="<?= e(url('provider/works.php?tab=songs&status=tu_choi')) ?>">
            Xử lý <?= (int)$songKpi['tu_choi'] ?> bài bị từ chối →
          </a>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <div style="margin-top:auto;">
      <div style="font-size:12px;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:8px;">
        Top Nghệ sĩ thuộc quản lý
      </div>
      <?php if (empty($topManagedArtists)): ?>
        <div style="font-size:13px;color:var(--text-secondary);">Chưa có hồ sơ nghệ sĩ nào thuộc đơn vị của bạn.</div>
      <?php else: ?>
        <div class="top-songs-list">
          <?php foreach ($topManagedArtists as $ma): ?>
            <a class="top-song-row top-song-link" href="<?= e(url('provider/stats.php?q=' . urlencode($ma['ten_nghe_si']) . '#song-stats')) ?>">
              <img class="top-song-thumb" style="border-radius:50%;" src="<?= e(asset_url($ma['url_anh'])) ?>" alt="<?= e($ma['ten_nghe_si']) ?>">
              <div class="top-song-info">
                <div class="top-song-title"><?= e($ma['ten_nghe_si']) ?></div>
                <div class="top-song-meta">
                  <span class="mono-meta"><?= number_format((int)$ma['tong_luot'], 0, ',', '.') ?></span> lượt nghe · <?= (int)$ma['so_bai'] ?> bài đã duyệt
                </div>
              </div>
              <span class="activity-arrow" aria-hidden="true">→</span>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </section>
</div>

<script data-pjax-run>
(function () {
  const canvas = document.getElementById('providerDailyChart');
  if (!canvas || typeof Chart === 'undefined') return;
  const run = () => {
    if (!canvas.isConnected) return;
    PRISMApp.registerChart(new Chart(canvas, {
      type: 'bar',
      data: {
        labels: <?= json_encode(array_values(array_column($days, 'label')), JSON_UNESCAPED_UNICODE) ?>,
        datasets: [{
          label: 'Lượt nghe',
          data: <?= json_encode(array_values(array_column($days, 'cnt'))) ?>,
          backgroundColor: '#84CC16',
          hoverBackgroundColor: '#B8FF00',
          borderRadius: 6,
          borderSkipped: false,
          maxBarThickness: 28
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { display: false } },
        scales: {
          y: { beginAtZero: true, min: 0, grace: '15%', ticks: { precision: 0 } },
          x: { grid: { display: false } }
        }
      }
    }));
  };
  if (window.PRISMApp) run();
  else document.addEventListener('DOMContentLoaded', run, { once: true });
})();
</script>

<?php render_provider_footer(); ?>
