(() => {
  'use strict';

  // Installation is controlled by the browser/OS, never by the website alone.
  const LEGACY_INSTALLED_KEY = 'urovia-pwa-installed-v1';
  const INSTALLED_HINT_KEY = 'urovia-pwa-installed-v2';
  const RELOAD_KEY = 'uvoria-sw-reloading';
  const UPDATE_CHECK_INTERVAL_MS = 30 * 1000;
  const updateOnly = () => document.body?.classList?.contains('paper-app') || document.body?.classList?.contains('paper-preview');
  let deferredInstallPrompt = null;
  let pendingInstall = null;
  let webInstallBlocked = false;
  const INSTALL_WATCHDOG_MS = 12000;
  const INSTALL_CONFIRM_MS = 5000;
  let registration = null;
  let assessmentActive = false;
  let updatePending = false;
  let reloadPending = false;
  let installedThisSession = false;
  let relatedPwaInstalled = false;
  let installStateRevision = 0;
  let releaseUpdateAvailable = false;
  let latestReleaseVersion = '';
  let updateCheckTimer = null;
  let updateRequested = false;
  let releaseCheckInFlight = false;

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
  const isEdge = () => /(?:edg|edge)\//i.test(navigator.userAgent || '');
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

  function clearLegacyInstalledFlag() {
    try { window.localStorage.removeItem(LEGACY_INSTALLED_KEY); } catch {}
  }

  function readInstalledHint() {
    try { return window.localStorage.getItem(INSTALLED_HINT_KEY) === '1'; } catch { return false; }
  }

  function saveInstalledHint() {
    try { window.localStorage.setItem(INSTALLED_HINT_KEY, '1'); } catch {}
  }

  function clearInstalledHint() {
    try { window.localStorage.removeItem(INSTALLED_HINT_KEY); } catch {}
  }

  function markInstalled({ persist = true } = {}) {
    installStateRevision++;
    clearPendingInstall();
    installedThisSession = true;
    relatedPwaInstalled = true;
    deferredInstallPrompt = null;
    clearLegacyInstalledFlag();
    if (persist) saveInstalledHint();
    document.getElementById('pwaInstallGuide')?.classList.add('hidden');
    refreshInstallButton();
  }

  async function detectInstalledPwa() {
    if (isStandalone()) {
      relatedPwaInstalled = true;
      saveInstalledHint();
      refreshInstallButton();
      return true;
    }
    if (typeof navigator.getInstalledRelatedApps !== 'function') {
      return false;
    }
    const revision = installStateRevision;
    try {
      const apps = await navigator.getInstalledRelatedApps();
      if (revision !== installStateRevision || deferredInstallPrompt) return relatedPwaInstalled;
      relatedPwaInstalled = Array.isArray(apps) && apps.some(app =>
        app?.platform === 'webapp'
        || String(app?.url || '').includes('manifest.webmanifest')
        || String(app?.id || '').includes('urovia.ru')
      );
      if (relatedPwaInstalled && pendingInstall) {
        markInstalled({ persist: true });
        return true;
      }
      if (relatedPwaInstalled) saveInstalledHint();
      else if (!installedThisSession && !isIOS()) clearInstalledHint();
      refreshInstallButton();
      return relatedPwaInstalled;
    } catch {
      return false;
    }
  }

  function installButtonCopy() {
    if (isIOS()) {
      return {
        label: 'Установить UROVIA',
        hint: 'iPhone / iPad'
      };
    }
    if (offerAndroidInstallOptions() && !deferredInstallPrompt && (!supportsWebInstall() || webInstallBlocked)) {
      return { label: 'Добавить UROVIA на главный экран', hint: isMiBrowser() ? 'Через меню Mi Browser' : 'Через меню Яндекс Браузера' };
    }
    if (isAndroid()) {
      return {
        label: 'Установить UROVIA',
        hint: offerAndroidInstallOptions() && !deferredInstallPrompt ? 'Ярлык или отдельное приложение' : 'Android · установить как приложение'
      };
    }
    return {
      label: 'Установить UROVIA',
      hint: isTouchDevice() ? 'Приложение или ярлык' : 'Приложение'
    };
  }

  function guideCopy() {
    if (isIOS()) {
      return {
        title: 'UROVIA на iPhone и iPad',
        description: isSafari()
          ? 'На iPhone и iPad установка выполняется через системное меню Safari.'
          : 'Для установки откройте urovia.ru в Safari: другие браузеры iOS могут не показывать пункт добавления на экран Домой.',
        steps: [
          'Нажмите «Поделиться» — значок квадрата со стрелкой вверх.',
          'Прокрутите меню и выберите «На экран Домой» или «Добавить на экран Домой».',
          'Нажмите «Добавить». На экране Домой появится UROVIA как отдельное приложение.',
          'Вернитесь на эту страницу и нажмите «Готово, установлено ✓».'
        ],
        note: 'iOS не разрешает сайту установить приложение автоматически. После подтверждения ниже кнопка «Установить UROVIA» исчезнет.'
      };
    }
    if (offerAndroidInstallOptions() && isYandex()) {
      return {
        title: 'UROVIA на Android',
        description: 'Оставайтесь в Яндекс Браузере: значок можно добавить из меню открытой страницы.',
        steps: [
          'Откройте меню браузера (⋮ или ≡) → «Добавить на домашний экран» или «Добавить ярлык на рабочий стол».',
          'В системном окне нажмите «Добавить». Если значок уже есть, создавать ещё один не нужно.'
        ],
        note: 'Откройте UROVIA с нового значка. От версии Яндекс Браузера и режима добавления зависит, откроется сайт во вкладке или в отдельном окне.'
      };
    }
    if (isMiBrowser()) {
      return {
        title: 'UROVIA в Mi Browser',
        description: 'Оставайтесь в Mi Browser. Откройте меню самой страницы urovia.ru, а не настройки рабочего стола.',
        steps: [
          'Если в меню Mi Browser есть «Добавить на главный экран» или «Ярлык», выберите этот пункт, затем «Главный экран», если появляется выбор места.',
          'Подтвердите добавление и откройте UROVIA с главного экрана. Если такого пункта в меню нет, эта версия может не предоставлять создание ярлыка.'
        ],
        note: 'Доступность ярлыков зависит от версии Mi Browser и настроек устройства. Страница не может создать значок вместо браузера.'
      };
    }
    if (isAndroid() && isSamsungInternet()) {
      return {
        title: 'UROVIA на Android',
        description: 'В Samsung Internet откройте меню браузера и выберите добавление на главный экран.',
        steps: [
          'Выберите «Добавить на главный экран» и подтвердите добавление UROVIA.',
          'Если на экране есть значок установки сайта, можно использовать и его.'
        ],
        note: 'Если пункта нет, откройте urovia.ru в Chrome и нажмите «Установить UROVIA».'
      };
    }
    if (isAndroid()) {
      return {
        title: 'UROVIA на Android',
        description: isYandex()
          ? 'Если системное окно не появилось, установите UROVIA через меню Яндекс Браузера.'
          : 'Установите UROVIA или добавьте её ярлык на главный экран. APK-файл для этого не требуется.',
        steps: [
          'Если появилось системное окно, нажмите «Установить».',
          'Если окна нет, откройте меню браузера (⋮ или ≡).',
          'Выберите «Установить приложение», «Установить и создать ярлык» или «Добавить на главный экран» и подтвердите.',
          'Если такого пункта нет, откройте urovia.ru в Chrome и нажмите «Установить UROVIA».'
        ],
        note: 'В Chrome также можно использовать меню ⋮ → «Установить и создать ярлык». Ярлык открывает сайт, а приложение — отдельное окно.'
      };
    }

    if (isTouchDevice()) {
      return {
        title: 'Установка UROVIA',
        description: 'Откройте меню браузера (⋮ или ≡), чтобы установить UROVIA или создать ярлык.',
        steps: [
          isYandex()
            ? 'В Яндекс Браузере на Android: «Добавить на домашний экран» или «Добавить ярлык на рабочий стол».'
            : 'На планшете выберите «Установить приложение» или «Добавить на главный экран».',
          'Если пункта нет, откройте urovia.ru в Chrome и нажмите «Установить UROVIA».',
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
    const guide = document.getElementById('pwaInstallGuide');
    if (!guide) return;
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
    const confirm = document.getElementById('pwaInstallConfirmed');
    const options = offerAndroidInstallOptions();
    document.getElementById('pwaAndroidOptions')?.classList.toggle('hidden', !options);
    refreshNativeGuideAction();
    if (confirm) {
      // Do not mistake this for an actionable install button after a failed handoff.
      confirm.classList.toggle('hidden', options);
      confirm.textContent = isIOS() ? 'Готово, установлено ✓' : 'Уже установлено ✓';
    }
    guide.classList.remove('hidden');
    if (focus) document.getElementById('pwaGuideClose')?.focus();
  }

  function refreshNativeGuideAction() {
    const action = document.getElementById('pwaNativeGuideAction');
    const status = document.getElementById('pwaNativeGuideStatus');
    if (!action || !status) return;
    const ready = !!deferredInstallPrompt || (supportsWebInstall() && !webInstallBlocked);
    action.classList.toggle('hidden', !offerAndroidInstallOptions() || !ready || !!pendingInstall);
    action.disabled = !ready || !!pendingInstall;
    status.textContent = pendingInstall ? 'Запрос передан браузеру. Если окна нет, используйте меню по инструкции.'
      : (ready ? 'Браузер предлагает установку на этом устройстве.'
               : 'Сейчас браузер не передал сайту кнопку системной установки. Используйте его меню по инструкции выше.');
  }

  function refreshInstallButton() {
    const button = document.getElementById('pwaInstallButton');
    if (!button) return;
    const standalone = isStandalone();
    const installed = standalone || installedThisSession || relatedPwaInstalled;

    document.documentElement.classList.toggle('pwa-standalone', standalone);
    refreshNativeGuideAction();
    const copy = installButtonCopy();
    button.classList.toggle('hidden', installed || !!updateOnly());
    button.disabled = installed || !!updateOnly() || !!pendingInstall;
    button.classList.remove('pwa-shortcut-helper', 'pwa-installing');
    button.classList.toggle('pwa-install-android', isAndroid());
    button.classList.toggle('pwa-install-ios', isIOS());
    button.innerHTML =
      '<span class="pwa-install-icon" aria-hidden="true">↓</span>' +
      '<span class="pwa-install-copy"><span>' + copy.label + '</span><small>' + copy.hint + '</small></span>';
    button.setAttribute('aria-label', copy.label);
    if (pendingInstall && !installed) {
      button.classList.add('pwa-installing');
      button.innerHTML = '<span class="pwa-install-icon" aria-hidden="true">…</span>' +
        '<span class="pwa-install-copy"><span>Открываем установку…</span><small>Проверяем подтверждение браузера</small></span>';
    }

    if (installed) {
      document.getElementById('pwaInstallGuide')?.classList.add('hidden');
    }
  }

  function clearPendingInstall() {
    if (!pendingInstall) return;
    if (pendingInstall.timer != null) window.clearTimeout(pendingInstall.timer);
    pendingInstall = null;
  }

  function showUnconfirmedInstall(attempt) {
    if (pendingInstall !== attempt) return;
    clearPendingInstall();
    // A browser may swallow a prompt or never settle it. Do not retry its
    // possibly still-open API in the same page; use the documented menu instead.
    webInstallBlocked = true;
    refreshInstallButton();
    if (!attempt.optionsShown && !isStandalone() && !installedThisSession && !relatedPwaInstalled) showInstallGuide();
  }

  function showAndroidOptionsWhilePending(attempt) {
    if (pendingInstall === attempt && offerAndroidInstallOptions()) {
      attempt.optionsShown = true;
      // If the native prompt opens, do not move focus out of it. If the
      // browser silently ignores it, a usable alternative is already visible.
      showInstallGuide({focus:false});
    }
  }

  function armInstallWatchdog(attempt, delay) {
    if (pendingInstall !== attempt) return;
    if (attempt.timer != null) window.clearTimeout(attempt.timer);
    attempt.timer = window.setTimeout(() => showUnconfirmedInstall(attempt), delay);
  }

  function beginInstallAttempt() {
    const attempt = { timer: null };
    pendingInstall = attempt;
    refreshInstallButton();
    armInstallWatchdog(attempt, INSTALL_WATCHDOG_MS);
    return attempt;
  }

  function awaitInstallConfirmation(attempt) {
    if (pendingInstall !== attempt) return;
    // userChoice only reports acceptance, not proof the application exists.
    // The Web Install API also resolves without an installation identifier.
    // In browsers that swallow the operation, only independent confirmation
    // (appinstalled/standalone/related app) may hide the CTA.
    armInstallWatchdog(attempt, INSTALL_CONFIRM_MS);
    detectInstalledPwa().then(installed => {
      if (pendingInstall === attempt && installed) markInstalled({ persist: true });
    }).catch(() => {});
  }

  function ensureUi() {
    if (document.getElementById('pwaInstallButton')) return;

    const install = document.createElement('button');
    install.id = 'pwaInstallButton';
    install.type = 'button';
    install.className = 'pwa-install-button';
    install.innerHTML = '<span class="pwa-install-icon" aria-hidden="true">↓</span><span class="pwa-install-copy"><span>Установить UROVIA</span><small>Приложение</small></span>';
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
      '<div id="pwaAndroidOptions" class="pwa-android-options hidden">' +
      '<p id="pwaNativeGuideStatus" aria-live="polite"></p>' +
      '<button type="button" class="hidden" id="pwaNativeGuideAction">Установить в этом браузере</button>' +
      '<details><summary>На Redmi не появился значок?</summary><p>В настройках устройства найдите «Ярлыки на главном экране» или «Ярлыки рабочего стола». В дополнительных разрешениях разрешите создание ярлыков только выбранному браузеру. Названия зависят от версии HyperOS или MIUI. Затем повторите добавление через меню браузера.</p></details>' +
      '<details><summary>Другой способ: через Chrome</summary>' +
      '<a id="pwaOpenChrome" href="intent://urovia.ru/#Intent;scheme=https;package=com.android.chrome;S.browser_fallback_url=https%3A%2F%2Furovia.ru%2Flogin.html%23android-install-help;end" rel="noreferrer">Открыть UROVIA в Chrome</a>' +
      '<small>В Chrome нажмите «Установить UROVIA». Если переход заблокирован, откройте Chrome вручную и введите <b>urovia.ru</b>. Адреса личных страниц при переходе не передаются.</small></details></div>' +
      '<div class="pwa-guide-actions">' +
      '<button class="pwa-guide-confirm" type="button" id="pwaInstallConfirmed">Уже установлено ✓</button>' +
      '<button class="pwa-ios-ok" type="button" id="pwaGuideDone">Закрыть</button>' +
      '</div></div>';

    (document.getElementById('pwaLoginMount') || document.body).append(install);
    document.body.append(update, guide);

    const requestInstall = async () => {
      if (pendingInstall) return;
      if (isStandalone() || installedThisSession || relatedPwaInstalled) {
        refreshInstallButton();
        return;
      }
      if (isIOS()) {
        showInstallGuide();
        return;
      }

      if (deferredInstallPrompt) {
        // Call synchronously from the click to retain the user gesture.
        const prompt = deferredInstallPrompt;
        deferredInstallPrompt = null;
        const attempt = beginInstallAttempt();
        try {
          const launched = prompt.prompt();
          showAndroidOptionsWhilePending(attempt);
          const result = await launched;
          const choice = result?.outcome ? result : await prompt.userChoice;
          if (choice?.outcome === 'accepted') awaitInstallConfirmation(attempt);
          else showUnconfirmedInstall(attempt);
        } catch {
          showUnconfirmedInstall(attempt);
        }
        return;
      }

      // Prefer the existing native event; only use Web Install as fallback.
      if (supportsWebInstall() && !webInstallBlocked) {
        const attempt = beginInstallAttempt();
        try {
          const launched = navigator.install();
          showAndroidOptionsWhilePending(attempt);
          await launched;
          awaitInstallConfirmation(attempt);
        } catch {
          showUnconfirmedInstall(attempt);
        }
        return;
      }

      showInstallGuide();
    };
    install.addEventListener('click', requestInstall);
    // A real browser event can arrive after this dialog opens. The new
    // affordance must be reachable here without leaving the current browser.
    document.getElementById('pwaNativeGuideAction')?.addEventListener('click', requestInstall);

    const closeGuide = () => guide.classList.add('hidden');
    document.getElementById('pwaGuideClose')?.addEventListener('click', closeGuide);
    document.getElementById('pwaGuideDone')?.addEventListener('click', closeGuide);
    document.getElementById('pwaInstallConfirmed')?.addEventListener('click', () => markInstalled({ persist: true }));
    guide.addEventListener('click', event => {
      if (event.target === guide) closeGuide();
    });
    document.addEventListener('keydown', event => {
      if (event.key === 'Escape' && !guide.classList.contains('hidden')) closeGuide();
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
    if (isStandalone() || typeof event.prompt !== 'function') return;
    // Some mobile forks keep the automatic native banner but not a usable
    // deferred dialog. Preserve the browser's own install choice on these.
    // Custom UI may still use the real, one-shot event on a subsequent tap.
    if (!offerAndroidInstallOptions() || assessmentActive || assessmentUiVisible() || updateOnly()) event.preventDefault();
    // A fresh native prompt is authoritative evidence that this browser
    // currently considers the PWA installable (for example after uninstall).
    installStateRevision++;
    clearPendingInstall();
    webInstallBlocked = false;
    installedThisSession = false;
    relatedPwaInstalled = false;
    clearLegacyInstalledFlag();
    clearInstalledHint();
    deferredInstallPrompt = event;
    refreshInstallButton();
  });
  window.addEventListener('appinstalled', () => markInstalled({ persist: true }));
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
    if (typeof query.addEventListener === 'function') query.addEventListener('change', refreshInstallButton);
    else if (typeof query.addListener === 'function') query.addListener(refreshInstallButton);
  });

  async function initializePwa() {
    // Remove obsolete v1 persistence. The v2 hint is cleared automatically
    // when the browser exposes a fresh beforeinstallprompt after uninstall.
    clearLegacyInstalledFlag();
    // A previous confirmation is merely a hint outside this running session.
    // Chromium can verify installation; never let a stale flag block reinstall.
    // iOS has only manual confirmation, as Safari cannot detect Home Screen installs.
    installedThisSession = isIOS() && readInstalledHint();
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
