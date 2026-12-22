"""Optional Chromium gesture/geometry regression; runs offline with fictional records.
Run from the repository root: CHROME_BIN=chromium python3 .github/tests/cabinet-tablet-browser.py
Requires Playwright for Python. No live accounts, endpoints or remote resources are used.
"""
from pathlib import Path
from urllib.parse import urlparse
import mimetypes, os, shutil
from playwright.sync_api import sync_playwright
ROOT=Path(__file__).resolve().parents[2]
def fixture(route):
    parsed=urlparse(route.request.url)
    if parsed.hostname!='urovia.test':
        return route.abort()
    path=parsed.path
    if path.startswith('/api/'):
        body={'ok':True,'items':[]}
        if path=='/api/auth/me.php':
            body.update(authenticated=True,user={'id':1,'role':'admin','can_teach':True,'can_manage_school':True,'first_name':'Тест','last_name':'Демо'})
        if path=='/api/subscription/status.php':
            body.update(current={'access_active':True,'plan':{'features':{'paper_tests':True}}}, plans=[])
        if path=='/api/schools/list.php':
            body.update(active_school_id=1,items=[{'id':1,'name':'Тестовая школа'}])
        if path=='/api/results/analytics.php':
            rows=[dict(name='Демо '+str(i),works_count=i,final_percent=90,final_grade=5,school_name='Тестовая школа',class_name='10 А',correct_answers_count=i,total_score=i,total_max_score=i,average_grade=4.5,average_percent=90,students_count=10) for i in range(1,6)]
            body.update(students=rows,classes=rows,schools=rows,school_ranking_available=True)
        return route.fulfill(json=body)
    file=ROOT/(path.lstrip('/') or 'index.html')
    if not file.is_file():return route.fulfill(status=404,body='')
    return route.fulfill(content_type=mimetypes.guess_type(str(file))[0] or 'application/octet-stream',body=file.read_bytes())
def swipe(cdp,x,start,end):
    cdp.send('Input.dispatchTouchEvent',{'type':'touchStart','touchPoints':[{'x':x,'y':start}]})
    for n in range(1,9):
        cdp.send('Input.dispatchTouchEvent',{'type':'touchMove','touchPoints':[{'x':x,'y':start+(end-start)*n/8}]})
    cdp.send('Input.dispatchTouchEvent',{'type':'touchEnd','touchPoints':[]})
def run(browser,w,h,standalone):
    ctx=browser.new_context(viewport={'width':w,'height':h},device_scale_factor=1,has_touch=True,is_mobile=True,service_workers='block',locale='ru-RU')
    ctx.route('**/*',fixture)
    page=ctx.new_page()
    cdp=ctx.new_cdp_session(page)
    cdp.send('Emulation.setEmulatedMedia',{'features':[{'name':'display-mode','value':'standalone' if standalone else 'browser'}]})
    page.goto('https://urovia.test/');page.wait_for_selector('html:not(.auth-pending)')
    menu=page.locator('#menuBtn')
    if menu.is_visible():menu.click()
    nav=page.locator('#sidebar [data-view="results"]');nav.click()
    page.wait_for_selector('#results.active #resultsStudentLeaders .result-leader-row:nth-child(5)')
    page.wait_for_timeout(300)
    # From the owner’s start view, swipe over the cards, NOT the sidebar.
    if w==1024:
        # Opening the drawer in portrait then rotating must not leave the
        # transparent scroll-blocking scrim over the landscape Results page.
        page.set_viewport_size({'width':640,'height':1024})
        menu.click();page.wait_for_selector('body.sidebar-open')
        page.set_viewport_size({'width':w,'height':h})
        page.wait_for_timeout(300)
        locked=page.evaluate("document.body.classList.contains('sidebar-open') && getComputedStyle(document.getElementById('sidebarScrim')).pointerEvents !== 'none'")
        print('drawer after rotation, blocks content:',locked,flush=True)
        assert not locked, 'Drawer scroll lock survived rotation into permanent sidebar'
    print(w,h,'standalone' if standalone else 'browser',flush=True)
    # Different column counts and names put different lists at the bottom.
    selectors=['#results'+s+'Leaders .result-leader-row:last-child' for s in ['Student','Class','School']]
    loc=max([page.locator(q) for q in selectors],key=lambda q:q.bounding_box()['y']+q.bounding_box()['height'])
    old=loc.bounding_box()['y']
    for _ in range(14):
        swipe(cdp,w*.73,h*.84,h*.26);page.wait_for_timeout(140)
        if loc.bounding_box()['y']+loc.bounding_box()['height']<=h:break
    assert page.evaluate("document.querySelector('.main').scrollTop > 0 && document.scrollingElement.scrollTop === 0")
    assert page.evaluate("Math.abs(document.querySelector('.topbar').getBoundingClientRect().top)<2"), 'Top bar moved offscreen'
    box=loc.bounding_box()
    assert box['y']<old and 0<=box['y']<=h-box['height']+2, 'Bottom ranking row unreachable by touch'
    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+1')
    if not menu.is_visible():
        assert abs(page.locator('.sidebar').bounding_box()['y'])<=1, 'Permanent sidebar scrolled off screen with Results'
    # The menu keeps its own scroll; using it must not move Results.
    # Wait until touch momentum settles before checking the independent side pane.
    page.wait_for_timeout(700)
    pos=page.locator('.main').evaluate('(m)=>m.scrollTop')
    if menu.is_visible():menu.click()
    tree=page.locator('.teacher-nav')
    if tree.evaluate('(n)=>n.scrollHeight>n.clientHeight+1'):
        tree.evaluate('(n)=>n.scrollTop=0')
        bb=tree.bounding_box();swipe(cdp,bb['x']+bb['width']*.45,bb['y']+bb['height']*.8,bb['y']+bb['height']*.22)
        page.wait_for_timeout(300)
        assert tree.evaluate('(n)=>n.scrollTop>0'),'Menu must respond to its own swipe'
        assert abs(page.locator('.main').evaluate('(m)=>m.scrollTop')-pos)<2
    page.locator('#sidebar [data-view="classes"]').click()
    assert page.locator('.main').evaluate('(m)=>m.scrollTop')<=1,'New views start at the top'
    ctx.close()
def desktop(browser):
    ctx=browser.new_context(viewport={'width':1366,'height':768},service_workers='block',locale='ru-RU')
    ctx.route('**/*',fixture)
    page=ctx.new_page()
    page.goto('https://urovia.test/')
    page.wait_for_selector('html:not(.auth-pending)')
    page.locator('#sidebar [data-view="results"]').click()
    page.wait_for_selector('#results.active #resultsStudentLeaders .result-leader-row:nth-child(5)')
    page.mouse.move(900,600);page.mouse.wheel(0,480)
    page.wait_for_function("document.querySelector('.main').scrollTop > 100")
    assert abs(page.locator('.sidebar').bounding_box()['y'])<=1
    page.locator('.main').focus();page.keyboard.press('End')
    page.wait_for_function("(()=>{const m=document.querySelector('.main');return m.scrollHeight-m.clientHeight-m.scrollTop<3})()")
    page.locator('#sidebar [data-view="classes"]').click()
    assert page.locator('.main').evaluate('(m)=>m.scrollTop')<=1
    # Login is not the fixed-height cabinet. Short/zoomed forms may scroll.
    page.set_viewport_size({'width':390,'height':480})
    page.route('**/api/auth/me.php',lambda r:r.fulfill(json={'authenticated':False}))
    page.goto('https://urovia.test/login.html')
    assert not page.locator('html').evaluate("e=>e.classList.contains('cabinet-root')")
    assert page.evaluate("document.scrollingElement.scrollHeight>innerHeight")
    ctx.close()
    print('Desktop wheel, keyboard and compact-device login OK')
def vendor_install(browser):
    base='Mozilla/5.0 (Linux; Android 15; Redmi Pad Pro 5G) AppleWebKit/537.36 Chrome/140.0 Safari/537.36'
    for suffix in [' YaBrowser/26.0',' MiuiBrowser/17.0']:
        ctx=browser.new_context(viewport={'width':1024,'height':640},has_touch=True,is_mobile=True,service_workers='block',user_agent=base+suffix)
        ctx.route('**/*',fixture)
        page=ctx.new_page()
        page.route('**/api/auth/me.php',lambda r:r.fulfill(json={'authenticated':False}))
        page.goto('https://urovia.test/login.html')
        p=page.locator('#pwaInstallButton');p.tap()
        guide=page.locator('#pwaInstallGuide')
        guide.wait_for()
        assert p.is_visible()
        assert not page.locator('#pwaInstallConfirmed').is_visible()
        assert ('Яндекс' if 'YaB' in suffix else 'Mi Browser') in guide.inner_text()
        action=page.locator('#pwaOpenChrome')
        # This is a fixed public destination activated only by an ordinary user click.
        # This desktop runner cannot verify that an Android app actually handles it.
        assert action.is_visible() and action.get_attribute('href').startswith('intent://urovia.ru/#Intent;scheme=https;package=com.android.chrome;')
        page.locator('#pwaGuideDone').tap()
        assert not guide.is_visible() and p.is_visible()
        ctx.close()
        print('Login -> vendor install path OK',suffix)
with sync_playwright() as pw:
    chrome=os.environ.get('CHROME_BIN') or shutil.which('chromium') or shutil.which('google-chrome')
    b=pw.chromium.launch(executable_path=chrome,args=['--no-sandbox'])
    for W,H,S in [(1280,800,True),(1024,640,True),(800,1280,True),(960,600,False),(390,844,True)]:
        run(b,W,H,S)
    desktop(b)
    vendor_install(b)
    b.close()
