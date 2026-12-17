<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_provider.php';

$provider = render_provider_header('Thống kê lượt nghe', 'stats');
$providerId = (int)$provider['ma_nguoi_dung'];

$todayStr = date('Y-m-d');
$rawPreset = trim((string)($_GET['preset'] ?? ''));
$rawDays = isset($_GET['days']) ? (int)$_GET['days'] : 0;
$rawFrom = trim((string)($_GET['from'] ?? ''));
$rawTo = trim((string)($_GET['to'] ?? ''));

$isValidDate = static function (string $s): bool {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return false;
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $s);
    return $dt !== false && $dt->format('Y-m-d') === $s;
};

$dateError = '';
$activePreset = '14d';
$startDate = date('Y-m-d', strtotime('-13 days'));
$endDate = $todayStr;

if ($rawFrom !== '' || $rawTo !== '') {
    $candFrom = $isValidDate($rawFrom) ? $rawFrom : $todayStr;
    $candTo = $isValidDate($rawTo) ? $rawTo : $todayStr;
    if ($candFrom > $candTo) {
        $dateError = 'Ngày bắt đầu phải nhỏ hơn hoặc bằng ngày kết thúc. Đã giữ mốc 14 ngày gần nhất.';
    } else {
        $startDate = $candFrom;
        $endDate = $candTo;
        $activePreset = 'custom';
    }
} elseif ($rawPreset !== '' && in_array($rawPreset, ['7d', '14d', '30d', 'month'], true)) {
    $activePreset = $rawPreset;
    if ($rawPreset === '7d') {
        $startDate = date('Y-m-d', strtotime('-6 days'));
    } elseif ($rawPreset === '30d') {
        $startDate = date('Y-m-d', strtotime('-29 days'));
    } elseif ($rawPreset === 'month') {
        $startDate = date('Y-m-01');
    } else {
        $startDate = date('Y-m-d', strtotime('-13 days'));
    }
} elseif (in_array($rawDays, [7, 14, 30], true)) {
    $activePreset = $rawDays . 'd';
    $startDate = date('Y-m-d', strtotime('-' . ($rawDays - 1) . ' days'));
}

$startDt = new DateTimeImmutable($startDate);
$endDt = new DateTimeImmutable($endDate);
$daySpan = max(1, (int)$startDt->diff($endDt)->days + 1);
$useMonthlyBuckets = $daySpan > 45;
$startTs = $startDate . ' 00:00:00';
$endTs = $endDate . ' 23:59:59';
$rangeLabel = format_date($startDate) . ' – ' . format_date($endDate);

$q = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
if (!in_array($statusFilter, ['', 'da_duyet', 'cho_duyet', 'hidden_rejected'], true)) {
    $statusFilter = '';
}

// Provider contract rate for dynamic estimated royalty in selected range
$cStmt = db()->prepare(
    "SELECT so_hop_dong, don_gia_luot_nghe, trang_thai
     FROM hop_dong_ban_quyen
     WHERE ma_nha_cung_cap = ?
     ORDER BY FIELD(trang_thai, 'hieu_luc', 'het_han', 'cham_dut'), ma_hop_dong DESC
     LIMIT 1"
);
$cStmt->execute([$providerId]);
$contract = $cStmt->fetch() ?: null;
$unitPrice = ($contract && $contract['trang_thai'] === 'hieu_luc') ? (float)$contract['don_gia_luot_nghe'] : 0.0;

// 1. Period KPI summary strictly within [startTs, endTs]
$periodKpiStmt = db()->prepare(
    "SELECT COUNT(*) AS luot_nghe,
            COUNT(DISTINCT lsn.ma_nguoi_dung) AS nguoi_nghe,
            COALESCE(SUM(lsn.thoi_gian_nghe_giay), 0) AS tong_giay
     FROM lich_su_nghe lsn
     JOIN bai_hat bh ON bh.ma_bai_hat = lsn.ma_bai_hat
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     WHERE ns.ma_nguoi_dung = ?
       AND lsn.thoi_gian_nghe BETWEEN ? AND ?"
);
$periodKpiStmt->execute([$providerId, $startTs, $endTs]);
$periodKpi = $periodKpiStmt->fetch() ?: ['luot_nghe' => 0, 'nguoi_nghe' => 0, 'tong_giay' => 0];
$periodListens = (int)$periodKpi['luot_nghe'];
$periodUniqueListeners = (int)$periodKpi['nguoi_nghe'];
$periodMinutes = (int)round(((int)$periodKpi['tong_giay']) / 60);
$periodEstimatedRoyalty = $periodListens * $unitPrice;

// 2. Per-song analytics filtered dynamically to selected date range (while keeping lifetime plays for reference)
$songStatsStmt = db()->prepare(
    "SELECT bh.ma_bai_hat, bh.ma_album, bh.ten_bai_hat, bh.luot_nghe, bh.trang_thai, ns.ten_nghe_si, al.ten_album,
            COUNT(lsn.ma_lich_su) AS luot_trong_ky,
            COUNT(DISTINCT lsn.ma_nguoi_dung) AS nguoi_nghe,
            COALESCE(SUM(lsn.thoi_gian_nghe_giay), 0) AS tong_giay
     FROM bai_hat bh
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     LEFT JOIN album al ON al.ma_album = bh.ma_album
     LEFT JOIN lich_su_nghe lsn
            ON lsn.ma_bai_hat = bh.ma_bai_hat
           AND lsn.thoi_gian_nghe BETWEEN ? AND ?
     WHERE ns.ma_nguoi_dung = ?
     GROUP BY bh.ma_bai_hat, bh.ma_album, bh.ten_bai_hat, bh.luot_nghe, bh.trang_thai, ns.ten_nghe_si, al.ten_album
     ORDER BY luot_trong_ky DESC, bh.luot_nghe DESC"
);
$songStatsStmt->execute([$startTs, $endTs, $providerId]);
$allSongStats = $songStatsStmt->fetchAll();

// 3. Provider album analytics table (period listens + total listens)
$albumStatsStmt = db()->prepare(
    "SELECT al.ma_album, al.ten_album, ns.ten_nghe_si,
            COUNT(DISTINCT bh.ma_bai_hat) AS so_bai,
            COALESCE(MAX(bh_tot.tong_all), 0) AS tong_nghe,
            COUNT(lsn.ma_lich_su) AS luot_trong_ky
     FROM album al
     JOIN nghe_si ns ON ns.ma_nghe_si = al.ma_nghe_si
     LEFT JOIN (
         SELECT ma_album, COALESCE(SUM(luot_nghe), 0) AS tong_all
         FROM bai_hat
         WHERE ma_album IS NOT NULL
         GROUP BY ma_album
     ) bh_tot ON bh_tot.ma_album = al.ma_album
     LEFT JOIN bai_hat bh ON bh.ma_album = al.ma_album
     LEFT JOIN lich_su_nghe lsn
            ON lsn.ma_bai_hat = bh.ma_bai_hat
           AND lsn.thoi_gian_nghe BETWEEN ? AND ?
     WHERE ns.ma_nguoi_dung = ?
     GROUP BY al.ma_album, al.ten_album, ns.ten_nghe_si
     ORDER BY luot_trong_ky DESC, tong_nghe DESC"
);
$albumStatsStmt->execute([$startTs, $endTs, $providerId]);
$allAlbumStats = $albumStatsStmt->fetchAll();

// Filter Song Stats table
$qLower = mb_strtolower($q, 'UTF-8');
$filteredSongStats = array_values(array_filter($allSongStats, static function (array $s) use ($qLower, $statusFilter): bool {
    if ($statusFilter === 'hidden_rejected') {
        if (!in_array($s['trang_thai'], ['an', 'tu_choi'], true)) {
            return false;
        }
    } elseif ($statusFilter !== '' && $s['trang_thai'] !== $statusFilter) {
        return false;
    }
    if ($qLower !== '') {
        $hay = mb_strtolower(
            ($s['ten_bai_hat'] ?? '') . ' ' . ($s['ten_nghe_si'] ?? '') . ' ' . ($s['ten_album'] ?? 'đĩa đơn'),
            'UTF-8'
        );
        if (!str_contains($hay, $qLower)) {
            return false;
        }
    }
    return true;
}));

$hasSongFilter = ($q !== '' || $statusFilter !== '');
$songStatsPage = paginate_slice($filteredSongStats, 15, 'page');
$songStatsPaged = $songStatsPage['items'];

$albumStatsPage = paginate_slice($allAlbumStats, 15, 'album_page');
$albumStatsPaged = $albumStatsPage['items'];

// 4. Dynamic trend series (daily if <= 45 days, monthly if > 45 days)
$trend = [];
if ($useMonthlyBuckets) {
    $cur = new DateTimeImmutable($startDt->format('Y-m-01'));
    $lastM = new DateTimeImmutable($endDt->format('Y-m-01'));
    while ($cur <= $lastM) {
        $k = $cur->format('Y-m');
        $trend[$k] = ['label' => $cur->format('m/Y'), 'cnt' => 0];
        $cur = $cur->modify('+1 month');
    }
    $tStmt = db()->prepare(
        "SELECT DATE_FORMAT(lsn.thoi_gian_nghe, '%Y-%m') AS k, COUNT(*) AS cnt
         FROM lich_su_nghe lsn
         JOIN bai_hat bh ON bh.ma_bai_hat = lsn.ma_bai_hat
         JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
         WHERE ns.ma_nguoi_dung = ? AND lsn.thoi_gian_nghe BETWEEN ? AND ?
         GROUP BY k"
    );
    $tStmt->execute([$providerId, $startTs, $endTs]);
    foreach ($tStmt->fetchAll() as $r) {
        if (isset($trend[$r['k']])) {
            $trend[$r['k']]['cnt'] = (int)$r['cnt'];
        }
    }
} else {
    $cur = $startDt;
    while ($cur <= $endDt) {
        $k = $cur->format('Y-m-d');
        $trend[$k] = ['label' => $cur->format('d/m'), 'cnt' => 0];
        $cur = $cur->modify('+1 day');
    }
    $tStmt = db()->prepare(
        "SELECT DATE(lsn.thoi_gian_nghe) AS k, COUNT(*) AS cnt
         FROM lich_su_nghe lsn
         JOIN bai_hat bh ON bh.ma_bai_hat = lsn.ma_bai_hat
         JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
         WHERE ns.ma_nguoi_dung = ? AND lsn.thoi_gian_nghe BETWEEN ? AND ?
         GROUP BY k"
    );
    $tStmt->execute([$providerId, $startTs, $endTs]);
    foreach ($tStmt->fetchAll() as $r) {
        if (isset($trend[$r['k']])) {
            $trend[$r['k']]['cnt'] = (int)$r['cnt'];
        }
    }
}

// 5. Top 8 songs in selected period for horizontal bar chart
$top8Songs = array_slice($allSongStats, 0, 8);
$top8FullTitles = array_map(static fn(array $s): string => (string)$s['ten_bai_hat'] . ' — ' . (string)$s['ten_nghe_si'], $top8Songs);
$top8ShortLabels = array_map(static function (array $s): string {
    $t = (string)$s['ten_bai_hat'];
    return mb_strlen($t, 'UTF-8') > 22 ? (mb_substr($t, 0, 21, 'UTF-8') . '…') : $t;
}, $top8Songs);
$top8Counts = array_map(static fn(array $s): int => (int)$s['luot_trong_ky'], $top8Songs);

$buildStatsUrl = static function (array $overrides = []) use ($activePreset, $startDate, $endDate, $q, $statusFilter): string {
    $base = [
        'q' => $q !== '' ? $q : null,
        'status' => $statusFilter !== '' ? $statusFilter : null,
    ];
    if ($activePreset === 'custom') {
        $base['from'] = $startDate;
        $base['to'] = $endDate;
    } else {
        $base['preset'] = $activePreset;
    }
    $merged = array_merge($base, $overrides);
    if (isset($overrides['preset'])) {
        unset($merged['from'], $merged['to']);
    }
    $clean = array_filter($merged, static fn($v): bool => $v !== null && $v !== '');
    return url('provider/stats.php' . (!empty($clean) ? '?' . http_build_query($clean) : ''));
};
?>

<!-- Date-Range Filter Bar (Quick Presets + Custom Range) -->
<section class="panel date-range-panel">
  <div class="date-range-bar">
    <div class="date-range-presets">
      <a class="btn btn-sm <?= $activePreset === '7d' ? 'btn-primary' : 'btn-outline' ?>" href="<?= e($buildStatsUrl(['preset' => '7d'])) ?>">7 ngày</a>
      <a class="btn btn-sm <?= $activePreset === '14d' ? 'btn-primary' : 'btn-outline' ?>" href="<?= e($buildStatsUrl(['preset' => '14d'])) ?>">14 ngày</a>
      <a class="btn btn-sm <?= $activePreset === '30d' ? 'btn-primary' : 'btn-outline' ?>" href="<?= e($buildStatsUrl(['preset' => '30d'])) ?>">30 ngày</a>
      <a class="btn btn-sm <?= $activePreset === 'month' ? 'btn-primary' : 'btn-outline' ?>" href="<?= e($buildStatsUrl(['preset' => 'month'])) ?>">Tháng này</a>
    </div>

    <form method="get" action="<?= e(url('provider/stats.php')) ?>" class="date-range-custom" id="prov-stats-range-form">
      <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?= e($q) ?>"><?php endif; ?>
      <?php if ($statusFilter !== ''): ?><input type="hidden" name="status" value="<?= e($statusFilter) ?>"><?php endif; ?>
      <label class="date-range-field">
        <span>Từ ngày</span>
        <input type="date" name="from" id="prov-date-from" class="form-control date-input-sm" value="<?= e($startDate) ?>" max="<?= e($todayStr) ?>" required>
      </label>
      <label class="date-range-field">
        <span>Đến ngày</span>
        <input type="date" name="to" id="prov-date-to" class="form-control date-input-sm" value="<?= e($endDate) ?>" max="<?= e($todayStr) ?>" required>
      </label>
      <button type="submit" class="btn btn-primary btn-sm">Lọc</button>
    </form>
  </div>
  <?php if ($dateError !== ''): ?>
    <div class="alert alert-error" style="margin:12px 0 0;"><?= e($dateError) ?></div>
  <?php endif; ?>
</section>

<!-- 4 Dynamic KPI Cards for Selected Range -->
<div class="kpi-grid">
  <div class="kpi-card">
    <div class="kpi-label">Lượt nghe trong kỳ</div>
    <div class="kpi-value"><?= number_format($periodListens, 0, ',', '.') ?></div>
    <div class="kpi-sub"><span class="mono-meta"><?= e($rangeLabel) ?></span> · <?= $daySpan ?> ngày</div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Người nghe duy nhất</div>
    <div class="kpi-value"><?= number_format($periodUniqueListeners, 0, ',', '.') ?></div>
    <div class="kpi-sub">Tài khoản đã nghe trong khoảng chọn</div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Tổng thời lượng nghe</div>
    <div class="kpi-value"><?= number_format($periodMinutes, 0, ',', '.') ?> <span style="font-size:15px;font-weight:500;color:var(--text-secondary);">phút</span></div>
    <div class="kpi-sub">Ghi nhận trực tiếp từ lịch sử phát nhạc</div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Phí bản quyền tạm tính</div>
    <div class="kpi-value" style="color:var(--accent-ink);"><?= format_vnd($periodEstimatedRoyalty) ?></div>
    <div class="kpi-sub">
      <?php if ($contract && $unitPrice > 0): ?>
        Đơn giá <span class="mono-num"><?= format_vnd($unitPrice) ?></span>/lượt · <span class="mono-meta"><?= e($contract['so_hop_dong']) ?></span>
      <?php else: ?>
        Chưa có hợp đồng hiệu lực
      <?php endif; ?>
    </div>
  </div>
</div>

<!-- 2-Column Charts -->
<div class="grid-2 grid-stretch" style="margin-bottom:24px;">
  <section class="panel" style="margin-bottom:0;height:100%;display:flex;flex-direction:column;">
    <div class="panel-header">
      <div>
        <h2 class="panel-title">Xu hướng lượt nghe <?= $useMonthlyBuckets ? 'theo tháng' : 'theo ngày' ?></h2>
        <div class="panel-sub">Khoảng thời gian: <strong class="mono-num"><?= e($rangeLabel) ?></strong> (<?= $daySpan ?> ngày)</div>
      </div>
    </div>
    <div style="flex:1;min-height:280px;position:relative;"><canvas id="provTrendChart"></canvas></div>
  </section>

  <section class="panel" style="margin-bottom:0;height:100%;display:flex;flex-direction:column;">
    <div class="panel-header">
      <div>
        <h2 class="panel-title">Top bài hát nổi bật trong kỳ</h2>
        <div class="panel-sub">Top <?= count($top8Songs) ?> bài hát theo lượt nghe từ <?= e($rangeLabel) ?></div>
      </div>
    </div>
    <div style="flex:1;min-height:280px;position:relative;"><canvas id="provSongBarChart"></canvas></div>
  </section>
</div>

<section id="song-stats" class="panel">
  <div class="panel-header" style="margin-bottom:14px;">
    <div>
      <h2 class="panel-title">Thống kê chi tiết theo Bài hát</h2>
      <div class="panel-sub">Hiển thị lượt nghe phát sinh trong kỳ <strong class="mono-num"><?= e($rangeLabel) ?></strong> kèm tổng tích lũy</div>
    </div>
  </div>

  <div class="filter-bar" style="margin-bottom:14px;">
    <a class="filter-pill <?= $statusFilter === '' ? 'active' : '' ?>" href="<?= e($buildStatsUrl(['status' => null])) ?>#song-stats">Tất cả</a>
    <a class="filter-pill <?= $statusFilter === 'da_duyet' ? 'active' : '' ?>" href="<?= e($buildStatsUrl(['status' => 'da_duyet'])) ?>#song-stats">Đã duyệt</a>
    <a class="filter-pill <?= $statusFilter === 'cho_duyet' ? 'active' : '' ?>" href="<?= e($buildStatsUrl(['status' => 'cho_duyet'])) ?>#song-stats">Chờ duyệt</a>
    <a class="filter-pill <?= $statusFilter === 'hidden_rejected' ? 'active' : '' ?>" href="<?= e($buildStatsUrl(['status' => 'hidden_rejected'])) ?>#song-stats">Đã ẩn / Từ chối</a>
  </div>

  <div class="table-toolbar">
    <form method="get" action="<?= e(url('provider/stats.php')) ?>#song-stats" class="toolbar-filters">
      <?php if ($activePreset === 'custom'): ?>
        <input type="hidden" name="from" value="<?= e($startDate) ?>">
        <input type="hidden" name="to" value="<?= e($endDate) ?>">
      <?php else: ?>
        <input type="hidden" name="preset" value="<?= e($activePreset) ?>">
      <?php endif; ?>
      <?php if ($statusFilter !== ''): ?><input type="hidden" name="status" value="<?= e($statusFilter) ?>"><?php endif; ?>
      <div class="search-box" style="max-width:440px;width:100%;">
        <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
        <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm bài hát, nghệ sĩ hoặc tên album...">
        <?php if ($q !== ''): ?>
          <a class="search-clear-btn" href="<?= e($buildStatsUrl(['q' => null])) ?>#song-stats" title="Xóa từ khóa">×</a>
        <?php endif; ?>
      </div>
    </form>
  </div>

  <?php if ($hasSongFilter): ?>
    <div class="filter-result-bar">
      <span>Đang hiển thị <strong><?= number_format($songStatsPage['meta']['total_rows'], 0, ',', '.') ?></strong> bài hát<?= $q !== '' ? ' cho "' . e($q) . '"' : ' theo bộ lọc đang chọn' ?></span>
      <a class="btn btn-secondary btn-sm" href="<?= e($buildStatsUrl(['q' => null, 'status' => null])) ?>#song-stats">Xóa bộ lọc</a>
    </div>
  <?php endif; ?>

  <div class="table-scroll">
    <?php if (empty($songStatsPaged)): ?>
      <?= render_empty_state(
          'Chưa có dữ liệu thống kê bài hát',
          $hasSongFilter ? 'Không có bài hát nào khớp bộ lọc hiện tại.' : 'Tải lên bài hát ở mục Quản lý tác phẩm để bắt đầu ghi nhận lượt nghe.'
      ) ?>
    <?php else: ?>
      <table class="light-table">
        <thead>
          <tr>
            <th>Bài hát</th>
            <th>Nghệ sĩ</th>
            <th>Album</th>
            <th>Trạng thái</th>
            <th style="text-align:right;">Lượt nghe trong kỳ</th>
            <th style="text-align:right;">Người nghe (kỳ)</th>
            <th style="text-align:right;">Thời lượng (phút)</th>
            <th style="text-align:right;">Tổng tích lũy</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($songStatsPaged as $s): ?>
            <tr>
              <td><strong><?= e($s['ten_bai_hat']) ?></strong></td>
              <td><?= e($s['ten_nghe_si']) ?></td>
              <td><?= e($s['ten_album'] ?: 'Đĩa đơn') ?></td>
              <td><?= render_status_badge($s['trang_thai']) ?></td>
              <td class="mono-num" style="text-align:right;font-weight:700;color:<?= (int)$s['luot_trong_ky'] > 0 ? 'var(--accent-ink)' : 'var(--text-muted)' ?>;"><?= number_format((int)$s['luot_trong_ky'], 0, ',', '.') ?></td>
              <td class="mono-num" style="text-align:right;"><?= number_format((int)$s['nguoi_nghe'], 0, ',', '.') ?></td>
              <td class="mono-num" style="text-align:right;"><?= number_format((int)round(((int)$s['tong_giay']) / 60), 0, ',', '.') ?></td>
              <td class="mono-num" style="text-align:right;color:var(--text-secondary);"><?= number_format((int)$s['luot_nghe'], 0, ',', '.') ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
  <?= render_pagination($songStatsPage['meta'], 'song-stats', 'bài hát') ?>
</section>

<section id="album-stats" class="panel">
  <div class="panel-header"><h2 class="panel-title">Thống kê theo Album</h2></div>
  <div class="table-scroll">
    <?php if (empty($albumStatsPaged)): ?>
      <?= render_empty_state('Chưa có album nào', 'Tạo album để xem thống kê tổng hợp theo từng đĩa nhạc.') ?>
    <?php else: ?>
      <table class="light-table">
        <thead>
          <tr>
            <th>Album</th>
            <th>Nghệ sĩ</th>
            <th style="text-align:right;">Số bài hát</th>
            <th style="text-align:right;">Lượt nghe trong kỳ</th>
            <th style="text-align:right;">Tổng tích lũy</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($albumStatsPaged as $a): ?>
            <tr>
              <td><strong><?= e($a['ten_album']) ?></strong></td>
              <td><?= e($a['ten_nghe_si']) ?></td>
              <td class="mono-num" style="text-align:right;"><?= number_format((int)$a['so_bai'], 0, ',', '.') ?></td>
              <td class="mono-num" style="text-align:right;font-weight:700;color:<?= (int)$a['luot_trong_ky'] > 0 ? 'var(--accent-ink)' : 'var(--text-muted)' ?>;"><?= number_format((int)$a['luot_trong_ky'], 0, ',', '.') ?></td>
              <td class="mono-num" style="text-align:right;color:var(--text-secondary);"><?= number_format((int)$a['tong_nghe'], 0, ',', '.') ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
  <?= render_pagination($albumStatsPage['meta'], 'album-stats', 'album') ?>
</section>

<script data-pjax-run>
(function () {
  const rangeForm = document.getElementById('prov-stats-range-form');
  if (rangeForm && rangeForm.dataset.prismBound !== '1') {
    rangeForm.dataset.prismBound = '1';
    rangeForm.addEventListener('submit', (e) => {
      const f = document.getElementById('prov-date-from')?.value || '';
      const t = document.getElementById('prov-date-to')?.value || '';
      if (f && t && f > t) {
        e.preventDefault();
        e.stopImmediatePropagation();
        if (window.PRISMApp) PRISMApp.toast('error', 'Ngày bắt đầu phải nhỏ hơn hoặc bằng ngày kết thúc.');
      }
    });
  }

  const trendCanvas = document.getElementById('provTrendChart');
  const songCanvas = document.getElementById('provSongBarChart');
  if (!trendCanvas || !songCanvas || typeof Chart === 'undefined') return;

  const initCharts = () => {
    if (!trendCanvas.isConnected || !songCanvas.isConnected) return;
    const trendCtx = trendCanvas.getContext('2d');
    const trendGrad = trendCtx.createLinearGradient(0, 0, 0, 260);
    trendGrad.addColorStop(0, 'rgba(132, 204, 22, 0.28)');
    trendGrad.addColorStop(1, 'rgba(132, 204, 22, 0.00)');
    const ptCount = <?= count($trend) ?>;

    PRISMApp.registerChart(new Chart(trendCanvas, {
      type: 'line',
      data: {
        labels: <?= json_encode(array_values(array_column($trend, 'label')), JSON_UNESCAPED_UNICODE) ?>,
        datasets: [{
          label: 'Lượt nghe',
          data: <?= json_encode(array_values(array_column($trend, 'cnt'))) ?>,
          borderColor: '#84CC16',
          backgroundColor: trendGrad,
          borderWidth: 2.5,
          fill: true,
          cubicInterpolationMode: 'monotone',
          tension: 0.35,
          pointRadius: ptCount === 1 ? 6 : (ptCount >= 25 ? 2 : 3.5),
          pointHoverRadius: 6,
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
          x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 12 } }
        }
      }
    }));

    const top8FullTitles = <?= json_encode($top8FullTitles, JSON_UNESCAPED_UNICODE) ?>;
    PRISMApp.registerChart(new Chart(songCanvas, {
      type: 'bar',
      data: {
        labels: <?= json_encode($top8ShortLabels, JSON_UNESCAPED_UNICODE) ?>,
        datasets: [{
          label: 'Lượt nghe trong kỳ',
          data: <?= json_encode($top8Counts) ?>,
          backgroundColor: '#84CC16',
          hoverBackgroundColor: '#B8FF00',
          borderRadius: 6,
          borderSkipped: false,
          maxBarThickness: 22
        }]
      },
      options: {
        indexAxis: 'y',
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
          legend: { display: false },
          tooltip: {
            callbacks: {
              title: (items) => {
                const idx = items && items[0] ? items[0].dataIndex : 0;
                return top8FullTitles[idx] || '';
              },
              label: (ctx) => ' ' + Number(ctx.parsed.x || 0).toLocaleString('vi-VN') + ' lượt nghe trong kỳ'
            }
          }
        },
        scales: {
          x: { beginAtZero: true, min: 0, grace: '12%', ticks: { precision: 0 } },
          y: {
            grid: { display: false },
            ticks: { autoSkip: false, font: { size: 11.5 } }
          }
        }
      }
    }));
  };

  if (window.PRISMApp) initCharts();
  else document.addEventListener('DOMContentLoaded', initCharts, { once: true });
})();
</script>

<?php render_provider_footer(); ?>
