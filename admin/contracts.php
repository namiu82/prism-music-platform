<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once PRISM_ROOT . '/includes/layout_admin.php';

$admin = require_role('quan_tri_vien');
$tab = ($_GET['tab'] ?? 'contracts') === 'providers' ? 'providers' : 'contracts';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_contract') {
        $id = (int)($_POST['ma_hop_dong'] ?? 0);
        $providerId = (int)($_POST['ma_nha_cung_cap'] ?? 0);
        $soHd = strtoupper(trim((string)($_POST['so_hop_dong'] ?? '')));
        $donGia = max(0.0, (float)($_POST['don_gia_luot_nghe'] ?? 0));
        $start = trim((string)($_POST['ngay_bat_dau'] ?? ''));
        $end = trim((string)($_POST['ngay_ket_thuc'] ?? ''));
        $status = (string)($_POST['trang_thai'] ?? 'hieu_luc');
        if (!in_array($status, ['hieu_luc', 'het_han', 'cham_dut'], true)) {
            $status = 'hieu_luc';
        }
        $ghiChu = trim((string)($_POST['ghi_chu'] ?? ''));

        if ($providerId <= 0 || $soHd === '' || $start === '' || $end === '' || $donGia <= 0) {
            flash_set('error', 'Vui lòng nhập đầy đủ Nhà cung cấp, Số hợp đồng, Đơn giá (> 0) và Thời hạn hợp đồng.');
        } elseif ($end < $start) {
            flash_set('error', 'Ngày kết thúc phải lớn hơn hoặc bằng ngày bắt đầu.');
        } else {
            try {
                if ($id > 0) {
                    $prevStmt = db()->prepare('SELECT * FROM hop_dong_ban_quyen WHERE ma_hop_dong = ? LIMIT 1');
                    $prevStmt->execute([$id]);
                    $prevContract = $prevStmt->fetch() ?: null;

                    $isRenewed = ($prevContract !== null && $end > (string)$prevContract['ngay_ket_thuc']);
                    if ($isRenewed) {
                        $status = 'hieu_luc';
                    }

                    db()->prepare(
                        'UPDATE hop_dong_ban_quyen
                         SET ma_nha_cung_cap=?, so_hop_dong=?, don_gia_luot_nghe=?, ngay_bat_dau=?, ngay_ket_thuc=?, trang_thai=?, ghi_chu=?
                         WHERE ma_hop_dong=?'
                    )->execute([$providerId, $soHd, $donGia, $start, $end, $status, $ghiChu !== '' ? $ghiChu : null, $id]);

                    if ($isRenewed) {
                        $reqTitles = array_values(array_unique([
                            'Yêu cầu gia hạn hợp đồng ' . $soHd,
                            'Yêu cầu gia hạn hợp đồng ' . (string)$prevContract['so_hop_dong'],
                        ]));
                        $inPh = implode(',', array_fill(0, count($reqTitles), '?'));
                        db()->prepare("UPDATE thong_bao SET da_doc = 1 WHERE tieu_de IN ({$inPh})")
                            ->execute($reqTitles);

                        create_notification(
                            $providerId,
                            'Hợp đồng ' . $soHd . ' đã được gia hạn',
                            'Quản trị viên đã gia hạn hợp đồng ' . $soHd . ' đến ngày ' . format_date($end) . ' với đơn giá ' . format_vnd($donGia) . '/lượt nghe.',
                            'he_thong'
                        );
                        flash_set('success', 'Đã gia hạn hợp đồng ' . $soHd . ' đến ngày ' . format_date($end) . ' và gửi thông báo cho Nhà cung cấp.');
                    } else {
                        create_notification(
                            $providerId,
                            'Cập nhật hợp đồng bản quyền ' . $soHd,
                            'Hợp đồng ' . $soHd . ' đã được cập nhật (Đơn giá: ' . format_vnd($donGia) . '/lượt nghe, hiệu lực: ' . format_date($start) . ' – ' . format_date($end) . ').',
                            'he_thong'
                        );
                        flash_set('success', 'Đã cập nhật hợp đồng ' . $soHd . '.');
                    }
                } else {
                    db()->prepare(
                        'INSERT INTO hop_dong_ban_quyen (ma_nha_cung_cap, so_hop_dong, don_gia_luot_nghe, ngay_bat_dau, ngay_ket_thuc, trang_thai, ghi_chu)
                         VALUES (?, ?, ?, ?, ?, ?, ?)'
                    )->execute([$providerId, $soHd, $donGia, $start, $end, $status, $ghiChu !== '' ? $ghiChu : null]);
                    create_notification(
                        $providerId,
                        'Ký mới hợp đồng bản quyền ' . $soHd,
                        'Hợp đồng bản quyền ' . $soHd . ' với đơn giá ' . format_vnd($donGia) . '/lượt nghe đã có hiệu lực từ ' . format_date($start) . ' đến ' . format_date($end) . '.',
                        'he_thong'
                    );
                    flash_set('success', 'Đã tạo hợp đồng bản quyền mới ' . $soHd . '.');
                }
            } catch (PDOException $e) {
                flash_set('error', 'Số hợp đồng đã tồn tại hoặc dữ liệu không hợp lệ.');
            }
        }
        redirect('admin/contracts.php?tab=contracts');
    } elseif ($action === 'terminate_contract') {
        $id = (int)($_POST['ma_hop_dong'] ?? 0);
        $cStmt = db()->prepare('SELECT * FROM hop_dong_ban_quyen WHERE ma_hop_dong = ?');
        $cStmt->execute([$id]);
        $c = $cStmt->fetch();
        if ($c) {
            db()->prepare("UPDATE hop_dong_ban_quyen SET trang_thai = 'cham_dut' WHERE ma_hop_dong = ?")->execute([$id]);
            create_notification(
                (int)$c['ma_nha_cung_cap'],
                'Chấm dứt hợp đồng bản quyền ' . $c['so_hop_dong'],
                'Hợp đồng bản quyền ' . $c['so_hop_dong'] . ' đã được Quản trị viên chuyển sang trạng thái Chấm dứt.',
                'he_thong'
            );
            flash_set('info', 'Đã chấm dứt hợp đồng ' . $c['so_hop_dong'] . '.');
        }
        redirect('admin/contracts.php?tab=contracts');
    } elseif ($action === 'save_provider') {
        if (!prism_verify_csrf($_POST['csrf_token'] ?? null)) {
            flash_set('error', 'Phiên làm việc không hợp lệ. Vui lòng thử lại.');
            redirect('admin/contracts.php?tab=providers');
        }

        $id = (int)($_POST['ma_nguoi_dung'] ?? 0);
        $hoTen = trim((string)($_POST['ho_ten'] ?? ''));
        $phone = trim((string)($_POST['so_dien_thoai'] ?? ''));

        if ($hoTen === '') {
            flash_set('error', 'Tên đơn vị / Hãng đĩa không được để trống.');
            redirect('admin/contracts.php?tab=providers');
        }

        if ($id > 0) {
            // Strictly allow updating ONLY ho_ten and so_dien_thoai — never touch ten_dang_nhap, email, or mat_khau_bam
            $chkOwn = db()->prepare(
                "SELECT nd.ma_nguoi_dung
                 FROM nguoi_dung nd
                 JOIN vai_tro vt ON vt.ma_vai_tro = nd.ma_vai_tro
                 WHERE nd.ma_nguoi_dung = ? AND vt.ten_vai_tro = 'nha_cung_cap' LIMIT 1"
            );
            $chkOwn->execute([$id]);
            if (!$chkOwn->fetchColumn()) {
                flash_set('error', 'Không tìm thấy tài khoản Nhà cung cấp.');
                redirect('admin/contracts.php?tab=providers');
            }

            db()->prepare('UPDATE nguoi_dung SET ho_ten = ?, so_dien_thoai = ? WHERE ma_nguoi_dung = ?')
                ->execute([$hoTen, $phone !== '' ? $phone : null, $id]);

            flash_set('success', 'Đã cập nhật thông tin Nhà cung cấp "' . $hoTen . '".');
            redirect('admin/contracts.php?tab=providers');
        } else {
            // Create new provider account
            $username = strtolower(trim((string)($_POST['ten_dang_nhap'] ?? '')));
            $email = strtolower(trim((string)($_POST['email'] ?? '')));
            $pwd = (string)($_POST['mat_khau'] ?? '');

            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                flash_set('error', 'Vui lòng nhập Email đối tác hợp lệ.');
                redirect('admin/contracts.php?tab=providers');
            }
            if ($username === '' || !preg_match('/^[a-z0-9._-]{3,60}$/', $username)) {
                flash_set('error', 'Tên đăng nhập phải gồm 3–60 ký tự chữ thường, số, dấu chấm, gạch ngang hoặc gạch dưới.');
                redirect('admin/contracts.php?tab=providers');
            }
            $pwdErr = validate_strong_password($pwd);
            if ($pwdErr !== null) {
                flash_set('error', $pwdErr);
                redirect('admin/contracts.php?tab=providers');
            }

            $dupUser = db()->prepare('SELECT ma_nguoi_dung FROM nguoi_dung WHERE ten_dang_nhap = ? LIMIT 1');
            $dupUser->execute([$username]);
            if ($dupUser->fetchColumn()) {
                flash_set('error', 'Tên đăng nhập "' . $username . '" đã tồn tại trên hệ thống.');
                redirect('admin/contracts.php?tab=providers');
            }
            $dupEmail = db()->prepare('SELECT ma_nguoi_dung FROM nguoi_dung WHERE email = ? LIMIT 1');
            $dupEmail->execute([$email]);
            if ($dupEmail->fetchColumn()) {
                flash_set('error', 'Email "' . $email . '" đã tồn tại trên hệ thống.');
                redirect('admin/contracts.php?tab=providers');
            }

            $providerRoleId = (int)db()->query("SELECT ma_vai_tro FROM vai_tro WHERE ten_vai_tro = 'nha_cung_cap' LIMIT 1")->fetchColumn();
            if ($providerRoleId <= 0) {
                flash_set('error', 'Không tìm thấy vai trò Nhà cung cấp trong hệ thống.');
                redirect('admin/contracts.php?tab=providers');
            }

            db()->prepare(
                "INSERT INTO nguoi_dung (ma_vai_tro, ten_dang_nhap, ho_ten, email, so_dien_thoai, mat_khau_bam, trang_thai)
                 VALUES (?, ?, ?, ?, ?, ?, 'hoat_dong')"
            )->execute([$providerRoleId, $username, $hoTen, $email, $phone !== '' ? $phone : null, password_hash($pwd, PASSWORD_BCRYPT)]);

            $newProvId = (int)db()->lastInsertId();
            create_notification(
                $newProvId,
                'Chào mừng đối tác ' . $hoTen . ' tham gia PRISM Music',
                'Tài khoản Nhà cung cấp của bạn đã được kích hoạt. Bạn có thể đăng tải tác phẩm và theo dõi hợp đồng bản quyền ngay bây giờ.',
                'he_thong'
            );

            flash_set('success', 'Đã tạo tài khoản Nhà cung cấp "' . $hoTen . '". Bạn có thể bấm "Tạo HĐ" để ký hợp đồng ngay.');
            redirect('admin/contracts.php?tab=providers');
        }
    } elseif ($action === 'toggle_provider_lock') {
        if (!prism_verify_csrf($_POST['csrf_token'] ?? null)) {
            flash_set('error', 'Phiên làm việc không hợp lệ. Vui lòng thử lại.');
            redirect('admin/contracts.php?tab=providers');
        }
        $id = (int)($_POST['ma_nguoi_dung'] ?? 0);
        $pStmt = db()->prepare(
            "SELECT nd.ma_nguoi_dung, nd.ho_ten, nd.trang_thai
             FROM nguoi_dung nd
             JOIN vai_tro vt ON vt.ma_vai_tro = nd.ma_vai_tro
             WHERE nd.ma_nguoi_dung = ? AND vt.ten_vai_tro = 'nha_cung_cap' LIMIT 1"
        );
        $pStmt->execute([$id]);
        $provRow = $pStmt->fetch();
        if ($provRow) {
            $next = $provRow['trang_thai'] === 'hoat_dong' ? 'bi_khoa' : 'hoat_dong';
            db()->prepare('UPDATE nguoi_dung SET trang_thai = ? WHERE ma_nguoi_dung = ?')->execute([$next, $id]);
            flash_set(
                $next === 'bi_khoa' ? 'info' : 'success',
                $next === 'bi_khoa'
                    ? 'Đã khóa tài khoản Nhà cung cấp "' . $provRow['ho_ten'] . '".'
                    : 'Đã mở khóa tài khoản Nhà cung cấp "' . $provRow['ho_ten'] . '".'
            );
        }
        redirect('admin/contracts.php?tab=providers');
    }
}

db()->exec("UPDATE hop_dong_ban_quyen SET trang_thai = 'het_han' WHERE trang_thai = 'hieu_luc' AND ngay_ket_thuc < CURDATE()");

$q = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$createForId = (int)($_GET['create_for'] ?? 0);
$openCreateProvider = ($tab === 'providers' && (string)($_GET['action'] ?? '') === 'create');

render_admin_header('Đối tác & Hợp đồng', 'contracts');

// Shared counts for 2 tab labels & combobox
$totalContracts = (int)db()->query('SELECT COUNT(*) FROM hop_dong_ban_quyen')->fetchColumn();
$allProvidersList = db()->query(
    "SELECT nd.ma_nguoi_dung, nd.ho_ten, nd.email, nd.trang_thai
     FROM nguoi_dung nd
     JOIN vai_tro vt ON vt.ma_vai_tro = nd.ma_vai_tro
     WHERE vt.ten_vai_tro = 'nha_cung_cap'
     ORDER BY nd.ho_ten ASC"
)->fetchAll();
$totalProvidersCount = count($allProvidersList);

$nextCode = 'HD-BQ-' . date('Y') . '-' . str_pad((string)($totalContracts + 1), 3, '0', STR_PAD_LEFT);
$csrfToken = prism_csrf_token();

// Prepare Tab 1 data (Contracts)
$activeContracts = 0;
$expiringSoon = 0;
$avgUnitPrice = 0.0;
$pendingRenewalsMap = [];
$pendingRenewalsCount = 0;
$contracts = [];
$pag = paginate_params(0, 15);

if ($tab === 'contracts') {
    $activeContracts = (int)db()->query("SELECT COUNT(*) FROM hop_dong_ban_quyen WHERE trang_thai = 'hieu_luc'")->fetchColumn();
    $expiringSoon = (int)db()->query(
        "SELECT COUNT(*) FROM hop_dong_ban_quyen
         WHERE trang_thai = 'hieu_luc' AND ngay_ket_thuc BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)"
    )->fetchColumn();
    $avgUnitPrice = (float)db()->query("SELECT COALESCE(AVG(don_gia_luot_nghe), 0) FROM hop_dong_ban_quyen WHERE trang_thai = 'hieu_luc'")->fetchColumn();

    $renewalCandidates = db()->query(
        "SELECT ma_hop_dong, ma_nha_cung_cap, so_hop_dong, ngay_ket_thuc, trang_thai
         FROM hop_dong_ban_quyen
         WHERE trang_thai <> 'cham_dut' AND ngay_ket_thuc <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)"
    )->fetchAll();
    foreach ($renewalCandidates as $rc) {
        $pr = prism_get_pending_contract_renewal($rc);
        if ($pr !== null) {
            $pendingRenewalsMap[(int)$rc['ma_hop_dong']] = $pr;
        }
    }
    $pendingRenewalsCount = count($pendingRenewalsMap);

    $where = ['1=1'];
    $params = [];
    if ($q !== '') {
        $where[] = '(hd.so_hop_dong LIKE ? OR nd.ho_ten LIKE ? OR nd.email LIKE ?)';
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like);
    }
    if ($statusFilter !== '' && in_array($statusFilter, ['hieu_luc', 'het_han', 'cham_dut'], true)) {
        $where[] = 'hd.trang_thai = ?';
        $params[] = $statusFilter;
    } else {
        $statusFilter = '';
    }

    $cntStmt = db()->prepare(
        'SELECT COUNT(*)
         FROM hop_dong_ban_quyen hd
         JOIN nguoi_dung nd ON nd.ma_nguoi_dung = hd.ma_nha_cung_cap
         WHERE ' . implode(' AND ', $where)
    );
    $cntStmt->execute($params);
    $totalContractsFiltered = (int)$cntStmt->fetchColumn();
    $pag = paginate_params($totalContractsFiltered, 15);

    $sql = "SELECT hd.*, nd.ho_ten AS ten_ncc, nd.email AS email_ncc,
                   (SELECT COUNT(*) FROM chi_phi_ban_quyen cp WHERE cp.ma_hop_dong = hd.ma_hop_dong AND cp.trang_thai <> 'da_huy') AS so_ky_doi_soat,
                   (SELECT COALESCE(SUM(cp.so_tien_tra), 0) FROM chi_phi_ban_quyen cp WHERE cp.ma_hop_dong = hd.ma_hop_dong AND cp.trang_thai = 'da_thanh_toan') AS tong_da_tra
            FROM hop_dong_ban_quyen hd
            JOIN nguoi_dung nd ON nd.ma_nguoi_dung = hd.ma_nha_cung_cap
            WHERE " . implode(' AND ', $where) . "
            ORDER BY FIELD(hd.trang_thai, 'hieu_luc', 'het_han', 'cham_dut'), hd.ma_hop_dong DESC
            LIMIT {$pag['limit']} OFFSET {$pag['offset']}";
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $contracts = $stmt->fetchAll();
} else {
    // Prepare Tab 2 data (Providers)
    $activeProvidersKpi = (int)db()->query(
        "SELECT COUNT(*) FROM nguoi_dung nd JOIN vai_tro vt ON vt.ma_vai_tro = nd.ma_vai_tro
         WHERE vt.ten_vai_tro = 'nha_cung_cap' AND nd.trang_thai = 'hoat_dong'"
    )->fetchColumn();
    $withActiveContractKpi = (int)db()->query(
        "SELECT COUNT(DISTINCT nd.ma_nguoi_dung)
         FROM nguoi_dung nd
         JOIN vai_tro vt ON vt.ma_vai_tro = nd.ma_vai_tro
         JOIN hop_dong_ban_quyen hd ON hd.ma_nha_cung_cap = nd.ma_nguoi_dung AND hd.trang_thai = 'hieu_luc'
         WHERE vt.ten_vai_tro = 'nha_cung_cap'"
    )->fetchColumn();
    $withoutContractKpi = max(0, $totalProvidersCount - $withActiveContractKpi);

    $pWhere = ["vt.ten_vai_tro = 'nha_cung_cap'"];
    $pParams = [];
    if ($q !== '') {
        $pWhere[] = '(nd.ho_ten LIKE ? OR nd.ten_dang_nhap LIKE ? OR nd.email LIKE ? OR COALESCE(nd.so_dien_thoai, "") LIKE ?)';
        $like = '%' . $q . '%';
        array_push($pParams, $like, $like, $like, $like);
    }
    if ($statusFilter !== '' && in_array($statusFilter, ['hoat_dong', 'bi_khoa'], true)) {
        $pWhere[] = 'nd.trang_thai = ?';
        $pParams[] = $statusFilter;
    } else {
        $statusFilter = '';
    }

    $pCntStmt = db()->prepare(
        'SELECT COUNT(*)
         FROM nguoi_dung nd
         JOIN vai_tro vt ON vt.ma_vai_tro = nd.ma_vai_tro
         WHERE ' . implode(' AND ', $pWhere)
    );
    $pCntStmt->execute($pParams);
    $totalProvidersFiltered = (int)$pCntStmt->fetchColumn();
    $pag = paginate_params($totalProvidersFiltered, 15);

    $pSql = "SELECT nd.ma_nguoi_dung, nd.ten_dang_nhap, nd.ho_ten, nd.email, nd.so_dien_thoai, nd.trang_thai, nd.ngay_tao,
                    (SELECT COUNT(*) FROM nghe_si ns WHERE ns.ma_nguoi_dung = nd.ma_nguoi_dung) AS so_nghe_si,
                    (SELECT COUNT(*) FROM bai_hat bh JOIN nghe_si ns2 ON ns2.ma_nghe_si = bh.ma_nghe_si WHERE ns2.ma_nguoi_dung = nd.ma_nguoi_dung AND bh.trang_thai = 'da_duyet') AS so_bai_da_duyet,
                    (SELECT hd.so_hop_dong FROM hop_dong_ban_quyen hd WHERE hd.ma_nha_cung_cap = nd.ma_nguoi_dung AND hd.trang_thai = 'hieu_luc' ORDER BY hd.ma_hop_dong DESC LIMIT 1) AS active_so_hd,
                    (SELECT hd.don_gia_luot_nghe FROM hop_dong_ban_quyen hd WHERE hd.ma_nha_cung_cap = nd.ma_nguoi_dung AND hd.trang_thai = 'hieu_luc' ORDER BY hd.ma_hop_dong DESC LIMIT 1) AS active_don_gia,
                    (SELECT hd.ngay_ket_thuc FROM hop_dong_ban_quyen hd WHERE hd.ma_nha_cung_cap = nd.ma_nguoi_dung AND hd.trang_thai = 'hieu_luc' ORDER BY hd.ma_hop_dong DESC LIMIT 1) AS active_ngay_ket_thuc,
                    (SELECT COALESCE(SUM(cp.so_tien_tra), 0)
                     FROM chi_phi_ban_quyen cp
                     JOIN hop_dong_ban_quyen hd2 ON hd2.ma_hop_dong = cp.ma_hop_dong
                     WHERE hd2.ma_nha_cung_cap = nd.ma_nguoi_dung AND cp.trang_thai = 'da_thanh_toan') AS tong_da_tra
             FROM nguoi_dung nd
             JOIN vai_tro vt ON vt.ma_vai_tro = nd.ma_vai_tro
             WHERE " . implode(' AND ', $pWhere) . "
             ORDER BY nd.ma_nguoi_dung DESC
             LIMIT {$pag['limit']} OFFSET {$pag['offset']}";
    $pListStmt = db()->prepare($pSql);
    $pListStmt->execute($pParams);
    $providerRows = $pListStmt->fetchAll();
}
?>

<div class="tab-bar">
  <a class="tab-btn <?= $tab === 'contracts' ? 'active' : '' ?>" href="<?= e(url('admin/contracts.php?tab=contracts')) ?>">Hợp đồng bản quyền (<?= $totalContracts ?>)</a>
  <a class="tab-btn <?= $tab === 'providers' ? 'active' : '' ?>" href="<?= e(url('admin/contracts.php?tab=providers')) ?>">Nhà cung cấp (<?= $totalProvidersCount ?>)</a>
</div>

<?php if ($tab === 'contracts'): ?>
  <div class="kpi-grid">
    <div class="kpi-card">
      <div class="kpi-label">Tổng hợp đồng</div>
      <div class="kpi-value"><?= number_format($totalContracts, 0, ',', '.') ?></div>
      <div class="kpi-sub">Toàn bộ hợp đồng bản quyền</div>
    </div>
    <div class="kpi-card">
      <div class="kpi-label">Đang hiệu lực</div>
      <div class="kpi-value"><?= number_format($activeContracts, 0, ',', '.') ?></div>
      <div class="kpi-sub"><span class="kpi-delta-up">↑</span> Đang áp dụng đối soát lượt nghe</div>
    </div>
    <div class="kpi-card">
      <div class="kpi-label">Sắp hết hạn</div>
      <div class="kpi-value"><?= number_format($expiringSoon, 0, ',', '.') ?></div>
      <div class="kpi-sub">
        <span class="<?= ($expiringSoon > 0 || $pendingRenewalsCount > 0) ? 'kpi-delta-warn' : 'kpi-delta-up' ?>">●</span>
        Hết hạn trong 30 ngày tới<?php if ($pendingRenewalsCount > 0): ?> · <strong style="color:var(--accent-ink);"><?= $pendingRenewalsCount ?> yêu cầu gia hạn</strong><?php endif; ?>
      </div>
    </div>
    <div class="kpi-card">
      <div class="kpi-label">Đơn giá TB / lượt nghe</div>
      <div class="kpi-value"><?= format_vnd($avgUnitPrice) ?></div>
      <div class="kpi-sub">Tính trên hợp đồng hiệu lực</div>
    </div>
  </div>

  <section class="panel">
    <div class="table-toolbar">
      <form method="get" action="<?= e(url('admin/contracts.php')) ?>" class="toolbar-filters">
        <input type="hidden" name="tab" value="contracts">
        <div class="search-box">
          <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
          <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm số hợp đồng, nhà cung cấp...">
          <?php if ($q !== ''): ?>
            <a class="search-clear-btn" href="<?= e(url('admin/contracts.php?tab=contracts' . ($statusFilter !== '' ? '&status=' . urlencode($statusFilter) : ''))) ?>" title="Xóa từ khóa">×</a>
          <?php endif; ?>
        </div>
        <select name="status" class="form-control" style="width:auto;min-width:160px;" onchange="PRISMApp.submitForm(this.form)">
          <option value="">Tất cả trạng thái</option>
          <option value="hieu_luc" <?= $statusFilter === 'hieu_luc' ? 'selected' : '' ?>>Hiệu lực</option>
          <option value="het_han" <?= $statusFilter === 'het_han' ? 'selected' : '' ?>>Đã hết hạn</option>
          <option value="cham_dut" <?= $statusFilter === 'cham_dut' ? 'selected' : '' ?>>Chấm dứt</option>
        </select>
      </form>

      <div class="toolbar-actions">
        <a class="btn btn-outline btn-sm" href="<?= e(url('admin/royalties.php')) ?>">Đối soát bản quyền →</a>
        <button type="button" class="btn btn-primary" onclick="openContractDrawer(null)">+ Tạo hợp đồng</button>
      </div>
    </div>

    <?php if ($q !== '' || $statusFilter !== ''): ?>
      <div class="filter-result-bar">
        <span>Đang hiển thị <strong><?= count($contracts) ?></strong> hợp đồng<?= $q !== '' ? ' cho "' . e($q) . '"' : '' ?></span>
        <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/contracts.php?tab=contracts')) ?>">Xóa bộ lọc</a>
      </div>
    <?php endif; ?>

    <div class="table-scroll">
      <?php if (empty($contracts)): ?>
        <?= render_empty_state('Chưa có hợp đồng phù hợp', 'Thử xóa bộ lọc hoặc tạo hợp đồng bản quyền mới với Nhà cung cấp.', '<button type="button" class="btn btn-primary btn-sm" onclick="openContractDrawer(null)">+ Tạo hợp đồng</button>') ?>
      <?php else: ?>
        <table class="light-table">
          <thead>
            <tr>
              <th>Số hợp đồng</th>
              <th>Nhà cung cấp</th>
              <th>Đơn giá / lượt nghe</th>
              <th>Thời hạn hiệu lực</th>
              <th>Đối soát / Đã chi</th>
              <th>Trạng thái</th>
              <th style="text-align:right;">Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($contracts as $c):
                $daysLeft = (int)(new DateTimeImmutable('today'))->diff(new DateTimeImmutable($c['ngay_ket_thuc']))->format('%r%a');
                $isSoon = ($c['trang_thai'] === 'hieu_luc' && $daysLeft >= 0 && $daysLeft <= 30);
                $pendingReq = $pendingRenewalsMap[(int)$c['ma_hop_dong']] ?? null;
                $contractPayload = array_merge($c, ['pending_renewal' => $pendingReq]);
            ?>
              <tr>
                <td>
                  <strong><?= e($c['so_hop_dong']) ?></strong>
                  <?php if (!empty($c['ghi_chu'])): ?>
                    <div style="font-size:12px;color:var(--text-secondary);max-width:260px;"><?= e($c['ghi_chu']) ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <strong><?= e($c['ten_ncc']) ?></strong>
                  <div style="font-size:12px;color:var(--text-secondary);"><?= e($c['email_ncc']) ?></div>
                </td>
                <td class="mono-num" style="font-weight:600;color:var(--accent-ink);"><?= format_vnd($c['don_gia_luot_nghe']) ?></td>
                <td>
                  <div class="mono-num"><?= format_date($c['ngay_bat_dau']) ?> → <?= format_date($c['ngay_ket_thuc']) ?></div>
                  <?php if ($isSoon || $pendingReq !== null): ?>
                    <div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:5px;align-items:center;">
                      <?php if ($isSoon): ?>
                        <span class="badge badge-warning">Còn <?= $daysLeft ?> ngày</span>
                      <?php endif; ?>
                      <?php if ($pendingReq !== null): ?>
                        <span class="badge-renewal-req">Có yêu cầu gia hạn</span>
                      <?php endif; ?>
                    </div>
                  <?php endif; ?>
                </td>
                <td>
                  <div><strong><?= (int)$c['so_ky_doi_soat'] ?></strong> kỳ đối soát</div>
                  <div style="font-size:12px;color:var(--text-secondary);">Đã chi: <?= format_vnd($c['tong_da_tra']) ?></div>
                </td>
                <td><?= render_status_badge($c['trang_thai']) ?></td>
                <td style="text-align:right;white-space:nowrap;">
                  <div class="action-grid action-grid-contracts">
                    <button type="button" class="btn btn-outline btn-sm" onclick='openContractDrawer(<?= e(json_encode($contractPayload, JSON_UNESCAPED_UNICODE)) ?>)'>Sửa / Gia hạn</button>
                    <?php if ($c['trang_thai'] === 'hieu_luc'): ?>
                      <form method="post" data-confirm="Chấm dứt hợp đồng|Xác nhận chấm dứt hợp đồng bản quyền <?= e($c['so_hop_dong']) ?>?|Chấm dứt hợp đồng|danger">
                        <input type="hidden" name="action" value="terminate_contract">
                        <input type="hidden" name="ma_hop_dong" value="<?= (int)$c['ma_hop_dong'] ?>">
                        <button type="submit" class="btn btn-danger btn-sm">Chấm dứt</button>
                      </form>
                    <?php else: ?>
                      <span class="action-slot-empty" aria-hidden="true"></span>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
    <?= render_pagination($pag, '', 'hợp đồng') ?>
  </section>

<?php else: ?>
  <!-- Tab 2: Nhà cung cấp -->
  <div class="kpi-grid">
    <div class="kpi-card">
      <div class="kpi-label">Tổng nhà cung cấp</div>
      <div class="kpi-value"><?= number_format($totalProvidersCount, 0, ',', '.') ?></div>
      <div class="kpi-sub">Đối tác hãng đĩa &amp; phân phối</div>
    </div>
    <div class="kpi-card">
      <div class="kpi-label">Đang hoạt động</div>
      <div class="kpi-value"><?= number_format($activeProvidersKpi, 0, ',', '.') ?></div>
      <div class="kpi-sub"><span class="kpi-delta-up">●</span> Tài khoản đang mở</div>
    </div>
    <div class="kpi-card">
      <div class="kpi-label">Đã có hợp đồng hiệu lực</div>
      <div class="kpi-value"><?= number_format($withActiveContractKpi, 0, ',', '.') ?></div>
      <div class="kpi-sub"><span class="kpi-delta-up">↑</span> Đủ điều kiện đối soát bản quyền</div>
    </div>
    <div class="kpi-card">
      <div class="kpi-label">Chưa có hợp đồng</div>
      <div class="kpi-value"><?= number_format($withoutContractKpi, 0, ',', '.') ?></div>
      <div class="kpi-sub"><span class="<?= $withoutContractKpi > 0 ? 'kpi-delta-warn' : 'kpi-delta-up' ?>">●</span> <?= $withoutContractKpi > 0 ? 'Cần ký hợp đồng bản quyền' : 'Tất cả đối tác đã có HĐ' ?></div>
    </div>
  </div>

  <section class="panel">
    <div class="table-toolbar">
      <form method="get" action="<?= e(url('admin/contracts.php')) ?>" class="toolbar-filters">
        <input type="hidden" name="tab" value="providers">
        <div class="search-box">
          <span class="search-box-icon"><?= prism_icon('search', 15) ?></span>
          <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm tên hãng/đơn vị, username, email, SĐT...">
          <?php if ($q !== ''): ?>
            <a class="search-clear-btn" href="<?= e(url('admin/contracts.php?tab=providers' . ($statusFilter !== '' ? '&status=' . urlencode($statusFilter) : ''))) ?>" title="Xóa từ khóa">×</a>
          <?php endif; ?>
        </div>
        <select name="status" class="form-control" style="width:auto;min-width:160px;" onchange="PRISMApp.submitForm(this.form)">
          <option value="">Tất cả trạng thái</option>
          <option value="hoat_dong" <?= $statusFilter === 'hoat_dong' ? 'selected' : '' ?>>Hoạt động</option>
          <option value="bi_khoa" <?= $statusFilter === 'bi_khoa' ? 'selected' : '' ?>>Đã khóa</option>
        </select>
      </form>

      <div class="toolbar-actions">
        <button type="button" class="btn btn-primary" onclick="openProviderDrawer(null)">+ Tạo Nhà cung cấp</button>
      </div>
    </div>

    <?php if ($q !== '' || $statusFilter !== ''): ?>
      <div class="filter-result-bar">
        <span>Đang hiển thị <strong><?= count($providerRows) ?></strong> nhà cung cấp<?= $q !== '' ? ' cho "' . e($q) . '"' : '' ?></span>
        <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/contracts.php?tab=providers')) ?>">Xóa bộ lọc</a>
      </div>
    <?php endif; ?>

    <div class="table-scroll">
      <?php if (empty($providerRows)): ?>
        <?= render_empty_state('Chưa có Nhà cung cấp phù hợp', 'Thử xóa bộ lọc hoặc tạo tài khoản đối tác Nhà cung cấp mới.', '<button type="button" class="btn btn-primary btn-sm" onclick="openProviderDrawer(null)">+ Tạo Nhà cung cấp</button>') ?>
      <?php else: ?>
        <table class="light-table">
          <thead>
            <tr>
              <th>Nhà cung cấp</th>
              <th>Quy mô danh mục</th>
              <th>Hợp đồng hiện tại</th>
              <th style="text-align:right;">Tổng đã chi trả</th>
              <th>Trạng thái</th>
              <th style="text-align:right;">Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($providerRows as $pr):
                $hasActiveHd = !empty($pr['active_so_hd']);
                $isLocked = ($pr['trang_thai'] === 'bi_khoa');
                $provPayload = [
                    'ma_nguoi_dung' => (int)$pr['ma_nguoi_dung'],
                    'ho_ten' => (string)$pr['ho_ten'],
                    'ten_dang_nhap' => (string)$pr['ten_dang_nhap'],
                    'email' => (string)$pr['email'],
                    'so_dien_thoai' => (string)($pr['so_dien_thoai'] ?? ''),
                ];
            ?>
              <tr>
                <td>
                  <strong><?= e($pr['ho_ten']) ?></strong>
                  <div style="font-size:12px;color:var(--text-secondary);">
                    <span class="mono-meta">@<?= e($pr['ten_dang_nhap']) ?></span> · <?= e($pr['email']) ?>
                  </div>
                  <?php if (!empty($pr['so_dien_thoai'])): ?>
                    <div class="mono-meta" style="font-size:11.5px;margin-top:2px;"><?= e($pr['so_dien_thoai']) ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <div><strong class="mono-num"><?= number_format((int)$pr['so_nghe_si'], 0, ',', '.') ?></strong> nghệ sĩ</div>
                  <div style="font-size:12px;color:var(--text-secondary);"><span class="mono-num"><?= number_format((int)$pr['so_bai_da_duyet'], 0, ',', '.') ?></span> bài hát đã duyệt</div>
                </td>
                <td>
                  <?php if ($hasActiveHd): ?>
                    <div class="mono-num" style="font-weight:600;color:var(--text-primary);">
                      <?= e($pr['active_so_hd']) ?> · <span style="color:var(--accent-ink);"><?= format_vnd($pr['active_don_gia']) ?>/lượt</span>
                    </div>
                    <div class="mono-meta" style="font-size:11.5px;margin-top:2px;">Hạn: <?= format_date($pr['active_ngay_ket_thuc']) ?></div>
                  <?php else: ?>
                    <span class="badge badge-warning">Chưa có hợp đồng</span>
                  <?php endif; ?>
                </td>
                <td class="mono-num" style="text-align:right;font-weight:600;"><?= format_vnd($pr['tong_da_tra']) ?></td>
                <td><?= render_status_badge($pr['trang_thai']) ?></td>
                <td style="text-align:right;white-space:nowrap;">
                  <div class="action-flex-providers">
                    <?php if (!$hasActiveHd): ?>
                      <a class="btn btn-primary btn-sm" href="<?= e(url('admin/contracts.php?tab=contracts&create_for=' . (int)$pr['ma_nguoi_dung'])) ?>">Tạo HĐ</a>
                    <?php endif; ?>
                    <button type="button" class="btn btn-outline btn-sm btn-prov-edit" onclick='openProviderDrawer(<?= e(json_encode($provPayload, JSON_UNESCAPED_UNICODE)) ?>)'>Sửa</button>
                    <form method="post" action="<?= e(url('admin/contracts.php?tab=providers')) ?>" style="display:inline-flex;" data-confirm="<?= $isLocked ? 'Mở khóa tài khoản đối tác|Xác nhận mở khóa đăng nhập cho Nhà cung cấp ' . e($pr['ho_ten']) . '?|Mở khóa|primary' : 'Khóa tài khoản đối tác|Xác nhận khóa tài khoản Nhà cung cấp ' . e($pr['ho_ten']) . '? Đối tác sẽ không thể đăng nhập cho tới khi được mở khóa.|Khóa tài khoản|danger' ?>">
                      <input type="hidden" name="action" value="toggle_provider_lock">
                      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                      <input type="hidden" name="ma_nguoi_dung" value="<?= (int)$pr['ma_nguoi_dung'] ?>">
                      <button type="submit" class="btn <?= $isLocked ? 'btn-outline' : 'btn-danger' ?> btn-sm btn-prov-lock"><?= $isLocked ? 'Mở khóa' : 'Khóa' ?></button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
    <?= render_pagination($pag, '', 'nhà cung cấp') ?>
  </section>
<?php endif; ?>

<!-- Slide-Over Drawer: Tạo / Sửa Hợp đồng -->
<div id="contract-drawer" class="drawer-backdrop" onclick="if(event.target===this)PRISMApp.closeDrawer('contract-drawer')">
  <form method="post" action="<?= e(url('admin/contracts.php?tab=contracts')) ?>" class="drawer-panel">
    <input type="hidden" name="action" value="save_contract">
    <input type="hidden" name="ma_hop_dong" id="cm-id" value="0">

    <div class="drawer-header">
      <div>
        <div id="cm-kicker" class="modal-kicker">Hợp đồng bản quyền</div>
        <h2 id="cm-title" class="modal-title" style="margin:0;">Tạo hợp đồng mới</h2>
      </div>
      <button type="button" class="modal-close-btn" style="position:static;" onclick="PRISMApp.closeDrawer('contract-drawer')"><?= prism_icon('x', 16) ?></button>
    </div>

    <div class="drawer-body">
      <div id="cm-renewal-proposal" class="renewal-proposal-card" style="display:none;">
        <div class="renewal-proposal-head">
          <span class="renewal-proposal-title">Yêu cầu gia hạn từ Nhà cung cấp</span>
          <span id="cm-rp-date" class="mono-meta">—</span>
        </div>
        <div class="renewal-proposal-meta">
          <span>Thời hạn đề xuất: <strong id="cm-rp-months" class="mono-num" style="color:var(--accent-ink);">12 tháng</strong></span>
        </div>
        <div class="renewal-proposal-note">
          <strong>Ghi chú NCC:</strong> <span id="cm-rp-note">—</span>
        </div>
      </div>

      <div class="form-row-2">
        <div class="form-group">
          <label class="form-label">Số hợp đồng *</label>
          <input type="text" name="so_hop_dong" id="cm-so" class="form-control" value="<?= e($nextCode) ?>" required>
        </div>
        <div class="form-group">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:6px;">
            <label class="form-label" style="margin:0;">Nhà cung cấp *</label>
            <a href="<?= e(url('admin/contracts.php?tab=providers&action=create')) ?>" style="font-size:12px;font-weight:600;color:var(--accent-ink);">+ Tạo NCC mới</a>
          </div>
          <div id="cb-adm-contract-provider" class="prism-combobox">
            <input type="hidden" name="ma_nha_cung_cap" id="cm-ncc" value="">
            <div class="prism-combobox-input-wrap">
              <input type="text" class="form-control prism-combobox-input" placeholder="Gõ tên hoặc email nhà cung cấp..." autocomplete="off">
              <button type="button" class="prism-combobox-clear" title="Xóa chọn" aria-label="Xóa chọn">✕</button>
            </div>
            <div class="prism-combobox-dropdown" role="listbox"></div>
          </div>
        </div>
      </div>

      <div class="form-row-2">
        <div class="form-group">
          <label class="form-label">Đơn giá / lượt nghe (VND) *</label>
          <input type="number" name="don_gia_luot_nghe" id="cm-dongia" class="form-control" min="1" step="1" value="150" required>
        </div>
        <div class="form-group">
          <label class="form-label">Trạng thái hợp đồng</label>
          <select name="trang_thai" id="cm-status" class="form-control">
            <option value="hieu_luc">Hiệu lực</option>
            <option value="het_han">Đã hết hạn</option>
            <option value="cham_dut">Chấm dứt</option>
          </select>
        </div>
      </div>

      <div class="form-row-2">
        <div class="form-group">
          <label class="form-label">Ngày bắt đầu *</label>
          <input type="date" name="ngay_bat_dau" id="cm-start" class="form-control" value="<?= date('Y-m-d') ?>" required>
        </div>
        <div class="form-group">
          <label class="form-label">Ngày kết thúc *</label>
          <input type="date" name="ngay_ket_thuc" id="cm-end" class="form-control" value="<?= date('Y-m-d', strtotime('+1 year')) ?>" required>
          <div class="quick-extend-row">
            <button type="button" class="quick-extend-btn" onclick="quickExtendContract(6)">+6 tháng</button>
            <button type="button" class="quick-extend-btn" onclick="quickExtendContract(12)">+1 năm</button>
            <button type="button" class="quick-extend-btn" onclick="quickExtendContract(24)">+2 năm</button>
          </div>
        </div>
      </div>

      <div class="form-group">
        <label class="form-label">Ghi chú điều khoản</label>
        <textarea name="ghi_chu" id="cm-note" class="form-control" rows="3" placeholder="Điều khoản bản quyền, lịch đối soát định kỳ..."></textarea>
      </div>
    </div>

    <div class="drawer-footer">
      <button type="button" class="btn btn-secondary" onclick="PRISMApp.closeDrawer('contract-drawer')">Hủy</button>
      <button type="submit" class="btn btn-primary">Lưu hợp đồng</button>
    </div>
  </form>
</div>

<!-- Slide-Over Drawer: Tạo / Sửa Nhà cung cấp -->
<div id="provider-drawer" class="drawer-backdrop" onclick="if(event.target===this)PRISMApp.closeDrawer('provider-drawer')">
  <form id="adm-provider-form" method="post" action="<?= e(url('admin/contracts.php?tab=providers')) ?>" class="drawer-panel">
    <input type="hidden" name="action" value="save_provider">
    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
    <input type="hidden" name="ma_nguoi_dung" id="pm-ncc-id" value="0">

    <div class="drawer-header">
      <div>
        <div id="pm-ncc-kicker" class="modal-kicker">Đối tác Nhà cung cấp</div>
        <h2 id="pm-ncc-title" class="modal-title" style="margin:0;">Tạo Nhà cung cấp mới</h2>
      </div>
      <button type="button" class="modal-close-btn" style="position:static;" onclick="PRISMApp.closeDrawer('provider-drawer')"><?= prism_icon('x', 16) ?></button>
    </div>

    <div class="drawer-body">
      <div class="form-group">
        <label class="form-label" for="pm-ncc-name">Tên đơn vị / Hãng đĩa *</label>
        <input type="text" name="ho_ten" id="pm-ncc-name" class="form-control" placeholder="VD: Universal Music Vietnam" required>
      </div>
      <div class="form-row-2">
        <div class="form-group">
          <label class="form-label" for="pm-ncc-user">Tên đăng nhập *</label>
          <input type="text" name="ten_dang_nhap" id="pm-ncc-user" class="form-control" placeholder="vd: universal_vn" pattern="[a-zA-Z0-9._-]{3,60}" autocomplete="off" required>
        </div>
        <div class="form-group">
          <label class="form-label" for="pm-ncc-phone">Số điện thoại</label>
          <input type="text" name="so_dien_thoai" id="pm-ncc-phone" class="form-control" placeholder="0901234567" autocomplete="tel">
        </div>
      </div>
      <div class="form-group">
        <label class="form-label" for="pm-ncc-email">Email đối tác *</label>
        <input type="email" name="email" id="pm-ncc-email" class="form-control" placeholder="partner@company.vn" autocomplete="off" required>
      </div>
      <div class="form-group" id="pm-ncc-pwd-group">
        <label class="form-label" for="pm-ncc-pwd">Mật khẩu khởi tạo *</label>
        <?= render_password_input('mat_khau', [
            'id' => 'pm-ncc-pwd',
            'autocomplete' => 'new-password',
            'minlength' => 8,
            'pattern' => '(?=.*[A-Za-z])(?=.*\d).{8,}',
            'title' => 'Mật khẩu phải có tối thiểu 8 ký tự, gồm cả chữ cái và chữ số.',
            'placeholder' => 'Tối thiểu 8 ký tự, gồm cả chữ và số',
            'required' => true,
        ]) ?>
      </div>
    </div>

    <div class="drawer-footer">
      <button type="button" class="btn btn-secondary" onclick="PRISMApp.closeDrawer('provider-drawer')">Hủy</button>
      <button type="submit" class="btn btn-primary" id="pm-ncc-submit">Tạo Nhà cung cấp</button>
    </div>
  </form>
</div>

<?php
$contractProviderCombo = array_map(static fn(array $pr): array => [
    'value' => (string)$pr['ma_nguoi_dung'],
    'label' => (string)$pr['ho_ten'],
    'sub' => (string)$pr['email'],
    'thumb' => '',
    'circle' => true,
], $allProvidersList);
?>
<script data-pjax-run>
(function () {
  const defaultNextCode = <?= json_encode($nextCode) ?>;
  const PROVIDER_ITEMS = <?= json_encode($contractProviderCombo, JSON_UNESCAPED_UNICODE) ?>;
  const TODAY_YMD = <?= json_encode(date('Y-m-d')) ?>;
  const NEXT_YEAR_YMD = <?= json_encode(date('Y-m-d', strtotime('+1 year'))) ?>;
  const CREATE_FOR_ID = <?= (int)$createForId ?>;
  const OPEN_CREATE_PROVIDER = <?= $openCreateProvider ? 'true' : 'false' ?>;
  let drawerBaseEndYmd = TODAY_YMD;

  function addMonthsYmd(ymd, months) {
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(ymd || ''));
    if (!m) return ymd;
    const origY = parseInt(m[1], 10);
    const origM = parseInt(m[2], 10) - 1;
    const origD = parseInt(m[3], 10);
    const totalM = origM + months;
    const targetY = origY + Math.floor(totalM / 12);
    const targetM = ((totalM % 12) + 12) % 12;
    const maxDay = new Date(targetY, targetM + 1, 0).getDate();
    const targetD = Math.min(origD, maxDay);
    const pad = (n) => (n < 10 ? '0' + n : String(n));
    return targetY + '-' + pad(targetM + 1) + '-' + pad(targetD);
  }

  function initContractsPage() {
    if (!window.PRISMApp) return;
    const provCb = PRISMApp.mountCombobox({
      root: 'cb-adm-contract-provider',
      items: PROVIDER_ITEMS,
      allowEmpty: false,
    });

    window.quickExtendContract = function (months) {
      const endInput = document.getElementById('cm-end');
      const statusSel = document.getElementById('cm-status');
      if (!endInput) return;
      const base = (drawerBaseEndYmd && drawerBaseEndYmd > TODAY_YMD) ? drawerBaseEndYmd : TODAY_YMD;
      endInput.value = addMonthsYmd(base, Number(months) || 12);
      if (statusSel) statusSel.value = 'hieu_luc';
    };

    window.openContractDrawer = function (c, preselectProviderId) {
      const rpBox = document.getElementById('cm-renewal-proposal');
      const rpMonths = document.getElementById('cm-rp-months');
      const rpDate = document.getElementById('cm-rp-date');
      const rpNote = document.getElementById('cm-rp-note');

      if (!c) {
        drawerBaseEndYmd = TODAY_YMD;
        document.getElementById('cm-kicker').textContent = 'Tạo mới';
        document.getElementById('cm-title').textContent = 'Tạo hợp đồng bản quyền mới';
        document.getElementById('cm-id').value = '0';
        document.getElementById('cm-so').value = defaultNextCode;
        document.getElementById('cm-dongia').value = '150';
        document.getElementById('cm-status').value = 'hieu_luc';
        document.getElementById('cm-start').value = TODAY_YMD;
        document.getElementById('cm-end').value = NEXT_YEAR_YMD;
        document.getElementById('cm-note').value = '';
        if (rpBox) rpBox.style.display = 'none';
        const targetUid = preselectProviderId ? String(preselectProviderId) : (PROVIDER_ITEMS.length > 0 ? PROVIDER_ITEMS[0].value : '');
        if (provCb && targetUid) provCb.setValue(targetUid, true);
      } else {
        drawerBaseEndYmd = c.ngay_ket_thuc || TODAY_YMD;
        document.getElementById('cm-kicker').textContent = 'Chỉnh sửa / Gia hạn';
        document.getElementById('cm-title').textContent = 'Cập nhật ' + c.so_hop_dong;
        document.getElementById('cm-id').value = c.ma_hop_dong;
        document.getElementById('cm-so').value = c.so_hop_dong;
        if (provCb) provCb.setValue(String(c.ma_nha_cung_cap), true);
        document.getElementById('cm-dongia').value = Math.round(Number(c.don_gia_luot_nghe));
        document.getElementById('cm-status').value = c.trang_thai;
        document.getElementById('cm-start').value = c.ngay_bat_dau;
        document.getElementById('cm-end').value = c.ngay_ket_thuc;
        document.getElementById('cm-note').value = c.ghi_chu || '';

        if (rpBox) {
          if (c.pending_renewal) {
            rpBox.style.display = '';
            if (rpMonths) rpMonths.textContent = (c.pending_renewal.months || 12) + ' tháng';
            if (rpDate) rpDate.textContent = 'Gửi lúc ' + (c.pending_renewal.created_at_fmt || '—');
            if (rpNote) rpNote.textContent = c.pending_renewal.note || 'Giữ nguyên điều khoản hiện tại';
          } else {
            rpBox.style.display = 'none';
          }
        }
      }
      PRISMApp.openDrawer('contract-drawer');
    };

    window.openProviderDrawer = function (pr) {
      const elId = document.getElementById('pm-ncc-id');
      const elName = document.getElementById('pm-ncc-name');
      const elUser = document.getElementById('pm-ncc-user');
      const elEmail = document.getElementById('pm-ncc-email');
      const elPhone = document.getElementById('pm-ncc-phone');
      const elPwd = document.getElementById('pm-ncc-pwd');
      const elPwdGroup = document.getElementById('pm-ncc-pwd-group');
      const elSubmit = document.getElementById('pm-ncc-submit');

      if (!pr) {
        document.getElementById('pm-ncc-kicker').textContent = 'Tạo mới đối tác';
        document.getElementById('pm-ncc-title').textContent = 'Tạo Nhà cung cấp mới';
        if (elId) elId.value = '0';
        if (elName) elName.value = '';
        if (elUser) { elUser.value = ''; elUser.readOnly = false; elUser.disabled = false; elUser.required = true; }
        if (elEmail) { elEmail.value = ''; elEmail.readOnly = false; elEmail.disabled = false; elEmail.required = true; }
        if (elPhone) elPhone.value = '';
        if (elPwdGroup) elPwdGroup.style.display = '';
        if (elPwd) { elPwd.value = ''; elPwd.disabled = false; elPwd.required = true; }
        if (elSubmit) elSubmit.textContent = 'Tạo Nhà cung cấp';
      } else {
        document.getElementById('pm-ncc-kicker').textContent = 'Chỉnh sửa đối tác';
        document.getElementById('pm-ncc-title').textContent = 'Cập nhật: ' + pr.ho_ten;
        if (elId) elId.value = String(pr.ma_nguoi_dung);
        if (elName) elName.value = pr.ho_ten || '';
        if (elUser) { elUser.value = pr.ten_dang_nhap || ''; elUser.readOnly = true; elUser.disabled = true; elUser.required = false; }
        if (elEmail) { elEmail.value = pr.email || ''; elEmail.readOnly = true; elEmail.disabled = true; elEmail.required = false; }
        if (elPhone) elPhone.value = pr.so_dien_thoai || '';
        if (elPwdGroup) elPwdGroup.style.display = 'none';
        if (elPwd) { elPwd.value = ''; elPwd.disabled = true; elPwd.required = false; }
        if (elSubmit) elSubmit.textContent = 'Lưu thay đổi';
      }
      PRISMApp.openDrawer('provider-drawer');
    };

    if (CREATE_FOR_ID > 0) {
      window.openContractDrawer(null, CREATE_FOR_ID);
    } else if (OPEN_CREATE_PROVIDER) {
      window.openProviderDrawer(null);
    }
  }

  if (window.PRISMApp) initContractsPage();
  else document.addEventListener('DOMContentLoaded', initContractsPage, { once: true });
})();
</script>

<?php render_admin_footer(); ?>
