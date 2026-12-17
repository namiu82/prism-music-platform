<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_admin.php';

$admin = require_role('quan_tri_vien');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'refund') {
    $txId = (int)($_POST['ma_giao_dich'] ?? 0);
    $reason = trim((string)($_POST['ly_do'] ?? ''));
    $res = refund_transaction($txId, (int)$admin['ma_nguoi_dung'], $reason);
    if ($res['ok']) {
        flash_set('success', 'Đã hoàn tiền thành công cho giao dịch #' . $txId . ' (Mã hoàn: ' . $res['refund_ref'] . ').');
    } else {
        flash_set('error', $res['error'] ?? 'Không thể hoàn tiền.');
    }
    redirect('admin/transactions.php?tab=tx');
}

$tab = $_GET['tab'] ?? 'tx';
if ($tab === 'transactions') {
    $tab = 'tx';
}
if (!in_array($tab, ['tx', 'subs', 'invoices'], true)) {
    $tab = 'tx';
}
$q = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$typeFilter = trim((string)($_GET['type'] ?? ''));
if (!in_array($typeFilter, ['', 'dang_ky_moi', 'nang_cap', 'gia_han', 'hoan_tien'], true)) {
    $typeFilter = '';
}

render_admin_header('Đăng ký & Giao dịch', 'transactions');

// Counts for tabs (total)
$txTotalCount = (int)db()->query('SELECT COUNT(*) FROM giao_dich')->fetchColumn();
$subsTotalCount = (int)db()->query('SELECT COUNT(*) FROM dang_ky')->fetchColumn();
$invTotalCount = (int)db()->query('SELECT COUNT(*) FROM hoa_don')->fetchColumn();

// Transactions query (20/page)
$txList = [];
$txPag = paginate_params(0, 20);
if ($tab === 'tx') {
    $txWhere = ['1=1'];
    $txParams = [];
    if ($statusFilter !== '') {
        $txWhere[] = 'gd.trang_thai = ?';
        $txParams[] = $statusFilter;
    }
    if ($typeFilter !== '') {
        $txWhere[] = 'gd.loai_giao_dich = ?';
        $txParams[] = $typeFilter;
    }
    if ($q !== '') {
        $txWhere[] = '(nd.ho_ten LIKE ? OR nd.email LIKE ? OR g.ten_goi LIKE ? OR gd.ma_giao_dich_ngoai LIKE ?)';
        $like = '%' . $q . '%';
        array_push($txParams, $like, $like, $like, $like);
    }
    $txCnt = db()->prepare(
        "SELECT COUNT(*)
         FROM giao_dich gd
         JOIN nguoi_dung nd ON nd.ma_nguoi_dung = gd.ma_nguoi_dung
         JOIN dang_ky dk ON dk.ma_dang_ky = gd.ma_dang_ky
         JOIN goi_dich_vu g ON g.ma_goi = dk.ma_goi
         WHERE " . implode(' AND ', $txWhere)
    );
    $txCnt->execute($txParams);
    $txPag = paginate_params((int)$txCnt->fetchColumn(), 20);

    $txSql = "SELECT gd.*, nd.ho_ten, nd.email, g.ten_goi, hd.ma_hoa_don, hd.so_hoa_don
              FROM giao_dich gd
              JOIN nguoi_dung nd ON nd.ma_nguoi_dung = gd.ma_nguoi_dung
              JOIN dang_ky dk ON dk.ma_dang_ky = gd.ma_dang_ky
              JOIN goi_dich_vu g ON g.ma_goi = dk.ma_goi
              LEFT JOIN hoa_don hd ON hd.ma_giao_dich = gd.ma_giao_dich
              WHERE " . implode(' AND ', $txWhere) . "
              ORDER BY gd.thoi_gian DESC, gd.ma_giao_dich DESC
              LIMIT {$txPag['limit']} OFFSET {$txPag['offset']}";
    $txStmt = db()->prepare($txSql);
    $txStmt->execute($txParams);
    $txList = $txStmt->fetchAll();
}

// Subscriptions query (20/page)
$subsList = [];
$subsPag = paginate_params(0, 20);
if ($tab === 'subs') {
    $subsWhere = ['1=1'];
    $subsParams = [];
    if ($statusFilter !== '') {
        $subsWhere[] = 'dk.trang_thai = ?';
        $subsParams[] = $statusFilter;
    }
    if ($q !== '') {
        $subsWhere[] = '(nd.ho_ten LIKE ? OR nd.email LIKE ? OR g.ten_goi LIKE ?)';
        $like = '%' . $q . '%';
        array_push($subsParams, $like, $like, $like);
    }
    $subsCnt = db()->prepare(
        "SELECT COUNT(*)
         FROM dang_ky dk
         JOIN nguoi_dung nd ON nd.ma_nguoi_dung = dk.ma_nguoi_dung
         JOIN goi_dich_vu g ON g.ma_goi = dk.ma_goi
         WHERE " . implode(' AND ', $subsWhere)
    );
    $subsCnt->execute($subsParams);
    $subsPag = paginate_params((int)$subsCnt->fetchColumn(), 20);

    $subsSql = "SELECT dk.*, nd.ho_ten, nd.email, g.ten_goi, g.loai_goi
                FROM dang_ky dk
                JOIN nguoi_dung nd ON nd.ma_nguoi_dung = dk.ma_nguoi_dung
                JOIN goi_dich_vu g ON g.ma_goi = dk.ma_goi
                WHERE " . implode(' AND ', $subsWhere) . "
                ORDER BY dk.ma_dang_ky DESC
                LIMIT {$subsPag['limit']} OFFSET {$subsPag['offset']}";
    $subsStmt = db()->prepare($subsSql);
    $subsStmt->execute($subsParams);
    $subsList = $subsStmt->fetchAll();
}

// Invoices query (20/page)
$invoices = [];
$invPag = paginate_params(0, 20);
if ($tab === 'invoices') {
    $invWhere = ['1=1'];
    $invParams = [];
    if ($statusFilter !== '') {
        $invWhere[] = 'hd.trang_thai = ?';
        $invParams[] = $statusFilter;
    }
    if ($q !== '') {
        $invWhere[] = '(hd.so_hoa_don LIKE ? OR nd.ho_ten LIKE ? OR g.ten_goi LIKE ?)';
        $like = '%' . $q . '%';
        array_push($invParams, $like, $like, $like);
    }
    $invCnt = db()->prepare(
        "SELECT COUNT(*)
         FROM hoa_don hd
         JOIN giao_dich gd ON gd.ma_giao_dich = hd.ma_giao_dich
         JOIN dang_ky dk ON dk.ma_dang_ky = gd.ma_dang_ky
         JOIN goi_dich_vu g ON g.ma_goi = dk.ma_goi
         JOIN nguoi_dung nd ON nd.ma_nguoi_dung = gd.ma_nguoi_dung
         WHERE " . implode(' AND ', $invWhere)
    );
    $invCnt->execute($invParams);
    $invPag = paginate_params((int)$invCnt->fetchColumn(), 20);

    $invSql = "SELECT hd.*, gd.ma_giao_dich_ngoai, gd.phuong_thuc, nd.ho_ten, g.ten_goi
               FROM hoa_don hd
               JOIN giao_dich gd ON gd.ma_giao_dich = hd.ma_giao_dich
               JOIN dang_ky dk ON dk.ma_dang_ky = gd.ma_dang_ky
               JOIN goi_dich_vu g ON g.ma_goi = dk.ma_goi
               JOIN nguoi_dung nd ON nd.ma_nguoi_dung = gd.ma_nguoi_dung
               WHERE " . implode(' AND ', $invWhere) . "
               ORDER BY hd.ngay_xuat DESC
               LIMIT {$invPag['limit']} OFFSET {$invPag['offset']}";
    $invStmt = db()->prepare($invSql);
    $invStmt->execute($invParams);
    $invoices = $invStmt->fetchAll();
}

$hasFilter = ($q !== '' || $statusFilter !== '' || ($tab === 'tx' && $typeFilter !== ''));
?>

<div class="tab-bar">
  <a class="tab-btn <?= $tab === 'tx' ? 'active' : '' ?>" href="<?= e(url('admin/transactions.php?tab=tx')) ?>">Giao dịch &amp; Hoàn tiền (<?= $txTotalCount ?>)</a>
  <a class="tab-btn <?= $tab === 'subs' ? 'active' : '' ?>" href="<?= e(url('admin/transactions.php?tab=subs')) ?>">Thuê bao gói dịch vụ (<?= $subsTotalCount ?>)</a>
  <a class="tab-btn <?= $tab === 'invoices' ? 'active' : '' ?>" href="<?= e(url('admin/transactions.php?tab=invoices')) ?>">Hóa đơn điện tử (<?= $invTotalCount ?>)</a>
</div>

<?php if ($tab === 'tx'): ?>
  <section class="panel">
    <div class="table-toolbar">
      <form method="get" class="toolbar-filters">
        <input type="hidden" name="tab" value="tx">
        <div class="search-box">
          <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
          <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm khách hàng, gói, mã giao dịch...">
          <?php if ($q !== ''):
              $clearTxQ = http_build_query(array_filter(['tab' => 'tx', 'type' => $typeFilter ?: null, 'status' => $statusFilter ?: null]));
          ?>
            <a class="search-clear-btn" href="<?= e(url('admin/transactions.php?' . $clearTxQ)) ?>" title="Xóa từ khóa">×</a>
          <?php endif; ?>
        </div>
        <select name="type" class="form-control" style="width:auto;min-width:170px;" onchange="PRISMApp.submitForm(this.form)">
          <option value="">Tất cả loại giao dịch</option>
          <option value="dang_ky_moi" <?= $typeFilter === 'dang_ky_moi' ? 'selected' : '' ?>>Đăng ký mới</option>
          <option value="nang_cap" <?= $typeFilter === 'nang_cap' ? 'selected' : '' ?>>Nâng cấp gói</option>
          <option value="gia_han" <?= $typeFilter === 'gia_han' ? 'selected' : '' ?>>Gia hạn</option>
          <option value="hoan_tien" <?= $typeFilter === 'hoan_tien' ? 'selected' : '' ?>>Hoàn tiền</option>
        </select>
        <select name="status" class="form-control" style="width:auto;min-width:160px;" onchange="PRISMApp.submitForm(this.form)">
          <option value="">Tất cả trạng thái</option>
          <option value="thanh_cong" <?= $statusFilter === 'thanh_cong' ? 'selected' : '' ?>>Thành công</option>
          <option value="that_bai" <?= $statusFilter === 'that_bai' ? 'selected' : '' ?>>Thất bại</option>
          <option value="da_hoan_tien" <?= $statusFilter === 'da_hoan_tien' ? 'selected' : '' ?>>Đã hoàn tiền</option>
        </select>
      </form>
    </div>

    <?php if ($hasFilter): ?>
      <div class="filter-result-bar">
        <span>Đang hiển thị <strong><?= number_format((int)$txPag['total_rows'], 0, ',', '.') ?></strong> giao dịch<?= $q !== '' ? ' cho "' . e($q) . '"' : '' ?></span>
        <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/transactions.php?tab=tx')) ?>">Xóa bộ lọc</a>
      </div>
    <?php endif; ?>

    <div class="table-scroll">
      <?php if (empty($txList)): ?>
        <?= render_empty_state('Không tìm thấy giao dịch nào', 'Hãy thử từ khóa hoặc bộ lọc trạng thái khác.') ?>
      <?php else: ?>
        <table class="light-table">
          <thead>
            <tr>
              <th>ID / Mã ngoài</th>
              <th>Khách hàng</th>
              <th>Gói</th>
              <th>Loại / Phương thức</th>
              <th style="text-align:right;">Số tiền</th>
              <th>Trạng thái</th>
              <th>Thời gian</th>
              <th style="text-align:right;">Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($txList as $t): ?>
              <tr>
                <td>
                  <strong>#<?= (int)$t['ma_giao_dich'] ?></strong>
                  <div style="font-size:11.5px;color:var(--text-secondary);"><?= e($t['ma_giao_dich_ngoai'] ?? '') ?></div>
                  <?php if (!empty($t['ma_giao_dich_goc'])): ?>
                    <div style="font-size:11px;color:var(--warning-text);">Hoàn cho #<?= (int)$t['ma_giao_dich_goc'] ?></div>
                  <?php endif; ?>
                </td>
                <td><strong><?= e($t['ho_ten']) ?></strong><div style="font-size:11.5px;color:var(--text-secondary);"><?= e($t['email']) ?></div></td>
                <td><?= e($t['ten_goi']) ?></td>
                <td>
                  <span class="badge <?= $t['loai_giao_dich'] === 'hoan_tien' ? 'badge-warning' : 'badge-muted' ?>"><?= e(tx_type_label($t['loai_giao_dich'])) ?></span>
                  <div style="font-size:11.5px;color:var(--text-secondary);margin-top:3px;"><?= e(payment_method_label($t['phuong_thuc'], $t['ma_giao_dich_ngoai'] ?? null)) ?></div>
                </td>
                <td class="mono-num" style="text-align:right;font-weight:600;color:<?= $t['loai_giao_dich'] === 'hoan_tien' ? 'var(--danger-text)' : 'var(--text-primary)' ?>;">
                  <?= $t['loai_giao_dich'] === 'hoan_tien' ? '-' : '' ?><?= format_vnd($t['so_tien']) ?>
                </td>
                <td><?= render_status_badge($t['trang_thai']) ?></td>
                <td style="font-size:12.5px;color:var(--text-secondary);"><?= format_datetime($t['thoi_gian']) ?></td>
                <td style="text-align:right;white-space:nowrap;">
                  <?php if (!empty($t['ma_hoa_don'])): ?>
                    <a class="btn btn-outline btn-sm" href="<?= e(url('customer/invoice.php?id=' . (int)$t['ma_hoa_don'])) ?>" target="_blank">Hóa đơn</a>
                  <?php endif; ?>
                  <?php if ($t['trang_thai'] === 'thanh_cong' && $t['loai_giao_dich'] !== 'hoan_tien'): ?>
                    <button type="button" class="btn btn-danger btn-sm" onclick='openRefundModal(<?= (int)$t['ma_giao_dich'] ?>, <?= e(json_encode($t['ho_ten'] . ' — ' . format_vnd($t['so_tien']), JSON_UNESCAPED_UNICODE)) ?>)'>Hoàn tiền</button>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
    <?= render_pagination($txPag, '', 'giao dịch') ?>
  </section>

<?php elseif ($tab === 'subs'): ?>
  <section class="panel">
    <div class="table-toolbar">
      <form method="get" class="toolbar-filters">
        <input type="hidden" name="tab" value="subs">
        <div class="search-box">
          <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
          <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm khách hàng, email, tên gói...">
          <?php if ($q !== ''): ?>
            <a class="search-clear-btn" href="<?= e(url('admin/transactions.php?tab=subs' . ($statusFilter !== '' ? '&status=' . urlencode($statusFilter) : ''))) ?>" title="Xóa từ khóa">×</a>
          <?php endif; ?>
        </div>
        <select name="status" class="form-control" style="width:auto;min-width:165px;" onchange="PRISMApp.submitForm(this.form)">
          <option value="">Tất cả trạng thái</option>
          <option value="dang_hoat_dong" <?= $statusFilter === 'dang_hoat_dong' ? 'selected' : '' ?>>Đang hoạt động</option>
          <option value="sap_het_han" <?= $statusFilter === 'sap_het_han' ? 'selected' : '' ?>>Sắp hết hạn</option>
          <option value="het_han" <?= $statusFilter === 'het_han' ? 'selected' : '' ?>>Đã hết hạn</option>
          <option value="da_huy" <?= $statusFilter === 'da_huy' ? 'selected' : '' ?>>Đã hủy</option>
        </select>
      </form>
    </div>

    <?php if ($hasFilter): ?>
      <div class="filter-result-bar">
        <span>Đang hiển thị <strong><?= count($subsList) ?></strong> bản ghi đăng ký<?= $q !== '' ? ' cho "' . e($q) . '"' : '' ?></span>
        <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/transactions.php?tab=subs')) ?>">Xóa bộ lọc</a>
      </div>
    <?php endif; ?>

    <div class="table-scroll">
      <?php if (empty($subsList)): ?>
        <?= render_empty_state('Không tìm thấy đăng ký thuê bao nào', 'Hãy thử từ khóa hoặc bộ lọc khác.') ?>
      <?php else: ?>
        <table class="light-table">
          <thead><tr><th>#</th><th>Khách hàng</th><th>Gói</th><th>Hiệu lực</th><th>Tự gia hạn</th><th>Giá áp dụng</th><th>Trạng thái</th><th>Ghi chú hủy</th></tr></thead>
          <tbody>
            <?php foreach ($subsList as $s): ?>
              <tr>
                <td>#<?= (int)$s['ma_dang_ky'] ?></td>
                <td><strong><?= e($s['ho_ten']) ?></strong><div style="font-size:11.5px;color:var(--text-secondary);"><?= e($s['email']) ?></div></td>
                <td><strong><?= e($s['ten_goi']) ?></strong></td>
                <td style="font-size:12.5px;white-space:nowrap;"><?= format_date($s['ngay_bat_dau']) ?> → <?= $s['ngay_ket_thuc'] ? format_date($s['ngay_ket_thuc']) : 'Vĩnh viễn' ?></td>
                <td><?= (int)$s['tu_dong_gia_han'] ? '<span class="badge badge-success">Bật</span>' : '<span class="badge badge-muted">Tắt</span>' ?></td>
                <td style="font-weight:700;"><?= format_vnd($s['gia_ap_dung']) ?></td>
                <td><?= render_status_badge($s['trang_thai']) ?></td>
                <td style="font-size:12px;color:var(--text-secondary);"><?= e($s['ly_do_huy'] ?: '—') ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
    <?= render_pagination($subsPag, '', 'đăng ký') ?>
  </section>

<?php else: ?>
  <section class="panel">
    <div class="table-toolbar">
      <form method="get" class="toolbar-filters">
        <input type="hidden" name="tab" value="invoices">
        <div class="search-box">
          <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
          <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm số hóa đơn, khách hàng, gói...">
          <?php if ($q !== ''): ?>
            <a class="search-clear-btn" href="<?= e(url('admin/transactions.php?tab=invoices' . ($statusFilter !== '' ? '&status=' . urlencode($statusFilter) : ''))) ?>" title="Xóa từ khóa">×</a>
          <?php endif; ?>
        </div>
        <select name="status" class="form-control" style="width:auto;min-width:160px;" onchange="PRISMApp.submitForm(this.form)">
          <option value="">Tất cả trạng thái</option>
          <option value="da_xuat" <?= $statusFilter === 'da_xuat' ? 'selected' : '' ?>>Đã xuất</option>
          <option value="da_hoan_tien" <?= $statusFilter === 'da_hoan_tien' ? 'selected' : '' ?>>Đã hoàn tiền</option>
        </select>
      </form>
    </div>

    <?php if ($hasFilter): ?>
      <div class="filter-result-bar">
        <span>Đang hiển thị <strong><?= count($invoices) ?></strong> hóa đơn<?= $q !== '' ? ' cho "' . e($q) . '"' : '' ?></span>
        <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/transactions.php?tab=invoices')) ?>">Xóa bộ lọc</a>
      </div>
    <?php endif; ?>

    <div class="table-scroll">
      <?php if (empty($invoices)): ?>
        <?= render_empty_state('Không tìm thấy hóa đơn nào', 'Hãy thử từ khóa hoặc bộ lọc khác.') ?>
      <?php else: ?>
        <table class="light-table">
          <thead><tr><th>Số hóa đơn</th><th>Khách hàng</th><th>Gói</th><th style="text-align:right;">Trước thuế</th><th style="text-align:right;">VAT</th><th style="text-align:right;">Tổng tiền</th><th>Trạng thái</th><th style="text-align:right;">PDF</th></tr></thead>
          <tbody>
            <?php foreach ($invoices as $inv): ?>
              <tr>
                <td><strong class="mono-meta" style="color:var(--text-primary);"><?= e($inv['so_hoa_don']) ?></strong><div style="font-size:11.5px;color:var(--text-secondary);"><?= format_datetime($inv['ngay_xuat']) ?></div></td>
                <td><?= e($inv['ho_ten']) ?></td>
                <td><?= e($inv['ten_goi']) ?></td>
                <td class="mono-num" style="text-align:right;"><?= format_vnd($inv['tien_truoc_thue']) ?></td>
                <td class="mono-num" style="text-align:right;"><?= format_vnd($inv['tien_thue']) ?></td>
                <td class="mono-num" style="text-align:right;font-weight:600;"><?= format_vnd($inv['tong_tien']) ?></td>
                <td><?= render_status_badge($inv['trang_thai']) ?></td>
                <td style="text-align:right;"><a class="btn btn-outline btn-sm" href="<?= e(url('customer/invoice.php?id=' . (int)$inv['ma_hoa_don'])) ?>" target="_blank">Xem / In PDF</a></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
    <?= render_pagination($invPag, '', 'hóa đơn') ?>
  </section>
<?php endif; ?>

<!-- Refund Modal -->
<div id="refund-modal" class="modal-backdrop" onclick="if(event.target===this)PRISMApp.closeModal('refund-modal')">
  <div class="modal-box" style="max-width:460px;">
    <button type="button" class="modal-close-btn" onclick="PRISMApp.closeModal('refund-modal')"><?= prism_icon('x', 16) ?></button>
    <div class="modal-kicker">Hoàn tiền giao dịch</div>
    <h2 class="modal-title">Xác nhận hoàn tiền</h2>
    <p id="rf-summary" style="font-size:13.5px;color:var(--text-secondary);margin-top:0;"></p>
    <form method="post">
      <input type="hidden" name="action" value="refund">
      <input type="hidden" name="ma_giao_dich" id="rf-tx-id" value="0">
      <div class="form-group">
        <label class="form-label">Lý do hoàn tiền *</label>
        <input type="text" name="ly_do" class="form-control" placeholder="VD: Khách hàng yêu cầu hoàn trong 48h..." required>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn btn-secondary" onclick="PRISMApp.closeModal('refund-modal')">Hủy bỏ</button>
        <button type="submit" class="btn btn-danger">Xác nhận Hoàn tiền</button>
      </div>
    </form>
  </div>
</div>

<script data-pjax-run>
window.openRefundModal = function (id, summary) {
  document.getElementById('rf-tx-id').value = id;
  document.getElementById('rf-summary').textContent = 'Giao dịch #' + id + ' — ' + summary;
  PRISMApp.openModal('refund-modal');
};
</script>

<?php render_admin_footer(); ?>
