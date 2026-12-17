(function () {
  'use strict';

  const registeredCharts = [];
  let activeMiniAudio = null;
  let activeMiniContainer = null;

  function getTheme() {
    return document.documentElement.getAttribute('data-theme') === 'light' ? 'light' : 'dark';
  }

  function getChartColors() {
    const isLight = getTheme() === 'light';
    return {
      grid: isLight ? 'rgba(15, 23, 42, 0.06)' : 'rgba(255, 255, 255, 0.05)',
      text: isLight ? '#526072' : '#8A929E',
      primaryText: isLight ? '#121821' : '#F4F6F8',
      tooltipBg: isLight ? '#F7F9FB' : '#181B22',
      tooltipBorder: isLight ? '#CFD7E3' : 'rgba(255, 255, 255, 0.12)',
      tooltipBody: isLight ? '#3E4C5E' : '#C3CBD6',
      accentLead: isLight ? '#65A30D' : '#B8FF00',
      neutralCompare: isLight ? '#94A3B8' : '#3E4451',
    };
  }

  function applyThemeToCharts() {
    const colors = getChartColors();
    const monoFont = { family: "'JetBrains Mono', ui-monospace, monospace", size: 11 };
    registeredCharts.forEach((chart) => {
      if (!chart || !chart.options) return;
      if (chart.options.scales) {
        Object.keys(chart.options.scales).forEach((axisKey) => {
          const axis = chart.options.scales[axisKey];
          if (!axis) return;
          axis.border = Object.assign({}, axis.border, { display: false });
          axis.ticks = Object.assign({}, axis.ticks, { color: colors.text, font: monoFont, padding: 8 });
          if (axis.grid && axis.grid.display !== false) {
            axis.grid = Object.assign({}, axis.grid, { color: colors.grid, drawTicks: false });
          }
        });
      }
      if (!chart.options.plugins) chart.options.plugins = {};
      if (chart.options.plugins.legend) {
        chart.options.plugins.legend.labels = Object.assign(
          {},
          chart.options.plugins.legend.labels,
          { color: colors.text, usePointStyle: true, boxWidth: 8, boxHeight: 8, padding: 14 }
        );
      }
      chart.options.plugins.tooltip = Object.assign({}, chart.options.plugins.tooltip, {
        backgroundColor: colors.tooltipBg,
        borderColor: colors.tooltipBorder,
        borderWidth: 1,
        titleColor: colors.primaryText,
        bodyColor: colors.tooltipBody,
        padding: 10,
        cornerRadius: 8,
        boxPadding: 5,
      });
      try {
        chart.update('none');
      } catch (e) {}
    });
  }

  function updateThemeToggleUI() {
    const cur = getTheme();
    const isLight = cur === 'light';
    document.querySelectorAll('[data-theme-toggle]').forEach((btn) => {
      const sun = btn.querySelector('.icon-sun');
      const moon = btn.querySelector('.icon-moon');
      if (sun) sun.style.display = isLight ? 'none' : 'inline-flex';
      if (moon) moon.style.display = isLight ? 'inline-flex' : 'none';
      btn.setAttribute('title', isLight ? 'Chuyển sang Chế độ Tối' : 'Chuyển sang Chế độ Sáng');
    });
    document.querySelectorAll('[data-theme-choice]').forEach((card) => {
      const val = card.getAttribute('data-theme-choice');
      card.classList.toggle('is-selected', val === cur);
      card.setAttribute('aria-pressed', val === cur ? 'true' : 'false');
    });
  }

  function getThemeStorageKey() {
    const uid = document.documentElement.getAttribute('data-user-id');
    return uid && /^\d+$/.test(uid) ? 'prism_theme_u_' + uid : 'prism_theme';
  }

  function setTheme(theme) {
    const t = theme === 'light' ? 'light' : 'dark';
    document.documentElement.setAttribute('data-theme', t);
    try {
      localStorage.setItem(getThemeStorageKey(), t);
    } catch (e) {}
    updateThemeToggleUI();
    applyThemeToCharts();
  }

  function toggleTheme() {
    setTheme(getTheme() === 'light' ? 'dark' : 'light');
  }

  // Ember Floating Toast Notification System
  function getToastIconSvg(type) {
    const map = {
      success: '<polyline points="20 6 9 17 4 12"/>',
      error: '<circle cx="12" cy="12" r="9"/><path d="m15 9-6 6"/><path d="m9 9 6 6"/>',
      warning: '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" x2="12" y1="9" y2="13"/><line x1="12" x2="12.01" y1="17" y2="17"/>',
      info: '<circle cx="12" cy="12" r="9"/><path d="M12 16v-4"/><path d="M12 8h.01"/>',
    };
    const path = map[type] || map.info;
    return '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + path + '</svg>';
  }

  function toast(type, message, options) {
    const opts = options && typeof options === 'object' ? options : {};
    let container = document.getElementById('prism-toast-container');
    if (!container) {
      container = document.createElement('div');
      container.id = 'prism-toast-container';
      container.className = 'toast-container';
      document.body.appendChild(container);
    }
    const el = document.createElement('div');
    const safeType = ['success', 'error', 'warning', 'info'].includes(type) ? type : 'info';
    el.className = 'prism-toast toast-' + safeType;

    const iconBox = document.createElement('div');
    iconBox.className = 'prism-toast-icon';
    iconBox.innerHTML = getToastIconSvg(safeType);
    el.appendChild(iconBox);

    const body = document.createElement('div');
    body.className = 'prism-toast-body';

    if (opts.title || opts.detail || opts.actionHref) {
      if (opts.title) {
        const tEl = document.createElement('div');
        tEl.className = 'prism-toast-title';
        tEl.textContent = opts.title;
        body.appendChild(tEl);
      }
      if (message) {
        const sEl = document.createElement('div');
        sEl.className = opts.title ? 'prism-toast-summary' : 'prism-toast-msg';
        sEl.textContent = message;
        body.appendChild(sEl);
      }
      if (opts.detail) {
        const dEl = document.createElement('div');
        dEl.className = 'prism-toast-detail';
        dEl.textContent = opts.detail;
        body.appendChild(dEl);
      }
      if (opts.actionHref && opts.actionLabel) {
        const linkEl = document.createElement('a');
        linkEl.className = 'prism-toast-link';
        linkEl.href = opts.actionHref;
        linkEl.textContent = opts.actionLabel;
        body.appendChild(linkEl);
      }
    } else {
      const msgEl = document.createElement('div');
      msgEl.className = 'prism-toast-msg';
      msgEl.textContent = message;
      body.appendChild(msgEl);
    }
    el.appendChild(body);

    const closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.className = 'prism-toast-close';
    closeBtn.textContent = '×';
    closeBtn.setAttribute('aria-label', 'Đóng thông báo');
    closeBtn.onclick = () => el.remove();

    el.appendChild(closeBtn);
    container.appendChild(el);

    const ttl = Number(opts.duration) > 0 ? Number(opts.duration) : 3800;
    setTimeout(() => {
      if (el.parentNode) el.remove();
    }, ttl);
  }

  function consumeFlashes(root) {
    const scope = root || document;
    scope.querySelectorAll('[data-prism-flash]').forEach((node) => {
      const type = node.getAttribute('data-prism-flash');
      const msg = node.textContent || '';
      if (msg.trim() !== '') {
        toast(type, msg);
      }
      node.remove();
    });

    scope.querySelectorAll('[data-prism-rich-toast]').forEach((node) => {
      toast(
        node.getAttribute('data-prism-rich-toast') || 'success',
        node.getAttribute('data-toast-summary') || '',
        {
          title: node.getAttribute('data-toast-title') || '',
          detail: node.getAttribute('data-toast-detail') || '',
          duration: parseInt(node.getAttribute('data-toast-duration') || '6000', 10) || 6000,
        }
      );
      node.remove();
    });
  }

  // Smart form submitter (routes through PJAX on Customer portal so audio NEVER interrupts)
  function submitForm(form, submitter) {
    if (!(form instanceof HTMLFormElement)) return;
    if (window.PRISMPjax && typeof window.PRISMPjax.canInterceptForm === 'function' && window.PRISMPjax.canInterceptForm(form)) {
      window.PRISMPjax.submitForm(form, submitter || null);
      return;
    }
    if (submitter && submitter.name && !submitter.disabled && typeof form.requestSubmit === 'function') {
      try {
        form.requestSubmit(submitter);
        return;
      } catch (e) {}
    }
    form.submit();
  }

  // Drawers & Modals
  function openDrawer(id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.classList.add('open');
    document.body.style.overflow = 'hidden';
  }

  function closeDrawer(id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.classList.remove('open');
    document.body.style.overflow = '';
  }

  function openModal(id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.classList.add('open');
    document.body.style.overflow = 'hidden';
  }

  function closeModal(id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.classList.remove('open');
    document.body.style.overflow = '';
  }

  function closeAllOverlays() {
    document.querySelectorAll('.drawer-backdrop.open, .modal-backdrop.open, .figma-modal-backdrop.open').forEach((el) => {
      el.classList.remove('open');
    });
    document.querySelectorAll('.account-dropdown.open, .notif-popover.open').forEach((el) => el.classList.remove('open'));
    const ppLyrBtn = document.getElementById('pp-lyrics-btn');
    if (ppLyrBtn) ppLyrBtn.classList.remove('is-active');
    const sb = document.getElementById('prism-sidebar');
    const ov = document.getElementById('prism-sidebar-overlay');
    if (sb) sb.classList.remove('open');
    if (ov) ov.classList.remove('open');
    const lyr = document.getElementById('lyrics-overlay');
    if (!lyr || !lyr.classList.contains('open')) {
      document.body.style.overflow = '';
    }
  }

  // Sidebar Mobile/Zoom Toggle
  function toggleSidebar(forceOpen) {
    const sb = document.getElementById('prism-sidebar');
    const ov = document.getElementById('prism-sidebar-overlay');
    if (!sb) return;
    const willOpen = forceOpen !== undefined ? forceOpen : !sb.classList.contains('open');
    sb.classList.toggle('open', willOpen);
    if (ov) ov.classList.toggle('open', willOpen);
  }

  // Confirm Modal (replaces browser confirm())
  let pendingConfirmForm = null;
  function showConfirm(title, message, confirmLabel, isDanger, onConfirm) {
    const bd = document.getElementById('prism-confirm-modal');
    if (!bd) {
      if (window.confirm(message || title)) onConfirm();
      return;
    }
    document.getElementById('pcm-title').textContent = title || 'Xác nhận thao tác';
    document.getElementById('pcm-message').textContent = message || 'Bạn có chắc chắn muốn thực hiện thao tác này?';
    const okBtn = document.getElementById('pcm-ok-btn');
    okBtn.textContent = confirmLabel || 'Xác nhận';
    okBtn.className = 'btn ' + (isDanger ? 'btn-danger' : 'btn-primary');
    pendingConfirmForm = onConfirm;
    openModal('prism-confirm-modal');
  }

  function fmtSec(sec) {
    if (!isFinite(sec) || sec < 0) return '0:00';
    const m = Math.floor(sec / 60);
    const s = Math.floor(sec % 60);
    return m + ':' + (s < 10 ? '0' + s : s);
  }

  // Checkout payment method selector (safe across PJAX navigations)
  window.selectMethod = function (method, labelEl) {
    document.querySelectorAll('.method-card').forEach((el) => el.classList.remove('active'));
    if (labelEl) {
      labelEl.classList.add('active');
      const radio = labelEl.querySelector('input[type="radio"]');
      if (radio) radio.checked = true;
    }
    ['the_ngan_hang', 'vi_dien_tu', 'qr_ngan_hang'].forEach((m) => {
      const p = document.getElementById('method-panel-' + m);
      if (p) p.style.display = m === method ? '' : 'none';
    });
    const form = document.getElementById('prism-checkout-form');
    const lbl = document.getElementById('checkout-submit-label');
    if (form && lbl) {
      const totalLbl = form.getAttribute('data-total-label') || '';
      lbl.textContent = method === 'qr_ngan_hang' ? 'Xác nhận đã chuyển khoản' : (totalLbl ? 'Thanh toán · ' + totalLbl : 'Thanh toán');
    }
    if (form) {
      form.querySelectorAll('.is-invalid').forEach((el) => el.classList.remove('is-invalid'));
      form.querySelectorAll('.field-error-msg.is-visible').forEach((el) => {
        el.textContent = '';
        el.classList.remove('is-visible');
      });
    }
  };

  // Real-time Checkout Input Formatters & Validation (Card / E-Wallet / Bank QR)
  function initCheckoutForm() {
    const form = document.getElementById('prism-checkout-form');
    if (!form || form.dataset.prismBound === '1') return;
    form.dataset.prismBound = '1';

    // 0 VND Spotify-style Time Conversion needs no payment instrument validation
    if (form.getAttribute('data-time-conversion') === '1') return;

    const holderEl = document.getElementById('checkout-card-holder');
    const cardNumEl = document.getElementById('checkout-card-number');
    const expEl = document.getElementById('checkout-card-expiry');
    const cvvEl = document.getElementById('checkout-card-cvv');
    const phoneEl = document.getElementById('checkout-wallet-phone');
    const qrCheckEl = document.getElementById('checkout-qr-confirmed');

    const setFieldError = (fieldName, inputEl, msg) => {
      const errEl = form.querySelector('[data-err-for="' + fieldName + '"]');
      if (inputEl) inputEl.classList.toggle('is-invalid', !!msg);
      if (errEl) {
        errEl.textContent = msg || '';
        errEl.classList.toggle('is-visible', !!msg);
      }
    };

    const clearAllErrors = () => {
      form.querySelectorAll('.is-invalid').forEach((el) => el.classList.remove('is-invalid'));
      form.querySelectorAll('.field-error-msg').forEach((el) => {
        el.textContent = '';
        el.classList.remove('is-visible');
      });
    };

    if (cardNumEl) {
      cardNumEl.addEventListener('input', () => {
        const digits = cardNumEl.value.replace(/\D+/g, '').slice(0, 16);
        cardNumEl.value = digits.replace(/(\d{4})(?=\d)/g, '$1 ');
        setFieldError('card_number', cardNumEl, '');
      });
    }
    if (expEl) {
      expEl.addEventListener('input', () => {
        let digits = expEl.value.replace(/\D+/g, '').slice(0, 4);
        if (digits.length >= 3) {
          digits = digits.slice(0, 2) + '/' + digits.slice(2);
        }
        expEl.value = digits;
        setFieldError('card_expiry', expEl, '');
      });
    }
    if (cvvEl) {
      cvvEl.addEventListener('input', () => {
        cvvEl.value = cvvEl.value.replace(/\D+/g, '').slice(0, 4);
        setFieldError('card_cvv', cvvEl, '');
      });
    }
    if (holderEl) {
      holderEl.addEventListener('input', () => setFieldError('card_holder', holderEl, ''));
    }
    if (phoneEl) {
      phoneEl.addEventListener('input', () => {
        phoneEl.value = phoneEl.value.replace(/\D+/g, '').slice(0, 10);
        setFieldError('wallet_phone', phoneEl, '');
      });
    }
    if (qrCheckEl) {
      qrCheckEl.addEventListener('change', () => setFieldError('qr_confirmed', null, ''));
    }

    form.addEventListener('submit', (e) => {
      clearAllErrors();
      const checkedRadio = form.querySelector('input[name="phuong_thuc"]:checked');
      const method = checkedRadio ? checkedRadio.value : 'the_ngan_hang';
      let firstError = '';
      let focusTarget = null;

      if (method === 'the_ngan_hang') {
        const holder = (holderEl ? holderEl.value : '').trim();
        const digits = (cardNumEl ? cardNumEl.value : '').replace(/\D+/g, '');
        const exp = (expEl ? expEl.value : '').trim();
        const cvv = (cvvEl ? cvvEl.value : '').trim();

        if (holder.length < 2) {
          const msg = 'Vui lòng nhập họ và tên chủ thẻ in trên thẻ.';
          setFieldError('card_holder', holderEl, msg);
          if (!firstError) { firstError = msg; focusTarget = holderEl; }
        }
        if (!/^\d{16}$/.test(digits)) {
          const msg = 'Số thẻ ngân hàng phải gồm đủ 16 chữ số.';
          setFieldError('card_number', cardNumEl, msg);
          if (!firstError) { firstError = msg; focusTarget = cardNumEl; }
        }
        const m = /^(0[1-9]|1[0-2])\/(\d{2})$/.exec(exp);
        if (!m) {
          const msg = 'Ngày hết hạn không hợp lệ (định dạng MM/YY).';
          setFieldError('card_expiry', expEl, msg);
          if (!firstError) { firstError = msg; focusTarget = expEl; }
        } else {
          const now = new Date();
          const expY = 2000 + parseInt(m[2], 10);
          const expM = parseInt(m[1], 10);
          if (expY < now.getFullYear() || (expY === now.getFullYear() && expM < now.getMonth() + 1)) {
            const msg = 'Thẻ ngân hàng đã hết hạn sử dụng.';
            setFieldError('card_expiry', expEl, msg);
            if (!firstError) { firstError = msg; focusTarget = expEl; }
          }
        }
        if (!/^\d{3,4}$/.test(cvv)) {
          const msg = 'Mã bảo mật CVV phải gồm 3 hoặc 4 chữ số.';
          setFieldError('card_cvv', cvvEl, msg);
          if (!firstError) { firstError = msg; focusTarget = cvvEl; }
        }
      } else if (method === 'vi_dien_tu') {
        const digits = (phoneEl ? phoneEl.value : '').replace(/\D+/g, '');
        if (!/^0\d{9}$/.test(digits)) {
          const msg = 'Số điện thoại ví phải gồm đủ 10 chữ số và bắt đầu bằng số 0.';
          setFieldError('wallet_phone', phoneEl, msg);
          firstError = msg;
          focusTarget = phoneEl;
        }
      } else if (method === 'qr_ngan_hang') {
        if (!qrCheckEl || !qrCheckEl.checked) {
          const msg = 'Vui lòng xác nhận bạn đã chuyển khoản đúng số tiền và nội dung.';
          setFieldError('qr_confirmed', null, msg);
          firstError = msg;
          focusTarget = qrCheckEl;
        }
      }

      if (firstError) {
        e.preventDefault();
        e.stopImmediatePropagation();
        toast('error', firstError);
        if (focusTarget && typeof focusTarget.focus === 'function') {
          focusTarget.focus();
        }
      }
    });
  }

  // Student ID Card Lightbox Modal (shared between Customer & Admin portals)
  function openStudentLightbox(info) {
    const modal = document.getElementById('student-card-lightbox');
    if (!modal || !info) return;
    const imgEl = document.getElementById('scl-img');
    const schoolEl = document.getElementById('scl-school');
    const mssvEl = document.getElementById('scl-mssv');
    const dateEl = document.getElementById('scl-date');
    const statusEl = document.getElementById('scl-status');
    const titleEl = document.getElementById('scl-title');

    if (imgEl) imgEl.src = info.src || '';
    if (titleEl) titleEl.textContent = info.studentName ? ('Thẻ sinh viên — ' + info.studentName) : 'Ảnh thẻ sinh viên đã nộp';
    if (schoolEl) schoolEl.textContent = info.school || '—';
    if (mssvEl) mssvEl.textContent = info.mssv || '—';
    if (dateEl) dateEl.textContent = info.submittedAt || '—';
    if (statusEl) {
      statusEl.textContent = info.statusLabel || '—';
      statusEl.className = 'badge ' + (info.statusClass || 'badge-muted');
    }
    openModal('student-card-lightbox');
  }

  // Mini Inline Audio Players for Tables
  function initMiniAudioPlayers() {
    document.querySelectorAll('[data-mini-audio]').forEach((box) => {
      if (box.dataset.prismBound === '1') return;
      box.dataset.prismBound = '1';

      const src = box.getAttribute('data-mini-audio');
      const btn = box.querySelector('.mini-audio-btn');
      const track = box.querySelector('.mini-audio-track');
      const fill = box.querySelector('.mini-audio-fill');
      const timeEl = box.querySelector('.mini-audio-time');
      if (!btn || !src) return;

      let audio = null;

      btn.addEventListener('click', () => {
        if (activeMiniAudio && activeMiniAudio !== audio) {
          activeMiniAudio.pause();
          if (activeMiniContainer) {
            const oldBtn = activeMiniContainer.querySelector('.mini-audio-btn');
            if (oldBtn) oldBtn.textContent = '▶';
          }
        }

        if (!audio) {
          audio = new Audio(src);
          audio.addEventListener('timeupdate', () => {
            if (audio.duration && fill) {
              fill.style.width = ((audio.currentTime / audio.duration) * 100) + '%';
            }
            if (timeEl) timeEl.textContent = fmtSec(audio.currentTime);
          });
          audio.addEventListener('ended', () => {
            btn.textContent = '▶';
            if (fill) fill.style.width = '0%';
            if (timeEl) timeEl.textContent = '0:00';
          });
        }

        if (audio.paused) {
          audio.play().catch(() => {});
          btn.textContent = '❚❚';
          activeMiniAudio = audio;
          activeMiniContainer = box;
        } else {
          audio.pause();
          btn.textContent = '▶';
        }
      });

      if (track) {
        track.addEventListener('click', (ev) => {
          if (!audio || !audio.duration) return;
          const rect = track.getBoundingClientRect();
          const ratio = Math.max(0, Math.min(1, (ev.clientX - rect.left) / rect.width));
          audio.currentTime = ratio * audio.duration;
        });
      }
    });
  }

  // Custom Upload Box (file name + size + live image preview)
  function initUploadBoxes() {
    document.querySelectorAll('.upload-box input[type="file"]').forEach((input) => {
      if (input.dataset.prismBound === '1') return;
      input.dataset.prismBound = '1';

      input.addEventListener('change', () => {
        const box = input.closest('.upload-box');
        if (!box) return;
        const titleEl = box.querySelector('.upload-box-title');
        const subEl = box.querySelector('.upload-box-sub');
        const prevEl = box.querySelector('.upload-box-preview');
        const file = input.files && input.files[0];
        if (!file) return;

        if (titleEl) titleEl.textContent = file.name;
        if (subEl) {
          const kb = file.size / 1024;
          subEl.textContent = kb >= 1024 ? (kb / 1024).toFixed(2) + ' MB · Sẵn sàng tải lên' : Math.round(kb) + ' KB · Sẵn sàng tải lên';
        }
        if (prevEl && file.type && file.type.startsWith('image/')) {
          const reader = new FileReader();
          reader.onload = (e) => {
            prevEl.innerHTML = '<img src="' + e.target.result + '" alt="Preview">';
          };
          reader.readAsDataURL(file);
        }
      });
    });
  }

  // Auto-filter Debounced Search for Toolbar Forms (PJAX-aware, preserves focus)
  function initAutoFilterForms() {
    const focusKey = 'prism_auto_search_focus';
    const restorePath = (() => {
      try {
        const val = sessionStorage.getItem(focusKey);
        if (val) sessionStorage.removeItem(focusKey);
        return val;
      } catch (e) {
        return null;
      }
    })();

    document.querySelectorAll('form.toolbar-filters input[name="q"], form.table-toolbar input[name="q"]').forEach((input) => {
      const form = input.closest('form');
      if (!form) return;

      const formId = window.location.pathname + (form.querySelector('input[name="tab"]')?.value || '');
      if (restorePath && restorePath === formId) {
        input.focus({ preventScroll: true });
        const len = input.value.length;
        try {
          input.setSelectionRange(len, len);
        } catch (e) {}
      }

      if (input.dataset.prismBound === '1') return;
      input.dataset.prismBound = '1';

      let timer = null;
      let lastVal = input.value;

      input.addEventListener('input', () => {
        clearTimeout(timer);
        if (input.value === lastVal) return;
        timer = setTimeout(() => {
          lastVal = input.value;
          try {
            sessionStorage.setItem(focusKey, formId);
          } catch (e) {}
          submitForm(form);
        }, 420);
      });

      input.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
          clearTimeout(timer);
          try {
            sessionStorage.setItem(focusKey, formId);
          } catch (err) {}
        }
      });
    });
  }

  // Unified Notification Center (idempotent per PJAX Topbar swap)
  function initNotificationCenter() {
    const notifBtn = document.getElementById('prism-notif-btn');
    const notifPop = document.getElementById('prism-notif-popover');
    if (!notifBtn || !notifPop || notifBtn.dataset.prismBound === '1') return;
    notifBtn.dataset.prismBound = '1';

    const apiUrl = notifPop.getAttribute('data-notif-api') || '';
    const dotEl = document.getElementById('prism-notif-badge');
    const pendingCount = parseInt(notifPop.getAttribute('data-pending-count') || '0', 10) || 0;
    const markAllBtn = document.getElementById('prism-notif-mark-all');
    const delAllBtn = document.getElementById('prism-notif-delete-all');
    const listEl = notifPop.querySelector('[data-notif-list]');
    const listCountEl = document.getElementById('prism-notif-list-count');
    const tabUnreadEl = document.getElementById('prism-notif-tab-unread');
    const headActionsEl = document.getElementById('prism-notif-head-actions');
    const popFooterLink = document.getElementById('prism-notif-pop-footer-link');

    function syncCounts(unreadNotifs, totalNotifs) {
      const unread = Math.max(0, Number(unreadNotifs) || 0);
      const total = pendingCount + unread;
      if (dotEl) {
        if (total > 0) {
          dotEl.textContent = String(total);
          dotEl.style.display = 'flex';
        } else {
          dotEl.style.display = 'none';
        }
      }
      document.querySelectorAll('[data-sidebar-notif-count]').forEach((badge) => {
        if (unread > 0) {
          badge.textContent = String(unread);
          badge.style.display = '';
        } else {
          badge.style.display = 'none';
        }
      });
      if (tabUnreadEl) {
        if (unread > 0) {
          tabUnreadEl.textContent = String(unread);
          tabUnreadEl.style.display = '';
        } else {
          tabUnreadEl.style.display = 'none';
        }
      }
      if (listCountEl && typeof totalNotifs === 'number') {
        listCountEl.textContent = String(Math.max(0, totalNotifs));
      }
      if (markAllBtn) {
        markAllBtn.style.display = unread > 0 ? '' : 'none';
      }
      if (delAllBtn && typeof totalNotifs === 'number') {
        delAllBtn.style.display = totalNotifs > 0 ? '' : 'none';
      }
    }

    function ensureEmptyStateIfNeeded() {
      if (!listEl) return;
      const rows = listEl.querySelectorAll('[data-notif-id]');
      if (rows.length === 0) {
        listEl.innerHTML = '<div class="notif-empty">Không có thông báo nào.</div>';
      }
    }

    notifBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      const accMenu = document.getElementById('prism-account-dropdown');
      if (accMenu) accMenu.classList.remove('open');
      notifPop.classList.toggle('open');
    });

    notifPop.addEventListener('click', async (e) => {
      // Switch Admin Notification Popover tabs without closing popover
      const popTabBtn = e.target.closest('[data-notif-pop-tab]');
      if (popTabBtn) {
        e.preventDefault();
        e.stopPropagation();
        const targetTab = popTabBtn.getAttribute('data-notif-pop-tab') || 'new';
        notifPop.querySelectorAll('[data-notif-pop-tab]').forEach((btn) => {
          const isAct = btn.getAttribute('data-notif-pop-tab') === targetTab;
          btn.classList.toggle('active', isAct);
          btn.setAttribute('aria-selected', isAct ? 'true' : 'false');
        });
        notifPop.querySelectorAll('[data-notif-pop-panel]').forEach((panel) => {
          panel.style.display = panel.getAttribute('data-notif-pop-panel') === targetTab ? '' : 'none';
        });
        if (headActionsEl) {
          headActionsEl.style.display = targetTab === 'new' ? '' : 'none';
        }
        if (popFooterLink) {
          const nextHref = targetTab === 'pending'
            ? popFooterLink.getAttribute('data-href-pending')
            : popFooterLink.getAttribute('data-href-new');
          if (nextHref) popFooterLink.setAttribute('href', nextHref);
          popFooterLink.textContent = targetTab === 'pending' ? 'Xem toàn bộ mục cần duyệt →' : 'Xem tất cả thông báo →';
        }
        return;
      }

      const readBtn = e.target.closest('[data-mark-read-id]');
      if (readBtn && apiUrl) {
        e.preventDefault();
        e.stopPropagation();
        const id = readBtn.getAttribute('data-mark-read-id');
        if (!id) return;
        try {
          const res = await fetch(apiUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: new URLSearchParams({ action: 'mark_read', ma_thong_bao: id }).toString(),
          });
          const data = await res.json();
          if (data.ok) {
            const row = readBtn.closest('.notif-row');
            if (row) {
              row.classList.remove('is-unread');
              const dotBullet = row.querySelector('.notif-unread-bullet');
              if (dotBullet) dotBullet.remove();
            }
            readBtn.remove();
            syncCounts(Number(data.unread || 0), typeof data.total === 'number' ? data.total : undefined);
          }
        } catch (err) {}
        return;
      }

      const delBtn = e.target.closest('[data-delete-notif-id]');
      if (delBtn && apiUrl) {
        e.preventDefault();
        e.stopPropagation();
        const id = delBtn.getAttribute('data-delete-notif-id');
        if (!id) return;
        try {
          const res = await fetch(apiUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: new URLSearchParams({ action: 'delete_one', ma_thong_bao: id }).toString(),
          });
          const data = await res.json();
          if (data.ok) {
            const row = delBtn.closest('.notif-row');
            if (row) row.remove();
            ensureEmptyStateIfNeeded();
            syncCounts(Number(data.unread || 0), Number(data.total || 0));
          }
        } catch (err) {}
        return;
      }

      // Clickable notification row -> mark read (keepalive) + close popover + navigate (PJAX-safe)
      if (e.target.closest('button, a')) return;
      const clickableRow = e.target.closest('.notif-row[data-notif-href]');
      if (clickableRow) {
        const href = clickableRow.getAttribute('data-notif-href') || '';
        const notifId = clickableRow.getAttribute('data-notif-id') || '';
        if (clickableRow.classList.contains('is-unread') && notifId && apiUrl) {
          clickableRow.classList.remove('is-unread');
          const dotBullet = clickableRow.querySelector('.notif-unread-bullet');
          if (dotBullet) dotBullet.remove();
          const inlineReadBtn = clickableRow.querySelector('[data-mark-read-id]');
          if (inlineReadBtn) inlineReadBtn.remove();
          const curDisplayed = dotEl && dotEl.style.display !== 'none' ? (parseInt(dotEl.textContent || '0', 10) || 0) : 0;
          const nextUnread = Math.max(0, curDisplayed - pendingCount - 1);
          syncCounts(nextUnread);
          try {
            fetch(apiUrl, {
              method: 'POST',
              keepalive: true,
              credentials: 'same-origin',
              headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
              body: new URLSearchParams({ action: 'mark_read', ma_thong_bao: notifId }).toString(),
            }).catch(() => {});
          } catch (err) {}
        }
        notifPop.classList.remove('open');
        if (href) {
          if (window.PRISMPjax && typeof window.PRISMPjax.navigate === 'function' && window.PRISMPjax.canInterceptUrl(href)) {
            window.PRISMPjax.navigate(href);
          } else {
            window.location.href = href;
          }
        }
      }
    });

    notifPop.addEventListener('keydown', (e) => {
      if (e.key !== 'Enter' && e.key !== ' ') return;
      const clickableRow = e.target.closest('.notif-row[data-notif-href]');
      if (clickableRow && !e.target.closest('button, a')) {
        e.preventDefault();
        clickableRow.click();
      }
    });

    if (markAllBtn && apiUrl) {
      markAllBtn.addEventListener('click', async (e) => {
        e.stopPropagation();
        try {
          const res = await fetch(apiUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: new URLSearchParams({ action: 'mark_all_read' }).toString(),
          });
          const data = await res.json();
          if (data.ok) {
            notifPop.querySelectorAll('.notif-row.is-unread').forEach((r) => r.classList.remove('is-unread'));
            notifPop.querySelectorAll('.notif-unread-bullet').forEach((b) => b.remove());
            notifPop.querySelectorAll('[data-mark-read-id]').forEach((b) => b.remove());
            syncCounts(0, typeof data.total === 'number' ? data.total : undefined);
            toast('success', 'Đã đánh dấu toàn bộ thông báo là đã đọc.');
          }
        } catch (err) {}
      });
    }

    if (delAllBtn && apiUrl) {
      delAllBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        showConfirm(
          'Xóa tất cả thông báo',
          'Toàn bộ thông báo trong hộp thư của tài khoản hiện tại sẽ bị xóa vĩnh viễn.',
          'Xóa tất cả',
          true,
          async () => {
            try {
              const res = await fetch(apiUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: new URLSearchParams({ action: 'delete_all' }).toString(),
              });
              const data = await res.json();
              if (data.ok) {
                if (listEl) {
                  listEl.innerHTML = '<div class="notif-empty">Không có thông báo nào.</div>';
                }
                syncCounts(0, 0);
                toast('success', 'Đã xóa toàn bộ thông báo.');
              }
            } catch (err) {}
          }
        );
      });
    }
  }

  function initAccountDropdown() {
    const accBtn = document.getElementById('prism-avatar-btn');
    const accMenu = document.getElementById('prism-account-dropdown');
    if (!accBtn || !accMenu || accBtn.dataset.prismBound === '1') return;
    accBtn.dataset.prismBound = '1';

    accBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      const np = document.getElementById('prism-notif-popover');
      if (np) np.classList.remove('open');
      accMenu.classList.toggle('open');
    });
  }

  function initThemeControls() {
    updateThemeToggleUI();
    document.querySelectorAll('[data-theme-toggle]').forEach((btn) => {
      if (btn.dataset.prismBound === '1') return;
      btn.dataset.prismBound = '1';
      btn.addEventListener('click', toggleTheme);
    });
    document.querySelectorAll('[data-theme-choice]').forEach((card) => {
      if (card.dataset.prismBound === '1') return;
      card.dataset.prismBound = '1';
      card.addEventListener('click', () => {
        const target = card.getAttribute('data-theme-choice');
        setTheme(target);
        toast('success', target === 'light' ? 'Đã chuyển sang Chế độ Sáng (Dịu mắt).' : 'Đã chuyển sang Chế độ Tối (Mặc định).');
      });
    });
  }

  // Password UX: Eye Toggle + Live 4-Bar Strength Meter + Checklist + Confirm Match
  function evaluatePassword(val) {
    const hasLen = val.length >= 8;
    const hasLetter = /[A-Za-z]/.test(val);
    const hasDigit = /[0-9]/.test(val);
    const hasLower = /[a-z]/.test(val);
    const hasUpper = /[A-Z]/.test(val);
    const hasSpecial = /[^A-Za-z0-9]/.test(val);
    const hasBonus = hasUpper || hasSpecial;

    let level = 0;
    let label = 'Nhập mật khẩu để kiểm tra độ mạnh';

    if (val.length > 0) {
      if (!(hasLen && hasLetter && hasDigit)) {
        level = 1;
        label = 'Độ bảo mật: Yếu — Chưa đủ điều kiện';
      } else if (val.length >= 10 && hasLower && hasUpper && hasDigit && hasSpecial) {
        level = 4;
        label = 'Độ bảo mật: Mạnh — Rất an toàn';
      } else if (val.length >= 10 && hasDigit && ((hasLower && hasUpper) || (hasLetter && hasSpecial))) {
        level = 3;
        label = 'Độ bảo mật: Khá — Bảo mật tốt';
      } else {
        level = 2;
        label = 'Độ bảo mật: Trung bình — Đã đạt chuẩn';
      }
    }

    return {
      level,
      label,
      rules: {
        len: hasLen,
        letter: hasLetter,
        digit: hasDigit,
        bonus: hasBonus,
      },
    };
  }

  function updatePasswordMatch(confirmInput) {
    const targetId = confirmInput.getAttribute('data-pwd-confirm-for');
    if (!targetId) return;
    const srcInput = document.getElementById(targetId);
    const statusEl = document.querySelector('[data-pwd-match-for="' + targetId + '"]');
    if (!srcInput || !statusEl) return;

    const confirmVal = confirmInput.value;
    if (confirmVal === '') {
      statusEl.textContent = '';
      statusEl.className = 'pwd-match-status';
      return;
    }

    if (confirmVal === srcInput.value) {
      statusEl.textContent = '✓ Mật khẩu xác nhận đã khớp';
      statusEl.className = 'pwd-match-status is-match';
    } else {
      statusEl.textContent = '✕ Mật khẩu xác nhận chưa khớp';
      statusEl.className = 'pwd-match-status is-mismatch';
    }
  }

  function initPasswordWidgets() {
    // 1. Eye Show/Hide toggle buttons on every password field
    document.querySelectorAll('[data-pwd-toggle]').forEach((btn) => {
      if (btn.dataset.prismBound === '1') return;
      btn.dataset.prismBound = '1';

      btn.addEventListener('click', () => {
        const wrap = btn.closest('.pwd-input-wrap');
        const input = wrap ? wrap.querySelector('input') : null;
        if (!input) return;

        const isHidden = input.type === 'password';
        input.type = isHidden ? 'text' : 'password';

        const eyeShow = btn.querySelector('.pwd-eye-show');
        const eyeHide = btn.querySelector('.pwd-eye-hide');
        if (eyeShow) eyeShow.style.display = isHidden ? 'none' : 'inline-flex';
        if (eyeHide) eyeHide.style.display = isHidden ? 'inline-flex' : 'none';

        const nextLabel = isHidden ? 'Ẩn mật khẩu' : 'Hiện mật khẩu';
        btn.setAttribute('aria-label', nextLabel);
        btn.setAttribute('title', nextLabel);
        btn.setAttribute('aria-pressed', isHidden ? 'true' : 'false');
        btn.classList.toggle('is-visible', isHidden);
      });
    });

    // 2. Live 4-bar strength meter + 2-column checklist
    document.querySelectorAll('input[data-pwd-strength]').forEach((input) => {
      if (input.dataset.prismStrengthBound === '1') return;
      input.dataset.prismStrengthBound = '1';

      // Custom validation message without native hover tooltip overlapping strength meter
      const customMsg = input.getAttribute('data-validation-msg') || '';
      if (customMsg) {
        input.addEventListener('invalid', () => {
          if (input.validity.patternMismatch || input.validity.tooShort) {
            input.setCustomValidity(customMsg);
          } else {
            input.setCustomValidity('');
          }
        });
        input.addEventListener('input', () => input.setCustomValidity(''));
      }

      const meterId = input.getAttribute('data-pwd-strength');
      const meterEl = meterId ? document.querySelector('[data-pwd-meter="' + meterId + '"]') : null;
      if (!meterEl) return;

      const labelEl = meterEl.querySelector('[data-pwd-label]');
      const ruleEls = {
        len: meterEl.querySelector('[data-rule="len"]'),
        letter: meterEl.querySelector('[data-rule="letter"]'),
        digit: meterEl.querySelector('[data-rule="digit"]'),
        bonus: meterEl.querySelector('[data-rule="bonus"]'),
      };

      const render = () => {
        const res = evaluatePassword(input.value || '');
        meterEl.setAttribute('data-level', String(res.level));
        if (labelEl) labelEl.textContent = res.label;

        Object.keys(ruleEls).forEach((key) => {
          const li = ruleEls[key];
          if (!li) return;
          const met = !!res.rules[key];
          li.classList.toggle('is-met', met);
          const icon = li.querySelector('.pwd-rule-icon');
          if (icon) icon.textContent = met ? '✓' : '○';
        });

        // Also re-sync linked confirm password input if user already typed in it
        if (input.id) {
          document.querySelectorAll('input[data-pwd-confirm-for="' + input.id + '"]').forEach((cInput) => {
            updatePasswordMatch(cInput);
          });
        }
      };

      input.addEventListener('input', render);
      render();
    });

    // 3. Live Confirm Password match indicator
    document.querySelectorAll('input[data-pwd-confirm-for]').forEach((confirmInput) => {
      if (confirmInput.dataset.prismMatchBound === '1') return;
      confirmInput.dataset.prismMatchBound = '1';

      confirmInput.addEventListener('input', () => updatePasswordMatch(confirmInput));
      updatePasswordMatch(confirmInput);
    });
  }

  // Global Spotify-Style Topbar Search (350ms debounced PJAX -> customer/search.php, keeps audio uninterrupted)
  function initGlobalSearch() {
    const form = document.getElementById('prism-global-search-form');
    const input = document.getElementById('prism-global-search-input');
    const clearBtn = document.getElementById('prism-global-search-clear');
    if (!form || !input) return;

    const focusKey = 'prism_global_search_focus';
    try {
      const saved = sessionStorage.getItem(focusKey);
      if (saved) {
        sessionStorage.removeItem(focusKey);
        const pos = parseInt(saved, 10);
        input.focus({ preventScroll: true });
        const len = input.value.length;
        const caret = !isNaN(pos) && pos >= 0 && pos <= len ? pos : len;
        try {
          input.setSelectionRange(caret, caret);
        } catch (e) {}
      }
    } catch (e) {}

    if (input.dataset.prismGlobalSearchBound === '1') return;
    input.dataset.prismGlobalSearchBound = '1';

    const syncClearBtn = () => {
      if (clearBtn) clearBtn.classList.toggle('is-visible', input.value.trim().length > 0);
    };
    syncClearBtn();

    let timer = null;
    let lastSubmitted = input.value;

    const triggerSearchNav = (val) => {
      const actionUrl = new URL(form.getAttribute('action') || '/prism/customer/search.php', window.location.href);
      const trimmed = val.trim();
      if (trimmed !== '') {
        actionUrl.searchParams.set('q', trimmed);
        // Preserve active filter chip (songs/artists/albums) if already on search.php
        if (window.location.pathname.toLowerCase().endsWith('/search.php')) {
          const curType = new URLSearchParams(window.location.search).get('type');
          if (curType && curType !== 'all') {
            actionUrl.searchParams.set('type', curType);
          }
        }
      }
      try {
        sessionStorage.setItem(focusKey, String(input.selectionStart != null ? input.selectionStart : input.value.length));
      } catch (e) {}

      if (window.PRISMPjax && typeof window.PRISMPjax.navigate === 'function') {
        const isSameSearchPage = window.location.pathname.toLowerCase().endsWith('/search.php');
        window.PRISMPjax.navigate(actionUrl.href, {
          historyMode: isSameSearchPage ? 'replace' : 'push',
        });
      } else {
        window.location.href = actionUrl.href;
      }
    };

    input.addEventListener('input', () => {
      syncClearBtn();
      clearTimeout(timer);
      const val = input.value;
      if (val === lastSubmitted) return;
      timer = setTimeout(() => {
        lastSubmitted = val;
        if (val.trim() === '' && !window.location.pathname.toLowerCase().endsWith('/search.php')) {
          return;
        }
        triggerSearchNav(val);
      }, 350);
    });

    form.addEventListener('submit', (ev) => {
      ev.preventDefault();
      clearTimeout(timer);
      lastSubmitted = input.value;
      triggerSearchNav(input.value);
    });

    if (clearBtn && clearBtn.dataset.prismBound !== '1') {
      clearBtn.dataset.prismBound = '1';
      clearBtn.addEventListener('click', () => {
        clearTimeout(timer);
        input.value = '';
        lastSubmitted = '';
        syncClearBtn();
        input.focus({ preventScroll: true });
        if (window.location.pathname.toLowerCase().endsWith('/search.php')) {
          triggerSearchNav('');
        }
      });
    }
  }

  // AJAX Follow / Unfollow Artist Buttons (zero reload, audio keeps playing!)
  function initFollowArtistButtons() {
    document.querySelectorAll('[data-follow-artist]').forEach((btn) => {
      if (btn.dataset.prismBound === '1') return;
      btn.dataset.prismBound = '1';

      btn.addEventListener('click', async (ev) => {
        ev.preventDefault();
        ev.stopPropagation();
        const artistId = parseInt(btn.getAttribute('data-follow-artist') || '0', 10);
        if (!artistId || btn.disabled) return;

        const apiUrl = (window.PRISM_PLAYER_CONFIG && window.PRISM_PLAYER_CONFIG.apiBase) || '/prism/api/music.php';
        btn.disabled = true;
        try {
          const res = await fetch(apiUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: new URLSearchParams({ action: 'toggle_follow_artist', ma_nghe_si: String(artistId) }),
          });
          const data = await res.json();
          if (!data.ok) {
            toast('error', data.error || 'Không thể cập nhật trạng thái theo dõi.');
            return;
          }

          const following = !!data.following;
          document.querySelectorAll('[data-follow-artist="' + artistId + '"]').forEach((b) => {
            b.classList.toggle('is-following', following);
            b.classList.toggle('btn-secondary', following);
            b.classList.toggle('btn-outline', !following);
            b.setAttribute('aria-pressed', following ? 'true' : 'false');
            b.textContent = following ? 'Đang theo dõi' : 'Theo dõi';
          });

          if (typeof data.follower_count === 'number') {
            document.querySelectorAll('[data-follower-count="' + artistId + '"]').forEach((el) => {
              el.textContent = Number(data.follower_count).toLocaleString('vi-VN');
            });
          }
          if (typeof data.user_follow_count === 'number') {
            document.querySelectorAll('[data-user-follow-count]').forEach((el) => {
              el.textContent = String(data.user_follow_count);
            });
          }

          toast(
            following ? 'success' : 'info',
            following
              ? 'Đã theo dõi ' + (data.artist_name || 'nghệ sĩ') + '.'
              : 'Đã bỏ theo dõi ' + (data.artist_name || 'nghệ sĩ') + '.'
          );

          if (!following && btn.getAttribute('data-unfollow-remove-card') === '1') {
            const card = btn.closest('[data-followed-artist-card]');
            if (card) {
              card.style.opacity = '0';
              card.style.transform = 'scale(0.96)';
              setTimeout(() => {
                card.remove();
                const grid = document.getElementById('library-followed-artists-grid');
                if (grid && grid.children.length === 0 && window.PRISMPjax) {
                  window.PRISMPjax.navigate(window.location.href, { historyMode: 'replace' });
                }
              }, 180);
            }
          }
        } catch (e) {
          toast('error', 'Lỗi kết nối khi cập nhật theo dõi nghệ sĩ.');
        } finally {
          if (btn.isConnected) btn.disabled = false;
        }
      });
    });
  }

  // Spotify-Style AJAX Playlist Song Picker & Smart Recommendations (customer/library.php)
  function initPlaylistSongPicker() {
    const picker = document.querySelector('[data-pl-picker]');
    const tbody = document.getElementById('pl-tracks-tbody');
    if (!picker && !tbody) return;

    const escHtml = (s) =>
      String(s || '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
    const escAttr = (s) => escHtml(s).replace(/"/g, '&quot;');

    const updatePlaylistStatsUI = (plId, count, durFmt) => {
      const heroStats = document.getElementById('pl-hero-stats');
      if (heroStats) {
        heroStats.textContent = count + ' bài hát' + (count > 0 && durFmt && durFmt !== '0:00' ? ' · ' + durFmt : '');
      }
      document.querySelectorAll('[data-pl-sidebar-count="' + plId + '"]').forEach((el) => {
        el.textContent = String(count);
      });
      const tblWrap = document.getElementById('pl-tracks-table-wrap');
      const emptyBox = document.getElementById('pl-tracks-empty');
      const playBtn = document.getElementById('pl-play-all-btn');
      const shufBtn = document.getElementById('pl-shuffle-btn');
      if (tblWrap) tblWrap.style.display = count > 0 ? '' : 'none';
      if (emptyBox) emptyBox.style.display = count > 0 ? 'none' : '';
      if (playBtn) playBtn.style.display = count > 0 ? '' : 'none';
      if (shufBtn) shufBtn.style.display = count > 0 ? '' : 'none';
    };

    const renumberPlaylistRows = () => {
      if (!tbody) return;
      tbody.querySelectorAll('tr[data-track-id]').forEach((tr, i) => {
        const num = tr.querySelector('.track-idx-num');
        if (num) num.textContent = String(i + 1);
      });
    };

    const buildPlaylistTrackRow = (track, idxNum, plId, canOffline) => {
      const payload = {
        id: track.id,
        title: track.title,
        artist: track.artist,
        artist_id: track.artist_id || 0,
        artist_url: track.artist_url || null,
        album: track.album || 'Đĩa đơn',
        album_id: track.album_id || null,
        genre: track.genre || '',
        cover: track.cover,
        audio128: track.audio128,
        audio320: track.audio320,
        duration: track.duration || 0,
        plays: track.plays || 0,
        favorited: !!track.favorited,
      };
      const tj = JSON.stringify(payload);
      const heartSvg = '<svg class="prism-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/></svg>';
      const plSvg = '<svg class="prism-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 12H3"/><path d="M16 6H3"/><path d="M16 18H3"/><path d="M18 9v6"/><path d="M21 12h-6"/></svg>';
      const dlSvg = '<svg class="prism-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/></svg>';
      const lockBadge = canOffline
        ? ''
        : '<span class="dl-lock-badge" aria-hidden="true"><svg class="prism-icon" width="8" height="8" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect width="18" height="11" x="3" y="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg></span>';

      const tr = document.createElement('tr');
      tr.setAttribute('data-track-id', String(track.id));
      tr.setAttribute('data-track-json', tj);
      const artistHtml = track.artist_url
        ? '<a class="track-artist-link" href="' + escAttr(track.artist_url) + '">' + escHtml(track.artist) + '</a>'
        : '<div class="track-artist">' + escHtml(track.artist) + '</div>';

      tr.innerHTML =
        '<td class="mono-meta track-idx-cell"><span class="track-idx-num">' + idxNum + '</span><span class="eq-indicator" aria-hidden="true"><i></i><i></i><i></i></span></td>' +
        '<td><div class="track-cell">' +
          '<button type="button" class="track-thumb-play" title="Phát ' + escAttr(track.title) + '"><img class="track-thumb" src="' + escAttr(track.cover) + '" alt=""><span class="track-thumb-overlay" aria-hidden="true">▶</span></button>' +
          '<div class="track-text-col"><button type="button" class="track-name-btn">' + escHtml(track.title) + '</button>' + artistHtml + '</div>' +
        '</div></td>' +
        '<td data-plays-for="' + track.id + '" class="mono-meta" style="text-align:right;color:var(--text-primary);">' + escHtml(track.plays_fmt || '0') + '</td>' +
        '<td class="mono-meta" style="text-align:right;">' + escHtml(track.duration_fmt || '0:00') + '</td>' +
        '<td style="text-align:right;"><div class="track-actions">' +
          '<button type="button" class="mini-btn play-btn">▶ Phát</button>' +
          '<button type="button" class="mini-btn heart-btn track-like-btn ' + (track.favorited ? 'fav-active' : '') + '" data-fav-song="' + track.id + '" title="Yêu thích">' + heartSvg + '</button>' +
          '<button type="button" class="mini-btn track-icon-btn js-add-pl-modal" title="Thêm vào Playlist">' + plSvg + '</button>' +
          '<button type="button" class="mini-btn js-open-lyrics" title="Xem lời bài hát">Lời</button>' +
          '<button type="button" class="mini-btn track-icon-btn' + (canOffline ? '' : ' is-locked') + ' js-dl-btn" title="' + (canOffline ? 'Tải ngoại tuyến (320kbps)' : 'Nâng cấp gói trả phí để tải nhạc ngoại tuyến') + '"><span class="dl-btn-icon">' + dlSvg + lockBadge + '</span></button>' +
          '<button type="button" class="mini-btn" data-pl-remove-song="' + track.id + '" data-pl-id="' + plId + '" title="Xóa khỏi playlist">Xóa</button>' +
        '</div></td>';

      tr.querySelectorAll('.track-thumb-play, .track-name-btn, .play-btn').forEach((b) => {
        b.addEventListener('click', () => window.PRISMPlayer && window.PRISMPlayer.playTrack(payload));
      });
      const heartBtn = tr.querySelector('.heart-btn');
      if (heartBtn) heartBtn.addEventListener('click', () => window.PRISMPlayer && window.PRISMPlayer.toggleFavorite(track.id));
      const plModalBtn = tr.querySelector('.js-add-pl-modal');
      if (plModalBtn) plModalBtn.addEventListener('click', () => window.PRISMPlayer && window.PRISMPlayer.openAddToPlaylist(track.id));
      const lyrBtn = tr.querySelector('.js-open-lyrics');
      if (lyrBtn) lyrBtn.addEventListener('click', () => window.PRISMPlayer && window.PRISMPlayer.openLyrics(track.id));
      const dlBtn = tr.querySelector('.js-dl-btn');
      if (dlBtn) dlBtn.addEventListener('click', () => window.PRISMPlayer && window.PRISMPlayer.downloadOffline(track.id, track.title));

      return tr;
    };

    // Delegate AJAX Remove from Playlist clicks
    if (tbody && tbody.dataset.prismRemoveBound !== '1') {
      tbody.dataset.prismRemoveBound = '1';
      tbody.addEventListener('click', async (ev) => {
        const remBtn = ev.target.closest('[data-pl-remove-song]');
        if (!remBtn) return;
        const songId = parseInt(remBtn.getAttribute('data-pl-remove-song') || '0', 10);
        const plId = parseInt(remBtn.getAttribute('data-pl-id') || tbody.getAttribute('data-playlist-id') || '0', 10);
        if (!songId || !plId) return;
        const apiUrl = (picker && picker.getAttribute('data-api-url')) || '/prism/api/music.php';
        remBtn.disabled = true;
        try {
          const res = await fetch(apiUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: new URLSearchParams({ action: 'remove_from_playlist', ma_dsp: String(plId), ma_bai_hat: String(songId) }),
          });
          const data = await res.json();
          if (data.ok) {
            const tr = remBtn.closest('tr');
            if (tr) tr.remove();
            renumberPlaylistRows();
            updatePlaylistStatsUI(plId, data.song_count, data.total_duration_fmt);
            if (window.prismPlayer && typeof window.prismPlayer.syncUI === 'function') {
              window.prismPlayer.syncUI();
            }
            toast('info', 'Đã xóa bài hát khỏi playlist.');
            if (picker && typeof picker.__reloadSuggestions === 'function') {
              picker.__reloadSuggestions();
            }
          }
        } catch (e) {
          toast('error', 'Không thể xóa bài hát khỏi playlist.');
          remBtn.disabled = false;
        }
      });
    }

    if (!picker || picker.dataset.prismBound === '1') return;
    picker.dataset.prismBound = '1';

    const workspace = document.getElementById('library-workspace');
    const toggleBtn = document.getElementById('pl-picker-toggle-btn');
    const closeBtn = document.getElementById('pl-picker-close-btn');
    const plId = parseInt(picker.getAttribute('data-pl-picker') || '0', 10);
    const apiUrl = picker.getAttribute('data-api-url') || '/prism/api/music.php';
    const searchInput = document.getElementById('pl-picker-search');
    const clearBtn = document.getElementById('pl-picker-clear');
    const modeLabel = document.getElementById('pl-picker-mode-label');
    const refreshBtn = document.getElementById('pl-picker-refresh');
    const resultsBox = document.getElementById('pl-picker-results');
    if (!plId || !resultsBox) return;

    const setPickerOpen = (open) => {
      if (!workspace) return;
      workspace.classList.toggle('is-picker-open', open);
      if (toggleBtn) {
        toggleBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        toggleBtn.classList.toggle('is-picker-active', open);
      }
      if (open && searchInput) {
        setTimeout(() => {
          try {
            searchInput.focus({ preventScroll: true });
          } catch (e) {}
        }, 60);
      }
    };

    if (toggleBtn && toggleBtn.dataset.prismBound !== '1') {
      toggleBtn.dataset.prismBound = '1';
      toggleBtn.addEventListener('click', () => {
        const isOpen = workspace ? workspace.classList.contains('is-picker-open') : false;
        setPickerOpen(!isOpen);
      });
    }
    if (closeBtn && closeBtn.dataset.prismBound !== '1') {
      closeBtn.dataset.prismBound = '1';
      closeBtn.addEventListener('click', () => setPickerOpen(false));
    }

    let currentOffset = 0;
    let nextOffset = 0;
    let searchTimer = null;

    const loadPickerTracks = async (query, offset) => {
      const qVal = (query || '').trim();
      if (modeLabel) {
        modeLabel.textContent = qVal !== '' ? 'Kết quả tìm kiếm cho "' + qVal + '"' : 'Gợi ý cho playlist này';
      }
      if (refreshBtn) {
        refreshBtn.style.display = qVal !== '' ? 'none' : '';
      }

      try {
        const params = new URLSearchParams({
          action: 'search_tracks_for_playlist',
          ma_dsp: String(plId),
          q: qVal,
          offset: String(offset || 0),
        });
        const res = await fetch(apiUrl + '?' + params.toString(), { credentials: 'same-origin', cache: 'no-store' });
        const data = await res.json();
        if (!data.ok) {
          resultsBox.innerHTML = '<div class="playlist-picker-empty">Không thể tải danh sách bài hát.</div>';
          return;
        }
        nextOffset = data.next_offset || 0;
        const tracks = Array.isArray(data.tracks) ? data.tracks : [];
        if (tracks.length === 0) {
          resultsBox.innerHTML =
            '<div class="playlist-picker-empty">' +
            (qVal !== ''
              ? 'Không tìm thấy bài hát phù hợp (hoặc tất cả đã nằm trong playlist này).'
              : 'Tuyệt vời! Tất cả bài hát hiện có đều đã nằm trong playlist này.') +
            '</div>';
          return;
        }

        const frag = document.createDocumentFragment();
        tracks.forEach((track) => {
          const row = document.createElement('div');
          row.className = 'playlist-picker-row';
          const artistHtml = track.artist_url
            ? '<a class="track-artist-link" href="' + escAttr(track.artist_url) + '">' + escHtml(track.artist) + '</a>'
            : '<span class="track-artist">' + escHtml(track.artist) + '</span>';

          row.innerHTML =
            '<div class="playlist-picker-track">' +
              '<button type="button" class="track-thumb-play" title="Nghe thử ' + escAttr(track.title) + '">' +
                '<img class="track-thumb picker-thumb" src="' + escAttr(track.cover) + '" alt="">' +
                '<span class="track-thumb-overlay" aria-hidden="true">▶</span>' +
              '</button>' +
              '<div class="track-text-col">' +
                '<div class="picker-track-title">' + escHtml(track.title) + '</div>' +
                '<div class="playlist-picker-sub">' + artistHtml + '</div>' +
              '</div>' +
            '</div>' +
            '<div class="playlist-picker-right">' +
              '<button type="button" class="btn btn-outline btn-sm picker-add-btn">+ Thêm</button>' +
            '</div>';

          const playPreview = row.querySelector('.track-thumb-play');
          if (playPreview) {
            playPreview.addEventListener('click', () => {
              if (window.PRISMPlayer) window.PRISMPlayer.playTrack(track);
            });
          }

          const addBtn = row.querySelector('.picker-add-btn');
          if (addBtn) {
            addBtn.addEventListener('click', async () => {
              if (addBtn.disabled) return;
              addBtn.disabled = true;
              addBtn.textContent = 'Đang thêm...';
              try {
                const addRes = await fetch(apiUrl, {
                  method: 'POST',
                  credentials: 'same-origin',
                  headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                  body: new URLSearchParams({ action: 'add_to_playlist', ma_dsp: String(plId), ma_bai_hat: String(track.id) }),
                });
                const addData = await addRes.json();
                if (!addData.ok) {
                  addBtn.disabled = false;
                  addBtn.textContent = '+ Thêm';
                  toast('error', addData.error || 'Không thể thêm bài hát.');
                  return;
                }

                addBtn.textContent = 'Đã thêm ✓';
                addBtn.classList.remove('btn-outline');
                addBtn.classList.add('btn-secondary', 'is-added');

                if (addData.track && tbody) {
                  const canOff = tbody.getAttribute('data-can-offline') === '1';
                  const newRow = buildPlaylistTrackRow(addData.track, addData.song_count || (tbody.children.length + 1), plId, canOff);
                  tbody.appendChild(newRow);
                  renumberPlaylistRows();
                }
                updatePlaylistStatsUI(plId, addData.song_count, addData.total_duration_fmt);
                if (window.prismPlayer && typeof window.prismPlayer.syncUI === 'function') {
                  window.prismPlayer.syncUI();
                }
                toast('success', 'Đã thêm "' + track.title + '" vào playlist.');
              } catch (e) {
                addBtn.disabled = false;
                addBtn.textContent = '+ Thêm';
                toast('error', 'Lỗi kết nối khi thêm bài hát.');
              }
            });
          }

          frag.appendChild(row);
        });

        resultsBox.innerHTML = '';
        resultsBox.appendChild(frag);
      } catch (e) {
        resultsBox.innerHTML = '<div class="playlist-picker-empty">Lỗi kết nối máy chủ.</div>';
      }
    };

    picker.__reloadSuggestions = () => loadPickerTracks(searchInput ? searchInput.value : '', currentOffset);

    if (searchInput) {
      searchInput.addEventListener('input', () => {
        if (clearBtn) clearBtn.classList.toggle('is-visible', searchInput.value.trim().length > 0);
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => {
          currentOffset = 0;
          loadPickerTracks(searchInput.value, 0);
        }, 250);
      });
    }
    if (clearBtn && searchInput) {
      clearBtn.addEventListener('click', () => {
        searchInput.value = '';
        clearBtn.classList.remove('is-visible');
        searchInput.focus({ preventScroll: true });
        currentOffset = 0;
        loadPickerTracks('', 0);
      });
    }
    if (refreshBtn) {
      refreshBtn.addEventListener('click', () => {
        currentOffset = nextOffset;
        loadPickerTracks('', currentOffset);
      });
    }

    loadPickerTracks('', 0);
  }

  // Clickable full-page Notification Cards (customer/notifications.php — matches Bell Popover navigation!)
  function initNotificationsPage() {
    const listWrap = document.getElementById('prism-notif-page-list');
    if (!listWrap || listWrap.dataset.prismBound === '1') return;
    listWrap.dataset.prismBound = '1';

    const apiUrl = listWrap.getAttribute('data-notif-api') || '/prism/api/notifications.php';
    const handleCardActivate = (card) => {
      const href = card.getAttribute('data-notif-href') || '';
      const notifId = card.getAttribute('data-notif-id') || '';
      if (card.classList.contains('is-unread') && notifId && apiUrl) {
        card.classList.remove('is-unread');
        const newBadge = card.querySelector('[data-notif-new-badge]');
        if (newBadge) newBadge.remove();
        const dotEl = document.getElementById('prism-notif-badge');
        if (dotEl && dotEl.style.display !== 'none') {
          const cur = Math.max(0, (parseInt(dotEl.textContent || '0', 10) || 0) - 1);
          if (cur > 0) {
            dotEl.textContent = String(cur);
          } else {
            dotEl.style.display = 'none';
          }
        }
        document.querySelectorAll('[data-sidebar-notif-count]').forEach((badge) => {
          const cur = Math.max(0, (parseInt(badge.textContent || '0', 10) || 0) - 1);
          if (cur > 0) {
            badge.textContent = String(cur);
          } else {
            badge.style.display = 'none';
          }
        });
        try {
          fetch(apiUrl, {
            method: 'POST',
            keepalive: true,
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: new URLSearchParams({ action: 'mark_read', ma_thong_bao: notifId }).toString(),
          }).catch(() => {});
        } catch (err) {}
      }

      if (href) {
        let targetPath = '';
        try {
          targetPath = new URL(href, window.location.href).pathname;
        } catch (e) {}
        if (targetPath && targetPath !== window.location.pathname) {
          if (window.PRISMPjax && typeof window.PRISMPjax.navigate === 'function' && window.PRISMPjax.canInterceptUrl(href)) {
            window.PRISMPjax.navigate(href);
          } else {
            window.location.href = href;
          }
        }
      }
    };

    listWrap.addEventListener('click', (e) => {
      if (e.target.closest('button, a, form, .notif-row-actions')) return;
      const card = e.target.closest('.notif-page-card[data-notif-href]');
      if (card) handleCardActivate(card);
    });

    listWrap.addEventListener('keydown', (e) => {
      if (e.key !== 'Enter' && e.key !== ' ') return;
      if (e.target.closest('button, a, form, .notif-row-actions')) return;
      const card = e.target.closest('.notif-page-card[data-notif-href]');
      if (card) {
        e.preventDefault();
        handleCardActivate(card);
      }
    });
  }

  // Shared Lyrics Viewer Modal (Provider & Admin portals)
  let activeLyricsTrack = null;

  function blurActiveButton(triggerEl) {
    try {
      if (triggerEl && typeof triggerEl.blur === 'function') triggerEl.blur();
      const ae = document.activeElement;
      if (ae && ae instanceof HTMLElement && (ae.tagName === 'BUTTON' || ae.getAttribute('role') === 'button')) {
        ae.blur();
      }
    } catch (e) {}
  }

  function closeLyricsModal() {
    closeModal('prism-lyrics-modal');
    const ppLyrBtn = document.getElementById('pp-lyrics-btn');
    if (ppLyrBtn) ppLyrBtn.classList.remove('is-active');
  }

  function openLyricsModal(track, triggerEl) {
    blurActiveButton(triggerEl);
    const modal = document.getElementById('prism-lyrics-modal');
    if (!modal || !track) return;
    activeLyricsTrack = track;

    const elCover = document.getElementById('plm-cover');
    const elTitle = document.getElementById('plm-title');
    const elArtist = document.getElementById('plm-artist');
    const elStatus = document.getElementById('plm-status');
    const elBody = document.getElementById('plm-body');
    const elCopy = document.getElementById('plm-copy-btn');
    const elEdit = document.getElementById('plm-edit-btn');

    if (elCover && track.cover) elCover.src = track.cover;
    if (elTitle) elTitle.textContent = track.title || 'Lời bài hát';
    if (elArtist) elArtist.textContent = track.artist || '—';
    if (elStatus) {
      elStatus.textContent = track.statusLabel || '';
      elStatus.className = 'badge ' + (track.statusClass || 'badge-muted');
      elStatus.style.display = track.statusLabel ? '' : 'none';
    }

    const rawLyrics = String(track.lyrics || '').trim();
    if (elBody) {
      elBody.innerHTML = '';
      if (rawLyrics !== '') {
        const pre = document.createElement('div');
        pre.className = 'lyrics-modal-text';
        pre.textContent = rawLyrics;
        elBody.appendChild(pre);
      } else {
        const empty = document.createElement('div');
        empty.className = 'lyrics-modal-empty';
        empty.textContent = 'Bài hát chưa có lời';
        elBody.appendChild(empty);
      }
      elBody.scrollTop = 0;
    }

    if (elCopy) {
      elCopy.style.display = rawLyrics !== '' ? '' : 'none';
      elCopy.onclick = () => {
        blurActiveButton(elCopy);
        const onCopied = () => toast('success', 'Đã sao chép lời bài hát.');
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
          navigator.clipboard.writeText(rawLyrics).then(onCopied).catch(() => {
            const ta = document.createElement('textarea');
            ta.value = rawLyrics;
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            try { document.execCommand('copy'); onCopied(); } catch (e) {}
            ta.remove();
          });
        } else {
          const ta = document.createElement('textarea');
          ta.value = rawLyrics;
          ta.style.position = 'fixed';
          ta.style.opacity = '0';
          document.body.appendChild(ta);
          ta.select();
          try { document.execCommand('copy'); onCopied(); } catch (e) {}
          ta.remove();
        }
      };
    }

    if (elEdit) {
      const canProvEdit = !!(track.editObj && document.getElementById('prov-song-drawer') && typeof window.openProvSongDrawer === 'function');
      const canAdminEdit = !!(track.editObj && document.getElementById('song-drawer') && typeof window.openSongDrawer === 'function');
      if (canProvEdit || canAdminEdit) {
        elEdit.style.display = '';
        elEdit.onclick = () => {
          blurActiveButton(elEdit);
          closeLyricsModal();
          if (canProvEdit) window.openProvSongDrawer(track.editObj);
          else if (canAdminEdit) window.openSongDrawer(track.editObj);
        };
      } else {
        elEdit.style.display = 'none';
        elEdit.onclick = null;
      }
    }

    openModal('prism-lyrics-modal');
    const ppLyrBtn = document.getElementById('pp-lyrics-btn');
    if (ppLyrBtn) ppLyrBtn.classList.add('is-active');
  }

  function toggleLyricsModal(track, triggerEl) {
    const modal = document.getElementById('prism-lyrics-modal');
    if (modal && modal.classList.contains('open')) {
      if (!track || (activeLyricsTrack && String(activeLyricsTrack.id) === String(track.id))) {
        blurActiveButton(triggerEl);
        closeLyricsModal();
        return;
      }
    }
    if (track) openLyricsModal(track, triggerEl);
  }

  // Persistent Bottom Preview Audio Player (shared by Provider & Admin portals, mounted outside PJAX)
  function initProviderPreviewPlayer() {
    const bar = document.getElementById('provider-preview-player');
    const audio = document.getElementById('prov-preview-audio');
    if (!bar || !audio || window.__PRISM_PROV_PLAYER_MOUNTED__) return;
    window.__PRISM_PROV_PLAYER_MOUNTED__ = true;

    const elThumb = document.getElementById('pp-thumb');
    const elTitle = document.getElementById('pp-title');
    const elArtist = document.getElementById('pp-artist');
    const elStatus = document.getElementById('pp-status-badge');
    const elPlay = document.getElementById('pp-play-btn');
    const elSeek = document.getElementById('pp-seek');
    const elCur = document.getElementById('pp-cur-time');
    const elTot = document.getElementById('pp-tot-time');
    const elLyrics = document.getElementById('pp-lyrics-btn');
    const elMute = document.getElementById('pp-mute-btn');
    const elVol = document.getElementById('pp-volume');
    const elClose = document.getElementById('pp-close-btn');

    let currentTrack = null;
    let savedVol = 0.8;
    let isMuted = false;

    const VOL_SVGS = {
      mute: '<svg class="prism-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><line x1="22" x2="16" y1="9" y2="15"/><line x1="16" x2="22" y1="9" y2="15"/></svg>',
      high: '<svg class="prism-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07"/><path d="M19.07 4.93a10 10 0 0 1 0 14.14"/></svg>',
    };

    const setRangeFill = (slider, pct) => {
      if (!slider) return;
      const clamped = Math.max(0, Math.min(100, Number(pct) || 0));
      slider.style.setProperty('--range-pct', clamped.toFixed(2) + '%');
    };

    const syncVolumeUI = () => {
      const eff = isMuted ? 0 : savedVol;
      audio.volume = eff;
      if (elVol) {
        elVol.value = String(eff);
        setRangeFill(elVol, eff * 100);
      }
      if (elMute) {
        elMute.classList.toggle('is-muted', eff <= 0.001);
        elMute.innerHTML = eff <= 0.001 ? VOL_SVGS.mute : VOL_SVGS.high;
      }
    };

    const togglePlayPause = () => {
      if (!currentTrack || !audio.src) return;
      if (audio.paused) audio.play().catch(() => {});
      else audio.pause();
    };

    const toggleMute = () => {
      if (isMuted || audio.volume <= 0.001) {
        isMuted = false;
        if (savedVol <= 0.05) savedVol = 0.7;
      } else {
        savedVol = audio.volume > 0 ? audio.volume : savedVol;
        isMuted = true;
      }
      syncVolumeUI();
    };

    const stepVolume = (delta) => {
      const base = isMuted ? 0 : (audio.volume > 0 ? audio.volume : savedVol);
      const next = Math.max(0, Math.min(1, Math.round((base + delta) * 100) / 100));
      if (next <= 0.001) {
        isMuted = true;
      } else {
        isMuted = false;
        savedVol = next;
      }
      syncVolumeUI();
    };

    const seekBy = (deltaSec) => {
      if (!currentTrack || !audio.src) return;
      const dur = isFinite(audio.duration) && audio.duration > 0
        ? audio.duration
        : Number(currentTrack.duration || 0);
      if (dur <= 0) return;
      const nextTime = Math.max(0, Math.min(dur, (audio.currentTime || 0) + deltaSec));
      if (isFinite(audio.duration) && audio.duration > 0) {
        audio.currentTime = nextTime;
      }
      if (elCur) elCur.textContent = fmtSec(nextTime);
      if (elSeek) {
        const pct = (nextTime / dur) * 100;
        elSeek.value = String(pct);
        setRangeFill(elSeek, pct);
      }
    };

    const syncRowButtons = () => {
      const playingId = currentTrack && !audio.paused && !audio.ended ? String(currentTrack.id) : '';
      const activeId = currentTrack ? String(currentTrack.id) : '';
      document.querySelectorAll('[data-prov-preview-id]').forEach((btn) => {
        const bid = btn.getAttribute('data-prov-preview-id') || '';
        const isPlayingThis = playingId !== '' && bid === playingId;
        const isActiveThis = activeId !== '' && bid === activeId;
        btn.classList.toggle('is-playing', isPlayingThis);
        btn.classList.toggle('is-loaded', isActiveThis);
        const iconSpan = btn.querySelector('.pp-row-icon');
        const labelSpan = btn.querySelector('.pp-row-label');
        if (iconSpan) iconSpan.textContent = isPlayingThis ? '❚❚' : '▶';
        if (labelSpan) labelSpan.textContent = isPlayingThis ? 'Tạm dừng' : 'Nghe thử';
      });
    };

    const openBar = (track, triggerEl) => {
      blurActiveButton(triggerEl);
      currentTrack = track;
      if (elThumb && track.cover) elThumb.src = track.cover;
      if (elTitle) elTitle.textContent = track.title || 'Tác phẩm';
      if (elArtist) elArtist.textContent = track.artist || '—';
      if (elStatus) {
        elStatus.textContent = track.statusLabel || '';
        elStatus.className = 'badge ' + (track.statusClass || 'badge-muted');
      }
      if (elTot) elTot.textContent = fmtSec(track.duration || 0);
      if (elCur) elCur.textContent = '0:00';
      if (elSeek) {
        elSeek.value = '0';
        setRangeFill(elSeek, 0);
      }
      bar.classList.add('is-open');
      bar.setAttribute('aria-hidden', 'false');
      document.body.classList.add('has-provider-preview');

      audio.pause();
      audio.currentTime = 0;
      audio.src = track.audioUrl || '';
      audio.load();
      audio.play().catch(() => {});
      syncRowButtons();

      // If lyrics modal is already open, refresh its contents to the newly selected song
      const lyrModal = document.getElementById('prism-lyrics-modal');
      if (lyrModal && lyrModal.classList.contains('open')) {
        openLyricsModal(track);
      }
    };

    const closeBar = () => {
      blurActiveButton(elClose);
      audio.pause();
      audio.removeAttribute('src');
      audio.load();
      currentTrack = null;
      bar.classList.remove('is-open');
      bar.setAttribute('aria-hidden', 'true');
      document.body.classList.remove('has-provider-preview');
      if (elPlay) elPlay.textContent = '▶';
      closeLyricsModal();
      syncRowButtons();
    };

    if (elPlay) {
      elPlay.addEventListener('click', () => {
        blurActiveButton(elPlay);
        togglePlayPause();
      });
    }
    if (elSeek) {
      elSeek.addEventListener('input', () => {
        const dur = isFinite(audio.duration) && audio.duration > 0 ? audio.duration : (currentTrack ? Number(currentTrack.duration || 0) : 0);
        const pct = parseFloat(elSeek.value || '0');
        setRangeFill(elSeek, pct);
        if (dur > 0) {
          const target = (pct / 100) * dur;
          if (isFinite(audio.duration) && audio.duration > 0) audio.currentTime = target;
          if (elCur) elCur.textContent = fmtSec(target);
        }
      });
      elSeek.addEventListener('change', () => elSeek.blur());
    }
    if (elLyrics) {
      elLyrics.addEventListener('click', () => {
        blurActiveButton(elLyrics);
        if (!currentTrack) return;
        toggleLyricsModal(currentTrack, elLyrics);
      });
    }
    if (elMute) {
      elMute.addEventListener('click', () => {
        blurActiveButton(elMute);
        toggleMute();
      });
    }
    if (elVol) {
      elVol.addEventListener('input', () => {
        const v = parseFloat(elVol.value || '0');
        if (v <= 0.001) isMuted = true;
        else { isMuted = false; savedVol = v; }
        syncVolumeUI();
      });
      elVol.addEventListener('change', () => elVol.blur());
    }
    if (elClose) elClose.addEventListener('click', closeBar);

    // Global capture-phase keyboard shortcuts for Provider & Admin Preview Bar
    document.addEventListener('keydown', (e) => {
      if (!bar.classList.contains('is-open') || !currentTrack) return;
      if (e.ctrlKey || e.metaKey || e.altKey) return;

      const t = e.target;
      if (t instanceof Element) {
        const tag = t.tagName;
        if (tag === 'TEXTAREA' || tag === 'SELECT' || t.isContentEditable) return;
        if (tag === 'INPUT') {
          const itype = (t.getAttribute('type') || 'text').toLowerCase();
          // Allow keyboard shortcuts only if not typing in a text/number/date/search field
          if (itype !== 'range' && itype !== 'button' && itype !== 'checkbox' && itype !== 'radio') return;
        }
      }

      // Skip shortcuts if a form drawer or another non-lyrics modal is open
      if (document.querySelector('.drawer-backdrop.open, .modal-backdrop.open:not(#prism-lyrics-modal)')) {
        return;
      }

      const code = e.code || '';
      const key = (e.key || '').toLowerCase();

      if (code === 'Space' || key === ' ') {
        e.preventDefault();
        e.stopPropagation();
        blurActiveButton();
        togglePlayPause();
      } else if (key === 'm') {
        e.preventDefault();
        e.stopPropagation();
        toggleMute();
      } else if (key === 'l') {
        e.preventDefault();
        e.stopPropagation();
        toggleLyricsModal(currentTrack);
      } else if (code === 'ArrowUp' || e.key === 'ArrowUp') {
        e.preventDefault();
        e.stopPropagation();
        stepVolume(0.1);
      } else if (code === 'ArrowDown' || e.key === 'ArrowDown') {
        e.preventDefault();
        e.stopPropagation();
        stepVolume(-0.1);
      } else if (code === 'ArrowLeft' || e.key === 'ArrowLeft') {
        e.preventDefault();
        e.stopPropagation();
        seekBy(-5);
      } else if (code === 'ArrowRight' || e.key === 'ArrowRight') {
        e.preventDefault();
        e.stopPropagation();
        seekBy(5);
      }
    }, true);

    audio.addEventListener('loadedmetadata', () => {
      if (elTot && isFinite(audio.duration) && audio.duration > 0) {
        elTot.textContent = fmtSec(audio.duration);
      }
    });
    audio.addEventListener('timeupdate', () => {
      const dur = isFinite(audio.duration) && audio.duration > 0 ? audio.duration : (currentTrack ? Number(currentTrack.duration || 0) : 0);
      if (elCur) elCur.textContent = fmtSec(audio.currentTime);
      if (elTot && dur > 0) elTot.textContent = fmtSec(dur);
      if (elSeek && dur > 0) {
        const pct = (audio.currentTime / dur) * 100;
        elSeek.value = String(pct);
        setRangeFill(elSeek, pct);
      }
    });
    audio.addEventListener('play', () => {
      if (elPlay) elPlay.textContent = '❚❚';
      syncRowButtons();
    });
    audio.addEventListener('pause', () => {
      if (elPlay) elPlay.textContent = '▶';
      syncRowButtons();
    });
    audio.addEventListener('ended', () => {
      if (elPlay) elPlay.textContent = '▶';
      syncRowButtons();
    });

    syncVolumeUI();

    window.PRISMProviderPlayer = {
      playTrack: openBar,
      toggleTrack: (track, triggerEl) => {
        blurActiveButton(triggerEl);
        if (!track || !track.audioUrl) return;
        if (currentTrack && String(currentTrack.id) === String(track.id)) {
          // Keep metadata/lyrics synced in case row was refreshed
          currentTrack = Object.assign({}, currentTrack, track);
          togglePlayPause();
        } else {
          openBar(track, triggerEl);
        }
      },
      close: closeBar,
      syncRowButtons,
      getCurrentTrack: () => currentTrack,
    };
  }

  // Reusable Searchable Combobox (replaces long native <select> dropdowns)
  function mountCombobox(opts) {
    const root = typeof opts.root === 'string' ? document.getElementById(opts.root) : opts.root;
    if (!root) return null;

    const hiddenInput = root.querySelector('input[type="hidden"]');
    const textInput = root.querySelector('.prism-combobox-input');
    const clearBtn = root.querySelector('.prism-combobox-clear');
    const dropdown = root.querySelector('.prism-combobox-dropdown');
    if (!hiddenInput || !textInput || !dropdown) return null;

    let items = Array.isArray(opts.items) ? opts.items.slice() : [];
    const allowEmpty = !!opts.allowEmpty;
    const emptyLabel = opts.emptyLabel || '';
    const emptyValue = opts.emptyValue !== undefined ? String(opts.emptyValue) : '0';
    const onChange = typeof opts.onChange === 'function' ? opts.onChange : null;

    const normalize = (str) =>
      String(str || '')
        .toLowerCase()
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .replace(/đ/g, 'd');

    const esc = (s) =>
      String(s || '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');

    const syncClearBtn = () => {
      if (!clearBtn) return;
      const hasVal = (hiddenInput.value && hiddenInput.value !== emptyValue) || textInput.value.trim() !== '';
      clearBtn.classList.toggle('is-visible', !!hasVal);
    };

    const renderList = (query) => {
      const q = normalize(query || '').trim();
      const matched = items.filter((it) => {
        if (!q) return true;
        return normalize(it.label).includes(q) || normalize(it.sub || '').includes(q);
      });

      const parts = [];
      if (allowEmpty && (!q || normalize(emptyLabel).includes(q))) {
        const isSel = String(hiddenInput.value) === emptyValue;
        parts.push(
          '<button type="button" class="prism-combobox-option' + (isSel ? ' is-selected' : '') + '" data-cb-val="' + esc(emptyValue) + '">' +
            '<span class="prism-combobox-thumb prism-combobox-thumb-empty">—</span>' +
            '<span class="prism-combobox-opt-text"><span class="prism-combobox-opt-label">' + esc(emptyLabel) + '</span></span>' +
          '</button>'
        );
      }

      if (matched.length === 0 && parts.length === 0) {
        parts.push('<div class="prism-combobox-empty">Không tìm thấy kết quả phù hợp</div>');
      } else {
        matched.forEach((it) => {
          const isSel = String(hiddenInput.value) === String(it.value);
          const thumbHtml = it.thumb
            ? '<img class="prism-combobox-thumb" src="' + esc(it.thumb) + '" alt="">'
            : '<span class="prism-combobox-thumb prism-combobox-thumb-empty">' + esc((it.label || '?').charAt(0).toUpperCase()) + '</span>';
          const subHtml = it.sub ? '<span class="prism-combobox-opt-sub">' + esc(it.sub) + '</span>' : '';
          parts.push(
            '<button type="button" class="prism-combobox-option' + (isSel ? ' is-selected' : '') + '" data-cb-val="' + esc(it.value) + '">' +
              thumbHtml +
              '<span class="prism-combobox-opt-text"><span class="prism-combobox-opt-label">' + esc(it.label) + '</span>' + subHtml + '</span>' +
            '</button>'
          );
        });
      }
      dropdown.innerHTML = parts.join('');
    };

    const openDropdown = () => {
      renderList(textInput.value);
      dropdown.classList.add('open');
    };
    const closeDropdown = () => {
      dropdown.classList.remove('open');
    };

    const setValue = (val, silent) => {
      const strVal = val !== null && val !== undefined ? String(val) : emptyValue;
      const found = items.find((it) => String(it.value) === strVal);
      if (found) {
        hiddenInput.value = String(found.value);
        textInput.value = found.label;
      } else if (allowEmpty) {
        hiddenInput.value = emptyValue;
        textInput.value = '';
      } else {
        hiddenInput.value = '';
        textInput.value = '';
      }
      syncClearBtn();
      if (!silent && onChange) {
        onChange(hiddenInput.value, found || null);
      }
    };

    if (root.dataset.prismCbBound !== '1') {
      root.dataset.prismCbBound = '1';
      textInput.addEventListener('focus', () => {
        renderList('');
        dropdown.classList.add('open');
      });
      textInput.addEventListener('input', () => {
        if (textInput.value.trim() === '') {
          hiddenInput.value = allowEmpty ? emptyValue : '';
          if (onChange) onChange(hiddenInput.value, null);
        }
        renderList(textInput.value);
        dropdown.classList.add('open');
        syncClearBtn();
      });
      dropdown.addEventListener('mousedown', (ev) => {
        const opt = ev.target.closest('[data-cb-val]');
        if (!opt) return;
        ev.preventDefault();
        setValue(opt.getAttribute('data-cb-val'), false);
        closeDropdown();
      });
      if (clearBtn) {
        clearBtn.addEventListener('click', () => {
          setValue(allowEmpty ? emptyValue : '', false);
          textInput.focus();
          renderList('');
          dropdown.classList.add('open');
        });
      }
      document.addEventListener('click', (ev) => {
        if (!root.contains(ev.target)) {
          closeDropdown();
          // Snap display text back to selected item label if user typed partial text without selecting
          const cur = items.find((it) => String(it.value) === String(hiddenInput.value));
          textInput.value = cur ? cur.label : '';
          syncClearBtn();
        }
      });
    }

    const api = {
      setValue,
      getValue: () => hiddenInput.value,
      setOptions: (nextItems, preserveIfValid) => {
        items = Array.isArray(nextItems) ? nextItems.slice() : [];
        const curVal = hiddenInput.value;
        if (preserveIfValid && items.some((it) => String(it.value) === String(curVal))) {
          setValue(curVal, true);
        } else {
          setValue(allowEmpty ? emptyValue : '', true);
        }
        if (dropdown.classList.contains('open')) {
          renderList(textInput.value);
        }
      },
    };
    root._prismCombobox = api;
    syncClearBtn();
    return api;
  }

  // Standard idempotent per-page initializer (called on initial load AND after every PJAX swap)
  function initPrismPage() {
    initThemeControls();
    initAccountDropdown();
    initNotificationCenter();
    initNotificationsPage();
    initMiniAudioPlayers();
    initUploadBoxes();
    initAutoFilterForms();
    initPasswordWidgets();
    initGlobalSearch();
    initFollowArtistButtons();
    initPlaylistSongPicker();
    initCheckoutForm();
    initProviderPreviewPlayer();
  }

  // Expose Public API
  window.PRISMApp = {
    getTheme,
    setTheme,
    toggleTheme,
    toast,
    consumeFlashes,
    submitForm,
    openDrawer,
    closeDrawer,
    openModal,
    closeModal,
    closeAllOverlays,
    toggleSidebar,
    showConfirm,
    openStudentLightbox,
    openLyricsModal,
    closeLyricsModal,
    toggleLyricsModal,
    mountCombobox,
    initPage: initPrismPage,
    registerChart: function (chart) {
      if (chart) {
        registeredCharts.push(chart);
        applyThemeToCharts();
      }
      return chart;
    },
    clearCharts: function () {
      while (registeredCharts.length > 0) {
        const ch = registeredCharts.pop();
        try {
          if (ch && typeof ch.destroy === 'function') ch.destroy();
        } catch (e) {}
      }
    },
    chartColors: getChartColors,
  };
  window.initPrismPage = initPrismPage;

  // Bind global document-level listeners STRICTLY ONCE
  document.addEventListener('DOMContentLoaded', () => {
    // Global outside-click handler for dynamic Topbar popovers/dropdowns
    document.addEventListener('click', (e) => {
      const accBtn = document.getElementById('prism-avatar-btn');
      const accMenu = document.getElementById('prism-account-dropdown');
      if (accMenu && accBtn && !accMenu.contains(e.target) && !accBtn.contains(e.target)) {
        accMenu.classList.remove('open');
      }
      const notifBtn = document.getElementById('prism-notif-btn');
      const notifPop = document.getElementById('prism-notif-popover');
      if (notifPop && notifBtn && !notifPop.contains(e.target) && !notifBtn.contains(e.target)) {
        notifPop.classList.remove('open');
      }
    });

    // Confirm Modal OK button (persistent modal)
    const pcmOk = document.getElementById('pcm-ok-btn');
    if (pcmOk) {
      pcmOk.addEventListener('click', () => {
        const fn = pendingConfirmForm;
        pendingConfirmForm = null;
        closeModal('prism-confirm-modal');
        if (typeof fn === 'function') fn();
      });
    }

    // Intercept forms with data-confirm="Title|Message|BtnLabel|danger" (capture phase so it runs BEFORE PJAX!)
    document.addEventListener('submit', (ev) => {
      const form = ev.target;
      if (!(form instanceof HTMLFormElement)) return;
      const spec = form.getAttribute('data-confirm');
      if (!spec || form.dataset.confirmed === '1') return;
      ev.preventDefault();
      ev.stopImmediatePropagation();
      const submitter = ev.submitter || null;
      const parts = spec.split('|');
      showConfirm(
        parts[0] || 'Xác nhận thao tác',
        parts[1] || 'Bạn có chắc chắn muốn tiếp tục?',
        parts[2] || 'Xác nhận',
        (parts[3] || 'danger') === 'danger',
        () => {
          form.dataset.confirmed = '1';
          submitForm(form, submitter);
        }
      );
    }, true);

    // Esc key closes drawers, modals, popovers, dropdowns, mobile sidebar
    document.addEventListener('keydown', (ev) => {
      if (ev.key === 'Escape') {
        closeAllOverlays();
      }
    });

    consumeFlashes(document);
    initPrismPage();
  });
})();
