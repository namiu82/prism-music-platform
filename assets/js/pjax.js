(function () {
  'use strict';

  // Singleton guard — mount PJAX engine strictly once
  if (window.__PRISM_PJAX_MOUNTED__) return;
  window.__PRISM_PJAX_MOUNTED__ = true;

  const containerEl =
    document.getElementById('prism-pjax-container') ||
    document.getElementById('prism-provider-pjax') ||
    document.getElementById('prism-admin-pjax');
  if (!containerEl) return;

  const CONTAINER_ID = containerEl.id;
  const isProviderPjax = CONTAINER_ID === 'prism-provider-pjax';
  const isAdminPjax = CONTAINER_ID === 'prism-admin-pjax';
  const rawBase = isAdminPjax
    ? (typeof window.PRISM_ADMIN_BASE === 'string' && window.PRISM_ADMIN_BASE.trim()
        ? window.PRISM_ADMIN_BASE.trim()
        : '/prism/admin/')
    : isProviderPjax
      ? (typeof window.PRISM_PROVIDER_BASE === 'string' && window.PRISM_PROVIDER_BASE.trim()
          ? window.PRISM_PROVIDER_BASE.trim()
          : '/prism/provider/')
      : (typeof window.PRISM_CUSTOMER_BASE === 'string' && window.PRISM_CUSTOMER_BASE.trim()
          ? window.PRISM_CUSTOMER_BASE.trim()
          : '/prism/customer/');
  const SCOPE_BASE = (rawBase.startsWith('/') ? rawBase : '/' + rawBase).replace(/\/+$/, '') + '/';
  const EXCLUDED_FILES = new Set(['logout.php', 'download.php', 'invoice.php', 'royalty_statement.php']);
  const EXCLUDED_SEGMENTS = isAdminPjax
    ? ['/provider/', '/customer/', '/auth/']
    : isProviderPjax
      ? ['/admin/', '/customer/', '/auth/']
      : ['/admin/', '/provider/', '/auth/'];

  const progressBar = document.getElementById('prism-pjax-progress');
  let activeController = null;
  let navSeq = 0;
  let progressTimer = null;
  let progressHideTimer = null;
  let lastUrlHref = window.location.href;

  function canInterceptUrl(rawUrl) {
    if (!rawUrl || typeof rawUrl !== 'string') return null;
    const trimmed = rawUrl.trim();
    if (
      !trimmed ||
      trimmed.startsWith('#') ||
      trimmed.startsWith('javascript:') ||
      trimmed.startsWith('mailto:') ||
      trimmed.startsWith('tel:')
    ) {
      return null;
    }

    let parsed;
    try {
      parsed = new URL(trimmed, window.location.href);
    } catch (e) {
      return null;
    }

    if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') return null;
    if (parsed.origin !== window.location.origin) return null;

    const pathLower = parsed.pathname.toLowerCase();
    const baseLower = SCOPE_BASE.toLowerCase();
    if (!pathLower.startsWith(baseLower) && pathLower !== baseLower.slice(0, -1)) {
      return null;
    }

    for (let i = 0; i < EXCLUDED_SEGMENTS.length; i++) {
      if (pathLower.includes(EXCLUDED_SEGMENTS[i])) return null;
    }

    const fileName = pathLower.split('/').pop() || '';
    if (EXCLUDED_FILES.has(fileName)) return null;

    return parsed;
  }

  function canInterceptForm(form) {
    if (!(form instanceof HTMLFormElement)) return false;
    if (form.hasAttribute('data-no-pjax') || form.closest('[data-no-pjax]')) return false;
    const target = (form.getAttribute('target') || '').trim();
    if (target && target !== '_self') return false;
    const action = form.getAttribute('action') || window.location.href;
    return !!canInterceptUrl(action);
  }

  function startProgress() {
    if (!progressBar) return;
    clearTimeout(progressTimer);
    clearTimeout(progressHideTimer);
    progressBar.classList.remove('is-done');
    progressBar.style.width = '0%';
    // Force reflow so transition always replays cleanly
    void progressBar.offsetWidth;
    progressBar.classList.add('is-active');
    progressBar.style.width = '28%';
    progressTimer = setTimeout(() => {
      if (progressBar.classList.contains('is-active')) {
        progressBar.style.width = '78%';
      }
    }, 180);
  }

  function finishProgress() {
    if (!progressBar) return;
    clearTimeout(progressTimer);
    clearTimeout(progressHideTimer);
    progressBar.style.width = '100%';
    progressHideTimer = setTimeout(() => {
      progressBar.classList.add('is-done');
      progressBar.classList.remove('is-active');
      setTimeout(() => {
        if (!progressBar.classList.contains('is-active')) {
          progressBar.style.width = '0%';
          progressBar.classList.remove('is-done');
        }
      }, 220);
    }, 140);
  }

  function buildFormData(form, submitter) {
    let fd;
    const validSubmitter =
      submitter && submitter instanceof HTMLElement && form.contains(submitter) ? submitter : null;
    if (validSubmitter) {
      try {
        fd = new FormData(form, validSubmitter);
      } catch (e) {
        fd = new FormData(form);
      }
      if (validSubmitter.name && !validSubmitter.disabled && !fd.has(validSubmitter.name)) {
        fd.append(validSubmitter.name, validSubmitter.value || '');
      }
    } else {
      fd = new FormData(form);
      if (submitter && submitter.name && !submitter.disabled && !fd.has(submitter.name)) {
        fd.append(submitter.name, submitter.value || '');
      }
    }
    return fd;
  }

  function saveCurrentScrollState() {
    try {
      const currentState = Object.assign({}, window.history.state || {}, {
        pjax: true,
        url: window.location.href,
        scrollY: window.scrollY || window.pageYOffset || 0,
      });
      window.history.replaceState(currentState, '', window.location.href);
    } catch (e) {}
  }

  function syncSidebarFromDoc(doc, nextPage) {
    // 0. For Admin portal, refresh entire sidebar nav so live pending counts (Students/Content/Royalties) stay synced
    if (isAdminPjax) {
      const nextNav = doc.querySelector('#prism-sidebar .sidebar-nav');
      const curNav = document.querySelector('#prism-sidebar .sidebar-nav');
      if (nextNav && curNav) {
        curNav.innerHTML = nextNav.innerHTML;
      }
    }

    // 1. Active nav item highlight
    document.querySelectorAll('#prism-sidebar .nav-item[data-nav-key]').forEach((item) => {
      item.classList.toggle('active', item.getAttribute('data-nav-key') === nextPage);
    });

    // 2. Unread notification count badge
    const nextBadge = doc.querySelector('#prism-sidebar [data-sidebar-notif-count]');
    const curBadge = document.querySelector('#prism-sidebar [data-sidebar-notif-count]');
    if (nextBadge && curBadge) {
      curBadge.textContent = nextBadge.textContent;
      curBadge.style.display = nextBadge.style.display;
    }

    // 3. Footer meta card (user name, plan name, bitrate)
    const nextMeta = doc.getElementById('prism-sidebar-meta-card');
    const curMeta = document.getElementById('prism-sidebar-meta-card');
    if (nextMeta && curMeta) {
      curMeta.innerHTML = nextMeta.innerHTML;
    }
  }

  function applyPjaxDocument(html, finalUrlStr, opts) {
    const options = opts || {};
    const parsedFinal = canInterceptUrl(finalUrlStr);
    if (!parsedFinal) {
      window.location.href = finalUrlStr;
      return false;
    }

    // Preserve requested #hash when fetch followed GET URL (fetch strips URL fragments)
    if (options.requestedHash && !parsedFinal.hash && options.method !== 'POST') {
      parsedFinal.hash = options.requestedHash;
    }

    const parser = new DOMParser();
    const doc = parser.parseFromString(html, 'text/html');
    const nextContainer = doc.getElementById(CONTAINER_ID);
    const curContainer = document.getElementById(CONTAINER_ID);
    if (!nextContainer || !curContainer) {
      window.location.href = parsedFinal.href;
      return false;
    }

    let isLiveSearch = false;
    let isGlobalSearch = false;
    try {
      isLiveSearch = !!sessionStorage.getItem('prism_auto_search_focus');
      isGlobalSearch = !!sessionStorage.getItem('prism_global_search_focus');
    } catch (e) {}

    // If user typed extra characters in global Topbar search while request was in flight, capture live value
    const curGlobalInput = document.getElementById('prism-global-search-input');
    const liveGlobalVal = isGlobalSearch && curGlobalInput ? curGlobalInput.value : null;

    let prevUrl;
    try {
      prevUrl = new URL(lastUrlHref, window.location.href);
    } catch (e) {
      prevUrl = new URL(window.location.href);
    }
    const isDifferentPath = prevUrl.pathname !== parsedFinal.pathname;

    // Close transient popovers/modals/drawers/mobile sidebar
    if (window.PRISMApp && typeof window.PRISMApp.closeAllOverlays === 'function') {
      window.PRISMApp.closeAllOverlays();
    }

    // If navigating to another page while Full-Screen Lyrics or Queue Drawer is open, collapse them cleanly (music keeps playing!)
    if (isDifferentPath) {
      const lyr = document.getElementById('lyrics-overlay');
      if (lyr && lyr.classList.contains('open') && window.PRISMPlayer && typeof window.PRISMPlayer.openLyrics === 'function') {
        window.PRISMPlayer.openLyrics();
      }
      const qbd = document.getElementById('queue-drawer-backdrop');
      if (qbd && qbd.classList.contains('open') && window.PRISMPlayer && typeof window.PRISMPlayer.toggleQueue === 'function') {
        window.PRISMPlayer.toggleQueue(false);
      }
    }

    // Destroy stale Chart.js instances before swapping DOM (Provider charts)
    if (window.PRISMApp && typeof window.PRISMApp.clearCharts === 'function') {
      window.PRISMApp.clearCharts();
    }

    // Swap swappable container content & metadata (Persistent Audio Player stays untouched OUTSIDE!)
    curContainer.innerHTML = nextContainer.innerHTML;
    if (liveGlobalVal !== null) {
      const nextGlobalInput = document.getElementById('prism-global-search-input');
      if (nextGlobalInput && nextGlobalInput.value !== liveGlobalVal) {
        nextGlobalInput.value = liveGlobalVal;
      }
    }
    const nextPage = nextContainer.getAttribute('data-page') || '';
    const nextView = nextContainer.getAttribute('data-view') || '';
    const nextShowPlayer = nextContainer.getAttribute('data-show-player') || '0';
    const nextPlayerCfgRaw = nextContainer.getAttribute('data-player-config') || '';

    curContainer.setAttribute('data-page', nextPage);
    if (nextView) {
      curContainer.setAttribute('data-view', nextView);
    }
    curContainer.setAttribute('data-show-player', nextShowPlayer);
    if (nextPlayerCfgRaw) {
      curContainer.setAttribute('data-player-config', nextPlayerCfgRaw);
    }

    // Update page title (respects active playback Dynamic Tab Title in PRISMPlayer!)
    if (doc.title) {
      if (window.PRISMPlayer && typeof window.PRISMPlayer.setBaseTitle === 'function') {
        window.PRISMPlayer.setBaseTitle(doc.title);
      } else {
        document.title = doc.title;
      }
    }
    document.body.classList.toggle('player-always-visible', nextShowPlayer === '1');

    // Sync persistent Sidebar
    syncSidebarFromDoc(doc, nextPage);

    // Sync player entitlement config (bitrate, skip limit, offline download permission)
    if (nextPlayerCfgRaw) {
      try {
        const parsedCfg = JSON.parse(nextPlayerCfgRaw);
        window.PRISM_PLAYER_CONFIG = parsedCfg;
        if (window.PRISMPlayer && typeof window.PRISMPlayer.syncConfig === 'function') {
          window.PRISMPlayer.syncConfig(parsedCfg);
        }
      } catch (e) {}
    }

    // Update browser history URL
    const nextRelativeHref = parsedFinal.pathname + parsedFinal.search + parsedFinal.hash;
    const historyMode = options.historyMode || 'push';
    if (historyMode === 'push') {
      saveCurrentScrollState();
      if (parsedFinal.href !== window.location.href) {
        window.history.pushState({ pjax: true, url: parsedFinal.href, scrollY: 0 }, '', nextRelativeHref);
      } else {
        window.history.replaceState({ pjax: true, url: parsedFinal.href, scrollY: 0 }, '', nextRelativeHref);
      }
    } else if (historyMode === 'replace') {
      window.history.replaceState({ pjax: true, url: parsedFinal.href, scrollY: 0 }, '', nextRelativeHref);
    }
    lastUrlHref = parsedFinal.href;

    // Consume PHP Flash Toasts & Rich Toasts from server response
    if (window.PRISMApp && typeof window.PRISMApp.consumeFlashes === 'function') {
      window.PRISMApp.consumeFlashes(doc);
    }

    // Re-initialize per-page widgets (topbar popovers, upload boxes, auto-filter search, theme cards)
    if (typeof window.initPrismPage === 'function') {
      window.initPrismPage();
    }

    // Execute inline <script data-pjax-run> blocks inside the swapped container (charts, drawers, comboboxes)
    curContainer.querySelectorAll('script[data-pjax-run]').forEach((oldScript) => {
      const fresh = document.createElement('script');
      if (oldScript.src) {
        fresh.src = oldScript.src;
      } else {
        fresh.textContent = oldScript.textContent || '';
      }
      oldScript.parentNode.replaceChild(fresh, oldScript);
    });

    // Sync persistent Audio Player UI (Customer OR Provider Preview Bar)
    if (window.prismPlayer && typeof window.prismPlayer.syncUI === 'function') {
      window.prismPlayer.syncUI();
    }
    if (window.PRISMProviderPlayer && typeof window.PRISMProviderPlayer.syncRowButtons === 'function') {
      window.PRISMProviderPlayer.syncRowButtons();
    }

    // Smart Scroll Positioning
    if (!isLiveSearch && !(isGlobalSearch && !isDifferentPath)) {
      if (historyMode === 'popstate' && typeof options.restoreScrollY === 'number') {
        window.scrollTo(0, options.restoreScrollY);
      } else if (parsedFinal.hash) {
        const targetId = decodeURIComponent(parsedFinal.hash.slice(1));
        const anchorEl = targetId ? document.getElementById(targetId) : null;
        if (anchorEl) {
          anchorEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
        } else {
          window.scrollTo(0, 0);
        }
      } else {
        window.scrollTo(0, 0);
      }
    }

    return true;
  }

  async function runRequest(urlStr, fetchInit, opts) {
    const mySeq = ++navSeq;
    if (activeController) {
      try {
        activeController.abort();
      } catch (e) {}
    }
    activeController = new AbortController();

    const curContainer = document.getElementById(CONTAINER_ID);
    if (curContainer) curContainer.classList.add('is-pjax-loading');
    startProgress();

    try {
      const res = await fetch(
        urlStr,
        Object.assign(
          {
            credentials: 'same-origin',
            redirect: 'follow',
            cache: 'no-store',
            signal: activeController.signal,
          },
          fetchInit,
          {
            headers: Object.assign(
              {
                'X-PRISM-PJAX': '1',
                'X-Requested-With': 'XMLHttpRequest',
              },
              (fetchInit && fetchInit.headers) || {}
            ),
          }
        )
      );

      if (mySeq !== navSeq) return;

      const contentType = (res.headers.get('content-type') || '').toLowerCase();
      if (contentType && !contentType.includes('text/html')) {
        window.location.href = res.url || urlStr;
        return;
      }

      const html = await res.text();
      if (mySeq !== navSeq) return;

      applyPjaxDocument(html, res.url || urlStr, opts);
    } catch (err) {
      if (err && err.name === 'AbortError') return;
      if (mySeq !== navSeq) return;
      // Network failure fallback
      if (!opts || opts.method !== 'POST') {
        window.location.href = urlStr;
      } else if (window.PRISMApp && typeof window.PRISMApp.toast === 'function') {
        window.PRISMApp.toast('error', 'Không thể gửi yêu cầu. Vui lòng thử lại.');
      }
    } finally {
      if (mySeq === navSeq) {
        const c = document.getElementById(CONTAINER_ID);
        if (c) c.classList.remove('is-pjax-loading');
        finishProgress();
        activeController = null;
      }
    }
  }

  function navigate(rawUrl, opts) {
    const parsed = canInterceptUrl(rawUrl);
    if (!parsed) {
      window.location.href = rawUrl;
      return;
    }
    const fetchUrl = parsed.origin + parsed.pathname + parsed.search;
    const options = Object.assign(
      {
        historyMode: 'push',
        method: 'GET',
        requestedHash: parsed.hash || '',
      },
      opts || {}
    );
    return runRequest(fetchUrl, { method: 'GET' }, options);
  }

  function submitForm(form, submitter) {
    if (!canInterceptForm(form)) {
      form.submit();
      return;
    }

    const method = (form.getAttribute('method') || 'GET').toUpperCase();
    const actionAttr = form.getAttribute('action') || window.location.href;
    const actionUrl = canInterceptUrl(actionAttr);
    if (!actionUrl) {
      form.submit();
      return;
    }

    const fd = buildFormData(form, submitter || null);

    if (method === 'GET') {
      const params = new URLSearchParams();
      fd.forEach((value, key) => {
        if (typeof value === 'string') {
          params.append(key, value);
        }
      });
      actionUrl.search = params.toString();
      navigate(actionUrl.href, {
        historyMode: 'push',
        requestedHash: actionUrl.hash || '',
      });
      return;
    }

    // POST form (supports standard forms + multipart file uploads + PHP 302 redirect)
    const fetchUrl = actionUrl.origin + actionUrl.pathname + actionUrl.search;
    if (submitter && typeof submitter.disabled === 'boolean') {
      submitter.disabled = true;
    }
    runRequest(
      fetchUrl,
      {
        method: 'POST',
        body: fd,
      },
      {
        historyMode: 'push',
        method: 'POST',
      }
    ).finally(() => {
      if (submitter && submitter.isConnected && typeof submitter.disabled === 'boolean') {
        submitter.disabled = false;
      }
    });
  }

  // Intercept internal customer/ <a> link clicks
  document.addEventListener('click', (ev) => {
    if (ev.defaultPrevented) return;
    if (ev.button !== 0) return;
    if (ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;

    const target = ev.target;
    if (!(target instanceof Element)) return;
    const link = target.closest('a[href]');
    if (!link) return;

    if (link.hasAttribute('download')) return;
    if (link.hasAttribute('data-no-pjax') || link.closest('[data-no-pjax]')) return;
    const linkTarget = (link.getAttribute('target') || '').trim();
    if (linkTarget && linkTarget !== '_self') return;

    const rawHref = (link.getAttribute('href') || '').trim();
    if (!rawHref || rawHref.startsWith('#')) return;

    const parsed = canInterceptUrl(link.href);
    if (!parsed) return;

    // Pure same-page hash jump -> let native browser scroll handle it cleanly
    if (
      parsed.pathname === window.location.pathname &&
      parsed.search === window.location.search &&
      parsed.hash
    ) {
      return;
    }

    ev.preventDefault();
    navigate(parsed.href, {
      historyMode: 'push',
      requestedHash: parsed.hash || '',
    });
  });

  // Track last clicked submit control as fallback when ev.submitter is unavailable
  document.addEventListener(
    'click',
    (ev) => {
      const t = ev.target;
      if (!(t instanceof Element)) return;
      const btn = t.closest('button[type="submit"], button:not([type]), input[type="submit"]');
      if (btn && btn.form instanceof HTMLFormElement) {
        btn.form.__prismLastSubmitter = btn;
      }
    },
    true
  );

  // Intercept customer/ GET & POST form submissions (bubble phase: runs AFTER app.js data-confirm capture listener!)
  document.addEventListener('submit', (ev) => {
    if (ev.defaultPrevented) return;
    const form = ev.target;
    if (!canInterceptForm(form)) return;
    ev.preventDefault();
    const submitter = ev.submitter || form.__prismLastSubmitter || null;
    form.__prismLastSubmitter = null;
    submitForm(form, submitter);
  });

  // Support Browser Back / Forward seamlessly without reloading audio
  window.addEventListener('popstate', (ev) => {
    const nextHref = window.location.href;
    const parsedNext = canInterceptUrl(nextHref);
    if (!parsedNext) {
      window.location.reload();
      return;
    }

    let prevUrl;
    try {
      prevUrl = new URL(lastUrlHref, window.location.href);
    } catch (e) {
      prevUrl = null;
    }

    // If only #hash changed on the same page, do not refetch
    if (
      prevUrl &&
      prevUrl.pathname === parsedNext.pathname &&
      prevUrl.search === parsedNext.search &&
      prevUrl.hash !== parsedNext.hash
    ) {
      lastUrlHref = nextHref;
      return;
    }

    const restoreY = ev.state && typeof ev.state.scrollY === 'number' ? ev.state.scrollY : 0;
    navigate(nextHref, {
      historyMode: 'popstate',
      restoreScrollY: restoreY,
      requestedHash: parsedNext.hash || '',
    });
  });

  // Seed initial history entry for accurate Back/Forward scroll & state restoration
  saveCurrentScrollState();

  window.PRISMPjax = {
    navigate,
    submitForm,
    canInterceptForm,
    canInterceptUrl,
  };
})();
