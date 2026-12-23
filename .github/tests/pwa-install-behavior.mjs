import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const script = readFileSync('pwa.js', 'utf8');
const LEGACY_KEY = 'urovia-pwa-installed-v1';
const INSTALLED_HINT_KEY = 'urovia-pwa-installed-v2';

function harness({ standalone = false, ios = false, android = false, yandex = false, legacyInstalled = false, installedHint = false, relatedInstalled = false, webInstall = null, edge = false, customUa = null, platform = null, uaDataPlatform = null, brands = [], touchPoints = null, coarse = false, releasePayload = undefined, cabinet = false, foreignMetadata = false } = {}) {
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
    append(...items) { items.filter(item=>typeof item!=='string').forEach(register); this.textContent += items.map(item => typeof item === 'string' ? item : item.textContent).join(' '); }
    replaceChildren() { this.textContent = ''; }
    focus() {}
    remove() {}
    async click(trusted=true) {
      if (this.download) downloads.push({url:this.href,name:this.download});
      const fn = this.listeners.get('click');
      if (fn && !this.disabled) await fn({ target: this, isTrusted:trusted });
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

  if (!cabinet) { const mount=new FakeElement(); mount.id='pwaLoginMount'; register(mount); }
  const body = { append(...elements) { elements.forEach(register); } };
  const document = {
    readyState: 'complete',
    body,
    hidden: false,
    documentElement: new FakeElement(),
    createElement() { return new FakeElement(); },
    createTextNode(value) { return String(value); },
    getElementById(id) { return nodes.get(id) || null; },
    addEventListener(type, cb) { docListeners.set(type, [...(docListeners.get(type)||[]),cb]); }
  };

  const window = {
    location: {origin: "https://urovia.ru"},
    ...(releasePayload !== undefined ? {async fetch(path, options) {
      metadataRequests.push({path, options});
      return {ok:releasePayload!==null,url:(foreignMetadata?"https://invalid.test":"https://urovia.ru")+path,async json(){return releasePayload;}};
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
  const hidden = () => node('pwaLoginMount').classList.contains('hidden');
  const settle = () => new Promise(resolve => setImmediate(resolve));
  const expireTimers = () => {for (const [id,fn] of [...timers]) {if (timers.delete(id)) fn();}};
  return {
    node, emit, hidden, store, settle, expireTimers, navigator: window.navigator, downloads, metadataRequests,
    has:id=>nodes.has(id),
    guideOpen: () => !node('pwaIosGuide').classList.contains('hidden'),
    tap: () => node('pwaAndroidDownload').click(),
    iosTap: () => node('pwaIosInstall').click(),
    docEvent: (type, event = {}) => (docListeners.get(type)||[]).forEach(fn=>fn({preventDefault(){},...event})),
    setStandalone(value) { standalone = value; displayChanged(); }
  };
}

const release = {package:'ru.urovia.app',version:'1.0.0',versionCode:1,
  url:'/downloads/android/urovia-1.0.0.apk',bytes:123456,sha256:'a'.repeat(64)};
for(const opts of [{android:true},{yandex:true},{ios:true},{edge:true},{}]) {
  const h=harness({...opts,releasePayload:release,legacyInstalled:true,installedHint:true});
  await h.settle();
  assert(!h.has('pwaInstallButton')&&!h.guideOpen());
  assert.equal(h.metadataRequests.length,1);
  assert.equal(h.metadataRequests[0].options.cache,'no-store');
  assert.equal(h.metadataRequests[0].options.credentials,'omit');
  assert.equal(h.metadataRequests[0].options.redirect,'error');
  assert.equal(h.store.has(LEGACY_KEY),false);
  assert.equal(h.store.has(INSTALLED_HINT_KEY),false);
  let prompts=0,canceled=0;
  h.emit('beforeinstallprompt',{cancelable:true,prompt(){prompts++},preventDefault(){canceled++}});
  h.emit('beforeinstallprompt',{cancelable:false,prompt(){prompts++},preventDefault(){canceled++}});
  assert.equal(canceled,1);assert.equal(prompts,0);
  assert(!h.hidden()&&!h.guideOpen());
  const androidOpen=()=>!h.node('pwaAndroidConfirm').classList.contains('hidden');
  await h.tap();assert(androidOpen() && h.downloads.length===0);await h.settle();
  await h.node('pwaAndroidConfirmCancel').click();assert(!androidOpen()&&h.downloads.length===0);
  await h.tap();await h.settle();await h.node('pwaAndroidConfirmClose').click();assert(!androidOpen());
  await h.tap();await h.settle();h.docEvent('keydown',{key:'Escape'});assert(!androidOpen());
  await h.tap();await h.settle();
  h.navigator.userActivation={isActive:false};
  await h.node('pwaAndroidConfirmDownload').click();assert.equal(h.downloads.length,0);
  h.navigator.userActivation.isActive=true;
  await h.node('pwaAndroidConfirmDownload').click(false);assert.equal(h.downloads.length,0);
  await h.node('pwaAndroidConfirmDownload').click();assert.equal(h.downloads.length,1);
  assert.equal(h.downloads[0].url,release.url);
  assert(!androidOpen()&&!h.guideOpen()&&!h.hidden());
  await h.node('pwaAndroidConfirmDownload').click();assert.equal(h.downloads.length,1);
  await h.tap();await h.settle();h.emit('urovia:assessment-state',{detail:{active:true}});
  assert(!androidOpen());await h.node('pwaAndroidConfirmDownload').click();assert.equal(h.downloads.length,1);
  h.emit('urovia:assessment-state',{detail:{active:false}});
  await h.tap();await h.settle();h.setStandalone(true);assert(!androidOpen());h.setStandalone(false);
  await h.iosTap();assert(h.guideOpen());
  await h.node('pwaGuideClose').click();assert(!h.guideOpen());
  await h.iosTap();h.docEvent('keydown',{key:'Escape'});assert(!h.guideOpen());
  await h.iosTap();h.emit('urovia:assessment-state',{detail:{active:true}});
  assert(h.hidden()&&!h.guideOpen());await h.tap();assert.equal(h.downloads.length,1);
  h.emit('urovia:assessment-state',{detail:{active:false}});assert(!h.hidden());
  h.setStandalone(true);assert(h.hidden());h.setStandalone(false);assert(!h.hidden());
}
for (const opts of [{releasePayload:null},{releasePayload:{...release,url:'https://invalid.test/foo.apk'}},
  {releasePayload:{...release,package:'other'}},{releasePayload:{...release,sha256:'0'}},
  {releasePayload:{...release,bytes:0}},{releasePayload:{...release,version:'../escape'}},
  {releasePayload:release,foreignMetadata:true}]) {
  const h=harness(opts);await h.settle();await h.tap();
  assert.equal(h.downloads.length,0);assert(h.node('pwaAndroidDownload').disabled);
  assert(!h.guideOpen());await h.iosTap();assert(h.guideOpen());
}
for(const opts of [{standalone:true},{customUa:'Mozilla/5.0 (Linux; Android) UROVIAAndroid/1.0.0'}]){
  const h=harness({...opts,releasePayload:release});await h.settle();
  assert(h.hidden()&&!h.guideOpen());assert.equal(h.metadataRequests.length,0);
}
{
  const h=harness({cabinet:true,releasePayload:release});await h.settle();
  assert(!h.has('pwaIosGuide')&&!h.has('pwaAndroidDownload')&&!h.has('pwaInstallButton'));
  assert(h.has('pwaUpdateToast'));assert.equal(h.metadataRequests.length,0);
}
console.log('Manual Android/iOS only: gesture, strict metadata, suppression, safe uninstall and exam, no cabinet UI OK');
