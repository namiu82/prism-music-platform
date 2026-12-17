<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_admin.php';

$admin = require_role('quan_tri_vien');
ensureDailyBackup(db());
$cronResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'run_cron') {
    $cronResult = run_subscription_cron(false);
}

render_admin_header('Tổng quan', 'dashboard', 'Tổng quan', 'Điều hành hệ thống');

$remindDays = max(1, (int)get_config('so_ngay_nhac_han', '3'));

// 4 Real KPIs
$totalUsers = (int)db()->query('SELECT COUNT(*) FROM nguoi_dung')->fetchColumn();
$newUsersMonth = (int)db()->query("SELECT COUNT(*) FROM nguoi_dung WHERE ngay_tao >= DATE_SUB(NOW(), INTERVAL 30 DAY)")->fetchColumn();

$activePaidSubs = (int)db()->query(
    "SELECT COUNT(*)
     FROM dang_ky dk
     JOIN goi_dich_vu gd ON gd.ma_goi = dk.ma_goi
     WHERE gd.loai_goi <> 'mien_phi' AND dk.trang_thai IN ('dang_hoat_dong', 'sap_het_han')"
)->fetchColumn();

$expiringSoonCount = (int)db()->query(
    "SELECT COUNT(*)
     FROM dang_ky dk
     JOIN goi_dich_vu gd ON gd.ma_goi = dk.ma_goi
     WHERE gd.loai_goi <> 'mien_phi'
       AND dk.trang_thai IN ('dang_hoat_dong', 'sap_het_han')
       AND dk.ngay_ket_thuc IS NOT NULL
       AND dk.ngay_ket_thuc <= DATE_ADD(CURDATE(), INTERVAL {$remindDays} DAY)"
)->fetchColumn();

$monthlyGross = (float)db()->query(
    "SELECT COALESCE(SUM(so_tien), 0)
     FROM giao_dich
     WHERE trang_thai = 'thanh_cong' AND loai_giao_dich <> 'hoan_tien'
       AND thoi_gian >= DATE_SUB(NOW(), INTERVAL 30 DAY)"
)->fetchColumn();
$monthlyRefunds = (float)db()->query(
    "SELECT COALESCE(SUM(so_tien), 0)
     FROM giao_dich
     WHERE trang_thai = 'thanh_cong' AND loai_giao_dich = 'hoan_tien'
       AND thoi_gian >= DATE_SUB(NOW(), INTERVAL 30 DAY)"
)->fetchColumn();
$monthlyNetRevenue = max(0.0, $monthlyGross - $monthlyRefunds);

$totalPlays = (int)db()->query('SELECT COALESCE(SUM(luot_nghe), 0) FROM bai_hat')->fetchColumn();
$plays7d = (int)db()->query('SELECT COUNT(*) FROM lich_su_nghe WHERE thoi_gian_nghe >= DATE_SUB(NOW(), INTERVAL 7 DAY)')->fetchColumn();

// Financial reconciliation: Net subscription revenue vs Royalty cost = Net profit
$allGrossRev = (float)db()->query("SELECT COALESCE(SUM(so_tien), 0) FROM giao_dich WHERE trang_thai = 'thanh_cong' AND loai_giao_dich <> 'hoan_tien'")->fetchColumn();
$allRefunds = (float)db()->query("SELECT COALESCE(SUM(so_tien), 0) FROM giao_dich WHERE trang_thai = 'thanh_cong' AND loai_giao_dich = 'hoan_tien'")->fetchColumn();
$allNetSubRev = max(0.0, $allGrossRev - $allRefunds);
$allRoyaltyCost = (float)db()->query("SELECT COALESCE(SUM(so_tien_tra), 0) FROM chi_phi_ban_quyen WHERE trang_thai <> 'da_huy'")->fetchColumn();
$allNetProfit = $allNetSubRev - $allRoyaltyCost;

// Real-time Today financial summary (exact same formula as admin/reports.php?preset=today)
$todayFin = prism_calc_financial_window(date('Y-m-d'), date('Y-m-d'));

// Monthly revenue & royalty costs over last 6 months
$months = [];
for ($i = 5; $i >= 0; $i--) {
    $ym = date('Y-m', strtotime("-{$i} months"));
    $months[$ym] = ['label' => date('m/Y', strtotime("-{$i} months")), 'revenue' => 0.0, 'royalty' => 0.0];
}
foreach (db()->query(
    "SELECT DATE_FORMAT(thoi_gian, '%Y-%m') AS ym,
            SUM(CASE WHEN loai_giao_dich = 'hoan_tien' THEN -so_tien ELSE so_tien END) AS net_rev
     FROM giao_dich
     WHERE trang_thai = 'thanh_cong' AND thoi_gian >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
     GROUP BY ym"
)->fetchAll() as $r) {
    if (isset($months[$r['ym']])) {
        $months[$r['ym']]['revenue'] = max(0.0, (float)$r['net_rev']);
    }
}
foreach (db()->query(
    "SELECT ky_doi_soat AS ym, SUM(so_tien_tra) AS total_roy
     FROM chi_phi_ban_quyen
     WHERE trang_thai <> 'da_huy'
     GROUP BY ky_doi_soat"
)->fetchAll() as $r) {
    if (isset($months[$r['ym']])) {
        $months[$r['ym']]['royalty'] = (float)$r['total_roy'];
    }
}

// Recent real activities — 100% localized Vietnamese labels, clickable to target management screen
$activities = db()->query(
    "(SELECT 'user' AS kind, ho_ten AS label, email AS meta, trang_thai AS status_code, ngay_tao AS ts, 0 AS amount
      FROM nguoi_dung ORDER BY ngay_tao DESC LIMIT 3)
     UNION ALL
     (SELECT loai_giao_dich AS kind, COALESCE(ma_giao_dich_ngoai, CONCAT('#', ma_giao_dich)) AS label, '' AS meta, trang_thai AS status_code, thoi_gian AS ts, so_tien AS amount
      FROM giao_dich ORDER BY thoi_gian DESC LIMIT 4)
     UNION ALL
     (SELECT 'song' AS kind, ten_bai_hat AS label, '' AS meta, trang_thai AS status_code, ngay_tao AS ts, 0 AS amount
      FROM bai_hat ORDER BY ngay_tao DESC LIMIT 3)
     UNION ALL
     (SELECT 'student' AS kind, CONCAT(nd.ho_ten, ' (', x.ma_so_sv, ')') AS label, x.truong_hoc AS meta, x.trang_thai AS status_code, x.ngay_nop AS ts, 0 AS amount
      FROM xac_minh_sv x
      JOIN nguoi_dung nd ON nd.ma_nguoi_dung = x.ma_nguoi_dung
      ORDER BY x.ngay_nop DESC LIMIT 3)
     UNION ALL
     (SELECT 'royalty' AS kind, CONCAT('Phiếu bản quyền kỳ ', cp.ky_doi_soat, ' — ', nd.ho_ten) AS label, hd.so_hop_dong AS meta, cp.trang_thai AS status_code, cp.ngay_tao AS ts, cp.so_tien_tra AS amount
      FROM chi_phi_ban_quyen cp
      JOIN hop_dong_ban_quyen hd ON hd.ma_hop_dong = cp.ma_hop_dong
      JOIN nguoi_dung nd ON nd.ma_nguoi_dung = hd.ma_nha_cung_cap
      ORDER BY cp.ngay_tao DESC LIMIT 2)
     ORDER BY ts DESC
     LIMIT 10"
)->fetchAll();
?>

<!-- Ember Two-Tone Period Title -->
<div class="ember-period-row">
  <h2 class="ember-period-title">Tháng <?= (int)date('n') ?><span><?= date('Y') ?></span></h2>
  <span class="mono-meta">Cập nhật lúc <?= date('H:i') ?></span>
</div>

<!-- 4 Real KPI Cards -->
<div class="kpi-grid">
  <div class="kpi-card">
    <div class="kpi-label">Tổng người dùng</div>
    <div class="kpi-value"><?= number_format($totalUsers, 0, ',', '.') ?></div>
    <div class="kpi-sub"><span class="kpi-delta-up">+<?= $newUsersMonth ?> ↑</span> tài khoản trong 30 ngày</div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Thuê bao trả phí</div>
    <div class="kpi-value"><?= number_format($activePaidSubs, 0, ',', '.') ?></div>
    <div class="kpi-sub">
      <span class="<?= $expiringSoonCount > 0 ? 'kpi-delta-warn' : 'kpi-delta-up' ?>"><?= $expiringSoonCount ?></span>
      gói sắp hết hạn trong <?= $remindDays ?> ngày
    </div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Doanh thu 30 ngày</div>
    <div class="kpi-value"><?= format_vnd($monthlyNetRevenue) ?></div>
    <div class="kpi-sub"><span class="kpi-delta-down">− <?= format_vnd($monthlyRefunds) ?></span> hoàn tiền</div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Tổng lượt nghe</div>
    <div class="kpi-value"><?= format_short_number($totalPlays) ?></div>
    <div class="kpi-sub"><span class="kpi-delta-up">+<?= number_format($plays7d, 0, ',', '.') ?> ↑</span> trong 7 ngày qua</div>
  </div>
</div>

<!-- Financial Strip + Compact Automation Bar (Equal Stretched Heights) -->
<div class="grid-2 grid-stretch" style="margin-bottom:20px;">
  <section class="panel" style="margin-bottom:0;justify-content:space-between;gap:16px;">
    <div style="display:grid;grid-template-columns:repeat(3, minmax(0, 1fr));gap:12px;">
      <div>
        <div style="font-size:12.5px;color:var(--text-secondary);font-weight:500;">Doanh thu thuê bao</div>
        <div class="mono-num" style="font-size:20px;font-weight:500;margin-top:4px;"><?= format_vnd($allNetSubRev) ?></div>
      </div>
      <div>
        <div style="font-size:12.5px;color:var(--text-secondary);font-weight:500;">Chi phí bản quyền</div>
        <div class="mono-num" style="font-size:20px;font-weight:500;color:var(--danger-text);margin-top:4px;">− <?= format_vnd($allRoyaltyCost) ?></div>
      </div>
      <div>
        <div style="font-size:12.5px;color:var(--text-secondary);font-weight:500;">Lợi nhuận ròng</div>
        <div class="mono-num" style="font-size:20px;font-weight:500;color:<?= $allNetProfit >= 0 ? 'var(--success-text)' : 'var(--danger-text)' ?>;margin-top:4px;">= <?= format_vnd($allNetProfit) ?></div>
      </div>
    </div>
    <div class="admin-today-strip">
      <div class="admin-today-metrics">
        <span class="admin-today-dot" aria-hidden="true"></span>
        <span>
          <strong>Hôm nay:</strong>
          Thu <strong class="mono-num" style="color:var(--accent-ink);"><?= format_vnd($todayFin['net_rev']) ?></strong>
          · Bản quyền <strong class="mono-num" style="color:#F97316;"><?= format_vnd($todayFin['royalty_cost']) ?></strong>
          · Lợi nhuận <strong class="mono-num" style="color:<?= $todayFin['net_profit'] >= 0 ? 'var(--success-text)' : 'var(--danger-text)' ?>;"><?= $todayFin['net_profit'] < 0 ? ('−' . format_vnd(abs($todayFin['net_profit']))) : format_vnd($todayFin['net_profit']) ?></strong>
        </span>
      </div>
      <a class="admin-today-link" href="<?= e(url('admin/reports.php?preset=today')) ?>">Xem báo cáo hôm nay →</a>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:auto;">
      <a class="btn btn-outline btn-sm" href="<?= e(url('admin/contracts.php')) ?>">Hợp đồng bản quyền</a>
      <a class="btn btn-primary btn-sm" href="<?= e(url('admin/royalties.php')) ?>">Đối soát bản quyền →</a>
    </div>
  </section>

  <section class="panel" style="margin-bottom:0;justify-content:space-between;gap:16px;">
    <div>
      <div style="font-weight:600;font-size:15px;color:var(--text-primary);">Tác vụ định kỳ: Nhắc hạn và gia hạn</div>
      <div style="font-size:13px;color:var(--text-secondary);margin-top:4px;">
        Tự động nhắc trước <strong class="mono-num"><?= $remindDays ?> ngày</strong> hết hạn, gia hạn định kỳ kèm xuất hóa đơn, hạ gói quá hạn về Miễn phí, chuyển trạng thái hợp đồng bản quyền quá hạn và tự động xóa ảnh thẻ SV quá hạn bảo mật.
      </div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:auto;">
      <form method="post">
        <input type="hidden" name="action" value="run_cron">
        <button type="submit" class="btn btn-primary btn-sm"><?= prism_icon('play', 14) ?> Quét nhắc hạn và gia hạn</button>
      </form>
    </div>
  </section>
</div>

<?php if ($cronResult !== null): ?>
  <?php
    $cronSummary = sprintf(
        'Nhắc hạn: %d · Gia hạn: %d · Hạ gói: %d · Hết hạn SV: %d · HĐ bản quyền hết hạn: %d · Ảnh thẻ SV đã dọn: %d',
        (int)$cronResult['reminded'],
        (int)$cronResult['auto_renewed'],
        (int)$cronResult['expired_to_free'],
        (int)$cronResult['expired_students'],
        (int)($cronResult['expired_contracts'] ?? 0),
        (int)($cronResult['cleaned_sv_images'] ?? 0)
    );
    $cronDetail = !empty($cronResult['logs'])
        ? implode(' | ', array_slice($cronResult['logs'], 0, 2))
        : 'Không có thuê bao hoặc hợp đồng mới nào cần xử lý thêm ở thời điểm hiện tại.';
  ?>
  <div hidden
       data-prism-rich-toast="success"
       data-toast-title="Kết quả tác vụ tự động"
       data-toast-summary="<?= e($cronSummary) ?>"
       data-toast-detail="<?= e($cronDetail) ?>"
       data-toast-duration="6000"></div>
<?php endif; ?>

<!-- Main Lower Area: Chart + Clickable Recent Activity (Equal Stretched Heights) -->
<div class="grid-2-1 grid-stretch">
  <section class="panel" style="margin-bottom:0;">
    <div class="panel-header">
      <div>
        <h2 class="panel-title">Đối chiếu Doanh thu thuê bao &amp; Chi phí bản quyền</h2>
        <div class="panel-sub">Thống kê 6 tháng gần nhất (VND)</div>
      </div>
      <a class="btn btn-outline btn-sm" href="<?= e(url('admin/reports.php')) ?>">Báo cáo chi tiết →</a>
    </div>
    <div style="height:310px;flex:1;min-height:280px;">
      <canvas id="adminOverviewChart"></canvas>
    </div>
  </section>

  <section class="panel" style="margin-bottom:0;">
    <div class="panel-header">
      <div>
        <h2 class="panel-title">Hoạt động gần đây</h2>
        <div class="panel-sub">Bấm vào từng mục để mở thẳng trang xử lý</div>
      </div>
    </div>
    <div class="activity-list activity-list-scroll">
      <?php foreach ($activities as $act):
          if ($act['kind'] === 'user') {
              $desc = ($act['status_code'] === 'bi_khoa' ? 'Tài khoản bị khóa: ' : 'Tài khoản mới: ') . $act['label'];
              $href = url('admin/users.php?q=' . urlencode((string)($act['meta'] ?: $act['label'])));
          } elseif ($act['kind'] === 'song') {
              $desc = 'Bài hát "' . $act['label'] . '"';
              $href = url('admin/content.php?tab=moderation');
          } elseif ($act['kind'] === 'student') {
              $desc = 'Hồ sơ SV: ' . $act['label'];
              $href = url('admin/students.php?status=cho_duyet');
          } elseif ($act['kind'] === 'royalty') {
              $desc = $act['label'] . ' (' . format_vnd($act['amount']) . ')';
              $href = url('admin/royalties.php');
          } else {
              $desc = tx_type_label($act['kind']) . ' — ' . format_vnd($act['amount']);
              $href = url('admin/transactions.php?tab=transactions');
          }
      ?>
        <a class="activity-item activity-link" href="<?= e($href) ?>">
          <div style="min-width:0;flex:1;">
            <div class="activity-title"><?= e($desc) ?></div>
            <div class="activity-time"><?= format_datetime($act['ts']) ?></div>
          </div>
          <div class="activity-right">
            <?= render_status_badge($act['status_code']) ?>
            <span class="activity-arrow" aria-hidden="true">→</span>
          </div>
        </a>
      <?php endforeach; ?>
    </div>
  </section>
</div>

<script data-pjax-run>
(function () {
  function initAdminOverviewChart() {
    const canvas = document.getElementById('adminOverviewChart');
    if (!canvas || typeof Chart === 'undefined' || !window.PRISMApp) return;
    const c = new Chart(canvas, {
      type: 'bar',
      data: {
        labels: <?= json_encode(array_values(array_column($months, 'label')), JSON_UNESCAPED_UNICODE) ?>,
        datasets: [
          {
            label: 'Doanh thu thuê bao ròng (VND)',
            data: <?= json_encode(array_values(array_column($months, 'revenue'))) ?>,
            backgroundColor: '#84CC16',
            hoverBackgroundColor: '#B8FF00',
            borderRadius: 6,
            borderSkipped: false,
            maxBarThickness: 28
          },
          {
            label: 'Chi phí bản quyền (VND)',
            data: <?= json_encode(array_values(array_column($months, 'royalty'))) ?>,
            backgroundColor: '#64748B',
            hoverBackgroundColor: '#94A3B8',
            borderRadius: 6,
            borderSkipped: false,
            maxBarThickness: 28
          }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { position: 'top', align: 'end' } },
        scales: {
          y: { beginAtZero: true },
          x: { grid: { display: false } }
        }
      }
    });
    PRISMApp.registerChart(c);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initAdminOverviewChart, { once: true });
  else initAdminOverviewChart();
})();
</script>

<?php render_admin_footer(); ?>
