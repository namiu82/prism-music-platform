(function () {
  'use strict';

  // Persistent singleton guard — never re-create Audio or double-bind controls across PJAX
  if (window.__PRISM_PLAYER_MOUNTED__) return;

  const audio = document.getElementById('prism-audio');
  if (!audio) return;
  window.__PRISM_PLAYER_MOUNTED__ = true;

  const cfg = Object.assign(
    {
      apiBase: '/prism/api/music.php',
      downloadUrl: '/prism/customer/download.php',
      userId: 0,
      quality: 128,
      hasAds: false,
      canOffline: false,
      plansUrl: '/prism/customer/plans.php',
      adCover: '/prism/assets/img/ad_badge.svg',
      ads: [],
    },
    window.PRISM_PLAYER_CONFIG || {}
  );

  function getActiveUserId() {
    const raw =
      (typeof window.PRISM_USER_ID === 'number' && window.PRISM_USER_ID > 0 ? window.PRISM_USER_ID : 0) ||
      (cfg.userId && Number(cfg.userId) > 0 ? Number(cfg.userId) : 0) ||
      parseInt(document.documentElement.getAttribute('data-user-id') || '0', 10) ||
      0;
    return String(raw);
  }

  function getPlayerStorageKey() {
    return 'prism_player_u_' + getActiveUserId();
  }

  function getAdCounterKey() {
    return 'prism_ads_u_' + getActiveUserId();
  }

  function cleanupLegacySharedStorage() {
    const legacyKeys = ['prism_player_state_v2', 'prism_player_state', 'prism_ad_track_count'];
    legacyKeys.forEach((k) => {
      try { sessionStorage.removeItem(k); } catch (e) {}
      try { localStorage.removeItem(k); } catch (e) {}
    });
    // Also clean old legacy prefix keys like prism_ad_track_count_u_*
    try {
      for (let i = sessionStorage.length - 1; i >= 0; i--) {
        const key = sessionStorage.key(i);
        if (key && key.startsWith('prism_ad_track_count_u_')) {
          sessionStorage.removeItem(key);
        }
      }
    } catch (e) {}
  }

  function clearAllPlayerStorage() {
    cleanupLegacySharedStorage();
    [sessionStorage, localStorage].forEach((store) => {
      try {
        for (let i = store.length - 1; i >= 0; i--) {
          const key = store.key(i);
          if (key && (key.startsWith('prism_player_') || key.startsWith('prism_ads_'))) {
            store.removeItem(key);
          }
        }
      } catch (e) {}
    });
  }

  cleanupLegacySharedStorage();

  const AD_EVERY_N_TRACKS = 3;

  // Persistent Player DOM refs (outside #prism-pjax-container)
  const elPlayerBar = document.getElementById('prism-player-bar');
  const elCoverBtn = document.getElementById('player-cover-trigger');
  const elThumb = document.getElementById('player-thumb');
  const elTitle = document.getElementById('player-title');
  const elArtist = document.getElementById('player-artist');
  const elAdBadge = document.getElementById('player-ad-badge');
  const elAdUpgradeLink = document.getElementById('player-ad-upgrade-link');
  const elFavBtn = document.getElementById('player-fav-btn');
  const elShuffleBtn = document.getElementById('player-shuffle-btn');
  const elPrevBtn = document.getElementById('player-prev-btn');
  const elPlayBtn = document.getElementById('player-play-btn');
  const elNextBtn = document.getElementById('player-next-btn');
  const elRepeatBtn = document.getElementById('player-repeat-btn');
  const elSeek = document.getElementById('player-seek');
  const elCurTime = document.getElementById('player-current-time');
  const elTotTime = document.getElementById('player-total-time');
  const elDlBtn = document.getElementById('player-download-btn');
  const elDlLock = document.getElementById('player-dl-lock');
  const elQualityBadge = document.getElementById('player-quality-badge');
  const elLyricsBtn = document.getElementById('player-lyrics-btn');
  const elQueueBtn = document.getElementById('player-queue-btn');
  const elPlBtn = document.getElementById('player-pl-btn');
  const elMuteBtn = document.getElementById('player-mute-btn');
  const elVolume = document.getElementById('player-volume');

  // Immersive Full-Viewport Lyrics Overlay DOM refs
  const elLyricsOverlay = document.getElementById('lyrics-overlay');
  const elLyricsAmbient = document.getElementById('lyrics-ambient-bg');
  const elLyricsCloseBtn = document.getElementById('lyrics-close-btn');
  const elLyricsCover = document.getElementById('lyrics-cover');
  const elLyricsTitle = document.getElementById('lyrics-title');
  const elLyricsArtist = document.getElementById('lyrics-artist');
  const elLyricsMeta = document.getElementById('lyrics-meta');
  const elLyricsFavBtn = document.getElementById('lyrics-fav-btn');
  const elLyricsPlBtn = document.getElementById('lyrics-pl-btn');
  const elLyricsDlBtn = document.getElementById('lyrics-dl-btn');
  const elLyricsLinesWrap = document.getElementById('lyrics-lines-wrap');
  const elLyricsPanelText = document.getElementById('lyrics-panel-text');
  const elLyricsPanelQueue = document.getElementById('lyrics-panel-queue');
  const elLyricsInlineQueue = document.getElementById('lyrics-inline-queue');

  // Queue Slide-Over Drawer DOM refs
  const elQueueBackdrop = document.getElementById('queue-drawer-backdrop');
  const elQueueBody = document.getElementById('queue-drawer-body');
  const elQueueBadge = document.getElementById('queue-count-badge');

  // Decoupled state: visibleTracks (current screen) vs activeQueue (currently playing queue)
  let visibleTracks = [];
  let activeQueue = [];
  let currentIndex = -1;
  let currentTrack = null;
  let hasActivePlayback = false;
  let loggedTrackId = null;
  let isShuffle = false;
  let repeatMode = 'off'; // 'off' | 'all' | 'one'
  let isMuted = false;
  let savedVolume = 0.8;
  let lyricsOpen = false;
  let queueOpen = false;
  let lyricsTrackId = 0;
  let lastPersistTs = 0;
  let basePageTitle = document.title || 'PRISM Music';
  let isPlayingAd = false;
  let currentAd = null;
  let pendingTrackAfterAd = null;
  let lastAdIndex = -1;
  const favOverrides = new Map(); // songId -> boolean (keeps heart icons synced across PJAX swaps)

  function loadAdCounter() {
    try {
      const v = parseInt(sessionStorage.getItem(getAdCounterKey()) || '0', 10);
      return isNaN(v) || v < 0 ? 0 : v;
    } catch (e) {
      return 0;
    }
  }

  function saveAdCounter(val) {
    try {
      sessionStorage.setItem(getAdCounterKey(), String(Math.max(0, Number(val) || 0)));
    } catch (e) {}
  }

  let adTrackCounter = loadAdCounter();
  let volHudTimer = null;

  function showVolumeHud(pctText) {
    let hud = document.getElementById('prism-volume-hud');
    if (!hud) {
      hud = document.createElement('div');
      hud.id = 'prism-volume-hud';
      hud.className = 'prism-volume-hud';
      hud.setAttribute('aria-live', 'polite');
      document.body.appendChild(hud);
    }
    hud.textContent = pctText;
    hud.classList.add('is-visible');
    clearTimeout(volHudTimer);
    volHudTimer = setTimeout(() => {
      hud.classList.remove('is-visible');
    }, 1100);
  }

  function adjustVolumeBy(delta) {
    const base = isMuted ? 0 : (isFinite(audio.volume) ? audio.volume : savedVolume);
    const next = Math.max(0, Math.min(1, Math.round((base + delta) * 10) / 10));
    if (next <= 0.001) {
      isMuted = true;
      savedVolume = Math.max(0.1, savedVolume);
    } else {
      isMuted = false;
      savedVolume = next;
    }
    updateVolumeUI();
    persistState(true);
    const pct = Math.round((isMuted ? 0 : savedVolume) * 100);
    showVolumeHud(isMuted ? 'Đã tắt tiếng (0%)' : `Âm lượng: ${pct}%`);
  }

  const VOL_ICONS = {
    mute: '<svg class="prism-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><line x1="22" x2="16" y1="9" y2="15"/><line x1="16" x2="22" y1="9" y2="15"/></svg>',
    low: '<svg class="prism-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07"/></svg>',
    high: '<svg class="prism-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07"/><path d="M19.07 4.93a10 10 0 0 1 0 14.14"/></svg>',
  };

  function fmtTime(sec) {
    if (!isFinite(sec) || sec < 0) return '0:00';
    const m = Math.floor(sec / 60);
    const s = Math.floor(sec % 60);
    return m + ':' + (s < 10 ? '0' + s : s);
  }

  function showToast(msg, typeOrIsErr, opts) {
    const type = typeof typeOrIsErr === 'string' ? typeOrIsErr : (typeOrIsErr ? 'error' : 'success');
    if (window.PRISMApp && typeof window.PRISMApp.toast === 'function') {
      window.PRISMApp.toast(type, msg, opts || {});
    }
  }

  function setSliderVisual(slider, pct) {
    if (!slider) return;
    const clamped = Math.max(0, Math.min(100, Number(pct) || 0));
    slider.style.setProperty('--range-pct', clamped.toFixed(2) + '%');
  }

  function toAbsoluteUrl(raw) {
    if (!raw) return '';
    try {
      return new URL(raw, window.location.origin).href;
    } catch (e) {
      return raw;
    }
  }

  function syncDocumentTitle() {
    if (isPlayingAd && currentAd) {
      const dur = isFinite(audio.duration) && audio.duration > 0 ? audio.duration : 15;
      const rem = Math.max(1, Math.ceil(dur - (audio.currentTime || 0)));
      document.title = `QUẢNG CÁO (${rem}s) — PRISM`;
      return;
    }
    if (!audio.paused && !audio.ended && currentTrack && currentTrack.title) {
      document.title = `▶ ${currentTrack.title} · ${currentTrack.artist || 'PRISM'} — PRISM`;
    } else if (basePageTitle) {
      document.title = basePageTitle;
    }
  }

  function updateMediaSessionMetadata(track) {
    if (!track || !('mediaSession' in navigator) || typeof window.MediaMetadata !== 'function') return;
    try {
      const absCover = toAbsoluteUrl(track.cover);
      let mime = 'image/jpeg';
      if (/\.png(\?|$)/i.test(absCover)) mime = 'image/png';
      else if (/\.webp(\?|$)/i.test(absCover)) mime = 'image/webp';
      else if (/\.svg(\?|$)/i.test(absCover)) mime = 'image/svg+xml';

      navigator.mediaSession.metadata = new MediaMetadata({
        title: track.title || 'PRISM Music',
        artist: track.artist || 'PRISM Music',
        album: track.album || 'PRISM Music',
        artwork: absCover ? [{ src: absCover, sizes: '512x512', type: mime }] : [],
      });
    } catch (e) {}
  }

  function updateMediaSessionPosition() {
    if (!('mediaSession' in navigator) || typeof navigator.mediaSession.setPositionState !== 'function') return;
    if (!isFinite(audio.duration) || audio.duration <= 0) return;
    try {
      navigator.mediaSession.setPositionState({
        duration: audio.duration,
        playbackRate: audio.playbackRate || 1,
        position: Math.max(0, Math.min(audio.currentTime || 0, audio.duration)),
      });
    } catch (e) {}
  }

  function seekToSeconds(targetSec) {
    if (!isFinite(audio.duration) || audio.duration <= 0) return;
    const clamped = Math.max(0, Math.min(audio.duration, Number(targetSec) || 0));
    audio.currentTime = clamped;
    if (elCurTime) elCurTime.textContent = fmtTime(clamped);
    if (elSeek) {
      const pct = (clamped / audio.duration) * 100;
      elSeek.value = String(pct);
      setSliderVisual(elSeek, pct);
    }
    updateMediaSessionPosition();
  }

  async function apiPost(params) {
    const body = new URLSearchParams(params);
    const res = await fetch(cfg.apiBase, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      credentials: 'same-origin',
      body: body.toString(),
    });
    return res.json();
  }

  function syncPlayerVisibility() {
    document.body.classList.toggle('has-active-player', !!hasActivePlayback);
  }

  function persistState(force) {
    const now = Date.now();
    if (!force && now - lastPersistTs < 900) return;
    lastPersistTs = now;
    try {
      sessionStorage.setItem(
        getPlayerStorageKey(),
        JSON.stringify({
          userId: getActiveUserId(),
          track: currentTrack,
          hasActive: hasActivePlayback,
          currentTime: isFinite(audio.currentTime) ? audio.currentTime : 0,
          volume: savedVolume,
          muted: isMuted,
          shuffle: isShuffle,
          repeat: repeatMode,
          activeQueue: activeQueue.slice(0, 60),
        })
      );
    } catch (e) {}
  }

  // Strictly refreshes ONLY visibleTracks from current DOM — NEVER overwrites activeQueue or audio!
  function refreshVisibleTracks() {
    const scope = document.getElementById('prism-pjax-container') || document;
    const nodes = scope.querySelectorAll('[data-track-json]');
    const list = [];
    const seen = new Set();
    nodes.forEach((el) => {
      try {
        const obj = JSON.parse(el.getAttribute('data-track-json'));
        if (obj && obj.id && !seen.has(obj.id)) {
          if (favOverrides.has(obj.id)) {
            obj.favorited = favOverrides.get(obj.id);
          }
          seen.add(obj.id);
          list.push(obj);
        }
      } catch (e) {}
    });
    visibleTracks = list;
  }

  function notifyAdLocked() {
    showToast('Vui lòng nghe hết quảng cáo để tiếp tục hoặc nâng cấp gói Cao Cấp', 'warning', {
      actionHref: cfg.plansUrl,
      actionLabel: 'Tắt quảng cáo ngay →',
      duration: 4200,
    });
  }

  function setAdLockedUI(locked, adObj) {
    if (elPlayerBar) elPlayerBar.classList.toggle('is-ad-playing', locked);
    const lockControls = [
      elPrevBtn,
      elNextBtn,
      elShuffleBtn,
      elRepeatBtn,
      elSeek,
      elFavBtn,
      elLyricsBtn,
      elPlBtn,
      elDlBtn,
    ];
    lockControls.forEach((ctrl) => {
      if (ctrl) ctrl.disabled = locked;
    });
    if (elAdBadge) elAdBadge.style.display = locked ? 'inline-flex' : 'none';
    if (elAdUpgradeLink) elAdUpgradeLink.style.display = locked ? 'inline-flex' : 'none';
    if (elQualityBadge) elQualityBadge.style.display = locked ? 'none' : '';

    if (locked && adObj) {
      if (lyricsOpen) setLyricsOpen(false);
      if (elThumb) elThumb.src = cfg.adCover || '/prism/assets/img/ad_badge.svg';
      if (elTitle) elTitle.textContent = adObj.title;
      if (elArtist) {
        elArtist.textContent = adObj.subtitle || 'Quảng cáo PRISM Music';
        if (elArtist.tagName === 'A') elArtist.href = '#';
      }
      if (elTotTime) elTotTime.textContent = '0:15';
      updateAdCountdownUI();
    }
  }

  function updateAdCountdownUI() {
    if (!isPlayingAd || !elAdBadge) return;
    const dur = isFinite(audio.duration) && audio.duration > 0 ? audio.duration : 15;
    const rem = Math.max(0, Math.ceil(dur - (audio.currentTime || 0)));
    elAdBadge.textContent = `QUẢNG CÁO · Còn ${rem}s`;
    syncDocumentTitle();
  }

  function startMandatoryAd() {
    const pool = Array.isArray(cfg.ads) ? cfg.ads : [];
    if (pool.length === 0) {
      const next = pendingTrackAfterAd;
      pendingTrackAfterAd = null;
      if (next) loadAndPlay(next);
      return;
    }

    let pickIdx = Math.floor(Math.random() * pool.length);
    if (pool.length > 1 && pickIdx === lastAdIndex) {
      pickIdx = (pickIdx + 1) % pool.length;
    }
    lastAdIndex = pickIdx;
    currentAd = pool[pickIdx];
    isPlayingAd = true;
    hasActivePlayback = true;
    syncPlayerVisibility();

    setAdLockedUI(true, currentAd);
    audio.pause();
    audio.currentTime = 0;
    audio.src = currentAd.src;
    audio.load();
    audio.play().catch(() => {});

    if (elCurTime) elCurTime.textContent = '0:00';
    if (elSeek) {
      elSeek.value = '0';
      setSliderVisual(elSeek, 0);
    }
    if (elPlayBtn) elPlayBtn.textContent = '❚❚';
    syncActiveTrackRows();
    updateMediaSessionMetadata({
      title: currentAd.title,
      artist: 'Quảng cáo · PRISM Music',
      album: 'PRISM Free',
      cover: cfg.adCover || '/prism/assets/img/ad_badge.svg',
    });
    syncDocumentTitle();
  }

  function finishAdAndResume() {
    const nextTrack = pendingTrackAfterAd;
    isPlayingAd = false;
    currentAd = null;
    pendingTrackAfterAd = null;
    setAdLockedUI(false, null);

    if (nextTrack) {
      adTrackCounter = 1;
      saveAdCounter(adTrackCounter);
      loadAndPlay(nextTrack);
    } else if (currentTrack) {
      applyTrackMetadataToBar(currentTrack);
      syncDocumentTitle();
    }
  }

  function requestPlayTrack(track) {
    if (!track) return;
    if (isPlayingAd) {
      notifyAdLocked();
      return;
    }
    if (cfg.hasAds && Array.isArray(cfg.ads) && cfg.ads.length > 0) {
      if (adTrackCounter >= AD_EVERY_N_TRACKS) {
        pendingTrackAfterAd = track;
        adTrackCounter = 0;
        saveAdCounter(0);
        startMandatoryAd();
        return;
      }
      adTrackCounter += 1;
      saveAdCounter(adTrackCounter);
    }
    loadAndPlay(track);
  }

  function updateVolumeUI() {
    const effectiveVol = isMuted ? 0 : savedVolume;
    audio.volume = Math.max(0, Math.min(1, effectiveVol));
    if (elVolume) {
      elVolume.value = String(effectiveVol);
      setSliderVisual(elVolume, effectiveVol * 100);
    }
    if (elMuteBtn) {
      if (effectiveVol <= 0.001) {
        elMuteBtn.innerHTML = VOL_ICONS.mute;
        elMuteBtn.classList.add('is-muted');
        elMuteBtn.title = 'Bật tiếng (M)';
      } else if (effectiveVol <= 0.5) {
        elMuteBtn.innerHTML = VOL_ICONS.low;
        elMuteBtn.classList.remove('is-muted');
        elMuteBtn.title = 'Tắt tiếng (M)';
      } else {
        elMuteBtn.innerHTML = VOL_ICONS.high;
        elMuteBtn.classList.remove('is-muted');
        elMuteBtn.title = 'Tắt tiếng (M)';
      }
    }
  }

  function updateTransportToggleUI() {
    if (elShuffleBtn) {
      elShuffleBtn.classList.toggle('is-active', isShuffle);
      elShuffleBtn.title = isShuffle ? 'Trộn bài (Đang bật)' : 'Trộn bài (Tắt)';
    }
    if (elRepeatBtn) {
      elRepeatBtn.classList.toggle('is-active', repeatMode !== 'off');
      elRepeatBtn.classList.toggle('is-repeat-one', repeatMode === 'one');
      elRepeatBtn.title =
        repeatMode === 'one'
          ? 'Lặp lại 1 bài'
          : repeatMode === 'all'
          ? 'Lặp lại danh sách'
          : 'Lặp lại (Tắt)';
    }
  }

  function syncFavoriteUI(songId, fav, animate) {
    favOverrides.set(songId, !!fav);
    document.querySelectorAll(`[data-fav-song="${songId}"]`).forEach((b) => {
      b.classList.toggle('fav-active', fav);
      if (fav && animate) {
        b.classList.remove('heart-pop');
        void b.offsetWidth;
        b.classList.add('heart-pop');
      }
    });
    if (currentTrack && currentTrack.id === songId) {
      currentTrack.favorited = fav;
      if (elFavBtn) {
        elFavBtn.classList.toggle('fav-active', fav);
        elFavBtn.title = fav ? 'Bỏ khỏi Yêu thích' : 'Thêm vào Yêu thích';
        if (fav && animate) {
          elFavBtn.classList.remove('heart-pop');
          void elFavBtn.offsetWidth;
          elFavBtn.classList.add('heart-pop');
        }
      }
      if (elLyricsFavBtn && (!lyricsTrackId || lyricsTrackId === songId)) {
        elLyricsFavBtn.classList.toggle('fav-active', fav);
        const span = elLyricsFavBtn.querySelector('span');
        if (span) span.textContent = fav ? 'Đã thích' : 'Yêu thích';
      }
    }
    activeQueue.forEach((item) => {
      if (item.id === songId) item.favorited = fav;
    });
    visibleTracks.forEach((item) => {
      if (item.id === songId) item.favorited = fav;
    });
  }

  function syncActiveTrackRows() {
    const activeId = currentTrack && hasActivePlayback ? String(currentTrack.id) : '';
    const paused = audio.paused;
    document.querySelectorAll('tr[data-track-id]').forEach((row) => {
      const isCur = activeId !== '' && row.getAttribute('data-track-id') === activeId;
      row.classList.toggle('is-playing', isCur);
      row.classList.toggle('is-paused', isCur && paused);
    });
  }

  function syncFavoritesFromOverrides() {
    favOverrides.forEach((fav, songId) => {
      document.querySelectorAll(`[data-fav-song="${songId}"]`).forEach((b) => {
        b.classList.toggle('fav-active', fav);
      });
    });
    if (currentTrack) {
      const domHeart = document.querySelector(`[data-fav-song="${currentTrack.id}"]`);
      if (domHeart && !favOverrides.has(currentTrack.id)) {
        const domFav = domHeart.classList.contains('fav-active');
        currentTrack.favorited = domFav;
        if (elFavBtn) {
          elFavBtn.classList.toggle('fav-active', domFav);
          elFavBtn.title = domFav ? 'Bỏ khỏi Yêu thích' : 'Thêm vào Yêu thích';
        }
      }
    }
  }

  // Called after every PJAX DOM swap — NEVER touches <audio>, audio.src, or activeQueue!
  function syncUI() {
    refreshVisibleTracks();
    if (!currentTrack && visibleTracks.length > 0) {
      // Prime ready-state bar preview without starting playback or setting hasActivePlayback
      currentTrack = visibleTracks[0];
      applyTrackMetadataToBar(currentTrack);
    }
    syncActiveTrackRows();
    syncFavoritesFromOverrides();
    syncPlayerVisibility();
    refreshAllQueueViews();
  }

  // Live-updates player entitlement config after PJAX plan upgrade/cancel without interrupting audio
  function syncConfig(nextCfg) {
    if (!nextCfg || typeof nextCfg !== 'object') return;
    Object.assign(cfg, nextCfg);

    if (elQualityBadge) {
      elQualityBadge.textContent = `${cfg.quality}kbps`;
      elQualityBadge.className = `badge ${cfg.quality >= 320 ? 'badge-lime' : 'badge-muted'} mono-num`;
    }
    if (elDlBtn) {
      elDlBtn.classList.toggle('is-locked', !cfg.canOffline);
      elDlBtn.title = cfg.canOffline ? 'Tải ngoại tuyến (320kbps)' : 'Nâng cấp gói trả phí để tải nhạc ngoại tuyến';
    }
    if (elDlLock) {
      elDlLock.style.display = cfg.canOffline ? 'none' : '';
    }
    if (elLyricsDlBtn) {
      elLyricsDlBtn.classList.toggle('is-locked', !cfg.canOffline);
      elLyricsDlBtn.title = cfg.canOffline ? 'Tải ngoại tuyến (320kbps)' : 'Nâng cấp gói trả phí để tải nhạc ngoại tuyến';
    }
    // If customer just upgraded to Paid while an ad was playing, unlock immediately!
    if (!cfg.hasAds && isPlayingAd) {
      finishAdAndResume();
    }
    if (!cfg.hasAds) {
      adTrackCounter = 0;
      saveAdCounter(0);
    }
  }

  // Extract gentle ambient tint from playing track cover art
  function updateLyricsAmbient(coverUrl) {
    if (!elLyricsAmbient || !coverUrl) return;
    const fallbackPalettes = [
      ['rgba(184, 255, 0, 0.14)', 'rgba(56, 189, 248, 0.12)'],
      ['rgba(244, 63, 94, 0.16)', 'rgba(168, 85, 247, 0.12)'],
      ['rgba(245, 158, 11, 0.16)', 'rgba(132, 204, 22, 0.10)'],
      ['rgba(16, 185, 129, 0.16)', 'rgba(59, 130, 246, 0.12)'],
    ];
    const seedIdx = currentTrack ? currentTrack.id % fallbackPalettes.length : 0;
    const applyGrad = (c1, c2) => {
      elLyricsAmbient.style.background =
        `radial-gradient(55% 60% at 22% 38%, ${c1} 0%, rgba(10, 11, 13, 0) 74%), ` +
        `radial-gradient(52% 55% at 78% 68%, ${c2} 0%, rgba(10, 11, 13, 0) 76%)`;
    };
    applyGrad(fallbackPalettes[seedIdx][0], fallbackPalettes[seedIdx][1]);

    try {
      const img = new Image();
      img.crossOrigin = 'anonymous';
      img.onload = () => {
        try {
          const canvas = document.createElement('canvas');
          canvas.width = 16;
          canvas.height = 16;
          const ctx = canvas.getContext('2d');
          ctx.drawImage(img, 0, 0, 16, 16);
          const data = ctx.getImageData(0, 0, 16, 16).data;
          let r = 0, g = 0, b = 0, cnt = 0;
          for (let i = 0; i < data.length; i += 16) {
            r += data[i];
            g += data[i + 1];
            b += data[i + 2];
            cnt++;
          }
          if (cnt > 0) {
            r = Math.round(r / cnt);
            g = Math.round(g / cnt);
            b = Math.round(b / cnt);
            applyGrad(
              `rgba(${r}, ${g}, ${b}, 0.24)`,
              `rgba(${Math.min(255, r + 35)}, ${Math.min(255, g + 25)}, ${Math.min(255, b + 20)}, 0.12)`
            );
          }
        } catch (e) {}
      };
      img.src = coverUrl;
    } catch (e) {}
  }

  function escapeHtml(str) {
    return String(str || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;');
  }
  function escapeAttr(str) {
    return escapeHtml(str).replace(/"/g, '&quot;');
  }

  function renderQueueList(targetEl, allowRemove) {
    if (!targetEl) return;
    const displayQueue = activeQueue.length > 0 ? activeQueue : visibleTracks;
    if (!currentTrack && displayQueue.length === 0) {
      targetEl.innerHTML =
        '<div class="empty-state" style="padding:36px 16px;"><div class="empty-state-title">Hàng đợi đang trống</div><div class="empty-state-desc">Chọn một bài hát hoặc playlist để bắt đầu nghe.</div></div>';
      if (elQueueBadge) elQueueBadge.textContent = '0 bài';
      return;
    }

    const totalCnt = displayQueue.length || (currentTrack ? 1 : 0);
    if (elQueueBadge) elQueueBadge.textContent = totalCnt + ' bài';

    let html = '';
    if (currentTrack) {
      html += '<div class="queue-section-label">Đang phát</div>';
      html +=
        `<div class="queue-row is-current ${audio.paused ? 'is-paused' : ''}">` +
        `<img class="queue-thumb" src="${escapeAttr(currentTrack.cover)}" alt="">` +
        `<div class="queue-meta">` +
        `<div class="queue-title">${escapeHtml(currentTrack.title)}</div>` +
        `<div class="queue-artist">${escapeHtml(currentTrack.artist)}</div>` +
        `</div>` +
        `<span class="eq-indicator" aria-hidden="true"><i></i><i></i><i></i></span>` +
        `</div>`;
    }

    const upcoming = [];
    if (displayQueue.length > 0) {
      const curIdx = currentTrack ? displayQueue.findIndex((t) => t.id === currentTrack.id) : -1;
      for (let i = 0; i < displayQueue.length; i++) {
        if (i === curIdx) continue;
        upcoming.push({ track: displayQueue[i], qIndex: i });
      }
      if (curIdx >= 0) {
        const after = upcoming.filter((u) => u.qIndex > curIdx);
        const before = upcoming.filter((u) => u.qIndex < curIdx);
        upcoming.length = 0;
        upcoming.push(...after, ...before);
      }
    }

    html += `<div class="queue-section-label" style="margin-top:16px;">Tiếp theo (${upcoming.length})</div>`;
    if (upcoming.length === 0) {
      html += '<div class="notif-empty" style="text-align:left;padding:10px 4px;">Không có bài hát tiếp theo trong hàng đợi.</div>';
    } else {
      upcoming.forEach((u) => {
        const t = u.track;
        html +=
          `<div class="queue-row" data-queue-jump="${u.qIndex}">` +
          `<img class="queue-thumb" src="${escapeAttr(t.cover)}" alt="">` +
          `<div class="queue-meta">` +
          `<div class="queue-title">${escapeHtml(t.title)}</div>` +
          `<div class="queue-artist">${escapeHtml(t.artist)}</div>` +
          `</div>` +
          `<span class="mono-meta">${fmtTime(t.duration || 0)}</span>` +
          (allowRemove
            ? `<button type="button" class="queue-remove-btn" data-queue-remove="${u.qIndex}" title="Xóa khỏi hàng đợi" aria-label="Xóa khỏi hàng đợi">×</button>`
            : '') +
          `</div>`;
      });
    }
    targetEl.innerHTML = html;
  }

  function refreshAllQueueViews() {
    renderQueueList(elQueueBody, true);
    renderQueueList(elLyricsInlineQueue, false);
  }

  async function loadLyricsIntoOverlay(songId) {
    const id = songId || (currentTrack ? currentTrack.id : 0);
    if (!id) {
      showToast('Hãy chọn một bài hát để xem lời.', 'info');
      return false;
    }

    lyricsTrackId = id;
    if (elLyricsPanelText) {
      elLyricsPanelText.scrollTop = 0;
    }
    if (elLyricsLinesWrap) {
      elLyricsLinesWrap.innerHTML = '<div class="lyrics-empty-box">Đang tải lời bài hát...</div>';
    }

    try {
      const res = await fetch(cfg.apiBase + '?action=get_lyrics&ma_bai_hat=' + encodeURIComponent(id), {
        credentials: 'same-origin',
      });
      const data = await res.json();
      if (!data.ok) {
        if (elLyricsLinesWrap) {
          elLyricsLinesWrap.innerHTML = '<div class="lyrics-empty-box">Không tìm thấy thông tin bài hát.</div>';
        }
        return false;
      }

      if (elLyricsCover) elLyricsCover.src = data.cover;
      if (elLyricsTitle) elLyricsTitle.textContent = data.title;
      if (elLyricsArtist) {
        elLyricsArtist.textContent = data.artist;
        if (elLyricsArtist.tagName === 'A') {
          elLyricsArtist.href = data.artist_url || '#';
        }
      }
      if (elLyricsMeta) {
        const metaParts = [data.album, data.genre, fmtTime(data.duration || 0)].filter(Boolean);
        elLyricsMeta.textContent = metaParts.join(' · ');
      }
      if (elLyricsFavBtn) {
        elLyricsFavBtn.classList.toggle('fav-active', !!data.favorited);
        const sp = elLyricsFavBtn.querySelector('span');
        if (sp) sp.textContent = data.favorited ? 'Đã thích' : 'Yêu thích';
      }
      updateLyricsAmbient(data.cover);

      const raw = (data.lyrics || '').replace(/[\u200E\u200F\uFEFF]/g, '').trim();
      const lines = raw
        .split(/\r?\n/)
        .map((l) => l.trim())
        .filter((l) => l.length > 0);

      if (!data.has_lyrics || lines.length === 0) {
        elLyricsLinesWrap.innerHTML =
          '<div class="lyrics-empty-box">' +
          '<div class="lyrics-empty-title">Chưa có lời bài hát</div>' +
          '<div class="lyrics-empty-desc">Lời bài hát cho ca khúc này đang được nhà cung cấp cập nhật.</div>' +
          '</div>';
      } else {
        const frag = document.createDocumentFragment();
        const sectionRegex = /^\[(.+)\]$/;
        lines.forEach((line, idx) => {
          const match = line.match(sectionRegex);
          if (match) {
            const tagEl = document.createElement('div');
            tagEl.className = 'lyrics-section-tag' + (idx === 0 ? ' is-first' : '');
            tagEl.textContent = match[1].trim();
            frag.appendChild(tagEl);
          } else {
            const p = document.createElement('p');
            p.className = 'lyrics-static-line';
            p.textContent = line;
            frag.appendChild(p);
          }
        });
        elLyricsLinesWrap.innerHTML = '';
        elLyricsLinesWrap.appendChild(frag);
      }

      if (elLyricsPanelText) {
        elLyricsPanelText.scrollTop = 0;
      }
      refreshAllQueueViews();
      return true;
    } catch (e) {
      return false;
    }
  }

  function setLyricsOpen(willOpen, songId) {
    if (!elLyricsOverlay) return;
    if (willOpen) {
      if (queueOpen) setQueueOpen(false);
      lyricsOpen = true;
      elLyricsOverlay.classList.add('open');
      elLyricsOverlay.setAttribute('aria-hidden', 'false');
      document.body.classList.add('lyrics-open');
      if (elLyricsBtn) elLyricsBtn.classList.add('is-active');
      document.body.style.overflow = 'hidden';
      loadLyricsIntoOverlay(songId || (currentTrack ? currentTrack.id : 0));
    } else {
      lyricsOpen = false;
      elLyricsOverlay.classList.remove('open');
      elLyricsOverlay.setAttribute('aria-hidden', 'true');
      document.body.classList.remove('lyrics-open');
      if (elLyricsBtn) elLyricsBtn.classList.remove('is-active');
      document.body.style.overflow = '';
    }
  }

  function setQueueOpen(willOpen) {
    if (!elQueueBackdrop) return;
    if (willOpen) {
      if (lyricsOpen) setLyricsOpen(false);
      refreshAllQueueViews();
      queueOpen = true;
      elQueueBackdrop.classList.add('open');
      if (elQueueBtn) elQueueBtn.classList.add('is-active');
    } else {
      queueOpen = false;
      elQueueBackdrop.classList.remove('open');
      if (elQueueBtn) elQueueBtn.classList.remove('is-active');
    }
  }

  function applyTrackMetadataToBar(track) {
    if (!track) return;
    if (elThumb) elThumb.src = track.cover;
    if (elTitle) elTitle.textContent = track.title;
    if (elArtist) {
      elArtist.textContent = track.artist;
      if (elArtist.tagName === 'A') {
        const artistHref = track.artist_url || (track.artist_id ? '/prism/customer/artist.php?id=' + encodeURIComponent(track.artist_id) : '#');
        elArtist.href = artistHref;
      }
    }
    if (elTotTime) elTotTime.textContent = fmtTime(track.duration || 0);
    if (elFavBtn) {
      const isFav = favOverrides.has(track.id) ? favOverrides.get(track.id) : !!track.favorited;
      elFavBtn.classList.toggle('fav-active', isFav);
      elFavBtn.title = isFav ? 'Bỏ khỏi Yêu thích' : 'Thêm vào Yêu thích';
    }
  }

  function loadAndPlay(track) {
    if (!track) return;
    currentTrack = track;
    hasActivePlayback = true;
    loggedTrackId = null;

    const src = cfg.quality >= 320 && track.audio320 ? track.audio320 : track.audio128;
    audio.pause();
    audio.currentTime = 0;
    audio.src = src;
    audio.load();
    audio.play().catch(() => {});

    applyTrackMetadataToBar(track);
    updateMediaSessionMetadata(track);
    syncDocumentTitle();
    if (elCurTime) elCurTime.textContent = '0:00';
    if (elSeek) {
      elSeek.value = '0';
      setSliderVisual(elSeek, 0);
    }
    if (elPlayBtn) elPlayBtn.textContent = '❚❚';

    syncPlayerVisibility();
    syncActiveTrackRows();
    refreshAllQueueViews();
    if (lyricsOpen) {
      loadLyricsIntoOverlay(track.id);
    }
    persistState(true);

    // Log listen after playback starts
    setTimeout(() => {
      if (currentTrack && currentTrack.id === track.id && loggedTrackId !== track.id) {
        loggedTrackId = track.id;
        apiPost({
          action: 'log_listen',
          ma_bai_hat: track.id,
          thoi_gian_nghe_giay: track.duration || 180,
        })
          .then((data) => {
            if (data.ok && data.luot_nghe !== undefined) {
              document.querySelectorAll(`[data-plays-for="${track.id}"]`).forEach((el) => {
                el.textContent = Number(data.luot_nghe).toLocaleString('vi-VN');
              });
            }
          })
          .catch(() => {});
      }
    }, 1200);
  }

  function ensureActiveQueuePopulated() {
    if (activeQueue.length === 0 && visibleTracks.length > 0) {
      activeQueue = visibleTracks.slice();
    }
  }

  function pickNextIndex(direction) {
    ensureActiveQueuePopulated();
    if (activeQueue.length === 0) return -1;
    if (currentIndex < 0 && currentTrack) {
      currentIndex = activeQueue.findIndex((t) => t.id === currentTrack.id);
    }
    if (isShuffle && activeQueue.length > 1) {
      let randIdx = currentIndex;
      let tries = 0;
      while (randIdx === currentIndex && tries < 8) {
        randIdx = Math.floor(Math.random() * activeQueue.length);
        tries++;
      }
      return randIdx;
    }
    return (currentIndex + direction + activeQueue.length) % activeQueue.length;
  }

  function trySkip(direction) {
    if (isPlayingAd) {
      notifyAdLocked();
      return;
    }
    ensureActiveQueuePopulated();
    if (activeQueue.length === 0) return;

    const nextIdx = pickNextIndex(direction);
    if (nextIdx >= 0) {
      currentIndex = nextIdx;
      requestPlayTrack(activeQueue[currentIndex]);
    }
  }

  function triggerOfflineDownload(songId, trackTitle) {
    const id = songId || (currentTrack ? currentTrack.id : 0);
    const title = trackTitle || (currentTrack ? currentTrack.title : 'bài hát');
    if (!cfg.canOffline) {
      showToast(
        'Tính năng Tải nhạc ngoại tuyến chỉ dành cho gói Cao Cấp, Gia đình và Sinh viên.',
        'warning',
        {
          title: 'Nâng cấp để tải nhạc ngoại tuyến',
          actionHref: cfg.plansUrl,
          actionLabel: 'Xem các gói dịch vụ →',
          duration: 5400,
        }
      );
      return;
    }
    if (!id) {
      showToast('Hãy chọn một bài hát trước khi tải.', 'info');
      return;
    }
    showToast(`Đang tải "${title}" (320kbps) cho chế độ ngoại tuyến...`, 'success');
    const dlBase = cfg.downloadUrl || '/prism/customer/download.php';
    const dlUrl = dlBase + '?id=' + encodeURIComponent(id);
    const link = document.createElement('a');
    link.href = dlUrl;
    link.setAttribute('data-no-pjax', '');
    link.style.display = 'none';
    document.body.appendChild(link);
    link.click();
    setTimeout(() => link.remove(), 1200);
  }

  // Public API (exposed as BOTH PRISMPlayer and prismPlayer)
  const playerApi = {
    playTrack: function (track) {
      if (isPlayingAd) {
        notifyAdLocked();
        return;
      }
      refreshVisibleTracks();
      // User explicitly chose a track -> adopt current visibleTracks as activeQueue
      if (visibleTracks.length > 0) {
        activeQueue = visibleTracks.slice();
      }
      const idx = activeQueue.findIndex((t) => t.id === track.id);
      if (idx >= 0) {
        currentIndex = idx;
      } else {
        activeQueue.unshift(track);
        currentIndex = 0;
      }
      requestPlayTrack(track);
    },
    playFirst: function () {
      if (isPlayingAd) {
        notifyAdLocked();
        return;
      }
      refreshVisibleTracks();
      if (visibleTracks.length > 0) {
        activeQueue = visibleTracks.slice();
        currentIndex = 0;
        requestPlayTrack(activeQueue[0]);
      } else if (activeQueue.length > 0) {
        currentIndex = 0;
        requestPlayTrack(activeQueue[0]);
      }
    },
    playQueue: function (tracks) {
      if (isPlayingAd) {
        notifyAdLocked();
        return;
      }
      if (!Array.isArray(tracks) || tracks.length === 0) {
        this.playFirst();
        return;
      }
      activeQueue = tracks.slice();
      currentIndex = 0;
      requestPlayTrack(activeQueue[0]);
    },
    playQueueShuffled: function (tracks) {
      if (isPlayingAd) {
        notifyAdLocked();
        return;
      }
      if (!Array.isArray(tracks) || tracks.length === 0) {
        this.playFirst();
        return;
      }
      const copy = tracks.slice();
      for (let i = copy.length - 1; i > 0; i--) {
        const j = Math.floor(Math.random() * (i + 1));
        [copy[i], copy[j]] = [copy[j], copy[i]];
      }
      isShuffle = true;
      updateTransportToggleUI();
      activeQueue = copy;
      currentIndex = 0;
      requestPlayTrack(activeQueue[0]);
    },
    toggleFavorite: async function (songId) {
      const id = songId || (currentTrack ? currentTrack.id : 0);
      if (!id) {
        showToast('Hãy chọn một bài hát trước.', 'info');
        return;
      }
      const res = await apiPost({ action: 'toggle_favorite', ma_bai_hat: id });
      if (!res.ok) return;
      const fav = !!res.favorited;
      syncFavoriteUI(id, fav, true);
      persistState(true);
      showToast(fav ? 'Đã thêm vào Yêu thích.' : 'Đã bỏ khỏi Yêu thích.', 'success');
    },
    openLyrics: function (songId) {
      const targetId = songId || (currentTrack ? currentTrack.id : 0);
      if (lyricsOpen && (!songId || songId === lyricsTrackId)) {
        setLyricsOpen(false);
      } else {
        setLyricsOpen(true, targetId);
      }
    },
    toggleQueue: function (forceState) {
      const next = typeof forceState === 'boolean' ? forceState : !queueOpen;
      setQueueOpen(next);
    },
    openAddToPlaylist: async function (songId) {
      const id = songId || (currentTrack ? currentTrack.id : 0);
      if (!id) {
        showToast('Hãy chọn một bài hát trước.', 'info');
        return;
      }
      document.getElementById('pl-modal-song-id').value = id;
      const listBox = document.getElementById('pl-modal-list');
      listBox.innerHTML = '<div style="color:var(--text-secondary);font-size:13px;">Đang tải danh sách...</div>';
      document.getElementById('playlist-modal').classList.add('open');

      const res = await fetch(cfg.apiBase + '?action=get_playlists', { credentials: 'same-origin' });
      const data = await res.json();
      if (!data.ok || !data.playlists || data.playlists.length === 0) {
        listBox.innerHTML = '<div style="color:var(--text-secondary);font-size:13px;">Bạn chưa có playlist nào. Hãy tạo mới bên dưới.</div>';
        return;
      }
      listBox.innerHTML = '';
      data.playlists.forEach((pl) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-secondary btn-block';
        btn.style.justifyContent = 'space-between';
        btn.style.marginBottom = '8px';
        btn.innerHTML = `<span>${escapeHtml(pl.ten_dsp)}</span><span class="mono-meta">${pl.so_bai} bài</span>`;
        btn.onclick = async () => {
          const r = await apiPost({ action: 'add_to_playlist', ma_dsp: pl.ma_dsp, ma_bai_hat: id });
          document.getElementById('playlist-modal').classList.remove('open');
          showToast(r.ok ? `Đã thêm vào "${pl.ten_dsp}".` : (r.error || 'Lỗi thêm playlist'), !r.ok);
        };
        listBox.appendChild(btn);
      });
    },
    downloadOffline: function (songIdOrTitle, maybeTitle) {
      if (typeof songIdOrTitle === 'number') {
        triggerOfflineDownload(songIdOrTitle, maybeTitle);
      } else {
        triggerOfflineDownload(currentTrack ? currentTrack.id : 0, songIdOrTitle);
      }
    },
    syncUI,
    syncConfig,
    clearStorage: clearAllPlayerStorage,
    setBaseTitle: function (nextTitle) {
      if (typeof nextTitle === 'string' && nextTitle.trim() !== '') {
        basePageTitle = nextTitle.trim();
        syncDocumentTitle();
      }
    },
    isActive: () => hasActivePlayback,
    isPlaying: () => !audio.paused && !audio.ended && !!currentTrack,
    getState: () => ({
      currentTrack,
      hasActivePlayback,
      paused: audio.paused,
      currentTime: audio.currentTime,
      activeQueueCount: activeQueue.length,
      visibleTracksCount: visibleTracks.length,
    }),
  };

  window.PRISMPlayer = playerApi;
  window.prismPlayer = playerApi;

  // Transport controls wiring (bound once on persistent shell)
  if (elPlayBtn) {
    elPlayBtn.addEventListener('click', () => {
      if (!currentTrack) {
        playerApi.playFirst();
        return;
      }
      if (!audio.src) {
        ensureActiveQueuePopulated();
        loadAndPlay(currentTrack);
        return;
      }
      if (audio.paused) {
        hasActivePlayback = true;
        syncPlayerVisibility();
        audio.play().catch(() => {});
      } else {
        audio.pause();
      }
    });
  }
  if (elPrevBtn) elPrevBtn.addEventListener('click', () => trySkip(-1));
  if (elNextBtn) elNextBtn.addEventListener('click', () => trySkip(1));

  if (elShuffleBtn) {
    elShuffleBtn.addEventListener('click', () => {
      isShuffle = !isShuffle;
      updateTransportToggleUI();
      persistState(true);
      showToast(isShuffle ? 'Đã bật chế độ Trộn bài.' : 'Đã tắt chế độ Trộn bài.', 'info');
    });
  }

  if (elRepeatBtn) {
    elRepeatBtn.addEventListener('click', () => {
      repeatMode = repeatMode === 'off' ? 'all' : repeatMode === 'all' ? 'one' : 'off';
      updateTransportToggleUI();
      persistState(true);
      const msg =
        repeatMode === 'one'
          ? 'Lặp lại 1 bài hiện tại.'
          : repeatMode === 'all'
          ? 'Lặp lại toàn bộ danh sách phát.'
          : 'Đã tắt chế độ Lặp lại.';
      showToast(msg, 'info');
    });
  }

  if (elSeek) {
    elSeek.addEventListener('input', () => {
      if (isPlayingAd) {
        notifyAdLocked();
        return;
      }
      const dur = isFinite(audio.duration) && audio.duration > 0 ? audio.duration : (currentTrack ? currentTrack.duration : 0);
      const pct = parseFloat(elSeek.value || '0');
      setSliderVisual(elSeek, pct);
      if (dur > 0) {
        const target = (pct / 100) * dur;
        if (isFinite(audio.duration) && audio.duration > 0) {
          audio.currentTime = target;
        }
        if (elCurTime) elCurTime.textContent = fmtTime(target);
        updateMediaSessionPosition();
      }
    });
  }

  if (elMuteBtn) {
    elMuteBtn.addEventListener('click', () => {
      if (isMuted || audio.volume <= 0.001) {
        isMuted = false;
        if (savedVolume <= 0.05) savedVolume = 0.7;
      } else {
        savedVolume = audio.volume > 0 ? audio.volume : savedVolume;
        isMuted = true;
      }
      updateVolumeUI();
      persistState(true);
      const pct = Math.round((isMuted ? 0 : savedVolume) * 100);
      showVolumeHud(isMuted ? 'Đã tắt tiếng (0%)' : `Âm lượng: ${pct}%`);
    });
  }

  if (elVolume) {
    elVolume.addEventListener('input', () => {
      const v = parseFloat(elVolume.value || '0');
      if (v <= 0.001) {
        isMuted = true;
      } else {
        isMuted = false;
        savedVolume = v;
      }
      updateVolumeUI();
      persistState(true);
    });
  }

  if (elFavBtn) elFavBtn.addEventListener('click', () => playerApi.toggleFavorite());
  if (elCoverBtn) elCoverBtn.addEventListener('click', () => playerApi.openLyrics());
  if (elLyricsBtn) elLyricsBtn.addEventListener('click', () => playerApi.openLyrics());
  if (elQueueBtn) elQueueBtn.addEventListener('click', () => playerApi.toggleQueue());
  if (elPlBtn) elPlBtn.addEventListener('click', () => playerApi.openAddToPlaylist());
  if (elDlBtn) elDlBtn.addEventListener('click', () => triggerOfflineDownload());

  // Full-Screen Lyrics internal controls
  if (elLyricsCloseBtn) elLyricsCloseBtn.addEventListener('click', () => setLyricsOpen(false));
  if (elLyricsFavBtn) elLyricsFavBtn.addEventListener('click', () => playerApi.toggleFavorite(lyricsTrackId || undefined));
  if (elLyricsPlBtn) elLyricsPlBtn.addEventListener('click', () => playerApi.openAddToPlaylist(lyricsTrackId || undefined));
  if (elLyricsDlBtn) elLyricsDlBtn.addEventListener('click', () => triggerOfflineDownload(lyricsTrackId || undefined, elLyricsTitle ? elLyricsTitle.textContent : undefined));
  if (elLyricsArtist && elLyricsArtist.tagName === 'A') {
    elLyricsArtist.addEventListener('click', (ev) => {
      const href = elLyricsArtist.getAttribute('href') || '';
      if (!href || href === '#') {
        ev.preventDefault();
        return;
      }
      setLyricsOpen(false);
    });
  }
  if (elArtist && elArtist.tagName === 'A') {
    elArtist.addEventListener('click', (ev) => {
      const href = elArtist.getAttribute('href') || '';
      if (!href || href === '#') {
        ev.preventDefault();
      } else if (lyricsOpen) {
        setLyricsOpen(false);
      }
    });
  }

  document.querySelectorAll('[data-lyrics-tab]').forEach((tabBtn) => {
    tabBtn.addEventListener('click', () => {
      const target = tabBtn.getAttribute('data-lyrics-tab');
      document.querySelectorAll('[data-lyrics-tab]').forEach((b) => b.classList.toggle('active', b === tabBtn));
      if (elLyricsPanelText) elLyricsPanelText.style.display = target === 'lyrics' ? '' : 'none';
      if (elLyricsPanelQueue) elLyricsPanelQueue.style.display = target === 'queue' ? '' : 'none';
      if (target === 'queue') refreshAllQueueViews();
    });
  });

  // Queue click delegation (jump to track OR remove from activeQueue)
  function bindQueueContainer(container) {
    if (!container) return;
    container.addEventListener('click', (ev) => {
      const remBtn = ev.target.closest('[data-queue-remove]');
      if (remBtn) {
        ev.stopPropagation();
        ensureActiveQueuePopulated();
        const rIdx = parseInt(remBtn.getAttribute('data-queue-remove'), 10);
        if (!isNaN(rIdx) && rIdx >= 0 && rIdx < activeQueue.length) {
          activeQueue.splice(rIdx, 1);
          if (currentTrack) {
            currentIndex = activeQueue.findIndex((t) => t.id === currentTrack.id);
          }
          refreshAllQueueViews();
          persistState(true);
        }
        return;
      }
      const jumpRow = ev.target.closest('[data-queue-jump]');
      if (jumpRow) {
        if (isPlayingAd) {
          notifyAdLocked();
          return;
        }
        ensureActiveQueuePopulated();
        const jIdx = parseInt(jumpRow.getAttribute('data-queue-jump'), 10);
        if (!isNaN(jIdx) && activeQueue[jIdx]) {
          currentIndex = jIdx;
          requestPlayTrack(activeQueue[jIdx]);
        }
      }
    });
  }
  bindQueueContainer(elQueueBody);
  bindQueueContainer(elLyricsInlineQueue);

  // Audio native events
  audio.addEventListener('loadedmetadata', () => {
    if (elTotTime && isFinite(audio.duration) && audio.duration > 0) {
      elTotTime.textContent = fmtTime(audio.duration);
    }
    updateMediaSessionPosition();
  });

  audio.addEventListener('timeupdate', () => {
    const dur = isFinite(audio.duration) && audio.duration > 0
      ? audio.duration
      : (isPlayingAd ? 15 : (currentTrack ? currentTrack.duration : 0));
    if (elCurTime) elCurTime.textContent = fmtTime(audio.currentTime);
    if (elTotTime && dur > 0) elTotTime.textContent = fmtTime(dur);
    if (elSeek && dur > 0) {
      const pct = (audio.currentTime / dur) * 100;
      elSeek.value = String(pct);
      setSliderVisual(elSeek, pct);
    }
    if (isPlayingAd) {
      updateAdCountdownUI();
      return;
    }
    persistState(false);
  });

  audio.addEventListener('play', () => {
    hasActivePlayback = true;
    if (elPlayBtn) elPlayBtn.textContent = '❚❚';
    syncPlayerVisibility();
    syncActiveTrackRows();
    refreshAllQueueViews();
    if (!isPlayingAd && currentTrack) updateMediaSessionMetadata(currentTrack);
    if ('mediaSession' in navigator) {
      try { navigator.mediaSession.playbackState = 'playing'; } catch (e) {}
    }
    updateMediaSessionPosition();
    syncDocumentTitle();
  });

  audio.addEventListener('pause', () => {
    if (elPlayBtn) elPlayBtn.textContent = '▶';
    syncActiveTrackRows();
    refreshAllQueueViews();
    if ('mediaSession' in navigator) {
      try { navigator.mediaSession.playbackState = 'paused'; } catch (e) {}
    }
    updateMediaSessionPosition();
    syncDocumentTitle();
    if (!isPlayingAd) persistState(true);
  });

  audio.addEventListener('ended', () => {
    if (isPlayingAd) {
      finishAdAndResume();
      return;
    }
    if (repeatMode === 'one' && currentTrack) {
      audio.currentTime = 0;
      audio.play().catch(() => {});
      return;
    }
    ensureActiveQueuePopulated();
    if (activeQueue.length === 0) {
      syncDocumentTitle();
      return;
    }

    const curIdx = currentTrack ? activeQueue.findIndex((t) => t.id === currentTrack.id) : currentIndex;
    const isLast = !isShuffle && curIdx >= activeQueue.length - 1;
    if (isLast && repeatMode === 'off') {
      if (elPlayBtn) elPlayBtn.textContent = '▶';
      syncActiveTrackRows();
      if ('mediaSession' in navigator) {
        try { navigator.mediaSession.playbackState = 'paused'; } catch (e) {}
      }
      syncDocumentTitle();
      return;
    }
    const nextIdx = pickNextIndex(1);
    if (nextIdx >= 0) {
      currentIndex = nextIdx;
      requestPlayTrack(activeQueue[currentIndex]);
    }
  });

  // OS / Windows 11 Media Session API Hardware & Overlay Controls
  if ('mediaSession' in navigator) {
    const safeAction = (name, handler) => {
      try {
        navigator.mediaSession.setActionHandler(name, handler);
      } catch (e) {}
    };
    safeAction('play', () => {
      if (!currentTrack) {
        playerApi.playFirst();
        return;
      }
      if (!audio.src) {
        ensureActiveQueuePopulated();
        loadAndPlay(currentTrack);
        return;
      }
      hasActivePlayback = true;
      syncPlayerVisibility();
      audio.play().catch(() => {});
    });
    safeAction('pause', () => {
      audio.pause();
    });
    safeAction('previoustrack', () => {
      trySkip(-1);
    });
    safeAction('nexttrack', () => {
      trySkip(1);
    });
    safeAction('seekbackward', (details) => {
      if (isPlayingAd) return;
      const offset = details && typeof details.seekOffset === 'number' ? details.seekOffset : 5;
      seekToSeconds((audio.currentTime || 0) - offset);
    });
    safeAction('seekforward', (details) => {
      if (isPlayingAd) return;
      const offset = details && typeof details.seekOffset === 'number' ? details.seekOffset : 5;
      seekToSeconds((audio.currentTime || 0) + offset);
    });
    safeAction('seekto', (details) => {
      if (isPlayingAd) return;
      if (!details || typeof details.seekTime !== 'number') return;
      if (details.fastSeek && typeof audio.fastSeek === 'function') {
        try { audio.fastSeek(details.seekTime); } catch (e) { seekToSeconds(details.seekTime); }
      } else {
        seekToSeconds(details.seekTime);
      }
    });
  }

  // Full Keyboard Shortcuts (strictly ignored while typing in input/textarea/select/contentEditable)
  // Space, ArrowUp/Down (+/-10% vol), ArrowLeft/Right (-/+5s), Shift+ArrowLeft/Right or P/N (prev/next),
  // M (mute), L (lyrics), R (repeat cycle), S (shuffle), Q (queue), Esc (close overlays)
  document.addEventListener('keydown', (ev) => {
    const target = ev.target;
    const tag = target && target.tagName ? target.tagName.toLowerCase() : '';
    const isTyping =
      tag === 'input' ||
      tag === 'textarea' ||
      tag === 'select' ||
      (target && target.isContentEditable) ||
      (target && typeof target.closest === 'function' && !!target.closest('[contenteditable="true"]'));

    if (ev.key === 'Escape') {
      if (lyricsOpen) setLyricsOpen(false);
      if (queueOpen) setQueueOpen(false);
      return;
    }
    if (isTyping || ev.ctrlKey || ev.metaKey || ev.altKey) return;

    const k = (ev.key || '').toLowerCase();

    if (ev.code === 'Space') {
      if (document.querySelector('.modal-backdrop.open')) return;
      ev.preventDefault();
      if (elPlayBtn) elPlayBtn.click();
    } else if (ev.key === 'ArrowUp') {
      if (document.querySelector('.modal-backdrop.open')) return;
      ev.preventDefault();
      adjustVolumeBy(0.1);
    } else if (ev.key === 'ArrowDown') {
      if (document.querySelector('.modal-backdrop.open')) return;
      ev.preventDefault();
      adjustVolumeBy(-0.1);
    } else if (ev.key === 'ArrowRight' && ev.shiftKey) {
      ev.preventDefault();
      trySkip(1);
    } else if (ev.key === 'ArrowLeft' && ev.shiftKey) {
      ev.preventDefault();
      trySkip(-1);
    } else if (ev.key === 'ArrowRight') {
      if (isPlayingAd) {
        ev.preventDefault();
        notifyAdLocked();
        return;
      }
      if (isFinite(audio.duration) && audio.duration > 0) {
        ev.preventDefault();
        seekToSeconds(audio.currentTime + 5);
      }
    } else if (ev.key === 'ArrowLeft') {
      if (isPlayingAd) {
        ev.preventDefault();
        notifyAdLocked();
        return;
      }
      if (isFinite(audio.duration) && audio.duration > 0) {
        ev.preventDefault();
        seekToSeconds(audio.currentTime - 5);
      }
    } else if (k === 'm') {
      ev.preventDefault();
      if (elMuteBtn) elMuteBtn.click();
    } else if (k === 'l') {
      ev.preventDefault();
      if (isPlayingAd) {
        notifyAdLocked();
        return;
      }
      playerApi.openLyrics();
    } else if (k === 'r') {
      ev.preventDefault();
      if (isPlayingAd) {
        notifyAdLocked();
        return;
      }
      if (elRepeatBtn) elRepeatBtn.click();
    } else if (k === 's') {
      ev.preventDefault();
      if (isPlayingAd) {
        notifyAdLocked();
        return;
      }
      if (elShuffleBtn) elShuffleBtn.click();
    } else if (k === 'q') {
      ev.preventDefault();
      playerApi.toggleQueue();
    } else if (k === 'n') {
      ev.preventDefault();
      trySkip(1);
    } else if (k === 'p') {
      ev.preventDefault();
      trySkip(-1);
    }
  });

  // Clear per-user player storage immediately when clicking Logout link
  document.addEventListener('click', (ev) => {
    const logoutLink = ev.target && typeof ev.target.closest === 'function'
      ? ev.target.closest('a[href*="logout.php"]')
      : null;
    if (logoutLink) {
      try { audio.pause(); } catch (e) {}
      clearAllPlayerStorage();
    }
  }, true);

  // Quick create playlist form in persistent modal
  const plCreateForm = document.getElementById('pl-quick-create-form');
  if (plCreateForm) {
    plCreateForm.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const nameInput = document.getElementById('pl-quick-name');
      const songId = document.getElementById('pl-modal-song-id').value;
      const name = (nameInput.value || '').trim();
      if (!name) return;
      const r = await apiPost({ action: 'create_playlist_quick', ten_dsp: name, ma_bai_hat: songId });
      if (r.ok) {
        nameInput.value = '';
        document.getElementById('playlist-modal').classList.remove('open');
        showToast(`Đã tạo playlist "${r.ten_dsp}" và thêm bài hát.`, 'success');
      } else {
        showToast(r.error || 'Không thể tạo playlist.', 'error');
      }
    });
  }

  // Initial mount: scan visibleTracks & restore previous session ONLY for the same authenticated userId
  refreshVisibleTracks();
  try {
    const rawSaved = sessionStorage.getItem(getPlayerStorageKey());
    if (rawSaved) {
      const st = JSON.parse(rawSaved);
      if (st && String(st.userId || '') === getActiveUserId()) {
        if (typeof st.volume === 'number' && st.volume >= 0 && st.volume <= 1) savedVolume = st.volume;
        isMuted = !!st.muted;
        isShuffle = !!st.shuffle;
        if (['off', 'all', 'one'].includes(st.repeat)) repeatMode = st.repeat;
        if (Array.isArray(st.activeQueue) && st.activeQueue.length > 0) {
          activeQueue = st.activeQueue;
        }
        if (st.hasActive && st.track && st.track.id) {
          hasActivePlayback = true;
          const fresh = visibleTracks.find((item) => item.id === st.track.id);
          currentTrack = fresh || st.track;
          if (activeQueue.length === 0) activeQueue = [currentTrack];
          currentIndex = activeQueue.findIndex((item) => item.id === currentTrack.id);
          const src = cfg.quality >= 320 && currentTrack.audio320 ? currentTrack.audio320 : currentTrack.audio128;
          audio.src = src;
          applyTrackMetadataToBar(currentTrack);

          const savedSec = Number(st.currentTime || 0);
          const estDur = currentTrack.duration || 0;
          if (savedSec > 0) {
            if (elCurTime) elCurTime.textContent = fmtTime(savedSec);
            if (elSeek && estDur > 0) {
              const pct = Math.min(100, (savedSec / estDur) * 100);
              elSeek.value = String(pct);
              setSliderVisual(elSeek, pct);
            }
            audio.addEventListener(
              'loadedmetadata',
              () => {
                if (isFinite(audio.duration) && savedSec < audio.duration) {
                  audio.currentTime = savedSec;
                }
              },
              { once: true }
            );
          }
        }
      }
    }
  } catch (e) {}

  if (!currentTrack && visibleTracks.length > 0) {
    currentTrack = visibleTracks[0];
    applyTrackMetadataToBar(currentTrack);
  }

  updateVolumeUI();
  updateTransportToggleUI();
  syncPlayerVisibility();
  syncActiveTrackRows();
  refreshAllQueueViews();

  window.addEventListener('beforeunload', () => {
    if (!isPlayingAd) persistState(true);
  });
})();
