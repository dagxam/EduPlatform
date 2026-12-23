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


SIMULATE = '''
window.calls = [];
window.offer = () => {
    const ev = new Event('beforeinstallprompt', {cancelable: true});
    ev.prompt = () => { calls.push('prompt'); };
    return dispatchEvent(ev);
};
'''

def simulate(browser, brand, ua):
    ctx=browser.new_context(user_agent=ua, has_touch=True, service_workers='block',
                            viewport={'width':1024,'height':640})
    ctx.route('**/*',serve)
    ctx.add_init_script(SIMULATE)
    p=ctx.new_page()
    p.set_default_timeout(5000)
    errors=[]
    p.on('pageerror',lambda e:errors.append(str(e)))
    p.goto(ORIGIN+'/login.html#android-install-help')
    ios=p.locator('#pwaIosInstall')
    guide=p.locator('#pwaIosGuide')
    ios.wait_for()
    assert p.locator('#pwaInstallButton').count()==0 and not guide.is_visible()
    assert not p.evaluate('offer()') and p.evaluate('calls.length===0')
    assert not guide.is_visible()
    ios.tap()
    guide.wait_for()
    assert all(t in guide.inner_text() for t in ['Safari','Поделиться','На экран Домой','Добавить'])
    assert p.locator('#pwaAndroidDownload').is_disabled()
    p.locator('#pwaGuideClose').tap()
    assert not guide.is_visible() and ios.is_visible()
    ios.tap(); guide.wait_for()
    p.keyboard.press('Escape')
    assert not guide.is_visible()
    p.evaluate("dispatchEvent(new CustomEvent('urovia:assessment-state',{detail:{active:true}}))")
    assert not ios.is_visible() and not p.evaluate('offer()')
    p.evaluate("dispatchEvent(new CustomEvent('urovia:assessment-state',{detail:{active:false}}))")
    assert ios.is_visible() and not errors
    if brand == 'Safari':
        p.set_viewport_size({'width':568,'height':320})
        ios.tap()
        card=guide.locator('.pwa-ios-card')
        card.evaluate('e=>e.scrollTop=e.scrollHeight')
        bounds=p.locator('#pwaGuideClose').bounding_box()
        assert bounds and bounds['y']>=0 and bounds['y']+bounds['height']<=320
        p.locator('#pwaGuideClose').tap()
        assert not guide.is_visible()
    ctx.close()
    print('Manual-only profile OK:', brand,flush=True)


def simulate_apk(browser, ua, primary=True, metadata='valid', hidden=False, signed=False, viewport=None):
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
                payload={**release,'url':'https://evil.test/shell.apk'} if metadata == 'bad' or (metadata == 'changed' and requests.count(path)>1) else release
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
        service_workers='block',viewport=viewport or {'width':1024,'height':640})
    ctx.route(lambda url:not url.startswith(origin+'/'),lambda route:route.abort())
    ctx.add_init_script(SIMULATE)
    p = ctx.new_page()
    p.set_default_timeout(5000)
    errors=[]
    p.on('pageerror', lambda e:errors.append(str(e)))
    p.goto(origin + '/login.html')
    apk, guide, ios = [p.locator('#' + name) for name in
                           ('pwaAndroidDownload', 'pwaIosGuide', 'pwaIosInstall')]
    assert p.locator('#pwaInstallButton').count()==0
    if hidden:
        assert not ios.is_visible() and not apk.is_visible() and not requests
    elif metadata in ('missing','bad'):
        p.wait_for_function("document.querySelector('#pwaDownloadStatus')?.textContent.includes('недоступен')")
        assert apk.is_disabled() and ios.is_visible()
        assert not guide.is_visible() and release['url'] not in requests
    else:
        p.wait_for_function("document.querySelector('#pwaAndroidDownload')?.disabled === false")
        assert not p.evaluate('offer()') and p.evaluate("calls.length === 0")
        assert not guide.is_visible()
        dialog=p.locator('#pwaAndroidConfirm')
        confirm=p.locator('#pwaAndroidConfirmDownload')
        cancel=p.locator('#pwaAndroidConfirmCancel')
        cross=p.locator('#pwaAndroidConfirmClose')
        assert not dialog.is_visible()
        apk.tap(); dialog.wait_for()
        assert p.evaluate("document.activeElement.id")==cancel.get_attribute('id')
        assert release['url'] not in requests
        if metadata == 'changed':
            p.wait_for_function("document.querySelector('#pwaAndroidConfirmDetails').textContent.includes('недоступен')")
            assert confirm.is_disabled() and release['url'] not in requests
            cancel.tap();assert not dialog.is_visible()
            ctx.close();server.shutdown();server.server_close()
            return
        confirm.wait_for()
        p.wait_for_function("!document.querySelector('#pwaAndroidConfirmDownload').disabled")
        # Layout, touch targets, and safe-area fit even on small/landscape devices.
        for control in (confirm, cancel, cross):
            bounds=control.bounding_box()
            assert bounds and bounds['x']>=0 and bounds['y']>=0
            assert bounds['x']+bounds['width']<=p.viewport_size['width']+1
            assert bounds['y']+bounds['height']<=p.viewport_size['height']+1
            assert bounds['height']>=44
        p.keyboard.press('Tab');assert p.evaluate("document.activeElement.id")==confirm.get_attribute('id')
        p.keyboard.press('Tab');assert p.evaluate("document.activeElement.id")==cross.get_attribute('id')
        cancel.tap();assert not dialog.is_visible()
        assert p.evaluate("document.activeElement.id")==apk.get_attribute('id')
        apk.tap();dialog.wait_for();cross.tap();assert not dialog.is_visible()
        apk.tap();dialog.wait_for();p.keyboard.press('Escape');assert not dialog.is_visible()
        assert release['url'] not in requests
        apk.tap();dialog.wait_for()
        p.wait_for_function("!document.querySelector('#pwaAndroidConfirmDownload').disabled")
        confirm.evaluate('e=>e.click()')
        assert dialog.is_visible() and release['url'] not in requests
        p.evaluate("dispatchEvent(new CustomEvent('urovia:assessment-state',{detail:{active:true}}))")
        assert not dialog.is_visible() and not apk.is_visible()
        p.evaluate("dispatchEvent(new CustomEvent('urovia:assessment-state',{detail:{active:false}}))")
        apk.tap();dialog.wait_for()
        p.wait_for_function("!document.querySelector('#pwaAndroidConfirmDownload').disabled")
        with p.expect_download() as downloaded:
            confirm.tap()
        result=downloaded.value
        assert result.suggested_filename==filename
        assert result.path().read_bytes()==data
        assert p.evaluate("calls.length===0")
        assert apk.is_visible() and ios.is_visible() and not guide.is_visible() and not dialog.is_visible()
        assert release['sha256'] in apk.get_attribute('title')
        assert 'подтвердите установку' in p.locator('#pwaDownloadStatus').inner_text()
        confirm.evaluate('e=>e.click()')
        assert requests.count(release['url'])==1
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
        assert page.locator('#pwaIosInstall').is_visible() and page.locator('#pwaInstallButton').count()==0
        page.close()
        for brand, ua in PROFILES.items():
            simulate(b, brand, ua)
        for brand in ('Mi Browser','Яндекс Браузер'):
            simulate_apk(b,PROFILES[brand],signed=True)
        linux_tablet='Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/140.0 Safari/537.36 '
        simulate_apk(b,linux_tablet+'YaBrowser/26.0',viewport={'width':320,'height':568})
        simulate_apk(b,linux_tablet+'MiuiBrowser/17.0',viewport={'width':360,'height':640})
        simulate_apk(b,PROFILES['Chrome'],viewport={'width':568,'height':320})
        simulate_apk(b,'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/140.0 Safari/537.36',signed=True)
        simulate_apk(b,PROFILES['Safari'],viewport={'width':390,'height':844})
        simulate_apk(b,PROFILES['Chrome'],metadata='changed')
        simulate_apk(b,PROFILES['Mi Browser'],metadata='missing')
        simulate_apk(b,PROFILES['Яндекс Браузер'],metadata='bad')
        simulate_apk(b,ANDROID+'UROVIAAndroid/1.0.0',hidden=True)
        b.close()
