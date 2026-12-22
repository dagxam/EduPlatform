"""Desktop Playwright regression with isolated fixtures and simulated install events.

Run with Python Playwright, e.g. python3 .github/tests/pwa-browser.py chromium /path/to/chrome
No accounts, production requests or OS installations. Mobile profiles are simulations.
"""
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
        b.close()
