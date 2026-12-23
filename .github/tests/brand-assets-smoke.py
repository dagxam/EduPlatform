import struct, zlib, pathlib
root=pathlib.Path('.')
for file,side in [('favicon.png',128),('icons/icon-180.png',180),('icons/icon-192.png',192),('icons/icon-512.png',512),('icons/icon-maskable-512.png',512)]:
    data=(root/file).read_bytes()
    assert data[:8]==b'\x89PNG\r\n\x1a\n',file
    at=8; idat=b''
    while at<len(data):
        n=struct.unpack('>I',data[at:at+4])[0]
        kind=data[at+4:at+8]; value=data[at+8:at+8+n]
        assert zlib.crc32(kind+value)==struct.unpack('>I',data[at+8+n:at+12+n])[0],file
        if kind==b'IHDR':
            assert struct.unpack('>IIBBBBB',value)==(side,side,8,3,0,0,0),file
        if kind==b'IDAT': idat+=value
        at+=12+n
    raw=zlib.decompress(idat)
    assert len(raw)==side*(side+1) and len(set(raw))>20,file
for f in ['icons/urovia-mark.svg','icons/urovia-mark-mono.svg','icons/uvoria-app.svg','icons/uvoria-maskable.svg']:
    import xml.etree.ElementTree as ET
    ET.parse(f)
print('UROVIA brand: valid SVG and five decoded PNG icons')

# Test what Safari can discover without JS, a session or relative URL resolution.
from html.parser import HTMLParser
class AppleHead(HTMLParser):
    def __init__(self):
        super().__init__(); self.head=False; self.icons=[]; self.images=[]
    def handle_starttag(self, tag, attrs):
        a=dict(attrs)
        if tag=='head': self.head=True
        if self.head and tag=='link' and 'apple-touch-icon' in (a.get('rel') or '').split(): self.icons.append(a)
        if self.head and tag=='meta' and a.get('property')=='og:image': self.images.append(a.get('content'))
    def handle_endtag(self, tag):
        if tag=='head': self.head=False
canonical=root/'apple-touch-icon.png'
assert canonical.read_bytes()==(root/'icons/icon-180.png').read_bytes(), 'Apple discovery file must be the official opaque UROVIA mark'
for page in sorted([*root.glob('*.html'), *root.glob('*.php')]):
    head=AppleHead(); head.feed(page.read_text())
    assert len(head.icons)==1, (page, head.icons)
    icon=head.icons[0]
    assert (icon.get('href'),icon.get('sizes'),icon.get('type'))==('/apple-touch-icon.png','180x180','image/png'), page
    if page.name in ('index.html','login.html'):
        assert head.images==['https://urovia.ru/icons/icon-512.png'], page
assert "'./apple-touch-icon.png'" in (root/'sw.js').read_text(), 'Missing offline Apple icon'
print('Apple Web Clip: one root PNG, matching declared size and branded link preview on both public entry pages')
