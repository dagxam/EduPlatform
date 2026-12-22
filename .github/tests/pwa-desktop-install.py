"""Install the localhost fixture in a disposable desktop Chrome profile via CDP.

Runs only on disposable CI hosts. CDP exercises the browser's installation
backend, not its confirmation UI and not the Android WebAPK service.
"""
import json
import mimetypes
import os
import shutil
import tempfile
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from threading import Thread
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]


class Fixture(SimpleHTTPRequestHandler):
    def do_GET(self):
        path = urlsplit(self.path).path
        if path.startswith('/api/'):
            data = b'{"ok":true,"authenticated":false,"needs_setup":false}'
            mime = 'application/json'
        elif path == '/icons/icon-180.png':
            self.send_error(503)  # Optional image must not abort SW installation.
            return
        else:
            file = (ROOT / (path.lstrip('/') or 'login.html')).resolve()
            if not file.is_relative_to(ROOT) or file.suffix not in {'.html', '.webmanifest', '.png', '.svg', '.js', '.css'} or not file.is_file():
                self.send_error(404)
                return
            data = file.read_bytes()
            mime = mimetypes.guess_type(str(file))[0] or 'application/octet-stream'
            if file.suffix == '.webmanifest':
                mime = 'application/manifest+json'
                manifest = json.loads(data)
                app = manifest['related_applications'][0]
                app.update(id=origin, url=origin + 'manifest.webmanifest')
                data = json.dumps(manifest).encode()
        self.send_response(200)
        self.send_header('Content-Type', mime)
        self.send_header('Content-Length', str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def log_message(self, *args):
        pass


def profile(pw, folder):
    # Let the installed window use its native viewport and display mode.
    ctx = pw.chromium.launch_persistent_context(
        folder, executable_path=shutil.which('google-chrome'), no_viewport=True,
        headless=False,
    )
    page = ctx.pages[0]
    page.goto(origin)
    page.wait_for_function('!!navigator.serviceWorker.controller')
    assert page.evaluate("caches.match('./offline.html').then(Boolean)")
    print('Chrome', ctx.browser.version if ctx.browser else page.evaluate("navigator.userAgent"),
          'offline fallback cached with optional image 503', flush=True)
    return ctx, page, ctx.new_cdp_session(page)


def install(cdp):
    errors = cdp.send('Page.getInstallabilityErrors')['installabilityErrors']
    assert not errors, errors
    cdp.send('PWA.install', dict(manifestId=origin, installUrlOrBundleUrl=origin))
    cdp.send('PWA.getOsAppState', dict(manifestId=origin))
    print('Desktop Chrome CDP install OK', flush=True)


if __name__ == '__main__':
    if os.getenv('GITHUB_ACTIONS') != 'true':
        raise SystemExit('Run only in disposable GitHub Actions runners')
    with ThreadingHTTPServer(('127.0.0.1', 0), Fixture) as server, tempfile.TemporaryDirectory() as folder, sync_playwright() as pw:
        origin = f'http://127.0.0.1:{server.server_port}/'
        Thread(target=server.serve_forever, daemon=True).start()
        ctx, page, cdp = profile(pw, folder)
        assert page.locator('#pwaInstallButton').is_visible()
        install(cdp)
        ctx.close()
        ctx, page, cdp = profile(pw, folder)
        cdp.send('PWA.getOsAppState', dict(manifestId=origin))
        print('Desktop Chrome still installed after restart', flush=True)
        # Set the Chrome profile's real launch preference, not emulated CSS media.
        cdp.send('PWA.changeAppUserSettings', dict(manifestId=origin, displayMode='standalone'))
        # Chrome can create other pages before the app. Identify the launch
        # by a unique in-scope URL instead of consuming the first page event.
        launch_url = origin + '?pwa-test=launch'
        target = cdp.send('PWA.launch', dict(manifestId=origin, url=launch_url))
        print('Launched target', target, flush=True)
        for _ in range(100):
            app = next((tab for tab in ctx.pages if tab.url == launch_url), None)
            if app:
                break
            page.wait_for_timeout(100)
        assert app is not None, [(tab.url, tab.title()) for tab in ctx.pages]
        app.wait_for_load_state('domcontentloaded')
        print('App launch', app.url, app.evaluate('''() => ({
            standalone: matchMedia('(display-mode: standalone)').matches,
            title:document.title, classes:document.documentElement.className,
            installButton:!!document.getElementById('pwaInstallButton')
        })'''), flush=True)
        app.wait_for_selector('html.pwa-standalone', state='attached', timeout=10000)
        assert app.locator('#pwaInstallButton').count() == 1
        assert app.locator('#pwaInstallButton').is_hidden()
        app.close()
        cdp.send('PWA.uninstall', dict(manifestId=origin))
        page.reload()
        page.locator('#pwaInstallButton').wait_for()
        print('Standalone launch and uninstall OK', flush=True)
        install(cdp)
        cdp.send('PWA.uninstall', dict(manifestId=origin))
        ctx.close()
        server.shutdown()
