<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_provider.php';

$provider = require_role('nha_cung_cap');
$providerId = (int)$provider['ma_nguoi_dung'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'request_contract_renewal') {
        if (!prism_verify_csrf($_POST['csrf_token'] ?? null)) {
            flash_set('error', 'Phiên làm việc không hợp lệ. Vui lòng thử lại.');
            redirect('provider/royalties.php');
        }

        $contractId = (int)($_POST['ma_hop_dong'] ?? 0);
        $months = (int)($_POST['proposed_months'] ?? 12);
        if (!in_array($months, [6, 12, 24], true)) {
            $months = 12;
        }
        $note = trim((string)($_POST['renewal_note'] ?? ''));
        if (mb_strlen($note, 'UTF-8') > 400) {
            $note = mb_substr($note, 0, 400, 'UTF-8');
        }
        $noteText = $note !== '' ? $note : 'Giữ nguyên điều khoản hiện tại';

        $chkStmt = db()->prepare(
            'SELECT * FROM hop_dong_ban_quyen WHERE ma_hop_dong = ? AND ma_nha_cung_cap = ? LIMIT 1'
        );
        $chkStmt->execute([$contractId, $providerId]);
        $targetContract = $chkStmt->fetch() ?: null;

        if (!$targetContract) {
            flash_set('error', 'Không tìm thấy hợp đồng bản quyền thuộc tài khoản của bạn.');
        } elseif ($targetContract['trang_thai'] === 'cham_dut') {
            flash_set('error', 'Hợp đồng đã chấm dứt không thể gửi yêu cầu gia hạn.');
        } else {
            $todayDt = new DateTimeImmutable(date('Y-m-d'));
            $endDt = new DateTimeImmutable((string)$targetContract['ngay_ket_thuc']);
            $daysLeft = (int)$todayDt->diff($endDt)->format('%r%a');

            if ($daysLeft > 30) {
                flash_set('error', 'Hợp đồng vẫn còn hiệu lực trên 30 ngày, chưa đến kỳ gửi yêu cầu gia hạn.');
            } elseif (prism_get_pending_contract_renewal($targetContract) !== null) {
                flash_set('info', 'Yêu cầu gia hạn cho hợp đồng ' . $targetContract['so_hop_dong'] . ' đã được gửi và đang chờ Quản trị viên xử lý.');
            } else {
                $soHd = (string)$targetContract['so_hop_dong'];
                $expFmt = format_date($targetContract['ngay_ket_thuc']);

                notify_all_admins(
                    'Yêu cầu gia hạn hợp đồng ' . $soHd,
                    $provider['ho_ten'] . ' đề xuất gia hạn hợp đồng ' . $soHd . ' thêm ' . $months . ' tháng (hạn hiện tại: ' . $expFmt . '). Ghi chú: ' . $noteText . '.',
                    'nhac_han'
                );

                create_notification(
                    $providerId,
                    'Đã gửi yêu cầu gia hạn hợp đồng ' . $soHd,
                    'Bạn đã gửi yêu cầu gia hạn hợp đồng ' . $soHd . ' thêm ' . $months . ' tháng (hạn hiện tại: ' . $expFmt . '). Quản trị viên sẽ xem xét và phản hồi sớm.',
                    'nhac_han'
                );

                flash_set('success', 'Đã gửi yêu cầu gia hạn hợp đồng ' . $soHd . ' thành công.');
            }
        }
        redirect('provider/royalties.php');
    }
}

$provider = render_provider_header('Phí Bản Quyền', 'royalties', 'Hợp đồng & Chi trả Phí Bản Quyền');
$providerId = (int)$provider['ma_nguoi_dung'];

// Fetch active (or latest) copyright contract of this provider
$cStmt = db()->prepare(
    "SELECT * FROM hop_dong_ban_quyen
     WHERE ma_nha_cung_cap = ?
     ORDER BY FIELD(trang_thai, 'hieu_luc', 'het_han', 'cham_dut'), ma_hop_dong DESC
     LIMIT 1"
);
$cStmt->execute([$providerId]);
$contract = $cStmt->fetch() ?: null;

// Realtime listens in current month for this provider
$firstDay = date('Y-m-01');
$lastDay = date('Y-m-t');
$curMonthListensStmt = db()->prepare(
    "SELECT COUNT(*)
     FROM lich_su_nghe lsn
     JOIN bai_hat bh ON bh.ma_bai_hat = lsn.ma_bai_hat
     JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
     WHERE ns.ma_nguoi_dung = ?
       AND DATE(lsn.thoi_gian_nghe) BETWEEN ? AND ?"
);
$curMonthListensStmt->execute([$providerId, $firstDay, $lastDay]);
$curMonthListens = (int)$curMonthListensStmt->fetchColumn();

$unitPrice = ($contract && $contract['trang_thai'] === 'hieu_luc') ? (float)$contract['don_gia_luot_nghe'] : 0.0;
$estimatedThisMonth = $curMonthListens * $unitPrice;

// Historical paid & pending totals
$sumStmt = db()->prepare(
    "SELECT
        COALESCE(SUM(CASE WHEN cp.trang_thai = 'da_thanh_toan' THEN cp.so_tien_tra ELSE 0 END), 0) AS da_tra,
        COALESCE(SUM(CASE WHEN cp.trang_thai = 'cho_thanh_toan' THEN cp.so_tien_tra ELSE 0 END), 0) AS cho_tra
     FROM chi_phi_ban_quyen cp
     JOIN hop_dong_ban_quyen hd ON hd.ma_hop_dong = cp.ma_hop_dong
     WHERE hd.ma_nha_cung_cap = ?"
);
$sumStmt->execute([$providerId]);
$sums = $sumStmt->fetch() ?: ['da_tra' => 0, 'cho_tra' => 0];

// Filter params for statement history
$q = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
if (!in_array($statusFilter, ['', 'cho_thanh_toan', 'da_thanh_toan', 'da_huy'], true)) {
    $statusFilter = '';
}
$where = ['hd.ma_nha_cung_cap = ?'];
$params = [$providerId];
if ($q !== '') {
    $where[] = '(cp.ky_doi_soat LIKE ? OR COALESCE(cp.ma_giao_dich_chi, "") LIKE ? OR hd.so_hop_dong LIKE ? OR CAST(cp.ma_chi_phi AS CHAR) LIKE ?)';
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like);
}
if ($statusFilter !== '') {
    $where[] = 'cp.trang_thai = ?';
    $params[] = $statusFilter;
}
$whereSql = implode(' AND ', $where);
$hasFilter = ($q !== '' || $statusFilter !== '');

// Statement history (filtered + paginated 15/page)
$cntStmt = db()->prepare(
    "SELECT COUNT(*)
     FROM chi_phi_ban_quyen cp
     JOIN hop_dong_ban_quyen hd ON hd.ma_hop_dong = cp.ma_hop_dong
     WHERE {$whereSql}"
);
$cntStmt->execute($params);
$totalStatementsFiltered = (int)$cntStmt->fetchColumn();
$pag = paginate_params($totalStatementsFiltered, 15);

$histStmt = db()->prepare(
    "SELECT cp.*, hd.so_hop_dong
     FROM chi_phi_ban_quyen cp
     JOIN hop_dong_ban_quyen hd ON hd.ma_hop_dong = cp.ma_hop_dong
     WHERE {$whereSql}
     ORDER BY cp.ky_doi_soat DESC, cp.ma_chi_phi DESC
     LIMIT {$pag['limit']} OFFSET {$pag['offset']}"
);
$histStmt->execute($params);
$statements = $histStmt->fetchAll();
?>

<!-- Hợp đồng bản quyền hiện tại -->
<section class="panel" style="margin-bottom:20px;">
  <div class="panel-header" style="margin-bottom:12px;">
    <div>
      <h2 class="panel-title">Hợp đồng bản quyền hiện tại</h2>
      <div class="panel-sub">Thông tin điều khoản đơn giá lượt nghe và thời hạn hiệu lực với PRISM Music</div>
    </div>
    <?php if ($contract): ?>
      <?= render_status_badge($contract['trang_thai']) ?>
    <?php endif; ?>
  </div>

  <?php if (!$contract): ?>
    <div class="alert alert-warning" style="margin-bottom:0;">Tài khoản của bạn chưa có hợp đồng bản quyền nào được thiết lập. Vui lòng liên hệ Quản trị viên PRISM.</div>
  <?php else:
      $contractDaysLeft = null;
      if ($contract['trang_thai'] !== 'cham_dut' && !empty($contract['ngay_ket_thuc'])) {
          $todayDt = new DateTimeImmutable(date('Y-m-d'));
          $endDt = new DateTimeImmutable((string)$contract['ngay_ket_thuc']);
          $contractDaysLeft = (int)$todayDt->diff($endDt)->format('%r%a');
      }
      $showRenewalBanner = ($contractDaysLeft !== null && $contractDaysLeft <= 30);
      $isExpiredContract = ($contractDaysLeft !== null && $contractDaysLeft < 0) || $contract['trang_thai'] === 'het_han';
      $pendingRenewal = $showRenewalBanner ? prism_get_pending_contract_renewal($contract) : null;
      $canRequestRenewal = ($showRenewalBanner && $pendingRenewal === null);
  ?>
    <?php if ($showRenewalBanner): ?>
      <div class="contract-expiry-banner<?= $isExpiredContract ? ' is-expired' : '' ?>">
        <div class="contract-expiry-left">
          <span>
            <?php if ($contractDaysLeft < 0): ?>
              Hợp đồng đã hết hạn vào <strong class="mono-num"><?= format_date($contract['ngay_ket_thuc']) ?></strong> (quá hạn <strong class="mono-num"><?= abs($contractDaysLeft) ?></strong> ngày).
            <?php elseif ($contractDaysLeft === 0): ?>
              Hợp đồng sẽ hết hạn trong <strong class="mono-num">hôm nay (<?= format_date($contract['ngay_ket_thuc']) ?>)</strong>.
            <?php else: ?>
              Hợp đồng sắp hết hạn vào <strong class="mono-num"><?= format_date($contract['ngay_ket_thuc']) ?></strong> (còn <strong class="mono-num"><?= $contractDaysLeft ?></strong> ngày).
            <?php endif; ?>
          </span>
        </div>
        <div class="contract-expiry-right">
          <?php if ($pendingRenewal !== null): ?>
            <span class="renewal-sent-badge">✓ Đã gửi yêu cầu gia hạn · Đang chờ Quản trị viên xử lý</span>
          <?php else: ?>
            <button type="button" class="btn-renewal-cta" onclick="PRISMApp.openModal('renewal-request-modal')">Gửi yêu cầu gia hạn</button>
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>
    <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(200px, 1fr));gap:16px;padding:16px;background:var(--bg-elevated);border:1px solid var(--border);border-radius:var(--radius-md);">
      <div>
        <div style="font-size:12px;color:var(--text-secondary);">Số hợp đồng</div>
        <div class="mono-num" style="font-size:16px;font-weight:600;margin-top:4px;color:var(--text-primary);"><?= e($contract['so_hop_dong']) ?></div>
      </div>
      <div>
        <div style="font-size:12px;color:var(--text-secondary);">Đơn giá bản quyền</div>
        <div class="mono-num" style="font-size:16px;font-weight:600;color:var(--accent-ink);margin-top:4px;"><?= format_vnd($contract['don_gia_luot_nghe']) ?> / lượt nghe</div>
      </div>
      <div>
        <div style="font-size:12px;color:var(--text-secondary);">Ngày bắt đầu</div>
        <div class="mono-num" style="font-size:15px;font-weight:500;margin-top:4px;color:var(--text-primary);"><?= format_date($contract['ngay_bat_dau']) ?></div>
      </div>
      <div>
        <div style="font-size:12px;color:var(--text-secondary);">Ngày kết thúc</div>
        <div class="mono-num" style="font-size:15px;font-weight:500;margin-top:4px;color:var(--text-primary);"><?= format_date($contract['ngay_ket_thuc']) ?></div>
      </div>
    </div>
    <?php if (!empty($contract['ghi_chu'])): ?>
      <div style="margin-top:12px;font-size:13px;color:var(--text-secondary);"><strong>Ghi chú:</strong> <?= e($contract['ghi_chu']) ?></div>
    <?php endif; ?>
  <?php endif; ?>
</section>

<!-- 3 thẻ KPI tài chính riêng của Nhà cung cấp -->
<div class="kpi-grid" style="grid-template-columns:repeat(auto-fit, minmax(240px, 1fr));">
  <div class="kpi-card">
    <div class="kpi-label">Phí bản quyền tạm tính tháng <?= date('m/Y') ?></div>
    <div class="kpi-value" style="color:var(--accent-ink);"><?= format_vnd($estimatedThisMonth) ?></div>
    <div class="kpi-sub"><span class="kpi-delta-up"><?= number_format($curMonthListens, 0, ',', '.') ?></span> lượt nghe tháng này × <span class="mono-meta"><?= format_vnd($unitPrice) ?></span></div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Đã thanh toán</div>
    <div class="kpi-value"><?= format_vnd((float)$sums['da_tra']) ?></div>
    <div class="kpi-sub"><span class="kpi-delta-up">Đã giải ngân</span> từ các kỳ đối soát hoàn tất</div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Đang chờ thanh toán</div>
    <div class="kpi-value"><?= format_vnd((float)$sums['cho_tra']) ?></div>
    <div class="kpi-sub"><span class="<?= (float)$sums['cho_tra'] > 0 ? 'kpi-delta-warn' : 'kpi-delta-up' ?>"><?= (float)$sums['cho_tra'] > 0 ? 'Đang chờ chuyển khoản' : 'Không còn công nợ' ?></span> · các kỳ đã chốt</div>
  </div>
</div>

<!-- Lịch sử đối soát & Chi trả bản quyền -->
<section id="royalty-history" class="panel">
  <div class="panel-header" style="margin-bottom:14px;">
    <div>
      <h2 class="panel-title">Lịch sử đối soát &amp; Chi trả bản quyền</h2>
      <div class="panel-sub">Toàn bộ các kỳ đối soát theo hợp đồng kèm phiếu đối soát PDF chuẩn A4</div>
    </div>
  </div>

  <div class="table-toolbar">
    <form method="get" action="<?= e(url('provider/royalties.php')) ?>#royalty-history" class="toolbar-filters">
      <div class="search-box">
        <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
        <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm kỳ đối soát (YYYY-MM), mã chi, số HĐ...">
        <?php if ($q !== ''): ?>
          <a class="search-clear-btn" href="<?= e(url('provider/royalties.php' . ($statusFilter !== '' ? '?status=' . urlencode($statusFilter) : ''))) ?>#royalty-history" title="Xóa từ khóa">×</a>
        <?php endif; ?>
      </div>
      <select name="status" class="form-control" style="width:auto;min-width:170px;" onchange="PRISMApp.submitForm(this.form)">
        <option value="">Tất cả trạng thái</option>
        <option value="cho_thanh_toan" <?= $statusFilter === 'cho_thanh_toan' ? 'selected' : '' ?>>Chờ thanh toán</option>
        <option value="da_thanh_toan" <?= $statusFilter === 'da_thanh_toan' ? 'selected' : '' ?>>Đã thanh toán</option>
        <option value="da_huy" <?= $statusFilter === 'da_huy' ? 'selected' : '' ?>>Đã hủy</option>
      </select>
    </form>
  </div>

  <?php if ($hasFilter): ?>
    <div class="filter-result-bar">
      <span>Đang hiển thị <strong><?= number_format($totalStatementsFiltered, 0, ',', '.') ?></strong> phiếu đối soát<?= $q !== '' ? ' cho "' . e($q) . '"' : '' ?></span>
      <a class="btn btn-secondary btn-sm" href="<?= e(url('provider/royalties.php')) ?>#royalty-history">Xóa bộ lọc</a>
    </div>
  <?php endif; ?>

  <div class="table-scroll">
    <?php if (empty($statements)): ?>
      <?= render_empty_state(
          'Chưa có kỳ đối soát phù hợp',
          $hasFilter ? 'Không có phiếu đối soát nào khớp với bộ lọc hiện tại.' : 'Các kỳ đối soát phí bản quyền hàng tháng sẽ hiển thị tại đây khi Quản trị viên chốt kỳ.'
      ) ?>
    <?php else: ?>
      <table class="light-table">
        <thead>
          <tr>
            <th>Kỳ đối soát</th>
            <th>Số hợp đồng</th>
            <th>Khoảng ngày</th>
            <th style="text-align:right;">Tổng lượt nghe</th>
            <th style="text-align:right;">Đơn giá</th>
            <th style="text-align:right;">Số tiền trả</th>
            <th>Trạng thái / Mã chi</th>
            <th style="text-align:right;">Phiếu đối soát</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($statements as $st): ?>
            <tr>
              <td><strong class="mono-num"><?= e($st['ky_doi_soat']) ?></strong><div class="mono-meta" style="font-size:11.5px;">Phiếu #<?= (int)$st['ma_chi_phi'] ?></div></td>
              <td class="mono-num"><?= e($st['so_hop_dong']) ?></td>
              <td class="mono-meta" style="font-size:12.5px;white-space:nowrap;"><?= format_date($st['tu_ngay']) ?> → <?= format_date($st['den_ngay']) ?></td>
              <td class="mono-num" style="text-align:right;font-weight:700;"><?= number_format((int)$st['tong_luot_nghe'], 0, ',', '.') ?></td>
              <td class="mono-num" style="text-align:right;"><?= format_vnd($st['don_gia_ap_dung']) ?></td>
              <td class="mono-num" style="text-align:right;font-weight:700;color:var(--text-primary);"><?= format_vnd($st['so_tien_tra']) ?></td>
              <td>
                <?= render_status_badge($st['trang_thai']) ?>
                <?php if (!empty($st['ma_giao_dich_chi'])): ?>
                  <div class="mono-meta" style="font-size:11.5px;color:var(--accent-ink);margin-top:3px;font-weight:600;"><?= e($st['ma_giao_dich_chi']) ?></div>
                <?php endif; ?>
              </td>
              <td style="text-align:right;">
                <a class="btn btn-outline btn-sm" href="<?= e(url('admin/royalty_statement.php?id=' . (int)$st['ma_chi_phi'])) ?>" target="_blank">Xem / In PDF</a>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
  <?= render_pagination($pag, 'royalty-history', 'phiếu đối soát') ?>
</section>

<?php if (!empty($canRequestRenewal) && $contract): ?>
<!-- Modal: Gửi yêu cầu gia hạn hợp đồng -->
<div id="renewal-request-modal" class="modal-backdrop" onclick="if(event.target===this)PRISMApp.closeModal('renewal-request-modal')">
  <div class="modal-box" style="max-width:520px;">
    <button type="button" class="modal-close-btn" onclick="PRISMApp.closeModal('renewal-request-modal')" aria-label="Đóng"><?= prism_icon('x', 16) ?></button>
    <div class="modal-kicker">Hợp đồng bản quyền</div>
    <h2 class="modal-title">Yêu cầu gia hạn hợp đồng</h2>

    <div class="renewal-summary-grid">
      <div>
        <div class="renewal-summary-label">Số hợp đồng</div>
        <div class="renewal-summary-val mono-num"><?= e($contract['so_hop_dong']) ?></div>
      </div>
      <div>
        <div class="renewal-summary-label">Đơn giá hiện tại</div>
        <div class="renewal-summary-val mono-num" style="color:var(--accent-ink);"><?= format_vnd($contract['don_gia_luot_nghe']) ?> / lượt nghe</div>
      </div>
      <div>
        <div class="renewal-summary-label">Ngày hết hạn hiện tại</div>
        <div class="renewal-summary-val mono-num"><?= format_date($contract['ngay_ket_thuc']) ?></div>
      </div>
    </div>

    <form method="post" action="<?= e(url('provider/royalties.php')) ?>">
      <input type="hidden" name="action" value="request_contract_renewal">
      <input type="hidden" name="ma_hop_dong" value="<?= (int)$contract['ma_hop_dong'] ?>">
      <input type="hidden" name="csrf_token" value="<?= e(prism_csrf_token()) ?>">

      <div class="form-group">
        <label class="form-label">Thời hạn đề xuất *</label>
        <div class="renewal-pill-group" id="renewal-pill-group">
          <label class="renewal-pill-option">
            <input type="radio" name="proposed_months" value="6">
            <span>6 tháng</span>
          </label>
          <label class="renewal-pill-option is-checked">
            <input type="radio" name="proposed_months" value="12" checked>
            <span>12 tháng</span>
          </label>
          <label class="renewal-pill-option">
            <input type="radio" name="proposed_months" value="24">
            <span>24 tháng</span>
          </label>
        </div>
      </div>

      <div class="form-group" style="margin-bottom:4px;">
        <label class="form-label" for="renewal-note-input">Ghi chú / Đề xuất điều khoản (tùy chọn)</label>
        <textarea name="renewal_note" id="renewal-note-input" class="form-control" rows="3" maxlength="400" placeholder="VD: Giữ nguyên đơn giá hiện tại hoặc đề xuất trao đổi lại mức chi trả..."></textarea>
      </div>

      <div class="modal-actions">
        <button type="button" class="btn btn-secondary" onclick="PRISMApp.closeModal('renewal-request-modal')">Hủy</button>
        <button type="submit" class="btn btn-primary">Gửi yêu cầu gia hạn</button>
      </div>
    </form>
  </div>
</div>

<script data-pjax-run>
(function () {
  const grp = document.getElementById('renewal-pill-group');
  if (!grp || grp.dataset.prismBound === '1') return;
  grp.dataset.prismBound = '1';
  grp.addEventListener('change', () => {
    grp.querySelectorAll('.renewal-pill-option').forEach((lbl) => {
      const inp = lbl.querySelector('input[type="radio"]');
      lbl.classList.toggle('is-checked', !!(inp && inp.checked));
    });
  });
})();
</script>
<?php endif; ?>

<?php render_provider_footer(); ?>
