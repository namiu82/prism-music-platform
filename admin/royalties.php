<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_admin.php';

$admin = require_role('quan_tri_vien');
$adminId = (int)$admin['ma_nguoi_dung'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'close_period') {
        $contractId = (int)($_POST['ma_hop_dong'] ?? 0);
        $kyDoiSoat = trim((string)($_POST['ky_doi_soat'] ?? ''));
        $tuNgay = trim((string)($_POST['tu_ngay'] ?? ''));
        $denNgay = trim((string)($_POST['den_ngay'] ?? ''));
        $countMode = ($_POST['count_mode'] ?? 'period_history') === 'cumulative_plays' ? 'cumulative_plays' : 'period_history';

        $cStmt = db()->prepare(
            'SELECT hd.*, nd.ho_ten AS ten_ncc
             FROM hop_dong_ban_quyen hd
             JOIN nguoi_dung nd ON nd.ma_nguoi_dung = hd.ma_nha_cung_cap
             WHERE hd.ma_hop_dong = ? LIMIT 1'
        );
        $cStmt->execute([$contractId]);
        $contract = $cStmt->fetch();

        if (!$contract) {
            flash_set('error', 'Hợp đồng bản quyền không tồn tại.');
            redirect('admin/royalties.php');
        }
        if ($kyDoiSoat === '' || $tuNgay === '' || $denNgay === '' || $denNgay < $tuNgay) {
            flash_set('error', 'Vui lòng nhập hợp lệ Kỳ đối soát, Từ ngày và Đến ngày.');
            redirect('admin/royalties.php');
        }

        $dupStmt = db()->prepare(
            "SELECT ma_chi_phi FROM chi_phi_ban_quyen
             WHERE ma_hop_dong = ? AND ky_doi_soat = ? AND trang_thai <> 'da_huy'
             LIMIT 1"
        );
        $dupStmt->execute([$contractId, $kyDoiSoat]);
        if ($dupStmt->fetch()) {
            flash_set('error', "Hợp đồng {$contract['so_hop_dong']} đã được chốt kỳ đối soát {$kyDoiSoat} trước đó.");
            redirect('admin/royalties.php');
        }

        $providerUid = (int)$contract['ma_nha_cung_cap'];
        if ($countMode === 'cumulative_plays') {
            $pStmt = db()->prepare(
                "SELECT COALESCE(SUM(bh.luot_nghe), 0)
                 FROM bai_hat bh
                 JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
                 WHERE ns.ma_nguoi_dung = ? AND bh.trang_thai = 'da_duyet'"
            );
            $pStmt->execute([$providerUid]);
            $totalListens = (int)$pStmt->fetchColumn();
        } else {
            $pStmt = db()->prepare(
                "SELECT COUNT(*)
                 FROM lich_su_nghe lsn
                 JOIN bai_hat bh ON bh.ma_bai_hat = lsn.ma_bai_hat
                 JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
                 WHERE ns.ma_nguoi_dung = ?
                   AND DATE(lsn.thoi_gian_nghe) BETWEEN ? AND ?"
            );
            $pStmt->execute([$providerUid, $tuNgay, $denNgay]);
            $totalListens = (int)$pStmt->fetchColumn();
        }

        $unitPrice = (float)$contract['don_gia_luot_nghe'];
        $amount = round($totalListens * $unitPrice, 2);

        $ins = db()->prepare(
            "INSERT INTO chi_phi_ban_quyen
             (ma_hop_dong, nguoi_xac_nhan, ky_doi_soat, tu_ngay, den_ngay, tong_luot_nghe, don_gia_ap_dung, so_tien_tra, trang_thai)
             VALUES (?, NULL, ?, ?, ?, ?, ?, ?, 'cho_thanh_toan')"
        );
        $ins->execute([$contractId, $kyDoiSoat, $tuNgay, $denNgay, $totalListens, $unitPrice, $amount]);
        $newId = (int)db()->lastInsertId();

        create_notification(
            $providerUid,
            "Đã chốt kỳ đối soát bản quyền {$kyDoiSoat}",
            "Phiếu đối soát #{$newId} (HĐ {$contract['so_hop_dong']}, từ " . format_date($tuNgay) . " đến " . format_date($denNgay) . "): "
            . number_format($totalListens, 0, ',', '.') . " lượt nghe × " . format_vnd($unitPrice) . " = " . format_vnd($amount) . ". Trạng thái: Chờ thanh toán.",
            'thanh_toan'
        );
        notify_all_admins(
            "Đã lập phiếu đối soát bản quyền kỳ {$kyDoiSoat}",
            "Phiếu #{$newId} cho {$contract['ten_ncc']} (HĐ {$contract['so_hop_dong']}): " . format_vnd($amount) . ' đang chờ xác nhận giải ngân.',
            'thanh_toan'
        );

        flash_set(
            'success',
            "Chốt kỳ đối soát {$kyDoiSoat} thành công cho {$contract['ten_ncc']}: "
            . number_format($totalListens, 0, ',', '.') . " lượt nghe × " . format_vnd($unitPrice) . " = " . format_vnd($amount) . '.'
        );
        redirect('admin/royalties.php');
    } elseif ($action === 'confirm_paid') {
        $id = (int)($_POST['ma_chi_phi'] ?? 0);
        $payCode = strtoupper(trim((string)($_POST['ma_giao_dich_chi'] ?? '')));

        $stStmt = db()->prepare(
            "SELECT cp.*, hd.so_hop_dong, hd.ma_nha_cung_cap, nd.ho_ten AS ten_ncc
             FROM chi_phi_ban_quyen cp
             JOIN hop_dong_ban_quyen hd ON hd.ma_hop_dong = cp.ma_hop_dong
             JOIN nguoi_dung nd ON nd.ma_nguoi_dung = hd.ma_nha_cung_cap
             WHERE cp.ma_chi_phi = ? AND cp.trang_thai = 'cho_thanh_toan' LIMIT 1"
        );
        $stStmt->execute([$id]);
        $st = $stStmt->fetch();

        if ($st) {
            if ($payCode === '') {
                $payCode = 'PAY-BQ-' . str_replace('-', '', $st['ky_doi_soat']) . '-' . str_pad((string)$id, 3, '0', STR_PAD_LEFT);
            }
            db()->prepare(
                "UPDATE chi_phi_ban_quyen
                 SET trang_thai = 'da_thanh_toan', nguoi_xac_nhan = ?, ma_giao_dich_chi = ?, ngay_thanh_toan = NOW()
                 WHERE ma_chi_phi = ?"
            )->execute([$adminId, $payCode, $id]);

            create_notification(
                (int)$st['ma_nha_cung_cap'],
                "Đã thanh toán phí bản quyền kỳ {$st['ky_doi_soat']}",
                "PRISM đã giải ngân " . format_vnd($st['so_tien_tra']) . " cho phiếu đối soát #{$id} (HĐ {$st['so_hop_dong']}). Mã giao dịch chi: {$payCode}.",
                'thanh_toan'
            );
            flash_set('success', "Đã xác nhận thanh toán phiếu #{$id} ({$st['ten_ncc']}) — Mã chi: {$payCode}.");
        }
        redirect('admin/royalties.php');
    } elseif ($action === 'cancel_statement') {
        $id = (int)($_POST['ma_chi_phi'] ?? 0);
        db()->prepare("UPDATE chi_phi_ban_quyen SET trang_thai = 'da_huy' WHERE ma_chi_phi = ? AND trang_thai = 'cho_thanh_toan'")->execute([$id]);
        flash_set('info', 'Đã hủy phiếu đối soát #' . $id . '.');
        redirect('admin/royalties.php');
    }
}

$q = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));

render_admin_header('Chi phí bản quyền', 'royalties');

// 4 Real KPIs
$totalRoyaltyPaid = (float)db()->query("SELECT COALESCE(SUM(so_tien_tra), 0) FROM chi_phi_ban_quyen WHERE trang_thai = 'da_thanh_toan'")->fetchColumn();
$totalRoyaltyPending = (float)db()->query("SELECT COALESCE(SUM(so_tien_tra), 0) FROM chi_phi_ban_quyen WHERE trang_thai = 'cho_thanh_toan'")->fetchColumn();
$totalReconciledListens = (int)db()->query("SELECT COALESCE(SUM(tong_luot_nghe), 0) FROM chi_phi_ban_quyen WHERE trang_thai <> 'da_huy'")->fetchColumn();

$grossSubRev = (float)db()->query("SELECT COALESCE(SUM(so_tien), 0) FROM giao_dich WHERE trang_thai = 'thanh_cong' AND loai_giao_dich <> 'hoan_tien'")->fetchColumn();
$refundSubRev = (float)db()->query("SELECT COALESCE(SUM(so_tien), 0) FROM giao_dich WHERE trang_thai = 'thanh_cong' AND loai_giao_dich = 'hoan_tien'")->fetchColumn();
$netSubRev = max(0.0, $grossSubRev - $refundSubRev);
$systemNetProfit = $netSubRev - ($totalRoyaltyPaid + $totalRoyaltyPending);

$activeContracts = db()->query(
    "SELECT hd.*, nd.ho_ten AS ten_ncc
     FROM hop_dong_ban_quyen hd
     JOIN nguoi_dung nd ON nd.ma_nguoi_dung = hd.ma_nha_cung_cap
     WHERE hd.trang_thai = 'hieu_luc'
     ORDER BY hd.ma_hop_dong ASC"
)->fetchAll();

$where = ['1=1'];
$params = [];
if ($q !== '') {
    $where[] = '(cp.ky_doi_soat LIKE ? OR hd.so_hop_dong LIKE ? OR nd.ho_ten LIKE ? OR COALESCE(cp.ma_giao_dich_chi, \'\') LIKE ?)';
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like);
}
if ($statusFilter !== '') {
    $where[] = 'cp.trang_thai = ?';
    $params[] = $statusFilter;
}

$cntStmt = db()->prepare(
    'SELECT COUNT(*)
     FROM chi_phi_ban_quyen cp
     JOIN hop_dong_ban_quyen hd ON hd.ma_hop_dong = cp.ma_hop_dong
     JOIN nguoi_dung nd ON nd.ma_nguoi_dung = hd.ma_nha_cung_cap
     WHERE ' . implode(' AND ', $where)
);
$cntStmt->execute($params);
$totalStatementsFiltered = (int)$cntStmt->fetchColumn();
$pag = paginate_params($totalStatementsFiltered, 15);

$sql = "SELECT cp.*, hd.so_hop_dong, hd.ma_nha_cung_cap, nd.ho_ten AS ten_ncc, nd.email AS email_ncc, xn.ho_ten AS ten_xac_nhan
        FROM chi_phi_ban_quyen cp
        JOIN hop_dong_ban_quyen hd ON hd.ma_hop_dong = cp.ma_hop_dong
        JOIN nguoi_dung nd ON nd.ma_nguoi_dung = hd.ma_nha_cung_cap
        LEFT JOIN nguoi_dung xn ON xn.ma_nguoi_dung = cp.nguoi_xac_nhan
        WHERE " . implode(' AND ', $where) . "
        ORDER BY cp.ky_doi_soat DESC, cp.ma_chi_phi DESC
        LIMIT {$pag['limit']} OFFSET {$pag['offset']}";
$stStmt = db()->prepare($sql);
$stStmt->execute($params);
$statements = $stStmt->fetchAll();

$curYm = date('Y-m');
$firstOfMonth = date('Y-m-01');
$lastOfMonth = date('Y-m-t');
?>

<div class="kpi-grid">
  <div class="kpi-card">
    <div class="kpi-label">Tổng chi phí đã trả</div>
    <div class="kpi-value"><?= format_vnd($totalRoyaltyPaid) ?></div>
    <div class="kpi-sub"><span class="kpi-delta-up">↑</span> Phiếu bản quyền đã giải ngân</div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Đang chờ thanh toán</div>
    <div class="kpi-value"><?= format_vnd($totalRoyaltyPending) ?></div>
    <div class="kpi-sub"><span class="<?= $totalRoyaltyPending > 0 ? 'kpi-delta-warn' : 'kpi-delta-up' ?>">●</span> Đã chốt kỳ, chờ xác nhận chi</div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Tổng lượt nghe đã đối soát</div>
    <div class="kpi-value"><?= number_format($totalReconciledListens, 0, ',', '.') ?></div>
    <div class="kpi-sub">Không tính phiếu đã hủy</div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Lợi nhuận ròng hệ thống</div>
    <div class="kpi-value" style="color:<?= $systemNetProfit >= 0 ? 'var(--success-text)' : 'var(--danger-text)' ?>;"><?= format_vnd($systemNetProfit) ?></div>
    <div class="kpi-sub"><span class="<?= $systemNetProfit >= 0 ? 'kpi-delta-up' : 'kpi-delta-down' ?>"><?= $systemNetProfit >= 0 ? '↑' : '↓' ?></span> Thuê bao (<?= format_vnd($netSubRev) ?>) − Bản quyền</div>
  </div>
</div>

<!-- List-First Table + Toolbar (Chốt kỳ mở trong Slide-Over Drawer) -->
<section class="panel">
  <div class="table-toolbar">
    <form method="get" class="toolbar-filters">
      <div class="search-box">
        <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
        <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm kỳ, số hợp đồng, nhà cung cấp...">
        <?php if ($q !== ''): ?>
          <a class="search-clear-btn" href="<?= e(url('admin/royalties.php' . ($statusFilter !== '' ? '?status=' . urlencode($statusFilter) : ''))) ?>" title="Xóa từ khóa">×</a>
        <?php endif; ?>
      </div>
      <select name="status" class="form-control" style="width:auto;min-width:170px;" onchange="PRISMApp.submitForm(this.form)">
        <option value="">Tất cả trạng thái</option>
        <option value="cho_thanh_toan" <?= $statusFilter === 'cho_thanh_toan' ? 'selected' : '' ?>>Chờ thanh toán</option>
        <option value="da_thanh_toan" <?= $statusFilter === 'da_thanh_toan' ? 'selected' : '' ?>>Đã thanh toán</option>
        <option value="da_huy" <?= $statusFilter === 'da_huy' ? 'selected' : '' ?>>Đã hủy</option>
      </select>
    </form>

    <div class="toolbar-actions">
      <a class="btn btn-outline btn-sm" href="<?= e(url('admin/contracts.php')) ?>">Hợp đồng</a>
      <button type="button" class="btn btn-primary" onclick="PRISMApp.openDrawer('close-period-drawer')">+ Chốt kỳ đối soát</button>
    </div>
  </div>

  <?php if ($q !== '' || $statusFilter !== ''): ?>
    <div class="filter-result-bar">
      <span>Đang hiển thị <strong><?= count($statements) ?></strong> phiếu đối soát<?= $q !== '' ? ' cho "' . e($q) . '"' : '' ?></span>
      <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/royalties.php')) ?>">Xóa bộ lọc</a>
    </div>
  <?php endif; ?>

  <div class="table-scroll">
    <?php if (empty($statements)): ?>
      <?= render_empty_state('Chưa có phiếu đối soát phù hợp', 'Bấm nút "+ Chốt kỳ đối soát" để tự động tính lượt nghe và lập phiếu bản quyền.', '<button type="button" class="btn btn-primary btn-sm" onclick="PRISMApp.openDrawer(\'close-period-drawer\')">+ Chốt kỳ đối soát</button>') ?>
    <?php else: ?>
      <table class="light-table">
        <thead>
          <tr>
            <th>Phiếu / Kỳ</th>
            <th>Nhà cung cấp / Hợp đồng</th>
            <th>Khoảng ngày</th>
            <th style="text-align:right;">Lượt nghe</th>
            <th style="text-align:right;">Đơn giá</th>
            <th style="text-align:right;">Số tiền trả</th>
            <th>Trạng thái / Mã chi</th>
            <th style="text-align:right;">Thao tác</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($statements as $st): ?>
            <tr>
              <td>
                <strong>#<?= (int)$st['ma_chi_phi'] ?> • <?= e($st['ky_doi_soat']) ?></strong>
                <div style="font-size:11.5px;color:var(--text-secondary);">Tạo: <?= format_datetime($st['ngay_tao']) ?></div>
              </td>
              <td>
                <strong><?= e($st['ten_ncc']) ?></strong>
                <div style="font-size:12px;color:var(--text-secondary);">HĐ: <?= e($st['so_hop_dong']) ?></div>
              </td>
              <td style="font-size:12.5px;white-space:nowrap;"><?= format_date($st['tu_ngay']) ?> → <?= format_date($st['den_ngay']) ?></td>
              <td style="text-align:right;font-weight:700;"><?= number_format((int)$st['tong_luot_nghe'], 0, ',', '.') ?></td>
              <td style="text-align:right;"><?= format_vnd($st['don_gia_ap_dung']) ?></td>
              <td class="mono-num" style="text-align:right;font-weight:600;"><?= format_vnd($st['so_tien_tra']) ?></td>
              <td>
                <?= render_status_badge($st['trang_thai']) ?>
                <?php if (!empty($st['ma_giao_dich_chi'])): ?>
                  <div class="mono-meta" style="color:var(--accent-ink);margin-top:3px;"><?= e($st['ma_giao_dich_chi']) ?></div>
                  <div class="mono-meta" style="font-size:11px;"><?= format_datetime($st['ngay_thanh_toan']) ?></div>
                <?php endif; ?>
              </td>
              <td style="text-align:right;white-space:nowrap;">
                <a class="btn btn-outline btn-sm" href="<?= e(url('admin/royalty_statement.php?id=' . (int)$st['ma_chi_phi'])) ?>" target="_blank">Phiếu PDF</a>
                <?php if ($st['trang_thai'] === 'cho_thanh_toan'): ?>
                  <button type="button" class="btn btn-primary btn-sm"
                          onclick='openPayModal(<?= (int)$st['ma_chi_phi'] ?>, <?= e(json_encode($st['ten_ncc'] . ' — Kỳ ' . $st['ky_doi_soat'] . ' (' . format_vnd($st['so_tien_tra']) . ')', JSON_UNESCAPED_UNICODE)) ?>, <?= e(json_encode('PAY-BQ-' . str_replace('-', '', $st['ky_doi_soat']) . '-' . str_pad((string)$st['ma_chi_phi'], 3, '0', STR_PAD_LEFT))) ?>)'>
                    Xác nhận chi
                  </button>
                  <form method="post" style="display:inline;" data-confirm="Hủy phiếu đối soát|Bạn có chắc chắn muốn hủy phiếu đối soát #<?= (int)$st['ma_chi_phi'] ?>?|Hủy phiếu|danger">
                    <input type="hidden" name="action" value="cancel_statement">
                    <input type="hidden" name="ma_chi_phi" value="<?= (int)$st['ma_chi_phi'] ?>">
                    <button type="submit" class="btn btn-danger btn-sm">Hủy</button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
  <?= render_pagination($pag, '', 'phiếu đối soát') ?>
</section>

<!-- Slide-Over Drawer: Chốt kỳ đối soát bản quyền tự động -->
<div id="close-period-drawer" class="drawer-backdrop" onclick="if(event.target===this)PRISMApp.closeDrawer('close-period-drawer')">
  <form method="post" class="drawer-panel">
    <input type="hidden" name="action" value="close_period">

    <div class="drawer-header">
      <div>
        <div class="modal-kicker">Đối soát tự động</div>
        <h2 class="modal-title" style="margin:0;">Chốt kỳ đối soát bản quyền</h2>
      </div>
      <button type="button" class="modal-close-btn" style="position:static;" onclick="PRISMApp.closeDrawer('close-period-drawer')"><?= prism_icon('x', 16) ?></button>
    </div>

    <div class="drawer-body">
      <?php if (empty($activeContracts)): ?>
        <div class="alert alert-warning">Chưa có hợp đồng bản quyền nào đang hiệu lực. Hãy tạo hợp đồng trước.</div>
      <?php else: ?>
        <div class="form-group">
          <label class="form-label">Chọn hợp đồng bản quyền *</label>
          <div id="cb-adm-royalty-contract" class="prism-combobox">
            <input type="hidden" name="ma_hop_dong" id="rm-hd" value="<?= !empty($activeContracts) ? (int)$activeContracts[0]['ma_hop_dong'] : '' ?>">
            <div class="prism-combobox-input-wrap">
              <input type="text" class="form-control prism-combobox-input" placeholder="Gõ số hợp đồng hoặc nhà cung cấp..." autocomplete="off">
              <button type="button" class="prism-combobox-clear" title="Xóa chọn" aria-label="Xóa chọn">✕</button>
            </div>
            <div class="prism-combobox-dropdown" role="listbox"></div>
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Kỳ đối soát (Tháng / Năm) *</label>
          <input type="month" name="ky_doi_soat" id="ky-doi-soat" class="form-control" value="<?= e($curYm) ?>" required onchange="syncPeriodDates(this.value)">
        </div>

        <div class="form-row-2">
          <div class="form-group">
            <label class="form-label">Từ ngày *</label>
            <input type="date" name="tu_ngay" id="tu-ngay" class="form-control" value="<?= e($firstOfMonth) ?>" required>
          </div>
          <div class="form-group">
            <label class="form-label">Đến ngày *</label>
            <input type="date" name="den_ngay" id="den-ngay" class="form-control" value="<?= e($lastOfMonth) ?>" required>
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Nguồn thống kê lượt nghe</label>
          <select name="count_mode" class="form-control">
            <option value="period_history">Lượt nghe thực tế phát sinh trong kỳ</option>
            <option value="cumulative_plays">Tổng lượt nghe tích lũy của Nhà cung cấp</option>
          </select>
        </div>
      <?php endif; ?>
    </div>

    <div class="drawer-footer">
      <button type="button" class="btn btn-secondary" onclick="PRISMApp.closeDrawer('close-period-drawer')">Đóng</button>
      <?php if (!empty($activeContracts)): ?>
        <button type="submit" class="btn btn-primary">Chốt kỳ đối soát</button>
      <?php endif; ?>
    </div>
  </form>
</div>

<!-- Modal Xác nhận giải ngân -->
<div id="pay-royalty-modal" class="modal-backdrop" onclick="if(event.target===this)PRISMApp.closeModal('pay-royalty-modal')">
  <div class="modal-box" style="max-width:460px;">
    <button type="button" class="modal-close-btn" onclick="PRISMApp.closeModal('pay-royalty-modal')"><?= prism_icon('x', 16) ?></button>
    <div class="modal-kicker">Giải ngân bản quyền</div>
    <h2 class="modal-title">Xác nhận đã thanh toán</h2>
    <p id="pr-summary" style="font-size:13.5px;color:var(--text-secondary);margin-top:0;"></p>
    <form method="post">
      <input type="hidden" name="action" value="confirm_paid">
      <input type="hidden" name="ma_chi_phi" id="pr-id" value="0">
      <div class="form-group">
        <label class="form-label">Mã giao dịch chi (để trống để tự sinh)</label>
        <input type="text" name="ma_giao_dich_chi" id="pr-code" class="form-control" placeholder="VD: PAY-BQ-202611-005">
      </div>
      <div class="modal-actions">
        <button type="button" class="btn btn-secondary" onclick="PRISMApp.closeModal('pay-royalty-modal')">Đóng</button>
        <button type="submit" class="btn btn-primary">Xác nhận Đã thanh toán</button>
      </div>
    </form>
  </div>
</div>

<?php
$royaltyContractCombo = array_map(static fn(array $ac): array => [
    'value' => (string)$ac['ma_hop_dong'],
    'label' => (string)$ac['so_hop_dong'] . ' — ' . (string)$ac['ten_ncc'],
    'sub' => format_vnd($ac['don_gia_luot_nghe']) . '/lượt nghe',
    'thumb' => '',
], $activeContracts);
?>
<script data-pjax-run>
(function () {
  const CONTRACT_ITEMS = <?= json_encode($royaltyContractCombo, JSON_UNESCAPED_UNICODE) ?>;

  function initRoyaltiesPage() {
    if (!window.PRISMApp) return;
    const hdCb = PRISMApp.mountCombobox({
      root: 'cb-adm-royalty-contract',
      items: CONTRACT_ITEMS,
      allowEmpty: false,
    });
    if (hdCb && CONTRACT_ITEMS.length > 0) {
      hdCb.setValue(CONTRACT_ITEMS[0].value, true);
    }
  }

  window.syncPeriodDates = function (ym) {
    if (!ym || ym.indexOf('-') === -1) return;
    const parts = ym.split('-');
    const y = parseInt(parts[0], 10);
    const m = parseInt(parts[1], 10);
    if (!y || !m) return;
    const lastDay = new Date(y, m, 0).getDate();
    const mm = m < 10 ? '0' + m : String(m);
    const dd = lastDay < 10 ? '0' + lastDay : String(lastDay);
    document.getElementById('tu-ngay').value = `${y}-${mm}-01`;
    document.getElementById('den-ngay').value = `${y}-${mm}-${dd}`;
  };
  window.openPayModal = function (id, summary, suggestedCode) {
    document.getElementById('pr-id').value = id;
    document.getElementById('pr-summary').textContent = 'Phiếu #' + id + ' — ' + summary;
    document.getElementById('pr-code').value = suggestedCode;
    PRISMApp.openModal('pay-royalty-modal');
  };

  if (window.PRISMApp) initRoyaltiesPage();
  else document.addEventListener('DOMContentLoaded', initRoyaltiesPage, { once: true });
})();
</script>

<?php render_admin_footer(); ?>
