<?php
declare(strict_types=1);

function e(?string $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function url(string $path = ''): string
{
    $clean = ltrim($path, '/');
    return PRISM_BASE_URL . ($clean !== '' ? '/' . $clean : '');
}

function asset_url(?string $path, string $fallback = 'assets/images/covers/cover_01.svg'): string
{
    $p = trim((string)($path ?? ''));
    if ($p === '') {
        $p = $fallback;
    }
    if (str_starts_with($p, 'http://') || str_starts_with($p, 'https://')) {
        return $p;
    }
    return url($p);
}

/**
 * Resolves a track audio path and automatically prefers an .mp3 override
 * if the user drops a matching real .mp3 file alongside a generated .wav file.
 */
function audio_url(?string $path, string $fallback = 'assets/audio/song_01.wav'): string
{
    $p = trim((string)($path ?? ''));
    if ($p === '') {
        $p = $fallback;
    }
    if (str_starts_with($p, 'http://') || str_starts_with($p, 'https://')) {
        return $p;
    }
    if (str_ends_with(strtolower($p), '.wav')) {
        $mp3Candidate = substr($p, 0, -4) . '.mp3';
        if (is_file(PRISM_ROOT . '/' . ltrim($mp3Candidate, '/'))) {
            return url($mp3Candidate);
        }
    }
    return url($p);
}

function format_vnd(float|int|string $amount): string
{
    $val = (float)$amount;
    return number_format($val, 0, ',', '.') . 'đ';
}

function format_short_number(int|float $num): string
{
    if ($num >= 1000000) {
        return rtrim(rtrim(number_format($num / 1000000, 2, ',', '.'), '0'), ',') . 'M';
    }
    if ($num >= 1000) {
        return rtrim(rtrim(number_format($num / 1000, 1, ',', '.'), '0'), ',') . 'K';
    }
    return number_format((float)$num, 0, ',', '.');
}

function format_duration(int $seconds): string
{
    $mins = intdiv(max(0, $seconds), 60);
    $secs = max(0, $seconds) % 60;
    return sprintf('%d:%02d', $mins, $secs);
}

function format_date(?string $date): string
{
    if (!$date) {
        return '—';
    }
    $ts = strtotime($date);
    return $ts ? date('d/m/Y', $ts) : $date;
}

function format_datetime(?string $dt): string
{
    if (!$dt) {
        return '—';
    }
    $ts = strtotime($dt);
    return $ts ? date('d/m/Y H:i', $ts) : $dt;
}

function user_initials(string $fullName, ?string $role = null): string
{
    $trimmed = trim($fullName);
    if (
        $role === 'quan_tri_vien'
        || mb_stripos($trimmed, 'quản trị') !== false
        || mb_stripos($trimmed, 'admin') !== false
    ) {
        return 'QT';
    }
    $parts = preg_split('/\s+/u', $trimmed) ?: [];
    if (count($parts) >= 2) {
        $first = mb_substr($parts[count($parts) - 2], 0, 1, 'UTF-8');
        $last = mb_substr($parts[count($parts) - 1], 0, 1, 'UTF-8');
        return mb_strtoupper($first . $last, 'UTF-8');
    }
    return mb_strtoupper(mb_substr($trimmed, 0, 2, 'UTF-8'), 'UTF-8') ?: 'PR';
}

function prism_logo_svg(?bool $lightWordmark = null): string
{
    $textColor = $lightWordmark === null ? 'var(--text-primary)' : ($lightWordmark ? '#EDEDED' : '#171717');
    return '<span class="prism-brand" style="display:inline-flex;align-items:center;gap:10px;text-decoration:none;">'
        . '<svg width="26" height="26" viewBox="0 0 36 36" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">'
        . '<path d="M5.5 7.5C4.6 5.9 6.0 4.0 7.8 4.4L30.8 9.2C32.7 9.6 33.4 12.0 32.1 13.4L17.4 30.8C16.2 32.2 13.9 31.9 13.1 30.2L5.5 7.5Z" fill="#B8FF00"/>'
        . '<path d="M16.2 21.8V13.4L23.2 12.0V19.6" stroke="#0F0F10" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>'
        . '<circle cx="14.3" cy="22.1" r="2.1" fill="#0F0F10"/>'
        . '<circle cx="21.3" cy="19.9" r="2.1" fill="#0F0F10"/>'
        . '</svg>'
        . '<span style="font-family:var(--font-sans);font-weight:600;font-size:17px;letter-spacing:0.08em;color:' . $textColor . ';line-height:1;">PRISM</span>'
        . '</span>';
}

function prism_fonts_head_links(): string
{
    return '<link rel="preconnect" href="https://fonts.googleapis.com">'
        . '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
        . '<link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">';
}

/**
 * Unified Lucide-style line icon helper (stroke 1.5, currentColor).
 */
function prism_icon(string $name, int $size = 16): string
{
    $paths = match ($name) {
        'compass' => '<circle cx="12" cy="12" r="10"/><polygon points="16.24 7.76 14.12 14.12 7.76 16.24 9.88 9.88 16.24 7.76"/>',
        'library' => '<path d="m16 6 4 14"/><path d="M12 6v14"/><path d="M8 8v12"/><path d="M4 4v16"/>',
        'sparkles', 'layers' => '<polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/>',
        'credit-card' => '<rect width="20" height="14" x="2" y="5" rx="2"/><line x1="2" x2="22" y1="10" y2="10"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
        'layout-grid' => '<rect width="7" height="7" x="3" y="3" rx="1"/><rect width="7" height="7" x="14" y="3" rx="1"/><rect width="7" height="7" x="14" y="14" rx="1"/><rect width="7" height="7" x="3" y="14" rx="1"/>',
        'users' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'graduation-cap' => '<path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/>',
        'music' => '<path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/>',
        'file-text' => '<path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/><polyline points="14 2 14 8 20 8"/><line x1="16" x2="8" y1="13" y2="13"/><line x1="16" x2="8" y1="17" y2="17"/>',
        'receipt' => '<path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1-2 1Z"/><path d="M16 8H8"/><path d="M16 12H8"/><path d="M12 16H8"/>',
        'bar-chart' => '<line x1="12" x2="12" y1="20" y2="10"/><line x1="18" x2="18" y1="20" y2="4"/><line x1="6" x2="6" y1="20" y2="16"/>',
        'bell' => '<path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/>',
        'search' => '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
        'menu' => '<line x1="4" x2="20" y1="12" y2="12"/><line x1="4" x2="20" y1="6" y2="6"/><line x1="4" x2="20" y1="18" y2="18"/>',
        'x' => '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
        'plus' => '<path d="M5 12h14"/><path d="M12 5v14"/>',
        'check' => '<polyline points="20 6 9 17 4 12"/>',
        'edit' => '<path d="M17 3a2.85 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/>',
        'skip-back' => '<polygon points="19 20 9 12 19 4 19 20"/><line x1="5" x2="5" y1="19" y2="5"/>',
        'skip-forward' => '<polygon points="5 4 15 12 5 20 5 4"/><line x1="19" x2="19" y1="5" y2="19"/>',
        'volume-2' => '<polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07"/><path d="M19.07 4.93a10 10 0 0 1 0 14.14"/>',
        'volume-1' => '<polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07"/>',
        'volume-x' => '<polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><line x1="22" x2="16" y1="9" y2="15"/><line x1="16" x2="22" y1="9" y2="15"/>',
        'shuffle' => '<polyline points="16 3 21 3 21 8"/><line x1="4" x2="21" y1="20" y2="3"/><polyline points="21 16 21 21 16 21"/><line x1="15" x2="21" y1="15" y2="21"/><line x1="4" x2="9" y1="4" y2="9"/>',
        'repeat' => '<polyline points="17 1 21 5 17 9"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><polyline points="7 23 3 19 7 15"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/>',
        'heart' => '<path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/>',
        'list-music' => '<path d="M21 15V6"/><path d="M18.5 18a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5Z"/><path d="M12 12H3"/><path d="M16 6H3"/><path d="M12 18H3"/>',
        'mic' => '<circle cx="16.5" cy="7.5" r="4.4"/><path d="M13.4 4.4 19.6 10.6"/><path d="M12.7 9.7 4.6 17.1a1.65 1.65 0 0 0 2.3 2.3l7.4-8.1"/>',
        'user-check' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/>',
        'history' => '<path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l4 2"/>',
        'home' => '<path d="m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>',
        'calendar' => '<rect width="18" height="18" x="3" y="4" rx="2" ry="2"/><line x1="16" x2="16" y1="2" y2="6"/><line x1="8" x2="8" y1="2" y2="6"/><line x1="3" x2="21" y1="10" y2="10"/>',
        'flame' => '<path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.153.433-2.294 1-3a2.5 2.5 0 0 0 2.5 2.5z"/>',
        'list-plus' => '<path d="M11 12H3"/><path d="M16 6H3"/><path d="M16 18H3"/><path d="M18 9v6"/><path d="M21 12h-6"/>',
        'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/>',
        'lock' => '<rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
        'image' => '<rect width="18" height="18" x="3" y="3" rx="2" ry="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"/>',
        'id-card' => '<rect width="20" height="14" x="2" y="5" rx="2"/><circle cx="8" cy="12" r="2"/><path d="M14 10h4"/><path d="M14 14h4"/>',
        'user' => '<path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
        'disc' => '<circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="2"/>',
        'play' => '<polygon points="6 3 20 12 6 21 6 3"/>',
        'arrow-right' => '<path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>',
        'trash' => '<path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/><line x1="10" x2="10" y1="11" y2="17"/><line x1="14" x2="14" y1="11" y2="17"/>',
        'eye' => '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/>',
        'eye-off' => '<path d="M9.88 9.88a3 3 0 1 0 4.24 4.24"/><path d="M10.73 5.08A10.43 10.43 0 0 1 12 5c6.5 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68"/><path d="M6.61 6.61A13.526 13.526 0 0 0 2 12s3.5 7 10 7a9.74 9.74 0 0 0 5.39-1.61"/><line x1="2" x2="22" y1="2" y2="22"/>',
        'copy' => '<rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>',
        'palette' => '<circle cx="13.5" cy="6.5" r=".5" fill="currentColor"/><circle cx="17.5" cy="10.5" r=".5" fill="currentColor"/><circle cx="8.5" cy="7.5" r=".5" fill="currentColor"/><circle cx="6.5" cy="12.5" r=".5" fill="currentColor"/><path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10c.926 0 1.648-.746 1.648-1.688 0-.437-.18-.835-.437-1.125-.29-.289-.438-.652-.438-1.125a1.64 1.64 0 0 1 1.668-1.668h1.996c3.051 0 5.555-2.503 5.555-5.554C21.965 6.012 17.461 2 12 2z"/>',
        default => '<circle cx="12" cy="12" r="9"/>',
    };
    return '<svg class="prism-icon" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths . '</svg>';
}

function prism_theme_head_script(string $defaultTheme = 'dark', ?int $userId = null): string
{
    $def = $defaultTheme === 'light' ? 'light' : 'dark';
    $uid = ($userId !== null && $userId > 0) ? $userId : 0;
    $key = $uid > 0 ? 'prism_theme_u_' . $uid : 'prism_theme';
    $uidAttr = $uid > 0 ? 'document.documentElement.setAttribute("data-user-id","' . $uid . '");' : '';
    return '<script>(function(){try{' . $uidAttr . 'var t=localStorage.getItem("' . $key . '");if(t!=="light"&&t!=="dark"){t="' . $def . '";}document.documentElement.setAttribute("data-theme",t);}catch(e){document.documentElement.setAttribute("data-theme","' . $def . '");}})();</script>';
}

function render_theme_toggle_btn(): string
{
    return '<button type="button" class="icon-btn" data-theme-toggle title="Chuyển chế độ Sáng / Tối" aria-label="Chuyển chế độ Sáng / Tối">'
        . '<span class="icon-sun" style="display:none;"><svg class="prism-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg></span>'
        . '<span class="icon-moon" style="display:none;"><svg class="prism-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg></span>'
        . '</button>';
}

function render_status_badge(string $status): string
{
    return '<span class="badge ' . status_class($status) . '">' . e(status_label($status)) . '</span>';
}

function render_mini_audio_player(?string $audioPath, int $durationSec = 0): string
{
    $src = e(audio_url($audioPath));
    $dur = $durationSec > 0 ? format_duration($durationSec) : '0:00';
    return '<div class="mini-audio-player" data-mini-audio="' . $src . '">'
        . '<button type="button" class="mini-audio-btn" title="Nghe thử / Tạm dừng">▶</button>'
        . '<div class="mini-audio-track" title="Bấm để tua"><div class="mini-audio-fill"></div></div>'
        . '<span class="mini-audio-time">' . e($dur) . '</span>'
        . '</div>';
}

function render_empty_state(string $title, string $desc, string $ctaHtml = ''): string
{
    return '<div class="empty-state">'
        . '<div class="empty-state-icon">' . prism_icon('disc', 20) . '</div>'
        . '<div class="empty-state-title">' . e($title) . '</div>'
        . '<div class="empty-state-desc">' . e($desc) . '</div>'
        . ($ctaHtml !== '' ? '<div>' . $ctaHtml . '</div>' : '')
        . '</div>';
}

function render_global_toast_and_confirm(array $flashes): void
{
    echo '<div id="prism-toast-container" class="toast-container"></div>';
    foreach ($flashes as $f) {
        echo '<div hidden data-prism-flash="' . e($f['type']) . '">' . e($f['message']) . '</div>';
    }
    ?>
<div id="prism-confirm-modal" class="modal-backdrop" onclick="if(event.target===this)PRISMApp.closeModal('prism-confirm-modal')">
  <div class="modal-box" style="max-width:420px;">
    <button type="button" class="modal-close-btn" onclick="PRISMApp.closeModal('prism-confirm-modal')"><?= prism_icon('x', 16) ?></button>
    <div class="modal-kicker">Xác nhận thao tác</div>
    <h3 id="pcm-title" class="modal-title" style="margin-bottom:8px;">Xác nhận</h3>
    <p id="pcm-message" style="margin:0;color:var(--text-secondary);font-size:13.5px;"></p>
    <div class="modal-actions">
      <button type="button" class="btn btn-secondary" onclick="PRISMApp.closeModal('prism-confirm-modal')">Hủy bỏ</button>
      <button type="button" id="pcm-ok-btn" class="btn btn-danger">Xác nhận</button>
    </div>
  </div>
</div>
    <?php
}

/**
 * Safely delete an uploaded file under assets/uploads/ (never touches default seeded assets).
 */
function prism_safe_unlink_upload(?string $relPath): void
{
    $p = ltrim(str_replace('\\', '/', trim((string)$relPath)), '/');
    if ($p === '' || (!str_starts_with($p, 'uploads/') && !str_starts_with($p, 'assets/uploads/'))) {
        return;
    }
    if (str_contains($p, '..')) {
        return;
    }
    $refSong = db()->prepare('SELECT COUNT(*) FROM bai_hat WHERE url_mp3_128 = ? OR url_mp3_320 = ? OR url_anh_bia = ?');
    $refSong->execute([$p, $p, $p]);
    if ((int)$refSong->fetchColumn() > 0) {
        return;
    }
    $refAl = db()->prepare('SELECT COUNT(*) FROM album WHERE url_anh_bia = ?');
    $refAl->execute([$p]);
    if ((int)$refAl->fetchColumn() > 0) {
        return;
    }
    $refAr = db()->prepare('SELECT COUNT(*) FROM nghe_si WHERE url_anh = ?');
    $refAr->execute([$p]);
    if ((int)$refAr->fetchColumn() > 0) {
        return;
    }
    $full = PRISM_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $p);
    if (is_file($full)) {
        @unlink($full);
    }
}

/**
 * Shared Persistent Bottom Preview Audio Bar + Lyrics Viewer Modal
 * mounted OUTSIDE PJAX container for both Provider and Admin portals.
 */
function render_preview_player_and_lyrics_modal(): void
{
    ?>
<!-- Persistent Bottom Preview Audio Bar (mounted OUTSIDE PJAX container so playback never interrupts) -->
<div id="provider-preview-player" class="provider-preview-bar" aria-hidden="true">
  <audio id="prov-preview-audio" preload="metadata"></audio>
  <div class="pp-now">
    <img id="pp-thumb" class="pp-thumb" src="<?= e(asset_url('assets/covers/sontung_noi_nay_co_anh.jpg')) ?>" alt="Ảnh bìa">
    <div class="pp-meta">
      <div class="pp-title-row">
        <div id="pp-title" class="pp-title">Nghe thử tác phẩm</div>
        <span id="pp-status-badge" class="badge badge-muted">Chờ duyệt</span>
      </div>
      <div id="pp-artist" class="pp-artist">—</div>
    </div>
  </div>

  <div class="pp-center">
    <button type="button" id="pp-play-btn" class="ctrl-btn play-main pp-play-btn" title="Phát / Tạm dừng (Space)" aria-label="Phát hoặc tạm dừng">▶</button>
    <div class="pp-seek-wrap">
      <span id="pp-cur-time" class="mono-meta">0:00</span>
      <input type="range" id="pp-seek" class="player-range" min="0" max="100" step="0.2" value="0" aria-label="Tua đoạn nghe thử">
      <span id="pp-tot-time" class="mono-meta">0:00</span>
    </div>
  </div>

  <div class="pp-right">
    <button type="button" id="pp-lyrics-btn" class="ctrl-btn pp-lyrics-btn" title="Xem lời bài hát (L)" aria-label="Xem lời bài hát">
      <?= prism_icon('mic', 15) ?>
      <span>Lời</span>
    </button>
    <div class="player-volume-wrap">
      <button type="button" id="pp-mute-btn" class="ctrl-btn player-mute-btn" title="Tắt / Bật tiếng (M)" aria-label="Tắt hoặc bật tiếng">
        <?= prism_icon('volume-2', 16) ?>
      </button>
      <input type="range" id="pp-volume" class="player-range player-volume-range" min="0" max="1" step="0.02" value="0.8" aria-label="Âm lượng nghe thử">
    </div>
    <button type="button" id="pp-close-btn" class="ctrl-btn pp-close-btn" title="Đóng và dừng nghe thử" aria-label="Đóng thanh nghe thử">✕</button>
  </div>
</div>

<!-- Shared Lyrics Viewer Modal (Provider & Admin) -->
<div id="prism-lyrics-modal" class="modal-backdrop" onclick="if(event.target===this)PRISMApp.closeLyricsModal()">
  <div class="modal-box lyrics-modal-box">
    <button type="button" class="modal-close-btn" onclick="PRISMApp.closeLyricsModal()" aria-label="Đóng"><?= prism_icon('x', 16) ?></button>
    <div class="lyrics-modal-head">
      <img id="plm-cover" class="lyrics-modal-cover" src="<?= e(asset_url('assets/covers/sontung_noi_nay_co_anh.jpg')) ?>" alt="Ảnh bìa">
      <div class="lyrics-modal-meta">
        <div class="lyrics-modal-title-row">
          <h3 id="plm-title" class="lyrics-modal-title">Lời bài hát</h3>
          <span id="plm-status" class="badge badge-muted">—</span>
        </div>
        <div id="plm-artist" class="lyrics-modal-artist">—</div>
      </div>
    </div>
    <div id="plm-body" class="lyrics-modal-body">
      <div class="lyrics-modal-empty">Bài hát chưa có lời</div>
    </div>
    <div class="lyrics-modal-foot">
      <div class="lyrics-modal-foot-left">
        <button type="button" id="plm-copy-btn" class="btn btn-outline btn-sm" style="display:none;">
          <?= prism_icon('copy', 14) ?> Sao chép lời
        </button>
        <button type="button" id="plm-edit-btn" class="btn btn-outline btn-sm" style="display:none;">
          Chỉnh sửa bài
        </button>
      </div>
      <button type="button" class="btn btn-secondary btn-sm" onclick="PRISMApp.closeLyricsModal()">Đóng</button>
    </div>
  </div>
</div>
    <?php
}

function flash_set(string $type, string $message): void
{
    $_SESSION['prism_flashes'][] = ['type' => $type, 'message' => $message];
}

function flash_get(): array
{
    $flashes = $_SESSION['prism_flashes'] ?? [];
    unset($_SESSION['prism_flashes']);
    return $flashes;
}

function redirect(string $path): never
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    header('Location: ' . (str_starts_with($path, '/') ? $path : url($path)));
    exit;
}

/**
 * Render an Ember password input with integrated Show/Hide SVG eye toggle button.
 */
function render_password_input(string $name, array $opts = []): string
{
    $id = (string)($opts['id'] ?? ('pwd-' . $name));
    $placeholder = (string)($opts['placeholder'] ?? '••••••••');
    $autocomplete = (string)($opts['autocomplete'] ?? 'current-password');
    $required = !array_key_exists('required', $opts) || (bool)$opts['required'];
    $minlength = isset($opts['minlength']) ? (int)$opts['minlength'] : null;
    $pattern = isset($opts['pattern']) ? (string)$opts['pattern'] : null;
    $title = isset($opts['title']) ? (string)$opts['title'] : null;
    $strengthId = isset($opts['strength_id']) ? (string)$opts['strength_id'] : null;
    $confirmFor = isset($opts['confirm_for']) ? (string)$opts['confirm_for'] : null;

    $attrs = [
        'type="password"',
        'id="' . e($id) . '"',
        'name="' . e($name) . '"',
        'class="form-control pwd-field"',
        'autocomplete="' . e($autocomplete) . '"',
        'placeholder="' . e($placeholder) . '"',
    ];
    if ($minlength !== null && $minlength > 0) {
        $attrs[] = 'minlength="' . $minlength . '"';
    }
    if ($pattern !== null && $pattern !== '') {
        $attrs[] = 'pattern="' . e($pattern) . '"';
    }
    if ($title !== null && $title !== '') {
        // Store validation hint as data attribute instead of native HTML title so hover tooltip never covers the strength meter
        if ($strengthId !== null && $strengthId !== '') {
            $attrs[] = 'data-validation-msg="' . e($title) . '"';
        } else {
            $attrs[] = 'title="' . e($title) . '"';
        }
    }
    if ($strengthId !== null && $strengthId !== '') {
        $attrs[] = 'data-pwd-strength="' . e($strengthId) . '"';
    }
    if ($confirmFor !== null && $confirmFor !== '') {
        $attrs[] = 'data-pwd-confirm-for="' . e($confirmFor) . '"';
    }
    if ($required) {
        $attrs[] = 'required';
    }

    return '<div class="pwd-input-wrap">'
        . '<input ' . implode(' ', $attrs) . '>'
        . '<button type="button" class="pwd-toggle" data-pwd-toggle aria-label="Hiện mật khẩu" aria-pressed="false" title="Hiện mật khẩu">'
        . '<span class="pwd-eye-show">' . prism_icon('eye', 16) . '</span>'
        . '<span class="pwd-eye-hide" style="display:none;">' . prism_icon('eye-off', 16) . '</span>'
        . '</button>'
        . '</div>';
}

/**
 * Render the live 4-bar Ember Password Strength Meter + 2-column checklist.
 */
function render_password_strength_meter(string $meterId): string
{
    return '<div class="pwd-strength-box" data-pwd-meter="' . e($meterId) . '" data-level="0">'
        . '<div class="pwd-strength-head">'
        . '<div class="pwd-bars" aria-hidden="true">'
        . '<span class="pwd-bar" data-bar="1"></span>'
        . '<span class="pwd-bar" data-bar="2"></span>'
        . '<span class="pwd-bar" data-bar="3"></span>'
        . '<span class="pwd-bar" data-bar="4"></span>'
        . '</div>'
        . '<span class="pwd-strength-label" data-pwd-label>Nhập mật khẩu để kiểm tra độ mạnh</span>'
        . '</div>'
        . '<ul class="pwd-checklist" aria-label="Điều kiện mật khẩu">'
        . '<li class="pwd-rule" data-rule="len"><span class="pwd-rule-icon">○</span><span>Tối thiểu 8 ký tự</span></li>'
        . '<li class="pwd-rule" data-rule="letter"><span class="pwd-rule-icon">○</span><span>Có ít nhất 1 chữ cái</span></li>'
        . '<li class="pwd-rule" data-rule="digit"><span class="pwd-rule-icon">○</span><span>Có ít nhất 1 chữ số</span></li>'
        . '<li class="pwd-rule is-optional" data-rule="bonus"><span class="pwd-rule-icon">○</span><span>Có chữ hoa / ký tự đặc biệt (khuyến nghị)</span></li>'
        . '</ul>'
        . '</div>';
}

/**
 * Render the live Confirm Password match indicator container.
 */
function render_password_match_status(string $targetInputId): string
{
    return '<div class="pwd-match-status" data-pwd-match-for="' . e($targetInputId) . '" aria-live="polite"></div>';
}

function get_all_configs(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $stmt = db()->query('SELECT khoa_cau_hinh, gia_tri, mo_ta, ngay_cap_nhat FROM cau_hinh_he_thong');
    $cache = [];
    foreach ($stmt->fetchAll() as $row) {
        $cache[$row['khoa_cau_hinh']] = $row;
    }
    return $cache;
}

function get_config(string $key, string $default = ''): string
{
    $all = get_all_configs();
    return isset($all[$key]) ? (string)$all[$key]['gia_tri'] : $default;
}

function create_notification(int $userId, string $title, string $content, string $type = 'he_thong'): void
{
    $allowed = ['dang_ky', 'nhac_han', 'thanh_toan', 'noi_dung', 'he_thong'];
    if (!in_array($type, $allowed, true)) {
        $type = 'he_thong';
    }
    $stmt = db()->prepare(
        'INSERT INTO thong_bao (ma_nguoi_dung, tieu_de, noi_dung, loai, da_doc) VALUES (?, ?, ?, ?, 0)'
    );
    $stmt->execute([$userId, $title, $content, $type]);
}

function notify_all_admins(string $title, string $content, string $type = 'he_thong'): void
{
    $adminIds = db()->query(
        "SELECT nd.ma_nguoi_dung
         FROM nguoi_dung nd
         JOIN vai_tro vt ON vt.ma_vai_tro = nd.ma_vai_tro
         WHERE vt.ten_vai_tro = 'quan_tri_vien' AND nd.trang_thai = 'hoat_dong'"
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($adminIds as $aid) {
        create_notification((int)$aid, $title, $content, $type);
    }
}

function get_unread_notification_count(int $userId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM thong_bao WHERE ma_nguoi_dung = ? AND da_doc = 0');
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

function prism_csrf_token(): string
{
    if (empty($_SESSION['prism_csrf_token']) || !is_string($_SESSION['prism_csrf_token'])) {
        $_SESSION['prism_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['prism_csrf_token'];
}

function prism_verify_csrf(?string $token): bool
{
    if (!is_string($token) || $token === '' || empty($_SESSION['prism_csrf_token'])) {
        return false;
    }
    return hash_equals((string)$_SESSION['prism_csrf_token'], $token);
}

/**
 * Returns the latest active/unprocessed contract renewal request sent by the provider
 * (tracked via `thong_bao` without modifying the 21-table MySQL schema), or null if none pending.
 */
function prism_get_pending_contract_renewal(array $contract): ?array
{
    $soHd = trim((string)($contract['so_hop_dong'] ?? ''));
    $endDateStr = trim((string)($contract['ngay_ket_thuc'] ?? ''));
    $status = (string)($contract['trang_thai'] ?? '');
    $providerId = (int)($contract['ma_nha_cung_cap'] ?? 0);
    if ($soHd === '' || $endDateStr === '' || $status === 'cham_dut') {
        return null;
    }

    try {
        $todayDt = new DateTimeImmutable(date('Y-m-d'));
        $endDt = new DateTimeImmutable($endDateStr);
        $daysLeft = (int)$todayDt->diff($endDt)->format('%r%a');
    } catch (Throwable $e) {
        return null;
    }

    // Renewal requests apply only while contract is expiring within <= 30 days or already expired
    if ($daysLeft > 30) {
        return null;
    }

    $reqTitle = 'Yêu cầu gia hạn hợp đồng ' . $soHd;
    $reqStmt = db()->prepare(
        "SELECT tb.ma_thong_bao, tb.tieu_de, tb.noi_dung, tb.da_doc, tb.ngay_tao
         FROM thong_bao tb
         JOIN nguoi_dung nd ON nd.ma_nguoi_dung = tb.ma_nguoi_dung
         JOIN vai_tro vt ON vt.ma_vai_tro = nd.ma_vai_tro
         WHERE vt.ten_vai_tro = 'quan_tri_vien'
           AND tb.tieu_de = ?
         ORDER BY tb.ma_thong_bao DESC
         LIMIT 1"
    );
    $reqStmt->execute([$reqTitle]);
    $req = $reqStmt->fetch();
    if (!$req) {
        return null;
    }

    // If Admin already sent a newer renewal confirmation for this contract, the request is resolved
    if ($providerId > 0) {
        $doneTitle = 'Hợp đồng ' . $soHd . ' đã được gia hạn';
        $doneStmt = db()->prepare(
            "SELECT ma_thong_bao
             FROM thong_bao
             WHERE ma_nguoi_dung = ?
               AND tieu_de = ?
               AND ma_thong_bao > ?
             LIMIT 1"
        );
        $doneStmt->execute([$providerId, $doneTitle, (int)$req['ma_thong_bao']]);
        if ($doneStmt->fetchColumn()) {
            return null;
        }
    }

    $content = (string)$req['noi_dung'];
    $expectedExpFmt = format_date($endDateStr);
    // If the request explicitly recorded a different previous expiry date and is already read, ignore stale cycle
    if (preg_match('/hạn hiện tại:\s*(\d{2}\/\d{2}\/\d{4})/u', $content, $em)) {
        if ($em[1] !== $expectedExpFmt) {
            return null;
        }
    }

    $proposedMonths = 12;
    if (preg_match('/thêm\s+(\d+)\s+tháng/u', $content, $mm)) {
        $proposedMonths = (int)$mm[1];
    }
    $note = 'Giữ nguyên điều khoản hiện tại';
    if (preg_match('/Ghi chú:\s*(.+)$/us', $content, $nm)) {
        $note = rtrim(trim($nm[1]), '.');
    }

    return [
        'ma_thong_bao' => (int)$req['ma_thong_bao'],
        'months' => $proposedMonths,
        'note' => $note,
        'created_at' => (string)$req['ngay_tao'],
        'created_at_fmt' => format_datetime($req['ngay_tao']),
        'raw_content' => $content,
    ];
}

/**
 * Lists all active, unprocessed contract renewal requests across all expiring/expired contracts.
 */
function prism_get_all_pending_contract_renewals(): array
{
    $rows = db()->query(
        "SELECT hd.*, nd.ho_ten AS ten_ncc
         FROM hop_dong_ban_quyen hd
         JOIN nguoi_dung nd ON nd.ma_nguoi_dung = hd.ma_nha_cung_cap
         WHERE hd.trang_thai <> 'cham_dut'
           AND hd.ngay_ket_thuc <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)
         ORDER BY hd.ngay_ket_thuc ASC, hd.ma_hop_dong DESC"
    )->fetchAll();

    $pending = [];
    foreach ($rows as $c) {
        $req = prism_get_pending_contract_renewal($c);
        if ($req !== null) {
            $pending[] = [
                'ma_hop_dong' => (int)$c['ma_hop_dong'],
                'so_hop_dong' => (string)$c['so_hop_dong'],
                'ten_ncc' => (string)$c['ten_ncc'],
                'ngay_ket_thuc' => (string)$c['ngay_ket_thuc'],
                'months' => (int)$req['months'],
                'note' => (string)$req['note'],
                'created_at' => (string)$req['created_at'],
                'created_at_fmt' => (string)$req['created_at_fmt'],
            ];
        }
    }
    return $pending;
}

/**
 * Returns effective per-listen royalty rate (VND) keyed by provider user ID (ma_nha_cung_cap),
 * prioritizing active contracts (`hieu_luc`) so multi-contract providers never double-count listens.
 */
function prism_get_provider_royalty_rates(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $rows = db()->query(
        "SELECT ma_nha_cung_cap, don_gia_luot_nghe
         FROM hop_dong_ban_quyen
         ORDER BY FIELD(trang_thai, 'hieu_luc', 'het_han', 'cham_dut'), ma_hop_dong DESC"
    )->fetchAll();
    $cache = [];
    foreach ($rows as $r) {
        $pid = (int)$r['ma_nha_cung_cap'];
        if (!isset($cache[$pid])) {
            $cache[$pid] = (float)$r['don_gia_luot_nghe'];
        }
    }
    return $cache;
}

/**
 * Computes real-time financial & listen-based royalty metrics for an inclusive date window [startDate, endDate] (Y-m-d).
 */
function prism_calc_financial_window(string $startDate, string $endDate): array
{
    $startTs = $startDate . ' 00:00:00';
    $endTs = $endDate . ' 23:59:59';

    $revStmt = db()->prepare(
        "SELECT COUNT(*) AS tx_count,
                COALESCE(SUM(CASE WHEN loai_giao_dich <> 'hoan_tien' THEN so_tien ELSE 0 END), 0) AS gross_rev,
                COALESCE(SUM(CASE WHEN loai_giao_dich = 'hoan_tien' THEN so_tien ELSE 0 END), 0) AS refund_rev
         FROM giao_dich
         WHERE trang_thai = 'thanh_cong'
           AND thoi_gian BETWEEN ? AND ?"
    );
    $revStmt->execute([$startTs, $endTs]);
    $revRow = $revStmt->fetch() ?: ['tx_count' => 0, 'gross_rev' => 0, 'refund_rev' => 0];

    $grossRev = (float)$revRow['gross_rev'];
    $refundRev = (float)$revRow['refund_rev'];
    $netRev = $grossRev - $refundRev;
    $txCount = (int)$revRow['tx_count'];

    $rates = prism_get_provider_royalty_rates();
    $listenStmt = db()->prepare(
        "SELECT ns.ma_nguoi_dung AS provider_id, COUNT(*) AS listens
         FROM lich_su_nghe lsn
         JOIN bai_hat bh ON bh.ma_bai_hat = lsn.ma_bai_hat
         JOIN nghe_si ns ON ns.ma_nghe_si = bh.ma_nghe_si
         WHERE lsn.thoi_gian_nghe BETWEEN ? AND ?
         GROUP BY ns.ma_nguoi_dung"
    );
    $listenStmt->execute([$startTs, $endTs]);
    $totalListens = 0;
    $royaltyCost = 0.0;
    foreach ($listenStmt->fetchAll() as $lr) {
        $cnt = (int)$lr['listens'];
        $pid = (int)$lr['provider_id'];
        $totalListens += $cnt;
        $royaltyCost += $cnt * ($rates[$pid] ?? 0.0);
    }

    $netProfit = $netRev - $royaltyCost;
    $profitMargin = $netRev > 0 ? round(($netProfit / $netRev) * 100, 1) : null;

    return [
        'tx_count' => $txCount,
        'gross_rev' => $grossRev,
        'refund_rev' => $refundRev,
        'net_rev' => $netRev,
        'listens' => $totalListens,
        'royalty_cost' => $royaltyCost,
        'net_profit' => $netProfit,
        'profit_margin' => $profitMargin,
    ];
}

/**
 * Maps a notification record to its contextual destination URL for clickable popover navigation.
 */
function prism_notification_target_url(array $notif, string $role = 'khach_hang'): string
{
    $loai = strtolower((string)($notif['loai'] ?? ''));
    $rawText = ((string)($notif['tieu_de'] ?? '')) . ' ' . ((string)($notif['noi_dung'] ?? ''));
    $haystack = mb_strtolower($rawText, 'UTF-8');

    if ($role === 'nha_cung_cap') {
        if ($loai === 'thanh_toan' || preg_match('/bản quyền|đối soát|hợp đồng|chi trả|thanh toán/u', $haystack)) {
            return url('provider/royalties.php');
        }
        if ($loai === 'noi_dung' || preg_match('/bài hát|album|nghệ sĩ|tác phẩm|kiểm duyệt|duyệt|từ chối/u', $haystack)) {
            return url('provider/works.php');
        }
        if (preg_match('/thống kê|lượt nghe/u', $haystack)) {
            return url('provider/stats.php');
        }
        return url('provider/notifications.php');
    }

    if ($role === 'quan_tri_vien') {
        if (preg_match('/sinh viên|thẻ sv|xác minh/u', $haystack)) {
            return url('admin/students.php');
        }
        if ($loai === 'noi_dung' || preg_match('/bài hát|album|kiểm duyệt|tác phẩm/u', $haystack)) {
            return url('admin/content.php?tab=moderation');
        }
        if (preg_match('/hợp đồng(?:\s+bản quyền)?\s+([A-Z0-9][A-Z0-9\-]+)/iu', $rawText, $cm)) {
            return url('admin/contracts.php?q=' . urlencode(strtoupper($cm[1])));
        }
        if (preg_match('/hợp đồng/u', $haystack)) {
            return url('admin/contracts.php');
        }
        if (preg_match('/bản quyền|đối soát|chi trả/u', $haystack)) {
            return url('admin/royalties.php');
        }
        if ($loai === 'thanh_toan' || $loai === 'dang_ky' || $loai === 'nhac_han' || preg_match('/thanh toán|giao dịch|hóa đơn|hoàn tiền|gói|gia hạn|hủy|nhắc hạn|hd-prism/u', $haystack)) {
            return url('admin/transactions.php');
        }
        return url('admin/notifications.php');
    }

    // Default: khach_hang
    if ($loai === 'thanh_toan' || preg_match('/thanh toán|hóa đơn|hoàn tiền|giao dịch|hd-prism/u', $haystack)) {
        return url('customer/billing.php');
    }
    if (
        $loai === 'dang_ky'
        || $loai === 'nhac_han'
        || preg_match('/gói|gia hạn|hủy|sinh viên|thẻ sv|xác minh|gia đình|nhóm|mời tham gia/u', $haystack)
    ) {
        return url('customer/plans.php');
    }
    return url('customer/notifications.php');
}

function cycle_label(string $chuKy, int $soChuKy = 1): string
{
    return match ($chuKy) {
        'vinh_vien' => 'Vĩnh viễn',
        'thang' => $soChuKy . ' tháng',
        'nam' => $soChuKy . ' năm',
        default => $soChuKy . ' kỳ',
    };
}

function cycle_unit_short(string $chuKy, int $soChuKy = 1): string
{
    return match ($chuKy) {
        'vinh_vien' => '/ vĩnh viễn',
        'thang' => $soChuKy === 1 ? '/ tháng' : "/ {$soChuKy} tháng",
        'nam' => $soChuKy === 1 ? '/ năm' : "/ {$soChuKy} năm",
        default => '',
    };
}

function role_label(string $role): string
{
    return match ($role) {
        'khach_hang' => 'Khách hàng',
        'quan_tri_vien' => 'Quản trị viên',
        'nha_cung_cap' => 'Nhà cung cấp',
        default => $role,
    };
}

function payment_method_label(string $method, ?string $extRef = null): string
{
    if ($method === 'quy_doi_so_du' || ($extRef !== null && str_starts_with($extRef, 'PRISM-CV-'))) {
        return 'Quy đổi số dư';
    }
    return match ($method) {
        'the_ngan_hang' => 'Thẻ ngân hàng',
        'vi_dien_tu' => 'Ví điện tử',
        'qr_ngan_hang' => 'QR ngân hàng',
        default => $method,
    };
}

function tx_type_label(string $type): string
{
    return match ($type) {
        'dang_ky_moi' => 'Đăng ký mới',
        'gia_han' => 'Gia hạn',
        'nang_cap' => 'Nâng cấp gói',
        'hoan_tien' => 'Hoàn tiền',
        default => $type,
    };
}

function status_label(string $status): string
{
    return match ($status) {
        'hoat_dong' => 'Hoạt động',
        'bi_khoa' => 'Bị khóa',
        'dang_ban' => 'Đang bán',
        'ngung_ban' => 'Ngừng bán',
        'dang_hoat_dong' => 'Đang hoạt động',
        'sap_het_han' => 'Sắp hết hạn',
        'het_han' => 'Đã hết hạn',
        'da_huy' => 'Đã hủy',
        'thanh_cong' => 'Thành công',
        'that_bai' => 'Thất bại',
        'da_hoan_tien' => 'Đã hoàn tiền',
        'da_xuat' => 'Đã xuất',
        'cho_duyet' => 'Chờ duyệt',
        'da_duyet' => 'Đã duyệt',
        'tu_choi' => 'Từ chối',
        'an' => 'Đang ẩn',
        'cho_xac_nhan' => 'Chờ xác nhận',
        'da_tham_gia' => 'Đã tham gia',
        'da_xoa' => 'Đã xóa',
        'tam_khoa' => 'Tạm khóa',
        'da_giai_tan' => 'Đã giải tán',
        'hieu_luc' => 'Hiệu lực',
        'cham_dut' => 'Chấm dứt',
        'cho_thanh_toan' => 'Chờ thanh toán',
        'da_thanh_toan' => 'Đã thanh toán',
        default => $status,
    };
}

function status_class(string $status): string
{
    return match ($status) {
        'hoat_dong', 'dang_ban', 'dang_hoat_dong', 'thanh_cong', 'da_xuat', 'da_duyet', 'da_tham_gia', 'hieu_luc', 'da_thanh_toan' => 'badge-success',
        'sap_het_han', 'cho_duyet', 'cho_xac_nhan', 'tam_khoa', 'cho_thanh_toan' => 'badge-warning',
        'bi_khoa', 'that_bai', 'tu_choi', 'da_huy', 'het_han', 'da_xoa', 'da_giai_tan', 'cham_dut' => 'badge-danger',
        'da_hoan_tien', 'ngung_ban', 'an' => 'badge-muted',
        default => 'badge-muted',
    };
}

function handle_file_upload(array $file, string $subDir, array $allowedExt, int $maxBytes = 15728640): array
{
    $maxMb = rtrim(rtrim(number_format($maxBytes / 1048576, 1, ',', '.'), '0'), ',');
    $errCode = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($errCode === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'empty' => true, 'error' => 'Chưa chọn tệp'];
    }
    if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
        return ['ok' => false, 'empty' => false, 'error' => 'Kích thước tệp vượt quá giới hạn ' . $maxMb . ' MB.'];
    }
    if ($errCode !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'empty' => false, 'error' => 'Lỗi tải tệp lên máy chủ.'];
    }
    if (($file['size'] ?? 0) > $maxBytes) {
        return ['ok' => false, 'empty' => false, 'error' => 'Kích thước tệp vượt quá giới hạn ' . $maxMb . ' MB.'];
    }

    $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedExt, true)) {
        return ['ok' => false, 'empty' => false, 'error' => 'Định dạng tệp không hợp lệ (' . implode(', ', $allowedExt) . ').'];
    }

    // Verify MIME type against allowed image/audio extensions when fileinfo is available
    $tmpPath = (string)($file['tmp_name'] ?? '');
    if ($tmpPath !== '' && is_file($tmpPath) && function_exists('finfo_open')) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo ? (string)@finfo_file($finfo, $tmpPath) : '';
        if ($finfo) {
            @finfo_close($finfo);
        }
        $mimeMap = [
            'jpg' => ['image/jpeg', 'image/pjpeg'],
            'jpeg' => ['image/jpeg', 'image/pjpeg'],
            'png' => ['image/png'],
            'webp' => ['image/webp'],
            'svg' => ['image/svg+xml', 'text/plain', 'text/xml', 'application/xml'],
            'mp3' => ['audio/mpeg', 'audio/mp3', 'application/octet-stream', 'audio/x-mpeg'],
            'wav' => ['audio/wav', 'audio/x-wav', 'audio/vnd.wave', 'application/octet-stream'],
            'ogg' => ['audio/ogg', 'application/ogg', 'video/ogg', 'application/octet-stream'],
            'm4a' => ['audio/mp4', 'audio/x-m4a', 'video/mp4', 'application/octet-stream'],
        ];
        if ($detectedMime !== '' && isset($mimeMap[$ext]) && !in_array($detectedMime, $mimeMap[$ext], true)) {
            return ['ok' => false, 'empty' => false, 'error' => 'Nội dung tệp không khớp với định dạng .' . $ext . ' hợp lệ.'];
        }
    }

    $targetDir = PRISM_ROOT . '/uploads/' . trim($subDir, '/');
    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0777, true);
    }

    $newName = date('Ymd_His_') . bin2hex(random_bytes(4)) . '.' . $ext;
    $destPath = $targetDir . '/' . $newName;
    if (!move_uploaded_file((string)$file['tmp_name'], $destPath)) {
        return ['ok' => false, 'empty' => false, 'error' => 'Không thể lưu tệp đã tải lên.'];
    }

    return [
        'ok' => true,
        'empty' => false,
        'path' => 'uploads/' . trim($subDir, '/') . '/' . $newName,
    ];
}

function validate_strong_password(string $password): ?string
{
    if (strlen($password) < 8 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/[0-9]/', $password)) {
        return 'Mật khẩu phải có tối thiểu 8 ký tự, bao gồm cả chữ cái và chữ số.';
    }
    return null;
}

function get_greeting(): string
{
    $hour = (int)date('G');
    if ($hour < 12) {
        return 'Chào buổi sáng';
    }
    if ($hour < 18) {
        return 'Chào buổi chiều';
    }
    return 'Chào buổi tối';
}
