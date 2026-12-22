import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const script = readFileSync('pwa.js', 'utf8');
const LEGACY_KEY = 'urovia-pwa-installed-v1';
const INSTALLED_HINT_KEY = 'urovia-pwa-installed-v2';

function harness({ standalone = false, ios = false, android = false, yandex = false, legacyInstalled = false, installedHint = false, relatedInstalled = false, webInstall = null, edge = false, customUa = null, platform = null, uaDataPlatform = null, touchPoints = null, coarse = false } = {}) {
  const entries = [];
  if (legacyInstalled) entries.push([LEGACY_KEY, '1']);
  if (installedHint) entries.push([INSTALLED_HINT_KEY, '1']);
  const store = new Map(entries);
  const nodes = new Map();
  const windowListeners = new Map();

  class FakeElement {
    constructor() {
      const classes = new Set();
      this.classList = {
        add: name => classes.add(name),
        remove: name => classes.delete(name),
        contains: name => classes.has(name),
        toggle(name, on) {
          if (on === undefined) on = !classes.has(name);
          if (on) classes.add(name);
          else classes.delete(name);
          return on;
        }
      };
      this.listeners = new Map();
      this.innerHTML = '';
      this.textContent = '';
      this.disabled = false;
    }
    setAttribute() {}
    addEventListener(type, callback) { this.listeners.set(type, callback); }
    append(...items) { this.textContent += items.map(item => typeof item === 'string' ? item : item.textContent).join(' '); }
    replaceChildren() { this.textContent = ''; }
    focus() {}
    async click() {
      const fn = this.listeners.get('click');
      if (fn) await fn({ target: this });
    }
  }

  const register = element => {
    if (element.id) nodes.set(element.id, element);
    for (const match of element.innerHTML.matchAll(/\bid="([^"]+)"/g)) {
      if (!nodes.has(match[1])) {
        const nested = new FakeElement();
        nested.id = match[1];
        nodes.set(nested.id, nested);
      }
    }
  };

  const body = { append(...elements) { elements.forEach(register); } };
  const document = {
    readyState: 'complete',
    body,
    hidden: false,
    documentElement: new FakeElement(),
    createElement() { return new FakeElement(); },
    createTextNode(value) { return String(value); },
    getElementById(id) { return nodes.get(id) || null; },
    addEventListener() {}
  };

  const window = {
    navigator: {
      userAgent: customUa || (ios
        ? 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0) AppleWebKit/605.1.15 Version/18.0 Mobile/15E148 Safari/604.1'
        : (android
          ? 'Mozilla/5.0 (Linux; Android 15; Tablet) AppleWebKit/537.36 Chrome/140.0 Mobile Safari/537.36'
          : (yandex
            ? 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/140.0 Safari/537.36 YaBrowser/26.10.0.0'
            : 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/140.0 Safari/537.36' + (edge ? ' Edg/140.0' : '')))),
      ...(webInstall ? {install: webInstall} : {}),
      platform: platform || (ios ? 'iPhone' : 'Win32'),
      ...(uaDataPlatform ? {userAgentData: {platform: uaDataPlatform}} : {}),
      maxTouchPoints: touchPoints ?? (ios ? 5 : 0),
      standalone: standalone && ios,
      async getInstalledRelatedApps() {
        return relatedInstalled
          ? [{ platform: 'webapp', url: 'https://urovia.ru/manifest.webmanifest', id: 'https://urovia.ru/' }]
          : [];
      }
    },
    matchMedia: query => ({
      matches: (standalone && query === '(display-mode: standalone)') || (coarse && /pointer: coarse/.test(query)),
      addEventListener() {}
    }),
    localStorage: {
      getItem: key => store.get(key) ?? null,
      setItem: (key, value) => store.set(key, String(value)),
      removeItem: key => store.delete(key)
    },
    addEventListener(type, callback) { windowListeners.set(type, callback); },
    setTimeout(callback) { callback(); return 1; }
  };

  const context = {
    window,
    navigator: window.navigator,
    document,
    sessionStorage: { getItem: () => null, setItem() {} },
    console
  };

  runInNewContext(script, context, { filename: 'pwa.js' });

  const node = id => {
    const value = nodes.get(id);
    assert(value, 'expected install UI element ' + id);
    return value;
  };
  const emit = (type, event = {}) => {
    const fn = windowListeners.get(type);
    assert(fn, 'expected ' + type + ' listener');
    return fn(event);
  };
  const hidden = () => node('pwaInstallButton').classList.contains('hidden');
  const settle = async () => {
    await Promise.resolve();
    await Promise.resolve();
    await Promise.resolve();
  };

  return { node, emit, hidden, store, settle };
}

// Fresh ordinary browser: install action is immediately visible.
{
  const h = harness();
  assert.equal(h.hidden(), false);
  await h.settle();
  assert.equal(h.hidden(), false);
  h.emit('appinstalled');
  assert.equal(h.hidden(), true, 'appinstalled hides the button in the current browser session');
}

// Obsolete persisted "installed" flag must never hide the action after uninstall/reopen.
{
  const h = harness({ legacyInstalled: true });
  assert.equal(h.hidden(), false, 'legacy localStorage flag must not hide install button');
  assert.equal(h.store.has(LEGACY_KEY), false, 'legacy flag is cleared during initialization');
}

// Confirmed installation remains hidden after reopening an ordinary browser tab.
{
  const h = harness();
  h.emit('appinstalled');
  assert.equal(h.hidden(), true);
  assert.equal(h.store.get(INSTALLED_HINT_KEY), '1', 'confirmed install persists an installed hint');

  const reopened = harness({ installedHint: true });
  await reopened.settle();
  assert.equal(reopened.hidden(), false, 'stale hint with no detected PWA must not block reinstall');
  assert.equal(reopened.store.has(INSTALLED_HINT_KEY), false);
  const detected = harness({ installedHint: true, relatedInstalled: true });
  await detected.settle();
  assert.equal(detected.hidden(), true, 'confirmed installed PWA remains hidden when detected');
}

// Installed PWA launched from its icon: no duplicate install action.
assert.equal(harness({ standalone: true }).hidden(), true);

// Supported browsers can detect an installed related PWA.
{
  const h = harness({ relatedInstalled: true });
  assert.equal(h.hidden(), false, 'button starts visible before async installed-app detection');
  await h.settle();
  assert.equal(h.hidden(), true, 'installed related PWA hides duplicate install action');
}

// A fresh native prompt is authoritative evidence that installation is available now
// and clears a persisted installed hint after uninstall.
{
  const h = harness({ legacyInstalled: true, installedHint: true });
  let prevented = false;
  h.emit('beforeinstallprompt', {
    preventDefault() { prevented = true; },
    prompt: async () => {},
    userChoice: Promise.resolve({ outcome: 'dismissed' })
  });
  assert.equal(prevented, true);
  assert.equal(h.hidden(), false);
  assert.equal(h.store.has(INSTALLED_HINT_KEY), false, 'fresh native prompt clears stale installed hint');
}

// Android tablet uses the native PWA install prompt when the browser provides it.
{
  const h = harness({ android: true });
  assert.match(h.node('pwaInstallButton').innerHTML, /Android · установить как приложение/);
  let promptCalled = false;
  h.emit('beforeinstallprompt', {
    preventDefault() {},
    prompt: async () => { promptCalled = true; },
    userChoice: Promise.resolve({ outcome: 'accepted' })
  });
  await h.node('pwaInstallButton').click();
  assert.equal(promptCalled, true, 'Android install button must open the native install prompt');
  assert.equal(h.hidden(), true, 'accepted Android install must hide the button');
  assert.equal(h.store.get(INSTALLED_HINT_KEY), '1', 'accepted Android install persists installed state');
}

// Accepted native install hides the button for the current browser session.
{
  const h = harness();
  h.emit('beforeinstallprompt', {
    preventDefault() {},
    prompt: async () => {},
    userChoice: Promise.resolve({ outcome: 'accepted' })
  });
  await h.node('pwaInstallButton').click();
  assert.equal(h.hidden(), true);
}

// Yandex Browser follows the same installed behavior: once installation is
// confirmed, the install action disappears and no desktop-shortcut helper is shown.
{
  const h = harness({ yandex: true });
  h.emit('beforeinstallprompt', {
    preventDefault() {},
    prompt: async () => {},
    userChoice: Promise.resolve({ outcome: 'accepted' })
  });
  await h.node('pwaInstallButton').click();
  assert.equal(h.hidden(), true, 'Yandex must hide install action after confirmed install');
  assert.doesNotMatch(h.node('pwaInstallButton').innerHTML, /Создать ярлык UROVIA/);
}

{
  const h = harness({ yandex: true, relatedInstalled: true });
  await h.settle();
  assert.equal(h.hidden(), true, 'already-installed Yandex web app must not show an extra shortcut button');
}

// On iOS the button opens share-sheet instructions. After the user confirms that
// the app was added to the Home Screen, the install action remains hidden.
{
  const h = harness({ ios: true });
  assert.match(h.node('pwaInstallButton').innerHTML, /iPhone \/ iPad/);
  await h.node('pwaInstallButton').click();
  assert.equal(h.node('pwaInstallGuide').classList.contains('hidden'), false);
  assert.match(h.node('pwaGuideDescription').textContent, /Safari/);
  assert.equal(h.node('pwaInstallConfirmed').textContent, 'Готово, установлено ✓');
  await h.node('pwaInstallConfirmed').click();
  assert.equal(h.hidden(), true);
  assert.equal(h.store.get(INSTALLED_HINT_KEY), '1', 'iOS manual install confirmation persists installed state');

  const reopened = harness({ ios: true, installedHint: true });
  assert.equal(reopened.hidden(), true, 'confirmed iOS install must keep the button hidden after reopening Safari');
}

// Android/Windows: a browser-delivered event must win over the experimental API.
for (const options of [{ android: true }, { edge: true }, {}]) {
  let called = 0;
  let fallback = 0;
  const h = harness({...options, webInstall: async () => { fallback++; throw new Error('unsupported'); }});
  h.emit('beforeinstallprompt', {
    preventDefault() {},
    prompt: async () => { called++; },
    userChoice: Promise.resolve({ outcome: 'accepted' })
  });
  await h.node('pwaInstallButton').click();
  assert.equal(called, 1);
  assert.equal(fallback, 0);
  assert.equal(h.hidden(), true);
}
// Windows Web Install API-only browser, with no deferred native event.
{
  let calls = 0;
  const h = harness({edge: true, webInstall: async () => {calls++;}});
  await h.node('pwaInstallButton').click();
  assert.equal(calls, 1);
  assert.equal(h.hidden(), true);
}
// iOS must never use Chromium prompt even if an unusual feature is exposed.
{
  let calls = 0;
  const h = harness({ios: true, webInstall: async () => {calls++;}});
  await h.node('pwaInstallButton').click();
  assert.equal(calls, 0);
  assert.match(h.node('pwaGuideDescription').textContent, /Safari/);
  assert.match(h.node('pwaGuideSteps').textContent, /Поделиться/);
}

// Android desktop mode hides platform. Browser-specific signals or neutral touchscreen guidance.
const linuxDesktopUa = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/140.0 Safari/537.36';
for (const [options, title, part] of [
  [{customUa: linuxDesktopUa + ' MiuiBrowser/17.0', platform: 'Linux x86_64', uaDataPlatform: 'Linux', touchPoints: 5, coarse: true}, 'UROVIA на Android', 'Добавить на главный экран'],
  [{customUa: linuxDesktopUa, platform: 'Linux x86_64', uaDataPlatform: 'Android', touchPoints: 5}, 'UROVIA на Android', 'Добавить на главный экран'],
  [{customUa: linuxDesktopUa, platform: 'Linux x86_64', uaDataPlatform: 'Linux', touchPoints: 5, coarse: true}, 'Установка UROVIA', 'Добавить на главный экран'],
  [{customUa: linuxDesktopUa + ' YaBrowser/26.0', platform: 'Linux x86_64', coarse: true}, 'Установка UROVIA', 'Добавить на домашний экран'],
  [{customUa: linuxDesktopUa + ' YaBrowser/26.0', uaDataPlatform: 'Android', touchPoints: 5}, 'UROVIA на Android', 'Добавить на домашний экран'],
  [{customUa: linuxDesktopUa + ' SamsungBrowser/26.0', platform: 'Linux x86_64', touchPoints: 5}, 'UROVIA на Android', 'Добавить на главный экран'],
  [{edge: true, uaDataPlatform: 'Windows', touchPoints: 10}, 'Установка UROVIA', 'На Windows'],
  [{edge: true, uaDataPlatform: 'Windows'}, 'UROVIA на компьютере', 'edge://apps'],
  [{yandex: true, uaDataPlatform: 'Windows'}, 'UROVIA в Яндекс Браузере', 'Установить как приложение'],
  [{customUa:'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15) AppleWebKit/605.1.15 Version/18.0 Safari/605.1.15',platform:'MacIntel',touchPoints:5,coarse:true}, 'UROVIA на iPhone и iPad', 'Поделиться']
]) {
  const h = harness(options);
  await h.node('pwaInstallButton').click();
  assert.equal(h.node('pwaGuideTitle').textContent, title);
  assert(h.node('pwaGuideSteps').textContent.includes(part), part);
}
// Verified desktop fallback paths and desktop-only shortcut instructions.
for (const [options, title, part] of [
  [{edge:true,uaDataPlatform:'Windows'}, 'UROVIA на компьютере', 'edge://apps'],
  [{uaDataPlatform:'Windows'}, 'UROVIA на компьютере', 'chrome://apps'],
  [{customUa:'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:150.0) Gecko/20100101 Firefox/150.0',platform:'Win32'}, 'UROVIA в Firefox', 'значок веб-приложения'],
  [{customUa:'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/140.0 Safari/537.36 OPR/119.0',platform:'Win32'}, 'UROVIA в Opera', '«Создать» → «Ярлык»'],
  [{yandex:true}, 'UROVIA в Яндекс Браузере', 'Добавить ярлык']
]) {
  const h=harness(options);
  assert.equal(h.hidden(),false,'uninstalled desktop receives install CTA');
  await h.node('pwaInstallButton').click();
  assert.equal(h.node('pwaGuideTitle').textContent,title);
  assert(h.node('pwaGuideSteps').textContent.includes(part),part);
}
// Even browser-specific guidance must not intercept a real native install event.
for (const customUa of [linuxDesktopUa + ' MiuiBrowser/17.0', linuxDesktopUa + ' YaBrowser/26.0',linuxDesktopUa + ' SamsungBrowser/26.0']) {
  const h = harness({customUa, touchPoints:5, coarse:true});
  let prompted=false;
  h.emit('beforeinstallprompt',{preventDefault(){},prompt:async()=>{prompted=true;},userChoice:Promise.resolve({outcome:'accepted'})});
  await h.node('pwaInstallButton').click();
  assert(prompted);
  assert(h.hidden());
}

console.log('PWA installation behavior OK: Android native install, iOS instructions, persistent installed state and reinstall');
