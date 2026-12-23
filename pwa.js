(() => {
  'use strict';

  // Installation is controlled by the browser/OS, never by the website alone.
  const LEGACY_INSTALLED_KEY = 'urovia-pwa-installed-v1';
  const INSTALLED_HINT_KEY = 'urovia-pwa-installed-v2';
  const RELOAD_KEY = 'uvoria-sw-reloading';
  const UPDATE_CHECK_INTERVAL_MS = 30 * 1000;
  const updateOnly = () => document.body?.classList?.contains('paper-app') || document.body?.classList?.contains('paper-preview');
  let registration = null;
  let assessmentActive = false;
  let updatePending = false;
  let reloadPending = false;
  let releaseUpdateAvailable = false;
  let latestReleaseVersion = '';
  let updateCheckTimer = null;
  let updateRequested = false;
  let releaseCheckInFlight = false;
  let androidRelease = null;
  let androidReleaseLoading = false;
  let lastAndroidReleaseCheck = 0;
  let lastApkDownload = 0;
  let androidConfirmOpen = false;
  let androidPreviousFocus = null;
  let androidInertTarget = null;
  let androidPreviousInert = false;

  const modes = ['standalone'];
  const isStandalone = () =>
    modes.some(mode => window.matchMedia('(display-mode: ' + mode + ')').matches) ||
    window.navigator.standalone === true;
  const isNativeAndroid = () => /(?:^|\s)UROVIAAndroid\/[0-9]+(?:\.[0-9]+){2}(?:\s|$)/.test(navigator.userAgent || '');
  const installSuppressed = () => isStandalone() || isNativeAndroid() || updateOnly()
    || assessmentActive || assessmentUiVisible();

  function clearLegacyInstalledFlag() {
    try {
      window.localStorage.removeItem(LEGACY_INSTALLED_KEY);
      window.localStorage.removeItem(INSTALLED_HINT_KEY);
    } catch {}
  }

  function parseAndroidRelease(payload) {
    if (!payload || payload.package !== 'ru.urovia.app'
      || typeof payload.version !== 'string' || !/^\d+\.\d+\.\d+$/.test(payload.version)
      || !Number.isSafeInteger(payload.versionCode) || payload.versionCode < 1
      || !Number.isSafeInteger(payload.bytes) || payload.bytes < 1
      || typeof payload.sha256 !== 'string' || !/^[0-9a-f]{64}$/.test(payload.sha256)
      || payload.url !== '/downloads/android/urovia-' + payload.version + '.apk') return null;
    return Object.freeze({version:payload.version, versionCode:payload.versionCode,
      url:payload.url, bytes:payload.bytes, sha256:payload.sha256});
  }

  function setText(id, value) {
    const node = document.getElementById(id);
    if (node && node.textContent !== value) node.textContent = value;
  }

  function refreshInstallLinks() {
    document.documentElement.classList.toggle('pwa-standalone', isStandalone());
    const mount = document.getElementById('pwaLoginMount');
    if (!mount) return;
    const suppressed = installSuppressed();
    mount.classList.toggle('hidden', suppressed);
    const android = document.getElementById('pwaAndroidDownload');
    if (android) {
      android.disabled = !androidRelease || suppressed;
      android.title = androidRelease
        ? 'UROVIA ' + androidRelease.version + ' · ' + (androidRelease.bytes / (1024*1024)).toFixed(2) + ' МБ · SHA-256: ' + androidRelease.sha256
        : 'Проверяем APK';
    }
    if (suppressed) {
      document.getElementById('pwaIosGuide')?.classList.add('hidden');
      closeAndroidConfirmation(false);
    }
    const confirmation = document.getElementById('pwaAndroidConfirmDownload');
    if (confirmation) confirmation.disabled = suppressed || androidReleaseLoading || !androidRelease;
    setText('pwaAndroidConfirmDetails', androidReleaseLoading ? 'Проверяем файл…'
      : androidRelease ? 'UROVIA ' + androidRelease.version + ' · ' + (androidRelease.bytes / (1024*1024)).toFixed(2) + ' МБ'
      : 'APK временно недоступен. Попробуйте позже.');
  }

  async function checkAndroidRelease(force = false) {
    // All uninstalled login-page visitors may download the official APK,
    // including desktop users transferring it to a phone.
    if (!document.getElementById('pwaLoginMount') || installSuppressed()
      || typeof window.fetch !== 'function' || androidReleaseLoading
      || (!force && Date.now() - lastAndroidReleaseCheck < 60000)) return;
    androidReleaseLoading = true;
    lastAndroidReleaseCheck = Date.now();
    refreshInstallLinks();
    try {
      const response = await window.fetch('/downloads/android/release.json', {
        cache:'no-store', credentials:'omit', redirect:'error', referrerPolicy:'no-referrer'
      });
      androidRelease = response.ok && response.url === window.location.origin + '/downloads/android/release.json'
        ? parseAndroidRelease(await response.json()) : null;
    } catch { androidRelease = null; }
    finally {
      androidReleaseLoading = false;
      refreshInstallLinks();
      setText('pwaDownloadStatus', androidRelease ? '' : 'APK временно недоступен. Обновите страницу позднее.');
    }
  }

  function closeAndroidConfirmation(restoreFocus = true) {
    if (!androidConfirmOpen) return;
    androidConfirmOpen = false;
    document.getElementById('pwaAndroidConfirm')?.classList.add('hidden');
    if (androidInertTarget) androidInertTarget.inert = androidPreviousInert;
    androidInertTarget = null;
    if (restoreFocus && !installSuppressed()) androidPreviousFocus?.focus();
    androidPreviousFocus = null;
  }

  function openAndroidConfirmation() {
    if (androidConfirmOpen || !androidRelease || installSuppressed()) return;
    const guide = document.getElementById('pwaIosGuide');
    if (guide && !guide.classList.contains('hidden')) return;
    const dialog = document.getElementById('pwaAndroidConfirm');
    if (!dialog) return;
    androidConfirmOpen = true;
    androidPreviousFocus = document.getElementById('pwaAndroidDownload');
    androidInertTarget = document.querySelector?.('main.auth-shell') || null;
    if (androidInertTarget) {
      androidPreviousInert = androidInertTarget.inert;
      androidInertTarget.inert = true;
    }
    dialog.classList.remove('hidden');
    // Default to Cancel so Enter after opening does not start a download.
    document.getElementById('pwaAndroidConfirmCancel')?.focus();
    // Refresh metadata before enabling confirmation, even if the cached
    // release shown on the login page is valid. Never auto-download on fetch.
    checkAndroidRelease(true).catch(() => {});
    refreshInstallLinks();
  }

  function downloadAndroidApk(event) {
    if (!androidConfirmOpen || !androidRelease || androidReleaseLoading || installSuppressed()
      || event?.isTrusted !== true || navigator.userActivation?.isActive === false
      || Date.now() - lastApkDownload < 1500) return;
    if (Date.now() - lastAndroidReleaseCheck >= 60000) {
      checkAndroidRelease(true).catch(() => {});
      return; // A fresh user confirmation is needed after a stale release check.
    }
    lastApkDownload = Date.now();
    // Consume this confirmation before dispatching the download. A second
    // click on the dialog can no longer start a second request.
    closeAndroidConfirmation();
    const link = document.createElement('a');
    link.href = androidRelease.url;
    link.download = androidRelease.url.split('/').pop();
    link.rel = 'noopener noreferrer';
    link.referrerPolicy = 'no-referrer';
    document.body.append(link);
    try { link.click(); }
    finally { link.remove(); }
    setText('pwaDownloadStatus', 'Откройте скачанный APK на Android и подтвердите установку.');
  }

  function ensureUi() {
    if (document.getElementById('pwaUpdateToast')) return;
    const update = document.createElement('div');
    update.id = 'pwaUpdateToast';
    update.className = 'pwa-update-toast hidden no-print';
    update.setAttribute('role','status');
    update.setAttribute('aria-live','polite');
    update.innerHTML = '<div><b>Доступно обновление UROVIA</b><span>Нажмите «Обновить», чтобы загрузить новую версию.</span></div>' +
      '<button type="button" id="pwaUpdateButton">Обновить UROVIA</button>';
    document.body.append(update);
    document.getElementById('pwaUpdateButton')?.addEventListener('click', applyAvailableUpdate);

    const mount = document.getElementById('pwaLoginMount');
    if (!mount) return; // No application actions in any cabinet or PAPER screen.
    const actions = document.createElement('div');
    actions.className = 'pwa-login-actions';
    actions.innerHTML = '<button type="button" id="pwaAndroidDownload" aria-haspopup="dialog" disabled><svg aria-hidden="true" viewBox="0 0 24 24" fill="currentColor"><path d="M6.3 7 4.8 4.8l1-.7 1.6 2.4A10 10 0 0 1 12 5.4c1.7 0 3.2.4 4.6 1.1l1.6-2.4 1 .7L17.7 7A9.2 9.2 0 0 1 22 15H2a9.2 9.2 0 0 1 4.3-8Zm1.5 4.8a1 1 0 1 0 0-2 1 1 0 0 0 0 2Zm8.4 0a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z"/></svg>Android</button>' +
      '<button type="button" id="pwaIosInstall" aria-haspopup="dialog"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="6" y="2" width="12" height="20" rx="3"/><path d="M10 19h4"/></svg>iOS</button>' +
      '<span id="pwaDownloadStatus" role="status" aria-live="polite"></span>';
    mount.append(actions);

    const guide = document.createElement('div');
    guide.id = 'pwaIosGuide';
    guide.className = 'pwa-ios-modal hidden';
    guide.innerHTML = '<div class="pwa-ios-card" role="dialog" aria-modal="true" aria-labelledby="pwaIosTitle">' +
      '<button type="button" class="pwa-ios-close" id="pwaGuideClose" aria-label="Закрыть">×</button>' +
      '<h2 id="pwaIosTitle">UROVIA на iPhone и iPad</h2>' +
      '<p>Откройте urovia.ru в Safari на iPhone или iPad.</p>' +
      '<ol><li><span>1</span>Нажмите кнопку «Поделиться» самого Safari.</li>' +
      '<li><span>2</span>Выберите «На экран Домой».</li>' +
      '<li><span>3</span>Нажмите «Добавить». Если есть переключатель «Открывать как веб-приложение», включите его.</li></ol>' +
      '<p>Запускайте UROVIA с нового значка на экране Домой.</p></div>';
    document.body.append(guide);
    const ios = document.getElementById('pwaIosInstall');
    const close = document.getElementById('pwaGuideClose');
    const androidDialog = document.createElement('div');
    androidDialog.id = 'pwaAndroidConfirm';
    androidDialog.className = 'pwa-ios-modal hidden';
    androidDialog.innerHTML = '<div class="pwa-ios-card" role="dialog" aria-modal="true" aria-labelledby="pwaAndroidConfirmTitle" aria-describedby="pwaAndroidConfirmDescription pwaAndroidConfirmDetails">' +
      '<button type="button" class="pwa-ios-close" id="pwaAndroidConfirmClose" aria-label="Закрыть">×</button>' +
      '<h2 id="pwaAndroidConfirmTitle">Скачать UROVIA для Android?</h2>' +
      '<p id="pwaAndroidConfirmDescription">Будет скачан APK приложения. Для установки потребуется подтверждение Android.</p>' +
      '<p id="pwaAndroidConfirmDetails" role="status" aria-live="polite"></p>' +
      '<div class="pwa-android-confirm-actions"><button type="button" id="pwaAndroidConfirmCancel">Отмена</button>' +
      '<button type="button" id="pwaAndroidConfirmDownload" disabled>Скачать APK</button></div></div>';
    document.body.append(androidDialog);
    document.getElementById('pwaAndroidDownload')?.addEventListener('click', openAndroidConfirmation);
    document.getElementById('pwaAndroidConfirmDownload')?.addEventListener('click', downloadAndroidApk);
    document.getElementById('pwaAndroidConfirmCancel')?.addEventListener('click', () => closeAndroidConfirmation());
    document.getElementById('pwaAndroidConfirmClose')?.addEventListener('click', () => closeAndroidConfirmation());
    document.addEventListener('keydown', event => {
      if (!androidConfirmOpen) return;
      if (event.key === 'Escape') {
        event.preventDefault();
        closeAndroidConfirmation();
      } else if (event.key === 'Tab') {
        const controls = ['pwaAndroidConfirmClose','pwaAndroidConfirmCancel','pwaAndroidConfirmDownload']
          .map(id => document.getElementById(id)).filter(node => node && !node.disabled);
        const index = controls.indexOf(document.activeElement);
        event.preventDefault();
        const next = index < 0 ? (event.shiftKey ? controls.length - 1 : 0)
          : (index + (event.shiftKey ? -1 : 1) + controls.length) % controls.length;
        controls[next]?.focus();
      }
    });
    document.addEventListener('focusin', event => {
      if (androidConfirmOpen && !androidDialog.contains(event.target))
        document.getElementById('pwaAndroidConfirmCancel')?.focus();
    });
    ios?.addEventListener('click', () => {
      if (installSuppressed() || androidConfirmOpen) return;
      guide.classList.remove('hidden');
      close?.focus();
    });
    const closeGuide = () => {
      guide.classList.add('hidden');
      ios?.focus();
    };
    close?.addEventListener('click', closeGuide);
    document.addEventListener('keydown', event => {
      if (guide.classList.contains('hidden')) return;
      if (event.key === 'Escape') closeGuide();
      if (event.key === 'Tab') {
        event.preventDefault();
        close?.focus();
      }
    });
  }

  function loadedReleaseVersion() {
    return String(
      document.querySelector?.('meta[name="urovia-release"]')?.getAttribute?.('content') || ''
    ).trim();
  }

  async function checkForReleaseUpdate() {
    if (typeof window.fetch !== 'function' || releaseCheckInFlight) return;
    const loaded = loadedReleaseVersion();
    if (!loaded || loaded === 'dev') return;

    releaseCheckInFlight = true;
    try {
      const response = await window.fetch('./version.json?t=' + Date.now(), {
        cache: 'no-store',
        credentials: 'same-origin'
      });
      if (!response.ok) return;
      const payload = await response.json();
      const remote = String(payload?.version || payload?.sha || '').trim();
      if (!/^[a-f0-9]{40}$/i.test(remote)) return;

      latestReleaseVersion = remote;
      releaseUpdateAvailable = remote !== loaded;
      if (releaseUpdateAvailable) showUpdateReady();
      else {updatePending=false;hideUpdateReady();}
    } catch {
      // Keep the last known state on network failure.
    } finally {releaseCheckInFlight=false;}
  }

  async function checkForUpdates() {
    checkAndroidRelease().catch(() => {});
    await checkForReleaseUpdate();
    if (registration && releaseUpdateAvailable) {
      try { await registration.update(); } catch {}
    }
  }

  function hardReloadToLatest() {
    if(assessmentActive||assessmentUiVisible()){updateRequested=false;updatePending=true;const button=document.getElementById('pwaUpdateButton');if(button){button.disabled=false;button.textContent='Обновить UROVIA';}hideUpdateReady();return;}
    if (!window.location) return;
    const url = new URL(window.location.href);
    url.searchParams.set('urovia_update', (latestReleaseVersion || Date.now().toString()).slice(0, 16));
    try {sessionStorage.setItem(RELOAD_KEY, '1');} catch {}
    window.location.replace(url.toString());
  }

  async function applyAvailableUpdate() {
    if (assessmentActive || assessmentUiVisible()) {
      updatePending = true;
      hideUpdateReady();
      return;
    }

    if(updateOnly() && document.body?.classList?.contains('paper-app') && !window.confirm('Обновить UROVIA? Несохранённые вопросы и результаты сканирования могут быть потеряны.'))return;
    updateRequested=true;
    const toastButton = document.getElementById('pwaUpdateButton');
    if (toastButton) {
      toastButton.disabled = true;
      toastButton.textContent = 'Обновляем…';
    }

    try {
      if (registration) await registration.update();
    } catch {}

    if (registration?.waiting) {
      registration.waiting.postMessage({ type: 'SKIP_WAITING' });
      window.setTimeout(() => {if(updateRequested)hardReloadToLatest();}, 2500);
      return;
    }

    hardReloadToLatest();
  }

  function assessmentUiVisible() {
    const quizModal = document.getElementById('quizModal');
    if (!quizModal || quizModal.classList.contains('hidden')) return false;
    return Boolean(
      quizModal.querySelector('#realQuizForm')
      || quizModal.querySelector('.student-finish-result')
    );
  }

  function hideUpdateReady() {
    document.getElementById('pwaUpdateToast')?.classList.add('hidden');
  }

  function showUpdateReady() {
    if(updateRequested)return;
    if(loadedReleaseVersion() && loadedReleaseVersion()!=='dev' && !releaseUpdateAvailable)return;
    if (assessmentActive || assessmentUiVisible()) {
      updatePending = true;
      hideUpdateReady();
      return;
    }
    updatePending = false;
    document.getElementById('pwaUpdateToast')?.classList.remove('hidden');
  }

  window.addEventListener('urovia:assessment-state', event => {
    assessmentActive = Boolean(event.detail?.active);
    refreshInstallLinks();
    if (assessmentActive) {
      // Remember an already visible release notification while the student works.
      updatePending = updatePending || releaseUpdateAvailable;
      hideUpdateReady();
      return;
    }

    if (reloadPending) {
      reloadPending = false;
      if (sessionStorage.getItem(RELOAD_KEY) !== '1') {
        sessionStorage.setItem(RELOAD_KEY, '1');
        window.location.reload();
      }
      return;
    }

    if (updatePending && ((registration?.waiting && navigator.serviceWorker.controller) || releaseUpdateAvailable)) {
      window.setTimeout(showUpdateReady, 700);
    }
  });

  function watchRegistration(reg) {
    registration = reg;
    if (reg.waiting && navigator.serviceWorker.controller) showUpdateReady();
    reg.addEventListener('updatefound', () => {
      const installing = reg.installing;
      if (!installing) return;
      installing.addEventListener('statechange', () => {
        if (installing.state === 'installed' && navigator.serviceWorker.controller) showUpdateReady();
      });
    });
  }

  // Decline automatic browser install offers where cancelable, without
  // capturing an event or calling prompt(). The browser's manual menu remains
  // available and its other native UI is outside the site's control.
  window.addEventListener('beforeinstallprompt', event => {
    if (event.cancelable !== false) event.preventDefault();
  });
  window.addEventListener('pageshow', () => {
    refreshInstallLinks();
    checkForUpdates().catch(() => {});
  });
  window.addEventListener('focus', () => {
    refreshInstallLinks();
    checkForUpdates().catch(() => {});
  });
  window.addEventListener('online', () => checkForUpdates().catch(() => {}));
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) {
      refreshInstallLinks();
      checkForUpdates().catch(() => {});
    }
  });
  modes.forEach(mode => {
    const query = window.matchMedia('(display-mode: ' + mode + ')');
    if (typeof query.addEventListener === 'function') query.addEventListener('change', refreshInstallLinks);
    else if (typeof query.addListener === 'function') query.addListener(refreshInstallLinks);
  });

  async function initializePwa() {
    clearLegacyInstalledFlag();
    ensureUi();
    refreshInstallLinks();
    // Release checks also work when Service Worker is unavailable.
    window.addEventListener('load', () => checkForUpdates().catch(() => {}));
    if (typeof window.setInterval === 'function' && updateCheckTimer === null) {
      updateCheckTimer = window.setInterval(() => {if (!document.hidden) checkForUpdates().catch(() => {});},UPDATE_CHECK_INTERVAL_MS);
    }
    checkForReleaseUpdate().catch(() => {});
    checkAndroidRelease().catch(() => {});
    if (!('serviceWorker' in navigator)) return;
    try {
      const reg = await navigator.serviceWorker.register('./sw.js');
      watchRegistration(reg);
      navigator.serviceWorker.addEventListener('controllerchange', () => {
        // Another tab can activate a worker. Never reload this tab implicitly.
        if(!updateRequested){checkForReleaseUpdate().catch(()=>{});return;}
        updateRequested=false;hardReloadToLatest();
      });
      checkForReleaseUpdate().catch(() => {});
      window.setTimeout(() => {
        if (typeof sessionStorage.removeItem === 'function') sessionStorage.removeItem(RELOAD_KEY);
      }, 1500);
    } catch {
      // Web access remains available if the browser disables service workers.
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initializePwa, { once: true });
  } else {
    initializePwa();
  }
})();
