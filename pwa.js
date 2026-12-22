(() => {
  'use strict';

  // Installation is controlled by the browser/OS, never by the website alone.
  const LEGACY_INSTALLED_KEY = 'urovia-pwa-installed-v1';
  const INSTALLED_HINT_KEY = 'urovia-pwa-installed-v2';
  const RELOAD_KEY = 'uvoria-sw-reloading';
  const UPDATE_CHECK_INTERVAL_MS = 30 * 1000;
  const updateOnly = () => document.body?.classList?.contains('paper-app') || document.body?.classList?.contains('paper-preview');
  const capturedPrompts = new WeakSet();
  let deferredInstallPrompt = null;
  let pendingInstall = null;
  let lastAttempt = null;
  let installStatus = '';
  let webInstallBlocked = false;
  const INSTALL_WATCHDOG_MS = 12000;
  const INSTALL_CONFIRM_MS = 8000;
  let registration = null;
  let assessmentActive = false;
  let updatePending = false;
  let reloadPending = false;
  let confirmedBy = '';
  let installStateRevision = 0;
  let releaseUpdateAvailable = false;
  let latestReleaseVersion = '';
  let updateCheckTimer = null;
  let updateRequested = false;
  let releaseCheckInFlight = false;
  let androidRelease = null;
  let androidReleaseLoading = false;
  let lastAndroidReleaseCheck = 0;
  let lastApkDownload = 0;
  let apkDownloadStatus = '';

  const modes = ['standalone'];
  const isStandalone = () =>
    modes.some(mode => window.matchMedia('(display-mode: ' + mode + ')').matches) ||
    window.navigator.standalone === true;

  const isIOS = () =>
    /iphone|ipad|ipod/i.test(navigator.userAgent) ||
    (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

  const isSafari = () =>
    /safari/i.test(navigator.userAgent) &&
    !/chrome|crios|fxios|edgios|yabrowser|opr|opera|android/i.test(navigator.userAgent);

  // Android desktop mode may report Linux even in Client Hints.
  const browserIdentity = () => [navigator.userAgent || '',
    ...(Array.isArray(navigator.userAgentData?.brands) ? navigator.userAgentData.brands.map(entry=>entry.brand || '') : [])
  ].join(' ');
  const isMiBrowser = () => /(?:miui|mi|xiaomi)[\s_-]*browser/i.test(browserIdentity());
  const isNativeAndroid = () => /(?:^|\s)UROVIAAndroid\/[0-9]+(?:\.[0-9]+){2}(?:\s|$)/.test(navigator.userAgent || '');
  const isSamsungInternet = () => /samsungbrowser/i.test(navigator.userAgent || '');
  const isAndroid = () =>
    /android/i.test(String(navigator.userAgentData?.platform || '')) ||
    /android/i.test(String(navigator.platform || '')) ||
    /android|redmi|xiaomi/i.test(navigator.userAgent || '') ||
    isMiBrowser() || isSamsungInternet();
  // Touch does not identify an OS; use neutral guidance for an ambiguous device.
  const isTouchDevice = () =>
    Number(navigator.maxTouchPoints || 0) > 0 ||
    window.matchMedia('(pointer: coarse)').matches ||
    window.matchMedia('(any-pointer: coarse)').matches;
  const supportsWebInstall = () => typeof navigator.install === 'function';
  const isYandex = () => /yabrowser|yandex[\s_-]*browser/i.test(browserIdentity());
  const isFirefox = () => /firefox|fxios/i.test(navigator.userAgent);
  const isMac = () => /macintosh|mac os x/i.test(navigator.userAgent) && !isIOS();
  const isWindows = () => /windows/i.test(navigator.userAgent);
  const isEdge = () => /(?:edg|edga|edge)\//i.test(navigator.userAgent || '');
  const isOpera = () => /(?:opr|opera)\//i.test(navigator.userAgent || '');
  const isChrome = () => /chrome\//i.test(navigator.userAgent || '') && !isEdge() && !isOpera() && !isYandex() && !isSamsungInternet() && !isMiBrowser();
  // Some tablet browsers send desktop Linux identifiers. Keep the optional
  // Android handoff out of Windows/macOS/iOS, even if they have touch.
  const offerAndroidInstallOptions = () => !isIOS() && (isMiBrowser() ||
    (isYandex() && (isAndroid() || (/linux/i.test(navigator.userAgent) && isTouchDevice()))));
  const windowsShortcut = 'Для обычного ярлыка: рабочий стол Windows → правой кнопкой → «Создать» → «Ярлык», адрес https://urovia.ru/.';
  const desktopShortcut = () => isEdge()
    ? 'После установки: edge://apps → «Сведения» о UROVIA → «Создать ярлык на рабочем столе».'
    : isChrome()
      ? 'После установки: chrome://apps → правой кнопкой на UROVIA → «Создать ярлык» → рабочий стол.'
      : windowsShortcut;

  // The installed Android app is separate from the PWA. Mi/Yandex get APK
  // first when a verified release exists; other Android browsers retain PWA.
  const offerAndroidApk = () => !isIOS() && !isNativeAndroid() && !isWindows() && !isMac()
    && (isAndroid() || offerAndroidInstallOptions());
  const preferAndroidApk = () => !!androidRelease && offerAndroidApk() && offerAndroidInstallOptions();
  const apkSize = () => (androidRelease.bytes / (1024 * 1024)).toFixed(2) + ' МБ';
  const canDownloadApk = () => !!androidRelease && offerAndroidApk() && !installSuppressed()
    && !isStandalone() && !confirmedBy && !pendingInstall;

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

  async function checkAndroidRelease() {
    if (!offerAndroidApk() || updateOnly() || typeof window.fetch !== 'function'
      || androidReleaseLoading || Date.now() - lastAndroidReleaseCheck < 60000) return;
    androidReleaseLoading = true;
    lastAndroidReleaseCheck = Date.now();
    // Metadata must be current, same-origin, and never obtained through a redirect.
    try {
      const response = await window.fetch('/downloads/android/release.json', {
        cache:'no-store', credentials:'omit', redirect:'error', referrerPolicy:'no-referrer'
      });
      androidRelease = response.ok && (!response.url || response.url === window.location.origin + '/downloads/android/release.json')
        ? parseAndroidRelease(await response.json()) : null;
    } catch { androidRelease = null; }
    finally { androidReleaseLoading = false; refreshInstallButton(); }
  }

  function downloadAndroidApk(event) {
    // Must run in the actual user gesture (no async work, redirects, or retries).
    // Android—not the website—confirms the subsequent APK installation.
    if (!canDownloadApk() || event?.isTrusted === false || navigator.userActivation?.isActive === false
      || Date.now() - lastApkDownload < 1500) return;
    lastApkDownload = Date.now();
    const link = document.createElement('a');
    link.href = androidRelease.url;
    link.download = androidRelease.url.split('/').pop();
    link.rel = 'noopener noreferrer';
    link.referrerPolicy = 'no-referrer';
    document.body.append(link);
    try { link.click(); }
    finally { link.remove(); }
    apkDownloadStatus = 'Загрузка запрошена. Откройте скачанный APK в загрузках браузера и подтвердите установку Android. При запросе разрешите установку только из этого браузера. Сайт не может подтвердить установку.';
    // Don't move focus away from the browser's own download confirmation.
    showInstallGuide({focus:false});
    refreshNativeGuideAction();
  }

  const installAvailable = () => !isIOS() && (!!deferredInstallPrompt || (supportsWebInstall() && !webInstallBlocked));
  const installSuppressed = () => isNativeAndroid() || updateOnly() || assessmentActive || assessmentUiVisible();

  function clearLegacyInstalledFlag() {
    // Older versions saved manual confirmations, even for plain shortcuts.
    // Neither flag can tell us whether UROVIA is still installed today.
    try {
      window.localStorage.removeItem(LEGACY_INSTALLED_KEY);
      window.localStorage.removeItem(INSTALLED_HINT_KEY);
    } catch {}
  }

  function isUrovia(app) {
    if (app?.platform !== 'webapp' || (!app.url && !app.id)) return false;
    if ((app.url != null && typeof app.url !== 'string') || (app.id != null && typeof app.id !== 'string')) return false;
    try {
      const root = window.location.origin + '/';
      return (!app.url || new URL(app.url, root).href === root + 'manifest.webmanifest')
        && (!app.id || new URL(app.id, root).href === root);
    } catch { return false; }
  }

  function markInstalled(source) {
    installStateRevision++;
    clearPendingInstall();
    lastAttempt = null;
    installStatus = '';
    confirmedBy = source;
    deferredInstallPrompt = null;
    webInstallBlocked = false;
    refreshInstallButton();
  }

  async function detectInstalledPwa() {
    if (isStandalone()) {
      markInstalled('standalone');
      return;
    }
    if (typeof navigator.getInstalledRelatedApps !== 'function') return;
    // A check started before a click, a new prompt or a newer check is stale.
    const revision = ++installStateRevision;
    try {
      const apps = await navigator.getInstalledRelatedApps();
      if (revision !== installStateRevision || !Array.isArray(apps)) return;
      if (apps.some(isUrovia)) {
        markInstalled('related');
      } else if (confirmedBy === 'related') {
        confirmedBy = '';
        refreshInstallButton();
      }
    } catch {
      // An unavailable check is neither evidence of success nor of uninstall.
    }
  }

  function installButtonCopy() {
    if (pendingInstall) {
      return pendingInstall.confirming
        ? { label: 'Проверяем установку…', hint: 'Ждём подтверждения браузера' }
        : { label: 'Открываем установку…', hint: 'Ожидаем ответ браузера' };
    }
    if (preferAndroidApk()) return { label:'Установить UROVIA (APK)', hint:'Android · v' + androidRelease.version + ' · ' + apkSize() + ' · с подтверждением' };
    if (isIOS()) return { label: 'Как установить UROVIA', hint: 'iPhone / iPad' };
    if (!installAvailable()) {
      const hint = offerAndroidInstallOptions()
        ? (isMiBrowser() ? 'Через меню Mi Browser' : 'Через меню Яндекс Браузера')
        : 'Через меню браузера';
      return { label: 'Как установить UROVIA', hint };
    }
    return { label: 'Установить UROVIA', hint: isAndroid() ? 'Android · установить как приложение' : 'Приложение' };
  }

  function guideCopy() {
    if (isIOS()) {
      return {
        title: 'UROVIA на iPhone и iPad',
        description: isSafari()
          ? 'В Safari откройте меню страницы.'
          : 'Откройте меню страницы. Если нужного пункта нет, откройте urovia.ru в Safari.',
        steps: [
          'Нажмите «Поделиться» и выберите «На экран Домой».',
          'Включите «Открывать как веб-приложение», если есть такой переключатель, и нажмите «Добавить».'
        ],
        note: 'Запустите UROVIA с экрана Домой. В отдельном окне приложения кнопка установки исчезнет.'
      };
    }
    if (preferAndroidApk()) {
      return {
        title: 'Установка UROVIA на Android',
        description: 'Официальное приложение UROVIA скачивается с этого сайта как APK.',
        steps: [
          'Откройте скачанный файл UROVIA в загрузках браузера.',
          'Подтвердите установку в системном окне Android.',
          'Запустите UROVIA со значка на главном экране.'
        ],
        note: 'Скачивание не означает установку. Системное окно принадлежит Android; сайт его не обходит.'
      };
    }
    if (isAndroid() || offerAndroidInstallOptions()) {
      const name = isMiBrowser() ? 'Mi Browser' : isYandex() ? 'Яндекс Браузер'
        : isSamsungInternet() ? 'Samsung Internet' : isFirefox() ? 'Firefox'
        : isEdge() ? 'Edge' : isOpera() ? 'Opera' : isChrome() ? 'Chrome' : 'браузер';
      const menu = isYandex() ? 'Добавить на домашний экран' : 'Добавить на главный экран';
      return {
        title: isMiBrowser() ? 'UROVIA в Mi Browser' : 'UROVIA на Android',
        description: 'Откройте меню текущей страницы (' + name + '). APK-файл для этого не требуется.',
        steps: [
          isFirefox() ? 'Выберите «Установить», если этот пункт доступен.'
            : 'Найдите «Установить приложение» или «' + menu + '» и проверьте, что предлагает браузер.',
          'Если предлагается установка UROVIA, подтвердите её. Затем запустите приложение с главного экрана.'
        ],
        note: 'Если доступен только пункт «Создать ярлык», он добавляет ссылку на сайт. Ярлык сам по себе не подтверждает установку приложения.'
      };
    }

    if (isTouchDevice()) {
      return {
        title: 'Установка UROVIA',
        description: 'Откройте меню браузера (⋮ или ≡) и проверьте, доступна ли установка приложения.',
        steps: [
          isYandex()
            ? 'В Яндекс Браузере на Android: «Добавить на домашний экран» или «Добавить ярлык на рабочий стол».'
            : 'На планшете выберите «Установить приложение» или «Добавить на главный экран».',
          'Подтвердите установку приложения, если она доступна. Обычный ярлык лишь открывает ссылку.',
          ...(isWindows() ? [isYandex()
            ? 'На Windows: Умная строка → «Установить как приложение»; в настройках включите «Добавить ярлык».'
            : isFirefox()
              ? 'В Windows Firefox: значок веб-приложения в адресной строке, если доступен.'
              : 'На Windows также доступно меню Chrome / Edge или значок установки в адресной строке.', desktopShortcut()] : [])
        ],
        note: 'Доступные варианты зависят от браузера. Сайт не может вызвать недоступный системный диалог.'
      };
    }

    if (isYandex()) {
      return {
        title: 'UROVIA в Яндекс Браузере',
        description: 'На компьютере откройте UROVIA и установите через меню браузера.',
        steps: [
          'В Умной строке выберите «Установить как приложение».',
          'Выберите отдельное окно и включите в настройках «Добавить ярлык».'
        ],
        note: 'Если установка недоступна, попробуйте Chrome или Edge.'
      };
    }

    if (isFirefox()) {
      return {
        title: 'UROVIA в Firefox',
        description: isWindows()
          ? 'Веб-приложения доступны в Firefox для Windows с версии 143 (для версии из Microsoft Store — с 150).'
          : 'Веб-приложения Firefox доступны только в Windows.',
        steps: isWindows() ? [
          'Если в адресной строке есть значок веб-приложения, нажмите его. UROVIA откроется в своём окне, ярлык появится в меню «Пуск».',
          'Ярлык установленного приложения можно перетащить из меню «Пуск» на рабочий стол.',
          windowsShortcut
        ] : [
          'Для отдельного приложения откройте urovia.ru в Chrome или Edge.',
          'Для ярлыка сайта воспользуйтесь средствами браузера или компьютера.'
        ],
        note: 'Если значок веб-приложения отсутствует, используйте обычный ярлык или установите через Chrome / Edge.'
      };
    }

    if (isOpera() && isWindows()) {
      return {
        title: 'UROVIA в Opera',
        description: 'Если Opera предлагает установку сайта как приложения, подтвердите её. Иначе можно создать обычный ярлык.',
        steps: [
          windowsShortcut,
          'Для отдельного приложения без адресной строки используйте Chrome / Edge.'
        ],
        note: 'Сайт не может сам создать ярлык Windows без участия пользователя.'
      };
    }

    return {
      title: 'UROVIA на компьютере',
      description: 'Установите UROVIA как отдельное приложение. Если браузер поддерживает системный диалог, кнопка откроет его автоматически.',
      steps: [
        isMac() && isSafari()
          ? 'В Safari откройте «Файл» → «Добавить в Dock».'
          : isEdge()
            ? 'В Edge нажмите значок установки в адресной строке или меню ⋯ → «Дополнительные инструменты» → «Приложения» → «Установить этот сайт как приложение».'
            : 'В Chrome выберите установку приложения в меню или нажмите значок установки в адресной строке.',
        'Подтвердите установку UROVIA.',
        isWindows()
          ? desktopShortcut()
          : 'После установки UROVIA появится среди приложений системы; при необходимости закрепите её в Dock/панели или создайте ярлык средствами ОС.'
      ],
      note: 'Браузер и операционная система сами решают, создавать ли ярлык на рабочем столе. Сайт не может сделать это без системного подтверждения.'
    };
  }

  function showInstallGuide({ focus = true } = {}) {
    if (isStandalone() || confirmedBy || installSuppressed()) return;
    const guide = document.getElementById('pwaInstallGuide');
    if (!guide || !guide.classList.contains('hidden')) return;
    const copy = guideCopy();
    const title = document.getElementById('pwaGuideTitle');
    const description = document.getElementById('pwaGuideDescription');
    const steps = document.getElementById('pwaGuideSteps');
    const note = document.getElementById('pwaGuideNote');
    title.textContent = copy.title;
    description.textContent = copy.description;
    steps.replaceChildren();
    copy.steps.forEach((line, index) => {
      const item = document.createElement('li');
      const marker = document.createElement('span');
      marker.textContent = String(index + 1);
      item.append(marker, document.createTextNode(line));
      steps.append(item);
    });
    note.textContent = copy.note;
    document.getElementById('pwaAndroidOptions')?.classList.toggle('hidden', !offerAndroidInstallOptions());
    refreshNativeGuideAction();
    guide.classList.remove('hidden');
    if (focus) document.getElementById('pwaGuideClose')?.focus();
  }

  function setText(id, value) {
    const node = document.getElementById(id);
    if (node && node.textContent !== value) node.textContent = value;
  }

  function refreshNativeGuideAction() {
    const action = document.getElementById('pwaNativeGuideAction');
    if (!action) return;
    const ready = installAvailable();
    const apkReady = canDownloadApk();
    document.getElementById('pwaApkOptions')?.classList.toggle('hidden', !apkReady);
    setText('pwaApkInfo', apkReady ? 'UROVIA ' + androidRelease.version + ' · ' + apkSize() + ' · ru.urovia.app' : '');
    setText('pwaApkChecksum', apkReady ? androidRelease.sha256 : '');
    setText('pwaApkStatus', apkReady ? apkDownloadStatus : '');
    document.getElementById('pwaApkStatus')?.classList.toggle('hidden', !apkDownloadStatus);
    document.getElementById('pwaApkAction')?.setAttribute('aria-disabled', String(!apkReady));
    // Keep an already focused control in place while the browser owns the prompt.
    if (!pendingInstall) action.classList.toggle('hidden', !ready);
    action.setAttribute('aria-disabled', String(!!pendingInstall || !ready));
    const status = pendingInstall
      ? (pendingInstall.confirming ? 'Запрос принят. Проверяем установку UROVIA…' : 'Ждём ответа браузера…')
      : installStatus || (ready ? 'Можно запросить установку в этом браузере.' : '');
    setText('pwaNativeGuideStatus', status);
    document.getElementById('pwaNativeGuideStatus')?.classList.toggle('hidden', !status);
    document.getElementById('pwaCheckInstall')?.classList.toggle('hidden',
      isIOS() || typeof navigator.getInstalledRelatedApps !== 'function');
    const info = lastAttempt?.info;
    document.getElementById('pwaGuideOptions')?.classList.toggle('hidden',
      !status && !info && !offerAndroidInstallOptions() && !apkReady);
    document.getElementById('pwaInstallDetails')?.classList.toggle('hidden', !info);
    setText('pwaInstallReport', info || '');
  }

  function refreshInstallButton() {
    const button = document.getElementById('pwaInstallButton');
    if (!button) return;
    const standalone = isStandalone();
    const hidden = standalone || !!confirmedBy || installSuppressed();
    document.documentElement.classList.toggle('pwa-standalone', standalone);
    const copy = installButtonCopy();
    button.classList.toggle('hidden', hidden);
    button.classList.toggle('pwa-installing', !!pendingInstall);
    button.classList.toggle('pwa-install-android', isAndroid());
    button.classList.toggle('pwa-install-ios', isIOS());
    button.setAttribute('aria-disabled', String(hidden || !!pendingInstall));
    button.setAttribute('aria-label', copy.label);
    setText('pwaInstallIcon', pendingInstall ? '…' : '↓');
    setText('pwaInstallLabel', copy.label);
    setText('pwaInstallHint', copy.hint);
    refreshNativeGuideAction();
    if (hidden) document.getElementById('pwaInstallGuide')?.classList.add('hidden');
  }

  function clearPendingInstall() {
    if (!pendingInstall) return;
    window.clearTimeout(pendingInstall.timer);
    window.clearTimeout(pendingInstall.check);
    pendingInstall = null;
  }

  function showUnconfirmedInstall(attempt, message) {
    if (pendingInstall !== attempt) return;
    clearPendingInstall();
    installStatus = message;
    refreshInstallButton();
    if (!attempt.closed) showInstallGuide({ focus: false });
  }

  function armInstallWatchdog(attempt, delay) {
    window.clearTimeout(attempt.timer);
    attempt.timer = window.setTimeout(() => {
      if (pendingInstall !== attempt) return;
      attempt.info += ' · нет подтверждения за ' + (delay / 1000) + ' с';
      showUnconfirmedInstall(attempt, 'Браузер пока не подтвердил установку UROVIA. Если системное окно ещё открыто, завершите действие в нём.');
      detectInstalledPwa();
    }, delay);
  }

  function awaitInstallConfirmation(attempt) {
    if (pendingInstall !== attempt || attempt.confirming) return;
    attempt.confirming = true;
    armInstallWatchdog(attempt, INSTALL_CONFIRM_MS);
    refreshInstallButton();
    detectInstalledPwa();
    // Android may still be preparing a WebAPK. Only recheck, never re-prompt.
    attempt.check = window.setTimeout(() => {
      if (pendingInstall === attempt) detectInstalledPwa();
    }, 2000);
  }

  function recordOutcome(attempt, outcome) {
    if (lastAttempt !== attempt || attempt.settled) return;
    attempt.settled = true;
    attempt.info += ' · ' + outcome + ' (' + (Date.now() - attempt.started) + ' мс)';
    if (pendingInstall !== attempt) {
      // A late answer may justify another check, never another dialog.
      refreshNativeGuideAction();
      if (outcome === 'accepted' || outcome === 'resolved') detectInstalledPwa();
      return;
    }
    if (outcome === 'accepted' || outcome === 'resolved') {
      awaitInstallConfirmation(attempt);
    } else {
      showUnconfirmedInstall(attempt, outcome === 'dismissed' || outcome === 'AbortError'
        ? 'Окно установки закрыто. Установка не подтверждена.'
        : 'Браузер не подтвердил установку. Проверьте доступные действия в его меню.');
    }
  }

  function requestInstall() {
    if (pendingInstall || confirmedBy || isStandalone() || installSuppressed()) return;
    if (!installAvailable() || navigator.userActivation?.isActive === false) {
      showInstallGuide();
      return;
    }

    // Consume a captured event once. Set the lock before calling into the
    // browser, without awaiting, re-rendering, moving focus or opening a modal.
    const prompt = deferredInstallPrompt;
    deferredInstallPrompt = null;
    webInstallBlocked = true;
    installStateRevision++;
    const attempt = {
      started: Date.now(),
      info: prompt ? 'beforeinstallprompt → prompt()' : 'navigator.install()'
    };
    lastAttempt = pendingInstall = attempt;
    installStatus = '';
    const fail = error => recordOutcome(attempt, error?.name || 'Error');
    try {
      const launched = prompt ? prompt.prompt() : navigator.install();
      if (pendingInstall === attempt && !attempt.confirming) {
        armInstallWatchdog(attempt, INSTALL_WATCHDOG_MS);
        refreshInstallButton();
      }
      if (prompt) {
        // Different implementations resolve prompt(), userChoice, or both.
        // Observe both right away, including rejections and a hung prompt().
        const handle = result => {
          if (result?.outcome === 'accepted' || result?.outcome === 'dismissed') {
            recordOutcome(attempt, result.outcome);
          }
        };
        Promise.resolve(launched).then(handle, fail);
        const choice = prompt.userChoice;
        if (choice) Promise.resolve(choice).then(handle, fail);
      } else {
        Promise.resolve(launched).then(result => {
          if (result?.outcome === 'dismissed') recordOutcome(attempt, 'dismissed');
          else if (result === false || result?.installed === false || (result?.outcome && result.outcome !== 'accepted')) {
            recordOutcome(attempt, 'unknown');
          } else recordOutcome(attempt, 'resolved');
        }, fail);
      }
    } catch (error) {
      fail(error);
    }
  }

  function ensureUi() {
    if (document.getElementById('pwaInstallButton')) return;

    const install = document.createElement('button');
    install.id = 'pwaInstallButton';
    install.type = 'button';
    install.className = 'pwa-install-button';
    install.innerHTML = '<span class="pwa-install-icon" id="pwaInstallIcon" aria-hidden="true">↓</span>' +
      '<span class="pwa-install-copy"><span id="pwaInstallLabel"></span><small id="pwaInstallHint"></small></span>';
    install.setAttribute('aria-label', 'Установить UROVIA как приложение');

    const update = document.createElement('div');
    update.id = 'pwaUpdateToast';
    update.className = 'pwa-update-toast hidden no-print';
    update.setAttribute('role','status');
    update.setAttribute('aria-live','polite');
    update.innerHTML = '<div><b>Доступно обновление UROVIA</b><span>Нажмите «Обновить», чтобы загрузить новую версию.</span></div>' +
      '<button type="button" id="pwaUpdateButton">Обновить UROVIA</button>';

    const guide = document.createElement('div');
    guide.id = 'pwaInstallGuide';
    guide.className = 'pwa-ios-modal hidden';
    guide.innerHTML = '<div class="pwa-ios-card" role="dialog" aria-modal="true" aria-labelledby="pwaGuideTitle">' +
      '<button type="button" class="pwa-ios-close" id="pwaGuideClose" aria-label="Закрыть">×</button>' +
      '<img class="pwa-guide-icon" src="./icons/icon-192.png?v=5" width="64" height="64" alt="Иконка UROVIA">' +
      '<h2 id="pwaGuideTitle">Установить UROVIA</h2>' +
      '<p id="pwaGuideDescription"></p><ol id="pwaGuideSteps"></ol>' +
      '<p class="pwa-guide-note" id="pwaGuideNote"></p>' +
      '<div class="pwa-android-options" id="pwaGuideOptions">' +
      '<p id="pwaNativeGuideStatus" role="status" aria-live="polite"></p>' +
      '<button type="button" class="hidden" id="pwaNativeGuideAction">Установить в этом браузере</button>' +
      '<details id="pwaInstallDetails" class="hidden"><summary>Ответ браузера</summary><p id="pwaInstallReport"></p></details>' +
      '<section id="pwaApkOptions" class="pwa-apk-options hidden">' +
      '<b>Официальное приложение UROVIA для Android</b><p id="pwaApkInfo"></p>' +
      '<button type="button" id="pwaApkAction">Скачать APK</button>' +
      '<p>После загрузки откройте файл и подтвердите установку в Android. Для установки может потребоваться разрешение выбранному браузеру.</p>' +
      '<p id="pwaApkStatus" role="status" aria-live="polite" class="hidden"></p>' +
      '<details><summary>Контрольная сумма SHA-256</summary><code id="pwaApkChecksum"></code></details>' +
      '</section>' +
      '<div id="pwaAndroidOptions" class="hidden">' +
      '<details><summary>На Redmi не появился значок?</summary><p>Если вы выбрали создание ярлыка, проверьте разрешение на создание ярлыков у этого браузера в настройках HyperOS. Это разрешение относится только к значкам и не гарантирует установку приложения.</p></details>' +
      '<details><summary>Другой способ: через Chrome</summary>' +
      '<a id="pwaOpenChrome" href="intent://urovia.ru/#Intent;scheme=https;package=com.android.chrome;S.browser_fallback_url=https%3A%2F%2Furovia.ru%2Flogin.html%23android-install-help;end" rel="noreferrer">Открыть UROVIA в Chrome</a>' +
      '<small>В Chrome нажмите «Установить UROVIA». Если переход заблокирован, откройте Chrome вручную и введите <b>urovia.ru</b>. Адреса личных страниц при переходе не передаются.</small></details></div></div>' +
      '<div class="pwa-guide-actions">' +
      '<button class="pwa-guide-confirm" type="button" id="pwaCheckInstall">Проверить установку</button>' +
      '<button class="pwa-ios-ok" type="button" id="pwaGuideDone">Закрыть</button>' +
      '</div></div>';

    (document.getElementById('pwaLoginMount') || document.body).append(install);
    document.body.append(update, guide);

    install.addEventListener('click', event => {
      if (preferAndroidApk()) downloadAndroidApk(event);
      else requestInstall();
    });
    document.getElementById('pwaApkAction')?.addEventListener('click', downloadAndroidApk);
    document.getElementById('pwaNativeGuideAction')?.addEventListener('click', requestInstall);
    document.getElementById('pwaCheckInstall')?.addEventListener('click', () => {
      installStatus = 'Установка пока не подтверждена.';
      refreshNativeGuideAction();
      detectInstalledPwa();
    });

    const closeGuide = () => {
      if (pendingInstall) pendingInstall.closed = true;
      guide.classList.add('hidden');
      install.focus();
    };
    document.getElementById('pwaGuideClose')?.addEventListener('click', closeGuide);
    document.getElementById('pwaGuideDone')?.addEventListener('click', closeGuide);
    // A native sheet may return focus or a trailing tap to the backdrop.
    // Only the explicit controls or a separate Escape should dismiss the guide.
    document.addEventListener('keydown', event => {
      if (event.key === 'Escape' && !pendingInstall && !guide.classList.contains('hidden')) closeGuide();
    });
    document.getElementById('pwaUpdateButton')?.addEventListener('click', applyAvailableUpdate);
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
    if (assessmentActive && pendingInstall) pendingInstall.closed = true;
    refreshInstallButton();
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

  window.addEventListener('beforeinstallprompt', event => {
    // Do not let an automatic banner compete with a deferred prompt, including
    // in Mi Browser and Yandex. A non-cancelable event belongs to the browser.
    event.preventDefault();
    if (event.cancelable === false || isStandalone() || isNativeAndroid() || isIOS() || updateOnly()
        || typeof event.prompt !== 'function' || capturedPrompts.has(event)) return;
    capturedPrompts.add(event);
    deferredInstallPrompt = event;
    installStateRevision++;
    // A second event often follows dismissal. Queue it for a *new* gesture
    // without unlocking or changing the result of the current attempt.
    if (pendingInstall) return;
    confirmedBy = '';
    refreshInstallButton();
  });

  window.addEventListener('appinstalled', event => {
    if (isStandalone()) return markInstalled('standalone');
    // On Android this can fire at acceptance, before WebAPK installation.
    // Touch tablets may present themselves as a desktop Linux browser.
    if (event.isTrusted && !isAndroid() && !isTouchDevice() && !isIOS()) {
      markInstalled('desktop');
      return;
    }
    if (lastAttempt && !lastAttempt.info.includes('appinstalled')) lastAttempt.info += ' · appinstalled';
    if (pendingInstall && !pendingInstall.confirming) awaitInstallConfirmation(pendingInstall);
    else {
      refreshNativeGuideAction();
      detectInstalledPwa();
    }
  });
  window.addEventListener('pageshow', () => {
    refreshInstallButton();
    detectInstalledPwa().catch(() => {});
    checkForUpdates().catch(() => {});
  });
  window.addEventListener('focus', () => {
    refreshInstallButton();
    detectInstalledPwa().catch(() => {});
    checkForUpdates().catch(() => {});
  });
  window.addEventListener('online', () => checkForUpdates().catch(() => {}));
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) {
      refreshInstallButton();
      detectInstalledPwa().catch(() => {});
      checkForUpdates().catch(() => {});
    }
  });
  modes.forEach(mode => {
    const query = window.matchMedia('(display-mode: ' + mode + ')');
    const onChange = () => {
      if (confirmedBy === 'standalone') confirmedBy = '';
      refreshInstallButton();
      detectInstalledPwa();
    };
    if (typeof query.addEventListener === 'function') query.addEventListener('change', onChange);
    else if (typeof query.addListener === 'function') query.addListener(onChange);
  });

  async function initializePwa() {
    clearLegacyInstalledFlag();
    ensureUi();
    refreshInstallButton();
    if (window.location?.hash === '#android-install-help' && offerAndroidInstallOptions()
        && !isStandalone() && !updateOnly()) showInstallGuide();
    // Release checks also work when Service Worker is unavailable.
    window.addEventListener('load', () => checkForUpdates().catch(() => {}));
    if (typeof window.setInterval === 'function' && updateCheckTimer === null) {
      updateCheckTimer = window.setInterval(() => {if (!document.hidden) checkForUpdates().catch(() => {});},UPDATE_CHECK_INTERVAL_MS);
    }
    checkForReleaseUpdate().catch(() => {});
    checkAndroidRelease().catch(() => {});
    detectInstalledPwa().catch(() => {});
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
