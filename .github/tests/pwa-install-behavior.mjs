import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const script = readFileSync('pwa.js', 'utf8');
const LEGACY_KEY = 'urovia-pwa-installed-v1';
const INSTALLED_HINT_KEY = 'urovia-pwa-installed-v2';

function harness({ standalone = false, ios = false, android = false, yandex = false, legacyInstalled = false, installedHint = false, relatedInstalled = false, webInstall = null, edge = false, customUa = null, platform = null, uaDataPlatform = null, brands = [], touchPoints = null, coarse = false, releasePayload = undefined } = {}) {
  const entries = [];
  if (legacyInstalled) entries.push([LEGACY_KEY, '1']);
  if (installedHint) entries.push([INSTALLED_HINT_KEY, '1']);
  const store = new Map(entries);
  const nodes = new Map();
  const windowListeners = new Map();
  const timers = new Map();
  const docListeners = new Map();
  let displayChanged;
  let nextTimer = 1;
  const downloads = [], metadataRequests = [];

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
    set className(value) { value.split(' ').forEach(name => this.classList.add(name)); }
    setAttribute(name, value) { this[name] = value; }
    addEventListener(type, callback) { this.listeners.set(type, callback); }
    append(...items) { this.textContent += items.map(item => typeof item === 'string' ? item : item.textContent).join(' '); }
    replaceChildren() { this.textContent = ''; }
    focus() {}
    remove() {}
    async click() {
      if (this.download) downloads.push({url:this.href,name:this.download});
      const fn = this.listeners.get('click');
      if (fn && !this.disabled) await fn({ target: this });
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
    addEventListener(type, cb) { docListeners.set(type, cb); }
  };

  const window = {
    location: {origin: "https://urovia.ru"},
    ...(releasePayload !== undefined ? {async fetch(path, options) {
      metadataRequests.push({path, options});
      return {ok:releasePayload!==null,url:"https://urovia.ru"+path,async json(){return releasePayload;}};
    }} : {}),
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
      ...(uaDataPlatform ? {userAgentData: {platform: uaDataPlatform, brands}} : {}),
      maxTouchPoints: touchPoints ?? (ios ? 5 : 0),
      standalone: standalone && ios,
      async getInstalledRelatedApps() {
        if (typeof relatedInstalled === 'function') return relatedInstalled();
        if (Array.isArray(relatedInstalled)) return relatedInstalled;
        return relatedInstalled
          ? [{ platform: 'webapp', url: 'https://urovia.ru/manifest.webmanifest', id: 'https://urovia.ru/' }]
          : [];
      }
    },
    matchMedia: query => ({
      matches: (standalone && query === '(display-mode: standalone)') || (coarse && /pointer: coarse/.test(query)),
      addEventListener(type, cb) { displayChanged = cb; }
    }),
    localStorage: {
      getItem: key => store.get(key) ?? null,
      setItem: (key, value) => store.set(key, String(value)),
      removeItem: key => store.delete(key)
    },
    addEventListener(type, callback) { windowListeners.set(type, callback); },
    setTimeout(callback) { const id=nextTimer++; timers.set(id,callback); return id; },
    clearTimeout(id) {timers.delete(id);}
  };

  const context = {
    window,
    navigator: window.navigator,
    document,
    sessionStorage: { getItem: () => null, setItem() {} },
    console, URL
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
  const settle = () => new Promise(resolve => setImmediate(resolve));
  const expireTimers = () => {for (const [id,fn] of [...timers]) {if (timers.delete(id)) fn();}};
  return {
    node, emit, hidden, store, settle, expireTimers, navigator: window.navigator, downloads, metadataRequests,
    guideOpen: () => !node('pwaInstallGuide').classList.contains('hidden'),
    busy: () => node('pwaInstallButton')['aria-disabled'] === 'true',
    tap: () => node('pwaInstallButton').click(),
    activate: () => node('pwaNativeGuideAction').click(),
    docEvent: (type, event = {}) => docListeners.get(type)(event),
    setRelated(value) { relatedInstalled = value; },
    setStandalone(value) { standalone = value; displayChanged(); }
  };
}

// Android desktop mode hides platform. Browser-specific signals or neutral touchscreen guidance.
const linuxDesktopUa = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/140.0 Safari/537.36';
for (const [options, title, part] of [
  [{customUa: linuxDesktopUa + ' MiuiBrowser/17.0', platform: 'Linux x86_64', uaDataPlatform: 'Linux', touchPoints: 5, coarse: true}, 'UROVIA в Mi Browser', 'Добавить на главный экран'],
  [{customUa: linuxDesktopUa, platform: 'Linux x86_64', uaDataPlatform: 'Android', touchPoints: 5}, 'UROVIA на Android', 'Добавить на главный экран'],
  [{customUa: linuxDesktopUa, platform: 'Linux x86_64', uaDataPlatform: 'Linux', touchPoints: 5, coarse: true}, 'Установка UROVIA', 'Добавить на главный экран'],
  [{customUa: linuxDesktopUa + ' YaBrowser/26.0', platform: 'Linux x86_64', coarse: true}, 'UROVIA на Android', 'Добавить на домашний экран'],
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

function capture(h, prompt, userChoice) {
  const event = { cancelable: true, prompt, userChoice, preventDefault() { this.prevented = true; } };
  h.emit('beforeinstallprompt', event);
  assert(event.prevented, 'no automatic banner may race the saved prompt');
  return event;
}

function deferred() {
  let resolve, reject;
  const promise = new Promise((ok, fail) => { resolve = ok; reject = fail; });
  return { promise, resolve, reject };
}

const accepted = { outcome: 'accepted' };
const dismissed = { outcome: 'dismissed' };
const hung = new Promise(() => {});
const realApp = {platform: 'webapp', url: 'https://urovia.ru/manifest.webmanifest', id: 'https://urovia.ru/'};
const tablet = 'Mozilla/5.0 (Linux; Android 15; Redmi Pad Pro 5G) Chrome/140.0 ';

// Both entry buttons and both result promises share exactly one operation.
for (const suffix of ['YaBrowser/26.0', 'MiuiBrowser/17.0', 'SamsungBrowser/26.0', 'EdgA/141', 'OPR/119', '']) {
  let calls = 0, web = 0;
  const h = harness({customUa: tablet + suffix, touchPoints: 5, webInstall: () => { web++; }});
  await h.settle();
  const choice = deferred();
  const first = capture(h, () => { calls++; return hung; }, choice.promise);
  const click = h.tap();
  assert.equal(calls, 1, 'prompt must run synchronously in this gesture');
  assert.equal(web, 0);
  assert(!h.guideOpen(), 'never overlay a pending system prompt');
  assert(h.busy());
  h.emit('beforeinstallprompt', first); // same object cannot be consumed twice
  await h.tap();
  const next = capture(h, () => { calls++; return Promise.resolve(accepted); });
  await h.tap();
  await h.activate();
  await click;
  assert.equal(calls, 1, 'a new event must not unlock an active attempt');
  choice.resolve(dismissed); // prompt() itself never settles
  await h.settle();
  assert(h.guideOpen() && !h.hidden() && !h.busy());
  assert.match(h.node('pwaNativeGuideStatus').textContent, /закрыто/);
  assert.equal(calls, 1, 'cancellation never starts a retry');
  assert(!h.node('pwaNativeGuideAction').classList.contains('hidden'));
  await h.activate();
  assert.equal(calls, 2, 'new event consumed only on explicit tap');
  assert(!h.hidden() && h.guideOpen(), 'accepted is not proof of installation');
  h.emit('beforeinstallprompt', next);
  h.emit('appinstalled', {isTrusted: true});
  h.emit('focus');
  h.emit('pageshow');
  h.docEvent('visibilitychange');
  await h.settle();
  assert(h.guideOpen() && !h.hidden(), 'early Android appinstalled must not flash and close the guide');
  h.expireTimers();
  await h.settle();
  assert(h.guideOpen() && !h.busy());
  await h.tap();
  assert.equal(calls, 2);
  assert.equal(web, 0, 'no second API after a consumed event');
  assert.equal(h.store.size, 0);
  h.setRelated([realApp]);
  h.emit('appinstalled', {isTrusted: true});
  await h.settle();
  assert(h.hidden() && !h.guideOpen(), 'late verified install');
  h.expireTimers();
  assert(!h.guideOpen());
}

// The guide has to survive a trailing tap, focus changes, early cancellation,
// a hanging or missing userChoice, and a late event delivered inside it.
for (const brand of ['Yandex Browser', 'Mi Browser']) {
  const h = harness({customUa:linuxDesktopUa, platform:'Linux x86_64', uaDataPlatform:'Android',
    brands:[{brand}], touchPoints:5, coarse:true});
  await h.tap();
  assert(h.guideOpen());
  assert(!h.node('pwaAndroidOptions').classList.contains('hidden'));
  assert(h.node('pwaNativeGuideAction').classList.contains('hidden'));
  await h.node('pwaInstallGuide').click();
  h.emit('focus');
  await h.settle();
  assert(h.guideOpen());
  let calls = 0;
  capture(h, () => {calls++; return Promise.resolve(dismissed);}, hung);
  assert.equal(calls, 0);
  assert(!h.node('pwaNativeGuideAction').classList.contains('hidden'));
  await h.activate();
  await h.settle();
  assert(h.guideOpen() && !h.busy());
  assert.match(h.node('pwaInstallReport').textContent, /dismissed/);
  await h.node('pwaCheckInstall').click();
  await h.settle();
  assert(h.guideOpen() && !h.hidden());
  assert.equal(calls, 1);
  capture(h, () => { calls++; return hung; });
  await h.activate();
  h.docEvent('keydown', { key: 'Escape' });
  assert(h.guideOpen(), 'Escape from native UI must not dismiss both dialogs');
  await h.node('pwaGuideClose').click();
  h.expireTimers();
  assert(!h.guideOpen(), 'respect explicit close, even after timeout');
}

for (const kind of ['throw', 'rejected', 'accepted', 'no-answer', 'userChoice-error', 'missing', 'sync-event']) {
  const h = harness({android:true});
  let calls = 0;
  const decision = deferred();
  capture(h, () => {
    calls++;
    if (kind === 'throw') throw new Error('unavailable');
    if (kind === 'rejected') return Promise.reject(new Error('cancelled'));
    if (kind === 'sync-event') h.emit('appinstalled',{isTrusted:true});
    if (kind === 'no-answer') return hung;
    if (kind === 'accepted') decision.resolve(accepted);
    if (kind === 'userChoice-error') decision.reject(new Error('choice failed'));
  }, kind === 'missing' ? undefined : decision.promise);
  await h.tap();
  await h.settle();
  if (kind === 'accepted') assert(h.busy() && !h.guideOpen());
  h.expireTimers();
  await h.settle();
  assert(!h.hidden() && h.guideOpen() && !h.busy(), kind);
  await h.tap();
  assert.equal(calls, 1);
}

// Web Install may be the only available API. Empty, false, failed and hanging
// results must all leave a usable path without invoking it a second time.
for (const result of [{}, undefined, false, dismissed, hung, 'abort', 'throw']) {
  let calls = 0;
  const h = harness({android:true, webInstall() {
    calls++;
    if (result === 'abort') return Promise.reject({name:'AbortError'});
    if (result === 'throw') throw new Error('unsupported');
    return result;
  }});
  const first = h.tap();
  assert.equal(calls, 1);
  await h.tap();
  await first;
  await h.settle();
  h.expireTimers();
  await h.settle();
  assert(!h.hidden() && !h.busy() && h.guideOpen());
  await h.tap();
  assert.equal(calls, 1);
  assert.equal(h.store.size, 0);
}

// A timed-out operation may finish after a subsequent, explicitly started one.
{
  const result = deferred();
  const h = harness({android:true, webInstall: () => result.promise});
  await h.tap();
  h.expireTimers();
  assert(h.guideOpen());
  const second = deferred();
  capture(h, () => second.promise);
  await h.activate();
  result.resolve({});
  await h.settle();
  assert(h.busy() && h.guideOpen());
  h.setRelated(true);
  second.resolve(accepted);
  await h.settle();
  assert(h.hidden() && !h.guideOpen());
}

// A delayed installed-app check from before the click cannot close the UI.
{
  const stale = deferred();
  const h = harness({android:true, relatedInstalled: () => stale.promise});
  h.setRelated(false);
  capture(h, () => dismissed);
  await h.tap();
  stale.resolve([realApp]);
  await h.settle();
  assert(h.guideOpen() && !h.hidden());
  h.setRelated([{platform:'webapp'}, {...realApp, id:'https://urovia.ru.invalid/'},
    {...realApp, url:'https://example.net/manifest.webmanifest'}, {...realApp, platform:'play'},
    {platform:'webapp', id:'/another/'}, {platform:'webapp', url:'/other.webmanifest'}]);
  await h.node('pwaCheckInstall').click();
  await h.settle();
  assert(h.guideOpen() && !h.hidden(), 'unrelated apps must never count');
  h.setRelated([{platform:'webapp', url:'/manifest.webmanifest'}]);
  await h.node('pwaCheckInstall').click();
  await h.settle();
  assert(h.hidden() && !h.guideOpen());
}

// Reopen, uninstall with and without a reload, then install again.
for (const options of [{android:true}, {edge:true}, {yandex:true}, {}]) {
  const h = harness({...options, installedHint:true, legacyInstalled:true, relatedInstalled:true});
  assert.equal(h.store.has(LEGACY_KEY), false);
  assert.equal(h.store.has(INSTALLED_HINT_KEY), false);
  await h.settle();
  assert(h.hidden());
  h.setRelated(false);
  h.emit('pageshow');
  await h.settle();
  assert(!h.hidden());
  capture(h, () => { h.setRelated(true); return accepted; });
  await h.tap();
  await h.settle();
  assert(h.hidden());
  const reopened = harness({...options, installedHint:true});
  await reopened.settle();
  assert(!reopened.hidden(), 'old hints never block reinstall');
}
{
  const h = harness({edge:true,webInstall: () => Promise.resolve({})});
  await h.tap();
  h.emit('appinstalled', {isTrusted:false});
  assert(!h.hidden());
  h.emit('appinstalled', {isTrusted:true});
  assert(h.hidden(), 'desktop browser installation confirmation');
  capture(h, () => dismissed);
  assert(!h.hidden(), 'fresh prompt after desktop uninstall');
}

// iOS does not provide confirmation to the ordinary browser tab.
{
  let calls = 0;
  const h = harness({ios:true, installedHint:true, webInstall: () => {calls++;}});
  capture(h, () => {calls++;});
  await h.tap();
  assert.equal(calls,0);
  assert.match(h.node('pwaInstallHint').textContent, /iPhone/);
  assert.match(h.node('pwaGuideSteps').textContent, /Поделиться/);
  assert(h.node('pwaCheckInstall').classList.contains('hidden'));
  assert(h.guideOpen() && !h.hidden());
  h.setStandalone(true);
  assert(!h.guideOpen() && h.hidden());
  h.setStandalone(false);
  assert(!h.hidden());
  assert(harness({ios:true, standalone:true}).hidden());
}
{
  let calls = 0;
  const h = harness({android:true});
  h.emit('beforeinstallprompt', {cancelable:false, preventDefault(){}, prompt(){calls++;}});
  await h.tap();
  assert(h.guideOpen() && calls === 0);
  capture(h, () => {calls++; return hung;});
  h.navigator.userActivation = {isActive:false};
  await h.activate();
  assert.equal(calls,0);
  h.navigator.userActivation.isActive = true;
  await h.activate();
  assert.equal(calls,1);
  h.emit('urovia:assessment-state', {detail:{active:true}});
  capture(h, () => {calls++;});
  h.expireTimers();
  await h.tap();
  assert(!h.guideOpen() && h.hidden() && calls === 1);
  h.emit('urovia:assessment-state', {detail:{active:false}});
  assert(!h.hidden() && !h.guideOpen());
}
console.log('PWA lifecycle OK: single gesture, cancellation, late results, actual identity, reopen and reinstall');

// Android APK download is immediate and voluntary on Mi/Yandex. Metadata
// supplied by a foreign origin, malformed identity, or missing release must
// not initiate a request. Native PWA install continues on other browsers.
const release = {package:'ru.urovia.app',version:'1.0.0',versionCode:1,
  url:'/downloads/android/urovia-1.0.0.apk',bytes:123456,sha256:'a'.repeat(64)};
for (const ua of [linuxDesktopUa+' MiuiBrowser/17.0',linuxDesktopUa+' YaBrowser/26.0',
  'Mozilla/5.0 (Linux; Android 15; Tablet) YaBrowser/26.0']) {
  const h=harness({customUa:ua,platform:'Linux x86_64',touchPoints:5,coarse:true,releasePayload:release});
  await h.settle();
  assert.equal(h.metadataRequests.length,1);
  assert.equal(h.metadataRequests[0].options.cache,'no-store');
  assert.equal(h.metadataRequests[0].options.credentials,'omit');
  assert.equal(h.metadataRequests[0].options.redirect,'error');
  assert.equal(h.downloads.length,0);
  assert.match(h.node('pwaInstallLabel').textContent,/APK/);
  let prompts=0;capture(h,()=>{prompts++;return dismissed;});
  await h.tap();
  assert.equal(prompts,0);
  assert.equal(h.downloads.length,1);
  assert.equal(h.downloads[0].url,release.url);
  assert.equal(h.node('pwaApkChecksum').textContent,release.sha256);
  assert(!h.hidden() && h.guideOpen(),'download must not claim installed');
  await h.node('pwaApkAction').click();assert.equal(h.downloads.length,1);
  h.emit('urovia:assessment-state',{detail:{active:true}});
  await h.tap();assert.equal(h.downloads.length,1);
  assert(h.hidden()&&!h.guideOpen());
}
for (const releasePayload of [null, {...release,url:'https://evil.test/shell.apk'}, {...release,package:'other'},
  {...release,sha256:'0'}, {...release,bytes:0}, {...release,version:'../escape'}]) {
  const h=harness({customUa:linuxDesktopUa+' MiuiBrowser/17.0',touchPoints:5,releasePayload});
  await h.settle();await h.tap();
  assert(h.guideOpen() && h.node('pwaApkOptions').classList.contains('hidden'));
  assert.equal(h.downloads.length,0);
}
for (const options of [{ios:true},{yandex:true},{customUa:'Mozilla/5.0 (Linux; Android 15) UROVIAAndroid/1.0.0'}]) {
  const h=harness({...options,releasePayload:release});
  await h.settle();
  assert.equal(h.metadataRequests.length,0);
  if(options.customUa) assert(h.hidden());
}
{
  const h=harness({android:true,releasePayload:release});
  await h.settle();
  let prompts=0;capture(h,()=>{prompts++;return dismissed;});
  await h.tap();await h.settle();
  assert.equal(prompts,1);assert.equal(h.downloads.length,0);
  assert(h.guideOpen()&&!h.node('pwaApkOptions').classList.contains('hidden'));
  h.navigator.userActivation={isActive:false};
  await h.node('pwaApkAction').click();assert.equal(h.downloads.length,0);
  h.navigator.userActivation.isActive=true;
  await h.node('pwaApkAction').click();assert.equal(h.downloads.length,1);
}
console.log('Android APK: direct user gesture, strict metadata, download not install, native fallback and guard OK');
