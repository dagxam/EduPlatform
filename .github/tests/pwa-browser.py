"""Desktop Playwright regression with isolated fixtures and simulated install events.

Run with Python Playwright, e.g. python3 .github/tests/pwa-browser.py chromium /path/to/chrome
No accounts, production requests or OS installations. Mobile profiles are simulations.
"""
import hashlib
import json
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from threading import Thread
import mimetypes
import sys
from pathlib import Path
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]
ORIGIN = 'https://urovia.test'
ANDROID = 'Mozilla/5.0 (Linux; Android 15; Tablet) AppleWebKit/537.36 Chrome/140.0 Safari/537.36 '
PROFILES = {
    'Mi Browser': ANDROID + 'MiuiBrowser/17.0',
    'Яндекс Браузер': ANDROID + 'YaBrowser/26.0',
    'Chrome': ANDROID,
    'Edge': ANDROID + 'EdgA/141',
    'Samsung Internet': ANDROID + 'SamsungBrowser/27.0',
    'Opera': ANDROID + 'OPR/119',
    'Firefox': 'Mozilla/5.0 (Android 15; Tablet; rv:150.0) Gecko/150.0 Firefox/150.0',
    'Safari': 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0) AppleWebKit/605.1.15 Version/18.0 Mobile/15E148 Safari/604.1',
}


def serve(route):
    req = route.request
    path = urlsplit(req.url).path
    if not req.url.startswith(ORIGIN + '/') or req.method != 'GET':
        return route.abort()
    if path.startswith('/downloads/android/'):
        # Keep existing PWA tests isolated from the independently published APK.
        return route.fulfill(status=404, body='')
    if path.startswith('/api/'):
        return route.fulfill(json={'ok': True, 'authenticated': False, 'needs_setup': False})
    file = (ROOT / path.lstrip('/')).resolve()
    if not file.is_relative_to(ROOT) or not file.is_file():
        return route.fulfill(status=404, body='')
    route.fulfill(content_type=mimetypes.guess_type(str(file))[0] or 'application/octet-stream',
                  body=file.read_bytes())


# Hold both promises so we can reproduce a late event before the first settles.
SIMULATE = """
Object.defineProperty(navigator, 'install', {value: undefined});
Object.defineProperty(navigator, 'getInstalledRelatedApps', {value: async () => window.apps || []});
window.calls = [];
window.offer = () => {
    const ev = new Event('beforeinstallprompt', {cancelable: true});
    ev.userChoice = new Promise(resolve => ev.finish = resolve);
    ev.prompt = () => {
        calls.push({activation: navigator.userActivation?.isActive, open: !pwaInstallGuide.classList.contains('hidden')});
        window.finish = ev.finish;
        return new Promise(() => {});
    };
    return !dispatchEvent(ev);
};
"""


def simulate(browser, brand, ua):
    ctx = browser.new_context(user_agent=ua, has_touch=True, service_workers='block',
                              viewport={'width': 390 if brand == 'Safari' else 1024, 'height': 640})
    ctx.route('**/*', serve)
    ctx.add_init_script(SIMULATE)
    p = ctx.new_page()
    p.set_default_timeout(5000)
    errors = []
    p.on('pageerror', lambda e: errors.append(str(e)))
    p.goto(ORIGIN + '/login.html')
    install, guide, action = [p.locator('#' + name) for name in
                              ('pwaInstallButton', 'pwaInstallGuide', 'pwaNativeGuideAction')]
    install.tap()
    guide.wait_for()
    assert brand in guide.inner_text(), (brand, guide.inner_text())
    assert not action.is_visible()
    assert p.evaluate('offer()')
    if brand == 'Safari':
        assert not action.is_visible() and 'Поделиться' in guide.inner_text()
    else:
        action.tap()
        assert p.evaluate('offer()')
        assert action.get_attribute('aria-disabled') == 'true'
        action.tap(force=True)  # Exercise the lock even for a delivered second tap.
        assert p.evaluate('calls.length') == 1
        assert p.evaluate('calls[0].activation && calls[0].open')
        p.evaluate("""() => {
            finish({outcome:'dismissed'});
            dispatchEvent(new Event('focus'));
            dispatchEvent(new Event('pageshow'));
            document.dispatchEvent(new Event('visibilitychange'));
            pwaInstallGuide.click();
        }""")
        assert guide.is_visible() and action.is_visible()
        assert 'закрыто' in guide.inner_text()
        action.tap()
        p.evaluate("""() => {
            finish({outcome:'accepted'});
            dispatchEvent(new Event('appinstalled'));
        }""")
        assert p.evaluate('calls.length') == 2 and guide.is_visible() and install.is_visible()
        p.evaluate("""() => {
            window.apps=[{platform:'webapp', url:'/manifest.webmanifest', id:'/'}];
            dispatchEvent(new Event('focus'));
        }""")
        guide.wait_for(state='hidden')
        assert not install.is_visible()
        p.evaluate("window.apps=[]; dispatchEvent(new Event('pageshow'))")
        install.wait_for()
        assert p.evaluate('offer()')
        install.tap()
        assert not guide.is_visible()
        assert p.evaluate('calls.length===3 && calls[2].activation && !calls[2].open')
        p.evaluate("finish({outcome:'dismissed'})")
        guide.wait_for()
    p.locator('#pwaGuideDone').tap()
    assert not guide.is_visible() and install.is_visible() and not errors, (brand, errors)
    ctx.close()
    print('Simulated profile OK:', brand, flush=True)


# Test the login action with the signed release in Mi/Yandex and with controlled
# payloads for fault paths. A completed download is not an Android installation.
def simulate_apk(browser, ua, primary=True, metadata='valid', hidden=False, signed=False):
    data = b'APK download fixture'
    release = {'version':'1.0.0', 'versionCode':1, 'package':'ru.urovia.app',
               'url':'/downloads/android/urovia-1.0.0.apk', 'bytes':len(data),
               'sha256':hashlib.sha256(data).hexdigest()}
    if signed:
        release = json.loads((ROOT/'downloads/android/release.json').read_text())
        assert release['package']=='ru.urovia.app' and release['url']=='/downloads/android/urovia-'+release['version']+'.apk'
        data = (ROOT/release['url'].lstrip('/')).read_bytes()
        assert len(data)==release['bytes'] and hashlib.sha256(data).hexdigest()==release['sha256']
    filename = Path(release['url']).name
    requests = []
    class Handler(BaseHTTPRequestHandler):
        def log_message(self, *args):
            pass
        def do_GET(self):
            path=urlsplit(self.path).path
            if path == '/downloads/android/release.json':
                requests.append(path)
                if metadata == 'missing':
                    return self.send_error(404)
                payload={**release,'url':'https://evil.test/shell.apk'} if metadata == 'bad' else release
                return self.reply(json.dumps(payload).encode(),'application/json')
            if path == release['url']:
                requests.append(path)
                return self.reply(data,'application/vnd.android.package-archive',
                    f'attachment; filename="{filename}"')
            if path.startswith('/api/'):
                return self.reply(b'{"ok":true,"authenticated":false,"needs_setup":false}', 'application/json')
            file=(ROOT/path.lstrip('/')).resolve()
            if not file.is_relative_to(ROOT) or not file.is_file():
                return self.send_error(404)
            return self.reply(file.read_bytes(),mimetypes.guess_type(str(file))[0] or 'application/octet-stream')
        def reply(self, body, mime, disposition=None):
            self.send_response(200)
            self.send_header('Content-Type',mime)
            self.send_header('Content-Length',str(len(body)))
            self.send_header('Cache-Control','no-store')
            if disposition:
                self.send_header('Content-Disposition',disposition)
            self.end_headers()
            self.wfile.write(body)
    server=ThreadingHTTPServer(('127.0.0.1',0),Handler)
    origin='http://127.0.0.1:'+str(server.server_port)
    thread=Thread(target=server.serve_forever,daemon=True)
    thread.start()
    ctx = browser.new_context(user_agent=ua, has_touch=True, accept_downloads=True,
        service_workers='block',viewport={'width':1024,'height':640})
    ctx.route(lambda url:not url.startswith(origin+'/'),lambda route:route.abort())
    ctx.add_init_script(SIMULATE)
    p = ctx.new_page()
    p.set_default_timeout(5000)
    errors=[]
    p.on('pageerror', lambda e:errors.append(str(e)))
    p.goto(origin + '/login.html')
    install, guide, apk = [p.locator('#' + name) for name in
                           ('pwaInstallButton', 'pwaInstallGuide', 'pwaApkAction')]
    if hidden:
        assert not install.is_visible() and not apk.is_visible() and not requests
    elif metadata != 'valid':
        p.wait_for_function("document.querySelector('#pwaInstallLabel')?.textContent.includes('Как установить')")
        install.tap()
        guide.wait_for()
        assert not apk.is_visible() and release['url'] not in requests
    elif primary:
        p.wait_for_function("document.querySelector('#pwaInstallLabel')?.textContent.includes('(APK)')")
        # Even if the browser supplies a competing native prompt, APK wins.
        p.evaluate('offer()')
        assert p.evaluate("calls.length === 0")
        with p.expect_download() as downloaded:
            install.tap()
        result=downloaded.value
        assert result.suggested_filename == filename
        assert result.path().read_bytes() == data
        assert p.evaluate("calls.length === 0")
        assert install.is_visible() and guide.is_visible() and apk.is_visible()
        assert release['sha256'] == p.locator('#pwaApkChecksum').text_content()
        assert 'подтвердите установку' in p.locator('#pwaApkStatus').inner_text()
        # A double-tap must not trigger another download.
        apk.tap(force=True)
        assert requests.count(release['url']) == 1
        p.evaluate("dispatchEvent(new CustomEvent('urovia:assessment-state',{detail:{active:true}}))")
        assert not install.is_visible() and not apk.is_visible()
    else:
        # Chrome retains the deferred native prompt. APK is offered only as
        # an explicit fallback inside the help dialog.
        p.evaluate('offer()')
        install.tap()
        assert p.evaluate("calls.length === 1") and release['url'] not in requests
        p.evaluate("finish({outcome:'dismissed'})")
        guide.wait_for()
        apk.wait_for()
        with p.expect_download() as downloaded:
            apk.tap()
        assert downloaded.value.path().read_bytes() == data and install.is_visible()
    assert not errors, errors
    ctx.close()
    server.shutdown()
    server.server_close()
    print('APK acquisition OK:', ua, metadata, primary, hidden, flush=True)


if __name__ == '__main__':
    with sync_playwright() as pw:
        engine = getattr(pw, sys.argv[1])
        binary = sys.argv[2] if len(sys.argv) > 2 else None
        b = engine.launch(executable_path=binary, timeout=25000)
        page = b.new_page(service_workers='block')
        page.route('**/*', serve)
        page.goto(ORIGIN + '/login.html')
        print('Desktop engine', b.version, page.evaluate("""() => ({
            ua:navigator.userAgent, beforeinstallprompt:'onbeforeinstallprompt' in window,
            install:typeof navigator.install, detector:typeof navigator.getInstalledRelatedApps
        })"""), flush=True)
        assert page.locator('#pwaInstallButton').is_visible()
        page.close()
        for brand, ua in PROFILES.items():
            simulate(b, brand, ua)
        for brand in ('Mi Browser','Яндекс Браузер'):
            simulate_apk(b,PROFILES[brand],signed=True)
        linux_tablet='Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/140.0 Safari/537.36 '
        simulate_apk(b,linux_tablet+'YaBrowser/26.0')
        simulate_apk(b,linux_tablet+'MiuiBrowser/17.0')
        simulate_apk(b,PROFILES['Chrome'],primary=False)
        simulate_apk(b,PROFILES['Mi Browser'],metadata='missing')
        simulate_apk(b,PROFILES['Яндекс Браузер'],metadata='bad')
        simulate_apk(b,ANDROID+'UROVIAAndroid/1.0.0',hidden=True)
        b.close()
